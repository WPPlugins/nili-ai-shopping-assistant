/**
 * Nili cookie notice.
 *
 * Built in the browser rather than printed by PHP, because whether a visitor
 * has already answered is per-visitor and the page around it is very often
 * cached. A cached "already answered" would hide the notice from people who
 * have never seen it, which is the one failure that matters here.
 *
 * Renders into a shadow root for the same reason the chat widget does: this
 * appears on every page of somebody else's theme, and neither side should be
 * able to reach into the other.
 */
( function () {
	'use strict';

	var cfg = window.niliConsent;
	if ( ! cfg || ! cfg.cookie ) {
		return;
	}

	var S = cfg.strings || {};
	var root = null;
	var shadow = null;
	var tab = null;
	var mode = 'optin';
	var opener = null;
	var viaNotice = false;
	var ran = 0;
	var styled = false;
	var afterStyled = [];

	var EUROPEAN_ZONES = [
		'Asia/Nicosia',
		'Asia/Famagusta',
		'Africa/Ceuta',
		'America/Cayenne',
		'America/Guadeloupe',
		'America/Marigot',
		'America/Martinique',
		'America/St_Barthelemy',
		'Arctic/Longyearbyen',
		'Indian/Mayotte',
		'Indian/Reunion'
	];

	var US_ZONES = /^(America\/(New_York|Detroit|Chicago|Menominee|Denver|Boise|Phoenix|Los_Angeles|Anchorage|Juneau|Sitka|Metlakatla|Yakutat|Nome|Adak|Indiana\/.+|Kentucky\/.+|North_Dakota\/.+)|Pacific\/Honolulu)$/;

	/* ------------------------------------------------------------------
	 * The answer
	 * --------------------------------------------------------------- */

	function read() {
		var match = document.cookie.match(
			new RegExp( '(?:^|; )' + cfg.cookie.replace( /([.*+?^${}()|[\]\\])/g, '\\$1' ) + '=([^;]*)' )
		);

		if ( ! match ) {
			return null;
		}

		try {
			var parsed = JSON.parse( decodeURIComponent( match[1] ) );

			// An answer given to a different set of questions is not an answer.
			return parsed && parsed.v === cfg.version && Number( parsed.r || 0 ) >= Number( cfg.revision || 0 ) ? parsed : null;
		} catch ( e ) {
			return null;
		}
	}

	function signalled() {
		return !! cfg.gpc && navigator.globalPrivacyControl === true;
	}

	function all( value ) {
		var answer = {};

		( cfg.names || [] ).forEach( function ( name ) {
			answer[ name ] = value;
		} );

		return answer;
	}

	function current() {
		var answer = read();

		if ( signalled() && ! ( answer && answer.g ) ) {
			return all( false );
		}

		if ( answer ) {
			return answer;
		}

		return mode === 'optin' ? null : all( true );
	}

	function permitted( answer, category, service ) {
		if ( ! answer || ! answer[ category ] ) {
			return false;
		}

		return ( answer.s || [] ).indexOf( service ) === -1;
	}

	function makeId() {
		var bytes = new Uint8Array( 16 );
		var id = '';

		if ( window.crypto && window.crypto.getRandomValues ) {
			window.crypto.getRandomValues( bytes );
		} else {
			for ( var i = 0; i < 16; i++ ) {
				bytes[ i ] = Math.floor( Math.random() * 256 );
			}
		}

		Array.prototype.forEach.call( bytes, function ( byte ) {
			id += ( '0' + byte.toString( 16 ) ).slice( -2 );
		} );

		return id;
	}

	function refused( answer ) {
		return ! ( cfg.names || [] ).some( function ( name ) {
			return answer[ name ];
		} );
	}

	function write( answer, how ) {
		var before = current();
		var stored = read();

		answer.v = cfg.version;
		answer.r = Number( cfg.revision || 0 );
		answer.t = Math.floor( Date.now() / 1000 );
		answer.id = ( stored && stored.id ) || makeId();

		if ( signalled() ) {
			answer.g = 1;
		}

		/*
		 * A preview must not record anything: the owner is trying the buttons, not
		 * answering for their shoppers, and an accept stored here would switch
		 * their own tracking on.
		 */
		if ( cfg.forceOpen ) {
			return;
		}

		var days = refused( answer ) ? cfg.rejectDays : cfg.days;
		var expires = new Date( Date.now() + ( days || 180 ) * 86400000 ).toUTCString();

		document.cookie = cfg.cookie + '=' + encodeURIComponent( JSON.stringify( answer ) ) +
			'; expires=' + expires +
			'; path=/; SameSite=Lax' +
			( location.protocol === 'https:' ? '; Secure' : '' );

		announce( answer, true, false );
		erase( answer );
		release();
		record( answer, how );
		settle( before, answer );
	}

	function announce( answer, update, initial ) {
		var detail = {};

		Object.keys( answer ).forEach( function ( key ) {
			detail[ key ] = answer[ key ];
		} );

		detail.initial = initial;
		signals( answer, update );

		try {
			window.dispatchEvent( new CustomEvent( 'nili_consent', { detail: detail } ) );
		} catch ( e ) {}

		window.dataLayer = window.dataLayer || [];
		window.dataLayer.push( {
			event: 'nili_consent',
			nili_consent: {
				analytics: !! answer.analytics,
				marketing: !! answer.marketing,
				initial: initial
			}
		} );
	}

	function signals( answer, update ) {
		var analytics = !! ( answer && answer.analytics );
		var marketing = !! ( answer && answer.marketing );

		if ( cfg.consentMode ) {
			try {
				if ( update && typeof window.gtag === 'function' ) {
					window.gtag( 'consent', 'update', {
						analytics_storage: analytics ? 'granted' : 'denied',
						ad_storage: marketing ? 'granted' : 'denied',
						ad_user_data: marketing ? 'granted' : 'denied',
						ad_personalization: marketing ? 'granted' : 'denied',
						personalization_storage: marketing ? 'granted' : 'denied'
					} );
				}

				if ( window.uetq && window.uetq.push ) {
					window.uetq.push( 'consent', 'update', { ad_storage: marketing ? 'granted' : 'denied' } );
				}

				if ( typeof window.clarity === 'function' ) {
					window.clarity( 'consentv2', {
						ad_Storage: marketing ? 'granted' : 'denied',
						analytics_Storage: analytics ? 'granted' : 'denied'
					} );
				}
			} catch ( e ) {}
		}

		if ( ! shareWithConsentApi( analytics, marketing ) && document.readyState !== 'complete' ) {
			window.addEventListener( 'load', function () {
				shareWithConsentApi( analytics, marketing );
			}, { once: true } );
		}
	}

	function shareWithConsentApi( analytics, marketing ) {
		if ( typeof window.wp_set_consent !== 'function' ) {
			return false;
		}

		try {
			window.wp_set_consent( 'functional', 'allow' );
			window.wp_set_consent( 'preferences', analytics ? 'allow' : 'deny' );
			window.wp_set_consent( 'statistics', analytics ? 'allow' : 'deny' );
			window.wp_set_consent( 'statistics-anonymous', analytics ? 'allow' : 'deny' );
			window.wp_set_consent( 'marketing', marketing ? 'allow' : 'deny' );
		} catch ( e ) {}

		return true;
	}

	function expire( name ) {
		var past = '=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/';
		var parts = location.hostname.split( '.' );

		document.cookie = name + past;

		for ( var i = 0; i < parts.length - 1; i++ ) {
			document.cookie = name + past + '; domain=.' + parts.slice( i ).join( '.' );
		}
	}

	function sweep( pattern ) {
		var match = new RegExp( '^' + pattern.replace( /[.+?^${}()|[\]\\\/]/g, '\\$&' ).replace( /\*/g, '.*' ) + '$' );

		document.cookie.split( '; ' ).forEach( function ( pair ) {
			var name = pair.split( '=' )[ 0 ];

			if ( match.test( name ) ) {
				expire( name );
			}
		} );

		[ 'localStorage', 'sessionStorage' ].forEach( function ( kind ) {
			try {
				var store = window[ kind ];

				Object.keys( store ).forEach( function ( key ) {
					if ( match.test( key ) ) {
						store.removeItem( key );
					}
				} );
			} catch ( e ) {}
		} );
	}

	function erase( answer ) {
		var lists = cfg.wipe || {};

		Object.keys( lists ).forEach( function ( category ) {
			Object.keys( lists[ category ] ).forEach( function ( service ) {
				if ( ! permitted( answer, category, service ) ) {
					lists[ category ][ service ].forEach( sweep );
				}
			} );
		} );
	}

	function lost( from, to ) {
		return ( cfg.names || [] ).some( function ( name ) {
			return from[ name ] && ! to[ name ];
		} ) || ( to.s || [] ).some( function ( service ) {
			return ( from.s || [] ).indexOf( service ) === -1;
		} );
	}

	function settle( before, after ) {
		var withdrew = !! before && lost( before, after ) && ran > 0;
		var gained = !! cfg.reload && lost( after, before || {} );

		if ( cfg.noReload || ! ( withdrew || gained ) ) {
			return;
		}

		window.setTimeout( function () {
			window.location.reload();
		}, 250 );
	}

	/**
	 * Send proof that this answer was given.
	 *
	 * A notice that keeps no record cannot answer the only question anyone
	 * actually asks, which is not "do you have a banner" but "show me that this
	 * visitor agreed, and to what".
	 *
	 * Fire and forget, with keepalive so it survives the visitor navigating away
	 * in the same moment they click. Nothing on the page waits for it, and a
	 * failure is silent on purpose, a shopper is not the right person to tell
	 * that a compliance record did not save.
	 */
	function record( answer, how ) {
		if ( ! cfg.logUrl ) {
			return;
		}

		try {
			fetch( cfg.logUrl, {
				method: 'POST',
				credentials: 'same-origin',
				keepalive: true,
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify( {
					answer: answer,
					id: answer.id,
					how: how,
					page_url: location.pathname
				} )
			} ).catch( function () {} );
		} catch ( e ) {}
	}

	/* ------------------------------------------------------------------
	 * --------------------------------------------------------------- */

	function zoneRegion() {
		var zone = '';

		try {
			zone = Intl.DateTimeFormat().resolvedOptions().timeZone || '';
		} catch ( e ) {
			return '';
		}

		if ( ! zone ) {
			return '';
		}

		// Atlantic covers the Azores, Madeira and the Canaries, which are EU.
		if ( zone.indexOf( 'Europe/' ) === 0 || zone.indexOf( 'Atlantic/' ) === 0 || EUROPEAN_ZONES.indexOf( zone ) !== -1 ) {
			return 'eu';
		}

		return US_ZONES.test( zone ) ? 'us' : 'other';
	}

	function countryRegion( code ) {
		if ( ! code ) {
			return '';
		}

		if ( ( cfg.regions || [] ).indexOf( code ) !== -1 ) {
			return 'eu';
		}

		return code === 'US' ? 'us' : 'other';
	}

	function modeFor( region ) {
		if ( region === 'us' && cfg.usOptOut ) {
			return 'optout';
		}

		if ( region === 'eu' || region === '' || ! cfg.onlyEurope ) {
			return 'optin';
		}

		return 'none';
	}

	function locate( done ) {
		var kept = null;
		var finished = false;

		if ( ! cfg.regionUrl || read() ) {
			done( zoneRegion() );
			return;
		}

		try {
			kept = window.sessionStorage.getItem( 'niliRegion' );
		} catch ( e ) {}

		if ( kept ) {
			done( countryRegion( kept === '-' ? '' : kept ) || zoneRegion() );
			return;
		}

		function finish( code, answered ) {
			if ( finished ) {
				return;
			}

			finished = true;

			if ( answered ) {
				try {
					window.sessionStorage.setItem( 'niliRegion', code || '-' );
				} catch ( e ) {}
			}

			done( countryRegion( code ) || zoneRegion() );
		}

		window.setTimeout( function () {
			finish( '', false );
		}, 1500 );

		try {
			fetch( cfg.regionUrl, {
				method: 'POST',
				credentials: 'omit',
				cache: 'no-store'
			} ).then( function ( response ) {
				return response.ok ? response.json() : null;
			} ).then( function ( data ) {
				finish( data && data.country ? data.country : '', !! data );
			} ).catch( function () {
				finish( '', false );
			} );
		} catch ( e ) {
			finish( '', false );
		}
	}

	/* ------------------------------------------------------------------
	 * Releasing what was held back
	 * --------------------------------------------------------------- */

	/**
	 * Run the third-party tags this visitor has agreed to.
	 *
	 * Consent_Blocker ships every recognised tracker inert, the same markup for
	 * everyone, because a cached page cannot carry one visitor's answer. This is
	 * the other half: the browser decides what may run, from the answer stored
	 * on this device.
	 *
	 * A script element already in the document will not execute by having its
	 * type corrected, the browser only runs a script when it is inserted. So
	 * each one is rebuilt and swapped in, which is what makes it run.
	 */
	function release() {
		var answer = current();

		if ( ! answer ) {
			return;
		}

		var held = document.querySelectorAll( 'script[data-nili-consent], iframe[data-nili-consent], img[data-nili-consent]' );
		var queue = [];

		Array.prototype.forEach.call( held, function ( node ) {
			var service = node.getAttribute( 'data-nili-consent' );

			if ( ! permitted( answer, node.getAttribute( 'data-nili-category' ), service ) ) {
				return;
			}

			ran++;

			if ( node.tagName === 'SCRIPT' ) {
				node.removeAttribute( 'data-nili-consent' );
				queue.push( node );
			} else {
				unhold( node );
			}
		} );

		advance( queue );
	}

	function unhold( node ) {
		var src = node.getAttribute( 'data-nili-src' );

		node.removeAttribute( 'data-nili-consent' );
		node.removeAttribute( 'data-nili-category' );
		node.removeAttribute( 'data-nili-src' );
		node.removeAttribute( 'srcdoc' );

		if ( src ) {
			node.src = src;
		}
	}

	function advance( queue ) {
		var node = queue.shift();

		if ( ! node ) {
			return;
		}

		var fresh = document.createElement( 'script' );

		Array.prototype.forEach.call( node.attributes, function ( attr ) {
			if ( attr.name.indexOf( 'data-nili-' ) === 0 || attr.name === 'type' ) {
				return;
			}

			fresh.setAttribute( attr.name, attr.value );
		} );

		fresh.type = node.getAttribute( 'data-nili-type' ) || 'application/javascript';

		if ( ! fresh.src ) {
			fresh.text = node.textContent;
			node.parentNode.replaceChild( fresh, node );
			advance( queue );
			return;
		}

		if ( node.hasAttribute( 'async' ) ) {
			node.parentNode.replaceChild( fresh, node );
			advance( queue );
			return;
		}

		var waited = false;
		var proceed = function () {
			if ( ! waited ) {
				waited = true;
				advance( queue );
			}
		};

		fresh.async = false;
		fresh.addEventListener( 'load', proceed );
		fresh.addEventListener( 'error', proceed );
		window.setTimeout( proceed, 4000 );

		// Replaced in place, so a script that expects to find itself in the
		// document, or expects what came before it to have run, still does.
		node.parentNode.replaceChild( fresh, node );
	}

	function everything( value ) {
		var answer = {};

		( cfg.categories || [] ).forEach( function ( category ) {
			answer[ category.name ] = value;
		} );

		return answer;
	}

	function armFrame( frame ) {
		var bind = function () {
			var doc = null;

			try {
				doc = frame.contentDocument;
			} catch ( e ) {}

			var load = doc && doc.querySelector( '[data-nili-load]' );
			var manage = doc && doc.querySelector( '[data-nili-open]' );

			if ( ! load || load.getAttribute( 'data-armed' ) ) {
				return;
			}

			load.setAttribute( 'data-armed', '1' );
			load.addEventListener( 'click', function () {
				ran++;
				unhold( frame );
				frame.focus();
			} );

			if ( manage ) {
				manage.addEventListener( 'click', function () {
					opener = frame;
					viaNotice = false;
					showPreferences();
				} );
			}
		};

		frame.addEventListener( 'load', bind );
		bind();
	}

	function armFrames() {
		Array.prototype.forEach.call( document.querySelectorAll( 'iframe[data-nili-consent]' ), armFrame );
	}

	/* ------------------------------------------------------------------
	 * Building
	 * --------------------------------------------------------------- */

	function el( tag, cls, text ) {
		var node = document.createElement( tag );

		if ( cls ) {
			node.className = cls;
		}

		if ( text ) {
			node.textContent = text;
		}

		return node;
	}

	function lift() {
		window.requestAnimationFrame( function () {
			var height = 0;

			if ( root && root.classList.contains( 'is-open' ) && ! root.classList.contains( 'is-prefs' ) ) {
				var style = window.getComputedStyle( root );
				var bottom = parseFloat( style.bottom );
				var view = window.innerHeight || document.documentElement.clientHeight || 0;

				if ( 'fixed' === style.position && ! isNaN( bottom ) && root.offsetHeight && root.offsetHeight < view / 2 ) {
					height = Math.round( root.offsetHeight + bottom + 8 );
				}
			}

			document.documentElement.style.setProperty( '--nili-notice-lift', height + 'px' );
		} );
	}

	window.addEventListener( 'resize', function () {
		if ( root ) {
			lift();
		}
	} );

	function whenStyled( callback ) {
		if ( styled ) {
			callback();
		} else {
			afterStyled.push( callback );
		}
	}

	function markStyled() {
		if ( styled ) {
			return;
		}

		styled = true;
		lift();

		afterStyled.splice( 0 ).forEach( function ( callback ) {
			callback();
		} );
	}

	function mount() {
		var host = document.querySelector( '[data-nili-consent-root]' );

		if ( ! host ) {
			host = el( 'div' );
			document.body.appendChild( host );
		}

		shadow = host.attachShadow ? host.attachShadow( { mode: 'open' } ) : host;

		if ( cfg.cssUrl ) {
			var link = document.createElement( 'link' );

			link.rel = 'stylesheet';
			link.href = cfg.cssUrl;
			link.addEventListener( 'load', markStyled );
			link.addEventListener( 'error', markStyled );
			window.setTimeout( markStyled, 2000 );
			shadow.appendChild( link );
		} else {
			styled = true;
		}

		var rtl = window.getComputedStyle( document.body ).direction === 'rtl';
		var look = 'nc--' + ( cfg.theme || 'dark' ) + ( rtl ? ' nc--rtl' : '' );

		root = el( 'div', 'nc nc--' + ( cfg.style || 'bar' ) + ' ' + look );

		tab = el( 'button', 'nc-tab ' + look + ( ( cfg.launcher === 'bottom-left' ) !== rtl ? ' nc-tab--end' : '' ) );
		tab.type = 'button';
		tab.hidden = true;
		tab.addEventListener( 'click', function () {
			opener = tab;
			viaNotice = false;
			showPreferences();
		} );

		if ( cfg.accent ) {
			root.style.setProperty( '--nc-accent', cfg.accent );
			tab.style.setProperty( '--nc-accent', cfg.accent );
		}

		shadow.appendChild( root );
		shadow.appendChild( tab );

		root.addEventListener( 'click', function ( event ) {
			if ( event.target === root && root.classList.contains( 'is-prefs' ) ) {
				closePreferences();
			}
		} );

		document.addEventListener( 'keydown', onKey );
		document.addEventListener( 'click', onLink );
	}

	function dialogOpen() {
		return root.classList.contains( 'is-open' ) && ( root.classList.contains( 'is-prefs' ) || cfg.style === 'modal' );
	}

	function focusedInside() {
		return shadow.activeElement || ( root.contains( document.activeElement ) ? document.activeElement : null );
	}

	function focusables() {
		var nodes = root.querySelectorAll( 'a[href], button, input, summary' );

		return Array.prototype.filter.call( nodes, function ( node ) {
			return ! node.disabled && node.getClientRects().length > 0;
		} );
	}

	function onKey( event ) {
		if ( ! root || ! root.classList.contains( 'is-open' ) ) {
			return;
		}

		if ( event.key === 'Escape' && root.classList.contains( 'is-prefs' ) ) {
			event.preventDefault();
			closePreferences();
			return;
		}

		if ( event.key !== 'Tab' || ! dialogOpen() ) {
			return;
		}

		var nodes = focusables();

		if ( ! nodes.length ) {
			return;
		}

		var first = nodes[0];
		var last = nodes[ nodes.length - 1 ];
		var active = focusedInside();

		if ( ! active || nodes.indexOf( active ) === -1 ) {
			event.preventDefault();
			first.focus();
		} else if ( event.shiftKey && active === first ) {
			event.preventDefault();
			last.focus();
		} else if ( ! event.shiftKey && active === last ) {
			event.preventDefault();
			first.focus();
		}
	}

	function onLink( event ) {
		var target = event.target && event.target.closest ? event.target.closest( 'a, button, .nili-cookie-settings' ) : null;

		if ( ! target ) {
			return;
		}

		var href = target.getAttribute( 'href' ) || '';
		var listed = target.classList.contains( 'nili-cookie-settings' ) || !! target.closest( '.nili-cookie-settings' );

		if ( ! listed && ! target.hasAttribute( 'data-nili-consent-open' ) && href.indexOf( '#' + cfg.anchor ) === -1 ) {
			return;
		}

		event.preventDefault();
		opener = target;
		viaNotice = false;
		showPreferences();
	}

	function activeOutside() {
		var active = document.activeElement;

		return active && active !== document.body && active !== document.documentElement ? active : null;
	}

	function giveFocusBack() {
		var target = opener;

		opener = null;

		if ( target && target.isConnected && target.focus ) {
			target.focus( { preventScroll: true } );
		} else if ( tab && ! tab.hidden ) {
			tab.focus( { preventScroll: true } );
		}
	}

	function showTab() {
		if ( cfg.forceOpen ) {
			return;
		}

		var optOut = mode === 'optout';

		tab.hidden = ! ( optOut || ( cfg.reopen && ( mode !== 'none' || read() ) ) );
		tab.classList.toggle( 'nc-tab--text', optOut );
		tab.setAttribute( 'aria-label', optOut ? S.doNotSell : S.reopen );
		tab.innerHTML = optOut
			? ''
			: '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="M12 3a9 9 0 1 0 9 9 4 4 0 0 1-5-5 4 4 0 0 1-4-4z"/><path d="M8.5 12.5h.01M12 16h.01M15.5 13.5h.01M9.5 8h.01"/></svg>';

		if ( optOut ) {
			tab.textContent = S.doNotSell;
		}
	}

	function relabelLinks() {
		if ( mode !== 'optout' ) {
			return;
		}

		Array.prototype.forEach.call( document.querySelectorAll( '[data-nili-consent-label="auto"]' ), function ( link ) {
			link.textContent = S.doNotSell;
		} );
	}

	/* ------------------------------------------------------------------
	 * The notice
	 * --------------------------------------------------------------- */

	function policyNode( text, cls ) {
		if ( ! cfg.policyUrl ) {
			return document.createTextNode( text );
		}

		var a = el( 'a', cls, text );

		a.href = cfg.policyUrl;
		a.rel = 'nofollow';

		return a;
	}

	function fillMessage( node ) {
		var message = cfg.message || '';
		var parts = message.split( '{policy}' );

		parts.forEach( function ( part, index ) {
			if ( index > 0 ) {
				node.appendChild( policyNode( S.policy || '', 'nc__link' ) );
			}

			if ( part ) {
				node.appendChild( document.createTextNode( part ) );
			}
		} );

		if ( parts.length === 1 && cfg.policyUrl ) {
			node.appendChild( document.createTextNode( ' ' ) );
			node.appendChild( policyNode( S.policyLink || '', 'nc__link' ) );
		}
	}

	function showNotice( focusGear ) {
		var modal = cfg.style === 'modal';
		var first = ! root.classList.contains( 'is-open' );

		if ( first ) {
			opener = activeOutside();
		}

		root.innerHTML = '';
		root.classList.remove( 'is-prefs' );
		root.setAttribute( 'role', modal ? 'dialog' : 'region' );
		root.setAttribute( 'aria-label', S.notice || '' );
		root.removeAttribute( 'aria-labelledby' );

		if ( modal ) {
			root.setAttribute( 'aria-modal', 'true' );
		} else {
			root.removeAttribute( 'aria-modal' );
		}

		tab.hidden = true;

		var box = el( 'div', 'nc__box' );
		var text = el( 'p', 'nc__text' );

		box.tabIndex = -1;
		fillMessage( text );
		box.appendChild( text );

		var actions = el( 'div', 'nc__actions' );
		var gear = null;

		// The gear opens the detail. Kept as an icon so the bar stays one line,
		// which is the whole point of the slim style.
		if ( ( cfg.categories || [] ).length ) {
			gear = el( 'button', 'nc__icon' );
			gear.type = 'button';
			gear.setAttribute( 'aria-label', S.manage || 'Manage preferences' );
			gear.innerHTML = '<svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.6 1.6 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.6 1.6 0 0 0-1.8-.3 1.6 1.6 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1A1.6 1.6 0 0 0 9 19.4a1.6 1.6 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.6 1.6 0 0 0 .3-1.8 1.6 1.6 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1A1.6 1.6 0 0 0 4.6 9a1.6 1.6 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.6 1.6 0 0 0 1.8.3H9a1.6 1.6 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.6 1.6 0 0 0 1 1.5 1.6 1.6 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.6 1.6 0 0 0-.3 1.8V9a1.6 1.6 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.6 1.6 0 0 0-1.5 1z"/></svg>';
			gear.addEventListener( 'click', function () {
				viaNotice = true;
				showPreferences();
			} );
			actions.appendChild( gear );
		}

		/*
		 * Reject sits beside Accept at the same weight. Burying it behind the gear is
		 * the pattern regulators have spent years objecting to.
		 */
		if ( cfg.showReject ) {
			var reject = el( 'button', 'nc__btn nc__btn--primary', S.reject || 'Reject' );
			reject.type = 'button';
			reject.addEventListener( 'click', function () {
				write( everything( false ), 'reject' );
				dismiss();
			} );
			actions.appendChild( reject );
		}

		var accept = el( 'button', 'nc__btn nc__btn--primary', S.accept || 'Accept' );
		accept.type = 'button';
		accept.addEventListener( 'click', function () {
			write( everything( true ), 'accept' );
			dismiss();
		} );
		actions.appendChild( accept );

		box.appendChild( actions );
		root.appendChild( box );
		root.classList.add( 'is-open' );
		lift();
		window.setTimeout( lift, 600 );

		if ( cfg.forceOpen ) {
			return;
		}

		if ( focusGear === true && gear ) {
			gear.focus( { preventScroll: true } );
		} else {
			( modal ? accept : box ).focus( { preventScroll: true } );
		}
	}

	/* ------------------------------------------------------------------
	 * The detail
	 * --------------------------------------------------------------- */

	function closePreferences() {
		if ( viaNotice || ! current() ) {
			viaNotice = false;
			showNotice( true );
			return;
		}

		dismiss();
	}

	function showPreferences() {
		if ( ! opener && ! viaNotice ) {
			opener = activeOutside();
		}

		root.innerHTML = '';
		root.classList.add( 'is-prefs', 'is-open' );
		root.setAttribute( 'role', 'dialog' );
		root.setAttribute( 'aria-modal', 'true' );
		root.setAttribute( 'aria-labelledby', 'nc-title' );
		root.removeAttribute( 'aria-label' );
		tab.hidden = true;
		lift();

		var panel = el( 'div', 'nc__panel' );
		var head = el( 'div', 'nc__head' );
		var title = el( 'h2', 'nc__title', S.title || 'Manage Consent Preferences' );

		title.id = 'nc-title';
		title.tabIndex = -1;
		head.appendChild( title );

		var close = el( 'button', 'nc__close' );
		close.type = 'button';
		close.setAttribute( 'aria-label', S.close || 'Close' );
		close.innerHTML = '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>';
		close.addEventListener( 'click', closePreferences );
		head.appendChild( close );
		panel.appendChild( head );

		if ( signalled() && ! ( read() && read().g ) ) {
			panel.appendChild( el( 'p', 'nc__note nc__note--lead', S.gpcNote || '' ) );
		} else if ( mode === 'optout' ) {
			panel.appendChild( el( 'p', 'nc__note nc__note--lead', S.optOutNote || '' ) );
		}

		// Stated rather than offered: a checkbox that cannot be unticked is not
		// a choice, and pretending otherwise wastes the visitor's attention.
		var essential = el( 'div', 'nc__row nc__row--fixed' );
		var essentialHead = el( 'div', 'nc__rowhead' );
		essentialHead.appendChild( el( 'strong', '', S.essentials || 'Essentials' ) );
		essentialHead.appendChild( el( 'span', 'nc__always', S.always || 'Always active' ) );
		essential.appendChild( essentialHead );
		essential.appendChild( el( 'p', 'nc__note', S.essential || '' ) );

		/*
		 * Essential gets the same detail as everything else. It cannot be switched
		 * off, which is why it has to be listed. Nili's own storage is declared
		 * here rather than exempted.
		 */
		services( essential, 'essential', {}, [] );
		panel.appendChild( essential );

		var stored = read();
		var shown = stored || ( mode === 'optout' && ! signalled() ? { analytics: true, marketing: false } : {} );
		var boxes = {};
		var single = {};

		( cfg.categories || [] ).forEach( function ( category ) {
			var row = el( 'div', 'nc__row' );
			var label = el( 'label', 'nc__rowhead' );

			var input = document.createElement( 'input' );
			input.type = 'checkbox';
			// An answer already given always wins. Only a visitor who has never
			// answered gets the configured starting position.
			input.checked = Object.prototype.hasOwnProperty.call( shown, category.name )
				? !! shown[ category.name ]
				: !! cfg.defaultOn;
			boxes[ category.name ] = input;

			label.appendChild( input );
			label.appendChild( el( 'strong', '', category.label ) );
			row.appendChild( label );
			row.appendChild( el( 'p', 'nc__note', category.note ) );

			var own = {};

			services( row, category.name, own, shown.s || [] );

			var sync = function () {
				Object.keys( own ).forEach( function ( id ) {
					own[ id ].disabled = ! input.checked;
				} );
			};

			Object.keys( own ).forEach( function ( id ) {
				single[ id ] = own[ id ];
			} );

			input.addEventListener( 'change', sync );
			sync();
			panel.appendChild( row );
		} );

		var actions = el( 'div', 'nc__actions nc__actions--prefs' );

		var rejectAll = el( 'button', 'nc__btn nc__btn--primary', S.rejectAll || 'Reject all' );
		rejectAll.type = 'button';
		rejectAll.addEventListener( 'click', function () {
			write( everything( false ), 'reject' );
			dismiss();
		} );

		var acceptAll = el( 'button', 'nc__btn nc__btn--primary', S.acceptAll || 'Accept all' );
		acceptAll.type = 'button';
		acceptAll.addEventListener( 'click', function () {
			write( everything( true ), 'accept' );
			dismiss();
		} );

		var save = el( 'button', 'nc__btn nc__btn--primary', S.save || 'Save' );
		save.type = 'button';
		save.addEventListener( 'click', function () {
			var answer = {};
			var off = [];

			Object.keys( boxes ).forEach( function ( name ) {
				answer[ name ] = boxes[ name ].checked;
			} );

			Object.keys( single ).forEach( function ( id ) {
				if ( ! single[ id ].disabled && ! single[ id ].checked ) {
					off.push( id );
				}
			} );

			if ( off.length ) {
				answer.s = off;
			}

			write( answer, mode === 'optout' && ! answer.marketing ? 'opt_out' : 'custom' );
			dismiss();
		} );

		actions.appendChild( rejectAll );
		actions.appendChild( acceptAll );
		actions.appendChild( save );
		panel.appendChild( actions );
		root.appendChild( panel );

		if ( ! cfg.forceOpen || viaNotice ) {
			title.focus( { preventScroll: true } );
		}
	}


	/**
	 * List what a category actually covers, service by service.
	 *
	 * A category name is not informed consent. Someone deciding whether to allow
	 * "Analytics" is entitled to know that means Google Analytics, that it sets
	 * _ga for two years, and what that is for, and being told is the difference
	 * between a notice that satisfies the law and one that merely looks like it.
	 *
	 * Folded away by default. Most visitors want the two buttons; the ones who
	 * want the detail want all of it, and putting a cookie table in front of
	 * everyone would bury the choice itself.
	 */
	function services( row, category, boxes, off ) {
		var list = ( cfg.services && cfg.services[ category ] ) || [];

		if ( ! list.length ) {
			return;
		}

		var wrap = document.createElement( 'details' );
		wrap.className = 'nc__detail';

		var summary = document.createElement( 'summary' );
		summary.textContent = ( S.details || 'Details' ) + ' (' + list.length + ')';
		wrap.appendChild( summary );

		list.forEach( function ( service ) {
			var item = el( 'div', 'nc__service' );

			var head = el( 'div', 'nc__servicehead' );
			var label = el( 'label', 'nc__servicename' );

			if ( cfg.blocking && category !== 'essential' ) {
				var box = document.createElement( 'input' );

				box.type = 'checkbox';
				box.checked = off.indexOf( service.id ) === -1;
				box.setAttribute( 'aria-label', ( S.allowOne || 'Allow %s' ).replace( '%s', service.name ) );
				boxes[ service.id ] = box;
				label.appendChild( box );
			}

			label.appendChild( el( 'strong', '', service.name ) );
			head.appendChild( label );

			if ( service.url ) {
				var link = el( 'a', 'nc__link', service.provider || '' );
				link.href = service.url;
				link.target = '_blank';
				link.rel = 'noopener nofollow';
				head.appendChild( link );
			} else if ( service.provider ) {
				head.appendChild( el( 'span', 'nc__provider', service.provider ) );
			}

			item.appendChild( head );

			if ( service.about ) {
				item.appendChild( el( 'p', 'nc__note', service.about ) );
			}

			if ( ! service.cookies.length ) {
				item.appendChild( el( 'p', 'nc__note', S.nothing || '' ) );
				wrap.appendChild( item );
				return;
			}

			var table = el( 'table', 'nc__table' );
			var thead = document.createElement( 'thead' );
			var hrow = document.createElement( 'tr' );

			[ S.colName || 'Name', S.colPurpose || 'Purpose', S.colKeeps || 'Kept for' ].forEach( function ( h ) {
				var th = document.createElement( 'th' );
				th.textContent = h;
				hrow.appendChild( th );
			} );

			thead.appendChild( hrow );
			table.appendChild( thead );

			var tbody = document.createElement( 'tbody' );

			service.cookies.forEach( function ( cookie ) {
				var tr = document.createElement( 'tr' );

				var name = document.createElement( 'td' );
				name.appendChild( el( 'code', '', cookie.name ) );
				// Cookies and browser storage are different things, and lumping
				// them together as "cookies" is the small dishonesty this whole
				// panel exists to avoid.
				name.appendChild( el( 'span', 'nc__kind', cookie.kind ) );
				tr.appendChild( name );

				var purpose = document.createElement( 'td' );
				purpose.textContent = cookie.purpose;
				tr.appendChild( purpose );

				var keeps = document.createElement( 'td' );
				keeps.textContent = cookie.duration;
				tr.appendChild( keeps );

				tbody.appendChild( tr );
			} );

			table.appendChild( tbody );
			item.appendChild( table );
			wrap.appendChild( item );
		} );

		row.appendChild( wrap );
	}

	function dismiss() {
		// `is-prefs` is what paints the full-screen dim and the blur, and it is
		// set independently of `is-open`, so removing only `is-open` left the
		// whole page dimmed and unclickable after Save. Both come off together.
		root.classList.remove( 'is-open', 'is-prefs' );
		lift();
		showTab();
		giveFocusBack();
		viaNotice = false;
		window.setTimeout( function () {
			root.innerHTML = '';

			// In a preview the notice comes straight back, so the owner can try
			// the other buttons without reloading the whole shop each time.
			if ( cfg.forceOpen ) {
				showNotice();
			}
		}, 220 );
	}

	/* ------------------------------------------------------------------
	 * Public surface
	 * --------------------------------------------------------------- */

	/**
	 * Reading and changing consent from anywhere on the page.
	 *
	 */
	window.niliConsentApi = {
		get: function () {
			return current() || everything( false );
		},
		allows: function ( category ) {
			return !! ( current() || {} )[ category ];
		},
		open: function () {
			opener = null;
			viaNotice = false;
			showPreferences();
		},
		release: release
	};

	function begin() {
		var stored = read();
		var given = current();

		window.wp_consent_type = mode === 'optin' ? 'optin' : 'optout';

		try {
			document.dispatchEvent( new CustomEvent( 'wp_consent_type_defined' ) );
		} catch ( e ) {}

		relabelLinks();

		// A returning visitor answered on an earlier page load, so what they
		// agreed to has to be let through again on this one.
		if ( given ) {
			announce( given, ! stored || ( signalled() && ! stored.g ), true );
			erase( given );
		}

		release();

		// an empty page cannot tell whether it is broken or already dealt with.
		whenStyled( function () {
			if ( cfg.forceOpen || ! given ) {
				showNotice();
			} else {
				showTab();
			}

			if ( location.hash === '#' + cfg.anchor ) {
				viaNotice = ! given;
				showPreferences();
			}
		} );
	}

	function boot() {
		if ( ! document.body ) {
			window.setTimeout( boot, 50 );
			return;
		}

		mount();
		armFrames();

		if ( cfg.forceOpen ) {
			begin();
			return;
		}

		locate( function ( region ) {
			mode = modeFor( region );
			begin();
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
} )();
