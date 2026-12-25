<?php
/**
 * Works out what there is to update.
 *
 * Items are described as plain arrays so they can be stored in a job and
 * shown on the settings screen. The update offer objects themselves are
 * fetched again from WordPress's update transients at the moment each item
 * is applied (see offer()), so a window always applies the offer WordPress
 * currently has, not a copy that may have gone stale.
 *
 * @package TakumiAutopilot
 */

defined( 'ABSPATH' ) || exit;

class TKAutopilot_Pending {

	const SKIP_SELF         = 'self';
	const SKIP_HELD         = 'held';
	const SKIP_VCS          = 'vcs';
	const SKIP_REQUIREMENTS = 'requirements';
	const SKIP_NO_PACKAGE   = 'no_package';
	const SKIP_READ_ONLY    = 'read_only';

	/** Seconds WordPress.org gets to answer an update check. */
	const CHECK_TIMEOUT = 30;

	/**
	 * The reasons for skipping an update that only a person can remove.
	 * (The others take care of themselves: a held update is tried again,
	 * and this plugin is updated by WordPress.)
	 *
	 * @return string[]
	 */
	public static function needs_a_person() {
		return array( self::SKIP_VCS, self::SKIP_REQUIREMENTS, self::SKIP_NO_PACKAGE, self::SKIP_READ_ONLY );
	}

