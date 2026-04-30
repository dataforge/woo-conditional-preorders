<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles cart validation, checkout field injection, terms acceptance,
 * and reservation order creation.
 */
class WCPR_Cart_Checkout {

	public static function init(): void {
		// Cart validation.
		add_filter( 'woocommerce_add_to_cart_validation', [ __CLASS__, 'validate_add_to_cart' ], 10, 2 );
		add_action( 'woocommerce_check_cart_items', [ __CLASS__, 'validate_cart_contents' ] );

		// Product page button text.
		add_filter( 'woocommerce_product_single_add_to_cart_text', [ __CLASS__, 'filter_button_text' ], 10, 2 );

		// Checkout fields.
		add_action( 'woocommerce_checkout_after_customer_details', [ __CLASS__, 'render_checkout_terms' ] );
		add_action( 'woocommerce_checkout_process', [ __CLASS__, 'validate_checkout_terms' ] );

		// Save acceptance proof and set order status.
		add_action( 'woocommerce_checkout_create_order', [ __CLASS__, 'save_terms_to_order' ], 10, 2 );
		// Priority 30: must run after WCPR_Payment_Manager::capture_stripe_token (priority 20)
		// so the Stripe token meta is already written before we verify it.
		add_action( 'woocommerce_checkout_order_processed', [ __CLASS__, 'handle_order_processed' ], 30, 1 );

		// Block guest checkout for preorder carts.
		add_filter( 'woocommerce_checkout_registration_required', [ __CLASS__, 'require_registration' ] );

		// Frontend campaign box.
		add_action( 'woocommerce_before_add_to_cart_button', [ __CLASS__, 'render_campaign_box' ] );
	}

	// -------------------------------------------------------------------------
	// Cart helpers
	// -------------------------------------------------------------------------

