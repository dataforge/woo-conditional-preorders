<?php
/**
 * Campaign progress box displayed on the product page.
 *
 * Overridable by themes via: woocommerce/product/campaign-box.php
 *
 * @var int    $product_id
 * @var string $campaign_name
 * @var int    $goal_quantity
 * @var string $goal_type
 * @var array  $progress         { quantity: int, revenue: float }
 * @var float  $progress_percent
 * @var int    $deadline         Unix timestamp or 0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>

<div class="wcpr-campaign-box">
	<h4 class="wcpr-campaign-box__title">
		<?php esc_html_e( 'Conditional Preorder', 'woo-conditional-preorders' ); ?>
	</h4>

	<ul class="wcpr-campaign-box__details">
		<?php if ( 'revenue' === $goal_type ) : ?>
			<li>
				<span class="wcpr-label"><?php esc_html_e( 'Goal:', 'woo-conditional-preorders' ); ?></span>
				<span class="wcpr-value"><?php echo wp_kses_post( wc_price( WCPR_Campaign_Manager::get_goal_revenue( $product_id ) ) ); ?></span>
			</li>
			<li>
				<span class="wcpr-label"><?php esc_html_e( 'Reserved:', 'woo-conditional-preorders' ); ?></span>
				<span class="wcpr-value"><?php echo wp_kses_post( wc_price( $progress['revenue'] ) ); ?></span>
			</li>
		<?php else : ?>
			<li>
				<span class="wcpr-label"><?php esc_html_e( 'Goal:', 'woo-conditional-preorders' ); ?></span>
				<span class="wcpr-value">
					<?php
					printf(
						/* translators: %d: number of reservations */
						esc_html( _n( '%d reservation', '%d reservations', $goal_quantity, 'woo-conditional-preorders' ) ),
						(int) $goal_quantity
					);
					?>
				</span>
			</li>
			<li>
				<span class="wcpr-label"><?php esc_html_e( 'Reserved:', 'woo-conditional-preorders' ); ?></span>
				<span class="wcpr-value">
					<?php
					printf(
						/* translators: 1: current, 2: goal */
						esc_html__( '%1$s of %2$s', 'woo-conditional-preorders' ),
						number_format_i18n( $progress['quantity'] ),
						number_format_i18n( $goal_quantity )
					);
					?>
				</span>
			</li>
		<?php endif; ?>

		<?php if ( $deadline ) : ?>
			<li>
				<span class="wcpr-label"><?php esc_html_e( 'Deadline:', 'woo-conditional-preorders' ); ?></span>
				<span class="wcpr-value"><?php echo esc_html( date_i18n( get_option( 'date_format' ), $deadline ) ); ?></span>
			</li>
		<?php endif; ?>

		<li>
			<span class="wcpr-label"><?php esc_html_e( 'Status:', 'woo-conditional-preorders' ); ?></span>
			<span class="wcpr-value wcpr-status-active"><?php esc_html_e( 'Campaign active', 'woo-conditional-preorders' ); ?></span>
		</li>
	</ul>

	<?php if ( $goal_quantity > 0 ) : ?>
		<div class="wcpr-progress">
			<div class="wcpr-progress__bar">
				<div class="wcpr-progress__fill" style="width: <?php echo esc_attr( $progress_percent ); ?>%"></div>
			</div>
			<p class="wcpr-progress__label">
				<?php
				printf(
					/* translators: 1: current reservations, 2: goal reservations, 3: percentage */
					esc_html__( '%1$s / %2$s reservations — %3$s%% funded', 'woo-conditional-preorders' ),
					number_format_i18n( $progress['quantity'] ),
					number_format_i18n( $goal_quantity ),
					number_format_i18n( $progress_percent, 0 )
				);
				?>
			</p>
		</div>
	<?php endif; ?>

	<p class="wcpr-campaign-box__notice">
		<?php esc_html_e( 'Your payment method will be verified and saved today. You will only be charged if the campaign reaches its goal before the deadline.', 'woo-conditional-preorders' ); ?>
	</p>
</div>
