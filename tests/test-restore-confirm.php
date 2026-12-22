<?php
/**
 * Integration tests for the restore confirmation step.
 *
 * A GET or HEAD on a restore link must not spend the single-use token, so a
 * mail link scanner cannot use it up before the shopper clicks. No-op unless
 * the WordPress test suite is loaded.
 *
 * @package Woo_Cart_Rescue
 */

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	return;
}

/**
 * Covers WCR_Endpoints::process_restore() for each request method.
 */
class WCR_Test_Restore_Confirm extends WP_UnitTestCase {

	const SECRET = 'c7a5d0e2f8c3597104bd2a1f6e8c9d3b5a7f0e1c2d4b6f8a0e3c5d7b9f1a2e4c6';

	/**
	 * Resets settings, the token secret, and the WooCommerce session and cart.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		update_option( 'wcr_settings', wcr_default_settings() );
		update_option( 'wcr_token_secret', self::SECRET );

		WC()->session = new WC_Session_Handler();
		WC()->session->init();
		WC()->cart = new WC_Cart();
		WC()->cart->empty_cart();
	}

	/**
	 * Seeds an abandoned cart and a sent step carrying a valid token.
	 *
	 * @return array{0:int,1:int,2:string} Cart id, send id, token.
	 */
	protected function seed() {
		global $wpdb;

		$now     = wcr_now();
		$expires = time() + HOUR_IN_SECONDS;

		$wpdb->insert(
			wcr_table( 'carts' ),
			array(
				'cart_key'         => 'key-' . wp_generate_password( 8, false ),
				'email'            => 'scanner-test@example.com',
				'consent'          => 1,
				'cart_contents'    => wp_json_encode(
					array(
						array(
							'product_id' => 10,
							'quantity'   => 1,
							'line_total' => 5.0,
						),
					)
				),
				'cart_total'       => 5.0,
				'currency'         => 'USD',
				'status'           => 'abandoned',
				'last_activity_at' => $now,
				'abandoned_at'     => $now,
				'created_at'       => $now,
				'updated_at'       => $now,
			)
		);
		$cart_id = (int) $wpdb->insert_id;

		$wpdb->insert(
			wcr_table( 'sends' ),
			array(
				'cart_id'       => $cart_id,
				'step'          => 1,
				'status'        => 'sent',
				'scheduled_for' => $now,
				'created_at'    => $now,
				'updated_at'    => $now,
			)
		);
		$send_id = (int) $wpdb->insert_id;

		$token = WCR_Token::build( $send_id, $expires, 'feedfacefeedfacefeedfacefeedface', self::SECRET );

		$wpdb->update(
			wcr_table( 'sends' ),
			array(
				'token_hash'       => WCR_Token::hash( $token ),
				'token_expires_at' => gmdate( 'Y-m-d H:i:s', $expires ),
			),
			array( 'id' => $send_id )
		);

		return array( $cart_id, $send_id, $token );
	}

