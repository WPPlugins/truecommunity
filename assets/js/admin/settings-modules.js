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
			.then( function( res ) {
				$.each( res.modules || {}, function( key, enabled ) {
					$( '.compro-module-toggle[data-module="' + key + '"]' ).prop( 'checked', !! enabled );
				} );
				showNotice( 'success', data.i18n.saved );
			} )
			.catch( function( err ) {
				showNotice( 'error', ( err && err.message ) ? err.message : data.i18n.error );
			} )
			.finally( function() {
				$btn.prop( 'disabled', false );
			} );
	} );

	function showNotice( type, message ) {
		$notice.html( '<div class="notice notice-' + type + ' inline"><p>' + message + '</p></div>' );
	}
} );
