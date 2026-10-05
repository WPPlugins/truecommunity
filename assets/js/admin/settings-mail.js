jQuery( function( $ ) {
	var data = window.comproMailSettingsData || {};

	wp.apiFetch.use( wp.apiFetch.createNonceMiddleware( data.nonce ) );

	var $form   = $( '#compro-mail-form' );
	var $btn    = $( '#compro-mail-save' );
	var $notice = $( '#compro-mail-notice' );

	if ( ! $form.length ) {
		return;
	}

	// Logo media uploader.
	var mediaFrame;
	var $logo       = $( '#compro-mail-logo' );
	var $logoImg    = $( '#compro-mail-logo-preview img' );
	var $logoUpload = $( '#compro-mail-logo-upload' );
	var $logoRemove = $( '#compro-mail-logo-remove' );

	function syncLogoUi() {
		var url = $logo.val();
		if ( url ) {
			$logoImg.attr( 'src', url );
			$( '#compro-mail-logo-preview' ).show();
			$logoRemove.show();
			$logoUpload.text( $logoUpload.data( 'change' ) );
		} else {
			$( '#compro-mail-logo-preview' ).hide();
			$logoRemove.hide();
			$logoUpload.text( $logoUpload.data( 'add' ) );
		}
	}

	$logoUpload.on( 'click', function( e ) {
		e.preventDefault();

		if ( mediaFrame ) {
			mediaFrame.open();
			return;
		}

		mediaFrame = wp.media( {
			title: data.i18n.mediaTitle,
			button: { text: data.i18n.mediaBtn },
			library: { type: 'image' },
			multiple: false
		} );

		mediaFrame.on( 'select', function() {
			var attachment = mediaFrame.state().get( 'selection' ).first().toJSON();
			var url = attachment.sizes && attachment.sizes.medium ? attachment.sizes.medium.url : attachment.url;
			$logo.val( url );
			syncLogoUi();
		} );

		mediaFrame.open();
	} );

	$logoRemove.on( 'click', function( e ) {
		e.preventDefault();
		$logo.val( '' );
		syncLogoUi();
	} );

	// Keep the preview in sync when a URL is pasted or typed manually.
	$logo.on( 'input change', syncLogoUi );

	syncLogoUi();

	$form.on( 'submit', function( e ) {
		e.preventDefault();

		$btn.prop( 'disabled', true );
		$notice.empty();

		var payload = {
			send_from_name: $( '#compro-mail-from-name' ).val(),
			send_from_email: $( '#compro-mail-from-email' ).val(),
			reply_to_name: $( '#compro-mail-reply-name' ).val(),
			reply_to_email: $( '#compro-mail-reply-email' ).val(),
			logo: $( '#compro-mail-logo' ).val(),
			accent_color: $( '#compro-mail-accent' ).val(),
			footer_text: $( '#compro-mail-footer' ).val()
		};

		// Collect every per-type notification toggle by its data-key.
		$( '.compro-mail-toggle' ).each( function() {
			payload[ $( this ).data( 'key' ) ] = $( this ).is( ':checked' ) ? 1 : 0;
		} );

		wp.apiFetch( {
			url: data.saveUrl,
			method: 'POST',
			data: payload
		} )
			.then( function( res ) {
				showNotice( 'success', data.i18n.saved );
			} )
			.catch( function( err ) {
				showNotice( 'error', ( err && err.message ) ? err.message : data.i18n.error );
			} )
			.finally( function() {
				$btn.prop( 'disabled', false );
			} );
	} );

	// Keep the colour swatch and text field in sync.
	$( '#compro-mail-accent-picker' ).on( 'input', function() {
		$( '#compro-mail-accent' ).val( $( this ).val() );
	} );
	$( '#compro-mail-accent' ).on( 'input', function() {
		var val = $( this ).val();
		if ( /^#([A-Fa-f0-9]{6}|[A-Fa-f0-9]{3})$/.test( val ) ) {
			$( '#compro-mail-accent-picker' ).val( val );
		}
	} );

	function showNotice( type, message ) {
		$notice.html( '<div class="notice notice-' + type + ' inline"><p>' + message + '</p></div>' );
	}
} );
