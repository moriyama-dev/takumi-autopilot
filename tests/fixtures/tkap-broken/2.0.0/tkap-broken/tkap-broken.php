<?php
/**
 * Plugin Name: Autopilot fixture (tkap-broken)
 * Description: Test fixture for Takumi Autopilot. Never install on a real site.
 * Version: 2.0.0
 */

defined( 'ABSPATH' ) || exit;

// A "migration" that runs before the fatal error, so a rollback has
// database changes to undo as well as files.
if ( 2 !== (int) get_option( "tkap_broken_schema" ) ) {
	update_option( "tkap_broken_schema", 2 );
	global $wpdb;
	$wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}tkap_broken_new ( id INT NOT NULL PRIMARY KEY )" );
}

// WP-CLI keeps working, so the tests can inspect the broken state.
if ( ! ( defined( "WP_CLI" ) && WP_CLI ) ) {
	tkap_broken_this_function_does_not_exist();
}
