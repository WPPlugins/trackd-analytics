<?php
/**
 * Front-end: loads the trackd.one script (t.js) and the small event helper.
 *
 * The script tag is created with wp_enqueue_script(); its data-* configuration
 * is attached through the `wp_script_attributes` filter (WordPress 6.3+) or,
 * on WordPress 6.0–6.2, through `script_loader_tag`. In consent mode t.js is
 * not enqueued at all — a small loader injects it after the WP Consent API
 * reports "statistics" consent.
 *
 * @package TrackdAnalytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Front-end script loading.
 */
class Trackd_Tracker {

	const HANDLE         = 'trackd-analytics';
	const HANDLE_EVENTS  = 'trackd-analytics-events';
	const HANDLE_CONSENT = 'trackd-analytics-consent';

	/**
	 * Extra data for the event helper (e.g. a WooCommerce purchase), filled by
	 * other components before the scripts are enqueued.
	 *
	 * @var array
	 */
	private static $extra = array();

	/**
	 * Hook into WordPress.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ), 20 );
		add_filter( 'wp_script_attributes', array( __CLASS__, 'script_attributes' ) );
		// WordPress 6.0–6.2 print enqueued scripts without wp_script_attributes.
		add_filter( 'script_loader_tag', array( __CLASS__, 'script_loader_tag' ), 10, 2 );
	}

	/**
	 * Add data for the event helper (called by the WooCommerce integration).
	 *
	 * @param string $key   Key inside window.trackdWp.
	 * @param mixed  $value JSON-serializable value.
	 * @return void
	 */
	public static function add_data( $key, $value ) {
		self::$extra[ $key ] = $value;
	}

	/**
	 * Whether the current front-end request should be tracked.
	 *
	 * @return bool
	 */
	public static function should_track() {
		$track = true;
		if ( '' === Trackd_Settings::get( 'website_id' ) ) {
			$track = false;
		} elseif ( is_admin() || is_feed() || is_preview() || is_robots() || is_trackback() || is_embed() ) {
			$track = false;
		} elseif ( is_customize_preview() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || wp_doing_ajax() || wp_doing_cron() ) {
			$track = false;
		} elseif ( self::path_excluded( isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : '/' ) ) {
			$track = false;
		} elseif ( is_user_logged_in() ) {
			$excluded = (array) Trackd_Settings::get( 'exclude_roles' );
			$user     = wp_get_current_user();
			if ( array_intersect( (array) $user->roles, $excluded ) ) {
				$track = false;
			}
		}

		/**
		 * Filter whether trackd.one tracks the current request.
		 *
		 * @param bool $track Whether to load the tracking script.
		 */
		return (bool) apply_filters( 'trackd_should_track', $track );
	}

