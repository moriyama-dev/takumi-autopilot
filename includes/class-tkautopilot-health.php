<?php
/**
 * Health checks: is the site still working?
 *
 * The site requests a handful of its own pages - the kind a broken update
 * breaks first - and every response has to pass two tests:
 *
 *   1. The status code is no worse than it was before the update. A page
 *      that answered 200 must not start answering 500, or 404. A page that
 *      already redirected (a private site sending visitors to the login
 *      screen, say) may keep redirecting.
 *   2. The response ends with the guard's health marker reading "ok", which
 *      proves PHP ran the request to the end without a fatal error. See
 *      TKAutopilot_Guard::maybe_mark_check().
 *
 * The admin screen is requested as a logged-in administrator, with a
 * session created for the check and destroyed straight after it, because a
 * plugin that breaks only wp-admin is broken all the same.
 *
 * @package TakumiAutopilot
 */

defined( 'ABSPATH' ) || exit;

class TKAutopilot_Health {

	const TIMEOUT = 30;

	/**
	 * Pages to check.
	 *
	 * @return array<string, array{url:string, admin?:bool}>
	 */
	public static function targets() {
		$targets = array(
			'home'  => array( 'url' => home_url( '/' ) ),
			'login' => array( 'url' => wp_login_url() ),
			'rest'  => array( 'url' => rest_url() ),
			'admin' => array(
				'url'   => admin_url(),
				'admin' => true,
			),
		);

		$latest = get_posts(
			array(
				'numberposts' => 1,
				'post_status' => 'publish',
				'post_type'   => 'post',
			)
		);
		if ( $latest ) {
			$targets['post'] = array( 'url' => get_permalink( $latest[0] ) );
		}

		/**
		 * Filters the pages the health check requests.
		 *
		 * Add the pages that matter most on this site - a shop's checkout,
		 * say - so that an update that breaks them is rolled back too.
		 *
		 * @param array $targets Map of name => array( 'url' => string, 'admin' => bool ).
		 */
		return apply_filters( 'tkautopilot_health_targets', $targets );
	}

	/**
	 * Request every target.
	 *
	 * @param string $pass Freeze bypass secret, or '' when the site is not frozen.
	 * @return array<string, array{url:string, code:int, marker:string, error:string, seconds:float}>
	 */
	public static function probe( $pass = '' ) {
		$results = array();
		$session = null;

		if ( '' !== $pass ) {
			self::reset_web_opcache( $pass );
		}

		foreach ( self::targets() as $name => $target ) {
			$cookies = array();
			if ( ! empty( $target['admin'] ) ) {
				if ( null === $session ) {
					$session = self::admin_session();
				}
				$cookies = $session ? $session['cookies'] : array();
			}
			$results[ $name ] = self::request( $target['url'], $pass, $cookies );
		}

		if ( $session ) {
			WP_Session_Tokens::get_instance( $session['user_id'] )->destroy( $session['token'] );
		}

		return $results;
	}

	/**
	 * Seconds until the web server is sure to have noticed that a file has
	 * changed. Its own setting, reported along with the answer to
	 * reset_web_opcache(); until then, PHP's default and one to spare.
	 *
	 * @var int
	 */
	private static $web_lag = 3;

	/**
	 * Wait until the web server runs the core files that are on disk now.
	 *
	 * Only needed where this process cannot empty the web server's OPcache
	 * itself, which is the case on the command line. For a second or two
	 * the web server would mix files it compiled before the change with
	 * files it reads after it, and a WordPress made of two versions dies
	 * before it gets as far as this plugin's maintenance page. The caller
	 * has WordPress's own .maintenance file in place while this waits: that
	 * one is looked at before most of WordPress is loaded.
	 */
	public static function wait_for_web_server() {
		sleep( min( 30, self::$web_lag ) );
	}

