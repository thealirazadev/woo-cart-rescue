<?php
/**
 * Admin UI: the settings tab (Settings API) and the server-rendered report tab.
 *
 * @package Woo_Cart_Rescue
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the settings and report screens under the WooCommerce menu.
 */
class WCR_Admin {

	const MENU_SLUG    = 'wcr-dashboard';
	const OPTION_GROUP = 'wcr_settings_group';
	const PAGE_SECTION = 'wcr-settings-page';

	/**
	 * Registers admin hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		add_filter( 'option_page_capability_' . self::OPTION_GROUP, array( $this, 'settings_capability' ) );
	}

	/**
	 * Enqueues the admin stylesheet on the plugin page only.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public function enqueue_admin_assets( $hook ) {
		if ( false === strpos( (string) $hook, self::MENU_SLUG ) ) {
			return;
		}

		wp_enqueue_style( 'wcr-admin', WCR_URL . 'assets/css/admin.css', array(), WCR_VERSION );
	}

	/**
	 * Restricts the settings option page to shop managers.
	 *
	 * @return string
	 */
	public function settings_capability() {
		return 'manage_woocommerce';
	}

	/**
	 * Adds the plugin submenu under WooCommerce.
	 *
	 * @return void
	 */
	public function add_menu() {
		add_submenu_page(
			'woocommerce',
			__( 'Cart Rescue', 'woo-cart-rescue' ),
			__( 'Cart Rescue', 'woo-cart-rescue' ),
			'manage_woocommerce',
			self::MENU_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Registers the settings, section, and fields through the Settings API.
	 *
	 * @return void
	 */
	public function register_settings() {
		register_setting(
			self::OPTION_GROUP,
			'wcr_settings',
			array(
				'type'              => 'array',
				'sanitize_callback' => 'wcr_sanitize_settings',
				'default'           => wcr_default_settings(),
			)
		);

		add_settings_section(
			'wcr_general',
			__( 'General', 'woo-cart-rescue' ),
			array( $this, 'render_general_intro' ),
			self::PAGE_SECTION
		);

		add_settings_field( 'wcr_enabled', __( 'Enable cart recovery', 'woo-cart-rescue' ), array( $this, 'field_enabled' ), self::PAGE_SECTION, 'wcr_general' );
		add_settings_field( 'wcr_idle_window', __( 'Idle window (minutes)', 'woo-cart-rescue' ), array( $this, 'field_idle_window' ), self::PAGE_SECTION, 'wcr_general', array( 'label_for' => 'wcr_idle_window' ) );
		add_settings_field( 'wcr_retention_days', __( 'Retention (days)', 'woo-cart-rescue' ), array( $this, 'field_retention_days' ), self::PAGE_SECTION, 'wcr_general', array( 'label_for' => 'wcr_retention_days' ) );
		add_settings_field( 'wcr_token_ttl_days', __( 'Restore link lifetime (days)', 'woo-cart-rescue' ), array( $this, 'field_token_ttl_days' ), self::PAGE_SECTION, 'wcr_general', array( 'label_for' => 'wcr_token_ttl_days' ) );
		add_settings_field( 'wcr_attribution_days', __( 'Attribution window (days)', 'woo-cart-rescue' ), array( $this, 'field_attribution_days' ), self::PAGE_SECTION, 'wcr_general', array( 'label_for' => 'wcr_attribution_days' ) );
		add_settings_field( 'wcr_consent_label', __( 'Consent checkbox label', 'woo-cart-rescue' ), array( $this, 'field_consent_label' ), self::PAGE_SECTION, 'wcr_general', array( 'label_for' => 'wcr_consent_label' ) );

		add_settings_section(
			'wcr_steps',
			__( 'Recovery email steps', 'woo-cart-rescue' ),
			array( $this, 'render_steps_intro' ),
			self::PAGE_SECTION
		);

		foreach ( array( 1, 2, 3 ) as $step ) {
			add_settings_field(
				'wcr_step_' . $step,
				/* translators: %d: recovery step number. */
				sprintf( __( 'Step %d', 'woo-cart-rescue' ), $step ),
				array( $this, 'field_step' ),
				self::PAGE_SECTION,
				'wcr_steps',
				array( 'step' => $step )
			);
		}

		add_settings_section(
			'wcr_coupons',
			__( 'Recovery coupons', 'woo-cart-rescue' ),
			array( $this, 'render_coupons_intro' ),
			self::PAGE_SECTION
		);

		add_settings_field( 'wcr_coupon_enabled', __( 'Attach recovery coupons', 'woo-cart-rescue' ), array( $this, 'field_coupon_enabled' ), self::PAGE_SECTION, 'wcr_coupons' );
		add_settings_field( 'wcr_coupon_type', __( 'Discount type', 'woo-cart-rescue' ), array( $this, 'field_coupon_type' ), self::PAGE_SECTION, 'wcr_coupons', array( 'label_for' => 'wcr_coupon_type' ) );
		add_settings_field( 'wcr_coupon_amount', __( 'Discount amount', 'woo-cart-rescue' ), array( $this, 'field_coupon_amount' ), self::PAGE_SECTION, 'wcr_coupons', array( 'label_for' => 'wcr_coupon_amount' ) );
		add_settings_field( 'wcr_coupon_validity_days', __( 'Coupon validity (days)', 'woo-cart-rescue' ), array( $this, 'field_coupon_validity_days' ), self::PAGE_SECTION, 'wcr_coupons', array( 'label_for' => 'wcr_coupon_validity_days' ) );
		add_settings_field( 'wcr_coupon_cooldown_days', __( 'Coupon cooldown (days)', 'woo-cart-rescue' ), array( $this, 'field_coupon_cooldown_days' ), self::PAGE_SECTION, 'wcr_coupons', array( 'label_for' => 'wcr_coupon_cooldown_days' ) );
	}

	/**
	 * Renders the section description.
	 *
	 * @return void
	 */
	public function render_general_intro() {
		echo '<p>' . esc_html__( 'Control how carts are captured and when idle carts become eligible for recovery.', 'woo-cart-rescue' ) . '</p>';
	}

	/**
	 * Renders the enable checkbox.
	 *
	 * @return void
	 */
	public function field_enabled() {
		$settings = wcr_get_settings();
		?>
		<label for="wcr_enabled">
			<input type="checkbox" id="wcr_enabled" name="wcr_settings[enabled]" value="1" <?php checked( ! empty( $settings['enabled'] ) ); ?> />
			<?php esc_html_e( 'Track carts and send recovery emails.', 'woo-cart-rescue' ); ?>
		</label>
		<?php
	}

	/**
	 * Renders the idle-window field.
	 *
	 * @return void
	 */
	public function field_idle_window() {
		$settings = wcr_get_settings();
		?>
		<input type="number" id="wcr_idle_window" name="wcr_settings[idle_window]" min="5" max="10080" step="1" value="<?php echo esc_attr( (string) $settings['idle_window'] ); ?>" aria-describedby="wcr_idle_window_description" />
		<p class="description" id="wcr_idle_window_description"><?php esc_html_e( 'Minutes of inactivity before a cart is considered abandoned (5 to 10080).', 'woo-cart-rescue' ); ?></p>
		<?php
	}

	/**
	 * Renders the retention field.
	 *
	 * @return void
	 */
	public function field_retention_days() {
		$settings = wcr_get_settings();
		?>
		<input type="number" id="wcr_retention_days" name="wcr_settings[retention_days]" min="1" max="3650" step="1" value="<?php echo esc_attr( (string) $settings['retention_days'] ); ?>" aria-describedby="wcr_retention_days_description" />
		<p class="description" id="wcr_retention_days_description"><?php esc_html_e( 'Days to keep non-recovered cart data before it is purged (1 to 3650).', 'woo-cart-rescue' ); ?></p>
		<?php
	}

	/**
	 * Renders the restore-link lifetime field.
	 *
	 * @return void
	 */
	public function field_token_ttl_days() {
		$settings = wcr_get_settings();
		?>
		<input type="number" id="wcr_token_ttl_days" name="wcr_settings[token_ttl_days]" min="1" max="365" step="1" value="<?php echo esc_attr( (string) $settings['token_ttl_days'] ); ?>" aria-describedby="wcr_token_ttl_days_description" />
		<p class="description" id="wcr_token_ttl_days_description"><?php esc_html_e( 'How long a restore link stays valid after it is sent (1 to 365 days).', 'woo-cart-rescue' ); ?></p>
		<?php
	}

	/**
	 * Renders the attribution-window field.
	 *
	 * @return void
	 */
	public function field_attribution_days() {
		$settings = wcr_get_settings();
		?>
		<input type="number" id="wcr_attribution_days" name="wcr_settings[attribution_days]" min="0" max="365" step="1" value="<?php echo esc_attr( (string) $settings['attribution_days'] ); ?>" aria-describedby="wcr_attribution_days_description" />
		<p class="description" id="wcr_attribution_days_description"><?php esc_html_e( 'Days after a restore click during which an order counts as recovered (0 to 365).', 'woo-cart-rescue' ); ?></p>
		<?php
	}

	/**
	 * Renders the steps section description.
	 *
	 * @return void
	 */
	public function render_steps_intro() {
		echo '<p>' . esc_html__( 'Up to three reminders. Step 1 is delayed from abandonment; steps 2 and 3 from the previous send. Disabled steps are skipped.', 'woo-cart-rescue' ) . '</p>';
	}

	/**
	 * Renders one step's enable toggle and delay field.
	 *
	 * @param array $args Field args with the step number.
	 * @return void
	 */
	public function field_step( $args ) {
		$step   = isset( $args['step'] ) ? (int) $args['step'] : 1;
		$config = wcr_get_step_config( $step );
		?>
		<label for="wcr_step_<?php echo esc_attr( (string) $step ); ?>_enabled">
			<input type="checkbox" id="wcr_step_<?php echo esc_attr( (string) $step ); ?>_enabled" name="wcr_settings[steps][<?php echo esc_attr( (string) $step ); ?>][enabled]" value="1" <?php checked( ! empty( $config['enabled'] ) ); ?> />
			<?php esc_html_e( 'Send this reminder', 'woo-cart-rescue' ); ?>
		</label>
		<p>
			<label for="wcr_step_<?php echo esc_attr( (string) $step ); ?>_delay"><?php esc_html_e( 'Delay (minutes):', 'woo-cart-rescue' ); ?></label>
			<input type="number" id="wcr_step_<?php echo esc_attr( (string) $step ); ?>_delay" name="wcr_settings[steps][<?php echo esc_attr( (string) $step ); ?>][delay]" min="1" max="43200" step="1" value="<?php echo esc_attr( (string) $config['delay'] ); ?>" />
		</p>
		<p>
			<label for="wcr_step_<?php echo esc_attr( (string) $step ); ?>_coupon">
				<input type="checkbox" id="wcr_step_<?php echo esc_attr( (string) $step ); ?>_coupon" name="wcr_settings[steps][<?php echo esc_attr( (string) $step ); ?>][coupon]" value="1" <?php checked( ! empty( $config['coupon'] ) ); ?> />
				<?php esc_html_e( 'Attach a recovery coupon to this reminder', 'woo-cart-rescue' ); ?>
			</label>
		</p>
		<?php
	}

	/**
	 * Renders the consent-label field.
	 *
	 * @return void
	 */
	public function field_consent_label() {
		$settings = wcr_get_settings();
		?>
		<input type="text" class="regular-text" id="wcr_consent_label" name="wcr_settings[consent_label]" value="<?php echo esc_attr( (string) $settings['consent_label'] ); ?>" aria-describedby="wcr_consent_label_description" />
		<p class="description" id="wcr_consent_label_description"><?php esc_html_e( 'Shown next to the checkout consent checkbox. Name what is stored and why.', 'woo-cart-rescue' ); ?></p>
		<?php
	}

	/**
	 * Renders the coupons section description.
	 *
	 * @return void
	 */
	public function render_coupons_intro() {
		echo '<p>' . esc_html__( 'Generate a unique, single-use coupon per send and offer it in the reminder email. Choose which steps carry a coupon under Recovery email steps above.', 'woo-cart-rescue' ) . '</p>';
	}

	/**
	 * Renders the coupon enable checkbox.
	 *
	 * @return void
	 */
	public function field_coupon_enabled() {
		$settings = wcr_get_settings();
		?>
		<label for="wcr_coupon_enabled">
			<input type="checkbox" id="wcr_coupon_enabled" name="wcr_settings[coupon_enabled]" value="1" <?php checked( ! empty( $settings['coupon_enabled'] ) ); ?> />
			<?php esc_html_e( 'Attach a coupon to reminders that have the coupon toggle switched on.', 'woo-cart-rescue' ); ?>
		</label>
		<?php
	}

	/**
	 * Renders the discount-type select.
	 *
	 * @return void
	 */
	public function field_coupon_type() {
		$settings = wcr_get_settings();
		$type     = ( isset( $settings['coupon_type'] ) && 'fixed' === $settings['coupon_type'] ) ? 'fixed' : 'percent';
		?>
		<select id="wcr_coupon_type" name="wcr_settings[coupon_type]" aria-describedby="wcr_coupon_type_description">
			<option value="percent" <?php selected( 'percent', $type ); ?>><?php esc_html_e( 'Percentage discount', 'woo-cart-rescue' ); ?></option>
			<option value="fixed" <?php selected( 'fixed', $type ); ?>><?php esc_html_e( 'Fixed cart discount', 'woo-cart-rescue' ); ?></option>
		</select>
		<p class="description" id="wcr_coupon_type_description"><?php esc_html_e( 'A percentage of the cart total, or a fixed amount in the store currency.', 'woo-cart-rescue' ); ?></p>
		<?php
	}

	/**
	 * Renders the discount-amount field.
	 *
	 * @return void
	 */
	public function field_coupon_amount() {
		$settings = wcr_get_settings();
		?>
		<input type="number" id="wcr_coupon_amount" name="wcr_settings[coupon_amount]" min="0" step="0.01" value="<?php echo esc_attr( (string) $settings['coupon_amount'] ); ?>" aria-describedby="wcr_coupon_amount_description" />
		<p class="description" id="wcr_coupon_amount_description"><?php esc_html_e( 'The discount value. Percentage discounts are capped at 100.', 'woo-cart-rescue' ); ?></p>
		<?php
	}

	/**
	 * Renders the coupon-validity field.
	 *
	 * @return void
	 */
	public function field_coupon_validity_days() {
		$settings = wcr_get_settings();
		?>
		<input type="number" id="wcr_coupon_validity_days" name="wcr_settings[coupon_validity_days]" min="1" max="365" step="1" value="<?php echo esc_attr( (string) $settings['coupon_validity_days'] ); ?>" aria-describedby="wcr_coupon_validity_days_description" />
		<p class="description" id="wcr_coupon_validity_days_description"><?php esc_html_e( 'How long each generated coupon stays valid after it is sent (1 to 365 days).', 'woo-cart-rescue' ); ?></p>
		<?php
	}

	/**
	 * Renders the coupon-cooldown field.
	 *
	 * @return void
	 */
	public function field_coupon_cooldown_days() {
		$settings = wcr_get_settings();
		?>
		<input type="number" id="wcr_coupon_cooldown_days" name="wcr_settings[coupon_cooldown_days]" min="0" max="365" step="1" value="<?php echo esc_attr( (string) $settings['coupon_cooldown_days'] ); ?>" aria-describedby="wcr_coupon_cooldown_days_description" />
		<p class="description" id="wcr_coupon_cooldown_days_description"><?php esc_html_e( 'After a shopper is sent a coupon, reminders for their other carts go out without one for this many days, so abandoning a new cart does not earn another discount. 0 turns the cooldown off. Every coupon is also locked to the email address it was sent to.', 'woo-cart-rescue' ); ?></p>
		<?php
	}

	/**
	 * Renders the plugin page with Settings and Report tabs.
	 *
	 * @return void
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab selection on a capability-gated admin page.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'settings';
		$tab = in_array( $tab, array( 'settings', 'report' ), true ) ? $tab : 'settings';
		?>
		<div class="wrap wcr-admin">
			<h1><?php esc_html_e( 'Cart Rescue', 'woo-cart-rescue' ); ?></h1>
			<nav class="nav-tab-wrapper">
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=settings' ) ); ?>" class="nav-tab <?php echo 'settings' === $tab ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Settings', 'woo-cart-rescue' ); ?></a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=report' ) ); ?>" class="nav-tab <?php echo 'report' === $tab ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Report', 'woo-cart-rescue' ); ?></a>
			</nav>
			<?php
			if ( 'report' === $tab ) {
				$this->render_report_tab();
			} else {
				$this->render_settings_tab();
			}
			?>
		</div>
		<?php
	}

	/**
	 * Renders the settings form.
	 *
	 * @return void
	 */
	protected function render_settings_tab() {
		?>
		<form action="options.php" method="post">
			<?php
			settings_fields( self::OPTION_GROUP );
			do_settings_sections( self::PAGE_SECTION );
			submit_button();
			?>
		</form>
		<?php
	}

	/**
	 * Renders the recovery report for a date range.
	 *
	 * @return void
	 */
	protected function render_report_tab() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only date filter on a capability-gated admin page.
		$from = isset( $_GET['wcr_from'] ) ? sanitize_text_field( wp_unslash( $_GET['wcr_from'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only date filter on a capability-gated admin page.
		$to = isset( $_GET['wcr_to'] ) ? sanitize_text_field( wp_unslash( $_GET['wcr_to'] ) ) : '';

		$from = $this->normalize_date( $from, gmdate( 'Y-m-d', time() - ( 30 * DAY_IN_SECONDS ) ) );
		$to   = $this->normalize_date( $to, gmdate( 'Y-m-d' ) );

		// A range entered backwards would match nothing and read as "no activity"; swap it.
		if ( $from > $to ) {
			list( $from, $to ) = array( $to, $from );
		}

		$data = $this->get_report_data( $from, $to );
		?>
		<form method="get" class="wcr-report-filter" aria-label="<?php esc_attr_e( 'Filter the recovery report by date range', 'woo-cart-rescue' ); ?>">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::MENU_SLUG ); ?>" />
			<input type="hidden" name="tab" value="report" />
			<label for="wcr_from"><?php esc_html_e( 'From', 'woo-cart-rescue' ); ?></label>
			<input type="date" id="wcr_from" name="wcr_from" value="<?php echo esc_attr( $from ); ?>" />
			<label for="wcr_to"><?php esc_html_e( 'To', 'woo-cart-rescue' ); ?></label>
			<input type="date" id="wcr_to" name="wcr_to" value="<?php echo esc_attr( $to ); ?>" />
			<?php submit_button( __( 'Filter', 'woo-cart-rescue' ), 'secondary', '', false ); ?>
		</form>

		<?php if ( $data['has_data'] ) : ?>
			<h2 class="screen-reader-text"><?php esc_html_e( 'Recovery summary', 'woo-cart-rescue' ); ?></h2>
			<ul class="wcr-stat-cards" aria-label="<?php esc_attr_e( 'Recovery summary for the selected date range', 'woo-cart-rescue' ); ?>">
				<li class="wcr-card">
					<span class="wcr-card-label"><?php esc_html_e( 'Carts abandoned', 'woo-cart-rescue' ); ?></span>
					<span class="wcr-card-value"><?php echo esc_html( number_format_i18n( $data['abandoned'] ) ); ?></span>
				</li>
				<li class="wcr-card">
					<span class="wcr-card-label"><?php esc_html_e( 'Emails sent', 'woo-cart-rescue' ); ?></span>
					<span class="wcr-card-value"><?php echo esc_html( number_format_i18n( $data['sent_total'] ) ); ?></span>
					<span class="wcr-card-note">
						<?php
						printf(
							/* translators: 1: step 1 count, 2: step 2 count, 3: step 3 count. */
							esc_html__( 'Step 1: %1$s, Step 2: %2$s, Step 3: %3$s', 'woo-cart-rescue' ),
							esc_html( number_format_i18n( $data['sent_by_step'][1] ) ),
							esc_html( number_format_i18n( $data['sent_by_step'][2] ) ),
							esc_html( number_format_i18n( $data['sent_by_step'][3] ) )
						);
						?>
					</span>
				</li>
				<li class="wcr-card">
					<span class="wcr-card-label"><?php esc_html_e( 'Recovered orders', 'woo-cart-rescue' ); ?></span>
					<span class="wcr-card-value"><?php echo esc_html( number_format_i18n( $data['recovered'] ) ); ?></span>
				</li>
				<li class="wcr-card">
					<span class="wcr-card-label"><?php esc_html_e( 'Recovered revenue', 'woo-cart-rescue' ); ?></span>
					<?php if ( count( $data['revenue_by_currency'] ) > 1 ) : ?>
						<?php foreach ( $data['revenue_by_currency'] as $wcr_currency => $wcr_amount ) : ?>
							<span class="wcr-card-value"><?php echo wp_kses_post( wc_price( $wcr_amount, array( 'currency' => $wcr_currency ) ) ); ?></span>
						<?php endforeach; ?>
					<?php else : ?>
						<span class="wcr-card-value"><?php echo wp_kses_post( wc_price( $data['revenue'], array( 'currency' => (string) key( $data['revenue_by_currency'] ) ) ) ); ?></span>
					<?php endif; ?>
				</li>
				<li class="wcr-card">
					<span class="wcr-card-label"><?php esc_html_e( 'Recovery rate', 'woo-cart-rescue' ); ?></span>
					<span class="wcr-card-value"><?php echo esc_html( $data['rate'] . '%' ); ?></span>
				</li>
			</ul>
			<p class="wcr-report-note"><?php esc_html_e( 'Opens: not tracked.', 'woo-cart-rescue' ); ?></p>
		<?php else : ?>
			<p class="wcr-empty"><?php esc_html_e( 'No cart activity in this range yet.', 'woo-cart-rescue' ); ?></p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Validates a Y-m-d date string, falling back to a default.
	 *
	 * @param string $value    Raw date.
	 * @param string $fallback Default Y-m-d.
	 * @return string
	 */
	protected function normalize_date( $value, $fallback ) {
		$date = DateTime::createFromFormat( 'Y-m-d', $value );

		if ( $date && $date->format( 'Y-m-d' ) === $value ) {
			return $value;
		}

		return $fallback;
	}

	/**
	 * Aggregates report figures for a date range.
	 *
	 * @param string $from Start date Y-m-d.
	 * @param string $to   End date Y-m-d.
	 * @return array
	 */
	public function get_report_data( $from, $to ) {
		global $wpdb;

		$carts  = wcr_table( 'carts' );
		$sends  = wcr_table( 'sends' );
		$events = wcr_table( 'events' );

		$start = $from . ' 00:00:00';
		$end   = $to . ' 23:59:59';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted whitelisted table names; values are prepared.
		$abandoned = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$events} WHERE type = 'abandoned' AND created_at BETWEEN %s AND %s", $start, $end )
		);

		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT step, COUNT(*) AS total FROM {$sends} WHERE status = 'sent' AND sent_at BETWEEN %s AND %s GROUP BY step", $start, $end )
		);

		$recovered = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$carts} WHERE recovered_order_id IS NOT NULL AND recovered_at BETWEEN %s AND %s", $start, $end )
		);

