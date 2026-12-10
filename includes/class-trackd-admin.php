<?php
/**
 * Admin: Settings → trackd.one page, admin styles, plugin row links, notices.
 *
 * @package TrackdAnalytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings page.
 */
class Trackd_Admin {

	const PAGE = 'trackd-analytics';

	/**
	 * Hook into WordPress.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( 'Trackd_Settings', 'register' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'styles' ) );
		add_action( 'admin_init', array( __CLASS__, 'privacy_policy_content' ) );
		add_action( 'admin_notices', array( __CLASS__, 'setup_notice' ) );
		add_action( 'admin_notices', array( __CLASS__, 'proxy_notice' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( TRACKD_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Settings → trackd.one.
	 *
	 * @return void
	 */
	public static function menu() {
		add_options_page(
			__( 'trackd.one Analytics', 'trackd-analytics' ),
			__( 'trackd.one', 'trackd-analytics' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Styles for the settings page and the dashboard widget, attached inline to
	 * a handle without a file — loaded only on those two screens.
	 *
	 * @param string $hook_suffix Current admin page.
	 * @return void
	 */
	public static function styles( $hook_suffix ) {
		if ( 'settings_page_' . self::PAGE !== $hook_suffix && 'index.php' !== $hook_suffix ) {
			return;
		}
		wp_register_style( 'trackd-admin', false, array(), TRACKD_VERSION );
		wp_enqueue_style( 'trackd-admin' );
		$css = <<<'CSS'
.trackd-admin .trackd-title{display:flex;align-items:center;gap:12px;margin:10px 0 0;padding:0;font-size:1.5rem;line-height:1.2;font-weight:600;}
.trackd-admin .trackd-logo{width:36px;height:36px;flex-shrink:0;}
.trackd-admin .trackd-logo svg{display:block;width:100%;height:100%;}
.trackd-admin .trackd-tagline{margin:6px 0 0;color:#50575e;font-size:13px;}
.trackd-admin .notice{max-width:760px;box-sizing:border-box;margin-left:0;}
.trackd-admin .trackd-card{max-width:760px;box-sizing:border-box;background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:4px 20px 8px;margin:16px 0 0;}
.trackd-admin .trackd-card h2{display:flex;align-items:center;gap:8px;font-size:15px;margin:16px 0 4px;}
.trackd-admin .trackd-card h2 .dashicons{color:#0891b2;}
.trackd-admin .trackd-card .form-table th{width:210px;}
.trackd-admin .trackd-card .form-table td fieldset label{display:block;margin:0 0 6px;}
.trackd-admin .trackd-status{display:flex;align-items:center;gap:10px;flex-wrap:wrap;}
.trackd-admin .trackd-pill{display:inline-block;padding:2px 10px;border-radius:999px;font-size:12px;font-weight:600;}
.trackd-admin .trackd-pill-on{background:#ecfeff;color:#0e7490;border:1px solid #a5f3fc;}
.trackd-admin .trackd-pill-off{background:#f6f7f7;color:#50575e;border:1px solid #dcdcde;}
.trackd-admin .trackd-secret-saved{display:inline-block;margin:6px 0 0;color:#50575e;}
.trackd-admin .trackd-footer{max-width:760px;margin:16px 0 0;color:#50575e;font-size:13px;}
.trackd-admin .trackd-hero{max-width:960px;box-sizing:border-box;display:flex;gap:20px;align-items:flex-start;justify-content:space-between;flex-wrap:wrap;background:#fff;border:1px solid #dcdcde;border-left:4px solid #0891b2;border-radius:8px;padding:16px 20px;margin:16px 0 0;}
.trackd-admin .trackd-hero.is-off{border-left-color:#dba617;}
.trackd-admin .trackd-hero-main{flex:1 1 420px;min-width:0;}
.trackd-admin .trackd-hero-title{display:flex;align-items:center;gap:10px;margin:0;font-size:15px;font-weight:600;}
.trackd-admin .trackd-hero-text{margin:6px 0 0;color:#50575e;}
.trackd-admin .trackd-conn{display:flex;align-items:flex-start;gap:6px;margin:8px 0 0;font-size:13px;}
.trackd-admin .trackd-conn .dashicons{font-size:18px;width:18px;height:18px;flex-shrink:0;}
.trackd-admin .trackd-conn.is-ok{color:#00450c;}.trackd-admin .trackd-conn.is-ok .dashicons{color:#00a32a;}
.trackd-admin .trackd-conn.is-warn{color:#614200;}.trackd-admin .trackd-conn.is-warn .dashicons{color:#dba617;}
.trackd-admin .trackd-conn.is-error{color:#8a2424;}.trackd-admin .trackd-conn.is-error .dashicons{color:#d63638;}
.trackd-admin .trackd-conn.is-info{color:#50575e;}
.trackd-conn .spinner{float:none;margin:0 6px 0 0;width:18px;height:18px;background-size:18px 18px;}
.trackd-admin .trackd-hero-actions{display:flex;gap:8px;flex-wrap:wrap;align-items:center;}
.trackd-admin .trackd-chips{display:flex;flex-wrap:wrap;gap:6px;margin:12px 0 0;padding:0;list-style:none;}
.trackd-admin .trackd-chip{display:inline-flex;align-items:center;gap:4px;margin:0;padding:2px 10px;border-radius:999px;font-size:12px;border:1px solid #dcdcde;color:#787c82;background:#f6f7f7;}
.trackd-admin .trackd-chip.is-on{background:#ecfeff;color:#0e7490;border-color:#a5f3fc;font-weight:600;}
.trackd-admin .trackd-chip .dashicons{font-size:14px;width:14px;height:14px;}
.trackd-admin .trackd-tabs{max-width:960px;margin:20px 0 0;}
.trackd-admin .trackd-tabs .nav-tab{display:inline-flex;align-items:center;gap:6px;margin-left:4px;padding:6px 12px;}
.trackd-admin .trackd-tabs .nav-tab:first-child{margin-left:0;}
.trackd-admin .trackd-tabs .nav-tab .dashicons{font-size:16px;width:16px;height:16px;}
.trackd-admin .trackd-panel > .trackd-card:first-child{margin-top:0;border-top-left-radius:0;}
.trackd-admin.has-tabs .trackd-panel{display:none;}
.trackd-admin.has-tabs .trackd-panel.is-active{display:block;}
.trackd-admin .trackd-card,.trackd-admin .notice,.trackd-admin .trackd-footer{max-width:960px;}
.trackd-admin .trackd-badge{display:inline-block;margin-left:6px;padding:0 8px;border-radius:4px;font-size:11px;line-height:18px;font-weight:600;vertical-align:middle;background:#f0f6fc;color:#0a4b78;border:1px solid #c5d9ed;}
.trackd-admin .trackd-badge.is-warn{background:#fcf9e8;color:#614200;border-color:#f0d27a;}
.trackd-admin .trackd-badge.is-ok{background:#edfaef;color:#00450c;border-color:#b8e6bf;}
.trackd-admin details.trackd-more{margin:6px 0 0;color:#50575e;}
.trackd-admin details.trackd-more summary{cursor:pointer;color:#2271b1;font-size:13px;}
.trackd-admin details.trackd-more p{margin:6px 0 0;}
.trackd-admin .trackd-privacy-text{width:100%;min-height:300px;font-size:13px;line-height:1.5;}
.trackd-admin .trackd-savebar{position:sticky;bottom:0;z-index:10;max-width:960px;box-sizing:border-box;display:flex;align-items:center;gap:12px;margin:16px 0 0;padding:12px 20px;background:rgba(255,255,255,.96);border:1px solid #dcdcde;border-radius:8px;box-shadow:0 -2px 8px rgba(0,0,0,.04);}
.trackd-admin .trackd-savebar p.submit{margin:0;padding:0;}
.trackd-admin .trackd-savebar .trackd-savebar-hint{color:#50575e;font-size:13px;}
.trackd-admin code.trackd-url{word-break:break-all;}
#trackd_dashboard_widget .trackd-kpis{display:flex;gap:12px;margin:4px 0 12px;}
#trackd_dashboard_widget .trackd-kpi{flex:1;border:1px solid #dcdcde;border-radius:6px;padding:10px 12px;}
#trackd_dashboard_widget .trackd-kpi-value{display:block;font-size:22px;font-weight:600;line-height:1.2;color:#1d2327;}
#trackd_dashboard_widget .trackd-kpi-label{color:#50575e;font-size:12px;}
#trackd_dashboard_widget .trackd-widget-heading{font-size:13px;font-weight:600;margin:0 0 6px;}
#trackd_dashboard_widget .trackd-pages{list-style:none;margin:0;padding:0;}
#trackd_dashboard_widget .trackd-pages li{position:relative;display:flex;justify-content:space-between;gap:8px;padding:5px 8px;margin:0 0 3px;}
#trackd_dashboard_widget .trackd-bar{position:absolute;left:0;top:0;bottom:0;background:#ecfeff;border-radius:4px;z-index:0;}
#trackd_dashboard_widget .trackd-page-name,#trackd_dashboard_widget .trackd-page-count{position:relative;z-index:1;}
#trackd_dashboard_widget .trackd-page-name{overflow:hidden;text-overflow:ellipsis;white-space:nowrap;}
#trackd_dashboard_widget .trackd-page-count{font-variant-numeric:tabular-nums;color:#50575e;}
#trackd_dashboard_widget .trackd-muted{color:#50575e;}
#trackd_dashboard_widget .trackd-widget-footer{display:flex;align-items:center;gap:12px;margin:12px 0 0;}
CSS;
		wp_add_inline_style( 'trackd-admin', $css );
		// Lazy parts (connection check, dashboard widget): loaded after the page is shown, so a slow or unreachable
		// trackd.one never delays the admin.
		wp_register_script( 'trackd-lazy', false, array(), TRACKD_VERSION, true );
		wp_enqueue_script( 'trackd-lazy' );
		$lazy = <<<'JS'
(function () {
	if (!window.fetch || !window.ajaxurl) { return; }
	document.querySelectorAll('[data-trackd-lazy]').forEach(function (el) {
		var body = new FormData();
		body.append('action', el.getAttribute('data-trackd-lazy'));
		body.append('_ajax_nonce', el.getAttribute('data-nonce'));
		var fail = function () {
			var p = document.createElement('p');
			p.className = 'trackd-conn trackd-widget-message is-warn';
			p.textContent = el.getAttribute('data-error');
			el.replaceChildren(p);
			el.removeAttribute('aria-busy');
		};
		fetch(window.ajaxurl, { method: 'POST', body: body, credentials: 'same-origin' })
			.then(function (r) { return r.json(); })
			.then(function (res) {
				if (!res || !res.success || !res.data || typeof res.data.html !== 'string') { fail(); return; }
				el.innerHTML = res.data.html; // escaped markup rendered server-side by this plugin
				el.removeAttribute('aria-busy');
				var hero = el.closest('.trackd-hero');
				if (hero && res.data.bad) { hero.classList.add('is-off'); }
			})
			.catch(fail);
	});
})();
JS;
		wp_add_inline_script( 'trackd-lazy', $lazy );
		if ( 'settings_page_' . self::PAGE !== $hook_suffix ) {
			return;
		}
		// Tabs on the settings page: all fields stay in one form (saving keeps every tab), the active tab is kept
		// in the URL hash and across the save redirect. Without JavaScript all sections are shown one below the other.
		wp_register_script( 'trackd-admin', false, array(), TRACKD_VERSION, true );
		wp_enqueue_script( 'trackd-admin' );
		$js = <<<'JS'
(function () {
	var root = document.querySelector('.trackd-admin');
	if (!root) { return; }
	var tabs = root.querySelectorAll('.trackd-tabs .nav-tab');
	var panels = root.querySelectorAll('.trackd-panel');
	var referer = root.querySelector('input[name="_wp_http_referer"]');
	if (!tabs.length) { return; }
	root.classList.add('has-tabs');
	function show(id, focus) {
		var found = false;
		panels.forEach(function (p) { var on = p.id === id; p.classList.toggle('is-active', on); if (on) { found = true; } });
		if (!found) { id = panels[0].id; panels[0].classList.add('is-active'); }
		tabs.forEach(function (t) {
			var on = t.getAttribute('href') === '#' + id;
			t.classList.toggle('nav-tab-active', on);
			t.setAttribute('aria-selected', on ? 'true' : 'false');
			t.setAttribute('tabindex', on ? '0' : '-1');
			if (on && focus) { t.focus(); }
		});
		if (referer) { referer.value = referer.value.split('#')[0] + '#' + id; }
	}
	tabs.forEach(function (t, i) {
		t.addEventListener('click', function (e) {
			e.preventDefault();
			var id = t.getAttribute('href').slice(1);
			show(id, false);
			if (history.replaceState) { history.replaceState(null, '', '#' + id); }
		});
		t.addEventListener('keydown', function (e) {
			var n = e.key === 'ArrowRight' ? i + 1 : e.key === 'ArrowLeft' ? i - 1 : -1;
			if (n < 0 && e.key !== 'ArrowLeft') { return; }
			e.preventDefault();
			var next = tabs[(n + tabs.length) % tabs.length];
			next.click();
			next.focus();
		});
	});
	// a link to a field in another tab (e.g. the "Needs API key" badge) opens that tab first
	root.addEventListener('click', function (e) {
		var a = e.target.closest && e.target.closest('a[data-trackd-goto]');
		if (!a) { return; }
		e.preventDefault();
		show(a.getAttribute('data-trackd-goto'), false);
		var field = document.getElementById(a.getAttribute('href').slice(1));
		if (field) { field.focus(); }
	});
	// copy buttons
	root.querySelectorAll('[data-trackd-copy]').forEach(function (b) {
		b.addEventListener('click', function () {
			var src = document.getElementById(b.getAttribute('data-trackd-copy'));
			if (!src) { return; }
			src.select();
			var done = function () { var old = b.textContent; b.textContent = b.getAttribute('data-done'); setTimeout(function () { b.textContent = old; }, 2000); };
			if (navigator.clipboard) { navigator.clipboard.writeText(src.value).then(done); } else { document.execCommand('copy'); done(); }
		});
	});
	show(location.hash.slice(1) || panels[0].id, false);
	// links to #trackd-tab-… on the same page and the back button
	window.addEventListener('hashchange', function () { if (location.hash.indexOf('#trackd-tab-') === 0) { show(location.hash.slice(1), false); } });
})();
JS;
		wp_add_inline_script( 'trackd-admin', $js );
	}

	/**
	 * "Settings" link on the Plugins screen.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift(
			$links,
			sprintf(
				'<a href="%s">%s</a>',
				esc_url( admin_url( 'options-general.php?page=' . self::PAGE ) ),
				esc_html__( 'Settings', 'trackd-analytics' )
			)
		);
		return $links;
	}

	/**
	 * Remind administrators on the Plugins screen until a Website ID is set.
	 *
	 * @return void
	 */
	public static function setup_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'plugins' !== $screen->id || ! current_user_can( 'manage_options' ) || '' !== Trackd_Settings::get( 'website_id' ) ) {
			return;
		}
		printf(
			'<div class="notice notice-info"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
			esc_html__( 'trackd.one is active but not tracking yet: enter your Website ID.', 'trackd-analytics' ),
			esc_url( admin_url( 'options-general.php?page=' . self::PAGE ) ),
			esc_html__( 'Open settings', 'trackd-analytics' )
		);
	}

	/**
	 * Proxy-mode problems reported by the trackd server (Plugins screen,
	 * Dashboard and the plugin's settings page; administrators only).
	 *
	 * @return void
	 */
	public static function proxy_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, array( 'plugins', 'dashboard', 'settings_page_' . self::PAGE ), true ) || ! current_user_can( 'manage_options' ) || ! Trackd_Settings::proxy_active() ) {
			return;
		}
		$link = sprintf( ' <a href="%1$s">%2$s</a>', esc_url( admin_url( 'options-general.php?page=' . self::PAGE ) ), esc_html__( 'Open settings', 'trackd-analytics' ) );
		if ( Trackd_Proxy::key_rejected() ) {
			printf(
				'<div class="notice notice-error"><p>%1$s%2$s</p></div>',
				esc_html__( 'trackd.one: the proxy key is invalid or was revoked (e.g. after a team change or a website transfer), so no tracking requests are forwarded. Create a new proxy key in the trackd.one dashboard and save it in the plugin settings.', 'trackd-analytics' ),
				$link // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			);
		}
		if ( Trackd_Proxy::cdn_untrusted_seen() && ! Trackd_Settings::get( 'trust_proxy' ) ) {
			printf(
				'<div class="notice notice-warning"><p>%1$s%2$s</p></div>',
				esc_html__( 'trackd.one: visitor requests reach WordPress through a CDN or proxy (e.g. Cloudflare), but "Site is behind a proxy/CDN" is off. The plugin then forwards the address of the CDN instead of the visitor\'s, so visitors are counted wrongly and have no country. If every request passes through that CDN or proxy, enable "Site is behind a proxy/CDN" in the proxy settings.', 'trackd-analytics' ),
				$link // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			);
		}
		if ( Trackd_Proxy::private_ip_seen() ) {
			printf(
				'<div class="notice notice-warning"><p>%1$s%2$s</p></div>',
				esc_html__( 'trackd.one: visitor requests reach WordPress from a private or local address, so the visitor IP is unknown and these requests are not forwarded. If your site is behind a proxy, load balancer or CDN, enable "Site is behind a proxy/CDN" in the proxy settings.', 'trackd-analytics' ),
				$link // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			);
		}
	}

	/**
	 * Name attribute for a setting field.
	 *
	 * @param string $key Setting key.
	 * @return string
	 */
	private static function name( $key ) {
		return Trackd_Settings::OPTION . '[' . $key . ']';
	}

	/**
	 * A checkbox row inside a fieldset.
	 *
	 * @param string $key   Setting key.
	 * @param string $label Label.
	 * @return void
	 */
	private static function checkbox( $key, $label ) {
		printf(
			'<label for="trackd_%1$s"><input type="checkbox" id="trackd_%1$s" name="%2$s" value="1" %3$s /> %4$s</label>',
			esc_attr( $key ),
			esc_attr( self::name( $key ) ),
			checked( (bool) Trackd_Settings::get( $key ), true, false ),
			esc_html( $label )
		);
	}

	/**
	 * A secret input (never prefilled) with a "saved" hint and remove checkbox.
	 *
	 * @param string $key         Setting key.
	 * @param string $placeholder Placeholder.
	 * @return void
	 */
	private static function secret( $key, $placeholder ) {
		$saved = (string) Trackd_Settings::get( $key );
		printf(
			'<input type="password" id="trackd_%1$s" name="%2$s" value="" class="regular-text code" autocomplete="off" spellcheck="false" placeholder="%3$s" />',
			esc_attr( $key ),
			esc_attr( self::name( $key ) ),
			esc_attr( '' !== $saved ? __( 'Leave empty to keep the saved key', 'trackd-analytics' ) : $placeholder )
		);
		if ( '' !== $saved ) {
			echo '<br /><span class="trackd-secret-saved">';
			printf(
				/* translators: %s: masked key, e.g. "tp_1a2b…••••••". */
				esc_html__( 'Saved: %s', 'trackd-analytics' ),
				'<code>' . esc_html( Trackd_Settings::mask( $saved ) ) . '</code>'
			);
			echo '</span> &nbsp; ';
			printf(
				'<label for="trackd_%1$s_remove"><input type="checkbox" id="trackd_%1$s_remove" name="%2$s" value="1" /> %3$s</label>',
				esc_attr( $key ),
				esc_attr( self::name( $key . '_remove' ) ),
				esc_html__( 'Remove saved key', 'trackd-analytics' )
			);
		}
	}

	/**
	 * Suggested text for the site's privacy policy (WordPress privacy policy guide + "Privacy" tab).
	 *
	 * @return string Plain text, paragraphs separated by blank lines.
	 */
	public static function privacy_text() {
		$text = __( 'This website uses trackd.one, a privacy-friendly analytics service by Mignuti Media (Germany), which processes the data on our behalf (data processing agreement). No cookies are set and nothing is stored on your device.', 'trackd-analytics' )
			. "\n\n"
			. __( 'For each page view the following is processed: the page address without query parameters (except the campaign parameters utm_*), the page title, the referring page, language, device type and browser/operating system family derived from the request headers, and the country derived from the IP address. The IP address and the full user agent are not stored. To count visitors, a hash is formed from the IP address and a random value that changes daily; it cannot be traced back to you. Individual records are deleted after 400 days. The service is hosted by Cloudflare in the EU.', 'trackd-analytics' );
		if ( class_exists( 'Trackd_WooCommerce' ) && Trackd_WooCommerce::is_active() && Trackd_Settings::get( 'woo_revenue' ) ) {
			$text .= "\n\n" . __( 'For orders in our shop, the order total, currency, order number and the products ordered are also transmitted — no customer data.', 'trackd-analytics' );
		}
		$text .= "\n\n" . __( 'Legal basis is Art. 6(1)(f) GDPR (our legitimate interest in analysing and improving our website). If your browser sends the Global Privacy Control or Do Not Track signal, no data is collected.', 'trackd-analytics' );
		return $text;
	}

	/**
	 * Suggested text in Settings → Privacy → Policy guide.
	 *
	 * @return void
	 */
	public static function privacy_policy_content() {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content( 'trackd.one', wp_kses_post( wpautop( esc_html( self::privacy_text() ) ) ) );
		}
	}

	/**
	 * A feature chip in the status card.
	 *
	 * @param bool   $on    Active.
	 * @param string $label Label.
	 * @return void
	 */
	private static function chip( $on, $label ) {
		printf(
			'<li class="trackd-chip%1$s"><span class="dashicons %2$s" aria-hidden="true"></span>%3$s<span class="screen-reader-text"> (%4$s)</span></li>',
			$on ? ' is-on' : '',
			$on ? 'dashicons-yes' : 'dashicons-minus',
			esc_html( $label ),
			esc_html( $on ? __( 'on', 'trackd-analytics' ) : __( 'off', 'trackd-analytics' ) )
		);
	}

	/**
	 * Long explanation, collapsed behind "More details".
	 *
	 * @param string $text Text (plain).
	 * @return void
	 */
	private static function more( $text ) {
		printf(
			'<details class="trackd-more"><summary>%1$s</summary><p>%2$s</p></details>',
			esc_html__( 'More details', 'trackd-analytics' ),
			esc_html( $text )
		);
	}

	/**
	 * Start of a tab panel.
	 *
	 * @param string $id    Panel id (without "trackd-tab-").
	 * @param string $label Tab label (for aria).
	 * @return void
	 */
	private static function panel_open( $id, $label ) {
		printf(
			'<section class="trackd-panel" id="trackd-tab-%1$s" role="tabpanel" aria-label="%2$s">',
			esc_attr( $id ),
			esc_attr( $label )
		);
	}

	/**
	 * Placeholder that the admin script fills via admin-ajax.php (action + nonce in data attributes).
	 *
	 * @param string $action  AJAX action (also the nonce action).
	 * @param string $loading Text while loading.
	 * @param string $error   Text when the request fails.
	 * @return void
	 */
	public static function lazy_slot( $action, $loading, $error ) {
		printf(
			'<div class="trackd-lazy" data-trackd-lazy="%1$s" data-nonce="%2$s" data-error="%3$s" aria-busy="true" aria-live="polite"><p class="trackd-conn trackd-widget-message is-info"><span class="spinner is-active" aria-hidden="true"></span>%4$s</p></div>',
			esc_attr( $action ),
			esc_attr( wp_create_nonce( $action ) ),
			esc_attr( $error ),
			esc_html( $loading )
		);
	}

	/**
	 * Result line of the connection check in the status card.
	 *
	 * @param array $conn Trackd_Connection::result().
	 * @return void
	 */
	public static function render_connection( $conn ) {
		$icon = 'dashicons-warning';
		$cls  = 'is-warn';
		switch ( $conn['state'] ) {
			case 'no_id':
				return;
			case 'no_key':
				printf(
					'<p class="trackd-conn is-info"><span class="dashicons dashicons-info-outline" aria-hidden="true"></span>%1$s <a href="#trackd_api_key" data-trackd-goto="trackd-tab-api">%2$s</a></p>',
					esc_html__( 'With an API key, the plugin checks here whether data arrives.', 'trackd-analytics' ),
					esc_html__( 'Add API key', 'trackd-analytics' )
				);
				return;
			case 'ok':
				$icon = 'dashicons-yes-alt';
				$cls  = 'is-ok';
				/* translators: %s: number of pageviews. */
				$text = sprintf( _n( 'Connected: %s pageview in the last 24 hours.', 'Connected: %s pageviews in the last 24 hours.', (int) $conn['pageviews'], 'trackd-analytics' ), number_format_i18n( (int) $conn['pageviews'] ) );
				break;
			case 'no_data':
				$text = __( 'Connected, but no pageviews arrived in the last 24 hours. Open the site in a private window (excluded roles are not counted) and check again.', 'trackd-analytics' );
				break;
			case 'domain':
				/* translators: 1: domain in trackd.one, 2: host of this site. */
				$text = sprintf( __( 'The Website ID belongs to the domain %1$s, but this site runs on %2$s — trackd.one discards these pageviews. Change the domain in the trackd.one dashboard.', 'trackd-analytics' ), $conn['domain'], $conn['host'] );
				$cls  = 'is-error';
				break;
			case 'not_found':
				$text = __( 'trackd.one does not know this Website ID for your API key. Check the ID (General tab).', 'trackd-analytics' );
				$cls  = 'is-error';
				break;
			case 'invalid_key':
				$text = __( 'The API key is invalid or was revoked.', 'trackd-analytics' );
				$cls  = 'is-error';
				break;
			case 'locked':
				$text = __( 'The trackd.one account has no active plan, so no data is being recorded.', 'trackd-analytics' );
				$cls  = 'is-error';
				break;
			case 'plan':
				$text = __( 'The connection check needs an API key of the Pro plan or above.', 'trackd-analytics' );
				break;
			case 'suspended':
				$text = __( 'The trackd.one account of this API key is suspended, so no data is being recorded. Contact trackd.one support.', 'trackd-analytics' );
				$cls  = 'is-error';
				break;
			case 'forbidden':
				$text = __( 'trackd.one refused this API key (HTTP 403). Check the key in the trackd.one dashboard.', 'trackd-analytics' );
				break;
			default:
				$text = __( 'trackd.one could not be reached for the check. Try again in a minute.', 'trackd-analytics' );
				break;
		}
		printf(
			'<p class="trackd-conn %1$s"><span class="dashicons %2$s" aria-hidden="true"></span>%3$s</p>',
			esc_attr( $cls ),
			esc_attr( $icon ),
			esc_html( $text )
		);
	}

	/**
	 * Render the settings page: status card, tabs (General with the folded "Advanced" section · Events & shop ·
	 * Privacy · API key · Proxy mode) in one form, sticky save bar.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s          = Trackd_Settings::all();
		$tracking   = '' !== $s['website_id'];
		$server     = Trackd_Settings::server_url();
		$dashboard  = $tracking ? $server . '/app/p/' . rawurlencode( $s['website_id'] ) : $server . '/app/';
		$consent_ok = function_exists( 'wp_has_consent' );
		$woo        = Trackd_WooCommerce::is_active();
		$has_api    = '' !== (string) $s['api_key'];
		$tabs       = array(
			'general'  => array( __( 'General', 'trackd-analytics' ), 'dashicons-chart-bar' ),
			'events'   => array( __( 'Events & shop', 'trackd-analytics' ), 'dashicons-cart' ),
			'privacy'  => array( __( 'Privacy', 'trackd-analytics' ), 'dashicons-shield' ),
			'api'      => array( __( 'API key', 'trackd-analytics' ), 'dashicons-admin-network' ),
			'proxy'    => array( __( 'Proxy mode', 'trackd-analytics' ), 'dashicons-randomize' ),
		);
		// The remote check runs after the page is shown (AJAX) unless a cached result exists.
		$conn       = $tracking ? Trackd_Connection::cached() : array( 'state' => 'no_id' );
		$conn_bad   = null !== $conn && Trackd_Connection::is_problem( $conn );
		?>
		<div class="wrap trackd-admin">
			<h1 class="trackd-title">
				<span class="trackd-logo" aria-hidden="true">
					<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32"><rect width="32" height="32" rx="8" fill="#0891b2"/><path d="M10 22V16M16 22V12M22 22V8" stroke="#fff" stroke-width="2.5" stroke-linecap="round"/></svg>
				</span>
				<span><?php esc_html_e( 'trackd.one Analytics', 'trackd-analytics' ); ?></span>
			</h1>
			<p class="trackd-tagline"><?php esc_html_e( 'Privacy-friendly analytics without cookies or fingerprinting.', 'trackd-analytics' ); ?></p>

			<div class="trackd-hero<?php echo ( $tracking && ! $conn_bad ) ? '' : ' is-off'; ?>">
				<div class="trackd-hero-main">
					<p class="trackd-hero-title">
						<?php if ( $tracking ) : ?>
							<span class="trackd-pill trackd-pill-on"><?php esc_html_e( 'Active', 'trackd-analytics' ); ?></span>
							<?php esc_html_e( 'This site is being measured', 'trackd-analytics' ); ?>
						<?php else : ?>
							<span class="trackd-pill trackd-pill-off"><?php esc_html_e( 'Not tracking yet', 'trackd-analytics' ); ?></span>
							<?php esc_html_e( 'Enter your Website ID to start.', 'trackd-analytics' ); ?>
						<?php endif; ?>
					</p>
					<p class="trackd-hero-text">
						<?php
						if ( $tracking ) {
							echo esc_html(
								Trackd_Settings::proxy_active()
									? __( 'The script is served through this site (proxy mode).', 'trackd-analytics' )
									: __( 'The script loads from the trackd server.', 'trackd-analytics' )
							);
						} else {
							printf(
								/* translators: %s: link to the trackd.one dashboard. */
								esc_html__( 'Find it in the %s under your website → Settings → Install. The website domain there must match this site\'s domain.', 'trackd-analytics' ),
								'<a href="' . esc_url( $server . '/app/' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'trackd.one dashboard', 'trackd-analytics' ) . '</a>'
							);
						}
						?>
					</p>
					<?php
					if ( null === $conn ) {
						self::lazy_slot( Trackd_Connection::AJAX, __( 'Checking the connection to trackd.one …', 'trackd-analytics' ), __( 'trackd.one could not be reached for the check. Try again in a minute.', 'trackd-analytics' ) );
					} else {
						self::render_connection( $conn );
					}
					?>
					<ul class="trackd-chips" aria-label="<?php esc_attr_e( 'Enabled features', 'trackd-analytics' ); ?>">
						<?php
						self::chip( $tracking, __( 'Pageviews', 'trackd-analytics' ) );
						self::chip( $tracking && $s['vitals'], __( 'Web Vitals', 'trackd-analytics' ) );
						self::chip( $tracking && $s['heatmap'], __( 'Heatmaps', 'trackd-analytics' ) );
						self::chip( $tracking && ( $s['track_forms'] || $s['track_files'] || $s['track_links'] ), __( 'Automatic events', 'trackd-analytics' ) );
						if ( $woo ) {
							self::chip( $tracking && $s['woo_revenue'], __( 'WooCommerce', 'trackd-analytics' ) );
						}
						self::chip( $s['consent'], __( 'Consent mode', 'trackd-analytics' ) );
						self::chip( Trackd_Settings::proxy_active(), __( 'Proxy', 'trackd-analytics' ) );
						self::chip( $has_api, __( 'Dashboard widget', 'trackd-analytics' ) );
						if ( '' !== (string) $s['exclude_paths'] ) {
							self::chip( true, __( 'Excluded pages', 'trackd-analytics' ) );
						}
						?>
					</ul>
				</div>
				<div class="trackd-hero-actions">
					<a class="button button-primary" href="<?php echo esc_url( $dashboard ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open in dashboard', 'trackd-analytics' ); ?></a>
					<?php if ( $tracking && $has_api ) : ?>
						<a class="button" href="<?php echo esc_url( Trackd_Connection::recheck_url() ); ?>"><?php esc_html_e( 'Check connection', 'trackd-analytics' ); ?></a>
					<?php endif; ?>
					<a class="button" href="<?php echo esc_url( 'https://trackd.one/docs/wordpress/' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Documentation', 'trackd-analytics' ); ?></a>
				</div>
			</div>

			<nav class="nav-tab-wrapper trackd-tabs" role="tablist" aria-label="<?php esc_attr_e( 'Settings sections', 'trackd-analytics' ); ?>">
				<?php foreach ( $tabs as $id => $tab ) : ?>
					<a href="#trackd-tab-<?php echo esc_attr( $id ); ?>" class="nav-tab" role="tab" aria-controls="trackd-tab-<?php echo esc_attr( $id ); ?>"><span class="dashicons <?php echo esc_attr( $tab[1] ); ?>" aria-hidden="true"></span><?php echo esc_html( $tab[0] ); ?></a>
				<?php endforeach; ?>
			</nav>

			<form method="post" action="options.php">
				<?php settings_fields( Trackd_Settings::GROUP ); ?>

				<?php self::panel_open( 'general', $tabs['general'][0] ); ?>
				<div class="trackd-card">
					<h2><span class="dashicons dashicons-chart-bar" aria-hidden="true"></span><?php esc_html_e( 'Tracking', 'trackd-analytics' ); ?></h2>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="trackd_website_id"><?php esc_html_e( 'Website ID', 'trackd-analytics' ); ?></label></th>
							<td>
								<input type="text" id="trackd_website_id" name="<?php echo esc_attr( self::name( 'website_id' ) ); ?>" value="<?php echo esc_attr( $s['website_id'] ); ?>" class="regular-text code" placeholder="8f0c1a2b-3c4d-4e5f-8a9b-0c1d2e3f4a5b" spellcheck="false" />
								<p class="description">
									<?php
									printf(
										/* translators: %s: link to the trackd.one dashboard. */
										esc_html__( 'Find it in the %s under your website → Settings → Install. The website domain there must match this site\'s domain.', 'trackd-analytics' ),
										'<a href="' . esc_url( $server . '/app/' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'trackd.one dashboard', 'trackd-analytics' ) . '</a>'
									);
									?>
								</p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Exclude roles', 'trackd-analytics' ); ?></th>
							<td>
								<fieldset>
									<legend class="screen-reader-text"><?php esc_html_e( 'Do not track logged-in users with these roles', 'trackd-analytics' ); ?></legend>
									<?php foreach ( wp_roles()->get_names() as $role => $role_name ) : ?>
										<label for="trackd_role_<?php echo esc_attr( $role ); ?>">
											<input type="checkbox" id="trackd_role_<?php echo esc_attr( $role ); ?>" name="<?php echo esc_attr( self::name( 'exclude_roles' ) ); ?>[]" value="<?php echo esc_attr( $role ); ?>" <?php checked( in_array( $role, (array) $s['exclude_roles'], true ) ); ?> />
											<?php echo esc_html( translate_user_role( $role_name ) ); ?>
										</label>
									<?php endforeach; ?>
								</fieldset>
								<?php self::more( __( 'Logged-in users with a checked role are not tracked. Previews, the customizer, feeds and the admin area are never tracked.', 'trackd-analytics' ) ); ?>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Optional data', 'trackd-analytics' ); ?></th>
							<td>
								<fieldset>
									<?php
									self::checkbox( 'vitals', __( 'Measure Core Web Vitals (LCP, CLS, INP, FCP, TTFB)', 'trackd-analytics' ) );
									self::checkbox( 'heatmap', __( 'Record click positions for heatmaps', 'trackd-analytics' ) );
									?>
								</fieldset>
								<p class="description"><?php esc_html_e( 'Single-page apps and hash routes (#/page) are tracked automatically.', 'trackd-analytics' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="trackd_exclude_paths"><?php esc_html_e( 'Exclude pages', 'trackd-analytics' ); ?></label></th>
							<td>
								<textarea id="trackd_exclude_paths" name="<?php echo esc_attr( self::name( 'exclude_paths' ) ); ?>" rows="4" class="large-text code" spellcheck="false" placeholder="<?php echo esc_attr( __( "/my-account/*\n/internal/", 'trackd-analytics' ) ); ?>"><?php echo esc_textarea( $s['exclude_paths'] ); ?></textarea>
								<p class="description"><?php esc_html_e( 'One path per line; these pages are not tracked. * matches everything below, e.g. /my-account/*.', 'trackd-analytics' ); ?></p>
							</td>
						</tr>
					</table>
					<details class="trackd-more trackd-advanced"<?php echo TRACKD_DEFAULT_SERVER !== $s['server_url'] ? ' open' : ''; ?>>
						<summary><?php esc_html_e( 'Advanced', 'trackd-analytics' ); ?></summary>
						<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="trackd_server_url"><?php esc_html_e( 'Server URL', 'trackd-analytics' ); ?></label></th>
							<td>
								<?php if ( Trackd_Settings::can_edit_server_url() ) : ?>
									<input type="url" id="trackd_server_url" name="<?php echo esc_attr( self::name( 'server_url' ) ); ?>" value="<?php echo esc_attr( $s['server_url'] ); ?>" class="regular-text code" placeholder="<?php echo esc_attr( TRACKD_DEFAULT_SERVER ); ?>" spellcheck="false" />
									<p class="description"><?php esc_html_e( 'Leave as https://trackd.one unless you run your own trackd server. It must use https:// (http:// only for localhost or 127.0.0.1 when testing locally).', 'trackd-analytics' ); ?></p>
								<?php else : ?>
									<input type="url" id="trackd_server_url" value="<?php echo esc_attr( $s['server_url'] ); ?>" class="regular-text code" readonly="readonly" />
									<p class="description"><?php esc_html_e( 'Only network administrators can change the server URL.', 'trackd-analytics' ); ?></p>
								<?php endif; ?>
							</td>
						</tr>
						</table>
					</details>
				</div>
				</section>

				<?php self::panel_open( 'events', $tabs['events'][0] ); ?>
				<div class="trackd-card">
					<h2><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span><?php esc_html_e( 'Events', 'trackd-analytics' ); ?></h2>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><?php esc_html_e( 'Track automatically', 'trackd-analytics' ); ?></th>
							<td>
								<fieldset>
									<?php
									self::checkbox( 'track_forms', __( 'Form submissions (Contact Form 7, WPForms, Elementor Pro) → form_submit', 'trackd-analytics' ) );
									self::checkbox( 'track_files', __( 'File downloads (PDF, ZIP, Office, media, installers) → file_download', 'trackd-analytics' ) );
									self::checkbox( 'track_links', __( 'Clicks on links to other websites → outbound_link', 'trackd-analytics' ) );
									?>
								</fieldset>
								<p class="description"><?php esc_html_e( 'Only the form ID, the file address or the link target (host and path, without query string) are sent — never field contents.', 'trackd-analytics' ); ?></p>
							</td>
						</tr>
					</table>
				</div>
				<div class="trackd-card">
					<h2>
						<span class="dashicons dashicons-cart" aria-hidden="true"></span><?php esc_html_e( 'WooCommerce', 'trackd-analytics' ); ?>
						<?php if ( $woo ) : ?>
							<span class="trackd-badge is-ok"><?php esc_html_e( 'WooCommerce active', 'trackd-analytics' ); ?></span>
						<?php else : ?>
							<span class="trackd-badge is-warn"><?php esc_html_e( 'WooCommerce not active', 'trackd-analytics' ); ?></span>
						<?php endif; ?>
					</h2>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><?php esc_html_e( 'Revenue & shop funnel', 'trackd-analytics' ); ?></th>
							<td>
								<fieldset>
									<?php self::checkbox( 'woo_revenue', __( 'Report orders as revenue (purchase event with total, currency, order number and order lines) and shop events (product views, add to cart, checkout)', 'trackd-analytics' ) ); ?>
								</fieldset>
								<?php if ( $woo ) : ?>
									<p class="description">
										<?php esc_html_e( 'Payment status sync (paid later, cancelled, refunded):', 'trackd-analytics' ); ?>
										<?php if ( $has_api ) : ?>
											<span class="trackd-badge is-ok"><?php esc_html_e( 'on', 'trackd-analytics' ); ?></span>
										<?php else : ?>
											<a class="trackd-badge is-warn" href="#trackd_api_key" data-trackd-goto="trackd-tab-api"><?php esc_html_e( 'Needs API key', 'trackd-analytics' ); ?></a>
										<?php endif; ?>
									</p>
									<?php self::more( __( 'Sent from the order-received page: paid orders as revenue, unpaid ones (pending, on hold, e.g. bank transfer) as pending; trackd.one counts every order number only once, so reloading that page does not count twice. With an API key that may change order status (API key tab), your server also reports each order when it is placed or paid — even if the visitor blocks the script — and syncs payments, cancellations and refunds automatically (queued in the background, retried if trackd.one cannot be reached).', 'trackd-analytics' ) ); ?>
								<?php else : ?>
									<p class="description"><?php esc_html_e( 'WooCommerce is not active — this setting takes effect once it is.', 'trackd-analytics' ); ?></p>
								<?php endif; ?>
							</td>
						</tr>
						<?php if ( $woo ) : ?>
							<tr>
								<th scope="row"><label for="trackd_woo_ignore"><?php esc_html_e( 'Ignore test orders', 'trackd-analytics' ); ?></label></th>
								<td>
									<textarea id="trackd_woo_ignore" name="<?php echo esc_attr( self::name( 'woo_ignore' ) ); ?>" rows="3" class="large-text code" spellcheck="false" placeholder="<?php echo esc_attr( __( "test@example.com\n@my-agency.com", 'trackd-analytics' ) ); ?>"><?php echo esc_textarea( $s['woo_ignore'] ); ?></textarea>
									<p class="description"><?php esc_html_e( 'Orders with one of these billing e-mail addresses (or @domains) are not reported. The comparison happens on this site; e-mail addresses are never sent to trackd.one.', 'trackd-analytics' ); ?></p>
								</td>
							</tr>
						<?php endif; ?>
					</table>
				</div>
				<div class="trackd-card">
					<h2><span class="dashicons dashicons-flag" aria-hidden="true"></span><?php esc_html_e( 'Custom events & goals', 'trackd-analytics' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Measure anything else (newsletter sign-up, button click …) with one line of JavaScript, for example in your theme or a page builder:', 'trackd-analytics' ); ?></p>
					<p><code>window.trackd &amp;&amp; trackd.track('newsletter_signup', { list: 'news' })</code></p>
					<p class="description">
						<?php
						printf(
							/* translators: 1: link to the events docs, 2: link to the goals in the dashboard. */
							esc_html__( 'How it works: %1$s. Turn events into conversions under %2$s.', 'trackd-analytics' ),
							'<a href="' . esc_url( 'https://trackd.one/docs/events/' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Events documentation', 'trackd-analytics' ) . '</a>',
							'<a href="' . esc_url( $tracking ? $server . '/app/p/' . rawurlencode( $s['website_id'] ) . '/events' : $server . '/app/' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Events & goals', 'trackd-analytics' ) . '</a>'
						);
						?>
					</p>
				</div>
				</section>

				<?php self::panel_open( 'privacy', $tabs['privacy'][0] ); ?>
				<div class="trackd-card">
					<h2><span class="dashicons dashicons-shield" aria-hidden="true"></span><?php esc_html_e( 'Consent', 'trackd-analytics' ); ?></h2>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><?php esc_html_e( 'WP Consent API', 'trackd-analytics' ); ?></th>
							<td>
								<fieldset>
									<?php self::checkbox( 'consent', __( 'Load only after consent (category "statistics")', 'trackd-analytics' ) ); ?>
								</fieldset>
								<?php if ( $s['consent'] && ! $consent_ok ) : ?>
									<p class="description"><strong><?php esc_html_e( 'The WP Consent API plugin is not active, so the script is not loaded for anyone until it is.', 'trackd-analytics' ); ?></strong></p>
								<?php endif; ?>
								<?php self::more( __( 'trackd.one sets no cookies and stores nothing on the visitor\'s device. Whether you still need consent is your own assessment as the site operator. If you want to ask for it, enable this option and use a consent banner that supports the WP Consent API.', 'trackd-analytics' ) ); ?>
							</td>
						</tr>
					</table>
				</div>
				<div class="trackd-card">
					<h2><span class="dashicons dashicons-media-text" aria-hidden="true"></span><?php esc_html_e( 'Privacy policy', 'trackd-analytics' ); ?></h2>
					<p class="description">
						<?php
						printf(
							/* translators: %s: link to the WordPress privacy policy guide. */
							esc_html__( 'Mention trackd.one in your privacy policy. Suggested text (also in the %s):', 'trackd-analytics' ),
							'<a href="' . esc_url( admin_url( 'options-privacy.php?tab=policyguide' ) ) . '">' . esc_html__( 'privacy policy guide', 'trackd-analytics' ) . '</a>'
						);
						?>
					</p>
					<p><textarea id="trackd_privacy_text" class="trackd-privacy-text" readonly="readonly"><?php echo esc_textarea( self::privacy_text() ); ?></textarea></p>
					<p>
						<button type="button" class="button" data-trackd-copy="trackd_privacy_text" data-done="<?php esc_attr_e( 'Copied', 'trackd-analytics' ); ?>"><?php esc_html_e( 'Copy text', 'trackd-analytics' ); ?></button>
						<a href="<?php echo esc_url( 'https://trackd.one/legal/avv/' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Data processing agreement', 'trackd-analytics' ); ?></a>
					</p>
					<p class="description"><?php esc_html_e( 'This is a suggestion, not legal advice. Adapt it to your site.', 'trackd-analytics' ); ?></p>
				</div>
				</section>

				<?php self::panel_open( 'api', $tabs['api'][0] ); ?>
				<div class="trackd-card">
					<h2><span class="dashicons dashicons-admin-network" aria-hidden="true"></span><?php esc_html_e( 'API key', 'trackd-analytics' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Optional. The key enables the connection check above, the dashboard widget and — with WooCommerce — the payment status sync.', 'trackd-analytics' ); ?></p>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="trackd_api_key"><?php esc_html_e( 'API key', 'trackd-analytics' ); ?></label></th>
							<td>
								<?php self::secret( 'api_key', 'tp_…' ); ?>
								<p class="description">
									<?php
									printf(
										/* translators: %s: link to the API keys page of the trackd.one dashboard. */
										esc_html__( 'Optional. Shows visitors, pageviews and top pages of the last 7 days on the WordPress dashboard (administrators only). Create a key under %s (Pro plan or above).', 'trackd-analytics' ),
										'<a href="' . esc_url( $server . '/app/account/api-keys' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Account → API keys', 'trackd-analytics' ) . '</a>'
									);
									?>
								</p>
								<?php if ( $woo ) : ?>
									<p class="description"><?php esc_html_e( 'With WooCommerce, a key with the "orders" permission also syncs payments, cancellations and refunds.', 'trackd-analytics' ); ?></p>
								<?php endif; ?>
							</td>
						</tr>
					</table>
				</div>
				</section>

				<?php self::panel_open( 'proxy', $tabs['proxy'][0] ); ?>
				<div class="trackd-card">
					<h2>
						<span class="dashicons dashicons-randomize" aria-hidden="true"></span><?php esc_html_e( 'Proxy mode', 'trackd-analytics' ); ?>
						<?php if ( $s['proxy'] && '' === (string) $s['proxy_key'] ) : ?>
							<a class="trackd-badge is-warn" href="#trackd_proxy_key"><?php esc_html_e( 'Needs proxy key', 'trackd-analytics' ); ?></a>
						<?php endif; ?>
						<?php if ( $s['proxy'] && ! Trackd_Settings::proxy_https() ) : ?>
							<span class="trackd-badge is-warn" title="<?php esc_attr_e( 'Proxy mode needs HTTPS: this site is not served over https://, so the script keeps loading directly from the trackd server.', 'trackd-analytics' ); ?>"><?php esc_html_e( 'Needs HTTPS', 'trackd-analytics' ); ?></span>
						<?php endif; ?>
					</h2>
					<p class="description"><?php esc_html_e( 'Ad blockers often block analytics hosts. In proxy mode the script and the tracking requests go through this site (/wp-json/tdo/v1/…) and WordPress forwards them to trackd.one.', 'trackd-analytics' ); ?></p>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><?php esc_html_e( 'Proxy', 'trackd-analytics' ); ?></th>
							<td>
								<fieldset>
									<?php self::checkbox( 'proxy', __( 'Enable proxy mode (serve the script and tracking requests through this site)', 'trackd-analytics' ) ); ?>
								</fieldset>
								<?php self::more( __( 'While forwarding, this server sees the visitor\'s IP address for a moment and passes it on so trackd.one can derive the daily-rotating visitor hash. The plugin stores no IP addresses; for rate limiting it keeps at most a salted hash of the IP for one minute. Every tracking request then also runs through WordPress (a little server load). If trackd.one cannot be reached, tracking requests are dropped for a minute and the script is served from the last good copy, so your pages stay fast.', 'trackd-analytics' ) ); ?>
								<?php if ( Trackd_Settings::proxy_active() && Trackd_Proxy::upstream_429_count() >= 20 ) : ?>
									<div class="notice notice-warning inline"><p><?php esc_html_e( 'trackd.one repeatedly rejected forwarded tracking requests as too many (HTTP 429) in the last hour, so some events were dropped. If your site has a lot of traffic, contact trackd.one support.', 'trackd-analytics' ); ?></p></div>
								<?php endif; ?>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="trackd_proxy_key"><?php esc_html_e( 'Proxy key', 'trackd-analytics' ); ?></label></th>
							<td>
								<?php self::secret( 'proxy_key', 'tpk_…' ); ?>
								<p class="description">
									<?php
									$install = $tracking ? $server . '/app/p/' . rawurlencode( $s['website_id'] ) . '/settings/install?tab=wordpress' : $server . '/app/';
									printf(
										/* translators: %s: link to the install settings of the website in the trackd.one dashboard. */
										esc_html__( 'Required for proxy mode. Create one in the %s (tab WordPress → Proxy keys).', 'trackd-analytics' ),
										'<a href="' . esc_url( $install ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'website\'s install settings', 'trackd-analytics' ) . '</a>'
									);
									?>
								</p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Proxy / CDN', 'trackd-analytics' ); ?></th>
							<td>
								<fieldset>
									<?php self::checkbox( 'trust_proxy', __( 'Site is behind a proxy/CDN (e.g. Cloudflare, load balancer)', 'trackd-analytics' ) ); ?>
								</fieldset>
								<?php self::more( __( 'Only enable this if ALL requests reach WordPress through a proxy, load balancer or CDN that sets these headers. The visitor IP is then taken from CF-Connecting-IP (only for requests from Cloudflare addresses), otherwise from X-Real-IP and, without it, from the last X-Forwarded-For entry; the country from CF-IPCountry (Cloudflare) or CloudFront-Viewer-Country (only together with CloudFront-Viewer-Address). Your proxy must overwrite X-Real-IP if it sends it; if it only appends X-Forwarded-For (many cloud load balancers), let X-Forwarded-For win with the filter trackd_client_ip_source (value x-forwarded-for). Warning: if the site is also reachable directly, visitors can fake these headers and falsify your statistics. Without a country header the country stays unknown.', 'trackd-analytics' ) ); ?>
							</td>
						</tr>
					</table>
				</div>
				</section>

				<div class="trackd-savebar">
					<?php submit_button( null, 'primary', 'submit', false ); ?>
					<span class="trackd-savebar-hint"><?php esc_html_e( 'Saves the settings of all tabs.', 'trackd-analytics' ); ?></span>
				</div>
			</form>

			<p class="trackd-footer">
				<a href="<?php echo esc_url( $server . '/app/' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Dashboard', 'trackd-analytics' ); ?></a>
				&nbsp;·&nbsp;
				<a href="<?php echo esc_url( 'https://trackd.one/docs/wordpress/' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Documentation', 'trackd-analytics' ); ?></a>
				&nbsp;·&nbsp;
				<a href="<?php echo esc_url( 'https://trackd.one/legal/datenschutz/' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Privacy policy', 'trackd-analytics' ); ?></a>
			</p>
		</div>
		<?php
	}
}
