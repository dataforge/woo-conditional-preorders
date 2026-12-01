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
		// After all product meta is saved: start an enabled draft campaign, and
		// re-check the goal (an admin may have lowered it below current progress).
		add_action( 'woocommerce_process_product_meta', [ __CLASS__, 'maybe_start_campaign' ], 98 );
		add_action( 'woocommerce_process_product_meta', [ __CLASS__, 'recheck_goal' ], 99 );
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
			// File time, not just the plugin version, so a changed stylesheet is never served from browser cache.
			WCPR_VERSION . '.' . (int) @filemtime( WCPR_PLUGIN_DIR . 'assets/css/admin.css' )
		);
		wp_enqueue_script(
			'wcpr-admin-product',
			WCPR_PLUGIN_URL . 'assets/js/admin-product.js',
			[ 'jquery' ],
			WCPR_VERSION . '.' . (int) @filemtime( WCPR_PLUGIN_DIR . 'assets/js/admin-product.js' ),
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

			if ( 'yes' === get_post_meta( $product_id, '_wcpr_enabled', true )
				&& WCPR_Campaign_Manager::STATE_DRAFT === WCPR_Campaign_Manager::get_campaign_state( $product_id ) ) {
				$start_errors = get_transient( 'wcpr_start_errors_' . $product_id );
				echo '<div class="options_group"><p class="form-field" style="background:#fcf9e8;border-left:4px solid #dba617;padding:10px 12px;margin:10px 12px;">';
				echo '<strong>' . esc_html__( 'Not taking reservations yet.', 'woo-conditional-preorders' ) . '</strong> ';
				if ( is_array( $start_errors ) && $start_errors ) {
					esc_html_e( 'The campaign could not start:', 'woo-conditional-preorders' );
					echo '<br>&bull; ' . implode( '<br>&bull; ', array_map( 'esc_html', $start_errors ) ) . '<br>';
					esc_html_e( 'Fix this and update the product to start it.', 'woo-conditional-preorders' );
				} else {
					esc_html_e( 'Update the product to start the campaign.', 'woo-conditional-preorders' );
				}
				echo '</p></div>';
			} elseif ( 'yes' === get_post_meta( $product_id, '_wcpr_enabled', true )
				&& in_array( WCPR_Campaign_Manager::get_campaign_state( $product_id ), [ WCPR_Campaign_Manager::STATE_FAILED, WCPR_Campaign_Manager::STATE_CANCELLED, WCPR_Campaign_Manager::STATE_GOAL_MET, WCPR_Campaign_Manager::STATE_CHARGING, WCPR_Campaign_Manager::STATE_FUNDED, WCPR_Campaign_Manager::STATE_COMPLETED ], true ) ) {
				$wcpr_state = WCPR_Campaign_Manager::get_campaign_state( $product_id );
				echo '<div class="options_group"><p class="form-field" style="background:#f6f7f7;border-left:4px solid #8c8f94;padding:10px 12px;margin:10px 12px;">';
				if ( WCPR_Campaign_Manager::STATE_CANCELLED === $wcpr_state && get_post_meta( $product_id, '_wcpr_held_for_review', true ) ) {
					esc_html_e( 'The deadline passed without reaching the goal and the reservations are held for your review (nothing was charged or cancelled automatically). Manage them under WooCommerce → Woo Conditional Preorders. New orders are paid at checkout as normal purchases.', 'woo-conditional-preorders' );
				} elseif ( in_array( $wcpr_state, [ WCPR_Campaign_Manager::STATE_FAILED, WCPR_Campaign_Manager::STATE_CANCELLED ], true ) ) {
					esc_html_e( 'This campaign has ended without reaching its goal. Saving does not restart it; the product now sells normally (paid at checkout).', 'woo-conditional-preorders' );
				} else {
					esc_html_e( 'This campaign reached its goal. New orders are paid at checkout as normal purchases.', 'woo-conditional-preorders' );
				}
				echo '</p></div>';
			} elseif ( 'yes' === get_post_meta( $product_id, '_wcpr_enabled', true )
				&& WCPR_Campaign_Manager::STATE_ACTIVE === WCPR_Campaign_Manager::get_campaign_state( $product_id )
				&& ! WCPR_Campaign_Manager::is_active( $product_id )
				&& (int) get_post_meta( $product_id, '_wcpr_campaign_start', true ) > time() ) {
				echo '<div class="options_group"><p class="form-field" style="background:#f0f6fc;border-left:4px solid #72aee6;padding:10px 12px;margin:10px 12px;">';
				printf(
					/* translators: %s: start date/time */
					esc_html__( 'Campaign scheduled: reservations open on %s.', 'woo-conditional-preorders' ),
					esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) get_post_meta( $product_id, '_wcpr_campaign_start', true ) ) )
				);
				echo '</p></div>';
			}
			?>
			<div class="options_group">
				<?php
				woocommerce_wp_checkbox( [
					'id'          => '_wcpr_enabled',
					'label'       => __( 'Enable Conditional Preorder', 'woo-conditional-preorders' ),
					'description' => __( 'Turn this product into a conditional preorder campaign. Saving with this ticked starts the campaign if it has not started yet: from the start date, or right away if that is blank. Until it opens, the product cannot be bought.', 'woo-conditional-preorders' ),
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
					<span class="description"><?php esc_html_e( 'Optional. Reservations open at this time; leave blank to open as soon as you save.', 'woo-conditional-preorders' ); ?></span>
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
					<span class="description"><?php esc_html_e( 'Optional deadline for reaching the goal. Leave blank to stay open until the goal is reached (or you cancel the campaign); deadline reminders and automatic cancellation need a deadline.', 'woo-conditional-preorders' ); ?></span>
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
					'id'          => '_wcpr_progress_alerts',
					'label'       => __( 'Almost-there emails at (% of goal)', 'woo-conditional-preorders' ),
					'description' => __( 'Email everyone who has reserved when the campaign reaches these percentages of its goal, as a heads-up that they will be charged once it is met (e.g. "90, 95"). Each goes out once. Leave blank for none. A "goal reached" email always goes out when the goal is met.', 'woo-conditional-preorders' ),
					'placeholder' => '90, 95',
					'value'       => metadata_exists( 'post', $product_id, '_wcpr_progress_alerts' ) ? get_post_meta( $product_id, '_wcpr_progress_alerts', true ) : '90, 95',
				] );

				woocommerce_wp_text_input( [
					'id'          => '_wcpr_goal_unit_label',
					'label'       => __( 'Goal Unit Label', 'woo-conditional-preorders' ),
					'description' => __( 'Plural word customers see next to the progress numbers, e.g. "Blu-rays" or "tickets" ("32 of 50 Blu-rays"). Leave blank for "preorders".', 'woo-conditional-preorders' ),
					'desc_tip'    => true,
					'placeholder' => __( 'preorders', 'woo-conditional-preorders' ),
					'value'       => get_post_meta( $product_id, '_wcpr_goal_unit_label', true ),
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
					'label'       => __( 'Charge Trigger', 'woo-conditional-preorders' ),
					'options'     => [
						'manual' => __( 'Manual', 'woo-conditional-preorders' ),
						'auto'   => __( 'Automatic', 'woo-conditional-preorders' ),
					],
					'description' => __( 'Manual: nobody is charged until you click Charge Campaign Orders under WooCommerce → Woo Conditional Preorders. Automatic: everyone is charged as soon as the goal is met.', 'woo-conditional-preorders' ),
					'value'   => get_post_meta( $product_id, '_wcpr_charge_trigger', true ) ?: 'manual',
				] );

				woocommerce_wp_select( [
					'id'      => '_wcpr_deadline_behavior',
					'label'       => __( 'Deadline Behavior', 'woo-conditional-preorders' ),
					'options'     => [
						'cancel'  => __( 'Cancel reservations', 'woo-conditional-preorders' ),
						'pending' => __( 'Keep open for my review', 'woo-conditional-preorders' ),
					],
					'description' => __( 'What happens if the deadline passes before the goal is met. Cancel reservations: every reservation is cancelled, nobody is charged and any deposits are refunded. Keep open for my review: nothing is cancelled or charged automatically; you decide. Not used when the campaign has no end date.', 'woo-conditional-preorders' ),
					'value'   => get_post_meta( $product_id, '_wcpr_deadline_behavior', true ) ?: 'cancel',
				] );
				?>
			</div>

			<div class="options_group wcpr-reminders">
				<?php
				woocommerce_wp_checkbox( [
					'id'          => '_wcpr_reminder_enabled',
					'label'       => __( 'Enable Deadline Reminders', 'woo-conditional-preorders' ),
					'description' => __( 'Send reminder emails to customers with active reservations before the deadline (only for campaigns with an end date).', 'woo-conditional-preorders' ),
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
					<?php
					$wcpr_default_terms = class_exists( 'WCPR_Cart_Checkout' )
						? WCPR_Cart_Checkout::get_default_terms_template( $product_id )
						: '';
					?>
					<textarea
						id="_wcpr_terms_text"
						name="_wcpr_terms_text"
						rows="4"
						style="width:100%;"
						placeholder="<?php echo esc_attr( $wcpr_default_terms ); ?>"
					><?php echo esc_textarea( get_post_meta( $product_id, '_wcpr_terms_text', true ) ); ?></textarea>
					<span class="description" style="display:block;clear:both;margin-top:6px;">
						<?php esc_html_e( 'The checkbox customers must tick at checkout. Leave blank to use the default shown, which switches automatically to match the deposit, deadline and deadline behavior. To write your own, you can use these placeholders:', 'woo-conditional-preorders' ); ?>
						<br><code>{amount}</code> &mdash; <?php esc_html_e( 'the full order total (including any shipping, tax and fees)', 'woo-conditional-preorders' ); ?>
						<br><code>{deposit}</code> &mdash; <?php esc_html_e( 'what is charged today at checkout (deposit mode only; otherwise zero)', 'woo-conditional-preorders' ); ?>
						<br><code>{balance}</code> &mdash; <?php esc_html_e( 'what is charged when the goal is met: the total minus any deposit (equals {amount} without a deposit)', 'woo-conditional-preorders' ); ?>
						<br><code>{goal}</code> &mdash; <?php esc_html_e( 'the goal, e.g. "15 Blu-rays"', 'woo-conditional-preorders' ); ?>
						<br><code>{deadline}</code> &mdash; <?php esc_html_e( 'the end date', 'woo-conditional-preorders' ); ?>
						<br><code>{store_name}</code> &mdash; <?php esc_html_e( 'your store name', 'woo-conditional-preorders' ); ?>
					</span>
				</p>
			</div>
		</div>
		<?php
	}

	/**
	 * Saving the product with "Enable" ticked starts a draft campaign (from its
	 * start date, or right away if that is blank) — no separate Activate step.
	 * Problems are stored for the product panel to show; the campaign stays draft.
	 */
	public static function maybe_start_campaign( int $product_id ): void {
		$errors_key = 'wcpr_start_errors_' . $product_id;
		if ( 'yes' !== get_post_meta( $product_id, '_wcpr_enabled', true )
			|| WCPR_Campaign_Manager::STATE_DRAFT !== WCPR_Campaign_Manager::get_campaign_state( $product_id ) ) {
			delete_transient( $errors_key );
			return;
		}
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			set_transient( $errors_key, [ __( 'Only a store manager can start a campaign.', 'woo-conditional-preorders' ) ], HOUR_IN_SECONDS );
			return;
		}
		$errors = WCPR_Campaign_Manager::activation_errors( $product_id );
		if ( $errors ) {
			set_transient( $errors_key, $errors, HOUR_IN_SECONDS );
			return;
		}
		delete_transient( $errors_key );
		WCPR_Campaign_Manager::set_campaign_state( $product_id, WCPR_Campaign_Manager::STATE_ACTIVE );
	}

	public static function recheck_goal( int $product_id ): void {
		// Settings (e.g. which variations count) may have changed: don't use cached progress.
		delete_transient( 'wcpr_campaign_progress_' . $product_id );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by WooCommerce before this hook.
		if ( isset( $_POST['_wcpr_progress_alerts'] ) ) {
			// After all fields (incl. the goal) are saved: thresholds a running campaign
			// has already passed are marked done, so editing never sends old alerts.
			WCPR_Campaign_Manager::mark_passed_progress_alerts( $product_id );
		}
		WCPR_Campaign_Manager::check_goal_reached( $product_id, 'settings saved' );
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
			'_wcpr_goal_unit_label',
		];
		foreach ( $text_fields as $key ) {
			if ( isset( $_POST[ $key ] ) ) {
				update_post_meta( $product_id, $key, sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) );
			}
		}

		if ( isset( $_POST['_wcpr_progress_alerts'] ) ) {
			update_post_meta( $product_id, '_wcpr_progress_alerts', implode( ', ', WCPR_Campaign_Manager::parse_progress_thresholds( sanitize_text_field( wp_unslash( $_POST['_wcpr_progress_alerts'] ) ) ) ) );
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
