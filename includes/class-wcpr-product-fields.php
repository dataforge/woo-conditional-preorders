<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds the "Conditional Preorder" product data tab and all campaign settings fields.
 */
class WCPR_Product_Fields {

	public static function init(): void {
		add_filter( 'woocommerce_product_data_tabs', [ __CLASS__, 'add_product_tab' ] );
		add_action( 'woocommerce_product_data_panels', [ __CLASS__, 'render_panel' ] );
		add_action( 'woocommerce_process_product_meta', [ __CLASS__, 'save_fields' ] );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue_admin_assets' ] );

		// Variation fields.
		add_action( 'woocommerce_product_after_variable_attributes', [ __CLASS__, 'render_variation_fields' ], 10, 3 );
		add_action( 'woocommerce_save_product_variation', [ __CLASS__, 'save_variation_meta' ], 10, 2 );
	}

	public static function add_product_tab( array $tabs ): array {
		$tabs['wcpr_conditional_preorder'] = [
			'label'    => __( 'Conditional Preorder', 'woo-conditional-preorders' ),
			'target'   => 'wcpr_conditional_preorder_data',
			'class'    => [ 'show_if_simple', 'show_if_variable' ],
			'priority' => 80,
		];
		return $tabs;
	}

	public static function enqueue_admin_assets( string $hook ): void {
		if ( ! in_array( $hook, [ 'post.php', 'post-new.php' ], true ) ) {
			return;
		}
		if ( 'product' !== get_post_type() ) {
			return;
		}
		wp_enqueue_style(
			'wcpr-admin',
			WCPR_PLUGIN_URL . 'assets/css/admin.css',
			[],
			WCPR_VERSION
		);
		wp_enqueue_script(
			'wcpr-admin-product',
			WCPR_PLUGIN_URL . 'assets/js/admin-product.js',
			[ 'jquery' ],
			WCPR_VERSION,
			true
		);
	}

