<?php
/**
 * Unit tests for purchase detection: which orders stop a recovery sequence.
 *
 * The query tests run in unit mode only, against the recording wc_get_orders()
 * stub in wp-stubs.php, and skip themselves in integration mode; the status
 * list test runs in both. The integration suite covers the same rules against
 * real WooCommerce orders in test-abandonment.php, test-sender.php, and
 * test-orders.php.
 *
 * @package Woo_Cart_Rescue
 */

use PHPUnit\Framework\TestCase;

/**
 * Covers wcr_purchase_order_statuses() and wcr_customer_has_order_since().
 */
class WCR_Test_Purchase_Orders extends TestCase {

	/**
	 * Resets the recorded queries and the stub result.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['wcr_test_order_queries'] = array();
		$GLOBALS['wcr_test_order_result']  = array();
	}

	/**
	 * Skips a test that reads the recording wc_get_orders() stub.
	 *
	 * In integration mode real WooCommerce provides wc_get_orders(), so nothing is
	 * recorded. A top-level `return` guard cannot keep this class out of that run:
	 * PHP binds a top-level class whose parent is already loaded at compile time,
	 * before the return executes.
	 *
	 * @return void
	 */
	protected function require_order_stub() {
		if ( class_exists( 'WP_UnitTestCase' ) ) {
			$this->markTestSkipped( 'Unit mode only: reads the recording wc_get_orders() stub.' );
		}
	}

	/**
	 * Paid statuses and on-hold count; drafts, pending, failed, and cancelled do not.
	 *
	 * @return void
	 */
	public function test_default_statuses_are_real_purchases_only() {
		$statuses = wcr_purchase_order_statuses();

		$this->assertContains( 'processing', $statuses );
		$this->assertContains( 'completed', $statuses );
		$this->assertContains( 'on-hold', $statuses );

		foreach ( array( 'checkout-draft', 'pending', 'failed', 'cancelled', 'refunded' ) as $not_a_purchase ) {
			$this->assertNotContains( $not_a_purchase, $statuses );
		}
	}

	/**
	 * The query matches the user id and the email together, from the capture time on.
	 *
	 * @return void
	 */
	public function test_query_matches_user_and_email_since_capture() {
		$this->require_order_stub();

		$GLOBALS['wcr_test_order_result'] = array( 99 );

		$found = wcr_customer_has_order_since( ' member@example.com ', 7, '2026-01-02 03:04:05' );

		$this->assertTrue( $found );
		$this->assertCount( 1, $GLOBALS['wcr_test_order_queries'] );

		$args = $GLOBALS['wcr_test_order_queries'][0];

		$this->assertSame( array( 7, 'member@example.com' ), $args['customer'] );
		$this->assertSame( '>=' . gmmktime( 3, 4, 5, 1, 2, 2026 ), $args['date_created'] );
		$this->assertSame( 'shop_order', $args['type'] );
		$this->assertSame( wcr_purchase_order_statuses(), $args['status'] );
		$this->assertSame( 1, $args['limit'] );
	}

	/**
	 * A guest cart queries by email only.
	 *
	 * @return void
	 */
	public function test_guest_queries_by_email_only() {
		$this->require_order_stub();

		$this->assertFalse( wcr_customer_has_order_since( 'guest@example.com', 0, '2026-01-02 03:04:05' ) );
		$this->assertSame( array( 'guest@example.com' ), $GLOBALS['wcr_test_order_queries'][0]['customer'] );
	}

	/**
	 * With no customer or no usable capture time nothing is queried.
	 *
	 * An unparseable time must not widen into "any order ever", which would close
	 * every cart for a returning customer.
	 *
	 * @return void
	 */
	public function test_missing_customer_or_time_never_queries() {
		$this->require_order_stub();

		$GLOBALS['wcr_test_order_result'] = array( 99 );

		$this->assertFalse( wcr_customer_has_order_since( '', 0, '2026-01-02 03:04:05' ) );
		$this->assertFalse( wcr_customer_has_order_since( 'a@example.com', 0, '' ) );
		$this->assertFalse( wcr_customer_has_order_since( 'a@example.com', 0, 'not a date' ) );
		$this->assertSame( array(), $GLOBALS['wcr_test_order_queries'] );
	}
}
