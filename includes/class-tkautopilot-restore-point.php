<?php
/**
 * The restore point: what a rollback goes back to.
 *
 * The design goal is that rolling back is a moment, not a process. A restore
 * that unpacks an archive can fail half way and leave a site that is neither
 * the old one nor the new one. So the restore point is built in a form that
 * can be swapped in with renames:
 *
 *   Database  Every table of the site is copied, inside the same database,
 *             to a table with this plugin's prefix. Rolling back is a single
 *             RENAME TABLE statement, which MySQL applies atomically: no
 *             request ever sees half of the tables swapped.
 *
 *   Files     Only the paths an update writes to are copied: the plugin or
 *             theme folder being updated, wp-admin, wp-includes and the root
 *             PHP files for a core update, and the languages folder. Rolling
 *             back is a rename() per path.
 *
 * Plugin and theme folders are hard-linked rather than copied when the
 * filesystem allows it, which costs neither time nor space. That is only safe
 * because WordPress replaces a plugin or theme by moving the old folder away
 * and writing new files, so the linked originals are never written to.
 * Core and translation updates are different: they overwrite files in place,
 * and an in-place write through one hard link changes the restore point's
 * copy too. Those paths are always copied.
 *
 * Everything in this class must also work at must-use time, when an expired
 * window is recovered before plugins are loaded: no translation calls, no
 * pluggable functions.
 *
 * @package TakumiAutopilot
 */

defined( 'ABSPATH' ) || exit;

class TKAutopilot_Restore_Point {

	const STATE_KEY = 'restore_point';

	/** Rows copied per statement for tables with an integer primary key. */
	const ROWS_PER_CHUNK = 5000;

	/** Paths an update may write to, and how to snapshot them. */
	const METHOD_LINK = 'link';
	const METHOD_COPY = 'copy';

	/**
	 * @return array|null
	 */
	public static function current() {
		$rp = TKAutopilot_State::get( self::STATE_KEY );
		return is_array( $rp ) ? $rp : null;
	}

	private static function save( array $rp ) {
		TKAutopilot_State::set( self::STATE_KEY, $rp );
	}

	/**
	 * Start a restore point.
	 *
	 * @param array $paths Map of absolute path => METHOD_* constant.
	 * @return array The new manifest.
	 */
	public static function begin( array $paths ) {
		$id  = bin2hex( random_bytes( 6 ) );
		$dir = TKAutopilot_Guard::work_dir() . '/rp-' . $id;

		$entries = array();
		foreach ( $paths as $path => $method ) {
			$path = untrailingslashit( wp_normalize_path( $path ) );
			if ( ! file_exists( $path ) ) {
				continue;
			}
			$entries[] = array(
				'live'   => $path,
				'snap'   => $dir . '/' . count( $entries ),
				'kind'   => is_dir( $path ) ? 'dir' : 'file',
				'method' => $method,
				'done'   => false,
				'list'   => '',
				'offset' => 0,
			);
		}

		$tables = array();
		foreach ( self::site_tables() as $table ) {
			$tables[ $table ] = array(
				'snap'   => self::derived_name( 'rp', $id, $table ),
				'old'    => self::derived_name( 'old', $id, $table ),
				'fks'    => self::foreign_keys( $table ),
				'copied' => false,
				'last'   => null,
			);
		}

		$rp = array(
			'id'      => $id,
			'created' => time(),
			'status'  => 'building',
			'dir'     => $dir,
			'tables'  => $tables,
			'paths'   => $entries,
		);
		self::save( $rp );

		return $rp;
	}

	/**
	 * Tables that make up the site: every base table with the site's prefix,
	 * except this plugin's own.
	 *
	 * @return string[]
	 */
	public static function site_tables() {
		global $wpdb;

		$like = $wpdb->esc_like( $wpdb->prefix ) . '%';
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( 'SHOW FULL TABLES WHERE Table_type = %s AND `Tables_in_' . DB_NAME . '` LIKE %s', 'BASE TABLE', $like ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The column name SHOW FULL TABLES uses contains the database name.
			ARRAY_N
		);

		$tables = array();
		foreach ( (array) $rows as $row ) {
			if ( ! TKAutopilot_State::is_own_table( $row[0] ) ) {
				$tables[] = $row[0];
			}
		}
		sort( $tables );

		return $tables;
	}

