<?php
/**
 * The guard: keeps the site still while an update window is open.
 *
 * This file is loaded twice over, on purpose. A small must-use plugin
 * (written on activation, see install_loader()) requires it before any
 * ordinary plugin is loaded, and calls early(). That ordering is the whole
 * point: if an update has just broken a plugin so badly that loading it is a
 * fatal error, the guard has already answered the visitor with a maintenance
 * page and the broken plugin is never loaded at all.
 *
 * Why not WordPress's own .maintenance file? wp_maintenance() runs before
 * any plugin is loaded and has no way to let some requests through. This
 * plugin needs exactly that: its own health checks must see the real site
 * while visitors must not.
 *
 * Nothing in here may call a translation function for this plugin's text
 * domain. At must-use time the domain cannot be loaded yet, and asking for
 * it is reported as a notice by WordPress 6.7 and later.
 *
 * @package TakumiAutopilot
 */

defined( 'ABSPATH' ) || exit;

class TKAutopilot_Guard {

	/** Header a health check sends. Its value is a per-request nonce. */
	const CHECK_HEADER = 'HTTP_X_TKAUTOPILOT_CHECK';

	/** Header carrying the window's bypass secret. */
	const PASS_HEADER = 'HTTP_X_TKAUTOPILOT_PASS';

	/** Header asking the web server to empty its OPcache. */
	const OPCACHE_HEADER = 'HTTP_X_TKAUTOPILOT_OPCACHE';

	/** Cookie given to the administrator who started a window by hand. */
	const OWNER_COOKIE = 'tkautopilot_owner';

	/** File name of the must-use loader. */
	const LOADER = 'takumi-autopilot-guard.php';

	/** Times an expired window is retried before the site is let go. */
	const MAX_RECOVERY_ATTEMPTS = 3;

	/** @var bool */
	private static $ran = false;

	/**
	 * Whether the site's other plugins and the theme were kept out.
	 *
	 * @var bool
	 */
	private static $isolated = false;

	/** @var string Nonce echoed back by the health marker. */
	private static $check_nonce = '';

	/**
	 * Working directory for the freeze file and restore point files.
	 *
	 * Inside wp-content so that rename() between it and the live files stays
	 * on one filesystem, which is what makes a rollback a rename rather than
	 * a copy.
	 */
	public static function work_dir() {
		if ( defined( 'TKAUTOPILOT_WORK_DIR' ) ) {
			return rtrim( TKAUTOPILOT_WORK_DIR, '/\\' );
		}
		return WP_CONTENT_DIR . '/tkautopilot';
	}

	public static function freeze_file() {
		return self::work_dir() . '/freeze.php';
	}

	/**
	 * Create the working directory and keep the web server out of it.
	 *
	 * The restore point holds copies of plugin code. Old copies of plugins
	 * must never be reachable over HTTP, even for the few minutes they exist.
	 */
	public static function ensure_work_dir() {
		$dir = self::work_dir();
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return false;
		}

		$guards = array(
			'index.php'  => "<?php\n// Silence is golden.\n",
			'.htaccess'  => "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
		);
		foreach ( $guards as $name => $body ) {
			if ( ! is_file( $dir . '/' . $name ) ) {
				file_put_contents( $dir . '/' . $name, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Runs before WP_Filesystem is available; the preflight requires direct file access anyway.
			}
		}

		return is_dir( $dir ) && wp_is_writable( $dir );
	}

	// ------------------------------------------------------------------
	// Freeze file.
	// ------------------------------------------------------------------

	/**
	 * Read the freeze, or null when the site is not frozen.
	 *
	 * The file starts with an exit so that, if the directory protection is
	 * ignored by the server, requesting it shows nothing.
	 *
	 * @return array|null
	 */
	public static function read_freeze() {
		$file = self::freeze_file();
		if ( ! is_file( $file ) ) {
			return null;
		}

		$raw = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file, read before WP_Filesystem exists.
		if ( false === $raw ) {
			return null;
		}

		$json = substr( $raw, strpos( $raw, "\n" ) + 1 );
		$data = json_decode( $json, true );

		if ( ! is_array( $data ) || empty( $data['deadline'] ) ) {
			return null;
		}

		return $data;
	}

