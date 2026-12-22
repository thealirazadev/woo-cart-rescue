<?php
/**
 * Integration tests for restore token validation and unsubscribe effects.
 *
 * No-op unless the WordPress test suite is loaded.
 *
 * @package Woo_Cart_Rescue
 */

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	return;
}

/**
 * Covers restore token states and the unsubscribe side effects.
 */
class WCR_Test_Endpoints extends WP_UnitTestCase {

	const SECRET = 'b6f4c9d1e7b2486093ac1f0e5d7b8c2a4f6e9d0b1c3a5e7f9d2b4c6a8e0f1d3b5';

	/**
	 * Resets settings and the token secret.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		update_option( 'wcr_settings', wcr_default_settings() );
		update_option( 'wcr_token_secret', self::SECRET );
	}

	/**
	 * Seeds a cart and a send carrying a valid token; returns [cart_id, send_id, token].
	 *
	 * @param string $cart_status Cart status.
	 * @param int    $expires     Token expiry timestamp.
	 * @return array
	 */
	protected function seed_with_token( $cart_status = 'abandoned', $expires = null ) {
		global $wpdb;

		$now     = wcr_now();
		$expires = null === $expires ? time() + HOUR_IN_SECONDS : $expires;

		$wpdb->insert(
			wcr_table( 'carts' ),
			array(
				'cart_key'         => 'key-' . wp_generate_password( 8, false ),
				'email'            => 'shopper@example.com',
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
				'status'           => $cart_status,
				'last_activity_at' => $now,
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

		$token = WCR_Token::build( $send_id, $expires, 'deadbeefdeadbeefdeadbeefdeadbeef', self::SECRET );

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
	 * A cart closed while the restore runs (an order paid in another request) stays closed.
	 *
	 * @return void
	 */
	public function test_restore_does_not_reopen_a_cart_closed_mid_restore() {
		list( $cart_id, , $token ) = $this->seed_with_token( 'abandoned' );

		$endpoints = new class() extends WCR_Endpoints {
			/**
			 * Cart row id to close while the restore is in progress.
			 *
			 * @var int
			 */
			public $close_cart_id = 0;

			/**
			 * Stands in for the cart rebuild and closes the cart, as a concurrent order would.
			 *
			 * @param object $cart Cart row.
			 * @return void
			 */
			protected function rebuild_cart( $cart ) {
				unset( $cart );
				wcr_close_cart( $this->close_cart_id, 'completed', 'order_completed', 'test', array( 'abandoned' ) );
			}
		};

		$endpoints->close_cart_id = $cart_id;

		$result = $endpoints->process_restore( $token, 'POST' );

		$this->assertSame( 'restored', $result['state'] );
		$this->assertSame( 'completed', wcr_get_cart( $cart_id )->status );
	}

	/**
	 * A valid token validates, and reuse is rejected after it is marked used.
	 *
	 * @return void
	 */
	public function test_restore_token_is_single_use() {
		global $wpdb;
		list( , $send_id, $token ) = $this->seed_with_token();

		$this->assertTrue( WCR_Token::validate_restore( $token )['ok'] );

		$wpdb->update( wcr_table( 'sends' ), array( 'token_used_at' => wcr_now() ), array( 'id' => $send_id ) );

		$result = WCR_Token::validate_restore( $token );
		$this->assertFalse( $result['ok'] );
		$this->assertSame( 'already_used', $result['code'] );
	}

	/**
	 * A cart in a terminal state is rejected as wrong_state.
	 *
	 * @return void
	 */
	public function test_restore_rejects_wrong_state() {
		list( , , $token ) = $this->seed_with_token( 'completed' );

		$result = WCR_Token::validate_restore( $token );
		$this->assertFalse( $result['ok'] );
		$this->assertSame( 'wrong_state', $result['code'] );
	}

	/**
	 * An expired token is rejected.
	 *
	 * @return void
	 */
	public function test_restore_rejects_expired_token() {
		list( , , $token ) = $this->seed_with_token( 'abandoned', time() - 10 );

		$result = WCR_Token::validate_restore( $token );
		$this->assertFalse( $result['ok'] );
		$this->assertSame( 'expired', $result['code'] );
	}

	/**
	 * A restore against a cart with no items is rejected as empty_cart.
	 *
	 * @return void
	 */
	public function test_restore_rejects_empty_cart() {
		global $wpdb;
		list( $cart_id, , $token ) = $this->seed_with_token();

		$wpdb->update( wcr_table( 'carts' ), array( 'cart_contents' => wp_json_encode( array() ) ), array( 'id' => $cart_id ) );

		$result = WCR_Token::validate_restore( $token );
		$this->assertFalse( $result['ok'] );
		$this->assertSame( 'empty_cart', $result['code'] );
	}

	/**
	 * Unsubscribe deliberately ignores expiry and single-use so an old email
	 * still works, even when the same token would be rejected for restore.
	 *
	 * @return void
	 */
	public function test_unsubscribe_token_valid_despite_expiry_and_reuse() {
		global $wpdb;
		list( , $send_id, $token ) = $this->seed_with_token( 'abandoned', time() - HOUR_IN_SECONDS );

		// Mark the token already used, as a successful restore would.
		$wpdb->update( wcr_table( 'sends' ), array( 'token_used_at' => wcr_now() ), array( 'id' => $send_id ) );

		// Restore rejects it: expiry is checked before single-use.
		$restore = WCR_Token::validate_restore( $token );
		$this->assertFalse( $restore['ok'] );
		$this->assertSame( 'expired', $restore['code'] );

		// Unsubscribe still validates the same token.
		$unsub = WCR_Token::validate_unsubscribe( $token );
		$this->assertTrue( $unsub['ok'] );
		$this->assertSame( $send_id, (int) $unsub['send']->id );
	}

	/**
	 * A tampered token is rejected as bad signature.
	 *
	 * @return void
	 */
	public function test_restore_rejects_tampered_token() {
		list( , , $token ) = $this->seed_with_token();
		$parts             = explode( '.', $token );
		$parts[3]          = str_repeat( '0', 64 );

		$result = WCR_Token::validate_restore( implode( '.', $parts ) );
		$this->assertFalse( $result['ok'] );
		$this->assertSame( 'bad_signature', $result['code'] );
	}

	/**
	 * Unsubscribe sets the cart unsubscribed, cancels sends, and records the opt-out. Idempotent.
	 *
	 * @return void
	 */
	public function test_unsubscribe_cancels_and_records_optout() {
		global $wpdb;

		$now = wcr_now();
		$wpdb->insert(
			wcr_table( 'carts' ),
			array(
				'cart_key'         => 'key-unsub',
				'email'            => 'bye@example.com',
				'consent'          => 1,
				'cart_contents'    => wp_json_encode(
					array(
						array(
							'product_id' => 1,
							'quantity'   => 1,
						),
					)
				),
				'cart_total'       => 3.0,
				'currency'         => 'USD',
				'status'           => 'abandoned',
				'last_activity_at' => $now,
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
				'status'        => 'scheduled',
				'scheduled_for' => $now,
				'created_at'    => $now,
				'updated_at'    => $now,
			)
		);

		$sends_table   = wcr_table( 'sends' );
		$optouts_table = wcr_table( 'optouts' );

		$cart      = wcr_get_cart( $cart_id );
		$endpoints = new WCR_Endpoints();
		$endpoints->apply_unsubscribe( $cart );

		$this->assertSame( 'unsubscribed', wcr_get_cart( $cart_id )->status );
		$this->assertTrue( wcr_is_opted_out( 'bye@example.com' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test assertion.
		$pending = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$sends_table} WHERE cart_id = %d AND status = %s", $cart_id, 'scheduled' ) );
		$this->assertSame( 0, $pending );

		// Idempotent: running again does not error or duplicate opt-outs.
		$endpoints->apply_unsubscribe( wcr_get_cart( $cart_id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test assertion.
		$optouts = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$optouts_table} WHERE email_hash = %s", wcr_email_hash( 'bye@example.com' ) ) );
		$this->assertSame( 1, $optouts );
	}

	/**
	 * A GET or HEAD on the unsubscribe link only asks for confirmation.
	 *
	 * Link scanners and mail prefetchers follow every link with GET; none of them
	 * may unsubscribe the shopper.
	 *
	 * @return void
	 */
	public function test_unsubscribe_get_and_head_change_nothing() {
		list( $cart_id, , $token ) = $this->seed_with_token();
		$endpoints                 = new WCR_Endpoints();

		$this->assertSame( 'confirm', $endpoints->process_unsubscribe( $token, 'GET' ) );
		$this->assertSame( 'confirm', $endpoints->process_unsubscribe( $token, 'HEAD' ) );

		$this->assertSame( 'abandoned', wcr_get_cart( $cart_id )->status );
		$this->assertFalse( wcr_is_opted_out( 'shopper@example.com' ) );
	}

	/**
	 * A POST, from the confirmation form or a one-click client, unsubscribes. Idempotent.
	 *
	 * @return void
	 */
	public function test_unsubscribe_post_applies_and_is_idempotent() {
		list( $cart_id, , $token ) = $this->seed_with_token();
		$endpoints                 = new WCR_Endpoints();

		$this->assertSame( 'done', $endpoints->process_unsubscribe( $token, 'POST' ) );
		$this->assertSame( 'unsubscribed', wcr_get_cart( $cart_id )->status );
		$this->assertTrue( wcr_is_opted_out( 'shopper@example.com' ) );

		$this->assertSame( 'done', $endpoints->process_unsubscribe( $token, 'POST' ) );
		$this->assertSame( 'done', $endpoints->process_unsubscribe( $token, 'GET' ), 'An already unsubscribed shopper sees the confirmation, not the form.' );
	}

	/**
	 * Unsubscribing from an older email after the cart was recovered keeps the recovery.
	 *
	 * The shopper is opted out, but the cart stays recovered: the retention purge
	 * deletes every cart that is not recovered or anonymized, so a status change
	 * here would erase the recovered order and its revenue from the report.
	 *
	 * @return void
	 */
	public function test_unsubscribe_keeps_a_recovered_cart_recovered() {
		global $wpdb;

		list( $cart_id, , $token ) = $this->seed_with_token( 'recovered' );
		$wpdb->update(
			wcr_table( 'carts' ),
			array(
				'recovered_order_id' => 123,
				'recovered_total'    => 5.0,
				'recovered_at'       => wcr_now(),
			),
			array( 'id' => $cart_id )
		);
		$endpoints = new WCR_Endpoints();

		$this->assertSame( 'confirm', $endpoints->process_unsubscribe( $token, 'GET' ) );
		$this->assertSame( 'done', $endpoints->process_unsubscribe( $token, 'POST' ) );

		$cart = wcr_get_cart( $cart_id );
		$this->assertSame( 'recovered', $cart->status );
		$this->assertSame( 123, (int) $cart->recovered_order_id );
		$this->assertTrue( wcr_is_opted_out( 'shopper@example.com' ) );
		$this->assertSame( 'done', $endpoints->process_unsubscribe( $token, 'GET' ) );
	}

	/**
	 * A cart closed by an order stays completed; only the opt-out is recorded.
	 *
	 * @return void
	 */
	public function test_unsubscribe_leaves_a_completed_cart_completed() {
		list( $cart_id, , $token ) = $this->seed_with_token( 'completed' );
		$endpoints                 = new WCR_Endpoints();

		$this->assertSame( 'done', $endpoints->process_unsubscribe( $token, 'POST' ) );

		$this->assertSame( 'completed', wcr_get_cart( $cart_id )->status );
		$this->assertTrue( wcr_is_opted_out( 'shopper@example.com' ) );
	}

	/**
	 * An invalid token never reaches the form or the opt-out list, whatever the method.
	 *
	 * @return void
	 */
	public function test_unsubscribe_invalid_token_for_any_method() {
		list( $cart_id, , $token ) = $this->seed_with_token();
		$parts                     = explode( '.', $token );
		$parts[3]                  = str_repeat( '0', 64 );
		$forged                    = implode( '.', $parts );
		$endpoints                 = new WCR_Endpoints();

		$this->assertSame( 'invalid', $endpoints->process_unsubscribe( $forged, 'GET' ) );
		$this->assertSame( 'invalid', $endpoints->process_unsubscribe( $forged, 'POST' ) );
		$this->assertSame( 'abandoned', wcr_get_cart( $cart_id )->status );
		$this->assertFalse( wcr_is_opted_out( 'shopper@example.com' ) );
	}
}
