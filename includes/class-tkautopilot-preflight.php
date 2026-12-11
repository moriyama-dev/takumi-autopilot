<?php
/**
 * Preflight: can this site be updated safely right now?
 *
 * The rule is simple. If a rollback could not be guaranteed, the update does
 * not start. An update without a working way back is exactly the gamble this
 * plugin exists to remove, so on a server where something essential is
 * missing it refuses, says why, and leaves WordPress's own auto-updates in
 * charge (see TKAutopilot_Scheduler::takeover()).
 *
 * Capabilities are measured, not inferred. Whether rename() works between
 * two folders, or whether the database user may rename tables, depends on
 * mounts and grants that no setting reveals, so each is tried on a small
 * throwaway canary.
 *
 * @package TakumiAutopilot
 */

defined( 'ABSPATH' ) || exit;

class TKAutopilot_Preflight {

	const PASS = 'pass';
	const WARN = 'warn';
	const FAIL = 'fail';

	/** Extra room for downloading and unpacking packages. */
	const HEADROOM_BYTES = 157286400; // 150 MB.

	/**
	 * Run every check.
	 *
	 * @param array $items Items about to be updated, from TKAutopilot_Pending::collect().
	 * @return array{ok:bool, checks:array<string, array{status:string, data:array}>}
	 */
	public static function run( array $items = array() ) {
		$checks = array();

		$checks['multisite'] = is_multisite() ? self::fail() : self::pass();

		$checks['file_mods'] = ( defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS ) ? self::fail() : self::pass();

		// A site owner (or host) who switched WordPress's updater off on
		// purpose has made a decision this plugin should not overrule.
		$checks['updater_disabled'] = ( defined( 'AUTOMATIC_UPDATER_DISABLED' ) && AUTOMATIC_UPDATER_DISABLED ) ? self::fail() : self::pass();

		require_once ABSPATH . 'wp-admin/includes/file.php';
		$method                       = get_filesystem_method( array(), WP_CONTENT_DIR );
		$checks['filesystem_method'] = 'direct' === $method ? self::pass() : self::fail( array( 'method' => $method ) );

		$work                = TKAutopilot_Guard::ensure_work_dir();
		$checks['work_dir'] = $work ? self::pass() : self::fail( array( 'path' => TKAutopilot_Guard::work_dir() ) );

		$checks['guard_loader'] = TKAutopilot_Guard::loader_installed() ? self::pass() : self::warn( array( 'path' => TKAutopilot_Guard::loader_path() ) );

		$paths = self::target_paths( $items );

		$checks['rename'] = $work ? self::check_rename( $paths ) : self::fail();
		$checks['db']     = self::check_database();
		$checks['disk']   = $work ? self::check_disk( $paths ) : self::fail();

		$ok = true;
		foreach ( $checks as $check ) {
			if ( self::FAIL === $check['status'] ) {
				$ok = false;
			}
		}

		return array(
			'ok'     => $ok,
			'checks' => $checks,
		);
	}

	private static function pass( array $data = array() ) {
		return array(
			'status' => self::PASS,
			'data'   => $data,
		);
	}

	private static function warn( array $data = array() ) {
		return array(
			'status' => self::WARN,
			'data'   => $data,
		);
	}

	private static function fail( array $data = array() ) {
		return array(
			'status' => self::FAIL,
			'data'   => $data,
		);
	}

	/**
	 * Paths the restore point will copy, with how.
	 *
	 * @param array $items Items.
	 * @return array<string, string> Path => TKAutopilot_Restore_Point::METHOD_*.
	 */
	public static function target_paths( array $items ) {
		$paths = array();
		foreach ( $items as $item ) {
			$method = in_array( $item['type'], array( 'plugin', 'theme' ), true )
				? TKAutopilot_Restore_Point::METHOD_LINK
				: TKAutopilot_Restore_Point::METHOD_COPY;
			foreach ( TKAutopilot_Pending::paths_for( $item ) as $path ) {
				$paths[ $path ] = $method;
			}
		}
		return $paths;
	}

	/**
	 * Try a rename from the working directory into every folder a rollback
	 * will rename into. rename() only works within one filesystem, and a
	 * plugins folder mounted from somewhere else is not unusual on managed
	 * hosts and in containers.
	 *
	 * @param array $paths Target paths.
	 */
	private static function check_rename( array $paths ) {
		$parents = array();
		foreach ( array_keys( $paths ) as $path ) {
			$parents[ dirname( $path ) ] = true;
		}
		if ( ! $parents ) {
			$parents[ WP_PLUGIN_DIR ] = true;
		}

		$failed = array();
		foreach ( array_keys( $parents ) as $parent ) {
			$canary = TKAutopilot_Guard::work_dir() . '/canary-' . bin2hex( random_bytes( 4 ) );
			$there  = $parent . '/.tkautopilot-canary-' . bin2hex( random_bytes( 4 ) );

			// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- A canary for the exact primitive the rollback uses.
			$ok = @mkdir( $canary )
				&& @rename( $canary, $there )
				&& @rename( $there, $canary );
			@rmdir( $canary );
			@rmdir( $there );
			// phpcs:enable

			if ( ! $ok ) {
				$failed[] = $parent;
			}
		}

		return $failed ? self::fail( array( 'paths' => $failed ) ) : self::pass();
	}

