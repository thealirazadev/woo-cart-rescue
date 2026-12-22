<?php
/**
 * Shared data-access and utility functions.
 *
 * @package Woo_Cart_Rescue
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Writes a structured log entry through the WooCommerce logger.
 *
 * Context must contain scalars only (ids, hashes, codes) and never personal
 * data. Degrades to a silent no-op when the WooCommerce logger is unavailable.
 *
 * @param string $level   One of the WooCommerce/PSR log levels (error, warning, info, ...).
 * @param string $message Human-readable message, no personal data.
 * @param array  $context Structured scalar context merged with the log source.
 * @return void
 */
function wcr_log( $level, $message, $context = array() ) {
	if ( ! is_string( $message ) || '' === trim( $message ) ) {
		return;
	}

	if ( ! is_array( $context ) ) {
		$context = array();
	}

	if ( ! function_exists( 'wc_get_logger' ) ) {
		return;
	}

	$wcr_logger = wc_get_logger();

	if ( ! is_object( $wcr_logger ) || ! method_exists( $wcr_logger, 'log' ) ) {
		return;
	}

	$wcr_logger->log( (string) $level, $message, array_merge( array( 'source' => 'woo-cart-rescue' ), $context ) );
}

/**
 * Loads the plugin translation catalog.
 *
 * @return void
 */
function wcr_load_textdomain() {
	load_plugin_textdomain( 'woo-cart-rescue', false, dirname( plugin_basename( WCR_PATH . 'woo-cart-rescue.php' ) ) . '/languages' );
}

/**
 * Returns the plugin's default settings.
 *
 * Single source of truth for defaults; every consumer reads through
 * wcr_get_settings() so no feature invents its own default inline.
 *
 * @return array
 */
function wcr_default_settings() {
	return array(
		'enabled'              => true,
		'idle_window'          => 60,
		'retention_days'       => 30,
		'token_ttl_days'       => 7,
		'attribution_days'     => 7,
		'consent_label'        => __( 'Email me a reminder if I do not finish checking out.', 'woo-cart-rescue' ),
		'coupon_enabled'       => false,
		'coupon_type'          => 'percent',
		'coupon_amount'        => 10.0,
		'coupon_validity_days' => 7,
		'coupon_cooldown_days' => 30,
	);
}

/**
 * Returns the built-in per-step enable/delay defaults.
 *
 * Delays are in minutes: step 1 from abandonment, steps 2 and 3 from the
 * previous send.
 *
 * @return array
 */
function wcr_step_defaults() {
	return array(
		1 => array(
			'enabled' => true,
			'delay'   => 60,
			'coupon'  => false,
		),
		2 => array(
			'enabled' => true,
			'delay'   => 1440,
			'coupon'  => false,
		),
		3 => array(
			'enabled' => true,
			'delay'   => 4320,
			'coupon'  => true,
		),
	);
}

/**
 * Resolves the enable flag and delay for a step from settings over defaults.
 *
 * @param int $step Step number 1..3.
 * @return array{enabled:bool,delay:int,coupon:bool}
 */
function wcr_get_step_config( $step ) {
	$step     = (int) $step;
	$defaults = wcr_step_defaults();

	if ( ! isset( $defaults[ $step ] ) ) {
		return array(
			'enabled' => false,
			'delay'   => 0,
			'coupon'  => false,
		);
	}

	$settings = wcr_get_settings();
	$stored   = ( isset( $settings['steps'][ $step ] ) && is_array( $settings['steps'][ $step ] ) ) ? $settings['steps'][ $step ] : array();

	$enabled = isset( $stored['enabled'] ) ? (bool) $stored['enabled'] : $defaults[ $step ]['enabled'];
	$delay   = isset( $stored['delay'] ) ? wcr_clamp( $stored['delay'], 1, 43200 ) : $defaults[ $step ]['delay'];
	$coupon  = isset( $stored['coupon'] ) ? (bool) $stored['coupon'] : $defaults[ $step ]['coupon'];

	return array(
		'enabled' => $enabled,
		'delay'   => (int) $delay,
		'coupon'  => $coupon,
	);
}

/**
 * Returns the stored settings merged over the defaults.
 *
 * @return array
 */
function wcr_get_settings() {
	$stored = get_option( 'wcr_settings', array() );

	if ( ! is_array( $stored ) ) {
		$stored = array();
	}

	return wp_parse_args( $stored, wcr_default_settings() );
}

/**
 * Resolves a plugin table name from a fixed whitelist.
 *
 * Table names never come from user input; this is the single place they are
 * built, so every query interpolates a trusted value.
 *
 * @param string $name One of carts, sends, events, optouts.
 * @return string Fully-qualified table name, or empty string when unknown.
 */
function wcr_table( $name ) {
	global $wpdb;

	$allowed = array( 'carts', 'sends', 'events', 'optouts' );

	if ( ! in_array( $name, $allowed, true ) ) {
		return '';
	}

	return $wpdb->prefix . 'wcr_' . $name;
}

