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

	/** Pending charge batches older than this are treated as interrupted. */
	private const STALE_CHARGE_PENDING_TTL = 3600;

	/** Time-to-live for a single-order charge lock (seconds). */
	private const ORDER_CHARGE_LOCK_TTL_SECONDS = 1800;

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
		add_action( 'wcpr_reservation_cancelled_customer', [ __CLASS__, 'maybe_refund_deposit' ], 10, 2 );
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

		// Guard against double-capture once verified, but allow an unverified order to
		// be retried by gateways that attach token metadata later in the request.
		if ( 'verified' === $order->get_meta( '_wcpr_verification_status' ) ) {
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

		$order              = self::sync_order_payment_credentials( $order );
		$stripe_customer_id = (string) $order->get_meta( '_wcpr_stripe_customer_id' );
		$pm_id              = (string) $order->get_meta( '_wcpr_stripe_payment_method_id' );

		// Mark verified only when both customer and payment method are available for
		// future off-session charging.
		if ( $stripe_customer_id && $pm_id ) {
			$order->update_meta_data( '_wcpr_verification_status', 'verified' );
		} else {
			$order->update_meta_data( '_wcpr_verification_status', 'unverified' );
			WCPR_Logger::warning( sprintf(
				'Order #%d preorder checkout completed without a full Stripe verification payload (customer: %s, payment method: %s).',
				$order_id,
				$stripe_customer_id ? 'yes' : 'no',
				$pm_id ? 'yes' : 'no'
			) );
		}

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

		self::sync_order_payment_credentials( $order );
	}

	// -------------------------------------------------------------------------
	// Off-session charging
	// -------------------------------------------------------------------------

	/**
	 * Attempts an off-session charge for a single order.
	 * Returns true on success, false on failure.
	 */
	public static function charge_order( WC_Order $order ): bool {
		// Hard stop against double charging, before any check that could route into
		// handle_charge_failure(). Re-checked after the lock on a fresh copy below.
		if ( 'yes' === $order->get_meta( '_wcpr_charge_succeeded' ) ) {
			WCPR_Logger::warning( sprintf( 'Order #%d charge skipped: already charged (status "%s").', $order->get_id(), $order->get_status() ) );
			self::repair_charged_order_status( $order->get_id() );
			return true;
		}

		$product_id = (int) $order->get_meta( '_wcpr_campaign_product_id' );
		if ( ! $product_id ) {
			return self::handle_charge_failure(
				$order,
				'missing_campaign_meta',
				__( 'This order is missing preorder campaign information.', 'woo-conditional-preorders' )
			);
		}

		$status = $order->get_status();
		if ( in_array( $status, [ 'processing', 'completed' ], true ) ) {
			WCPR_Logger::info( sprintf(
				'Order #%d charge skipped because it is already in %s status.',
				$order->get_id(),
				$status
			) );
			return true;
		}

		if ( in_array( $status, [ 'wcpr-cancelled', 'wcpr-camp-failed', 'cancelled', 'refunded' ], true ) ) {
			WCPR_Logger::info( sprintf(
				'Order #%d charge skipped because it is in terminal status "%s".',
				$order->get_id(),
				$status
			) );
			return true;
		}

		// The campaign-state check runs after the lock on a fresh copy (below); doing
		// it here would write a failure to an unlocked, possibly stale order.

		if ( ! in_array( $status, [ 'wcpr-reserved', 'wcpr-goal-met', 'wcpr-charging', 'wcpr-charge-fail' ], true ) ) {
			WCPR_Logger::warning( sprintf(
				'Order #%d charge skipped because status "%s" is not chargeable.',
				$order->get_id(),
				$status
			) );
			return false;
		}

		$order_id = $order->get_id();
		if ( ! self::acquire_order_charge_lock( $order_id ) ) {
			WCPR_Logger::warning( sprintf(
				'Order #%d charge skipped because another charge attempt is already running.',
				$order_id
			) );
			return true;
		}

		try {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return false;
		}

		// Hard stop against double charging: the status can be reverted after a
		// successful charge (e.g. an admin saving a stale order edit screen, which
		// re-posts the old status), but the charge flag is only ever set on success.
		if ( 'yes' === $order->get_meta( '_wcpr_charge_succeeded' ) ) {
			WCPR_Logger::warning( sprintf(
				'Order #%d charge skipped: already charged (status "%s").',
				$order_id,
				$order->get_status()
			) );
			self::repair_charged_order_status_unlocked( $order );
			return true;
		}

		$status = $order->get_status();
		if ( in_array( $status, [ 'processing', 'completed', 'wcpr-cancelled', 'wcpr-camp-failed', 'cancelled', 'refunded' ], true ) ) {
			WCPR_Logger::info( sprintf(
				'Order #%d charge skipped after lock because it is now in status "%s".',
				$order_id,
				$status
			) );
			return true;
		}

		if ( ! in_array( $status, [ 'wcpr-reserved', 'wcpr-goal-met', 'wcpr-charging', 'wcpr-charge-fail' ], true ) ) {
			WCPR_Logger::warning( sprintf(
				'Order #%d charge skipped after lock because status "%s" is not chargeable.',
				$order_id,
				$status
			) );
			return false;
		}

		$state = WCPR_Campaign_Manager::get_campaign_state( $product_id );
		if ( ! in_array( $state, [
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

		$order              = self::sync_order_payment_credentials( $order );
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
			self::mark_order_charge_succeeded( $order, $product_id );
			try {
				self::restore_order_totals_for_final_charge( $order );
				$order->set_status( 'processing' );
				$order->save();
				$save_error = self::last_save_error_message( $order );
				if ( '' !== $save_error ) {
					throw new \RuntimeException( $save_error );
				}
			} catch ( \Throwable $e ) {
				// Already marked charged, so this finishes the success path rather than
				// failing the order, and keeps one bad order from aborting a batch.
				return self::handle_charge_failure( $order, 'exception', $e->getMessage() );
			}
			self::do_order_charge_succeeded_action( $order, $product_id );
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

			$attempt = self::prepare_charge_attempt( $order );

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
					// error. Ambiguous failures preserve this key for the next retry.
					'idempotency_key' => $attempt['key'],
				]
			);

			// An off-session confirm normally throws on failure, but don't treat a
			// returned intent as paid unless Stripe says so (mirrors the WooPayments path).
			$intent_status = (string) ( $intent->status ?? '' );
			if ( ! in_array( $intent_status, [ 'succeeded', 'processing' ], true ) ) {
				return self::handle_charge_failure(
					$order,
					'stripe_intent_' . ( $intent_status ?: 'unknown' ),
					sprintf(
						/* translators: %s: Stripe PaymentIntent status */
						__( 'Stripe did not confirm the off-session preorder charge (status: %s).', 'woo-conditional-preorders' ),
						$intent_status ?: 'unknown'
					)
				);
			}

			// Success.
			$order->update_meta_data( '_wcpr_last_charge_error', '' );
			$order->update_meta_data( '_wcpr_last_charge_attempt_at', time() );
			self::clear_charge_attempt_meta( $order );
			$order->update_meta_data( '_wcpr_charge_stripe_intent_id', $intent->id );
			self::mark_order_charge_succeeded( $order, $product_id );
			self::restore_order_totals_for_final_charge( $order );
			$order->set_transaction_id( $intent->id );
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
			if ( '' !== ( $save_error = self::last_save_error_message( $order ) ) ) {
				// WooCommerce records a failed write instead of throwing; the charge
				// went through, so let the already-charged guard persist it.
				return self::handle_charge_failure( $order, 'save_failed', $save_error );
			}
			self::do_order_charge_succeeded_action( $order, $product_id );

			WCPR_Logger::info( sprintf( 'Order #%d charged successfully. PI: %s', $order->get_id(), $intent->id ) );
			return true;

		} catch ( \Stripe\Exception\CardException $e ) {
			return self::handle_charge_failure( $order, $e->getError()->code ?? 'card_error', $e->getMessage() );

		} catch ( \Stripe\Exception\ApiConnectionException $e ) {
			return self::handle_charge_failure( $order, 'stripe_connection_error', $e->getMessage(), true );

		} catch ( \Stripe\Exception\ApiErrorException $e ) {
			$code = $e->getStripeCode() ?? 'stripe_api_error';
			// authentication_required means the card needs SCA — send update link.
			return self::handle_charge_failure( $order, $code, $e->getMessage() );

		} catch ( \Throwable $e ) {
			// Catches both Exception subclasses and PHP 7 Error subclasses (TypeError, etc.)
			// so a fatal in the Stripe SDK never leaves the order stranded in wcpr-charging.
			return self::handle_charge_failure( $order, 'exception', $e->getMessage() );
		}
		} finally {
			self::release_order_charge_lock( $order_id );
		}
	}

	private static function handle_charge_failure( WC_Order $order, string $code, string $message, bool $preserve_idempotency = false ): bool {
		// Never mark an order failed once the gateway has confirmed the charge. The
		// post-charge save() and wcpr_order_charge_succeeded run inside charge_order()'s
		// catch-all, so an exception from a status-transition or integration hook
		// (e.g. Drive provisioning) would otherwise flip a paid order to
		// wcpr-charge-fail, clear its idempotency key and queue it for a second charge.
		if ( 'yes' === $order->get_meta( '_wcpr_charge_succeeded' ) ) {
			WCPR_Logger::error( sprintf(
				'Order #%d: post-charge processing raised "%s" (%s) after a successful charge. Order left as charged; not marking failed.',
				$order->get_id(),
				$message,
				$code
			) );
			$order->add_order_note( sprintf(
				/* translators: %s: error message */
				__( 'Conditional preorder was charged successfully, but post-charge processing raised an error: %s. The order was NOT marked failed; please review it.', 'woo-conditional-preorders' ),
				esc_html( $message )
			) );

			// Finish the success path the exception interrupted. If it was thrown before
			// save(), the charge is only in memory: persist it now, or stale-pending
			// recovery would later move the order to charge-fail and charge it again.
			// If it was thrown by a status-transition listener, the order is saved but
			// wcpr_order_charge_succeeded never fired (the dispatch marker dedupes).
			$persist_error = '';
			try {
				if ( ! $order->has_status( [ 'processing', 'completed' ] ) ) {
					$order->set_status( 'processing' );
				}
				$order->save();
				$persist_error = self::last_save_error_message( $order );
			} catch ( \Throwable $e ) {
				$persist_error = $e->getMessage();
			}

			if ( '' !== $persist_error ) {
				// Last resort: get the charge flag into the database on its own, so
				// charge_order()'s hard stop blocks any retry (and repairs the status).
				try {
					$order->save_meta_data();
				} catch ( \Throwable $e ) {
					$persist_error .= ' / meta: ' . $e->getMessage();
				}
				WCPR_Logger::error( sprintf(
					'CRITICAL: order #%d was charged but the order could not be saved (%s). Review it manually; do not re-charge.',
					$order->get_id(),
					$persist_error
				) );
				$order->add_order_note( sprintf(
					/* translators: %s: error message */
					__( 'CRITICAL: this conditional preorder was charged, but the order could not be saved (%s). Review it manually and do not charge it again.', 'woo-conditional-preorders' ),
					esc_html( $persist_error )
				) );
				return true;
			}

			self::attach_woopayments_intent_by_id( $order );
			self::do_order_charge_succeeded_action( $order, (int) $order->get_meta( '_wcpr_campaign_product_id' ) );
			return true;
		}

		$product_id = (int) $order->get_meta( '_wcpr_campaign_product_id' );
		$attempts   = (int) $order->get_meta( '_wcpr_charge_attempts' );

		if ( ! $order->get_meta( '_wcpr_charge_attempt_number' ) ) {
			$order->update_meta_data( '_wcpr_charge_attempts', $attempts + 1 );
		}
		$order->update_meta_data( '_wcpr_last_charge_attempt_at', time() );
		$order->update_meta_data( '_wcpr_last_charge_error', $code );
		if ( $preserve_idempotency && $order->get_meta( '_wcpr_charge_idempotency_key' ) ) {
			$order->update_meta_data( '_wcpr_retry_same_charge_attempt', 'yes' );
			$order->delete_meta_data( '_wcpr_charge_pending_started_at' );
		} else {
			self::clear_charge_attempt_meta( $order );
		}
		$order->set_status( 'wcpr-charge-fail' );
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

		$attempt = self::prepare_charge_attempt( $order );
		$request = \WCPay\Core\Server\Request\Create_And_Confirm_Intention::create();
		foreach ( [ 'set_amount', 'set_currency_code', 'set_customer', 'set_payment_method', 'set_capture_method', 'set_off_session', 'set_payment_methods', 'set_metadata', 'send' ] as $method ) {
			if ( ! method_exists( $request, $method ) ) {
				throw new Exception( sprintf( 'WooPayments intent request method unavailable: %s.', $method ) );
			}
		}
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

		$idempotency_filter = function ( array $headers ) use ( $attempt ): array {
			$headers['Idempotency-Key'] = $attempt['key'];
			return $headers;
		};
		add_filter( 'wcpay_api_request_headers', $idempotency_filter );
		try {
			$intent = $request->send();
		} catch ( Throwable $e ) {
			remove_filter( 'wcpay_api_request_headers', $idempotency_filter );
			return self::handle_charge_failure( $order, 'woopayments_api_error', $e->getMessage(), true );
		}
		remove_filter( 'wcpay_api_request_headers', $idempotency_filter );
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
		$order->update_meta_data( '_wcpr_last_charge_attempt_at', time() );
		self::clear_charge_attempt_meta( $order );
		if ( $intent_id ) {
			$order->update_meta_data( '_wcpr_charge_stripe_intent_id', $intent_id );
			$order->set_transaction_id( $intent_id );
		}
		$product_id = (int) $order->get_meta( '_wcpr_campaign_product_id' );
		self::mark_order_charge_succeeded( $order, $product_id );
		self::restore_order_totals_for_final_charge( $order );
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
		if ( '' !== ( $save_error = self::last_save_error_message( $order ) ) ) {
			// WooCommerce records a failed write instead of throwing; the charge
			// went through, so let the already-charged guard persist it.
			return self::handle_charge_failure( $order, 'save_failed', $save_error );
		}
		self::attach_woopayments_intent_to_order( $order, $intent );
		self::do_order_charge_succeeded_action( $order, $product_id );

		WCPR_Logger::info( sprintf( 'Order #%d charged successfully via WooPayments. PI: %s', $order->get_id(), $intent_id ) );
		return true;
	}

	private static function mark_order_charge_succeeded( WC_Order $order, int $product_id ): void {
		$order->update_meta_data( '_wcpr_charge_succeeded', 'yes' );
		$order->update_meta_data( '_wcpr_charge_succeeded_at', time() );
		if ( $product_id ) {
			$order->update_meta_data( '_wcpr_charge_succeeded_product_id', $product_id );
		}
	}

	/**
	 * Message of the last failed save() of this order, or ''. WooCommerce records
	 * a failed database write on the order instead of throwing.
	 */
	private static function last_save_error_message( WC_Order $order ): string {
		if ( ! method_exists( $order, 'get_last_save_error' ) ) {
			return '';
		}
		$error = $order->get_last_save_error();
		return $error ? (string) $error->getMessage() : '';
	}

	/**
	 * Move a charged order that is sitting in a pre-charge status back to
	 * processing (e.g. its status was reverted by a stale order edit screen, or
	 * the success save never landed), and make sure the success hook has fired.
	 */
	private static function repair_charged_order_status( int $order_id ): void {
		if ( ! self::acquire_order_charge_lock( $order_id ) ) {
			return;
		}
		try {
			$order = wc_get_order( $order_id );
			if ( $order ) {
				self::repair_charged_order_status_unlocked( $order );
			}
		} finally {
			self::release_order_charge_lock( $order_id );
		}
	}

	/** Caller must hold the order charge lock and pass a fresh order. */
	public static function repair_charged_order_status_unlocked( WC_Order $order ): void {
		if ( 'yes' !== $order->get_meta( '_wcpr_charge_succeeded' ) ) {
			return;
		}
		if ( ! in_array( $order->get_status(), [ 'wcpr-reserved', 'wcpr-goal-met', 'wcpr-charging', 'wcpr-charge-fail' ], true ) ) {
			// Already processing/completed/etc. Never re-fire the success hook from
			// here: orders charged before the dispatch marker existed would get it twice.
			return;
		}
		// If the original success save never landed, the order still carries the
		// reservation ($0 / deposit) totals. Only then: never overwrite totals an
		// admin may have adjusted after the charge.
		try {
			$reserved_total = (float) $order->get_meta( '_wcpr_reserved_total' );
			if ( $reserved_total > 0 && (float) $order->get_total() + 0.01 < $reserved_total ) {
				self::restore_order_totals_for_final_charge( $order );
			}
		} catch ( \Throwable $e ) {
			WCPR_Logger::warning( sprintf( 'Order #%d: could not restore final totals during repair: %s', $order->get_id(), $e->getMessage() ) );
		}
		$order->set_status( 'processing' );
		$order->add_order_note( __( 'This conditional preorder had already been charged but was in a pre-charge status. Restored to Processing so it is not charged again.', 'woo-conditional-preorders' ) );
		$order->save();
		if ( '' !== self::last_save_error_message( $order ) ) {
			return;
		}
		$product_id = (int) $order->get_meta( '_wcpr_campaign_product_id' );

		// A success path interrupted before the WooPayments attach left refunds
		// pointing at the checkout payment.
		self::attach_woopayments_intent_by_id( $order );

		// Covers a success path that never dispatched (e.g. its save failed).
		// No-op if it already fired (dispatch marker).
		self::do_order_charge_succeeded_action( $order, $product_id );

		/**
		 * Fires after a charged order stuck in a pre-charge status was restored to
		 * processing. Lets integrations redo post-charge status work (e.g. moving a
		 * digital-only order on to completed), since wcpr_order_charge_succeeded is
		 * dispatched only once per order.
		 *
		 * @param WC_Order $order
		 * @param int      $product_id
		 */
		try {
			do_action( 'wcpr_order_charge_status_repaired', $order, $product_id );
		} catch ( \Throwable $e ) {
			WCPR_Logger::error( sprintf( 'Order #%d: a wcpr_order_charge_status_repaired listener threw: %s', $order->get_id(), $e->getMessage() ) );
		}

		// This order may have been the last one keeping the campaign out of FUNDED.
		if ( $product_id ) {
			self::maybe_mark_campaign_funded_if_complete( $product_id );
		}
	}

	/**
	 * Attach the order's off-session WooPayments intent (fetched by ID) if the
	 * order's WooPayments meta doesn't already point at it.
	 */
	private static function attach_woopayments_intent_by_id( WC_Order $order ): void {
		$intent_id  = (string) $order->get_meta( '_wcpr_charge_stripe_intent_id' );
		$gateway_id = (string) ( $order->get_meta( '_wcpr_gateway_id' ) ?: $order->get_payment_method() );
		if ( '' === $intent_id || ! self::is_woopayments_gateway( $gateway_id ) ) {
			return;
		}
		if ( $intent_id === (string) $order->get_meta( '_intent_id' ) ) {
			return;
		}
		if ( ! class_exists( '\WCPay\Core\Server\Request\Get_Intention' ) ) {
			return;
		}
		try {
			$intent = \WCPay\Core\Server\Request\Get_Intention::create( $intent_id )->send();
		} catch ( \Throwable $e ) {
			WCPR_Logger::warning( sprintf( 'Order #%d: could not fetch WooPayments intent %s: %s', $order->get_id(), $intent_id, $e->getMessage() ) );
			$order->add_order_note( sprintf(
				/* translators: %s: PaymentIntent ID */
				__( 'Could not record the WooPayments charge details (intent %s) on this order. Refunds may need to be issued from the WooPayments/Stripe dashboard.', 'woo-conditional-preorders' ),
				esc_html( $intent_id )
			) );
			return;
		}
		self::attach_woopayments_intent_to_order( $order, $intent );
	}

	/**
	 * Record the off-session charge in WooPayments' own order meta (_charge_id,
	 * _intent_id, _intention_status, ...). WooPayments refunds the charge in
	 * _charge_id, which otherwise still points at the checkout payment: the
	 * SetupIntent of a $0 reservation (no charge, so refunds fail) or the deposit
	 * charge (so the balance can't be refunded from WooCommerce).
	 *
	 * @param WC_Order $order  Charged order (already saved as processing).
	 * @param mixed    $intent WC_Payments_API_Payment_Intention.
	 */
	private static function attach_woopayments_intent_to_order( WC_Order $order, $intent ): void {
		$order_service = self::get_woopayments_order_service();
		if ( ! $order_service || ! method_exists( $order_service, 'attach_intent_info_to_order' ) ) {
			return;
		}
		// No charge on the intent yet (e.g. status "processing"): attaching would blank
		// _charge_id. WooPayments' payment_intent.succeeded webhook records it later.
		if ( ! is_object( $intent ) || ! method_exists( $intent, 'get_charge' ) || ! $intent->get_charge() ) {
			return;
		}
		try {
			// Deposit orders: the deposit is a separate charge. Once _charge_id points at
			// the balance charge, WooCommerce can only refund up to the balance; keep the
			// deposit charge ID on record and tell the admin where to refund it.
			$deposit_paid      = (float) $order->get_meta( '_wcpr_deposit_paid' );
			$deposit_charge_id = (string) $order->get_meta( '_charge_id' );
			if ( $deposit_paid > 0 && '' !== $deposit_charge_id && ! $order->get_meta( '_wcpr_deposit_charge_id' ) ) {
				$order->update_meta_data( '_wcpr_deposit_charge_id', $deposit_charge_id );
				$order->add_order_note( sprintf(
					/* translators: 1: deposit amount, 2: Stripe charge ID */
					__( 'Refund note: the %1$s deposit was a separate payment (charge %2$s). Refunds from this order screen go against the balance charge only; refund the deposit from the WooPayments/Stripe dashboard.', 'woo-conditional-preorders' ),
					wp_strip_all_tags( wc_price( $deposit_paid ) ),
					esc_html( $deposit_charge_id )
				) );
			}

			// true: the checkout intent is already "succeeded"; allow overwriting it.
			$order_service->attach_intent_info_to_order( $order, $intent, true );
		} catch ( \Throwable $e ) {
			WCPR_Logger::warning( sprintf( 'Order #%d: could not attach WooPayments charge info: %s', $order->get_id(), $e->getMessage() ) );
			$order->add_order_note( sprintf(
				/* translators: %s: error message */
				__( 'Could not record the WooPayments charge details on this order (%s). Refunds may need to be issued from the WooPayments/Stripe dashboard.', 'woo-conditional-preorders' ),
				esc_html( $e->getMessage() )
			) );
		}
	}

	private static function do_order_charge_succeeded_action( WC_Order $order, int $product_id ): void {
		if ( ! $product_id ) {
			$product_id = (int) $order->get_meta( '_wcpr_campaign_product_id' );
		}

		// Dispatch at most once per order: handle_charge_failure()'s already-charged
		// guard may call this to finish an interrupted success path.
		if ( 'yes' === $order->get_meta( '_wcpr_charge_success_dispatched' ) ) {
			return;
		}
		$order->update_meta_data( '_wcpr_charge_success_dispatched', 'yes' );
		try {
			$order->save();
		} catch ( \Throwable $e ) {
			WCPR_Logger::error( sprintf( 'Order #%d: could not save charge-success dispatch marker: %s', $order->get_id(), $e->getMessage() ) );
		}

		/**
		 * Fires after a conditional preorder order has been successfully charged.
		 *
		 * This is intentionally separate from WooCommerce's processing/completed status
		 * transitions so integrations can distinguish a real campaign charge from the
		 * initial reservation/payment-method verification.
		 *
		 * @param WC_Order $order
		 * @param int      $product_id Campaign product ID.
		 */
		try {
			do_action( 'wcpr_order_charge_succeeded', $order, $product_id );
		} catch ( \Throwable $e ) {
			// The charge has already been captured; an integration failure must not
			// bubble into charge_order()'s failure handling.
			WCPR_Logger::error( sprintf(
				'Order #%d: a wcpr_order_charge_succeeded listener threw: %s',
				$order->get_id(),
				$e->getMessage()
			) );
			$order->add_order_note( sprintf(
				/* translators: %s: error message */
				__( 'Conditional preorder charged successfully, but an integration hook failed: %s', 'woo-conditional-preorders' ),
				esc_html( $e->getMessage() )
			) );
		}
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
		// orders left in wcpr-charging by a previously interrupted batch.
		$orders  = WCPR_Campaign_Manager::get_chargeable_orders( $product_id );
		$success = 0;
		$failed  = 0;

		try {
			$current_state = WCPR_Campaign_Manager::get_campaign_state( $product_id );
			if ( ! in_array( $current_state, [ WCPR_Campaign_Manager::STATE_GOAL_MET, WCPR_Campaign_Manager::STATE_CHARGING ], true ) ) {
				return compact( 'success', 'failed' );
			}

			// Move orders to wcpr-charging first so we know the batch has started.
			// Under each order's charge lock on a fresh copy: the list was loaded before
			// any lock, and a single-order charge may have completed one meanwhile.
			foreach ( $orders as $order ) {
				if ( ! self::acquire_order_charge_lock( $order->get_id() ) ) {
					continue;
				}
				try {
					$fresh = wc_get_order( $order->get_id() );
					if ( $fresh
						&& 'yes' !== $fresh->get_meta( '_wcpr_charge_succeeded' )
						&& in_array( $fresh->get_status(), [ 'wcpr-reserved', 'wcpr-goal-met' ], true )
					) {
						$fresh->set_status( 'wcpr-charging' );
						$fresh->update_meta_data( '_wcpr_charge_pending_started_at', time() );
						$fresh->add_order_note( __( 'Preorder charge batch started. Order queued for charging.', 'woo-conditional-preorders' ) );
						$fresh->save();
					}
				} finally {
					self::release_order_charge_lock( $order->get_id() );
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
			'status'     => [ 'wcpr-charging', 'wcpr-charge-fail' ],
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

	/**
	 * Marks a campaign funded after single-order retries/updates finish the last open charge.
	 */
	public static function maybe_mark_campaign_funded_if_complete( int $product_id ): void {
		$state = WCPR_Campaign_Manager::get_campaign_state( $product_id );
		if ( ! in_array( $state, [ WCPR_Campaign_Manager::STATE_GOAL_MET, WCPR_Campaign_Manager::STATE_CHARGING ], true ) ) {
			return;
		}

		if ( self::has_pending_or_failed_charge_orders( $product_id ) ) {
			return;
		}

		if ( ! empty( WCPR_Campaign_Manager::get_chargeable_orders( $product_id ) ) ) {
			return;
		}

		WCPR_Campaign_Manager::set_campaign_state( $product_id, WCPR_Campaign_Manager::STATE_FUNDED );
		WCPR_Logger::info( sprintf( 'Campaign marked funded after completing outstanding charges. Product #%d.', $product_id ) );
	}

	// -------------------------------------------------------------------------
	// Retry queue
	// -------------------------------------------------------------------------

	/**
	 * Scans all orders in wcpr-charge-fail status and retries those whose
	 * campaign has retry enabled and whose interval and attempt ceiling allow it.
	 * Called every 6 hours by Action Scheduler.
	 */
	public static function process_retry_queue(): void {
		self::repair_charged_orders_in_precharge_statuses();
		self::recover_stale_charge_pending_orders();

		// Snapshot IDs up front: successful retries leave this status, so paging the
		// live result set with an offset would skip orders.
		$failed_order_ids = wc_get_orders( [
			'status' => [ 'wcpr-charge-fail' ],
			'limit'  => -1,
			'return' => 'ids',
		] );

		foreach ( $failed_order_ids as $failed_order_id ) {
			$order = wc_get_order( $failed_order_id );
			if ( ! $order || 'wcpr-charge-fail' !== $order->get_status() ) {
				continue;
			}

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

			// Flip to charging under the order lock on a fresh copy, so a concurrent
			// admin cancel or payment update isn't overwritten by this stale object
			// (which would resurrect a cancelled reservation and charge it).
			if ( ! self::acquire_order_charge_lock( $order->get_id() ) ) {
				continue;
			}
			try {
				$order = wc_get_order( $order->get_id() );
				if ( ! $order || 'wcpr-charge-fail' !== $order->get_status() || 'yes' === $order->get_meta( '_wcpr_charge_succeeded' ) ) {
					continue;
				}
				$order->set_status( 'wcpr-charging' );
				$order->update_meta_data( '_wcpr_charge_pending_started_at', time() );
				$order->add_order_note( sprintf(
					/* translators: 1: attempt number, 2: max attempts */
					__( 'Retrying charge — attempt %1$d of %2$d.', 'woo-conditional-preorders' ),
					$attempts + 1,
					$max_attempts
				) );
				$order->save();
			} finally {
				self::release_order_charge_lock( $failed_order_id );
			}

			$success = self::charge_order( $order );

			// charge_order() reloads the order under its lock and records the failed
			// attempt on that copy; re-read so the exhaustion check sees the new count.
			$order = wc_get_order( $order->get_id() ) ?: $order;

			if ( $success ) {
				self::maybe_mark_campaign_funded_if_complete( $product_id );
			} else {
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
					do_action( 'wcpr_send_payment_failed_email', $order, true );
				} else {
					// Re-send payment failed email for each failed retry.
					do_action( 'wcpr_send_payment_failed_email', $order );
				}
			}
		}
	}

	/**
	 * Sweep for charged orders sitting in a pre-charge status, whatever got them
	 * there (a success save that failed after the charge flag was persisted via
	 * meta, a status reverted by a stale edit screen, a skipped admin cancel).
	 * Nothing else revisits them once a campaign is funded or retries are used up,
	 * and they keep the campaign out of FUNDED.
	 */
	private static function repair_charged_orders_in_precharge_statuses(): void {
		$ids = wc_get_orders( [
			'status'     => [ 'wcpr-reserved', 'wcpr-goal-met', 'wcpr-charging', 'wcpr-charge-fail' ],
			'limit'      => -1,
			'return'     => 'ids',
			'meta_query' => [
				[
					'key'   => '_wcpr_charge_succeeded',
					'value' => 'yes',
				],
			],
		] );
		foreach ( $ids as $id ) {
			self::repair_charged_order_status( (int) $id );
		}
	}

	/**
	 * Moves old wcpr-charging orders back into a retryable failed state.
	 */
	private static function recover_stale_charge_pending_orders(): void {
		$cutoff = time() - self::STALE_CHARGE_PENDING_TTL;

		// Snapshot IDs: re-querying the first page until it comes back short loops
		// forever once 100+ stale orders are skipped by the checks below.
		$pending_order_ids = wc_get_orders( [
			'status'     => [ 'wcpr-charging' ],
			'limit'      => -1,
			'return'     => 'ids',
			'meta_query' => [
				[
					'key'     => '_wcpr_charge_pending_started_at',
					'value'   => $cutoff,
					'compare' => '<',
					'type'    => 'NUMERIC',
				],
			],
		] );

		foreach ( $pending_order_ids as $pending_order_id ) {
			$order = wc_get_order( $pending_order_id );
			if ( ! $order || 'wcpr-charging' !== $order->get_status() ) {
				continue;
			}

			// A charge that went through but whose success save didn't land must be
			// restored, never moved to charge-fail (which would queue a second charge).
			if ( 'yes' === $order->get_meta( '_wcpr_charge_succeeded' ) ) {
				self::repair_charged_order_status( (int) $pending_order_id );
				continue;
			}

			$product_id = (int) $order->get_meta( '_wcpr_campaign_product_id' );
			if ( ! $product_id ) {
				continue;
			}

			$state = WCPR_Campaign_Manager::get_campaign_state( $product_id );
			if ( ! in_array( $state, [ WCPR_Campaign_Manager::STATE_GOAL_MET, WCPR_Campaign_Manager::STATE_CHARGING, WCPR_Campaign_Manager::STATE_FUNDED ], true ) ) {
				continue;
			}

			// Serialize with any running charge for this order and re-check on a fresh
			// copy, so a charge that completes meanwhile isn't overwritten as failed.
			if ( ! self::acquire_order_charge_lock( (int) $pending_order_id ) ) {
				continue;
			}
			try {
				$order = wc_get_order( $pending_order_id );
				if ( ! $order || 'wcpr-charging' !== $order->get_status() || 'yes' === $order->get_meta( '_wcpr_charge_succeeded' ) ) {
					continue;
				}

				$order->update_meta_data( '_wcpr_last_charge_error', 'stale_charge_pending' );
				$order->update_meta_data( '_wcpr_last_charge_attempt_at', time() );
				$order->delete_meta_data( '_wcpr_charge_pending_started_at' );
				if ( $order->get_meta( '_wcpr_charge_idempotency_key' ) ) {
					$order->update_meta_data( '_wcpr_retry_same_charge_attempt', 'yes' );
				}
				$order->set_status( 'wcpr-charge-fail' );
				$order->add_order_note( __( 'Preorder charge was marked pending for too long and has been moved back to failed so it can be retried.', 'woo-conditional-preorders' ) );
				$order->save();
			} finally {
				self::release_order_charge_lock( (int) $pending_order_id );
			}

			do_action( 'wcpr_order_charge_failed', $order, $product_id, 'stale_charge_pending', 'Charge pending timeout.' );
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
	 * Refunds the deposit on a reservation order via the original payment gateway.
	 */
	public static function refund_deposit( WC_Order $order ): bool {
		$deposit_paid = (float) $order->get_meta( '_wcpr_deposit_paid' );
		if ( $deposit_paid <= 0 ) {
			return true;
		}

		if ( 'yes' === $order->get_meta( '_wcpr_deposit_refunded' ) ) {
			return true; // Already refunded.
		}

		$gateway_id = (string) ( $order->get_meta( '_wcpr_gateway_id' ) ?: $order->get_payment_method() );
		$intent_id  = $order->get_meta( '_wcpr_deposit_stripe_intent_id' );
		if ( ! $intent_id && ! self::is_woopayments_gateway( $gateway_id ) ) {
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
			if ( self::is_woopayments_gateway( $gateway_id ) ) {
				if ( ! function_exists( 'wc_create_refund' ) ) {
					throw new Exception( 'WooCommerce refund API unavailable.' );
				}

				$refund = wc_create_refund( [
					'amount'         => $deposit_paid,
					'reason'         => __( 'Conditional preorder campaign cancelled or failed.', 'woo-conditional-preorders' ),
					'order_id'       => $order->get_id(),
					'refund_payment' => true,
					'restock_items'  => false,
				] );

				if ( is_wp_error( $refund ) ) {
					throw new Exception( $refund->get_error_message() );
				}

				$refund_id = $refund instanceof WC_Order_Refund ? $refund->get_id() : 0;
				$order->add_order_note( sprintf(
					/* translators: 1: formatted deposit amount, 2: WooCommerce refund ID */
					__( 'Conditional preorder deposit refunded. Amount: %1$s. Refund ID: %2$s', 'woo-conditional-preorders' ),
					wc_price( $deposit_paid ),
					$refund_id ? esc_html( (string) $refund_id ) : esc_html__( 'unknown', 'woo-conditional-preorders' )
				) );
				$order->update_meta_data( '_wcpr_deposit_refunded', 'yes' );
				if ( $refund_id ) {
					$order->update_meta_data( '_wcpr_deposit_refund_id', $refund_id );
				}
				$order->save();

				WCPR_Logger::info( sprintf(
					'Order #%d deposit refunded via WooCommerce refund API. Refund ID: %s',
					$order->get_id(),
					$refund_id ?: 'unknown'
				) );
				return true;
			}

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

	public static function acquire_order_charge_lock( int $order_id ): bool {
		if ( $order_id <= 0 ) {
			return false;
		}

		return self::acquire_timed_option_lock( '_wcpr_order_charge_lock_' . $order_id, self::ORDER_CHARGE_LOCK_TTL_SECONDS );
	}

	public static function release_order_charge_lock( int $order_id ): void {
		if ( $order_id <= 0 ) {
			return;
		}

		delete_option( '_wcpr_order_charge_lock_' . $order_id );
	}

	private static function acquire_timed_option_lock( string $lock_key, int $ttl_seconds ): bool {
		$now = time();
		if ( add_option( $lock_key, $now, '', 'no' ) ) {
			return true;
		}

		$lock_time = (int) get_option( $lock_key );
		if ( ! $lock_time ) {
			update_option( $lock_key, $now, 'no' );
			return true;
		}

		if ( $now - $lock_time <= $ttl_seconds ) {
			return false;
		}

		global $wpdb;
		$updated = $wpdb->update(
			$wpdb->options,
			[ 'option_value' => (string) $now ],
			[
				'option_name'  => $lock_key,
				'option_value' => (string) $lock_time,
			],
			[ '%s' ],
			[ '%s', '%s' ]
		);

		return (bool) $updated;
	}

	/**
	 * Starts or resumes a gateway charge attempt and returns its stable idempotency key.
	 *
	 * The attempt count is incremented before the remote request is sent so a process
	 * crash after a successful gateway call cannot make the next retry reuse a fresh
	 * key and accidentally create a second charge.
	 *
	 * @return array{number:int,key:string}
	 */
	private static function prepare_charge_attempt( WC_Order $order ): array {
		$existing_key    = (string) $order->get_meta( '_wcpr_charge_idempotency_key' );
		$attempt_number  = (int) $order->get_meta( '_wcpr_charge_attempt_number' );
		$retry_same_key  = 'yes' === $order->get_meta( '_wcpr_retry_same_charge_attempt' );

		if ( $retry_same_key && $existing_key && $attempt_number > 0 ) {
			$order->update_meta_data( '_wcpr_charge_pending_started_at', time() );
			$order->save();
			return [
				'number' => $attempt_number,
				'key'    => $existing_key,
			];
		}

		$attempt_number = (int) $order->get_meta( '_wcpr_charge_attempts' ) + 1;
		$key            = 'wcpr_charge_' . $order->get_id() . '_' . wp_generate_uuid4();

		$order->update_meta_data( '_wcpr_charge_attempts', $attempt_number );
		$order->update_meta_data( '_wcpr_charge_attempt_number', $attempt_number );
		$order->update_meta_data( '_wcpr_charge_idempotency_key', $key );
		$order->update_meta_data( '_wcpr_retry_same_charge_attempt', 'no' );
		$order->update_meta_data( '_wcpr_last_charge_attempt_at', time() );
		$order->update_meta_data( '_wcpr_charge_pending_started_at', time() );
		$order->save();

		return [
			'number' => $attempt_number,
			'key'    => $key,
		];
	}

	private static function clear_charge_attempt_meta( WC_Order $order ): void {
		$order->delete_meta_data( '_wcpr_charge_pending_started_at' );
		$order->delete_meta_data( '_wcpr_charge_attempt_number' );
		$order->delete_meta_data( '_wcpr_charge_idempotency_key' );
		$order->delete_meta_data( '_wcpr_retry_same_charge_attempt' );
	}

	/**
	 * Normalizes gateway/token metadata into WCPR's charge keys.
	 */
	public static function sync_order_payment_credentials( WC_Order $order ): WC_Order {
		$gateway_id = (string) ( $order->get_meta( '_wcpr_gateway_id' ) ?: $order->get_payment_method() );
		$token      = self::get_wc_payment_token_for_order( $order );

		if ( $token ) {
			$order->update_meta_data( '_wcpr_payment_token_id', $token->get_id() );
			$order->update_meta_data( '_wcpr_gateway_id', $token->get_gateway_id() );
			$gateway_id = $token->get_gateway_id();
		} elseif ( $gateway_id ) {
			$order->update_meta_data( '_wcpr_gateway_id', $gateway_id );
		}

		$stripe_customer_id = (string) ( $order->get_meta( '_wcpr_stripe_customer_id' ) ?: $order->get_meta( '_stripe_customer_id' ) );
		$payment_method_id  = (string) ( $order->get_meta( '_wcpr_stripe_payment_method_id' ) ?: self::get_stripe_pm_id_from_order( $order ) );

		if ( self::is_woopayments_gateway( $gateway_id ) ) {
			$wcpay_customer_id     = self::get_woopayments_customer_id_from_order( $order );
			$wcpay_payment_method = self::get_woopayments_payment_method_id_from_order( $order );

			if ( ! $stripe_customer_id && $wcpay_customer_id ) {
				$stripe_customer_id = $wcpay_customer_id;
			}
			if ( ! $payment_method_id && $wcpay_payment_method ) {
				$payment_method_id = $wcpay_payment_method;
			}
		}

		if ( ! $payment_method_id && $token && method_exists( $token, 'get_token' ) ) {
			$payment_method_id = (string) $token->get_token();
		}

		if ( $stripe_customer_id ) {
			$order->update_meta_data( '_wcpr_stripe_customer_id', $stripe_customer_id );
			if ( ! $order->get_meta( '_stripe_customer_id' ) ) {
				$order->update_meta_data( '_stripe_customer_id', $stripe_customer_id );
			}
		}

		if ( $payment_method_id ) {
			$order->update_meta_data( '_wcpr_stripe_payment_method_id', $payment_method_id );
			if ( ! $order->get_meta( '_payment_method_id' ) ) {
				$order->update_meta_data( '_payment_method_id', $payment_method_id );
			}
		}

		$order->save();
		$refetched = wc_get_order( $order->get_id() );
		return $refetched instanceof WC_Order ? $refetched : $order;
	}

	public static function order_has_charge_credentials( WC_Order $order ): bool {
		$order = self::sync_order_payment_credentials( $order );
		$payment_method_id = (string) $order->get_meta( '_wcpr_stripe_payment_method_id' );

		return (bool) $order->get_meta( '_wcpr_stripe_customer_id' )
			&& self::is_supported_saved_payment_method_id( $payment_method_id );
	}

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
	 * Retrieves a supported WC payment token explicitly attached to this order.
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

		return null;
	}

	private static function is_supported_saved_payment_gateway( string $gateway_id ): bool {
		return 'stripe' === $gateway_id
			|| 0 === strpos( $gateway_id, 'stripe_' )
			|| self::is_woopayments_gateway( $gateway_id );
	}

	private static function is_supported_saved_payment_method_id( string $payment_method_id ): bool {
		// Deferred campaign charges are created as card PaymentIntents/SetupIntents.
		return 0 === strpos( $payment_method_id, 'pm_' );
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

	private static function get_woopayments_order_service() {
		if ( ! class_exists( 'WC_Payments' ) || ! method_exists( 'WC_Payments', 'get_order_service' ) ) {
			return null;
		}

		try {
			return WC_Payments::get_order_service();
		} catch ( Throwable $e ) {
			WCPR_Logger::warning( sprintf( 'WooPayments order service unavailable: %s', $e->getMessage() ) );
			return null;
		}
	}

	private static function get_woopayments_customer_id_from_order( WC_Order $order ): string {
		$order_service = self::get_woopayments_order_service();
		if ( ! $order_service || ! method_exists( $order_service, 'get_customer_id_for_order' ) ) {
			return '';
		}

		return (string) $order_service->get_customer_id_for_order( $order );
	}

	private static function get_woopayments_payment_method_id_from_order( WC_Order $order ): string {
		$order_service = self::get_woopayments_order_service();
		if ( ! $order_service || ! method_exists( $order_service, 'get_payment_method_id_for_order' ) ) {
			return '';
		}

		return (string) $order_service->get_payment_method_id_for_order( $order );
	}

	private static function restore_order_totals_for_final_charge( WC_Order $order ): void {
		$reserved_total_raw = $order->get_meta( '_wcpr_reserved_total' );
		if ( '' === $reserved_total_raw || ! is_numeric( $reserved_total_raw ) ) {
			return;
		}

		$dp             = wc_get_price_decimals();
		$reserved_total = round( max( 0.0, (float) $reserved_total_raw ), $dp );
		if ( $reserved_total <= 0 ) {
			return;
		}

		$reserved_subtotal     = round( self::get_numeric_order_meta( $order, '_wcpr_reserved_subtotal', (float) $order->get_subtotal() ), $dp );
		$reserved_discount     = round( self::get_numeric_order_meta( $order, '_wcpr_reserved_discount', (float) $order->get_discount_total() ), $dp );
		$reserved_shipping     = round( self::get_numeric_order_meta( $order, '_wcpr_reserved_shipping', (float) $order->get_shipping_total() ), $dp );
		$reserved_tax          = round( self::get_numeric_order_meta( $order, '_wcpr_reserved_tax', (float) ( $order->get_cart_tax() + $order->get_shipping_tax() ) ), $dp );
		$reserved_cart_tax     = $order->get_meta( '_wcpr_reserved_cart_tax' );
		$reserved_shipping_tax = $order->get_meta( '_wcpr_reserved_shipping_tax' );

		if ( '' === $reserved_cart_tax && '' === $reserved_shipping_tax ) {
			$reserved_cart_tax     = $reserved_tax;
			$reserved_shipping_tax = 0.0;
		} else {
			$reserved_cart_tax     = is_numeric( $reserved_cart_tax ) ? (float) $reserved_cart_tax : 0.0;
			$reserved_shipping_tax = is_numeric( $reserved_shipping_tax ) ? (float) $reserved_shipping_tax : 0.0;
		}

		$reserved_cart_tax     = round( max( 0.0, (float) $reserved_cart_tax ), $dp );
		$reserved_shipping_tax = round( max( 0.0, (float) $reserved_shipping_tax ), $dp );
		$reserved_line_total   = round( max( 0.0, $reserved_subtotal - $reserved_discount ), $dp );

		$line_items = array_values( $order->get_items( 'line_item' ) );
		if ( $line_items ) {
			$weights = [];
			$basis   = 0.0;
			foreach ( $line_items as $item ) {
				$item_subtotal = max( 0.0, (float) $item->get_subtotal() );
				$basis        += $item_subtotal;
				$weights[]     = $item_subtotal;
			}

			if ( $basis <= 0 ) {
				$weights = [];
				foreach ( $line_items as $item ) {
					$weights[] = max( 1, (int) $item->get_quantity() );
				}
			}

			$subtotal_allocations = self::allocate_amount( $reserved_subtotal, $weights, $dp );
			$total_allocations    = self::allocate_amount( $reserved_line_total, $weights, $dp );
			$tax_allocations      = self::allocate_amount( $reserved_cart_tax, $weights, $dp );

			foreach ( $line_items as $index => $item ) {
				if ( method_exists( $item, 'set_subtotal' ) ) {
					$item->set_subtotal( $subtotal_allocations[ $index ] ?? 0.0 );
				}
				if ( method_exists( $item, 'set_total' ) ) {
					$item->set_total( $total_allocations[ $index ] ?? 0.0 );
				}
				if ( method_exists( $item, 'set_subtotal_tax' ) ) {
					$item->set_subtotal_tax( $tax_allocations[ $index ] ?? 0.0 );
				}
				if ( method_exists( $item, 'set_total_tax' ) ) {
					$item->set_total_tax( $tax_allocations[ $index ] ?? 0.0 );
				}
				$item->save();
			}
		}

		$shipping_items = array_values( $order->get_items( 'shipping' ) );
		if ( $shipping_items ) {
			$weights = array_fill( 0, count( $shipping_items ), 1 );
			$shipping_allocations     = self::allocate_amount( $reserved_shipping, $weights, $dp );
			$shipping_tax_allocations = self::allocate_amount( $reserved_shipping_tax, $weights, $dp );

			foreach ( $shipping_items as $index => $item ) {
				if ( method_exists( $item, 'set_total' ) ) {
					$item->set_total( $shipping_allocations[ $index ] ?? 0.0 );
				}
				if ( method_exists( $item, 'set_total_tax' ) ) {
					$item->set_total_tax( $shipping_tax_allocations[ $index ] ?? 0.0 );
				}
				$item->save();
			}
		}

		$order->set_discount_total( max( 0.0, $reserved_discount ) );
		$order->set_shipping_total( max( 0.0, $reserved_shipping ) );
		$order->set_cart_tax( max( 0.0, $reserved_cart_tax ) );
		$order->set_shipping_tax( max( 0.0, $reserved_shipping_tax ) );
		$order->set_total( $reserved_total );
		$order->update_meta_data( '_wcpr_order_total_restored_at', time() );
		$order->add_order_note( sprintf(
			/* translators: %s: formatted reserved total */
			__( 'Conditional preorder order total restored to reserved total: %s', 'woo-conditional-preorders' ),
			wc_price( $reserved_total, [ 'currency' => $order->get_currency() ] )
		) );
	}

	private static function get_numeric_order_meta( WC_Order $order, string $key, float $fallback = 0.0 ): float {
		$value = $order->get_meta( $key );
		if ( '' === $value || ! is_numeric( $value ) ) {
			return $fallback;
		}

		return (float) $value;
	}

	private static function allocate_amount( float $amount, array $weights, int $decimals ): array {
		$count = count( $weights );
		if ( ! $count ) {
			return [];
		}

		$amount = round( max( 0.0, $amount ), $decimals );
		if ( 1 === $count ) {
			return [ $amount ];
		}

		$weight_total = array_sum( array_map( 'floatval', $weights ) );
		if ( $weight_total <= 0 ) {
			$weights      = array_fill( 0, $count, 1 );
			$weight_total = (float) $count;
		}

		$allocated = [];
		$remaining = $amount;
		for ( $i = 0; $i < $count; $i++ ) {
			if ( $i === $count - 1 ) {
				$allocated[] = round( $remaining, $decimals );
				break;
			}

			$share       = round( $amount * ( (float) $weights[ $i ] / $weight_total ), $decimals );
			$allocated[] = $share;
			$remaining   = round( $remaining - $share, $decimals );
		}

		return $allocated;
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
