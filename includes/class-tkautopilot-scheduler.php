<?php
/**
 * When to run, and taking over from WordPress's own auto-updates.
 *
 * An hourly tick rather than one daily event: WP-Cron only fires when the
 * site is visited, so a single event at 03:00 on a quiet site may run at
 * 09:00 or not at all. The tick asks "has today's run happened yet?" and
 * starts it if not, so a missed hour is made up by the next one.
 *
 * The tick itself must not depend on WP-Cron either. WP-Cron is switched
 * off on many sites (DISABLE_WP_CRON with no server cron behind it), its
 * events can be wiped by other plugins, and a site where it has stopped
 * shows no sign of it - updates just never happen. So every request checks,
 * at the cost of reading one autoloaded option, that the events still exist
 * and that the tick is not overdue. If it is, the request asks the site to
 * run the tick now (see kick()).
 *
 * @package TakumiAutopilot
 */

defined( 'ABSPATH' ) || exit;

class TKAutopilot_Scheduler {

	const TICK_HOOK = 'tkautopilot_tick';

	/** Autoloaded, so the "has it stopped running?" check costs no query. */
	const OPTION_LAST_TICK = 'tkautopilot_last_tick';

	/** Autoloaded, so an overdue tick is not asked for on every request. */
	const OPTION_LAST_KICK = 'tkautopilot_last_kick';

	/** Days without a tick before the administrator is told. */
	const STALL_DAYS = 3;

	/** Seconds without a tick before a request asks for one. The tick is hourly. */
	const OVERDUE = 7200;

	/** Seconds between two such requests. */
	const KICK_EVERY = 600;

	const KICK_ACTION = 'tkautopilot_kick';

	/**
	 * What started the tick that is running: "cron" or "catch-up".
	 *
	 * @var string
	 */
	private static $source = 'cron';

	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- Five minutes is only for the stalled-job watchdog.
		add_action( self::TICK_HOOK, array( __CLASS__, 'tick' ) );
		add_action( 'init', array( __CLASS__, 'keep_going' ) );
		add_action( 'init', array( __CLASS__, 'watch_for_stall' ) );

		// The catch-up request carries no cookies; see handle_kick() for
		// what it has to present instead.
		add_action( 'wp_ajax_nopriv_' . self::KICK_ACTION, array( __CLASS__, 'handle_kick' ) );
		add_action( 'wp_ajax_' . self::KICK_ACTION, array( __CLASS__, 'handle_kick' ) );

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
	 *
	 * Only one tick at a time. WP-Cron and the catch-up can both arrive at
	 * the same moment on a site that has just woken up, and two ticks would
	 * each see "no run yet today" and each start one.
	 */
	public static function tick() {
		update_option( self::OPTION_LAST_TICK, time(), true );
		TKAutopilot_State::set( 'tick_source', self::$source );

		if ( ! TKAutopilot_Settings::enabled() ) {
			return;
		}

		if ( ! TKAutopilot_State::acquire( 'tick_lock', 10 * MINUTE_IN_SECONDS ) ) {
			return;
		}

		try {
			$open = TKAutopilot_Window::open_job();
			if ( $open ) {
				TKAutopilot_Runner::run( $open->id );
				return;
			}

			if ( ! self::run_is_due() ) {
				return;
			}

			$job = TKAutopilot_Window::start( 'schedule' );
			if ( $job ) {
				TKAutopilot_Runner::run( $job );
			}
		} finally {
			TKAutopilot_State::delete( 'tick_lock' );
		}
	}

	/**
	 * When the next run starts: now (at the next tick) if one is due.
	 */
	public static function next_run() {
		return self::run_is_due() ? time() : self::next_due();
	}

