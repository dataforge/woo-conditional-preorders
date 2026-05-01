/* jshint esversion: 6 */
( function ( $ ) {
	'use strict';

	var $panel = $( '#wcpr_conditional_preorder_data' );

	function updateVisibility() {
		var chargeMode        = $panel.find( '#_wcpr_charge_mode' ).val();
		var goalType          = $panel.find( '#_wcpr_goal_type' ).val();
		var retryEnabled      = $panel.find( '#_wcpr_retry_enabled' ).is( ':checked' );
		var remindersEnabled  = $panel.find( '#_wcpr_reminder_enabled' ).is( ':checked' );

		// Deposit fields
		$panel.toggleClass( 'deposit-mode', 'deposit' === chargeMode );

		// Goal fields
		$panel.removeClass( 'goal-quantity goal-revenue goal-both' );
		$panel.addClass( 'goal-' + ( goalType || 'quantity' ) );

		// Retry fields
		$panel.toggleClass( 'retry-enabled', retryEnabled );

		// Reminder fields
		$panel.toggleClass( 'reminders-enabled', remindersEnabled );
	}

	$panel.on( 'change', '#_wcpr_charge_mode, #_wcpr_goal_type, #_wcpr_retry_enabled, #_wcpr_reminder_enabled', updateVisibility );

	// Run on load.
	$( document ).ready( function () {
		if ( $panel.length ) {
			updateVisibility();
		}
	} );

} )( jQuery );
