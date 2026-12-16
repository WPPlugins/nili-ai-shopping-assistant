/**
 * Nili chat widget.
 *
 * Renders into a shadow root so neither the host theme nor this file can reach
 * into the other. No dependencies, no build step.
 */
( function () {
	'use strict';

	var cfg = window.niliConfig;
	if ( ! cfg || ! cfg.restUrl ) {
		return;
	}

	var S = cfg.strings || {};

	/* Skins with no visible close button, where clicking the page must dismiss. */
	var CHROMELESS = { halo: true, quiet: true };

	/*
	 * Skins with a middle state between shut and open: the bar stays where it is
	 * and gains question chips, and the transcript arrives only once there is one.
	 */
	var PRIMES = cfg.skin === 'quiet' && cfg.launcherStyle === 'bar';

	var STORAGE_SESSION = 'niliSession';
	var STORAGE_LOG = 'niliTranscript';
	var SAVED_TURNS = 30;
	var STORAGE_CONSENT = 'niliConsent';

	/* ---------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------ */

	function el( tag, cls, text ) {
		var node = document.createElement( tag );
		if ( cls ) {
			node.className = cls;
		}
		if ( text != null ) {
			node.textContent = text;
		}
		return node;
	}

	/**
	 * The "Powered by" badge.
	 *
	 * Built in one place because it appears twice: in the footer for most skins,
	 * and up in the header for Quiet, which puts its small print along the top.
	 * Quiet used to draw it with content: attr(data-badge) on a pseudo-element,
	 * which looks identical and can never be a link, so the one piece of
	 * branding Nili gets on someone else's shop went nowhere.
	 *
	 * Only the mark is the link. "Powered by" is a preposition, not a
	 * destination, and underlining it on hover would make the whole phrase look
	 * like an advert rather than a signature.
	 */
	function badgeNode( cfg, S ) {
		var wrap = el( 'span', 'np-badge' );

		wrap.appendChild( document.createTextNode( ( S.poweredByLead || 'Powered by' ) + '\u00a0' ) );

		var link = el( 'a', 'np-badge__link' );
		link.href = cfg.badgeUrl || 'https://nili.chat/';
		link.target = '_blank';
		link.rel = 'noopener noreferrer nofollow';
		link.setAttribute( 'aria-label', S.poweredBy || 'Nili' );

		if ( cfg.badgeMark ) {
			var mark = document.createElement( 'img' );
			mark.className = 'np-badge__mark';
			mark.src = cfg.badgeMark;
			mark.alt = 'Nili';
			mark.setAttribute( 'width', '32' );
			mark.setAttribute( 'height', '20' );
			link.appendChild( mark );
		} else {
			// No asset URL, so the word still has to reach the shopper.
			link.textContent = 'Nili';
		}

		wrap.appendChild( link );

		return wrap;
	}

	function escapeHtml( value ) {
		return String( value ).replace( /[&<>"']/g, function ( ch ) {
			return {
				'&': '&amp;',
				'<': '&lt;',
				'>': '&gt;',
				'"': '&quot;',
				"'": '&#39;'
			}[ ch ];
		} );
	}

	/**
	 * Accept only http(s). Blocks javascript:, data: and protocol-relative
	 * URLs, any of which could otherwise arrive inside model output.
	 */
	function safeUrl( raw ) {
		var value = String( raw )
			.replace( /&amp;/g, '&' )
			.replace( /&quot;/g, '"' )
			.replace( /&#39;/g, "'" )
			.trim();

		if ( ! value || value.indexOf( '//' ) === 0 ) {
			return '';
		}

		try {
			var url = new URL( value, window.location.href );
			if ( url.protocol === 'http:' || url.protocol === 'https:' ) {
				return url.href;
			}
		} catch ( e ) {}

		return '';
	}

	function ownUrl( raw ) {
		var value = safeUrl( raw || '' );

		if ( ! value ) {
			return '';
		}

		try {
			return new URL( value ).host === window.location.host ? value : '';
		} catch ( e ) {
			return '';
		}
	}

	function refreshShopBasket() {
		var $ = window.jQuery;

		if ( typeof $ === 'function' && window.wc_cart_fragments_params ) {
			try {
				$( document.body ).trigger( 'wc_fragment_refresh' );
			} catch ( e ) {}
		}

		var data = window.wp && window.wp.data;

		if ( ! data || typeof data.select !== 'function' || typeof data.dispatch !== 'function' ) {
			return;
		}

		try {
			if ( ! data.select( 'wc/store/cart' ) ) {
				return;
			}

			var cart = data.dispatch( 'wc/store/cart' );

			if ( cart && typeof cart.invalidateResolutionForStore === 'function' ) {
				cart.invalidateResolutionForStore();
			}

			document.body.dispatchEvent( new CustomEvent( 'wc-blocks_added_to_cart', { bubbles: true } ) );
		} catch ( e ) {}
	}

	/**
	 * Emit an analytics event the host page can pick up.
	 *
	 * Pushes to the GTM/GA4 dataLayer when present and fires a DOM event, so a
	 * store can measure the assistant in its own analytics without a key here.
	 */
	function track( name, data ) {
		try {
			var payload = { event: 'nili_' + name };
			if ( data ) {
				for ( var k in data ) {
					if ( Object.prototype.hasOwnProperty.call( data, k ) ) {
						payload[ k ] = data[ k ];
					}
				}
			}
			window.dataLayer = window.dataLayer || [];
			window.dataLayer.push( payload );
			document.dispatchEvent( new CustomEvent( 'nili:' + name, { detail: data || {} } ) );
		} catch ( e ) {}
	}

	var reachSent = {};

	function reach( kind ) {
		if ( ! cfg.reach || reachSent[ kind ] || ! window.navigator || ! navigator.sendBeacon ) {
			return;
		}
		reachSent[ kind ] = true;
		try {
			navigator.sendBeacon( cfg.restUrl + '/seen', new Blob( [ JSON.stringify( { k: kind } ) ], { type: 'application/json' } ) );
		} catch ( e ) {}
	}

	/**
	 * A very small markdown subset: links, images, emphasis and lists.
	 * Input is escaped first and only these constructs are reintroduced.
	 */
	function renderMarkdown( text, streaming ) {
		var source = String( text ).replace( /【[^】]*】/g, '' );

		if ( streaming ) {
			// Hide a link or image that is still arriving, so the raw syntax
			// does not flash on screen mid-token.
			source = source.replace( /!?\[[^\]]*$/, '' ).replace( /!?\[[^\]]*\]\([^)]*$/, '' );
		}

		source = source.replace( /([:：])[ \t]+([-*]|\d+\.)[ \t]+(?=\S[^\n]*\n[ \t]*(?:[-*]|\d+\.)[ \t])/g, '$1\n$2 ' );

		var blocks = source.split( /\n{2,}/ );
		var html = '';
		var marker = /^\s*(?:[-*]|\d+\.)\s+/;

		var runHtml = function ( lines, kind ) {
			if ( ! lines.length ) {
				return '';
			}

			if ( 'list' !== kind ) {
				return '<p>' + inline( escapeHtml( lines.join( '\n' ) ).replace( /\n/g, '<br>' ) ).replace( /(?:\s*<br>)+\s*$/, '' ) + '</p>';
			}

			var items = lines.map( function ( line ) {
				return '<li>' + inline( escapeHtml( line.replace( marker, '' ) ) ) + '</li>';
			} ).join( '' );

			return /^\s*\d+\.\s+/.test( lines[ 0 ] ) ? '<ol>' + items + '</ol>' : '<ul>' + items + '</ul>';
		};

		blocks.forEach( function ( block ) {
			block = block.trim();
			if ( ! block ) {
				return;
			}

			var cardToken = /^\[\[np-cards:(\d+(?:,\d+)*)\]\]$/.exec( block );

			if ( cardToken ) {
				html += '<div class="np-cards" data-np-cards="' + cardToken[1] + '"></div>';
				return;
			}

			var run = [];
			var kind = '';

			block.split( '\n' ).forEach( function ( line ) {
				var thisKind = marker.test( line ) ? 'list' : 'text';

				if ( thisKind !== kind ) {
					html += runHtml( run, kind );
					run = [];
					kind = thisKind;
				}

				run.push( line );
			} );

			html += runHtml( run, kind );
		} );

		return html;
	}

	function imageAllowed( url ) {
		try {
			var host = new URL( url ).host.toLowerCase();
			var hosts = ( cfg && cfg.imageHosts ) || [];
			return host === window.location.host.toLowerCase() || hosts.indexOf( host ) !== -1;
		} catch ( e ) {
			return false;
		}
	}

	function inline( escaped ) {
		var tokens = [];
		var stash = function ( html ) {
			tokens.push( html );
			return '\u001A' + ( tokens.length - 1 ) + '\u001A';
		};

		var out = String( escaped ).replace( /\u001A/g, '' ).replace( /(!?)\[([^\[\]]*)\]\(([^)\s]+)\)/g, function ( m, bang, label, url ) {
			var clean = safeUrl( url );

			if ( bang ) {
				return clean && imageAllowed( clean )
					? stash( '<img src="' + escapeHtml( clean ) + '" alt="' + label.replace( /<[^>]*>/g, '' ) + '" loading="lazy">' )
					: '';
			}

			return clean && label ? stash( '<a href="' + escapeHtml( clean ) + '" rel="nofollow">' + label + '</a>' ) : label;
		} );

		out = out.replace( /`([^`\n]+)`/g, function ( m, code ) {
			return stash( '<code>' + code + '</code>' );
		} );
		out = out.replace( /\*\*([^*]+)\*\*/g, '<strong>$1</strong>' );
		out = out.replace( /\*([^*\n]+)\*/g, '<em>$1</em>' );

		var restore = function ( m, i ) {
			return tokens[ +i ] || '';
		};

		for ( var pass = 0; pass <= tokens.length && out.indexOf( '\u001A' ) !== -1; pass++ ) {
			out = out.replace( /\u001A(\d+)\u001A/g, restore );
		}

		return out.replace( /\u001A/g, '' );
	}


	/*
	 * Contrast is sampled from the page behind the widget rather than from
	 * prefers-color-scheme, which describes the visitor's OS and not the shop.
	 * Re-sampled on scroll and resize.
	 */
	function backdropAt( x, y ) {
		var stack = document.elementsFromPoint ? document.elementsFromPoint( x, y ) : [];

		for ( var i = 0; i < stack.length; i++ ) {
			var node = stack[ i ];

			// Our own host is at that point; it is not the page.
			if ( node.hasAttribute && node.hasAttribute( 'data-nili' ) ) {
				continue;
			}

			var bg = getComputedStyle( node ).backgroundColor;
			var m  = bg && bg.match( /rgba?\(([^)]+)\)/ );

			if ( ! m ) {
				continue;
			}

			var parts = m[ 1 ].split( ',' ).map( parseFloat );

			// Fully transparent tells us nothing; keep looking behind it.
			if ( parts.length > 3 && parts[ 3 ] === 0 ) {
				continue;
			}

			return parts;
		}

		var body = getComputedStyle( document.body ).backgroundColor;
		var bm   = body && body.match( /rgba?\(([^)]+)\)/ );

		// White is the honest default: an unstyled page is white, and guessing
		// dark would put light text on it.
		return bm ? bm[ 1 ].split( ',' ).map( parseFloat ) : [ 255, 255, 255 ];
	}

	/** Relative luminance, WCAG definition. */
	function luminance( rgb ) {
		var c = rgb.slice( 0, 3 ).map( function ( v ) {
			v = v / 255;

			return v <= 0.03928 ? v / 12.92 : Math.pow( ( v + 0.055 ) / 1.055, 2.4 );
		} );

		return 0.2126 * c[ 0 ] + 0.7152 * c[ 1 ] + 0.0722 * c[ 2 ];
	}

	function savedLog() {
		try {
			var list = JSON.parse( window.sessionStorage.getItem( STORAGE_LOG ) || '[]' );
			return Array.isArray( list ) ? list : [];
		} catch ( e ) {
			return [];
		}
	}

	function remember( entry ) {
		try {
			var list = savedLog();
			entry.o = cfg.viewer || '';
			list.push( entry );
			window.sessionStorage.setItem( STORAGE_LOG, JSON.stringify( list.slice( -SAVED_TURNS ) ) );
		} catch ( e ) {}
	}

	function forget() {
		try {
			window.sessionStorage.removeItem( STORAGE_LOG );
		} catch ( e ) {}
	}

	function dropForeignLog() {
		var viewer = cfg.viewer || '';
		var foreign = savedLog().some( function ( item ) {
			return item && item.o && item.o !== viewer;
		} );

		if ( foreign ) {
			forget();
		}
	}

	function sessionId() {
		var viewer = cfg.viewer || '';
		var stored = '';
		try {
			stored = window.sessionStorage.getItem( STORAGE_SESSION ) || '';
		} catch ( e ) {}

		var parts = stored.split( '.' );

		if ( parts[ 0 ] && ( parts[ 1 ] || '' ) === viewer ) {
			return parts[ 0 ];
		}

		var bytes = new Uint8Array( 16 );
		( window.crypto || window.msCrypto ).getRandomValues( bytes );

		var id = Array.prototype.map.call( bytes, function ( b ) {
			return ( '0' + b.toString( 16 ) ).slice( -2 );
		} ).join( '' );

		try {
			window.sessionStorage.setItem( STORAGE_SESSION, viewer ? id + '.' + viewer : id );
		} catch ( e ) {}

		return id;
	}

	/* ---------------------------------------------------------------------
	 * Launcher orb
	 * ------------------------------------------------------------------ */

	/**
	 * Canvas launcher effects.
	 *
	 * Two modes share one implementation because they differ only in what gets
	 * drawn around the centre: "dots" is a cloud of drifting, twinkling points,
	 * "orb" is a liquid blend of colour. Both expose setAmplitude(0..1), raised
	 * while the assistant is writing so the launcher visibly reacts.
	 */
	function Aura( canvas, accent, mode ) {
		this.canvas = canvas;
		this.ctx = canvas.getContext( '2d' );
		this.accent = accent;
		this.mode = ORB_MODES[ mode ] ? mode : 'dots';
		this.hue = 250;
		this.running = false;
		this.amp = 0;
		this.target = 0;
		this.t = 0;
		this.frame = null;
		this.size = 60;
		this.dots = null;
		this.until = 0;
	}

	function reducedMotion() {
		return !! ( window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches );
	}

	Aura.prototype.setAmplitude = function ( value ) {
		this.target = Math.max( 0, Math.min( 1, value ) );

		if ( this.target > 0 ) {
			this.wake( 1000 );
		}
	};

	Aura.prototype.resize = function () {
		var dpr = Math.min( window.devicePixelRatio || 1, 2 );
		this.canvas.width = this.size * dpr;
		this.canvas.height = this.size * dpr;
		this.ctx.setTransform( dpr, 0, 0, dpr, 0, 0 );
	};

	Aura.prototype.seed = function () {
		var R = this.size / 2;
		var count = Math.round( R * 2.4 );
		var dots = [];

		for ( var i = 0; i < count; i++ ) {
			dots.push( {
				angle: Math.random() * Math.PI * 2,
				base: 0.52 + Math.random() * 0.5,
				size: 0.6 + Math.random() * 1.5,
				speed: 0.4 + Math.random() * 1.2,
				phase: Math.random() * Math.PI * 2
			} );
		}

		this.dots = dots;
	};

	Aura.prototype.start = function ( ms ) {
		if ( ! this.running ) {
			this.resize();
			if ( ! this.dots ) {
				this.seed();
			}
		}

		if ( reducedMotion() ) {
			this.draw();

			return;
		}

		this.wake( ms || 6000 );
	};

	Aura.prototype.wake = function ( ms ) {
		if ( reducedMotion() ) {
			return;
		}

		this.until = Math.max( this.until, Date.now() + ms );

		if ( this.running ) {
			return;
		}

		this.running = true;
		this.loop();
	};

	Aura.prototype.stop = function () {
		this.running = false;
		if ( this.frame ) {
			window.cancelAnimationFrame( this.frame );
			this.frame = null;
		}
	};

	Aura.prototype.loop = function () {
		if ( ! this.running ) {
			return;
		}

		// Ease toward the target so the swell when a reply starts is felt
		// rather than seen as a jump.
		this.amp += ( this.target - this.amp ) * 0.08;
		this.draw();
		this.t += 0.006;

		if ( this.target === 0 && this.amp < 0.01 && Date.now() > this.until ) {
			this.running = false;
			this.frame = null;

			return;
		}

		this.frame = window.requestAnimationFrame( this.loop.bind( this ) );
	};

	Aura.prototype.isDark = function () {
		if ( cfg.scheme === 'dark' ) {
			return true;
		}
		if ( cfg.scheme === 'light' ) {
			return false;
		}
		return window.matchMedia && window.matchMedia( '(prefers-color-scheme: dark)' ).matches;
	};

	Aura.prototype.draw = function () {
		var ctx = this.ctx;
		var size = this.size;
		var mid = size / 2;
		var R = mid;

		ctx.clearRect( 0, 0, size, size );

		if ( this.mode === 'orb' ) {
			this.drawOrb( ctx, size, mid );
			return;
		}

		if ( this.mode === 'liquid' ) {
			this.drawLiquid( ctx, size, mid );
			return;
		}

		// Soft glow behind everything.
		var glow = ctx.createRadialGradient( mid, mid, 0, mid, mid, R );
		glow.addColorStop( 0, 'hsla(' + this.hue + ', 85%, 62%, ' + ( 0.22 + this.amp * 0.25 ) + ')' );
		glow.addColorStop( 1, 'hsla(' + this.hue + ', 85%, 62%, 0)' );
		ctx.fillStyle = glow;
		ctx.fillRect( 0, 0, size, size );

		// The dot field, rotating very slowly as a whole.
		var spin = this.t * 0.35;

		for ( var i = 0; i < this.dots.length; i++ ) {
			var d = this.dots[ i ];
			var radius = R * d.base
				+ R * 0.03 * Math.sin( this.t * 60 * d.speed + d.phase )
				+ this.amp * R * 0.16 * d.base;

			// Dots at the outer edge fade out, so the cloud has no hard rim.
			var fade = d.base > 0.86 ? Math.max( 0, 1 - ( d.base - 0.86 ) / 0.16 ) : 1;
			var twinkle = 0.55 + 0.45 * Math.sin( this.t * 40 * d.speed + d.phase * 2 );
			var alpha = fade * twinkle * ( 0.7 + this.amp * 0.5 );

			if ( alpha <= 0.01 ) {
				continue;
			}

			var a = d.angle + spin;
			var x = mid + Math.cos( a ) * radius;
			var y = mid + Math.sin( a ) * radius;

			ctx.beginPath();
			ctx.arc( x, y, d.size * ( 1 + this.amp * 0.35 ), 0, Math.PI * 2 );
			ctx.fillStyle = 'hsla(' + this.hue + ', 88%, 58%, ' + alpha.toFixed( 3 ) + ')';
			ctx.fill();
		}

		// Centre puck last, so it covers the inner dots cleanly.
		var dark = this.isDark();
		var puck = R * 0.62;

		ctx.beginPath();
		ctx.arc( mid, mid, puck, 0, Math.PI * 2 );
		var disc = ctx.createRadialGradient( mid - puck * 0.4, mid - puck * 0.45, 0, mid, mid, puck );
		disc.addColorStop( 0, dark ? '#2b3138' : '#ffffff' );
		disc.addColorStop( 1, dark ? '#171b20' : '#eef1f6' );
		ctx.fillStyle = disc;
		ctx.fill();

		ctx.lineWidth = 1.2;
		ctx.strokeStyle = 'hsla(' + this.hue + ', 80%, 60%, 0.55)';
		ctx.stroke();
	};

	/*
	 * A rounded-rectangle path, for the mark drawn inside the orb. ctx.roundRect is
	 * not on every browser the widget runs in, so the path is built by hand.
	 */
	function roundRectPath( ctx, x, y, w, h, r ) {
		ctx.beginPath();
		ctx.moveTo( x + r, y );
		ctx.arcTo( x + w, y, x + w, y + h, r );
		ctx.arcTo( x + w, y + h, x, y + h, r );
		ctx.arcTo( x, y + h, x, y, r );
		ctx.arcTo( x, y, x + w, y, r );
		ctx.closePath();
	}

	var ORB_MODES = { orb: true, liquid: true };

	function starPath( ctx, half, radius ) {
		roundRectPath( ctx, -half, -half, 2 * half, 2 * half, radius );
	}

	Aura.prototype.drawOrb = function ( ctx, size, mid ) {
		var s = this.t / 0.36, amp = this.amp;

		ctx.save();
		ctx.beginPath();
		ctx.arc( mid, mid, mid - 0.5, 0, Math.PI * 2 );
		ctx.clip();

		var bead = ctx.createRadialGradient( mid * 0.8, mid * 0.7, size * 0.04, mid, mid, mid );
		bead.addColorStop( 0, '#2d63ab' );
		bead.addColorStop( 0.6, '#1E4E8C' );
		bead.addColorStop( 1, '#0f2c55' );
		ctx.fillStyle = bead;
		ctx.fillRect( 0, 0, size, size );

		var turn = s * 0.12;
		var part = amp * ( 0.35 + 0.25 * Math.sin( s * 2.4 ) );
		var spin = turn + part;
		var sway = Math.sin( s * 0.7 ) * 0.04;
		var breathe = 1 + Math.sin( s * 1.6 ) * 0.025 + amp * 0.05;
		var half = size * 0.25 * breathe;

		ctx.save();
		ctx.translate( mid, mid );

		ctx.save();
		ctx.rotate( spin + sway );
		starPath( ctx, half, size * 0.04 );
		ctx.fillStyle = 'rgba(255,255,255,0.10)';
		ctx.fill();
		ctx.lineWidth = Math.max( 1, size * 0.024 );
		ctx.strokeStyle = 'rgba(255,255,255,0.82)';
		ctx.stroke();
		ctx.restore();

		ctx.save();
		ctx.rotate( Math.PI / 4 + turn - part + sway );
		starPath( ctx, half, size * 0.04 );
		ctx.fillStyle = 'rgba(255,255,255,0.10)';
		ctx.fill();
		ctx.lineWidth = Math.max( 1, size * 0.024 );
		ctx.strokeStyle = 'rgba(255,255,255,0.82)';
		ctx.stroke();
		ctx.restore();

		ctx.save();
		ctx.rotate( turn * 2 - part * 0.6 );
		starPath( ctx, size * 0.105, size * 0.025 );
		ctx.fillStyle = '#2FA7A1';
		ctx.fill();
		ctx.restore();

		var glow = ctx.createRadialGradient( 0, 0, 0, 0, 0, size * ( 0.12 + amp * 0.1 ) );
		glow.addColorStop( 0, 'rgba(240,196,98,' + ( 0.55 + amp * 0.35 ) + ')' );
		glow.addColorStop( 1, 'rgba(240,196,98,0)' );
		ctx.fillStyle = glow;
		ctx.beginPath();
		ctx.arc( 0, 0, size * 0.22, 0, Math.PI * 2 );
		ctx.fill();

		ctx.beginPath();
		ctx.arc( 0, 0, size * 0.045, 0, Math.PI * 2 );
		ctx.fillStyle = '#C99A3A';
		ctx.fill();
		ctx.restore();

		var sheen = ctx.createRadialGradient( mid * 0.62, mid * 0.5, 0, mid * 0.62, mid * 0.5, size * 0.42 );
		sheen.addColorStop( 0, 'rgba(255,255,255,0.28)' );
		sheen.addColorStop( 1, 'rgba(255,255,255,0)' );
		ctx.fillStyle = sheen;
		ctx.fillRect( 0, 0, size, size );

		ctx.restore();
	};

	Aura.prototype.drawLiquid = function ( ctx, size, mid ) {
		var s = this.t / 0.36, amp = this.amp, hue = this.hue;

		ctx.save();
		ctx.beginPath();
		ctx.arc( mid, mid, mid - 0.5, 0, Math.PI * 2 );
		ctx.clip();

		var ink = ctx.createRadialGradient( mid, mid * 1.1, size * 0.05, mid, mid, mid );
		ink.addColorStop( 0, 'hsl(' + hue + ', 32%, 16%)' );
		ink.addColorStop( 1, 'hsl(' + hue + ', 38%, 7%)' );
		ctx.fillStyle = ink;
		ctx.fillRect( 0, 0, size, size );

		var lights = [
			{ h: hue, l: 62, o: 0 },
			{ h: hue + 42, l: 60, o: 2.1 },
			{ h: hue - 48, l: 66, o: 4.2 }
		];
		var pace = 0.5 + amp * 1.6;

		ctx.globalCompositeOperation = 'screen';
		for ( var i = 0; i < lights.length; i++ ) {
			var L = lights[ i ];
			var a = s * pace * ( 1 + i * 0.22 ) + L.o;
			var r = size * ( 0.16 + 0.05 * Math.sin( s * 0.9 + L.o ) );
			var x = mid + Math.cos( a ) * r;
			var y = mid + Math.sin( a * 1.13 ) * r;
			var g = ctx.createRadialGradient( x, y, 0, x, y, size * ( 0.36 + amp * 0.06 ) );
			g.addColorStop( 0, 'hsla(' + L.h + ', 90%, ' + ( L.l + 6 ) + '%, ' + ( 0.95 + amp * 0.05 ) + ')' );
			g.addColorStop( 0.55, 'hsla(' + L.h + ', 90%, ' + L.l + '%, 0.34)' );
			g.addColorStop( 1, 'hsla(' + L.h + ', 88%, ' + L.l + '%, 0)' );
			ctx.fillStyle = g;
			ctx.fillRect( 0, 0, size, size );
		}
		ctx.globalCompositeOperation = 'source-over';

		var sheen = ctx.createRadialGradient( mid * 0.66, mid * 0.48, 0, mid * 0.66, mid * 0.48, size * 0.34 );
		sheen.addColorStop( 0, 'rgba(255,255,255,' + ( 0.42 + amp * 0.12 ) + ')' );
		sheen.addColorStop( 1, 'rgba(255,255,255,0)' );
		ctx.fillStyle = sheen;
		ctx.fillRect( 0, 0, size, size );

		var edge = ctx.createRadialGradient( mid, mid, mid * 0.72, mid, mid, mid );
		edge.addColorStop( 0, 'hsla(' + hue + ', 85%, 70%, 0)' );
		edge.addColorStop( 1, 'hsla(' + hue + ', 85%, 72%, ' + ( 0.32 + amp * 0.2 ) + ')' );
		ctx.fillStyle = edge;
		ctx.fillRect( 0, 0, size, size );

		ctx.beginPath();
		ctx.arc( mid, mid, mid - 1, 0, Math.PI * 2 );
		ctx.lineWidth = 1.2;
		ctx.strokeStyle = 'rgba(255,255,255,0.3)';
		ctx.stroke();

		ctx.restore();
	};

	/**
	 * Glyphs for the launcher styles that are a plain icon on an accent disc.
	 */
	/*
	 * A speech bubble with a face in it, drawn to survive the smallest size it is
	 * used at: two eyes and a mouth, nothing finer.
	 */
	var GLYPHS = {
		bubble: '<path d="M21 11.5a8.4 8.4 0 0 1-8.5 8.4 9 9 0 0 1-3.8-.8L3 21l1.9-5.4A8.2 8.2 0 0 1 4 11.5 8.4 8.4 0 0 1 12.5 3 8.4 8.4 0 0 1 21 11.5z"/>'
			+ '<circle cx="9.6" cy="11" r="1.35" fill="currentColor" stroke="none"/>'
			+ '<circle cx="15.4" cy="11" r="1.35" fill="currentColor" stroke="none"/>'
			+ '<path d="M9.8 14.6c1.5 1.2 3.4 1.2 4.9 0" stroke-linecap="round"/>'
	};

	function rgbOf( hex ) {
		var h = String( hex || '' ).replace( '#', '' );
		if ( 3 === h.length ) {
			h = h.charAt( 0 ) + h.charAt( 0 ) + h.charAt( 1 ) + h.charAt( 1 ) + h.charAt( 2 ) + h.charAt( 2 );
		}
		if ( ! /^[0-9a-f]{6}$/i.test( h ) ) {
			return null;
		}
		return [ parseInt( h.substr( 0, 2 ), 16 ), parseInt( h.substr( 2, 2 ), 16 ), parseInt( h.substr( 4, 2 ), 16 ) ];
	}

	function luminance( rgb ) {
		var c = rgb.map( function ( v ) {
			v /= 255;
			return v <= 0.03928 ? v / 12.92 : Math.pow( ( v + 0.055 ) / 1.055, 2.4 );
		} );
		return 0.2126 * c[ 0 ] + 0.7152 * c[ 1 ] + 0.0722 * c[ 2 ];
	}

	function ratio( a, b ) {
		var x = luminance( a ), y = luminance( b );
		return ( Math.max( x, y ) + 0.05 ) / ( Math.min( x, y ) + 0.05 );
	}

	function onAccent( hex ) {
		var rgb = rgbOf( hex );
		var white = [ 255, 255, 255 ], dark = [ 20, 22, 28 ];
		if ( ! rgb ) {
			return { surface: hex, text: '#ffffff' };
		}
		if ( ratio( rgb, white ) >= 5.5 ) {
			return { surface: hex, text: '#ffffff' };
		}
		if ( ratio( rgb, dark ) >= 6 ) {
			return { surface: hex, text: '#14161c' };
		}
		var shade = rgb.slice();
		for ( var i = 0; i < 20 && ratio( shade, white ) < 5.5; i++ ) {
			shade = shade.map( function ( v ) { return Math.round( v * 0.9 ); } );
		}
		return { surface: 'rgb(' + shade.join( ',' ) + ')', text: '#ffffff' };
	}

	function glyphButton( style, accent ) {
		var wrap = el( 'span', 'np-glyph np-glyph--' + style );
		wrap.style.background = accent;
		wrap.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true">' + ( GLYPHS[ style ] || GLYPHS.bubble ) + '</svg>';

		return wrap;
	}

	/* ---------------------------------------------------------------------
	 * Widget
	 * ------------------------------------------------------------------ */

	function Widget() {
		this.session = sessionId();
		this.nonce = cfg.nonce;
		this.open = false;
		this.busy = false;
		this.image = null;
		this.lastQuestion = '';
		this.answerId = '';
		this.hue = 250;

		this.warmed = null;

		this.build();
		this.bind();
	}

	Widget.prototype.warm = function () {
		if ( ! this.warmed ) {
			this.warmed = this.refreshNonce();
		}

		return this.warmed;
	};

	Widget.prototype.build = function () {
		var host = el( 'div' );
		host.setAttribute( 'data-nili', '' );
		// Keep the host out of the theme's layout entirely.
		host.style.cssText = 'position:fixed;inset:auto;z-index:2147483000;';
		document.body.appendChild( host );
		this.host = host;

		this.root = host.attachShadow ? host.attachShadow( { mode: 'open' } ) : host;

		if ( cfg.cssUrl ) {
			var link = document.createElement( 'link' );
			link.rel = 'stylesheet';
			link.href = cfg.cssUrl;
			this.root.appendChild( link );
		}

		if ( cfg.skinCssUrl ) {
			var skinLink = document.createElement( 'link' );
			skinLink.rel = 'stylesheet';
			skinLink.href = cfg.skinCssUrl;
			this.root.appendChild( skinLink );
		}

		var wrap = el( 'div', 'np np--' + ( cfg.position || 'bottom-right' ) );
		wrap.setAttribute( 'data-scheme', cfg.scheme || 'auto' );
		wrap.setAttribute( 'data-skin', cfg.skin || 'glass' );
		wrap.style.setProperty( '--np-accent', cfg.accent || '#6366f1' );

		var ink = onAccent( cfg.accent || '#6366f1' );
		wrap.style.setProperty( '--np-accent-strong', ink.surface );
		wrap.style.setProperty( '--np-on-accent', ink.text );

		this.hue = this.hueFrom( cfg.accent || '#6366f1' );

		// Launcher.
		this.launcher = el( 'button', 'np-launcher' );
		this.launcher.type = 'button';
		this.launcher.setAttribute( 'aria-label', S.open || 'Open the assistant' );
		this.launcher.setAttribute( 'aria-expanded', 'false' );

		var style = cfg.launcherStyle || 'dots';
		var accent = cfg.accent || '#6366f1';

		if ( style === 'bar' ) {
			/*
			 * Deliberately the same shape and size as the composer it opens. The
			 * placeholder types itself through real questions, which is what tells a
			 * shopper the box is for asking.
			 */
			this.launcher.classList.add( 'np-launcher--bar' );

			var fauxField = el( 'span', 'np-bar__text' );
			this.launcher.appendChild( fauxField );

			var go = el( 'span', 'np-bar__go' );
			go.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 19V6" /><path d="M6 11.5L12 5.5l6 6" /></svg>';
			this.launcher.appendChild( go );

			this.typePlaceholder( fauxField );
		} else if ( style === 'pill' ) {
			this.launcher.classList.add( 'np-launcher--talk' );
			var talk = el( 'span', 'np-talk' );
			var mark = el( 'span', 'np-talk__mark' );
			mark.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="6.5" y="6.5" width="11" height="11" rx="1.6"/><rect x="6.5" y="6.5" width="11" height="11" rx="1.6" transform="rotate(45 12 12)"/><circle cx="12" cy="12" r="2.1"/></svg>';
			talk.appendChild( mark );
			var words = el( 'span', 'np-talk__text' );
			words.appendChild( el( 'span', 'np-talk__brand', cfg.title || cfg.name || 'Nili' ) );
			var field = el( 'span', 'np-talk__field' );
			var typed = el( 'span', 'np-talk__typed' );
			field.appendChild( typed );
			field.appendChild( el( 'span', 'np-talk__caret' ) );
			words.appendChild( field );
			talk.appendChild( words );
			var send = el( 'span', 'np-talk__go' );
			send.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 19V6" /><path d="M6 11.5L12 5.5l6 6" /></svg>';
			talk.appendChild( send );
			this.launcher.appendChild( talk );
			this.typePlaceholder( typed, true );
		} else if ( ORB_MODES[ style ] || style === 'dots' ) {
			/* No glyph over the liquid: the motion is what draws the eye. */
			this.canvas = el( 'canvas', 'np-orb' );
			this.launcher.appendChild( this.canvas );
		} else {
			this.launcher.appendChild( glyphButton( style, accent ) );
		}

		if ( cfg.launcher && style !== 'pill' ) {
			this.launcher.appendChild( el( 'span', 'np-launcher__label', cfg.launcher ) );
		}

		wrap.appendChild( this.launcher );
		this.root.appendChild( wrap );
		this.wrap = wrap;

		/*
		 * Sampled a few times across the first second rather than tied to layout: the
		 * first frame does not reliably have a box, and some contexts report a zero
		 * viewport for a while.
		 */
		var self = this;
		[ 0, 120, 400, 900 ].forEach( function ( delay ) {
			window.setTimeout( function () { self.syncContrast(); }, delay );
		} );

		[ 0, 400, 1200, 3000 ].forEach( function ( delay ) {
			window.setTimeout( function () { self.syncLift(); }, delay );
		} );

		if ( this.canvas ) {
			this.fx = new Aura( this.canvas, accent, style );
			this.fx.hue = this.hue;
			this.fx.start();
		} else {
			// Static launchers still answer the same calls, so nothing
			// downstream needs to know which style is in use.
			this.fx = { start: function () {}, stop: function () {}, wake: function () {}, setAmplitude: function () {} };
		}
	};

	Widget.prototype.buildPanel = function () {
		if ( this.panel ) {
			return;
		}

		this.panel = el( 'section', 'np-panel' );
		this.panel.setAttribute( 'role', 'dialog' );
		this.panel.setAttribute( 'aria-modal', 'false' );
		this.panel.setAttribute( 'aria-label', cfg.name || 'Assistant' );
		this.panel.hidden = true;

		var header = el( 'header', 'np-header' );

		/*
		 * Quiet draws the badge from CSS, so the text has to be reachable as an
		 * attribute. Set for every skin, because the preview can change skin
		 * without a reload.
		 */
		if ( cfg.badge ) {
			var headBadge = badgeNode( cfg, S );
			headBadge.className = 'np-badge np-badge--header';
			header.appendChild( headBadge );
		}

		// Quiet draws the disclaimer at the top right from CSS, so it needs the
		// text here as well as in the footer the other skins use.
		header.setAttribute( 'data-note', S.disclaimer || '' );
		var identity = el( 'div', 'np-identity' );
		identity.appendChild( el( 'span', 'np-dot' ) );
		identity.appendChild( el( 'span', 'np-title', cfg.title || cfg.name || 'Assistant' ) );
		header.appendChild( identity );

		var actions = el( 'div', 'np-header__actions' );

		this.resetBtn = el( 'button', 'np-icon-btn' );
		this.resetBtn.type = 'button';
		this.resetBtn.title = S.newChat || 'Start over';
		this.resetBtn.setAttribute( 'aria-label', S.newChat || 'Start over' );
		this.resetBtn.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 12a8 8 0 1 1 2.3 5.7M4 12V7m0 5h5"/></svg>';
		actions.appendChild( this.resetBtn );

		this.closeBtn = el( 'button', 'np-icon-btn' );
		this.closeBtn.type = 'button';
		this.closeBtn.title = S.close || 'Close';
		this.closeBtn.setAttribute( 'aria-label', S.close || 'Close' );
		this.closeBtn.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>';
		actions.appendChild( this.closeBtn );

		header.appendChild( actions );
		this.panel.appendChild( header );

		this.log = el( 'div', 'np-log' );
		this.log.setAttribute( 'role', 'log' );
		this.log.setAttribute( 'aria-live', 'polite' );
		this.panel.appendChild( this.log );

		this.chips = el( 'div', 'np-chips' );
		this.panel.appendChild( this.chips );

		var composer = el( 'form', 'np-composer' );

		this.preview = el( 'div', 'np-preview' );
		this.preview.hidden = true;
		composer.appendChild( this.preview );

		var row = el( 'div', 'np-row' );

		if ( cfg.vision ) {
			this.attachBtn = el( 'button', 'np-icon-btn np-attach' );
			this.attachBtn.type = 'button';
			this.attachBtn.title = S.attach || 'Search with a photo';
			this.attachBtn.setAttribute( 'aria-label', S.attach || 'Search with a photo' );
			this.attachBtn.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 7.5A1.5 1.5 0 0 1 4.5 6h3l1.2-2h6.6L16.5 6h3A1.5 1.5 0 0 1 21 7.5v11A1.5 1.5 0 0 1 19.5 20h-15A1.5 1.5 0 0 1 3 18.5z"/><circle cx="12" cy="13" r="3.6"/></svg>';
			row.appendChild( this.attachBtn );

			this.file = el( 'input' );
			this.file.type = 'file';
			this.file.accept = 'image/jpeg,image/png,image/webp,image/gif';
			this.file.hidden = true;
			row.appendChild( this.file );
		}

		this.input = el( 'textarea', 'np-input' );
		this.input.rows = 1;
		/* Matches the cap the REST route applies. Stopping the shopper at the
		   limit is honest; silently truncating a long question and answering a
		   different one is not. */
		this.input.maxLength = 2000;
		this.input.placeholder = S.placeholder || 'Ask a question…';
		this.input.setAttribute( 'aria-label', S.placeholder || 'Ask a question' );
		row.appendChild( this.input );

		this.sendBtn = el( 'button', 'np-send' );
		this.sendBtn.type = 'submit';
		this.sendBtn.setAttribute( 'aria-label', S.send || 'Send' );
		/*
		 * Apex on the right, so the arrow points away from the person typing. Quiet
		 * keeps its bar's arrow instead, because that bar grows into this composer.
		 */
		this.sendBtn.innerHTML = 'quiet' === cfg.skin
			? '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 19V6" /><path d="M6 11.5L12 5.5l6 6" /></svg>'
			: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 12L3 4l3.5 8L3 20z"/></svg>';
		row.appendChild( this.sendBtn );

		composer.appendChild( row );

		var foot = el( 'div', 'np-foot' );
		foot.appendChild( el( 'span', 'np-disclaimer', S.disclaimer || '' ) );

		if ( cfg.badge ) {
			foot.appendChild( badgeNode( cfg, S ) );
		}

		composer.appendChild( foot );
		this.panel.appendChild( composer );
		this.composer = composer;

		this.wrap.insertBefore( this.panel, this.launcher );
		this.bindPanel();
	};

	Widget.prototype.hueFrom = function ( hex ) {
		var m = /^#?([a-f\d]{2})([a-f\d]{2})([a-f\d]{2})$/i.exec( hex );
		if ( ! m ) {
			return 250;
		}

		var r = parseInt( m[ 1 ], 16 ) / 255;
		var g = parseInt( m[ 2 ], 16 ) / 255;
		var b = parseInt( m[ 3 ], 16 ) / 255;
		var max = Math.max( r, g, b );
		var min = Math.min( r, g, b );
		var d = max - min;

		if ( ! d ) {
			return 250;
		}

		var h;
		if ( max === r ) {
			h = ( ( g - b ) / d ) % 6;
		} else if ( max === g ) {
			h = ( b - r ) / d + 2;
		} else {
			h = ( r - g ) / d + 4;
		}

		return Math.round( h * 60 + 360 ) % 360;
	};

	/*
	 * Only Halo needs this. Every other skin paints its own panel and supplies
	 * its own contrast; Halo sits directly on the page.
	 */
	/*
	 * Cycles the store's own suggested questions where it has set any, pauses long
	 * enough for one to be read, and stops once the panel opens.
	 */
	Widget.prototype.typePlaceholder = function ( node, questionsOnly ) {
		var lines;

		var own = ( cfg.launcherQuestions && cfg.launcherQuestions.length )
			? cfg.launcherQuestions
			: ( cfg.suggestions || [] );

		if ( questionsOnly ) {
			lines = own.length ? own.slice( 0, 4 ) : [ S.askAnything || 'Ask me anything' ];
		} else {
			lines = [ cfg.title || S.placeholder || 'Ask us anything' ].concat( own.slice( 0, 3 ) );
		}

		// Nothing to cycle through: write the name and leave it there.
		if ( lines.length < 2 ) {
			node.textContent = lines[ 0 ];
			window.setTimeout( function () {
				this.launcher.classList.add( 'np-launcher--still' );
			}.bind( this ), 6000 );

			return;
		}

		var self = this;

		if ( reducedMotion() ) {
			node.textContent = lines[ 0 ];
			self.launcher.classList.add( 'np-launcher--still' );

			return;
		}

		var line = 0;
		var at   = 0;
		var back = false;

		var tick = function () {
			if ( self.open ) {
				return;
			}

			if ( document.hidden ) {
				self.typeTimer = window.setTimeout( tick, 1000 );

				return;
			}

			if ( line >= lines.length * 2 ) {
				node.textContent = lines[ 0 ];
				self.launcher.classList.add( 'np-launcher--still' );

				return;
			}

			var text = lines[ line % lines.length ];

			at  += back ? -1 : 1;
			node.textContent = text.slice( 0, at );

			var wait = back ? 22 : 46;

			if ( ! back && at >= text.length ) {
				back = true;
				wait = 2200;
			} else if ( back && at <= 0 ) {
				back = false;
				line++;
				wait = 320;
			}

			self.typeTimer = window.setTimeout( tick, wait );
		};

		tick();
	};

	Widget.prototype.bottomBarHeight = function () {
		var vw = window.innerWidth || document.documentElement.clientWidth || 0;
		var vh = window.innerHeight || document.documentElement.clientHeight || 0;

		if ( vw < 2 || vh < 2 || ! document.elementsFromPoint ) {
			return 0;
		}

		var box   = ( this.launcher && this.launcher.getBoundingClientRect().width ) ? this.launcher.getBoundingClientRect() : this.wrap.getBoundingClientRect();
		var left  = box.width ? box.left : vw - 90;
		var right = box.width ? box.right : vw;
		var xs    = [ left + 8, ( left + right ) / 2, right - 8 ];
		var floor = vh - vh * 0.35;
		var line  = vh;
		var seen  = [];

		var shown = function ( node ) {
			var cs = getComputedStyle( node );
			return cs.display !== 'none' && cs.visibility !== 'hidden' && parseFloat( cs.opacity ) > 0.05;
		};

		var overlaps = function ( r ) {
			return r.width > 0 && r.height > 0 && r.right > left && r.left < right;
		};

		var reach = function ( node, top ) {
			var r = node.getBoundingClientRect();

			if ( ! overlaps( r ) || r.top <= floor || r.bottom < line - 4 ) {
				return top;
			}

			top = Math.min( top, r.top );

			var inner = node.querySelectorAll ? node.querySelectorAll( '*' ) : [];

			for ( var k = 0; k < inner.length && k < 120; k++ ) {
				var ir = inner[ k ].getBoundingClientRect();

				if ( overlaps( ir ) && ir.top > floor && ir.top < top && ir.bottom > top - 2 && shown( inner[ k ] ) ) {
					top = ir.top;
				}
			}

			return top;
		};

		for ( var round = 0; round < 4; round++ ) {
			var top = line;
			var found = Array.prototype.slice.call( document.querySelectorAll( '.woocommerce-store-notice, p.demo_store' ) );

			for ( var i = 0; i < xs.length; i++ ) {
				var x = Math.min( vw - 1, Math.max( 0, xs[ i ] ) );
				var stack = document.elementsFromPoint( x, Math.max( 0, line - 2 ) );

				for ( var j = 0; j < stack.length; j++ ) {
					var node = stack[ j ];

					while ( node && node !== document.body && node !== document.documentElement ) {
						if ( node.hasAttribute && node.hasAttribute( 'data-nili' ) ) {
							break;
						}

						if ( seen.indexOf( node ) === -1 ) {
							seen.push( node );
							found.push( node );
						}

						node = node.parentElement;
					}
				}
			}

			for ( var f = 0; f < found.length; f++ ) {
				var cs = getComputedStyle( found[ f ] );

				if ( ( cs.position === 'fixed' || cs.position === 'sticky' ) && shown( found[ f ] ) ) {
					top = reach( found[ f ], top );
				}
			}

			if ( top >= line - 1 ) {
				break;
			}

			line = top;
		}

		return Math.round( vh - line );
	};

	Widget.prototype.syncLift = function () {
		if ( ! this.wrap ) {
			return;
		}

		var lift = this.bottomBarHeight();

		if ( lift === this.lift ) {
			return;
		}

		this.lift = lift;

		if ( lift > 0 ) {
			this.wrap.style.setProperty( '--np-lift', ( lift + 8 ) + 'px' );
			this.wrap.setAttribute( 'data-lifted', '1' );
		} else {
			this.wrap.style.removeProperty( '--np-lift' );
			this.wrap.removeAttribute( 'data-lifted' );
		}
	};

	Widget.prototype.syncContrast = function () {
		if ( ! this.wrap ) {
			return;
		}

		/*
		 * Sampled by position rather than by element. The wrap sits above the viewport
		 * once the panel opens upward, and the composer has no box while it is closed;
		 * Halo is always a bar across the bottom, so the place to look is simply there.
		 */
		var vw = window.innerWidth || document.documentElement.clientWidth || 0;
		var vh = window.innerHeight || document.documentElement.clientHeight || 0;

		var sample;

		var skin = this.wrap.getAttribute( 'data-skin' ) || cfg.skin || 'glass';

		if ( vw > 1 && vh > 1 ) {
			var sx = vw / 2;
			var sy = vh - 90;

			if ( skin === 'quiet' ) {
				var area = this.wrap.getBoundingClientRect();
				sx = area.width ? area.left + area.width / 2 : vw - 200;
				sy = vh - 240;
			}

			sample = backdropAt( Math.round( sx ), Math.max( 1, Math.round( sy ) ) );
		} else {
			/*
			 * Some embedded contexts report a zero viewport. Read the page background
			 * directly rather than give up and keep whatever the OS chose.
			 */
			var body = getComputedStyle( document.body ).backgroundColor;
			var m    = body && body.match( /rgba?\(([^)]+)\)/ );
			var rgb  = m ? m[ 1 ].split( ',' ).map( parseFloat ) : [ 255, 255, 255 ];

			sample = ( rgb.length > 3 && rgb[ 3 ] === 0 ) ? [ 255, 255, 255 ] : rgb;
		}

		var light = luminance( sample ) > 0.45;

		/*
		 * The stylesheet keys its dark palettes off this rather than off
		 * prefers-color-scheme, which describes the OS and not the shop.
		 */
		this.wrap.setAttribute( 'data-backdrop', light ? 'light' : 'dark' );

		// Halo alone has text sitting directly on the page with nothing behind
		// it, so it also needs the ink and the glow set outright.
		if ( skin === 'quiet' ) {
			this.wrap.style.setProperty( '--np-text', light ? '#1b1a19' : '#f6f4f2' );
			this.wrap.style.setProperty( '--np-muted', light ? 'rgba(27,26,25,.62)' : 'rgba(246,244,242,.68)' );
			this.wrap.style.setProperty( '--np-quiet-glow', light ? 'rgba(255,255,255,.9)' : 'rgba(10,9,8,.85)' );
		}

		if ( skin === 'halo' ) {
			this.wrap.style.setProperty( '--np-text', light ? '#14161c' : '#f4f2fc' );
			this.wrap.style.setProperty( '--np-muted', light ? '#4a4560' : '#cfcae4' );
			this.wrap.style.setProperty( '--np-halo-glow', light ? 'rgba(255,255,255,.85)' : 'rgba(8,6,16,.85)' );
			this.wrap.style.setProperty( '--np-halo-rim', light ? 'rgba(255,255,255,.95)' : 'rgba(255,255,255,.40)' );
		}
	};

	Widget.prototype.bind = function () {
		var self = this;
		var warm = function () {
			self.buildPanel();
			self.warm();
		};

		[ 'pointerenter', 'focus' ].forEach( function ( name ) {
			self.launcher.addEventListener( name, function () {
				if ( ! self.open ) {
					self.fx.wake( 4000 );
				}
			}, { passive: true } );
		} );

		[ 'pointerenter', 'pointerdown', 'focus', 'touchstart' ].forEach( function ( name ) {
			self.launcher.addEventListener( name, warm, { passive: true } );
		} );

		this.launcher.addEventListener( 'click', function () {
			self.toggle();
		} );

		document.addEventListener( 'keydown', function ( event ) {
			if ( event.key === 'Escape' && self.open ) {
				self.toggle( false );
			}
		} );

		/*
		 * Only for skins with no visible close control. Elsewhere the panel is a
		 * deliberate place to be, and closing it on an outside click would lose a
		 * half-typed question.
		 */
		document.addEventListener( 'pointerdown', function ( event ) {
			if ( ! self.open || ! CHROMELESS[ cfg.skin ] ) {
				return;
			}

			// Inside our own shadow root the event is retargeted to the host,
			// so anything of ours reads as a click on the host element.
			if ( event.composedPath && event.composedPath().indexOf( self.host ) !== -1 ) {
				return;
			}

			self.toggle( false );
		} );

		document.addEventListener( 'visibilitychange', function () {
			// No point animating the orb against a hidden tab's battery.
			if ( document.hidden || self.open ) {
				self.fx.stop();
			} else {
				self.fx.start( 2500 );
			}
		} );

		this.bindViewport();
		this.maybeProactive();
	};

	Widget.prototype.bindPanel = function () {
		var self = this;

		this.log.addEventListener( 'scroll', function () {
			var log = self.log;
			self.pinned = log.scrollHeight - log.scrollTop - log.clientHeight < 48;
			self.queueFocus();
		}, { passive: true } );

		this.closeBtn.addEventListener( 'click', function () {
			self.toggle( false );
		} );

		this.resetBtn.addEventListener( 'click', function () {
			self.restart();
		} );

		this.composer.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			self.send( self.input.value );
		} );

		/*
		 * Every key event from the composer stays inside the widget. The composer lives
		 * in a shadow root, so the page sees our host element as the target, and any
		 * site listening for bare-letter shortcuts fires while a shopper is typing.
		 */
		[ 'keydown', 'keypress', 'keyup' ].forEach( function ( name ) {
			self.input.addEventListener( name, function ( event ) {
				/*
				 * Escape is handled here rather than let through: the listener that closes the
				 * panel is on the document and would never hear it once propagation stops.
				 */
				if ( 'keydown' === name && event.key === 'Escape' && self.open ) {
					self.toggle( false );
				}

				event.stopPropagation();
			} );
		} );

		this.input.addEventListener( 'keydown', function ( event ) {
			if ( event.key === 'Enter' && ! event.shiftKey ) {
				event.preventDefault();
				self.send( self.input.value );
			}
		} );

		this.input.addEventListener( 'input', function () {
			self.input.style.height = 'auto';
			self.input.style.height = Math.min( self.input.scrollHeight, 120 ) + 'px';
		} );

		if ( this.attachBtn ) {
			this.attachBtn.addEventListener( 'click', function () {
				self.file.click();
			} );

			this.file.addEventListener( 'change', function () {
				if ( self.file.files && self.file.files[ 0 ] ) {
					self.attachImage( self.file.files[ 0 ] );
				}
			} );
		}
	};

	Widget.prototype.maybeProactive = function () {
		if ( ! cfg.proactive || this.started ) {
			return;
		}

		var seen = false;
		try {
			seen = window.sessionStorage.getItem( 'niliNudge' ) === '1';
		} catch ( e ) {}

		if ( seen ) {
			return;
		}

		var self  = this;
		var delay = ( cfg.proactiveDelay || 12 ) * 1000;

		this.nudgeTimer = window.setTimeout( function () {
			if ( ! self.open && ! self.started ) {
				self.showNudge();
			}
		}, delay );
	};

	Widget.prototype.showNudge = function () {
		var self  = this;
		var nudge = el( 'div', 'np-nudge' );

		var text = el( 'button', 'np-nudge__text', cfg.proactiveText || S.proactive || '' );
		text.type = 'button';
		text.addEventListener( 'click', function () {
			self.dismissNudge();
			self.toggle( true );
		} );

		var close = el( 'button', 'np-nudge__close' );
		close.type = 'button';
		close.setAttribute( 'aria-label', S.close || 'Close' );
		close.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>';
		close.addEventListener( 'click', function ( e ) {
			e.stopPropagation();
			self.dismissNudge();
		} );

		nudge.appendChild( text );
		nudge.appendChild( close );
		this.nudge = nudge;
		this.wrap.appendChild( nudge );
		track( 'proactive' );
	};

	function phoneSheet( vv ) {
		var coarse = false;

		try {
			coarse = !! ( window.matchMedia && window.matchMedia( '(pointer: coarse)' ).matches );
		} catch ( e ) {}

		return !! vv && ( vv.width <= 560 || ( coarse && window.innerHeight <= 520 ) );
	}

	Widget.prototype.syncEnd = function () {
		if ( ! this.wrap || cfg.skin === 'halo' ) {
			return;
		}

		var doc   = document.documentElement;
		var total = Math.max( doc.scrollHeight, document.body ? document.body.scrollHeight : 0 );
		var y     = window.pageYOffset || doc.scrollTop || 0;
		var view  = window.innerHeight || doc.clientHeight || 0;
		var atEnd = phoneSheet( window.visualViewport || { width: window.innerWidth } ) && ! this.open && total > view + 200 && y + view >= total - 48;

		this.wrap.classList.toggle( 'np--at-end', atEnd );
	};

	Widget.prototype.dismissNudge = function () {
		if ( this.nudge && this.nudge.parentNode ) {
			this.nudge.parentNode.removeChild( this.nudge );
		}
		this.nudge = null;
		try {
			window.sessionStorage.setItem( 'niliNudge', '1' );
		} catch ( e ) {}
	};

	/**
	 * Keep the composer above the on-screen keyboard.
	 *
	 * On mobile the keyboard shrinks the visual viewport without changing the
	 * layout viewport, so a bottom-anchored panel ends up underneath it.
	 */
	Widget.prototype.bindViewport = function () {
		var contrastTimer = null;
		var self          = this;
		var recheck       = function () {
			clearTimeout( contrastTimer );
			contrastTimer = setTimeout( function () { self.syncContrast(); self.syncLift(); self.syncEnd(); }, 180 );
		};

		window.addEventListener( 'resize', recheck, { passive: true } );
		window.addEventListener( 'scroll', recheck, { passive: true } );

		var later = function ( event ) {
			if ( self.wrap && event.target && self.wrap.contains( event.target ) ) {
				return;
			}

			setTimeout( function () { self.syncLift(); }, 450 );
		};

		document.addEventListener( 'click', later, true );
		document.addEventListener( 'focusin', later, true );

		var vv = window.visualViewport;
		if ( ! vv ) {
			return;
		}

		var apply = function () { self.layoutSheet(); };

		vv.addEventListener( 'resize', apply );
		vv.addEventListener( 'scroll', apply );
		window.addEventListener( 'orientationchange', apply );
		this.applyViewport = apply;
	};

	Widget.prototype.layoutSheet = function () {
		var vv      = window.visualViewport;
		var overlap = vv ? Math.max( 0, window.innerHeight - vv.height - vv.offsetTop ) : 0;

		if ( vv ) {
			this.wrap.style.setProperty( '--np-keyboard', overlap + 'px' );
		}

		if ( ! this.panel ) {
			return;
		}

		var s = this.panel.style;

		var mobile = phoneSheet( vv );

		if ( ! this.open || ! mobile || cfg.skin === 'halo' ) {
			s.position = '';
			s.left = '';
			s.right = '';
			s.top = '';
			s.bottom = '';
			s.height = '';
			s.maxHeight = '';
			s.width = '';
			return;
		}

		var wide   = vv.width > 560;
		var kbOpen = overlap > 90;
		var h      = kbOpen
			? Math.max( wide ? 120 : 220, Math.round( vv.height - 12 ) )
			: Math.min( Math.round( vv.height - 20 ), Math.max( wide ? 200 : 360, Math.round( vv.height * ( wide ? 0.9 : 0.64 ) ) ) );

		s.position = 'fixed';
		s.left = wide ? 'auto' : '10px';
		s.right = '10px';
		s.width = wide ? Math.min( 480, Math.round( vv.width - 20 ) ) + 'px' : '';
		s.top = 'auto';
		s.bottom = kbOpen ? ( overlap + 6 ) + 'px' : 'calc(' + ( overlap + 10 ) + 'px + env(safe-area-inset-bottom, 0px))';
		s.height = h + 'px';
		s.maxHeight = 'none';
	};

	Widget.prototype.lockScroll = function ( on ) {
		try {
			var vv = window.visualViewport;
			document.documentElement.style.overflow = ( on && phoneSheet( vv ) ) ? 'hidden' : '';
		} catch ( e ) {}
	};

	Widget.prototype.toggle = function ( force ) {
		this.buildPanel();

		// The backdrop under the widget changes as the visitor scrolls, so the
		// ink is re-checked at the moment the panel is actually shown.
		var contrastSelf = this;
		requestAnimationFrame( function () { contrastSelf.syncContrast(); } );

		var active = this.root.activeElement || document.activeElement;
		var focusInside = !! ( this.open && active && this.panel.contains( active ) );

		this.open = typeof force === 'boolean' ? force : ! this.open;

		this.wrap.classList.toggle( 'np--open', this.open );
		this.panel.hidden = ! this.open;
		this.launcher.setAttribute( 'aria-expanded', this.open ? 'true' : 'false' );

		/*
		 * Only while the log is still empty, and never over a consent gate, which is
		 * drawn into the log and has to be answered before the composer will work.
		 */
		var gated = cfg.consent && ! this.hasConsent();

		if ( this.open && PRIMES && ! gated && ! this.log.childNodes.length ) {
			this.wrap.classList.add( 'np--primed' );
		} else if ( ! this.open ) {
			this.wrap.classList.remove( 'np--primed' );
		}

		if ( this.open ) {
			this.warm();
			this.fx.stop();
			this.ensureStarted();
			track( 'open' );
			reach( 'open' );

			this.layoutSheet();
			this.lockScroll( true );

			var self = this;
			var target = this.consentBtn && this.consentBtn.isConnected ? this.consentBtn : this.input;

			if ( CHROMELESS[ this.wrap.getAttribute( 'data-skin' ) ] ) {
				target.focus( { preventScroll: true } );
			} else {
				window.setTimeout( function () {
					target.focus();
				}, 220 );
			}
		} else {
			if ( ! document.hidden ) {
				this.fx.start( 3000 );
			}
			this.layoutSheet();
			this.lockScroll( false );

			if ( focusInside ) {
				this.launcher.focus( { preventScroll: true } );
			}
		}
	};

	Widget.prototype.ensureStarted = function () {
		if ( this.started ) {
			return;
		}
		this.started = true;

		if ( cfg.consent && ! this.hasConsent() ) {
			this.showConsent();
			return;
		}

		this.greet();
	};

	Widget.prototype.hasConsent = function () {
		try {
			return window.localStorage.getItem( STORAGE_CONSENT ) === '1';
		} catch ( e ) {
			return false;
		}
	};

	Widget.prototype.showConsent = function () {
		var self = this;
		var gate = el( 'div', 'np-consent' );

		gate.appendChild( el( 'h3', null, S.consentTitle || '' ) );
		gate.appendChild( el( 'p', null, S.consentBody || '' ) );

		if ( cfg.privacyUrl ) {
			var link = el( 'a', 'np-consent__link', S.privacyLink || 'Privacy policy' );
			link.href = cfg.privacyUrl;
			link.target = '_blank';
			link.rel = 'noopener nofollow';
			gate.appendChild( link );
		}

		var accept = el( 'button', 'np-btn', S.consentAccept || 'Continue' );
		accept.type = 'button';
		accept.addEventListener( 'click', function () {
			try {
				window.localStorage.setItem( STORAGE_CONSENT, '1' );
			} catch ( e ) {}

			gate.remove();
			self.greet();
			self.input.focus();
		} );

		gate.appendChild( accept );
		this.consentBtn = accept;
		this.log.appendChild( gate );
		this.composer.classList.add( 'np-composer--locked' );
	};

	Widget.prototype.greet = function () {
		this.composer.classList.remove( 'np-composer--locked' );

		if ( this.restore() ) {
			return;
		}

		/*
		 * Held back rather than written into a hidden log: a log with something in it
		 * is how this decides the conversation has started.
		 */
		if ( cfg.welcome && ! this.wrap.classList.contains( 'np--primed' ) ) {
			this.addMessage( 'assistant', renderMarkdown( cfg.welcome, false ) );
		}

		this.renderChips();
	};

	Widget.prototype.restore = function () {
		var self = this;
		var list = savedLog().filter( function ( item ) {
			return item && ( item.r === 'u' || item.r === 'a' ) && typeof item.t === 'string';
		} );

		if ( ! list.length ) {
			return false;
		}

		this.wrap.classList.remove( 'np--primed' );
		this.chips.innerHTML = '';

		if ( cfg.welcome ) {
			this.addMessage( 'assistant', renderMarkdown( cfg.welcome, false ) );
		}

		list.forEach( function ( item ) {
			if ( item.r === 'u' ) {
				self.addMessage( 'user', escapeHtml( item.t || ( item.p ? S.attach || '' : '' ) ) );
				self.lastQuestion = item.t;
			} else {
				self.addMessage( 'assistant', renderMarkdown( item.t, false ), item.c );
			}
		} );

		return true;
	};

	/**
	 * Leave the middle state: the transcript is about to have something in it.
	 *
	 * @return {void}
	 */
	Widget.prototype.unprime = function () {
		if ( ! this.wrap.classList.contains( 'np--primed' ) ) {
			return;
		}

		this.wrap.classList.remove( 'np--primed' );

		if ( cfg.welcome ) {
			this.addMessage( 'assistant', renderMarkdown( cfg.welcome, false ) );
		}
	};

	Widget.prototype.renderChips = function () {
		var self = this;
		this.chips.innerHTML = '';

		if ( ! cfg.suggestions || ! cfg.suggestions.length ) {
			return;
		}

		cfg.suggestions.forEach( function ( text ) {
			var chip = el( 'button', 'np-chip', text );
			chip.type = 'button';
			chip.addEventListener( 'click', function () {
				self.send( text );
			} );
			self.chips.appendChild( chip );
		} );
	};

	Widget.prototype.restart = function () {
		try {
			window.sessionStorage.removeItem( STORAGE_SESSION );
		} catch ( e ) {}

		forget();
		this.session = sessionId();
		this.log.innerHTML = '';
		this.clearImage();

		// Starting over goes back to where the shopper came in, not to an empty
		// transcript with a greeting stranded at the top of it.
		if ( PRIMES && ! ( cfg.consent && ! this.hasConsent() ) ) {
			this.wrap.classList.add( 'np--primed' );
		}

		this.greet();
	};

	/**
	 * Turn recommended products into a row of cards.
	 *
	 * The model answers in markdown, so a recommendation arrives as a link
	 * followed by an image, which the browser renders as a full-width
	 * photograph with a line of text above it. Three of those and the answer is
	 * a column of posters the shopper has to scroll past to reach the next
	 * sentence, which is the opposite of browsing.
	 *
	 * Grouped here rather than asked for in a different shape from the model,
	 * because the markdown has to stay readable to anything that is not this
	 * widget, the same answer goes into the transcript and the logs.
	 *
	 * Only run on a finished answer. Doing it mid-stream would rebuild the row
	 * on every fragment, and half a product is not a product.
	 */
	/**
	 * Take out any picture that does not load.
	 *
	 * The prompt tells the model never to invent an image address, but a rule in
	 * a prompt is a request rather than a guarantee, and an address can also
	 * simply stop working, a product deleted, an upload moved. Either way the
	 * shopper was shown a broken frame with alt text in it, which reads as the
	 * assistant being broken rather than a picture being missing.
	 *
	 * Removing it is the honest outcome: the answer still says everything it
	 * said, without a hole in the middle of it.
	 */
	function dropBrokenImages( scope ) {
		Array.prototype.forEach.call( scope.querySelectorAll( 'img' ), function ( img ) {
			img.addEventListener( 'error', function () {
				var card = img.closest( '.np-product' );

				// Inside a product card the frame is the picture, so the whole
				// card goes rather than leaving an empty square beside its name.
				if ( card ) {
					card.parentNode.removeChild( card );
					return;
				}

				if ( img.parentNode ) {
					img.parentNode.removeChild( img );
				}
			} );
		} );
	}

	function groupProducts( scope ) {
		if ( ! scope || scope.querySelector( '.np-products' ) ) {
			return;
		}

		dropBrokenImages( scope );

		// The meaningful node after this one, ignoring line breaks and the
		// whitespace the formatter leaves between tags.
		function next( node ) {
			var sibling = node.nextSibling;

			while ( sibling ) {
				if ( sibling.nodeType === 3 && ! sibling.textContent.trim() ) {
					sibling = sibling.nextSibling;
					continue;
				}

				if ( sibling.nodeType === 1 && sibling.tagName === 'BR' ) {
					sibling = sibling.nextSibling;
					continue;
				}

				return sibling;
			}

			return null;
		}

		var found = [];

		Array.prototype.forEach.call( scope.querySelectorAll( 'a' ), function ( link ) {
			var image = next( link );

			if ( image && image.nodeType === 1 && image.tagName === 'IMG' ) {
				found.push( { link: link, image: image } );
			}
		} );

		if ( ! found.length ) {
			return;
		}

		// Consecutive recommendations belong in one row; a product mentioned
		// again further down, after a paragraph of prose, is its own row.
		var runs = [];
		var run  = [ found[0] ];

		for ( var i = 1; i < found.length; i++ ) {
			if ( next( found[ i - 1 ].image ) === found[ i ].link ) {
				run.push( found[ i ] );
			} else {
				runs.push( run );
				run = [ found[ i ] ];
			}
		}

		runs.push( run );

		runs.forEach( function ( group ) {
			var rail = el( 'div', 'np-products' );

			group.forEach( function ( product ) {
				var card = el( 'a', 'np-product' );
				card.href = product.link.getAttribute( 'href' );
				card.rel = 'nofollow';

				var frame = el( 'span', 'np-product__frame' );
				product.image.className = 'np-product__img';
				frame.appendChild( product.image );

				card.appendChild( frame );
				card.appendChild( el( 'span', 'np-product__name', product.link.textContent ) );
				rail.appendChild( card );
			} );

			var anchor = group[0].link;
			anchor.parentNode.insertBefore( rail, anchor );
			carousel( rail );

			group.forEach( function ( product ) {
				var br = product.link.nextSibling;

				if ( br && br.nodeType === 1 && br.tagName === 'BR' ) {
					br.parentNode.removeChild( br );
				}

				product.link.parentNode.removeChild( product.link );
			} );
		} );
	}

	function carousel( rail ) {
		var cards = rail.children;
		var ticking = false;

		function active() {
			return window.getComputedStyle( rail ).getPropertyValue( '--np-coverflow' ).trim() === '1';
		}

		function mark() {
			var box = rail.getBoundingClientRect();
			var middle = box.left + box.width / 2;
			var best = null;
			var bestGap = Infinity;

			Array.prototype.forEach.call( cards, function ( card ) {
				var r = card.getBoundingClientRect();
				var gap = Math.abs( r.left + r.width / 2 - middle );

				if ( gap < bestGap ) {
					bestGap = gap;
					best = card;
				}
			} );

			Array.prototype.forEach.call( cards, function ( card ) {
				card.classList.toggle( 'is-center', card === best );
			} );
		}

		function center( card, smooth ) {
			rail.scrollTo( {
				left: card.offsetLeft - ( rail.clientWidth - card.offsetWidth ) / 2,
				behavior: smooth ? 'smooth' : 'auto'
			} );
		}

		rail.addEventListener( 'scroll', function () {
			if ( ticking ) {
				return;
			}

			ticking = true;
			window.requestAnimationFrame( function () {
				ticking = false;
				mark();
			} );
		}, { passive: true } );

		rail.addEventListener( 'click', function ( event ) {
			var card = event.target.closest( '.np-product' );

			if ( card && active() && ! card.classList.contains( 'is-center' ) ) {
				event.preventDefault();
				center( card, true );
			}
		} );

		window.requestAnimationFrame( function () {
			if ( active() && cards.length ) {
				center( cards[ Math.floor( ( cards.length - 1 ) / 2 ) ], false );
			}

			mark();
		} );
	}

	Widget.prototype.addMessage = function ( role, html, cards ) {
		var row = el( 'div', 'np-msg np-msg--' + role );
		var bubble = el( 'div', 'np-bubble' );

		bubble.innerHTML = html;
		this.fillCards( bubble, cards );
		groupProducts( bubble );
		row.appendChild( bubble );
		this.log.appendChild( row );
		this.scroll();

		return bubble;
	};

	Widget.prototype.scroll = function () {
		if ( this.pinned !== false ) {
			this.log.scrollTop = this.log.scrollHeight;
		}

		this.queueFocus();
	};

	Widget.prototype.queueFocus = function () {
		var self = this;

		if ( this.focusQueued || this.wrap.getAttribute( 'data-skin' ) !== 'quiet' ) {
			return;
		}

		this.focusQueued = true;

		window.requestAnimationFrame( function () {
			self.focusQueued = false;
			self.focusLines();
		} );
	};

	Widget.prototype.focusLines = function () {
		var box = this.log.getBoundingClientRect();

		if ( ! box.height ) {
			return;
		}

		var units = [];

		Array.prototype.forEach.call( this.log.children, function ( row ) {
			var bubble = row.querySelector( '.np-bubble' );

			if ( bubble && row.classList.contains( 'np-msg--assistant' ) && bubble.children.length ) {
				Array.prototype.forEach.call( bubble.children, function ( part ) {
					if ( part.tagName === 'UL' || part.tagName === 'OL' ) {
						Array.prototype.forEach.call( part.children, function ( item ) {
							units.push( item );
						} );
					} else if ( part.tagName !== 'BR' ) {
						units.push( part );
					}
				} );
			} else {
				units.push( bubble || row );
			}
		} );

		units.forEach( function ( unit ) {
			var r = unit.getBoundingClientRect();
			var rise = ( box.bottom - ( r.top + r.height / 2 ) ) / box.height;
			var depth = Math.max( 0, Math.min( 1, ( rise - 0.45 ) / 0.55 ) );

			unit.classList.add( 'np-unit' );
			unit.style.setProperty( '--np-depth', depth.toFixed( 3 ) );
		} );
	};

	/* ---------------------------------------------------------------------
	 * Image handling
	 * ------------------------------------------------------------------ */

	Widget.prototype.attachImage = function ( file ) {
		var self = this;

		if ( ! /^image\/(jpeg|png|webp|gif)$/.test( file.type ) ) {
			this.notice( S.imageType );
			return;
		}

		if ( file.size > 15 * 1024 * 1024 ) {
			this.notice( S.imageTooBig );
			return;
		}

		this.downscale( file ).then( function ( dataUrl ) {
			self.image = dataUrl;
			self.preview.hidden = false;
			self.preview.innerHTML = '';

			var thumb = el( 'img', 'np-preview__img' );
			thumb.src = dataUrl;
			thumb.alt = '';
			self.preview.appendChild( thumb );

			var remove = el( 'button', 'np-preview__remove' );
			remove.type = 'button';
			remove.setAttribute( 'aria-label', S.removeImage || 'Remove photo' );
			remove.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>';
			remove.addEventListener( 'click', function () {
				self.clearImage();
			} );
			self.preview.appendChild( remove );
		} ).catch( function () {
			self.notice( S.error );
		} );
	};

	/**
	 * Redraw the photo at a sane size before upload.
	 *
	 * Re-encoding through a canvas also drops EXIF, which is where phone
	 * cameras record GPS coordinates, so this is a privacy step as much as a
	 * bandwidth one.
	 */
	Widget.prototype.downscale = function ( file ) {
		return new Promise( function ( resolve, reject ) {
			var reader = new FileReader();

			reader.onerror = reject;
			reader.onload = function () {
				var img = new Image();

				img.onerror = reject;
				img.onload = function () {
					var max = 1024;
					var scale = Math.min( 1, max / Math.max( img.width, img.height ) );
					var w = Math.max( 1, Math.round( img.width * scale ) );
					var h = Math.max( 1, Math.round( img.height * scale ) );

					var canvas = document.createElement( 'canvas' );
					canvas.width = w;
					canvas.height = h;

					var ctx = canvas.getContext( '2d' );
					ctx.drawImage( img, 0, 0, w, h );

					resolve( canvas.toDataURL( 'image/jpeg', 0.82 ) );
				};

				img.src = reader.result;
			};

			reader.readAsDataURL( file );
		} );
	};

	Widget.prototype.clearImage = function () {
		this.image = null;
		this.preview.hidden = true;
		this.preview.innerHTML = '';

		if ( this.file ) {
			this.file.value = '';
		}
	};

	/* ---------------------------------------------------------------------
	 * Networking
	 * ------------------------------------------------------------------ */

	/**
	 * A REST nonce is only worth sending if it is fresh, and on a site behind a
	 * CDN we cannot assume it is. The nonce printed into the page is minted when
	 * the HTML is rendered; Cloudflare then serves that HTML to everyone for as
	 * long as the cache entry lives. Nonces tick on a 12-hour window, so a page
	 * cached yesterday hands every visitor a nonce that WordPress rejects.
	 *
	 * `cache: 'no-store'` does not save us either, that instructs the browser,
	 * not the edge. A CDN told to cache everything will still answer from its
	 * own copy. The only thing an intermediary cannot serve stale is a URL it
	 * has never seen, hence the cache-buster.
	 */
	Widget.prototype.refreshNonce = function () {
		var self = this;
		var url  = cfg.restUrl + '/session';

		url += ( url.indexOf( '?' ) === -1 ? '?' : '&' ) + '_=' + Date.now();

		return fetch( url, {
			credentials: 'same-origin',
			cache: 'no-store',
			headers: { 'X-Requested-With': 'XMLHttpRequest' }
		} ).then( function ( response ) {
			return response.json();
		} ).then( function ( data ) {
			// An empty nonce is a valid outcome, and a safer one than a stale
			// nonce: see authHeaders().
			self.nonce = ( data && data.nonce ) || '';
			return self.nonce;
		} ).catch( function () {
			return self.nonce;
		} );
	};

	/**
	 * WordPress rejects a request carrying a bad nonce ("Cookie check failed")
	 * but accepts one carrying no nonce at all, it simply treats the caller as
	 * logged out. Chat is a public endpoint, so omitting a nonce we do not trust
	 * costs a signed-in visitor their order lookups and costs everyone else
	 * nothing, whereas sending it breaks the widget outright.
	 *
	 * Degrading beats failing, so when in doubt we send nothing.
	 */
	Widget.prototype.authHeaders = function ( base ) {
		var headers = base || {};

		if ( this.nonce ) {
			headers['X-WP-Nonce'] = this.nonce;
		}

		return headers;
	};

	Widget.prototype.notice = function ( text ) {
		if ( ! text ) {
			return;
		}
		this.addMessage( 'system', escapeHtml( text ) );
	};

	Widget.prototype.send = function ( raw ) {
		var text = String( raw || '' ).trim();

		if ( this.busy || ( ! text && ! this.image ) ) {
			return;
		}

		// Typing before consent should surface the gate, not silently do
		// nothing. Anything that swallows a keystroke reads as a broken widget.
		if ( cfg.consent && ! this.hasConsent() ) {
			this.ensureStarted();

			if ( this.consentBtn && this.consentBtn.isConnected ) {
				this.consentBtn.focus();
			}

			return;
		}

		this.busy = true;
		this.pinned = true;
		this.sendBtn.disabled = true;
		this.unprime();
		this.chips.innerHTML = '';
		this.lastQuestion = text;
		this.answerId = '';
		this.basket = null;
		this.cards = [];
		track( 'message', { image: !! this.image } );

		var userHtml = escapeHtml( text || '' );
		if ( this.image ) {
			userHtml = '<img class="np-sent-img" src="' + escapeHtml( this.image ) + '" alt="">' +
				( userHtml ? '<span>' + userHtml + '</span>' : '' );
		}

		this.addMessage( 'user', userHtml );
		remember( { r: 'u', t: text, p: !! this.image } );

		this.input.value = '';
		this.input.style.height = 'auto';

		var image = this.image;
		this.clearImage();

		var bubble = this.addMessage( 'assistant', '<span class="np-typing"><i></i><i></i><i></i></span>' );

		this.fx.setAmplitude( 1 );
		this.stream( text, image, bubble, true );
	};

	Widget.prototype.stream = function ( text, image, bubble, allowRetry ) {
		var self = this;
		var buffer = '';
		var pending = '';
		var painting = false;
		var settled = false;

		var settle = function () {
			settled = true;
		};

		var paint = function () {
			if ( painting || settled ) {
				return;
			}
			painting = true;

			window.requestAnimationFrame( function () {
				painting = false;

				if ( settled ) {
					return;
				}

				bubble.innerHTML = renderMarkdown( buffer, true );
				self.scroll();
			} );
		};

		self.warm().then( function () {
			return fetch( cfg.restUrl + '/chat', {
				method: 'POST',
				credentials: 'same-origin',
				headers: self.authHeaders( {
					'Content-Type': 'application/json'
				} ),
				body: JSON.stringify( {
					message: text,
					session_id: self.session,
					stream: true,
					image: image || '',
					page_url: cfg.pageUrl || window.location.href
				} )
			} );
		} ).then( function ( response ) {
			/*
			 * Only the two codes that actually mean a rejected nonce trigger the retry.
			 * Retrying on any 403 throws away the very credential that would have
			 * identified the owner, so the second attempt cannot succeed.
			 */
			if ( ( response.status === 403 || response.status === 401 ) && allowRetry ) {
				return response.clone().json().catch( function () {
					return {};
				} ).then( function ( body ) {
					var code = body && body.code;
					var nonceProblem = code === 'nili_stale_nonce' || code === 'rest_cookie_invalid_nonce';

					if ( ! nonceProblem ) {
						// Something else refused us. Say so rather than
						// silently trying again with less credentials.
						throw new Error( ( body && body.message ) || S.error );
					}

					var stale = self.nonce;

					return self.refreshNonce().then( function ( fresh ) {
						// A refresh that returns the same nonce came from a
						// cache too, so replaying it would fail identically.
						// Going on as a guest is allowed for chat, and beats
						// showing a cookie error.
						if ( fresh === stale ) {
							self.nonce = '';
						}

						self.stream( text, image, bubble, false );
						return null;
					} );
				} );
			}

			if ( ! response.ok ) {
				return response.json().catch( function () {
					return null;
				} ).then( function ( body ) {
					if ( body && body.message && body.data && body.data.calm ) {
						self.calm( bubble, body.message );
						return null;
					}

					throw new Error( ( body && body.message ) || S.error );
				} );
			}

			if ( ! response.body || ! response.body.getReader ) {
				// No streaming support in this browser; take the whole body.
				return response.text().then( function ( raw ) {
					self.consume( raw, bubble, function ( t ) {
						buffer = t;
					}, paint, settle );
					settle();
					self.finish( bubble, buffer );
					return null;
				} );
			}

			var reader = response.body.getReader();
			var decoder = new TextDecoder();

			var pump = function () {
				return reader.read().then( function ( result ) {
					if ( result.done ) {
						settle();
						self.finish( bubble, buffer );
						return null;
					}

					pending += decoder.decode( result.value, { stream: true } );

					var parts = pending.split( '\n\n' );
					pending = parts.pop();

					parts.forEach( function ( chunk ) {
						var event = self.parseEvent( chunk );
						if ( ! event ) {
							return;
						}

						if ( event.name === 'delta' && event.data && event.data.t ) {
							if ( ! buffer ) {
								bubble.innerHTML = '';
							}
							buffer += event.data.t;
							paint();
							return;
						}

						if ( event.name === 'error' ) {
							if ( event.data && event.data.calm && event.data.message ) {
								settle();
								self.calm( bubble, event.data.message );
								buffer = '';
								return;
							}

							self.fail( bubble, ( event.data && event.data.message ) || S.error );
							buffer = '';
							return;
						}

						if ( event.name === 'done' && event.data ) {
						self.lastGrounded = event.data.grounded !== false;
						self.cards = Array.isArray( event.data.cards ) ? event.data.cards : [];
						self.basket = event.data.basket || null;
						self.answerId = event.data.answer_id || '';
						track( 'answer', { grounded: self.lastGrounded } );
					}

					if ( event.name === 'done' && event.data && event.data.html ) {
							// Swap the optimistic render for the server's
							// sanitised HTML before anything is interactive.
							settle();
							bubble.innerHTML = event.data.html;
							self.fillCards( bubble, self.cards );
							groupProducts( bubble );
							buffer = event.data.text || buffer;
							self.scroll();
						}
					} );

					return pump();
				} );
			};

			return pump();
		} ).catch( function ( error ) {
			self.fail( bubble, error && error.message ? error.message : S.error );
		} );
	};

	Widget.prototype.parseEvent = function ( chunk ) {
		var name = '';
		var data = '';

		chunk.split( '\n' ).forEach( function ( line ) {
			if ( line.indexOf( 'event:' ) === 0 ) {
				name = line.slice( 6 ).trim();
			} else if ( line.indexOf( 'data:' ) === 0 ) {
				data += line.slice( 5 ).trim();
			}
		} );

		if ( ! name || ! data ) {
			return null;
		}

		try {
			return { name: name, data: JSON.parse( data ) };
		} catch ( e ) {
			return null;
		}
	};

	Widget.prototype.consume = function ( raw, bubble, setBuffer, paint, settle ) {
		var self = this;
		var text = '';

		raw.split( '\n\n' ).forEach( function ( chunk ) {
			var event = self.parseEvent( chunk );
			if ( event && event.name === 'delta' && event.data && event.data.t ) {
				text += event.data.t;
			}
			if ( event && event.name === 'done' && event.data && event.data.html ) {
				self.cards = Array.isArray( event.data.cards ) ? event.data.cards : [];
				bubble.innerHTML = event.data.html;
				self.fillCards( bubble, self.cards );

				if ( settle ) {
					settle();
				}
			}
			if ( event && event.name === 'done' && event.data ) {
				self.basket = event.data.basket || null;
				self.answerId = event.data.answer_id || '';
			}
		} );

		setBuffer( text );
		paint();
	};

	Widget.prototype.calm = function ( bubble, message ) {
		bubble.innerHTML = renderMarkdown( String( message || '' ), false );
		bubble.setAttribute( 'data-np-calm', '' );
		this.release();
		this.scroll();
	};

	Widget.prototype.fail = function ( bubble, message ) {
		bubble.innerHTML = '<span class="np-error">' + escapeHtml( message ) + '</span>';
		this.release();
		this.scroll();
	};

	Widget.prototype.finish = function ( bubble, text ) {
		if ( ! bubble.innerHTML || bubble.querySelector( '.np-typing' ) ) {
			bubble.innerHTML = '<span class="np-error">' + escapeHtml( S.error || '' ) + '</span>';
			this.release();
			return;
		}

		if ( ! bubble.querySelector( '.np-error' ) && ! bubble.hasAttribute( 'data-np-calm' ) ) {
			remember( this.cards && this.cards.length ? { r: 'a', t: String( text || '' ), c: this.cards } : { r: 'a', t: String( text || '' ) } );

			if ( this.basket && this.basket.added ) {
				refreshShopBasket();
				this.addBasketLinks( bubble, this.basket );
			}

			this.addFeedback( bubble, this.answerId );

			/*
			 * The flag is decided on the server from how well the catalogue matched; the
			 * browser has no way to know that.
			 */
			if ( cfg.handoff && this.lastGrounded === false ) {
				this.offerHuman( bubble );
			}
		}

		this.basket = null;
		this.cards = [];
		this.release();
	};

	Widget.prototype.fillCards = function ( scope, cards ) {
		var self = this;
		var holders = scope ? scope.querySelectorAll( '.np-cards' ) : [];
		var list = Array.isArray( cards ) ? cards : [];

		Array.prototype.forEach.call( holders, function ( holder ) {
			if ( holder.childNodes.length ) {
				return;
			}

			( holder.getAttribute( 'data-np-cards' ) || '' ).split( ',' ).forEach( function ( at ) {
				var card = self.buildCard( list[ parseInt( at, 10 ) ] );

				if ( card ) {
					holder.appendChild( card );
				}
			} );

			if ( ! holder.childNodes.length && holder.parentNode ) {
				holder.parentNode.removeChild( holder );
			}
		} );
	};

	Widget.prototype.buildCard = function ( data ) {
		var self = this;

		if ( ! data || typeof data !== 'object' ) {
			return null;
		}

		var url = ownUrl( data.url );
		var name = String( data.name || '' );

		if ( ! url || ! name ) {
			return null;
		}

		var card = el( 'div', 'np-card' );
		var image = String( data.image || '' );

		if ( image && /^https?:\/\//i.test( image ) && imageAllowed( image ) ) {
			var frame = el( 'a', 'np-card__frame' );
			frame.href = url;
			frame.tabIndex = -1;
			frame.setAttribute( 'aria-hidden', 'true' );

			var img = el( 'img', 'np-card__img' );
			img.src = image;
			img.alt = '';
			img.loading = 'lazy';
			img.decoding = 'async';
			img.addEventListener( 'error', function () {
				if ( frame.parentNode ) {
					frame.parentNode.removeChild( frame );
				}
				card.classList.add( 'np-card--plain' );
			} );

			frame.appendChild( img );
			card.appendChild( frame );
		} else {
			card.classList.add( 'np-card--plain' );
		}

		var body = el( 'div', 'np-card__body' );
		var title = el( 'a', 'np-card__name', name );
		title.href = url;
		title.rel = 'nofollow';
		body.appendChild( title );

		if ( data.reason ) {
			body.appendChild( el( 'p', 'np-card__why', String( data.reason ) ) );
		}

		var meta = el( 'div', 'np-card__meta' );

		if ( data.price ) {
			meta.appendChild( el( 'span', 'np-card__price', String( data.price ) ) );
		}

		if ( data.was ) {
			var was = el( 's', 'np-card__was', String( data.was ) );
			was.setAttribute( 'aria-label', ( S.wasPrice || 'Original price' ) + ': ' + String( data.was ) );
			meta.appendChild( was );
		}

		var stockText = { 'in': S.inStock, out: S.outOfStock, backorder: S.onBackorder }[ data.stock ];

		if ( stockText ) {
			meta.appendChild( el( 'span', 'np-card__stock np-card__stock--' + data.stock, stockText ) );
		}

		if ( meta.childNodes.length ) {
			body.appendChild( meta );
		}

		var acts = el( 'div', 'np-card__acts' );
		var productId = parseInt( data.id, 10 );

		if ( data.buy === 'add' && productId > 0 ) {
			var add = el( 'button', 'np-card__btn np-card__btn--main', S.addToBasket || 'Add to basket' );
			add.type = 'button';
			add.addEventListener( 'click', function () {
				self.addFromCard( add, productId, acts );
			} );
			acts.appendChild( add );
		} else if ( data.buy === 'options' ) {
			var choose = el( 'a', 'np-card__btn np-card__btn--main', S.chooseOptions || 'Choose options' );
			choose.href = url;
			acts.appendChild( choose );
		}

		if ( data.buy !== 'options' ) {
			var view = el( 'a', 'np-card__btn', S.viewProduct || 'View' );
			view.href = url;
			view.rel = 'nofollow';
			acts.appendChild( view );
		}

		body.appendChild( acts );
		card.appendChild( body );

		return card;
	};

	Widget.prototype.addFromCard = function ( button, productId, acts ) {
		var self = this;

		if ( button.disabled ) {
			return;
		}

		var label = button.textContent;
		button.disabled = true;
		button.textContent = S.adding || label;

		this.warm().then( function () {
			return fetch( cfg.restUrl + '/basket', {
				method: 'POST',
				credentials: 'same-origin',
				headers: self.authHeaders( { 'Content-Type': 'application/json' } ),
				body: JSON.stringify( { product: productId } )
			} );
		} ).then( function ( response ) {
			return response.ok ? response.json() : null;
		} ).then( function ( body ) {
			if ( ! body || ! body.added ) {
				throw new Error( 'not added' );
			}

			button.textContent = S.added || 'Added';
			button.classList.add( 'np-card__btn--done' );
			refreshShopBasket();
			track( 'basket_add', { from: 'card' } );

			var cart = ownUrl( body.cart_url );

			if ( cart && acts && ! acts.querySelector( '.np-card__basket' ) ) {
				var go = el( 'a', 'np-card__btn np-card__basket', S.viewBasket || 'View basket' );
				go.href = cart;
				acts.appendChild( go );
			}
		} ).catch( function () {
			button.textContent = S.addFailed || label;
			window.setTimeout( function () {
				button.textContent = label;
				button.disabled = false;
			}, 2400 );
		} );
	};

	Widget.prototype.addBasketLinks = function ( bubble, basket ) {
		var row = el( 'div', 'np-basket-links' );
		row.style.cssText = 'display:flex;flex-wrap:wrap;gap:7px;margin-top:10px';

		( Array.isArray( basket.buttons ) ? basket.buttons : [] ).forEach( function ( button ) {
			var url = ownUrl( button && button.url );

			if ( ! url || ! button.label ) {
				return;
			}

			var link = el( 'a', 'np-chip', String( button.label ) );
			link.href = url;
			link.style.textDecoration = 'none';
			row.appendChild( link );
		} );

		if ( row.childNodes.length ) {
			bubble.appendChild( row );
		}
	};


	/**
	 * Offer to pass the question to a person.
	 *
	 * Shown as a card under the answer rather than as a message, because it is
	 * an offer from the shop rather than something the assistant said. Nothing
	 * is sent until the shopper presses the button, and the email field is
	 * optional, plenty of people want the shop to see the question without
	 * handing over a way to be contacted, and refusing them would mean the
	 * merchant never learns what was asked.
	 */
	Widget.prototype.offerHuman = function ( bubble ) {
		var self = this;
		var question = this.lastQuestion;

		if ( ! question ) {
			return;
		}

		var card = el( 'div', 'np-handoff' );
		card.appendChild( el( 'p', 'np-handoff__ask', S.handoffOffer || '' ) );

		var yes = el( 'button', 'np-handoff__yes', S.handoffYes || 'Yes' );
		yes.type = 'button';
		card.appendChild( yes );

		yes.addEventListener( 'click', function () {
			card.innerHTML = '';

			var email = el( 'input', 'np-handoff__field' );
			email.type = 'email';
			email.placeholder = S.handoffEmail || '';
			email.setAttribute( 'aria-label', S.handoffEmail || '' );

			var note = el( 'textarea', 'np-handoff__field' );
			note.rows = 2;
			note.placeholder = S.handoffNote || '';
			note.setAttribute( 'aria-label', S.handoffNote || '' );

			var send = el( 'button', 'np-handoff__yes', S.handoffSend || 'Send' );
			send.type = 'button';

			card.appendChild( email );
			card.appendChild( note );
			card.appendChild( send );
			self.scroll();

			send.addEventListener( 'click', function () {
				send.disabled = true;

				self.post( '/handoff', {
					question: question,
					reply_to: email.value,
					note: note.value,
					page_url: cfg.pageUrl || window.location.href,
					session_id: self.session
				} ).then( function ( ok ) {
					card.innerHTML = '';
					card.appendChild(
						el( 'p', 'np-handoff__ask', ( ok ? S.handoffSent : S.handoffFailed ) || '' )
					);

					if ( ok ) {
						track( 'enquiry', { withEmail: !! email.value } );
					} else {
						send.disabled = false;
					}
				} );
			} );
		} );

		bubble.appendChild( card );
		this.scroll();
	};

	/**
	 * POST to one of our own routes, resolving true only on a real success.
	 */
	Widget.prototype.post = function ( path, payload ) {
		var self = this;

		return this.warm().then( function () {
			return fetch( cfg.restUrl + path, {
				method: 'POST',
				credentials: 'same-origin',
				headers: self.authHeaders( { 'Content-Type': 'application/json' } ),
				body: JSON.stringify( payload )
			} );
		} ).then( function ( response ) {
			return response.ok;
		} ).catch( function () {
			return false;
		} );
	};

	Widget.prototype.release = function () {
		this.fx.setAmplitude( 0 );
		this.busy = false;
		this.sendBtn.disabled = false;
		this.scroll();
	};

	Widget.prototype.addFeedback = function ( bubble, answerId ) {
		var self = this;
		var bar = el( 'div', 'np-feedback' );

		[ 1, -1 ].forEach( function ( rating ) {
			var btn = el( 'button', 'np-feedback__btn' );
			btn.type = 'button';
			btn.title = rating === 1 ? ( S.helpful || '' ) : ( S.notHelpful || '' );
			btn.setAttribute( 'aria-label', btn.title );
			btn.innerHTML = rating === 1
				? '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 10v10H4V10zM7 10l4-7a2 2 0 0 1 3 2l-1 5h5a2 2 0 0 1 2 2.4l-1.3 6A2 2 0 0 1 16.7 20H7z"/></svg>'
				: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M17 14V4h3v10zM17 14l-4 7a2 2 0 0 1-3-2l1-5H6a2 2 0 0 1-2-2.4l1.3-6A2 2 0 0 1 7.3 4H17z"/></svg>';

			btn.addEventListener( 'click', function () {
				self.rate( rating, answerId, bar );
			} );

			bar.appendChild( btn );
		} );

		bubble.appendChild( bar );
	};

	Widget.prototype.rate = function ( rating, answerId, bar ) {
		var self = this;
		var buttons = bar.querySelectorAll( 'button' );
		var payload = {
			session_id: this.session,
			rating: rating,
			answer_id: answerId || '',
			page_url: cfg.pageUrl || window.location.href
		};

		var active = this.root.activeElement || document.activeElement;
		var hadFocus = !! ( active && bar.contains( active ) );

		Array.prototype.forEach.call( buttons, function ( btn ) {
			btn.disabled = true;
		} );

		var old = bar.querySelector( '.np-feedback__thanks' );

		if ( old ) {
			bar.removeChild( old );
		}

		this.post( '/feedback', payload ).then( function ( ok ) {
			if ( ok ) {
				return true;
			}

			return self.refreshNonce().then( function () {
				return self.post( '/feedback', payload );
			} );
		} ).then( function ( ok ) {
			if ( ok ) {
				bar.innerHTML = '';
				bar.appendChild( el( 'span', 'np-feedback__thanks', S.thanks || '' ) );

				if ( hadFocus && self.open ) {
					self.input.focus( { preventScroll: true } );
				}

				return;
			}

			Array.prototype.forEach.call( buttons, function ( btn ) {
				btn.disabled = false;
			} );
			bar.appendChild( el( 'span', 'np-feedback__thanks', S.ratingFailed || '' ) );

			if ( hadFocus && buttons[0] ) {
				buttons[0].focus( { preventScroll: true } );
			}
		} );
	};

	/* ------------------------------------------------------------------ */

	var booted = false;

	function boot() {
		if ( booted ) {
			return;
		}
		if ( ! document.body ) {
			window.setTimeout( boot, 50 );
			return;
		}

		booted = true;
		dropForeignLog();
		new Widget();

		if ( cfg.reach > 0 && Math.random() < 1 / cfg.reach ) {
			reach( 'view' );
		}
	}

	function midConversation() {
		try {
			return ( window.sessionStorage.getItem( STORAGE_LOG ) || '[]' ) !== '[]';
		} catch ( e ) {
			return false;
		}
	}

	function whenIdle() {
		if ( window.requestIdleCallback ) {
			window.requestIdleCallback( boot, { timeout: 2000 } );
		} else {
			window.setTimeout( boot, 200 );
		}
	}

	if ( midConversation() || cfg.preview ) {
		if ( document.readyState === 'loading' ) {
			document.addEventListener( 'DOMContentLoaded', boot );
		} else {
			boot();
		}
	} else {
		if ( document.readyState === 'complete' ) {
			whenIdle();
		} else {
			window.addEventListener( 'load', whenIdle );
		}
		window.setTimeout( boot, 4000 );
	}
} )();