	/**
	 * Whether a run should start now.
	 *
	 * Normally once per scheduled time. A run that could not even start -
	 * WordPress.org did not answer, the site did not respond to its own
	 * check - is tried again on the next ticks, a limited number of times,
	 * because such things usually pass within the hour and tomorrow is a
	 * long time to leave an update waiting.
	 */
	private static function run_is_due() {
		$due  = self::last_due();
		$last = (int) TKAutopilot_State::get( 'last_started', 0 );
		if ( $last < $due ) {
			return true;
		}

		$soft = TKAutopilot_State::get( 'soft_fail' );
		return is_array( $soft )
			&& isset( $soft['due'], $soft['count'], $soft['at'] )
			&& (int) $soft['due'] === $due
			&& (int) $soft['at'] >= $last
			&& (int) $soft['count'] <= TKAutopilot_Window::SOFT_RETRIES;
	}

	// ------------------------------------------------------------------
	// Staying alive without WP-Cron.
	// ------------------------------------------------------------------

	/**
	 * On every request: make sure the scheduled events exist, and if the
	 * tick is overdue, ask for it.
	 *
	 * Deliberately cheap. The events are looked up in the cron option and
	 * the two timestamps are options of their own; all three are autoloaded,
	 * so a request that finds everything in order runs no query for this.
	 */
	public static function keep_going() {
		if ( wp_installing() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}

		// An event that has gone missing - a cron clean-up tool, a restored
		// database, a plugin copied into place without being activated - is
		// put back, not reported three days later.
		self::schedule();
		TKAutopilot_Runner::schedule_watchdog();

		if ( ! TKAutopilot_Settings::enabled() || wp_doing_cron() || wp_doing_ajax() ) {
			return;
		}

		$now  = time();
		$tick = (int) get_option( self::OPTION_LAST_TICK, 0 );
		if ( ! $tick || $now - $tick < self::OVERDUE ) {
			return;
		}
		if ( (int) get_option( self::OPTION_LAST_KICK, 0 ) > $now - self::KICK_EVERY ) {
			return;
		}
		update_option( self::OPTION_LAST_KICK, $now, true );

		// After the page has been produced, so the visitor does not wait for it.
		add_action( 'shutdown', array( __CLASS__, 'kick' ) );
	}

	/**
	 * Ask the site, in a request of its own, to run the tick now.
	 *
	 * This is what WP-Cron does to start itself, done again by this plugin
	 * so that it also works where WP-Cron has been switched off.
	 */
	public static function kick() {
		$key = wp_generate_password( 40, false, false );
		TKAutopilot_State::set( 'kick_hash', hash( 'sha256', $key ) );

		$url = admin_url( 'admin-ajax.php' );
		wp_remote_post(
			$url,
			array(
				'timeout'   => 0.01,
				'blocking'  => false,
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify' => apply_filters( 'https_local_ssl_verify', false, $url ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
				'body'      => array(
					'action' => self::KICK_ACTION,
					'key'    => $key,
				),
			)
		);
	}

	/**
	 * The catch-up endpoint.
	 *
	 * Like the runner's continuation endpoint it cannot use a nonce or a
	 * capability check, because the request comes from the server itself
	 * and carries no cookies. It must present the key minted by kick() a
	 * moment ago, which is stored as a hash and good for one use. And all a
	 * valid key buys is the tick - which only ever does what the schedule
	 * says is due.
	 */
	public static function handle_kick() {
		$key  = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- See above.
		$hash = (string) TKAutopilot_State::get( 'kick_hash', '' );

		if ( '' === $key || '' === $hash || ! hash_equals( $hash, hash( 'sha256', $key ) ) ) {
			wp_die( '', '', array( 'response' => 200 ) );
		}
		TKAutopilot_State::delete( 'kick_hash' );

		TKAutopilot_Runner::let_caller_go();

		self::$source = 'catch-up';
		do_action( self::TICK_HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The hook name is this plugin's own, held in a constant.
		TKAutopilot_Runner::watchdog();

		wp_die( '', '', array( 'response' => 200 ) );
	}

	/**
	 * If the tick has not run for days, neither WP-Cron nor the catch-up is
	 * getting through, and updates are not happening. Nothing scheduled can
	 * notice that, so any ordinary request checks it - one autoloaded
	 * option, no query.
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
