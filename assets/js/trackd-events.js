/*!
 * trackd.one for WordPress — automatic events (forms, downloads, outbound links)
 * and WooCommerce (purchase with order lines, view_item, add_to_cart,
 * begin_checkout). Configuration: window.trackdWp (set by the plugin).
 * Only calls window.trackd when the tracking script is present; sends no form
 * contents, only form IDs, file addresses and link targets (host + path).
 */
( function () {
	'use strict';

	var cfg = window.trackdWp || {};
	var FILE_RE = /\.(pdf|zip|rar|7z|gz|tgz|tar|docx?|xlsx?|pptx?|odt|ods|odp|csv|txt|rtf|epub|mp3|wav|ogg|m4a|flac|mp4|mov|avi|mkv|webm|dmg|pkg|exe|msi|apk|aab|ipa|iso|deb|rpm|appimage)$/i;

	function ready( fn ) {
		if ( window.trackd && typeof window.trackd.track === 'function' ) {
			fn( window.trackd );
			return;
		}
		var done = false;
		function run() {
			if ( ! done && window.trackd && typeof window.trackd.track === 'function' ) {
				done = true;
				fn( window.trackd );
			}
		}
		// Consent mode: t.js is injected later and announces itself with this event.
		document.addEventListener( 'trackd:ready', run, { once: true } );
		// Safety net when this file ran before a deferred t.js (e.g. optimisation plugins).
		if ( document.readyState === 'loading' ) {
			document.addEventListener( 'DOMContentLoaded', run, { once: true } );
		}
	}

	function track( name, data ) {
		if ( window.trackd && typeof window.trackd.track === 'function' ) {
			window.trackd.track( name, data );
		}
	}

	function sameSite( host ) {
		var strip = function ( h ) {
			return String( h ).toLowerCase().replace( /^www\./, '' );
		};
		return strip( host ) === strip( window.location.hostname );
	}

	// WooCommerce purchase (on every view of the order-received page; trackd.one counts each order number only
	// once, so a reload does not count twice).
	if ( cfg.purchase && cfg.purchase.amount > 0 ) {
		ready( function ( t ) {
			t.track( 'purchase', {
				amount: cfg.purchase.amount,
				currency: cfg.purchase.currency,
				order_id: cfg.purchase.order,
				status: cfg.purchase.status === 'pending' ? 'pending' : 'paid',
				items: cfg.purchase.items || []
			} );
		} );
	}

	// WooCommerce shop funnel: product page, add to cart, checkout.
	if ( cfg.shop ) {
		var shop = cfg.shop;
		if ( shop.product ) {
			ready( function ( t ) {
				t.track( 'view_item', shop.product );
			} );
		}
		if ( shop.checkout ) {
			ready( function ( t ) {
				t.track( 'begin_checkout', shop.checkout );
			} );
		}
		if ( shop.cart ) {
			// Product page: the add-to-cart form (classic and block themes).
			document.addEventListener( 'submit', function ( e ) {
				var f = e.target;
				if ( ! shop.product || ! f || ! f.classList || ! f.classList.contains( 'cart' ) ) {
					return;
				}
				var q = f.querySelector( 'input[name="quantity"]' );
				var data = { product_id: shop.product.product_id, name: shop.product.name, price: shop.product.price, quantity: q ? Math.max( 1, parseInt( q.value, 10 ) || 1 ) : 1 };
				track( 'add_to_cart', data );
			}, true );
			var fromButton = function ( b ) {
				var id = b.getAttribute( 'data-product_sku' ) || b.getAttribute( 'data-product_id' );
				if ( ! id ) {
					return;
				}
				var name = b.getAttribute( 'data-product_name' ) || '';
				if ( ! name ) {
					// Block buttons: aria-label "Add to cart: “Name”" (any language) → text inside the quotes
					var m = /[“"„«‘']([^”"“»’']+)[”"“»’']\s*$/.exec( b.getAttribute( 'aria-label' ) || '' );
					name = m ? m[ 1 ] : '';
				}
				var data = { product_id: id, quantity: parseInt( b.getAttribute( 'data-quantity' ), 10 ) || 1 };
				if ( name ) {
					data.name = name;
				}
				track( 'add_to_cart', data );
			};
			// Catalog (classic themes): AJAX add to cart (jQuery event of WooCommerce).
			var jq = window.jQuery;
			if ( jq ) {
				// Triggered on document.body and bubbling up; bound to document so it also works from the head.
				jq( document ).on( 'added_to_cart', function ( e, fragments, hash, button ) {
					var b = button && button.length ? button[ 0 ] : null;
					if ( b && b.getAttribute && ! b.classList.contains( 'wc-interactive' ) ) {
						fromButton( b );
					}
				} );
			}
			// Catalog (block themes, WooCommerce 9+): Product Button block with the Interactivity API — no jQuery
			// event; the click is remembered and reported once WooCommerce announces the added item.
			var pending = null;
			document.addEventListener( 'click', function ( e ) {
				var b = e.target && e.target.closest ? e.target.closest( '.add_to_cart_button.wc-interactive[data-product_id]' ) : null;
				if ( b ) {
					pending = { button: b, at: Date.now() };
				}
			}, true );
			// WooCommerce dispatches this on document.body; listening on document in the capture phase works even
			// when the script runs before <body> exists (scripts in the head) and whether or not the event bubbles.
			document.addEventListener( 'wc-blocks_added_to_cart', function () {
				if ( pending && Date.now() - pending.at < 15000 ) {
					fromButton( pending.button );
				}
				pending = null;
			}, true );
		}
	}

	// Downloads and outbound links.
	if ( cfg.downloads || cfg.outbound ) {
		var onClick = function ( e ) {
			if ( e.type === 'auxclick' && e.button !== 1 ) {
				return;
			}
			var a = e.target && e.target.closest ? e.target.closest( 'a[href]' ) : null;
			if ( ! a ) {
				return;
			}
			var url;
			try {
				url = new URL( a.href, window.location.href );
			} catch ( err ) {
				return;
			}
			if ( url.protocol !== 'http:' && url.protocol !== 'https:' ) {
				return;
			}
			var where = url.hostname + url.pathname;
			if ( cfg.downloads && ( FILE_RE.test( url.pathname ) || a.hasAttribute( 'download' ) ) ) {
				track( 'file_download', { file: where } );
			} else if ( cfg.outbound && ! sameSite( url.hostname ) ) {
				track( 'outbound_link', { url: where } );
			}
		};
		document.addEventListener( 'click', onClick, true );
		document.addEventListener( 'auxclick', onClick, true );
	}

	// Form submissions.
	if ( cfg.forms ) {
		// Contact Form 7: fired after the mail was sent successfully.
		document.addEventListener( 'wpcf7mailsent', function ( e ) {
			var id = e.detail && e.detail.contactFormId;
			track( 'form_submit', { form: 'cf7-' + ( id || 'unknown' ) } );
		} );

		var $ = window.jQuery;
		if ( $ ) {
			// WPForms (AJAX submit).
			$( document ).on( 'wpformsAjaxSubmitSuccess', function ( e ) {
				var id = e.target && e.target.getAttribute ? e.target.getAttribute( 'data-formid' ) : '';
				track( 'form_submit', { form: 'wpforms-' + ( id || 'unknown' ) } );
			} );
			// Elementor Pro forms.
			$( document ).on( 'submit_success', function ( e ) {
				var f = e.target;
				if ( ! f || ! f.classList || ! f.classList.contains( 'elementor-form' ) ) {
					return;
				}
				var idField = f.querySelector( 'input[name="form_id"]' );
				var name = f.getAttribute( 'name' ) || ( idField && idField.value ) || 'unknown';
				track( 'form_submit', { form: 'elementor-' + name } );
			} );
		}

		// WPForms without AJAX: the page reloads with a confirmation message.
		var onLoad = function () {
			var boxes = document.querySelectorAll( '[id^="wpforms-confirmation-"]' );
			if ( ! boxes.length ) {
				return;
			}
			ready( function () {
				for ( var i = 0; i < boxes.length; i++ ) {
					track( 'form_submit', { form: 'wpforms-' + boxes[ i ].id.replace( 'wpforms-confirmation-', '' ) } );
				}
			} );
		};
		if ( document.readyState === 'loading' ) {
			document.addEventListener( 'DOMContentLoaded', onLoad );
		} else {
			onLoad();
		}
	}
}() );