	/**
	 * A table name derived from an original, short enough for MySQL's
	 * 64-character limit however long the original is.
	 *
	 * @param string $kind  "rp" or "old".
	 * @param string $id    Restore point id.
	 * @param string $table Original name.
	 */
	private static function derived_name( $kind, $id, $table ) {
		return TKAutopilot_State::table_prefix() . $kind . '_' . substr( md5( $id . '|' . $table ), 0, 16 );
	}

	/**
	 * FOREIGN KEY clauses of a table, as written by SHOW CREATE TABLE.
	 *
	 * CREATE TABLE ... LIKE does not copy foreign keys, so a restored table
	 * would silently lose them. They are recorded here and added back after
	 * a rollback.
	 *
	 * @param string $table Table.
	 * @return string[]
	 */
	private static function foreign_keys( $table ) {
		global $wpdb;

		$row = $wpdb->get_row( 'SHOW CREATE TABLE `' . esc_sql( $table ) . '`', ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Identifier from SHOW TABLES.
		if ( ! $row || empty( $row[1] ) ) {
			return array();
		}

		preg_match_all( '/^\s*(CONSTRAINT\s+`[^`]+`\s+FOREIGN KEY\s.*?),?$/m', $row[1], $m );
		return $m[1];
	}

	/**
	 * Build the restore point a little at a time.
	 *
	 * @param float $deadline microtime() by which to return.
	 * @return bool True once the restore point is complete.
	 */
	public static function build_step( $deadline ) {
		$rp = self::current();
		if ( ! $rp || 'building' !== $rp['status'] ) {
			return true;
		}

		do {
			$did = self::copy_next_table_chunk( $rp );
			if ( ! $did ) {
				$did = self::copy_next_file_chunk( $rp, $deadline );
			}
			self::save( $rp );

			if ( ! $did ) {
				$rp['status'] = 'ready';
				$rp['ready']  = time();
				self::save( $rp );
				return true;
			}
		} while ( microtime( true ) < $deadline );

		return false;
	}

	/**
	 * @param array $rp Manifest, updated in place.
	 * @return bool False when every table is already copied.
	 * @throws RuntimeException When MySQL refuses.
	 */
	private static function copy_next_table_chunk( array &$rp ) {
		global $wpdb;

		foreach ( $rp['tables'] as $table => &$t ) {
			if ( $t['copied'] ) {
				continue;
			}

			$src  = '`' . esc_sql( $table ) . '`';
			$dest = '`' . esc_sql( $t['snap'] ) . '`';

			if ( null === $t['last'] ) {
				$wpdb->query( "DROP TABLE IF EXISTS {$dest}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Identifiers built from SHOW TABLES and a hash.
				if ( false === $wpdb->query( "CREATE TABLE {$dest} LIKE {$src}" ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
					throw new RuntimeException( esc_html( 'create_table_failed:' . $table . ':' . $wpdb->last_error ) );
				}
				$t['last'] = '';
			}

			$columns = self::copyable_columns( $table );
			$pk      = self::integer_primary_key( $table );

			if ( ! $pk ) {
				// No key to walk: one statement. MySQL does the work without
				// passing rows through PHP, so memory stays flat either way.
				//
				// Emptied first, because this may be a second attempt: a
				// process that died after the copy but before it was noted
				// down would otherwise leave every row in the copy twice.
				$wpdb->query( "DELETE FROM {$dest}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
				if ( false === $wpdb->query( "INSERT INTO {$dest} ( {$columns} ) SELECT {$columns} FROM {$src}" ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
					throw new RuntimeException( esc_html( 'copy_failed:' . $table . ':' . $wpdb->last_error ) );
				}
				$t['copied'] = true;
				return true;
			}

			$after = '' === $t['last'] ? null : (int) $t['last'];
			$where = null === $after ? '1=1' : $wpdb->prepare( "`{$pk}` > %d", $after ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			$upper = $wpdb->get_var( "SELECT `{$pk}` FROM {$src} WHERE {$where} ORDER BY `{$pk}` LIMIT 1 OFFSET " . ( self::ROWS_PER_CHUNK - 1 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$range = null === $upper ? $where : $where . $wpdb->prepare( " AND `{$pk}` <= %d", (int) $upper ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			// The same precaution as above, for one range of the key: on a
			// second attempt the rows may already be there, in part or in full.
			$wpdb->query( "DELETE FROM {$dest} WHERE {$range}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

			if ( false === $wpdb->query( "INSERT INTO {$dest} ( {$columns} ) SELECT {$columns} FROM {$src} WHERE {$range}" ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
				throw new RuntimeException( esc_html( 'copy_failed:' . $table . ':' . $wpdb->last_error ) );
			}

			if ( null === $upper ) {
				$t['copied'] = true;
			} else {
				$t['last'] = (string) $upper;
			}
			return true;
		}
		unset( $t );

		return false;
	}

	/**
	 * Column list without generated columns, which MySQL refuses to insert into.
	 *
	 * @param string $table Table.
	 */
	private static function copyable_columns( $table ) {
		global $wpdb;

		$cols = array();
		foreach ( (array) $wpdb->get_results( 'SHOW COLUMNS FROM `' . esc_sql( $table ) . '`' ) as $col ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			if ( false !== stripos( (string) $col->Extra, 'GENERATED' ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL column name.
				continue;
			}
			$cols[] = '`' . str_replace( '`', '``', $col->Field ) . '`'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		}

		return implode( ', ', $cols );
	}

	/**
	 * The name of a single-column integer primary key, or '' if the table
	 * has none. Only such keys can be walked in ranges.
	 *
	 * @param string $table Table.
	 */
	private static function integer_primary_key( $table ) {
		global $wpdb;

		$keys = (array) $wpdb->get_results( 'SHOW KEYS FROM `' . esc_sql( $table ) . "` WHERE Key_name = 'PRIMARY'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		if ( 1 !== count( $keys ) ) {
			return '';
		}

		$column = $keys[0]->Column_name; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$type   = $wpdb->get_row( $wpdb->prepare( 'SHOW COLUMNS FROM `' . esc_sql( $table ) . '` LIKE %s', $column ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared

		if ( ! $type || ! preg_match( '/int/i', $type->Type ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			return '';
		}

		return str_replace( '`', '``', $column );
	}

	/**
	 * @param array $rp       Manifest, updated in place.
	 * @param float $deadline microtime() by which to return.
	 * @return bool False when every path is already copied.
	 * @throws RuntimeException When a file cannot be copied.
	 */
	private static function copy_next_file_chunk( array &$rp, $deadline ) {
		foreach ( $rp['paths'] as &$p ) {
			if ( $p['done'] ) {
				continue;
			}

			if ( ! is_dir( $rp['dir'] ) && ! mkdir( $rp['dir'], 0755, true ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Must work before WP_Filesystem exists.
				throw new RuntimeException( esc_html( 'mkdir_failed:' . $rp['dir'] ) );
			}

			if ( 'file' === $p['kind'] ) {
				self::copy_one( $p['live'], $p['snap'], self::METHOD_COPY );
				$p['done'] = true;
				return true;
			}

			// The file list is written to disk and read back by byte offset,
			// so a folder with a hundred thousand files costs the same memory
			// as one with ten.
			if ( '' === $p['list'] ) {
				$p['list'] = $p['snap'] . '.list';
				self::write_list( $p['live'], $p['list'] );
				if ( ! is_dir( $p['snap'] ) && ! mkdir( $p['snap'], fileperms( $p['live'] ) & 0777 ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
					throw new RuntimeException( esc_html( 'mkdir_failed:' . $p['snap'] ) );
				}
			}

			$fh = fopen( $p['list'], 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			fseek( $fh, (int) $p['offset'] );
			while ( microtime( true ) < $deadline ) {
				$line = fgets( $fh );
				if ( false === $line ) {
					$p['done'] = true;
					break;
				}
				$line = rtrim( $line, "\n" );
				$type = substr( $line, 0, 1 );
				$rel  = substr( $line, 2 );
				$from = $p['live'] . '/' . $rel;
				$to   = $p['snap'] . '/' . $rel;

				if ( 'd' === $type ) {
					if ( ! is_dir( $to ) && ! mkdir( $to, fileperms( $from ) & 0777 ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
						fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
						throw new RuntimeException( esc_html( 'mkdir_failed:' . $to ) );
					}
				} elseif ( 'l' === $type ) {
					if ( ! is_link( $to ) ) {
						symlink( readlink( $from ), $to );
					}
				} else {
					self::copy_one( $from, $to, $p['method'] );
				}
				$p['offset'] = ftell( $fh );
			}
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return true;
		}
		unset( $p );

		return false;
	}

	/**
	 * Write "type<TAB>relative path" lines for everything below a folder,
	 * parents before children. Symbolic links are recorded as links and not
	 * followed.
	 *
	 * @param string $root Folder.
	 * @param string $list List file.
	 */
	private static function write_list( $root, $list ) {
		$fh = fopen( $list, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $fh ) {
			throw new RuntimeException( esc_html( 'list_failed:' . $list ) );
		}

		$it = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::SELF_FIRST
		);
		$len = strlen( $root ) + 1;
		foreach ( $it as $path => $info ) {
			$type = $info->isLink() ? 'l' : ( $info->isDir() ? 'd' : 'f' );
			fwrite( $fh, $type . "\t" . substr( wp_normalize_path( $path ), $len ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	}

	/**
	 * @param string $from   Source file.
	 * @param string $to     Destination.
	 * @param string $method METHOD_LINK or METHOD_COPY.
	 * @throws RuntimeException When neither works.
	 */
	private static function copy_one( $from, $to, $method ) {
		if ( file_exists( $to ) ) {
			return;
		}
		if ( self::METHOD_LINK === $method && @link( $from, $to ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Falling back to a copy is the expected path on some hosts.
			return;
		}
		if ( ! copy( $from, $to ) ) {
			throw new RuntimeException( esc_html( 'copy_failed:' . $from ) );
		}
		@chmod( $to, fileperms( $from ) & 0777 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod
	}

	/**
	 * Put the restore point back.
	 *
	 * Safe to call again after it was interrupted: every step first checks
	 * whether it has already happened. That matters because the process
	 * doing it can die like any other, and the next request then finishes
	 * the job (see TKAutopilot_Guard::recover_expired()).
	 *
	 * Between the database swap and the end of the file swaps, nothing may
	 * be loaded from disk: wp-includes itself may be one of the paths being
	 * moved. Only PHP built-ins and code already in memory are used.
	 *
	 * @return array{ok:bool, errors:string[]}
	 */
	public static function rollback() {
		global $wpdb;

		$rp = self::current();
		if ( ! $rp || ! in_array( $rp['status'], array( 'ready', 'building', 'rolling_back' ), true ) ) {
			return array(
				'ok'     => false,
				'errors' => array( 'no_restore_point' ),
			);
		}

		$errors = array();

		if ( 'building' === $rp['status'] ) {
			// Nothing has been updated yet if the restore point was never
			// finished, so the live site is the right state. Just clean up.
			$rp['status'] = 'abandoned';
			self::save( $rp );
			return array(
				'ok'     => true,
				'errors' => array(),
			);
		}

		$rp['status'] = 'rolling_back';
		self::save( $rp );

		// 1. Database: one RENAME TABLE for everything.
		$existing = array_flip( self::site_tables() );
		$renames  = array();
		$pending  = array();
		foreach ( $rp['tables'] as $table => $t ) {
			if ( ! self::table_exists( $t['snap'] ) ) {
				continue; // Already swapped in an earlier, interrupted attempt.
			}
			if ( isset( $existing[ $table ] ) ) {
				$renames[] = '`' . esc_sql( $table ) . '` TO `' . esc_sql( $t['old'] ) . '`';
			}
			$renames[] = '`' . esc_sql( $t['snap'] ) . '` TO `' . esc_sql( $table ) . '`';
			$pending[] = $table;
			unset( $existing[ $table ] );
		}
		if ( $renames ) {
			// Tables the update created did not exist at the restore point.
			// They are moved aside with the rest, not left behind.
			foreach ( array_keys( $existing ) as $table ) {
				$old       = self::derived_name( 'old', $rp['id'], $table );
				$renames[] = '`' . esc_sql( $table ) . '` TO `' . esc_sql( $old ) . '`';

				$rp['created_tables'][ $table ] = $old;
			}
			if ( false === $wpdb->query( 'RENAME TABLE ' . implode( ', ', $renames ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Identifiers from SHOW TABLES and hashes.
				// RENAME TABLE is all or nothing, so the database is still the
				// updated one. Putting the old files back now would pair old
				// code with a new schema - a state that existed neither before
				// nor after the update. Stop here and report instead.
				$rp['status'] = 'rollback_incomplete';
				$rp['errors'] = array( 'rename_tables_failed:' . $wpdb->last_error );
				self::save( $rp );
				return array(
					'ok'     => false,
					'errors' => $rp['errors'],
				);
			}
		}
		self::save( $rp );

		// 2. Files: move the live path aside, move the copy into place.
		$trash = $rp['dir'] . '-trash';
		foreach ( $rp['paths'] as $i => $p ) {
			if ( ! file_exists( $p['snap'] ) ) {
				continue; // Never copied, or already put back.
			}
			if ( 'dir' === $p['kind'] && ! $p['done'] ) {
				continue; // Half a copy is worse than the live files.
			}
			if ( ! is_dir( $trash ) ) {
				mkdir( $trash, 0755, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
			}
			if ( file_exists( $p['live'] ) || is_link( $p['live'] ) ) {
				if ( ! rename( $p['live'], $trash . '/' . $i ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Rename is the whole point: it is instant and atomic.
					$errors[] = 'move_aside_failed:' . $p['live'];
					continue;
				}
			}
			if ( ! rename( $p['snap'], $p['live'] ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
				$errors[] = 'move_back_failed:' . $p['live'];
				// Put the live files back rather than leave nothing there.
				rename( $trash . '/' . $i, $p['live'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			}
		}

		// A WordPress update that was cut short leaves its own maintenance
		// file behind, and WordPress would keep every visitor out for ten
		// more minutes on the strength of it. The update it belonged to has
		// just been undone.
		foreach ( $rp['paths'] as $p ) {
			if ( wp_normalize_path( ABSPATH . WPINC ) === $p['live'] && is_file( ABSPATH . '.maintenance' ) ) {
				@unlink( ABSPATH . '.maintenance' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Nothing may be loaded from disk here; see the docblock.
				break;
			}
		}

		// 3. Caches that would otherwise keep serving the version just undone.
		if ( function_exists( 'opcache_reset' ) ) {
			@opcache_reset(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Restricted on some hosts; nothing to do about it here.
		}
		clearstatcache();
		wp_cache_flush();

		// 4. Foreign keys, which the copies did not carry. The constraint
		// names are still taken by the moved-aside tables, so those go first.
		self::drop_tables( 'old', $rp );
		foreach ( $pending as $table ) {
			foreach ( $rp['tables'][ $table ]['fks'] as $fk ) {
				if ( false === $wpdb->query( 'ALTER TABLE `' . esc_sql( $table ) . '` ADD ' . $fk ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Clause recorded from SHOW CREATE TABLE.
					$errors[] = 'foreign_key_failed:' . $table;
				}
			}
		}

		$rp['status'] = $errors ? 'rollback_incomplete' : 'rolled_back';
		$rp['errors'] = $errors;
		self::save( $rp );

		return array(
			'ok'     => ! $errors,
			'errors' => $errors,
		);
	}

	private static function table_exists( $table ) {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Remove the restore point and anything a rollback moved aside.
	 *
	 * Called after a window succeeded (the restore point is no longer
	 * needed) and after a rollback (the moved-aside versions are the broken
	 * ones). Never removes anything the live site uses.
	 */
	public static function discard() {
		$rp = self::current();
		if ( ! $rp ) {
			return;
		}

		self::drop_tables( 'snap', $rp );
		self::drop_tables( 'old', $rp );
		self::delete_tree( $rp['dir'] );
		self::delete_tree( $rp['dir'] . '-trash' );

		TKAutopilot_State::delete( self::STATE_KEY );
	}

	/**
	 * @param string $which "snap" or "old".
	 * @param array  $rp    Manifest.
	 */
	private static function drop_tables( $which, array $rp ) {
		global $wpdb;

		$names = array();
		foreach ( $rp['tables'] as $t ) {
			$names[] = $t[ $which ];
		}
		if ( 'old' === $which && ! empty( $rp['created_tables'] ) ) {
			$names = array_merge( $names, array_values( $rp['created_tables'] ) );
		}

		// Foreign keys between moved-aside tables would otherwise stop them
		// being dropped in an arbitrary order.
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 0' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( array_chunk( $names, 50 ) as $chunk ) {
			$list = '`' . implode( '`, `', array_map( 'esc_sql', $chunk ) ) . '`';
			$wpdb->query( "DROP TABLE IF EXISTS {$list}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Names this class derived itself.
		}
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 1' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Delete a folder this plugin created. Refuses anything outside the
	 * working directory, as a guard against a damaged manifest.
	 *
	 * @param string $dir Folder.
	 */
	public static function delete_tree( $dir ) {
		$work = wp_normalize_path( TKAutopilot_Guard::work_dir() ) . '/';
		$dir  = wp_normalize_path( $dir );
		if ( 0 !== strpos( $dir, $work ) || ! file_exists( $dir ) ) {
			return;
		}

		if ( is_file( $dir ) || is_link( $dir ) ) {
			wp_delete_file( $dir );
			return;
		}

		$it = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $it as $path => $info ) {
			if ( $info->isDir() && ! $info->isLink() ) {
				rmdir( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			} else {
				unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}

	/**
	 * Whether there is a restore point on disk or in the database that no
	 * window is using. Left over by a crash; cleaned up by the scheduler.
	 */
	public static function exists() {
		return null !== self::current();
	}
}
