/*!
 * trackd.one for WordPress - consent loader (WP Consent API).
 * Injects the trackd.one script only after the visitor consented to the
 * "statistics" category. Without the WP Consent API nothing is loaded.
 * Configuration: window.trackdWpConsent = { src, attrs } (set by the plugin).
 */
( function () {
	'use strict';

	var cfg = window.trackdWpConsent;
	var loaded = false;
	var revoked = false;
	if ( ! cfg || ! cfg.src ) {
		return;
	}

	function load() {
		if ( loaded ) {
			return;
		}
		loaded = true;
		var s = document.createElement( 'script' );
		s.src = cfg.src;
		s.defer = true;
		var attrs = cfg.attrs || {};
		for ( var k in attrs ) {
			if ( Object.prototype.hasOwnProperty.call( attrs, k ) ) {
				s.setAttribute( k, attrs[ k ] );
			}
		}
		s.onload = function () {
			document.dispatchEvent( new CustomEvent( 'trackd:ready' ) );
		};
		document.head.appendChild( s );
	}

	// The WP Consent API treats "no consent type set" (no consent banner registered
	// one) as consent given. This option promises "only after consent", so without
	// a consent type set by a banner nothing is loaded until an explicit "allow".
	function granted() {
		var api = window.consent_api;
		if ( ! api || ! api.consent_type ) {
			return false;
		}
		return typeof window.wp_has_consent === 'function' && window.wp_has_consent( 'statistics' );
	}

	if ( granted() ) {
		load();
	}

	document.addEventListener( 'wp_listen_for_consent_change', function ( e ) {
		var changed = e.detail || {};
		if ( changed.statistics === 'allow' ) {
			if ( revoked ) {
				// Consent given again after a withdrawal in the same page view.
				window.trackdOptOut = false;
				revoked = false;
			}
			load();
		} else if ( changed.statistics === 'deny' && loaded ) {
			// Withdrawn after t.js was loaded: t.js checks this flag before every request.
			window.trackdOptOut = true;
			revoked = true;
		}
	} );
}() );