	public static function render_panel(): void {
		global $post;
		$product_id = absint( $post->ID );
		?>
		<div id="wcpr_conditional_preorder_data" class="panel woocommerce_options_panel">
			<?php
			/**
			 * Fires at the top of the Conditional Preorder product panel. Lets other
			 * plugins explain how they interact with the campaign for this product.
			 *
			 * @param int $product_id
			 */
			do_action( 'wcpr_product_panel_start', $product_id );
			?>
			<div class="options_group">
				<?php
				woocommerce_wp_checkbox( [
					'id'          => '_wcpr_enabled',
					'label'       => __( 'Enable Conditional Preorder', 'woo-conditional-preorders' ),
					'description' => __( 'Turn this product into a conditional preorder campaign.', 'woo-conditional-preorders' ),
					'value'       => get_post_meta( $product_id, '_wcpr_enabled', true ),
				] );

				woocommerce_wp_text_input( [
					'id'          => '_wcpr_campaign_name',
					'label'       => __( 'Campaign Name', 'woo-conditional-preorders' ),
					'description' => __( 'Optional display name. Defaults to the product title.', 'woo-conditional-preorders' ),
					'desc_tip'    => true,
					'value'       => get_post_meta( $product_id, '_wcpr_campaign_name', true ),
				] );
				?>
			</div>

			<div class="options_group wcpr-dates">
				<p class="form-field">
					<label for="_wcpr_campaign_start">
						<?php esc_html_e( 'Campaign Start Date', 'woo-conditional-preorders' ); ?>
					</label>
					<input
						type="datetime-local"
						id="_wcpr_campaign_start"
						name="_wcpr_campaign_start"
						class="short"
						value="<?php echo esc_attr( self::timestamp_to_datetime_local( get_post_meta( $product_id, '_wcpr_campaign_start', true ) ) ); ?>"
					/>
					<span class="description"><?php esc_html_e( 'When reservations open.', 'woo-conditional-preorders' ); ?></span>
				</p>

				<p class="form-field">
					<label for="_wcpr_campaign_end">
						<?php esc_html_e( 'Campaign End Date', 'woo-conditional-preorders' ); ?>
					</label>
					<input
						type="datetime-local"
						id="_wcpr_campaign_end"
						name="_wcpr_campaign_end"
						class="short"
						value="<?php echo esc_attr( self::timestamp_to_datetime_local( get_post_meta( $product_id, '_wcpr_campaign_end', true ) ) ); ?>"
					/>
					<span class="description"><?php esc_html_e( 'Deadline for reaching the goal.', 'woo-conditional-preorders' ); ?></span>
				</p>
			</div>

			<div class="options_group wcpr-goal">
				<?php
				woocommerce_wp_select( [
					'id'      => '_wcpr_goal_type',
					'label'   => __( 'Goal Type', 'woo-conditional-preorders' ),
					'options' => [
						'quantity' => __( 'Quantity goal', 'woo-conditional-preorders' ),
						'revenue'  => __( 'Revenue goal', 'woo-conditional-preorders' ),
						'both'     => __( 'Quantity and revenue goal', 'woo-conditional-preorders' ),
					],
					'value'   => get_post_meta( $product_id, '_wcpr_goal_type', true ) ?: 'quantity',
				] );

				woocommerce_wp_text_input( [
					'id'                => '_wcpr_goal_quantity',
					'label'             => __( 'Minimum Quantity', 'woo-conditional-preorders' ),
					'description'       => __( 'Copies reserved needed to reach the goal. Counts copies, not orders: an order for 2 counts as 2.', 'woo-conditional-preorders' ),
					'desc_tip'          => true,
					'type'              => 'number',
					'custom_attributes' => [ 'min' => '1', 'step' => '1' ],
					'value'             => get_post_meta( $product_id, '_wcpr_goal_quantity', true ),
				] );

				woocommerce_wp_text_input( [
					'id'                => '_wcpr_goal_revenue',
					'label'             => __( 'Minimum Revenue', 'woo-conditional-preorders' ),
					'description'       => __( 'Minimum order revenue required (in store currency).', 'woo-conditional-preorders' ),
					'desc_tip'          => true,
					'type'              => 'number',
					'custom_attributes' => [ 'min' => '0', 'step' => '0.01' ],
					'value'             => get_post_meta( $product_id, '_wcpr_goal_revenue', true ),
				] );
				?>
			</div>

			<div class="options_group wcpr-charge">
				<?php
				woocommerce_wp_select( [
					'id'      => '_wcpr_charge_mode',
					'label'   => __( 'Charge Mode', 'woo-conditional-preorders' ),
					'options' => [
						'save_charge_later' => __( 'Verify/save payment method now, charge later', 'woo-conditional-preorders' ),
						'deposit'           => __( 'Charge deposit now, balance later', 'woo-conditional-preorders' ),
					],
					'value'   => get_post_meta( $product_id, '_wcpr_charge_mode', true ) ?: 'save_charge_later',
				] );

				woocommerce_wp_select( [
					'id'      => '_wcpr_deposit_type',
					'label'   => __( 'Deposit Type', 'woo-conditional-preorders' ),
					'options' => [
						'none'       => __( 'None', 'woo-conditional-preorders' ),
						'fixed'      => __( 'Fixed amount', 'woo-conditional-preorders' ),
						'percentage' => __( 'Percentage', 'woo-conditional-preorders' ),
					],
					'value'   => get_post_meta( $product_id, '_wcpr_deposit_type', true ) ?: 'none',
				] );

				woocommerce_wp_text_input( [
					'id'                => '_wcpr_deposit_amount',
					'label'             => __( 'Deposit Amount', 'woo-conditional-preorders' ),
					'description'       => __( 'Amount or percentage for deposit mode.', 'woo-conditional-preorders' ),
					'desc_tip'          => true,
					'type'              => 'number',
					'custom_attributes' => [ 'min' => '0', 'step' => '0.01' ],
					'value'             => get_post_meta( $product_id, '_wcpr_deposit_amount', true ),
				] );

				woocommerce_wp_select( [
					'id'      => '_wcpr_charge_trigger',
					'label'   => __( 'Charge Trigger', 'woo-conditional-preorders' ),
					'options' => [
						'manual' => __( 'Wait for me to charge (WooCommerce → Woo Conditional Preorders → Charge Campaign Orders)', 'woo-conditional-preorders' ),
						'auto'   => __( 'Automatically charge everyone as soon as the goal is met', 'woo-conditional-preorders' ),
					],
					'value'   => get_post_meta( $product_id, '_wcpr_charge_trigger', true ) ?: 'manual',
				] );

				woocommerce_wp_select( [
					'id'      => '_wcpr_deadline_behavior',
					'label'   => __( 'Deadline Behavior', 'woo-conditional-preorders' ),
					'options' => [
						'cancel'  => __( 'Cancel all reservations if the goal is not met (nobody is charged; any deposits are refunded)', 'woo-conditional-preorders' ),
						'pending' => __( 'Keep reservations open and let me decide (nobody is charged or cancelled automatically)', 'woo-conditional-preorders' ),
					],
					'value'   => get_post_meta( $product_id, '_wcpr_deadline_behavior', true ) ?: 'cancel',
				] );
				?>
			</div>

			<div class="options_group wcpr-reminders">
				<?php
				woocommerce_wp_checkbox( [
					'id'          => '_wcpr_reminder_enabled',
					'label'       => __( 'Enable Deadline Reminders', 'woo-conditional-preorders' ),
					'description' => __( 'Send reminder emails to customers with active reservations before the deadline.', 'woo-conditional-preorders' ),
					'value'       => get_post_meta( $product_id, '_wcpr_reminder_enabled', true ),
				] );
				?>
				<p class="form-field _wcpr_reminder_days_field" style="display:none;">
					<label><?php esc_html_e( 'Send reminders at (days before deadline)', 'woo-conditional-preorders' ); ?></label>
					<br>
					<?php
					$reminder_days = array_map( 'absint', (array) ( get_post_meta( $product_id, '_wcpr_reminder_days', true ) ?: [ 7, 3, 1 ] ) );
					foreach ( [ 14, 7, 3, 1 ] as $days ) :
						?>
						<label style="margin-right:12px;">
							<input type="checkbox"
								name="_wcpr_reminder_days[]"
								value="<?php echo esc_attr( $days ); ?>"
								<?php checked( in_array( $days, $reminder_days, true ) ); ?>
							/>
							<?php echo esc_html( sprintf(
								/* translators: %d: number of days */
								_n( '%d day', '%d days', $days, 'woo-conditional-preorders' ),
								$days
							) ); ?>
						</label>
					<?php endforeach; ?>
					<br>
					<span class="description"><?php esc_html_e( 'One email per customer per selected interval.', 'woo-conditional-preorders' ); ?></span>
				</p>
			</div>

			<div class="options_group wcpr-retry">
				<?php
				woocommerce_wp_checkbox( [
					'id'          => '_wcpr_retry_enabled',
					'label'       => __( 'Enable Charge Retry', 'woo-conditional-preorders' ),
					'description' => __( 'Automatically retry failed off-session charges on a schedule.', 'woo-conditional-preorders' ),
					'value'       => get_post_meta( $product_id, '_wcpr_retry_enabled', true ),
				] );

				woocommerce_wp_text_input( [
					'id'                => '_wcpr_retry_max_attempts',
					'label'             => __( 'Max Retry Attempts', 'woo-conditional-preorders' ),
					'description'       => __( 'Maximum number of charge attempts (including the first). Default: 3.', 'woo-conditional-preorders' ),
					'desc_tip'          => true,
					'type'              => 'number',
					'custom_attributes' => [ 'min' => '1', 'step' => '1' ],
					'value'             => get_post_meta( $product_id, '_wcpr_retry_max_attempts', true ) ?: '3',
				] );

				woocommerce_wp_text_input( [
					'id'                => '_wcpr_retry_interval_days',
					'label'             => __( 'Retry Interval (days)', 'woo-conditional-preorders' ),
					'description'       => __( 'Days to wait between charge attempts. Default: 3.', 'woo-conditional-preorders' ),
					'desc_tip'          => true,
					'type'              => 'number',
					'custom_attributes' => [ 'min' => '1', 'step' => '1' ],
					'value'             => get_post_meta( $product_id, '_wcpr_retry_interval_days', true ) ?: '3',
				] );
				?>
			</div>

			<div class="options_group wcpr-misc">
				<?php
				woocommerce_wp_text_input( [
					'id'          => '_wcpr_button_text',
					'label'       => __( 'Add to Cart Button Text', 'woo-conditional-preorders' ),
					'description' => __( 'Defaults to "Reserve My Copy".', 'woo-conditional-preorders' ),
					'desc_tip'    => true,
					'placeholder' => __( 'Reserve My Copy', 'woo-conditional-preorders' ),
					'value'       => get_post_meta( $product_id, '_wcpr_button_text', true ),
				] );
				?>

				<p class="form-field">
					<label for="_wcpr_terms_text">
						<?php esc_html_e( 'Checkout Terms Text', 'woo-conditional-preorders' ); ?>
					</label>
					<textarea
						id="_wcpr_terms_text"
						name="_wcpr_terms_text"
						rows="4"
						style="width:100%;"
					><?php echo esc_textarea( get_post_meta( $product_id, '_wcpr_terms_text', true ) ); ?></textarea>
					<span class="description">
						<?php esc_html_e( 'Required authorization text shown as a checkbox at checkout. Placeholders: {store_name}, {amount} (order total), {deposit}, {balance}, {goal}, {deadline}.', 'woo-conditional-preorders' ); ?>
					</span>
				</p>
			</div>
		</div>
		<?php
	}

