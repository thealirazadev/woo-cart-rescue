<?php
/**
 * Unit tests for the stale-send requeue decision.
 *
 * Pure PHP, no WordPress load required.
 *
 * @package Woo_Cart_Rescue
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/includes/class-wcr-stale-sends.php';

/**
 * Covers WCR_Stale_Sends::should_requeue().
 */
class WCR_Test_Stale_Send_Policy extends TestCase {

	/**
	 * A first stall on a still-abandoned, mailable cart is requeued.
	 *
	 * @return void
	 */
	public function test_first_stall_on_abandoned_cart_is_requeued() {
		$this->assertTrue( WCR_Stale_Sends::should_requeue( 0, 'abandoned', true ) );
	}

	/**
	 * A send that already stalled before is not requeued again.
	 *
	 * @return void
	 */
	public function test_repeat_stall_is_not_requeued() {
		$this->assertFalse( WCR_Stale_Sends::should_requeue( WCR_Stale_Sends::MAX_REQUEUES, 'abandoned', true ) );
		$this->assertFalse( WCR_Stale_Sends::should_requeue( WCR_Stale_Sends::MAX_REQUEUES + 3, 'abandoned', true ) );
	}

	/**
	 * A cart that moved on, or vanished, is not requeued.
	 *
	 * @return void
	 */
	public function test_cart_no_longer_abandoned_is_not_requeued() {
		foreach ( array( 'active', 'recovered', 'completed', 'unsubscribed', 'anonymized', '' ) as $status ) {
			$this->assertFalse( WCR_Stale_Sends::should_requeue( 0, $status, true ), $status );
		}
	}

	/**
	 * An opted-out or missing address is not requeued.
	 *
	 * @return void
	 */
	public function test_unmailable_cart_is_not_requeued() {
		$this->assertFalse( WCR_Stale_Sends::should_requeue( 0, 'abandoned', false ) );
	}
}
