<?php
/**
 * The update window.
 *
 * One window is one pass over everything that has an update:
 *
 *   gate          Refresh the update offers and run the preflight. If a
 *                 rollback cannot be guaranteed, stop here.
 *   baseline      Check the site before touching it. A site that is already
 *                 failing is not updated: there would be no way to tell
 *                 whether an update made it worse.
 *   freeze        Visitors get a maintenance page from now on, so nothing
 *                 they do can be lost by a rollback.
 *   restore_point Copy the database and the paths the updates write to.
 *   update/check  Apply one item, check the site, repeat.
 *   rollback      If a check fails: put the restore point back, hold the item
 *                 that broke the site, and start a fresh window for the rest.
 *   finish        Throw the restore point away and let visitors back in.
 *
 * A held update is not given up on. Once the other updates of the night are
 * in it gets one more try in a window of its own - the cause is often a
 * companion plugin that had not been updated yet - and after that it is
 * tried again at growing intervals, and at once when a newer version is
 * offered.
 *
 * Each step is a chunk of a TKAutopilot_Runner job, so a slow host that cuts
 * requests short still gets through it.
 *
 * Messages are recorded as event codes with context, not as sentences.
 * Some of this runs at must-use time (recover_expired()), when this
 * plugin's translations cannot be loaded; the screen and the emails turn
 * codes into sentences later, in the reader's language.
 *
 * @package TakumiAutopilot
 */

defined( 'ABSPATH' ) || exit;

class TKAutopilot_Window {

	const JOB_TYPE = 'window';

	/** A window that makes no progress for this long is rolled back by the guard. */
	const FREEZE_SECONDS = 900;

	/** Windows started in a row after rollbacks, before waiting for the next day. */
	const MAX_CHAINED = 5;

	/** Seconds to wait before a failed health check is repeated. */
	const CONFIRM_WAIT = 5;

	/** Runs in a row an update may stop the process before it is put on hold. */
	const INTERRUPT_LIMIT = 2;

	/** Extra tries, an hour apart, for a run that could not start for a passing reason. */
	const SOFT_RETRIES = 2;

	/** State key: updates that could not be installed, without harm to the site. */
	const FAILING_KEY = 'failing';

	/** State key: the last run, if it stopped before it was done. */
	const FAILURE_KEY = 'last_failure';

	const HELD_KEY   = 'held';
	const OUTBOX_KEY = 'outbox';

	public static function init() {
		add_filter( 'tkautopilot_job_handlers', array( __CLASS__, 'register_handler' ) );
		add_action( 'tkautopilot_job_finished', array( __CLASS__, 'on_job_finished' ), 10, 2 );
		add_action( 'tkautopilot_job_cancelled', array( __CLASS__, 'on_job_cancelled' ) );
	}

	public static function register_handler( $handlers ) {
		$handlers[ self::JOB_TYPE ] = array( __CLASS__, 'run_chunk' );
		return $handlers;
	}

	// ------------------------------------------------------------------
	// Starting.
	// ------------------------------------------------------------------

	/**
	 * Start a window, unless one is already open.
	 *
	 * @param string $trigger    "schedule", "manual", "cli" or "retry".
	 * @param string $owner_hash Hash of the owner cookie, for a window started from the screen.
	 * @param int    $chained    How many windows ran before this one in the same chain.
	 * @param bool   $held_only  Whether the window is only for held updates that are due for another try.
	 * @return int|false Job id.
	 */
	public static function start( $trigger, $owner_hash = '', $chained = 0, $held_only = false ) {
		$open = self::open_job();
		if ( $open ) {
			return false;
		}

		$job = TKAutopilot_Jobs::create(
			self::JOB_TYPE,
			array(
				'trigger'    => $trigger,
				'owner_hash' => $owner_hash,
				'chained'    => (int) $chained,
				'held_only'  => (bool) $held_only,
			),
			1
		);

		TKAutopilot_State::set( 'last_started', time() );
		// Kept with it for soft_fail(), which may run at must-use time,
		// when the scheduler is not there to ask.
		TKAutopilot_State::set( 'started_due', TKAutopilot_Scheduler::last_due() );

		return $job['id'];
	}

	/**
	 * The window job that is still pending or running, if any.
	 *
	 * @return object|null
	 */
	public static function open_job() {
		$job = TKAutopilot_Jobs::latest( self::JOB_TYPE );
		return TKAutopilot_Jobs::is_open( $job ) ? $job : null;
	}

	// ------------------------------------------------------------------
	// The steps.
	// ------------------------------------------------------------------

	/**
	 * Runner callback.
	 *
	 * @param array $state   Saved state.
	 * @param array $payload Job payload.
	 * @param int   $job_id  Job id.
	 * @return array{state:array, processed:int, done:bool}
	 * @throws TKAutopilot_Job_Fatal When the window must stop.
	 */
	public static function run_chunk( array $state, array $payload, $job_id ) {
		$step = isset( $state['step'] ) ? $state['step'] : 'gate';

		// Past the freeze, the window only continues while the freeze is
		// still its own. If the guard decided this window had stalled and
		// rolled it back, carrying on would undo the rollback.
		if ( ! in_array( $step, array( 'gate', 'baseline', 'freeze' ), true ) ) {
			$freeze = TKAutopilot_Guard::read_freeze();
			if ( ! $freeze || (int) $freeze['job'] !== (int) $job_id ) {
				throw new TKAutopilot_Job_Fatal( 'freeze_lost' );
			}
			TKAutopilot_Guard::extend_freeze( self::FREEZE_SECONDS );
		}

		switch ( $step ) {
			case 'gate':
				return self::step_gate( $state, $payload );
			case 'baseline':
				return self::step_baseline( $state );
			case 'freeze':
				return self::step_freeze( $state, $payload, $job_id );
			case 'restore_point':
				return self::step_restore_point( $state );
			case 'update':
				return self::step_update( $state, $job_id );
			case 'check':
				return self::step_check( $state );
			case 'rollback':
				return self::step_rollback( $state, $payload );
			case 'finish':
				return self::step_finish( $state, $payload );
		}

		throw new TKAutopilot_Job_Fatal( 'unknown_step' );
	}

	private static function next( array $state, $step, $done = false ) {
		$state['step'] = $step;
		return array(
			'state'     => $state,
			'processed' => 1,
			'done'      => $done,
		);
	}

