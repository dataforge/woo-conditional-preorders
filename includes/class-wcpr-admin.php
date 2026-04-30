<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin dashboard: WooCommerce → Conditional Preorders.
 * Also handles order-level actions for individual preorder orders.
 */
class WCPR_Admin {

	public static function init(): void {
		add_action( 'admin_menu', [ __CLASS__, 'register_menu' ] );
		add_action( 'admin_post_wcpr_charge_campaign', [ __CLASS__, 'handle_charge_campaign' ] );
		add_action( 'admin_post_wcpr_cancel_campaign', [ __CLASS__, 'handle_cancel_campaign' ] );
		add_action( 'admin_post_wcpr_activate_campaign', [ __CLASS__, 'handle_activate_campaign' ] );
		add_action( 'admin_notices', [ __CLASS__, 'render_admin_notices' ] );

		// Order-level actions.
		add_filter( 'woocommerce_order_actions', [ __CLASS__, 'add_order_actions' ] );
		add_action( 'woocommerce_order_action_wcpr_retry_charge', [ __CLASS__, 'action_retry_charge' ] );
		add_action( 'woocommerce_order_action_wcpr_cancel_reservation', [ __CLASS__, 'action_cancel_reservation' ] );
		add_action( 'woocommerce_order_action_wcpr_send_payment_update_email', [ __CLASS__, 'action_send_payment_update_email' ] );
	}

	// -------------------------------------------------------------------------
	// Menu
	// -------------------------------------------------------------------------

	public static function register_menu(): void {
		add_submenu_page(
			'woocommerce',
			__( 'Conditional Preorders', 'woo-conditional-preorders' ),
			__( 'Conditional Preorders', 'woo-conditional-preorders' ),
			'manage_woocommerce',
			'wcpr-campaigns',
			[ __CLASS__, 'render_campaigns_page' ]
		);
	}

	// -------------------------------------------------------------------------
	// Campaigns list page
	// -------------------------------------------------------------------------

