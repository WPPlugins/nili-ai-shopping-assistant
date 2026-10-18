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
			return parsed && parsed.v === cfg.version ? parsed : null;
		} catch ( e ) {
			return null;
		}
	}

	function write( answer ) {
		answer.v = cfg.version;
		answer.t = Math.floor( Date.now() / 1000 );

		/*
		 * A preview must not record anything: the owner is trying the buttons, not
		 * answering for their shoppers, and an accept stored here would switch
		 * their own tracking on.
		 */
		if ( cfg.forceOpen ) {
			return;
		}

		var expires = new Date( Date.now() + ( cfg.days || 180 ) * 86400000 ).toUTCString();

		document.cookie = cfg.cookie + '=' + encodeURIComponent( JSON.stringify( answer ) ) +
			'; expires=' + expires +
			'; path=/; SameSite=Lax' +
			( location.protocol === 'https:' ? '; Secure' : '' );

		// Anything waiting on a category can act the moment it is granted,
		// without a reload. See Consent::allows() for the PHP side.
		try {
			window.dispatchEvent( new CustomEvent( 'nili_consent', { detail: answer } ) );
		} catch ( e ) {}

		signals( answer, true );
		release();
		record( answer );
	}

	function signals( answer, changed ) {
		var analytics = !! ( answer && answer.analytics );
		var marketing = !! ( answer && answer.marketing );

		if ( changed && cfg.consentMode && typeof window.gtag === 'function' ) {
			try {
				window.gtag( 'consent', 'update', {
					analytics_storage: analytics ? 'granted' : 'denied',
					ad_storage: marketing ? 'granted' : 'denied',
					ad_user_data: marketing ? 'granted' : 'denied',
					ad_personalization: marketing ? 'granted' : 'denied'
				} );
			} catch ( e ) {}
		}

		if ( typeof window.wp_set_consent === 'function' ) {
			try {
				window.wp_set_consent( 'functional', 'allow' );
				window.wp_set_consent( 'preferences', analytics ? 'allow' : 'deny' );
				window.wp_set_consent( 'statistics', analytics ? 'allow' : 'deny' );
				window.wp_set_consent( 'statistics-anonymous', analytics ? 'allow' : 'deny' );
				window.wp_set_consent( 'marketing', marketing ? 'allow' : 'deny' );
			} catch ( e ) {}
		}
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
	function record( answer ) {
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
					page_url: location.href
				} )
			} ).catch( function () {} );
		} catch ( e ) {}
	}

	/**
	 * Whether this visitor is somewhere the notice is required.
	 *
	 * Decided from the browser's time zone rather than an IP lookup. A cached
	 * page cannot carry a per-visitor decision, so anything server-side would be
	 * frozen at whatever the first visitor was; and a time zone needs no lookup
	 * service, no third party, and no address.
	 *
	 * It is less precise than geolocation and the failure is deliberate: anyone
	 * whose region cannot be read is shown the notice. Showing it to someone who
	 * did not need it is a mild annoyance, and hiding it from someone who did is
	 * the thing that gets a shop fined.
	 */
	function inScope() {
		if ( ! cfg.onlyEurope ) {
			return true;
		}

		var zone = '';

		try {
			zone = Intl.DateTimeFormat().resolvedOptions().timeZone || '';
		} catch ( e ) {
			return true;
		}

		if ( ! zone ) {
			return true;
		}

		// Atlantic covers the Azores, Madeira and the Canaries, which are EU.
		return zone.indexOf( 'Europe/' ) === 0 || zone.indexOf( 'Atlantic/' ) === 0;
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
		var answer = read();

		if ( ! answer ) {
			return;
		}

		var held = document.querySelectorAll( 'script[data-nili-consent], iframe[data-nili-consent]' );

		Array.prototype.forEach.call( held, function ( node ) {
			var category = node.getAttribute( 'data-nili-category' );

			if ( ! answer[ category ] ) {
				return;
			}

			if ( node.tagName === 'IFRAME' ) {
				var src = node.getAttribute( 'data-nili-src' );

				if ( src ) {
					node.removeAttribute( 'data-nili-consent' );
					node.removeAttribute( 'data-nili-src' );
					node.src = src;
				}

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
			}

			// Replaced in place, so a script that expects to find itself in the
			// document, or expects what came before it to have run, still does.
			node.parentNode.replaceChild( fresh, node );
		} );
	}

	function everything( value ) {
		var answer = {};

		( cfg.categories || [] ).forEach( function ( category ) {
			answer[ category.name ] = value;
		} );

		return answer;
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

	function mount() {
		var host = document.querySelector( '[data-nili-consent-root]' );

		if ( ! host ) {
			host = el( 'div' );
			document.body.appendChild( host );
		}

		shadow = host.attachShadow ? host.attachShadow( { mode: 'open' } ) : host;

		var link = document.createElement( 'link' );
		link.rel = 'stylesheet';
		link.href = cfg.cssUrl || '';

		// The stylesheet is enqueued normally as well, so a shadow root that
		// cannot reach it still inherits nothing catastrophic, but inside the
		// root it has to be linked explicitly.
		if ( cfg.cssUrl ) {
			link.addEventListener( 'load', lift );
			shadow.appendChild( link );
		}

		root = el( 'div', 'nc nc--' + ( cfg.style || 'bar' ) + ' nc--' + ( cfg.theme || 'dark' ) );

		if ( cfg.accent ) {
			root.style.setProperty( '--nc-accent', cfg.accent );
		}

		shadow.appendChild( root );
	}

	/* ------------------------------------------------------------------
	 * The notice
	 * --------------------------------------------------------------- */

	function showNotice() {
		root.innerHTML = '';
		root.classList.remove( 'is-prefs' );

		var box = el( 'div', 'nc__box' );
		var text = el( 'p', 'nc__text' );

		text.appendChild( document.createTextNode( ( cfg.message || '' ) + ' ' ) );

		if ( cfg.policyUrl ) {
			var a = el( 'a', 'nc__link', S.policy || 'cookie policy' );
			a.href = cfg.policyUrl;
			a.rel = 'nofollow';
			text.appendChild( a );
		} else {
			text.appendChild( document.createTextNode( S.policy || '' ) );
		}

		box.appendChild( text );

		var actions = el( 'div', 'nc__actions' );

		// The gear opens the detail. Kept as an icon so the bar stays one line,
		// which is the whole point of the slim style.
		if ( ( cfg.categories || [] ).length ) {
			var gear = el( 'button', 'nc__icon' );
			gear.type = 'button';
			gear.setAttribute( 'aria-label', S.manage || 'Manage preferences' );
			gear.innerHTML = '<svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="1.7"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.6 1.6 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.6 1.6 0 0 0-1.8-.3 1.6 1.6 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1A1.6 1.6 0 0 0 9 19.4a1.6 1.6 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.6 1.6 0 0 0 .3-1.8 1.6 1.6 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1A1.6 1.6 0 0 0 4.6 9a1.6 1.6 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.6 1.6 0 0 0 1.8.3H9a1.6 1.6 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.6 1.6 0 0 0 1 1.5 1.6 1.6 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.6 1.6 0 0 0-.3 1.8V9a1.6 1.6 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.6 1.6 0 0 0-1.5 1z"/></svg>';
			gear.addEventListener( 'click', showPreferences );
			actions.appendChild( gear );
		}

		/*
		 * Reject sits beside Accept at the same weight. Burying it behind the gear is
		 * the pattern regulators have spent years objecting to.
		 */
		if ( cfg.showReject ) {
			var reject = el( 'button', 'nc__btn nc__btn--quiet', S.reject || 'Reject' );
			reject.type = 'button';
			reject.addEventListener( 'click', function () {
				write( everything( false ) );
				dismiss();
			} );
			actions.appendChild( reject );
		}

		var accept = el( 'button', 'nc__btn nc__btn--primary', S.accept || 'Accept' );
		accept.type = 'button';
		accept.addEventListener( 'click', function () {
			write( everything( true ) );
			dismiss();
		} );
		actions.appendChild( accept );

		box.appendChild( actions );
		root.appendChild( box );
		root.classList.add( 'is-open' );
		lift();
		window.setTimeout( lift, 600 );
	}

	/* ------------------------------------------------------------------
	 * The detail
	 * --------------------------------------------------------------- */

	function showPreferences() {
		root.innerHTML = '';
		root.classList.add( 'is-prefs', 'is-open' );
		lift();

		var panel = el( 'div', 'nc__panel' );
		var head = el( 'div', 'nc__head' );

		head.appendChild( el( 'h2', 'nc__title', S.title || 'Manage Consent Preferences' ) );

		var close = el( 'button', 'nc__close' );
		close.type = 'button';
		close.setAttribute( 'aria-label', S.close || 'Close' );
		close.innerHTML = '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M6 6l12 12M18 6L6 18"/></svg>';
		close.addEventListener( 'click', function () {
			// Closing without choosing is not consent, so nothing is written and
			// the notice comes back.
			showNotice();
		} );
		head.appendChild( close );
		panel.appendChild( head );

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
		services( essential, 'essential' );
		panel.appendChild( essential );

		var current = read() || {};
		var boxes = {};

		( cfg.categories || [] ).forEach( function ( category ) {
			var row = el( 'div', 'nc__row' );
			var label = el( 'label', 'nc__rowhead' );

			var input = document.createElement( 'input' );
			input.type = 'checkbox';
			// An answer already given always wins. Only a visitor who has never
			// answered gets the configured starting position.
			input.checked = Object.prototype.hasOwnProperty.call( current, category.name )
				? !! current[ category.name ]
				: !! cfg.defaultOn;
			boxes[ category.name ] = input;

			label.appendChild( input );
			label.appendChild( el( 'strong', '', category.label ) );
			row.appendChild( label );
			row.appendChild( el( 'p', 'nc__note', category.note ) );

			services( row, category.name );
			panel.appendChild( row );
		} );

		var actions = el( 'div', 'nc__actions nc__actions--prefs' );
		var save = el( 'button', 'nc__btn nc__btn--primary', S.save || 'Save' );
		save.type = 'button';
		save.addEventListener( 'click', function () {
			var answer = {};

			Object.keys( boxes ).forEach( function ( name ) {
				answer[ name ] = boxes[ name ].checked;
			} );

			write( answer );
			dismiss();
		} );

		actions.appendChild( save );
		panel.appendChild( actions );
		root.appendChild( panel );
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
	function services( row, category ) {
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
			head.appendChild( el( 'strong', '', service.name ) );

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
	 * A shop that wants a "cookie settings" link in its footer points it at
	 * niliConsentApi.open(), and anything conditional checks allows().
	 */
	window.niliConsentApi = {
		get: function () {
			return read() || everything( false );
		},
		allows: function ( category ) {
			var answer = read();

			return !! ( answer && answer[ category ] );
		},
		open: showPreferences,
		release: release
	};

	function boot() {
		if ( ! document.body ) {
			window.setTimeout( boot, 50 );
			return;
		}

		mount();

		// A returning visitor answered on an earlier page load, so what they
		// agreed to has to be let through again on this one.
		if ( read() ) {
			signals( read(), false );
		}

		release();

		// Someone who has already answered is not asked again; they can reopen it
		// through the API. A preview always shows it, because an owner looking at
		// an empty page cannot tell whether it is broken or already dealt with.
		if ( cfg.forceOpen || ( ! read() && inScope() ) ) {
			showNotice();
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
} )();
