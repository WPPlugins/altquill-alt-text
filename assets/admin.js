/* AltQuill Alt Text: "Fill missing alt text" runs one image per request so no request outlives a host's time limit. */
( function () {
	'use strict';
	var cfg = window.catalt;
	if ( ! cfg ) {
		return;
	}
	var runBtn = document.getElementById( 'catalt-run' );
	var stopBtn = document.getElementById( 'catalt-stop' );
	var statusEl = document.getElementById( 'catalt-status' );
	var tbody = document.getElementById( 'catalt-pending' );
	var usageEl = document.getElementById( 'catalt-usage' );
	var all = document.getElementById( 'catalt-all' );
	var missingEl = document.getElementById( 'catalt-missing' );
	var stopped = false;

	function fmt( s ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		return s.replace( /%(\d)\$d/g, function ( m, n ) {
			return String( args[ n - 1 ] );
		} );
	}
	function say( text, isError ) {
		if ( statusEl ) {
			statusEl.textContent = text;
			statusEl.className = 'catalt-status' + ( isError ? ' catalt-error' : '' );
		}
	}
	function post( action, data ) {
		var body = new URLSearchParams( Object.assign( { action: action, _ajax_nonce: cfg.nonce }, data || {} ) );
		return fetch( cfg.ajax, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( r ) {
			return r.json();
		} );
	}
	function wait( ms ) {
		return new Promise( function ( resolve ) {
			setTimeout( resolve, ms );
		} );
	}
	function addRow( html ) {
		if ( ! tbody || ! html ) {
			return;
		}
		var empty = tbody.querySelector( '.catalt-empty' );
		if ( empty ) {
			empty.hidden = true;
		}
		tbody.insertAdjacentHTML( 'afterbegin', html );
	}
	function finish( text, isError ) {
		runBtn.disabled = false;
		stopBtn.hidden = true;
		say( text, isError );
	}

	function generate( id, attempt ) {
		return post( 'catalt_generate_one', { id: id } ).then( function ( res ) {
			if ( res && res.success ) {
				return res.data;
			}
			var d = ( res && res.data ) || {};
			if ( d.retry && attempt < 3 && ! stopped ) {
				say( cfg.i18n.busy );
				return wait( 30000 ).then( function () {
					return generate( id, attempt + 1 );
				} );
			}
			d.failed = true;
			return d;
		} );
	}

	function run() {
		stopped = false;
		runBtn.disabled = true;
		stopBtn.hidden = false;
		say( cfg.i18n.starting );
		post( 'catalt_queue' ).then( function ( res ) {
			if ( ! res || ! res.success ) {
				finish( ( res && res.data && res.data.message ) || cfg.i18n.neterr, true );
				return;
			}
			var ids = res.data.ids;
			if ( ! ids.length ) {
				finish( cfg.i18n.nothing );
				return;
			}
			var done = 0, ok = 0, failed = 0, i = 0;
			function next() {
				if ( stopped ) {
					finish( cfg.i18n.stopped );
					return;
				}
				if ( i >= ids.length ) {
					finish( fmt( cfg.i18n.done, ok, failed ) );
					return;
				}
				say( fmt( cfg.i18n.progress, done, ids.length ) );
				generate( ids[ i++ ], 1 ).then( function ( d ) {
					done++;
					if ( d.failed ) {
						failed++;
						if ( d.stop ) {
							finish( d.message, true );
							return;
						}
					} else {
						ok++;
						addRow( d.row );
						if ( missingEl && cfg.i18n.missing ) {
							missingEl.textContent = fmt( cfg.i18n.missing, Math.max( 0, ids.length - done ) );
						}
						if ( usageEl && d.usage ) {
							usageEl.textContent = d.usage;
						}
					}
					next();
				} ).catch( function () {
					finish( cfg.i18n.neterr, true );
				} );
			}
			next();
		} ).catch( function () {
			finish( cfg.i18n.neterr, true );
		} );
	}

	if ( runBtn ) {
		runBtn.addEventListener( 'click', run );
		stopBtn.addEventListener( 'click', function () {
			stopped = true;
			stopBtn.hidden = true;
		} );
		if ( cfg.autorun && ! runBtn.disabled ) {
			run();
		}
	}
	if ( all && tbody ) {
		all.addEventListener( 'change', function () {
			tbody.querySelectorAll( 'input[type=checkbox]' ).forEach( function ( box ) {
				box.checked = all.checked;
			} );
		} );
	}
	// Enter in an alt text box must not submit the whole table as "Approve selected".
	if ( tbody ) {
		tbody.addEventListener( 'keydown', function ( e ) {
			if ( 'Enter' === e.key && 'INPUT' === e.target.tagName && 'text' === e.target.type ) {
				e.preventDefault();
			}
		} );
	}
}() );
