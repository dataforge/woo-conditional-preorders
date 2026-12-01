<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Customer-facing payment method update portal.
 *
 * Registers a WooCommerce My Account endpoint where a customer can update
 * the saved payment method on a failed preorder charge.
 *
 * URL: /my-account/wcpr-update-payment/?order_key=wc_order_xxx
 */
class WCPR_Payment_Update {

	const ENDPOINT = 'wcpr-update-payment';

	public static function init(): void {
		add_action( 'init', [ __CLASS__, 'register_endpoint' ] );
		add_filter( 'query_vars', [ __CLASS__, 'add_query_vars' ] );
		add_action( 'woocommerce_account_' . self::ENDPOINT . '_endpoint', [ __CLASS__, 'render_content' ] );

		// AJAX handlers — logged-in customers only.
		add_action( 'wp_ajax_wcpr_create_setup_intent', [ __CLASS__, 'ajax_create_setup_intent' ] );
		add_action( 'wp_ajax_wcpr_save_payment_method', [ __CLASS__, 'ajax_save_payment_method' ] );
	}

	// -------------------------------------------------------------------------
	// Endpoint registration
	// -------------------------------------------------------------------------

	public static function register_endpoint(): void {
		add_rewrite_endpoint( self::ENDPOINT, EP_ROOT | EP_PAGES );
	}

	public static function add_query_vars( array $vars ): array {
		$vars[] = self::ENDPOINT;
		return $vars;
	}

	// -------------------------------------------------------------------------
	// URL helpers
	// -------------------------------------------------------------------------

	/**
	 * Returns the payment update URL for a given order.
	 */
	public static function get_url( WC_Order $order ): string {
		return add_query_arg(
			'order_key',
			$order->get_order_key(),
			wc_get_account_endpoint_url( self::ENDPOINT )
		);
	}

	// -------------------------------------------------------------------------
	// Endpoint content
	// -------------------------------------------------------------------------