	/**
	 * Whether WordPress would write into a folder without asking for FTP
	 * details. It asks itself the same before every update, and when the
	 * answer is no it skips the update without a word.
	 *
	 * Asked per folder, so that a WordPress folder the host keeps read-only
	 * costs the site its core updates and nothing else: plugins, themes and
	 * translations in a writable wp-content are still updated.
	 *
	 * @param string $context Folder the update goes into.
	 * @param bool   $relaxed Whether files owned by another user are acceptable.
	 */
	private static function can_write( $context, $relaxed = false ) {
		static $known = array();

		$key = $context . '|' . (int) $relaxed;
		if ( ! isset( $known[ $key ] ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			$known[ $key ] = 'direct' === get_filesystem_method( array(), $context, $relaxed );
		}
		return $known[ $key ];
	}

	public static function load_admin_includes() {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/update.php';
	}

	/**
	 * Ask WordPress.org what is new, now rather than whenever the twelve-hour
	 * cache happens to expire - and find out whether it answered.
	 *
	 * WordPress's own check functions return nothing, and a check that failed
	 * leaves the same empty list behind as a site with nothing to update. A
	 * server that cannot reach WordPress.org would then look fully up to date
	 * for ever. So the requests are watched as they go out.
	 *
	 * Two things are pinned for the length of the check, so that it behaves
	 * the same whether WP-Cron, WP-CLI or the settings screen started it:
	 *
	 *   - WordPress is told this is not a cron request. During cron,
	 *     wp_version_check() goes on to start WordPress's own background
	 *     updater, which has no business running inside this window.
	 *   - The requests get the timeout WordPress uses in the background.
	 *     Outside cron it allows about three seconds, and a slow answer would
	 *     count as no updates.
	 *
	 * @return array{ok:bool, failed:string[], error:string}
	 */
	public static function refresh() {
		self::load_admin_includes();

		$seen   = array();
		$errors = array();

		$watch = function ( $response, $context, $transport, $args, $url ) use ( &$seen, &$errors ) {
			$kind = self::check_kind( $url );
			if ( 'response' !== $context || '' === $kind ) {
				return;
			}
			if ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
				// WordPress tries plain HTTP when HTTPS fails; one answer is enough.
				$seen[ $kind ] = true;
				unset( $errors[ $kind ] );
			} elseif ( empty( $seen[ $kind ] ) ) {
				$seen[ $kind ]   = false;
				$errors[ $kind ] = is_wp_error( $response )
					? $response->get_error_message()
					: 'HTTP ' . (int) wp_remote_retrieve_response_code( $response );
			}
		};

		$patience = function ( $args, $url ) {
			if ( '' !== self::check_kind( $url ) && ( ! isset( $args['timeout'] ) || $args['timeout'] < self::CHECK_TIMEOUT ) ) {
				$args['timeout'] = self::CHECK_TIMEOUT;
			}
			return $args;
		};

		add_action( 'http_api_debug', $watch, 10, 5 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
		add_filter( 'http_request_args', $patience, 10, 2 );
		add_filter( 'wp_doing_cron', '__return_false', PHP_INT_MAX );

		try {
			wp_clean_update_cache();
			wp_version_check( array(), true );
			wp_update_plugins();
			wp_update_themes();
		} finally {
			remove_action( 'http_api_debug', $watch, 10 );
			remove_filter( 'http_request_args', $patience, 10 );
			remove_filter( 'wp_doing_cron', '__return_false', PHP_INT_MAX );
		}

		// Only a request that was seen to fail counts. A check nobody saw go
		// out was answered by something else on the site, and there is no
		// evidence here that it went wrong.
		$failed = array_keys( $errors );

		return array(
			'ok'     => ! $failed,
			'failed' => $failed,
			'error'  => $failed ? (string) reset( $errors ) : '',
		);
	}

	/**
	 * Which update check a URL belongs to: "core", "plugins", "themes", or ''
	 * for any other request.
	 *
	 * @param string $url Request URL.
	 */
	private static function check_kind( $url ) {
		if ( 'api.wordpress.org' !== wp_parse_url( (string) $url, PHP_URL_HOST ) ) {
			return '';
		}
		$path = (string) wp_parse_url( (string) $url, PHP_URL_PATH );
		if ( 0 === strpos( $path, '/core/version-check/' ) ) {
			return 'core';
		}
		if ( 0 === strpos( $path, '/plugins/update-check/' ) ) {
			return 'plugins';
		}
		if ( 0 === strpos( $path, '/themes/update-check/' ) ) {
			return 'themes';
		}
		return '';
	}

	/**
	 * Everything that has an update, and everything that was left out and why.
	 *
	 * An update on hold is left out until its next try is due. Updates that
	 * are due for another try are not mixed with fresh ones: a rollback undoes
	 * everything applied in the same window, so a version that has already
	 * broken the site once gets a window to itself, after the fresh updates
	 * are safely in.
	 *
	 * @param bool $held_only Collect only the held updates that are due for another try.
	 * @return array{items:array, skipped:array, offered:array<string,string>, is_retry:bool}
	 */
	public static function collect( $held_only = false ) {
		self::load_admin_includes();

		$items   = array();
		$skipped = array();
		$retries = array();
		$offered = array();
		$held    = TKAutopilot_Window::held();

		$add = function ( array $item ) use ( &$items, &$skipped, &$retries, &$offered, $held ) {
			$offered[ $item['key'] ] = $item['to'];

			if ( isset( $held[ $item['key'] ] ) && $held[ $item['key'] ]['to'] === $item['to'] ) {
				if ( empty( $item['skip'] ) && TKAutopilot_Window::retry_due( $held[ $item['key'] ] ) ) {
					$retries[] = $item;
					return;
				}
				$item['skip'] = self::SKIP_HELD;
				$skipped[]    = $item;
				return;
			}
			if ( ! empty( $item['skip'] ) ) {
				$skipped[] = $item;
				return;
			}
			$items[] = $item;
		};

		// Core first: plugin and theme offers depend on the WordPress
		// version, and a broken core is the thing most worth knowing about
		// before anything else is touched.
		$core = self::core_offer();
		if ( $core ) {
			$item = array(
				'key'  => 'core',
				'type' => 'core',
				'id'   => 'core',
				'name' => 'WordPress',
				'from' => wp_get_wp_version(),
				'to'   => $core->current,
			);
			if ( ! self::core_requirements_met( $core ) ) {
				$item['skip'] = self::SKIP_REQUIREMENTS;
			} elseif ( self::is_vcs( ABSPATH ) ) {
				$item['skip'] = self::SKIP_VCS;
			} elseif ( ! self::can_write( ABSPATH, isset( $core->new_files ) && ! $core->new_files ) ) {
				$item['skip'] = self::SKIP_READ_ONLY;
			}
			$add( $item );
		}

		$plugins = get_plugins();
		$offers  = get_site_transient( 'update_plugins' );
		if ( is_object( $offers ) && ! empty( $offers->response ) ) {
			foreach ( $offers->response as $file => $offer ) {
				if ( ! isset( $plugins[ $file ] ) ) {
					continue;
				}
				$item = array(
					'key'  => 'plugin:' . $file,
					'type' => 'plugin',
					'id'   => $file,
					'name' => $plugins[ $file ]['Name'],
					'from' => $plugins[ $file ]['Version'],
					'to'   => isset( $offer->new_version ) ? (string) $offer->new_version : '',
				);
				if ( TKAUTOPILOT_BASENAME === $file ) {
					// Never inside a window: the code running the window would
					// be replaced underneath itself. WordPress's own
					// auto-updater updates this plugin instead (see
					// TKAutopilot_Scheduler::filter_auto_update_plugin()).
					$item['skip'] = self::SKIP_SELF;
				} elseif ( empty( $offer->package ) ) {
					// An update is announced but there is nothing to download:
					// typically a paid plugin whose licence is not active here.
					$item['skip'] = self::SKIP_NO_PACKAGE;
				} elseif ( ! empty( $offer->requires_php ) && ! is_php_version_compatible( $offer->requires_php ) ) {
					$item['skip'] = self::SKIP_REQUIREMENTS;
				} elseif ( self::is_vcs( dirname( WP_PLUGIN_DIR . '/' . $file ) ) && false !== strpos( $file, '/' ) ) {
					$item['skip'] = self::SKIP_VCS;
				} elseif ( ! self::can_write( WP_PLUGIN_DIR ) ) {
					$item['skip'] = self::SKIP_READ_ONLY;
				}
				$add( $item );
			}
		}

		$offers = get_site_transient( 'update_themes' );
		if ( is_object( $offers ) && ! empty( $offers->response ) ) {
			foreach ( $offers->response as $stylesheet => $offer ) {
				$theme = wp_get_theme( $stylesheet );
				if ( ! $theme->exists() ) {
					continue;
				}
				$offer = (array) $offer;
				$item  = array(
					'key'  => 'theme:' . $stylesheet,
					'type' => 'theme',
					'id'   => $stylesheet,
					'name' => $theme->get( 'Name' ),
					'from' => $theme->get( 'Version' ),
					'to'   => isset( $offer['new_version'] ) ? (string) $offer['new_version'] : '',
				);
				if ( empty( $offer['package'] ) ) {
					$item['skip'] = self::SKIP_NO_PACKAGE;
				} elseif ( ! empty( $offer['requires_php'] ) && ! is_php_version_compatible( $offer['requires_php'] ) ) {
					$item['skip'] = self::SKIP_REQUIREMENTS;
				} elseif ( self::is_vcs( $theme->get_stylesheet_directory() ) ) {
					$item['skip'] = self::SKIP_VCS;
				} elseif ( ! self::can_write( get_theme_root( $stylesheet ) ) ) {
					$item['skip'] = self::SKIP_READ_ONLY;
				}
				$add( $item );
			}
		}

		// Translations are applied as one item. They are many, small, and
		// almost never the cause of a broken site; checking the site after
		// each of them would only make the window longer.
		$translations = wp_get_translation_updates();
		if ( ! empty( $translations ) ) {
			$add(
				array(
					'key'   => 'translations',
					'type'  => 'translation',
					'id'    => 'translations',
					'name'  => 'Translations',
					'from'  => '',
					'to'    => self::translations_fingerprint( $translations ),
					'count' => count( $translations ),
				)
			);
		}

		$is_retry = false;
		if ( $held_only || ! $items ) {
			$is_retry = (bool) $retries;
			$items    = $retries;
		} else {
			foreach ( $retries as $item ) {
				$item['skip'] = self::SKIP_HELD;
				$skipped[]    = $item;
			}
		}

		return array(
			'items'    => $items,
			'skipped'  => $skipped,
			'offered'  => $offered,
			'is_retry' => $is_retry,
		);
	}

	/**
	 * The newest core version this server can run, in the site's language
	 * when WordPress.org offers one.
	 *
	 * @return object|null
	 */
	public static function core_offer() {
		$from = get_site_transient( 'update_core' );
		if ( ! is_object( $from ) || empty( $from->updates ) ) {
			return null;
		}

		$locale = get_locale();
		$best   = null;
		foreach ( $from->updates as $offer ) {
			if ( ! isset( $offer->response, $offer->current ) || ! in_array( $offer->response, array( 'upgrade', 'autoupdate' ), true ) ) {
				continue;
			}
			if ( version_compare( $offer->current, wp_get_wp_version(), '<=' ) ) {
				continue;
			}
			if ( isset( $offer->locale ) && $offer->locale !== $locale && 'en_US' !== $offer->locale ) {
				continue;
			}
			if ( null === $best
				|| version_compare( $offer->current, $best->current, '>' )
				|| ( version_compare( $offer->current, $best->current, '=' ) && isset( $offer->locale ) && $offer->locale === $locale )
			) {
				$best = $offer;
			}
		}

		return $best;
	}

	private static function core_requirements_met( $offer ) {
		global $wpdb;

		if ( ! empty( $offer->php_version ) && version_compare( PHP_VERSION, $offer->php_version, '<' ) ) {
			return false;
		}
		if ( ! empty( $offer->mysql_version ) && ! $wpdb->is_mysql ) {
			return true;
		}
		if ( ! empty( $offer->mysql_version ) && version_compare( $wpdb->db_version(), $offer->mysql_version, '<' ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Whether a directory, or one of its parents up to ABSPATH, is under
	 * version control. Updating a working copy would throw away whatever
	 * the developer has in it, so such items are left alone and listed as
	 * skipped instead.
	 *
	 * @param string $dir Directory.
	 */
	public static function is_vcs( $dir ) {
		$dir  = untrailingslashit( wp_normalize_path( $dir ) );
		$stop = untrailingslashit( wp_normalize_path( dirname( ABSPATH ) ) );

		while ( $dir && strlen( $dir ) > strlen( $stop ) ) {
			foreach ( array( '.git', '.svn', '.hg', '.bzr' ) as $vcs ) {
				if ( file_exists( $dir . '/' . $vcs ) ) {
					return true;
				}
			}
			$parent = dirname( $dir );
			if ( $parent === $dir ) {
				break;
			}
			$dir = $parent;
		}

		/** This filter is documented in wp-admin/includes/class-wp-automatic-updater.php */
		return (bool) apply_filters( 'automatic_updates_is_vcs_checkout', false, $dir ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
	}

	/**
	 * A stable string for a set of translation offers, so a held set of
	 * translations is retried once the set changes.
	 *
	 * @param array $translations Offers.
	 */
	private static function translations_fingerprint( array $translations ) {
		$parts = array();
		foreach ( $translations as $t ) {
			$parts[] = $t->type . ':' . $t->slug . ':' . $t->language . ':' . $t->version . ':' . ( isset( $t->updated ) ? $t->updated : '' );
		}
		sort( $parts );
		return substr( md5( implode( '|', $parts ) ), 0, 12 );
	}

	/**
	 * The live update offer for an item, or null if WordPress no longer has one.
	 *
	 * @param array $item Item from collect().
	 * @return object|array|null Translations return an array of offers.
	 */
	public static function offer( array $item ) {
		self::load_admin_includes();

		switch ( $item['type'] ) {
			case 'core':
				$offer = self::core_offer();
				return ( $offer && $offer->current === $item['to'] ) ? $offer : null;

			case 'plugin':
				$offers = get_site_transient( 'update_plugins' );
				return isset( $offers->response[ $item['id'] ] ) ? $offers->response[ $item['id'] ] : null;

			case 'theme':
				$offers = get_site_transient( 'update_themes' );
				return isset( $offers->response[ $item['id'] ] ) ? (object) $offers->response[ $item['id'] ] : null;

			case 'translation':
				$offers = wp_get_translation_updates();
				return $offers ? $offers : null;
		}

		return null;
	}

	/**
	 * Paths an item's update writes to. These are what the restore point
	 * copies, and what a rollback puts back.
	 *
	 * @param array $item Item from collect().
	 * @return string[] Absolute paths, files or directories.
	 */
	public static function paths_for( array $item ) {
		switch ( $item['type'] ) {
			case 'core':
				$paths = array( ABSPATH . 'wp-admin', ABSPATH . WPINC );
				foreach ( (array) glob( ABSPATH . '*.php' ) as $file ) {
					// wp-config.php is the site's own file, not WordPress's,
					// and a core update never writes to it.
					if ( 'wp-config.php' !== basename( $file ) ) {
						$paths[] = $file;
					}
				}
				foreach ( array( 'license.txt', 'readme.html' ) as $file ) {
					if ( is_file( ABSPATH . $file ) ) {
						$paths[] = ABSPATH . $file;
					}
				}
				// A localized core package also writes its translations
				// into wp-content/languages.
				if ( is_dir( WP_LANG_DIR ) ) {
					$paths[] = WP_LANG_DIR;
				}
				return $paths;

			case 'plugin':
				return array( false === strpos( $item['id'], '/' ) ? WP_PLUGIN_DIR . '/' . $item['id'] : WP_PLUGIN_DIR . '/' . dirname( $item['id'] ) );

			case 'theme':
				return array( get_theme_root( $item['id'] ) . '/' . $item['id'] );

			case 'translation':
				return is_dir( WP_LANG_DIR ) ? array( WP_LANG_DIR ) : array();
		}

		return array();
	}
}