	private static function step_gate( array $state, array $payload ) {
		$leftover = TKAutopilot_Restore_Point::current();
		if ( $leftover ) {
			if ( 'rollback_incomplete' === $leftover['status'] ) {
				// A rollback that did not finish needs a person. Updating on
				// top of it would bury the evidence.
				self::record( TKAutopilot_State::LEVEL_ERROR, 'blocked_by_incomplete_rollback', array( 'errors' => isset( $leftover['errors'] ) ? $leftover['errors'] : array() ), true );
				return self::next( $state, 'gate', true );
			}
			if ( ! TKAutopilot_Guard::read_freeze() ) {
				TKAutopilot_Restore_Point::discard();
			}
		}

		$refresh = TKAutopilot_Pending::refresh();
		if ( ! $refresh['ok'] ) {
			// "Nothing to update" would be a lie: nobody knows. Say so, and
			// come back to it soon rather than tomorrow.
			$since = (int) TKAutopilot_State::get( 'check_failing_since', 0 );
			if ( ! $since ) {
				$since = time();
				TKAutopilot_State::set( 'check_failing_since', $since );
			}
			self::record(
				TKAutopilot_State::LEVEL_WARNING,
				'check_failed',
				array(
					'failed' => $refresh['failed'],
					'error'  => $refresh['error'],
					'since'  => $since,
				),
				time() - $since >= DAY_IN_SECONDS,
				'check_failed'
			);
			self::soft_fail();
			return self::next( $state, 'gate', true );
		}
		TKAutopilot_State::delete( 'check_failing_since' );

		$pending = TKAutopilot_Pending::collect( ! empty( $payload['held_only'] ) );
		self::prune_held( $pending['offered'] );

		$state['skipped']  = $pending['skipped'];
		$state['items']    = $pending['items'];
		$state['is_retry'] = $pending['is_retry'];
		$state['results']  = array();
		$state['index']    = 0;

		TKAutopilot_State::set( 'last_checked', time() );
		TKAutopilot_State::set( 'last_skipped', $pending['skipped'] );
		self::report_skipped( $pending['skipped'] );

		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			// So that "wp takumi-autopilot check", run by somebody else, can
			// say that it is not the one whose permissions matter.
			TKAutopilot_State::set( 'web_user', self::process_user() );
		}

		if ( ! $state['items'] ) {
			TKAutopilot_State::delete( self::FAILURE_KEY );
			TKAutopilot_State::set( 'last_gate', array( 'ok' => true ) );
			return self::next( $state, 'gate', true );
		}

		$preflight = TKAutopilot_Preflight::run( $state['items'] );
		TKAutopilot_State::set(
			'last_gate',
			array(
				'ok'     => $preflight['ok'],
				'checks' => $preflight['checks'],
				'time'   => time(),
			)
		);

		if ( ! $preflight['ok'] ) {
			$failed = array();
			foreach ( $preflight['checks'] as $name => $check ) {
				if ( TKAutopilot_Preflight::FAIL === $check['status'] ) {
					$failed[ $name ] = $check['data'];
				}
			}
			self::record(
				TKAutopilot_State::LEVEL_ERROR,
				'preflight_failed',
				array(
					'failed' => $failed,
					'items'  => self::item_names( $state['items'] ),
				),
				true,
				'preflight:' . implode( ',', array_keys( $failed ) )
			);
			return self::next( $state, 'gate', true );
		}

