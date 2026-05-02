( function () {
	'use strict';

	function removeDuplicateAuthorizationBoxes() {
		var boxes = document.querySelectorAll( '.wcpr-checkout-terms, .wcpr-block-terms' );
		var preferredBox = document.querySelector( '.wcpr-block-terms' ) || document.querySelector( '.wcpr-checkout-terms' );

		if ( boxes.length < 2 ) {
			return;
		}

		boxes.forEach( function ( box ) {
			if ( box !== preferredBox && box.parentNode ) {
				box.parentNode.removeChild( box );
			}
		} );
	}

	function initDuplicateGuard() {
		removeDuplicateAuthorizationBoxes();

		if ( ! window.MutationObserver || ! document.body ) {
			return;
		}

		var observer = new MutationObserver( removeDuplicateAuthorizationBoxes );
		observer.observe( document.body, {
			childList: true,
			subtree: true,
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', initDuplicateGuard );
	} else {
		initDuplicateGuard();
	}
} )();