	public static function render_content(): void {
		$order = self::get_order_from_request();
		if ( ! $order ) {
			wc_add_notice( __( 'Invalid or expired payment update link. Please contact the store if you believe this is an error.', 'woo-conditional-preorders' ), 'error' );
			return;
		}

		$gateway_config = self::get_gateway_frontend_config( $order );
		if ( empty( $gateway_config['publishable_key'] ) ) {
			wc_add_notice( __( 'Payment gateway unavailable. Please contact the store.', 'woo-conditional-preorders' ), 'error' );
			return;
		}

		wp_enqueue_script( 'stripe-js', 'https://js.stripe.com/v3/', [], null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
		wp_enqueue_script(
			'wcpr-payment-update',
			WCPR_PLUGIN_URL . 'assets/js/payment-update.js',
			[ 'stripe-js', 'jquery' ],
			WCPR_VERSION,
			true
		);
		wp_localize_script( 'wcpr-payment-update', 'wcprPaymentUpdate', [
			'ajaxUrl'             => admin_url( 'admin-ajax.php' ),
			'stripePublishableKey' => $gateway_config['publishable_key'],
			'stripeAccountId'     => $gateway_config['account_id'],
			'orderId'             => $order->get_id(),
			'orderKey'            => $order->get_order_key(),
			'nonce'               => wp_create_nonce( 'wcpr_payment_update_' . $order->get_id() ),
			'i18n'                => [
				'updating'  => __( 'Updating payment method…', 'woo-conditional-preorders' ),
				'success'   => __( 'Payment method updated successfully.', 'woo-conditional-preorders' ),
				'error'     => __( 'Could not update payment method. Please try again.', 'woo-conditional-preorders' ),
			],
		] );

		wc_get_template(
			'myaccount/update-payment.php',
			[ 'order' => $order ],
			'woo-conditional-preorders/',
			WCPR_PLUGIN_DIR . 'templates/'
		);
	}

	// -------------------------------------------------------------------------
	// AJAX: create SetupIntent
	// -------------------------------------------------------------------------

	public static function ajax_create_setup_intent(): void {
		$order_id  = absint( wp_unslash( $_POST['order_id'] ?? 0 ) );
		$order_key = sanitize_text_field( wp_unslash( $_POST['order_key'] ?? '' ) );

		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) ), 'wcpr_payment_update_' . $order_id ) ) {
			wp_send_json_error( [ 'message' => __( 'Security check failed.', 'woo-conditional-preorders' ) ] );
			exit;
		}

		$order = self::get_order_by_id_and_key( $order_id, $order_key );
		if ( ! $order ) {
			wp_send_json_error( [ 'message' => __( 'Order not found.', 'woo-conditional-preorders' ) ] );
			exit;
		}

		$gateway_id         = self::get_order_gateway_id( $order );
		$stripe_customer_id = self::get_order_stripe_customer_id( $order );

		if ( ! $stripe_customer_id ) {
			WCPR_Logger::error( sprintf( 'SetupIntent creation failed for order #%d: missing Stripe customer ID.', $order_id ) );
			wp_send_json_error( [ 'message' => __( 'Payment gateway unavailable.', 'woo-conditional-preorders' ) ] );
			exit;
		}

		try {
			if ( self::is_woopayments_gateway( $gateway_id ) ) {
				$setup_intent = self::create_woopayments_setup_intent( $order, $stripe_customer_id );

				wp_send_json_success( [
					'client_secret' => $setup_intent->get_client_secret(),
				] );
				exit;
			}

			if ( ! self::is_stripe_gateway( $gateway_id ) ) {
				wp_send_json_error( [ 'message' => __( 'Payment gateway unavailable.', 'woo-conditional-preorders' ) ] );
				exit;
			}

			$stripe = self::get_stripe_client();
			if ( ! $stripe ) {
				wp_send_json_error( [ 'message' => __( 'Payment gateway unavailable.', 'woo-conditional-preorders' ) ] );
				exit;
			}

			$setup_intent = $stripe->setupIntents->create( [
				'customer'             => $stripe_customer_id,
				'usage'                => 'off_session',
				'payment_method_types' => [ 'card' ],
				'metadata'             => self::get_setup_intent_metadata( $order ),
			] );

			wp_send_json_success( [
				'client_secret' => $setup_intent->client_secret,
			] );

		} catch ( Throwable $e ) {
			WCPR_Logger::error( sprintf( 'SetupIntent creation failed for order #%d: %s', $order_id, $e->getMessage() ) );
			wp_send_json_error( [ 'message' => __( 'Could not initialize payment form. Please try again.', 'woo-conditional-preorders' ) ] );
			exit;
		}
	}

	// -------------------------------------------------------------------------
	// AJAX: save confirmed payment method
	// -------------------------------------------------------------------------

	public static function ajax_save_payment_method(): void {
		$order_id        = absint( wp_unslash( $_POST['order_id'] ?? 0 ) );
		$order_key       = sanitize_text_field( wp_unslash( $_POST['order_key'] ?? '' ) );
		$setup_intent_id = sanitize_text_field( wp_unslash( $_POST['setup_intent_id'] ?? '' ) );

		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) ), 'wcpr_payment_update_' . $order_id ) ) {
			wp_send_json_error( [ 'message' => __( 'Security check failed.', 'woo-conditional-preorders' ) ] );
			exit;
		}

		if ( ! $setup_intent_id || 0 !== strpos( $setup_intent_id, 'seti_' ) ) {
			wp_send_json_error( [ 'message' => __( 'Invalid setup intent.', 'woo-conditional-preorders' ) ] );
			exit;
		}

		$order = self::get_order_by_id_and_key( $order_id, $order_key );
		if ( ! $order ) {
			wp_send_json_error( [ 'message' => __( 'Order not found.', 'woo-conditional-preorders' ) ] );
			exit;
		}

		try {
			$gateway_id = self::get_order_gateway_id( $order );

			if ( self::is_woopayments_gateway( $gateway_id ) ) {
				$setup_intent = self::get_woopayments_setup_intent( $setup_intent_id );
				$status       = (string) $setup_intent->get_status();
				$pm_id        = (string) $setup_intent->get_payment_method_id();
				$customer     = (string) $setup_intent->get_customer_id();
				$metadata     = (array) $setup_intent->get_metadata();
			} else {
				if ( ! self::is_stripe_gateway( $gateway_id ) ) {
					wp_send_json_error( [ 'message' => __( 'Payment gateway unavailable.', 'woo-conditional-preorders' ) ] );
					exit;
				}

				$stripe = self::get_stripe_client();
				if ( ! $stripe ) {
					wp_send_json_error( [ 'message' => __( 'Payment gateway unavailable.', 'woo-conditional-preorders' ) ] );
					exit;
				}

				$setup_intent = $stripe->setupIntents->retrieve( $setup_intent_id );
				$status       = (string) $setup_intent->status;
				$pm_id        = (string) $setup_intent->payment_method;
				$customer     = (string) $setup_intent->customer;
				$metadata     = self::normalize_stripe_metadata( $setup_intent->metadata ?? [] );
			}

			if ( 'succeeded' !== $status ) {
				wp_send_json_error( [ 'message' => __( 'Payment method was not confirmed. Please try again.', 'woo-conditional-preorders' ) ] );
				exit;
			}

			$order_cust = self::get_order_stripe_customer_id( $order );

			if ( ! $pm_id || 0 !== strpos( $pm_id, 'pm_' ) ) {
				wp_send_json_error( [ 'message' => __( 'Invalid payment method returned by Stripe.', 'woo-conditional-preorders' ) ] );
				exit;
			}

			if ( ! $order_cust || ! $customer || ! hash_equals( $order_cust, $customer ) ) {
				wp_send_json_error( [ 'message' => __( 'Payment method customer mismatch. Please try again.', 'woo-conditional-preorders' ) ] );
				exit;
			}

			if ( ! self::setup_intent_matches_order( $metadata, $order ) ) {
				WCPR_Logger::error( sprintf( 'Payment method save failed for order #%d: setup intent metadata mismatch.', $order_id ) );
				wp_send_json_error( [ 'message' => __( 'Payment method verification failed. Please try again.', 'woo-conditional-preorders' ) ] );
				exit;
			}

			// The order was loaded before the (slow) gateway round-trip above. Serialize
			// with charge attempts (retry cron, admin retry, campaign batch) and re-check
			// on a fresh copy: otherwise a charge that succeeded meanwhile would be
			// overwritten back to goal-met with its idempotency key cleared, and the
			// charge queued below would bill the customer a second time.
			// Note: wp_send_json_* exits, which skips finally blocks, so the lock is
			// released explicitly before every early response.
			if ( ! WCPR_Payment_Manager::acquire_order_charge_lock( $order_id ) ) {
				wp_send_json_error( [ 'message' => __( 'A payment attempt is in progress for this order. Please try again in a few minutes.', 'woo-conditional-preorders' ) ] );
				exit;
			}
			$order = wc_get_order( $order_id );
			if ( ! $order || 'wcpr-charge-fail' !== $order->get_status() || 'yes' === $order->get_meta( '_wcpr_charge_succeeded' ) ) {
				WCPR_Payment_Manager::release_order_charge_lock( $order_id );
				wp_send_json_error( [ 'message' => __( 'This order no longer needs a payment update.', 'woo-conditional-preorders' ) ] );
				exit;
			}

			try {
				$token = self::maybe_save_payment_token( $order, $pm_id, $gateway_id );

				$order->update_meta_data( '_wcpr_stripe_payment_method_id', $pm_id );
				if ( $customer ) {
					$order->update_meta_data( '_wcpr_stripe_customer_id', $customer );
					$order->update_meta_data( '_stripe_customer_id', $customer );
				}
				$order->update_meta_data( '_wcpr_gateway_id', $gateway_id );
				$order->update_meta_data( '_payment_method_id', $pm_id );
				$order->update_meta_data( '_wcpr_verification_status', 'verified' );
				$order->update_meta_data( '_wcpr_charge_attempts', 0 );
				$order->update_meta_data( '_wcpr_last_charge_error', '' );
				$order->delete_meta_data( '_wcpr_charge_attempt_number' );
				$order->delete_meta_data( '_wcpr_charge_idempotency_key' );
				$order->delete_meta_data( '_wcpr_retry_same_charge_attempt' );
				$order->delete_meta_data( '_wcpr_charge_pending_started_at' );
				if ( $token ) {
					$order->update_meta_data( '_wcpr_payment_token_id', $token->get_id() );
					$order->add_payment_token( $token );
				}
				$product_id     = (int) $order->get_meta( '_wcpr_campaign_product_id' );
				$campaign_state = $product_id ? WCPR_Campaign_Manager::get_campaign_state( $product_id ) : '';
				$order->set_status(
					WCPR_Campaign_Manager::STATE_ACTIVE === $campaign_state
						? 'wcpr-reserved'
						: 'wcpr-goal-met'
				);
				$order->add_order_note( __( 'Customer updated payment method via payment update portal. Reservation reactivated.', 'woo-conditional-preorders' ) );
				$order->save();
			} finally {
				// Released before the inline charge_order() fallback below, which takes this lock itself.
				WCPR_Payment_Manager::release_order_charge_lock( $order_id );
			}

			WCPR_Logger::info( sprintf( 'Order #%d payment method updated by customer. New PM: %s', $order_id, $pm_id ) );

			// If the campaign is already funded/charging, schedule a charge via Action Scheduler
			// so the order isn't stranded — the retry queue only processes wcpr-charge-fail,
			// and doing it inline risks an AJAX timeout on a slow Stripe call.
			if ( in_array( $campaign_state, [ WCPR_Campaign_Manager::STATE_FUNDED, WCPR_Campaign_Manager::STATE_CHARGING ], true ) ) {
				if ( WCPR_Cron::schedule_single_action_if_missing( 'wcpr_charge_single_order', [ 'order_id' => $order_id ] ) ) {
					$order->add_order_note( __( 'Payment method updated; charge queued via scheduler.', 'woo-conditional-preorders' ) );
				} else {
					// AS unavailable: attempt the charge inline to avoid leaving the order
					// in an unprocessable failed state.
					$charge_success = WCPR_Payment_Manager::charge_order( $order );
					if ( ! $charge_success ) {
						$order->add_order_note( __( 'Payment method updated, but inline charge retry failed.', 'woo-conditional-preorders' ) );
					} elseif ( $product_id ) {
						WCPR_Payment_Manager::maybe_mark_campaign_funded_if_complete( $product_id );
					}
				}
			}

			wp_send_json_success( [
				'message'      => __( 'Payment method updated. Your reservation is active again.', 'woo-conditional-preorders' ),
				'redirect_url' => wc_get_account_endpoint_url( 'orders' ),
			] );

		} catch ( Throwable $e ) {
			WCPR_Logger::error( sprintf( 'Payment method save failed for order #%d: %s', $order_id, $e->getMessage() ) );
			wp_send_json_error( [ 'message' => __( 'Could not save payment method. Please try again.', 'woo-conditional-preorders' ) ] );
			exit;
		}
	}

	// -------------------------------------------------------------------------
	// Private helpers
	// -------------------------------------------------------------------------

	private static function get_order_from_request(): ?WC_Order {
		$order_key = sanitize_text_field( wp_unslash( $_GET['order_key'] ?? '' ) );
		if ( ! $order_key ) {
			return null;
		}

		$order_id = wc_get_order_id_by_order_key( $order_key );
		if ( ! $order_id ) {
			return null;
		}

		return self::get_order_by_id_and_key( $order_id, $order_key );
	}

	private static function get_order_by_id_and_key( int $order_id, string $order_key ): ?WC_Order {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return null;
		}

		if ( ! hash_equals( $order->get_order_key(), $order_key ) ) {
			return null;
		}

		// Must be a preorder order attached to a campaign that can still use updates.
		$product_id = (int) $order->get_meta( '_wcpr_campaign_product_id' );
		if ( ! $product_id || ! self::campaign_allows_payment_update( $product_id ) ) {
			return null;
		}

		// Customer must be the order owner.
		$customer_id = get_current_user_id();
		if ( ! $customer_id || $customer_id !== $order->get_customer_id() ) {
			return null;
		}

		// Only allow payment updates on orders that actually need a new payment method.
		if ( 'wcpr-charge-fail' !== $order->get_status() ) {
			return null;
		}

		return $order;
	}

	private static function campaign_allows_payment_update( int $product_id ): bool {
		return in_array(
			WCPR_Campaign_Manager::get_campaign_state( $product_id ),
			[
				WCPR_Campaign_Manager::STATE_ACTIVE,
				WCPR_Campaign_Manager::STATE_GOAL_MET,
				WCPR_Campaign_Manager::STATE_CHARGING,
				WCPR_Campaign_Manager::STATE_FUNDED,
			],
			true
		);
	}

	private static function get_order_gateway_id( WC_Order $order ): string {
		$gateway_id = (string) $order->get_meta( '_wcpr_gateway_id' );
		if ( $gateway_id ) {
			return $gateway_id;
		}

		return (string) $order->get_payment_method();
	}

	private static function is_woopayments_gateway( string $gateway_id ): bool {
		return 0 === strpos( $gateway_id, 'woocommerce_payments' );
	}

	private static function is_stripe_gateway( string $gateway_id ): bool {
		return 'stripe' === $gateway_id || 0 === strpos( $gateway_id, 'stripe_' );
	}

	private static function get_gateway_frontend_config( WC_Order $order ): array {
		$gateway_id = self::get_order_gateway_id( $order );

		if ( self::is_woopayments_gateway( $gateway_id ) ) {
			if ( ! class_exists( 'WC_Payments' ) || ! method_exists( 'WC_Payments', 'get_account_service' ) ) {
				return [
					'publishable_key' => '',
					'account_id'      => '',
				];
			}

			try {
				$account = WC_Payments::get_account_service();
			} catch ( Throwable $e ) {
				return [
					'publishable_key' => '',
					'account_id'      => '',
				];
			}

			if ( ! $account ) {
				return [
					'publishable_key' => '',
					'account_id'      => '',
				];
			}

			$test_mode = false;
			if ( method_exists( 'WC_Payments', 'mode' ) ) {
				try {
					$mode = WC_Payments::mode();
					if ( $mode && method_exists( $mode, 'is_test' ) ) {
						$test_mode = (bool) $mode->is_test();
					}
				} catch ( Throwable $e ) {
					$test_mode = false;
				}
			}

			try {
				if ( method_exists( $account, 'get_publishable_key' ) ) {
					$publishable_key = $account->get_publishable_key( $test_mode );
				} else {
					$publishable_key = '';
				}
			} catch ( Throwable $e ) {
				// Older WooPayments method signatures may not accept $test_mode.
				$publishable_key = method_exists( $account, 'get_publishable_key' )
					? (string) $account->get_publishable_key()
					: '';
			}

			$account_id = method_exists( $account, 'get_stripe_account_id' )
				? (string) $account->get_stripe_account_id()
				: '';

			return [
				'publishable_key' => (string) $publishable_key,
				'account_id'      => (string) $account_id,
			];
		}

		if ( ! self::is_stripe_gateway( $gateway_id ) ) {
			return [
				'publishable_key' => '',
				'account_id'      => '',
			];
		}

		return [
			'publishable_key' => self::get_stripe_publishable_key(),
			'account_id'      => '',
		];
	}

	private static function get_order_stripe_customer_id( WC_Order $order ): string {
		return (string) ( $order->get_meta( '_wcpr_stripe_customer_id' ) ?: $order->get_meta( '_stripe_customer_id' ) );
	}

	private static function create_woopayments_setup_intent( WC_Order $order, string $customer_id ) {
		if ( ! class_exists( '\WCPay\Core\Server\Request\Create_Setup_Intention' ) ) {
			throw new Exception( 'WooPayments setup intent request class unavailable.' );
		}

		$request = \WCPay\Core\Server\Request\Create_Setup_Intention::create();
		foreach ( [ 'set_customer', 'set_payment_method_types', 'set_metadata', 'send' ] as $method ) {
			if ( ! method_exists( $request, $method ) ) {
				throw new Exception( sprintf( 'WooPayments setup intent request method unavailable: %s.', $method ) );
			}
		}
		$request->set_customer( $customer_id );
		$request->set_payment_method_types( [ 'card' ] );
		$request->set_metadata( self::get_setup_intent_metadata( $order ) );

		return $request->send();
	}

	private static function get_woopayments_setup_intent( string $setup_intent_id ) {
		if ( ! class_exists( '\WCPay\Core\Server\Request\Get_Setup_Intention' ) ) {
			throw new Exception( 'WooPayments get setup intent request class unavailable.' );
		}

		$request = \WCPay\Core\Server\Request\Get_Setup_Intention::create( $setup_intent_id );
		if ( ! method_exists( $request, 'send' ) ) {
			throw new Exception( 'WooPayments get setup intent request send method unavailable.' );
		}

		return $request->send();
	}

	private static function get_setup_intent_metadata( WC_Order $order ): array {
		return [
			'order_id'     => (string) $order->get_id(),
			'order_number' => (string) $order->get_order_number(),
			'product_id'   => (string) $order->get_meta( '_wcpr_campaign_product_id' ),
			'site_url'     => home_url(),
			'wcpr_update'  => 'yes',
		];
	}

	private static function setup_intent_matches_order( array $metadata, WC_Order $order ): bool {
		return isset( $metadata['wcpr_update'], $metadata['order_id'] )
			&& 'yes' === (string) $metadata['wcpr_update']
			&& hash_equals( (string) $order->get_id(), (string) $metadata['order_id'] );
	}

	private static function normalize_stripe_metadata( $metadata ): array {
		if ( is_array( $metadata ) ) {
			return $metadata;
		}

		if ( is_object( $metadata ) && method_exists( $metadata, 'toArray' ) ) {
			return (array) $metadata->toArray();
		}

		return [];
	}

	private static function maybe_save_payment_token( WC_Order $order, string $pm_id, string $gateway_id ): ?WC_Payment_Token {
		if ( ! self::is_woopayments_gateway( $gateway_id ) ) {
			return null;
		}

		if ( ! class_exists( 'WC_Payments' ) || ! method_exists( 'WC_Payments', 'get_token_service' ) ) {
			WCPR_Logger::warning( sprintf( 'Order #%d payment method updated, but WooPayments token service is unavailable.', $order->get_id() ) );
			return null;
		}

		$user = get_user_by( 'id', $order->get_customer_id() );
		if ( ! $user ) {
			return null;
		}

		try {
			$token = WC_Payments::get_token_service()->add_payment_method_to_user( $pm_id, $user );
			return $token instanceof WC_Payment_Token ? $token : null;
		} catch ( Throwable $e ) {
			WCPR_Logger::warning( sprintf( 'Order #%d payment method updated, but WooPayments token creation failed: %s', $order->get_id(), $e->getMessage() ) );
			return null;
		}
	}

	private static function get_stripe_publishable_key(): string {
		return WCPR_Payment_Manager::get_stripe_publishable_key();
	}

	private static function get_stripe_client(): ?\Stripe\StripeClient {
		return WCPR_Payment_Manager::get_stripe_client();
	}
}