		return self::next( $state, 'baseline' );
	}

	private static function step_baseline( array $state ) {
		$baseline = TKAutopilot_Health::probe();
		$problems = TKAutopilot_Health::baseline_problems( $baseline );

		if ( $problems ) {
			// One slow answer in the middle of the night is not a broken
			// site. Only what fails twice counts.
			sleep( self::CONFIRM_WAIT );
			$baseline = TKAutopilot_Health::probe();
			$problems = TKAutopilot_Health::baseline_problems( $baseline );
		}

		if ( $problems ) {
			$unreachable = TKAutopilot_Health::unreachable( $baseline );

			if ( null !== $unreachable ) {
				// Not one page answered. That is not the site being broken -
				// visitors may see it perfectly well - but this server being
				// unable to request its own address.
				self::record(
					TKAutopilot_State::LEVEL_ERROR,
					'loopback_failed',
					array(
						'error' => $unreachable,
						'url'   => home_url( '/' ),
						'items' => self::item_names( $state['items'] ),
					),
					true,
					'loopback_failed'
				);
			} else {
				self::record(
					TKAutopilot_State::LEVEL_ERROR,
					'unhealthy_before',
					array(
						'problems' => $problems,
						'results'  => $baseline,
						'items'    => self::item_names( $state['items'] ),
					),
					true,
					'unhealthy_before:' . implode( ',', array_keys( $problems ) )
				);
			}

			$gate = array(
				'ok'   => false,
				'time' => time(),
			);
			if ( null !== $unreachable ) {
				$gate['loopback'] = $unreachable;
			} else {
				$gate['unhealthy'] = $problems;
			}
			TKAutopilot_State::set( 'last_gate', $gate );

			self::soft_fail();
			return self::next( $state, 'baseline', true );
		}

		$state['baseline'] = $baseline;
		return self::next( $state, 'freeze' );
	}

	private static function step_freeze( array $state, array $payload, $job_id ) {
		$pass = wp_generate_password( 40, false, false );

		$written = TKAutopilot_Guard::write_freeze(
			array(
				'job'        => (int) $job_id,
				'started'    => time(),
				'deadline'   => time() + self::FREEZE_SECONDS,
				'pass_hash'  => hash( 'sha256', $pass ),
				'owner_hash' => isset( $payload['owner_hash'] ) ? (string) $payload['owner_hash'] : '',
			)
		);
		if ( ! $written ) {
			throw new TKAutopilot_Job_Fatal( 'freeze_failed' );
		}

		// The secret the health checks use to get past the maintenance page.
		// It lives in the job row only for the length of the window.
		$state['pass'] = $pass;

		// Let requests that were already running before the freeze finish
		// their writes before the database is copied.
		sleep( 2 );

		TKAutopilot_Restore_Point::begin( TKAutopilot_Preflight::target_paths( $state['items'] ) );

		return self::next( $state, 'restore_point' );
	}

	private static function step_restore_point( array $state ) {
		$done = TKAutopilot_Restore_Point::build_step( microtime( true ) + max( 5.0, TKAutopilot_Runner::budget() / 2 ) );
		return self::next( $state, $done ? 'update' : 'restore_point' );
	}

	private static function step_update( array $state, $job_id ) {
		$index = (int) $state['index'];
		if ( $index >= count( $state['items'] ) ) {
			return self::next( $state, 'finish' );
		}

		$item = $state['items'][ $index ];

		// The mark below is still there: a process started this update and
		// never reported back. Its files may be half written, and applying
		// the update a second time on top of them would only pile a second
		// unknown on the first. Go back to the restore point instead.
		if ( ! empty( $state['applying'] ) ) {
			unset( $state['applying'] );
			$state['culprit']     = $item;
			$state['problems']    = array( 'update' => 'interrupted' );
			$state['probe']       = array();
			$state['interrupted'] = true;
			return self::next( $state, 'rollback' );
		}

		// Written straight to the job, not returned with the result: it has
		// to be on record before the update starts, not after.
		$state['applying'] = true;
		TKAutopilot_Jobs::update( $job_id, array( 'state' => wp_json_encode( $state ) ) );

		$result = self::apply( $item, $state['pass'] );

		unset( $state['applying'] );
		$state['results'][ $item['key'] ] = $result;

		// WordPress found a fatal error itself and put the plugin's files
		// back. The site may well look healthy now, but the broken version
		// already ran once - during WordPress's own check - and may have
		// changed the database. Only the restore point undoes that.
		if ( 'fatal' === $result['status'] ) {
			$state['culprit']  = $item;
			$state['problems'] = array( 'update' => isset( $result['reason'] ) ? $result['reason'] : 'fatal_error' );
			$state['probe']    = array();
			return self::next( $state, 'rollback' );
		}

		return self::next( $state, 'check' );
	}

	private static function step_check( array $state ) {
		$index   = (int) $state['index'];
		$item    = $state['items'][ $index ];
		$results = TKAutopilot_Health::probe( $state['pass'] );

		$problems = TKAutopilot_Health::problems( $results, $state['baseline'] );
		if ( $problems ) {
			// A rollback puts this version on hold, so it must not be decided
			// by one request that happened to time out. Ask again; the second
			// answer is the one that counts.
			sleep( self::CONFIRM_WAIT );
			TKAutopilot_Guard::extend_freeze( self::FREEZE_SECONDS );
			$results  = TKAutopilot_Health::probe( $state['pass'] );
			$problems = TKAutopilot_Health::problems( $results, $state['baseline'] );
		}
		if ( $problems ) {
			$state['culprit']  = $item;
			$state['problems'] = $problems;
			$state['probe']    = $results;
			return self::next( $state, 'rollback' );
		}

		$state['index'] = $index + 1;
		return self::next( $state, 'update' );
	}

	private static function step_rollback( array $state, array $payload ) {
		$outcome = TKAutopilot_Restore_Point::rollback();
		$after   = TKAutopilot_Health::probe( $state['pass'] );
		$healthy = ! TKAutopilot_Health::problems( $after, $state['baseline'] );
		$sound   = $outcome['ok'] && $healthy;

		$culprit     = $state['culprit'];
		$interrupted = ! empty( $state['interrupted'] );

		// Everything else that was in this window was undone too.
		$reverted = array();
		$untried  = array();
		foreach ( $state['items'] as $i => $item ) {
			if ( $item['key'] === $culprit['key'] ) {
				continue;
			}
			if ( $i < (int) $state['index'] ) {
				$reverted[] = $item['name'];
			} else {
				$untried[] = $item['name'];
			}
		}
		$others = (bool) ( $reverted || $untried );

		// An update that broke the site is held. One that was cut short by
		// the server is only held once it has done so repeatedly: the first
		// time, the server may simply have been busy.
		$hold = null;
		if ( ! $interrupted ) {
			$hold = self::hold( $culprit, $state['problems'], $others );
		} elseif ( self::count_interruption( $culprit ) ) {
			// No second try tonight for this one: it would stop the run again.
			$hold = self::hold( $culprit, $state['problems'], false );
		}

		if ( $outcome['ok'] ) {
			TKAutopilot_Restore_Point::discard();
		}
		TKAutopilot_Guard::clear_freeze();

		$chained = isset( $payload['chained'] ) ? (int) $payload['chained'] : 0;
		$room    = $chained + 1 < self::MAX_CHAINED;
		$again   = $sound && $hold && $others && $room;

		// Cut short for the first time: the whole run gets another go on
		// the next tick, this update included.
		$soon = ( $interrupted && ! $hold && $sound ) ? self::soft_fail() : false;

		$event = $interrupted ? 'expired_rolled_back' : 'rolled_back';

		if ( $interrupted && ! $hold ) {
			self::note_failure( 'expired', $state );
		} else {
			TKAutopilot_State::delete( self::FAILURE_KEY );
		}

		self::record(
			$sound ? TKAutopilot_State::LEVEL_WARNING : TKAutopilot_State::LEVEL_ERROR,
			$outcome['ok'] ? $event : 'rollback_incomplete',
			array(
				'culprit'       => $culprit,
				'problems'      => $state['problems'],
				'probe'         => $state['probe'],
				'reverted'      => $reverted,
				'untried'       => $untried,
				'errors'        => $outcome['errors'],
				'healthy_after' => $healthy,
				'retrying'      => $again,
				'soon'          => $soon,
				'result'        => isset( $state['results'][ $culprit['key'] ] ) ? $state['results'][ $culprit['key'] ] : null,
				'item'          => $culprit['name'],
				'held'          => (bool) $hold,
				'attempt'       => $hold ? (int) $hold['attempts'] : 0,
				'retry_at'      => $hold ? (int) $hold['retry_at'] : 0,
			),
			// A version that is about to get its second chance tonight is
			// not news yet, and one that fails again weeks later is not news
			// any more. Anything that leaves the site in doubt always is.
			! $sound || ( $hold ? $hold['notify'] : ! $soon ),
			( $sound && ! $hold ) ? 'expired' : ''
		);

		if ( $again ) {
			// This job is still open, and only one window may be. The next
			// one is started once this one is closed; see on_job_finished().
			TKAutopilot_State::set( 'retry_after_close', $chained + 1 );
		} elseif ( $sound && $room && self::due_retries() ) {
			TKAutopilot_State::set( 'retry_after_close', $chained + 1 );
			TKAutopilot_State::set( 'retry_held_only', 1 );
		}

		return self::next( $state, 'rollback', true );
	}

	private static function step_finish( array $state, array $payload ) {
		TKAutopilot_Restore_Point::discard();
		TKAutopilot_Guard::clear_freeze();

		$updated = array();
		$errors  = array();
		$streak  = (array) TKAutopilot_State::get( 'error_streak', array() );
		$cut     = (array) TKAutopilot_State::get( 'interrupt_streak', array() );
		$before  = array( $streak, $cut );
		$failing = self::failing();

		$was_failing = $failing;

		foreach ( $state['items'] as $item ) {
			$result = isset( $state['results'][ $item['key'] ] ) ? $state['results'][ $item['key'] ] : null;
			if ( $result && 'updated' === $result['status'] ) {
				$updated[] = array(
					'name' => $item['name'],
					'from' => $item['from'],
					'to'   => $item['to'],
				);
				self::release_hold( $item['key'] );
				// "Several runs in a row" must mean in a row.
				unset( $streak[ md5( $item['name'] ) ], $cut[ $item['key'] ] );
				unset( $failing[ $item['key'] ] );
			} elseif ( $result && 'gone' !== $result['status'] ) {
				// ("gone": the offer had disappeared by the time its turn
				// came - installed by hand, most likely. Nothing to report.)
				$error    = array(
					'name'   => $item['name'],
					'status' => $result['status'],
					'reason' => isset( $result['reason'] ) ? $result['reason'] : '',
					'error'  => isset( $result['error'] ) ? $result['error'] : '',
				);
				$errors[] = $error;

				$failing[ $item['key'] ] = $error + array(
					'type'  => $item['type'],
					'to'    => $item['to'],
					'since' => isset( $failing[ $item['key'] ]['since'] ) ? (int) $failing[ $item['key'] ]['since'] : time(),
				);
			}
		}

		if ( $failing !== $was_failing ) {
			TKAutopilot_State::set( self::FAILING_KEY, $failing );
		}

		TKAutopilot_State::set( 'last_success', time() );
		TKAutopilot_State::delete( self::FAILURE_KEY );
		self::record( TKAutopilot_State::LEVEL_INFO, 'window_complete', array( 'updated' => $updated ), false );

		// An update that failed without breaking anything (a download that
		// timed out, say) is retried tomorrow. Only a repeat is worth an
		// email - unless WordPress refused for a reason that tomorrow will
		// not change, which is worth one straight away.
		$lasting = array( 'updater_disabled', 'filesystem', 'vcs', 'filter', 'requirements' );
		foreach ( $errors as $error ) {
			$key            = md5( $error['name'] );
			$streak[ $key ] = isset( $streak[ $key ] ) ? $streak[ $key ] + 1 : 1;
			self::record(
				TKAutopilot_State::LEVEL_WARNING,
				'item_failed',
				$error,
				$streak[ $key ] >= 3 || in_array( $error['reason'], $lasting, true ),
				'item_failed:' . $key
			);
		}

		if ( array( $streak, $cut ) !== $before ) {
			TKAutopilot_State::set( 'error_streak', $streak );
			TKAutopilot_State::set( 'interrupt_streak', $cut );
		}

		// The fresh updates are in. Now the held ones that are due get their
		// turn, in a window of their own.
		$chained = isset( $payload['chained'] ) ? (int) $payload['chained'] : 0;
		if ( empty( $state['is_retry'] ) && $chained + 1 < self::MAX_CHAINED && self::due_retries() ) {
			TKAutopilot_State::set( 'retry_after_close', $chained + 1 );
			TKAutopilot_State::set( 'retry_held_only', 1 );
		}

		return self::next( $state, 'finish', true );
	}

	/**
	 * Note that a run came to nothing for a reason that may well be gone in
	 * an hour: WordPress.org did not answer, the site was not responding,
	 * the server ended the process. The scheduler then tries again on its
	 * next ticks instead of waiting for tomorrow - a limited number of
	 * times. See TKAutopilot_Scheduler::run_is_due().
	 *
	 * Uses nothing but the state table, because recover_expired() calls it
	 * at must-use time.
	 *
	 * @return bool Whether another try will follow shortly.
	 */
	private static function soft_fail() {
		$due   = (int) TKAutopilot_State::get( 'started_due', 0 );
		$soft  = TKAutopilot_State::get( 'soft_fail' );
		$count = ( is_array( $soft ) && isset( $soft['due'], $soft['count'] ) && (int) $soft['due'] === $due ) ? (int) $soft['count'] + 1 : 1;

		TKAutopilot_State::set(
			'soft_fail',
			array(
				'due'   => $due,
				'count' => $count,
				'at'    => time(),
			)
		);

		return $count <= self::SOFT_RETRIES;
	}

	/**
	 * Tell the administrator, once, about updates that will never install
	 * themselves: they need a newer PHP, a licence, or a decision.
	 *
	 * "Once" is per update and reason. Nothing is remembered for an update
	 * that is no longer skipped, so the same problem coming back later is
	 * reported again.
	 *
	 * @param array $skipped Skipped items from TKAutopilot_Pending::collect().
	 */
	private static function report_skipped( array $skipped ) {
		$told = (array) TKAutopilot_State::get( 'skip_told', array() );
		$now  = array();
		$new  = array();

		foreach ( $skipped as $item ) {
			if ( ! in_array( $item['skip'], TKAutopilot_Pending::needs_a_person(), true ) ) {
				continue;
			}
			$now[ $item['key'] ] = $item['skip'];
			if ( ! isset( $told[ $item['key'] ] ) || $told[ $item['key'] ] !== $item['skip'] ) {
				$new[] = array(
					'name'  => $item['name'],
					'to'    => $item['to'],
					'skip'  => $item['skip'],
					'files' => isset( $item['files'] ) ? $item['files'] : array(),
				);
			}
		}

		if ( $now !== $told ) {
			TKAutopilot_State::set( 'skip_told', $now );
		}
		if ( $new ) {
			self::record( TKAutopilot_State::LEVEL_WARNING, 'needs_you', array( 'items' => $new ), true );
		}
	}

	// ------------------------------------------------------------------
	// Applying one item.
	// ------------------------------------------------------------------

	/**
	 * Apply one item with WordPress's own automatic updater.
	 *
	 * WP_Automatic_Updater::update() is what WordPress runs twice a day for
	 * its own background updates, so this plugin installs updates exactly
	 * the way WordPress would - including WordPress's own check for a fatal
	 * error after a plugin update. What it adds is everything around it.
	 *
	 * WordPress only applies an update its filters approve of, so they are
	 * switched on for the length of this call and no longer. Its own update
	 * emails are switched off: this plugin reports problems itself, and only
	 * problems.
	 *
	 * The update must also look like a background update to WordPress, which
	 * it recognises by wp_doing_cron(). Outside cron, Plugin_Upgrader
	 * deactivates an active plugin before replacing it and leaves
	 * reactivation to the browser that asked for the update - and an
	 * unattended run has no browser. A window may be driven by WP-CLI or by
	 * its own loopback requests, so the answer is set for the length of the
	 * call, and any plugin that still ends up inactive is put back.
	 *
	 * @param array $item Item.
	 * @return array{status:string, error?:string, codes?:array}
	 */
	private static function apply( array $item, $pass ) {
		TKAutopilot_Pending::load_admin_includes();
		require_once ABSPATH . 'wp-admin/includes/class-wp-automatic-updater.php';

		$offer = TKAutopilot_Pending::offer( $item );
		if ( ! $offer ) {
			return array( 'status' => 'gone' );
		}

		self::release_stale_locks();

		$type    = $item['type'];
		$filters = array(
			'auto_update_' . $type                => '__return_true',
			'allow_major_auto_core_updates'       => '__return_true',
			'allow_minor_auto_core_updates'       => '__return_true',
			'auto_core_update_send_email'         => '__return_false',
			'auto_plugin_update_send_email'       => '__return_false',
			'auto_theme_update_send_email'        => '__return_false',
			'automatic_updates_send_debug_email'  => '__return_false',
			'send_core_update_notification_email' => '__return_false',
			'wp_doing_cron'                       => '__return_true',
		);
		foreach ( $filters as $hook => $callback ) {
			add_filter( $hook, $callback, PHP_INT_MAX );
		}

		// A core update can take minutes. WordPress reports progress through
		// these, and each report keeps the freeze from expiring under it.
		$keepalive = array( __CLASS__, 'keepalive' );
		add_filter( 'update_feedback', $keepalive );
		add_filter( 'upgrader_pre_download', $keepalive );
		add_filter( 'upgrader_pre_install', $keepalive );
		add_filter( 'upgrader_post_install', $keepalive );

		// The database upgrade at the end of a core update is a request to
		// wp-admin/upgrade.php. Let it past the maintenance page.
		$upgrade_url = admin_url( 'upgrade.php' );
		$let_through = function ( $args, $url ) use ( $pass, $upgrade_url ) {
			if ( 0 === strpos( $url, $upgrade_url ) ) {
				$args['headers']                       = isset( $args['headers'] ) ? (array) $args['headers'] : array();
				$args['headers']['X-TKAutopilot-Pass'] = $pass;
			}
			return $args;
		};
		add_filter( 'http_request_args', $let_through, 10, 2 );

		// WordPress reports twice while its own .maintenance file is up:
		// before it copies the new core files, and when it is about to let
		// visitors back in. From the command line, the second is too early.
		$closed = false;
		$settle = function ( $message ) use ( &$closed ) {
			if ( is_file( ABSPATH . '.maintenance' ) ) {
				if ( $closed ) {
					TKAutopilot_Health::wait_for_web_server();
				}
				$closed = true;
			}
			return $message;
		};
		if ( 'core' === $type && 'cli' === PHP_SAPI ) {
			TKAutopilot_Health::reset_web_opcache( $pass );
			add_filter( 'update_feedback', $settle );
		}

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.PHP.NoSilencedErrors.Discouraged -- Not allowed on every host.
		}

		$updater    = new WP_Automatic_Updater();
		$codes      = array();
		$error      = '';
		$reason     = '';
		$was_active = 'plugin' === $type && is_plugin_active( $item['id'] );

		// Downloading and unpacking can be silent for minutes. Nobody else
		// may take the job for as long as the freeze itself would last.
		TKAutopilot_Runner::touch( self::FREEZE_SECONDS );

		try {
			if ( 'translation' === $type ) {
				$ok       = true;
				$declined = null;
				foreach ( $offer as $translation ) {
					$result = $updater->update( 'translation', $translation );
					if ( is_wp_error( $result ) ) {
						$ok      = false;
						$codes[] = $result->get_error_code();
						$error   = $result->get_error_message();
					} elseif ( ! $result ) {
						// Not an error, and not installed either. Calling
						// that a success would have the same translation
						// "updated" again every night, for ever.
						$declined = $translation;
					}
				}
				if ( ! $ok ) {
					$status = 'error';
				} elseif ( $declined ) {
					$status = 'not_applied';
					$reason = self::why_declined( $updater, $type, $declined );
				} else {
					$status = 'updated';
				}
			} else {
				$result = $updater->update( $type, $offer );
				if ( is_wp_error( $result ) ) {
					$status = 'error';
					$codes  = $result->get_error_codes();
					$error  = implode( ' ', $result->get_error_messages() );
				} elseif ( false === $result || null === $result ) {
					$status = 'not_applied';
					$reason = self::why_declined( $updater, $type, $offer );
				} else {
					$status = 'updated';
				}
			}
		} catch ( Throwable $e ) {
			// Code run by the update threw. Nothing says how far the update
			// got, so it counts as having broken the site.
			$status = 'fatal';
			$reason = 'exception';
			$error  = $e->getMessage();
		} finally {
			foreach ( $filters as $hook => $callback ) {
				remove_filter( $hook, $callback, PHP_INT_MAX );
			}
			remove_filter( 'update_feedback', $keepalive );
			remove_filter( 'update_feedback', $settle );
			remove_filter( 'upgrader_pre_download', $keepalive );
			remove_filter( 'upgrader_pre_install', $keepalive );
			remove_filter( 'upgrader_post_install', $keepalive );
			remove_filter( 'http_request_args', $let_through, 10 );
		}

		if ( $was_active && ! is_plugin_active( $item['id'] ) ) {
			// Silently, as WordPress itself keeps a plugin active through a
			// background update: no activation hook, which the plugin did
			// not expect to run again.
			activate_plugin( $item['id'], '', false, true );
		}

		// WordPress puts a plugin back itself when its own scrape finds a
		// fatal error. The site then looks healthy, but the update did not
		// happen and the database may have been touched; treat it as the
		// failure it is.
		if ( array_intersect( $codes, array( 'plugin_update_fatal_error_rollback_successful', 'plugin_update_fatal_error_rollback_failed', 'plugin_update_fatal_error' ) ) ) {
			$status = 'fatal';
		}

		// New core files on an old database: wp-admin would only show the
		// "Database update required" screen, and the front end runs code
		// written for tables it does not have yet.
		if ( 'core' === $type && 'updated' === $status && ! TKAutopilot_Health::upgrade_database( $pass ) ) {
			$status = 'fatal';
			$reason = 'database_not_upgraded';
		}

		$out = array( 'status' => $status );
		if ( '' !== $reason ) {
			$out['reason'] = $reason;
		}
		if ( $codes ) {
			$out['codes'] = $codes;
		}
		if ( '' !== $error ) {
			$out['error'] = wp_strip_all_tags( $error );
		}
		return $out;
	}

	/**
	 * Filter callback that passes its first argument through and extends
	 * the freeze as a side effect.
	 *
	 * @param mixed $value Whatever the filter carries.
	 * @return mixed
	 */
	public static function keepalive( $value ) {
		TKAutopilot_Guard::extend_freeze( self::FREEZE_SECONDS );
		TKAutopilot_Runner::touch( self::FREEZE_SECONDS );
		return $value;
	}

	/**
	 * WordPress's updater came back without having done anything, and it
	 * does not say why. Its questions are asked again here, one at a time
	 * and in its order, to find the one that was answered with no - while
	 * the filters set by apply() are still in place.
	 *
	 * @param WP_Automatic_Updater $updater The updater.
	 * @param string               $type    Item type.
	 * @param object               $offer   The offer it was given.
	 * @return string Reason code; see TKAutopilot_Notifier::decline_text().
	 */
	private static function why_declined( $updater, $type, $offer ) {
		if ( $updater->is_disabled() ) {
			return 'updater_disabled';
		}

		switch ( $type ) {
			case 'core':
				$context = ABSPATH;
				break;
			case 'plugin':
				$context = WP_PLUGIN_DIR;
				break;
			case 'theme':
				$context = get_theme_root( isset( $offer->theme ) ? $offer->theme : '' );
				break;
			default:
				$context = WP_CONTENT_DIR;
		}

		$relaxed = 'core' === $type && isset( $offer->new_files ) && ! $offer->new_files;
		if ( 'direct' !== get_filesystem_method( array(), $context, $relaxed ) ) {
			return 'filesystem';
		}
		if ( $updater->is_vcs_checkout( $context ) ) {
			return 'vcs';
		}

		/** This filter is documented in wp-admin/includes/class-wp-automatic-updater.php */
		if ( ! apply_filters( 'auto_update_' . $type, true, $offer ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
			return 'filter';
		}

		if ( 'core' === $type ) {
			global $wpdb;
			if ( isset( $offer->php_version ) && version_compare( PHP_VERSION, $offer->php_version, '<' ) ) {
				return 'requirements';
			}
			if ( isset( $offer->mysql_version ) && ! empty( $wpdb->is_mysql ) && version_compare( $wpdb->db_version(), $offer->mysql_version, '<' ) ) {
				return 'requirements';
			}
			if ( get_option( 'core_updater.lock' ) ) {
				return 'locked';
			}
		} elseif ( ! empty( $offer->requires_php ) && version_compare( PHP_VERSION, $offer->requires_php, '<' ) ) {
			return 'requirements';
		}

		return 'unknown';
	}

	/**
	 * WordPress's update locks are options holding the time they were taken.
	 * A process that died while holding one leaves it behind, and WordPress
	 * then refuses to update for up to an hour. Release locks well past that.
	 */
	private static function release_stale_locks() {
		foreach ( array( 'core_updater.lock', 'auto_updater.lock' ) as $lock ) {
			$taken = (int) get_option( $lock );
			if ( $taken && $taken < time() - HOUR_IN_SECONDS ) {
				delete_option( $lock );
			}
		}
	}

	// ------------------------------------------------------------------
	// Ending abnormally.
	// ------------------------------------------------------------------

	/**
	 * A window job ended. If it ended any other way than through its own
	 * last step, the site may still be frozen with half-applied updates.
	 *
	 * @param object $job    Job.
	 * @param string $status New status.
	 */
	public static function on_job_finished( $job, $status ) {
		if ( ! $job || self::JOB_TYPE !== $job->type ) {
			return;
		}

		if ( TKAutopilot_Jobs::STATUS_FAILED === $status ) {
			self::abort_open_window( 'job_failed', (int) $job->id, (string) $job->message );
		}

		$chained = (int) TKAutopilot_State::get( 'retry_after_close', 0 );
		if ( $chained ) {
			$held_only = (bool) TKAutopilot_State::get( 'retry_held_only', 0 );
			TKAutopilot_State::delete( 'retry_after_close' );
			TKAutopilot_State::delete( 'retry_held_only' );
			$next = self::start( 'retry', '', $chained, $held_only );
			if ( $next ) {
				TKAutopilot_Runner::follow_with( $next );
			}
		}
	}

	public static function on_job_cancelled( $job ) {
		if ( $job && self::JOB_TYPE === $job->type ) {
			self::abort_open_window( 'cancelled', (int) $job->id );
		}
	}

	/**
	 * Remember that a run stopped before it was done, and what it was going
	 * to install. Without this, a site on which every run fails would look
	 * just like one with nothing left to update.
	 *
	 * Also called at must-use time, so it only touches the state table.
	 *
	 * @param string $message What stopped it.
	 * @param array  $state   State of the job, as far as it is known.
	 */
	private static function note_failure( $message, array $state ) {
		$names = array();
		foreach ( isset( $state['items'] ) ? (array) $state['items'] : array() as $item ) {
			$names[] = array(
				'name' => $item['name'],
				'type' => $item['type'],
				'to'   => $item['to'],
			);
		}
		TKAutopilot_State::set(
			self::FAILURE_KEY,
			array(
				'time'    => time(),
				'message' => (string) $message,
				'items'   => $names,
			)
		);
	}

	/**
	 * The last run, if it stopped before it was done.
	 *
	 * @return array{time:int, message:string, items:array}|null
	 */
	public static function last_failure() {
		$failure = TKAutopilot_State::get( self::FAILURE_KEY );
		return is_array( $failure ) && isset( $failure['time'] ) ? $failure : null;
	}

	/**
	 * Name of the system user this process runs as, or '' if PHP cannot tell.
	 */
	public static function process_user() {
		if ( ! function_exists( 'posix_geteuid' ) || ! function_exists( 'posix_getpwuid' ) ) {
			return '';
		}
		$user = posix_getpwuid( posix_geteuid() );
		return $user ? (string) $user['name'] : (string) posix_geteuid();
	}

	/**
	 * Put the site back and unfreeze it, whatever state the window was in.
	 *
	 * @param string $reason  Why.
	 * @param int    $job_id  Job, if known.
	 * @param string $message Last error.
	 */
	public static function abort_open_window( $reason, $job_id = 0, $message = '' ) {
		$freeze = TKAutopilot_Guard::read_freeze();
		$rp     = TKAutopilot_Restore_Point::current();

		if ( $freeze && $job_id && (int) $freeze['job'] !== $job_id ) {
			return; // Some other window's freeze.
		}

		if ( 'deactivated' !== $reason ) {
			$job = $job_id ? TKAutopilot_Jobs::get( $job_id ) : null;
			self::note_failure( $message, $job ? TKAutopilot_Jobs::decode( $job->state ) : array() );
		}

		if ( ! $freeze && ( ! $rp || 'rollback_incomplete' === $rp['status'] ) ) {
			// Nothing was touched yet - the window failed before the freeze -
			// but a window that keeps failing still means no updates.
			if ( 'job_failed' === $reason ) {
				self::record(
					TKAutopilot_State::LEVEL_ERROR,
					'window_failed',
					array( 'message' => $message ),
					true,
					'window_failed:' . md5( $message )
				);
			}
			return;
		}

		$outcome = $rp ? TKAutopilot_Restore_Point::rollback() : array(
			'ok'     => true,
			'errors' => array(),
		);
		if ( $outcome['ok'] ) {
			TKAutopilot_Restore_Point::discard();
		}
		TKAutopilot_Guard::clear_freeze();

		$open = self::open_job();
		if ( $open ) {
			TKAutopilot_Jobs::update(
				$open->id,
				array(
					'status'     => TKAutopilot_Jobs::STATUS_CANCELLED,
					'lock_token' => null,
				)
			);
		}

		self::record(
			$outcome['ok'] ? TKAutopilot_State::LEVEL_WARNING : TKAutopilot_State::LEVEL_ERROR,
			$outcome['ok'] ? 'aborted' : 'rollback_incomplete',
			array(
				'reason'  => $reason,
				'message' => $message,
				'errors'  => $outcome['errors'],
			),
			'deactivated' !== $reason
		);
	}

	/**
	 * Called by the guard, at must-use time, for a window that stopped
	 * making progress. Only code that works before plugins load is allowed
	 * here: no translations, no pluggable functions.
	 *
	 * @param array $freeze Freeze data.
	 * @return bool Whether the site is back to the restore point.
	 */
	public static function recover_expired( array $freeze ) {
		// Which update was the window busy with when it stopped? An update
		// that stops the process night after night would otherwise keep
		// every other update from ever being installed.
		$item = null;
		$job  = empty( $freeze['job'] ) ? null : TKAutopilot_Jobs::get( (int) $freeze['job'] );
		if ( $job ) {
			$state = TKAutopilot_Jobs::decode( $job->state );
			$index = isset( $state['index'] ) ? (int) $state['index'] : -1;
			$step  = isset( $state['step'] ) ? $state['step'] : '';
			$busy  = ( 'update' === $step && ! empty( $state['applying'] ) ) || 'check' === $step;
			if ( $busy && isset( $state['items'][ $index ] ) ) {
				$item = $state['items'][ $index ];
			}
		}

		$rp      = TKAutopilot_Restore_Point::current();
		$outcome = $rp ? TKAutopilot_Restore_Point::rollback() : array(
			'ok'     => true,
			'errors' => array(),
		);

		if ( $outcome['ok'] ) {
			TKAutopilot_Restore_Point::discard();
		}

		if ( $job ) {
			TKAutopilot_Jobs::update(
				(int) $job->id,
				array(
					'status'     => TKAutopilot_Jobs::STATUS_FAILED,
					'message'    => 'expired',
					'lock_token' => null,
				)
			);
		}

		self::note_failure( 'expired', $job ? TKAutopilot_Jobs::decode( $job->state ) : array() );

		$hold = null;
		$soon = false;
		if ( $outcome['ok'] ) {
			if ( $item && self::count_interruption( $item ) ) {
				$hold = self::hold( $item, array( 'update' => 'interrupted' ), false );
				// The rest need not wait for tomorrow now that it is out of the way.
				TKAutopilot_State::set( 'last_started', 0 );
			} else {
				// The first time, or no telling which update it was: the
				// run gets another go on the next tick.
				$soon = self::soft_fail();
			}
		}

		self::record(
			$outcome['ok'] ? TKAutopilot_State::LEVEL_WARNING : TKAutopilot_State::LEVEL_ERROR,
			$outcome['ok'] ? 'expired_rolled_back' : 'rollback_incomplete',
			array(
				'started'  => isset( $freeze['started'] ) ? (int) $freeze['started'] : 0,
				'errors'   => $outcome['errors'],
				'item'     => $item ? $item['name'] : '',
				'held'     => (bool) $hold,
				'attempt'  => $hold ? (int) $hold['attempts'] : 0,
				'retry_at' => $hold ? (int) $hold['retry_at'] : 0,
				'soon'     => $soon,
			),
			// Told once it is certain that the run will not simply succeed
			// an hour from now.
			! $outcome['ok'] || ( $hold ? $hold['notify'] : ! $soon ),
			( $outcome['ok'] && ! $hold ) ? 'expired' : ''
		);

		return $outcome['ok'];
	}

	// ------------------------------------------------------------------
	// Held items.
	// ------------------------------------------------------------------

	/**
	 * Items held back because their update broke the site. Keyed by item
	 * key; an item is skipped while the version on offer is the one held.
	 *
	 * @return array<string, array>
	 */
	public static function held() {
		$held = TKAutopilot_State::get( self::HELD_KEY, array() );
		return is_array( $held ) ? $held : array();
	}

	/**
	 * Updates that are on offer but could not be installed last time,
	 * without any harm to the site: a download that failed, or WordPress
	 * turning the update down. Kept so that the screen can say what is not
	 * up to date, and why.
	 *
	 * @return array<string, array{name:string, type:string, to:string, status:string, reason:string, error:string, since:int}>
	 */
	public static function failing() {
		$failing = TKAutopilot_State::get( self::FAILING_KEY, array() );
		return is_array( $failing ) ? $failing : array();
	}

	/**
	 * Put an update on hold, or back on hold after another failed try.
	 *
	 * The first failure in a window that held other updates as well earns
	 * one more try the same night, as soon as those others are in. Every
	 * other failure pushes the next try further out.
	 *
	 * @param array $item     Item.
	 * @param array $problems Health problems it caused.
	 * @param bool  $others   Whether other updates shared the window.
	 * @return array The hold, plus "notify": whether this is the moment to tell the administrator.
	 */
	private static function hold( array $item, array $problems, $others ) {
		$held = self::held();
		$key  = $item['key'];
		$now  = time();
		$prev = ( isset( $held[ $key ] ) && $held[ $key ]['to'] === $item['to'] ) ? $held[ $key ] : null;

		$attempts = $prev ? ( isset( $prev['attempts'] ) ? (int) $prev['attempts'] : 1 ) + 1 : 1;
		$retry_at = ( 1 === $attempts && $others ) ? $now : $now + self::retry_delay( $attempts );
		$told     = $prev && ! empty( $prev['notified'] );
		$notify   = $retry_at > $now && ! $told;

		$held[ $key ] = array(
			'name'     => $item['name'],
			'type'     => $item['type'],
			'from'     => $item['from'],
			'to'       => $item['to'],
			'since'    => $prev ? (int) $prev['since'] : $now,
			'problems' => $problems,
			'attempts' => $attempts,
			'retry_at' => $retry_at,
			'notified' => $told || $notify,
		);
		TKAutopilot_State::set( self::HELD_KEY, $held );

		return $held[ $key ] + array( 'notify' => $notify );
	}

	/**
	 * How long a held update waits for its next try: a week, a week, two
	 * weeks, then four. Often enough to notice that whatever stood in its
	 * way has gone; rarely enough that a version which is simply broken
	 * does not cost the site a maintenance page every night.
	 *
	 * @param int $attempts Tries so far, the failed one included.
	 */
	private static function retry_delay( $attempts ) {
		if ( $attempts <= 2 ) {
			return WEEK_IN_SECONDS;
		}
		return ( 3 === $attempts ? 2 : 4 ) * WEEK_IN_SECONDS;
	}

	/**
	 * When a held update is next tried.
	 *
	 * @param array $hold Entry from held().
	 * @return int Unix time.
	 */
	public static function retry_time( array $hold ) {
		if ( isset( $hold['retry_at'] ) ) {
			return (int) $hold['retry_at'];
		}
		// Held by a version of this plugin that kept no schedule.
		return ( isset( $hold['since'] ) ? (int) $hold['since'] : 0 ) + WEEK_IN_SECONDS;
	}

	/**
	 * @param array $hold Entry from held().
	 */
	public static function retry_due( array $hold ) {
		return time() >= self::retry_time( $hold );
	}

	/**
	 * How many held updates are due for another try.
	 */
	private static function due_retries() {
		$due = 0;
		foreach ( self::held() as $hold ) {
			if ( self::retry_due( $hold ) ) {
				++$due;
			}
		}
		return $due;
	}

	/**
	 * Forget holds that no longer hold anything back: the update was
	 * installed by hand, was withdrawn, or has been replaced by a newer
	 * version (which is tried as the fresh update it is).
	 *
	 * @param array<string,string> $offered Key => version on offer, from TKAutopilot_Pending::collect().
	 */
	private static function prune_held( array $offered ) {
		$held    = self::held();
		$changed = false;
		foreach ( $held as $key => $hold ) {
			if ( ! isset( $offered[ $key ] ) || $offered[ $key ] !== $hold['to'] ) {
				unset( $held[ $key ] );
				$changed = true;
			}
		}
		if ( $changed ) {
			TKAutopilot_State::set( self::HELD_KEY, $held );
		}

		// The same goes for what merely failed to install.
		$failing = self::failing();
		$kept    = array_intersect_key( $failing, $offered );
		if ( $kept !== $failing ) {
			TKAutopilot_State::set( self::FAILING_KEY, $kept );
		}
	}

	/**
	 * Count a run that stopped while this update was being applied or
	 * checked.
	 *
	 * @param array $item Item.
	 * @return bool Whether it has now happened often enough to hold the update.
	 */
	private static function count_interruption( array $item ) {
		$cut = (array) TKAutopilot_State::get( 'interrupt_streak', array() );
		$n   = ( isset( $cut[ $item['key'] ] ) ? (int) $cut[ $item['key'] ] : 0 ) + 1;

		// Once held, stay one short of the limit: if the next try is cut
		// short as well, it goes straight back on hold.
		$cut[ $item['key'] ] = min( $n, self::INTERRUPT_LIMIT - 1 );
		TKAutopilot_State::set( 'interrupt_streak', $cut );

		return $n >= self::INTERRUPT_LIMIT;
	}

	/**
	 * Let a held item be tried again.
	 *
	 * @param string $key Item key.
	 */
	public static function release_hold( $key ) {
		$held = self::held();
		if ( isset( $held[ $key ] ) ) {
			unset( $held[ $key ] );
			TKAutopilot_State::set( self::HELD_KEY, $held );
		}
	}

	// ------------------------------------------------------------------
	// Recording.
	// ------------------------------------------------------------------

	/**
	 * Log an event and, if it is a problem, queue an email about it.
	 *
	 * @param string $level    Log level.
	 * @param string $event    Event code.
	 * @param array  $context  Details.
	 * @param bool   $notify   Whether to email.
	 * @param string $throttle Key under which repeats are suppressed for a week; '' never suppresses.
	 */
	private static function record( $level, $event, array $context, $notify, $throttle = '' ) {
		TKAutopilot_State::log( $level, $event, '', $context );

		if ( ! $notify ) {
			return;
		}

		if ( '' !== $throttle ) {
			$sent = (array) TKAutopilot_State::get( 'throttle', array() );
			if ( isset( $sent[ $throttle ] ) && $sent[ $throttle ] > time() - WEEK_IN_SECONDS ) {
				return;
			}
			$sent[ $throttle ] = time();
			TKAutopilot_State::set( 'throttle', $sent );
		}

		$outbox   = (array) TKAutopilot_State::get( self::OUTBOX_KEY, array() );
		$outbox[] = array(
			'event'   => $event,
			'level'   => $level,
			'context' => $context,
			'time'    => time(),
		);
		TKAutopilot_State::set( self::OUTBOX_KEY, $outbox );
	}

	/**
	 * @param array $items Items.
	 * @return string[]
	 */
	private static function item_names( array $items ) {
		return wp_list_pluck( $items, 'name' );
	}
}
