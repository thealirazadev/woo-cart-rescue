<?php
/**
 * Standalone unsubscribe page: confirmation form, confirmed, or invalid link.
 *
 * A GET from the email link only shows the confirmation form; the shopper's
 * POST (or a mailbox provider's one-click POST) performs the unsubscribe.
 *
 * @package Woo_Cart_Rescue
 *
 * @var string $wcr_state       One of confirm, done, or invalid.
 * @var bool   $wcr_valid       Whether the unsubscribe token was valid.
 * @var string $wcr_confirm_url URL the confirmation form posts to (confirm state only).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

wcr_page_header();

$wcr_site_title = get_bloginfo( 'name' );
$wcr_state      = isset( $wcr_state ) ? (string) $wcr_state : ( ! empty( $wcr_valid ) ? 'done' : 'invalid' );
?>
<div class="wcr-unsubscribe" style="max-width:600px;margin:40px auto;padding:0 16px;">
	<?php if ( 'confirm' === $wcr_state && ! empty( $wcr_confirm_url ) ) : ?>
		<h1><?php esc_html_e( 'Unsubscribe from cart reminders?', 'woo-cart-rescue' ); ?></h1>
		<p>
			<?php
			/* translators: %s: site title. */
			printf( esc_html__( 'Confirm below and %s will stop emailing you about carts you leave behind.', 'woo-cart-rescue' ), esc_html( $wcr_site_title ) );
			?>
		</p>
		<form method="post" action="<?php echo esc_url( $wcr_confirm_url ); ?>">
			<input type="hidden" name="wcr_confirm" value="1" />
			<button type="submit" class="button"><?php esc_html_e( 'Unsubscribe', 'woo-cart-rescue' ); ?></button>
		</form>
	<?php elseif ( 'done' === $wcr_state ) : ?>
		<h1><?php esc_html_e( 'You have been unsubscribed', 'woo-cart-rescue' ); ?></h1>
		<p>
			<?php
			/* translators: %s: site title. */
			printf( esc_html__( 'You will not receive further cart reminder emails from %s.', 'woo-cart-rescue' ), esc_html( $wcr_site_title ) );
			?>
		</p>
	<?php else : ?>
		<h1><?php esc_html_e( 'Unsubscribe', 'woo-cart-rescue' ); ?></h1>
		<p><?php esc_html_e( 'This link is not valid.', 'woo-cart-rescue' ); ?></p>
	<?php endif; ?>
	<p><a href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php esc_html_e( 'Return to shop', 'woo-cart-rescue' ); ?></a></p>
</div>
<?php
wcr_page_footer();
