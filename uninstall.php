<?php
/**
 * Uninstall routine: drops tables, deletes options, and unschedules actions.
 *
 * On a multisite network WordPress runs this file once, on the site the plugin is deleted from,
 * while every site that loaded the plugin has its own tables and options, so every site is
 * cleaned.
 *
 * @package Woo_Cart_Rescue
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( ! function_exists( 'wcr_uninstall_site' ) ) {
	/**
	 * Removes the plugin's tables, options, and scheduled actions from the current site.
	 *
	 * @return void
	 */
	function wcr_uninstall_site() {
		global $wpdb;

		$wcr_tables = array( 'wcr_carts', 'wcr_sends', 'wcr_events', 'wcr_optouts' );

		foreach ( $wcr_tables as $wcr_table ) {
			$wcr_table_name = $wpdb->prefix . $wcr_table;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted prefixed table name; identifiers cannot be bound.
			$wpdb->query( "DROP TABLE IF EXISTS `{$wcr_table_name}`" );
		}

		$wcr_options = array(
			'wcr_settings',
			'wcr_db_version',
			'wcr_token_secret',
			'woocommerce_wcr_recovery_step_1_settings',
			'woocommerce_wcr_recovery_step_2_settings',
			'woocommerce_wcr_recovery_step_3_settings',
		);

		foreach ( $wcr_options as $wcr_option ) {
			delete_option( $wcr_option );
		}

		delete_transient( 'wcr_activation_blocked' );

		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			foreach ( array( 'wcr_abandonment_sweep', 'wcr_send_step', 'wcr_retention_cleanup' ) as $wcr_hook ) {
				as_unschedule_all_actions( $wcr_hook, array(), 'woo-cart-rescue' );
			}
		}
	}
}

if ( ! function_exists( 'wcr_uninstall_network' ) ) {
	/**
	 * Runs the per-site cleanup on every site of every network, in batches of site ids.
	 *
	 * @param int $batch_size Number of site ids fetched per query.
	 * @return void
	 */
	function wcr_uninstall_network( $batch_size = 100 ) {
		$batch_size = max( 1, absint( $batch_size ) );
		$offset     = 0;

		do {
			$site_ids = get_sites(
				array(
					'fields'                 => 'ids',
					'number'                 => $batch_size,
					'offset'                 => $offset,
					'orderby'                => 'id',
					'order'                  => 'ASC',
					'update_site_meta_cache' => false,
				)
			);

			foreach ( $site_ids as $site_id ) {
				switch_to_blog( $site_id );
				wcr_uninstall_site();
				restore_current_blog();
			}

			$fetched = count( $site_ids );
			$offset += $batch_size;
		} while ( $fetched === $batch_size );
	}
}

if ( is_multisite() ) {
	wcr_uninstall_network();
} else {
	wcr_uninstall_site();
}