	/**
	 * Whether a request path matches one of the excluded pages ("Exclude pages" setting): exact path, or a prefix
	 * with "*" (e.g. /my-account/* matches /my-account/ and everything below). A trailing slash does not matter.
	 * Percent-encoded paths match their decoded form (/über-uns). In a WordPress installed in a subdirectory
	 * (e.g. example.com/blog/) a pattern may be written with or without that directory.
	 *
	 * @param string $path Request path (without query string).
	 * @return bool
	 */
	public static function path_excluded( $path ) {
		$patterns = Trackd_Settings::lines( 'exclude_paths' );
		if ( ! $patterns ) {
			return false;
		}
		$path  = '/' . trim( rawurldecode( (string) $path ), '/' );
		$paths = array( $path );
		$home  = '/' . trim( rawurldecode( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) ), '/' );
		if ( '/' !== $home ) {
			if ( 0 === strcasecmp( $path, $home ) ) {
				$paths[] = '/';
			} elseif ( 0 === stripos( $path, $home . '/' ) ) {
				$paths[] = substr( $path, strlen( $home ) );
			}
		}
		foreach ( $patterns as $pattern ) {
			$pattern = '/' . trim( rawurldecode( $pattern ), '/' );
			$regex   = '#^' . str_replace( '\*', '.*', preg_quote( $pattern, '#' ) ) . '$#iu';
			foreach ( $paths as $candidate ) {
				// "/my-account/*" also matches "/my-account" itself.
				if ( preg_match( $regex, $candidate ) || ( '/*' === substr( $pattern, -2 ) && 0 === strcasecmp( $candidate, substr( $pattern, 0, -2 ) ) ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * URL of t.js (direct or via the site's own proxy route).
	 *
	 * @return string
	 */
	public static function script_src() {
		if ( Trackd_Settings::proxy_active() ) {
			return rest_url( Trackd_Proxy::NAMESPACE_ROUTE . '/s/t.js' );
		}
		return Trackd_Settings::server_url() . '/t.js';
	}

	/**
	 * Value for data-host: where t.js posts events (`<host>/api/collect`) and
	 * loads the Web Vitals module (`<host>/sdk/vitals.js`).
	 *
	 * @return string
	 */
	public static function script_host() {
		if ( Trackd_Settings::proxy_active() ) {
			return untrailingslashit( rest_url( Trackd_Proxy::NAMESPACE_ROUTE . '/s' ) );
		}
		return Trackd_Settings::server_url();
	}

	/**
	 * The data-* attributes of the t.js tag (only attributes t.js supports).
	 *
	 * @return array
	 */
	public static function data_attributes() {
		$attrs = array(
			'data-website' => Trackd_Settings::get( 'website_id' ),
			'data-host'    => self::script_host(),
		);
		if ( Trackd_Settings::get( 'vitals' ) ) {
			$attrs['data-vitals'] = 'true';
		}
		if ( Trackd_Settings::get( 'heatmap' ) ) {
			$attrs['data-heatmap'] = 'true';
		}
		return $attrs;
	}

	/**
	 * Enqueue t.js (or the consent loader) and the event helper.
	 *
	 * @return void
	 */
	public static function enqueue() {
		if ( ! self::should_track() ) {
			return;
		}

		$consent = (bool) Trackd_Settings::get( 'consent' );
		$args    = array(
			'strategy'  => 'defer',
			'in_footer' => false,
		);

		if ( $consent ) {
			$deps = wp_script_is( 'wp-consent-api', 'registered' ) ? array( 'wp-consent-api' ) : array();
			wp_enqueue_script( self::HANDLE_CONSENT, self::asset( 'trackd-consent' ), $deps, TRACKD_VERSION, $args );
			$config = array(
				'src'   => self::script_src(),
				'attrs' => self::data_attributes(),
			);
			wp_add_inline_script( self::HANDLE_CONSENT, 'window.trackdWpConsent = ' . wp_json_encode( $config ) . ';', 'before' );
			$main = self::HANDLE_CONSENT;
		} else {
			// Version query arg is ignored by t.js (it strips ?…); it only busts browser caches on plugin updates.
			wp_enqueue_script( self::HANDLE, self::script_src(), array(), TRACKD_VERSION, $args );
			$main = self::HANDLE;
		}

		/**
		 * Fires after the trackd.one script is enqueued, before the event helper
		 * is configured. Used by the WooCommerce integration.
		 */
		do_action( 'trackd_enqueued' );

		$config = array_merge(
			array(
				'forms'     => (bool) Trackd_Settings::get( 'track_forms' ),
				'downloads' => (bool) Trackd_Settings::get( 'track_files' ),
				'outbound'  => (bool) Trackd_Settings::get( 'track_links' ),
			),
			self::$extra
		);
		if ( ! $config['forms'] && ! $config['downloads'] && ! $config['outbound'] && empty( self::$extra ) ) {
			return;
		}

		// Loaded after t.js (dependency + defer keeps the order); it only uses window.trackd when present.
		wp_enqueue_script( self::HANDLE_EVENTS, self::asset( 'trackd-events' ), array( $main ), TRACKD_VERSION, $args );
		wp_add_inline_script( self::HANDLE_EVENTS, 'window.trackdWp = ' . wp_json_encode( $config ) . ';', 'before' );
	}

	/**
	 * URL of a plugin script: the minified build, or the readable source when SCRIPT_DEBUG is on (or the build is
	 * missing, e.g. in a development checkout).
	 *
	 * @param string $name File name without extension (assets/js/<name>.js).
	 * @return string
	 */
	private static function asset( $name ) {
		$min = ! ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ) && file_exists( TRACKD_DIR . 'assets/js/' . $name . '.min.js' );
		return TRACKD_URL . 'assets/js/' . $name . ( $min ? '.min.js' : '.js' );
	}

	/**
	 * Attach the data-* configuration to the enqueued t.js tag.
	 *
	 * @param array $attributes Script tag attributes (core sets `id` to "{handle}-js").
	 * @return array
	 */
	public static function script_attributes( $attributes ) {
		if ( ! isset( $attributes['id'] ) || self::HANDLE . '-js' !== $attributes['id'] ) {
			return $attributes;
		}
		return array_merge( $attributes, self::data_attributes() );
	}

	/**
	 * Fallback for WordPress < 6.3: there the tag of an enqueued script is built
	 * without the `wp_script_attributes` filter, so the data-* configuration
	 * (and `defer`) is added to the printed tag. On 6.3+ the attributes are
	 * already present and the tag is returned unchanged.
	 *
	 * @param string $tag    Printed script tag(s).
	 * @param string $handle Script handle.
	 * @return string
	 */
	public static function script_loader_tag( $tag, $handle ) {
		// The event helper and the consent loader must run after t.js too: before 6.3 the
		// `strategy => defer` argument is ignored, so without `defer` they would run first and
		// never see window.trackd (no purchase, view_item or begin_checkout on WP 6.0–6.2).
		if ( self::HANDLE_EVENTS === $handle || self::HANDLE_CONSENT === $handle ) {
			return self::add_defer( $tag, $handle );
		}
		if ( self::HANDLE !== $handle || false !== strpos( $tag, 'data-website=' ) ) {
			return $tag;
		}
		$attrs = '';
		foreach ( self::data_attributes() as $name => $value ) {
			$attrs .= ' ' . $name . '="' . esc_attr( $value ) . '"';
		}
		if ( false === strpos( $tag, ' defer' ) ) {
			$attrs .= ' defer';
		}
		$id  = "id='" . self::HANDLE . "-js'";
		$pos = strpos( $tag, $id );
		if ( false === $pos ) {
			$id  = 'id="' . self::HANDLE . '-js"';
			$pos = strpos( $tag, $id );
		}
		if ( false === $pos ) {
			return $tag;
		}
		return substr_replace( $tag, $id . $attrs, $pos, strlen( $id ) );
	}

	/**
	 * Adds `defer` to the external script tag of a handle (WordPress < 6.3).
	 *
	 * Inline "before" scripts in the same output stay untouched; they only set
	 * configuration and run first either way.
	 *
	 * @param string $tag    Printed script tag(s).
	 * @param string $handle Script handle.
	 * @return string
	 */
	private static function add_defer( $tag, $handle ) {
		foreach ( array( "id='" . $handle . "-js'", 'id="' . $handle . '-js"' ) as $id ) {
			$pos = strpos( $tag, $id );
			if ( false === $pos ) {
				continue;
			}
			// Look at the whole <script …> tag: on 6.3+ core puts `defer` before the id.
			$start = strrpos( substr( $tag, 0, $pos ), '<script' );
			$end   = strpos( $tag, '>', $pos );
			if ( false === $start || false === $end || preg_match( '/\sdefer[\s=>]/', substr( $tag, $start, $end - $start + 1 ) ) ) {
				return $tag;
			}
			return substr_replace( $tag, $id . ' defer', $pos, strlen( $id ) );
		}
		return $tag;
	}
}
