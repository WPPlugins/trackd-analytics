<?php
/**
 * Optional proxy mode: serves t.js / vitals.js and forwards collect requests
 * through the site's own REST API, so ad blockers that block third-party
 * analytics hosts do not drop pageviews.
 *
 * Routes (namespace tdo/v1, deliberately neutral):
 *   GET  /wp-json/tdo/v1/s/t.js            → <server>/t.js           (cached 1 h)
 *   GET  /wp-json/tdo/v1/s/sdk/vitals.js   → <server>/sdk/vitals.js  (cached 1 h)
 *   POST /wp-json/tdo/v1/s/api/collect     → <server>/api/collect    (raw body, max 64 KB)
 *
 * Resilience: short upstream timeouts (2 s collect, 3 s scripts), a circuit
 * breaker (after an upstream failure collect answers 503 + Retry-After for
 * 60 s without contacting the server), the last good copy of each script is
 * served when the server cannot be reached (failed fetches are retried after
 * 5 minutes at the earliest), and a per-visitor-IP rate limit (no database
 * writes in normal operation). The scripts carry an ETag (304 on revalidation).
 *
 * @package TrackdAnalytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST proxy.
 */
class Trackd_Proxy {

	const NAMESPACE_ROUTE = 'tdo/v1';
	const MAX_BODY        = 65536;
	const COLLECT_TIMEOUT = 2;
	const SCRIPT_TIMEOUT  = 3;
	const BREAKER         = 'trackd_proxy_down';
	const BREAKER_TTL     = 60;
	const SCRIPT_FAIL_TTL = 300;
	const RATE_LIMIT      = 120;
	const LIMITED         = 'trackd_proxy_limited';
	const KEY_REJECTED    = 'trackd_proxy_key_rejected';
	const PRIVATE_IP      = 'trackd_proxy_private_ip';
	const CDN_UNTRUSTED   = 'trackd_proxy_cdn_untrusted';

	/**
	 * Cloudflare's published edge ranges (https://www.cloudflare.com/ips-v4 and
	 * /ips-v6, as of 2026-10-12). CF-Connecting-IP / CF-IPCountry are only
	 * trusted when the request comes from one of these addresses. Override with
	 * the `trackd_cloudflare_ranges` filter (e.g. when a load balancer sits
	 * between Cloudflare and WordPress, add its range).
	 */
	const CLOUDFLARE_RANGES = array(
		'173.245.48.0/20',
		'103.21.244.0/22',
		'103.22.200.0/22',
		'103.31.4.0/22',
		'141.101.64.0/18',
		'108.162.192.0/18',
		'190.93.240.0/20',
		'188.114.96.0/20',
		'197.234.240.0/22',
		'198.41.128.0/17',
		'162.158.0.0/15',
		'104.16.0.0/13',
		'104.24.0.0/14',
		'172.64.0.0/13',
		'131.0.72.0/22',
		'2400:cb00::/32',
		'2606:4700::/32',
		'2803:f800::/32',
		'2405:b500::/32',
		'2405:8100::/32',
		'2a06:98c0::/29',
		'2c0f:f248::/32',
	);

	/**
	 * Upstream JSON fields that are passed back to the browser.
	 *
	 * @var string[]
	 */
	private static $pass_fields = array( 'ok', 'accepted', 'rejected', 'error' );

	/**
	 * Proxied script files: route suffix => [upstream path, transient name].
	 * The last good copy lives in the option "<transient>_last" (not autoloaded),
	 * a failed fetch sets the transient "<transient>_fail" for 5 minutes.
	 *
	 * @var array
	 */
	private static $files = array(
		't'      => array( '/t.js', 'trackd_proxy_js_t' ),
		'vitals' => array( '/sdk/vitals.js', 'trackd_proxy_js_vitals' ),
	);

