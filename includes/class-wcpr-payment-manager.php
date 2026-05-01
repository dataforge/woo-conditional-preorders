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

	/** Cached Stripe client instance (reused within a single request). */
	private static ?\Stripe\StripeClient $stripe_client_cache = null;

	public static function init(): void {
		// Capture Stripe token data after the gateway's process_payment() completes and
		// calls payment_complete(). This fires AFTER Stripe has written customer/PM meta.
		// Priority 20 so it runs before WCPR_Cart_Checkout::handle_order_processed (priority 30).
		add_action( 'woocommerce_payment_complete', [ __CLASS__, 'capture_stripe_token' ], 20, 1 );

		// For $0 SetupIntent orders, Stripe skips saving the source unless forced.
		add_filter( 'wc_stripe_force_save_source', [ __CLASS__, 'force_stripe_save_source' ], 10, 2 );

		// When an order is reserved, store the WC payment token ID.
		add_action( 'wcpr_order_reserved', [ __CLASS__, 'store_payment_token_id' ], 10, 2 );

		// Refund deposit when a reservation is cancelled (campaign failed or admin).
		add_action( 'wcpr_reservation_cancelled_campaign_failed', [ __CLASS__, 'maybe_refund_deposit' ], 10, 2 );
		add_action( 'wcpr_reservation_cancelled_admin', [ __CLASS__, 'maybe_refund_deposit' ], 10, 2 );
	}

	/**
	 * Tells WooCommerce Stripe to save the payment source even for $0 total orders
	 * that contain a conditional preorder product.
	 *
	 * @param bool  $save
	 * @param mixed $customer  Stripe customer object (gateway-provided).
	 */
	public static function force_stripe_save_source( bool $save, $customer ): bool {
		if ( ! $save && is_checkout() && self::is_preorder_save_and_charge_mode_supported() ) {
			return true;
		}
		return $save;
	}

	/**
	 * Returns true when the current checkout cart contains an active preorder campaign
	 * using a deferred-charging mode that requires a saved payment method.
	 */
	private static function is_preorder_save_and_charge_mode_supported(): bool {
		$product_id = WCPR_Cart_Checkout::get_preorder_product_in_cart();
		if ( ! $product_id ) {
			return false;
		}

		if ( ! WCPR_Campaign_Manager::is_active( $product_id ) ) {
			return false;
		}

		$mode = WCPR_Campaign_Manager::get_charge_mode( $product_id );
		return in_array( $mode, [ 'save_charge_later', 'deposit' ], true );
	}

	// -------------------------------------------------------------------------
	// Token capture at checkout
	// -------------------------------------------------------------------------

	/**
	 * Fires on woocommerce_payment_complete, after the gateway's process_payment() has
	 * written Stripe meta to the order. Captures customer/PM identifiers for later
	 * off-session charging.
	 */
	public static function capture_stripe_token( int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		if ( ! $order->get_meta( '_wcpr_campaign_product_id' ) ) {
			return;
		}

		// Guard against double-capture (payment_complete can fire more than once in some flows).
		if ( $order->get_meta( '_wcpr_verification_status' ) ) {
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

		// Deposit mode: the intent ID is a PaymentIntent (pi_) for the deposit charge.
		// Store it separately so we can issue a refund if the campaign fails.
		if ( (float) $order->get_meta( '_wcpr_deposit_to_charge' ) > 0
			&& $stripe_intent_id
			&& 0 === strpos( $stripe_intent_id, 'pi_' )
		) {
			$order->update_meta_data( '_wcpr_deposit_stripe_intent_id', $stripe_intent_id );
		}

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
		$product_id = (int) $order->get_meta( '_wcpr_campaign_product_id' );
		if ( ! $product_id ) {
			return self::handle_charge_failure(
				$order,
				'missing_campaign_meta',
				__( 'This order is missing preorder campaign information.', 'woo-conditional-preorders' )
			);
		}

		$state = WCPR_Campaign_Manager::get_campaign_state( $product_id );
		if ( ! in_array( $state, [
			WCPR_Campaign_Manager::STATE_ACTIVE,
			WCPR_Campaign_Manager::STATE_GOAL_MET,
			WCPR_Campaign_Manager::STATE_CHARGING,
			WCPR_Campaign_Manager::STATE_FUNDED,
		], true )
		) {
			return self::handle_charge_failure(
				$order,
				'invalid_campaign_state',
				__( 'The campaign is no longer in a chargeable state.', 'woo-conditional-preorders' )
			);
		}

		$status = $order->get_status();
		if ( ! in_array( $status, [ 'wcpr-reserved', 'wcpr-goal-met', 'wcpr-charge-pending', 'wcpr-charge-failed' ], true ) ) {
			return self::handle_charge_failure(
				$order,
				'invalid_order_status',
				__( 'This preorder order is not in a chargeable status.', 'woo-conditional-preorders' )
			);
		}

		$stripe_customer_id = $order->get_meta( '_wcpr_stripe_customer_id' );
		$stripe_pm_id       = $order->get_meta( '_wcpr_stripe_payment_method_id' );

		if ( ! $stripe_customer_id || ! $stripe_pm_id ) {
			WCPR_Logger::error( sprintf(
				'Order #%d missing Stripe customer or payment method ID. Cannot charge.',
				$order->get_id()
			) );
			return self::handle_charge_failure(
				$order,
				'missing_payment_method',
				__( 'The saved customer or payment method from the original preorder is missing.', 'woo-conditional-preorders' )
			);
		}

		$reserved_total_raw = $order->get_meta( '_wcpr_reserved_total' );
		if ( '' === $reserved_total_raw || ! is_numeric( $reserved_total_raw ) ) {
			// Backward compatibility with existing reservations created before
			// reserved_total was stored separately. Fallback to reserved_amount.
			$reserved_total_raw = $order->get_meta( '_wcpr_reserved_amount' );
			if ( '' !== $reserved_total_raw && is_numeric( $reserved_total_raw ) ) {
				$order->update_meta_data( '_wcpr_reserved_total', (float) $reserved_total_raw );
				$order->save();
			}
		}

		if ( '' === $reserved_total_raw || ! is_numeric( $reserved_total_raw ) ) {
			WCPR_Logger::error( sprintf(
				'Order #%d has an invalid or missing _wcpr_reserved_total value. Cannot determine charge amount.',
				$order->get_id()
			) );
			return self::handle_charge_failure(
				$order,
				'missing_reserved_total',
				__( 'The reserved preorder total is missing or invalid.', 'woo-conditional-preorders' )
			);
		}

		$reserved_total = max( 0.0, (float) $reserved_total_raw );
		$deposit_paid   = max( 0.0, (float) $order->get_meta( '_wcpr_deposit_paid' ) );
		$amount         = round( $reserved_total - $deposit_paid, wc_get_price_decimals() );
		$currency       = strtolower( $order->get_meta( '_wcpr_reserved_currency' ) ?: $order->get_currency() );
		$gateway_id     = (string) ( $order->get_meta( '_wcpr_gateway_id' ) ?: $order->get_payment_method() );

		// Deposit already covered the full amount — no balance charge needed.
		if ( $amount <= 0 ) {
			if ( $amount < 0 ) {
				WCPR_Logger::warning( sprintf(
					'Order #%d has reserve/deposit mismatch: deposit (%s) exceeds reserved total (%s).',
					$order->get_id(),
					wc_price( $deposit_paid ),
					wc_price( $reserved_total )
				) );
			}

			$order->add_order_note( __( 'Deposit payment covered the full order amount. No balance charge required.', 'woo-conditional-preorders' ) );
			$order->update_meta_data( '_wcpr_charge_attempts', ( (int) $order->get_meta( '_wcpr_charge_attempts' ) ) + 1 );
			$order->update_meta_data( '_wcpr_last_charge_attempt_at', time() );
			$order->set_status( 'processing' );
			$order->save();
			WCPR_Logger::info( sprintf( 'Order #%d: deposit covers full amount, moving directly to processing.', $order->get_id() ) );
			return true;
		}

		$stripe_amount = self::to_stripe_amount( $amount, $currency );

		// Handle pathological rounding cases (e.g. tiny balances in zero-decimal
		// currencies) before making the API request.
		if ( $stripe_amount <= 0 ) {
			return self::handle_charge_failure(
				$order,
				'zero_charge_amount',
				__( 'The remaining balance is too small to charge with the current currency.', 'woo-conditional-preorders' )
			);
		}

		try {
			if ( self::is_woopayments_gateway( $gateway_id ) ) {
				return self::charge_order_with_woopayments( $order, $amount, $currency, $stripe_customer_id, $stripe_pm_id, $deposit_paid );
			}

			$stripe = self::get_stripe_client();
			if ( ! $stripe ) {
				throw new Exception( 'Stripe client unavailable.' );
			}

			// Read current attempt count before incrementing so the idempotency key is
			// unique per attempt but stable on retries of the same attempt.
			$attempt_number = (int) $order->get_meta( '_wcpr_charge_attempts' ) + 1;

			$intent = $stripe->paymentIntents->create(
				[
					'amount'         => $stripe_amount,
					'currency'       => $currency,
					'customer'       => $stripe_customer_id,
					'payment_method' => $stripe_pm_id,
					'off_session'    => true,
					'confirm'        => true,
					'description'    => $deposit_paid > 0
						? sprintf(
							/* translators: %d: order number */
							__( 'Conditional preorder balance charge — Order #%d', 'woo-conditional-preorders' ),
							$order->get_id()
						)
						: sprintf(
							/* translators: %d: order number */
							__( 'Conditional preorder charge — Order #%d', 'woo-conditional-preorders' ),
							$order->get_id()
						),
					'metadata'       => [
						'order_id'   => $order->get_id(),
						'product_id' => $order->get_meta( '_wcpr_campaign_product_id' ),
						'site_url'   => home_url(),
					],
				],
				[
					// Prevents duplicate charges if this request is retried due to a network
					// error. Key is per-attempt so genuine retries after failure use a new key.
					'idempotency_key' => 'wcpr_charge_' . $order->get_id() . '_attempt_' . $attempt_number,
				]
			);

			// Success.
			$order->update_meta_data( '_wcpr_last_charge_error', '' );
			$order->update_meta_data( '_wcpr_charge_attempts', ( (int) $order->get_meta( '_wcpr_charge_attempts' ) ) + 1 );
			$order->update_meta_data( '_wcpr_last_charge_attempt_at', time() );
			$order->update_meta_data( '_wcpr_charge_stripe_intent_id', $intent->id );
			$order->add_order_note( $deposit_paid > 0
				? sprintf(
					/* translators: %s: Stripe PaymentIntent ID */
					__( 'Conditional preorder balance charge successful. Stripe PaymentIntent: %s', 'woo-conditional-preorders' ),
					esc_html( $intent->id )
				)
				: sprintf(
					/* translators: %s: Stripe PaymentIntent ID */
					__( 'Conditional preorder charge successful. Stripe PaymentIntent: %s', 'woo-conditional-preorders' ),
					esc_html( $intent->id )
				)
			);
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

		} catch ( \Throwable $e ) {
			// Catches both Exception subclasses and PHP 7 Error subclasses (TypeError, etc.)
			// so a fatal in the Stripe SDK never leaves the order stranded in charge-pending.
			return self::handle_charge_failure( $order, 'exception', $e->getMessage() );
		}
	}

	private static function handle_charge_failure( WC_Order $order, string $code, string $message ): bool {
		$product_id = (int) $order->get_meta( '_wcpr_campaign_product_id' );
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
		do_action( 'wcpr_order_charge_failed', $order, $product_id, $code, $message );

		WCPR_Logger::error( sprintf( 'Order #%d charge failed: %s — %s', $order->get_id(), $code, $message ) );
		return false;
	}

	private static function charge_order_with_woopayments( WC_Order $order, float $amount, string $currency, string $customer_id, string $payment_method_id, float $deposit_paid ): bool {
		if ( ! class_exists( '\WCPay\Core\Server\Request\Create_And_Confirm_Intention' ) ) {
			throw new Exception( 'WooPayments intent request class unavailable.' );
		}

		$stripe_amount = self::to_stripe_amount( $amount, $currency );
		if ( $stripe_amount <= 0 ) {
			return self::handle_charge_failure(
				$order,
				'zero_charge_amount',
				__( 'The remaining balance is too small to charge with the current currency.', 'woo-conditional-preorders' )
			);
		}

		$request = \WCPay\Core\Server\Request\Create_And_Confirm_Intention::create();
		$request->set_amount( $stripe_amount );
		$request->set_currency_code( $currency );
		$request->set_customer( $customer_id );
		$request->set_payment_method( $payment_method_id );
		$request->set_capture_method( false );
		$request->set_off_session( true );
		$request->set_payment_methods( [ self::get_woopayments_payment_method_type( $order ) ] );
		$request->set_metadata( [
			'order_id'     => $order->get_id(),
			'order_number' => $order->get_order_number(),
			'product_id'   => $order->get_meta( '_wcpr_campaign_product_id' ),
			'site_url'     => home_url(),
			'wcpr_charge'  => 'yes',
		] );

		$intent = $request->send();
		$status = method_exists( $intent, 'get_status' ) ? (string) $intent->get_status() : '';
		if ( ! in_array( $status, [ 'succeeded', 'processing' ], true ) ) {
			$error = method_exists( $intent, 'get_last_payment_error' ) ? (array) $intent->get_last_payment_error() : [];
			return self::handle_charge_failure(
				$order,
				(string) ( $error['code'] ?? $status ?: 'woopayments_charge_failed' ),
				(string) ( $error['message'] ?? __( 'WooPayments did not confirm the off-session preorder charge.', 'woo-conditional-preorders' ) )
			);
		}

		$intent_id = method_exists( $intent, 'get_id' ) ? (string) $intent->get_id() : '';
		$order->update_meta_data( '_wcpr_last_charge_error', '' );
		$order->update_meta_data( '_wcpr_charge_attempts', ( (int) $order->get_meta( '_wcpr_charge_attempts' ) ) + 1 );
		$order->update_meta_data( '_wcpr_last_charge_attempt_at', time() );
		if ( $intent_id ) {
			$order->update_meta_data( '_wcpr_charge_stripe_intent_id', $intent_id );
			$order->set_transaction_id( $intent_id );
		}
		$order->add_order_note( $deposit_paid > 0
			? sprintf(
				/* translators: %s: WooPayments/Stripe PaymentIntent ID */
				__( 'Conditional preorder balance charge successful via WooPayments. PaymentIntent: %s', 'woo-conditional-preorders' ),
				esc_html( $intent_id )
			)
			: sprintf(
				/* translators: %s: WooPayments/Stripe PaymentIntent ID */
				__( 'Conditional preorder charge successful via WooPayments. PaymentIntent: %s', 'woo-conditional-preorders' ),
				esc_html( $intent_id )
			)
		);
		$order->set_status( 'processing' );
		$order->save();

		WCPR_Logger::info( sprintf( 'Order #%d charged successfully via WooPayments. PI: %s', $order->get_id(), $intent_id ) );
		return true;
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
		$initial_state = WCPR_Campaign_Manager::get_campaign_state( $product_id );
		if ( ! in_array( $initial_state, [
			WCPR_Campaign_Manager::STATE_GOAL_MET,
			WCPR_Campaign_Manager::STATE_CHARGING,
		], true ) ) {
			return [ 'success' => 0, 'failed' => 0 ];
		}

		if ( ! WCPR_Campaign_Manager::acquire_charge_lock( $product_id ) ) {
			WCPR_Logger::warning( sprintf( 'Charge lock already held for product #%d. Aborting duplicate charge.', $product_id ) );
			return [ 'success' => 0, 'failed' => 0 ];
		}

		WCPR_Campaign_Manager::set_campaign_state( $product_id, WCPR_Campaign_Manager::STATE_CHARGING );

		// Use CHARGEABLE_STATUSES (wcpr-reserved, wcpr-goal-met only) to prevent double-charging
		// orders left in wcpr-charge-pending by a previously interrupted batch.
		$orders  = WCPR_Campaign_Manager::get_chargeable_orders( $product_id );
		$success = 0;
		$failed  = 0;

		try {
			$current_state = WCPR_Campaign_Manager::get_campaign_state( $product_id );
			if ( ! in_array( $current_state, [ WCPR_Campaign_Manager::STATE_GOAL_MET, WCPR_Campaign_Manager::STATE_CHARGING ], true ) ) {
				return compact( 'success', 'failed' );
			}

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
				$current_state = WCPR_Campaign_Manager::get_campaign_state( $product_id );
				if ( ! in_array( $current_state, [ WCPR_Campaign_Manager::STATE_GOAL_MET, WCPR_Campaign_Manager::STATE_CHARGING ], true ) ) {
					break;
				}

				if ( self::charge_order( $order ) ) {
					$success++;
				} else {
					$failed++;
					// Fire email action for payment-failed notification.
					do_action( 'wcpr_send_payment_failed_email', $order );
				}
			}
		} finally {
			// Always release the lock, even if an exception propagates.
			WCPR_Campaign_Manager::release_charge_lock( $product_id );
		}

		// Only mark funded when every eligible order was charged and no remaining
		// pending/failed charge work is still queued for this campaign.
		$current_state = WCPR_Campaign_Manager::get_campaign_state( $product_id );
		if ( in_array( $current_state, [ WCPR_Campaign_Manager::STATE_GOAL_MET, WCPR_Campaign_Manager::STATE_CHARGING ], true ) ) {
			$still_pending_or_failed = self::has_pending_or_failed_charge_orders( $product_id );
			$new_state               = ( 0 === $failed && ! $still_pending_or_failed )
				? WCPR_Campaign_Manager::STATE_FUNDED
				: WCPR_Campaign_Manager::STATE_CHARGING;
			WCPR_Campaign_Manager::set_campaign_state( $product_id, $new_state );
		}

		if ( in_array( $current_state, [ WCPR_Campaign_Manager::STATE_GOAL_MET, WCPR_Campaign_Manager::STATE_CHARGING ], true ) ) {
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
		} else {
			WCPR_Logger::info( sprintf(
				'Charge batch skipped completion event for product #%d because campaign state is now "%s".',
				$product_id,
				$current_state
			) );
		}

		return compact( 'success', 'failed' );
	}

	/**
	 * Detects whether a campaign still has orders waiting to be charged or recently
	 * failed charges that should block a funded state transition.
	 */
	private static function has_pending_or_failed_charge_orders( int $product_id ): bool {
		$orders = wc_get_orders( [
			'status'     => [ 'wcpr-charge-pending', 'wcpr-charge-failed' ],
			'limit'      => 1,
			'return'     => 'objects',
			'meta_query' => [
				[
					'key'   => '_wcpr_campaign_product_id',
					'value' => $product_id,
				],
			],
		] );

		return ! empty( $orders );
	}

	// -------------------------------------------------------------------------
	// Retry queue
	// -------------------------------------------------------------------------

	/**
	 * Scans all orders in wcpr-charge-failed status and retries those whose
	 * campaign has retry enabled and whose interval and attempt ceiling allow it.
	 * Called every 6 hours by Action Scheduler.
	 */
	public static function process_retry_queue(): void {
		$failed_orders = wc_get_orders( [
			'status' => [ 'wcpr-charge-failed' ],
			'limit'  => -1,
			'return' => 'objects',
		] );

		foreach ( $failed_orders as $order ) {
			$product_id = (int) $order->get_meta( '_wcpr_campaign_product_id' );
			if ( ! $product_id ) {
				continue;
			}

			// Only retry for funded/charging campaigns — not for cancelled or failed ones.
			$state = WCPR_Campaign_Manager::get_campaign_state( $product_id );
			if ( ! in_array( $state, [ WCPR_Campaign_Manager::STATE_FUNDED, WCPR_Campaign_Manager::STATE_CHARGING ], true ) ) {
				continue;
			}

			if ( 'yes' !== get_post_meta( $product_id, '_wcpr_retry_enabled', true ) ) {
				continue;
			}

			$max_attempts    = max( 1, (int) ( get_post_meta( $product_id, '_wcpr_retry_max_attempts', true ) ?: 3 ) );
			$interval_days   = max( 1, (int) ( get_post_meta( $product_id, '_wcpr_retry_interval_days', true ) ?: 3 ) );
			$attempts        = (int) $order->get_meta( '_wcpr_charge_attempts' );
			$last_attempt_at = (int) $order->get_meta( '_wcpr_last_charge_attempt_at' );

			if ( $attempts >= $max_attempts ) {
				continue;
			}

			$next_attempt_after = $last_attempt_at + ( $interval_days * DAY_IN_SECONDS );
			if ( time() < $next_attempt_after ) {
				continue;
			}

			WCPR_Logger::info( sprintf(
				'Retrying charge for order #%d (attempt %d of %d).',
				$order->get_id(),
				$attempts + 1,
				$max_attempts
			) );

			$order->set_status( 'wcpr-charge-pending' );
			$order->add_order_note( sprintf(
				/* translators: 1: attempt number, 2: max attempts */
				__( 'Retrying charge — attempt %1$d of %2$d.', 'woo-conditional-preorders' ),
				$attempts + 1,
				$max_attempts
			) );
			$order->save();

			$success = self::charge_order( $order );

			if ( ! $success ) {
				$new_attempts = (int) $order->get_meta( '_wcpr_charge_attempts' );
				if ( $new_attempts >= $max_attempts ) {
					$order->add_order_note( __( 'Maximum charge retry attempts reached. No further automatic retries will be attempted.', 'woo-conditional-preorders' ) );
					$order->save();

					/**
					 * Fires when a preorder order has exhausted all charge retry attempts.
					 *
					 * @param WC_Order $order
					 * @param int      $product_id
					 */
					do_action( 'wcpr_charge_retries_exhausted', $order, $product_id );
					// Send a final payment failed email at exhaustion so the customer
					// knows to update their payment method.
					do_action( 'wcpr_send_payment_failed_email', $order );
				} else {
					// Re-send payment failed email for each failed retry.
					do_action( 'wcpr_send_payment_failed_email', $order );
				}
			}
		}
	}

	// -------------------------------------------------------------------------
	// Deposit support
	// -------------------------------------------------------------------------

	/**
	 * Computes the deposit amount to charge at checkout for deposit-mode campaigns.
	 *
	 * @param int   $product_id  Campaign product ID.
	 * @param float $cart_total  The real (unfiltered) cart total.
	 * @return float Deposit amount, or 0.0 if not applicable.
	 */
	public static function calculate_deposit_amount( int $product_id, float $cart_total ): float {
		$deposit_type   = get_post_meta( $product_id, '_wcpr_deposit_type', true );
		$deposit_amount = (float) get_post_meta( $product_id, '_wcpr_deposit_amount', true );
		$cart_total     = max( 0.0, $cart_total );

		if ( $deposit_amount <= 0 || ! $deposit_type || 'none' === $deposit_type ) {
			return 0.0;
		}

		$deposit_amount = max( 0.0, $deposit_amount );

		switch ( $deposit_type ) {
			case 'fixed':
				return min( $deposit_amount, $cart_total );

			case 'percentage':
				$pct = min( 100.0, $deposit_amount );
				return round( $cart_total * ( $pct / 100 ), wc_get_price_decimals() );

			default:
				return 0.0;
		}
	}

	/**
	 * Refunds the deposit on a reservation order via Stripe.
	 */
	public static function refund_deposit( WC_Order $order ): bool {
		$deposit_paid = (float) $order->get_meta( '_wcpr_deposit_paid' );
		if ( $deposit_paid <= 0 ) {
			return true;
		}

		if ( 'yes' === $order->get_meta( '_wcpr_deposit_refunded' ) ) {
			return true; // Already refunded.
		}

		$intent_id = $order->get_meta( '_wcpr_deposit_stripe_intent_id' );
		if ( ! $intent_id ) {
			WCPR_Logger::error( sprintf(
				'Order #%d: cannot refund deposit — no deposit PaymentIntent ID stored.',
				$order->get_id()
			) );
			$order->add_order_note( __( 'Deposit refund failed: no Stripe PaymentIntent ID found for this deposit.', 'woo-conditional-preorders' ) );
			$order->save();
			return false;
		}

		$currency = strtolower( $order->get_meta( '_wcpr_reserved_currency' ) ?: $order->get_currency() );

		try {
			$stripe = self::get_stripe_client();
			if ( ! $stripe ) {
				throw new Exception( 'Stripe client unavailable.' );
			}

			$refund = $stripe->refunds->create(
				[
					'payment_intent' => $intent_id,
					'amount'         => self::to_stripe_amount( $deposit_paid, $currency ),
					'metadata'       => [
						'order_id'   => $order->get_id(),
						'product_id' => $order->get_meta( '_wcpr_campaign_product_id' ),
						'reason'     => 'campaign_failed',
					],
				],
				[
					// Prevents duplicate refunds if this request is retried after a network error.
					// The _wcpr_deposit_refunded guard also protects against double-refund, but the
					// idempotency key is the last-line defence if the meta write fails mid-way.
					'idempotency_key' => 'wcpr_refund_deposit_' . $order->get_id(),
				]
			);

			$order->add_order_note( sprintf(
				/* translators: 1: formatted deposit amount, 2: Stripe refund ID */
				__( 'Conditional preorder deposit refunded. Amount: %1$s. Stripe Refund ID: %2$s', 'woo-conditional-preorders' ),
				wc_price( $deposit_paid ),
				esc_html( $refund->id )
			) );
			$order->update_meta_data( '_wcpr_deposit_refunded', 'yes' );
			$order->update_meta_data( '_wcpr_deposit_refund_id', $refund->id );
			$order->save();

			WCPR_Logger::info( sprintf(
				'Order #%d deposit refunded. Refund ID: %s',
				$order->get_id(),
				$refund->id
			) );
			return true;

		} catch ( Exception $e ) {
			$order->add_order_note( sprintf(
				/* translators: %s: error message */
				__( 'Conditional preorder deposit refund failed: %s', 'woo-conditional-preorders' ),
				esc_html( $e->getMessage() )
			) );
			$order->save();
			WCPR_Logger::error( sprintf(
				'Order #%d deposit refund failed: %s',
				$order->get_id(),
				$e->getMessage()
			) );
			return false;
		}
	}

	/**
	 * Refunds the deposit on a reservation order if one was charged.
	 * Hooked to wcpr_reservation_cancelled_campaign_failed and wcpr_reservation_cancelled_admin.
	 *
	 * @param WC_Order $order
	 * @param int      $product_id
	 */
	public static function maybe_refund_deposit( WC_Order $order, int $product_id ): void {
		if ( (float) $order->get_meta( '_wcpr_deposit_paid' ) > 0 ) {
			self::refund_deposit( $order );
		}
	}

	// -------------------------------------------------------------------------
	// Private helpers
	// -------------------------------------------------------------------------

	/**
	 * Returns the Stripe publishable key from the WooCommerce Stripe gateway settings.
	 */
	public static function get_stripe_publishable_key(): string {
		$gateways = WC()->payment_gateways()->payment_gateways();
		$stripe   = $gateways['stripe'] ?? null;
		if ( ! $stripe ) {
			return '';
		}
		$test_mode = 'yes' === $stripe->get_option( 'testmode' );
		return $test_mode
			? (string) $stripe->get_option( 'test_publishable_key' )
			: (string) $stripe->get_option( 'publishable_key' );
	}

	/**
	 * Returns a Stripe PHP client instance using the WooCommerce Stripe gateway's
	 * configured secret key, or null if the gateway is unavailable.
	 *
	 * Public so other WCPR classes can share this rather than duplicating the logic.
	 */
	public static function get_stripe_client(): ?\Stripe\StripeClient {
		if ( self::$stripe_client_cache ) {
			return self::$stripe_client_cache;
		}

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

		self::$stripe_client_cache = new \Stripe\StripeClient( $secret_key );
		return self::$stripe_client_cache;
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
		// Prefer payment token(s) explicitly attached to this order so we don't
		// accidentally charge a customer's unrelated default card.
		if ( method_exists( $order, 'get_payment_tokens' ) ) {
			$token_ids = array_map( 'absint', (array) $order->get_payment_tokens() );
			foreach ( $token_ids as $token_id ) {
				$token = WC_Payment_Tokens::get( $token_id );
				if ( $token instanceof WC_Payment_Token && self::is_supported_saved_payment_gateway( $token->get_gateway_id() ) ) {
					return $token;
				}
			}
		}

		// Fall back to customer-level tokens for checkout setups that do not store
		// the token on the order object yet still support reuse via tokenized PM.
		$customer_id = (int) $order->get_customer_id();
		if ( $customer_id ) {
			$customer_tokens = WC_Payment_Tokens::get_customer_tokens( $customer_id );
			foreach ( $customer_tokens as $token ) {
				if ( $token instanceof WC_Payment_Token && self::is_supported_saved_payment_gateway( $token->get_gateway_id() ) ) {
					return $token;
				}
			}
		}

		return null;
	}

	private static function is_supported_saved_payment_gateway( string $gateway_id ): bool {
		return 'stripe' === $gateway_id || self::is_woopayments_gateway( $gateway_id );
	}

	private static function is_woopayments_gateway( string $gateway_id ): bool {
		return 0 === strpos( $gateway_id, 'woocommerce_payments' );
	}

	private static function get_woopayments_payment_method_type( WC_Order $order ): string {
		$gateway_id = (string) ( $order->get_meta( '_wcpr_gateway_id' ) ?: $order->get_payment_method() );
		$type       = str_replace( 'woocommerce_payments_', '', $gateway_id );

		if ( $type && $type !== $gateway_id && in_array( $type, [ 'sepa_debit', 'amazon_pay' ], true ) ) {
			return $type;
		}

		return 'card';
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
