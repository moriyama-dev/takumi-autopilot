<?php
/**
 * Plugin Name:       Takumi Autopilot - Auto Updates with Backup & Rollback
 * Plugin URI:        https://github.com/moriyama-dev/takumi-autopilot
 * Description:       Updates WordPress core, plugins, themes and translations on its own. Takes a restore point (database and files) first, checks the site after every update, and rolls everything back automatically if something breaks. Emails you only when there is a problem.
 * Version:           0.2.1
 * Requires at least: 6.7
 * Requires PHP:      7.4
 * Author:            Yoshiro Moriyama (Takumi Web Services)
 * Author URI:        https://takumi.ca
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       takumi-autopilot
 * Domain Path:       /languages
 *
 * @package TakumiAutopilot
 */

defined( 'ABSPATH' ) || exit;

define( 'TKAUTOPILOT_VERSION', '0.2.1' );
define( 'TKAUTOPILOT_PLUGIN_FILE', __FILE__ );
define( 'TKAUTOPILOT_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'TKAUTOPILOT_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'TKAUTOPILOT_BASENAME', plugin_basename( __FILE__ ) );

// The must-use loader may already have loaded the guard, possibly through a
// different but equivalent path, which require_once would not recognise.
if ( ! class_exists( 'TKAutopilot_Guard', false ) ) {
	require_once TKAUTOPILOT_PLUGIN_DIR . 'includes/class-tkautopilot-guard.php';
}
require_once TKAUTOPILOT_PLUGIN_DIR . 'includes/class-tkautopilot-state.php';
require_once TKAUTOPILOT_PLUGIN_DIR . 'includes/class-tkautopilot-jobs.php';
require_once TKAUTOPILOT_PLUGIN_DIR . 'includes/class-tkautopilot-runner.php';
require_once TKAUTOPILOT_PLUGIN_DIR . 'includes/class-tkautopilot-settings.php';
require_once TKAUTOPILOT_PLUGIN_DIR . 'includes/class-tkautopilot-preflight.php';
require_once TKAUTOPILOT_PLUGIN_DIR . 'includes/class-tkautopilot-pending.php';
require_once TKAUTOPILOT_PLUGIN_DIR . 'includes/class-tkautopilot-restore-point.php';
require_once TKAUTOPILOT_PLUGIN_DIR . 'includes/class-tkautopilot-health.php';
require_once TKAUTOPILOT_PLUGIN_DIR . 'includes/class-tkautopilot-window.php';
require_once TKAUTOPILOT_PLUGIN_DIR . 'includes/class-tkautopilot-notifier.php';
require_once TKAUTOPILOT_PLUGIN_DIR . 'includes/class-tkautopilot-scheduler.php';
require_once TKAUTOPILOT_PLUGIN_DIR . 'includes/class-tkautopilot-admin.php';

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once TKAUTOPILOT_PLUGIN_DIR . 'includes/class-tkautopilot-cli.php';
}

register_activation_hook( __FILE__, 'tkautopilot_activate' );
register_deactivation_hook( __FILE__, 'tkautopilot_deactivate' );

/**
 * Activation.
 *
 * Version 0.x supports single sites only. A network has one set of files but
 * one database table set per site, and the restore point below only knows
 * how to snapshot one of them.
 */
function tkautopilot_activate() {
	if ( is_multisite() ) {
		deactivate_plugins( TKAUTOPILOT_BASENAME );
		wp_die(
			esc_html__( 'Takumi Autopilot does not support multisite networks yet.', 'takumi-autopilot' ),
			esc_html__( 'Plugin activation failed', 'takumi-autopilot' ),
			array( 'back_link' => true )
		);
	}

	// plugins_loaded ran before this plugin was active, so its interval
	// is not registered yet in this request.
	add_filter( 'cron_schedules', array( 'TKAutopilot_Scheduler', 'cron_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- Five minutes, for the stalled-job watchdog only.

	TKAutopilot_State::create_tables();
	TKAutopilot_Jobs::create_table();
	TKAutopilot_Guard::install_loader();
	TKAutopilot_Scheduler::schedule();
	TKAutopilot_Runner::schedule_watchdog();
	update_option( 'tkautopilot_db_version', TKAUTOPILOT_VERSION, false );
}

/**
 * Deactivation.
 *
 * A window that is still open is rolled back rather than abandoned: once the
 * plugin is inactive, nothing would ever close it.
 */
function tkautopilot_deactivate() {
	TKAutopilot_Window::abort_open_window( 'deactivated' );
	TKAutopilot_Guard::remove_loader();
	TKAutopilot_Scheduler::unschedule();
	TKAutopilot_Runner::clear_watchdog();
}

add_action( 'plugins_loaded', 'tkautopilot_boot' );

/**
 * Wire everything up.
 */
function tkautopilot_boot() {
	// Tables and the early loader are checked on every version change, so an
	// update of this plugin that adds a column, or a loader that was deleted
	// by hand, repairs itself without a reactivation.
	if ( get_option( 'tkautopilot_db_version' ) !== TKAUTOPILOT_VERSION ) {
		TKAutopilot_State::create_tables();
		TKAutopilot_Jobs::create_table();
		TKAutopilot_Guard::install_loader();
		update_option( 'tkautopilot_db_version', TKAUTOPILOT_VERSION, false );
	}

	TKAutopilot_Guard::init();
	TKAutopilot_Runner::init();
	TKAutopilot_Window::init();
	TKAutopilot_Notifier::init();
	TKAutopilot_Scheduler::init();

	if ( is_admin() ) {
		TKAutopilot_Admin::init();
	}
}
