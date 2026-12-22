<?php
/**
 * Integration tests for the unsubscribe footer fallback in the recovery email.
 *
 * No-op unless the WordPress test suite is loaded.
 *
 * @package Woo_Cart_Rescue
 */

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	return;
}

/**
 * Covers WCR_Email_Recovery::ensure_unsubscribe_footer().
 */
class WCR_Test_Email_Footer extends WP_UnitTestCase {

	/**
	 * Signed unsubscribe link used by the tests.
	 */
	const URL = 'https://shop.example/?wcr_action=unsubscribe&wcr_token=1.2.abc.def';

	/**
	 * Builds a step-1 email of the given type.
	 *
	 * @param string $type Email type: html, plain, or multipart.
	 * @return WCR_Email_Recovery
	 */
	protected function email( $type ) {
		require_once WCR_PATH . 'includes/class-wcr-email-recovery.php';

		$email = new WCR_Email_Recovery( 1 );

		$email->email_type = $type;

		return $email;
	}

	/**
	 * Runs the protected footer fallback.
	 *
	 * @param WCR_Email_Recovery $email   Email object.
	 * @param string             $content Rendered body.
	 * @return string
	 */
	protected function footer( $email, $content ) {
		$method = new ReflectionMethod( $email, 'ensure_unsubscribe_footer' );
		$method->setAccessible( true );

		return $method->invoke( $email, $content, self::URL );
	}

	/**
	 * A plain-text override without the link gets a text line, not HTML markup.
	 *
	 * @return void
	 */
	public function test_plain_email_gets_a_text_link() {
		$body = $this->footer( $this->email( 'plain' ), "Your cart is waiting.\n" );

		$this->assertStringNotContainsString( '<', $body );
		$this->assertStringContainsString( self::URL, $body );
	}

	/**
	 * An HTML override without the link gets an HTML anchor.
	 *
	 * @return void
	 */
	public function test_html_email_gets_an_anchor() {
		$body = $this->footer( $this->email( 'html' ), '<p>Your cart is waiting.</p>' );

		$this->assertStringContainsString( '<a href="' . esc_url( self::URL ) . '"', $body );
	}

	/**
	 * A body that already carries the link is left as it is.
	 *
	 * @return void
	 */
	public function test_body_with_the_link_is_unchanged() {
		$content = "Unsubscribe:\n" . self::URL . "\n";

		$this->assertSame( $content, $this->footer( $this->email( 'plain' ), $content ) );
	}
}
