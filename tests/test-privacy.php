<?php
/**
 * Integration tests for the retention cleanup, exporter, and eraser.
 *
 * No-op unless the WordPress test suite is loaded.
 *
 * @package Woo_Cart_Rescue
 */

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	return;
}

/**
 * Covers purge, anonymization, and the privacy tools.
 */
class WCR_Test_Privacy extends WP_UnitTestCase {

	/**
	 * Resets settings before each test.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		update_option( 'wcr_settings', array_merge( wcr_default_settings(), array( 'retention_days' => 30 ) ) );
	}

	/**
	 * Inserts a cart with a given age and status.
	 *
	 * @param string $status    Cart status.
	 * @param int    $days_ago  Age in days for last_activity_at and recovered_at.
	 * @param string $email     Cart email.
	 * @return int
	 */
	protected function seed_cart( $status, $days_ago, $email = 'shopper@example.com' ) {
		global $wpdb;

		$stamp = gmdate( 'Y-m-d H:i:s', time() - ( $days_ago * DAY_IN_SECONDS ) );

		$wpdb->insert(
			wcr_table( 'carts' ),
			array(
				'cart_key'         => 'key-' . wp_generate_password( 8, false ),
				'email'            => $email,
				'consent'          => 1,
				'cart_contents'    => wp_json_encode(
					array(
						array(
							'product_id' => 1,
							'quantity'   => 1,
						),
					)
				),
				'cart_total'       => 9.0,
				'currency'         => 'USD',
				'status'           => $status,
				'recovered_at'     => 'recovered' === $status ? $stamp : null,
				'last_activity_at' => $stamp,
				'created_at'       => $stamp,
				'updated_at'       => $stamp,
			)
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Stale non-recovered carts and their sends and events are purged.
	 *
	 * @return void
	 */
	public function test_purges_stale_non_recovered() {
		global $wpdb;
		$cart_id = $this->seed_cart( 'abandoned', 40 );

		$wpdb->insert(
			wcr_table( 'sends' ),
			array(
				'cart_id'       => $cart_id,
				'step'          => 1,
				'status'        => 'sent',
				'scheduled_for' => wcr_now(),
				'created_at'    => wcr_now(),
				'updated_at'    => wcr_now(),
			)
		);
		wcr_log_event( $cart_id, null, 'abandoned' );

		( new WCR_Privacy() )->cleanup();

		$sends_table = wcr_table( 'sends' );
		$this->assertNull( wcr_get_cart( $cart_id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test assertion.
		$sends = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$sends_table} WHERE cart_id = %d", $cart_id ) );
		$this->assertSame( 0, $sends );
	}

	/**
	 * Purging a cart also unschedules the queued send action for it.
	 *
	 * Left queued, the action would run after its send row was deleted.
	 *
	 * @return void
	 */
	public function test_purge_unschedules_pending_send_actions() {
		global $wpdb;

		$cart_id = $this->seed_cart( 'abandoned', 40 );

		$wpdb->insert(
			wcr_table( 'sends' ),
			array(
				'cart_id'       => $cart_id,
				'step'          => 2,
				'status'        => 'scheduled',
				'scheduled_for' => wcr_now(),
				'created_at'    => wcr_now(),
				'updated_at'    => wcr_now(),
			)
		);
		$send_id = (int) $wpdb->insert_id;

		as_schedule_single_action( time() + HOUR_IN_SECONDS, 'wcr_send_step', array( $send_id ), 'woo-cart-rescue' );
		$this->assertNotFalse( as_next_scheduled_action( 'wcr_send_step', array( $send_id ), 'woo-cart-rescue' ) );

		( new WCR_Privacy() )->cleanup();

		$this->assertNull( wcr_get_cart( $cart_id ) );
		$this->assertFalse( as_next_scheduled_action( 'wcr_send_step', array( $send_id ), 'woo-cart-rescue' ) );
	}

	/**
	 * A backlog larger than one purge batch is still cleared in a single run.
	 *
	 * @return void
	 */
	public function test_purge_clears_more_than_one_batch() {
		global $wpdb;

		$table = wcr_table( 'carts' );
		$stamp = gmdate( 'Y-m-d H:i:s', time() - ( 40 * DAY_IN_SECONDS ) );
		$count = WCR_Privacy::PURGE_BATCH + 3;
		$rows  = array();

		for ( $i = 0; $i < $count; $i++ ) {
			$rows[] = $wpdb->prepare( '(%s, %s, 1, %s, %s, %s, %s)', 'bulk-' . $i, 'bulk@example.com', 'abandoned', $stamp, $stamp, $stamp );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Test fixture; every row was prepared above.
		$wpdb->query( "INSERT INTO {$table} (cart_key, email, consent, status, last_activity_at, created_at, updated_at) VALUES " . implode( ', ', $rows ) );

		$keep = $this->seed_cart( 'abandoned', 1 );

		( new WCR_Privacy() )->cleanup();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test assertion.
		$left = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE cart_key LIKE 'bulk-%'" );

		$this->assertSame( 0, $left );
		$this->assertNotNull( wcr_get_cart( $keep ) );
	}

	/**
	 * Recent non-recovered carts are kept.
	 *
	 * @return void
	 */
	public function test_keeps_recent_carts() {
		$cart_id = $this->seed_cart( 'abandoned', 1 );

		( new WCR_Privacy() )->cleanup();

		$this->assertNotNull( wcr_get_cart( $cart_id ) );
	}

	/**
	 * Stale recovered carts are anonymized, keeping totals.
	 *
	 * @return void
	 */
	public function test_anonymizes_stale_recovered() {
		$cart_id = $this->seed_cart( 'recovered', 40 );

		( new WCR_Privacy() )->cleanup();

		$cart = wcr_get_cart( $cart_id );
		$this->assertSame( 'anonymized', $cart->status );
		$this->assertNull( $cart->email );
		$this->assertNull( $cart->cart_contents );
	}

	/**
	 * The exporter returns cart records for an email.
	 *
	 * @return void
	 */
	public function test_exporter_returns_records() {
		$this->seed_cart( 'abandoned', 1, 'export@example.com' );

		$result = ( new WCR_Privacy() )->export_personal_data( 'export@example.com' );

		$this->assertTrue( $result['done'] );
		$this->assertNotEmpty( $result['data'] );
	}

	/**
	 * The exporter includes the stored cart contents, the user's own data.
	 *
	 * @return void
	 */
	public function test_exporter_includes_cart_contents() {
		$this->seed_cart( 'abandoned', 1, 'contents@example.com' );

		$result = ( new WCR_Privacy() )->export_personal_data( 'contents@example.com' );

		$fields = array();

		foreach ( $result['data'] as $group ) {
			foreach ( $group['data'] as $field ) {
				$fields[ $field['name'] ] = $field['value'];
			}
		}

		$this->assertArrayHasKey( 'Cart contents', $fields );
		$this->assertNotEmpty( $fields['Cart contents'] );
	}

	/**
	 * A recovered cart still within the retention window is not anonymized.
	 *
	 * @return void
	 */
	public function test_keeps_recent_recovered() {
		$cart_id = $this->seed_cart( 'recovered', 1, 'recent-recovered@example.com' );

		( new WCR_Privacy() )->cleanup();

		$cart = wcr_get_cart( $cart_id );
		$this->assertSame( 'recovered', $cart->status );
		$this->assertSame( 'recent-recovered@example.com', $cart->email );
	}

	/**
	 * Erasing an open cart cancels its queued reminder and unschedules the action.
	 *
	 * @return void
	 */
	public function test_eraser_cancels_pending_sends() {
		global $wpdb;

		$cart_id = $this->seed_cart( 'abandoned', 1, 'erase-queued@example.com' );
		$send_id = wcr_enqueue_send( $cart_id, 1, gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ) );

		$this->assertGreaterThan( 0, $send_id );
		$this->assertNotFalse( as_next_scheduled_action( 'wcr_send_step', array( $send_id ), 'woo-cart-rescue' ) );

		( new WCR_Privacy() )->erase_personal_data( 'erase-queued@example.com' );

		$this->assertSame( 'cancelled', wcr_get_send( $send_id )->status );
		$this->assertFalse( as_next_scheduled_action( 'wcr_send_step', array( $send_id ), 'woo-cart-rescue' ) );
	}

	/**
	 * After erasure the exporter returns nothing for that address.
	 *
	 * @return void
	 */
	public function test_export_is_empty_after_erase() {
		$this->seed_cart( 'abandoned', 1, 'gone@example.com' );

		( new WCR_Privacy() )->erase_personal_data( 'gone@example.com' );

		$result = ( new WCR_Privacy() )->export_personal_data( 'gone@example.com' );

		$this->assertTrue( $result['done'] );
		$this->assertSame( array(), $result['data'] );
	}

	/**
	 * The eraser anonymizes cart records for an email.
	 *
	 * @return void
	 */
	public function test_eraser_anonymizes_records() {
		$cart_id = $this->seed_cart( 'abandoned', 1, 'erase@example.com' );

		$result = ( new WCR_Privacy() )->erase_personal_data( 'erase@example.com' );

		$this->assertTrue( $result['items_removed'] );
		$this->assertSame( 'anonymized', wcr_get_cart( $cart_id )->status );
		$this->assertNull( wcr_get_cart( $cart_id )->email );
	}
}
