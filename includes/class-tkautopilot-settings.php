<?php
/**
 * Settings chosen by the administrator.
 *
 * Kept deliberately small. The promise of this plugin is that there is
 * nothing to configure: it is on from activation, runs at night, and only
 * speaks up when something is wrong.
 *
 * @package TakumiAutopilot
 */

defined( 'ABSPATH' ) || exit;

class TKAutopilot_Settings {

	const OPTION = 'tkautopilot_settings';

	public static function defaults() {
		return array(
			'enabled' => true,
			'time'    => '03:00',
			'email'   => '',
		);
	}

	public static function all() {
		$saved = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
	}

	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	public static function enabled() {
		return (bool) self::get( 'enabled' );
	}

	/**
	 * Where problem reports go. Falls back to the site's admin email, which
	 * is what WordPress itself uses for update emails.
	 */
	public static function email() {
		$email = sanitize_email( (string) self::get( 'email' ) );
		return is_email( $email ) ? $email : get_option( 'admin_email' );
	}

	/**
	 * Daily run time as [hour, minute] in the site's timezone.
	 *
	 * @return int[]
	 */
	public static function time_parts() {
		$time = (string) self::get( 'time' );
		if ( ! preg_match( '/^([01]\d|2[0-3]):([0-5]\d)$/', $time, $m ) ) {
			return array( 3, 0 );
		}
		return array( (int) $m[1], (int) $m[2] );
	}

	/**
	 * @param array $input Raw input from the settings form.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$input = is_array( $input ) ? $input : array();
		$clean = self::defaults();

		$clean['enabled'] = ! empty( $input['enabled'] );

		$time = isset( $input['time'] ) ? sanitize_text_field( $input['time'] ) : '';
		if ( preg_match( '/^([01]\d|2[0-3]):([0-5]\d)$/', $time ) ) {
			$clean['time'] = $time;
		}

		$email = isset( $input['email'] ) ? sanitize_email( $input['email'] ) : '';
		if ( '' === $email || is_email( $email ) ) {
			$clean['email'] = $email;
		}

		return $clean;
	}

	public static function save( array $input ) {
		$before = self::all();
		$after  = self::sanitize( $input );
		update_option( self::OPTION, $after, false );

		if ( $before['time'] !== $after['time'] || $before['enabled'] !== $after['enabled'] ) {
			TKAutopilot_Scheduler::schedule( true );
		}

		return $after;
	}
}
