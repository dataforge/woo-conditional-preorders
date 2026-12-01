<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles cart validation, checkout field injection, terms acceptance,
 * and reservation order creation.
 */
class WCPR_Cart_Checkout {

	/** Real cart total captured before we zero it for preorder carts. */
	private static float $snapshot_total = 0.0;

	/** Breakdown components captured at the same moment as $snapshot_total. */
	private static array $snapshot_components = [];

	/** Deposit amount to charge at checkout (0 when in save_charge_later mode). */
	private static float $snapshot_deposit = 0.0;

	/** Prevents duplicate authorization markup when checkout hooks are rendered more than once. */
	private static bool $checkout_terms_rendered = false;

	/** Maximum age (seconds) for the reservation processing lock to avoid stale locks. */
	private const RESERVATION_PROCESSING_TTL = 120;

	public static function init(): void {
		// Cart validation.
		add_filter( 'woocommerce_add_to_cart_validation', [ __CLASS__, 'validate_add_to_cart' ], 10, 4 );
		add_action( 'woocommerce_check_cart_items', [ __CLASS__, 'validate_cart_contents' ] );

		// Product page button text.
		add_filter( 'woocommerce_product_single_add_to_cart_text', [ __CLASS__, 'filter_button_text' ], 10, 2 );

		// Checkout fields.
		add_action( 'woocommerce_checkout_after_customer_details', [ __CLASS__, 'render_checkout_terms' ] );
		add_action( 'woocommerce_checkout_process', [ __CLASS__, 'validate_cart_contents' ] );
		add_action( 'woocommerce_checkout_process', [ __CLASS__, 'validate_checkout_terms' ] );
		add_action( 'woocommerce_checkout_process', [ __CLASS__, 'validate_checkout_payment_method' ] );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ __CLASS__, 'save_blocks_checkout_to_order' ], 10, 2 );

		// Save acceptance proof and snapshot amounts to the order at creation time.
		add_action( 'woocommerce_checkout_create_order', [ __CLASS__, 'save_terms_to_order' ], 10, 2 );
		// Priority 30: runs after WCPR_Payment_Manager::capture_stripe_token (priority 20) on
		// woocommerce_payment_complete, so Stripe token meta is already written before we verify it.
		add_action( 'woocommerce_payment_complete', [ __CLASS__, 'handle_order_processed' ], 30, 1 );
		add_action( 'woocommerce_order_status_changed', [ __CLASS__, 'maybe_finalize_processed_preorder_order' ], 20, 4 );

		// Require checkout account creation for preorder carts.
		add_filter( 'woocommerce_checkout_registration_required', [ __CLASS__, 'require_registration' ] );
		add_filter( 'woocommerce_checkout_registration_enabled', [ __CLASS__, 'enable_checkout_registration' ] );

		// Frontend campaign box.
		add_action( 'woocommerce_before_add_to_cart_button', [ __CLASS__, 'render_campaign_box' ] );

		// An enabled campaign that hasn't opened yet (not started, or a future start
		// date) must not sell the product at full price in the meantime.
		add_filter( 'woocommerce_is_purchasable', [ __CLASS__, 'block_until_campaign_opens' ], 10, 2 );
		add_filter( 'woocommerce_variation_is_purchasable', [ __CLASS__, 'block_until_campaign_opens' ], 10, 2 );
		add_action( 'woocommerce_single_product_summary', [ __CLASS__, 'render_not_open_notice' ], 25 );

			// Force $0 checkout total so Stripe uses SetupIntent; snapshot real amounts for later charging.
			add_filter( 'woocommerce_calculated_total', [ __CLASS__, 'zero_preorder_cart_total' ], 10, 2 );
			add_filter( 'woocommerce_cart_needs_payment', [ __CLASS__, 'force_cart_payment_for_preorder' ], 10, 2 );

			// Stripe skips process_payment() for $0 orders unless we override this.
			add_filter( 'woocommerce_order_needs_payment', [ __CLASS__, 'force_payment_for_preorder' ], 10, 2 );
	}

	// -------------------------------------------------------------------------
	// Cart helpers
	// -------------------------------------------------------------------------

	/**
	 * Returns the preorder parent product ID in the cart, or 0 if none.
	 * Always uses the parent product ID (for variable products).
	 */
	public static function get_preorder_product_in_cart(): int {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return 0;
		}

		foreach ( WC()->cart->get_cart() as $item ) {
			$parent_id = (int) $item['product_id'];
			if ( self::product_is_active_preorder( $parent_id ) ) {
				return $parent_id;
			}
		}
		return 0;
	}

	/**
	 * Returns [ product_id, variation_id ] for the preorder item in the cart,
	 * or [ 0, 0 ] if none.
	 *
	 * @return int[]
	 */
	public static function get_preorder_item_ids_in_cart(): array {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return [ 0, 0 ];
		}

		foreach ( WC()->cart->get_cart() as $item ) {
			$parent_id    = (int) $item['product_id'];
			$variation_id = (int) $item['variation_id'];
			if ( self::product_is_active_preorder( $parent_id ) ) {
				return [ $parent_id, $variation_id ];
			}
		}
		return [ 0, 0 ];
	}

	private static function product_is_active_preorder( int $product_id ): bool {
		return 'yes' === get_post_meta( $product_id, '_wcpr_enabled', true )
			&& WCPR_Campaign_Manager::is_active( $product_id );
	}

	// -------------------------------------------------------------------------
	// Cart validation
	// -------------------------------------------------------------------------

	/**
	 * Prevents adding a preorder product alongside other products, and prevents
	 * two different preorder campaigns in a single cart.
	 */
	public static function validate_add_to_cart( bool $valid, int $product_id, int $quantity = 0, int $variation_id = 0 ): bool {
		if ( ! $valid ) {
			return false;
		}

		$adding_preorder = self::product_is_active_preorder( $product_id );

		if ( $adding_preorder ) {
			// Deferred charging snapshots and later charges are campaign-level. Mixed carts
			// would defer or recharge regular items incorrectly, so keep preorder
			// reservations isolated until separate immediate/deferred order handling exists.
			if ( ! WC()->cart->is_empty() ) {
				$existing = self::get_preorder_product_in_cart();
				if ( $existing && $existing !== $product_id ) {
					wc_add_notice(
						__( 'You can only have one conditional preorder campaign per checkout. Please complete or remove your existing preorder first.', 'woo-conditional-preorders' ),
						'error'
					);
					return false;
				}

				foreach ( WC()->cart->get_cart() as $item ) {
					if ( (int) $item['product_id'] !== $product_id ) {
						wc_add_notice(
							__( 'Conditional preorder products must be checked out separately. Please remove other items from your cart before reserving this product.', 'woo-conditional-preorders' ),
							'error'
						);
						return false;
					}

					$existing_variation_id = (int) ( $item['variation_id'] ?? 0 );
					if ( $existing_variation_id !== (int) $variation_id ) {
						wc_add_notice(
							__( 'You can only reserve one variation of a conditional preorder product per checkout. Please complete or remove your existing preorder first.', 'woo-conditional-preorders' ),
							'error'
						);
						return false;
					}
				}
			}
		} else {
			// Adding a normal product: block if cart already has a preorder.
			$existing_preorder = self::get_preorder_product_in_cart();
			if ( $existing_preorder ) {
				wc_add_notice(
					__( 'Your cart contains a conditional preorder. Please complete or remove that reservation before adding regular products.', 'woo-conditional-preorders' ),
					'error'
				);
				return false;
			}
		}

		return $valid;
	}

	/**
	 * Re-validates mixed-cart rule when the cart is displayed (catches items
	 * added through other means).
	 */
	public static function validate_cart_contents(): void {
		$preorder_product = self::get_preorder_product_in_cart();
		if ( ! $preorder_product ) {
			return;
		}

		$variation_ids = [];
		foreach ( WC()->cart->get_cart() as $item ) {
			$parent_id = (int) $item['product_id'];
			if ( $parent_id !== $preorder_product ) {
				wc_add_notice(
					__( 'Your cart contains a conditional preorder and cannot include other products. Please remove other items to proceed.', 'woo-conditional-preorders' ),
					'error'
				);
				return;
			}

			$variation_ids[ (int) ( $item['variation_id'] ?? 0 ) ] = true;
		}

		if ( count( $variation_ids ) > 1 ) {
			wc_add_notice(
				__( 'Your cart contains more than one variation of the same conditional preorder product. Please reserve one variation per checkout.', 'woo-conditional-preorders' ),
				'error'
			);
		}
	}

	// -------------------------------------------------------------------------
	// Button text
	// -------------------------------------------------------------------------

	public static function filter_button_text( string $text, WC_Product $product ): string {
		$product_id = $product->get_id();
		if ( ! self::product_is_active_preorder( $product_id ) ) {
			return $text;
		}
		$custom = get_post_meta( $product_id, '_wcpr_button_text', true );
		return $custom ?: __( 'Reserve My Copy', 'woo-conditional-preorders' );
	}

	// -------------------------------------------------------------------------
	// Checkout: terms checkbox
	// -------------------------------------------------------------------------

	public static function render_checkout_terms(): void {
		if ( self::$checkout_terms_rendered ) {
			return;
		}

		$preorder_product = self::get_preorder_product_in_cart();
		if ( ! $preorder_product ) {
			return;
		}

		self::$checkout_terms_rendered = true;
		$terms = self::build_terms_text( $preorder_product );
		?>
		<div class="wcpr-checkout-terms">
			<h3><?php esc_html_e( 'Conditional Preorder Authorization', 'woo-conditional-preorders' ); ?></h3>
			<p class="form-row validate-required">
				<label class="woocommerce-form__label woocommerce-form__label-for-checkbox checkbox">
					<input
						type="checkbox"
						id="wcpr_terms_accepted"
						name="wcpr_terms_accepted"
						class="woocommerce-form__input woocommerce-form__input-checkbox input-checkbox"
						value="1"
					/>
					<span><?php echo wp_kses_post( $terms ); ?></span>
					&nbsp;<abbr class="required" title="<?php esc_attr_e( 'required', 'woo-conditional-preorders' ); ?>">*</abbr>
				</label>
			</p>
		</div>
		<?php
	}

	public static function validate_checkout_terms(): void {
		$preorder_product = self::get_preorder_product_in_cart();
		if ( ! $preorder_product ) {
			return;
		}

		if ( empty( $_POST['wcpr_terms_accepted'] ) ) {
			wc_add_notice(
				__( 'You must accept the conditional preorder authorization to complete your reservation.', 'woo-conditional-preorders' ),
				'error'
			);
		}
	}

	public static function validate_checkout_payment_method(): void {
		$preorder_product = self::get_preorder_product_in_cart();
		if ( ! $preorder_product ) {
			return;
		}

		$payment_method = isset( $_POST['payment_method'] )
			? sanitize_key( wp_unslash( $_POST['payment_method'] ) )
			: '';

		if ( ! self::is_supported_payment_method( $payment_method ) ) {
			wc_add_notice(
				__( 'Conditional preorders require a saved card-compatible payment method so you can be charged only if the campaign succeeds.', 'woo-conditional-preorders' ),
				'error'
			);
		}
	}

	/**
	 * Saves preorder authorization and amount snapshots from Checkout Blocks.
	 *
	 * @param WC_Order        $order
	 * @param WP_REST_Request $request
	 */
	public static function save_blocks_checkout_to_order( $order, $request ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

			$product_id   = 0;
			$variation_id = 0;
			foreach ( $order->get_items() as $item ) {
				$item_product_id = (int) $item->get_product_id();
				if ( self::product_is_active_preorder( $item_product_id ) ) {
					$product_id   = $item_product_id;
					$variation_id = (int) $item->get_variation_id();
					break;
				}
			}

			if ( ! $product_id ) {
				return;
			}

			$extensions = $request instanceof WP_REST_Request ? (array) $request->get_param( 'extensions' ) : [];
		$wcpr       = isset( $extensions['wcpr'] ) && is_array( $extensions['wcpr'] ) ? $extensions['wcpr'] : [];
		if ( empty( $wcpr['termsAccepted'] ) ) {
			self::throw_store_api_error(
				'wcpr_terms_required',
				__( 'You must accept the conditional preorder authorization to complete your reservation.', 'woo-conditional-preorders' )
			);
		}

		$payment_method = $order->get_payment_method();
		if ( ! self::is_supported_payment_method( $payment_method ) ) {
			self::throw_store_api_error(
				'wcpr_payment_method_required',
				__( 'Conditional preorders require a saved card-compatible payment method so you can be charged only if the campaign succeeds.', 'woo-conditional-preorders' )
			);
		}

			self::save_preorder_meta_to_order( $order, $product_id, $variation_id );
	}

	/**
	 * Data passed to the Checkout Block integration script.
	 *
	 * @return array<string,mixed>
	 */
	public static function get_blocks_checkout_data(): array {
		$product_id = self::get_preorder_product_in_cart();
		if ( ! $product_id ) {
			return [
				'hasPreorder' => false,
			];
		}

		return [
			'hasPreorder' => true,
			'productId'   => $product_id,
			// Plain text: the block renders it as a text node, so price HTML would show as tags.
			'termsText'   => html_entity_decode( wp_strip_all_tags( self::build_terms_text( $product_id ) ), ENT_QUOTES, 'UTF-8' ),
		];
	}

	/**
	 * Saves proof of terms acceptance and payment method fields to the order.
	 *
	 * @param WC_Order $order
	 * @param array    $data   Checkout posted data.
	 */
	public static function save_terms_to_order( WC_Order $order, array $data ): void {
		[ $preorder_product, $preorder_variation ] = self::get_preorder_item_ids_in_cart();
		if ( ! $preorder_product || empty( $_POST['wcpr_terms_accepted'] ) ) {
			return;
		}

		self::save_preorder_meta_to_order( $order, $preorder_product, $preorder_variation );
	}

		private static function save_preorder_meta_to_order( WC_Order $order, int $preorder_product, int $preorder_variation = 0 ): void {
		$order->update_meta_data( '_wcpr_terms_accepted', 'yes' );
		$order->update_meta_data( '_wcpr_terms_accepted_at', time() );
		$order->update_meta_data( '_wcpr_terms_text', self::build_terms_text( $preorder_product ) );
		$order->update_meta_data( '_wcpr_customer_ip', sanitize_text_field( wc_get_ip_address() ) );
		$order->update_meta_data( '_wcpr_user_agent', sanitize_text_field( isset( $_SERVER['HTTP_USER_AGENT'] ) ? wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) : '' ) );
		$order->update_meta_data( '_wcpr_campaign_product_id', $preorder_product );
		// _wcpr_campaign_id mirrors product_id in V1 (no separate campaigns table).
		$order->update_meta_data( '_wcpr_campaign_id', $preorder_product );

		// Store the variation ID (0 for simple products) for per-variation goal filtering.
		if ( $preorder_variation ) {
			$order->update_meta_data( '_wcpr_campaign_variation_id', $preorder_variation );
		}

		// Store reserved quantity for campaign counting.
		$qty = 0;
		foreach ( $order->get_items() as $item ) {
			if ( (int) $item->get_product_id() === $preorder_product ) {
				$qty += (int) $item->get_quantity();
			}
		}
		$order->update_meta_data( '_wcpr_reserved_quantity', $qty );

		// For WooCommerce Blocks checkout, the cart total filter and order creation fire in
		// separate REST API requests, so static properties are reset. Fall back to WC session.
		if ( 0.0 === self::$snapshot_total && WC()->session ) {
			self::$snapshot_total      = (float) WC()->session->get( 'wcpr_snapshot_total', 0.0 );
			self::$snapshot_components = (array) WC()->session->get( 'wcpr_snapshot_components', [] );
			self::$snapshot_deposit    = (float) WC()->session->get( 'wcpr_snapshot_deposit', 0.0 );
			// Clear session keys now that we've consumed them.
			WC()->session->set( 'wcpr_snapshot_total', null );
			WC()->session->set( 'wcpr_snapshot_components', null );
			WC()->session->set( 'wcpr_snapshot_deposit', null );
		}

		// Revenue amount: use snapshot subtotal (net of discounts) so this is non-zero even when
		// the cart was zeroed to trigger the Stripe SetupIntent flow. Item totals from the order
		// would be $0 in that case and would break revenue-goal progress tracking.
		$snap_sub = self::$snapshot_components['subtotal'] ?? 0.0;
		$snap_dis = self::$snapshot_components['discount'] ?? 0.0;
		if ( $snap_sub > 0 ) {
			$reserved_amount = round( max( 0.0, $snap_sub - $snap_dis ), wc_get_price_decimals() );
		} else {
			// Deposit mode or snapshot unavailable: cart was not zeroed, so item totals are accurate.
			$reserved_amount = 0.0;
			foreach ( $order->get_items() as $item ) {
				if ( (int) $item->get_product_id() === $preorder_product ) {
					$reserved_amount += (float) $item->get_total();
				}
			}
		}
		$order->update_meta_data( '_wcpr_reserved_amount', $reserved_amount );

		// Snapshot the real future charge totals.
		// $order->get_total() is $0 here because zero_preorder_cart_total() filtered it.
		// Primary: exact total from the woocommerce_calculated_total snapshot.
		// Fallback: recompute from order component properties (set from unfiltered cart values).
		$snap_total = self::$snapshot_total > 0
			? self::$snapshot_total
			: (
				(float) $order->get_subtotal()
				+ (float) $order->get_cart_tax()
				+ (float) $order->get_shipping_tax()
				+ (float) $order->get_shipping_total()
				- (float) $order->get_discount_total()
			);

		if ( $snap_total <= 0 ) {
			WCPR_Logger::warning( sprintf(
				'Order #%d: reserved total snapshot is zero — customer would be charged $0 if campaign succeeds.',
				$order->get_id()
			) );
		}

		$dp = wc_get_price_decimals();
		$order->update_meta_data( '_wcpr_reserved_subtotal', round( self::$snapshot_components['subtotal'] ?? (float) $order->get_subtotal(), $dp ) );
		$order->update_meta_data( '_wcpr_reserved_discount', round( self::$snapshot_components['discount'] ?? (float) $order->get_discount_total(), $dp ) );
		$order->update_meta_data( '_wcpr_reserved_tax', round( self::$snapshot_components['tax'] ?? (float) ( $order->get_cart_tax() + $order->get_shipping_tax() ), $dp ) );
		$order->update_meta_data( '_wcpr_reserved_cart_tax', round( self::$snapshot_components['cart_tax'] ?? (float) $order->get_cart_tax(), $dp ) );
		$order->update_meta_data( '_wcpr_reserved_shipping_tax', round( self::$snapshot_components['shipping_tax'] ?? (float) $order->get_shipping_tax(), $dp ) );
		$order->update_meta_data( '_wcpr_reserved_shipping', round( self::$snapshot_components['shipping'] ?? (float) $order->get_shipping_total(), $dp ) );
		$order->update_meta_data( '_wcpr_reserved_total', round( $snap_total, $dp ) );
		$order->update_meta_data( '_wcpr_reserved_currency', self::$snapshot_components['currency'] ?? get_woocommerce_currency() );

		// Deposit mode: record the deposit amount being charged at checkout.
		if ( self::$snapshot_deposit > 0 ) {
			$order->update_meta_data( '_wcpr_deposit_to_charge', round( self::$snapshot_deposit, $dp ) );
		}
	}

	/**
	 * Fires on woocommerce_payment_complete (priority 30), after capture_stripe_token
	 * (priority 20) has written Stripe meta. Transitions the order to Preorder Reserved.
	 */
	public static function handle_order_processed( int $order_id ): void {
		// Re-fetch so we see meta written by capture_stripe_token at priority 20.
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$product_id = (int) $order->get_meta( '_wcpr_campaign_product_id' );
		if ( ! $product_id ) {
			return;
		}

		if ( 'yes' === $order->get_meta( '_wcpr_charge_succeeded' ) ) {
			return;
		}

		// Guard against duplicate/parallel requests.
		$processing_started = (int) $order->get_meta( '_wcpr_reservation_processing_started_at' );
		if ( $processing_started && ( time() - $processing_started ) < self::RESERVATION_PROCESSING_TTL ) {
			return;
		}

		// Guard: already reserved (woocommerce_payment_complete can fire more than once).
		$already_reserved = [ 'wcpr-reserved', 'wcpr-goal-met', 'wcpr-charging', 'wcpr-charge-fail' ];
		if ( in_array( $order->get_status(), $already_reserved, true ) ) {
			return;
		}

		$order->update_meta_data( '_wcpr_reservation_processing_started_at', time() );
		$order->save();

		// Persist any gateway token attached to this order before verification.
		// WCPR_Payment_Manager also does this after wcpr_order_reserved, but that
		// is too late for the guard below when Stripe/WooPayments saved a WC token
		// without exposing a payment-method ID in order meta.
		try {
			WCPR_Payment_Manager::store_payment_token_id( $order_id, $product_id );
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				return;
			}

			// Verify reusable charge credentials exist before marking reserved.
			if ( ! self::order_has_verified_payment_token( $order ) ) {
				WCPR_Logger::warning( sprintf(
					'Order #%d contains a preorder product but no reusable charge credentials were found. Not marking as reserved.',
					$order_id
				) );
				$order->update_meta_data( '_wcpr_last_charge_error', 'missing_payment_method' );
				$order->update_meta_data( '_wcpr_last_charge_attempt_at', time() );
				$order->update_meta_data(
					'_wcpr_charge_attempts',
					( (int) $order->get_meta( '_wcpr_charge_attempts' ) ) + 1
				);
				$order->set_status( 'wcpr-charge-fail' );
				$order->add_order_note( esc_html__( 'Preorder payment verification failed. A saved customer and payment method were not attached to the order.', 'woo-conditional-preorders' ) );
				$order->save();
				do_action( 'wcpr_send_payment_failed_email', $order );
				return;
			}

			// For deposit mode, record what Stripe actually charged at checkout.
			$deposit_to_charge = (float) $order->get_meta( '_wcpr_deposit_to_charge' );
			if ( $deposit_to_charge > 0 ) {
				$order->update_meta_data( '_wcpr_deposit_paid', $deposit_to_charge );
			}

			$order->set_status( 'wcpr-reserved' );
			$order->add_order_note( $deposit_to_charge > 0
				? sprintf(
					/* translators: %s: formatted deposit amount */
					__( 'Conditional preorder reservation created. Deposit of %s charged. Payment method saved for balance charge on campaign success.', 'woo-conditional-preorders' ),
					wc_price( $deposit_to_charge )
				)
				: __( 'Conditional preorder reservation created. Payment method verified and saved.', 'woo-conditional-preorders' )
			);
			$order->delete_meta_data( '_wcpr_reservation_processing_started_at' );
			$order->save();

			/**
			 * Fires after an order is successfully marked as Preorder Reserved.
			 *
			 * @param int $order_id
			 * @param int $product_id
			 */
			do_action( 'wcpr_order_reserved', $order_id, $product_id );

			WCPR_Logger::info( sprintf( 'Order #%d marked as Preorder Reserved for product #%d.', $order_id, $product_id ) );
		} finally {
			$current_order = wc_get_order( $order_id );
			if ( $current_order ) {
				$current_order->delete_meta_data( '_wcpr_reservation_processing_started_at' );
				$current_order->save();
			}
		}
	}

	/**
	 * Some gateways move orders directly to processing/completed without firing
	 * woocommerce_payment_complete. Finalize those reservation orders here.
	 */
	public static function maybe_finalize_processed_preorder_order( int $order_id, string $from, string $to, WC_Order $order ): void {
		if ( ! in_array( $to, [ 'processing', 'completed' ], true ) ) {
			return;
		}

		if ( 'yes' === $order->get_meta( '_wcpr_charge_succeeded' ) ) {
			return;
		}

		if ( ! $order->get_meta( '_wcpr_campaign_product_id' ) || 'yes' !== $order->get_meta( '_wcpr_terms_accepted' ) ) {
			return;
		}

		if ( in_array( $from, [ 'wcpr-reserved', 'wcpr-goal-met', 'wcpr-charging', 'wcpr-charge-fail' ], true ) ) {
			return;
		}

		self::handle_order_processed( $order_id );
	}

	// -------------------------------------------------------------------------
	// $0 cart total and reserved-amount snapshot
	// -------------------------------------------------------------------------

	/**
	 * Forces the cart total to $0 for preorder carts so Stripe uses the
	 * SetupIntent / saved-card path instead of immediately charging.
	 * Captures the real amounts in statics for use by save_terms_to_order().
	 *
	 * @param float   $total WooCommerce calculated cart total.
	 * @param WC_Cart $cart
	 * @return float  Modified total (0.0 for save-later mode, deposit amount for deposit mode).
	 */
		public static function zero_preorder_cart_total( float $total, WC_Cart $cart ): float {
		$product_id = self::get_preorder_product_in_cart();
		if ( ! $product_id ) {
			return $total;
		}

		self::$snapshot_total      = $total;
		$cart_tax                 = method_exists( $cart, 'get_cart_contents_tax' ) ? (float) $cart->get_cart_contents_tax() : (float) $cart->get_total_tax();
		$shipping_tax             = method_exists( $cart, 'get_shipping_tax' ) ? (float) $cart->get_shipping_tax() : 0.0;
		self::$snapshot_components = [
			'subtotal'     => round( (float) $cart->get_subtotal(), wc_get_price_decimals() ),
			'discount'     => round( (float) $cart->get_discount_total(), wc_get_price_decimals() ),
			'tax'          => round( (float) $cart->get_total_tax(), wc_get_price_decimals() ),
			'cart_tax'     => round( $cart_tax, wc_get_price_decimals() ),
			'shipping_tax' => round( $shipping_tax, wc_get_price_decimals() ),
			'shipping'     => round( (float) $cart->get_shipping_total(), wc_get_price_decimals() ),
			'currency'     => get_woocommerce_currency(),
		];

		if ( 'deposit' === WCPR_Campaign_Manager::get_charge_mode( $product_id ) ) {
			$deposit = WCPR_Payment_Manager::calculate_deposit_amount( $product_id, $total );
			if ( $deposit > 0 ) {
				self::$snapshot_deposit = $deposit;
				self::persist_snapshot_to_session();
				return round( $deposit, wc_get_price_decimals() );
			}
		}

		self::$snapshot_deposit = 0.0;
			self::persist_snapshot_to_session();
			return 0.0;
		}

		public static function force_cart_payment_for_preorder( bool $needs_payment, WC_Cart $cart ): bool {
			if ( $needs_payment ) {
				return true;
			}

			return (bool) self::get_preorder_product_in_cart();
		}

	/**
	 * Writes the current snapshot statics to the WC session so the data survives
	 * across REST API requests (WooCommerce Blocks checkout).
	 */
	private static function persist_snapshot_to_session(): void {
		if ( ! WC()->session ) {
			return;
		}
		WC()->session->set( 'wcpr_snapshot_total', self::$snapshot_total );
		WC()->session->set( 'wcpr_snapshot_components', self::$snapshot_components );
		WC()->session->set( 'wcpr_snapshot_deposit', self::$snapshot_deposit );
	}

	/**
	 * Overrides needs_payment() to return true for preorder orders even when
	 * their total is $0, so the payment gateway runs and verifies/saves the card.
	 *
	 * Only applies to orders in active reservation states — not to already-charged,
	 * failed, or cancelled orders, which would cause issues on the order-pay page.
	 *
	 * @param bool     $needs_payment
	 * @param WC_Order $order
	 */
	public static function force_payment_for_preorder( bool $needs_payment, WC_Order $order ): bool {
		if ( $needs_payment || ! $order->get_meta( '_wcpr_campaign_product_id' ) ) {
			return $needs_payment;
		}

		// Only force payment for orders that are awaiting gateway processing.
		$terminal_statuses = [
			'wcpr-reserved',
			'wcpr-goal-met',
			'wcpr-charging',
			'processing',
			'completed',
			'wcpr-charge-fail',
			'wcpr-camp-failed',
			'wcpr-cancelled',
			'cancelled',
			'refunded',
		];
		if ( in_array( $order->get_status(), $terminal_statuses, true ) ) {
			return $needs_payment;
		}

		return true;
	}

	// -------------------------------------------------------------------------
	// Registration enforcement
	// -------------------------------------------------------------------------

	public static function require_registration( bool $required ): bool {
		if ( self::get_preorder_product_in_cart() ) {
			return true;
		}
		return $required;
	}

	public static function enable_checkout_registration( bool $enabled ): bool {
		if ( self::get_preorder_product_in_cart() ) {
			return true;
		}
		return $enabled;
	}

	// -------------------------------------------------------------------------
	// Frontend campaign box
	// -------------------------------------------------------------------------

	/**
	 * Whether a product's campaign is enabled but not taking reservations yet:
	 * never started (draft), or started with a future start date.
	 */
	public static function campaign_not_open_yet( int $product_id ): bool {
		if ( 'yes' !== get_post_meta( $product_id, '_wcpr_enabled', true ) ) {
			return false;
		}
		$state = WCPR_Campaign_Manager::get_campaign_state( $product_id );
		if ( WCPR_Campaign_Manager::STATE_DRAFT === $state ) {
			return true;
		}
		if ( WCPR_Campaign_Manager::STATE_ACTIVE === $state ) {
			$start = (int) get_post_meta( $product_id, '_wcpr_campaign_start', true );
			return $start && time() < $start;
		}
		return false;
	}

	/**
	 * @param bool       $purchasable
	 * @param WC_Product $product
	 */
	public static function block_until_campaign_opens( $purchasable, $product ) {
		if ( ! $purchasable || ! $product instanceof WC_Product ) {
			return $purchasable;
		}
		$product_id = $product->get_parent_id() ?: $product->get_id();
		return self::campaign_not_open_yet( (int) $product_id ) ? false : $purchasable;
	}

	public static function render_not_open_notice(): void {
		global $product;
		if ( ! $product instanceof WC_Product || ! self::campaign_not_open_yet( $product->get_id() ) ) {
			return;
		}
		$start = (int) get_post_meta( $product->get_id(), '_wcpr_campaign_start', true );
		echo '<p class="wcpr-not-open">';
		// Only a started (scheduled) campaign has a real opening date; a draft may never open.
		if ( $start && time() < $start
			&& WCPR_Campaign_Manager::STATE_ACTIVE === WCPR_Campaign_Manager::get_campaign_state( $product->get_id() ) ) {
			printf(
				/* translators: %s: date reservations open */
				esc_html__( 'Reservations open on %s.', 'woo-conditional-preorders' ),
				esc_html( wp_date( get_option( 'date_format' ), $start ) )
			);
		} else {
			esc_html_e( 'Reservations are not open yet.', 'woo-conditional-preorders' );
		}
		echo '</p>';
	}

	public static function render_campaign_box(): void {
		global $product;
		if ( ! $product instanceof WC_Product ) {
			return;
		}
		$product_id = $product->get_id();
		if ( ! self::product_is_active_preorder( $product_id ) ) {
			return;
		}

		wc_get_template(
			'product/campaign-box.php',
			[
				'product_id'       => $product_id,
				'campaign_name'    => WCPR_Campaign_Manager::get_campaign_name( $product_id ),
				'goal_quantity'    => WCPR_Campaign_Manager::get_goal_quantity( $product_id ),
				'goal_revenue'     => WCPR_Campaign_Manager::get_goal_revenue( $product_id ),
				'goal_type'        => WCPR_Campaign_Manager::get_goal_type( $product_id ),
				'progress'         => WCPR_Campaign_Manager::get_progress( $product_id ),
				'progress_percent' => WCPR_Campaign_Manager::get_progress_percent( $product_id ),
				'deadline'         => WCPR_Campaign_Manager::get_deadline( $product_id ),
				'campaign_state'   => WCPR_Campaign_Manager::get_campaign_state( $product_id ),
				'charge_mode'      => WCPR_Campaign_Manager::get_charge_mode( $product_id ),
			],
			'woo-conditional-preorders/',
			WCPR_PLUGIN_DIR . 'templates/'
		);
	}

	// -------------------------------------------------------------------------
	// Private helpers
	// -------------------------------------------------------------------------

		private static function order_has_verified_payment_token( WC_Order $order ): bool {
			$has_credentials = WCPR_Payment_Manager::order_has_charge_credentials( $order );
			if ( ! $has_credentials ) {
				WCPR_Logger::warning( sprintf(
					'Order #%d: missing saved customer or payment method — order will not be marked reserved.',
					$order->get_id()
				) );
			}

			return $has_credentials;
		}

		private static function is_supported_payment_method( string $payment_method ): bool {
			$allowed_methods = (array) apply_filters(
				'wcpr_supported_deferred_charge_payment_methods',
				[
					'woocommerce_payments',
					'stripe',
					'stripe_cc',
				]
			);

			$allowed_methods = array_map( 'sanitize_key', $allowed_methods );
			$payment_method  = sanitize_key( $payment_method );

			return in_array( $payment_method, $allowed_methods, true );
		}

		private static function throw_store_api_error( string $code, string $message ): void {
			if ( class_exists( \Automattic\WooCommerce\StoreApi\Exceptions\RouteException::class ) ) {
				throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
					$code,
					$message,
					400
				);
			}

			wc_add_notice( $message, 'error' );
		}

		/**
	 * The built-in checkout authorization template for a product, with
	 * {placeholders} (filled in at checkout). The variant follows the campaign's
	 * settings: deposit or not, deadline or not, and the deadline behaviour.
	 *
	 * @param int       $product_id
	 * @param bool|null $deposit    Whether a deposit is taken; null = from the campaign settings.
	 */
	public static function get_default_terms_template( int $product_id, ?bool $deposit = null ): string {
		$deposit      = null === $deposit ? WCPR_Campaign_Manager::takes_deposit( $product_id ) : $deposit;
		$has_deadline = (bool) WCPR_Campaign_Manager::get_deadline( $product_id );
		$keep_open    = 'pending' === ( get_post_meta( $product_id, '_wcpr_deadline_behavior', true ) ?: 'cancel' );

		$intro = $deposit
			? __( 'I understand this is a preorder. I\'m paying a {deposit} deposit today, and I authorize {store_name} to save my card and charge me the remaining {balance}', 'woo-conditional-preorders' )
			: __( 'I understand this is a preorder and I won\'t be charged today. I authorize {store_name} to save my card and charge me {amount}', 'woo-conditional-preorders' );

		if ( ! $has_deadline ) {
			$when    = __( 'once the goal of {goal} is reached.', 'woo-conditional-preorders' );
			$outcome = $deposit
				? __( 'If the campaign is cancelled before then, my reservation is cancelled and my deposit is refunded.', 'woo-conditional-preorders' )
				: __( 'If the campaign is cancelled before then, my reservation is cancelled and I won\'t be charged.', 'woo-conditional-preorders' );
		} else {
			$when = __( 'if the goal of {goal} is reached by {deadline}.', 'woo-conditional-preorders' );
			if ( $keep_open ) {
				$outcome = $deposit
					? __( 'If it isn\'t, nothing more is charged automatically and {store_name} will contact me about my reservation.', 'woo-conditional-preorders' )
					: __( 'If it isn\'t, nothing is charged automatically and {store_name} will contact me about my reservation.', 'woo-conditional-preorders' );
			} else {
				$outcome = $deposit
					? __( 'If it isn\'t, my reservation is cancelled and my deposit is refunded.', 'woo-conditional-preorders' )
					: __( 'If it isn\'t, my reservation is cancelled and I won\'t be charged.', 'woo-conditional-preorders' );
			}
		}

		return $intro . ' ' . $when . ' ' . $outcome;
	}

	private static function build_terms_text( int $product_id ): string {
		$custom = (string) get_post_meta( $product_id, '_wcpr_terms_text', true );

		// {amount} resolves to the snapshot total at checkout, or the product price as fallback.
		$snapshot = self::$snapshot_total > 0 ? self::$snapshot_total
			: ( WC()->session ? (float) WC()->session->get( 'wcpr_snapshot_total', 0.0 ) : 0.0 );
		$amount_value = $snapshot > 0
			? $snapshot
			: (float) ( ( $p = wc_get_product( $product_id ) ) ? $p->get_price() : 0 );
		$amount_formatted  = wc_price( $amount_value );
		$deposit_value     = 'deposit' === WCPR_Campaign_Manager::get_charge_mode( $product_id )
			? WCPR_Payment_Manager::calculate_deposit_amount( $product_id, $amount_value )
			: 0.0;
		$balance_value     = max( 0.0, $amount_value - $deposit_value );
		$deposit_formatted = wc_price( $deposit_value );
		$balance_formatted = wc_price( $balance_value );

		// Blank field: the built-in template, picked from the deposit actually taken.
		if ( '' === trim( $custom ) ) {
			$custom = self::get_default_terms_template( $product_id, $deposit_value > 0 );
		}

		return str_replace(
			[ '{store_name}', '{goal}', '{deadline}', '{amount}', '{deposit}', '{balance}' ],
			[ get_bloginfo( 'name' ), self::format_goal_description( $product_id ), self::format_deadline( $product_id ), $amount_formatted, $deposit_formatted, $balance_formatted ],
			$custom
		);
	}

	private static function format_goal_description( int $product_id ): string {
		$goal_type = WCPR_Campaign_Manager::get_goal_type( $product_id );

		if ( 'revenue' === $goal_type ) {
			return wc_price( WCPR_Campaign_Manager::get_goal_revenue( $product_id ) );
		}

		$qty = WCPR_Campaign_Manager::get_goal_quantity( $product_id );
		$qty_text = sprintf(
			/* translators: 1: goal quantity, 2: goal unit label (plural word) */
			__( '%1$s %2$s', 'woo-conditional-preorders' ),
			number_format_i18n( $qty ),
			WCPR_Campaign_Manager::get_goal_unit_label( $product_id )
		);

		if ( 'both' === $goal_type ) {
			return sprintf(
				/* translators: 1: quantity description, 2: formatted revenue amount */
				__( '%1$s and %2$s', 'woo-conditional-preorders' ),
				$qty_text,
				wc_price( WCPR_Campaign_Manager::get_goal_revenue( $product_id ) )
			);
		}

		return $qty_text;
	}

	private static function format_deadline( int $product_id ): string {
		$ts = WCPR_Campaign_Manager::get_deadline( $product_id );
		if ( ! $ts ) {
			return __( 'the end of the campaign', 'woo-conditional-preorders' );
		}
		return wp_date( get_option( 'date_format' ), $ts );
	}
}