/**
 * Returns the current UTC time in MySQL DATETIME format.
 *
 * All plugin timestamps are stored in UTC so idle-window and TTL comparisons
 * against unix time are consistent regardless of the site timezone.
 *
 * @return string
 */
function wcr_now() {
	return gmdate( 'Y-m-d H:i:s' );
}

/**
 * Serializes a WooCommerce cart into a compact, storable item list.
 *
 * Capped at 100 line items (documented cap). Stores only the identifiers needed
 * to rebuild the cart plus the quantity and line total for email rendering.
 *
 * @param WC_Cart $cart Cart to serialize.
 * @return array List of item arrays.
 */
function wcr_serialize_cart( $cart ) {
	$items = array();

	if ( ! is_object( $cart ) || ! method_exists( $cart, 'get_cart' ) ) {
		return $items;
	}

	$count = 0;

	foreach ( $cart->get_cart() as $cart_item ) {
		if ( $count >= 100 ) {
			break;
		}

		if ( ! is_array( $cart_item ) ) {
			continue;
		}

		$variation = array();

		if ( isset( $cart_item['variation'] ) && is_array( $cart_item['variation'] ) ) {
			foreach ( $cart_item['variation'] as $attr_key => $attr_value ) {
				$variation[ (string) $attr_key ] = (string) $attr_value;
			}
		}

		$items[] = array(
			'product_id'   => isset( $cart_item['product_id'] ) ? absint( $cart_item['product_id'] ) : 0,
			'variation_id' => isset( $cart_item['variation_id'] ) ? absint( $cart_item['variation_id'] ) : 0,
			'variation'    => $variation,
			'quantity'     => isset( $cart_item['quantity'] ) ? absint( $cart_item['quantity'] ) : 0,
			'line_total'   => isset( $cart_item['line_total'] ) ? (float) $cart_item['line_total'] : 0.0,
		);

		++$count;
	}

	return $items;
}

/**
 * Appends a row to the append-only event log.
 *
 * Meta must contain scalars only and never personal data.
 *
 * @param int      $cart_id Cart row id.
 * @param int|null $send_id Send row id, or null.
 * @param string   $type    Event type from the documented set.
 * @param array    $meta    Optional scalar detail.
 * @return void
 */
function wcr_log_event( $cart_id, $send_id, $type, $meta = array() ) {
	global $wpdb;

	$table = wcr_table( 'events' );

	if ( '' === $table ) {
		return;
	}

	$inserted = $wpdb->insert(
		$table,
		array(
			'cart_id'    => absint( $cart_id ),
			'send_id'    => $send_id ? absint( $send_id ) : null,
			'type'       => (string) $type,
			'meta'       => empty( $meta ) ? null : wp_json_encode( $meta ),
			'created_at' => wcr_now(),
		),
		array( '%d', '%d', '%s', '%s', '%s' )
	);

	if ( false === $inserted ) {
		wcr_log( 'error', 'Failed to write an event row.', array( 'type' => (string) $type ) );
	}
}

/**
 * Schedules a recovery send for a cart step, resume-safe.
 *
 * Reuses the unique (cart_id, step) row. An already sent, scheduled, or sending
 * step is left untouched so a step is never re-sent or duplicated; a cancelled
 * or failed step is reset to scheduled so an interrupted sequence resumes.
 *
 * @param int    $cart_id       Cart row id.
 * @param int    $step          Step number 1..3.
 * @param string $scheduled_for UTC MySQL datetime to run at.
 * @return int Send row id, or 0 when skipped or on failure.
 */
