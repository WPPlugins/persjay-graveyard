( function () {
	'use strict';

	// Asks before submitting any form, or form button, that carries data-pjgy-confirm.
	document.addEventListener( 'submit', function ( e ) {
		var source = e.submitter && e.submitter.hasAttribute( 'data-pjgy-confirm' ) ? e.submitter : e.target;
		var message = source && source.getAttribute ? source.getAttribute( 'data-pjgy-confirm' ) : null;
		if ( message && ! window.confirm( message ) ) {
			e.preventDefault();
		}
	} );
}() );

( function () {
	'use strict';

	var form = document.getElementById( 'pjgy-tables-form' );
	if ( ! form ) {
		return;
	}

	var confirmInput = document.getElementById( 'pjgy-confirm' );
	var deleteButton = document.getElementById( 'pjgy-delete' );
	var selectHigh = document.getElementById( 'pjgy-select-high' );
	var ignoreButton = document.getElementById( 'pjgy-ignore' );
	var checks = form.querySelectorAll( '.pjgy-table-check' );

	function update() {
		var any = false;
		checks.forEach( function ( c ) {
			if ( c.checked ) {
				any = true;
			}
		} );
		deleteButton.disabled = ! ( any && confirmInput.value === 'DELETE' );
		if ( ignoreButton ) {
			ignoreButton.disabled = ! any;
		}
	}

	checks.forEach( function ( c ) {
		c.addEventListener( 'change', update );
	} );
	confirmInput.addEventListener( 'input', update );

	selectHigh.addEventListener( 'click', function () {
		checks.forEach( function ( c ) {
			c.checked = c.getAttribute( 'data-confidence' ) === 'high';
		} );
		update();
	} );

	form.addEventListener( 'submit', function ( e ) {
		if ( e.submitter && e.submitter.id === 'pjgy-ignore' ) {
			return;
		}
		if ( ! window.confirm( ( window.pjgyAdmin && window.pjgyAdmin.confirm ) || 'Delete the selected tables?' ) ) {
			e.preventDefault();
		}
	} );
}() );
