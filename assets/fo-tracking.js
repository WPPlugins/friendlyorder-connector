/**
 * FriendlyOrder Connector - measuring sales (Google Ads, GA4, Meta Pixel).
 *
 * Nothing is loaded from Google or Meta and nothing is sent until the visitor
 * gives consent for marketing cookies in the site's cookie banner. Supported:
 * WP Consent API (used by Complianz, CookieYes, Cookiebot and others),
 * Complianz, CookieYes and Cookiebot directly, or any banner that dispatches
 * the "friendlyorder_consent" event on document after consent.
 */
( function () {
	'use strict';

	var cfg = window.friendlyorderTracking || {};
	var started = false;

	function hasConsent() {
		try {
			if ( typeof window.wp_has_consent === 'function' && window.wp_has_consent( 'marketing' ) ) {
				return true;
			}
		} catch ( e ) {}
		try {
			if ( typeof window.cmplz_has_consent === 'function' && window.cmplz_has_consent( 'marketing' ) ) {
				return true;
			}
		} catch ( e ) {}
		try {
			if ( typeof window.getCkyConsent === 'function' ) {
				var cky = window.getCkyConsent();
				if ( cky && cky.categories && cky.categories.advertisement ) {
					return true;
				}
			}
		} catch ( e ) {}
		try {
			if ( window.Cookiebot && window.Cookiebot.consent && window.Cookiebot.consent.marketing ) {
				return true;
			}
		} catch ( e ) {}
		return !! window.friendlyorderConsentGranted;
	}

	function addScript( src ) {
		var el = document.createElement( 'script' );
		el.async = true;
		el.src = src;
		document.head.appendChild( el );
	}

	function loadGoogle() {
		var id = cfg.adsId || cfg.ga4Id;
		if ( ! id ) {
			return;
		}
		window.dataLayer = window.dataLayer || [];
		window.gtag = window.gtag || function () {
			window.dataLayer.push( arguments );
		};
		window.gtag( 'consent', 'default', {
			ad_storage: 'granted',
			ad_user_data: 'granted',
			ad_personalization: 'granted',
			analytics_storage: 'granted'
		} );
		window.gtag( 'js', new Date() );
		if ( cfg.adsId ) {
			window.gtag( 'config', cfg.adsId, { allow_enhanced_conversions: true } );
		}
		if ( cfg.ga4Id ) {
			window.gtag( 'config', cfg.ga4Id );
		}
		addScript( 'https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent( id ) );
	}

	function loadMeta() {
		if ( ! cfg.pixelId || window.fbq ) {
			return;
		}
		var n = window.fbq = function () {
			if ( n.callMethod ) {
				n.callMethod.apply( n, arguments );
			} else {
				n.queue.push( arguments );
			}
		};
		if ( ! window._fbq ) {
			window._fbq = n;
		}
		n.push = n;
		n.loaded = true;
		n.version = '2.0';
		n.queue = [];
		addScript( 'https://connect.facebook.net/en_US/fbevents.js' );
		window.fbq( 'init', String( cfg.pixelId ) );
		window.fbq( 'track', 'PageView' );
	}

	function clearPending() {
		document.cookie = 'fo_pending=;max-age=0;path=/';
	}

	function fire( p ) {
		if ( ! p ) {
			return;
		}
		if ( typeof window.gtag === 'function' ) {
			if ( p.user_data ) {
				window.gtag( 'set', 'user_data', p.user_data );
			}
			if ( p.conversion ) {
				window.gtag( 'event', 'conversion', p.conversion );
			}
			if ( p.purchase ) {
				window.gtag( 'event', 'purchase', p.purchase );
			}
		}
		if ( p.meta && typeof window.fbq === 'function' ) {
			window.fbq( 'track', 'Purchase', p.meta.data, { eventID: p.meta.eventID } );
		}
	}

	function sendPurchase() {
		if ( ! cfg.thankYou || ! cfg.pendingUrl || document.cookie.indexOf( 'fo_pending=' ) < 0 || ! window.fetch ) {
			return;
		}
		window.fetch( cfg.pendingUrl, { credentials: 'same-origin', cache: 'no-store' } )
			.then( function ( r ) {
				return r.json();
			} )
			.then( function ( data ) {
				if ( data && data.events ) {
					fire( data.events );
				}
				clearPending();
			} )
			.catch( function () {} );
	}

	function start() {
		if ( started || ! hasConsent() ) {
			return;
		}
		started = true;
		loadGoogle();
		loadMeta();
		sendPurchase();
	}

	[
		'wp_listen_for_consent_change',
		'cmplz_status_change',
		'cmplz_fire_categories',
		'cookieyes_consent_update',
		'CookiebotOnAccept',
		'friendlyorder_consent'
	].forEach( function ( name ) {
		document.addEventListener( name, function () {
			if ( name === 'friendlyorder_consent' ) {
				window.friendlyorderConsentGranted = true;
			}
			// Let the banner finish saving its choice before reading it.
			setTimeout( start, 0 );
		} );
		window.addEventListener( name, function () {
			setTimeout( start, 0 );
		} );
	} );

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
	window.addEventListener( 'load', start );
}() );
