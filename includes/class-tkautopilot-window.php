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
	const MAX_CHAINED = 3;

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
	 * @return int|false Job id.
	 */
	public static function start( $trigger, $owner_hash = '', $chained = 0 ) {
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
			),
			1
		);

		TKAutopilot_State::set( 'last_started', time() );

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
				return self::step_update( $state );
			case 'check':
				return self::step_check( $state );
			case 'rollback':
				return self::step_rollback( $state, $payload );
			case 'finish':
				return self::step_finish( $state );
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

		TKAutopilot_Pending::refresh();
		$pending = TKAutopilot_Pending::collect();

		$state['skipped'] = $pending['skipped'];
		$state['items']   = $pending['items'];
		$state['results'] = array();
		$state['index']   = 0;

		TKAutopilot_State::set( 'last_checked', time() );
		TKAutopilot_State::set( 'last_skipped', $pending['skipped'] );

		if ( ! $state['items'] ) {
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
			TKAutopilot_State::set(
				'last_gate',
				array(
					'ok'       => false,
					'unhealthy' => $problems,
					'time'     => time(),
				)
			);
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

	private static function step_update( array $state ) {
		$index = (int) $state['index'];
		if ( $index >= count( $state['items'] ) ) {
			return self::next( $state, 'finish' );
		}

		$item   = $state['items'][ $index ];
		$result = self::apply( $item, $state['pass'] );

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

		$culprit = $state['culprit'];
		self::hold( $culprit, $state['problems'] );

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

		if ( $outcome['ok'] ) {
			TKAutopilot_Restore_Point::discard();
		}
		TKAutopilot_Guard::clear_freeze();

		$chained = isset( $payload['chained'] ) ? (int) $payload['chained'] : 0;
		$again   = $outcome['ok'] && $healthy && ( $reverted || $untried ) && $chained + 1 < self::MAX_CHAINED;

		self::record(
			$outcome['ok'] && $healthy ? TKAutopilot_State::LEVEL_WARNING : TKAutopilot_State::LEVEL_ERROR,
			$outcome['ok'] ? 'rolled_back' : 'rollback_incomplete',
			array(
				'culprit'       => $culprit,
				'problems'      => $state['problems'],
				'probe'         => $state['probe'],
				'reverted'      => $reverted,
				'untried'       => $untried,
				'errors'        => $outcome['errors'],
				'healthy_after' => $healthy,
				'retrying'      => $again,
				'result'        => isset( $state['results'][ $culprit['key'] ] ) ? $state['results'][ $culprit['key'] ] : null,
			),
			true
		);

		if ( $again ) {
			// This job is still open, and only one window may be. The next
			// one is started once this one is closed; see on_job_finished().
			TKAutopilot_State::set( 'retry_after_close', $chained + 1 );
		}

		return self::next( $state, 'rollback', true );
	}

	private static function step_finish( array $state ) {
		TKAutopilot_Restore_Point::discard();
		TKAutopilot_Guard::clear_freeze();

		$updated = array();
		$errors  = array();
		foreach ( $state['items'] as $item ) {
			$result = isset( $state['results'][ $item['key'] ] ) ? $state['results'][ $item['key'] ] : null;
			if ( $result && 'updated' === $result['status'] ) {
				$updated[] = array(
					'name' => $item['name'],
					'from' => $item['from'],
					'to'   => $item['to'],
				);
				self::release_hold( $item['key'] );
			} elseif ( $result ) {
				$errors[] = array(
					'name'   => $item['name'],
					'status' => $result['status'],
					'error'  => isset( $result['error'] ) ? $result['error'] : '',
				);
			}
		}

		TKAutopilot_State::set( 'last_success', time() );
		self::record( TKAutopilot_State::LEVEL_INFO, 'window_complete', array( 'updated' => $updated ), false );

		// An update that failed without breaking anything (a download that
		// timed out, say) is retried tomorrow. Only a repeat is worth an email.
		foreach ( $errors as $error ) {
			$streak = (array) TKAutopilot_State::get( 'error_streak', array() );
			$key    = md5( $error['name'] );
			$streak[ $key ] = isset( $streak[ $key ] ) ? $streak[ $key ] + 1 : 1;
			TKAutopilot_State::set( 'error_streak', $streak );
			self::record(
				TKAutopilot_State::LEVEL_WARNING,
				'item_failed',
				$error,
				$streak[ $key ] >= 3,
				'item_failed:' . $key
			);
		}

		return self::next( $state, 'finish', true );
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

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.PHP.NoSilencedErrors.Discouraged -- Not allowed on every host.
		}

		$updater    = new WP_Automatic_Updater();
		$codes      = array();
		$error      = '';
		$was_active = 'plugin' === $type && is_plugin_active( $item['id'] );

		try {
			if ( 'translation' === $type ) {
				$ok = true;
				foreach ( $offer as $translation ) {
					$result = $updater->update( 'translation', $translation );
					if ( is_wp_error( $result ) ) {
						$ok      = false;
						$codes[] = $result->get_error_code();
						$error   = $result->get_error_message();
					}
				}
				$status = $ok ? 'updated' : 'error';
			} else {
				$result = $updater->update( $type, $offer );
				if ( is_wp_error( $result ) ) {
					$status = 'error';
					$codes  = $result->get_error_codes();
					$error  = implode( ' ', $result->get_error_messages() );
				} elseif ( false === $result || null === $result ) {
					$status = 'not_applied';
				} else {
					$status = 'updated';
				}
			}
		} finally {
			foreach ( $filters as $hook => $callback ) {
				remove_filter( $hook, $callback, PHP_INT_MAX );
			}
			remove_filter( 'update_feedback', $keepalive );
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
		$reason = '';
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
		return $value;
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
			TKAutopilot_State::delete( 'retry_after_close' );
			$next = self::start( 'retry', '', $chained );
			if ( $next ) {
				TKAutopilot_Runner::dispatch( $next );
			}
		}
	}

	public static function on_job_cancelled( $job ) {
		if ( $job && self::JOB_TYPE === $job->type ) {
			self::abort_open_window( 'cancelled', (int) $job->id );
		}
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
		$rp      = TKAutopilot_Restore_Point::current();
		$outcome = $rp ? TKAutopilot_Restore_Point::rollback() : array(
			'ok'     => true,
			'errors' => array(),
		);

		if ( $outcome['ok'] ) {
			TKAutopilot_Restore_Point::discard();
		}

		if ( ! empty( $freeze['job'] ) ) {
			TKAutopilot_Jobs::update(
				(int) $freeze['job'],
				array(
					'status'     => TKAutopilot_Jobs::STATUS_FAILED,
					'message'    => 'expired',
					'lock_token' => null,
				)
			);
		}

		self::record(
			$outcome['ok'] ? TKAutopilot_State::LEVEL_WARNING : TKAutopilot_State::LEVEL_ERROR,
			$outcome['ok'] ? 'expired_rolled_back' : 'rollback_incomplete',
			array(
				'started' => isset( $freeze['started'] ) ? (int) $freeze['started'] : 0,
				'errors'  => $outcome['errors'],
			),
			true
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
	 * @param array $item     Item.
	 * @param array $problems Health problems it caused.
	 */
	private static function hold( array $item, array $problems ) {
		$held                 = self::held();
		$held[ $item['key'] ] = array(
			'name'     => $item['name'],
			'type'     => $item['type'],
			'from'     => $item['from'],
			'to'       => $item['to'],
			'since'    => time(),
			'problems' => $problems,
		);
		TKAutopilot_State::set( self::HELD_KEY, $held );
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
