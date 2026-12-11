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

	public static function load_admin_includes() {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/update.php';
	}

	/**
	 * Ask WordPress.org what is new, now rather than whenever the twelve-hour
	 * cache happens to expire.
	 */
	public static function refresh() {
		self::load_admin_includes();

		wp_clean_update_cache();
		wp_version_check( array(), true );
		wp_update_plugins();
		wp_update_themes();
	}

	/**
	 * Everything that has an update, and everything that was left out and why.
	 *
	 * @return array{items:array, skipped:array}
	 */
	public static function collect() {
		self::load_admin_includes();

		$items   = array();
		$skipped = array();
		$held    = TKAutopilot_Window::held();

		$add = function ( array $item ) use ( &$items, &$skipped, $held ) {
			if ( isset( $held[ $item['key'] ] ) && $held[ $item['key'] ]['to'] === $item['to'] ) {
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
				} elseif ( ! empty( $offer->requires_php ) && ! is_php_version_compatible( $offer->requires_php ) ) {
					$item['skip'] = self::SKIP_REQUIREMENTS;
				} elseif ( self::is_vcs( dirname( WP_PLUGIN_DIR . '/' . $file ) ) && false !== strpos( $file, '/' ) ) {
					$item['skip'] = self::SKIP_VCS;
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
				if ( ! empty( $offer['requires_php'] ) && ! is_php_version_compatible( $offer['requires_php'] ) ) {
					$item['skip'] = self::SKIP_REQUIREMENTS;
				} elseif ( self::is_vcs( $theme->get_stylesheet_directory() ) ) {
					$item['skip'] = self::SKIP_VCS;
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

		return array(
			'items'   => $items,
			'skipped' => $skipped,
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
