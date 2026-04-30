<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles Stripe SetupIntent at checkout and off-session charging.
 *
 * Strategy:
 *  - At checkout, intercept after Stripe processes the payment. If WooCommerce Stripe
 *    saves a token, we capture the token/customer/PM IDs onto the order meta.
 *  - Off-session charge: retrieve the stored PM, create a new PaymentIntent with
 *    off_session=true and confirm=true. On authentication_required error, send the
 *    customer a payment update link.
 */
class WCPR_Payment_Manager {

	public static function init(): void {
		// Capture Stripe token data after a preorder checkout completes.
		add_action( 'woocommerce_checkout_order_processed', [ __CLASS__, 'capture_stripe_token' ], 20, 1 );

		// When an order is reserved, store the WC payment token ID.
		add_action( 'wcpr_order_reserved', [ __CLASS__, 'store_payment_token_id' ], 10, 2 );
	}

	// -------------------------------------------------------------------------
	// Token capture at checkout
	// -------------------------------------------------------------------------

	/**
	 * After checkout, pull Stripe identifiers from the WooCommerce Stripe gateway
	 * and store them on the order for future off-session charging.
	 */
	public static function capture_stripe_token( int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		if ( ! $order->get_meta( '_wcpr_campaign_product_id' ) ) {
			return;
		}

		// WooCommerce Stripe stores these on order meta after payment processing.
		$stripe_customer_id = $order->get_meta( '_stripe_customer_id' );
		$stripe_source_id   = $order->get_meta( '_stripe_source_id' );   // older versions
		$stripe_intent_id   = $order->get_meta( '_stripe_intent_id' );   // newer versions

		// Try to get the payment method ID from WC's payment token stored on the order.
		$pm_id = self::get_stripe_pm_id_from_order( $order );

		if ( $stripe_customer_id ) {
			$order->update_meta_data( '_wcpr_stripe_customer_id', $stripe_customer_id );
		}
		if ( $pm_id ) {
			$order->update_meta_data( '_wcpr_stripe_payment_method_id', $pm_id );
		}
		if ( $stripe_source_id ) {
			$order->update_meta_data( '_wcpr_stripe_source_id', $stripe_source_id );
		}
		if ( $stripe_intent_id ) {
			$order->update_meta_data( '_wcpr_stripe_intent_id', $stripe_intent_id );
		}

		$order->update_meta_data( '_wcpr_verification_status', 'verified' );
		$order->save();
	}

	public static function store_payment_token_id( int $order_id, int $product_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$token = self::get_wc_payment_token_for_order( $order );
		if ( $token ) {
			$order->update_meta_data( '_wcpr_payment_token_id', $token->get_id() );
			$order->update_meta_data( '_wcpr_gateway_id', $token->get_gateway_id() );
			$order->save();
		}
	}

	// -------------------------------------------------------------------------
	// Off-session charging
	// -------------------------------------------------------------------------