	/**
	 * Hook into WordPress.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_filter( 'rest_pre_serve_request', array( __CLASS__, 'serve_raw_js' ), 10, 4 );
	}

	/**
	 * Register the routes (only while proxy mode is active).
	 *
	 * @return void
	 */
	public static function register_routes() {
		if ( ! Trackd_Settings::proxy_active() ) {
			return;
		}
		// Public endpoints by design: they replace direct requests from every
		// visitor's browser to the public trackd collect endpoint / script files.
		register_rest_route(
			self::NAMESPACE_ROUTE,
			'/s/t\.js',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'get_script_t' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::NAMESPACE_ROUTE,
			'/s/sdk/vitals\.js',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'get_script_vitals' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::NAMESPACE_ROUTE,
			'/s/api/collect',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'collect' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Drop all cached proxy state (scripts, last good copies, breaker) — after
	 * the server URL or the proxy key changed, and on uninstall.
	 *
	 * @return void
	 */
	public static function reset_state() {
		foreach ( self::$files as $file ) {
			delete_transient( $file[1] );
			delete_transient( $file[1] . '_fail' );
			delete_option( $file[1] . '_last' );
		}
		delete_transient( self::BREAKER );
		delete_transient( self::LIMITED );
		delete_transient( self::KEY_REJECTED );
		delete_transient( self::PRIVATE_IP );
		delete_transient( self::CDN_UNTRUSTED );
	}

	/**
	 * Whether trackd.one rejected the proxy key (deleted / revoked) recently.
	 *
	 * @return bool
	 */
	public static function key_rejected() {
		return (bool) get_transient( self::KEY_REJECTED );
	}

	/**
	 * Whether visitor requests arrived with a private / loopback address recently
	 * (typically: the site sits behind a proxy but the proxy option is off).
	 *
	 * @return bool
	 */
	public static function private_ip_seen() {
		return (bool) get_transient( self::PRIVATE_IP );
	}

	/**
	 * Whether visitor requests arrived through a CDN / reverse proxy recently (Cloudflare edge address,
	 * CF-Connecting-IP or X-Forwarded-For present) while "Site is behind a proxy/CDN" is off — then the
	 * address of the CDN, not the visitor's, is forwarded.
	 *
	 * @return bool
	 */
	public static function cdn_untrusted_seen() {
		return (bool) get_transient( self::CDN_UNTRUSTED );
	}

	/**
	 * With "Site is behind a proxy/CDN" off: remember (once a day) that a request looked like it came through a
	 * CDN or reverse proxy, for an admin notice. Reads only the request headers; writes at most once per day.
	 *
	 * @param string $remote REMOTE_ADDR.
	 * @return void
	 */
	private static function note_untrusted_cdn( $remote ) {
		if ( Trackd_Settings::get( 'trust_proxy' ) ) {
			return;
		}
		$via_cdn = self::is_cloudflare( $remote ) || ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) || ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] );
		if ( $via_cdn && ! get_transient( self::CDN_UNTRUSTED ) ) {
			set_transient( self::CDN_UNTRUSTED, 1, DAY_IN_SECONDS );
		}
	}

	/**
	 * Whether a visitor IP can be forwarded: the trackd server rejects private,
	 * loopback, link-local and unspecified client addresses.
	 *
	 * @param string $ip IP address.
	 * @return bool
	 */
	public static function forwardable_ip( $ip ) {
		return '' !== $ip && false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	/**
	 * Seconds until the circuit breaker closes again (0 = closed).
	 *
	 * @return int
	 */
	public static function breaker_open() {
		$until = (int) get_transient( self::BREAKER );
		return $until > time() ? $until - time() : 0;
	}

	/**
	 * Open the circuit breaker for BREAKER_TTL seconds.
	 *
	 * @return void
	 */
	private static function trip_breaker() {
		set_transient( self::BREAKER, time() + self::BREAKER_TTL, self::BREAKER_TTL );
	}

	/**
	 * GET …/s/t.js
	 *
	 * @param WP_REST_Request|null $request Request.
	 * @return WP_REST_Response
	 */
	public static function get_script_t( $request = null ) {
		return self::script_response( 't', $request );
	}

	/**
	 * GET …/s/sdk/vitals.js
	 *
	 * @param WP_REST_Request|null $request Request.
	 * @return WP_REST_Response
	 */
	public static function get_script_vitals( $request = null ) {
		return self::script_response( 'vitals', $request );
	}

	/**
	 * Media type of a Content-Type header value, lower-case, without parameters.
	 *
	 * @param string $value Header value.
	 * @return string
	 */
	private static function media_type( $value ) {
		$parts = explode( ';', (string) $value, 2 );
		return strtolower( trim( $parts[0] ) );
	}

	/**
	 * Fetch one script from the trackd server.
	 *
	 * @param string $upstream URL.
	 * @return array{0:string,1:bool} [body or '', whether the server is unreachable / failing].
	 */
	private static function fetch_script( $upstream ) {
		$response = Trackd_Http::request( 'GET', $upstream, array( 'timeout' => self::SCRIPT_TIMEOUT ) );
		if ( is_wp_error( $response ) ) {
			// Network errors / timeouts open the breaker; a refused URL or a redirect does not.
			return array( '', ! in_array( $response->get_error_code(), array( 'trackd_redirect', 'trackd_url_not_allowed' ), true ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return array( '', $code >= 500 );
		}
		$type = self::media_type( wp_remote_retrieve_header( $response, 'content-type' ) );
		$text = (string) wp_remote_retrieve_body( $response );
		if ( in_array( $type, array( 'application/javascript', 'text/javascript' ), true ) && strlen( $text ) > 0 && strlen( $text ) < 200000 ) {
			return array( $text, false );
		}
		return array( '', false );
	}

	/**
	 * Serve one of the two script files: fresh cache (1 h) → upstream →
	 * last good copy (stale-if-error) → 503. With an ETag; a matching
	 * If-None-Match is answered with 304 and no body.
	 *
	 * @param string               $file    Key of self::$files.
	 * @param WP_REST_Request|null $request Request.
	 * @return WP_REST_Response
	 */
	private static function script_response( $file, $request = null ) {
		list( $path, $transient ) = self::$files[ $file ];
		$upstream                 = Trackd_Settings::server_url() . $path;

		$body   = '';
		$max    = HOUR_IN_SECONDS;
		$cached = get_transient( $transient );
		if ( is_array( $cached ) && isset( $cached['url'], $cached['body'] ) && $cached['url'] === $upstream ) {
			$body = (string) $cached['body'];
		} else {
			$last  = get_option( $transient . '_last' );
			$stale = ( is_array( $last ) && isset( $last['url'], $last['body'] ) && $last['url'] === $upstream ) ? (string) $last['body'] : '';
			if ( self::breaker_open() || get_transient( $transient . '_fail' ) ) {
				$body = $stale;
				$max  = 300;
			} else {
				list( $fresh, $down ) = self::fetch_script( $upstream );
				if ( '' !== $fresh ) {
					$body = $fresh;
					$data = array(
						'url'  => $upstream,
						'body' => $body,
					);
					set_transient( $transient, $data, HOUR_IN_SECONDS );
					if ( $stale !== $body ) {
						update_option( $transient . '_last', $data, false );
					}
				} else {
					set_transient( $transient . '_fail', 1, self::SCRIPT_FAIL_TTL );
					if ( $down ) {
						self::trip_breaker();
					}
					$body = $stale;
					$max  = 300;
				}
			}
		}

		if ( '' === $body ) {
			$result = new WP_REST_Response( '/* trackd: script unavailable */', 503 );
			$result->header( 'Cache-Control', 'no-store' );
			$result->header( 'Retry-After', (string) self::BREAKER_TTL );
		} else {
			$etag   = '"' . substr( md5( $body ), 0, 20 ) . '"';
			$match  = $request instanceof WP_REST_Request ? (string) $request->get_header( 'if_none_match' ) : '';
			$hit    = '' !== $match && in_array( $etag, array_map( 'trim', explode( ',', str_replace( 'W/', '', $match ) ) ), true );
			$result = new WP_REST_Response( $hit ? '' : $body, $hit ? 304 : 200 );
			// Like trackd.one itself: fresh for 1 h, then served stale while the browser revalidates (ETag → 304).
			$result->header( 'Cache-Control', 'public, max-age=' . $max . ( HOUR_IN_SECONDS === $max ? ', stale-while-revalidate=86400' : '' ) );
			$result->header( 'ETag', $etag );
		}
		$result->header( 'Content-Type', 'application/javascript; charset=utf-8' );
		$result->header( 'X-Content-Type-Options', 'nosniff' );
		return $result;
	}

	/**
	 * Output the proxied script files as raw JavaScript instead of JSON.
	 *
	 * @param bool             $served  Whether the request was already served.
	 * @param WP_HTTP_Response $result  Result to send.
	 * @param WP_REST_Request  $request Request.
	 * @param WP_REST_Server   $server  Server instance.
	 * @return bool
	 */
	public static function serve_raw_js( $served, $result, $request, $server ) {
		if ( $served || ! ( $request instanceof WP_REST_Request ) ) {
			return $served;
		}
		$route = $request->get_route();
		$base  = '/' . self::NAMESPACE_ROUTE . '/s/';
		if ( $base . 't.js' !== $route && $base . 'sdk/vitals.js' !== $route ) {
			return $served;
		}
		$data = $result->get_data();
		if ( ! is_string( $data ) ) {
			return $served; // An error object (e.g. route disabled) → normal JSON output.
		}
		if ( ! headers_sent() ) {
			foreach ( $result->get_headers() as $name => $value ) {
				$server->send_header( $name, $value );
			}
			status_header( $result->get_status() );
		}
		// Raw JavaScript proxied 1:1 from the configured trackd server (only the two
		// fixed files above, accepted only with Content-Type application/javascript
		// or text/javascript); HTML escaping would corrupt the script.
		echo $data; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		return true;
	}

	/**
	 * Cache / transient key for one visitor IP (salted hash, never the IP itself).
	 *
	 * @param string $ip Visitor IP.
	 * @return string
	 */
	private static function ip_key( $ip ) {
		return 'trackd_rl_' . substr( wp_hash( 'trackd-rl|' . $ip ), 0, 24 );
	}

	/**
	 * Per-visitor-IP rate limit for the collect route (default 120 requests per
	 * minute, filter `trackd_proxy_rate_limit`, 0 disables).
	 *
	 * With a persistent object cache (Redis, Memcached …) the requests are counted
	 * there per IP and minute. Without one, counting would mean two wp_options
	 * writes per pageview — instead only an IP the trackd server answered with 429
	 * is blocked for 60 s (one write per throttled IP, none in normal operation);
	 * the trackd server limits every visitor IP behind a proxy key itself.
	 *
	 * @param string $ip Visitor IP.
	 * @return bool True when the limit is exceeded.
	 */
	private static function rate_limited( $ip ) {
		/**
		 * Filter the maximum number of proxied collect requests per visitor IP and minute.
		 *
		 * @param int $limit Default 120; 0 disables the limit.
		 */
		$limit = (int) apply_filters( 'trackd_proxy_rate_limit', self::RATE_LIMIT );
		// A CDN edge address (proxy option off) stands for many visitors: never limit it as one visitor.
		if ( $limit <= 0 || '' === $ip || self::is_cloudflare( $ip ) ) {
			return false;
		}
		$key = self::ip_key( $ip );
		if ( wp_using_ext_object_cache() ) {
			$bucket = $key . '_' . (int) floor( time() / MINUTE_IN_SECONDS );
			wp_cache_add( $bucket, 0, 'trackd', 2 * MINUTE_IN_SECONDS );
			$n = wp_cache_incr( $bucket, 1, 'trackd' );
			return false !== $n && (int) $n > $limit;
		}
		return (bool) get_transient( $key );
	}

	/**
	 * The trackd server throttled this visitor IP: without an object cache, block
	 * it locally for 60 s so further requests do not reach the server. A known CDN edge address (Cloudflare,
	 * forwarded while "Site is behind a proxy/CDN" is off) is never blocked — that would block every visitor
	 * behind that edge.
	 *
	 * @param string $ip Visitor IP.
	 * @return void
	 */
	private static function block_ip( $ip ) {
		if ( '' !== $ip && ! self::is_cloudflare( $ip ) && ! wp_using_ext_object_cache() && (int) apply_filters( 'trackd_proxy_rate_limit', self::RATE_LIMIT ) > 0 ) {
			set_transient( self::ip_key( $ip ), 1, MINUTE_IN_SECONDS );
		}
	}

	/**
	 * Remember that the trackd server answered 429 (shown as an admin notice
	 * on the settings page when it happens repeatedly).
	 *
	 * @return void
	 */
	private static function note_upstream_429() {
		$state = get_transient( self::LIMITED );
		if ( ! is_array( $state ) || ! isset( $state['n'] ) ) {
			$state = array( 'n' => 0 );
		}
		$state['n'] = (int) $state['n'] + 1;
		set_transient( self::LIMITED, $state, HOUR_IN_SECONDS );
	}

	/**
	 * Number of 429 answers from the trackd server in the last hour (roughly).
	 *
	 * @return int
	 */
	public static function upstream_429_count() {
		$state = get_transient( self::LIMITED );
		return is_array( $state ) && isset( $state['n'] ) ? (int) $state['n'] : 0;
	}

	/**
	 * POST …/s/api/collect — forward the raw body to the trackd collect endpoint.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function collect( WP_REST_Request $request ) {
		$length = $request->get_header( 'content_length' );
		if ( null !== $length && (int) $length > self::MAX_BODY ) {
			return self::no_store( new WP_REST_Response( array( 'error' => 'Payload too large' ), 413 ) );
		}

		$ip = self::client_ip();
		self::note_untrusted_cdn( self::remote_addr() );
		if ( self::rate_limited( $ip ) ) {
			$result = new WP_REST_Response( array( 'error' => 'Rate limit exceeded' ), 429 );
			$result->header( 'Retry-After', '60' );
			return self::no_store( $result );
		}

		// A private / loopback visitor address would be rejected by the trackd server
		// (400) — do not forward it; remember it once for an admin notice.
		if ( ! self::forwardable_ip( $ip ) ) {
			if ( ! get_transient( self::PRIVATE_IP ) ) {
				set_transient( self::PRIVATE_IP, 1, DAY_IN_SECONDS );
			}
			return self::no_store( new WP_REST_Response( array( 'error' => 'Invalid client IP' ), 400 ) );
		}

		$wait = self::breaker_open();
		if ( $wait > 0 ) {
			return self::unavailable( $wait );
		}

		$body = (string) $request->get_body();
		if ( strlen( $body ) > self::MAX_BODY ) {
			return self::no_store( new WP_REST_Response( array( 'error' => 'Payload too large' ), 413 ) );
		}
		if ( '' === $body ) {
			return self::no_store( new WP_REST_Response( array( 'error' => 'Empty body' ), 400 ) );
		}
		// The proxy key belongs to this site's website: events for another website would be answered with 403
		// (and look like a revoked key), so they are rejected here without contacting the server.
		$invalid = self::body_error( $body );
		if ( '' !== $invalid ) {
			return self::no_store( new WP_REST_Response( array( 'error' => $invalid ), 400 ) );
		}

		$headers = array(
			'Content-Type'       => 'text/plain',
			'Origin'             => self::site_origin(),
			'X-Trackd-Proxy-Key' => (string) Trackd_Settings::get( 'proxy_key' ),
		);
		if ( '' !== $ip ) {
			$headers['X-Trackd-Client-IP'] = $ip;
		}
		$country = self::client_country();
		if ( '' !== $country ) {
			$headers['X-Trackd-Client-Country'] = $country;
		}
		$lang = Trackd_Http::clean_header( $request->get_header( 'accept_language' ), 200 );
		if ( '' !== $lang ) {
			$headers['Accept-Language'] = $lang;
		}
		// An empty user agent means: no User-Agent header (never WordPress' own).
		$ua = Trackd_Http::clean_header( $request->get_header( 'user_agent' ), 512 );

		$response = Trackd_Http::request(
			'POST',
			Trackd_Settings::server_url() . '/api/collect',
			array(
				'timeout'    => self::COLLECT_TIMEOUT,
				'headers'    => $headers,
				'user-agent' => $ua,
				'body'       => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			if ( ! in_array( $response->get_error_code(), array( 'trackd_redirect', 'trackd_url_not_allowed' ), true ) ) {
				self::trip_breaker();
			}
			return self::unavailable( self::BREAKER_TTL );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( $status >= 500 ) {
			self::trip_breaker();
			return self::unavailable( self::BREAKER_TTL );
		}
		// 429 (per-key or per-visitor limit) is not an outage: the event is dropped,
		// the breaker stays closed.
		if ( 429 === $status ) {
			self::note_upstream_429();
			self::block_ip( $ip );
		}
		if ( 403 === $status ) {
			if ( ! get_transient( self::KEY_REJECTED ) ) {
				set_transient( self::KEY_REJECTED, 1, DAY_IN_SECONDS );
			}
		} elseif ( $status < 300 && get_transient( self::KEY_REJECTED ) ) {
			delete_transient( self::KEY_REJECTED );
		}
		$raw  = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$data = array();
		if ( is_array( $raw ) ) {
			foreach ( self::$pass_fields as $field ) {
				if ( array_key_exists( $field, $raw ) && ( is_scalar( $raw[ $field ] ) || null === $raw[ $field ] ) ) {
					$data[ $field ] = $raw[ $field ];
				}
			}
		}
		if ( ! $data ) {
			$data = $status < 300 ? array( 'ok' => true ) : array( 'error' => 'Upstream error' );
		}
		$result = new WP_REST_Response( $data, $status >= 200 && $status < 500 ? $status : 502 );
		$retry  = wp_remote_retrieve_header( $response, 'retry-after' );
		if ( is_string( $retry ) && ctype_digit( $retry ) ) {
			$result->header( 'Retry-After', $retry );
		}
		return self::no_store( $result );
	}

	/**
	 * Check a collect body before forwarding: it must be a JSON object, and every website ID in it (top level,
	 * batch context, single events; key `website_id` or `w`) must be the configured Website ID.
	 *
	 * @param string $body Raw request body.
	 * @return string '' when the body may be forwarded, otherwise the error message.
	 */
	public static function body_error( $body ) {
		$data = json_decode( $body, true );
		if ( ! is_array( $data ) || ( array() !== $data && array_keys( $data ) === range( 0, count( $data ) - 1 ) ) ) {
			return 'Invalid JSON';
		}
		$own = strtolower( (string) Trackd_Settings::get( 'website_id' ) );
		if ( '' === $own ) {
			return '';
		}
		$scopes = array( $data );
		if ( isset( $data['context'] ) && is_array( $data['context'] ) ) {
			$scopes[] = $data['context'];
		}
		if ( isset( $data['events'] ) && is_array( $data['events'] ) ) {
			foreach ( $data['events'] as $event ) {
				if ( is_array( $event ) ) {
					$scopes[] = $event;
				}
			}
		}
		foreach ( $scopes as $scope ) {
			if ( isset( $scope['website_id'] ) && ( ! is_string( $scope['website_id'] ) || strtolower( $scope['website_id'] ) !== $own ) ) {
				return 'Unknown website';
			}
			// Short form `w` (only when it holds a Website ID, so an unrelated field of that name is never rejected).
			if ( isset( $scope['w'] ) && is_string( $scope['w'] ) && '' !== Trackd_Settings::sanitize_uuid( $scope['w'] ) && Trackd_Settings::sanitize_uuid( $scope['w'] ) !== $own ) {
				return 'Unknown website';
			}
		}
		return '';
	}

	/**
	 * 503 while the trackd server is unreachable (t.js and the SDKs drop the event).
	 *
	 * @param int $retry Seconds for Retry-After.
	 * @return WP_REST_Response
	 */
	private static function unavailable( $retry ) {
		$result = new WP_REST_Response(
			array(
				'ok'    => false,
				'error' => 'Upstream unavailable',
			),
			503
		);
		$result->header( 'Retry-After', (string) max( 1, (int) $retry ) );
		return self::no_store( $result );
	}

	/**
	 * Mark a response as non-cacheable.
	 *
	 * @param WP_REST_Response $response Response.
	 * @return WP_REST_Response
	 */
	private static function no_store( WP_REST_Response $response ) {
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * Scheme + host (+ port) of the site — sent as Origin so the trackd server's
	 * domain check applies exactly as for direct requests.
	 *
	 * @return string
	 */
	public static function site_origin() {
		$parts  = wp_parse_url( home_url() );
		$scheme = isset( $parts['scheme'] ) ? $parts['scheme'] : 'https';
		$host   = isset( $parts['host'] ) ? $parts['host'] : '';
		$port   = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		return $scheme . '://' . $host . $port;
	}

	/**
	 * Normalise an IP taken from a header: strips "[…]" and ":port", validates.
	 *
	 * @param string $value Raw value.
	 * @return string Valid IP or ''.
	 */
	public static function normalize_ip( $value ) {
		$value = trim( (string) $value );
		if ( preg_match( '/^\[([0-9a-fA-F:.]+)\](?::\d+)?$/', $value, $m ) ) {
			$value = $m[1];
		} elseif ( preg_match( '/^(\d{1,3}(?:\.\d{1,3}){3}):\d+$/', $value, $m ) ) {
			$value = $m[1];
		}
		// IPv4-mapped IPv6 (::ffff:a.b.c.d) → a.b.c.d.
		if ( preg_match( '/^::ffff:(\d{1,3}(?:\.\d{1,3}){3})$/i', $value, $m ) ) {
			$value = $m[1];
		}
		return filter_var( $value, FILTER_VALIDATE_IP ) ? $value : '';
	}

	/**
	 * Whether an address belongs to Cloudflare's edge network.
	 *
	 * @param string $ip IP address.
	 * @return bool
	 */
	public static function is_cloudflare( $ip ) {
		if ( '' === $ip ) {
			return false;
		}
		/**
		 * Filter the address ranges whose requests may set CF-Connecting-IP / CF-IPCountry.
		 *
		 * @param string[] $ranges CIDR ranges (default: Cloudflare's published list).
		 */
		$ranges = (array) apply_filters( 'trackd_cloudflare_ranges', self::CLOUDFLARE_RANGES );
		foreach ( $ranges as $range ) {
			if ( Trackd_Http::in_cidr( $ip, (string) $range ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The connecting address (REMOTE_ADDR), validated.
	 *
	 * @return string
	 */
	private static function remote_addr() {
		return isset( $_SERVER['REMOTE_ADDR'] ) ? self::normalize_ip( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) ) : '';
	}

	/**
	 * The visitor's IP address. REMOTE_ADDR by default. Only when the site owner
	 * confirmed that the site sits behind a proxy/CDN:
	 *   1. CF-Connecting-IP — if the request comes from a Cloudflare address,
	 *   2. X-Real-IP — a proxy that sets it replaces any value sent by the visitor,
	 *   3. the RIGHTMOST X-Forwarded-For entry (the one the proxy in front of
	 *      WordPress appended; entries further left can be set by the visitor).
	 * X-Real-IP comes first because a proxy that only sets X-Real-IP passes a visitor's own X-Forwarded-For
	 * through unchanged. For a proxy that only appends X-Forwarded-For (e.g. many cloud load balancers), set the
	 * order with the `trackd_client_ip_source` filter ('x-forwarded-for').
	 * The IP is only forwarded, never stored by the plugin.
	 *
	 * @return string
	 */
	public static function client_ip() {
		$remote = self::remote_addr();
		$ip     = $remote;
		if ( Trackd_Settings::get( 'trust_proxy' ) ) {
			$cf   = isset( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ? self::normalize_ip( sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) ) : '';
			$real = isset( $_SERVER['HTTP_X_REAL_IP'] ) ? self::normalize_ip( sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_REAL_IP'] ) ) ) : '';
			$xff  = '';
			if ( isset( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
				$list = array_values( array_filter( array_map( 'trim', explode( ',', sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) ) ), 'strlen' ) );
				$xff  = $list ? self::normalize_ip( end( $list ) ) : '';
			}
			/**
			 * Filter which header wins when both X-Real-IP and X-Forwarded-For are present (proxy/CDN option on).
			 *
			 * @param string $source 'x-real-ip' (default) or 'x-forwarded-for'.
			 */
			$source = (string) apply_filters( 'trackd_client_ip_source', 'x-real-ip' );
			$order  = 'x-forwarded-for' === strtolower( $source ) ? array( $xff, $real ) : array( $real, $xff );
			if ( '' !== $cf && self::is_cloudflare( $remote ) ) {
				$ip = $cf;
			} elseif ( '' !== $order[0] ) {
				$ip = $order[0];
			} elseif ( '' !== $order[1] ) {
				$ip = $order[1];
			}
		}
		/**
		 * Filter the visitor IP forwarded to trackd.one in proxy mode.
		 *
		 * @param string $ip     IP chosen by the plugin.
		 * @param string $remote REMOTE_ADDR.
		 */
		$ip = (string) apply_filters( 'trackd_client_ip', $ip, $remote );
		return self::normalize_ip( $ip );
	}

	/**
	 * Two-letter country code from a CDN header — only when the proxy/CDN option
	 * is enabled: CF-IPCountry only from a Cloudflare address,
	 * CloudFront-Viewer-Country only together with CloudFront-Viewer-Address
	 * (both are added by CloudFront). Without it the country stays unknown
	 * (the trackd server must not use the WordPress server's own location).
	 *
	 * @return string
	 */
	public static function client_country() {
		if ( ! Trackd_Settings::get( 'trust_proxy' ) ) {
			return '';
		}
		$keys = array();
		if ( ! empty( $_SERVER['HTTP_CLOUDFRONT_VIEWER_ADDRESS'] ) ) {
			$keys[] = 'HTTP_CLOUDFRONT_VIEWER_COUNTRY';
		}
		if ( self::is_cloudflare( self::remote_addr() ) ) {
			array_unshift( $keys, 'HTTP_CF_IPCOUNTRY' );
		}
		foreach ( $keys as $key ) {
			if ( isset( $_SERVER[ $key ] ) ) {
				$value = strtoupper( sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) ) );
				if ( preg_match( '/^[A-Z]{2}$/', $value ) && 'XX' !== $value ) {
					return $value;
				}
			}
		}
		return '';
	}
}
