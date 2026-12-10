<?php
/**
 * Option storage, defaults and sanitization.
 *
 * All settings live in one option (`trackd_settings`). Secrets (API key, proxy
 * key) are stored there as well but are never printed back into HTML.
 *
 * @package TrackdAnalytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings accessor + sanitizer.
 */
class Trackd_Settings {

	const OPTION = 'trackd_settings';
	const GROUP  = 'trackd_settings_group';

	/**
	 * Per-request cache of the merged settings.
	 *
	 * @var array|null
	 */
	private static $cache = null;

	/**
	 * Result of the last sanitize() call in this request.
	 *
	 * @var array|null
	 */
	private static $last_sanitized = null;

	/**
	 * Default values.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'website_id'    => '',
			'server_url'    => TRACKD_DEFAULT_SERVER,
			'exclude_roles' => array( 'administrator', 'editor' ),
			'exclude_paths' => '',
			'vitals'        => false,
			'heatmap'       => false,
			'woo_revenue'   => true,
			'woo_ignore'    => '',
			'track_forms'   => false,
			'track_files'   => false,
			'track_links'   => false,
			'consent'       => false,
			'api_key'       => '',
			'proxy'         => false,
			'proxy_key'     => '',
			'trust_proxy'   => false,
		);
	}

	/**
	 * All settings merged with the defaults.
	 *
	 * @return array
	 */
	public static function all() {
		if ( null === self::$cache ) {
			$stored      = get_option( self::OPTION, array() );
			self::$cache = wp_parse_args( is_array( $stored ) ? $stored : array(), self::defaults() );
		}
		return self::$cache;
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Drop the per-request cache (after the option was updated).
	 *
	 * @return void
	 */
	public static function flush() {
		self::$cache = null;
	}

	/**
	 * Base URL of the trackd server without trailing slash.
	 *
	 * @return string
	 */
	public static function server_url() {
		$url = self::sanitize_server_url( (string) self::get( 'server_url' ) );
		return '' === $url ? TRACKD_DEFAULT_SERVER : $url;
	}

	/**
	 * Whether proxy mode is enabled AND usable (a proxy key is required so the
	 * trackd server can trust the forwarded visitor IP).
	 *
	 * @return bool
	 */
	public static function proxy_active() {
		return (bool) self::get( 'proxy' ) && '' !== (string) self::get( 'proxy_key' ) && self::proxy_https();
	}

	/**
	 * Whether this site can serve the proxy: t.js only sends to an https:// host (http:// only for localhost /
	 * 127.0.0.1), so on a plain-http site proxy mode would silently stop all tracking — there the script keeps
	 * loading directly from the trackd server instead.
	 *
	 * @return bool
	 */
	public static function proxy_https() {
		$url  = rest_url();
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$ok   = 0 === strpos( $url, 'https://' ) || in_array( $host, array( 'localhost', '127.0.0.1' ), true );

		/**
		 * Filter whether the site is reachable over HTTPS for proxy mode — e.g. true when TLS ends at a load
		 * balancer and WordPress itself only sees http://.
		 *
		 * @param bool $ok Whether proxy mode can be used.
		 */
		return (bool) apply_filters( 'trackd_proxy_https', $ok );
	}

	/**
	 * Register the option with WordPress (Settings API).
	 *
	 * @return void
	 */
	public static function register() {
		register_setting(
			self::GROUP,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => self::defaults(),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Validate a Website ID (UUID).
	 *
	 * @param string $value Raw value.
	 * @return string Lower-case UUID or ''.
	 */
	public static function sanitize_uuid( $value ) {
		$value = strtolower( trim( sanitize_text_field( (string) $value ) ) );
		return preg_match( '/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/', $value ) ? $value : '';
	}

	/**
	 * Validate the server URL: https origin (optionally with a path), no query,
	 * no credentials. http:// only for localhost / 127.0.0.1; hosts in private
	 * networks only with TRACKD_ALLOW_LOCAL_SERVER (see Trackd_Http).
	 *
	 * @param string $value Raw value.
	 * @return string URL without trailing slash, or ''.
	 */
	public static function sanitize_server_url( $value ) {
		$value = esc_url_raw( trim( (string) $value ), array( 'https', 'http' ) );
		if ( '' === $value ) {
			return '';
		}
		$parts = wp_parse_url( $value );
		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return '';
		}
		$host = strtolower( trim( $parts['host'], '[]' ) );
		if ( 'https' !== strtolower( $parts['scheme'] ) && ! Trackd_Http::is_loopback_host( $host ) && ! Trackd_Http::local_servers_allowed() ) {
			return '';
		}
		// IP literals in private / reserved networks (the request layer re-checks resolved host names).
		if ( filter_var( $host, FILTER_VALIDATE_IP ) && ! Trackd_Http::is_loopback_host( $host ) && ! Trackd_Http::local_servers_allowed() && ! Trackd_Http::is_public_ip( $host ) ) {
			return '';
		}
		return untrailingslashit( $value );
	}

	/**
	 * Whether the current user may change the server URL. On multisite only
	 * network administrators may (the URL decides where requests and secrets
	 * of the site are sent).
	 *
	 * @return bool
	 */
	public static function can_edit_server_url() {
		return ! is_multisite() || current_user_can( 'manage_network_options' );
	}

	/**
	 * Sanitize the whole settings array submitted from the settings page.
	 *
	 * Secrets: an empty field keeps the stored value (they are never printed
	 * back), the "remove" checkbox clears it.
	 *
	 * @param mixed $input Raw input.
	 * @return array
	 */
	public static function sanitize( $input ) {
		// On the very first save WordPress sanitizes twice (update_option → add_option, core ticket #21989), the
		// second time with the already sanitized array: return it unchanged so notices are not added twice.
		if ( null !== self::$last_sanitized && $input === self::$last_sanitized ) {
			return $input;
		}
		$input   = is_array( $input ) ? $input : array();
		$current = wp_parse_args( (array) get_option( self::OPTION, array() ), self::defaults() );
		$out     = self::defaults();

		// Website ID.
		$raw_id = isset( $input['website_id'] ) ? (string) $input['website_id'] : '';
		$id     = self::sanitize_uuid( $raw_id );
		if ( '' !== trim( $raw_id ) && '' === $id ) {
			add_settings_error( self::OPTION, 'trackd_website_id', __( 'The Website ID must be a UUID (e.g. 8f0c1a2b-3c4d-4e5f-8a9b-0c1d2e3f4a5b). The previous value was kept.', 'trackd-analytics' ) );
			$id = $current['website_id'];
		}
		$out['website_id'] = $id;

		// Server URL (on multisite only network administrators may change it).
		if ( self::can_edit_server_url() ) {
			$raw_url = isset( $input['server_url'] ) ? trim( (string) $input['server_url'] ) : '';
			$url     = self::sanitize_server_url( $raw_url );
			if ( '' !== $raw_url && '' === $url ) {
				add_settings_error( self::OPTION, 'trackd_server_url', __( 'The server URL must start with https:// (http:// only for localhost or 127.0.0.1); addresses in private networks are not allowed. The previous value was kept.', 'trackd-analytics' ) );
				$url = $current['server_url'];
			}
		} else {
			$url = $current['server_url'];
		}
		$out['server_url'] = '' === $url ? TRACKD_DEFAULT_SERVER : $url;

		// Excluded roles: only existing role slugs.
		$roles = array();
		if ( isset( $input['exclude_roles'] ) && is_array( $input['exclude_roles'] ) ) {
			$known = array_keys( wp_roles()->get_names() );
			foreach ( $input['exclude_roles'] as $role ) {
				$role = sanitize_key( $role );
				if ( in_array( $role, $known, true ) && ! in_array( $role, $roles, true ) ) {
					$roles[] = $role;
				}
			}
		}
		$out['exclude_roles'] = $roles;

		// Excluded pages: one path per line, starting with "/", "*" as wildcard (max. 50 lines).
		$out['exclude_paths'] = self::sanitize_lines(
			isset( $input['exclude_paths'] ) ? (string) $input['exclude_paths'] : '',
			array( __CLASS__, 'sanitize_path' )
		);

		// WooCommerce test orders: e-mail addresses or @domains (compared on this server only, never sent).
		$out['woo_ignore'] = self::sanitize_lines(
			isset( $input['woo_ignore'] ) ? (string) $input['woo_ignore'] : '',
			function ( $line ) {
				$line = strtolower( trim( sanitize_text_field( $line ) ) );
				if ( '@' === substr( $line, 0, 1 ) ) {
					return preg_match( '/^@[a-z0-9.-]+\.[a-z]{2,}$/', $line ) ? $line : '';
				}
				return is_email( $line ) ? $line : '';
			}
		);

		// Booleans.
		foreach ( array( 'vitals', 'heatmap', 'woo_revenue', 'track_forms', 'track_files', 'track_links', 'consent', 'proxy', 'trust_proxy' ) as $flag ) {
			$out[ $flag ] = ! empty( $input[ $flag ] );
		}

		// Secrets.
		$out['api_key']   = self::sanitize_secret( $input, 'api_key', '/^tp_[0-9a-f]{40}$/', $current['api_key'], __( 'The API key must look like tp_ followed by 40 hex characters. The previous value was kept.', 'trackd-analytics' ) );
		$out['proxy_key'] = self::sanitize_secret( $input, 'proxy_key', '/^tpk_[0-9a-f]{40}$/', $current['proxy_key'], __( 'The proxy key must look like tpk_ followed by 40 hex characters. The previous value was kept.', 'trackd-analytics' ) );

		if ( $out['proxy'] && ! self::proxy_https() ) {
			add_settings_error( self::OPTION, 'trackd_proxy_https', __( 'Proxy mode needs HTTPS: this site is not served over https://, so the script keeps loading directly from the trackd server.', 'trackd-analytics' ), 'warning' );
		}
		if ( $out['proxy'] && '' === $out['proxy_key'] ) {
			add_settings_error( self::OPTION, 'trackd_proxy_key_missing', __( 'Proxy mode needs a proxy key. Until you add one, the script keeps loading directly from the trackd server.', 'trackd-analytics' ), 'warning' );
		}

		// A changed API key, website or server invalidates the cached widget data.
		if ( $out['api_key'] !== $current['api_key'] || $out['website_id'] !== $current['website_id'] || $out['server_url'] !== $current['server_url'] ) {
			delete_transient( 'trackd_widget_data' );
			delete_transient( 'trackd_connection' );
		}
		if ( $out['server_url'] !== $current['server_url'] || $out['proxy_key'] !== $current['proxy_key'] ) {
			Trackd_Proxy::reset_state();
		}
		if ( $out['trust_proxy'] !== (bool) $current['trust_proxy'] ) {
			delete_transient( Trackd_Proxy::PRIVATE_IP );
			delete_transient( Trackd_Proxy::CDN_UNTRUSTED );
		}

		self::flush();
		self::$last_sanitized = $out;
		return $out;
	}

	/**
	 * Normalise a list setting: one entry per line, trimmed, validated, de-duplicated, max. 50 entries.
	 *
	 * @param string   $raw   Raw textarea value.
	 * @param callable $clean Returns the cleaned entry or '' to drop it.
	 * @return string Entries joined by "
".
	 */
	private static function sanitize_lines( $raw, $clean ) {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', $raw ) as $line ) {
			$line = (string) call_user_func( $clean, trim( $line ) );
			if ( '' !== $line && ! in_array( $line, $out, true ) ) {
				$out[] = $line;
			}
			if ( count( $out ) >= 50 ) {
				break;
			}
		}
		return implode( "\n", $out );
	}

	/**
	 * One excluded path: percent-encoding decoded (so /%C3%BCber-uns and /über-uns are the same entry), control
	 * characters, white space and characters that cannot be part of a path (<>"'`{}|\^#?[]) removed, everything else (letters
	 * of any script, symbols) kept. Must start with "/"; max. 200 characters. Invalid UTF-8 is dropped.
	 *
	 * @param string $line Raw line.
	 * @return string Cleaned path or ''.
	 */
	public static function sanitize_path( $line ) {
		$line = rawurldecode( (string) $line );
		if ( ! preg_match( '//u', $line ) ) {
			return '';
		}
		$line = (string) preg_replace( '/[\p{C}\p{Z}\s]+/u', '', $line );
		$line = (string) preg_replace( '#[<>"\'`{}|\\\\^\#?\[\]]#u', '', $line );
		if ( '' === $line || '/' !== $line[0] ) {
			return '';
		}
		return function_exists( 'mb_substr' ) ? mb_substr( $line, 0, 200, 'UTF-8' ) : substr( $line, 0, 200 );
	}

	/**
	 * Lines of a list setting.
	 *
	 * @param string $key Setting key (exclude_paths, woo_ignore).
	 * @return string[]
	 */
	public static function lines( $key ) {
		$value = (string) self::get( $key );
		return '' === $value ? array() : explode( "\n", $value );
	}

	/**
	 * Sanitize one secret field.
	 *
	 * @param array  $input   Raw input array.
	 * @param string $key     Field key.
	 * @param string $pattern Allowed format.
	 * @param string $current Stored value.
	 * @param string $message Error message for an invalid format.
	 * @return string
	 */
	private static function sanitize_secret( $input, $key, $pattern, $current, $message ) {
		if ( ! empty( $input[ $key . '_remove' ] ) ) {
			return '';
		}
		$value = isset( $input[ $key ] ) ? trim( sanitize_text_field( (string) $input[ $key ] ) ) : '';
		if ( '' === $value ) {
			return (string) $current;
		}
		if ( ! preg_match( $pattern, $value ) ) {
			add_settings_error( self::OPTION, 'trackd_' . $key, $message );
			return (string) $current;
		}
		return $value;
	}

	/**
	 * Masked representation of a secret for display ("tp_1a2b…").
	 *
	 * @param string $secret Secret value.
	 * @return string
	 */
	public static function mask( $secret ) {
		$secret = (string) $secret;
		if ( '' === $secret ) {
			return '';
		}
		$prefix = strpos( $secret, 'tpk_' ) === 0 ? 8 : 7;
		return substr( $secret, 0, $prefix ) . '…' . str_repeat( '•', 6 );
	}
}
