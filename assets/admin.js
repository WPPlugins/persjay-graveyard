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
		if ( e.submitter && ( e.submitter.id === 'pjgy-ignore' || e.submitter.id === 'pjgy-mark' ) ) {
			return;
		}
		if ( ! window.confirm( ( window.pjgyAdmin && window.pjgyAdmin.confirm ) || 'Delete the selected tables?' ) ) {
			e.preventDefault();
		}
	} );
}() );

( function () {
	'use strict';

	// Keeps the WordPress.org check progress moving while the screen is open, then reloads with full results.
	var box = document.getElementById( 'pjgy-progress' );
	var cfg = window.pjgyAdmin;
	if ( ! box || ! cfg || ! cfg.ajaxUrl || ! window.fetch || ! window.FormData ) {
		return;
	}

	var bar = box.querySelector( '.pjgy-bar' );
	var fill = box.querySelector( '.pjgy-bar span' );
	var text = box.querySelector( '.pjgy-progress-text' );
	var tries = 0;
	var stalled = 0;
	var lastPending = parseInt( box.getAttribute( 'data-pending' ), 10 ) || 0;

	function format( done, total ) {
		return String( cfg.progress || '' ).replace( '%1$d', done ).replace( '%2$d', total );
	}

	function poll() {
		tries++;
		var body = new window.FormData();
		body.append( 'action', 'pjgy_progress' );
		body.append( 'nonce', cfg.nonce );

		window.fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) {
				return r.json();
			} )
			.then( function ( res ) {
				if ( ! res || ! res.success ) {
					return;
				}
				var d = res.data;
				if ( fill ) {
					fill.style.width = d.percent + '%';
				}
				if ( bar ) {
					bar.setAttribute( 'aria-valuenow', d.percent );
				}
				if ( d.pending < 1 ) {
					if ( text ) {
						text.textContent = cfg.done || '';
					}
					window.location.reload();
					return;
				}
				if ( text ) {
					text.textContent = format( d.done, d.total );
				}
				stalled = d.pending < lastPending ? 0 : stalled + 1;
				lastPending = d.pending;
				// Stop asking when nothing moves for a while: the background checks carry on.
				if ( tries < 60 && stalled < 6 ) {
					window.setTimeout( poll, 8000 );
				}
			} )
			.catch( function () {} );
	}

	window.setTimeout( poll, 3000 );
}() );
