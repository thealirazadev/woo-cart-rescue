<?php
/**
 * Cart capture: logged-in tracking, the checkout consent field, and guest capture AJAX.
 *
 * @package Woo_Cart_Rescue
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Records carts into wcr_carts under the consent rules.
 */
class WCR_Capture {

	/**
	 * Id of the consent checkbox registered with the Checkout block.
	 *
	 * Additional checkout field ids must be namespaced. WooCommerce stores the
	 * value under this id in the customer and order "other" field group, which
	 * also leaves a record of the shopper's choice on the order.
	 */
	const BLOCK_CONSENT_FIELD = 'woo-cart-rescue/consent';

	/**
	 * Registers capture hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'woocommerce_cart_updated', array( $this, 'capture_logged_in' ) );
		add_action( 'woocommerce_after_checkout_billing_form', array( $this, 'render_consent_field' ) );

		// The field API must be called once WooCommerce has initialised.
		if ( did_action( 'woocommerce_init' ) ) {
			$this->register_block_consent_field();
		} else {
			add_action( 'woocommerce_init', array( $this, 'register_block_consent_field' ) );
		}

		add_action( 'wp_ajax_wcr_capture_guest', array( $this, 'handle_guest_capture' ) );
		add_action( 'wp_ajax_nopriv_wcr_capture_guest', array( $this, 'handle_guest_capture' ) );
		add_action( 'wp_ajax_wcr_withdraw_guest', array( $this, 'handle_guest_withdraw' ) );
		add_action( 'wp_ajax_nopriv_wcr_withdraw_guest', array( $this, 'handle_guest_withdraw' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_checkout_script' ) );
		add_action( 'woocommerce_before_checkout_form', array( $this, 'refresh_activity_on_checkout' ) );
	}

	/**
	 * Refreshes last_activity_at for the current cart on checkout page loads.
	 *
	 * Keeps a shopper who is actively checking out from being swept as idle.
	 * Only touches an existing active row; it never creates one.
	 *
	 * @return void
	 */
	public function refresh_activity_on_checkout() {
		$settings = wcr_get_settings();

		if ( empty( $settings['enabled'] ) || ! function_exists( 'WC' ) ) {
			return;
		}

		$wc = WC();

		if ( ! $wc || null === $wc->session ) {
			return;
		}

		$cart_key = (string) $wc->session->get_customer_id();

		if ( '' === $cart_key ) {
			return;
		}

		global $wpdb;

		$table = wcr_table( 'carts' );
		$now   = wcr_now();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted whitelisted table name; values are prepared.
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET last_activity_at = %s, updated_at = %s WHERE cart_key = %s AND status = 'active'", $now, $now, $cart_key ) );
	}

	/**
	 * Enqueues the guest capture script and its nonce on the checkout page.
	 *
	 * The classic shortcode checkout and the Checkout block render different
	 * markup, so each gets its own script. Both post to the same AJAX endpoint,
	 * which enforces the consent gate server-side either way.
	 *
	 * @return void
	 */
	public function enqueue_checkout_script() {
		$settings = wcr_get_settings();

		if ( empty( $settings['enabled'] ) ) {
			return;
		}

		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
			return;
		}

