jQuery( function( $ ) {
	var data = window.comproModulesData || {};

	wp.apiFetch.use( wp.apiFetch.createNonceMiddleware( data.nonce ) );

	var $form   = $( '#compro-modules-form' );
	var $btn    = $( '#compro-modules-save' );
	var $notice = $( '#compro-modules-notice' );

	if ( ! $form.length ) {
		return;
	}

	$form.on( 'submit', function( e ) {
		e.preventDefault();

		$btn.prop( 'disabled', true );
		$notice.empty();

		var modules = {};
		$( '.compro-module-toggle' ).each( function() {
			modules[ $( this ).data( 'module' ) ] = $( this ).is( ':checked' );
		} );

		wp.apiFetch( { url: data.saveUrl, method: 'POST', data: { modules: modules } } )
			.then( function() {
				// Reload so menus and screens that depend on a module pick up the change.
				var url = new URL( window.location.href );
				url.searchParams.set( 'compro-saved', '1' );
				window.location.replace( url.toString() );
			} )
			.catch( function( err ) {
				showNotice( 'error', ( err && err.message ) ? err.message : data.i18n.error );
				$btn.prop( 'disabled', false );
			} );
	} );

	function showNotice( type, message ) {
		$notice.html( '<div class="notice notice-' + type + ' inline"><p>' + message + '</p></div>' );
	}
} );

// Reflect a toggle on its card straight away.
jQuery( function( $ ) {
	$( document ).on( 'change', '.compro-module-toggle', function() {
		$( this ).closest( '.compro-module-card' ).toggleClass( 'is-active', $( this ).is( ':checked' ) );
	} );
} );
