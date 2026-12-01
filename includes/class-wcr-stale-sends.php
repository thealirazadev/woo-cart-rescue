<?php
/**
 * Recovery for sends left in the `sending` state by a worker that died mid-send.
 *
 * @package Woo_Cart_Rescue
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Finds sends stuck in `sending` and either requeues or fails them.
 *
 * The sender claims a row by moving it from `scheduled` to `sending` and only
 * moves it on once the mailer returns. A PHP fatal, a memory or time limit, or
 * a killed process in between leaves the row in `sending` for good. Nothing
 * else ever revisits it: the queue refuses to re-enqueue a `sending` step, and
 * the abandonment sweep only reads `active` carts, so that cart's sequence
 * stopped forever. This runs on the recurring sweep and puts such rows back on
 * the queue once, then gives up so a send that crashes every time cannot loop.
 */
class WCR_Stale_Sends {

	/**
	 * Minutes a send may sit in `sending` before it is considered abandoned.
	 *
	 * Well above Action Scheduler's own five-minute claim timeout and any
	 * realistic mailer timeout, so a slow but live worker is never interrupted.
	 */
	const STALE_AFTER_MINUTES = 30;

	/**
	 * How many times one send is put back on the queue after stalling.
	 *
	 * A stall after the mailer accepted the message would mail the step again,
	 * so retries are capped at one to bound duplicates.
	 */
	const MAX_REQUEUES = 1;

	/**
	 * Most stale rows handled per run.
	 */
	const BATCH = 50;

	/**
	 * Registers the recovery on the recurring sweep.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'wcr_abandonment_sweep', array( $this, 'recover' ), 20 );
	}

	/**
	 * Requeues or fails every send stuck in `sending` past the threshold.
	 *
	 * @return void
	 */
	public function recover() {
		$settings = wcr_get_settings();

		// While disabled the sender would only cancel them; leave rows for a later run.
		if ( empty( $settings['enabled'] ) ) {
			return;
		}

		global $wpdb;

		$table  = wcr_table( 'sends' );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( self::STALE_AFTER_MINUTES * MINUTE_IN_SECONDS ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted whitelisted table name; values are prepared.
		$stale = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, cart_id, step, coupon_code FROM {$table} WHERE status = 'sending' AND updated_at < %s ORDER BY updated_at ASC LIMIT %d",
				$cutoff,
				self::BATCH
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		foreach ( (array) $stale as $send ) {
			$this->recover_one( $send, $cutoff );
		}
	}

	/**
	 * Releases one stale send and requeues it when it is still worth sending.
	 *
	 * The coupon minted for the stalled attempt is voided either way. The sender
	 * creates the coupon and stores its code before it dispatches, so a crash in
	 * the mailer leaves a live single-use discount that no email ever carried,
	 * and a requeued send mints a fresh one, which would orphan the first.
	 *
	 * @param object $send   Send row with id, cart_id, step, and coupon_code.
	 * @param string $cutoff UTC datetime the row must still be older than.
	 * @return void
	 */
	protected function recover_one( $send, $cutoff ) {
		global $wpdb;

		$table   = wcr_table( 'sends' );
		$send_id = absint( $send->id );
		$cart_id = absint( $send->cart_id );

		// Conditional on the row still being stale, so a worker that finishes
		// late, or a concurrent cancel, wins and this run leaves the row alone.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted whitelisted table name; values are prepared.
		$released = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'failed', coupon_code = NULL, updated_at = %s WHERE id = %d AND status = 'sending' AND updated_at < %s",
				wcr_now(),
				$send_id,
				$cutoff
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( ! $released ) {
			return;
		}

		$voided = $this->void_coupon( isset( $send->coupon_code ) ? (string) $send->coupon_code : '', $send_id );
		$prior  = $this->stall_count( $cart_id, $send_id );
		$cart   = wcr_get_cart( $cart_id );

		$requeue = self::should_requeue(
			$prior,
			$cart ? (string) $cart->status : '',
			$cart && ! empty( $cart->email ) && ! wcr_is_opted_out( $cart->email )
		);

		wcr_log_event(
			$cart_id,
			$send_id,
			'send_stalled',
			array(
				'step'          => absint( $send->step ),
				'requeued'      => $requeue ? 1 : 0,
				'coupon_voided' => $voided ? 1 : 0,
			)
		);

		if ( ! $requeue ) {
			wcr_log(
				'error',
				'A recovery send stalled mid-send and was marked failed.',
				array(
					'send_id' => $send_id,
					'stalls'  => $prior + 1,
				)
			);
			return;
		}

		wcr_log( 'warning', 'A recovery send stalled mid-send and was requeued.', array( 'send_id' => $send_id ) );

		// Resets the failed row to scheduled with a fresh token and schedules the action.
		wcr_enqueue_send( $cart_id, absint( $send->step ), wcr_now() );
	}

	/**
	 * Whether a released stale send should go back on the queue. Pure.
	 *
	 * @param int    $prior_stalls How many times this send stalled before.
	 * @param string $cart_status  Current cart status, empty when the cart is gone.
	 * @param bool   $mailable     Whether the cart still has an address that is not opted out.
	 * @return bool
	 */
	public static function should_requeue( $prior_stalls, $cart_status, $mailable ) {
		if ( (int) $prior_stalls >= self::MAX_REQUEUES ) {
			return false;
		}

		// The send-time recheck would cancel anything else, so do not bother queueing it.
		return 'abandoned' === $cart_status && (bool) $mailable;
	}

	/**
	 * Deletes the coupon minted for a stalled send, if it was never redeemed.
	 *
	 * Only a coupon this plugin generated for this very send is touched, so a
	 * code that was reused or edited by hand is left alone. A coupon that has
	 * already been used is kept: the email evidently went out, and deleting it
	 * would only strip the code from the order's history.
	 *
	 * @param string $code    Coupon code stored on the send row, may be empty.
	 * @param int    $send_id Send row id.
	 * @return bool Whether a coupon was deleted.
	 */
	protected function void_coupon( $code, $send_id ) {
		if ( '' === $code || ! function_exists( 'wc_get_coupon_id_by_code' ) || ! class_exists( 'WC_Coupon' ) ) {
			return false;
		}

		$coupon_id = wc_get_coupon_id_by_code( $code );

		if ( ! $coupon_id ) {
			return false;
		}

		$coupon = new WC_Coupon( $coupon_id );

		if ( 'yes' !== $coupon->get_meta( '_wcr_auto_generated' ) || absint( $coupon->get_meta( '_wcr_send_id' ) ) !== absint( $send_id ) ) {
			return false;
		}

		if ( $coupon->get_usage_count() > 0 ) {
			return false;
		}

		return (bool) $coupon->delete( true );
	}

	/**
	 * Counts earlier stalls recorded for a send.
	 *
	 * @param int $cart_id Cart row id.
	 * @param int $send_id Send row id.
	 * @return int
	 */
	protected function stall_count( $cart_id, $send_id ) {
		global $wpdb;

		$table = wcr_table( 'events' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted whitelisted table name; values are prepared.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE cart_id = %d AND send_id = %d AND type = 'send_stalled'", $cart_id, $send_id ) );
	}
}
