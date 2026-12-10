<?php
/**
 * Admin dashboard widget: visitors, pageviews and top pages of the last 7 days,
 * read from the trackd.one Read API (requires an API key, Pro plan or above).
 *
 * @package TrackdAnalytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Dashboard widget.
 */
class Trackd_Dashboard_Widget {

	const TRANSIENT = 'trackd_widget_data';
	const AJAX      = 'trackd_widget';

	/**
	 * Hook into WordPress.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'register' ) );
		add_action( 'admin_post_trackd_widget_refresh', array( __CLASS__, 'refresh' ) );
		add_action( 'wp_ajax_' . self::AJAX, array( __CLASS__, 'ajax' ) );
	}

	/**
	 * Widget content via admin-ajax.php (the dashboard is shown first, the numbers follow).
	 *
	 * @return void
	 */
	public static function ajax() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}
		check_ajax_referer( self::AJAX );
		ob_start();
		self::render_data( self::data() );
		wp_send_json_success( array( 'html' => (string) ob_get_clean() ) );
	}

	/**
	 * Register the widget for administrators only, and only once a Website ID
	 * and an API key are set (no setup or plan hints on the Dashboard).
	 *
	 * @return void
	 */
	public static function register() {
		if ( ! current_user_can( 'manage_options' ) || ! self::configured() ) {
			return;
		}
		wp_add_dashboard_widget(
			'trackd_dashboard_widget',
			esc_html__( 'trackd.one – last 7 days', 'trackd-analytics' ),
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Clear the cache and go back to the dashboard.
	 *
	 * @return void
	 */
	public static function refresh() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'trackd-analytics' ) );
		}
		check_admin_referer( 'trackd_widget_refresh' );
		delete_transient( self::TRANSIENT );
		wp_safe_redirect( admin_url( 'index.php' ) );
		exit;
	}

	/**
	 * Perform one Read API request.
	 *
	 * @param string $path    Path below /api/v1/websites/<id>.
	 * @param array  $query   Query arguments.
	 * @return array{status:int, data:mixed}|WP_Error
	 */
	private static function api_get( $path, $query ) {
		$url      = Trackd_Settings::server_url() . '/api/v1/websites/' . rawurlencode( Trackd_Settings::get( 'website_id' ) ) . $path;
		// No redirects (a 3xx is an error), so the API key is never sent to another host.
		$response = Trackd_Http::request(
			'GET',
			add_query_arg( array_map( 'rawurlencode', $query ), $url ),
			array(
				'timeout' => 5,
				'headers' => array(
					'Authorization' => 'Bearer ' . Trackd_Settings::get( 'api_key' ),
					'Accept'        => 'application/json',
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		return array(
			'status' => (int) wp_remote_retrieve_response_code( $response ),
			'data'   => json_decode( (string) wp_remote_retrieve_body( $response ), true ),
		);
	}

	/**
	 * Load the widget data (10-minute cache; errors are cached for 1 minute).
	 *
	 * @return array{state:string, stats?:array, pages?:array}
	 */
	public static function data() {
		$cached = get_transient( self::TRANSIENT );
		if ( is_array( $cached ) && isset( $cached['state'] ) ) {
			return $cached;
		}

		$query = array(
			'from' => gmdate( 'Y-m-d\TH:i:s\Z', time() - 7 * DAY_IN_SECONDS ),
			'to'   => gmdate( 'Y-m-d\TH:i:s\Z' ),
		);

		$stats = self::api_get( '/stats', $query );
		$data  = self::classify( $stats );
		if ( 'ok' === $data['state'] ) {
			$pages = self::api_get( '/top/pathname', array_merge( $query, array( 'limit' => '5' ) ) );
			$top   = self::classify( $pages );
			if ( 'ok' !== $top['state'] ) {
				$data = $top;
			} else {
				$data = array(
					'state' => 'ok',
					'stats' => array(
						'visitors'  => isset( $stats['data']['visitors'] ) ? (int) $stats['data']['visitors'] : 0,
						'pageviews' => isset( $stats['data']['pageviews'] ) ? (int) $stats['data']['pageviews'] : 0,
					),
					'pages' => array(),
				);
				foreach ( array_slice( (array) $pages['data'], 0, 5 ) as $row ) {
					if ( is_array( $row ) && isset( $row['name'] ) ) {
						$data['pages'][] = array(
							'name'  => (string) $row['name'],
							'count' => isset( $row['count'] ) ? (int) $row['count'] : 0,
						);
					}
				}
			}
		}

		set_transient( self::TRANSIENT, $data, 'ok' === $data['state'] ? 10 * MINUTE_IN_SECONDS : MINUTE_IN_SECONDS );
		return $data;
	}

	/**
	 * Map an API result onto a widget state.
	 *
	 * @param array|WP_Error $result API result.
	 * @return array{state:string}
	 */
	private static function classify( $result ) {
		if ( is_wp_error( $result ) ) {
			return array( 'state' => 'network' );
		}
		switch ( $result['status'] ) {
			case 200:
				return is_array( $result['data'] ) ? array( 'state' => 'ok' ) : array( 'state' => 'error' );
			case 401:
				return array( 'state' => 'invalid_key' );
			case 402:
				return array( 'state' => 'locked' );
			case 403:
				return array( 'state' => Trackd_Connection::forbidden_state( $result['data'] ) );
			case 404:
				return array( 'state' => 'not_found' );
			default:
				return array( 'state' => 'error' );
		}
	}

	/**
	 * Render the widget.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! self::configured() ) {
			return;
		}

		$cached = get_transient( self::TRANSIENT );
		if ( is_array( $cached ) && isset( $cached['state'] ) ) {
			self::render_data( $cached );
		} else {
			Trackd_Admin::lazy_slot( self::AJAX, __( 'Loading statistics …', 'trackd-analytics' ), __( 'The statistics could not be loaded. Please try again in a minute.', 'trackd-analytics' ) );
		}
		self::footer();
	}

	/**
	 * Website ID and API key are both set.
	 *
	 * @return bool
	 */
	private static function configured() {
		return '' !== Trackd_Settings::get( 'website_id' ) && '' !== Trackd_Settings::get( 'api_key' );
	}

	/**
	 * Numbers or the message for an API state.
	 *
	 * @param array $data Widget data.
	 * @return void
	 */
	private static function render_data( $data ) {
		$settings_url = admin_url( 'options-general.php?page=trackd-analytics' );
		switch ( $data['state'] ) {
			case 'ok':
				self::render_stats( $data );
				break;
			case 'invalid_key':
				self::message( __( 'The API key was not accepted. Create a new key in the trackd.one dashboard and save it in the plugin settings.', 'trackd-analytics' ), $settings_url, __( 'Open settings', 'trackd-analytics' ) );
				break;
			case 'plan':
				self::message( __( 'This API key has no access to the Read API (Pro plan or above). Tracking continues.', 'trackd-analytics' ), $settings_url, __( 'Open settings', 'trackd-analytics' ) );
				break;
			case 'suspended':
				self::message( __( 'The trackd.one account of this API key is suspended. Contact trackd.one support.', 'trackd-analytics' ) );
				break;
			case 'forbidden':
				self::message( __( 'trackd.one refused this API key (HTTP 403). Check the key in the trackd.one dashboard.', 'trackd-analytics' ), $settings_url, __( 'Open settings', 'trackd-analytics' ) );
				break;
			case 'locked':
				self::message( __( 'Analytics reads are paused for this trackd.one account because it was above its event limit for two months. Tracking continues.', 'trackd-analytics' ) );
				break;
			case 'not_found':
				self::message( __( 'The website was not found for this API key. Check the Website ID and that the key belongs to an account with access to it.', 'trackd-analytics' ), $settings_url, __( 'Open settings', 'trackd-analytics' ) );
				break;
			case 'network':
				self::message( __( 'The trackd.one server could not be reached. Please try again in a minute.', 'trackd-analytics' ) );
				break;
			default:
				self::message( __( 'The statistics could not be loaded. Please try again in a minute.', 'trackd-analytics' ) );
		}
	}

	/**
	 * Numbers + top pages.
	 *
	 * @param array $data Widget data.
	 * @return void
	 */
	private static function render_stats( $data ) {
		$max = 1;
		foreach ( $data['pages'] as $page ) {
			$max = max( $max, $page['count'] );
		}
		?>
		<div class="trackd-widget">
			<div class="trackd-kpis">
				<div class="trackd-kpi">
					<span class="trackd-kpi-value"><?php echo esc_html( number_format_i18n( $data['stats']['visitors'] ) ); ?></span>
					<span class="trackd-kpi-label"><?php esc_html_e( 'Visitors', 'trackd-analytics' ); ?></span>
				</div>
				<div class="trackd-kpi">
					<span class="trackd-kpi-value"><?php echo esc_html( number_format_i18n( $data['stats']['pageviews'] ) ); ?></span>
					<span class="trackd-kpi-label"><?php esc_html_e( 'Pageviews', 'trackd-analytics' ); ?></span>
				</div>
			</div>
			<h3 class="trackd-widget-heading"><?php esc_html_e( 'Top pages', 'trackd-analytics' ); ?></h3>
			<?php if ( empty( $data['pages'] ) ) : ?>
				<p class="trackd-muted"><?php esc_html_e( 'No pageviews in the last 7 days yet.', 'trackd-analytics' ); ?></p>
			<?php else : ?>
				<ol class="trackd-pages">
					<?php foreach ( $data['pages'] as $page ) : ?>
						<li>
							<span class="trackd-bar" style="width:<?php echo esc_attr( (string) round( $page['count'] / $max * 100 ) ); ?>%"></span>
							<span class="trackd-page-name"><?php echo esc_html( $page['name'] ); ?></span>
							<span class="trackd-page-count"><?php echo esc_html( number_format_i18n( $page['count'] ) ); ?></span>
						</li>
					<?php endforeach; ?>
				</ol>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * A message with an optional link.
	 *
	 * @param string $text       Message.
	 * @param string $link       Optional URL.
	 * @param string $link_label Optional link label.
	 * @return void
	 */
	private static function message( $text, $link = '', $link_label = '' ) {
		echo '<p class="trackd-widget-message">' . esc_html( $text );
		if ( '' !== $link ) {
			$external = 0 !== strpos( $link, admin_url() );
			printf(
				' <a href="%1$s"%2$s>%3$s</a>',
				esc_url( $link ),
				$external ? ' target="_blank" rel="noopener noreferrer"' : '',
				esc_html( $link_label )
			);
		}
		echo '</p>';
	}

	/**
	 * Footer: link to the dashboard + refresh.
	 *
	 * @return void
	 */
	private static function footer() {
		$dashboard = Trackd_Settings::server_url() . '/app/p/' . rawurlencode( Trackd_Settings::get( 'website_id' ) );
		$refresh   = wp_nonce_url( admin_url( 'admin-post.php?action=trackd_widget_refresh' ), 'trackd_widget_refresh' );
		?>
		<p class="trackd-widget-footer">
			<a href="<?php echo esc_url( $dashboard ); ?>" target="_blank" rel="noopener noreferrer" class="button button-primary"><?php esc_html_e( 'Open in dashboard', 'trackd-analytics' ); ?></a>
			<a href="<?php echo esc_url( $refresh ); ?>" class="trackd-refresh"><?php esc_html_e( 'Refresh', 'trackd-analytics' ); ?></a>
		</p>
		<?php
	}
}
