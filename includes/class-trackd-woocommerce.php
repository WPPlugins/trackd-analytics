<?php
/**
 * WooCommerce: purchases with order lines, shop funnel events and payment status.
 *
 * - Order-received ("thank you") page: a `purchase` event with total,
 *   currency, order number, order lines (max. 50) and the payment status —
 *   `paid` (processing / completed) or `pending` (e.g. bank transfer, on hold).
 *   It is output on every valid view of that page (order key checked), so a
 *   purchase is not lost when the first view could not send it (script
 *   blocked, connection dropped); trackd.one counts every order number only
 *   once. The order meta `_trackd_revenue_sent` (HPOS-safe CRUD API) only marks
 *   the order as reported, for the status sync.
 * - Product page: `view_item`; "Add to cart": `add_to_cart`; checkout page:
 *   `begin_checkout` (front-end helper, product id / name / price only).
 * - Server-side report and status sync (optional, needs an API key with the
 *   "orders" permission): when a checkout order is placed (on hold) or paid,
 *   and whenever a reported order changes status or is refunded, its current
 *   status, gross total, currency and refunded amount are sent to API v1 —
 *   even if the visitor's browser never sent the purchase. The request runs
 *   in an Action Scheduler job (WP-Cron without it), never in the shop
 *   request, and is retried on network errors, 429 and 5xx.
 *
 * @package TrackdAnalytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WooCommerce revenue tracking.
 */
class Trackd_WooCommerce {

	const META_KEY = '_trackd_revenue_sent';

	/** Action Scheduler / WP-Cron hook of the order sync job. */
	const SYNC_HOOK = 'trackd_order_sync';

	/** Action Scheduler group. */
	const SYNC_GROUP = 'trackd-analytics';

	/** Attempts per sync job (first try + retries after 1 min, 5 min, 30 min, 2 h). */
	const MAX_ATTEMPTS = 5;

	/** Max. order lines per purchase (trackd.one stores up to 50). */
	const MAX_ITEMS = 50;

	/**
	 * Hook into WordPress.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'trackd_enqueued', array( __CLASS__, 'maybe_add_purchase' ) );
		add_action( 'trackd_enqueued', array( __CLASS__, 'maybe_add_shop_events' ) );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_status_changed' ), 10, 3 );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'on_refunded' ), 10, 1 );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'on_order_event' ), 20, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'on_store_api_order' ), 20, 1 );
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'on_order_event' ), 20, 1 );
		add_action( self::SYNC_HOOK, array( __CLASS__, 'run_sync' ), 10, 2 );
	}

	/**
	 * Whether WooCommerce is active.
	 *
	 * @return bool
	 */
	public static function is_active() {
		return class_exists( 'WooCommerce' ) && function_exists( 'wc_get_order' );
	}

	/**
	 * Product data for events: id (SKU if set, else the product ID), name, price.
	 *
	 * @param WC_Product $product Product.
	 * @return array
	 */
	public static function product_data( $product ) {
		$sku = (string) $product->get_sku();
		return array(
			'product_id' => '' !== $sku ? $sku : (string) $product->get_id(),
			'name'       => wp_strip_all_tags( (string) $product->get_name() ),
			'price'      => round( (float) wc_get_price_to_display( $product ), 2 ),
		);
	}

	/**
	 * Order lines of an order (max. MAX_ITEMS): id, name, category, unit price, quantity.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public static function order_items( $order ) {
		$items = array();
		foreach ( $order->get_items() as $item ) {
			if ( count( $items ) >= self::MAX_ITEMS ) {
				break;
			}
			if ( ! is_a( $item, 'WC_Order_Item_Product' ) ) {
				continue;
			}
			$qty     = max( 1, (int) $item->get_quantity() );
			$product = $item->get_product();
			$line    = array(
				'id'       => (string) $item->get_product_id(),
				'name'     => wp_strip_all_tags( (string) $item->get_name() ),
				'price'    => round( ( (float) $item->get_total() + (float) $item->get_total_tax() ) / $qty, 2 ),
				'quantity' => $qty,
			);
			if ( $product ) {
				$sku = (string) $product->get_sku();
				if ( '' !== $sku ) {
					$line['id'] = $sku;
				}
				$terms = get_the_terms( $product->get_parent_id() ? $product->get_parent_id() : $product->get_id(), 'product_cat' );
				if ( is_array( $terms ) && ! empty( $terms ) ) {
					$line['category'] = wp_strip_all_tags( (string) $terms[0]->name );
				}
			}
			$items[] = $line;
		}
		return $items;
	}

	/**
	 * On the order-received page: pass the purchase to the event helper (on every valid view; trackd.one
	 * deduplicates by order number).
	 *
	 * @return void
	 */
	public static function maybe_add_purchase() {
		if ( ! self::is_active() || ! Trackd_Settings::get( 'woo_revenue' ) ) {
			return;
		}
		if ( ! function_exists( 'is_order_received_page' ) || ! is_order_received_page() ) {
			return;
		}

		global $wp;
		$order_id = isset( $wp->query_vars['order-received'] ) ? absint( $wp->query_vars['order-received'] ) : 0;
		if ( ! $order_id ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			return;
		}

		// Same check WooCommerce itself uses for the thank-you page: the order key
		// from the URL proves this visitor placed the order (no WordPress nonce
		// exists for this public, emailed URL).
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$key = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		if ( '' === $key || ! hash_equals( (string) $order->get_order_key(), (string) $key ) ) {
			return;
		}
		// Failed / cancelled orders are not purchases.
		if ( $order->has_status( array( 'failed', 'cancelled', 'refunded' ) ) ) {
			return;
		}
		// Test orders (billing e-mail on the "Ignore test orders" list) are never reported — and, as they are not
		// marked as reported, never synced either.
		if ( self::is_test_order( $order ) ) {
			return;
		}

		$total = (float) $order->get_total();
		if ( $total <= 0 ) {
			return;
		}

		// Marker for the status sync only (written once) — it no longer suppresses the purchase on later views.
		if ( ! $order->get_meta( self::META_KEY ) ) {
			$order->update_meta_data( self::META_KEY, time() );
			$order->save();
		}

		Trackd_Tracker::add_data(
			'purchase',
			array(
				'amount'   => round( $total, 2 ),
				'currency' => (string) $order->get_currency(),
				'order'    => (string) $order->get_order_number(),
				// Unpaid (pending, on hold — e.g. bank transfer): counted as revenue once paid.
				'status'   => $order->is_paid() ? 'paid' : 'pending',
				'items'    => self::order_items( $order ),
			)
		);
	}

