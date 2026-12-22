<?php
/**
 * Plugin orchestrator: instantiates components and registers their hooks.
 *
 * @package Woo_Cart_Rescue
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wires the plugin's components together.
 */
class WCR_Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var WCR_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Returns the shared instance.
	 *
	 * @return WCR_Plugin
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Private constructor for the singleton.
	 */
	private function __construct() {}

	/**
	 * Loads component classes and registers their hooks.
	 *
	 * @return void
	 */
	public function register_hooks() {
		$this->load_dependencies();

		if ( class_exists( 'WCR_Install' ) ) {
			WCR_Install::run_migrations();

			// Activation schedules the sweep and the retention cleanup only on the site it runs on,
			// and a deleted recurring action never comes back, so admin page loads restore them.
			if ( is_admin() && ! wp_doing_ajax() ) {
				add_action( 'admin_init', array( 'WCR_Install', 'schedule_actions' ) );
			}
		}

		$this->init_components();
	}

	/**
	 * Instantiates components and registers their hooks.
	 *
	 * @return void
	 */
	private function init_components() {
		if ( class_exists( 'WCR_Capture' ) ) {
			$wcr_capture = new WCR_Capture();
			$wcr_capture->register();
		}

		if ( class_exists( 'WCR_Abandonment' ) ) {
			$wcr_abandonment = new WCR_Abandonment();
			$wcr_abandonment->register();
		}

		if ( class_exists( 'WCR_Sender' ) ) {
			$wcr_sender = new WCR_Sender();
			$wcr_sender->register();
		}

		if ( class_exists( 'WCR_Stale_Sends' ) ) {
			$wcr_stale_sends = new WCR_Stale_Sends();
			$wcr_stale_sends->register();
		}

		add_filter( 'woocommerce_email_classes', array( $this, 'register_recovery_emails' ) );

		if ( class_exists( 'WCR_Endpoints' ) ) {
			$wcr_endpoints = new WCR_Endpoints();
			$wcr_endpoints->register();
		}

		if ( class_exists( 'WCR_Orders' ) ) {
			$wcr_orders = new WCR_Orders();
			$wcr_orders->register();
		}

		if ( class_exists( 'WCR_Privacy' ) ) {
			$wcr_privacy = new WCR_Privacy();
			$wcr_privacy->register();
		}

		if ( is_admin() && class_exists( 'WCR_Admin' ) ) {
			$wcr_admin = new WCR_Admin();
			$wcr_admin->register();
		}
	}

	/**
	 * Registers the three recovery email steps with the WooCommerce mailer.
	 *
	 * Each id (wcr_recovery_step_1..3) gets its own editable subject and heading
	 * under WooCommerce > Settings > Emails.
	 *
	 * @param array $emails Registered email classes.
	 * @return array
	 */
	public function register_recovery_emails( $emails ) {
		require_once WCR_PATH . 'includes/class-wcr-email-recovery.php';

		if ( ! class_exists( 'WCR_Email_Recovery' ) ) {
			return $emails;
		}

		for ( $step = 1; $step <= 3; $step++ ) {
			$emails[ 'wcr_recovery_step_' . $step ] = new WCR_Email_Recovery( $step );
		}

		return $emails;
	}

	/**
	 * Requires the component class files.
	 *
	 * @return void
	 */
	private function load_dependencies() {
		$wcr_files = array(
			'includes/class-wcr-install.php',
			'includes/class-wcr-token.php',
			'includes/class-wcr-capture.php',
			'includes/class-wcr-abandonment.php',
			'includes/class-wcr-sender.php',
			'includes/class-wcr-stale-sends.php',
			'includes/class-wcr-endpoints.php',
			'includes/class-wcr-orders.php',
			'includes/class-wcr-privacy.php',
			'includes/class-wcr-admin.php',
		);

		foreach ( $wcr_files as $wcr_file ) {
			$wcr_path = WCR_PATH . $wcr_file;

			if ( is_readable( $wcr_path ) ) {
				require_once $wcr_path;
			} else {
				wcr_log( 'error', 'A component class file was unavailable.', array( 'file' => basename( $wcr_path ) ) );
			}
		}
	}
}
