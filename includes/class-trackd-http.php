<?php
/**
 * Outbound HTTP to the configured trackd server (proxy + dashboard widget).
 *
 * Every request goes through wp_safe_remote_request() with redirects disabled:
 * a 3xx answer is treated as an error, so secrets (proxy key, API key) are
 * never re-sent to another host. Hosts in private/reserved networks are
 * refused, except the loopback test hosts localhost / 127.0.0.1 (http allowed
 * for local testing) and hosts explicitly allowed by the site owner with the
 * TRACKD_ALLOW_LOCAL_SERVER constant or the `trackd_allow_local_server` filter.
 *
 * @package TrackdAnalytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * HTTP helper.
 */
class Trackd_Http {

	/**
	 * Host + port of the request that is currently allowed past the core
	 * safe-URL checks (set only for the duration of one request).
	 *
	 * @var array|null
	 */
	private static $allow = null;

	/**
	 * Loopback host names that may be used without the opt-in (local testing).
	 *
	 * @param string $host Host name.
	 * @return bool
	 */
	public static function is_loopback_host( $host ) {
		return in_array( strtolower( trim( (string) $host, '[]' ) ), array( 'localhost', '127.0.0.1' ), true );
	}

	/**
	 * Whether the site owner allowed servers in private networks.
	 *
	 * @return bool
	 */
	public static function local_servers_allowed() {
		$allowed = defined( 'TRACKD_ALLOW_LOCAL_SERVER' ) && TRACKD_ALLOW_LOCAL_SERVER;
		/**
		 * Filter whether the trackd server may be a host in a private network
		 * (e.g. a self-hosted trackd server in the intranet, or http:// for a
		 * host other than localhost / 127.0.0.1).
		 *
		 * @param bool $allowed Default: the TRACKD_ALLOW_LOCAL_SERVER constant.
		 */
		return (bool) apply_filters( 'trackd_allow_local_server', $allowed );
	}

