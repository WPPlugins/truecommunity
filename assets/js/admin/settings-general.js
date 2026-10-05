jQuery( function( $ ) {
	var data = window.comproGeneralData || {};

	wp.apiFetch.use( wp.apiFetch.createNonceMiddleware( data.nonce ) );

	var $form   = $( '#compro-general-form' );
	var $btn    = $( '#compro-general-save' );
	var $notice = $( '#compro-general-notice' );

	if ( ! $form.length ) {
		return;
	}

	// Upload a chosen file through the /files endpoint, then store its id + preview.
	$( '.compro-logo-file' ).on( 'change', function() {
		var target = $( this ).data( 'target' );
		var file   = this.files && this.files[0];

		if ( ! file ) {
			return;
		}

		var formData = new FormData();
		formData.append( 'file', file );

		setUploading( target, true );

		wp.apiFetch( { url: data.filesUrl, method: 'POST', body: formData } )
			.then( function( res ) {
				setLogo( target, res.id, res.url );
			} )
			.catch( function( err ) {
				showNotice( 'error', ( err && err.message ) ? err.message : data.i18n.error );
			} )
			.finally( function() {
				setUploading( target, false );
			} );
	} );

	// Clear a selected logo.
	$( '.compro-logo-remove' ).on( 'click', function( e ) {
		e.preventDefault();
		setLogo( $( this ).data( 'target' ), '', '' );
	} );

	// Persist the selections + items-per-page through the /general endpoint.
	$form.on( 'submit', function( e ) {
		e.preventDefault();

		$btn.prop( 'disabled', true );
		$notice.empty();

		wp.apiFetch( {
			url: data.saveUrl,
			method: 'POST',
			data: {
				logo_light_id: $( '#compro-logo-light-id' ).val(),
				logo_dark_id: $( '#compro-logo-dark-id' ).val(),
				content_per_page: $( '#compro-content-per-page' ).val(),
				max_file_size_kb: $( '#compro-max-file-size' ).val(),
				max_files: $( '#compro-max-files' ).val()
			}
		} )
			.then( function( res ) {
				setLogo( 'light', res.logo_light.id, res.logo_light.url );
				setLogo( 'dark', res.logo_dark.id, res.logo_dark.url );
				$( '#compro-content-per-page' ).val( res.content_per_page );
				$( '#compro-max-file-size' ).val( res.max_file_size_kb );
				$( '#compro-max-files' ).val( res.max_files );
				showNotice( 'success', data.i18n.saved );
			} )
			.catch( function( err ) {
				showNotice( 'error', ( err && err.message ) ? err.message : data.i18n.error );
			} )
			.finally( function() {
				$btn.prop( 'disabled', false );
			} );
	} );

	function setLogo( target, id, url ) {
		$( '#compro-logo-' + target + '-id' ).val( id || '' );

		var $preview = $( '#compro-logo-' + target + '-preview' );
		var $box     = $( '#compro-logo-' + target + '-box' );
		var $remove  = $( '.compro-logo-remove[data-target="' + target + '"]' );
		var $file    = $( '.compro-logo-file[data-target="' + target + '"]' );

		if ( url ) {
			$preview.attr( 'src', url );
			$box.css( 'display', 'flex' );
			$remove.show();
		} else {
			$preview.attr( 'src', '' );
			$box.css( 'display', 'none' );
			$remove.hide();
			$file.val( '' );
		}
	}

	function setUploading( target, busy ) {
		$( '.compro-logo-status[data-target="' + target + '"]' ).text( busy ? data.i18n.uploading : '' );
		$btn.prop( 'disabled', busy );
	}

	function showNotice( type, message ) {
		$notice.html( '<div class="notice notice-' + type + ' inline"><p>' + message + '</p></div>' );
	}
} );
