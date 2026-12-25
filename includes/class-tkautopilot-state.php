<?php
/**
 * State that must survive a rollback.
 *
 * A rollback swaps every table of the site back to the restore point, the
 * options table included. Anything written to wp_options during the window -
 * which update was held back, what went wrong, the window itself - would be
 * erased by the very rollback it describes. So this plugin keeps its own
 * memory in its own tables, and the restore point leaves tables with this
 * plugin's prefix alone.
 *
 * Settings the administrator chooses stay in wp_options: they cannot change
 * during a window, so rolling them back loses nothing.
 *
 * @package TakumiAutopilot
 */

defined( 'ABSPATH' ) || exit;

class TKAutopilot_State {

	const LEVEL_INFO    = 'info';
	const LEVEL_WARNING = 'warning';
	const LEVEL_ERROR   = 'error';

	/** Log rows kept. Older ones are pruned as new ones arrive. */
	const LOG_KEEP = 500;

	/**
	 * Prefix shared by every table this plugin owns.
	 *
	 * The restore point skips these by name, so anything that must outlive a
	 * rollback has to live in a table that starts with this.
	 */
	public static function table_prefix() {
		global $wpdb;
		return $wpdb->prefix . 'tkautopilot_';
	}

	public static function table() {
		return self::table_prefix() . 'state';
	}

	public static function log_table() {
		return self::table_prefix() . 'log';
	}

	/**
	 * Whether a table belongs to this plugin and must not be rolled back.
	 *
	 * @param string $name Table name.
	 */
	public static function is_own_table( $name ) {
		return 0 === strpos( (string) $name, self::table_prefix() );
	}

	public static function create_tables() {
		global $wpdb;

		$collate = $wpdb->get_charset_collate();
		$state   = self::table();
		$log     = self::log_table();

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta(
			"CREATE TABLE {$state} (
			name VARCHAR(100) NOT NULL,
			value LONGTEXT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (name)
		) {$collate};"
		);

		dbDelta(
			"CREATE TABLE {$log} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			created_at DATETIME NOT NULL,
			level VARCHAR(10) NOT NULL DEFAULT 'info',
			event VARCHAR(40) NOT NULL DEFAULT '',
			message TEXT NULL,
			context LONGTEXT NULL,
			PRIMARY KEY  (id),
			KEY created_at (created_at)
		) {$collate};"
		);
	}

	public static function drop_tables() {
		global $wpdb;
		$state = self::table();
		$log   = self::log_table();
		$wpdb->query( "DROP TABLE IF EXISTS {$state}, {$log}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table names are built from $wpdb->prefix and constants.
	}

	/**
	 * Read a value. Values are stored as JSON, so arrays come back as arrays.
	 *
	 * Deliberately uncached: the whole point of this table is that it tells
	 * the truth after a rollback, and a cached copy would not.
	 *
	 * @param string $name    Key.
	 * @param mixed  $default Returned when the key is missing.
	 * @return mixed
	 */
	public static function get( $name, $default = null ) {
		global $wpdb;

		$table = self::table();
		$raw   = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table names are built from $wpdb->prefix and constants.
			$wpdb->prepare( "SELECT value FROM {$table} WHERE name = %s", $name ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is built from $wpdb->prefix.
		);

		if ( null === $raw ) {
			return $default;
		}

		$value = json_decode( $raw, true );
		return ( null === $value && 'null' !== $raw ) ? $default : $value;
	}

	/**
	 * @param string $name  Key.
	 * @param mixed  $value Anything wp_json_encode() accepts.
	 */
	public static function set( $name, $value ) {
		global $wpdb;

		$table = self::table();
		return false !== $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table names are built from $wpdb->prefix and constants.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names built from $wpdb->prefix, constants or SHOW TABLES; identifiers cannot be passed to prepare().
				"INSERT INTO {$table} ( name, value, updated_at ) VALUES ( %s, %s, %s )
					ON DUPLICATE KEY UPDATE value = VALUES( value ), updated_at = VALUES( updated_at )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is built from $wpdb->prefix.
				$name,
				wp_json_encode( $value ),
				current_time( 'mysql', true )
			)
		);
	}

	public static function delete( $name ) {
		global $wpdb;
		return (bool) $wpdb->delete( self::table(), array( 'name' => $name ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Take a lock that only one request can hold.
	 *
	 * The primary key decides: of two requests that insert the same name at
	 * the same moment, MySQL lets exactly one succeed. A lock whose holder
	 * died is dropped once it is older than $ttl.
	 *
	 * Kept in this table rather than in wp_options for the reason given at
	 * the top of this file: a rollback would bring back a lock that had
	 * already been released.
	 *
	 * @param string $name Lock name.
	 * @param int    $ttl  Seconds after which an unreleased lock is ignored.
	 * @return bool Whether the lock was taken. Release it with delete().
	 */
	public static function acquire( $name, $ttl ) {
		global $wpdb;

		$table = self::table();

		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table names are built from $wpdb->prefix and constants.
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE name = %s AND updated_at < %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is built from $wpdb->prefix.
				$name,
				gmdate( 'Y-m-d H:i:s', time() - (int) $ttl )
			)
		);

		return 1 === (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table names are built from $wpdb->prefix and constants.
			$wpdb->prepare(
				"INSERT IGNORE INTO {$table} ( name, value, updated_at ) VALUES ( %s, %s, %s )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is built from $wpdb->prefix.
				$name,
				'1',
				current_time( 'mysql', true )
			)
		);
	}

	/**
	 * Add a line to the activity log shown on the settings screen.
	 *
	 * @param string $level   One of the LEVEL_* constants.
	 * @param string $event   Short machine-readable name, for example "rolled_back".
	 * @param string $message Human-readable sentence, already translated.
	 * @param array  $context Extra data kept for the screen and for support.
	 */
	public static function log( $level, $event, $message, array $context = array() ) {
		global $wpdb;

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::log_table(),
			array(
				'created_at' => current_time( 'mysql', true ),
				'level'      => $level,
				'event'      => substr( (string) $event, 0, 40 ),
				'message'    => (string) $message,
				'context'    => wp_json_encode( $context ),
			),
			array( '%s', '%s', '%s', '%s', '%s' )
		);

		$id = (int) $wpdb->insert_id;
		if ( $id > self::LOG_KEEP && 0 === $id % 50 ) {
			$table = self::log_table();
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table names are built from $wpdb->prefix and constants.
				$wpdb->prepare( "DELETE FROM {$table} WHERE id <= %d", $id - self::LOG_KEEP ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is built from $wpdb->prefix.
			);
		}

		return $id;
	}

	/**
	 * @param int $limit Rows.
	 * @return array<object>
	 */
	public static function recent_logs( $limit = 50 ) {
		global $wpdb;

		$table = self::log_table();
		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table names are built from $wpdb->prefix and constants.
			$wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", (int) $limit ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is built from $wpdb->prefix.
		);
	}
}
