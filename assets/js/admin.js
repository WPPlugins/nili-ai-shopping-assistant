/**
 * Nili admin.
 *
 * Drives the setup wizard and the settings screen against the plugin's own
 * REST routes. No dependencies.
 */
( function () {
	'use strict';

	var cfg = window.niliAdmin;
	if ( ! cfg || ! cfg.restUrl ) {
		return;
	}

	var S = cfg.strings || {};

	/* ------------------------------------------------------------------
	 * Transport
	 * --------------------------------------------------------------- */

	function api( path, options ) {
		var opts = options || {};
		var headers = { 'X-WP-Nonce': cfg.nonce };

		if ( ! ( opts.body instanceof FormData ) ) {
			headers['Content-Type'] = 'application/json';
		}

		return fetch( cfg.restUrl + path, {
			method: opts.method || 'GET',
			credentials: 'same-origin',
			headers: headers,
			body: opts.body instanceof FormData ? opts.body : ( opts.body ? JSON.stringify( opts.body ) : undefined )
		} ).then( function ( response ) {
			return response.json().catch( function () {
				return {};
			} ).then( function ( data ) {
				if ( ! response.ok ) {
					var error = new Error( data.message || S.genericError );
					error.code = data.code;
					throw error;
				}
				return data;
			} );
		} );
	}

	function $( selector, scope ) {
		return ( scope || document ).querySelector( selector );
	}

	function $$( selector, scope ) {
		return Array.prototype.slice.call( ( scope || document ).querySelectorAll( selector ) );
	}

	function status( node, message, kind ) {
		if ( ! node ) {
			return;
		}
		node.textContent = message || '';
		node.className = 'np-status' + ( kind ? ' is-' + kind : '' );
	}

	/**
	 * Wire the visual swatch pickers on a screen.
	 *
	 * Each picker writes through to a hidden input, so collect() and the dirty
	 * tracking keep working without knowing the pickers exist. Shared because
	 * setup and Settings both offer the same choices, and a picker that worked
	 * on one screen but was inert on the other is a particularly baffling bug.
	 *
	 * @param root     Element to search within.
	 * @param onChange Called after a choice is made.
	 */
	function bindPickers( root, onChange ) {
		$$( '[data-np-picker]', root ).forEach( function ( picker ) {
			var field = $( '[data-np="' + picker.getAttribute( 'data-np-picker' ) + '"]', root );

			$$( '.np-swatch', picker ).forEach( function ( swatch ) {
				swatch.addEventListener( 'click', function () {
					$$( '.np-swatch', picker ).forEach( function ( other ) {
						other.classList.toggle( 'is-active', other === swatch );
					} );

					if ( field ) {
						field.value = swatch.getAttribute( 'data-value' );
						field.dispatchEvent( new Event( 'change', { bubbles: true } ) );
					}

					if ( onChange ) {
						onChange( field ? field.value : '' );
					}
				} );
			} );
		} );
	}

	/**
	 * Point the preview frame at the shop, carrying the unsaved look.
	 *
	 * The appearance values ride along in the address rather than being saved
	 * first, so trying five skins costs five reloads and no commitment, and a
	 * change abandoned halfway leaves the live shop untouched. Each one is
	 * checked against the known list again on the way in; see
	 * Widget_Loader::preview_overrides().
	 *
	 * @param root Element to search within.
	 */
	var previewTimer = null;

	function refreshPreview( root ) {
		// Appearance and Privacy each carry one, and a change on either tab
		// affects both, the notice sits over the same page the widget does.
		var frames = $$( '[data-np-preview]', root );

		if ( ! frames.length ) {
			return;
		}

		var look = {
			skin:     val( root, 'widget_skin' ),
			launcher: val( root, 'launcher_style' ),
			accent:   ( val( root, 'accent_color' ) || '' ).replace( '#', '' ),
			position: val( root, 'position' ),
			scheme:   val( root, 'color_scheme' ),
			// The cookie notice previews through its own frame, so its shape and
			// colour travel with the rest of the look.
			cookie_style: val( root, 'cookie_style' ),
			cookie_theme: val( root, 'cookie_theme' )
		};

		var query = '';

		Object.keys( look ).forEach( function ( key ) {
			if ( look[ key ] ) {
				query += '&' + key + '=' + encodeURIComponent( look[ key ] );
			}
		} );

		// Typing in a colour field fires per keystroke; reloading the whole
		// storefront that often would make the pane useless.
		window.clearTimeout( previewTimer );
		previewTimer = window.setTimeout( function () {
			frames.forEach( function ( frame ) {
				// Only the cookie preview asks the notice to show itself; the
				// widget appearance preview stays clear of it so the button and
				// panel are visible.
				var q = query;
				if ( frame.hasAttribute( 'data-np-preview-cookie' ) ) {
					q += '&cookie_preview=1';
				}
				frame.src = frame.getAttribute( 'data-src' ) + q;
			} );
		}, 250 );
	}

	function val( root, key ) {
		var node = $( '[data-np="' + key + '"]', root );

		return node ? node.value : '';
	}

	/**
	 * Keep the preview in step with the look controls.
	 *
	 * The swatch pickers call refreshPreview themselves through bindPickers;
	 * these are the plain fields beside them, which would otherwise change the
	 * saved widget while the preview carried on showing the old one.
	 *
	 * @param root Element to search within.
	 */
	function bindPreview( root ) {
		if ( ! $( '[data-np-preview]', root ) ) {
			return;
		}

		[ 'accent_color', 'position', 'color_scheme' ].forEach( function ( key ) {
			var node = $( '[data-np="' + key + '"]', root );

			if ( node ) {
				node.addEventListener( 'change', function () {
					refreshPreview( root );
				} );
			}
		} );

		refreshPreview( root );
	}

	/**
	 * Send a support request.
	 *
	 * Kept separate from the settings form: this is the one screen someone
	 * reaches when the rest of the plugin is misbehaving, so it shares as
	 * little machinery with it as possible. It also stays usable when the site
	 * cannot reach the service at all, the failure is reported in the status
	 * line rather than swallowed, so nobody is left wondering whether their
	 * message went anywhere.
	 *
	 * @param root Element to search within.
	 */
	function bindSupport( root ) {
		var send = $( '[data-np-support-send]', root );

		if ( ! send ) {
			return;
		}

		var out = $( '[data-np-support-status]', root );

		function field( name ) {
			return $( '[data-np-support="' + name + '"]', root );
		}

		send.addEventListener( 'click', function () {
			var message = field( 'message' );

			if ( ! message || ! message.value.trim() ) {
				status( out, S.supportEmpty || 'Please describe what is happening.', 'error' );
				message && message.focus();
				return;
			}

			var diagnostics = field( 'diagnostics' );

			send.disabled = true;
			status( out, S.supportSending || 'Sending…' );

			api( '/admin/support', {
				method: 'POST',
				body: {
					subject:     ( field( 'subject' ) || {} ).value || '',
					message:     message.value,
					urgency:     ( field( 'urgency' ) || {} ).value || 'question',
					email:       ( field( 'email' ) || {} ).value || '',
					diagnostics: diagnostics ? diagnostics.checked : false
				}
			} ).then( function ( result ) {
				var thanks = ( result && result.message ) || S.supportSent || 'Thank you, we have it.';

				if ( result && result.reference ) {
					thanks += ' (' + result.reference + ')';
				}

				status( out, thanks, 'ok' );
				message.value = '';

				var subject = field( 'subject' );
				if ( subject ) {
					subject.value = '';
				}
			} ).catch( function ( error ) {
				status( out, error.message, 'error' );
			} ).then( function () {
				send.disabled = false;
			} );
		} );
	}


	/**
	 * The scan and the export on the Privacy tab.
	 *
	 * Both answer a question the settings themselves cannot: what is actually on
	 * this site, and can I prove people agreed. Neither changes anything, so
	 * they run on click rather than waiting for a save.
	 *
	 * @param root Element to search within.
	 */
	function bindConsentTools( root ) {
		var scan = $( '[data-np-consent-scan]', root );

		if ( scan ) {
			var scanOut = $( '[data-np-consent-scan-status]', root );
			var wrap    = $( '[data-np-consent-found]', root );
			var list    = $( '[data-np-consent-found-list]', root );

			scan.addEventListener( 'click', function () {
				scan.disabled = true;
				status( scanOut, S.consentScanning || 'Looking at your site…' );

				api( '/admin/consent-scan', { method: 'POST' } ).then( function ( result ) {
					list.innerHTML = '';

					if ( ! result.found.length ) {
						status( scanOut, ( S.consentNone || 'None of the %1$s services Nili recognises were found on the %2$s pages checked.' ).replace( '%1$s', result.known || '' ).replace( '%2$s', result.scanned || '' ), 'ok' );
						wrap.hidden = true;
						return;
					}

					var unoffered = $( '[data-np-consent-unoffered]', root );

					if ( unoffered ) {
						$( '[data-np-consent-unoffered-list]', root ).textContent = ( result.unoffered || [] ).join( ', ' );
						unoffered.hidden = ! ( result.unoffered || [] ).length;
					}

					result.found.forEach( function ( service ) {
						var li = document.createElement( 'li' );
						li.appendChild( document.createTextNode( service.name ) );

						var tag = document.createElement( 'em' );
						tag.textContent = service.category;
						li.appendChild( tag );
						list.appendChild( li );
					} );

					wrap.hidden = false;
					status( scanOut, '', '' );
				} ).catch( function ( error ) {
					status( scanOut, error.message, 'error' );
				} ).then( function () {
					scan.disabled = false;
				} );
			} );
		}

		var reask = $( '[data-np-consent-reask]', root );

		if ( reask ) {
			var reaskOut = $( '[data-np-consent-reask-status]', root );

			reask.addEventListener( 'click', function () {
				if ( ! window.confirm( S.consentReask || 'Continue?' ) ) {
					return;
				}

				reask.disabled = true;

				api( '/admin/consent-reask', { method: 'POST' } ).then( function () {
					status( reaskOut, S.consentReasked || 'Done.', 'ok' );
				} ).catch( function ( error ) {
					status( reaskOut, error.message, 'error' );
				} ).then( function () {
					reask.disabled = false;
				} );
			} );
		}

		var save = $( '[data-np-consent-export]', root );

		if ( ! save ) {
			return;
		}

		var saveOut = $( '[data-np-consent-export-status]', root );

		save.addEventListener( 'click', function () {
			status( saveOut, S.consentExporting || 'Preparing…' );

			/*
			 * Fetched rather than linked, because the route needs the admin nonce and a
			 * plain link cannot carry a header. The file is built in the browser.
			 */
			var range = '';

			[ 'from', 'to' ].forEach( function ( side ) {
				var field = $( '[data-np-consent-' + side + ']', root );

				if ( field && field.value ) {
					range += '&' + side + '=' + encodeURIComponent( field.value );
				}
			} );

			fetch( cfg.restUrl + '/admin/consent-log?format=csv' + range, {
				credentials: 'same-origin',
				headers: { 'X-WP-Nonce': cfg.nonce }
			} ).then( function ( response ) {
				if ( ! response.ok ) {
					throw new Error( response.statusText );
				}

				return response.text();
			} ).then( function ( csv ) {
				var blob = new Blob( [ csv ], { type: 'text/csv;charset=utf-8' } );
				var url  = URL.createObjectURL( blob );
				var link = document.createElement( 'a' );

				link.href = url;
				link.download = 'consent-record.csv';
				document.body.appendChild( link );
				link.click();
				document.body.removeChild( link );
				URL.revokeObjectURL( url );

				status( saveOut, '', '' );
			} ).catch( function ( error ) {
				status( saveOut, error.message, 'error' );
			} );
		} );
	}


	/**
	 * Mention that Quiet and the search bar belong together.
	 *
	 * Only when exactly one of the two is chosen. Someone who already has both
	 * does not need telling, and someone who has neither is not being nudged
	 * toward a pair they have shown no interest in, a hint that shows in every
	 * state is decoration nobody reads.
	 *
	 * @param root Element to search within.
	 */
	function pairingHint( root ) {
		var hint = $( '[data-np-pairing]', root );

		if ( ! hint ) {
			return;
		}

		var quiet = val( root, 'widget_skin' ) === 'quiet';
		var bar   = val( root, 'launcher_style' ) === 'bar';

		hint.hidden = quiet === bar;

		var questions = $( '[data-np-button-questions]', root );
		if ( questions ) {
			var style = val( root, 'launcher_style' );
			questions.hidden = style !== 'pill' && style !== 'bar';
		}
	}

	function highlight( root, key ) {
		var field = $( '[data-np="' + key + '"]', root );

		if ( ! field ) {
			return;
		}

		var box = ( field.closest && field.closest( '.np-ability, .np-field, .np-check, .np-card' ) ) || field;

		box.scrollIntoView( { block: 'center' } );
		box.classList.add( 'is-highlit' );
		window.setTimeout( function () {
			box.classList.remove( 'is-highlit' );
		}, 3000 );

		try {
			field.focus( { preventScroll: true } );
		} catch ( e ) {
			field.focus();
		}
	}

	/**
	 * Read every [data-np] control into a settings object.
	 */
	function collect( scope ) {
		var out = {};

		$$( '[data-np]', scope || document ).forEach( function ( node ) {
			var key = node.getAttribute( 'data-np' );

			if ( node.type === 'checkbox' ) {
				out[ key ] = node.checked;
			} else if ( node.tagName === 'SELECT' && node.multiple ) {
				out[ key ] = Array.prototype.filter.call( node.options, function ( o ) {
					return o.selected;
				} ).map( function ( o ) {
					return o.value;
				} );
			} else if ( key === 'cookie_categories' ) {
				// Several checkboxes standing for one list. Sent as a list,
				// because the sanitiser intersects it against the known names.
				out[ key ] = node.value.split( ',' ).map( function ( name ) {
					return name.trim();
				} ).filter( Boolean );
			} else if ( node.tagName === 'TEXTAREA' && ( key === 'suggestions' || key === 'launcher_questions' ) ) {
				out[ key ] = node.value.split( '\n' ).map( function ( line ) {
					return line.trim();
				} ).filter( Boolean );
			} else if ( node.type === 'number' ) {
				out[ key ] = parseInt( node.value, 10 ) || 0;
			} else {
				out[ key ] = node.value;
			}
		} );

		return out;
	}

	/* ------------------------------------------------------------------
	 * Indexing progress
	 * --------------------------------------------------------------- */

	/**
	 * Walk the indexer one batch at a time.
	 *
	 * Each request handles a single page of work, so no call runs long enough
	 * to be cut off by a shared host's execution limit, and the bar reflects
	 * real progress rather than an animation.
	 */
	function runScan( mode, onProgress ) {
		return api( '/admin/index', {
			method: 'POST',
			body: { action: 'start', mode: mode }
		} ).then( function ( state ) {
			onProgress( state );

			var step = function () {
				return api( '/admin/index', {
					method: 'POST',
					body: { action: 'step' }
				} ).then( function ( next ) {
					onProgress( next );

					if ( next.status === 'running' ) {
						return step();
					}

					if ( next.status === 'error' ) {
						throw new Error( next.message || S.genericError );
					}

					return next;
				} );
			};

			return step();
		} );
	}

	function bindProgress( scope ) {
		var wrap = $( '[data-np-progress]', scope );
		var bar = $( '[data-np-progress-bar]', scope );
		var label = $( '[data-np-progress-label]', scope );

		return function ( state ) {
			if ( ! wrap ) {
				return;
			}

			wrap.hidden = false;
			if ( bar ) {
				bar.style.width = ( state.percent || 0 ) + '%';
			}
			if ( label ) {
				label.textContent = state.label || '';
			}
		};
	}

	/* ------------------------------------------------------------------
	 * File uploads
	 * --------------------------------------------------------------- */

	function bindFiles( scope ) {
		var input = $( '[data-np-file]', scope );
		var list = $( '[data-np-filelist]', scope );

		if ( input ) {
			input.addEventListener( 'change', function () {
				if ( ! input.files || ! input.files[ 0 ] ) {
					return;
				}

				var data = new FormData();
				data.append( 'file', input.files[ 0 ] );

				var row = document.createElement( 'li' );
				row.textContent = S.uploading;
				if ( list ) {
					list.appendChild( row );
				}

				api( '/admin/files', { method: 'POST', body: data } ).then( function ( file ) {
					row.innerHTML = '';

					var name = document.createElement( 'strong' );
					name.textContent = file.name;
					row.appendChild( name );

					if ( file.notice ) {
						var warn = document.createElement( 'span' );
						warn.className = 'np-warn';
						warn.textContent = file.notice;
						row.appendChild( warn );
					}

					var remove = document.createElement( 'button' );
					remove.type = 'button';
					remove.className = 'np-link-danger';
					remove.textContent = 'Remove';
					remove.setAttribute( 'data-np-delete-file', file.id );
					row.appendChild( remove );
				} ).catch( function ( error ) {
					row.textContent = error.message;
					row.className = 'is-error';
				} );

				input.value = '';
			} );
		}

		document.addEventListener( 'click', function ( event ) {
			var trigger = event.target.closest && event.target.closest( '[data-np-delete-file]' );
			if ( ! trigger ) {
				return;
			}

			if ( ! window.confirm( S.deleteFile ) ) {
				return;
			}

			var id = trigger.getAttribute( 'data-np-delete-file' );

			api( '/admin/files/' + id, { method: 'DELETE' } ).then( function () {
				var row = trigger.closest( 'li' );
				if ( row ) {
					row.remove();
				}
			} ).catch( function ( error ) {
				window.alert( error.message );
			} );
		} );
	}

	/* ------------------------------------------------------------------
	 * Wizard
	 * --------------------------------------------------------------- */

	function initWizard( root ) {
		var steps = $$( '[data-step]', root );
		var panels = $$( '[data-panel]', root );
		var progress = bindProgress( root );

		function goTo( n ) {
			steps.forEach( function ( item ) {
				var index = parseInt( item.getAttribute( 'data-step' ), 10 );
				item.classList.toggle( 'is-active', index === n );
				item.classList.toggle( 'is-done', index < n );
			} );

			panels.forEach( function ( panel ) {
				panel.classList.toggle( 'is-active', parseInt( panel.getAttribute( 'data-panel' ), 10 ) === n );
			} );

			root.scrollIntoView( { behavior: 'smooth', block: 'start' } );
		}

		// Each connection style needs different fields, and the hosted one
		// needs none at all, which is the whole point of it.
		var provider = $( '[data-np="provider"]', root );
		var azure = $( '[data-np-azure]', root );
		var hosted = $( '[data-np-hosted]', root );
		var byok = $( '[data-np-byok]', root );
		var cloudUrl = $( '[data-np-cloudurl]', root );

		function syncProvider() {
			var value = provider ? provider.value : 'nilicloud';
			var isHosted = value === 'nilicloud';

			if ( azure ) {
				azure.hidden = value !== 'azure';
			}
			if ( hosted ) {
				hosted.hidden = ! isHosted;
			}
			if ( byok ) {
				byok.hidden = isHosted;
			}
			if ( cloudUrl ) {
				cloudUrl.hidden = ! isHosted;
			}
		}

		if ( provider ) {
			provider.addEventListener( 'change', syncProvider );
			syncProvider();
		}

		var connectBtn = $( '[data-np-connect]', root );
		var connectStatus = $( '[data-np-connect-status]', root );

		if ( connectBtn ) {
			connectBtn.addEventListener( 'click', function () {
				connectBtn.disabled = true;
				status( connectStatus, S.connecting );

				/*
				 * The chooser is only on screen when wp-config.php selects a provider other
				 * than the hosted one, so its absence is the normal case. The stored value
				 * is the right fallback: it already reflects NILI_PROVIDER.
				 */
				var configured = ( cfg.settings && cfg.settings.provider ) || 'nilicloud';

				var payload = {
					provider: provider ? provider.value : configured,
					api_key: ( $( '[data-np="api_key"]', root ) || {} ).value || ''
				};

				[ 'azure_endpoint', 'azure_chat_deployment', 'azure_embed_deployment', 'cloud_url' ].forEach( function ( key ) {
					var node = $( '[data-np="' + key + '"]', root );
					if ( node ) {
						payload[ key ] = node.value;
					}
				} );

				api( '/admin/connect', { method: 'POST', body: payload } ).then( function ( result ) {
					status( connectStatus, S.connected, 'ok' );

					var counter = $( '[data-np-count-products]', root );
					if ( counter && result.catalogue ) {
						counter.textContent = result.products + ' products found';
					}

					window.setTimeout( function () {
						goTo( 2 );
					}, 500 );
				} ).catch( function ( error ) {
					status( connectStatus, error.message, 'error' );
				} ).then( function () {
					connectBtn.disabled = false;
				} );
			} );
		}

		/**
		 * Show the first health findings beside the test questions.
		 *
		 * Deliberately not the whole report, two concrete, true observations
		 * land harder than a wall of them, and the full list is one click away.
		 */
		function loadFirstLook() {
			var wrap = $( '[data-np-firstlook]', root );
			var body = $( '[data-np-firstlook-body]', root );

			if ( ! wrap || ! body ) {
				return;
			}

			api( '/admin/health' ).then( function ( report ) {
				if ( ! report || report.score == null ) {
					return;
				}

				body.innerHTML = '';

				var score = document.createElement( 'p' );
				score.className = 'np-firstlook__score';
				score.textContent = report.grade + ', ' + report.score + ' out of 100';
				body.appendChild( score );

				var list = document.createElement( 'ul' );

				( report.findings || [] ).slice( 0, 4 ).forEach( function ( finding ) {
					var li = document.createElement( 'li' );
					li.textContent = finding.title;
					list.appendChild( li );
				} );

				if ( ! list.childNodes.length ) {
					var ok = document.createElement( 'li' );
					ok.textContent = 'Nothing is holding your assistant back.';
					list.appendChild( ok );
				}

				body.appendChild( list );
				wrap.hidden = false;
			} ).catch( function () {} );
		}

		var testList = $( '[data-np-tests]', root );
		var testSession = 'ownertest' + Math.random().toString( 36 ).slice( 2 ) + Date.now().toString( 36 );

		function askTest( question, row ) {
			var answer = $( '.np-test__answer', row );
			var verdict = $( '.np-test__verdict', row );
			var button = $( 'button', row );

			if ( button ) {
				button.disabled = true;
			}
			answer.hidden = false;
			answer.textContent = S.testThinking || 'Nili is answering...';
			verdict.textContent = '';
			verdict.className = 'np-test__verdict';

			api( '/chat', { method: 'POST', body: { message: question, session_id: testSession, stream: false } } ).then( function ( reply ) {
				answer.textContent = String( reply.text || '' )
					.replace( /\[\[np-cards:[0-9,\s]+\]\]/g, '' )
					.replace( /\[([^\]]+)\]\([^)]*\)/g, '$1' )
					.replace( /\*\*([^*]+)\*\*/g, '$1' )
					.trim();
				var found = reply.grounded !== false;
				verdict.textContent = found ? ( S.testFound || 'Answered from your store' ) : ( S.testMissing || 'Nili could not find this in your store' );
				verdict.classList.add( found ? 'is-ok' : 'is-miss' );
			} ).catch( function ( error ) {
				answer.textContent = error.message;
				verdict.classList.add( 'is-miss' );
			} ).then( function () {
				if ( button ) {
					button.disabled = false;
				}
			} );
		}

		function testRow( question ) {
			var li = document.createElement( 'li' );
			li.className = 'np-test';

			var head = document.createElement( 'div' );
			head.className = 'np-test__head';

			var text = document.createElement( 'span' );
			text.className = 'np-test__q';
			text.textContent = question;

			var ask = document.createElement( 'button' );
			ask.type = 'button';
			ask.className = 'np-button np-button--ghost';
			ask.textContent = S.testAsk || 'Ask';
			ask.addEventListener( 'click', function () {
				askTest( question, li );
			} );

			var verdict = document.createElement( 'span' );
			verdict.className = 'np-test__verdict';

			var answer = document.createElement( 'p' );
			answer.className = 'np-test__answer';
			answer.hidden = true;

			head.appendChild( text );
			head.appendChild( verdict );
			head.appendChild( ask );
			li.appendChild( head );
			li.appendChild( answer );

			return li;
		}

		function loadTests() {
			if ( ! testList ) {
				return;
			}

			api( '/admin/test-questions' ).then( function ( data ) {
				testList.innerHTML = '';
				( data.questions || [] ).forEach( function ( question ) {
					testList.appendChild( testRow( question ) );
				} );
			} ).catch( function () {} );
		}

		var ownForm = $( '[data-np-test-own]', root );

		if ( ownForm && testList ) {
			ownForm.addEventListener( 'submit', function ( event ) {
				event.preventDefault();
				var input = $( '[data-np-test-input]', ownForm );
				var question = input ? input.value.trim() : '';

				if ( ! question ) {
					return;
				}

				var row = testRow( question );
				testList.appendChild( row );
				input.value = '';
				askTest( question, row );
			} );
		}

		var tried = $( '[data-np-tried]', root );

		if ( tried ) {
			tried.addEventListener( 'click', function () {
				goTo( 4 );
			} );
		}

		if ( panels.some( function ( panel ) {
			return panel.classList.contains( 'is-active' ) && panel.getAttribute( 'data-panel' ) === '3';
		} ) ) {
			loadFirstLook();
			loadTests();
		}

		bindPickers( root, function () {
			refreshPreview( root );
			pairingHint( root );
		} );

		bindPreview( root );
		pairingHint( root );

		// The page picker only means anything for one of the scope choices.
		var wizScope  = $( '[data-np-scope]', root );
		var wizPicker = $( '[data-np-pagepicker]', root );

		if ( wizScope && wizPicker ) {
			var pagesList = $( 'select', wizPicker );
			if ( pagesList ) {
				pagesList.addEventListener( 'change', function () {
					status( $( '[data-np-scope-status]', root ), '' );
				} );
			}

			$$( '[data-np-scope-choice]', root ).forEach( function ( radio ) {
				radio.addEventListener( 'change', function () {
					if ( ! radio.checked ) {
						return;
					}
					wizScope.value = radio.value;
					wizPicker.hidden = radio.value !== 'selected';
				} );
			} );
		}

		var testPageBtn = $( '[data-np-test-page]', root );
		var testPageStatus = $( '[data-np-test-page-status]', root );

		if ( testPageBtn && wizPicker ) {
			testPageBtn.addEventListener( 'click', function () {
				var list = $( 'select', wizPicker );
				testPageBtn.disabled = true;
				status( testPageStatus, '' );

				api( '/admin/test-page', { method: 'POST' } ).then( function ( page ) {
					var option = list && Array.prototype.filter.call( list.options, function ( o ) {
						return parseInt( o.value, 10 ) === page.id;
					} )[ 0 ];

					if ( list && ! option ) {
						option = document.createElement( 'option' );
						option.value = String( page.id );
						option.textContent = page.title;
						list.insertBefore( option, list.firstChild );
					}

					if ( option ) {
						option.setAttribute( 'data-url', page.url );
						option.selected = true;
					}

					status( testPageStatus, ( S.testPageReady || 'Done. Your private test page is picked below.' ), 'ok' );
					status( $( '[data-np-scope-status]', root ), '' );
				} ).catch( function ( error ) {
					status( testPageStatus, error.message, 'error' );
				} ).then( function () {
					testPageBtn.disabled = false;
				} );
			} );
		}

		/**
		 * Make the last step describe the store they actually configured.
		 *
		 * Someone who limited the assistant to a single hidden page must not be
		 * told it is live for their shoppers, that reads as the plugin having
		 * ignored them, on a shop taking real orders. The closing button goes
		 * to the page they picked for the same reason: the point of choosing a
		 * test page is to go and look at it.
		 */
		function describeLaunch() {
			var scope      = wizScope ? wizScope.value : 'all';
			var visibility = $( '[data-np="visibility"]', root );
			var adminsOnly = visibility && visibility.value === 'admins';

			$$( '[data-np-live]', root ).forEach( function ( node ) {
				node.hidden = node.getAttribute( 'data-np-live' ) !== scope;
			} );

			var title = $( '[data-np-live-title]', root );
			if ( title ) {
				title.textContent = scope === 'selected'
					? ( S.readyToTry || 'Nili is ready for you to try' )
					: ( S.liveTitle || 'Your assistant is live' );
			}

			var quiet = $( '[data-np-live-admins]', root );
			if ( quiet ) {
				quiet.hidden = ! adminsOnly;
			}

			var visit = $( '[data-np-visit]', root );
			if ( ! visit || ! wizPicker || scope !== 'selected' ) {
				return;
			}

			var picked = $( 'select', wizPicker );
			var first  = picked && Array.prototype.filter.call( picked.options, function ( o ) {
				return o.selected;
			} )[ 0 ];

			if ( first && first.getAttribute( 'data-url' ) ) {
				visit.href = first.getAttribute( 'data-url' );
				visit.textContent = ( cfg.strings && cfg.strings.seeTestPage ) || 'Open my test page';
			}
		}

		var scanBtn = $( '[data-np-scan]', root );
		var scanStatus = $( '[data-np-scan-status]', root );

		if ( scanBtn ) {
			scanBtn.addEventListener( 'click', function () {
				scanBtn.disabled = true;
				status( scanStatus, '' );

				// Source choices must be saved before the scan reads them.
				api( '/admin/settings', {
					method: 'POST',
					body: { settings: collect( $( '[data-panel="2"]', root ) ) }
				} ).then( function () {
					return runScan( 'full', progress );
				} ).then( function () {
					loadFirstLook();
					loadTests();

					window.setTimeout( function () {
						goTo( 3 );
					}, 600 );
				} ).catch( function ( error ) {
					status( scanStatus, error.message, 'error' );
				} ).then( function () {
					scanBtn.disabled = false;
				} );
			} );
		}

		var saveStep = $( '[data-np-save-step="3"]', root );
		var personaliseStatus = $( '[data-np-personalise-status]', root );

		if ( saveStep ) {
			saveStep.addEventListener( 'click', function () {
				saveStep.disabled = true;

				api( '/admin/settings', {
					method: 'POST',
					body: { settings: collect( $( '[data-panel="3"]', root ) ) }
				} ).then( function () {
					goTo( 4 );
				} ).catch( function ( error ) {
					status( personaliseStatus, error.message, 'error' );
				} ).then( function () {
					saveStep.disabled = false;
				} );
			} );
		}

		var saveScope = $( '[data-np-save-step="4"]', root );
		var scopeStatus = $( '[data-np-scope-status]', root );

		if ( saveScope ) {
			saveScope.addEventListener( 'click', function () {
				var panel = $( '[data-panel="4"]', root );
				var settings = collect( panel );

				if ( settings.page_scope === 'selected' && ! ( settings.scoped_pages || [] ).length ) {
					status( scopeStatus, S.pickAPage || 'Pick at least one page, or create the private test page.', 'error' );
					return;
				}

				saveScope.disabled = true;
				status( scopeStatus, '' );

				api( '/admin/settings', {
					method: 'POST',
					body: { settings: settings }
				} ).then( function () {
					describeLaunch();
					goTo( 5 );
				} ).catch( function ( error ) {
					status( scopeStatus, error.message, 'error' );
				} ).then( function () {
					saveScope.disabled = false;
				} );
			} );
		}

		bindFiles( root );
	}

	/* ------------------------------------------------------------------
	 * Settings screen
	 * --------------------------------------------------------------- */

	function initAdmin( root ) {
		var capMode = $( '[data-np-cap-mode]', root );
		var capNumber = $( '[data-np-cap-number]', root );

		if ( capMode && capNumber ) {
			capMode.addEventListener( 'change', function () {
				capNumber.hidden = capMode.value !== 'custom';
			} );
		}

		/* --- Licence -------------------------------------------------- */
		var licenseInput = $( '[data-np-license]', root );
		var licenseBtn = $( '[data-np-license-apply]', root );
		var licenseStatus = $( '[data-np-license-status]', root );

		if ( licenseBtn && licenseInput ) {
			var applyLicense = function () {
				var key = licenseInput.value.trim();

				if ( ! key ) {
					licenseInput.focus();
					return;
				}

				licenseBtn.disabled = true;
				licenseStatus.textContent = S.licenseChecking || 'Checking…';
				licenseStatus.className = 'np-field__hint';

				api( '/admin/license', { method: 'POST', body: { license_key: key } } )
					.then( function ( data ) {
						licenseStatus.className = 'np-field__hint is-good';
						licenseStatus.textContent = ( S.licenseApplied || 'Applied.' ) + ' ' + ( data.label || '' );

						/*
						 * Reload rather than patch the card in place. The plan changes what several
						 * other panels may show, and rebuilding those by hand would be a second
						 * copy of the rules that decide them.
						 */
						window.setTimeout( function () {
							window.location.reload();
						}, 900 );
					} )
					.catch( function ( error ) {
						licenseStatus.className = 'np-field__hint is-bad';
						licenseStatus.textContent = error.message;
						licenseBtn.disabled = false;
					} );
			};

			licenseBtn.addEventListener( 'click', applyLicense );

			// Enter is what anyone pasting a key into a single field will press.
			licenseInput.addEventListener( 'keydown', function ( event ) {
				if ( 'Enter' === event.key ) {
					event.preventDefault();
					applyLicense();
				}
			} );
		}

		/*
		 * Freemius sends the buyer back here after they pay, holding a key in an
		 * email. The field is focused and says so, rather than leaving them to
		 * find it.
		 */
		if ( licenseInput && -1 !== window.location.search.indexOf( 'nili_licensed=1' ) && ! licenseInput.value ) {
			licenseInput.focus();
			licenseInput.scrollIntoView( { block: 'center' } );

			if ( licenseStatus ) {
				licenseStatus.className = 'np-field__hint is-good';
				licenseStatus.textContent = S.licensePaste || 'Thank you. Paste the licence key from your receipt to finish.';
			}
		}

		var savebar = $( '[data-np-savebar]', root );
		var saveBtn = $( '[data-np-save]', root );
		var saveStatus = $( '[data-np-save-status]', root );
		var progress = bindProgress( root );

		// Tabs.
		var tabs = $$( '[data-np-tabs] button', root );
		var panels = $$( '.np-tab', root );
		var subRows = $$( '[data-np-subtabs]', root );
		var subTabs = $$( '[data-np-subtabs] button', root );
		var tabAlias = { home: 'overview' };

		function tabName( name ) {
			return tabAlias[ name ] || name;
		}

		function tabGroup( name ) {
			var found = '';

			subTabs.forEach( function ( button ) {
				if ( button.getAttribute( 'data-tab' ) === name ) {
					found = button.parentNode.getAttribute( 'data-np-subtabs' );
				}
			} );

			return found;
		}

		function markTab( button, on ) {
			button.classList.toggle( 'is-active', on );

			if ( on ) {
				button.setAttribute( 'aria-current', 'true' );

				if ( button.parentNode && button.parentNode.scrollWidth > button.parentNode.clientWidth ) {
					button.parentNode.scrollLeft = Math.max( 0, button.offsetLeft - ( button.parentNode.clientWidth - button.offsetWidth ) / 2 );
				}
			} else {
				button.removeAttribute( 'aria-current' );
			}
		}

		function openTab( name ) {
			name = tabName( name );

			var exists = panels.some( function ( panel ) {
				return panel.getAttribute( 'data-panel' ) === name;
			} );

			if ( ! exists ) {
				return false;
			}

			var group = tabGroup( name );

			tabs.forEach( function ( tab ) {
				var own = tab.getAttribute( 'data-np-group' ) || '';

				markTab( tab, group ? own === group : ( ! own && tab.getAttribute( 'data-tab' ) === name ) );
			} );

			subRows.forEach( function ( row ) {
				row.hidden = row.getAttribute( 'data-np-subtabs' ) !== group;
			} );

			subTabs.forEach( function ( button ) {
				markTab( button, button.getAttribute( 'data-tab' ) === name );
			} );

			panels.forEach( function ( panel ) {
				panel.classList.toggle( 'is-active', panel.getAttribute( 'data-panel' ) === name );
			} );

			syncNeeds( name );

			return true;
		}

		function syncNeeds( name ) {
			var strip = $( '[data-np-needs]', root );

			if ( ! strip ) {
				return;
			}

			var shown = 0;

			$$( '[data-np-needs-for]', strip ).forEach( function ( item ) {
				item.hidden = item.getAttribute( 'data-np-needs-for' ) !== name;
				shown += item.hidden ? 0 : 1;
			} );

			strip.hidden = ! shown;
		}

		syncNeeds( 'overview' );

		function tabButton( name ) {
			name = tabName( name );

			var pool = tabGroup( name ) ? subTabs : tabs;

			return pool.filter( function ( button ) {
				return button.getAttribute( 'data-tab' ) === name;
			} )[ 0 ] || null;
		}

		tabs.concat( subTabs ).forEach( function ( tab ) {
			tab.addEventListener( 'click', function () {
				openTab( tab.getAttribute( 'data-tab' ) );
			} );

			tab.addEventListener( 'keydown', function ( event ) {
				var step = event.key === 'ArrowRight' ? 1 : ( event.key === 'ArrowLeft' ? -1 : 0 );

				if ( ! step ) {
					return;
				}

				var row = $$( 'button', tab.parentNode );
				var rtl = window.getComputedStyle( tab.parentNode ).direction === 'rtl';
				var next = row[ ( row.indexOf( tab ) + ( rtl ? -step : step ) + row.length ) % row.length ];

				event.preventDefault();
				next.focus();
			} );
		} );

		function openFromHash() {
			var name = window.location.hash.replace( '#', '' );
			var panel = /^[a-z]+$/.test( name ) && tabButton( name ) ? $( '[data-panel="' + tabName( name ) + '"]', root ) : null;

			if ( panel && ! panel.classList.contains( 'is-active' ) ) {
				openTab( name );
			}
		}

		openFromHash();
		window.addEventListener( 'hashchange', openFromHash );

		bindPickers( root, function () {
			if ( savebar ) {
				savebar.hidden = false;
			}

			refreshPreview( root );
			pairingHint( root );
		} );

		bindPreview( root );
		pairingHint( root );

		bindSupport( root );
		bindConsentTools( root );

		/*
		 * Saved on its own rather than through the save bar: the setting no longer
		 * has a control, so there is nothing for the form to collect.
		 */
		$$( '[data-np-visibility-open]', root ).forEach( function ( openUp ) {
			var holder = openUp.parentNode;
			var openStatus = ( holder && $( '[data-np-visibility-status]', holder ) ) || $( '[data-np-visibility-status]', root );

			openUp.addEventListener( 'click', function () {
				openUp.disabled = true;
				status( openStatus, S.saving || 'Saving…' );

				api( '/admin/settings', {
					method: 'POST',
					body: { settings: { visibility: 'everyone' } }
				} ).then( function () {
					status( openStatus, S.saved, 'ok' );
					window.location.reload();
				} ).catch( function ( error ) {
					status( openStatus, error.message, 'error' );
					openUp.disabled = false;
				} );
			} );
		} );

		/*
		 * The consent categories are several checkboxes standing for one setting, so
		 * they are gathered into the hidden field collect() reads.
		 */
		var catField = $( '[data-np="cookie_categories"]', root );

		if ( catField ) {
			$$( '[data-np-cookie-cat]', root ).forEach( function ( box ) {
				box.addEventListener( 'change', function () {
					var chosen = $$( '[data-np-cookie-cat]', root ).filter( function ( other ) {
						return other.checked;
					} ).map( function ( other ) {
						return other.value;
					} );

					catField.value = chosen.join( ',' );
					catField.dispatchEvent( new Event( 'change', { bubbles: true } ) );
				} );
			} );
		}

		// "See everything it knows" on Overview opens the tab rather than
		// leaving the owner to find it in the nav themselves.
		$$( '[data-np-goto-tab]', root ).forEach( function ( link ) {
			link.addEventListener( 'click', function ( event ) {
				event.preventDefault();

				var name = tabName( link.getAttribute( 'data-np-goto-tab' ) );
				var tab  = tabButton( name );
				var here = link.closest ? link.closest( '[data-panel="' + name + '"]' ) : null;
				var spot = here ? $( '.np-notice--action, .np-plan-card', here ) : null;
				var focus = link.getAttribute( 'data-np-focus' );

				if ( focus ) {
					if ( tab && ! here ) {
						tab.click();
					}

					highlight( root, focus );
				} else if ( spot ) {
					spot.scrollIntoView( { block: 'start' } );
				} else if ( tab ) {
					tab.click();
					$( '[data-np-tabs]', root ).scrollIntoView( { block: 'start' } );
				}
			} );
		} );

		$$( '[data-np-suggest]', root ).forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				var row = button.closest ? button.closest( '[data-np-todo]' ) : null;
				var note = row ? $( '[data-np-suggest-status]', row ) : null;
				var never = button.getAttribute( 'data-np-suggest' ) === 'never';

				$$( '[data-np-suggest]', row || root ).forEach( function ( other ) {
					other.disabled = true;
				} );
				status( note, S.saving || '' );

				api( '/admin/suggestions', {
					method: 'POST',
					body: {
						ability: button.getAttribute( 'data-np-suggest-ability' ),
						choice: button.getAttribute( 'data-np-suggest' )
					}
				} ).then( function () {
					status( note, never ? S.suggestNever : S.suggestLater, 'ok' );
					window.setTimeout( function () {
						if ( ! row ) {
							return;
						}

						var had = row.contains( document.activeElement ) || document.activeElement === document.body;
						var next = row.nextElementSibling;

						while ( next && next.hidden ) {
							next = next.nextElementSibling;
						}

						row.hidden = true;

						if ( had ) {
							var card = row.closest( '.np-card' );
							var target = ( next && $( 'button, a[href]', next ) ) || ( card && $( 'h2', card ) );

							if ( target ) {
								if ( target.tagName === 'H2' ) {
									target.setAttribute( 'tabindex', '-1' );
								}

								target.focus();
							}
						}
					}, 2000 );
				} ).catch( function ( error ) {
					status( note, error.message || S.saveFailed, 'error' );
					$$( '[data-np-suggest]', row || root ).forEach( function ( other ) {
						other.disabled = false;
					} );
				} );
			} );
		} );

		var showAgain = $( '[data-np-suggest-show]', root );

		if ( showAgain ) {
			showAgain.addEventListener( 'click', function () {
				var note = $( '[data-np-suggest-show-status]', root );

				showAgain.disabled = true;
				status( note, S.saving || '' );

				api( '/admin/suggestions', { method: 'POST', body: { choice: 'again' } } ).then( function () {
					status( note, S.saved, 'ok' );
				} ).catch( function ( error ) {
					status( note, error.message || S.saveFailed, 'error' );
					showAgain.disabled = false;
				} );
			} );
		}

		var keep = $( '[data-np-status-keep]', root );

		if ( keep ) {
			keep.addEventListener( 'click', function () {
				var note = $( '[data-np-status-keep-note]', root );

				keep.disabled = true;
				status( note, S.saving || '' );

				api( '/admin/status/keep', { method: 'POST', body: {} } ).then( function () {
					status( note, S.saved, 'ok' );
					window.setTimeout( function () {
						window.location.reload();
					}, 600 );
				} ).catch( function ( error ) {
					status( note, error.message || S.saveFailed, 'error' );
					keep.disabled = false;
				} );
			} );
		}

		// The page picker is only meaningful for one of the scope choices.
		var scope = $( '[data-np-scope]', root );
		var picker = $( '[data-np-pagepicker]', root );

		if ( scope && picker ) {
			scope.addEventListener( 'change', function () {
				picker.hidden = scope.value !== 'selected';
			} );
		}

		$$( '[data-np-autosave]', root ).forEach( function ( box ) {
			var row = box.closest ? box.closest( '.np-ability' ) : null;
			var line = row ? $( '[data-np-autosave-status]', row ) : null;

			var queue = Promise.resolve();

			box.addEventListener( 'change', function () {
				var wanted = box.checked;
				var change = {};

				change[ box.getAttribute( 'data-np' ) ] = wanted;
				status( line, S.saving || '' );

				queue = queue.then( function () {
					return api( '/admin/settings', {
						method: 'POST',
						body: { settings: change }
					} ).then( function () {
						status( line, S.saved, 'ok' );
						window.setTimeout( function () {
							if ( line && line.textContent === S.saved ) {
								status( line, '' );
							}
						}, 1600 );
					} ).catch( function ( error ) {
						box.checked = ! wanted;
						status( line, error.message || S.saveFailed, 'error' );
					} );
				} );
			} );
		} );

		// Dirty tracking.
		$$( '[data-np]', root ).forEach( function ( node ) {
			var event = ( node.tagName === 'SELECT' || node.type === 'checkbox' || node.type === 'color' )
				? 'change'
				: 'input';

			if ( node.hasAttribute( 'data-np-autosave' ) ) {
				return;
			}

			node.addEventListener( event, function () {
				if ( savebar ) {
					savebar.hidden = false;
				}
			} );
		} );

		if ( saveBtn ) {
			saveBtn.addEventListener( 'click', function () {
				saveBtn.disabled = true;
				status( saveStatus, '' );

				api( '/admin/settings', {
					method: 'POST',
					body: { settings: collect( root ) }
				} ).then( function ( data ) {
					var cleared = data && data.caches_cleared && data.caches_cleared.length ? data.caches_cleared.join( ', ' ) : '';
					status( saveStatus, cleared ? ( S.savedCleared || 'Saved. Cleared %s so shoppers see the change.' ).replace( '%s', cleared ) : S.saved, 'ok' );
					window.setTimeout( function () {
						if ( savebar ) {
							savebar.hidden = true;
						}
						status( saveStatus, '' );
					}, cleared ? 4000 : 1600 );
				} ).catch( function ( error ) {
					status( saveStatus, error.message || S.saveFailed, 'error' );
				} ).then( function () {
					saveBtn.disabled = false;
				} );
			} );
		}

		// The live switch saves immediately, it is the emergency brake, and
		// making someone find a Save button first would defeat the point.
		var live = $( '[data-np-live]', root );
		if ( live ) {
			live.addEventListener( 'change', function () {
				api( '/admin/settings', {
					method: 'POST',
					body: { settings: { kill_switch: ! live.checked } }
				} ).catch( function () {
					live.checked = ! live.checked;
				} );
			} );
		}

		// Scan buttons.
		$$( '[data-np-scan]', root ).forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				var scanStatus = $( '[data-np-scan-status]', root );
				var mode = button.getAttribute( 'data-mode' ) || 'incremental';
				var original = button.textContent;

				// The banner this button lives in, when it is in one. It names the
				// posts that changed, so it has to be retired once they are read.
				var notice = button.closest ? button.closest( '.np-notice--action' ) : null;

				$$( '[data-np-scan]', root ).forEach( function ( b ) {
					b.disabled = true;
				} );

				/*
				 * Say something immediately. Disabling the button is not feedback: the
				 * Overview banner has no progress bar for bindProgress() to write to, so
				 * reading the whole shop looked like a button that did nothing.
				 */
				button.textContent = S.reading || 'Reading...';
				status( scanStatus, S.readingStarted || '' );

				api( '/admin/settings', {
					method: 'POST',
					body: { settings: collect( root ) }
				} ).then( function () {
					return runScan( mode, function ( state ) {
						progress( state );
						status( scanStatus, state.label || '' );
					} );
				} ).then( function ( state ) {
					status( scanStatus, state.label, 'ok' );
					if ( savebar ) {
						savebar.hidden = true;
					}

					/*
					 * Those posts are read now. Leaving the list and the button up invites the
					 * owner to press it again for nothing.
					 */
					if ( notice ) {
						[ '.np-changed', '.np-changed__more', 'div > span' ].forEach( function ( sel ) {
							var gone = $( sel, notice );
							if ( gone ) {
								gone.parentNode.removeChild( gone );
							}
						} );

						var lead = $( 'strong', notice );
						if ( lead ) {
							lead.textContent = S.readingDone || '';
						}

						button.hidden = true;
					}
				} ).catch( function ( error ) {
					status( scanStatus, error.message, 'error' );
				} ).then( function () {
					/*
					 * Put the label back whatever happened. Restoring only on failure left every
					 * Read button outside the banner stuck on "Reading..." after a scan that
					 * had in fact finished.
					 */
					button.textContent = original;

					$$( '[data-np-scan]', root ).forEach( function ( b ) {
						b.disabled = false;
					} );
				} );
			} );
		} );

		// Retrieval preview.
		var previewBtn = $( '[data-np-preview]', root );
		var previewInput = $( '[data-np-preview-input]', root );
		var previewList = $( '[data-np-preview-results]', root );

		function runPreview() {
			if ( ! previewInput || ! previewInput.value.trim() ) {
				return;
			}

			previewBtn.disabled = true;
			previewList.innerHTML = '';

			api( '/admin/preview', {
				method: 'POST',
				body: { query: previewInput.value }
			} ).then( function ( data ) {
				if ( ! data.results || ! data.results.length ) {
					var empty = document.createElement( 'li' );
					empty.className = 'np-empty';
					empty.textContent = S.noResults;
					previewList.appendChild( empty );
					return;
				}

				data.results.forEach( function ( item ) {
					var row = document.createElement( 'li' );

					if ( item.url ) {
						var link = document.createElement( 'a' );
						link.href = item.url;
						link.target = '_blank';
						link.rel = 'noopener';
						link.textContent = item.title;
						row.appendChild( link );
					} else {
						var label = document.createElement( 'strong' );
						label.textContent = item.title;
						row.appendChild( label );
					}

					var type = document.createElement( 'span' );
					type.className = 'np-pill';
					type.textContent = item.type;
					row.appendChild( type );

					previewList.appendChild( row );
				} );
			} ).catch( function ( error ) {
				previewList.innerHTML = '';
				var row = document.createElement( 'li' );
				row.className = 'is-error';
				row.textContent = error.message;
				previewList.appendChild( row );
			} ).then( function () {
				previewBtn.disabled = false;
			} );
		}

		if ( previewBtn ) {
			previewBtn.addEventListener( 'click', runPreview );
		}

		if ( previewInput ) {
			previewInput.addEventListener( 'keydown', function ( event ) {
				if ( event.key === 'Enter' ) {
					event.preventDefault();
					runPreview();
				}
			} );
		}

		// Shop health. Cheap enough to recompute on demand, no AI call.
		$$( '[data-np-health-run]', root ).forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				var healthStatus = $( '[data-np-health-status]', root );

				button.disabled = true;
				status( healthStatus, S.checking || 'Reading your catalogue…' );

				api( '/admin/health', { method: 'POST' } ).then( function () {
					window.location.reload();
				} ).catch( function ( error ) {
					status( healthStatus, error.message, 'error' );
					button.disabled = false;
				} );
			} );
		} );

		// Reset.
		var resetBtn = $( '[data-np-reset]', root );
		if ( resetBtn ) {
			resetBtn.addEventListener( 'click', function () {
				if ( ! window.confirm( S.confirmReset ) ) {
					return;
				}

				resetBtn.disabled = true;

				api( '/admin/index', {
					method: 'POST',
					body: { action: 'reset' }
				} ).then( function () {
					window.location.reload();
				} ).catch( function ( error ) {
					window.alert( error.message );
					resetBtn.disabled = false;
				} );
			} );
		}

		bindFiles( root );
	}


	/**
	 * Tick an unanswered question off the worklist.
	 *
	 * Optimistic: the line strikes through the moment it is clicked, and only
	 * un-strikes if the write actually failed. A merchant working down a list of
	 * forty gaps should not wait for a round trip per tick.
	 */
	function bindQuestions( root ) {
		root.addEventListener( 'change', function ( event ) {
			var box = event.target.closest( '[data-np-handled]' );
			if ( ! box ) {
				return;
			}

			var item = box.closest( '.np-worklist__item' );
			var done = box.checked;

			if ( item ) {
				item.classList.toggle( 'is-done', done );
			}

			api( '/admin/questions/' + box.getAttribute( 'data-np-handled' ), {
				method: 'POST',
				body: { handled: done }
			} ).then( function () {
				root.dispatchEvent( new CustomEvent( 'nili:questions-changed' ) );
			} ).catch( function () {
				// Put it back the way it was; nothing was saved.
				box.checked = ! done;
				if ( item ) {
					item.classList.toggle( 'is-done', ! done );
				}
			} );
		} );
	}

	function bindSeo( root ) {
		var panel = $( '[data-np-seo]', root );
		var tab = $( '[data-tab="health"]', root );
		var health = $( '[data-np-seo-health]', root );

		if ( ! panel || ! tab ) {
			return;
		}

		var loaded = false;
		var notice = document.createElement( 'div' );

		notice.className = 'np-seo-undo';
		notice.setAttribute( 'role', 'status' );
		panel.parentNode.insertBefore( notice, panel );

		function viewPath( query ) {
			var joiner = cfg.restUrl.indexOf( '?' ) === -1 ? '?' : '&';
			var params = new URLSearchParams( query );

			params.delete( 'page' );

			return '/admin/seo/view' + joiner + params.toString();
		}

		function showHealth() {
			if ( health ) {
				health.hidden = ! $( '[data-np-seo-shows-health]', panel );
			}
		}

		function load( query, moveFocus ) {
			panel.setAttribute( 'aria-busy', 'true' );

			return api( viewPath( query ) ).then( function ( data ) {
				panel.innerHTML = data.html || '';
				loaded = true;
				showHealth();

				if ( moveFocus ) {
					var heading = $( '[data-np-seo-focus]', panel );

					if ( heading ) {
						heading.focus( { preventScroll: true } );
						heading.scrollIntoView( { block: 'nearest' } );
					}
				}
			} ).catch( function ( error ) {
				panel.textContent = error.message;
			} ).then( function () {
				panel.removeAttribute( 'aria-busy' );
			} );
		}

		function runScan( button ) {
			var line = $( '[data-np-seo-scan-status]', panel );
			var progress = button.getAttribute( 'data-np-seo-progress' ) || '';

			button.disabled = true;
			status( line, button.getAttribute( 'data-np-seo-working' ) );

			function step( first ) {
				return api( '/admin/seo/scan', { method: 'POST', body: { start: first } } ).then( function ( state ) {
					if ( state.status !== 'running' ) {
						return load( window.location.search, true );
					}

					status( line, progress.replace( '%1$s', state.done ).replace( '%2$s', state.total ) );

					if ( state.busy ) {
						return new Promise( function ( resolve ) {
							window.setTimeout( resolve, 2000 );
						} ).then( function () {
							return step( false );
						} );
					}

					return step( false );
				} );
			}

			step( true ).catch( function ( error ) {
				status( line, error.message, 'error' );
				button.disabled = false;
			} );
		}

		function tickQuestions( ids, done ) {
			ids.forEach( function ( id ) {
				var box = $( '[data-np-handled="' + id + '"]', root );

				if ( ! box ) {
					return;
				}

				box.checked = done;

				if ( box.closest( '.np-worklist__item' ) ) {
					box.closest( '.np-worklist__item' ).classList.toggle( 'is-done', done );
				}
			} );
		}

		function markQuestions( ids, done ) {
			return api( '/admin/seo/questions', { method: 'POST', body: { ids: ids, done: done } } ).then( function ( data ) {
				tickQuestions( data.ids || [], done );

				return data.ids || [];
			} );
		}

		function showNotice( text, ids ) {
			var line = document.createElement( 'span' );

			line.textContent = text;
			notice.textContent = '';
			notice.appendChild( line );

			if ( ! ids ) {
				return;
			}

			var undo = document.createElement( 'button' );

			undo.type = 'button';
			undo.className = 'np-seo-btn np-seo-btn--plain';
			undo.textContent = S.seoUndo;
			notice.appendChild( undo );

			undo.addEventListener( 'click', function () {
				undo.disabled = true;

				markQuestions( ids, false ).then( function () {
					showNotice( S.seoPutBack );

					return load( window.location.search, true );
				} ).catch( function ( error ) {
					undo.disabled = false;
					line.textContent = error.message;
				} );
			} );
		}

		function markDone( button ) {
			var ids = button.getAttribute( 'data-np-seo-done' ).split( ',' ).map( Number );
			var question = button.getAttribute( 'data-np-seo-question' ) || '';

			button.disabled = true;

			markQuestions( ids, true ).then( function ( changed ) {
				showNotice( S.seoMarkedDone.replace( '%s', function () { return question; } ), changed );

				return load( window.location.search, false );
			} ).then( function () {
				var undo = $( 'button', notice );

				if ( undo ) {
					undo.focus();
				}
			} ).catch( function ( error ) {
				button.disabled = false;
				showNotice( error.message );
			} );
		}

		root.addEventListener( 'nili:questions-changed', function () {
			loaded = false;
		} );

		tab.addEventListener( 'click', function () {
			if ( ! loaded ) {
				load( window.location.search, false );
			}
		} );

		panel.addEventListener( 'click', function ( event ) {
			var scan = event.target.closest( '[data-np-seo-scan]' );

			if ( scan ) {
				runScan( scan );
				return;
			}

			var done = event.target.closest( '[data-np-seo-done]' );

			if ( done ) {
				markDone( done );
				return;
			}

			var link = event.target.closest( 'a[data-np-seo-link]' );

			if ( ! link || event.metaKey || event.ctrlKey || event.shiftKey ) {
				return;
			}

			event.preventDefault();
			window.history.pushState( {}, '', link.href );
			load( new URL( link.href ).search, true );
		} );

		panel.addEventListener( 'submit', function ( event ) {
			var form = event.target.closest( '[data-np-seo-search]' );

			if ( ! form ) {
				return;
			}

			event.preventDefault();

			var query = new URLSearchParams( new FormData( form ) );

			Array.from( query.keys() ).forEach( function ( key ) {
				if ( query.get( key ) === '' ) {
					query.delete( key );
				}
			} );

			window.history.pushState( {}, '', window.location.pathname + '?' + query.toString() + '#health' );
			load( query.toString(), false );
		} );

		panel.addEventListener( 'change', function ( event ) {
			var box = event.target.closest( '[data-np-seo-email]' );

			if ( ! box ) {
				return;
			}

			var line = $( '[data-np-seo-email-status]', panel );

			box.disabled = true;

			api( '/admin/seo/email', { method: 'POST', body: { enabled: box.checked } } ).then( function ( data ) {
				box.checked = !! data.enabled;
				status( line, S.saved, 'ok' );
			} ).catch( function ( error ) {
				box.checked = ! box.checked;
				status( line, error.message, 'error' );
			} ).then( function () {
				box.disabled = false;
			} );
		} );

		window.addEventListener( 'popstate', function () {
			if ( tab.classList.contains( 'is-active' ) ) {
				load( window.location.search, true );
			}
		} );

		if ( window.location.hash === '#health' || new URLSearchParams( window.location.search ).get( 'seo' ) ) {
			tab.click();
		}
	}

	/* ------------------------------------------------------------------ */

	function initReconnect( root ) {
		var button = $( '[data-np-reconnect]', root );
		var note = $( '[data-np-reconnect-status]', root );

		if ( ! button ) {
			return;
		}

		button.addEventListener( 'click', function () {
			button.disabled = true;
			status( note, S.reconnecting );

			api( '/admin/connect', { method: 'POST', body: { provider: ( cfg.settings && cfg.settings.provider ) || 'nilicloud' } } ).then( function () {
				status( note, S.reconnected, 'ok' );
				window.setTimeout( function () {
					window.location.reload();
				}, 600 );
			} ).catch( function ( error ) {
				status( note, error.message, 'error' );
				button.disabled = false;
			} );
		} );
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		initReconnect( document );

		var wizard = $( '[data-np-wizard]' );
		if ( wizard ) {
			initWizard( wizard );
			return;
		}

		var admin = $( '[data-np-admin]' );
		if ( admin ) {
			initAdmin( admin );
			bindQuestions( admin );
			bindSeo( admin );
		}
	} );
} )();