	/**
	 * Whether an IP address is public (not private, loopback, link-local,
	 * reserved, CGNAT, unspecified or an IPv6 form embedding such an address).
	 *
	 * @param string $ip IP address.
	 * @return bool
	 */
	public static function is_public_ip( $ip ) {
		$ip = trim( (string) $ip, '[] ' );
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false;
		}
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return false;
		}
		$bin = inet_pton( $ip );
		if ( false === $bin ) {
			return false;
		}
		if ( 4 === strlen( $bin ) ) {
			// 100.64.0.0/10 (CGNAT), 192.0.0.0/24, 198.18.0.0/15 (not covered by every PHP version's flags).
			return ! ( self::in_cidr( $ip, '100.64.0.0/10' ) || self::in_cidr( $ip, '192.0.0.0/24' ) || self::in_cidr( $ip, '198.18.0.0/15' ) );
		}
		// IPv6 forms that embed an IPv4 address: ::/96 (compat), ::ffff:0:0/96 (mapped),
		// 64:ff9b::/96 (NAT64), 2002::/16 (6to4), 2001::/32 (Teredo, obfuscated IPv4).
		$prefix12 = substr( $bin, 0, 12 );
		if ( str_repeat( "\0", 12 ) === $prefix12 || str_repeat( "\0", 10 ) . "\xff\xff" === $prefix12 || "\x00\x64\xff\x9b" . str_repeat( "\0", 8 ) === $prefix12 ) {
			return self::is_public_ip( inet_ntop( substr( $bin, 12, 4 ) ) );
		}
		if ( "\x20\x02" === substr( $bin, 0, 2 ) ) {
			return self::is_public_ip( inet_ntop( substr( $bin, 2, 4 ) ) );
		}
		if ( "\x20\x01\x00\x00" === substr( $bin, 0, 4 ) ) {
			return false;
		}
		// fc00::/7 (ULA) and fe80::/10 (link-local) are covered by the flags; be explicit anyway.
		$first = ord( $bin[0] );
		if ( 0xfc === ( $first & 0xfe ) || ( 0xfe === $first && 0x80 === ( ord( $bin[1] ) & 0xc0 ) ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Whether an IP address lies in a CIDR range (IPv4 or IPv6).
	 *
	 * @param string $ip   IP address.
	 * @param string $cidr Range, e.g. "173.245.48.0/20" or "2400:cb00::/32".
	 * @return bool
	 */
	public static function in_cidr( $ip, $cidr ) {
		$parts = explode( '/', (string) $cidr, 2 );
		$ip_b  = @inet_pton( trim( (string) $ip, '[] ' ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- invalid input returns false.
		$net_b = @inet_pton( $parts[0] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- invalid input returns false.
		if ( false === $ip_b || false === $net_b || strlen( $ip_b ) !== strlen( $net_b ) ) {
			return false;
		}
		$bits = isset( $parts[1] ) ? (int) $parts[1] : strlen( $net_b ) * 8;
		if ( $bits < 0 || $bits > strlen( $net_b ) * 8 ) {
			return false;
		}
		$bytes = intdiv( $bits, 8 );
		if ( substr( $ip_b, 0, $bytes ) !== substr( $net_b, 0, $bytes ) ) {
			return false;
		}
		$rest = $bits % 8;
		if ( 0 === $rest ) {
			return true;
		}
		$mask = ( 0xff << ( 8 - $rest ) ) & 0xff;
		return ( ord( $ip_b[ $bytes ] ) & $mask ) === ( ord( $net_b[ $bytes ] ) & $mask );
	}

	/**
	 * Whether a server URL may be requested: https (or http for loopback /
	 * allowed local hosts) and a host that is not in a private network.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function url_allowed( $url ) {
		$parts = wp_parse_url( (string) $url );
		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}
		$scheme = strtolower( $parts['scheme'] );
		$host   = strtolower( trim( $parts['host'], '[]' ) );
		if ( self::is_loopback_host( $host ) ) {
			return in_array( $scheme, array( 'http', 'https' ), true );
		}
		if ( self::local_servers_allowed() ) {
			return in_array( $scheme, array( 'http', 'https' ), true );
		}
		if ( 'https' !== $scheme ) {
			return false;
		}
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return self::is_public_ip( $host );
		}
		// Single-label names (intranet hosts) and *.local / *.internal / *.localhost are local.
		if ( false === strpos( $host, '.' ) || preg_match( '/\.(local|localhost|internal|lan|home|arpa)$/', $host ) ) {
			return false;
		}
		// Resolved address: stricter than core (also link-local 169.254/16, CGNAT,
		// reserved ranges), with the same core filter as an override.
		$ip = gethostbyname( $host );
		if ( $ip !== $host && ! self::is_public_ip( $ip ) ) {
			/** This filter is documented in wp-includes/http.php */
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter, applied with core's arguments.
			return (bool) apply_filters( 'http_request_host_is_external', false, $host, $url );
		}
		return true;
	}

	/**
	 * Perform a request to the trackd server. Never follows redirects; a 3xx
	 * answer becomes a WP_Error.
	 *
	 * @param string $method GET or POST.
	 * @param string $url    Full URL.
	 * @param array  $args   wp_remote_request() arguments.
	 * @return array|WP_Error
	 */
	public static function request( $method, $url, $args = array() ) {
		if ( ! self::url_allowed( $url ) ) {
			return new WP_Error( 'trackd_url_not_allowed', 'Server URL not allowed' );
		}
		$args['method']      = $method;
		$args['redirection'] = 0;
		$args['cookies']     = array();

		$parts       = wp_parse_url( $url );
		$host        = strtolower( trim( $parts['host'], '[]' ) );
		$local_ok    = self::is_loopback_host( $host ) || self::local_servers_allowed();
		self::$allow = $local_ok ? array(
			'host' => $host,
			'port' => isset( $parts['port'] ) ? (int) $parts['port'] : 0,
		) : null;
		if ( $local_ok ) {
			add_filter( 'http_request_host_is_external', array( __CLASS__, 'filter_host_is_external' ), 10, 2 );
			add_filter( 'http_allowed_safe_ports', array( __CLASS__, 'filter_safe_ports' ), 10, 2 );
		}
		$response = wp_safe_remote_request( $url, $args );
		if ( $local_ok ) {
			remove_filter( 'http_request_host_is_external', array( __CLASS__, 'filter_host_is_external' ), 10 );
			remove_filter( 'http_allowed_safe_ports', array( __CLASS__, 'filter_safe_ports' ), 10 );
		}
		self::$allow = null;

		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code >= 300 && $code < 400 ) {
			return new WP_Error( 'trackd_redirect', 'Redirects are not followed' );
		}
		return $response;
	}

	/**
	 * Allow the (loopback / explicitly allowed) trackd host for this request.
	 *
	 * @param bool   $external Core decision.
	 * @param string $host     Requested host.
	 * @return bool
	 */
	public static function filter_host_is_external( $external, $host ) {
		if ( self::$allow && strtolower( trim( (string) $host, '[]' ) ) === self::$allow['host'] ) {
			return true;
		}
		return $external;
	}

	/**
	 * Allow the port of the (loopback / explicitly allowed) trackd host.
	 *
	 * @param int[]  $ports Allowed ports.
	 * @param string $host  Requested host.
	 * @return int[]
	 */
	public static function filter_safe_ports( $ports, $host ) {
		if ( self::$allow && self::$allow['port'] && strtolower( trim( (string) $host, '[]' ) ) === self::$allow['host'] ) {
			$ports[] = self::$allow['port'];
		}
		return $ports;
	}

	/**
	 * Remove control characters (CR/LF etc.) from a header value — the value is
	 * otherwise passed through unchanged.
	 *
	 * @param string $value Header value.
	 * @param int    $max   Maximum length.
	 * @return string
	 */
	public static function clean_header( $value, $max ) {
		return substr( trim( (string) preg_replace( '/[\x00-\x1F\x7F]/', '', (string) $value ) ), 0, $max );
	}
}