	public static function save_fields( int $product_id ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		// Nonce is verified by WooCommerce before woocommerce_process_product_meta fires.

		$checkbox_fields = [ '_wcpr_enabled', '_wcpr_retry_enabled', '_wcpr_reminder_enabled' ];
		foreach ( $checkbox_fields as $key ) {
			update_post_meta( $product_id, $key, isset( $_POST[ $key ] ) ? 'yes' : 'no' );
		}

		$text_fields = [
			'_wcpr_campaign_name',
			'_wcpr_button_text',
		];
		foreach ( $text_fields as $key ) {
			if ( isset( $_POST[ $key ] ) ) {
				update_post_meta( $product_id, $key, sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) );
			}
		}

		$terms_text = isset( $_POST['_wcpr_terms_text'] ) ? wp_kses_post( wp_unslash( $_POST['_wcpr_terms_text'] ) ) : '';
		update_post_meta( $product_id, '_wcpr_terms_text', $terms_text );

		$select_fields = [
			'_wcpr_goal_type'         => [ 'quantity', 'revenue', 'both' ],
			'_wcpr_charge_mode'       => [ 'save_charge_later', 'deposit' ],
			'_wcpr_deposit_type'      => [ 'none', 'fixed', 'percentage' ],
			'_wcpr_charge_trigger'    => [ 'manual', 'auto' ],
			'_wcpr_deadline_behavior' => [ 'cancel', 'pending' ],
		];
		foreach ( $select_fields as $key => $allowed ) {
			if ( isset( $_POST[ $key ] ) ) {
				$value = sanitize_key( wp_unslash( $_POST[ $key ] ) );
				if ( in_array( $value, $allowed, true ) ) {
					update_post_meta( $product_id, $key, $value );
				}
			}
		}