		$revenue_rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT currency, COALESCE(SUM(recovered_total),0) AS total FROM {$carts} WHERE recovered_order_id IS NOT NULL AND recovered_at BETWEEN %s AND %s GROUP BY currency", $start, $end )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$sent_by_step = array(
			1 => 0,
			2 => 0,
			3 => 0,
		);

		foreach ( (array) $rows as $row ) {
			$step = (int) $row->step;

			if ( isset( $sent_by_step[ $step ] ) ) {
				$sent_by_step[ $step ] = (int) $row->total;
			}
		}

		// Carts are captured in the shopper's currency, so a store that sells in several
		// currencies gets one revenue figure per currency instead of a meaningless sum.
		$store_currency      = function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '';
		$revenue_by_currency = array();

		foreach ( (array) $revenue_rows as $row ) {
			$currency = ( '' !== (string) $row->currency ) ? (string) $row->currency : $store_currency;

			if ( ! isset( $revenue_by_currency[ $currency ] ) ) {
				$revenue_by_currency[ $currency ] = 0.0;
			}

			$revenue_by_currency[ $currency ] += (float) $row->total;
		}

		ksort( $revenue_by_currency );

		$revenue    = (float) array_sum( $revenue_by_currency );
		$sent_total = array_sum( $sent_by_step );
		$rate       = $abandoned > 0 ? round( ( $recovered / $abandoned ) * 100, 1 ) : 0.0;

		return array(
			'has_data'            => ( $abandoned > 0 || $sent_total > 0 || $recovered > 0 ),
			'abandoned'           => $abandoned,
			'sent_total'          => $sent_total,
			'sent_by_step'        => $sent_by_step,
			'recovered'           => $recovered,
			'revenue'             => $revenue,
			'revenue_by_currency' => $revenue_by_currency,
			'rate'                => $rate,
		);
	}
}
