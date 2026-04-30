/* jshint esversion: 6 */
( function ( $ ) {
	'use strict';

	var $panel = $( '#wcpr_conditional_preorder_data' );

	function updateVisibility() {
		var chargeMode = $panel.find( '#_wcpr_charge_mode' ).val();
		var goalType   = $panel.find( '#_wcpr_goal_type' ).val();

		// Deposit fields
		$panel.toggleClass( 'deposit-mode', 'deposit' === chargeMode );

		// Goal fields
		$panel.removeClass( 'goal-quantity goal-revenue goal-both' );
		$panel.addClass( 'goal-' + ( goalType || 'quantity' ) );
	}

	$panel.on( 'change', '#_wcpr_charge_mode, #_wcpr_goal_type', updateVisibility );

	// Run on load.
	$( document ).ready( function () {
		if ( $panel.length ) {
			updateVisibility();
		}
	} );

} )( jQuery );