		// Decimal fields (currency amounts).
		if ( array_key_exists( '_wcpr_goal_revenue', $_POST ) ) {
			$goal_revenue_raw = sanitize_text_field( wp_unslash( (string) $_POST['_wcpr_goal_revenue'] ) );
			update_post_meta( $product_id, '_wcpr_goal_revenue', self::normalize_decimal_field( $goal_revenue_raw ) );
		}

		if ( array_key_exists( '_wcpr_deposit_amount', $_POST ) ) {
			$deposit_amount_raw = sanitize_text_field( wp_unslash( (string) $_POST['_wcpr_deposit_amount'] ) );
			$deposit_type = array_key_exists( '_wcpr_deposit_type', $_POST )
				? sanitize_key( wp_unslash( (string) $_POST['_wcpr_deposit_type'] ) )
				: (string) get_post_meta( $product_id, '_wcpr_deposit_type', true );
			update_post_meta(
				$product_id,
				'_wcpr_deposit_amount',
				self::normalize_decimal_field(
					$deposit_amount_raw,
					'percentage' === $deposit_type
				)
			);
		}

		// Integer fields — must not be stored as decimals.
		$integer_fields = [
			'_wcpr_goal_quantity'      => [ 'min' => 0 ],
			'_wcpr_retry_max_attempts' => [ 'min' => 1 ],
			'_wcpr_retry_interval_days'=> [ 'min' => 1 ],
		];
		foreach ( $integer_fields as $key => $constraints ) {
			$min = (int) $constraints['min'];

			if ( array_key_exists( $key, $_POST ) ) {
				$value = sanitize_text_field( wp_unslash( (string) $_POST[ $key ] ) );
				if ( '' === $value ) {
					delete_post_meta( $product_id, $key );
					continue;
				}

				$int_value = self::normalize_int_field( $value, $min );
				update_post_meta( $product_id, $key, $int_value );
				continue;
			}

			// Clear stale settings if a hidden field was omitted (e.g. when a hidden field
			// group is not rendered by an admin form variant).
			delete_post_meta( $product_id, $key );
		}