	/**
	 * Returns the preorder parent product ID in the cart, or 0 if none.
	 * Always uses the parent product ID (for variable products).
	 */
	public static function get_preorder_product_in_cart(): int {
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
	 * Prevents adding a preorder product alongside non-preorder items (unless
	 * allow_mixed_cart is enabled), and prevents two different preorder campaigns
	 * in a single cart.
	 */
	public static function validate_add_to_cart( bool $valid, int $product_id ): bool {
		if ( ! $valid ) {
			return false;
		}

		$adding_preorder = self::product_is_active_preorder( $product_id );

		if ( $adding_preorder ) {
			// Block guest checkout: user must be logged in to place a preorder.
			if ( ! is_user_logged_in() ) {
				wc_add_notice(
					__( 'You must be logged in to place a conditional preorder.', 'woo-conditional-preorders' ),
					'error'
				);
				return false;
			}

			// If cart already has items, check for mixed-cart rule.
			if ( ! WC()->cart->is_empty() ) {
				$allow_mixed = 'yes' === get_post_meta( $product_id, '_wcpr_allow_mixed_cart', true );

				if ( ! $allow_mixed ) {
					wc_add_notice(
						__( 'Conditional preorder products must be checked out separately. Please remove other items from your cart before reserving this product.', 'woo-conditional-preorders' ),
						'error'
					);
					return false;
				}

				// Prevent two different preorder campaigns even if mixed cart is on.
				$existing = self::get_preorder_product_in_cart();
				if ( $existing && $existing !== $product_id ) {
					wc_add_notice(
						__( 'You can only have one conditional preorder campaign per checkout. Please complete or remove your existing preorder first.', 'woo-conditional-preorders' ),
						'error'
					);
					return false;
				}
			}
		} else {
			// Adding a normal product — block if cart already has a preorder (unless it allows mixed).
			$existing_preorder = self::get_preorder_product_in_cart();
			if ( $existing_preorder ) {
				$allow_mixed = 'yes' === get_post_meta( $existing_preorder, '_wcpr_allow_mixed_cart', true );
				if ( ! $allow_mixed ) {
					wc_add_notice(
						__( 'Your cart contains a conditional preorder. Please complete or remove that reservation before adding regular products.', 'woo-conditional-preorders' ),
						'error'
					);
					return false;
				}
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

		$allow_mixed = 'yes' === get_post_meta( $preorder_product, '_wcpr_allow_mixed_cart', true );
		if ( $allow_mixed ) {
			return;
		}

		foreach ( WC()->cart->get_cart() as $item ) {
			$pid = (int) ( $item['variation_id'] ?: $item['product_id'] );
			if ( $pid !== $preorder_product && ! self::product_is_active_preorder( $pid ) ) {
				wc_add_notice(
					__( 'Your cart contains a conditional preorder and cannot include regular products. Please remove regular items to proceed.', 'woo-conditional-preorders' ),
					'error'
				);
				return;
			}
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
		$preorder_product = self::get_preorder_product_in_cart();
		if ( ! $preorder_product ) {
			return;
		}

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

		$order->update_meta_data( '_wcpr_terms_accepted', 'yes' );
		$order->update_meta_data( '_wcpr_terms_accepted_at', time() );
		$order->update_meta_data( '_wcpr_terms_text', self::build_terms_text( $preorder_product ) );
		$order->update_meta_data( '_wcpr_customer_ip', sanitize_text_field( wc_get_ip_address() ) );
		$order->update_meta_data( '_wcpr_user_agent', sanitize_text_field( isset( $_SERVER['HTTP_USER_AGENT'] ) ? wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) : '' ) );
		$order->update_meta_data( '_wcpr_campaign_product_id', $preorder_product );

		// Store the variation ID (0 for simple products) for per-variation goal filtering.
		if ( $preorder_variation ) {
			$order->update_meta_data( '_wcpr_campaign_variation_id', $preorder_variation );
		}

		// Store reserved quantity/amount for campaign counting.
		$qty    = 0;
		$amount = 0.0;
		foreach ( $order->get_items() as $item ) {
			if ( (int) $item->get_product_id() === $preorder_product ) {
				$qty    += (int) $item->get_quantity();
				$amount += (float) $item->get_total();
			}
		}
		$order->update_meta_data( '_wcpr_reserved_quantity', $qty );
		$order->update_meta_data( '_wcpr_reserved_amount', $amount );
	}

	/**
	 * After the order is processed (payment method saved), transition to Reserved.
	 */
	public static function handle_order_processed( int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$product_id = (int) $order->get_meta( '_wcpr_campaign_product_id' );
		if ( ! $product_id ) {
			return;
		}

		// Verify a payment token exists before marking reserved.
		if ( ! self::order_has_verified_payment_token( $order ) ) {
			WCPR_Logger::warning( sprintf(
				'Order #%d contains a preorder product but no payment token found. Not marking as reserved.',
				$order_id
			) );
			return;
		}

		$order->set_status( 'wcpr-reserved' );
		$order->add_order_note( __( 'Conditional preorder reservation created. Payment method verified and saved.', 'woo-conditional-preorders' ) );
		$order->save();

		/**
		 * Fires after an order is successfully marked as Preorder Reserved.
		 *
		 * @param int $order_id
		 * @param int $product_id
		 */
		do_action( 'wcpr_order_reserved', $order_id, $product_id );

		WCPR_Logger::info( sprintf( 'Order #%d marked as Preorder Reserved for product #%d.', $order_id, $product_id ) );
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

	// -------------------------------------------------------------------------
	// Frontend campaign box
	// -------------------------------------------------------------------------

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
				'goal_type'        => WCPR_Campaign_Manager::get_goal_type( $product_id ),
				'progress'         => WCPR_Campaign_Manager::get_progress( $product_id ),
				'progress_percent' => WCPR_Campaign_Manager::get_progress_percent( $product_id ),
				'deadline'         => WCPR_Campaign_Manager::get_deadline( $product_id ),
			],
			'woo-conditional-preorders/',
			WCPR_PLUGIN_DIR . 'templates/'
		);
	}

	// -------------------------------------------------------------------------
	// Private helpers
	// -------------------------------------------------------------------------

	private static function order_has_verified_payment_token( WC_Order $order ): bool {
		// Our meta keys — written by WCPR_Payment_Manager::capture_stripe_token at priority 20.
		if ( $order->get_meta( '_wcpr_payment_token_id' ) ) {
			return true;
		}
		if ( $order->get_meta( '_wcpr_stripe_payment_method_id' ) ) {
			return true;
		}
		// Native WC Stripe meta — set by the gateway during process_payment(), before our hooks.
		// Belt-and-suspenders fallback in case capture_stripe_token couldn't copy the value.
		if ( $order->get_meta( '_stripe_customer_id' ) ) {
			return true;
		}
		return false;
	}

	private static function build_terms_text( int $product_id ): string {
		$custom = get_post_meta( $product_id, '_wcpr_terms_text', true );

		if ( ! $custom ) {
			$custom = sprintf(
				/* translators: 1: store name, 2: goal description, 3: formatted deadline */
				__( 'I understand this is a conditional preorder. I authorize %1$s to verify and save my payment method today and to charge the order total if the preorder goal of %2$s is reached before %3$s. If the goal is not reached, my reservation will be cancelled and I will not be charged.', 'woo-conditional-preorders' ),
				get_bloginfo( 'name' ),
				self::format_goal_description( $product_id ),
				self::format_deadline( $product_id )
			);
		} else {
			$custom = str_replace(
				[ '{store_name}', '{goal}', '{deadline}' ],
				[ get_bloginfo( 'name' ), self::format_goal_description( $product_id ), self::format_deadline( $product_id ) ],
				$custom
			);
		}

		return $custom;
	}

	private static function format_goal_description( int $product_id ): string {
		$goal_type = WCPR_Campaign_Manager::get_goal_type( $product_id );
		if ( 'revenue' === $goal_type ) {
			return wc_price( WCPR_Campaign_Manager::get_goal_revenue( $product_id ) );
		}
		return sprintf(
			/* translators: %d: number of reservations */
			_n( '%d reservation', '%d reservations', WCPR_Campaign_Manager::get_goal_quantity( $product_id ), 'woo-conditional-preorders' ),
			WCPR_Campaign_Manager::get_goal_quantity( $product_id )
		);
	}

	private static function format_deadline( int $product_id ): string {
		$ts = WCPR_Campaign_Manager::get_deadline( $product_id );
		if ( ! $ts ) {
			return __( 'the campaign deadline', 'woo-conditional-preorders' );
		}
		return date_i18n( get_option( 'date_format' ), $ts );
	}
}
