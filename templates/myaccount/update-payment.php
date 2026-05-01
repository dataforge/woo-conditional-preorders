<?php
/**
 * Customer payment update portal — rendered inside the WooCommerce My Account area.
 *
 * Overridable by themes via: woocommerce/myaccount/update-payment.php
 *
 * @var WC_Order $order
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$product_id    = (int) $order->get_meta( '_wcpr_campaign_product_id' );
$campaign_name = $product_id ? WCPR_Campaign_Manager::get_campaign_name( $product_id ) : '';
$deadline      = $product_id ? WCPR_Campaign_Manager::get_deadline( $product_id ) : 0;
?>

<div class="wcpr-payment-update">
	<h2><?php esc_html_e( 'Update Your Payment Method', 'woo-conditional-preorders' ); ?></h2>

	<p>
		<?php
		printf(
			/* translators: %s: campaign name */
			esc_html__( 'Your payment method for the %s preorder reservation could not be charged. Please enter a new payment method below to keep your reservation active.', 'woo-conditional-preorders' ),
			'<strong>' . esc_html( $campaign_name ) . '</strong>'
		);
		?>
	</p>

	<table class="woocommerce-table shop_table">
		<tr>
			<th><?php esc_html_e( 'Order', 'woo-conditional-preorders' ); ?></th>
			<td><?php echo esc_html( '#' . $order->get_order_number() ); ?></td>
		</tr>
		<tr>
			<th><?php esc_html_e( 'Amount', 'woo-conditional-preorders' ); ?></th>
			<td><?php echo wp_kses_post( wc_price( (float) $order->get_meta( '_wcpr_reserved_total' ) ?: $order->get_total() ) ); ?></td>
		</tr>
		<?php if ( $deadline ) : ?>
		<tr>
			<th><?php esc_html_e( 'Campaign Deadline', 'woo-conditional-preorders' ); ?></th>
			<td><?php echo esc_html( date_i18n( get_option( 'date_format' ), $deadline ) ); ?></td>
		</tr>
		<?php endif; ?>
	</table>

	<form id="wcpr-payment-update-form" method="post">
		<p>
			<label for="wcpr-card-element">
				<?php esc_html_e( 'New Payment Method', 'woo-conditional-preorders' ); ?>
			</label>
			<div id="wcpr-card-element" class="wcpr-card-element"></div>
			<div id="wcpr-card-errors" class="wcpr-card-errors" role="alert"></div>
		</p>

		<p>
			<button type="submit" id="wcpr-update-payment-btn" class="button alt">
				<?php esc_html_e( 'Update Payment Method', 'woo-conditional-preorders' ); ?>
			</button>
		</p>
	</form>
</div>
