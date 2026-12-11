<?php
/**
 * Version 2.0.0 breaks every front-end page, as a theme update that calls a
 * function its plugin dependency removed would.
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'template_redirect',
	function () {
		tkap_theme_broken_missing_function();
	}
);
