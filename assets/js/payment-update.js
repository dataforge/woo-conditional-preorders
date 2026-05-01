/* jshint esversion: 6 */
( function ( $ ) {
	'use strict';

	var config      = window.wcprPaymentUpdate || null;
	var $form       = $( '#wcpr-payment-update-form' );
	var $btn        = $( '#wcpr-update-payment-btn' );
	var $errors     = $( '#wcpr-card-errors' );
	var stripe      = null;
	var elements    = null;
	var cardEl      = null;
	var clientSecret = null;

	if ( ! config || ! config.ajaxUrl || ! config.stripePublishableKey || ! window.Stripe ) {
		$form.replaceWith(
			$( '<p />', {
				'class': 'wcpr-error',
				text: ( config && config.i18n && config.i18n.error )
					? config.i18n.error
					: 'Unable to load the payment form. Please refresh and try again.',
			} )
		);
		return;
	}

	var stripeConfig = config.stripeAccountId ? { stripeAccount: config.stripeAccountId } : {};
	stripe           = Stripe( config.stripePublishableKey, stripeConfig );
	elements         = stripe.elements();
	cardEl           = elements.create( 'card' );
	cardEl.mount( '#wcpr-card-element' );

	cardEl.on( 'change', function ( event ) {
		$errors.text( event.error ? event.error.message : '' );
	} );

	// Fetch the SetupIntent client_secret on load.
	$.post( config.ajaxUrl, {
		action:    'wcpr_create_setup_intent',
		order_id:  config.orderId,
		order_key: config.orderKey,
		nonce:     config.nonce,
	} ).done( function ( response ) {
		if ( response.success ) {
			clientSecret = response.data.client_secret;
		} else {
			$errors.text( config.i18n.error );
			$btn.prop( 'disabled', true );
		}
	} ).fail( function () {
		$errors.text( config.i18n.error );
		$btn.prop( 'disabled', true );
	} );

	$form.on( 'submit', function ( e ) {
		e.preventDefault();

		if ( ! clientSecret ) {
			$errors.text( config.i18n.error );
			return;
		}

		var initialBtnText = $btn.text();
		$btn.prop( 'disabled', true ).text( config.i18n.updating );
		$errors.text( '' );

		stripe.confirmCardSetup( clientSecret, {
			payment_method: { card: cardEl },
		} ).then( function ( result ) {
			if ( result.error ) {
				$errors.text( result.error.message );
				$btn.prop( 'disabled', false ).text( initialBtnText );
				return;
			}

			$.post( config.ajaxUrl, {
				action:           'wcpr_save_payment_method',
				order_id:         config.orderId,
				order_key:        config.orderKey,
				setup_intent_id:  result.setupIntent.id,
				nonce:            config.nonce,
			} ).done( function ( response ) {
				if ( response.success ) {
					$form.replaceWith(
						$( '<p />', {
							'class': 'wcpr-success',
							text: response.data.message || config.i18n.success,
						} )
					);
					if ( response.data.redirect_url ) {
						setTimeout( function () {
							window.location.href = response.data.redirect_url;
						}, 2000 );
					}
				} else {
					$errors.text( response.data.message || config.i18n.error );
					$btn.prop( 'disabled', false ).text( initialBtnText );
				}
			} ).fail( function () {
				$errors.text( config.i18n.error );
				$btn.prop( 'disabled', false ).text( initialBtnText );
			} );
		} );
	} );

} )( jQuery );