	/**
	 * Attempts an off-session charge for a single order.
	 * Returns true on success, false on failure.
	 */
	public static function charge_order( WC_Order $order ): bool {
		$stripe_customer_id = $order->get_meta( '_wcpr_stripe_customer_id' );
		$stripe_pm_id       = $order->get_meta( '_wcpr_stripe_payment_method_id' );

		if ( ! $stripe_customer_id || ! $stripe_pm_id ) {
			WCPR_Logger::error( sprintf(
				'Order #%d missing Stripe customer or payment method ID. Cannot charge.',
				$order->get_id()
			) );
			$order->update_meta_data( '_wcpr_last_charge_error', 'missing_payment_method' );
			$order->save();
			return false;
		}

		$amount   = $order->get_total();
		$currency = strtolower( $order->get_currency() );

		try {
			$stripe = self::get_stripe_client();
			if ( ! $stripe ) {
				throw new Exception( 'Stripe client unavailable.' );
			}

			$intent = $stripe->paymentIntents->create( [
				'amount'               => self::to_stripe_amount( $amount, $currency ),
				'currency'             => $currency,
				'customer'             => $stripe_customer_id,
				'payment_method'       => $stripe_pm_id,
				'off_session'          => true,
				'confirm'              => true,
				'description'          => sprintf(
					/* translators: %d: order number */
					__( 'Conditional preorder charge — Order #%d', 'woo-conditional-preorders' ),
					$order->get_id()
				),
				'metadata'             => [
					'order_id'   => $order->get_id(),
					'product_id' => $order->get_meta( '_wcpr_campaign_product_id' ),
					'site_url'   => home_url(),
				],
			] );

			// Success.
			$order->update_meta_data( '_wcpr_last_charge_error', '' );
			$order->update_meta_data( '_wcpr_charge_attempts', ( (int) $order->get_meta( '_wcpr_charge_attempts' ) ) + 1 );
			$order->update_meta_data( '_wcpr_last_charge_attempt_at', time() );
			$order->add_order_note( sprintf(
				/* translators: %s: Stripe PaymentIntent ID */
				__( 'Conditional preorder charge successful. Stripe PaymentIntent: %s', 'woo-conditional-preorders' ),
				esc_html( $intent->id )
			) );
			$order->set_status( 'processing' );
			$order->save();

			WCPR_Logger::info( sprintf( 'Order #%d charged successfully. PI: %s', $order->get_id(), $intent->id ) );
			return true;

		} catch ( \Stripe\Exception\CardException $e ) {
			return self::handle_charge_failure( $order, $e->getError()->code ?? 'card_error', $e->getMessage() );

		} catch ( \Stripe\Exception\ApiErrorException $e ) {
			$code = $e->getStripeCode() ?? 'stripe_api_error';
			// authentication_required means the card needs SCA — send update link.
			return self::handle_charge_failure( $order, $code, $e->getMessage() );

		} catch ( Exception $e ) {
			return self::handle_charge_failure( $order, 'exception', $e->getMessage() );
		}
	}

	private static function handle_charge_failure( WC_Order $order, string $code, string $message ): bool {
		$attempts = (int) $order->get_meta( '_wcpr_charge_attempts' );

		$order->update_meta_data( '_wcpr_charge_attempts', $attempts + 1 );
		$order->update_meta_data( '_wcpr_last_charge_attempt_at', time() );
		$order->update_meta_data( '_wcpr_last_charge_error', $code );
		$order->set_status( 'wcpr-charge-failed' );
		$order->add_order_note( sprintf(
			/* translators: 1: error code 2: error message */
			__( 'Conditional preorder charge failed: %1$s — %2$s', 'woo-conditional-preorders' ),
			esc_html( $code ),
			esc_html( $message )
		) );
		$order->save();

		/**
		 * Fires when a preorder charge attempt fails.
		 *
		 * @param WC_Order $order
		 * @param string   $code    Stripe error code.
		 * @param string   $message Error message.
		 */
		do_action( 'wcpr_charge_failed', $order, $code, $message );

		WCPR_Logger::error( sprintf( 'Order #%d charge failed: %s — %s', $order->get_id(), $code, $message ) );
		return false;
	}

	// -------------------------------------------------------------------------
	// Batch charging
	// -------------------------------------------------------------------------

	/**
	 * Charges all valid reserved orders for a campaign.
	 * Called by the admin action and by Action Scheduler.
	 *
	 * @return array{ success: int, failed: int }
	 */
	public static function charge_campaign( int $product_id ): array {
		if ( ! WCPR_Campaign_Manager::acquire_charge_lock( $product_id ) ) {
			WCPR_Logger::warning( sprintf( 'Charge lock already held for product #%d. Aborting duplicate charge.', $product_id ) );
			return [ 'success' => 0, 'failed' => 0 ];
		}

		WCPR_Campaign_Manager::set_campaign_state( $product_id, WCPR_Campaign_Manager::STATE_CHARGING );

		$orders  = WCPR_Campaign_Manager::get_reserved_orders( $product_id );
		$success = 0;
		$failed  = 0;

		// Move orders to charge-pending first so we know the batch has started.
		foreach ( $orders as $order ) {
			$status = $order->get_status();
			if ( in_array( $status, [ 'wcpr-reserved', 'wcpr-goal-met' ], true ) ) {
				$order->set_status( 'wcpr-charge-pending' );
				$order->add_order_note( __( 'Preorder charge batch started. Order queued for charging.', 'woo-conditional-preorders' ) );
				$order->save();
			}
		}

		foreach ( $orders as $order ) {
			if ( 'processing' === $order->get_status() ) {
				// Already charged (shouldn't happen, but skip).
				$success++;
				continue;
			}

			if ( self::charge_order( $order ) ) {
				$success++;
			} else {
				$failed++;
				// Fire email action for payment-failed notification.
				do_action( 'wcpr_send_payment_failed_email', $order );
			}
		}

		WCPR_Campaign_Manager::set_campaign_state(
			$product_id,
			$failed === 0 ? WCPR_Campaign_Manager::STATE_FUNDED : WCPR_Campaign_Manager::STATE_FUNDED
		);

		WCPR_Campaign_Manager::release_charge_lock( $product_id );

		/**
		 * Fires after a campaign charge batch completes.
		 *
		 * @param int $product_id
		 * @param int $success    Number of successful charges.
		 * @param int $failed     Number of failed charges.
		 */
		do_action( 'wcpr_campaign_charge_complete', $product_id, $success, $failed );

		WCPR_Logger::info( sprintf(
			'Charge batch complete for product #%d. Success: %d, Failed: %d.',
			$product_id,
			$success,
			$failed
		) );

		return compact( 'success', 'failed' );
	}