	public static function render_campaigns_page(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'woo-conditional-preorders' ) );
		}

		$campaign_id = isset( $_GET['campaign'] ) ? absint( $_GET['campaign'] ) : 0;

		if ( $campaign_id ) {
			self::render_campaign_detail( $campaign_id );
			return;
		}

		$campaigns = self::get_all_campaigns();
		?>
		<div class="wrap wcpr-admin-wrap">
			<h1><?php esc_html_e( 'Conditional Preorders', 'woo-conditional-preorders' ); ?></h1>

			<?php if ( empty( $campaigns ) ) : ?>
				<p><?php esc_html_e( 'No conditional preorder campaigns found. Enable the Conditional Preorder setting on a product to create one.', 'woo-conditional-preorders' ); ?></p>
			<?php else : ?>
				<table class="wp-list-table widefat fixed striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Campaign / Product', 'woo-conditional-preorders' ); ?></th>
							<th><?php esc_html_e( 'Status', 'woo-conditional-preorders' ); ?></th>
							<th><?php esc_html_e( 'Goal', 'woo-conditional-preorders' ); ?></th>
							<th><?php esc_html_e( 'Reserved', 'woo-conditional-preorders' ); ?></th>
							<th><?php esc_html_e( 'Revenue', 'woo-conditional-preorders' ); ?></th>
							<th><?php esc_html_e( 'Deadline', 'woo-conditional-preorders' ); ?></th>
							<th><?php esc_html_e( 'Charge Mode', 'woo-conditional-preorders' ); ?></th>
							<th><?php esc_html_e( 'Actions', 'woo-conditional-preorders' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $campaigns as $campaign ) : ?>
							<?php self::render_campaign_row( $campaign ); ?>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function render_campaign_row( array $c ): void {
		$progress   = WCPR_Campaign_Manager::get_progress( $c['product_id'] );
		$detail_url = admin_url( 'admin.php?page=wcpr-campaigns&campaign=' . $c['product_id'] );

		$charge_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=wcpr_charge_campaign&product_id=' . $c['product_id'] ),
			'wcpr_charge_campaign_' . $c['product_id']
		);
		$cancel_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=wcpr_cancel_campaign&product_id=' . $c['product_id'] ),
			'wcpr_cancel_campaign_' . $c['product_id']
		);
		$activate_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=wcpr_activate_campaign&product_id=' . $c['product_id'] ),
			'wcpr_activate_campaign_' . $c['product_id']
		);

		$state        = WCPR_Campaign_Manager::get_campaign_state( $c['product_id'] );
		$state_labels = self::get_state_labels();
		$state_label  = $state_labels[ $state ] ?? esc_html( $state );
		?>
		<tr>
			<td>
				<a href="<?php echo esc_url( $detail_url ); ?>">
					<?php echo esc_html( $c['name'] ); ?>
				</a>
				<br>
				<small>
					<a href="<?php echo esc_url( get_edit_post_link( $c['product_id'] ) ); ?>">
						<?php
						/* translators: %d: product ID */
						printf( esc_html__( 'Product #%d', 'woo-conditional-preorders' ), $c['product_id'] );
						?>
					</a>
				</small>
			</td>
			<td><?php echo esc_html( $state_label ); ?></td>
			<td>
				<?php
				$goal_type = get_post_meta( $c['product_id'], '_wcpr_goal_type', true );
				if ( 'revenue' === $goal_type ) {
					echo wp_kses_post( wc_price( WCPR_Campaign_Manager::get_goal_revenue( $c['product_id'] ) ) );
				} else {
					echo esc_html( number_format_i18n( WCPR_Campaign_Manager::get_goal_quantity( $c['product_id'] ) ) );
					echo ' ' . esc_html__( 'reservations', 'woo-conditional-preorders' );
				}
				?>
			</td>
			<td><?php echo esc_html( number_format_i18n( $progress['quantity'] ) ); ?></td>
			<td><?php echo wp_kses_post( wc_price( $progress['revenue'] ) ); ?></td>
			<td>
				<?php
				$deadline = WCPR_Campaign_Manager::get_deadline( $c['product_id'] );
				echo $deadline ? esc_html( date_i18n( get_option( 'date_format' ), $deadline ) ) : '—';
				?>
			</td>
			<td>
				<?php
				$mode = get_post_meta( $c['product_id'], '_wcpr_charge_mode', true );
				echo 'deposit' === $mode
					? esc_html__( 'Deposit', 'woo-conditional-preorders' )
					: esc_html__( 'Save & charge later', 'woo-conditional-preorders' );
				?>
			</td>
			<td>
				<a href="<?php echo esc_url( $detail_url ); ?>">
					<?php esc_html_e( 'View', 'woo-conditional-preorders' ); ?>
				</a>
				<?php if ( in_array( $state, [ 'draft' ], true ) ) : ?>
					&nbsp;|&nbsp;
					<a href="<?php echo esc_url( $activate_url ); ?>">
						<?php esc_html_e( 'Activate', 'woo-conditional-preorders' ); ?>
					</a>
				<?php endif; ?>
				<?php if ( in_array( $state, [ 'goal_met', 'active' ], true ) ) : ?>
					&nbsp;|&nbsp;
					<a href="<?php echo esc_url( $charge_url ); ?>"
					   onclick="return confirm('<?php esc_attr_e( 'Charge all reserved orders now? This cannot be undone.', 'woo-conditional-preorders' ); ?>')">
						<?php esc_html_e( 'Charge Campaign Orders', 'woo-conditional-preorders' ); ?>
					</a>
				<?php endif; ?>
				<?php if ( in_array( $state, [ 'active', 'goal_met', 'draft' ], true ) ) : ?>
					&nbsp;|&nbsp;
					<a href="<?php echo esc_url( $cancel_url ); ?>"
					   style="color:red;"
					   onclick="return confirm('<?php esc_attr_e( 'Cancel this campaign and all reserved orders? This cannot be undone.', 'woo-conditional-preorders' ); ?>')">
						<?php esc_html_e( 'Cancel Campaign', 'woo-conditional-preorders' ); ?>
					</a>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	// -------------------------------------------------------------------------
	// Campaign detail page
	// -------------------------------------------------------------------------

	private static function render_campaign_detail( int $product_id ): void {
		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			echo '<div class="wrap"><p>' . esc_html__( 'Product not found.', 'woo-conditional-preorders' ) . '</p></div>';
			return;
		}

		$progress = WCPR_Campaign_Manager::get_progress( $product_id );
		$orders   = WCPR_Campaign_Manager::get_reserved_orders( $product_id );
		$state    = WCPR_Campaign_Manager::get_campaign_state( $product_id );
		$labels   = self::get_state_labels();

		$charge_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=wcpr_charge_campaign&product_id=' . $product_id . '&redirect=detail' ),
			'wcpr_charge_campaign_' . $product_id
		);
		$cancel_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=wcpr_cancel_campaign&product_id=' . $product_id . '&redirect=detail' ),
			'wcpr_cancel_campaign_' . $product_id
		);
		$back_url = admin_url( 'admin.php?page=wcpr-campaigns' );
		?>
		<div class="wrap wcpr-admin-wrap">
			<h1>
				<a href="<?php echo esc_url( $back_url ); ?>">&larr;</a>
				<?php echo esc_html( WCPR_Campaign_Manager::get_campaign_name( $product_id ) ); ?>
			</h1>

			<table class="widefat" style="width:auto;margin-bottom:20px;">
				<tr>
					<th><?php esc_html_e( 'Status', 'woo-conditional-preorders' ); ?></th>
					<td><?php echo esc_html( $labels[ $state ] ?? $state ); ?></td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Goal', 'woo-conditional-preorders' ); ?></th>
					<td>
						<?php
						$goal_type = get_post_meta( $product_id, '_wcpr_goal_type', true );
						if ( 'revenue' === $goal_type ) {
							echo wp_kses_post( wc_price( WCPR_Campaign_Manager::get_goal_revenue( $product_id ) ) );
						} else {
							echo esc_html( number_format_i18n( WCPR_Campaign_Manager::get_goal_quantity( $product_id ) ) );
							echo ' ' . esc_html__( 'reservations', 'woo-conditional-preorders' );
						}
						?>
					</td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Progress', 'woo-conditional-preorders' ); ?></th>
					<td>
						<?php
						printf(
							/* translators: 1: reserved count, 2: goal count */
							esc_html__( '%1$s / %2$s reservations', 'woo-conditional-preorders' ),
							number_format_i18n( $progress['quantity'] ),
							number_format_i18n( WCPR_Campaign_Manager::get_goal_quantity( $product_id ) )
						);
						?>
						(<?php echo esc_html( number_format_i18n( WCPR_Campaign_Manager::get_progress_percent( $product_id ), 1 ) ); ?>%)
					</td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Reserved Revenue', 'woo-conditional-preorders' ); ?></th>
					<td><?php echo wp_kses_post( wc_price( $progress['revenue'] ) ); ?></td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Deadline', 'woo-conditional-preorders' ); ?></th>
					<td>
						<?php
						$deadline = WCPR_Campaign_Manager::get_deadline( $product_id );
						echo $deadline ? esc_html( date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $deadline ) ) : '—';
						?>
					</td>
				</tr>
			</table>

			<?php if ( in_array( $state, [ 'goal_met', 'active' ], true ) ) : ?>
				<p>
					<a href="<?php echo esc_url( $charge_url ); ?>"
					   class="button button-primary"
					   onclick="return confirm('<?php esc_attr_e( 'Charge all reserved orders now? This cannot be undone.', 'woo-conditional-preorders' ); ?>')">
						<?php esc_html_e( 'Charge Campaign Orders', 'woo-conditional-preorders' ); ?>
					</a>
					&nbsp;
					<a href="<?php echo esc_url( $cancel_url ); ?>"
					   class="button"
					   style="color:red;"
					   onclick="return confirm('<?php esc_attr_e( 'Cancel this campaign and all reserved orders? This cannot be undone.', 'woo-conditional-preorders' ); ?>')">
						<?php esc_html_e( 'Cancel Campaign', 'woo-conditional-preorders' ); ?>
					</a>
				</p>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Reserved Orders', 'woo-conditional-preorders' ); ?></h2>

			<?php if ( empty( $orders ) ) : ?>
				<p><?php esc_html_e( 'No reservations yet.', 'woo-conditional-preorders' ); ?></p>
			<?php else : ?>
				<table class="wp-list-table widefat fixed striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Order', 'woo-conditional-preorders' ); ?></th>
							<th><?php esc_html_e( 'Customer', 'woo-conditional-preorders' ); ?></th>
							<th><?php esc_html_e( 'Quantity', 'woo-conditional-preorders' ); ?></th>
							<th><?php esc_html_e( 'Amount', 'woo-conditional-preorders' ); ?></th>
							<th><?php esc_html_e( 'Status', 'woo-conditional-preorders' ); ?></th>
							<th><?php esc_html_e( 'Payment Verified', 'woo-conditional-preorders' ); ?></th>
							<th><?php esc_html_e( 'Date', 'woo-conditional-preorders' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $orders as $order ) : ?>
							<tr>
								<td>
									<a href="<?php echo esc_url( $order->get_edit_order_url() ); ?>">
										<?php echo esc_html( '#' . $order->get_id() ); ?>
									</a>
								</td>
								<td><?php echo esc_html( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ); ?></td>
								<td><?php echo esc_html( $order->get_meta( '_wcpr_reserved_quantity' ) ?: '1' ); ?></td>
								<td><?php echo wp_kses_post( wc_price( (float) $order->get_meta( '_wcpr_reserved_amount' ) ) ); ?></td>
								<td><?php echo esc_html( wc_get_order_status_name( $order->get_status() ) ); ?></td>
								<td>
									<?php
									echo 'verified' === $order->get_meta( '_wcpr_verification_status' )
										? esc_html__( 'Yes', 'woo-conditional-preorders' )
										: esc_html__( 'No', 'woo-conditional-preorders' );
									?>
								</td>
								<td><?php echo esc_html( $order->get_date_created() ? $order->get_date_created()->date_i18n( get_option( 'date_format' ) ) : '' ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	// -------------------------------------------------------------------------
	// Admin-post handlers
	// -------------------------------------------------------------------------

	public static function handle_charge_campaign(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'woo-conditional-preorders' ) );
		}

		$product_id = absint( $_GET['product_id'] ?? 0 );
		check_admin_referer( 'wcpr_charge_campaign_' . $product_id );

		$result = WCPR_Payment_Manager::charge_campaign( $product_id );

		$redirect = isset( $_GET['redirect'] ) && 'detail' === $_GET['redirect']
			? admin_url( 'admin.php?page=wcpr-campaigns&campaign=' . $product_id )
			: admin_url( 'admin.php?page=wcpr-campaigns' );

		wp_safe_redirect( add_query_arg(
			[
				'wcpr_notice' => 'charge_complete',
				'success'     => $result['success'],
				'failed'      => $result['failed'],
			],
			$redirect
		) );
		exit;
	}

	public static function handle_cancel_campaign(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'woo-conditional-preorders' ) );
		}

		$product_id = absint( $_GET['product_id'] ?? 0 );
		check_admin_referer( 'wcpr_cancel_campaign_' . $product_id );

		WCPR_Campaign_Manager::set_campaign_state( $product_id, WCPR_Campaign_Manager::STATE_CANCELLED );

		// Cancel all reserved orders.
		$orders = WCPR_Campaign_Manager::get_reserved_orders( $product_id );
		foreach ( $orders as $order ) {
			if ( in_array( $order->get_status(), [ 'wcpr-reserved', 'wcpr-goal-met' ], true ) ) {
				$order->set_status( 'wcpr-cancelled' );
				$order->add_order_note( __( 'Preorder campaign cancelled by admin. Reservation cancelled.', 'woo-conditional-preorders' ) );
				$order->save();
				do_action( 'wcpr_reservation_cancelled_admin', $order, $product_id );
			}
		}

		do_action( 'wcpr_campaign_cancelled_admin', $product_id );

		$redirect = isset( $_GET['redirect'] ) && 'detail' === $_GET['redirect']
			? admin_url( 'admin.php?page=wcpr-campaigns&campaign=' . $product_id )
			: admin_url( 'admin.php?page=wcpr-campaigns' );

		wp_safe_redirect( add_query_arg( 'wcpr_notice', 'campaign_cancelled', $redirect ) );
		exit;
	}

	public static function handle_activate_campaign(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'woo-conditional-preorders' ) );
		}

		$product_id = absint( $_GET['product_id'] ?? 0 );
		check_admin_referer( 'wcpr_activate_campaign_' . $product_id );

		WCPR_Campaign_Manager::set_campaign_state( $product_id, WCPR_Campaign_Manager::STATE_ACTIVE );

		wp_safe_redirect( add_query_arg( 'wcpr_notice', 'campaign_activated', admin_url( 'admin.php?page=wcpr-campaigns' ) ) );
		exit;
	}

	// -------------------------------------------------------------------------
	// Admin notices
	// -------------------------------------------------------------------------

	public static function render_admin_notices(): void {
		if ( ! isset( $_GET['wcpr_notice'] ) ) {
			return;
		}

		$notice = sanitize_key( $_GET['wcpr_notice'] );

		switch ( $notice ) {
			case 'charge_complete':
				$success = absint( $_GET['success'] ?? 0 );
				$failed  = absint( $_GET['failed'] ?? 0 );
				printf(
					'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
					esc_html( sprintf(
						/* translators: 1: success count 2: failed count */
						__( 'Campaign charge complete. %1$d successful, %2$d failed.', 'woo-conditional-preorders' ),
						$success,
						$failed
					) )
				);
				break;

			case 'campaign_cancelled':
				echo '<div class="notice notice-warning is-dismissible"><p>' .
					esc_html__( 'Campaign cancelled and all reservations have been cancelled.', 'woo-conditional-preorders' ) .
					'</p></div>';
				break;

			case 'campaign_activated':
				echo '<div class="notice notice-success is-dismissible"><p>' .
					esc_html__( 'Campaign activated.', 'woo-conditional-preorders' ) .
					'</p></div>';
				break;
		}
	}

	// -------------------------------------------------------------------------
	// Order-level actions
	// -------------------------------------------------------------------------

	public static function add_order_actions( array $actions ): array {
		global $post;
		$order = wc_get_order( $post->ID ?? 0 );
		if ( ! $order ) {
			return $actions;
		}

		$product_id = (int) $order->get_meta( '_wcpr_campaign_product_id' );
		if ( ! $product_id ) {
			return $actions;
		}

		$status = $order->get_status();

		if ( 'wcpr-charge-failed' === $status ) {
			$actions['wcpr_retry_charge'] = __( 'Retry Conditional Preorder Charge', 'woo-conditional-preorders' );
		}

		if ( in_array( $status, [ 'wcpr-reserved', 'wcpr-goal-met', 'wcpr-charge-pending' ], true ) ) {
			$actions['wcpr_cancel_reservation'] = __( 'Cancel Conditional Preorder Reservation', 'woo-conditional-preorders' );
		}

		if ( 'wcpr-charge-failed' === $status ) {
			$actions['wcpr_send_payment_update_email'] = __( 'Send Payment Update Email', 'woo-conditional-preorders' );
		}

		return $actions;
	}

	public static function action_retry_charge( WC_Order $order ): void {
		WCPR_Payment_Manager::charge_order( $order );
	}

	public static function action_cancel_reservation( WC_Order $order ): void {
		$order->set_status( 'wcpr-cancelled' );
		$order->add_order_note( __( 'Reservation manually cancelled by admin.', 'woo-conditional-preorders' ) );
		$order->save();
	}

	public static function action_send_payment_update_email( WC_Order $order ): void {
		do_action( 'wcpr_send_payment_failed_email', $order );
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	private static function get_all_campaigns(): array {
		$products = get_posts( [
			'post_type'      => 'product',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'meta_query'     => [
				[
					'key'   => '_wcpr_enabled',
					'value' => 'yes',
				],
			],
		] );

		$campaigns = [];
		foreach ( $products as $product_id ) {
			$campaigns[] = [
				'product_id' => (int) $product_id,
				'name'       => WCPR_Campaign_Manager::get_campaign_name( (int) $product_id ),
			];
		}

		return $campaigns;
	}

	private static function get_state_labels(): array {
		return [
			WCPR_Campaign_Manager::STATE_DRAFT     => __( 'Draft', 'woo-conditional-preorders' ),
			WCPR_Campaign_Manager::STATE_ACTIVE    => __( 'Active', 'woo-conditional-preorders' ),
			WCPR_Campaign_Manager::STATE_GOAL_MET  => __( 'Goal Met', 'woo-conditional-preorders' ),
			WCPR_Campaign_Manager::STATE_CHARGING  => __( 'Charging', 'woo-conditional-preorders' ),
			WCPR_Campaign_Manager::STATE_FUNDED    => __( 'Funded', 'woo-conditional-preorders' ),
			WCPR_Campaign_Manager::STATE_FAILED    => __( 'Failed', 'woo-conditional-preorders' ),
			WCPR_Campaign_Manager::STATE_CANCELLED => __( 'Cancelled', 'woo-conditional-preorders' ),
			WCPR_Campaign_Manager::STATE_COMPLETED => __( 'Completed', 'woo-conditional-preorders' ),
		];
	}
}
