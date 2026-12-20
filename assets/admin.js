/* Plusum Backups for Amazon S3 - admin screen helpers. Enqueued only on the plugin's Tools page. */
( function () {
	'use strict';

	// --- Progress poller -------------------------------------------------
	// While a backup/restore is running, ask admin-ajax every few seconds for
	// the progress text, and move the work forward. Settings come from the
	// data-* attributes on #pzs3b-progress; the admin-ajax URL is the global
	// ajaxurl that WordPress defines on every admin page.
	var el = document.getElementById( 'pzs3b-progress' );
	if ( el && el.getAttribute( 'data-nonce' ) && typeof window.ajaxurl === 'string' ) {
		var lost = document.getElementById( 'pzs3b-lost' );
		var d = {
			nonce: el.getAttribute( 'data-nonce' ),
			done: el.getAttribute( 'data-done' ),
			lost: el.getAttribute( 'data-lost' ),
			reopened: el.getAttribute( 'data-reopened' ) === '1'
		};
		var fails = 0;
		var fail = function () {
			fails++;
			if ( fails >= 3 ) {
				if ( ! d.reopened ) {
					window.location.href = d.lost;
					return;
				}
				if ( lost ) {
					lost.style.display = '';
				}
			}
			window.setTimeout( tick, 10000 );
		};
		var tick = function () {
			var f = new FormData();
			f.append( 'action', 'pzs3b_tick' );
			f.append( '_ajax_nonce', d.nonce );
			window.fetch( window.ajaxurl, { method: 'POST', body: f, credentials: 'same-origin' } )
				.then( function ( r ) { return r.json(); } )
				.then( function ( j ) {
					if ( ! j || ! j.success || ! j.data ) {
						fail();
						return;
					}
					fails = 0;
					if ( lost ) {
						lost.style.display = 'none';
					}
					if ( j.data.text && el ) {
						el.textContent = j.data.text;
					}
					if ( ! j.data.running ) {
						window.location.href = d.done;
						return;
					}
					window.setTimeout( tick, 5000 );
				} )
				.catch( fail );
		};
		window.setTimeout( tick, 3000 );
	}

	// --- Restore button label ------------------------------------------
	// On the restore form, change the submit button's text to match the
	// chosen mode. The labels are in the button's data-labels attribute.
	var b = document.getElementById( 'pzs3b-restore-submit' );
	if ( b ) {
		var labels = {};
		try {
			labels = JSON.parse( b.getAttribute( 'data-labels' ) || '{}' );
		} catch ( e ) {
			labels = {};
		}
		document.querySelectorAll( 'input[name="mode"]' ).forEach( function ( r ) {
			r.addEventListener( 'change', function () {
				if ( r.checked && labels[ r.value ] ) {
					b.value = labels[ r.value ];
				}
			} );
		} );
	}
}() );
