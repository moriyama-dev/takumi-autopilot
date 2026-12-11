<?php
/**
 * Plugin Name: Autopilot fixture (core guard)
 * Version: 1.0.0
 * Description: Dev site only. Breaks every web request once WordPress is no longer the version stored in the tkap_coreguard_pinned option, as a plugin that does not survive a core update would.
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'WP_CLI' ) ) {
	$tkap_coreguard_pinned = get_option( 'tkap_coreguard_pinned' );
	if ( $tkap_coreguard_pinned && $tkap_coreguard_pinned !== $GLOBALS['wp_version'] ) {
		tkap_coreguard_missing_function();
	}
}
