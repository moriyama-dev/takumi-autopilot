<?php
/**
 * Chunked job execution.
 *
 * Updates are normally started by WP-Cron, inside an ordinary HTTP request, so
 * long work has to survive being chopped into whatever fraction of it fits
 * inside one request. A worker takes the job, runs chunks until it is nearly
 * out of time, saves its cursor, and asks someone else to carry on.
 *
 * Three things can be that someone else, in descending order of preference:
 *
 *   1. A loopback request the worker fires at itself before it exits. The
 *      worker waits to see the job taken up, asks again if it is not, and
 *      carries on itself if nobody ever answers: a hand-over that got lost
 *      must not leave the site waiting behind a maintenance page.
 *   2. The admin screen polling for progress, which advances the job as a
 *      side effect.
 *   3. A WP-Cron watchdog, for jobs whose worker died without handing over.
 *
 * @package TakumiAutopilot
 */

defined( 'ABSPATH' ) || exit;

/**
 * Thrown by a handler when retrying cannot help.
 *
 * An ordinary exception means "this attempt failed"; the runner retries and
 * only gives up at the attempt cap. Some failures are known-final - a row
 * count that does not add up, a destination that vanished - and burning five
 * attempts on them just delays the report.
 */
class TKAutopilot_Job_Fatal extends RuntimeException {}

class TKAutopilot_Runner {

	const LOOPBACK_ACTION = TKAutopilot_Runner_Names::LOOPBACK_ACTION;
	const POLL_ACTION     = TKAutopilot_Runner_Names::POLL_ACTION;
	const WATCHDOG_HOOK   = 'tkautopilot_watchdog_event';
	const OPTION_LOOPBACK = 'tkautopilot_loopback_ok';

	/** Fallback budget when the host reports no execution limit. */
	const DEFAULT_BUDGET = 20.0;

	/** Fraction of the host's limit we are willing to spend. */
	const BUDGET_FRACTION = 0.6;

	/** How often a hand-over is offered before the worker carries on itself. */
	const HANDOVER_TRIES = 3;

	/** Seconds to wait for each offer to be taken up. */
	const HANDOVER_WAIT = 4.0;

	/**
	 * The job this process is working on right now, for touch().
	 *
	 * @var array{id:int, token:string}|null
	 */
	private static $current = null;

	/**
	 * Whether continuation has to stay inside this process.
	 *
	 * WP-CLI drives a job by calling run() in a loop, so the loopback request
	 * dispatch() would fire has nobody waiting for it: a second worker would
	 * either race this loop for the claim, or - on a host whose PHP cannot
	 * reach the site's own URL from the command line - cost a timeout on every
	 * hand-over. The command sets this and takes responsibility for calling
	 * run() until the job is finished.
	 *
	 * @var bool
	 */
	private static $inline = false;

	/**
	 * @param bool $on Whether this process will drive the job itself.
	 */
	public static function set_inline( $on ) {
		self::$inline = (bool) $on;
	}

	/**
	 * How many run() calls this process is inside of.
	 *
	 * @var int
	 */
	private static $depth = 0;

	/**
	 * A job created by the one that has just ended, for run() to see through.
	 *
	 * @var int
	 */
	private static $follow_up = 0;

	/**
	 * Whether an offer to hand over went unanswered in this process. Once
	 * that has happened there is no point in waiting for the next one.
	 *
	 * @var bool
	 */
	private static $alone = false;

	/**
	 * Name the job that continues where the one ending now leaves off.
	 *
	 * Called from a "job finished" hook. Inside run() the new job is handed
	 * over like any other continuation - offered, and worked on here if the
	 * offer is not taken. Anywhere else all that can be done is to ask for
	 * it; the scheduler's next tick picks it up if that request is lost.
	 *
	 * @param int $job_id Job id.
	 */
	public static function follow_with( $job_id ) {
		if ( self::$depth > 0 && ! self::$inline ) {
			self::$follow_up = (int) $job_id;
			return;
		}
		self::dispatch( $job_id );
	}

