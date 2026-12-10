<?php
/**
 * Uninstall cleanup for trackd.one – Privacy-friendly Analytics.
 *
 * Runs only when the plugin is deleted in WordPress. Removes the plugin's
 * option and cached data on every site (multisite: all sites of the network).
 *
 * Deliberately kept: the order meta `_trackd_revenue_sent` on WooCommerce
 * orders. It is part of the shop's order records (a timestamp, no personal
 * data), removing it would mean loading and saving every order, and keeping it
 * prevents already reported orders from being counted again if the plugin is
 * installed again later. The proxy's per-IP rate-limit counters are
 * transients that expire after one minute and are removed by WordPress'
 * regular cleanup of expired transients.
 *
 * @package TrackdAnalytics
 */

// Guard: only run in a genuine uninstall context.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Delete the plugin's options and transients on the current site.
 *
 * @return void
 */
function trackd_uninstall_site() {
	delete_option( 'trackd_settings' );
	delete_transient( 'trackd_widget_data' );
	delete_transient( 'trackd_connection' );
	foreach ( array( 'trackd_proxy_js_t', 'trackd_proxy_js_vitals' ) as $trackd_name ) {
		delete_transient( $trackd_name );
		delete_transient( $trackd_name . '_fail' );
		delete_option( $trackd_name . '_last' );
	}
	delete_transient( 'trackd_proxy_down' );
	delete_transient( 'trackd_proxy_limited' );
	delete_transient( 'trackd_proxy_key_rejected' );
	delete_transient( 'trackd_proxy_private_ip' );
	delete_transient( 'trackd_proxy_cdn_untrusted' );
	// Pending WooCommerce order sync jobs (Action Scheduler, or WP-Cron without it).
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( 'trackd_order_sync' );
	}
	wp_unschedule_hook( 'trackd_order_sync' );
}

if ( is_multisite() ) {
	// Every site of the network, in pages of 100 (get_sites() returns at most 100 by default).
	$trackd_offset = 0;
	do {
		$trackd_site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 100,
				'offset' => $trackd_offset,
			)
		);
		foreach ( $trackd_site_ids as $trackd_site_id ) {
			switch_to_blog( $trackd_site_id );
			trackd_uninstall_site();
			restore_current_blog();
		}
		$trackd_offset += 100;
	} while ( count( $trackd_site_ids ) === 100 );
} else {
	trackd_uninstall_site();
}
