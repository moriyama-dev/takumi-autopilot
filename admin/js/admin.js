/**
 * Progress for a running update window.
 *
 * Polling is not only for show: on a host that blocks the site's requests to
 * itself, each poll is what moves the window forward (see
 * TKAutopilot_Runner::handle_poll()).
 */
( function () {
	'use strict';

	var config = window.tkautopilotAdmin;
	var line = document.getElementById( 'tkautopilot-progress' );
	if ( ! config || ! config.job || ! line ) {
		return;
	}

	function poll() {
		var body = new window.FormData();
		body.append( 'action', config.action );
		body.append( 'nonce', config.nonce );
		body.append( 'job', String( config.job ) );

		window
			.fetch( config.ajaxUrl, { method: 'POST', body: body, credentials: 'same-origin' } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( json ) {
				var status = json && json.success && json.data ? json.data.status : '';
				if ( 'pending' === status || 'running' === status ) {
					window.setTimeout( poll, 3000 );
				} else {
					window.location.reload();
				}
			} )
			.catch( function () {
				window.setTimeout( poll, 5000 );
			} );
	}

	window.setTimeout( poll, 2000 );
} )();