	/**
	 * The database user must be able to create, rename and drop tables, and
	 * no site table may carry a trigger: RENAME TABLE moves triggers along
	 * with the table, so a rollback would quietly lose them.
	 */
	private static function check_database() {
		global $wpdb;

		$a = TKAutopilot_State::table_prefix() . 'canary_a';
		$b = TKAutopilot_State::table_prefix() . 'canary_b';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed identifiers built from $wpdb->prefix.
		$wpdb->query( "DROP TABLE IF EXISTS `{$a}`, `{$b}`" );
		$suppress = $wpdb->suppress_errors( true );
		$ok       = false !== $wpdb->query( "CREATE TABLE `{$a}` ( id INT NOT NULL, PRIMARY KEY ( id ) )" )
			&& false !== $wpdb->query( "RENAME TABLE `{$a}` TO `{$b}`" )
			&& false !== $wpdb->query( "DROP TABLE `{$b}`" );
		$error    = $wpdb->last_error;
		$wpdb->suppress_errors( $suppress );
		$wpdb->query( "DROP TABLE IF EXISTS `{$a}`, `{$b}`" );
		// phpcs:enable

		if ( ! $ok ) {
			return self::fail( array( 'error' => $error ) );
		}

		$triggers = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table names are built from $wpdb->prefix and constants.
			$wpdb->prepare(
				'SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE EVENT_OBJECT_SCHEMA = %s AND EVENT_OBJECT_TABLE LIKE %s',
				DB_NAME,
				$wpdb->esc_like( $wpdb->prefix ) . '%'
			)
		);
		if ( $triggers > 0 ) {
			return self::fail( array( 'triggers' => $triggers ) );
		}

		return self::pass( array( 'bytes' => self::database_bytes() ) );
	}

	/**
	 * Size of the site's tables. The copies the restore point makes take
	 * about as much again, in the database's own storage, which PHP cannot
	 * measure. Shown so the administrator knows.
	 */
	public static function database_bytes() {
		global $wpdb;
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table names are built from $wpdb->prefix and constants.
			$wpdb->prepare(
				'SELECT COALESCE( SUM( DATA_LENGTH + INDEX_LENGTH ), 0 ) FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME LIKE %s',
				DB_NAME,
				$wpdb->esc_like( $wpdb->prefix ) . '%'
			)
		);
	}

	/**
	 * Enough free space for the file copies plus room to unpack updates.
	 *
	 * Hard links cost nothing, so linked paths are only counted when the
	 * filesystem refuses links.
	 *
	 * @param array $paths Target paths.
	 */
	private static function check_disk( array $paths ) {
		$links = self::links_work();
		$need  = self::HEADROOM_BYTES;
		foreach ( $paths as $path => $method ) {
			if ( TKAutopilot_Restore_Point::METHOD_COPY === $method || ! $links ) {
				$need += self::size_of( $path );
			}
		}

		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( TKAutopilot_Guard::work_dir() ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Disabled on some hosts.
		$data = array(
			'need' => $need,
			'free' => false === $free ? null : (int) $free,
		);

		if ( false === $free ) {
			// Cannot measure. Not a reason to refuse: a full disk makes the
			// restore point fail to build, and that aborts before anything
			// has been updated.
			return self::warn( $data );
		}

		return $free >= $need ? self::pass( $data ) : self::fail( $data );
	}

	private static function links_work() {
		$dir = TKAutopilot_Guard::work_dir();
		$a   = $dir . '/link-a-' . bin2hex( random_bytes( 4 ) );
		$b   = $dir . '/link-b-' . bin2hex( random_bytes( 4 ) );

		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged
		$ok = false !== @file_put_contents( $a, 'x' ) && @link( $a, $b );
		@unlink( $a );
		@unlink( $b );
		// phpcs:enable

		return $ok;
	}

	/**
	 * @param string $path File or folder.
	 */
	public static function size_of( $path ) {
		if ( is_file( $path ) ) {
			return (int) filesize( $path );
		}
		if ( ! is_dir( $path ) ) {
			return 0;
		}

		$bytes = 0;
		$it    = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $path, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			if ( $file->isFile() && ! $file->isLink() ) {
				$bytes += $file->getSize();
			}
		}
		return $bytes;
	}
}