		// Reminder days — stored as a sorted array of ints.
		$allowed_days = [ 1, 3, 7, 14 ];
		$reminder_days = [];
		if ( ! empty( $_POST['_wcpr_reminder_days'] ) && is_array( $_POST['_wcpr_reminder_days'] ) ) {
			$raw_days = wp_unslash( $_POST['_wcpr_reminder_days'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			foreach ( array_map( 'intval', (array) $raw_days ) as $day ) {
				if ( in_array( $day, $allowed_days, true ) ) {
					$reminder_days[] = $day;
				}
			}
		}
		sort( $reminder_days );
		update_post_meta( $product_id, '_wcpr_reminder_days', $reminder_days );

		// Date fields — store as UTC timestamps.
		foreach ( [ '_wcpr_campaign_start', '_wcpr_campaign_end' ] as $key ) {
			if ( ! empty( $_POST[ $key ] ) ) {
				$ts = self::datetime_local_to_timestamp( sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) );
				if ( $ts ) {
					update_post_meta( $product_id, $key, $ts );
				}
			} else {
				delete_post_meta( $product_id, $key );
			}
		}

		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/**
	 * Normalize an amount-like text field before storing it.
	 *
	 * - Non-numeric text becomes 0.
	 * - Negative values are clamped to 0.
	 * - For percentage fields, values above 100 are clamped to 100.
	 *
	 * @param string $value      Raw input value.
	 * @param bool   $is_percent Whether this is a percentage amount.
	 */
	private static function normalize_decimal_field( string $value, bool $is_percent = false ): float {
		$value = trim( $value );
		if ( '' === $value ) {
			return 0.0;
		}

		$normalized = wc_format_decimal( $value );
		if ( '' === $normalized || ! is_numeric( $normalized ) ) {
			return 0.0;
		}

		$amount = (float) $normalized;
		if ( ! is_finite( $amount ) ) {
			return 0.0;
		}

		$amount = max( 0.0, $amount );
		if ( $is_percent ) {
			$amount = min( 100.0, $amount );
		}

		return $amount;
	}

	/**
	 * Normalize an integer-like text field before storing it.
	 *
	 * - Empty input is handled before calling this method.
	 * - Negative input is clamped to the minimum.
	 *
	 * @param string $value
	 * @param int    $min
	 */
	private static function normalize_int_field( string $value, int $min = 0 ): int {
		$value = trim( $value );
		if ( '' === $value ) {
			return $min;
		}

		return max( $min, (int) $value );
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * Convert a UTC timestamp to a datetime-local input value (Y-m-d\TH:i).
	 */
	private static function timestamp_to_datetime_local( $timestamp ): string {
		if ( ! $timestamp ) {
			return '';
		}
		return wp_date( 'Y-m-d\TH:i', (int) $timestamp );
	}

	/**
	 * Convert a datetime-local string (Y-m-d\TH:i) to a UTC timestamp.
	 * The value is treated as the site's local timezone.
	 */
	private static function datetime_local_to_timestamp( string $value ): int {
		$tz = wp_timezone();
		$dt = DateTime::createFromFormat( 'Y-m-d\TH:i', $value, $tz );
		return $dt ? $dt->getTimestamp() : 0;
	}

	// -------------------------------------------------------------------------
	// Variation fields
	// -------------------------------------------------------------------------

	/**
	 * Renders per-variation fields in the Variations panel.
	 * Defaults to "counts toward goal: yes" so existing variations behave as expected.
	 *
	 * @param int     $loop           Current variation index.
	 * @param array   $variation_data Variation data array.
	 * @param WP_Post $variation      Variation post object.
	 */
	public static function render_variation_fields( int $loop, array $variation_data, WP_Post $variation ): void {
		$product_id   = wp_get_post_parent_id( $variation->ID );
		if ( 'yes' !== get_post_meta( $product_id, '_wcpr_enabled', true ) ) {
			return;
		}

		$variation_id    = $variation->ID;
		$counts_toward   = get_post_meta( $variation_id, '_wcpr_counts_toward_goal', true );
		$counts_toward   = ( '' === $counts_toward || 'yes' === $counts_toward ) ? 'yes' : 'no';
		$name            = 'wcpr_var[' . $loop . '][_wcpr_counts_toward_goal]';

		echo '<div class="wcpr-variation-fields" style="padding:10px 0;border-top:1px solid #eee;">';
		echo '<p class="form-row form-row-full"><strong>' . esc_html__( 'Conditional Preorder', 'woo-conditional-preorders' ) . '</strong></p>';
		echo '<p class="form-row form-row-full">';
		echo '<label>';
		echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="no" />';
		echo '<input type="checkbox" name="' . esc_attr( $name ) . '" value="yes"' . checked( $counts_toward, 'yes', false ) . ' /> ';
		echo esc_html__( 'Counts toward campaign goal', 'woo-conditional-preorders' );
		echo '</label>';
		echo '<br><span class="description">' . esc_html__( 'Sales of this variation count toward the preorder campaign goal. Uncheck for free/add-on variations that should not contribute to the campaign total.', 'woo-conditional-preorders' ) . '</span>';
		echo '</p>';
		echo '</div>';
	}

	/**
	 * Saves per-variation conditional preorder meta.
	 *
	 * @param int $variation_id
	 * @param int $loop
	 */
	public static function save_variation_meta( int $variation_id, int $loop ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		if ( ! isset( $_POST['wcpr_var'][ $loop ] ) ) {
			return;
		}

		$data = wp_unslash( $_POST['wcpr_var'][ $loop ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		if ( isset( $data['_wcpr_counts_toward_goal'] ) ) {
			$val = sanitize_text_field( $data['_wcpr_counts_toward_goal'] );
			update_post_meta( $variation_id, '_wcpr_counts_toward_goal', 'yes' === $val ? 'yes' : 'no' );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}
}
