<?php
/**
 * Integration tests for the report aggregation queries.
 *
 * No-op unless the WordPress test suite is loaded.
 *
 * @package Woo_Cart_Rescue
 */

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	return;
}

/**
 * Covers WCR_Admin::get_report_data() figures.
 */
class WCR_Test_Report extends WP_UnitTestCase {

	/**
	 * Seeds an abandoned event, a sent send, and a recovered cart in-range.
	 *
	 * @return void
	 */
	protected function seed_range() {
		global $wpdb;

		$now = wcr_now();

		$wpdb->insert(
			wcr_table( 'carts' ),
			array(
				'cart_key'           => 'key-report',
				'email'              => 'r@example.com',
				'consent'            => 1,
				'cart_contents'      => wp_json_encode( array( array( 'product_id' => 1 ) ) ),
				'cart_total'         => 50.0,
				'currency'           => 'USD',
				'status'             => 'recovered',
				'recovered_order_id' => 123,
				'recovered_total'    => 50.0,
				'recovered_at'       => $now,
				'last_activity_at'   => $now,
				'created_at'         => $now,
				'updated_at'         => $now,
			)
		);
		$cart_id = (int) $wpdb->insert_id;

		wcr_log_event( $cart_id, null, 'abandoned' );

		$wpdb->insert(
			wcr_table( 'sends' ),
			array(
				'cart_id'       => $cart_id,
				'step'          => 1,
				'status'        => 'sent',
				'scheduled_for' => $now,
				'sent_at'       => $now,
				'created_at'    => $now,
				'updated_at'    => $now,
			)
		);
	}

	/**
	 * The report counts abandoned, sent, recovered, and revenue in range.
	 *
	 * @return void
	 */
	public function test_report_totals_match_seeded_rows() {
		$this->seed_range();

		$admin = new WCR_Admin();
		$data  = $admin->get_report_data( gmdate( 'Y-m-d' ), gmdate( 'Y-m-d' ) );

		$this->assertTrue( $data['has_data'] );
		$this->assertSame( 1, $data['abandoned'] );
		$this->assertSame( 1, $data['sent_by_step'][1] );
		$this->assertSame( 1, $data['recovered'] );
		$this->assertEquals( 50.0, $data['revenue'] );
		$this->assertSame( 100.0, $data['rate'] );
	}

	/**
	 * Inserts a recovered cart captured in the given currency.
	 *
	 * @param string $key      Unique cart key.
	 * @param string $currency Currency code.
	 * @param float  $total    Recovered order total.
	 * @return void
	 */
	protected function seed_recovered( $key, $currency, $total ) {
		global $wpdb;

		$now = wcr_now();

		$wpdb->insert(
			wcr_table( 'carts' ),
			array(
				'cart_key'           => $key,
				'email'              => $key . '@example.com',
				'consent'            => 1,
				'cart_total'         => $total,
				'currency'           => $currency,
				'status'             => 'recovered',
				'recovered_order_id' => 900,
				'recovered_total'    => $total,
				'recovered_at'       => $now,
				'last_activity_at'   => $now,
				'created_at'         => $now,
				'updated_at'         => $now,
			)
		);
	}

	/**
	 * Revenue recovered in different currencies is reported per currency, never summed.
	 *
	 * @return void
	 */
	public function test_revenue_is_split_by_currency() {
		$this->seed_recovered( 'usd-1', 'USD', 50.0 );
		$this->seed_recovered( 'usd-2', 'USD', 25.0 );
		$this->seed_recovered( 'eur-1', 'EUR', 20.0 );

		$data = ( new WCR_Admin() )->get_report_data( gmdate( 'Y-m-d' ), gmdate( 'Y-m-d' ) );

		$this->assertEquals(
			array(
				'EUR' => 20.0,
				'USD' => 75.0,
			),
			$data['revenue_by_currency']
		);

		$render = new ReflectionMethod( WCR_Admin::class, 'render_report_tab' );
		$render->setAccessible( true );

		ob_start();
		$render->invoke( new WCR_Admin() );
		$html = ob_get_clean();

		$this->assertStringContainsString( wp_kses_post( wc_price( 20.0, array( 'currency' => 'EUR' ) ) ), $html );
		$this->assertStringContainsString( wp_kses_post( wc_price( 75.0, array( 'currency' => 'USD' ) ) ), $html );
		$this->assertStringNotContainsString( wp_kses_post( wc_price( 95.0 ) ), $html );
	}

	/**
	 * An empty range reports no data.
	 *
	 * @return void
	 */
	public function test_empty_range_has_no_data() {
		$admin = new WCR_Admin();
		$data  = $admin->get_report_data( '2000-01-01', '2000-01-02' );

		$this->assertFalse( $data['has_data'] );
		$this->assertSame( 0, $data['recovered'] );
	}

	/**
	 * A date range entered backwards is swapped instead of reporting no activity.
	 *
	 * @return void
	 */
	public function test_backwards_range_is_swapped() {
		$this->seed_recovered( 'swap-1', 'USD', 30.0 );

		$_GET['wcr_from'] = gmdate( 'Y-m-d', time() + DAY_IN_SECONDS );
		$_GET['wcr_to']   = gmdate( 'Y-m-d', time() - DAY_IN_SECONDS );

		$render = new ReflectionMethod( WCR_Admin::class, 'render_report_tab' );
		$render->setAccessible( true );

		ob_start();
		$render->invoke( new WCR_Admin() );
		$html = ob_get_clean();

		unset( $_GET['wcr_from'], $_GET['wcr_to'] );

		$this->assertStringContainsString( 'name="wcr_from" value="' . gmdate( 'Y-m-d', time() - DAY_IN_SECONDS ) . '"', $html );
		$this->assertStringContainsString( 'name="wcr_to" value="' . gmdate( 'Y-m-d', time() + DAY_IN_SECONDS ) . '"', $html );
		$this->assertStringNotContainsString( 'No cart activity in this range yet.', $html );
	}
}