	/**
	 * Write the freeze. Written to a temporary name and renamed, so a reader
	 * never sees half a file.
	 *
	 * @param array $data Must contain deadline (Unix time).
	 */
	public static function write_freeze( array $data ) {
		if ( ! self::ensure_work_dir() ) {
			return false;
		}

		$file = self::freeze_file();
		// random_bytes() rather than wp_generate_password(): this can run at
		// must-use time, before pluggable functions exist.
		$tmp  = $file . '.' . bin2hex( random_bytes( 4 ) ) . '.tmp';
		$body = "<?php exit; ?>\n" . wp_json_encode( $data );

		if ( false === file_put_contents( $tmp, $body ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- See ensure_work_dir().
			return false;
		}

		return rename( $tmp, $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic replace; WP_Filesystem::move() is not guaranteed to be atomic.
	}

	/**
	 * Push the deadline out. Called on every step of a window, so the
	 * deadline means "no progress for this long" rather than "this long in
	 * total": a large site legitimately takes longer.
	 *
	 * @param int $seconds Seconds from now.
	 */
	public static function extend_freeze( $seconds ) {
		$freeze = self::read_freeze();
		if ( ! $freeze ) {
			return false;
		}
		$freeze['deadline'] = time() + (int) $seconds;
		return self::write_freeze( $freeze );
	}

	public static function clear_freeze() {
		$file = self::freeze_file();
		if ( is_file( $file ) ) {
			wp_delete_file( $file );
		}
		return ! is_file( $file );
	}

	// ------------------------------------------------------------------
	// Must-use loader.
	// ------------------------------------------------------------------

	public static function loader_path() {
		return WPMU_PLUGIN_DIR . '/' . self::LOADER;
	}

	/**
	 * Write the must-use loader.
	 *
	 * The plugin's real path is written into the loader as a literal, rather
	 * than worked out from WP_PLUGIN_DIR at run time, so that a renamed
	 * plugin folder still loads the right file.
	 */
	public static function install_loader() {
		if ( ! is_dir( WPMU_PLUGIN_DIR ) && ! wp_mkdir_p( WPMU_PLUGIN_DIR ) ) {
			return false;
		}

		$target = wp_normalize_path( __FILE__ );
		$body   = "<?php\n"
			. "/**\n"
			. " * Plugin Name: Takumi Autopilot Guard\n"
			. " * Description: Part of Takumi Autopilot. Shows a maintenance page while updates are being applied and rolls back an update that was left unfinished. It is removed when Takumi Autopilot is deactivated.\n"
			. " * Version: 1\n"
			. " */\n\n"
			. "defined( 'ABSPATH' ) || exit;\n\n"
			. '$tkautopilot_guard_file = ' . var_export( $target, true ) . ";\n" // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Writes a PHP string literal, not debug output.
			. "if ( is_readable( \$tkautopilot_guard_file ) ) {\n"
			. "\trequire_once \$tkautopilot_guard_file;\n"
			. "\tTKAutopilot_Guard::early();\n"
			. "}\n"
			. "unset( \$tkautopilot_guard_file );\n";

		$path = self::loader_path();
		if ( is_file( $path ) && file_get_contents( $path ) === $body ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
			return true;
		}

		return false !== file_put_contents( $path, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Runs on activation and upgrade; see ensure_work_dir().
	}

	public static function loader_installed() {
		return is_file( self::loader_path() );
	}

	public static function remove_loader() {
		$path = self::loader_path();
		if ( is_file( $path ) ) {
			wp_delete_file( $path );
		}
	}

	// ------------------------------------------------------------------
	// Request handling.
	// ------------------------------------------------------------------

	/**
	 * Called from the must-use loader, before ordinary plugins load.
	 */
	public static function early() {
		if ( self::$ran ) {
			return;
		}
		self::$ran = true;

		self::maybe_mark_check();

		$freeze = self::read_freeze();
		if ( ! $freeze ) {
			return;
		}

		// The window itself may run under WP-CLI, and an administrator at a
		// terminal is not a visitor.
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return;
		}

		if ( time() > (int) $freeze['deadline'] ) {
			self::recover_expired( $freeze );
			return;
		}

		if ( self::may_pass( $freeze ) ) {
			if ( self::has_pass( $freeze ) ) {
				if ( ! empty( $_SERVER[ self::OPCACHE_HEADER ] ) ) {
					self::reset_opcache();
				}
				add_filter( 'recovery_mode_email', array( __CLASS__, 'hold_back_core_alarm' ), PHP_INT_MAX );
			}
			if ( self::is_window_request() ) {
				self::isolate();
			}
			return;
		}

		self::maintenance_page( (int) $freeze['deadline'] );
	}

	/**
	 * Keep WordPress from emailing about a fatal error that only a health
	 * check has seen.
	 *
	 * WordPress tells the administrator that the site "is experiencing a
	 * technical issue", with a link to log in and repair it. The check that
	 * found the error undoes the update moments later and sends its own
	 * email, so by the time that link is opened there is nothing to repair.
	 *
	 * @param array $email Arguments for wp_mail().
	 * @return array The same.
	 */
	public static function hold_back_core_alarm( $email ) {
		// The request has already died, so nothing else is going to be sent
		// from it. A plugin that keeps a log of emails should not record one
		// that never went out.
		remove_all_filters( 'pre_wp_mail' );
		add_filter( 'pre_wp_mail', '__return_false' );
		// WordPress sends this once a day at most and has already noted that
		// it did. A visitor who meets an error later must still be heard.
		delete_option( 'recovery_mode_email_last_sent' );
		return $email;
	}

	/**
	 * Called from the plugin on plugins_loaded. If the must-use loader is
	 * missing (deleted by hand, or the folder is not writable) this is the
	 * fallback: later than it should be, but better than not at all.
	 */
	public static function init() {
		if ( ! self::$ran ) {
			self::early();
		}
	}

	/**
	 * Whether this request runs without the site's other plugins (see
	 * isolate()). Anything that relies on them has to wait for another one.
	 */
	public static function is_isolated() {
		return self::$isolated;
	}

	/**
	 * Whether the request carries the window's bypass secret. The secret is
	 * compared against a hash; the plain value only ever exists in the
	 * running window.
	 *
	 * @param array $freeze Freeze data.
	 */
	private static function has_pass( array $freeze ) {
		$pass = isset( $_SERVER[ self::PASS_HEADER ] ) ? sanitize_text_field( wp_unslash( $_SERVER[ self::PASS_HEADER ] ) ) : '';
		return '' !== $pass && ! empty( $freeze['pass_hash'] ) && hash_equals( (string) $freeze['pass_hash'], hash( 'sha256', $pass ) );
	}

	/**
	 * Empty the web server's OPcache and end the request.
	 *
	 * A window driven by WP-CLI updates and rolls back files from the
	 * command line, whose OPcache - if it has one at all - is not the web
	 * server's. Until the web server notices the files changed (a couple of
	 * seconds by default, never when timestamp validation is off) it keeps
	 * running the code it compiled earlier. A health check would then test
	 * the old code after an update, or the broken code after a rollback.
	 * So before each check the window asks the web server, through this
	 * request, to drop its cache.
	 *
	 * This runs before any ordinary plugin is loaded and exits straight
	 * after, so a broken plugin is not loaded by it.
	 */
	private static function reset_opcache() {
		$result = 'unavailable';
		$lag    = 0;
		if ( function_exists( 'opcache_reset' ) ) {
			$lag    = ini_get( 'opcache.validate_timestamps' ) ? (int) ini_get( 'opcache.revalidate_freq' ) + 1 : 0;
			$result = @opcache_reset() ? 'reset' : 'refused'; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- opcache.restrict_api may forbid it; the window only needs to know.
		}
		if ( ! headers_sent() ) {
			header( 'Content-Type: text/plain; charset=utf-8' );
			nocache_headers();
		}
		echo 'tkautopilot-opcache:' . esc_html( $result . ':' . $lag );
		exit;
	}

	/**
	 * Whether this request drives the window itself: a continuation of its
	 * job, or the settings screen polling it.
	 */
	private static function is_window_request() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Routing only; the handlers verify their own secrets and nonces.
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
		return wp_doing_ajax() && in_array( $action, array( TKAutopilot_Runner_Names::LOOPBACK_ACTION, TKAutopilot_Runner_Names::POLL_ACTION ), true );
	}

	/**
	 * Load WordPress without other plugins or the theme for this request.
	 *
	 * The requests that carry the window forward are ordinary WordPress
	 * requests, and an ordinary request loads every active plugin. If the
	 * update just applied made a plugin fatal on load, the request that was
	 * meant to roll it back would die loading it. So while a window is open
	 * its own requests start WordPress the way recovery mode does: with this
	 * plugin only. Health checks are not isolated - they exist to load
	 * everything.
	 */
	private static function isolate() {
		self::$isolated = true;

		$own = basename( dirname( __DIR__ ) ) . '/';

		add_filter(
			'option_active_plugins',
			function ( $plugins ) use ( $own ) {
				return array_values(
					array_filter(
						(array) $plugins,
						function ( $plugin ) use ( $own ) {
							return 0 === strpos( $plugin, $own );
						}
					)
				);
			},
			PHP_INT_MAX
		);

		// No theme either: functions.php is loaded on every request, and a
		// theme update can break it just as a plugin update can. Pointing
		// the theme folders at the working folder, which has no
		// functions.php, keeps WordPress from loading it.
		$nowhere = function () {
			return self::work_dir();
		};
		add_filter( 'template_directory', $nowhere, PHP_INT_MAX );
		add_filter( 'stylesheet_directory', $nowhere, PHP_INT_MAX );
	}

	/**
	 * Whether this request is allowed through a freeze.
	 *
	 * @param array $freeze Freeze data.
	 */
	private static function may_pass( array $freeze ) {
		// Health checks run by the window.
		if ( self::has_pass( $freeze ) ) {
			return true;
		}

		// The administrator who started the window by hand can watch it.
		$owner = isset( $_COOKIE[ self::OWNER_COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::OWNER_COOKIE ] ) ) : '';
		if ( '' !== $owner && ! empty( $freeze['owner_hash'] ) && hash_equals( (string) $freeze['owner_hash'], hash( 'sha256', $owner ) ) ) {
			return true;
		}

		// Continuation requests for the window's own job. The runner checks
		// the job secret itself and ignores anything that does not match.
		// phpcs:disable WordPress.Security.NonceVerification -- Routing only; the handlers verify their own secrets.
		if ( self::is_window_request() ) {
			return true;
		}

		// WordPress's own fatal-error scrape after a plugin update.
		if ( self::is_core_scrape() ) {
			return true;
		}
		// phpcs:enable

		return false;
	}

