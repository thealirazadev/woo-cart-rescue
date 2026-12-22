<?php
/**
 * Standalone restore confirmation page.
 *
 * Shown for a valid restore link opened with GET. The button POSTs back to the
 * same signed URL, which is what spends the single-use token and rebuilds the
 * cart, so a mail scanner that only follows links never uses it up.
 *
 * @package Woo_Cart_Rescue
 *
 * @var string $wcr_restore_url Signed restore URL to post back to.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

wcr_page_header();
?>
<div class="wcr-restore" style="max-width:600px;margin:40px auto;padding:0 16px;">
	<h1><?php esc_html_e( 'Your saved cart is waiting', 'woo-cart-rescue' ); ?></h1>
	<p><?php esc_html_e( 'Restore it to pick up where you left off and finish checking out.', 'woo-cart-rescue' ); ?></p>
	<form method="post" action="<?php echo esc_url( $wcr_restore_url ); ?>">
		<button type="submit" class="button alt wp-element-button"><?php esc_html_e( 'Restore my cart', 'woo-cart-rescue' ); ?></button>
	</form>
	<p><a href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php esc_html_e( 'Return to shop', 'woo-cart-rescue' ); ?></a></p>
</div>
<?php
wcr_page_footer();
