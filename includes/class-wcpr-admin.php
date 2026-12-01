<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin dashboard: WooCommerce → Conditional Preorders.
 * Also handles order-level actions for individual preorder orders.
 */
class WCPR_Admin {
	private const CSV_FORMULA_PREFIXES = [ '=', '+', '-', '@' ];

	public static function init(): void {
		add_action( 'admin_menu', [ __CLASS__, 'register_menu' ] );
		add_action( 'admin_post_wcpr_charge_campaign', [ __CLASS__, 'handle_charge_campaign' ] );
		add_action( 'admin_post_wcpr_cancel_campaign', [ __CLASS__, 'handle_cancel_campaign' ] );
		add_action( 'admin_post_wcpr_activate_campaign', [ __CLASS__, 'handle_activate_campaign' ] );
		add_action( 'admin_post_wcpr_export_csv', [ __CLASS__, 'handle_export_csv' ] );
		add_action( 'admin_post_wcpr_save_settings', [ __CLASS__, 'handle_save_settings' ] );
		add_action( 'admin_notices', [ __CLASS__, 'render_admin_notices' ] );

		// Order-level actions. Accepts 2 args: $actions array and $order object (HPOS-safe).
		add_filter( 'woocommerce_order_actions', [ __CLASS__, 'add_order_actions' ], 10, 2 );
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
			__( 'Woo Conditional Preorders', 'woo-conditional-preorders' ),
			__( 'Woo Conditional Preorders', 'woo-conditional-preorders' ),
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

		$campaign_id = isset( $_GET['campaign'] ) ? absint( wp_unslash( $_GET['campaign'] ) ) : 0;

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

			<hr style="margin-top:30px;">
			<h2><?php esc_html_e( 'Plugin Settings', 'woo-conditional-preorders' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="wcpr_save_settings">
				<?php wp_nonce_field( 'wcpr_save_settings' ); ?>
				<table class="form-table">
					<tr>
						<th scope="row">
							<label for="wcpr_remove_data_on_uninstall">
								<?php esc_html_e( 'Remove data on uninstall', 'woo-conditional-preorders' ); ?>
							</label>
						</th>
						<td>
							<input
								type="checkbox"
								id="wcpr_remove_data_on_uninstall"
								name="wcpr_remove_data_on_uninstall"
								value="yes"
								<?php checked( 'yes', get_option( '_wcpr_remove_data_on_uninstall', 'no' ) ); ?>
							/>
							<p class="description">
								<?php esc_html_e( 'When this plugin is uninstalled, delete all campaign settings, order meta, and plugin options. This cannot be undone.', 'woo-conditional-preorders' ); ?>
							</p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save Settings', 'woo-conditional-preorders' ) ); ?>
			</form>

			<?php self::render_plugin_updates_card(); ?>
		</div>
		<?php
	}

	private static function render_plugin_updates_card(): void {
		?>
		<div class="card" style="margin-top:2em;">
			<h2><?php esc_html_e( 'Plugin Updates', 'woo-conditional-preorders' ); ?></h2>
			<p>
				<?php esc_html_e( 'Current version:', 'woo-conditional-preorders' ); ?>
				<strong>v<?php echo esc_html( WCPR_VERSION ); ?></strong>
				<?php if ( isset( $_GET['update_check'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
					<?php if ( WCPR_Updater::is_update_available() ) : ?>
						&mdash; <span style="color:#b32d2e;"><?php esc_html_e( 'Update available!', 'woo-conditional-preorders' ); ?></span>
						<a href="<?php echo esc_url( admin_url( 'update-core.php' ) ); ?>"><?php esc_html_e( 'Go to Updates', 'woo-conditional-preorders' ); ?></a>
					<?php else : ?>
						&mdash; <span style="color:#00a32a;"><?php esc_html_e( 'Up to date', 'woo-conditional-preorders' ); ?></span>
					<?php endif; ?>
				<?php endif; ?>
			</p>
			<?php if ( current_user_can( 'update_plugins' ) ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
					<input type="hidden" name="action" value="wcpr_check_updates" />
					<?php wp_nonce_field( 'wcpr_check_updates' ); ?>
					<button type="submit" class="button"><?php esc_html_e( 'Check for Updates', 'woo-conditional-preorders' ); ?></button>
				</form>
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
			<td><?php self::render_goal_html( $c['product_id'] ); ?></td>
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
				$mode = WCPR_Campaign_Manager::get_charge_mode( $c['product_id'] );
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
					<?php if ( in_array( $state, [ 'goal_met', 'charging' ], true ) ) : ?>
					&nbsp;|&nbsp;
					<a href="<?php echo esc_url( $charge_url ); ?>"
					   onclick="return confirm('<?php esc_attr_e( 'Charge all reserved orders now? This cannot be undone.', 'woo-conditional-preorders' ); ?>')">
						<?php esc_html_e( 'Charge Campaign Orders', 'woo-conditional-preorders' ); ?>
					</a>
				<?php endif; ?>
					<?php if ( in_array( $state, [ 'active', 'goal_met', 'charging', 'draft' ], true ) ) : ?>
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
		$activate_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=wcpr_activate_campaign&product_id=' . $product_id . '&redirect=detail' ),
			'wcpr_activate_campaign_' . $product_id
		);
		$export_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=wcpr_export_csv&product_id=' . $product_id ),
			'wcpr_export_csv_' . $product_id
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
					<td><?php self::render_goal_html( $product_id ); ?></td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Progress', 'woo-conditional-preorders' ); ?></th>
					<td><?php self::render_progress_html( $product_id, $progress ); ?></td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Charge Trigger', 'woo-conditional-preorders' ); ?></th>
					<td>
						<?php
						$trigger = WCPR_Campaign_Manager::get_charge_trigger( $product_id );
						echo 'auto' === $trigger
							? esc_html__( 'Auto-charge when goal is met', 'woo-conditional-preorders' )
							: esc_html__( 'Manual admin approval', 'woo-conditional-preorders' );
						?>
					</td>
				</tr>
				<?php if ( 'revenue' !== WCPR_Campaign_Manager::get_goal_type( $product_id ) ) : ?>
				<tr>
					<th><?php esc_html_e( 'Reserved Revenue', 'woo-conditional-preorders' ); ?></th>
					<td><?php echo wp_kses_post( wc_price( $progress['revenue'] ) ); ?></td>
				</tr>
				<?php endif; ?>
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

			<p>
				<?php if ( in_array( $state, [ 'goal_met', 'charging' ], true ) ) : ?>
					<a href="<?php echo esc_url( $charge_url ); ?>"
					   class="button button-primary"
					   onclick="return confirm('<?php esc_attr_e( 'Charge all reserved orders now? This cannot be undone.', 'woo-conditional-preorders' ); ?>')">
						<?php esc_html_e( 'Charge Campaign Orders', 'woo-conditional-preorders' ); ?>
					</a>
				<?php endif; ?>
				<?php if ( in_array( $state, [ 'draft' ], true ) ) : ?>
					<?php if ( in_array( $state, [ 'goal_met', 'charging' ], true ) ) : ?>&nbsp;<?php endif; ?>
					<a href="<?php echo esc_url( $activate_url ); ?>" class="button">
						<?php esc_html_e( 'Activate Campaign', 'woo-conditional-preorders' ); ?>
					</a>
				<?php endif; ?>
					<?php if ( in_array( $state, [ 'active', 'goal_met', 'charging', 'draft' ], true ) ) : ?>
						<?php if ( in_array( $state, [ 'goal_met', 'charging', 'draft' ], true ) ) : ?>&nbsp;<?php endif; ?>
					<a href="<?php echo esc_url( $cancel_url ); ?>"
					   class="button"
					   style="color:red;"
					   onclick="return confirm('<?php esc_attr_e( 'Cancel this campaign and all reserved orders? This cannot be undone.', 'woo-conditional-preorders' ); ?>')">
						<?php esc_html_e( 'Cancel Campaign', 'woo-conditional-preorders' ); ?>
					</a>
					&nbsp;
				<?php endif; ?>
				<a href="<?php echo esc_url( $export_url ); ?>" class="button">
					<?php esc_html_e( 'Export CSV', 'woo-conditional-preorders' ); ?>
				</a>
			</p>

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
								<td>
									<?php
									$reserved_qty = $order->get_meta( '_wcpr_reserved_quantity' );
									echo '' === $reserved_qty ? '' : esc_html( (string) absint( $reserved_qty ) );
									?>
								</td>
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

		$product_id = absint( wp_unslash( $_GET['product_id'] ?? 0 ) );
		if ( ! $product_id ) {
			wp_die( esc_html__( 'Invalid product.', 'woo-conditional-preorders' ) );
		}
		check_admin_referer( 'wcpr_charge_campaign_' . $product_id );

		$redirect_to = 'detail' === sanitize_key( wp_unslash( $_GET['redirect'] ?? '' ) )
			? admin_url( 'admin.php?page=wcpr-campaigns&campaign=' . $product_id )
			: admin_url( 'admin.php?page=wcpr-campaigns' );

		// Dispatch to Action Scheduler so the HTTP request doesn't time out on large campaigns.
		if ( WCPR_Cron::schedule_single_action_if_missing( 'wcpr_as_charge_campaign', [ 'product_id' => $product_id ] ) ) {
			wp_safe_redirect( add_query_arg( [
				'wcpr_notice'       => 'charge_queued',
				'wcpr_notice_nonce' => wp_create_nonce( 'wcpr_notice' ),
			], $redirect_to ) );
			exit;
		}

		// Fallback: if AS is unavailable, charge inline so admins still can proceed.
		$result = WCPR_Payment_Manager::charge_campaign( $product_id );

		wp_safe_redirect( add_query_arg( [
			'wcpr_notice'            => 'charge_complete',
			'wcpr_notice_success'    => (string) (int) $result['success'],
			'wcpr_notice_failed'     => (string) (int) $result['failed'],
			'wcpr_notice_nonce'      => wp_create_nonce( 'wcpr_notice' ),
		], $redirect_to ) );
		exit;
	}

	public static function handle_cancel_campaign(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'woo-conditional-preorders' ) );
		}

		$product_id = absint( wp_unslash( $_GET['product_id'] ?? 0 ) );
		if ( ! $product_id ) {
			wp_die( esc_html__( 'Invalid product.', 'woo-conditional-preorders' ) );
		}
		check_admin_referer( 'wcpr_cancel_campaign_' . $product_id );

		if ( ! WCPR_Campaign_Manager::acquire_charge_lock( $product_id ) ) {
			wp_die( esc_html__( 'This campaign is currently charging orders. Please wait for the charge run to finish before cancelling.', 'woo-conditional-preorders' ) );
		}

		$orders           = [];
		$locked_order_ids = [];

		try {
			// Snapshot IDs first: repairs below move orders out of the queried
			// statuses, which would shift offset paging and skip reservations.
			$order_ids = wc_get_orders( [
				'status'     => [ 'wcpr-reserved', 'wcpr-goal-met', 'wcpr-charging', 'wcpr-charge-fail' ],
				'limit'      => -1,
				'return'     => 'ids',
				'meta_query' => [
					[
						'key'   => '_wcpr_campaign_product_id',
						'value' => $product_id,
					],
				],
			] );

			foreach ( $order_ids as $order_id ) {
				$order_id = (int) $order_id;
				if ( ! WCPR_Payment_Manager::acquire_order_charge_lock( $order_id ) ) {
					foreach ( $locked_order_ids as $locked_order_id ) {
						WCPR_Payment_Manager::release_order_charge_lock( $locked_order_id );
					}
					WCPR_Campaign_Manager::release_charge_lock( $product_id );
					wp_die( esc_html__( 'One or more reservation orders are currently being charged. Please wait for the charge attempt to finish before cancelling.', 'woo-conditional-preorders' ) );
				}

				$locked_order_ids[] = $order_id;

				// Re-read under the lock: a charge may have completed between the query
				// and acquiring the lock. Cancelling the stale copy would overwrite a
				// charged processing order (and revoke its digital access).
				$order = wc_get_order( $order_id );
				if ( $order && 'yes' === $order->get_meta( '_wcpr_charge_succeeded' ) ) {
					WCPR_Payment_Manager::repair_charged_order_status_unlocked( $order );
					continue;
				}
				if ( ! $order
					|| ! in_array( $order->get_status(), [ 'wcpr-reserved', 'wcpr-goal-met', 'wcpr-charging', 'wcpr-charge-fail' ], true )
				) {
					continue;
				}
				$orders[] = $order;
			}

			WCPR_Campaign_Manager::set_campaign_state( $product_id, WCPR_Campaign_Manager::STATE_CANCELLED );
			WCPR_Cron::cancel_scheduled_campaign_charge( $product_id );

			foreach ( $orders as $order ) {
				WCPR_Cron::cancel_scheduled_order_charge( $order->get_id() );
				$order->set_status( 'wcpr-cancelled' );
				$order->add_order_note( __( 'Preorder campaign cancelled by admin. Reservation cancelled.', 'woo-conditional-preorders' ) );
				$order->save();
				do_action( 'wcpr_reservation_cancelled_admin', $order, $product_id );
			}

			do_action( 'wcpr_campaign_cancelled_admin', $product_id );
		} finally {
			foreach ( $locked_order_ids as $locked_order_id ) {
				WCPR_Payment_Manager::release_order_charge_lock( $locked_order_id );
			}
			WCPR_Campaign_Manager::release_charge_lock( $product_id );
		}

		$redirect_to = 'detail' === sanitize_key( wp_unslash( $_GET['redirect'] ?? '' ) )
			? admin_url( 'admin.php?page=wcpr-campaigns&campaign=' . $product_id )
			: admin_url( 'admin.php?page=wcpr-campaigns' );

		wp_safe_redirect( add_query_arg( [
			'wcpr_notice'       => 'campaign_cancelled',
			'wcpr_notice_nonce' => wp_create_nonce( 'wcpr_notice' ),
		], $redirect_to ) );
		exit;
	}

	public static function handle_activate_campaign(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'woo-conditional-preorders' ) );
		}

		$product_id = absint( wp_unslash( $_GET['product_id'] ?? 0 ) );
		if ( ! $product_id ) {
			wp_die( esc_html__( 'Invalid product.', 'woo-conditional-preorders' ) );
		}
		check_admin_referer( 'wcpr_activate_campaign_' . $product_id );

		$current_state = WCPR_Campaign_Manager::get_campaign_state( $product_id );
		if ( WCPR_Campaign_Manager::STATE_DRAFT !== $current_state ) {
			wp_die( esc_html__( 'Only draft campaigns can be activated.', 'woo-conditional-preorders' ) );
		}

		$goal_type     = WCPR_Campaign_Manager::get_goal_type( $product_id );
		$goal_quantity = WCPR_Campaign_Manager::get_goal_quantity( $product_id );
		$goal_revenue  = WCPR_Campaign_Manager::get_goal_revenue( $product_id );
		$deadline      = WCPR_Campaign_Manager::get_deadline( $product_id );
		$start         = (int) get_post_meta( $product_id, '_wcpr_campaign_start', true );

		$errors = [];
		$redirect_to = 'detail' === sanitize_key( wp_unslash( $_GET['redirect'] ?? '' ) )
			? admin_url( 'admin.php?page=wcpr-campaigns&campaign=' . $product_id )
			: admin_url( 'admin.php?page=wcpr-campaigns' );

		if ( 'revenue' === $goal_type && $goal_revenue <= 0 ) {
			$errors[] = __( 'A revenue goal greater than zero is required.', 'woo-conditional-preorders' );
		} elseif ( 'both' === $goal_type && ( $goal_quantity <= 0 || $goal_revenue <= 0 ) ) {
			$errors[] = __( 'Both a quantity goal and a revenue goal greater than zero are required.', 'woo-conditional-preorders' );
		} elseif ( 'quantity' === $goal_type && $goal_quantity <= 0 ) {
			$errors[] = __( 'A quantity goal greater than zero is required.', 'woo-conditional-preorders' );
		}

		if ( ! $deadline || $deadline <= time() ) {
			$errors[] = __( 'The campaign deadline must be set to a future date.', 'woo-conditional-preorders' );
		}
		if ( $start && $deadline && $start >= $deadline ) {
			$errors[] = __( 'The campaign start date must be earlier than the deadline.', 'woo-conditional-preorders' );
		}

		if ( $errors ) {
			$notice_key = 'wcpr_activate_error_' . get_current_user_id();
			set_transient( $notice_key, $errors, 60 );
			wp_safe_redirect( add_query_arg( [
				'wcpr_notice'       => 'activate_error',
				'wcpr_notice_nonce' => wp_create_nonce( 'wcpr_notice' ),
			], $redirect_to ) );
			exit;
		}

		WCPR_Campaign_Manager::set_campaign_state( $product_id, WCPR_Campaign_Manager::STATE_ACTIVE );

		wp_safe_redirect( add_query_arg( [
			'wcpr_notice'       => 'campaign_activated',
			'wcpr_notice_nonce' => wp_create_nonce( 'wcpr_notice' ),
		], $redirect_to ) );
		exit;
	}

	public static function handle_export_csv(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'woo-conditional-preorders' ) );
		}

		$product_id = absint( wp_unslash( $_GET['product_id'] ?? 0 ) );
		if ( ! $product_id ) {
			wp_die( esc_html__( 'Invalid product.', 'woo-conditional-preorders' ) );
		}
		check_admin_referer( 'wcpr_export_csv_' . $product_id );

		if ( ! wc_get_product( $product_id ) ) {
			wp_die( esc_html__( 'Product not found.', 'woo-conditional-preorders' ) );
		}

		// Fetch campaign orders across every status in bounded pages.
		$all_statuses = array_keys( wc_get_order_statuses() );

		$filename = sanitize_file_name(
			'wcpr-campaign-' . $product_id . '-' . gmdate( 'Y-m-d' ) . '.csv'
		);

		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Pragma: no-cache' );
		header( 'Expires: 0' );
		nocache_headers();

		$output = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		// UTF-8 BOM for Excel compatibility.
		fwrite( $output, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

		fputcsv( $output, [
			__( 'Order ID', 'woo-conditional-preorders' ),
			__( 'Customer Name', 'woo-conditional-preorders' ),
			__( 'Customer Email', 'woo-conditional-preorders' ),
			__( 'Quantity', 'woo-conditional-preorders' ),
			__( 'Reserved Amount', 'woo-conditional-preorders' ),
			__( 'Deposit Paid', 'woo-conditional-preorders' ),
			__( 'Status', 'woo-conditional-preorders' ),
			__( 'Reservation Date', 'woo-conditional-preorders' ),
			__( 'Charge Date', 'woo-conditional-preorders' ),
			__( 'Charge Status', 'woo-conditional-preorders' ),
			__( 'Transaction ID', 'woo-conditional-preorders' ),
		] );

		$page  = 1;
		$limit = 100;
		do {
			$orders = wc_get_orders( [
				'status'     => $all_statuses,
				'limit'      => $limit,
				'paged'      => $page,
				'return'     => 'objects',
				'meta_query' => [
					[
						'key'   => '_wcpr_campaign_product_id',
						'value' => $product_id,
					],
				],
			] );

			foreach ( $orders as $order ) {
				$created_date = $order->get_date_created();
				$charge_ts    = (int) $order->get_meta( '_wcpr_last_charge_attempt_at' );
				$last_error   = $order->get_meta( '_wcpr_last_charge_error' );
				$order_status = $order->get_status();
				$deposit_paid = $order->get_meta( '_wcpr_deposit_paid' );

				if ( 'processing' === $order_status || 'completed' === $order_status ) {
					$charge_status = __( 'Charged', 'woo-conditional-preorders' );
				} elseif ( $last_error ) {
					$charge_status = $last_error;
				} else {
					$charge_status = '';
				}

				// Prefer the off-session campaign charge PI; fall back to checkout/deposit intent IDs.
				$transaction_id = $order->get_meta( '_wcpr_charge_stripe_intent_id' )
					?: $order->get_meta( '_wcpr_stripe_intent_id' )
					?: $order->get_meta( '_wcpr_deposit_stripe_intent_id' );

				fputcsv( $output, [
					$order->get_id(),
					self::escape_csv_formula( trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ) ),
					self::escape_csv_formula( $order->get_billing_email() ),
					'' === $order->get_meta( '_wcpr_reserved_quantity' ) ? '' : absint( $order->get_meta( '_wcpr_reserved_quantity' ) ),
					$order->get_meta( '_wcpr_reserved_amount' ),
					$deposit_paid ?: '',
					wc_get_order_status_name( $order_status ),
					$created_date ? $created_date->date( 'Y-m-d H:i:s' ) : '',
					$charge_ts ? gmdate( 'Y-m-d H:i:s', $charge_ts ) : '',
					self::escape_csv_formula( $charge_status ),
					self::escape_csv_formula( (string) $transaction_id ),
				] );
			}

			$page++;
		} while ( count( $orders ) === $limit );

		fclose( $output ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	public static function handle_save_settings(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'woo-conditional-preorders' ) );
		}
		check_admin_referer( 'wcpr_save_settings' );

		$remove = isset( $_POST['wcpr_remove_data_on_uninstall'] ) && 'yes' === sanitize_text_field( wp_unslash( $_POST['wcpr_remove_data_on_uninstall'] ) )
			? 'yes'
			: 'no';
		update_option( '_wcpr_remove_data_on_uninstall', $remove );

		wp_safe_redirect( add_query_arg( [
			'wcpr_notice'       => 'settings_saved',
			'wcpr_notice_nonce' => wp_create_nonce( 'wcpr_notice' ),
		], admin_url( 'admin.php?page=wcpr-campaigns' ) ) );
		exit;
	}

	// -------------------------------------------------------------------------
	// Admin notices
	// -------------------------------------------------------------------------

	public static function render_admin_notices(): void {
		if ( ! isset( $_GET['wcpr_notice'] ) ) {
			return;
		}

		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['wcpr_notice_nonce'] ?? '' ) ), 'wcpr_notice' ) ) {
			return;
		}

		$notice = sanitize_key( wp_unslash( $_GET['wcpr_notice'] ) );

		switch ( $notice ) {
			case 'charge_queued':
				echo '<div class="notice notice-success is-dismissible"><p>' .
					esc_html__( 'Charge job queued. Orders will be charged in the background via Action Scheduler.', 'woo-conditional-preorders' ) .
					'</p></div>';
				break;

			case 'charge_complete':
				$success = absint( wp_unslash( $_GET['wcpr_notice_success'] ?? 0 ) );
				$failed  = absint( wp_unslash( $_GET['wcpr_notice_failed'] ?? 0 ) );
				echo '<div class="notice ' . ( $failed ? 'notice-warning' : 'notice-success' ) . ' is-dismissible"><p>' .
					sprintf(
						/* translators: 1: number of successes, 2: number of failures */
						esc_html__( 'Charge run complete: %1$d successful, %2$d failed.', 'woo-conditional-preorders' ),
						(int) $success,
						(int) $failed
					) .
					'</p></div>';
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

			case 'activate_error':
				$notice_key = 'wcpr_activate_error_' . get_current_user_id();
				$errors     = get_transient( $notice_key );
				delete_transient( $notice_key );
				if ( $errors ) {
					echo '<div class="notice notice-error is-dismissible"><ul>';
					foreach ( (array) $errors as $error ) {
						echo '<li>' . esc_html( $error ) . '</li>';
					}
					echo '</ul></div>';
				}
				break;

			case 'settings_saved':
				echo '<div class="notice notice-success is-dismissible"><p>' .
					esc_html__( 'Settings saved.', 'woo-conditional-preorders' ) .
					'</p></div>';
				break;
		}
	}

	// -------------------------------------------------------------------------
	// Order-level actions
	// -------------------------------------------------------------------------

	public static function add_order_actions( array $actions, ?WC_Order $order = null ): array {
		if ( ! $order ) {
			global $theorder;
			$order = $theorder instanceof WC_Order ? $theorder : null;
		}

		if ( ! $order ) {
			return $actions;
		}

		$product_id = (int) $order->get_meta( '_wcpr_campaign_product_id' );
		if ( ! $product_id ) {
			return $actions;
		}

		$status         = $order->get_status();
		$campaign_state = WCPR_Campaign_Manager::get_campaign_state( $product_id );
		$can_retry      = in_array(
			$campaign_state,
			[
				WCPR_Campaign_Manager::STATE_GOAL_MET,
				WCPR_Campaign_Manager::STATE_CHARGING,
				WCPR_Campaign_Manager::STATE_FUNDED,
			],
			true
		);
		$can_update_payment = in_array(
			$campaign_state,
			[
				WCPR_Campaign_Manager::STATE_ACTIVE,
				WCPR_Campaign_Manager::STATE_GOAL_MET,
				WCPR_Campaign_Manager::STATE_CHARGING,
				WCPR_Campaign_Manager::STATE_FUNDED,
			],
			true
		);

		if ( 'wcpr-charge-fail' === $status && $can_retry ) {
			$actions['wcpr_retry_charge'] = __( 'Retry Conditional Preorder Charge', 'woo-conditional-preorders' );
		}

		if ( in_array( $status, [ 'wcpr-reserved', 'wcpr-goal-met', 'wcpr-charging', 'wcpr-charge-fail' ], true ) ) {
			$actions['wcpr_cancel_reservation'] = __( 'Cancel Conditional Preorder Reservation', 'woo-conditional-preorders' );
		}

		if ( 'wcpr-charge-fail' === $status && $can_update_payment ) {
			$actions['wcpr_send_payment_update_email'] = __( 'Send Payment Update Email', 'woo-conditional-preorders' );
		}

		return $actions;
	}

	public static function action_retry_charge( WC_Order $order ): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$success = WCPR_Payment_Manager::charge_order( $order );
		if ( $success ) {
			$product_id = (int) $order->get_meta( '_wcpr_campaign_product_id' );
			if ( $product_id ) {
				WCPR_Payment_Manager::maybe_mark_campaign_funded_if_complete( $product_id );
			}
		} else {
			do_action( 'wcpr_send_payment_failed_email', $order );
		}
	}

	public static function action_cancel_reservation( WC_Order $order ): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$product_id = (int) $order->get_meta( '_wcpr_campaign_product_id' );
		$order_id   = $order->get_id();

		if ( $order_id && ! WCPR_Payment_Manager::acquire_order_charge_lock( $order_id ) ) {
			wp_die( esc_html__( 'This reservation is currently being charged. Please wait for the charge attempt to finish before cancelling.', 'woo-conditional-preorders' ) );
		}

		try {
			// Re-read under the lock: the edit screen's order object can be stale (a
			// charge may have completed since the page loaded). The status alone isn't
			// trustworthy here — WooCommerce saves the posted, possibly stale, status
			// from the form before order actions run — so check the charge flag too.
			if ( $order_id ) {
				$order = wc_get_order( $order_id ) ?: $order;
			}
			if ( 'yes' === $order->get_meta( '_wcpr_charge_succeeded' )
				|| ! in_array( $order->get_status(), [ 'wcpr-reserved', 'wcpr-goal-met', 'wcpr-charging', 'wcpr-charge-fail' ], true )
			) {
				$order->add_order_note( __( 'Reservation was not cancelled: this order has already been charged or is no longer an active reservation. Refund it instead if needed.', 'woo-conditional-preorders' ) );
				// If it is charged but its status was reverted (stale edit screen), put it back.
				WCPR_Payment_Manager::repair_charged_order_status_unlocked( $order );
				return;
			}

			if ( $order_id ) {
				WCPR_Cron::cancel_scheduled_order_charge( $order_id );
			}

			$order->set_status( 'wcpr-cancelled' );
			$order->add_order_note( __( 'Reservation manually cancelled by admin.', 'woo-conditional-preorders' ) );
			$order->save();
			if ( $product_id ) {
				do_action( 'wcpr_reservation_cancelled_admin', $order, $product_id );
			}
		} finally {
			if ( $order_id ) {
				WCPR_Payment_Manager::release_order_charge_lock( $order_id );
			}
		}
	}

	public static function action_send_payment_update_email( WC_Order $order ): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		do_action( 'wcpr_send_payment_failed_email', $order );
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * Echoes the goal description (quantity / revenue / both) for a campaign product.
	 */
	private static function render_goal_html( int $product_id ): void {
		$goal_type = WCPR_Campaign_Manager::get_goal_type( $product_id );
		if ( 'revenue' === $goal_type ) {
			echo wp_kses_post( wc_price( WCPR_Campaign_Manager::get_goal_revenue( $product_id ) ) );
		} elseif ( 'both' === $goal_type ) {
			echo esc_html( number_format_i18n( WCPR_Campaign_Manager::get_goal_quantity( $product_id ) ) );
			echo ' ' . esc_html__( 'reservations', 'woo-conditional-preorders' );
			echo ' &amp; ';
			echo wp_kses_post( wc_price( WCPR_Campaign_Manager::get_goal_revenue( $product_id ) ) );
		} else {
			echo esc_html( number_format_i18n( WCPR_Campaign_Manager::get_goal_quantity( $product_id ) ) );
			echo ' ' . esc_html__( 'reservations', 'woo-conditional-preorders' );
		}
	}

	/**
	 * Prevent Excel/Sheets formula injection in CSV exports.
	 */
	private static function escape_csv_formula( string $value ): string {
		$value = ltrim( $value );
		if ( '' === $value ) {
			return $value;
		}

		$first_char = $value[0];
		if ( in_array( $first_char, self::CSV_FORMULA_PREFIXES, true ) ) {
			return "'" . $value;
		}

		return $value;
	}

	/**
	 * Echoes the progress description (current vs goal, with percentage) for a campaign product.
	 *
	 * @param array{ quantity: int, revenue: float } $progress
	 */
	private static function render_progress_html( int $product_id, array $progress ): void {
		$goal_type = WCPR_Campaign_Manager::get_goal_type( $product_id );
		if ( 'revenue' === $goal_type ) {
			echo wp_kses_post( sprintf(
				/* translators: 1: current revenue, 2: goal revenue */
				__( '%1$s of %2$s', 'woo-conditional-preorders' ),
				wc_price( $progress['revenue'] ),
				wc_price( WCPR_Campaign_Manager::get_goal_revenue( $product_id ) )
			) );
		} elseif ( 'both' === $goal_type ) {
			echo wp_kses_post( sprintf(
				/* translators: 1: current qty, 2: goal qty, 3: current revenue, 4: goal revenue */
				__( '%1$s / %2$s reservations and %3$s of %4$s', 'woo-conditional-preorders' ),
				number_format_i18n( $progress['quantity'] ),
				number_format_i18n( WCPR_Campaign_Manager::get_goal_quantity( $product_id ) ),
				wc_price( $progress['revenue'] ),
				wc_price( WCPR_Campaign_Manager::get_goal_revenue( $product_id ) )
			) );
		} else {
			printf(
				/* translators: 1: reserved count, 2: goal count */
				esc_html__( '%1$s / %2$s reservations', 'woo-conditional-preorders' ),
				number_format_i18n( $progress['quantity'] ),
				number_format_i18n( WCPR_Campaign_Manager::get_goal_quantity( $product_id ) )
			);
		}
		echo ' (' . esc_html( number_format_i18n( WCPR_Campaign_Manager::get_progress_percent( $product_id ), 1 ) ) . '%)';
	}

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

		// Prime the meta cache for all product IDs in one query so render_campaign_row()
		// doesn't issue separate DB round-trips per campaign per meta key.
		if ( ! empty( $products ) ) {
			update_meta_cache( 'post', $products );
		}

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
