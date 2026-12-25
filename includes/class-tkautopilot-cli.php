<?php
/**
 * WP-CLI commands.
 *
 * Running updates from the server's own cron through WP-CLI is the most
 * reliable way to use this plugin: no request time limit, and no
 * dependence on the site being visited for WP-Cron to fire.
 *
 *     wp takumi-autopilot run
 *
 * @package TakumiAutopilot
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_CLI' ) ) {
	return;
}

/**
 * Update WordPress core, plugins, themes and translations, with a restore
 * point and an automatic rollback.
 */
class TKAutopilot_CLI {

	/**
	 * Run an update window now and wait for it to finish.
	 *
	 * Rolled-back updates are held, and the rest is applied again in a new
	 * window, exactly as in a scheduled run. Exits with status 1 if anything
	 * had to be rolled back or could not run.
	 *
	 * ## EXAMPLES
	 *
	 *     wp takumi-autopilot run
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function run( $args, $assoc_args ) {
		TKAutopilot_Runner::set_inline( true );

		// A site updated from the server's cron with this command may never
		// see the hourly tick. That is not a scheduler that has stopped, and
		// must not be reported as one.
		update_option( TKAutopilot_Scheduler::OPTION_LAST_TICK, time(), true );

		$open = TKAutopilot_Window::open_job();
		$job  = $open ? (int) $open->id : TKAutopilot_Window::start( 'cli' );
		if ( ! $job ) {
			WP_CLI::error( 'Could not start an update window.' );
		}

		$since   = $this->last_log_id();
		$current = $job;
		while ( $current ) {
			$snap = TKAutopilot_Runner::run( $current );
			if ( in_array( $snap['status'], array( 'pending', 'running' ), true ) ) {
				continue;
			}
			// A rollback queues a fresh window for the remaining updates.
			$next    = TKAutopilot_Window::open_job();
			$current = $next ? (int) $next->id : 0;
		}

		TKAutopilot_Notifier::flush();

		$problem = false;
		foreach ( array_reverse( TKAutopilot_State::recent_logs( 50 ) ) as $row ) {
			if ( (int) $row->id <= $since ) {
				continue;
			}
			$text = TKAutopilot_Notifier::describe( $row->event, TKAutopilot_Jobs::decode( $row->context ) );
			$line = $text['title'] . ( $text['lines'] ? ': ' . implode( ' ', array_filter( $text['lines'], 'strlen' ) ) : '' );
			if ( 'info' === $row->level ) {
				WP_CLI::log( $line );
			} else {
				// An update that waits for a person is told about once and
				// is no fault of this run.
				$problem = $problem || 'needs_you' !== $row->event;
				WP_CLI::warning( $line );
			}
		}

		if ( $problem ) {
			WP_CLI::halt( 1 );
		}
		WP_CLI::success( 'Done.' );
	}

	/**
	 * Show what would be updated and run the safety checks, without
	 * changing anything.
	 *
	 * @subcommand check
	 */
	public function check() {
		$refresh = TKAutopilot_Pending::refresh();
		if ( ! $refresh['ok'] ) {
			WP_CLI::warning( 'Could not ask WordPress.org for updates (' . implode( ', ', $refresh['failed'] ) . '): ' . $refresh['error'] . ' The list below may be out of date.' );
		}
		$pending = TKAutopilot_Pending::collect();

		$rows = array();
		foreach ( $pending['items'] as $item ) {
			$rows[] = array(
				'name'   => $item['name'],
				'from'   => $item['from'],
				'to'     => $item['to'],
				'action' => 'update',
			);
		}
		foreach ( $pending['skipped'] as $item ) {
			$rows[] = array(
				'name'   => $item['name'],
				'from'   => $item['from'],
				'to'     => $item['to'],
				'action' => 'skip (' . $item['skip'] . ( isset( $item['files']['example'] ) ? ': ' . $item['files']['example'] : '' ) . ')',
			);
		}
		if ( $rows ) {
			WP_CLI\Utils\format_items( 'table', $rows, array( 'name', 'from', 'to', 'action' ) );
		} else {
			WP_CLI::log( 'Nothing to update.' );
		}

		$preflight = TKAutopilot_Preflight::run( $pending['items'] );
		$rows      = array();
		foreach ( $preflight['checks'] as $name => $check ) {
			$rows[] = array(
				'check'  => $name,
				'status' => $check['status'],
				'detail' => TKAutopilot_Preflight::PASS === $check['status'] ? '' : TKAutopilot_Notifier::check_text( $name, (array) $check['data'] ),
			);
		}
		WP_CLI\Utils\format_items( 'table', $rows, array( 'check', 'status', 'detail' ) );

		$baseline = TKAutopilot_Health::probe();
		$rows     = array();
		foreach ( $baseline as $name => $result ) {
			$rows[] = array(
				'page'    => $name,
				'code'    => $result['code'],
				'marker'  => $result['marker'],
				'seconds' => $result['seconds'],
				'error'   => $result['error'],
			);
		}
		WP_CLI\Utils\format_items( 'table', $rows, array( 'page', 'code', 'marker', 'seconds', 'error' ) );

		$problems = TKAutopilot_Health::baseline_problems( $baseline );
		if ( ! $refresh['ok'] || ! $preflight['ok'] || $problems ) {
			WP_CLI::error( 'This site would not be updated right now.' );
		}

		// File permissions are per user. What this user may do says nothing
		// about the web server, which does the nightly run.
		$me  = TKAutopilot_Window::process_user();
		$web = (string) TKAutopilot_State::get( 'web_user', '' );
		if ( '' !== $me && $me !== $web ) {
			WP_CLI::warning(
				sprintf(
					'Checked as the user "%s". The nightly run is done by %s, which may not have the same file permissions. "wp takumi-autopilot status" shows what the last run found.',
					$me,
					'' !== $web ? 'the web server\'s user "' . $web . '"' : 'the web server\'s user'
				)
			);
		}
		WP_CLI::success( 'Ready.' );
	}

