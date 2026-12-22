<?php
/**
 * Integration tests for the versioned migrations.
 *
 * No-op unless the WordPress test suite is loaded.
 *
 * @package Woo_Cart_Rescue
 */

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	return;
}

/**
 * Covers WCR_Install::run_migrations().
 */
class WCR_Test_Migrations extends WP_UnitTestCase {

	/**
	 * Whether an option is in the autoloaded set read on every request.
	 *
	 * @param string $name Option name.
	 * @return bool
	 */
	protected function is_autoloaded( $name ) {
		wp_cache_delete( 'alloptions', 'options' );

		return array_key_exists( $name, wp_load_alloptions( true ) );
	}

	/**
	 * A site upgraded from schema 3 reaches the current version with the version option autoloaded.
	 *
	 * The option is read on every request, so leaving it out of the autoloaded set cost a query
	 * per page load.
	 *
	 * @return void
	 */
	public function test_upgrade_autoloads_the_version_option() {
		update_option( 'wcr_db_version', 3, false );
		$this->assertFalse( $this->is_autoloaded( 'wcr_db_version' ) );

		WCR_Install::run_migrations();

		$this->assertSame( WCR_Install::DB_VERSION, (int) get_option( 'wcr_db_version' ) );
		$this->assertTrue( $this->is_autoloaded( 'wcr_db_version' ) );
	}

	/**
	 * A fresh install stores the version option autoloaded.
	 *
	 * @return void
	 */
	public function test_fresh_install_autoloads_the_version_option() {
		delete_option( 'wcr_db_version' );

		WCR_Install::run_migrations();

		$this->assertSame( WCR_Install::DB_VERSION, (int) get_option( 'wcr_db_version' ) );
		$this->assertTrue( $this->is_autoloaded( 'wcr_db_version' ) );
	}
}
