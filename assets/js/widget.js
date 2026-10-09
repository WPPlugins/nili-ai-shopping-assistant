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
	var CHROMELESS = { halo: true };

	/*
	 * Skins with a middle state between shut and open: the bar stays where it is
	 * and gains question chips, and the transcript arrives only once there is one.
	 */
	var PRIMES = cfg.skin === 'quiet' && cfg.launcherStyle === 'bar';

	var STORAGE_SESSION = 'niliSession';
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

		var blocks = source.split( /\n{2,}/ );
		var html = '';

		blocks.forEach( function ( block ) {
			block = block.trim();
			if ( ! block ) {
				return;
			}

			var lines = block.split( '\n' );
			var bullets = lines.every( function ( line ) {
				return /^\s*(?:[-*]|\d+\.)\s+/.test( line );
			} );

			if ( bullets ) {
				var ordered = /^\s*\d+\.\s+/.test( lines[ 0 ] );
				var items = lines.map( function ( line ) {
					return '<li>' + inline( escapeHtml( line.replace( /^\s*(?:[-*]|\d+\.)\s+/, '' ) ) ) + '</li>';
				} ).join( '' );

				html += ordered ? '<ol>' + items + '</ol>' : '<ul>' + items + '</ul>';
				return;
			}

			html += '<p>' + inline( escapeHtml( block ).replace( /\n/g, '<br>' ) ) + '</p>';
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
					: label;
			}

			return clean && label ? stash( '<a href="' + escapeHtml( clean ) + '" rel="nofollow">' + label + '</a>' ) : label;
		} );

		out = out.replace( /\*\*([^*]+)\*\*/g, '<strong>$1</strong>' );
		out = out.replace( /\*([^*\n]+)\*/g, '<em>$1</em>' );

		return out.replace( /\u001A(\d+)\u001A/g, function ( m, i ) {
			return tokens[ +i ] || '';
		} );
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

	function sessionId() {
		var stored;
		try {
			stored = window.sessionStorage.getItem( STORAGE_SESSION );
		} catch ( e ) {}

		if ( stored ) {
			return stored;
		}

		var bytes = new Uint8Array( 16 );
		( window.crypto || window.msCrypto ).getRandomValues( bytes );

		var id = Array.prototype.map.call( bytes, function ( b ) {
			return ( '0' + b.toString( 16 ) ).slice( -2 );
		} ).join( '' );

		try {
			window.sessionStorage.setItem( STORAGE_SESSION, id );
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
		this.mode = mode === 'orb' ? 'orb' : 'dots';
		this.hue = 250;
		this.running = false;
		this.amp = 0;
		this.target = 0;
		this.t = 0;
		this.frame = null;
		this.size = 60;
		this.dots = null;
	}

	Aura.prototype.setAmplitude = function ( value ) {
		this.target = Math.max( 0, Math.min( 1, value ) );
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

	Aura.prototype.start = function () {
		if ( this.running ) {
			return;
		}
		this.running = true;
		this.resize();
		if ( ! this.dots ) {
			this.seed();
		}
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

	/*
	 * The Nili orb: the mark under a bead of liquid glass. Neutral frosted glass
	 * with a faint brand refraction drifting inside it, the eight-point mark in
	 * the centre, and a sheen that brightens while the assistant is writing.
	 * No drawn rim, so the glass sits on the page rather than in a ring.
	 */
	Aura.prototype.drawOrb = function ( ctx, size, mid ) {
		var t = this.t, amp = this.amp;

		ctx.save();
		ctx.beginPath();
		ctx.arc( mid, mid, mid - 0.5, 0, Math.PI * 2 );
		ctx.clip();

		// Frosted base.
		var base = ctx.createRadialGradient( mid, mid * 0.85, size * 0.08, mid, mid, mid );
		base.addColorStop( 0, 'rgba(233,240,249,0.82)' );
		base.addColorStop( 1, 'rgba(205,219,237,0.62)' );
		ctx.fillStyle = base;
		ctx.fillRect( 0, 0, size, size );

		// Brand refraction, drifting slowly under the glass.
		var d1 = Math.sin( t * 34 ), d2 = Math.cos( t * 26 );
		ctx.filter = 'blur(' + ( size * 0.09 ) + 'px)';
		var g1 = ctx.createRadialGradient(
			mid + d1 * size * 0.12, mid + d2 * size * 0.10, 0,
			mid + d1 * size * 0.12, mid + d2 * size * 0.10, size * 0.42
		);
		g1.addColorStop( 0, 'rgba(47,167,161,0.34)' );
		g1.addColorStop( 1, 'rgba(47,167,161,0)' );
		ctx.fillStyle = g1;
		ctx.fillRect( 0, 0, size, size );
		ctx.filter = 'none';

		// The mark: two indigo squares crossed into an eight-point star, a
		// turquoise square, a gold centre. Fixed brand colours, not the accent.
		var a = size * 0.27, ts = size * 0.125, gr = size * 0.05, rr = size * 0.035;
		ctx.save();
		ctx.translate( mid, mid );
		ctx.fillStyle = '#1E4E8C';
		roundRectPath( ctx, -a, -a, 2 * a, 2 * a, rr );
		ctx.fill();
		ctx.save();
		ctx.rotate( Math.PI / 4 );
		roundRectPath( ctx, -a, -a, 2 * a, 2 * a, rr );
		ctx.fill();
		ctx.restore();
		ctx.fillStyle = '#2FA7A1';
		roundRectPath( ctx, -ts, -ts, 2 * ts, 2 * ts, size * 0.03 );
		ctx.fill();
		ctx.beginPath();
		ctx.arc( 0, 0, gr, 0, Math.PI * 2 );
		ctx.fillStyle = '#C99A3A';
		ctx.fill();
		ctx.restore();

		// Sheen over the glass, offset top-left, brighter while writing.
		var sx = mid - size * 0.13 + Math.sin( t * 30 ) * size * 0.05;
		var sy = mid - size * 0.18 + Math.cos( t * 22 ) * size * 0.035;
		var sp = ctx.createRadialGradient( sx, sy, 0, sx, sy, size * 0.5 );
		sp.addColorStop( 0, 'rgba(255,255,255,' + ( 0.42 + amp * 0.24 ) + ')' );
		sp.addColorStop( 0.5, 'rgba(255,255,255,0.06)' );
		sp.addColorStop( 1, 'rgba(255,255,255,0)' );
		ctx.fillStyle = sp;
		ctx.fillRect( 0, 0, size, size );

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
		this.hue = 250;

		this.build();
		this.bind();
		this.refreshNonce();
	}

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

		var wrap = el( 'div', 'np np--' + ( cfg.position || 'bottom-right' ) );
		wrap.setAttribute( 'data-scheme', cfg.scheme || 'auto' );
		wrap.setAttribute( 'data-skin', cfg.skin || 'glass' );
		wrap.style.setProperty( '--np-accent', cfg.accent || '#6366f1' );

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
			talk.appendChild( el( 'span', 'np-talk__brand', cfg.name || 'Nili' ) );
			var field = el( 'span', 'np-talk__field' );
			var typed = el( 'span', 'np-talk__typed' );
			field.appendChild( typed );
			field.appendChild( el( 'span', 'np-talk__caret' ) );
			talk.appendChild( field );
			var send = el( 'span', 'np-talk__go' );
			send.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 19V6" /><path d="M6 11.5L12 5.5l6 6" /></svg>';
			talk.appendChild( send );
			this.launcher.appendChild( talk );
			this.typePlaceholder( typed, true );
		} else if ( style === 'orb' || style === 'dots' ) {
			/* No glyph over the liquid: the motion is what draws the eye. */
			this.canvas = el( 'canvas', 'np-orb' );
			this.launcher.appendChild( this.canvas );
		} else {
			this.launcher.appendChild( glyphButton( style, accent ) );
		}

		if ( cfg.launcher && style !== 'pill' ) {
			this.launcher.appendChild( el( 'span', 'np-launcher__label', cfg.launcher ) );
		}

		// Panel.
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

		wrap.appendChild( this.panel );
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

		if ( this.canvas ) {
			this.fx = new Aura( this.canvas, accent, style );
			this.fx.hue = this.hue;
			this.fx.start();
		} else {
			// Static launchers still answer the same calls, so nothing
			// downstream needs to know which style is in use.
			this.fx = { start: function () {}, stop: function () {}, setAmplitude: function () {} };
		}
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

		if ( questionsOnly ) {
			/*
			 * "Talk to Nili" already carries the name, so the typed half cycles
			 * real questions instead. The shop's own suggestions where it has set
			 * any, a short generic set otherwise.
			 */
			lines = ( cfg.suggestions && cfg.suggestions.length )
				? cfg.suggestions.slice( 0, 4 )
				: [ 'Gift ideas?', 'Track order', 'New arrivals?', 'Ship overseas?' ];
		} else {
			/*
			 * The name goes first: Halo hides the header, so this bar is the only
			 * thing a shopper sees before they click.
			 */
			lines = [ cfg.title || S.placeholder || 'Ask us anything' ];

			if ( cfg.suggestions && cfg.suggestions.length ) {
				lines = lines.concat( cfg.suggestions.slice( 0, 3 ) );
			}
		}

		// Nothing to cycle through: write the name and leave it there.
		if ( lines.length < 2 ) {
			node.textContent = lines[ 0 ];

			return;
		}

		if ( matchMedia( '(prefers-reduced-motion: reduce)' ).matches ) {
			node.textContent = lines[ 0 ];

			return;
		}

		var self = this;
		var line = 0;
		var at   = 0;
		var back = false;

		var tick = function () {
			if ( self.open ) {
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

		if ( vw > 1 && vh > 1 ) {
			sample = backdropAt( Math.round( vw / 2 ), Math.max( 1, vh - 90 ) );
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
		if ( ( cfg.skin || 'glass' ) === 'halo' ) {
			this.wrap.style.setProperty( '--np-text', light ? '#14161c' : '#f4f2fc' );
			this.wrap.style.setProperty( '--np-muted', light ? '#4a4560' : '#cfcae4' );
			this.wrap.style.setProperty( '--np-halo-glow', light ? 'rgba(255,255,255,.85)' : 'rgba(8,6,16,.85)' );
			this.wrap.style.setProperty( '--np-halo-rim', light ? 'rgba(255,255,255,.95)' : 'rgba(255,255,255,.40)' );
		}
	};

	Widget.prototype.bind = function () {
		var self = this;

		this.launcher.addEventListener( 'click', function () {
			self.toggle();
		} );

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
				self.fx.start();
			}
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

		this.bindViewport();
		this.maybeProactive();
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
			contrastTimer = setTimeout( function () { self.syncContrast(); }, 180 );
		};

		window.addEventListener( 'resize', recheck, { passive: true } );
		window.addEventListener( 'scroll', recheck, { passive: true } );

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
		var s       = this.panel.style;
		var overlap = vv ? Math.max( 0, window.innerHeight - vv.height - vv.offsetTop ) : 0;

		if ( vv ) {
			this.wrap.style.setProperty( '--np-keyboard', overlap + 'px' );
		}

		var mobile = vv && vv.width <= 560;

		if ( ! this.open || ! mobile || cfg.skin === 'halo' ) {
			s.position = '';
			s.left = '';
			s.right = '';
			s.top = '';
			s.bottom = '';
			s.height = '';
			s.maxHeight = '';
			return;
		}

		var kbOpen = overlap > 90;
		var topGap = kbOpen ? 6 : Math.max( 72, Math.round( vv.height * 0.14 ) );
		var h      = Math.max( 240, Math.round( vv.height - topGap ) );

		s.position = 'fixed';
		s.left = '0';
		s.right = '0';
		s.top = 'auto';
		s.bottom = overlap + 'px';
		s.height = h + 'px';
		s.maxHeight = 'none';
	};

	Widget.prototype.lockScroll = function ( on ) {
		try {
			var vv = window.visualViewport;
			document.documentElement.style.overflow = ( on && vv && vv.width <= 560 ) ? 'hidden' : '';
		} catch ( e ) {}
	};

	Widget.prototype.toggle = function ( force ) {
		// The backdrop under the widget changes as the visitor scrolls, so the
		// ink is re-checked at the moment the panel is actually shown.
		var contrastSelf = this;
		requestAnimationFrame( function () { contrastSelf.syncContrast(); } );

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
			this.fx.stop();
			this.ensureStarted();
			track( 'open' );

			this.layoutSheet();
			this.lockScroll( true );

			var self = this;
			window.setTimeout( function () {
				self.input.focus();
			}, 220 );
		} else {
			if ( ! document.hidden ) {
				this.fx.start();
			}
			this.layoutSheet();
			this.lockScroll( false );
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
		this.log.appendChild( gate );
		this.composer.classList.add( 'np-composer--locked' );
	};

	Widget.prototype.greet = function () {
		this.composer.classList.remove( 'np-composer--locked' );

		/*
		 * Held back rather than written into a hidden log: a log with something in it
		 * is how this decides the conversation has started.
		 */
		if ( cfg.welcome && ! this.wrap.classList.contains( 'np--primed' ) ) {
			this.addMessage( 'assistant', renderMarkdown( cfg.welcome, false ) );
		}

		this.renderChips();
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

			// Placed where the first recommendation was, so any sentence
			// introducing it still reads as an introduction.
			var anchor = group[0].link;
			anchor.parentNode.insertBefore( rail, anchor );

			group.forEach( function ( product ) {
				var br = product.link.nextSibling;

				if ( br && br.nodeType === 1 && br.tagName === 'BR' ) {
					br.parentNode.removeChild( br );
				}

				product.link.parentNode.removeChild( product.link );
			} );
		} );
	}

	Widget.prototype.addMessage = function ( role, html ) {
		var row = el( 'div', 'np-msg np-msg--' + role );
		var bubble = el( 'div', 'np-bubble' );

		bubble.innerHTML = html;
		groupProducts( bubble );
		row.appendChild( bubble );
		this.log.appendChild( row );
		this.scroll();

		return bubble;
	};

	Widget.prototype.scroll = function () {
		this.log.scrollTop = this.log.scrollHeight;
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

			return;
		}

		this.busy = true;
		this.sendBtn.disabled = true;
		this.unprime();
		this.chips.innerHTML = '';
		this.lastQuestion = text;
		track( 'message', { image: !! this.image } );

		var userHtml = escapeHtml( text || '' );
		if ( this.image ) {
			userHtml = '<img class="np-sent-img" src="' + escapeHtml( this.image ) + '" alt="">' +
				( userHtml ? '<span>' + userHtml + '</span>' : '' );
		}

		this.addMessage( 'user', userHtml );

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

		var paint = function () {
			if ( painting ) {
				return;
			}
			painting = true;

			window.requestAnimationFrame( function () {
				painting = false;
				bubble.innerHTML = renderMarkdown( buffer, true );
				self.scroll();
			} );
		};

		fetch( cfg.restUrl + '/chat', {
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
					throw new Error( ( body && body.message ) || S.error );
				} );
			}

			if ( ! response.body || ! response.body.getReader ) {
				// No streaming support in this browser; take the whole body.
				return response.text().then( function ( raw ) {
					self.consume( raw, bubble, function ( t ) {
						buffer = t;
					}, paint );
					self.finish( bubble, buffer );
					return null;
				} );
			}

			var reader = response.body.getReader();
			var decoder = new TextDecoder();

			var pump = function () {
				return reader.read().then( function ( result ) {
					if ( result.done ) {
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
							self.fail( bubble, ( event.data && event.data.message ) || S.error );
							buffer = '';
							return;
						}

						if ( event.name === 'done' && event.data ) {
						self.lastGrounded = event.data.grounded !== false;
						track( 'answer', { grounded: self.lastGrounded } );
					}

					if ( event.name === 'done' && event.data && event.data.html ) {
							// Swap the optimistic render for the server's
							// sanitised HTML before anything is interactive.
							bubble.innerHTML = event.data.html;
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

	Widget.prototype.consume = function ( raw, bubble, setBuffer, paint ) {
		var self = this;
		var text = '';

		raw.split( '\n\n' ).forEach( function ( chunk ) {
			var event = self.parseEvent( chunk );
			if ( event && event.name === 'delta' && event.data && event.data.t ) {
				text += event.data.t;
			}
			if ( event && event.name === 'done' && event.data && event.data.html ) {
				bubble.innerHTML = event.data.html;
			}
		} );

		setBuffer( text );
		paint();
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

		if ( ! bubble.querySelector( '.np-error' ) ) {
			this.addFeedback( bubble, text );

			/*
			 * The flag is decided on the server from how well the catalogue matched; the
			 * browser has no way to know that.
			 */
			if ( cfg.handoff && this.lastGrounded === false ) {
				this.offerHuman( bubble );
			}
		}

		this.release();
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
		return fetch( cfg.restUrl + path, {
			method: 'POST',
			credentials: 'same-origin',
			headers: this.authHeaders( { 'Content-Type': 'application/json' } ),
			body: JSON.stringify( payload )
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

	Widget.prototype.addFeedback = function ( bubble, answer ) {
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
				self.rate( rating, answer, bar );
			} );

			bar.appendChild( btn );
		} );

		bubble.appendChild( bar );
	};

	Widget.prototype.rate = function ( rating, answer, bar ) {
		bar.innerHTML = '';
		bar.appendChild( el( 'span', 'np-feedback__thanks', S.thanks || '' ) );

		fetch( cfg.restUrl + '/feedback', {
			method: 'POST',
			credentials: 'same-origin',
			headers: this.authHeaders( {
				'Content-Type': 'application/json'
			} ),
			body: JSON.stringify( {
				session_id: this.session,
				rating: rating,
				question: this.lastQuestion,
				answer: answer || '',
				page_url: cfg.pageUrl || window.location.href
			} )
		} ).catch( function () {} );
	};

	/* ------------------------------------------------------------------ */

	function boot() {
		if ( ! document.body ) {
			window.setTimeout( boot, 50 );
			return;
		}

		new Widget();
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
} )();
