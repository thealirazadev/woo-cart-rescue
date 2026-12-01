<?php
/**
 * Integration tests for guest consent capture on the Checkout block.
 *
 * Runs only when the WordPress test suite is loaded; otherwise it is a no-op so
 * the same file passes in the unit-only environment.
 *
 * @package Woo_Cart_Rescue
 */

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	return;
}

/**
 * Covers the consent field registration and the per-checkout script choice.
 */
class WCR_Test_Block_Checkout extends WP_UnitTestCase {

	/**
	 * Resets settings and the script queue per test.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		update_option( 'wcr_settings', wcr_default_settings() );

		wp_dequeue_script( 'wcr-checkout-capture' );
		wp_dequeue_script( 'wcr-checkout-capture-blocks' );
	}

	/**
	 * Creates a published checkout page with the given content and visits it.
	 *
	 * @param string $content Page content.
	 * @return void
	 */
	protected function visit_checkout_page( $content ) {
		$page_id = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => $content,
			)
		);

		update_option( 'woocommerce_checkout_page_id', $page_id );
		$this->go_to( get_permalink( $page_id ) );
	}

	/**
	 * The consent checkbox is registered with the Checkout block field API, and
	 * registering it again is harmless.
	 *
	 * @return void
	 */
	public function test_consent_field_is_registered_for_the_block() {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) || ! class_exists( 'Automattic\WooCommerce\Blocks\Package' ) ) {
			$this->markTestSkipped( 'The additional checkout fields API needs WooCommerce 8.9 or later.' );
		}

		// The plugin already registered the field on woocommerce_init; a second
		// call must be a no-op, not a "field already registered" notice.
		( new WCR_Capture() )->register_block_consent_field();

		$fields = Automattic\WooCommerce\Blocks\Package::container()
			->get( Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields::class )
			->get_additional_fields();

		$this->assertArrayHasKey( WCR_Capture::BLOCK_CONSENT_FIELD, $fields );

		$field = $fields[ WCR_Capture::BLOCK_CONSENT_FIELD ];

		$this->assertSame( 'checkbox', $field['type'] );
		$this->assertSame( 'contact', $field['location'] );
		$this->assertFalse( (bool) $field['required'], 'Consent must never block the order.' );
	}

	/**
	 * The Checkout block page gets the block capture script, not the classic one.
	 *
	 * @return void
	 */
	public function test_block_checkout_enqueues_block_script() {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			$this->markTestSkipped( 'The additional checkout fields API needs WooCommerce 8.9 or later.' );
		}

		$this->visit_checkout_page( '<!-- wp:woocommerce/checkout --><div class="wp-block-woocommerce-checkout"></div><!-- /wp:woocommerce/checkout -->' );

		( new WCR_Capture() )->enqueue_checkout_script();

		$this->assertTrue( wp_script_is( 'wcr-checkout-capture-blocks', 'enqueued' ) );
		$this->assertFalse( wp_script_is( 'wcr-checkout-capture', 'enqueued' ) );

		// wp_localize_script() JSON-encodes the config with escaped slashes
		// ("woo-cart-rescue\/consent"), so decode it instead of matching raw text.
		$data = (string) wp_scripts()->get_data( 'wcr-checkout-capture-blocks', 'data' );
		$this->assertSame( 1, preg_match( '/^var wcrCapture = (\{.*\});$/s', $data, $matches ) );

		$config = json_decode( $matches[1], true );
		$this->assertSame( WCR_Capture::BLOCK_CONSENT_FIELD, $config['fieldId'] );
	}

	/**
	 * The shortcode checkout keeps the classic capture script.
	 *
	 * @return void
	 */
	public function test_classic_checkout_enqueues_classic_script() {
		$this->visit_checkout_page( '[woocommerce_checkout]' );

		( new WCR_Capture() )->enqueue_checkout_script();

		$this->assertTrue( wp_script_is( 'wcr-checkout-capture', 'enqueued' ) );
		$this->assertFalse( wp_script_is( 'wcr-checkout-capture-blocks', 'enqueued' ) );
	}

	/**
	 * Nothing is enqueued while the plugin is disabled.
	 *
	 * @return void
	 */
	public function test_disabled_plugin_enqueues_nothing() {
		$settings            = wcr_default_settings();
		$settings['enabled'] = 0;
		update_option( 'wcr_settings', $settings );

		$this->visit_checkout_page( '<!-- wp:woocommerce/checkout --><div class="wp-block-woocommerce-checkout"></div><!-- /wp:woocommerce/checkout -->' );

		( new WCR_Capture() )->enqueue_checkout_script();

		$this->assertFalse( wp_script_is( 'wcr-checkout-capture-blocks', 'enqueued' ) );
		$this->assertFalse( wp_script_is( 'wcr-checkout-capture', 'enqueued' ) );
	}
}