		if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-received' ) ) {
			return;
		}

		$config = array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'wcr_capture' ),
		);

		if ( $this->is_block_checkout() ) {
			// The block never fires woocommerce_before_checkout_form, so keep a
			// shopper who is on the checkout page from being swept as idle here.
			$this->refresh_activity_on_checkout();

			// Without the field API there is no consent box to read, so capture nothing.
			if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
				return;
			}

			$config['fieldId'] = self::BLOCK_CONSENT_FIELD;

			wp_enqueue_script( 'wcr-checkout-capture-blocks', WCR_URL . 'assets/js/checkout-capture-blocks.js', array( 'wp-data' ), WCR_VERSION, true );
			wp_localize_script( 'wcr-checkout-capture-blocks', 'wcrCapture', $config );
			return;
		}

		wp_enqueue_script( 'wcr-checkout-capture', WCR_URL . 'assets/js/checkout-capture.js', array(), WCR_VERSION, true );
		wp_localize_script( 'wcr-checkout-capture', 'wcrCapture', $config );
	}

	/**
	 * Whether the current checkout page renders the Checkout block.
	 *
	 * @return bool
	 */
	protected function is_block_checkout() {
		if ( ! function_exists( 'has_block' ) ) {
			return false;
		}

		$page_id = function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'checkout' ) : 0;

		if ( $page_id > 0 && has_block( 'woocommerce/checkout', $page_id ) ) {
			return true;
		}

		return has_block( 'woocommerce/checkout' );
	}

	/**
	 * Registers the consent checkbox with the Checkout block (WooCommerce 8.9+).
	 *
	 * The classic consent row hangs off a classic-checkout hook that the block
	 * never fires, so without this a guest on the Checkout block has no way to
	 * consent and is never captured. The field sits in the contact section next
	 * to the email address, is optional and unchecked by default, and never
	 * blocks the order. Ticking it only lets the capture script call the same
	 * consent-gated AJAX endpoint the classic checkout uses.
	 *
	 * @return void
	 */
	public function register_block_consent_field() {
		$settings = wcr_get_settings();

		if ( empty( $settings['enabled'] ) || ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}

		// Registering an id twice raises a doing-it-wrong notice, so a second call
		// (another instance, or a re-run of register()) must be a no-op.
		if ( $this->is_block_consent_field_registered() ) {
			return;
		}

		$label = $this->consent_label( $settings );

		// WooCommerce throws when the field service rejects the options. This runs
		// on woocommerce_init, so an uncaught exception would take the site down.
		try {
			woocommerce_register_additional_checkout_field(
				array(
					'id'            => self::BLOCK_CONSENT_FIELD,
					'label'         => $label,
					// Shown when the field is optional; without it WooCommerce appends "(optional)".
					'optionalLabel' => $label,
					'location'      => 'contact',
					'type'          => 'checkbox',
					'required'      => false,
				)
			);
		} catch ( \Exception $e ) {
			wcr_log( 'error', 'Failed to register the Checkout block consent field.', array( 'code' => 'block_field_rejected' ) );
		}
	}

	/**
	 * Whether the Checkout block field service already holds the consent field.
	 *
	 * @return bool
	 */
	protected function is_block_consent_field_registered() {
		$package = 'Automattic\WooCommerce\Blocks\Package';
		$service = 'Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields';

		if ( ! did_action( 'woocommerce_blocks_loaded' ) || ! class_exists( $package ) || ! class_exists( $service ) ) {
			return false;
		}

		try {
			$fields = $package::container()->get( $service );
		} catch ( \Exception $e ) {
			return false;
		}

		return is_object( $fields ) && method_exists( $fields, 'is_field' ) && $fields->is_field( self::BLOCK_CONSENT_FIELD );
	}

	/**
	 * Returns the configured consent label, falling back to the default.
	 *
	 * @param array $settings Plugin settings.
	 * @return string
	 */
	protected function consent_label( $settings ) {
		$label = isset( $settings['consent_label'] ) ? trim( (string) $settings['consent_label'] ) : '';

		if ( '' === $label ) {
			$defaults = wcr_default_settings();
			$label    = $defaults['consent_label'];
		}

		return $label;
	}

	/**
	 * Handles the guest capture AJAX request under the consent gate.
	 *
	 * Enforces nonce, email validity, and explicit consent server-side. An
	 * opted-out email returns the same success body while silently skipping the
	 * write, so the endpoint never reveals opt-out status.
	 *
	 * @return void
	 */
	public function handle_guest_capture() {
		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';

		if ( ! wp_verify_nonce( $nonce, 'wcr_capture' ) ) {
			wcr_log( 'info', 'Guest capture rejected.', array( 'code' => 'invalid_nonce' ) );
			wp_send_json_error(
				array(
					'code'    => 'invalid_nonce',
					'message' => __( 'Your session has expired. Please refresh the page and try again.', 'woo-cart-rescue' ),
				),
				403
			);
		}

		$settings = wcr_get_settings();

		if ( empty( $settings['enabled'] ) ) {
			wp_send_json_error(
				array(
					'code'    => 'disabled',
					'message' => __( 'Cart saving is currently unavailable.', 'woo-cart-rescue' ),
				),
				400
			);
		}

		$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';

		if ( ! is_email( $email ) ) {
			wp_send_json_error(
				array(
					'code'    => 'invalid_email',
					'message' => __( 'Please enter a valid email address.', 'woo-cart-rescue' ),
				),
				400
			);
		}

		$consent = isset( $_POST['consent'] ) ? sanitize_text_field( wp_unslash( $_POST['consent'] ) ) : '';

		if ( '1' !== $consent ) {
			wp_send_json_error(
				array(
					'code'    => 'consent_required',
					'message' => __( 'Please tick the consent box to save your cart.', 'woo-cart-rescue' ),
				),
				400
			);
		}

		// Opted-out addresses get the same success response but no row is written.
		if ( ! wcr_is_opted_out( $email ) ) {
			$this->upsert( $email, 0, true );
		}

		wp_send_json_success( array( 'captured' => true ) );
	}

	/**
	 * Removes the current guest session's saved cart when the consent box is unticked.
	 *
	 * Consent can be withdrawn as easily as it was given, so unticking the box
	 * deletes the cart row captured under it, with its scheduled reminders and
	 * events. Only an open guest row for this session is removed: a logged-in
	 * customer's cart is tracked without this box, and a recovered or completed
	 * row records a finished order. The response is the same whether or not a
	 * row existed, so the endpoint reveals nothing about stored carts.
	 *
	 * @return void
	 */
	public function handle_guest_withdraw() {
		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';

		if ( ! wp_verify_nonce( $nonce, 'wcr_capture' ) ) {
			wcr_log( 'info', 'Guest consent withdrawal rejected.', array( 'code' => 'invalid_nonce' ) );
			wp_send_json_error(
				array(
					'code'    => 'invalid_nonce',
					'message' => __( 'Your session has expired. Please refresh the page and try again.', 'woo-cart-rescue' ),
				),
				403
			);
		}

		if ( ! is_user_logged_in() ) {
			$this->delete_guest_cart();
		}

		wp_send_json_success( array( 'withdrawn' => true ) );
	}

	/**
	 * Deletes the open guest cart row for the current session, with its sends and events.
	 *
	 * @return void
	 */
	protected function delete_guest_cart() {
		global $wpdb;

		if ( ! function_exists( 'WC' ) ) {
			return;
		}

		$wc       = WC();
		$cart_key = ( $wc && null !== $wc->session ) ? (string) $wc->session->get_customer_id() : '';

		if ( '' === $cart_key ) {
			return;
		}

		$carts  = wcr_table( 'carts' );
		$sends  = wcr_table( 'sends' );
		$events = wcr_table( 'events' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted whitelisted table names; values are prepared.
		$cart_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$carts} WHERE cart_key = %s AND user_id IS NULL AND status IN ('active','abandoned')", $cart_key ) );

		if ( 0 === $cart_id ) {
			return;
		}

		// Unschedule queued workers first, then remove the rows they would have read.
		wcr_cancel_pending_sends( $cart_id );

		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$carts} WHERE id = %d AND user_id IS NULL AND status IN ('active','abandoned')", $cart_id ) );

		if ( ! $deleted ) {
			return;
		}

		$wpdb->query( $wpdb->prepare( "DELETE FROM {$sends} WHERE cart_id = %d", $cart_id ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$events} WHERE cart_id = %d", $cart_id ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Renders the unchecked-by-default consent checkbox on the classic checkout.
	 *
	 * The checkbox gates capture only; it never blocks checkout and has no error
	 * state. A privacy-policy link is appended when the site defines one.
	 *
	 * @return void
	 */
	public function render_consent_field() {
		$settings = wcr_get_settings();

		if ( empty( $settings['enabled'] ) ) {
			return;
		}

		$label       = $this->consent_label( $settings );
		$privacy_url = function_exists( 'get_privacy_policy_url' ) ? get_privacy_policy_url() : '';
		?>
		<p class="form-row wcr-consent-row" id="wcr_consent_field">
			<label class="woocommerce-form__label woocommerce-form__label-for-checkbox checkbox" for="wcr_consent">
				<input type="checkbox" class="woocommerce-form__input woocommerce-form__input-checkbox input-checkbox" name="wcr_consent" id="wcr_consent" value="1" />
				<span><?php echo esc_html( $label ); ?></span>
				<?php if ( '' !== $privacy_url ) : ?>
					<a href="<?php echo esc_url( $privacy_url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Privacy Policy', 'woo-cart-rescue' ); ?></a>
				<?php endif; ?>
			</label>
		</p>
		<?php
	}

	/**
	 * Captures a logged-in customer's cart on cart changes.
	 *
	 * @return void
	 */
	public function capture_logged_in() {
		$settings = wcr_get_settings();

		if ( empty( $settings['enabled'] ) ) {
			return;
		}

		if ( ! is_user_logged_in() ) {
			return;
		}

		// An emptied cart has nothing left to recover, so stop its reminders. upsert()
		// skips empty carts, which used to leave the old contents stored and mailed.
		// This runs on woocommerce_cart_updated, which fires when the shopper removes
		// the last item. woocommerce_cart_emptied is deliberately not used: restoring
		// a recovery link empties the cart before refilling it.
		if ( $this->current_cart_is_empty() ) {
			$this->release_emptied_cart();
			return;
		}

		$user = wp_get_current_user();

		if ( ! $user || ! is_email( $user->user_email ) ) {
			return;
		}

		$email = sanitize_email( $user->user_email );

		// Data minimization: an opted-out customer gets no cart row at all, matching the
		// guest capture path. The sweep and send-time recheck already suppress mail to
		// opted-out addresses, so this only avoids storing a row that would never be
		// emailed; order handling still operates on any row that already exists.
		if ( wcr_is_opted_out( $email ) ) {
			return;
		}

		$this->upsert( $email, get_current_user_id(), true );
	}

	/**
	 * Whether the current session's WooCommerce cart holds no items.
	 *
	 * @return bool
	 */
	protected function current_cart_is_empty() {
		if ( ! function_exists( 'WC' ) ) {
			return false;
		}

		$wc = WC();

		return $wc && null !== $wc->cart && null !== $wc->session && $wc->cart->is_empty();
	}

	/**
	 * Stops reminders for the current session's cart after the shopper emptied it.
	 *
	 * The row is not closed or deleted: WooCommerce also empties the cart on the
	 * order-received page while a redirect gateway may still be confirming the
	 * payment, and the order handler must still find the row to mark it completed
	 * or recovered. Instead the stored contents are cleared and an abandoned row
	 * goes back to active. The sweep only abandons rows with contents and the
	 * sender only mails abandoned rows, so nothing is sent, and adding items again
	 * tracks the new cart in the same row.
	 *
	 * @return void
	 */
	protected function release_emptied_cart() {
		global $wpdb;

		$wc       = WC();
		$cart_key = ( $wc && null !== $wc->session ) ? (string) $wc->session->get_customer_id() : '';

		if ( '' === $cart_key ) {
			return;
		}

		$table = wcr_table( 'carts' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted whitelisted table name; value is prepared.
		$cart_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE cart_key = %s AND status IN ('active','abandoned') AND cart_contents IS NOT NULL", $cart_key ) );

		if ( 0 === $cart_id ) {
			return;
		}

		$now = wcr_now();

		// Conditional on the open status, so a concurrent order or capture wins.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted whitelisted table name; values are prepared.
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET cart_contents = NULL, cart_total = 0, status = 'active', abandoned_at = NULL, updated_at = %s WHERE id = %d AND status IN ('active','abandoned') AND cart_contents IS NOT NULL", $now, $cart_id ) );

		if ( ! $updated ) {
			return;
		}

		wcr_log_event( $cart_id, null, 'cart_emptied' );
		wcr_cancel_pending_sends( $cart_id );
	}

	/**
	 * Inserts or updates the cart row for the current session.
	 *
	 * @param string $email    Customer email.
	 * @param int    $user_id  User id, or 0 for guests.
	 * @param bool   $consent  Whether consent is granted.
	 * @return int Cart row id, or 0 on failure or skip.
	 */
	public function upsert( $email, $user_id, $consent ) {
		global $wpdb;

		if ( ! function_exists( 'WC' ) ) {
			return 0;
		}

		$wc = WC();

		if ( ! $wc || null === $wc->cart || null === $wc->session ) {
			return 0;
		}

		$cart = $wc->cart;

		if ( $cart->is_empty() ) {
			return 0;
		}

		$cart_key = (string) $wc->session->get_customer_id();

		if ( '' === $cart_key ) {
			return 0;
		}

		$contents = wcr_serialize_cart( $cart );

		if ( empty( $contents ) ) {
			return 0;
		}

		$json = wp_json_encode( $contents );

		if ( false === $json ) {
			wcr_log( 'error', 'Failed to encode cart contents during capture.' );
			return 0;
		}

		$table    = wcr_table( 'carts' );
		$total    = (float) $cart->get_total( 'edit' );
		$currency = get_woocommerce_currency();
		$now      = wcr_now();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted whitelisted table name; value is prepared.
		$existing = $wpdb->get_row( $wpdb->prepare( "SELECT id, status FROM {$table} WHERE cart_key = %s", $cart_key ) );

		// cart_key is unique and stays the same across orders (a logged-in customer's key is
		// their user id), so a finished row would otherwise absorb every later cart and never
		// become active again. Move it to an archived key, keeping its history and recovered
		// revenue, and start a new row for the new cart. An unsubscribed row counts as finished
		// too: callers skip opted-out addresses, so reaching here means a different address was
		// entered with fresh consent in the same session.
		if ( $existing && in_array( $existing->status, array( 'completed', 'recovered', 'anonymized', 'unsubscribed' ), true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted whitelisted table name; values are prepared.
			$archived = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET cart_key = %s, updated_at = %s WHERE id = %d", $cart_key . '#' . absint( $existing->id ), $now, absint( $existing->id ) ) );

			if ( false === $archived ) {
				wcr_log( 'error', 'Failed to archive a finished cart row.', array( 'cart_id' => absint( $existing->id ) ) );
				return 0;
			}

			$existing = null;
		}

		if ( $existing ) {
			$data   = array(
				'user_id'          => $user_id ? absint( $user_id ) : null,
				'email'            => $email,
				'consent'          => $consent ? 1 : 0,
				'cart_contents'    => $json,
				'cart_total'       => $total,
				'currency'         => $currency,
				'last_activity_at' => $now,
				'updated_at'       => $now,
			);
			$format = array( '%d', '%s', '%d', '%s', '%f', '%s', '%s', '%s' );

			// New activity revives an abandoned cart; other terminal states are left alone.
			$reactivate = ( 'abandoned' === $existing->status );

			if ( $reactivate ) {
				$data['status']       = 'active';
				$data['abandoned_at'] = null;
				$format[]             = '%s';
				$format[]             = '%s';
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- In-place update of the captured cart row.
			$updated = $wpdb->update( $table, $data, array( 'id' => absint( $existing->id ) ), $format, array( '%d' ) );

			if ( false === $updated ) {
				wcr_log( 'error', 'Failed to update a cart row.', array( 'cart_id' => absint( $existing->id ) ) );
				return 0;
			}

			if ( $reactivate ) {
				wcr_cancel_pending_sends( absint( $existing->id ) );
			}

			return absint( $existing->id );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- First capture of a new session cart.
		$inserted = $wpdb->insert(
			$table,
			array(
				'cart_key'         => $cart_key,
				'user_id'          => $user_id ? absint( $user_id ) : null,
				'email'            => $email,
				'consent'          => $consent ? 1 : 0,
				'cart_contents'    => $json,
				'cart_total'       => $total,
				'currency'         => $currency,
				'status'           => 'active',
				'last_activity_at' => $now,
				'created_at'       => $now,
				'updated_at'       => $now,
			),
			array( '%s', '%d', '%s', '%d', '%s', '%f', '%s', '%s', '%s', '%s', '%s' )
		);

		if ( false === $inserted ) {
			wcr_log( 'error', 'Failed to insert a cart row.' );
			return 0;
		}

		$cart_id = (int) $wpdb->insert_id;
		wcr_log_event( $cart_id, null, 'captured' );

		return $cart_id;
	}
}
