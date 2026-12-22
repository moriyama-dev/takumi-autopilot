<?php
/**
 * When to run, and taking over from WordPress's own auto-updates.
 *
 * An hourly tick rather than one daily event: WP-Cron only fires when the
 * site is visited, so a single event at 03:00 on a quiet site may run at
 * 09:00 or not at all. The tick asks "has today's run happened yet?" and
 * starts it if not, so a missed hour is made up by the next one.
 *
 * @package TakumiAutopilot
 */

defined( 'ABSPATH' ) || exit;

class TKAutopilot_Scheduler {

	const TICK_HOOK = 'tkautopilot_tick';

	/** Autoloaded, so the "has it stopped running?" check costs no query. */
	const OPTION_LAST_TICK = 'tkautopilot_last_tick';

	/** Days without a tick before the administrator is told. */
	const STALL_DAYS = 3;

	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- Five minutes is only for the stalled-job watchdog.
		add_action( self::TICK_HOOK, array( __CLASS__, 'tick' ) );
		add_action( 'init', array( __CLASS__, 'watch_for_stall' ) );

		add_filter( 'auto_update_plugin', array( __CLASS__, 'filter_auto_update_plugin' ), 10, 2 );
		add_filter( 'auto_update_theme', array( __CLASS__, 'filter_auto_update_other' ) );
		add_filter( 'auto_update_core', array( __CLASS__, 'filter_auto_update_other' ) );
		add_filter( 'auto_update_translation', array( __CLASS__, 'filter_auto_update_other' ) );
		add_filter( 'auto_plugin_update_send_email', array( __CLASS__, 'filter_success_email' ) );
		add_filter( 'plugin_auto_update_setting_html', array( __CLASS__, 'filter_setting_html' ), 10, 2 );
	}

	public static function cron_schedules( $schedules ) {
		$schedules['tkautopilot_five_minutes'] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every five minutes (Takumi Autopilot)', 'takumi-autopilot' ),
		);
		return $schedules;
	}

	/**
	 * @param bool $reset Re-create the event even if one exists.
	 */
	public static function schedule( $reset = false ) {
		if ( $reset ) {
			wp_clear_scheduled_hook( self::TICK_HOOK );
		}
		if ( ! wp_next_scheduled( self::TICK_HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'hourly', self::TICK_HOOK );
		}
	}

	public static function unschedule() {
		wp_clear_scheduled_hook( self::TICK_HOOK );
	}

	/**
	 * The most recent scheduled run time that has already passed, as a Unix
	 * timestamp, in the site's timezone.
	 */
	public static function last_due() {
		return self::due_time( false );
	}

	public static function next_due() {
		return self::due_time( true );
	}

	/**
	 * Pick the local date before applying the configured time. Across a DST
	 * change, consecutive runs can be less or more than 24 hours apart.
	 *
	 * @param bool $next Whether to find the next run instead of the last.
	 * @return int Unix timestamp.
	 */
	private static function due_time( $next ) {
		list( $hour, $minute ) = TKAutopilot_Settings::time_parts();

		$now   = new DateTimeImmutable( 'now', wp_timezone() );
		$today = $now->setTime( $hour, $minute );

		if ( $next && $today <= $now ) {
			return $now->modify( 'tomorrow' )->setTime( $hour, $minute )->getTimestamp();
		}
		if ( ! $next && $today > $now ) {
			return $now->modify( 'yesterday' )->setTime( $hour, $minute )->getTimestamp();
		}
		return $today->getTimestamp();
	}

	/**
	 * Hourly: start today's run if it is due and has not happened.
	 */
	public static function tick() {
		update_option( self::OPTION_LAST_TICK, time(), true );

		if ( ! TKAutopilot_Settings::enabled() ) {
			return;
		}

		$open = TKAutopilot_Window::open_job();
		if ( $open ) {
			TKAutopilot_Runner::run( $open->id );
			return;
		}

		$last = (int) TKAutopilot_State::get( 'last_started', 0 );
		if ( $last >= self::last_due() ) {
			return;
		}

		$job = TKAutopilot_Window::start( 'schedule' );
		if ( $job ) {
			TKAutopilot_Runner::run( $job );
		}
	}

	/**
	 * If the tick has not run for days, WP-Cron is not running at all, and
	 * neither are updates. Nothing scheduled can notice that, so any
	 * ordinary request checks it - one autoloaded option, no query.
	 */
	public static function watch_for_stall() {
		if ( ! TKAutopilot_Settings::enabled() ) {
			return;
		}

		$last = (int) get_option( self::OPTION_LAST_TICK, 0 );
		if ( ! $last ) {
			update_option( self::OPTION_LAST_TICK, time(), true );
			return;
		}

		$days = (int) floor( ( time() - $last ) / DAY_IN_SECONDS );
		if ( $days < self::STALL_DAYS ) {
			return;
		}

		$sent = (array) TKAutopilot_State::get( 'throttle', array() );
		if ( isset( $sent['not_running'] ) && $sent['not_running'] > time() - WEEK_IN_SECONDS ) {
			return;
		}
		$sent['not_running'] = time();
		TKAutopilot_State::set( 'throttle', $sent );

		TKAutopilot_State::log( TKAutopilot_State::LEVEL_ERROR, 'not_running', '', array( 'days' => $days ) );
		$outbox   = (array) TKAutopilot_State::get( TKAutopilot_Window::OUTBOX_KEY, array() );
		$outbox[] = array(
			'event'   => 'not_running',
			'level'   => TKAutopilot_State::LEVEL_ERROR,
			'context' => array( 'days' => $days ),
			'time'    => time(),
		);
		TKAutopilot_State::set( TKAutopilot_Window::OUTBOX_KEY, $outbox );
		TKAutopilot_Notifier::flush();
	}

	// ------------------------------------------------------------------
	// Taking over from WordPress.
	// ------------------------------------------------------------------

	/**
	 * Whether this plugin is in charge of updates.
	 *
	 * Only while it can actually do them. If the last preflight failed, the
	 * site is better off with WordPress's own updates than with none, so the
	 * takeover is released until the problem is fixed.
	 */
	public static function takeover() {
		if ( ! TKAutopilot_Settings::enabled() ) {
			return false;
		}
		$gate = TKAutopilot_State::get( 'last_gate' );
		return ! ( is_array( $gate ) && isset( $gate['ok'] ) && ! $gate['ok'] );
	}

	/**
	 * WordPress's own updater keeps one job: updating this plugin, which
	 * cannot happen inside a window (see TKAutopilot_Pending::collect()).
	 *
	 * @param bool|null $update Whether to update.
	 * @param object    $item   Offer.
	 */
	public static function filter_auto_update_plugin( $update, $item ) {
		if ( isset( $item->plugin ) && TKAUTOPILOT_BASENAME === $item->plugin ) {
			return true;
		}
		return self::takeover() ? false : $update;
	}

	/**
	 * @param bool|null $update Whether to update.
	 */
	public static function filter_auto_update_other( $update ) {
		return self::takeover() ? false : $update;
	}

	/**
	 * WordPress emails after it updates this plugin. That is not a problem,
	 * so it is not worth an email.
	 *
	 * @param bool $send Whether to send.
	 */
	public static function filter_success_email( $send ) {
		return self::takeover() ? false : $send;
	}

	/**
	 * On the Plugins screen, say who is updating instead of showing
	 * "Auto-updates disabled", which would be the opposite of the truth.
	 *
	 * @param string $html   Column HTML.
	 * @param string $plugin Plugin file.
	 */
	public static function filter_setting_html( $html, $plugin ) {
		if ( ! self::takeover() ) {
			return $html;
		}
		$held = TKAutopilot_Window::held();
		if ( isset( $held[ 'plugin:' . $plugin ] ) ) {
			return esc_html__( 'Update on hold (Takumi Autopilot)', 'takumi-autopilot' );
		}
		return esc_html__( 'Updated by Takumi Autopilot', 'takumi-autopilot' );
	}
}
