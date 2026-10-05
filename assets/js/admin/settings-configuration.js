jQuery( function( $ ) {
	var data = window.comproSettingsData || {};

	wp.apiFetch.use( wp.apiFetch.createNonceMiddleware( data.nonce ) );

	var $form    = $( '#compro-settings-form' );
	var $name    = $( '#compro-community-name' );
	var $slug    = $( '#compro-community-slug' );
	var $preview = $( '#compro-slug-preview' );
	var $btn     = $( '#compro-settings-save' );
	var $notice  = $( '#compro-settings-notice' );

	if ( ! $form.length ) {
		return;
	}

	$form.on( 'submit', function( e ) {
		e.preventDefault();

		$btn.prop( 'disabled', true );
		$notice.empty();

		wp.apiFetch( {
			url: data.saveUrl,
			method: 'POST',
			data: {
				community_name: $name.val(),
				community_slug: $slug.val()
			}
		} )
			.then( function( res ) {
				$name.val( res.community_name );
				$slug.val( res.community_slug );
				$preview.text( res.community_url );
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
