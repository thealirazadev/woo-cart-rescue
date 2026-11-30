<?php
/**
 * Send handler: send-time recheck, atomic claim, and step chaining.
 *
 * @package Woo_Cart_Rescue
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs a scheduled recovery send race-safely.
 */
class WCR_Sender {

	/**
	 * Registers the send action handler.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'wcr_send_step', array( $this, 'handle' ), 10, 1 );
	}

	/**
	 * Handles one scheduled send.
	 *
	 * Claims the row atomically, then rechecks cart state as late as possible so
	 * an order or unsubscribe that lands after scheduling but before dispatch
	 * cancels the send instead of mailing.
	 *
	 * @param int $send_id Send row id.
	 * @return void
	 */
	public function handle( $send_id ) {
		$send_id = absint( $send_id );
		$send    = wcr_get_send( $send_id );

		if ( ! $send ) {
			wcr_log( 'warning', 'Send row missing when handling a send.', array( 'send_id' => $send_id ) );
			return;
		}

		if ( 'scheduled' !== $send->status ) {
			return;
		}

		global $wpdb;

		$table = wcr_table( 'sends' );
		$now   = wcr_now();

		// Atomic claim: exactly one worker can move scheduled -> sending.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted whitelisted table name; values are prepared.
		$claimed = $wpdb->query(
			$wpdb->prepare( "UPDATE {$table} SET status = 'sending', updated_at = %s WHERE id = %d AND status = 'scheduled'", $now, $send_id )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( ! $claimed ) {
			return;
		}

		$settings = wcr_get_settings();
		$cart     = wcr_get_cart( (int) $send->cart_id );

		// Send-time recheck: only mail a still-abandoned, still-eligible cart.
		if ( empty( $settings['enabled'] ) || ! $cart || 'abandoned' !== $cart->status || empty( $cart->email ) || wcr_is_opted_out( $cart->email ) ) {
			$this->mark( $send_id, 'cancelled' );
			return;
		}

		// An order placed through a path that never reached the order hook (an admin or
		// phone order, a REST client, or a checkout flow this plugin does not hook) still
		// has to stop the sequence: never ask a customer to finish a purchase they made.
		if ( wcr_customer_has_order_since( (string) $cart->email, (int) $cart->user_id, (string) $cart->created_at ) ) {
			$this->mark( $send_id, 'cancelled' );
			wcr_close_cart( (int) $cart->id, 'completed', 'order_completed', 'send_recheck', array( 'abandoned' ) );
			return;
		}

		$ttl   = wcr_clamp( $settings['token_ttl_days'], 1, 365 ) * DAY_IN_SECONDS;
		$token = WCR_Token::generate( $send_id, $ttl );

		$coupon_code = $this->should_attach_coupon( (int) $send->step, $settings ) ? wcr_generate_recovery_coupon( $send_id, $settings ) : '';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Store only the token hash, expiry, and coupon code.
		$stored = $wpdb->update(
			$table,
			array(
				'token_hash'       => $token['hash'],
				'token_expires_at' => gmdate( 'Y-m-d H:i:s', (int) $token['expires'] ),
				'coupon_code'      => ( '' !== $coupon_code ) ? $coupon_code : null,
				'updated_at'       => $now,
			),
			array( 'id' => $send_id ),
			array( '%s', '%s', '%s', '%s' ),
			array( '%d' )
		);

		if ( false === $stored ) {
			wcr_log( 'error', 'Failed to store the send token.', array( 'send_id' => $send_id ) );
			$this->mark( $send_id, 'failed' );
			return;
		}

		$coupon = array(
			'code'  => $coupon_code,
			'offer' => ( '' !== $coupon_code ) ? wcr_format_coupon_offer( $settings, (string) $cart->currency ) : '',
			'days'  => wcr_clamp( isset( $settings['coupon_validity_days'] ) ? $settings['coupon_validity_days'] : 7, 1, 365 ),
		);

		$sent = $this->dispatch( $send, $cart, $token['token'], $coupon );

		if ( $sent ) {
			$this->mark( $send_id, 'sent', $now );
			wcr_log_event( (int) $cart->id, $send_id, 'email_sent', array( 'step' => (int) $send->step ) );
			$this->chain_next( (int) $send->step, (int) $cart->id );
		} else {
			$this->mark( $send_id, 'failed' );
			wcr_log_event( (int) $cart->id, $send_id, 'email_failed', array( 'step' => (int) $send->step ) );
			wcr_log( 'error', 'Recovery email failed to send.', array( 'send_id' => $send_id ) );
		}
	}

	/**
	 * Whether this send should carry an auto-generated recovery coupon.
	 *
	 * Requires both the global coupon feature and the step's own coupon toggle;
	 * either off means no coupon is generated.
	 *
	 * @param int   $step     Step number 1..3.
	 * @param array $settings Plugin settings.
	 * @return bool
	 */
	protected function should_attach_coupon( $step, $settings ) {
		if ( empty( $settings['coupon_enabled'] ) ) {
			return false;
		}

		$config = wcr_get_step_config( $step );

		return ! empty( $config['coupon'] );
	}

	/**
	 * Schedules the next enabled step, delay measured from this send.
	 *
	 * @param int $current_step Step that just sent.
	 * @param int $cart_id      Cart row id.
	 * @return void
	 */
	protected function chain_next( $current_step, $cart_id ) {
		for ( $next = $current_step + 1; $next <= 3; $next++ ) {
			$config = wcr_get_step_config( $next );

			if ( empty( $config['enabled'] ) ) {
				continue;
			}

			$scheduled_for = gmdate( 'Y-m-d H:i:s', time() + ( $config['delay'] * MINUTE_IN_SECONDS ) );
			wcr_enqueue_send( $cart_id, $next, $scheduled_for );

			return;
		}
	}

	/**
	 * Builds the email context and dispatches through the recovery email class.
	 *
	 * @param object $send   Send row.
	 * @param object $cart   Cart row.
	 * @param string $token  Full token string.
	 * @param array  $coupon Coupon context: code, offer, days.
	 * @return bool
	 */
	protected function dispatch( $send, $cart, $token, $coupon = array() ) {
		require_once WCR_PATH . 'includes/class-wcr-email-recovery.php';

		if ( ! class_exists( 'WCR_Email_Recovery' ) ) {
			wcr_log( 'error', 'The recovery email class was unavailable.', array( 'send_id' => (int) $send->id ) );
			return false;
		}

		$contents = json_decode( (string) $cart->cart_contents, true );

		if ( ! is_array( $contents ) ) {
			$contents = array();
		}

		$restore_url     = add_query_arg(
			array(
				'wcr_action' => 'restore',
				'wcr_token'  => $token,
			),
			home_url( '/' )
		);
		$unsubscribe_url = add_query_arg(
			array(
				'wcr_action' => 'unsubscribe',
				'wcr_token'  => $token,
			),
			home_url( '/' )
		);

		$email = new WCR_Email_Recovery( (int) $send->step );

		return (bool) $email->trigger(
			array(
				'email'           => $cart->email,
				'first_name'      => $this->first_name( $cart ),
				'cart_contents'   => $contents,
				'cart_total'      => (float) $cart->cart_total,
				'currency'        => (string) $cart->currency,
				'restore_url'     => $restore_url,
				'unsubscribe_url' => $unsubscribe_url,
				'coupon_code'     => isset( $coupon['code'] ) ? (string) $coupon['code'] : '',
				'coupon_offer'    => isset( $coupon['offer'] ) ? (string) $coupon['offer'] : '',
				'coupon_days'     => isset( $coupon['days'] ) ? (int) $coupon['days'] : 0,
			)
		);
	}

	/**
	 * Resolves the customer first name, empty for guests.
	 *
	 * @param object $cart Cart row.
	 * @return string
	 */
	protected function first_name( $cart ) {
		if ( ! empty( $cart->user_id ) ) {
			$user = get_user_by( 'id', (int) $cart->user_id );

			if ( $user && '' !== $user->first_name ) {
				return $user->first_name;
			}
		}

		return '';
	}

	/**
	 * Updates a send row's status.
	 *
	 * @param int         $send_id Send row id.
	 * @param string      $status  New status.
	 * @param string|null $sent_at Optional sent timestamp for the sent status.
	 * @return void
	 */
	protected function mark( $send_id, $status, $sent_at = null ) {
		global $wpdb;

		$table  = wcr_table( 'sends' );
		$data   = array(
			'status'     => $status,
			'updated_at' => wcr_now(),
		);
		$format = array( '%s', '%s' );

		if ( 'sent' === $status ) {
			$data['sent_at'] = $sent_at ? $sent_at : wcr_now();
			$format[]        = '%s';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Status update on a trusted table.
		$updated = $wpdb->update( $table, $data, array( 'id' => absint( $send_id ) ), $format, array( '%d' ) );

		if ( false === $updated ) {
			wcr_log(
				'error',
				'Failed to update a send status.',
				array(
					'send_id' => absint( $send_id ),
					'status'  => $status,
				)
			);
		}
	}
}