	/**
	 * Ask the web server to empty its OPcache, so the checks run the code
	 * that is on disk now. See TKAutopilot_Guard::reset_opcache().
	 *
	 * @param string $pass Freeze bypass secret.
	 * @return string "reset", "refused", "unavailable" or "failed".
	 */
	public static function reset_web_opcache( $pass ) {
		if ( function_exists( 'opcache_reset' ) ) {
			@opcache_reset(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- This process's own cache, if it has one.
		}

		$response = wp_remote_post(
			home_url( '/' ),
			array(
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				'headers'     => array(
					'X-TKAutopilot-Pass'    => $pass,
					'X-TKAutopilot-Opcache' => '1',
				),
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false, home_url( '/' ) ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
			)
		);

		$body = is_wp_error( $response ) ? '' : wp_remote_retrieve_body( $response );
		$result = preg_match( '/^tkautopilot-opcache:(\w+):(\d+)/', $body, $m ) ? $m[1] : 'failed';
		if ( 'failed' !== $result ) {
			self::$web_lag = (int) $m[2];
		}

		// When the cache cannot be emptied, wait out the default
		// revalidation interval instead. Not a guarantee on a server with
		// timestamp validation switched off, which is why it is reported.
		if ( 'reset' !== $result && 'unavailable' !== $result ) {
			sleep( 3 );
		}

		return $result;
	}

	/**
	 * @param string $url     Page.
	 * @param string $pass    Freeze bypass secret.
	 * @param array  $cookies Name => value.
	 */
	private static function request( $url, $pass, array $cookies ) {
		$nonce   = wp_generate_password( 20, false, false );
		$headers = self::headers( $pass ) + array(
			'X-TKAutopilot-Check' => $nonce,
			'Cache-Control'       => 'no-cache',
		);

		$started  = microtime( true );
		$response = wp_remote_get(
			add_query_arg( 'tkautopilot_check', $nonce, $url ),
			array(
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				'headers'     => $headers,
				'cookies'     => $cookies,
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false, $url ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
			)
		);
		$seconds = round( microtime( true ) - $started, 2 );

		if ( is_wp_error( $response ) ) {
			return array(
				'url'      => $url,
				'code'     => 0,
				'marker'   => 'none',
				'location' => '',
				'error'    => $response->get_error_message(),
				'seconds'  => $seconds,
			);
		}

		$body   = wp_remote_retrieve_body( $response );
		$marker = 'none';
		if ( preg_match( '/<!-- tkautopilot-health:(ok|fatal):' . preg_quote( $nonce, '/' ) . ' -->/', $body, $m ) ) {
			$marker = $m[1];
		}

		return array(
			'url'      => $url,
			'code'     => (int) wp_remote_retrieve_response_code( $response ),
			'marker'   => $marker,
			'location' => (string) wp_remote_retrieve_header( $response, 'location' ),
			'error'    => '',
			'seconds'  => $seconds,
		);
	}

	/**
	 * Headers every request to the site's own URL carries during a window.
	 *
	 * @param string $pass Freeze bypass secret, or ''.
	 * @return array<string, string>
	 */
	private static function headers( $pass ) {
		$headers = array();
		if ( '' !== $pass ) {
			$headers['X-TKAutopilot-Pass'] = $pass;
		}

		// Basic auth in front of the site would turn every check into a 401.
		// WordPress's own loopback checks forward it the same way.
		if ( isset( $_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'] ) ) {
			$headers['Authorization'] = 'Basic ' . base64_encode( sanitize_text_field( wp_unslash( $_SERVER['PHP_AUTH_USER'] ) ) . ':' . sanitize_text_field( wp_unslash( $_SERVER['PHP_AUTH_PW'] ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic auth header.
		}

		return $headers;
	}

	/**
	 * Run WordPress's database upgrade for the core files now on disk.
	 *
	 * A core update ends by asking wp-admin/upgrade.php?step=upgrade_db to
	 * upgrade the database, in a separate request so that the new code does
	 * the work. Without the pass that request meets the maintenance page,
	 * and the site is left with new files and an old database. This runs
	 * the same step with the pass, until the stored db_version matches the
	 * one the new files expect.
	 *
	 * @param string $pass Freeze bypass secret.
	 * @return bool Whether the database is now at the version the files expect.
	 */
	public static function upgrade_database( $pass ) {
		global $wpdb;

		$wanted = 0;
		// Read the number from the file rather than including it: this
		// process still has the old version loaded, and an OPcache may
		// still hold the old file.
		$source = file_get_contents( ABSPATH . WPINC . '/version.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
		if ( is_string( $source ) && preg_match( '/\$wp_db_version\s*=\s*(\d+)\s*;/', $source, $m ) ) {
			$wanted = (int) $m[1];
		}
		if ( ! $wanted ) {
			return true; // Cannot tell; the page checks will.
		}

		$url = admin_url( 'upgrade.php?step=upgrade_db' );
		for ( $attempt = 0; $attempt < 3; $attempt++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The options cache in this process holds the value from before the update.
			$stored = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'db_version' ) );
			if ( $stored >= $wanted ) {
				return true;
			}
			if ( 2 === $attempt ) {
				break;
			}
			wp_remote_post(
				$url,
				array(
					'timeout'     => 120,
					'redirection' => 0,
					'headers'     => self::headers( $pass ),
					/** This filter is documented in wp-includes/class-wp-http-streams.php */
					'sslverify'   => apply_filters( 'https_local_ssl_verify', false, $url ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
				)
			);
		}

		return false;
	}

	/**
	 * A short-lived session for an administrator, as cookies.
	 *
	 * @return array{user_id:int, token:string, cookies:array}|null
	 */
	private static function admin_session() {
		$admins = get_users(
			array(
				'role'    => 'administrator',
				'number'  => 1,
				'orderby' => 'ID',
				'order'   => 'ASC',
				'fields'  => 'ID',
			)
		);
		if ( ! $admins ) {
			return null;
		}

		$user_id = (int) $admins[0];
		$expires = time() + 5 * MINUTE_IN_SECONDS;
		$token   = WP_Session_Tokens::get_instance( $user_id )->create( $expires );
		$secure  = 'https' === wp_parse_url( admin_url(), PHP_URL_SCHEME );

		return array(
			'user_id' => $user_id,
			'token'   => $token,
			'cookies' => array(
				( $secure ? SECURE_AUTH_COOKIE : AUTH_COOKIE ) => wp_generate_auth_cookie( $user_id, $expires, $secure ? 'secure_auth' : 'auth', $token ),
				LOGGED_IN_COOKIE                                => wp_generate_auth_cookie( $user_id, $expires, 'logged_in', $token ),
			),
		);
	}

	/**
	 * Whether one result is healthy, judged against the same page before
	 * the update.
	 *
	 * @param array      $now    Result after.
	 * @param array|null $before Result before, if there was one.
	 * @return string '' when healthy, otherwise a short reason code.
	 */
	public static function problem( array $now, $before = null ) {
		if ( 0 === $now['code'] ) {
			return 'no_response';
		}
		// wp-admin sends every page to the "Database update required"
		// screen while the database is older than the files.
		if ( $now['code'] >= 300 && $now['code'] < 400 && ! empty( $now['location'] ) && false !== strpos( $now['location'], 'upgrade.php' ) ) {
			return 'database_upgrade_required';
		}
		if ( 'fatal' === $now['marker'] ) {
			return 'fatal_error';
		}
		if ( 'ok' !== $now['marker'] ) {
			return 'did_not_finish';
		}
		if ( $now['code'] >= 500 ) {
			return 'server_error';
		}

		$was = $before ? (int) $before['code'] : 200;
		if ( $now['code'] >= 400 && $was < 400 ) {
			return 'status_changed';
		}

		return '';
	}

	/**
	 * Judge the probe taken before any update.
	 *
	 * There is nothing earlier to compare with, so each page is compared
	 * with itself: a page that already answers 401 or 404 (a private site, a
	 * REST API that has been switched off) is how this site is, not a fault.
	 * What does count is a page that cannot finish - a 5xx, a fatal error,
	 * or no answer at all - because then a check after an update could not
	 * tell whether the update made things worse.
	 *
	 * @param array $results From probe().
	 * @return array<string, string> Name => reason.
	 */
	public static function baseline_problems( array $results ) {
		$problems = array();
		foreach ( $results as $name => $result ) {
			$reason = self::problem( $result, $result );
			if ( '' !== $reason ) {
				$problems[ $name ] = $reason;
			}
		}
		return $problems;
	}

	/**
	 * Whether not a single page answered - which says something about the
	 * server's route to its own address, not about the site.
	 *
	 * @param array $results From probe().
	 * @return string|null The first error message when nothing answered, otherwise null.
	 */
	public static function unreachable( array $results ) {
		$error = null;
		foreach ( $results as $result ) {
			if ( 0 !== (int) $result['code'] ) {
				return null;
			}
			if ( null === $error ) {
				$error = (string) $result['error'];
			}
		}
		return $error;
	}

	/**
	 * Judge a whole probe.
	 *
	 * @param array      $results  From probe().
	 * @param array|null $baseline From probe() before the update.
	 * @return array<string, string> Name => reason, empty when everything is healthy.
	 */
	public static function problems( array $results, $baseline = null ) {
		$problems = array();
		foreach ( $results as $name => $result ) {
			$before = ( $baseline && isset( $baseline[ $name ] ) ) ? $baseline[ $name ] : null;
			$reason = self::problem( $result, $before );
			if ( '' !== $reason ) {
				$problems[ $name ] = $reason;
			}
		}
		return $problems;
	}
}
