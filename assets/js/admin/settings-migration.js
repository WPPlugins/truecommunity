( function() {
	document.addEventListener( 'DOMContentLoaded', function() {
		var data     = window.comproBatchData || {};
		var running  = false;

		wp.apiFetch.use( wp.apiFetch.createNonceMiddleware( data.nonce ) );

		var btnStart      = document.getElementById( 'compro-migration-start' );
		var btnStop       = document.getElementById( 'compro-migration-stop' );
		var statusEl      = document.getElementById( 'compro-migration-status' );
		var barEl         = document.getElementById( 'compro-migration-bar' );
		var pctEl         = document.getElementById( 'compro-migration-pct' );
		var statTotal     = document.getElementById( 'compro-stat-total' );
		var statMigrated  = document.getElementById( 'compro-stat-migrated' );
		var statRemaining = document.getElementById( 'compro-stat-remaining' );

		if ( ! btnStart ) return;

		btnStart.addEventListener( 'click', function() {
			running = true;
			btnStart.disabled = true;
			btnStop.style.display = 'inline-block';
			statusEl.innerHTML = '';
			runBatch();
		} );

		btnStop.addEventListener( 'click', function() {
			running = false;
			btnStop.style.display = 'none';
			btnStart.disabled = false;
			setStatus( 'warning', data.i18n.paused );
		} );

		function runBatch() {
			if ( ! running ) return;

			wp.apiFetch( { url: data.batchUrl, method: 'POST' } )
				.then( function( res ) {
					updateStats( res );

					if ( res.done ) {
						running = false;
						btnStop.style.display = 'none';
						btnStart.disabled = true;
						btnStart.textContent = data.i18n.rerun;
						setStatus( 'success', data.i18n.done );
					} else {
						runBatch();
					}
				} )
				.catch( function( err ) {
					running = false;
					btnStop.style.display = 'none';
					btnStart.disabled = false;
					setStatus( 'error', ( err && err.message ) ? err.message : data.i18n.error );
				} );
		}

		function updateStats( res ) {
			if ( ! res.total ) return;
			var migrated = res.total - res.remaining;
			var pct      = Math.round( ( migrated / res.total ) * 100 );
			barEl.style.width    = pct + '%';
			barEl.style.minWidth = pct > 0 ? '32px' : '0';
			pctEl.textContent    = pct + '%';
			if ( statTotal )     statTotal.textContent     = res.total.toLocaleString();
			if ( statMigrated )  statMigrated.textContent  = migrated.toLocaleString();
			if ( statRemaining ) statRemaining.textContent = res.remaining.toLocaleString();
		}

		function setStatus( type, message ) {
			var cls = type === 'success' ? 'notice-success'
			        : type === 'warning' ? 'notice-warning'
			        : 'notice-error';
			statusEl.innerHTML = '<div class="notice ' + cls + ' inline"><p>' + message + '</p></div>';
		}
	} );
} )();
