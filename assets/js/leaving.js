( function () {
	'use strict';

	var cfg = window.niliLeaving;

	if ( ! cfg ) {
		return;
	}

	var row = document.querySelector( 'tr[data-plugin="' + cfg.plugin + '"]' );
	var link = row ? row.querySelector( '.deactivate a' ) : null;

	if ( ! link ) {
		return;
	}

	var S = cfg.strings;
	var dialog = document.createElement( 'dialog' );
	dialog.className = 'nili-leaving';

	var form = document.createElement( 'form' );
	form.method = 'dialog';

	var title = document.createElement( 'h2' );
	title.textContent = S.title;
	form.appendChild( title );

	var list = document.createElement( 'div' );
	list.className = 'nili-leaving__reasons';

	Object.keys( cfg.reasons ).forEach( function ( key ) {
		var label = document.createElement( 'label' );
		var input = document.createElement( 'input' );
		input.type = 'radio';
		input.name = 'nili_reason';
		input.value = key;
		label.appendChild( input );
		label.appendChild( document.createTextNode( ' ' + cfg.reasons[ key ] ) );
		list.appendChild( label );
	} );

	form.appendChild( list );

	var noteLabel = document.createElement( 'label' );
	noteLabel.className = 'nili-leaving__note';
	noteLabel.textContent = S.note;
	var note = document.createElement( 'textarea' );
	note.maxLength = 200;
	note.rows = 2;
	noteLabel.appendChild( note );
	form.appendChild( noteLabel );

	var privacy = document.createElement( 'p' );
	privacy.className = 'nili-leaving__privacy';
	privacy.textContent = S.privacy;
	form.appendChild( privacy );

	var actions = document.createElement( 'div' );
	actions.className = 'nili-leaving__actions';

	function button( text, cls ) {
		var b = document.createElement( 'button' );
		b.type = 'button';
		b.className = cls;
		b.textContent = text;
		actions.appendChild( b );
		return b;
	}

	var send = button( S.send, 'button button-primary' );
	var skip = button( S.skip, 'button' );
	var cancel = button( S.cancel, 'button-link' );
	send.disabled = true;

	form.appendChild( actions );
	dialog.appendChild( form );
	document.body.appendChild( dialog );

	list.addEventListener( 'change', function () {
		send.disabled = ! form.querySelector( 'input[name="nili_reason"]:checked' );
	} );

	function leave() {
		window.location.href = link.href;
	}

	link.addEventListener( 'click', function ( event ) {
		if ( typeof dialog.showModal !== 'function' ) {
			return;
		}
		event.preventDefault();
		dialog.showModal();
	} );

	cancel.addEventListener( 'click', function () {
		dialog.close();
	} );

	skip.addEventListener( 'click', leave );

	send.addEventListener( 'click', function () {
		var picked = form.querySelector( 'input[name="nili_reason"]:checked' );

		if ( ! picked ) {
			return;
		}

		send.disabled = true;
		skip.disabled = true;

		var done = false;
		var finish = function () {
			if ( ! done ) {
				done = true;
				leave();
			}
		};

		window.setTimeout( finish, 5000 );

		fetch( cfg.restUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce },
			body: JSON.stringify( { reason: picked.value, note: note.value } )
		} ).then( finish, finish );
	} );
} )();
