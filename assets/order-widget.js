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
	// One question at a time: every question keeps the shop busy until it is answered.
	var waiting = false;
	// The shop gives Flow a few seconds. If the shop itself has not answered by now, it won't.
	var PATIENCE = 20000;
	// When the shop says that other orders are waiting for Flow, the box asks again by itself.
	var RETRIES = 4;
	// Not all at the same moment, when several boxes were told the same thing.
	function retryAfter() {
		return 1000 + Math.round( Math.random() * 1500 );
	}

	function busy( on ) {
		waiting = on;
		box.classList.toggle( 'is-loading', on );
		if ( button ) {
			button.disabled = on;
		}
	}

	function ask( weight, attempt ) {
		var body = new URLSearchParams();
		body.set( 'action', box.dataset.action );
		body.set( 'nonce', box.dataset.nonce );
		body.set( 'order', box.dataset.order );
		if ( weight ) {
			body.set( 'weight', weight );
		}
		busy( true );

		// Whatever comes first ends the question: an answer, a failure, or the end of patience.
		var over = false;
		function end( show ) {
			if ( over ) {
				return false;
			}
			over = true;
			window.clearTimeout( timer );
			if ( show ) {
				show();
				busy( false );
			}
			return true;
		}

		var options = { method: 'POST', credentials: 'same-origin', body: body };
		var controller = window.AbortController ? new window.AbortController() : null;
		if ( controller ) {
			options.signal = controller.signal;
		}
		var timer = window.setTimeout( function () {
			end( function () {
				result.textContent = box.dataset.slow;
			} );
			if ( controller ) {
				controller.abort();
			}
		}, PATIENCE );

		window
			.fetch( box.dataset.url, options )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( json ) {
				if ( ! json || ! json.data || typeof json.data.html !== 'string' ) {
					throw new Error( 'No answer' );
				}
				if ( json.data.retry && attempt < RETRIES ) {
					// Still waiting, as far as anybody looking at the box can tell.
					if ( end( null ) ) {
						window.setTimeout( function () {
							ask( weight, attempt + 1 );
						}, retryAfter() );
					}
					return;
				}
				end( function () {
					// Built and escaped by the plugin on the server.
					result.innerHTML = json.data.html;
				} );
			} )
			.catch( function () {
				end( function () {
					result.textContent = box.dataset.failed;
				} );
			} );
	}

	function check() {
		if ( waiting ) {
			return;
		}
		var typed = input.value.trim();
		ask( typed === known ? '' : typed, 0 );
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

	ask( '', 0 );
}() );
