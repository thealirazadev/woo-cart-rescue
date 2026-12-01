<?php
/**
 * Unit tests for the List-Unsubscribe header builder.
 *
 * Pure PHP, no WordPress load required.
 *
 * @package Woo_Cart_Rescue
 */

use PHPUnit\Framework\TestCase;

/**
 * Covers wcr_list_unsubscribe_headers().
 */
class WCR_Test_List_Unsubscribe extends TestCase {

	/**
	 * An HTTPS link gets both headers, so mailbox providers can unsubscribe in one click.
	 *
	 * @return void
	 */
	public function test_https_url_gets_one_click_headers() {
		$url = 'https://shop.example.com/?wcr_action=unsubscribe&wcr_token=12.2000000000.abc.def';

		$this->assertSame(
			array(
				'List-Unsubscribe: <' . $url . '>',
				'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
			),
			wcr_list_unsubscribe_headers( $url )
		);
	}

	/**
	 * RFC 8058 allows one-click only over HTTPS; plain HTTP keeps the link header alone.
	 *
	 * @return void
	 */
	public function test_http_url_gets_link_header_only() {
		$url = 'http://shop.example.com/?wcr_action=unsubscribe&wcr_token=1.2.3.4';

		$this->assertSame( array( 'List-Unsubscribe: <' . $url . '>' ), wcr_list_unsubscribe_headers( $url ) );
	}

	/**
	 * Anything that could break out of the header line, or a non-web scheme, yields nothing.
	 *
	 * @return void
	 */
	public function test_unsafe_or_empty_urls_yield_no_headers() {
		$unsafe = array(
			'',
			'   ',
			"https://shop.example.com/?a=1\r\nBcc: someone@example.com",
			"https://shop.example.com/?a=1\nX-Injected: yes",
			'https://shop.example.com/?a=<b>',
			'https://shop.example.com/a b',
			'javascript:alert(1)',
			'mailto:unsubscribe@example.com',
			'/relative/path',
		);

		foreach ( $unsafe as $url ) {
			$this->assertSame( array(), wcr_list_unsubscribe_headers( $url ), 'Unexpected headers for: ' . $url );
		}
	}
}
