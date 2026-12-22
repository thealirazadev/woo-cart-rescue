<?php
/**
 * Integration tests for registering the recurring actions.
 *
 * No-op unless the WordPress test suite is loaded.
 *
 * @package Woo_Cart_Rescue
 */

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	return;
}

/**
 * Covers WCR_Install::schedule_actions().
 */
class WCR_Test_Schedule_Actions extends WP_UnitTestCase {

	/**
	 * A deleted sweep or cleanup action is scheduled again, and only once.
	 *
	 * @return void
	 */
	public function test_missing_recurring_actions_are_restored_once() {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			$this->markTestSkipped( 'WooCommerce is not loaded.' );
		}

		foreach ( array( 'wcr_abandonment_sweep', 'wcr_retention_cleanup' ) as $hook ) {
			as_unschedule_all_actions( $hook, array(), 'woo-cart-rescue' );
			$this->assertFalse( as_next_scheduled_action( $hook, array(), 'woo-cart-rescue' ) );
		}

		WCR_Install::schedule_actions();
		WCR_Install::schedule_actions();

		foreach ( array( 'wcr_abandonment_sweep', 'wcr_retention_cleanup' ) as $hook ) {
			$pending = as_get_scheduled_actions(
				array(
					'hook'     => $hook,
					'group'    => 'woo-cart-rescue',
					'status'   => ActionScheduler_Store::STATUS_PENDING,
					'per_page' => -1,
				),
				'ids'
			);

			$this->assertCount( 1, $pending, $hook );
		}
	}

	/**
	 * Deactivation removes the recurring actions so nothing runs without a callback.
	 *
	 * @return void
	 */
	public function test_deactivation_unschedules_the_recurring_actions() {
		if ( ! function_exists( 'as_next_scheduled_action' ) ) {
			$this->markTestSkipped( 'WooCommerce is not loaded.' );
		}

		WCR_Install::schedule_actions();
		wcr_deactivate();

		foreach ( array( 'wcr_abandonment_sweep', 'wcr_retention_cleanup' ) as $hook ) {
			$this->assertFalse( as_next_scheduled_action( $hook, array(), 'woo-cart-rescue' ), $hook );
		}
	}
}