	public static function init() {
		// Loopback continuation. Unauthenticated by necessity: the request
		// carries no cookies. See verify_request() for what stands in for a
		// nonce here.
		add_action( 'wp_ajax_nopriv_' . self::LOOPBACK_ACTION, array( __CLASS__, 'handle_loopback' ) );
		add_action( 'wp_ajax_' . self::LOOPBACK_ACTION, array( __CLASS__, 'handle_loopback' ) );

		// Progress polling from the admin screen, which also drives the job.
		add_action( 'wp_ajax_' . self::POLL_ACTION, array( __CLASS__, 'handle_poll' ) );

		add_action( self::WATCHDOG_HOOK, array( __CLASS__, 'watchdog' ) );
	}

	/**
	 * Registered chunk handlers, keyed by job type.
	 *
	 * A handler receives the saved state and the job payload and returns
	 * array{state:array, processed:int, done:bool}. Throwing is a legitimate
	 * way to report failure; the runner counts attempts and gives up rather
	 * than retrying for ever.
	 */
	public static function handlers() {
		return apply_filters(
			'tkautopilot_job_handlers',
			array()
		);
	}

	/**
	 * How long this request may spend before handing over.
	 *
	 * Twenty seconds hard-coded is wrong in both directions: it overruns a
	 * host capped at 10 seconds, and wastes three quarters of a host that
	 * allows 300. Spend a fraction of whatever the host actually permits, and
	 * only fall back to a fixed number when the host claims no limit at all.
	 */
	public static function budget() {
		$limit = (int) ini_get( 'max_execution_time' );

		if ( $limit <= 0 ) {
			/** This filter is documented below. */
			return (float) apply_filters( 'tkautopilot_job_budget', self::DEFAULT_BUDGET ); // 0 or -1 means unlimited.
		}

		/**
		 * Filters how long one request may spend advancing a job.
		 *
		 * @param float $budget Seconds.
		 */
		return (float) apply_filters( 'tkautopilot_job_budget', max( 5.0, $limit * self::BUDGET_FRACTION ) );
	}

	/**
	 * Advance a job for as long as this request can afford, then see to it
	 * that somebody carries on.
	 *
	 * @param int  $job_id Job id.
	 * @param bool $drive  Whether this request is responsible for the job
	 *                     getting to its end. The admin screen's poll passes
	 *                     false: the browser asks again by itself.
	 * @return array{status:string, processed:int, total:int, message:string}
	 */
	public static function run( $job_id, $drive = true ) {
		++self::$depth;
		try {
			return self::drive( $job_id, $drive );
		} finally {
			--self::$depth;
		}
	}

	/**
	 * @param int  $job_id Job id.
	 * @param bool $drive  See run().
	 * @return array Snapshot of the job run() was called for.
	 */
	private static function drive( $job_id, $drive ) {
		$asked = $job_id;

		while ( true ) {
			self::$follow_up = 0;
			$out             = self::work( $job_id );

			if ( self::$inline ) {
				return $out['snapshot'];
			}

			if ( ! $out['handover'] ) {
				if ( ! self::$follow_up ) {
					return self::snapshot( TKAutopilot_Jobs::get( $asked ) );
				}
				// The job ended and left a successor, which needs a worker
				// just as an unfinished job does.
				$job_id = self::$follow_up;
			}

			if ( ! $drive ) {
				self::dispatch( $job_id );
				return self::snapshot( TKAutopilot_Jobs::get( $asked ) );
			}

			if ( self::hand_over( $job_id ) ) {
				return self::snapshot( TKAutopilot_Jobs::get( $asked ) );
			}

			// Nobody took the job. This process is still alive, so it is the
			// best worker the job has; go round again.
		}
	}

	/**
	 * Offer the job to another request and wait until it is taken.
	 *
	 * A loopback request is fired and forgotten, so nothing tells the sender
	 * whether it arrived. The job row does: a worker that takes the job
	 * claims it. If no claim appears the offer is repeated, and after the
	 * last one the caller is told to carry on by itself.
	 *
	 * @param int $job_id Job id.
	 * @return bool Whether another worker has the job (or the job has ended).
	 */
	private static function hand_over( $job_id ) {
		$job = TKAutopilot_Jobs::get( $job_id );
		if ( ! TKAutopilot_Jobs::is_open( $job ) ) {
			return true;
		}
		$processed = (int) $job->processed;
		$handovers = (int) $job->handovers;

		if ( self::$alone ) {
			return false;
		}

		for ( $try = 0; $try < self::HANDOVER_TRIES; $try++ ) {
			self::dispatch( $job_id );

			$until = microtime( true ) + self::HANDOVER_WAIT;
			do {
				if ( TKAutopilot_Jobs::picked_up( $job_id, $processed, $handovers ) ) {
					return true;
				}
				usleep( 250000 );
			} while ( microtime( true ) < $until );
		}

		// An offer that is still on its way must not start a second worker
		// next to this one. A new secret makes every earlier offer void.
		TKAutopilot_Jobs::rotate_secret( $job_id );
		update_option( self::OPTION_LOOPBACK, 0, false );
		self::$alone = true;

		return false;
	}

