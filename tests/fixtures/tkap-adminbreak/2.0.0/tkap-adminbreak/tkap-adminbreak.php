<?php
/**
 * Plugin Name: Autopilot fixture (tkap-adminbreak)
 * Description: Test fixture for Takumi Autopilot. Never install on a real site.
 * Version: 2.0.0
 */

defined( 'ABSPATH' ) || exit;

// Breaks only the dashboard. WordPress checks only the home page after a
// plugin update, so it does not notice this; Takumi Autopilot should.
add_action(
	"admin_init",
	function () {
		if ( ! wp_doing_ajax() ) {
			tkap_adminbreak_this_function_does_not_exist();
		}
	}
);
