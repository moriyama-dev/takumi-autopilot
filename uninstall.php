<?php
/**
 * Remove everything Takumi Autopilot created.
 *
 * Deactivation has already rolled back any open window and removed the
 * must-use guard. What is left is this plugin's own tables (including any
 * restore point copies a crash left behind), its working folder, its
 * options and its scheduled events.
 *
 * Every identifier added to the plugin must be added here too.
 *
 * @package TakumiAutopilot
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

// Tables: state, log, jobs, and restore point copies (tkautopilot_rp_*,
// tkautopilot_old_*), all sharing one prefix.
$tkautopilot_tables = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'tkautopilot_' ) . '%' )
);
if ( $tkautopilot_tables ) {
	$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 0' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	foreach ( $tkautopilot_tables as $tkautopilot_table ) {
		$wpdb->query( 'DROP TABLE IF EXISTS `' . esc_sql( $tkautopilot_table ) . '`' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Names from SHOW TABLES with this plugin's prefix.
	}
	$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 1' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}

foreach ( array( 'tkautopilot_settings', 'tkautopilot_db_version', 'tkautopilot_last_tick', 'tkautopilot_last_kick', 'tkautopilot_loopback_ok' ) as $tkautopilot_option ) {
	delete_option( $tkautopilot_option );
}

foreach ( array( 'tkautopilot_tick', 'tkautopilot_watchdog_event' ) as $tkautopilot_hook ) {
	wp_clear_scheduled_hook( $tkautopilot_hook );
}

// The must-use guard, in case the plugin was deleted without being
// deactivated first.
$tkautopilot_loader = WPMU_PLUGIN_DIR . '/takumi-autopilot-guard.php';
if ( is_file( $tkautopilot_loader ) ) {
	wp_delete_file( $tkautopilot_loader );
}

// Working folder: freeze file and restore point file copies.
$tkautopilot_dir = defined( 'TKAUTOPILOT_WORK_DIR' ) ? TKAUTOPILOT_WORK_DIR : WP_CONTENT_DIR . '/tkautopilot';
if ( is_dir( $tkautopilot_dir ) ) {
	$tkautopilot_it = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $tkautopilot_dir, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);
	foreach ( $tkautopilot_it as $tkautopilot_path => $tkautopilot_info ) {
		if ( $tkautopilot_info->isDir() && ! $tkautopilot_info->isLink() ) {
			rmdir( $tkautopilot_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		} else {
			unlink( $tkautopilot_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}
	}
	rmdir( $tkautopilot_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
}
