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

	document.addEventListener( 'DOMContentLoaded', toggleConfirm );
}() );