	/**
	 * Counts restore_used events for a cart.
	 *
	 * @param int $cart_id Cart id.
	 * @return int
	 */
	protected function restore_events( $cart_id ) {
		global $wpdb;
		$table = wcr_table( 'events' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test assertion against a trusted table name.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE cart_id = %d AND type = 'restore_used'", $cart_id ) );
	}

	/**
	 * GET and HEAD only ask for confirmation and leave every row untouched.
	 *
	 * @return void
	 */
	public function test_get_and_head_do_not_spend_the_token() {
		list( $cart_id, $send_id, $token ) = $this->seed();
		$endpoints                         = new WCR_Endpoints();

		foreach ( array( 'GET', 'HEAD', 'get' ) as $method ) {
			$result = $endpoints->process_restore( $token, $method );
			$this->assertSame( 'confirm', $result['state'], $method );
		}

		$this->assertNull( wcr_get_send( $send_id )->token_used_at );
		$this->assertSame( 'abandoned', wcr_get_cart( $cart_id )->status );
		$this->assertSame( 0, $this->restore_events( $cart_id ) );
		$this->assertTrue( WCR_Token::validate_restore( $token )['ok'] );
	}

	/**
	 * The shopper's POST after a scanner's GET still restores, exactly once.
	 *
	 * @return void
	 */
	public function test_post_after_scanner_get_restores_once() {
		list( $cart_id, $send_id, $token ) = $this->seed();
		$endpoints                         = new WCR_Endpoints();

		$this->assertSame( 'confirm', $endpoints->process_restore( $token, 'GET' )['state'] );

		$this->assertSame( 'restored', $endpoints->process_restore( $token, 'POST' )['state'] );
		$this->assertNotNull( wcr_get_send( $send_id )->token_used_at );
		$this->assertSame( 'active', wcr_get_cart( $cart_id )->status );
		$this->assertSame( 1, $this->restore_events( $cart_id ) );

		$again = $endpoints->process_restore( $token, 'POST' );
		$this->assertSame( 'invalid', $again['state'] );
		$this->assertSame( 1, $this->restore_events( $cart_id ) );
	}

	/**
	 * An invalid token is rejected for every method without a confirmation page.
	 *
	 * @return void
	 */
	public function test_forged_token_is_rejected_for_every_method() {
		list( $cart_id, $send_id ) = $this->seed();
		$forged                    = WCR_Token::build( $send_id, time() + HOUR_IN_SECONDS, 'feedfacefeedfacefeedfacefeedface', 'wrong-secret' );
		$endpoints                 = new WCR_Endpoints();

		foreach ( array( 'GET', 'HEAD', 'POST' ) as $method ) {
			$result = $endpoints->process_restore( $forged, $method );
			$this->assertSame( 'invalid', $result['state'], $method );
			$this->assertSame( 'bad_signature', $result['code'], $method );
		}

		$this->assertNull( wcr_get_send( $send_id )->token_used_at );
		$this->assertSame( 0, $this->restore_events( $cart_id ) );
	}

	/**
	 * Runs the protected restore method resolution with the given request headers.
	 *
	 * @param array $server Values to place in $_SERVER for the call.
	 * @return string
	 */
	protected function restore_method_with( $server ) {
		$keys   = array( 'REQUEST_METHOD', 'HTTP_SEC_FETCH_SITE', 'HTTP_ORIGIN', 'HTTP_HOST' );
		$backup = array();

		foreach ( $keys as $key ) {
			$backup[ $key ] = isset( $_SERVER[ $key ] ) ? $_SERVER[ $key ] : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Test bookkeeping.
			unset( $_SERVER[ $key ] );
		}

		foreach ( $server as $key => $value ) {
			$_SERVER[ $key ] = $value;
		}

		$method = new ReflectionMethod( WCR_Endpoints::class, 'restore_request_method' );
		$method->setAccessible( true );
		$result = $method->invoke( new WCR_Endpoints() );

		foreach ( $backup as $key => $value ) {
			if ( null === $value ) {
				unset( $_SERVER[ $key ] );
			} else {
				$_SERVER[ $key ] = $value;
			}
		}

		return $result;
	}

	/**
	 * A POST that another site submitted only gets the confirmation page.
	 *
	 * @return void
	 */
	public function test_cross_site_post_is_downgraded_to_confirmation() {
		$this->assertSame(
			'GET',
			$this->restore_method_with(
				array(
					'REQUEST_METHOD'      => 'POST',
					'HTTP_SEC_FETCH_SITE' => 'cross-site',
				)
			)
		);

		$this->assertSame(
			'GET',
			$this->restore_method_with(
				array(
					'REQUEST_METHOD' => 'POST',
					'HTTP_ORIGIN'    => 'https://attacker.example',
				)
			)
		);

		$this->assertSame(
			'GET',
			$this->restore_method_with(
				array(
					'REQUEST_METHOD' => 'POST',
					'HTTP_ORIGIN'    => 'null',
				)
			)
		);
	}

	/**
	 * The confirmation page's own POST, and clients that send no origin headers, still restore.
	 *
	 * @return void
	 */
	public function test_same_site_post_still_restores() {
		$home = (string) wp_parse_url( home_url(), PHP_URL_HOST );

		$this->assertSame(
			'POST',
			$this->restore_method_with(
				array(
					'REQUEST_METHOD'      => 'POST',
					'HTTP_SEC_FETCH_SITE' => 'same-origin',
				)
			)
		);

		$this->assertSame(
			'POST',
			$this->restore_method_with(
				array(
					'REQUEST_METHOD' => 'POST',
					'HTTP_ORIGIN'    => 'https://' . $home,
				)
			)
		);

		$this->assertSame(
			'POST',
			$this->restore_method_with(
				array(
					'REQUEST_METHOD' => 'POST',
					'HTTP_ORIGIN'    => 'https://shop.alias.example',
					'HTTP_HOST'      => 'shop.alias.example',
				)
			)
		);

		$this->assertSame( 'POST', $this->restore_method_with( array( 'REQUEST_METHOD' => 'POST' ) ) );
		$this->assertSame( 'GET', $this->restore_method_with( array( 'REQUEST_METHOD' => 'GET' ) ) );
	}
}