	/**
	 * Keep this process's claim on its job alive from inside a long step.
	 *
	 * @param int $ahead Seconds the claim should stay valid without another call.
	 */
	public static function touch( $ahead = 0 ) {
		if ( self::$current ) {
			TKAutopilot_Jobs::heartbeat( self::$current['id'], self::$current['token'], $ahead );
		}
	}

	/**
	 * One pick-up: claim the job, run chunks until out of time, release it.
	 *
	 * @param int $job_id Job id.
	 * @return array{snapshot:array, handover:bool} "handover" is true when the
	 *                                              job is still open and
	 *                                              somebody has to carry on.
	 */
	private static function work( $job_id ) {
		$stop = function ( $job ) {
			return array(
				'snapshot' => self::snapshot( $job ),
				'handover' => false,
			);
		};

		$job = TKAutopilot_Jobs::get( $job_id );
		if ( ! TKAutopilot_Jobs::is_open( $job ) ) {
			return $stop( $job );
		}

		$token = TKAutopilot_Jobs::claim( $job_id );
		if ( ! $token ) {
			// Someone else holds a live claim. Not an error: the job is moving.
			return $stop( TKAutopilot_Jobs::get( $job_id ) );
		}

		$handlers = self::handlers();
		$job      = TKAutopilot_Jobs::get( $job_id );

		if ( ! isset( $handlers[ $job->type ] ) ) {
			TKAutopilot_Jobs::finish( $job_id, TKAutopilot_Jobs::STATUS_FAILED, __( 'No handler is registered for this job type.', 'takumi-autopilot' ) );
			return $stop( TKAutopilot_Jobs::get( $job_id ) );
		}

		if ( ! self::count_attempt( $job ) ) {
			return $stop( TKAutopilot_Jobs::get( $job_id ) );
		}

		$state     = TKAutopilot_Jobs::decode( $job->state );
		$payload   = TKAutopilot_Jobs::decode( $job->payload );
		$handler   = $handlers[ $job->type ];
		$started   = microtime( true );
		$budget    = self::budget();
		$done      = false;
		$processed = (int) $job->processed;

		// Best effort; the time-based hand-over is what we actually rely on.
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.PHP.NoSilencedErrors.Discouraged, Generic.PHP.NoSilencedErrors
		}
		ignore_user_abort( true );

		// A do-while, not a while: the budget must never be able to stop the
		// first chunk. Testing it up front means a host that is already out of
		// time hands the job straight back, and the job advances no further on
		// every attempt until the watchdog gives up on it.
		do {
			// Cancellation must take effect between chunks, not only at the
			// start of a request.
			$current = TKAutopilot_Jobs::get( $job_id );
			if ( ! TKAutopilot_Jobs::is_open( $current ) ) {
				TKAutopilot_Jobs::release( $job_id, $token );
				return $stop( $current );
			}

			self::$current = array(
				'id'    => (int) $job_id,
				'token' => $token,
			);

			try {
				$result = call_user_func( $handler, $state, $payload, $job_id );
			} catch ( TKAutopilot_Job_Fatal $e ) {
				// Known-final. Do not spend the attempt budget on it.
				self::$current = null;
				TKAutopilot_Jobs::release( $job_id, $token );
				TKAutopilot_Jobs::finish( $job_id, TKAutopilot_Jobs::STATUS_FAILED, $e->getMessage() );
				return $stop( TKAutopilot_Jobs::get( $job_id ) );
			} catch ( Throwable $e ) {
				// Let the attempt counter decide when to stop.
				self::$current = null;
				TKAutopilot_Jobs::release( $job_id, $token );
				TKAutopilot_Jobs::update( $job_id, array( 'message' => $e->getMessage() ) );
				return array(
					'snapshot' => self::snapshot( TKAutopilot_Jobs::get( $job_id ) ),
					'handover' => true,
				);
			}

			self::$current = null;

			$state      = isset( $result['state'] ) && is_array( $result['state'] ) ? $result['state'] : array();
			$processed += isset( $result['processed'] ) ? (int) $result['processed'] : 0;
			$done       = ! empty( $result['done'] );

			// A handler only learns the real size of the work once it starts.
			if ( isset( $result['total'] ) ) {
				TKAutopilot_Jobs::update( $job_id, array( 'total' => (int) $result['total'] ) );
			}

			TKAutopilot_Jobs::set_state( $job_id, $state, $processed );

			if ( ! TKAutopilot_Jobs::heartbeat( $job_id, $token ) ) {
				// The claim was stolen; stop touching the job.
				return $stop( TKAutopilot_Jobs::get( $job_id ) );
			}

			if ( $done ) {
				break;
			}
		} while ( microtime( true ) - $started < $budget );