	// -------------------------------------------------------------------------
	// Private helpers
	// -------------------------------------------------------------------------

	/**
	 * Returns a Stripe PHP client instance using the WooCommerce Stripe gateway's
	 * configured secret key, or null if the gateway is unavailable.
	 */
	private static function get_stripe_client(): ?\Stripe\StripeClient {
		if ( ! class_exists( '\Stripe\StripeClient' ) ) {
			WCPR_Logger::error( 'Stripe PHP library not loaded.' );
			return null;
		}

		$gateways = WC()->payment_gateways()->payment_gateways();
		$stripe   = $gateways['stripe'] ?? null;
		if ( ! $stripe ) {
			WCPR_Logger::error( 'WooCommerce Stripe gateway not found.' );
			return null;
		}

		$test_mode  = 'yes' === $stripe->get_option( 'testmode' );
		$secret_key = $test_mode
			? $stripe->get_option( 'test_secret_key' )
			: $stripe->get_option( 'secret_key' );

		if ( ! $secret_key ) {
			WCPR_Logger::error( 'Stripe secret key not configured.' );
			return null;
		}

		return new \Stripe\StripeClient( $secret_key );
	}

	/**
	 * Converts a decimal amount to the smallest Stripe currency unit (cents).
	 */
	private static function to_stripe_amount( float $amount, string $currency ): int {
		$zero_decimal_currencies = [
			'bif', 'clp', 'djf', 'gnf', 'jpy', 'kmf', 'krw', 'mga',
			'pyg', 'rwf', 'ugx', 'vnd', 'vuv', 'xaf', 'xof', 'xpf',
		];
		if ( in_array( $currency, $zero_decimal_currencies, true ) ) {
			return (int) round( $amount );
		}
		return (int) round( $amount * 100 );
	}

	/**
	 * Retrieves the most recent WC payment token for the order's customer
	 * from the Stripe gateway.
	 */
	private static function get_wc_payment_token_for_order( WC_Order $order ): ?WC_Payment_Token {
		$customer_id = $order->get_customer_id();
		if ( ! $customer_id ) {
			return null;
		}

		$tokens = WC_Payment_Tokens::get_customer_tokens( $customer_id, 'stripe' );
		if ( empty( $tokens ) ) {
			return null;
		}

		// Return the default token, or the most recently added.
		foreach ( $tokens as $token ) {
			if ( $token->is_default() ) {
				return $token;
			}
		}
		return end( $tokens ) ?: null;
	}

	/**
	 * Attempts to find the Stripe payment method ID from order meta or WC tokens.
	 */
	private static function get_stripe_pm_id_from_order( WC_Order $order ): string {
		// WooCommerce Stripe >= 7.x stores _payment_method_id.
		$pm = $order->get_meta( '_payment_method_id' );
		if ( $pm ) {
			return $pm;
		}

		// Older: _stripe_source_id may hold a pm_ or src_ reference.
		$source = $order->get_meta( '_stripe_source_id' );
		if ( $source && 0 === strpos( $source, 'pm_' ) ) {
			return $source;
		}

		// Fall back to WC token lookup.
		$token = self::get_wc_payment_token_for_order( $order );
		if ( $token && method_exists( $token, 'get_token' ) ) {
			return $token->get_token();
		}

		return '';
	}
}