function wcr_enqueue_send( $cart_id, $step, $scheduled_for ) {
	global $wpdb;

	$table = wcr_table( 'sends' );

	if ( '' === $table ) {
		return 0;
	}

	$cart_id = absint( $cart_id );
	$step    = absint( $step );
	$now     = wcr_now();

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted whitelisted table name; values are prepared.
	$existing = $wpdb->get_row( $wpdb->prepare( "SELECT id, status FROM {$table} WHERE cart_id = %d AND step = %d", $cart_id, $step ) );

	if ( $existing ) {
		if ( in_array( $existing->status, array( 'sent', 'scheduled', 'sending' ), true ) ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reset a cancelled/failed step so the sequence can resume.
		$reset = $wpdb->update(
			$table,
			array(
				'status'           => 'scheduled',
				'scheduled_for'    => $scheduled_for,
				'token_hash'       => null,
				'token_expires_at' => null,
				'token_used_at'    => null,
				'sent_at'          => null,
				'attempts'         => 0,
				'updated_at'       => $now,
			),
			array( 'id' => absint( $existing->id ) ),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s' ),
			array( '%d' )
		);

		if ( false === $reset ) {
			wcr_log( 'error', 'Failed to reset a send row for resume.', array( 'send_id' => absint( $existing->id ) ) );
			return 0;
		}

		$send_id = absint( $existing->id );
	} else {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- First send row for this cart step.
		$inserted = $wpdb->insert(
			$table,
			array(
				'cart_id'       => $cart_id,
				'step'          => $step,
				'status'        => 'scheduled',
				'scheduled_for' => $scheduled_for,
				'created_at'    => $now,
				'updated_at'    => $now,
			),
			array( '%d', '%d', '%s', '%s', '%s', '%s' )
		);

		if ( false === $inserted ) {
			wcr_log(
				'error',
				'Failed to insert a send row.',
				array(
					'cart_id' => $cart_id,
					'step'    => $step,
				)
			);
			return 0;
		}

		$send_id = (int) $wpdb->insert_id;
	}

	if ( function_exists( 'as_schedule_single_action' ) ) {
		$timestamp = (int) strtotime( $scheduled_for . ' UTC' );
		$action_id = as_schedule_single_action( $timestamp, 'wcr_send_step', array( $send_id ), 'woo-cart-rescue' );

		if ( ! $action_id ) {
			wcr_log( 'error', 'Failed to schedule a send action.', array( 'send_id' => $send_id ) );
		}
	}

	return $send_id;
}

/**
 * Returns the first enabled step that has not yet been sent for a cart.
 *
 * Used to resume an interrupted sequence without re-sending a completed step.
 *
 * @param int $cart_id Cart row id.
 * @return int Step number 1..3, or 0 when none remain.
 */
function wcr_next_unsent_step( $cart_id ) {
	global $wpdb;

	$table   = wcr_table( 'sends' );
	$cart_id = absint( $cart_id );

	if ( '' === $table || 0 === $cart_id ) {
		return 0;
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted whitelisted table name; value is prepared.
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT step FROM {$table} WHERE cart_id = %d AND status = 'sent'", $cart_id ) );

	$sent = array();

	foreach ( (array) $rows as $row ) {
		$sent[ (int) $row->step ] = true;
	}

	for ( $step = 1; $step <= 3; $step++ ) {
		$config = wcr_get_step_config( $step );

		if ( empty( $config['enabled'] ) || isset( $sent[ $step ] ) ) {
			continue;
		}

		return $step;
	}

	return 0;
}

/**
 * Cancels every pending send for a cart and unschedules its actions.
 *
 * Targets scheduled and sending rows. The authoritative stop is the send-time
 * cart-status recheck in the worker; this is the cleanup that keeps the queue
 * from running at all.
 *
 * @param int $cart_id Cart row id.
 * @return void
 */
function wcr_cancel_pending_sends( $cart_id ) {
	global $wpdb;

	$table   = wcr_table( 'sends' );
	$cart_id = absint( $cart_id );

	if ( '' === $table || 0 === $cart_id ) {
		return;
	}

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted whitelisted table name; values are prepared.
	$pending = $wpdb->get_results(
		$wpdb->prepare( "SELECT id FROM {$table} WHERE cart_id = %d AND status IN ('scheduled','sending')", $cart_id )
	);

	$cancelled = $wpdb->query(
		$wpdb->prepare( "UPDATE {$table} SET status = 'cancelled', updated_at = %s WHERE cart_id = %d AND status IN ('scheduled','sending')", wcr_now(), $cart_id )
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	if ( false === $cancelled ) {
		wcr_log( 'error', 'Failed to cancel pending sends.', array( 'cart_id' => $cart_id ) );
		return;
	}

	if ( ! empty( $pending ) && function_exists( 'as_unschedule_all_actions' ) ) {
		foreach ( $pending as $row ) {
			as_unschedule_all_actions( 'wcr_send_step', array( (int) $row->id ), 'woo-cart-rescue' );
		}
	}
}

/**
 * Hashes an email for the opt-out suppression list.
 *
 * Lowercased and trimmed first so address variants map to one hash. The plain
 * address is never stored anywhere in the plugin's tables.
 *
 * @param string $email Email address.
 * @return string Lowercase sha256 hex hash.
 */
function wcr_email_hash( $email ) {
	return hash( 'sha256', strtolower( trim( (string) $email ) ) );
}

/**
 * Checks whether an email is on the opt-out suppression list.
 *
 * @param string $email Email address.
 * @return bool
 */
function wcr_is_opted_out( $email ) {
	global $wpdb;

	$table = wcr_table( 'optouts' );

	if ( '' === $table ) {
		return false;
	}

	$hash = wcr_email_hash( $email );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted whitelisted table name; value is prepared.
	$found = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE email_hash = %s", $hash ) );

	return ! empty( $found );
}

/**
 * Returns the order statuses that count as a real purchase.
 *
 * Only these suppress or close a recovery sequence. A block checkout creates a
 * `checkout-draft` order as soon as the shopper reaches checkout, and a
 * redirect gateway leaves an unpaid `pending` order behind; neither is a
 * purchase, and both are exactly the carts the sequence exists to recover.
 * Defaults to WooCommerce's paid statuses plus `on-hold` (offline payments
 * awaiting confirmation). Filterable through `wcr_purchase_order_statuses`.
 *
 * @return string[] Status slugs without the `wc-` prefix.
 */
function wcr_purchase_order_statuses() {
	$statuses   = function_exists( 'wc_get_is_paid_statuses' ) ? (array) wc_get_is_paid_statuses() : array( 'processing', 'completed' );
	$statuses[] = 'on-hold';

	/**
	 * Filters the order statuses that count as a purchase for recovery suppression.
	 *
	 * @param string[] $statuses Status slugs without the `wc-` prefix.
	 */
	$statuses = (array) apply_filters( 'wcr_purchase_order_statuses', $statuses );

	$clean = array();

	foreach ( $statuses as $status ) {
		$status = sanitize_key( (string) preg_replace( '/^wc-/', '', (string) $status ) );

		if ( '' !== $status ) {
			$clean[ $status ] = true;
		}
	}

	return array_keys( $clean );
}

/**
 * Whether a customer has placed a real purchase since a point in time.
 *
 * Matches on the user id and the email together, so a logged-in customer who
 * also checked out as a guest is still found. Uses the CRUD order query, so it
 * works with both HPOS and the posts store. Only statuses from
 * wcr_purchase_order_statuses() count.
 *
 * @param string $email     Customer email, or empty.
 * @param int    $user_id   User id, or 0 for guests.
 * @param string $since_gmt UTC MySQL datetime; orders created at or after it count.
 * @return bool
 */
function wcr_customer_has_order_since( $email, $user_id, $since_gmt ) {
	if ( ! function_exists( 'wc_get_orders' ) ) {
		return false;
	}

	$customers = array();
	$user_id   = absint( $user_id );
	$email     = trim( (string) $email );

	if ( $user_id > 0 ) {
		$customers[] = $user_id;
	}

	if ( '' !== $email ) {
		$customers[] = $email;
	}

	$since    = ( '' !== trim( (string) $since_gmt ) ) ? strtotime( $since_gmt . ' UTC' ) : false;
	$statuses = wcr_purchase_order_statuses();

	if ( array() === $customers || false === $since || array() === $statuses ) {
		return false;
	}

	$orders = wc_get_orders(
		array(
			'type'         => 'shop_order',
			'limit'        => 1,
			'return'       => 'ids',
			'status'       => $statuses,
			'date_created' => '>=' . $since,
			'customer'     => $customers,
		)
	);

	return ! empty( $orders );
}

/**
 * Moves an open cart to a terminal status and cancels its pending sends.
 *
 * The transition is a conditional update on the expected current statuses, so
 * concurrent activity on the row wins and a cart is never closed twice. The
 * status changes before sends are cancelled, so an in-flight worker's recheck
 * sees the closed cart and stops.
 *
 * @param int      $cart_id Cart row id.
 * @param string   $status  Terminal status: completed or unsubscribed.
 * @param string   $event   Event type to record when the cart was closed.
 * @param string   $source  Which path closed it, recorded on the event.
 * @param string[] $from    Statuses the cart may be closed from: active and/or abandoned.
 * @return bool Whether this call closed the cart.
 */
function wcr_close_cart( $cart_id, $status, $event, $source, $from = array( 'active' ) ) {
	global $wpdb;

	$table   = wcr_table( 'carts' );
	$cart_id = absint( $cart_id );
	$from    = array_values( array_intersect( (array) $from, array( 'active', 'abandoned' ) ) );

	if ( '' === $table || 0 === $cart_id || array() === $from ) {
		return false;
	}

	$now          = wcr_now();
	$placeholders = implode( ', ', array_fill( 0, count( $from ), '%s' ) );

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Trusted whitelisted table name; values are prepared.
	$updated = $wpdb->query(
		$wpdb->prepare(
			"UPDATE {$table} SET status = %s, updated_at = %s WHERE id = %d AND status IN ({$placeholders})",
			array_merge( array( (string) $status, $now, $cart_id ), $from )
		)
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

	if ( ! $updated ) {
		return false;
	}

	wcr_log_event( $cart_id, null, (string) $event, array( 'source' => (string) $source ) );
	wcr_cancel_pending_sends( $cart_id );

	return true;
}

/**
 * Loads a cart row by id.
 *
 * @param int $cart_id Cart row id.
 * @return object|null Row object, or null when absent.
 */
function wcr_get_cart( $cart_id ) {
	global $wpdb;

	$table = wcr_table( 'carts' );

	if ( '' === $table ) {
		return null;
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted whitelisted table name; value is prepared.
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", absint( $cart_id ) ) );

	return $row ? $row : null;
}

/**
 * Loads a cart row by its unique session key.
 *
 * @param string $cart_key WooCommerce session customer id.
 * @return object|null Row object, or null when absent.
 */
function wcr_get_cart_by_key( $cart_key ) {
	global $wpdb;

	$table = wcr_table( 'carts' );

	if ( '' === $table ) {
		return null;
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted whitelisted table name; value is prepared.
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE cart_key = %s", (string) $cart_key ) );

	return $row ? $row : null;
}

/**
 * Loads a send row by id.
 *
 * @param int $send_id Send row id.
 * @return object|null Row object, or null when absent.
 */
function wcr_get_send( $send_id ) {
	global $wpdb;

	$table = wcr_table( 'sends' );

	if ( '' === $table ) {
		return null;
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted whitelisted table name; value is prepared.
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", absint( $send_id ) ) );

	return $row ? $row : null;
}

/**
 * Whether the shopper behind a cart was already sent a recovery coupon lately.
 *
 * Matches on the cart's email address, and on its user account when it has
 * one, across every other cart. Without this a shopper can farm discounts by
 * abandoning a fresh cart (a new session, device, or guest checkout) each time
 * a code is used up. Only sends that actually went out count, so a send that
 * failed or stalled never blocks a later coupon. The lookback is bounded in
 * practice by the retention window, after which cart rows are purged or
 * anonymized.
 *
 * @param object $cart Cart row with id, email, and user_id.
 * @param int    $days Lookback window in days; 0 or less disables the check.
 * @return bool
 */
function wcr_recipient_had_recent_coupon( $cart, $days ) {
	global $wpdb;

	$days  = (int) $days;
	$email = isset( $cart->email ) ? trim( (string) $cart->email ) : '';

	if ( $days <= 0 || '' === $email ) {
		return false;
	}

	$sends   = wcr_table( 'sends' );
	$carts   = wcr_table( 'carts' );
	$user_id = isset( $cart->user_id ) ? absint( $cart->user_id ) : 0;
	$since   = gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted whitelisted table names; values are prepared.
	$found = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT 1 FROM {$sends} s INNER JOIN {$carts} c ON c.id = s.cart_id
			WHERE s.cart_id <> %d AND s.status = 'sent' AND s.coupon_code IS NOT NULL AND s.sent_at >= %s
			AND ( c.email = %s OR ( %d > 0 AND c.user_id = %d ) )
			LIMIT 1",
			absint( $cart->id ),
			$since,
			$email,
			$user_id,
			$user_id
		)
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	return null !== $found;
}

/**
 * Creates a unique, single-use, expiring WooCommerce coupon for a send.
 *
 * The generated coupon carries the configured discount, a usage limit of one,
 * and an expiry set from the validity window. It is tagged with the
 * `_wcr_auto_generated` meta so the retention cleanup can find and delete it.
 *
 * It is also locked to the address the reminder goes to, so a code that gets
 * forwarded or posted to a coupon site is useless to anyone else, and no
 * coupon is minted when that shopper already got one for another cart within
 * the cooldown window: the email still goes out, without a discount.
 *
 * @param int   $send_id  Send row id, stored on the coupon for auditing.
 * @param array $settings Plugin settings supplying type, amount, and validity.
 * @return string The coupon code on success, or an empty string when disabled,
 *                misconfigured, or the coupon could not be created.
 */
function wcr_generate_recovery_coupon( $send_id, $settings ) {
	if ( ! class_exists( 'WC_Coupon' ) ) {
		wcr_log( 'error', 'The WooCommerce coupon API was unavailable while generating a recovery coupon.', array( 'send_id' => absint( $send_id ) ) );
		return '';
	}

	$amount = isset( $settings['coupon_amount'] ) ? (float) $settings['coupon_amount'] : 0.0;

	if ( $amount <= 0 ) {
		return '';
	}

	$send = wcr_get_send( $send_id );
	$cart = $send ? wcr_get_cart( (int) $send->cart_id ) : null;

	if ( $cart && empty( $cart->email ) ) {
		$cart = null;
	}

	$defaults = wcr_default_settings();
	$cooldown = wcr_clamp( isset( $settings['coupon_cooldown_days'] ) ? $settings['coupon_cooldown_days'] : $defaults['coupon_cooldown_days'], 0, 365 );

	if ( $cart && wcr_recipient_had_recent_coupon( $cart, $cooldown ) ) {
		wcr_log( 'info', 'Skipped a recovery coupon: this shopper already received one within the cooldown window.', array( 'send_id' => absint( $send_id ) ) );
		return '';
	}

	$discount_type = ( isset( $settings['coupon_type'] ) && 'fixed' === $settings['coupon_type'] ) ? 'fixed_cart' : 'percent';
	$validity_days = wcr_clamp( isset( $settings['coupon_validity_days'] ) ? $settings['coupon_validity_days'] : 7, 1, 365 );
	$expires       = time() + ( $validity_days * DAY_IN_SECONDS );

	try {
		$code = 'wcr-' . bin2hex( random_bytes( 8 ) );
	} catch ( Exception $e ) {
		wcr_log( 'error', 'Failed to generate a coupon code.', array( 'send_id' => absint( $send_id ) ) );
		return '';
	}

	try {
		$coupon = new WC_Coupon();
		$coupon->set_code( $code );
		$coupon->set_discount_type( $discount_type );
		$coupon->set_amount( $amount );
		$coupon->set_usage_limit( 1 );

		if ( $cart ) {
			$coupon->set_email_restrictions( array( strtolower( trim( (string) $cart->email ) ) ) );
		}

		$coupon->set_date_expires( $expires );
		$coupon->set_description( __( 'Auto-generated abandoned cart recovery coupon.', 'woo-cart-rescue' ) );
		$coupon->update_meta_data( '_wcr_auto_generated', 'yes' );
		$coupon->update_meta_data( '_wcr_send_id', absint( $send_id ) );
		$coupon_id = $coupon->save();
	} catch ( Exception $e ) {
		wcr_log( 'error', 'Failed to create a recovery coupon.', array( 'send_id' => absint( $send_id ) ) );
		return '';
	}

	if ( ! $coupon_id ) {
		wcr_log( 'error', 'Recovery coupon did not persist.', array( 'send_id' => absint( $send_id ) ) );
		return '';
	}

	return $code;
}

/**
 * Deletes an auto-generated recovery coupon by code.
 *
 * Used when the email that would have carried the coupon was never delivered,
 * so an undelivered single-use coupon does not linger until it expires. Only
 * coupons this plugin generated (tagged `_wcr_auto_generated`) are deleted.
 *
 * @param string $code Coupon code.
 * @return bool Whether a coupon was deleted.
 */
function wcr_delete_recovery_coupon( $code ) {
	$code = (string) $code;

	if ( '' === $code || ! function_exists( 'wc_get_coupon_id_by_code' ) || ! class_exists( 'WC_Coupon' ) ) {
		return false;
	}

	$coupon_id = wc_get_coupon_id_by_code( $code );

	if ( ! $coupon_id ) {
		return false;
	}

	$coupon = new WC_Coupon( $coupon_id );

	if ( 'yes' !== $coupon->get_meta( '_wcr_auto_generated' ) ) {
		return false;
	}

	return (bool) $coupon->delete( true );
}

/**
 * Returns the backoff before retrying a failed send, in minutes. Pure.
 *
 * Attempts are counted from 1. A send gets at most $max_attempts dispatches;
 * once the attempt that just failed reaches it, no retry is due and 0 is
 * returned. The delay grows 15, 60, then 240 minutes, so a short mail outage
 * is ridden out without hammering a broken mailer.
 *
 * @param int $attempt      Number of the attempt that just failed, from 1.
 * @param int $max_attempts Maximum dispatch attempts for one send.
 * @return int Minutes until the next attempt, or 0 when the send should fail for good.
 */
function wcr_send_retry_delay( $attempt, $max_attempts ) {
	$attempt      = (int) $attempt;
	$max_attempts = (int) $max_attempts;

	if ( $attempt < 1 || $attempt >= $max_attempts ) {
		return 0;
	}

	$schedule = array(
		1 => 15,
		2 => 60,
	);

	return isset( $schedule[ $attempt ] ) ? $schedule[ $attempt ] : 240;
}

/**
 * Formats the configured coupon discount as a short human-readable offer.
 *
 * Used in the recovery email to describe the incentive, for example "10% off"
 * or "$10.00 off". Returns an empty string when the amount is not positive.
 *
 * @param array  $settings Plugin settings supplying type and amount.
 * @param string $currency Currency code for a fixed-amount discount.
 * @return string
 */
function wcr_format_coupon_offer( $settings, $currency = '' ) {
	$amount = isset( $settings['coupon_amount'] ) ? (float) $settings['coupon_amount'] : 0.0;

	if ( $amount <= 0 ) {
		return '';
	}

	if ( isset( $settings['coupon_type'] ) && 'fixed' === $settings['coupon_type'] ) {
		$value = function_exists( 'wc_price' )
			? wp_strip_all_tags( wc_price( $amount, array( 'currency' => (string) $currency ) ) )
			: number_format( $amount, 2 );
	} else {
		$formatted = function_exists( 'number_format_i18n' ) ? number_format_i18n( $amount ) : (string) $amount;
		$value     = $formatted . '%';
	}

	/* translators: %s: discount amount, for example "10%" or "$10.00". */
	return sprintf( __( '%s off', 'woo-cart-rescue' ), $value );
}

/**
 * Substitutes {tag} placeholders in a template string. Pure.
 *
 * Unmatched tags are left untouched. Callers supply already-resolved values,
 * including any neutral fallback (for example an empty customer name).
 *
 * @param string $template Template containing {tag} placeholders.
 * @param array  $data     Map of tag name (without braces) to replacement value.
 * @return string
 */
function wcr_render_merge_tags( $template, $data ) {
	$template = (string) $template;

	if ( ! is_array( $data ) || array() === $data ) {
		return $template;
	}

	$pairs = array();

	foreach ( $data as $key => $value ) {
		$pairs[ '{' . $key . '}' ] = (string) $value;
	}

	// One pass: a value that itself contains a {tag} (a shopper's name typed as
	// "{coupon_code}", say) is inserted as written instead of being expanded by a later tag.
	return strtr( $template, $pairs );
}

/**
 * Builds the signed unsubscribe URL for a token.
 *
 * The same URL serves the link in the email body (GET shows a confirmation
 * form), the form's own POST, and the one-click POST a mailbox provider sends
 * from the List-Unsubscribe header.
 *
 * @param string $token Full token string.
 * @return string
 */
function wcr_unsubscribe_url( $token ) {
	return add_query_arg(
		array(
			'wcr_action' => 'unsubscribe',
			'wcr_token'  => rawurlencode( (string) $token ),
		),
		home_url( '/' )
	);
}

/**
 * Builds the RFC 2369 / RFC 8058 list-unsubscribe headers for a recovery email. Pure.
 *
 * `List-Unsubscribe` lets mail clients show their own unsubscribe control, and
 * `List-Unsubscribe-Post` declares one-click support: the mailbox provider
 * POSTs `List-Unsubscribe=One-Click` to the URL. RFC 8058 only allows the
 * one-click form over HTTPS, so a plain-HTTP site gets the first header only.
 * A URL carrying anything that could break out of the header line yields no
 * headers at all.
 *
 * @param string $unsubscribe_url Signed unsubscribe URL.
 * @return string[] Header lines without line endings.
 */
function wcr_list_unsubscribe_headers( $unsubscribe_url ) {
	$url = trim( (string) $unsubscribe_url );

	if ( '' === $url || preg_match( '/[\s<>"]/', $url ) ) {
		return array();
	}

	$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );

	if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
		return array();
	}

	$headers = array( 'List-Unsubscribe: <' . $url . '>' );

	if ( 'https' === $scheme ) {
		$headers[] = 'List-Unsubscribe-Post: List-Unsubscribe=One-Click';
	}

	return $headers;
}

/**
 * Clamps an integer into an inclusive range.
 *
 * @param mixed $value Raw value.
 * @param int   $min   Lower bound.
 * @param int   $max   Upper bound.
 * @return int
 */
function wcr_clamp( $value, $min, $max ) {
	$value = (int) $value;

	if ( $value < $min ) {
		return $min;
	}

	if ( $value > $max ) {
		return $max;
	}

	return $value;
}

/**
 * Sanitizes and bounds the settings option on save.
 *
 * Merges over the current settings so fields not present in a given form are
 * preserved. Out-of-range numbers are clamped and a settings-error notice
 * explains each clamp when the admin notices API is available.
 *
 * @param mixed $input Raw posted settings.
 * @return array Clean settings.
 */
function wcr_sanitize_settings( $input ) {
	$current  = wcr_get_settings();
	$defaults = wcr_default_settings();
	$clean    = $current;

	if ( ! is_array( $input ) ) {
		$input = array();
	}

	$clean['enabled'] = ! empty( $input['enabled'] );

	$idle                 = isset( $input['idle_window'] ) ? absint( $input['idle_window'] ) : (int) $current['idle_window'];
	$clean['idle_window'] = wcr_clamp( $idle, 5, 10080 );

	if ( $clean['idle_window'] !== $idle && function_exists( 'add_settings_error' ) ) {
		add_settings_error( 'wcr_settings', 'wcr_idle_clamped', __( 'The idle window was adjusted to the allowed range (5 to 10080 minutes).', 'woo-cart-rescue' ), 'warning' );
	}

	$retention               = isset( $input['retention_days'] ) ? absint( $input['retention_days'] ) : (int) $current['retention_days'];
	$clean['retention_days'] = wcr_clamp( $retention, 1, 3650 );

	if ( $clean['retention_days'] !== $retention && function_exists( 'add_settings_error' ) ) {
		add_settings_error( 'wcr_settings', 'wcr_retention_clamped', __( 'The retention window was adjusted to the allowed range (1 to 3650 days).', 'woo-cart-rescue' ), 'warning' );
	}

	$ttl                     = isset( $input['token_ttl_days'] ) ? absint( $input['token_ttl_days'] ) : (int) $current['token_ttl_days'];
	$clean['token_ttl_days'] = wcr_clamp( $ttl, 1, 365 );

	$attribution               = isset( $input['attribution_days'] ) ? absint( $input['attribution_days'] ) : (int) $current['attribution_days'];
	$clean['attribution_days'] = wcr_clamp( $attribution, 0, 365 );

	$label = isset( $input['consent_label'] ) ? trim( sanitize_text_field( $input['consent_label'] ) ) : (string) $current['consent_label'];

	if ( '' === $label ) {
		$label = $defaults['consent_label'];
	}

	$clean['consent_label'] = $label;

	$clean['coupon_enabled'] = ! empty( $input['coupon_enabled'] );

	$type                 = isset( $input['coupon_type'] ) ? sanitize_key( $input['coupon_type'] ) : (string) $current['coupon_type'];
	$clean['coupon_type'] = in_array( $type, array( 'percent', 'fixed' ), true ) ? $type : 'percent';

	$amount = isset( $input['coupon_amount'] ) ? (float) $input['coupon_amount'] : (float) $current['coupon_amount'];

	if ( $amount < 0 ) {
		$amount = 0.0;
	}

	// Percentage discounts cannot exceed 100; fixed amounts are left to the store owner.
	if ( 'percent' === $clean['coupon_type'] && $amount > 100 ) {
		$amount = 100.0;
	}

	$clean['coupon_amount'] = round( $amount, 2 );

	$validity                      = isset( $input['coupon_validity_days'] ) ? absint( $input['coupon_validity_days'] ) : (int) $current['coupon_validity_days'];
	$clean['coupon_validity_days'] = wcr_clamp( $validity, 1, 365 );

	$cooldown                      = isset( $input['coupon_cooldown_days'] ) ? absint( $input['coupon_cooldown_days'] ) : (int) $current['coupon_cooldown_days'];
	$clean['coupon_cooldown_days'] = wcr_clamp( $cooldown, 0, 365 );

	$step_defaults  = wcr_step_defaults();
	$clean['steps'] = array();

	foreach ( array( 1, 2, 3 ) as $step ) {
		$in = ( isset( $input['steps'][ $step ] ) && is_array( $input['steps'][ $step ] ) ) ? $input['steps'][ $step ] : array();

		$clean['steps'][ $step ] = array(
			'enabled' => ! empty( $in['enabled'] ),
			'delay'   => wcr_clamp( isset( $in['delay'] ) ? absint( $in['delay'] ) : $step_defaults[ $step ]['delay'], 1, 43200 ),
			'coupon'  => ! empty( $in['coupon'] ),
		);
	}

	return $clean;
}

/**
 * Whether the active theme is a block theme.
 *
 * @return bool
 */
function wcr_is_block_theme() {
	return function_exists( 'wp_is_block_theme' ) && function_exists( 'do_blocks' ) && wp_is_block_theme();
}

/**
 * Renders the block theme's header and footer template parts once per request.
 *
 * They go through the core Template Part block, the way the theme's own
 * templates include them, so they get the <header> and <footer> landmarks and
 * the theme's markup. They are rendered before wp_head(), as core's block
 * template canvas renders the template, so the styles their blocks enqueue
 * are printed in the head.
 *
 * @return array{header:string,footer:string}
 */
function wcr_block_theme_parts() {
	static $parts = array();

	$theme = get_stylesheet();

	if ( ! isset( $parts[ $theme ] ) ) {
		$parts[ $theme ] = array(
			'header' => (string) do_blocks( '<!-- wp:template-part {"slug":"header","tagName":"header"} /-->' ),
			'footer' => (string) do_blocks( '<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->' ),
		);
	}

	return $parts[ $theme ];
}

/**
 * Opens one of the plugin's standalone pages (restore confirmation, unsubscribe).
 *
 * A classic theme provides header.php through get_header(). A block theme has
 * no header.php, and get_header() would fall back to core's deprecated
 * theme-compat header: a deprecation notice and markup that matches no block
 * theme. Block themes get the document head and the theme's header template
 * part instead.
 *
 * @return void
 */
function wcr_page_header() {
	if ( ! wcr_is_block_theme() ) {
		get_header();
		return;
	}

	$parts = wcr_block_theme_parts();
	?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>" />
	<meta name="viewport" content="width=device-width, initial-scale=1" />
	<?php if ( ! current_theme_supports( 'title-tag' ) ) : ?>
		<title><?php echo esc_html( wp_get_document_title() ); ?></title>
	<?php endif; ?>
	<?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
	<?php wp_body_open(); ?>
<div class="wp-site-blocks">
	<?php
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Rendered block markup from the theme's own template part.
	echo $parts['header'];
}

/**
 * Closes a page opened with wcr_page_header().
 *
 * @return void
 */
function wcr_page_footer() {
	if ( ! wcr_is_block_theme() ) {
		get_footer();
		return;
	}

	$parts = wcr_block_theme_parts();

	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Rendered block markup from the theme's own template part.
	echo $parts['footer'];
	?>
</div>
	<?php wp_footer(); ?>
</body>
</html>
	<?php
}
