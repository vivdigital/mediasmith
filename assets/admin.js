/* MediaSmith admin helpers. No dependencies. */
( function () {
	'use strict';
	var l10n = window.mediasmithAdmin || {};

	function bulkForm() {
		return document.getElementById( 'mediasmith-bulk' );
	}

	function toggleConfirm() {
		var form = bulkForm();
		if ( ! form ) {
			return;
		}
		var action = form.querySelector( '[name="ms_action"]' );
		var overwrite = form.querySelector( '[name="overwrite"]' );
		var box = form.querySelector( '.mediasmith-confirm-overwrite' );
		if ( box && action && overwrite ) {
			box.hidden = ! ( 'meta' === action.value && overwrite.checked );
		}
	}

	document.addEventListener( 'change', function ( e ) {
		if ( e.target && ( 'ms_action' === e.target.name || 'overwrite' === e.target.name ) ) {
			toggleConfirm();
		}
	} );

	document.addEventListener( 'submit', function ( e ) {
		var form = e.target;
		if ( form && 'mediasmith-bulk' === form.id ) {
			var action = form.querySelector( '[name="ms_action"]' );
			var overwrite = form.querySelector( '[name="overwrite"]' );
			if ( action && overwrite && 'meta' === action.value && overwrite.checked ) {
				if ( ! window.confirm( l10n.confirmOverwrite || 'Continue?' ) ) {
					e.preventDefault();
				}
			}
		}
	} );

	document.addEventListener( 'click', function ( e ) {
		var btn = e.target && e.target.closest ? e.target.closest( '.mediasmith-undo' ) : null;
		if ( btn && ! window.confirm( l10n.confirmUndo || 'Undo?' ) ) {
			e.preventDefault();
		}
	} );

	// Inline actions (Media list rows, attachment edit screen, Media modal).
	function api( path, method ) {
		return window.fetch( l10n.rest + path, {
			method: method,
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': l10n.nonce, 'Content-Type': 'application/json' }
		} ).then( function ( r ) {
			return r.json().then( function ( body ) {
				if ( ! r.ok ) {
					throw new Error( ( body && body.message ) || l10n.failed );
				}
				return body;
			} );
		} );
	}

	function currentAltField( id ) {
		return document.querySelector( '#attachment-details-two-column-alt-text, #attachment-details-alt-text, #attachment_alt, [name="attachments[' + id + '][image_alt]"]' );
	}

	document.addEventListener( 'click', function ( e ) {
		var el = e.target && e.target.closest ? e.target.closest( '.mediasmith-action' ) : null;
		if ( ! el || ! l10n.rest ) {
			return;
		}
		e.preventDefault();
		var id = el.getAttribute( 'data-id' );
		var task = el.getAttribute( 'data-task' );
		var alt = currentAltField( id );
		if ( 'rename' === task && ! window.confirm( l10n.confirmRename ) ) {
			return;
		}
		if ( 'alt' === task && alt && alt.value && ! window.confirm( l10n.confirmAlt ) ) {
			return;
		}
		var wrap = el.parentNode;
		var status = wrap.querySelector( '.mediasmith-action-status[data-id="' + id + '"]' ) || document.querySelector( '.mediasmith-action-status[data-id="' + id + '"]' );
		if ( status ) {
			status.textContent = l10n.working;
		}
		el.setAttribute( 'aria-disabled', 'true' );
		api( '/attachments/' + id + '/' + task, 'POST' ).then( function ( res ) {
			if ( status ) {
				status.textContent = res.message || '';
			}
			if ( 'alt' === task && alt && res.alt ) {
				alt.value = res.alt;
				alt.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			}
			if ( 'exclude' === task || 'include' === task ) {
				el.setAttribute( 'data-task', 'exclude' === task ? 'include' : 'exclude' );
			}
			if ( ( 'rename' === task || 'alt' === task ) && window.wp && wp.media && wp.media.model && wp.media.model.Attachment ) {
				var model = wp.media.model.Attachment.get( id );
				if ( model ) {
					model.fetch();
				}
			}
		} ).catch( function ( err ) {
			if ( status ) {
				status.textContent = err.message;
			}
		} ).then( function () {
			el.removeAttribute( 'aria-disabled' );
		} );
	} );

	// Live queue progress.
	function fmtTime( ts ) {
		return new Date( ts * 1000 ).toLocaleTimeString();
	}

	function renderProgress( box, p ) {
		var q = function ( sel ) {
			return box.querySelector( sel );
		};
		q( '.ms-p-waiting' ).textContent = p.waiting;
		q( '.ms-p-done' ).textContent = p.done;
		q( '.ms-p-failed' ).textContent = p.failed;
		q( '.ms-p-current' ).textContent = p.running && p.current_file ? ' \u00b7 ' + l10n.processing + ': ' + p.current_file : '';
		var next = '';
		if ( p.paused_until && p.paused_until > p.now ) {
			next = ' \u00b7 ' + l10n.paused + ' ' + fmtTime( p.paused_until );
		} else if ( p.waiting && p.next_run ) {
			next = ' \u00b7 ' + l10n.nextRun + ': ' + ( p.next_run <= p.now ? l10n.nextRunNow : fmtTime( p.next_run ) );
		}
		q( '.ms-p-next' ).textContent = next;
		var total = p.waiting + p.done + p.failed;
		q( '.ms-p-progress span' ).style.width = ( total ? Math.round( ( ( p.done + p.failed ) / total ) * 100 ) : 0 ) + '%';
		var stale = q( '.ms-p-stale' );
		stale.hidden = ! p.stale;
		stale.textContent = p.stale ? l10n.stale : '';
		var rows = q( '.ms-p-rows' );
		while ( rows.firstChild ) {
			rows.removeChild( rows.firstChild );
		}
		if ( ! p.next.length ) {
			var tr = document.createElement( 'tr' );
			var td = document.createElement( 'td' );
			td.colSpan = 3;
			td.textContent = l10n.empty;
			tr.appendChild( td );
			rows.appendChild( tr );
		}
		p.next.forEach( function ( item ) {
			var tr = document.createElement( 'tr' );
			[ String( item.id ), item.file, item.tasks.join( ', ' ) ].forEach( function ( text, i ) {
				var td = document.createElement( 'td' );
				if ( 1 === i ) {
					var code = document.createElement( 'code' );
					code.textContent = text;
					td.appendChild( code );
				} else {
					td.textContent = text;
				}
				tr.appendChild( td );
			} );
			rows.appendChild( tr );
		} );
		q( '.ms-p-more' ).hidden = p.waiting <= 10;
	}

	function poll() {
		var box = document.getElementById( 'mediasmith-progress' );
		if ( ! box || ! l10n.rest ) {
			return;
		}
		var tick = function () {
			if ( document.hidden ) {
				return;
			}
			api( '/queue', 'GET' ).then( function ( p ) {
				renderProgress( box, p );
			} ).catch( function () {} );
		};
		tick();
		window.setInterval( tick, 5000 );
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		toggleConfirm();
		poll();
	} );
}() );
