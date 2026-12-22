/**
 * The Flow box on an order's page: asks the shop what Flow recommends once the page is up, and
 * again when somebody enters the parcel's weight.
 */
( function () {
	'use strict';

	var box = document.getElementById( 'nayvara-flow-widget' );
	if ( ! box || ! window.fetch ) {
		return;
	}
	var result = box.querySelector( '.nayvara-flow-result' );
	var input = box.querySelector( '.nayvara-flow-weight__input' );
	var button = box.querySelector( '.nayvara-flow-weight__button' );
	// What the products weigh. Sent only when somebody changed it.
	var known = input ? input.value : '';
	var asked = 0;
	// The shop gives Flow a few seconds. If the shop itself has not answered by now, it won't.
	var PATIENCE = 20000;

	function ask( weight ) {
		var mine = ++asked;
		var body = new URLSearchParams();
		body.set( 'action', box.dataset.action );
		body.set( 'nonce', box.dataset.nonce );
		body.set( 'order', box.dataset.order );
		if ( weight ) {
			body.set( 'weight', weight );
		}
		box.classList.add( 'is-loading' );
		if ( button ) {
			button.disabled = true;
		}
		var options = { method: 'POST', credentials: 'same-origin', body: body };
		var gaveUp = false;
		var timer = null;
		if ( window.AbortController ) {
			var controller = new window.AbortController();
			options.signal = controller.signal;
			timer = window.setTimeout( function () {
				gaveUp = true;
				controller.abort();
			}, PATIENCE );
		}
		window
			.fetch( box.dataset.url, options )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( json ) {
				if ( mine !== asked ) {
					return;
				}
				if ( ! json || ! json.data || typeof json.data.html !== 'string' ) {
					throw new Error( 'No answer' );
				}
				// Built and escaped by the plugin on the server.
				result.innerHTML = json.data.html;
			} )
			.catch( function () {
				if ( mine === asked ) {
					result.textContent = gaveUp ? box.dataset.slow : box.dataset.failed;
				}
			} )
			.then( function () {
				window.clearTimeout( timer );
				if ( mine === asked ) {
					box.classList.remove( 'is-loading' );
					if ( button ) {
						button.disabled = false;
					}
				}
			} );
	}

	function check() {
		var typed = input.value.trim();
		ask( typed === known ? '' : typed );
	}

	if ( input && button ) {
		button.addEventListener( 'click', check );
		input.addEventListener( 'keydown', function ( event ) {
			if ( event.key === 'Enter' ) {
				// The box sits inside the order's form: Enter must not save the order.
				event.preventDefault();
				check();
			}
		} );
	}

	ask( '' );
}() );
