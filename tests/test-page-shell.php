<?php
/**
 * Integration tests for the standalone page shell (restore and unsubscribe pages).
 *
 * No-op unless the WordPress test suite is loaded.
 *
 * @package Woo_Cart_Rescue
 */

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	return;
}

/**
 * Covers wcr_page_header() and wcr_page_footer() under block and classic themes.
 */
class WCR_Test_Page_Shell extends WP_UnitTestCase {

	/**
	 * Theme active before the test.
	 *
	 * @var string
	 */
	protected $previous_theme = '';

	/**
	 * Remembers the active theme.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		$this->previous_theme = get_stylesheet();
	}

	/**
	 * Restores the theme that was active before the test.
	 *
	 * @return void
	 */
	public function tear_down() {
		switch_theme( $this->previous_theme );
		parent::tear_down();
	}

	/**
	 * Renders the restore confirmation page template.
	 *
	 * @return string
	 */
	protected function render_restore_page() {
		$wcr_restore_url = home_url( '/?wcr_action=restore&wcr_token=1.2.abc.def' );

		ob_start();
		include WCR_PATH . 'templates/restore-confirm.php';

		return (string) ob_get_clean();
	}

	/**
	 * A block theme gets a full document with its header and footer template parts,
	 * not core's deprecated theme-compat header (which would fail the test as an
	 * unexpected deprecation notice).
	 *
	 * @return void
	 */
	public function test_block_theme_page_uses_the_theme_template_parts() {
		if ( ! wp_get_theme( 'twentytwentyfive' )->exists() ) {
			$this->markTestSkipped( 'The Twenty Twenty-Five block theme is not installed.' );
		}

		switch_theme( 'twentytwentyfive' );
		$this->assertTrue( wcr_is_block_theme() );

		$html = $this->render_restore_page();

		$this->assertStringStartsWith( '<!DOCTYPE html>', ltrim( $html ) );
		$this->assertStringContainsString( '<div class="wp-site-blocks">', $html );
		$this->assertMatchesRegularExpression( '/<header[^>]*wp-block-template-part/', $html );
		$this->assertMatchesRegularExpression( '/<footer[^>]*wp-block-template-part/', $html );
		$this->assertStringContainsString( 'Restore my cart', $html );
		$this->assertStringEndsWith( '</html>', rtrim( $html ) );
	}

	/**
	 * A classic theme keeps its own header.php and footer.php.
	 *
	 * @return void
	 */
	public function test_classic_theme_page_uses_its_header_and_footer() {
		register_theme_directory( __DIR__ . '/fixtures/themes' );
		search_theme_directories( true );
		wp_clean_themes_cache();

		switch_theme( 'wcr-classic' );
		$this->assertFalse( wcr_is_block_theme() );

		$html = $this->render_restore_page();

		$this->assertStringContainsString( '<div id="wcr-classic-header"></div>', $html );
		$this->assertStringContainsString( '<div id="wcr-classic-footer"></div>', $html );
		$this->assertStringContainsString( 'Restore my cart', $html );
		$this->assertStringNotContainsString( 'wp-site-blocks', $html );
	}
}
