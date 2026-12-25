<?php
/**
 * Plugin Name: Autopilot test harness
 * Description: Dev site only. Offers version 2.0.0 of the fixture plugins and themes as updates, and writes outgoing email to a file instead of sending it.
 */

defined( 'ABSPATH' ) || exit;

/**
 * Fixtures to offer 2.0.0 of. The tkap_test_offer option narrows the list
 * for a test; without it, the three fixture plugins are offered.
 */
function tkap_test_offered() {
	$offered = get_option( 'tkap_test_offer' );
	return is_array( $offered ) ? $offered : array( 'tkap-good', 'tkap-broken', 'tkap-adminbreak' );
}

/**
 * The tkap_test_nopackage option lists fixtures whose update is announced
 * without a download, as a paid plugin does when its licence has lapsed.
 */
function tkap_test_package( $slug ) {
	if ( in_array( $slug, (array) get_option( 'tkap_test_nopackage', array() ), true ) ) {
		return '';
	}
	return home_url( '/wp-content/tkap-packages/' . $slug . '-2.0.0.zip' );
}

// Switches for the tests of what happens when the server is in the way.
// Each is an option, so that a test can set it for web requests and WP-CLI
// alike and take it away again.
if ( get_option( 'tkap_test_no_cron' ) && ! defined( 'DISABLE_WP_CRON' ) ) {
	define( 'DISABLE_WP_CRON', true );
}

if ( get_option( 'tkap_test_updater_off' ) ) {
	add_filter( 'automatic_updater_disabled', '__return_true' );
}

if ( get_option( 'tkap_test_ignore_vcs' ) ) {
	add_filter( 'automatic_updates_is_vcs_checkout', '__return_false' );
}

// A continuation request that leaves and never arrives.
add_filter(
	'pre_http_request',
	function ( $pre, $args, $url ) {
		if ( get_option( 'tkap_test_drop_handover' )
			&& false !== strpos( $url, 'admin-ajax.php' )
			&& isset( $args['body']['action'] )
			&& 'tkautopilot_run_job' === $args['body']['action']
		) {
			return array(
				'headers'  => array(),
				'body'     => '',
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
			);
		}
		return $pre;
	},
	10,
	3
);

add_filter(
	'site_transient_update_plugins',
	function ( $value ) {
		if ( ! is_object( $value ) ) {
			$value = (object) array( 'response' => array(), 'checked' => array() );
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins = get_plugins();
		foreach ( array( 'tkap-good', 'tkap-broken', 'tkap-adminbreak' ) as $slug ) {
			$file = $slug . '/' . $slug . '.php';
			if ( ! in_array( $slug, tkap_test_offered(), true ) || ! isset( $plugins[ $file ] ) || version_compare( $plugins[ $file ]['Version'], '2.0.0', '>=' ) ) {
				unset( $value->response[ $file ] );
				continue;
			}
			$value->response[ $file ] = (object) array(
				'id'          => $file,
				'slug'        => $slug,
				'plugin'      => $file,
				'new_version' => '2.0.0',
				'url'         => 'https://example.invalid/',
				'package'     => tkap_test_package( $slug ),
			);
		}
		return $value;
	}
);

add_filter(
	'site_transient_update_themes',
	function ( $value ) {
		if ( ! is_object( $value ) ) {
			$value = (object) array( 'response' => array(), 'checked' => array() );
		}
		if ( ! isset( $value->response ) || ! is_array( $value->response ) ) {
			$value->response = array();
		}
		foreach ( array( 'tkap-theme-good', 'tkap-theme-broken' ) as $slug ) {
			$theme = wp_get_theme( $slug );
			if ( ! in_array( $slug, tkap_test_offered(), true ) || ! $theme->exists() || version_compare( $theme->get( 'Version' ), '2.0.0', '>=' ) ) {
				unset( $value->response[ $slug ] );
				continue;
			}
			$value->response[ $slug ] = array(
				'theme'       => $slug,
				'new_version' => '2.0.0',
				'url'         => 'https://example.invalid/',
				'package'     => tkap_test_package( $slug ),
			);
		}
		return $value;
	}
);

// The packages are served by this same site.
add_filter( 'http_request_host_is_external', '__return_true' );

add_filter(
	'pre_wp_mail',
	function ( $return, $atts ) {
		if ( get_option( 'tkap_test_mail_fails' ) ) {
			return false;
		}
		// Which plugins the sending request had loaded: the one that makes
		// email work on a real site is an ordinary plugin like these.
		$with = in_array( WP_PLUGIN_DIR . '/tkap-good/tkap-good.php', get_included_files(), true ) ? 'with the other plugins' : 'without the other plugins';
		file_put_contents( WP_CONTENT_DIR . '/tkap-mail.log', '=== ' . $atts['subject'] . "\n" . $atts['message'] . "\n[sent " . $with . "]\n", FILE_APPEND );
		return true;
	},
	10,
	2
);
