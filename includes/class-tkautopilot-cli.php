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
				$problem = true;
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
		TKAutopilot_Pending::refresh();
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
				'action' => 'skip (' . $item['skip'] . ')',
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
		if ( ! $preflight['ok'] || $problems ) {
			WP_CLI::error( 'This site would not be updated right now.' );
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
				'key'   => $key,
				'name'  => $h['name'],
				'held'  => $h['to'],
				'since' => wp_date( 'Y-m-d H:i', (int) $h['since'] ),
			);
		}
		if ( ! $rows ) {
			WP_CLI::log( 'Nothing is on hold.' );
			return;
		}
		WP_CLI\Utils\format_items( 'table', $rows, array( 'key', 'name', 'held', 'since' ) );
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