		if ( $done ) {
			TKAutopilot_Jobs::finish( $job_id, TKAutopilot_Jobs::STATUS_COMPLETE );
			return $stop( TKAutopilot_Jobs::get( $job_id ) );
		}

		// Out of time rather than out of work. Record the hand-over: it is the
		// only evidence afterwards that the job really was split across
		// requests, and it is what a support conversation about a slow host
		// will want to see.
		TKAutopilot_Jobs::update( $job_id, array( 'handovers' => (int) $job->handovers + 1 ) );
		TKAutopilot_Jobs::release( $job_id, $token );

		return array(
			'snapshot' => self::snapshot( TKAutopilot_Jobs::get( $job_id ) ),
			'handover' => true,
		);
	}

	/**
	 * Count this pick-up against the job, and fail it if it keeps dying in
	 * the same place.
	 *
	 * The counter is keyed on the cursor rather than incremented blindly: a
	 * long job legitimately resumes hundreds of times, and capping that would
	 * stop honest work. What must not be allowed is resuming from the same
	 * position for ever, which is what a chunk that fatals deterministically
	 * looks like.
	 *
	 * The increment is written before the chunk runs, so it survives a fatal
	 * error that takes the whole process with it.
	 *
	 * @return bool False when the job has been failed and must not run.
	 */
	private static function count_attempt( $job ) {
		$cursor = hash( 'sha256', (string) $job->state );

		if ( hash_equals( (string) $job->attempt_cursor, $cursor ) ) {
			$attempts = (int) $job->attempts + 1;
		} else {
			$attempts = 1;
		}

		if ( $attempts > TKAutopilot_Jobs::MAX_ATTEMPTS ) {
			TKAutopilot_Jobs::finish(
				$job->id,
				TKAutopilot_Jobs::STATUS_FAILED,
				sprintf(
					/* translators: 1: number of attempts, 2: last error message */
					__( 'Stopped after %1$d attempts at the same point. Last error: %2$s', 'takumi-autopilot' ),
					TKAutopilot_Jobs::MAX_ATTEMPTS,
					$job->message ? $job->message : __( 'the process ended without reporting one.', 'takumi-autopilot' )
				)
			);
			return false;
		}

		TKAutopilot_Jobs::update(
			$job->id,
			array(
				'attempts'       => $attempts,
				'attempt_cursor' => $cursor,
			)
		);

		return true;
	}

	/**
	 * Ask the site to continue the job in a separate request.
	 *
	 * Fire and forget: the response is irrelevant, only that the request left.
	 * A fresh secret is minted for each dispatch so a token seen once cannot
	 * be replayed later.
	 */
	public static function dispatch( $job_id ) {
		if ( self::$inline ) {
			return false;
		}

		$job = TKAutopilot_Jobs::get( $job_id );
		if ( ! TKAutopilot_Jobs::is_open( $job ) ) {
			return false;
		}

		$secret = TKAutopilot_Jobs::rotate_secret( $job_id );

		$response = wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			array(
				'timeout'   => 0.01,
				'blocking'  => false,
				'sslverify' => false,
				'body'      => array(
					'action' => self::LOOPBACK_ACTION,
					'job'    => (int) $job_id,
					'secret' => $secret,
				),
			)
		);

		$ok = ! is_wp_error( $response );
		update_option( self::OPTION_LOOPBACK, $ok ? 1 : 0, false );

		return $ok;
	}

	/**
	 * The unauthenticated continuation endpoint.
	 *
	 * A loopback request carries no cookies, so there is no logged-in user, no
	 * nonce and nothing for current_user_can() to answer. What replaces them:
	 *
	 *   - the caller must present the job's current secret, which is compared
	 *     with hash_equals() against a stored hash and rotated on every
	 *     dispatch;
	 *   - the endpoint can only advance a job that already exists. It has no
	 *     path that creates one, so an attacker who somehow guessed a secret
	 *     gains the ability to make the site do work it had already decided
	 *     to do;
	 *   - anything unknown, finished or cancelled is a silent no-op, so the
	 *     endpoint cannot be used to probe which job ids exist.
	 */
	public static function handle_loopback() {
		$job_id = isset( $_POST['job'] ) ? absint( $_POST['job'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$secret = isset( $_POST['secret'] ) ? sanitize_text_field( wp_unslash( $_POST['secret'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		if ( ! $job_id || '' === $secret ) {
			wp_die( '', '', array( 'response' => 200 ) );
		}

		$job = TKAutopilot_Jobs::get( $job_id );

		// Same silent exit for "no such job", "already finished", "cancelled"
		// and "wrong secret". Nothing here distinguishes them to the caller.
		if ( ! TKAutopilot_Jobs::is_open( $job ) || ! TKAutopilot_Jobs::secret_matches( $job, $secret ) ) {
			wp_die( '', '', array( 'response' => 200 ) );
		}

		self::let_caller_go();
		self::run( $job_id );
		wp_die( '', '', array( 'response' => 200 ) );
	}

	/**
	 * End the HTTP response now and keep working.
	 *
	 * Whoever sent a continuation request is not interested in the answer,
	 * only in getting on with its own work, and wp-cron.php lets its caller
	 * go the same way.
	 */
	public static function let_caller_go() {
		ignore_user_abort( true );

		if ( ! headers_sent() ) {
			nocache_headers();
		}

		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		}
	}

	/**
	 * Progress polling for the admin screen.
	 *
	 * Advancing the job here is the point, not a side effect: on a host where
	 * loopback requests are blocked this is the only thing moving it forward.
	 */
	public static function handle_poll() {
		check_ajax_referer( 'tkautopilot_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do that.', 'takumi-autopilot' ) ) );
		}

		$job_id = isset( $_POST['job'] ) ? absint( $_POST['job'] ) : 0;
		if ( ! $job_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid job.', 'takumi-autopilot' ) ) );
		}

		wp_send_json_success( self::run( $job_id, false ) );
	}

	/**
	 * Carry on with jobs whose worker never came back.
	 *
	 * The watchdog runs inside a request of its own (WP-Cron, or the
	 * scheduler's catch-up), so it can do the work itself rather than ask
	 * for yet another request that may get lost the same way.
	 */
	public static function watchdog() {
		foreach ( TKAutopilot_Jobs::stalled() as $job ) {
			self::run( $job->id );
		}
	}

	public static function schedule_watchdog() {
		if ( ! wp_next_scheduled( self::WATCHDOG_HOOK ) ) {
			wp_schedule_event( time() + 300, 'tkautopilot_five_minutes', self::WATCHDOG_HOOK );
		}
	}

	public static function clear_watchdog() {
		wp_clear_scheduled_hook( self::WATCHDOG_HOOK );
	}

	public static function snapshot( $job ) {
		if ( ! $job ) {
			return array(
				'status'    => 'missing',
				'processed' => 0,
				'total'     => 0,
				'percent'   => 0,
				'message'   => '',
			);
		}

		$total = (int) $job->total;

		return array(
			'id'        => (int) $job->id,
			'status'    => $job->status,
			'processed' => (int) $job->processed,
			'total'     => $total,
			'percent'   => $total > 0 ? min( 100, (int) round( ( $job->processed / $total ) * 100 ) ) : 0,
			'attempts'  => (int) $job->attempts,
			'handovers' => (int) $job->handovers,
			'message'   => (string) $job->message,
		);
	}
}