	/**
	 * Whether this request is the check WordPress runs right after it has
	 * updated a plugin, to see whether the plugin still loads.
	 *
	 * The parameters alone prove nothing - anybody can add them to a URL.
	 * WordPress ties them to the time stamp in its .maintenance file, which
	 * exists only while that update is in progress, and so does this:
	 * wp_is_maintenance_mode() has already read the file into $upgrading by
	 * the time must-use plugins load, and the same comparison is made here.
	 */
	private static function is_core_scrape() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Compared against a server-side secret below.
		if ( ! isset( $_REQUEST['wp_scrape_key'], $_REQUEST['wp_scrape_nonce'] ) ) {
			return false;
		}
		if ( ! file_exists( ABSPATH . '.maintenance' ) || ! isset( $GLOBALS['upgrading'] ) || ! is_int( $GLOBALS['upgrading'] ) ) {
			return false;
		}

		$upgrading = $GLOBALS['upgrading'];
		$key       = sanitize_text_field( wp_unslash( $_REQUEST['wp_scrape_key'] ) );
		$nonce     = sanitize_text_field( wp_unslash( $_REQUEST['wp_scrape_nonce'] ) );
		// phpcs:enable

		return hash_equals( md5( (string) $upgrading ), $key ) && (int) $nonce === $upgrading;
	}

	/**
	 * Show a maintenance page with a 503.
	 *
	 * A 503 with Retry-After tells search engines the outage is temporary.
	 * The same page with a 200 would be indexed as the site's content.
	 *
	 * The wording is WordPress's own maintenance message, in the default text
	 * domain, so the visitor reads it in the site's language even though no
	 * plugin translations can be loaded this early.
	 *
	 * @param int $deadline Unix time the window is expected to end by.
	 */
	private static function maintenance_page( $deadline ) {
		$retry = max( 60, $deadline - time() );

		if ( function_exists( 'wp_load_translations_early' ) ) {
			wp_load_translations_early();
		}

		if ( ! headers_sent() ) {
			header( 'Retry-After: ' . (int) $retry );
			nocache_headers();
		}

		// phpcs:disable WordPress.WP.I18n.MissingArgDomain -- Deliberately WordPress's own strings; see the docblock.
		wp_die(
			esc_html__( 'Briefly unavailable for scheduled maintenance. Check back in a minute.' ),
			esc_html__( 'Maintenance' ),
			array( 'response' => 503 )
		);
		// phpcs:enable
	}

	/**
	 * A window that stopped making progress: its process died, or the host
	 * killed it. The safe direction is always backwards, so roll back.
	 *
	 * Only one request may do it. Renaming the freeze file is atomic, so
	 * exactly one request wins; everyone else keeps seeing the maintenance
	 * page until it is done.
	 *
	 * @param array $freeze Freeze data.
	 */
	private static function recover_expired( array $freeze ) {
		$file    = self::freeze_file();
		$claimed = $file . '.recovering';

		if ( ! @rename( $file, $claimed ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- Losing the race is expected and silent.
			self::maintenance_page( time() + 60 );
			return;
		}

		$attempts = isset( $freeze['recovery_attempts'] ) ? (int) $freeze['recovery_attempts'] : 0;

		require_once __DIR__ . '/class-tkautopilot-state.php';
		require_once __DIR__ . '/class-tkautopilot-jobs.php';
		require_once __DIR__ . '/class-tkautopilot-restore-point.php';
		require_once __DIR__ . '/class-tkautopilot-health.php';
		require_once __DIR__ . '/class-tkautopilot-window.php';

		$recovered = false;
		try {
			$recovered = TKAutopilot_Window::recover_expired( $freeze );
		} catch ( Throwable $e ) {
			$recovered = false;
		}

		if ( $recovered || $attempts + 1 >= self::MAX_RECOVERY_ATTEMPTS ) {
			// Either it worked, or it has failed enough times that keeping
			// the site behind a maintenance page would do more harm than
			// letting it through. The window code has already recorded which.
			wp_delete_file( $claimed );
		} else {
			$freeze['recovery_attempts'] = $attempts + 1;
			$freeze['deadline']          = time() + 60;
			self::write_freeze( $freeze );
			wp_delete_file( $claimed );
		}

		// This request loaded code from before the rollback. Do not let it
		// carry on with half of one version and half of another.
		self::maintenance_page( time() + 60 );
	}

	// ------------------------------------------------------------------
	// Health marker.
	// ------------------------------------------------------------------

	/**
	 * Health-check requests get a marker appended at the very end of the
	 * response: "ok" if PHP reached shutdown without a fatal error, "fatal"
	 * otherwise. A response without the marker at all means PHP died before
	 * shutdown or the response came from a cache instead of PHP, and both
	 * count as a failure.
	 *
	 * The nonce comes from the request, so a page cache that stored an
	 * earlier marker cannot make a broken site look healthy.
	 */
	private static function maybe_mark_check() {
		if ( empty( $_SERVER[ self::CHECK_HEADER ] ) ) {
			return;
		}

		$nonce = preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( $_SERVER[ self::CHECK_HEADER ] ) ) );
		if ( '' === $nonce ) {
			return;
		}

		self::$check_nonce = substr( $nonce, 0, 32 );

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- The constant page-cache plugins read.
		}

		// And for caches in front of the server, which read headers, not
		// constants: the answer to a health check is of no use to anyone else.
		if ( ! headers_sent() ) {
			nocache_headers();
		}

		register_shutdown_function( array( __CLASS__, 'emit_marker' ) );
	}

	/**
	 * The marker has to reach the client exactly as written. WordPress has
	 * normally flushed its output buffers by now, but a plugin that manages
	 * them itself may still hold one open - and a buffer that minifies the
	 * page would strip an HTML comment, turning a healthy site into one that
	 * "did not finish loading". So whatever is still buffered goes out
	 * first, and the marker is written after it, past every buffer.
	 */
	public static function emit_marker() {
		$error  = error_get_last();
		$fatal  = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;
		$status = ( $error && ( $error['type'] & $fatal ) ) ? 'fatal' : 'ok';

		for ( $level = ob_get_level(); $level > 0; $level-- ) {
			if ( ! @ob_end_flush() ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A buffer that refuses to be flushed is left alone.
				break;
			}
		}

		echo "\n<!-- tkautopilot-health:" . esc_html( $status . ':' . self::$check_nonce ) . " -->\n";
	}
}

/**
 * Names the guard needs before the runner class is loaded.
 *
 * The guard runs at must-use time, when the runner has not been required
 * yet, but it has to recognise the runner's continuation requests.
 */
class TKAutopilot_Runner_Names {
	const LOOPBACK_ACTION = 'tkautopilot_run_job';
	const POLL_ACTION     = 'tkautopilot_job_poll';
}
