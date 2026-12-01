<?php
/**
 * Unit tests for the send retry backoff.
 *
 * Pure PHP, no WordPress load required.
 *
 * @package Woo_Cart_Rescue
 */

use PHPUnit\Framework\TestCase;

/**
 * Covers wcr_send_retry_delay().
 */
class WCR_Test_Retry_Delay extends TestCase {

	/**
	 * The delay grows with each failed attempt.
	 *
	 * @return void
	 */
	public function test_delay_grows_per_attempt() {
		$this->assertSame( 15, wcr_send_retry_delay( 1, 5 ) );
		$this->assertSame( 60, wcr_send_retry_delay( 2, 5 ) );
		$this->assertSame( 240, wcr_send_retry_delay( 3, 5 ) );
		$this->assertSame( 240, wcr_send_retry_delay( 4, 5 ) );
	}

	/**
	 * No retry is due once the failed attempt reaches the maximum.
	 *
	 * @return void
	 */
	public function test_no_retry_at_or_past_the_maximum() {
		$this->assertSame( 60, wcr_send_retry_delay( 2, 3 ) );
		$this->assertSame( 0, wcr_send_retry_delay( 3, 3 ) );
		$this->assertSame( 0, wcr_send_retry_delay( 4, 3 ) );
		$this->assertSame( 0, wcr_send_retry_delay( 1, 1 ) );
	}

	/**
	 * Nonsense input never schedules a retry.
	 *
	 * @return void
	 */
	public function test_invalid_attempt_never_retries() {
		$this->assertSame( 0, wcr_send_retry_delay( 0, 3 ) );
		$this->assertSame( 0, wcr_send_retry_delay( -1, 3 ) );
	}
}