	/**
	 * List updates on hold.
	 *
	 * @subcommand held
	 */
	public function held() {
		$rows = array();
		foreach ( TKAutopilot_Window::held() as $key => $h ) {
			$rows[] = array(
				'key'      => $key,
				'name'     => $h['name'],
				'held'     => $h['to'],
				'since'    => wp_date( 'Y-m-d H:i', (int) $h['since'] ),
				'tries'    => isset( $h['attempts'] ) ? (int) $h['attempts'] : 1,
				'next_try' => wp_date( 'Y-m-d H:i', TKAutopilot_Window::retry_time( $h ) ),
			);
		}
		if ( ! $rows ) {
			WP_CLI::log( 'Nothing is on hold.' );
			return;
		}
		WP_CLI\Utils\format_items( 'table', $rows, array( 'key', 'name', 'held', 'since', 'tries', 'next_try' ) );
	}

	/**
	 * Show whether updates are running, and what is not up to date and why.
	 *
	 * Changes nothing and does not contact WordPress.org; it reports what
	 * the last run found.
	 *
	 * ## EXAMPLES
	 *
	 *     wp takumi-autopilot status
	 *
	 * @subcommand status
	 */
	public function status() {
		$tick    = (int) get_option( TKAutopilot_Scheduler::OPTION_LAST_TICK, 0 );
		$checked = (int) TKAutopilot_State::get( 'last_checked', 0 );
		$success = (int) TKAutopilot_State::get( 'last_success', 0 );
		$unknown = (int) TKAutopilot_State::get( 'check_failing_since', 0 );
		$gate    = TKAutopilot_State::get( 'last_gate' );
		$failure = TKAutopilot_Window::last_failure();
		$no_mail = (int) TKAutopilot_State::get( 'mail_failing_since', 0 );
		$next    = TKAutopilot_Scheduler::next_run();
		$when    = function ( $time ) {
			return $time ? wp_date( 'Y-m-d H:i', $time ) : 'never';
		};

		$paused = is_array( $gate ) && isset( $gate['ok'] ) && ! $gate['ok'];
		$rows   = array(
			array(
				'what'  => 'Automatic updates',
				'value' => ! TKAutopilot_Settings::enabled() ? 'off' : ( $paused ? 'paused (see "wp takumi-autopilot check")' : 'on' ),
			),
			array(
				'what'  => 'Scheduler last ran',
				'value' => $when( $tick ) . ( 'catch-up' === TKAutopilot_State::get( 'tick_source' ) ? ' (started by a visit; WP-Cron is not running)' : '' ),
			),
			array(
				'what'  => 'Last checked for updates',
				'value' => $when( $checked ) . ( $unknown ? ' (WordPress.org unreachable since ' . $when( $unknown ) . ')' : '' ),
			),
			array(
				'what'  => 'Last completed run',
				'value' => $when( $success ),
			),
			array(
				'what'  => 'Next run',
				'value' => ! TKAutopilot_Settings::enabled() ? 'never' : ( $next <= time() ? 'within the hour' : $when( $next ) ),
			),
		);
		if ( $failure ) {
			$rows[] = array(
				'what'  => 'Last run',
				'value' => 'stopped at ' . $when( (int) $failure['time'] ) . ', nothing was updated: ' . $failure['message'],
			);
		}
		if ( $no_mail ) {
			$rows[] = array(
				'what'  => 'Email',
				'value' => 'could not be sent since ' . $when( $no_mail ),
			);
		}
		WP_CLI\Utils\format_items( 'table', $rows, array( 'what', 'value' ) );

		$rows = array();
		foreach ( TKAutopilot_Window::held() as $h ) {
			$rows[] = array(
				'name'   => $h['name'],
				'to'     => $h['to'],
				'status' => 'on hold',
				'detail' => 'rolled back ' . ( isset( $h['attempts'] ) ? (int) $h['attempts'] : 1 ) . 'x; next try ' . $when( TKAutopilot_Window::retry_time( $h ) ),
			);
		}
		foreach ( (array) TKAutopilot_State::get( 'last_skipped', array() ) as $item ) {
			if ( in_array( $item['skip'], TKAutopilot_Pending::needs_a_person(), true ) ) {
				$rows[] = array(
					'name'   => $item['name'],
					'to'     => $item['to'],
					'status' => 'needs you',
					'detail' => TKAutopilot_Notifier::skip_text( $item['skip'], isset( $item['files'] ) ? (array) $item['files'] : array() ),
				);
			}
		}
		foreach ( TKAutopilot_Window::failing() as $item ) {
			$rows[] = array(
				'name'   => $item['name'],
				'to'     => 'translation' === $item['type'] ? '' : $item['to'],
				'status' => 'failing since ' . $when( (int) $item['since'] ),
				'detail' => 'not_applied' === $item['status'] ? TKAutopilot_Notifier::decline_text( $item['reason'] ) : $item['error'],
			);
		}

		foreach ( $failure ? $failure['items'] : array() as $item ) {
			$rows[] = array(
				'name'   => $item['name'],
				'to'     => 'translation' === $item['type'] ? '' : $item['to'],
				'status' => 'waiting',
				'detail' => 'the last run stopped before it was done',
			);
		}

		if ( $rows ) {
			WP_CLI\Utils\format_items( 'table', $rows, array( 'name', 'to', 'status', 'detail' ) );
		} elseif ( ! $success ) {
			WP_CLI::log( 'No run has been completed yet. "wp takumi-autopilot check" lists what the next one would update.' );
		} elseif ( ! $failure && ! $unknown && ! $paused ) {
			WP_CLI::log( 'Nothing is waiting: every update found so far has been installed.' );
		}
	}

	/**
	 * Release a held update so the next run tries it again.
	 *
	 * ## OPTIONS
	 *
	 * <key>
	 * : Key from `wp takumi-autopilot held`.
	 *
	 * @param array $args Positional arguments.
	 */
	public function release( $args ) {
		TKAutopilot_Window::release_hold( $args[0] );
		WP_CLI::success( 'Released.' );
	}

	private function last_log_id() {
		$logs = TKAutopilot_State::recent_logs( 1 );
		return $logs ? (int) $logs[0]->id : 0;
	}
}

WP_CLI::add_command( 'takumi-autopilot', 'TKAutopilot_CLI' );
