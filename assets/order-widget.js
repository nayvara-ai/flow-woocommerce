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
		window
			.fetch( box.dataset.url, { method: 'POST', credentials: 'same-origin', body: body } )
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
					result.textContent = box.dataset.failed;
				}
			} )
			.then( function () {
				if ( mine === asked ) {
					box.classList.remove( 'is-loading' );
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
