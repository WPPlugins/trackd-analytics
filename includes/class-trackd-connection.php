<?php
/**
 * Connection check for the settings page: with an API key, asks trackd.one whether the Website ID exists for this
 * key, whether its domain matches this site and whether pageviews arrived in the last 24 hours.
 *
 * @package TrackdAnalytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Connection check.
 */
class Trackd_Connection {

	const TRANSIENT = 'trackd_connection';
	const ACTION    = 'trackd_check_connection';
	const AJAX      = 'trackd_connection';

	/**
	 * Hook into WordPress (admin only).
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_recheck' ) );
		add_action( 'wp_ajax_' . self::AJAX, array( __CLASS__, 'ajax' ) );
	}

	/**
	 * The settings page loads the check after rendering (it can take up to 2 × 5 s when trackd.one is slow):
	 * returns the result line as HTML and whether it is a problem that turns the status card grey.
	 *
	 * @return void
	 */
	public static function ajax() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}
		check_ajax_referer( self::AJAX );
		$conn = self::result();
		ob_start();
		Trackd_Admin::render_connection( $conn );
		wp_send_json_success(
			array(
				'html' => (string) ob_get_clean(),
				'bad'  => self::is_problem( $conn ),
			)
		);
	}

	/**
	 * Whether a result means that no data is recorded (status card shown as "off").
	 *
	 * @param array $conn Result.
	 * @return bool
	 */
	public static function is_problem( $conn ) {
		return in_array( $conn['state'], array( 'domain', 'not_found', 'invalid_key', 'locked', 'suspended' ), true );
	}

	/**
	 * The result without contacting trackd.one: the cached one, the local states (no_id, no_key), or null when the
	 * check still has to run.
	 *
	 * @return array{state:string}|null
	 */
	public static function cached() {
		if ( '' === (string) Trackd_Settings::get( 'website_id' ) ) {
			return array( 'state' => 'no_id' );
		}
		if ( '' === (string) Trackd_Settings::get( 'api_key' ) ) {
			return array( 'state' => 'no_key' );
		}
		$cached = get_transient( self::TRANSIENT );
		return is_array( $cached ) && isset( $cached['state'] ) ? $cached : null;
	}

	/**
	 * "Check connection" button: drop the cached result and go back to the settings page.
	 *
	 * @return void
	 */
	public static function handle_recheck() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'trackd-analytics' ), 403 );
		}
		check_admin_referer( self::ACTION );
		delete_transient( self::TRANSIENT );
		wp_safe_redirect( admin_url( 'options-general.php?page=' . Trackd_Admin::PAGE ) );
		exit;
	}

	/**
	 * URL of the "Check connection" button.
	 *
	 * @return string
	 */
	public static function recheck_url() {
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION ), self::ACTION );
	}

	/**
	 * Whether a host belongs to a website domain (same host, www. ignored, or a subdomain of it) — the rule
	 * trackd.one uses to accept tracking requests.
	 *
	 * @param string $host   Host of this site.
	 * @param string $domain Domain stored in trackd.one.
	 * @return bool
	 */
	public static function host_matches( $host, $domain ) {
		$strip = function ( $h ) {
			return preg_replace( '/^www\./', '', strtolower( trim( (string) $h ) ) );
		};
		$h = $strip( $host );
		$d = $strip( $domain );
		return '' !== $d && ( $h === $d || substr( $h, -strlen( '.' . $d ) ) === '.' . $d );
	}

	/**
	 * Result of the check (10-minute cache, errors 1 minute).
	 *
	 * States: no_id · no_key · ok (pageviews > 0) · no_data · domain · not_found · invalid_key · plan · suspended ·
	 * forbidden · locked · network · error. Extra keys: pageviews, domain, host.
	 *
	 * @return array{state:string}
	 */
	public static function result() {
		$cached = self::cached();
		if ( null !== $cached ) {
			return $cached;
		}
		$result = self::check();
		set_transient( self::TRANSIENT, $result, in_array( $result['state'], array( 'ok', 'no_data', 'domain' ), true ) ? 10 * MINUTE_IN_SECONDS : MINUTE_IN_SECONDS );
		return $result;
	}

	/**
	 * Ask trackd.one (two GET requests, 5 s timeout each, no redirects).
	 *
	 * @return array{state:string}
	 */
	private static function check() {
		$id   = (string) Trackd_Settings::get( 'website_id' );
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );

		$list = self::get( '/api/v1/websites' );
		if ( 'ok' !== $list['state'] ) {
			return $list;
		}
		$site = null;
		foreach ( (array) $list['data'] as $row ) {
			if ( is_array( $row ) && isset( $row['id'] ) && $id === (string) $row['id'] ) {
				$site = $row;
				break;
			}
		}
		if ( null === $site ) {
			return array( 'state' => 'not_found' );
		}
		$domain = isset( $site['domain'] ) ? (string) $site['domain'] : '';
		if ( ! self::host_matches( $host, $domain ) ) {
			return array( 'state' => 'domain', 'domain' => $domain, 'host' => $host );
		}

		$stats = self::get(
			'/api/v1/websites/' . rawurlencode( $id ) . '/stats',
			array(
				'from' => gmdate( 'Y-m-d\TH:i:s\Z', time() - DAY_IN_SECONDS ),
				'to'   => gmdate( 'Y-m-d\TH:i:s\Z' ),
			)
		);
		if ( 'ok' !== $stats['state'] ) {
			return $stats;
		}
		$views = isset( $stats['data']['pageviews'] ) ? (int) $stats['data']['pageviews'] : 0;
		return array( 'state' => $views > 0 ? 'ok' : 'no_data', 'pageviews' => $views, 'domain' => $domain );
	}

	/**
	 * State for a 403 answer of the Read API, from its error message: the account is suspended, the plan has no
	 * API access, or another refusal.
	 *
	 * @param mixed $data Decoded response body.
	 * @return string suspended · plan · forbidden
	 */
	public static function forbidden_state( $data ) {
		$error = is_array( $data ) && isset( $data['error'] ) && is_string( $data['error'] ) ? strtolower( $data['error'] ) : '';
		if ( false !== strpos( $error, 'suspend' ) ) {
			return 'suspended';
		}
		if ( false !== strpos( $error, 'plan' ) ) {
			return 'plan';
		}
		return 'forbidden';
	}

	/**
	 * One authenticated GET request to the Read API.
	 *
	 * @param string $path  Path below the server URL.
	 * @param array  $query Query arguments.
	 * @return array{state:string, data?:mixed}
	 */
	private static function get( $path, $query = array() ) {
		$url      = Trackd_Settings::server_url() . $path;
		$response = Trackd_Http::request(
			'GET',
			$query ? add_query_arg( array_map( 'rawurlencode', $query ), $url ) : $url,
			array(
				'timeout' => 5,
				'headers' => array(
					'Authorization' => 'Bearer ' . Trackd_Settings::get( 'api_key' ),
					'Accept'        => 'application/json',
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return array( 'state' => 'network' );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		switch ( $code ) {
			case 200:
				return is_array( $data ) ? array( 'state' => 'ok', 'data' => $data ) : array( 'state' => 'error' );
			case 401:
				return array( 'state' => 'invalid_key' );
			case 402:
				return array( 'state' => 'locked' );
			case 403:
				return array( 'state' => self::forbidden_state( $data ) );
			case 404:
				return array( 'state' => 'not_found' );
			default:
				return array( 'state' => 'error' );
		}
	}
}