( function () {
	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest ? event.target.closest( '[data-nili-sc]' ) : null;
		if ( ! button ) {
			return;
		}

		var item = button.closest( '[data-nili-sc-id]' );
		var panel = button.closest( '[data-nili-sc-nonce]' );
		if ( ! item || ! panel ) {
			return;
		}

		var body = new URLSearchParams( {
			action: 'nili_dismiss_site_check',
			nonce: panel.getAttribute( 'data-nili-sc-nonce' ),
			id: item.getAttribute( 'data-nili-sc-id' ),
			mode: button.getAttribute( 'data-nili-sc' )
		} );

		item.remove();
		if ( ! panel.querySelector( '[data-nili-sc-id]' ) ) {
			panel.remove();
		}

		if ( typeof window.ajaxurl === 'string' ) {
			fetch( window.ajaxurl, { method: 'POST', credentials: 'same-origin', body: body } );
		}
	} );
}() );

( function () {
	'use strict';

	var cfg = window.niliAdmin;

	if ( ! cfg || ! cfg.restUrl ) {
		return;
	}

	var strings = null;

	function say( key ) {
		if ( ! strings ) {
			strings = {};
			var holder = document.querySelector( '[data-np-owner-strings]' );

			if ( holder ) {
				try {
					strings = JSON.parse( holder.getAttribute( 'data-np-owner-strings' ) ) || {};
				} catch ( e ) {
					strings = {};
				}
			}
		}

		return strings[ key ] || '';
	}

	function call( path, method, body ) {
		return fetch( cfg.restUrl + path, {
			method: method,
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': cfg.nonce, 'Content-Type': 'application/json' },
			body: body ? JSON.stringify( body ) : undefined
		} ).then( function ( response ) {
			return response.json().catch( function () {
				return {};
			} ).then( function ( data ) {
				if ( ! response.ok ) {
					throw new Error( data.message || say( 'error' ) );
				}

				return data;
			} );
		} );
	}

	function note( node, text, kind ) {
		if ( ! node ) {
			return;
		}

		node.textContent = text || '';
		node.className = 'np-status' + ( kind ? ' is-' + kind : '' );
	}

	function busy( form, on ) {
		Array.prototype.forEach.call( form.querySelectorAll( 'button, textarea, input' ), function ( control ) {
			control.disabled = on;
		} );
	}

	function openForm( box, focus ) {
		var form = box.querySelector( '[data-np-answer-form]' );
		var opener = box.querySelector( '[data-np-answer-open]' );

		form.hidden = false;

		if ( opener ) {
			opener.setAttribute( 'aria-expanded', 'true' );
		}

		if ( focus ) {
			form.querySelector( 'textarea' ).focus();
		}

		return form;
	}

	function closeForm( box ) {
		var form = box.querySelector( '[data-np-answer-form]' );
		var opener = box.querySelector( '[data-np-answer-open]' );

		form.hidden = true;

		if ( opener ) {
			opener.setAttribute( 'aria-expanded', 'false' );
			opener.focus();
		}
	}

	function fillItem( item, answer ) {
		item.setAttribute( 'data-answer-id', answer.id );
		item.querySelector( '[data-np-answer-q]' ).textContent = answer.question;
		item.querySelector( '[data-np-answer-a]' ).textContent = answer.answer;

		var form = item.querySelector( '[data-np-answer-edit-form]' );
		var edit = item.querySelector( '[data-np-answer-edit]' );

		form.id = 'np-answer-edit-' + answer.id;
		edit.setAttribute( 'aria-controls', form.id );
		form.querySelector( 'input[name="question"]' ).value = answer.question;
		form.querySelector( 'textarea[name="answer"]' ).value = answer.answer;

		var product = form.querySelector( 'input[name="product"]' );
		var page = item.querySelector( '[data-np-answer-page]' );

		if ( product ) {
			product.value = answer.product || '';
		}

		if ( page ) {
			page.hidden = ! answer.product;
			page.querySelector( '[data-np-answer-page-name]' ).textContent = String( answer.product || '' ).replace( /\s*\(#\d+\)$/, '' );
		}
	}

	function addToList( answer ) {
		var card = document.querySelector( '[data-np-answers]' );

		if ( ! card ) {
			return;
		}

		var list = card.querySelector( '[data-np-answerlist]' );
		var template = card.querySelector( '[data-np-answer-template]' );
		var empty = card.querySelector( '[data-np-answers-empty]' );

		if ( ! list || ! template || ! template.content ) {
			return;
		}

		var item = template.content.querySelector( '.np-answerlist__item' ).cloneNode( true );

		fillItem( item, answer );
		list.insertBefore( item, list.firstChild );

		if ( empty ) {
			empty.hidden = true;
		}
	}

	function bindAnswerIt( root ) {
		root.addEventListener( 'click', function ( event ) {
			var opener = event.target.closest( '[data-np-answer-open]' );
			var drafter = event.target.closest( '[data-np-answer-draft]' );
			var cancel = event.target.closest( '[data-np-answer-form] [data-np-answer-cancel]' );
			var box = event.target.closest( '[data-np-answer]' );

			if ( ! box ) {
				return;
			}

			if ( opener ) {
				if ( box.querySelector( '[data-np-answer-form]' ).hidden ) {
					openForm( box, true );
				} else {
					closeForm( box );
				}

				return;
			}

			if ( cancel ) {
				closeForm( box );

				return;
			}

			if ( ! drafter ) {
				return;
			}

			var form = openForm( box, false );
			var field = form.querySelector( 'textarea' );
			var line = form.querySelector( '[data-np-answer-status]' );

			drafter.disabled = true;
			busy( form, true );
			note( line, say( 'drafting' ) );

			var draftAsked = box.querySelector( 'input[name="question"]' );

			call( '/admin/answers/draft', 'POST', { question: draftAsked && draftAsked.value.trim() ? draftAsked.value : box.getAttribute( 'data-question' ) } ).then( function ( data ) {
				busy( form, false );

				if ( data.found && data.draft ) {
					field.value = data.draft;
					note( line, say( 'drafted' ), 'ok' );
				} else {
					note( line, say( 'notFound' ) );
				}

				field.focus();
			} ).catch( function ( error ) {
				busy( form, false );
				note( line, error.message, 'error' );
				field.focus();
			} ).then( function () {
				drafter.disabled = false;
			} );
		} );

		root.addEventListener( 'submit', function ( event ) {
			var form = event.target.closest( '[data-np-answer-form]' );

			if ( ! form ) {
				return;
			}

			event.preventDefault();

			var box = form.closest( '[data-np-answer]' );
			var line = form.querySelector( '[data-np-answer-status]' );
			var field = form.querySelector( 'textarea' );

			busy( form, true );
			note( line, say( 'saving' ) );

			var asked = form.querySelector( 'input[name="question"]' );

			var onPage = form.querySelector( 'input[name="product"]' );

			call( '/admin/answers', 'POST', {
				interaction: box.getAttribute( 'data-interaction' ),
				question: asked && asked.value.trim() ? asked.value : box.getAttribute( 'data-question' ),
				original: box.getAttribute( 'data-question' ),
				answer: field.value,
				product: onPage && onPage.checked ? onPage.value : 0,
				page: form.querySelector( 'input[name="page"]' ) && form.querySelector( 'input[name="page"]' ).checked ? form.querySelector( 'input[name="page"]' ).value : 0,
				also: box.getAttribute( 'data-also' ) || ''
			} ).then( function ( data ) {
				busy( form, false );
				field.value = '';
				note( line, say( 'saved' ), 'ok' );

				var item = box.closest( '.np-worklist__item' );
				var tick = item ? item.querySelector( '[data-np-handled]' ) : null;

				if ( item ) {
					item.classList.add( 'is-done' );
				}

				if ( tick ) {
					tick.checked = true;
				}

				if ( data.answer ) {
					addToList( data.answer );
				}

				root.dispatchEvent( new CustomEvent( 'nili:questions-changed' ) );
			} ).catch( function ( error ) {
				busy( form, false );
				note( line, error.message, 'error' );
				field.focus();
			} );
		} );

		root.addEventListener( 'keydown', function ( event ) {
			if ( 'Escape' !== event.key ) {
				return;
			}

			var form = event.target.closest( '[data-np-answer-form]' );

			if ( form && ! form.hidden ) {
				closeForm( form.closest( '[data-np-answer]' ) );
			}
		} );
	}

	function bindYourAnswers( root ) {
		root.addEventListener( 'click', function ( event ) {
			var item = event.target.closest( '.np-answerlist__item' );

			if ( ! item || ! item.closest( '[data-np-answerlist]' ) ) {
				return;
			}

			var form = item.querySelector( '[data-np-answer-edit-form]' );
			var edit = item.querySelector( '[data-np-answer-edit]' );

			if ( event.target.closest( '[data-np-answer-edit]' ) ) {
				form.hidden = ! form.hidden;
				edit.setAttribute( 'aria-expanded', form.hidden ? 'false' : 'true' );

				if ( ! form.hidden ) {
					form.querySelector( 'textarea' ).focus();
				}

				return;
			}

			if ( event.target.closest( '[data-np-answer-cancel]' ) ) {
				form.hidden = true;
				edit.setAttribute( 'aria-expanded', 'false' );
				edit.focus();

				return;
			}

			if ( ! event.target.closest( '[data-np-answer-delete]' ) ) {
				return;
			}

			if ( ! window.confirm( say( 'confirmDelete' ) ) ) {
				return;
			}

			var card = item.closest( '[data-np-answers]' );
			var line = card ? card.querySelector( '[data-np-answers-status]' ) : null;
			var list = item.parentNode;

			call( '/admin/answers/' + item.getAttribute( 'data-answer-id' ), 'DELETE' ).then( function () {
				item.remove();
				note( line, say( 'deleted' ), 'ok' );

				if ( card && ! list.querySelector( '.np-answerlist__item' ) ) {
					card.querySelector( '[data-np-answers-empty]' ).hidden = false;
				}

				if ( card ) {
					card.querySelector( 'h2' ).setAttribute( 'tabindex', '-1' );
					card.querySelector( 'h2' ).focus();
				}
			} ).catch( function ( error ) {
				note( line, error.message, 'error' );
			} );
		} );

		root.addEventListener( 'submit', function ( event ) {
			var form = event.target.closest( '[data-np-answer-edit-form]' );

			if ( ! form ) {
				return;
			}

			event.preventDefault();

			var item = form.closest( '.np-answerlist__item' );
			var edit = item.querySelector( '[data-np-answer-edit]' );
			var line = form.querySelector( '[data-np-answer-status]' );

			busy( form, true );
			note( line, say( 'saving' ) );

			call( '/admin/answers/' + item.getAttribute( 'data-answer-id' ), 'POST', {
				question: form.querySelector( 'input[name="question"]' ).value,
				answer: form.querySelector( 'textarea[name="answer"]' ).value,
				product: form.querySelector( 'input[name="product"]' ) ? form.querySelector( 'input[name="product"]' ).value : ''
			} ).then( function ( data ) {
				busy( form, false );
				note( line, '' );
				fillItem( item, data.answer );
				form.hidden = true;
				edit.setAttribute( 'aria-expanded', 'false' );
				edit.focus();

				var card = item.closest( '[data-np-answers]' );
				note( card ? card.querySelector( '[data-np-answers-status]' ) : null, say( 'saved' ), 'ok' );
			} ).catch( function ( error ) {
				busy( form, false );
				note( line, error.message, 'error' );
			} );
		} );

		root.addEventListener( 'keydown', function ( event ) {
			if ( 'Escape' !== event.key ) {
				return;
			}

			var form = event.target.closest( '[data-np-answer-edit-form]' );

			if ( form && ! form.hidden ) {
				var edit = form.closest( '.np-answerlist__item' ).querySelector( '[data-np-answer-edit]' );

				form.hidden = true;
				edit.setAttribute( 'aria-expanded', 'false' );
				edit.focus();
			}
		} );
	}

	function bindInbox( root ) {
		root.addEventListener( 'click', function ( event ) {
			var button = event.target.closest( '[data-np-inbox-decide]' );

			if ( ! button ) {
				return;
			}

			var item = button.closest( '[data-np-inbox-item]' );
			var card = item.closest( '[data-np-inbox]' );
			var line = item.querySelector( '.np-status' );
			var verb = button.getAttribute( 'data-np-inbox-decide' );

			Array.prototype.forEach.call( item.querySelectorAll( 'button' ), function ( other ) {
				other.disabled = true;
			} );
			note( line, say( 'working' ) );

			call( '/admin/inbox/' + verb, 'POST', {
				source: item.getAttribute( 'data-source' ),
				id: item.getAttribute( 'data-id' )
			} ).then( function ( data ) {
				var next = item.nextElementSibling || item.previousElementSibling;

				if ( data && data.message ) {
					var done = document.createElement( 'p' );
					done.className = 'np-note';
					done.setAttribute( 'role', 'status' );
					done.textContent = data.message;
					card.parentNode.insertBefore( done, card );
				}

				item.remove();

				if ( ! card.querySelector( '[data-np-inbox-item]' ) ) {
					var after = card.nextElementSibling;
					var todo  = document.querySelector( '[data-np-todo="inbox"]' );

					card.remove();

					if ( todo ) {
						todo.remove();
					}

					if ( after ) {
						after.setAttribute( 'tabindex', '-1' );
						after.focus();
					}

					return;
				}

				var target = next ? next.querySelector( 'button' ) : null;

				if ( target ) {
					target.focus();
				}
			} ).catch( function ( error ) {
				Array.prototype.forEach.call( item.querySelectorAll( 'button' ), function ( other ) {
					other.disabled = false;
				} );
				note( line, error.message, 'error' );
			} );
		} );
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		var root = document.querySelector( '[data-np-admin]' );

		if ( ! root ) {
			return;
		}

		bindAnswerIt( root );
		bindYourAnswers( root );
		bindInbox( root );
	} );
}() );

( function () {
	var cfg = window.niliAdmin;

	if ( ! cfg || ! cfg.restUrl ) {
		return;
	}

	function post( path, body ) {
		return fetch( cfg.restUrl + path, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': cfg.nonce, 'Content-Type': 'application/json' },
			body: JSON.stringify( body )
		} ).then( function ( response ) {
			return response.json().catch( function () {
				return {};
			} ).then( function ( data ) {
				if ( ! response.ok ) {
					throw new Error( data.message || ( cfg.strings && cfg.strings.genericError ) || '' );
				}
				return data;
			} );
		} );
	}

	document.addEventListener( 'click', function ( event ) {
		var close = event.target.closest ? event.target.closest( '[data-np-alert-dismiss]' ) : null;

		if ( ! close ) {
			return;
		}

		var alert = close.closest( '[data-np-alert]' );
		var group = close.closest( '[data-np-alerts]' );

		if ( ! alert ) {
			return;
		}

		post( '/admin/alerts/dismiss', { id: alert.getAttribute( 'data-np-alert' ) } ).catch( function () {} );
		alert.remove();

		if ( group && ! group.querySelector( '[data-np-alert]' ) ) {
			group.remove();
		}
	} );

	document.addEventListener( 'DOMContentLoaded', function () {
		var card = document.querySelector( '[data-np-ask]' );

		if ( ! card ) {
			return;
		}

		var input = card.querySelector( '[data-np-ask-input]' );
		var button = card.querySelector( '[data-np-ask-button]' );
		var answer = card.querySelector( '[data-np-ask-answer]' );
		var count = card.querySelector( '[data-np-ask-count]' );

		function ask() {
			var question = input.value.trim();

			if ( ! question || button.disabled ) {
				return;
			}

			button.disabled = true;
			answer.hidden = false;
			answer.classList.remove( 'is-error' );
			answer.textContent = card.getAttribute( 'data-np-ask-wait' ) || '';

			post( '/admin/ask', { question: question } ).then( function ( data ) {
				answer.textContent = data.answer || '';

				if ( count && typeof data.left === 'number' ) {
					count.textContent = ( card.getAttribute( 'data-np-ask-left' ) || '%s' ).replace( '%s', String( data.left ) );
				}

				button.disabled = data.left === 0;
			} ).catch( function ( error ) {
				answer.classList.add( 'is-error' );
				answer.textContent = error.message;
				button.disabled = false;
			} );
		}

		button.addEventListener( 'click', ask );
		input.addEventListener( 'keydown', function ( event ) {
			if ( 'Enter' === event.key ) {
				event.preventDefault();
				ask();
			}
		} );
	} );
}() );