	/**
	 * Whether the order's billing e-mail is on the "Ignore test orders" list (exact address or @domain). The
	 * comparison happens on this server; the e-mail address is never sent to trackd.one.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function is_test_order( $order ) {
		$email = strtolower( trim( (string) $order->get_billing_email() ) );
		if ( '' === $email ) {
			return false;
		}
		foreach ( Trackd_Settings::lines( 'woo_ignore' ) as $entry ) {
			if ( $email === $entry || ( '@' === $entry[0] && substr( $email, -strlen( $entry ) ) === $entry ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Shop funnel events: product page (view_item + add_to_cart on the form),
	 * catalog AJAX add-to-cart and the checkout page (begin_checkout).
	 *
	 * @return void
	 */
	public static function maybe_add_shop_events() {
		if ( ! self::is_active() || ! Trackd_Settings::get( 'woo_revenue' ) ) {
			return;
		}
		$shop = array( 'cart' => true );
		if ( function_exists( 'is_product' ) && is_product() ) {
			$product = wc_get_product( get_queried_object_id() );
			if ( $product ) {
				$shop['product'] = self::product_data( $product );
			}
		}
		if ( function_exists( 'is_checkout' ) && is_checkout() && ! ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) ) {
			$shop['checkout'] = array(
				'value'    => WC()->cart ? round( (float) WC()->cart->get_total( 'edit' ), 2 ) : 0,
				'currency' => get_woocommerce_currency(),
			);
		}
		Trackd_Tracker::add_data( 'shop', $shop );
	}

	/**
	 * Whether the server-side sync is configured: revenue tracking on, Website ID and API key set.
	 *
	 * @return bool
	 */
	private static function can_sync() {
		return Trackd_Settings::get( 'woo_revenue' ) && '' !== (string) Trackd_Settings::get( 'api_key' ) && '' !== (string) Trackd_Settings::get( 'website_id' );
	}

	/**
	 * Report a checkout order server-side once it is placed for real (on hold, e.g. bank transfer) or paid —
	 * independent of the thank-you page. Orders still waiting for the payment provider ("pending payment") are
	 * reported only when their status changes; orders created in the admin are not reported. Marks the order so
	 * later status changes and refunds are synced.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	public static function maybe_report( $order ) {
		if ( ! is_a( $order, 'WC_Order' ) || ! self::can_sync() || $order->get_meta( self::META_KEY ) ) {
			return;
		}
		if ( ! in_array( (string) $order->get_created_via(), array( 'checkout', 'store-api' ), true ) ) {
			return;
		}
		if ( ! ( $order->is_paid() || $order->has_status( 'on-hold' ) ) || (float) $order->get_total() <= 0 || self::is_test_order( $order ) ) {
			return;
		}
		$order->update_meta_data( self::META_KEY, time() );
		$order->save_meta_data();
		self::sync( $order );
	}

	/**
	 * Classic checkout processed / payment complete.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public static function on_order_event( $order_id ) {
		if ( self::can_sync() ) {
			self::maybe_report( wc_get_order( $order_id ) );
		}
	}

	/**
	 * Block checkout (Store API) processed.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	public static function on_store_api_order( $order ) {
		if ( self::can_sync() ) {
			self::maybe_report( $order );
		}
	}

	/**
	 * Status change: sync a reported order; report a checkout order that just became on hold or paid.
	 *
	 * @param int    $order_id   Order ID.
	 * @param string $old_status Previous status (without wc-).
	 * @param string $new_status New status (without wc-).
	 * @return void
	 */
	public static function on_status_changed( $order_id, $old_status, $new_status ) {
		if ( ! self::can_sync() ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		if ( $order->get_meta( self::META_KEY ) ) {
			self::sync( $order );
		} else {
			self::maybe_report( $order );
		}
	}

	/**
	 * Status sync: (partial) refund.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public static function on_refunded( $order_id ) {
		if ( ! self::can_sync() ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( $order && $order->get_meta( self::META_KEY ) ) {
			self::sync( $order );
		}
	}

	/**
	 * Current state of an order for PATCH /api/v1/websites/<id>/orders/<number>: status (paid / pending /
	 * cancelled), gross order total and currency (authoritative for trackd.one, also when the browser never sent
	 * the purchase) and the refunded amount.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public static function order_state( $order ) {
		$total = round( (float) $order->get_total(), 2 );
		if ( $order->has_status( array( 'cancelled', 'failed' ) ) ) {
			$status = 'cancelled';
		} elseif ( $order->is_paid() || $order->has_status( 'refunded' ) ) {
			$status = 'paid';
		} else {
			$status = 'pending';
		}
		$body     = array(
			'status'   => $status,
			'amount'   => $total,
			'currency' => (string) $order->get_currency(),
		);
		$refunded = $order->has_status( 'refunded' ) ? $total : min( $total, round( (float) $order->get_total_refunded(), 2 ) );
		if ( $refunded > 0 ) {
			$body['refunded_amount'] = $refunded;
		}
		return $body;
	}

	/**
	 * Queue a sync job for the order (Action Scheduler, bundled with WooCommerce; WP-Cron as fallback). The job
	 * sends the order's state at the time it runs, so jobs never overwrite a newer status with an older one.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	private static function sync( $order ) {
		if ( self::can_sync() ) {
			self::schedule( (int) $order->get_id(), 1, 0 );
		}
	}

	/**
	 * Schedule one attempt of the sync job.
	 *
	 * @param int $order_id Order ID.
	 * @param int $attempt  Attempt number (1 = first try).
	 * @param int $delay    Seconds from now (0 = as soon as possible).
	 * @return void
	 */
	private static function schedule( $order_id, $attempt, $delay ) {
		$args = array( (int) $order_id, (int) $attempt );
		if ( function_exists( 'as_enqueue_async_action' ) && function_exists( 'as_schedule_single_action' ) ) {
			// A first attempt that has not started yet will send the newest state anyway.
			if ( 1 === $attempt && function_exists( 'as_get_scheduled_actions' ) && as_get_scheduled_actions(
				array(
					'hook'     => self::SYNC_HOOK,
					'args'     => $args,
					'group'    => self::SYNC_GROUP,
					'status'   => 'pending',
					'per_page' => 1,
				),
				'ids'
			) ) {
				return;
			}
			if ( $delay > 0 ) {
				as_schedule_single_action( time() + $delay, self::SYNC_HOOK, $args, self::SYNC_GROUP );
			} else {
				as_enqueue_async_action( self::SYNC_HOOK, $args, self::SYNC_GROUP );
			}
			return;
		}
		if ( ! wp_next_scheduled( self::SYNC_HOOK, $args ) ) {
			wp_schedule_single_event( time() + $delay, self::SYNC_HOOK, $args );
		}
	}

	/**
	 * Sync job: PATCH /api/v1/websites/<id>/orders/<number> with the order's current state. Needs an API key with
	 * the "orders" permission (without a key nothing is queued; the status can still be changed in the trackd.one
	 * dashboard). Network errors, 429 and 5xx are retried (MAX_ATTEMPTS); other answers (invalid key, missing
	 * permission …) are final.
	 *
	 * @param int $order_id Order ID.
	 * @param int $attempt  Attempt number.
	 * @return void
	 */
	public static function run_sync( $order_id, $attempt = 1 ) {
		if ( ! self::is_active() || ! self::can_sync() ) {
			return;
		}
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order || ! is_a( $order, 'WC_Order' ) || ! $order->get_meta( self::META_KEY ) || self::is_test_order( $order ) ) {
			return;
		}
		$url      = Trackd_Settings::server_url() . '/api/v1/websites/' . rawurlencode( (string) Trackd_Settings::get( 'website_id' ) ) . '/orders/' . rawurlencode( (string) $order->get_order_number() );
		$response = Trackd_Http::request(
			'PATCH',
			$url,
			array(
				'timeout' => 10,
				'headers' => array(
					'Authorization' => 'Bearer ' . Trackd_Settings::get( 'api_key' ),
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode( self::order_state( $order ) ),
			)
		);
		if ( is_wp_error( $response ) ) {
			// A refused server URL or a redirect will not change by retrying.
			$retry = ! in_array( $response->get_error_code(), array( 'trackd_redirect', 'trackd_url_not_allowed' ), true );
		} else {
			$code  = (int) wp_remote_retrieve_response_code( $response );
			$retry = 429 === $code || $code >= 500;
		}
		$attempt = max( 1, (int) $attempt );
		if ( $retry && $attempt < self::MAX_ATTEMPTS ) {
			$delays = array( 60, 300, 1800, 7200 );
			self::schedule( (int) $order_id, $attempt + 1, $delays[ min( $attempt, count( $delays ) ) - 1 ] );
		}
	}
}
