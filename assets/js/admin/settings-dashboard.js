jQuery( function( $ ) {
	var data = window.comproDashboardData || {};

	// Copy the community address and confirm on the button for a moment.
	$( document ).on( 'click', '.compro-dash__copy', function() {
		var $btn   = $( this );
		var $label = $btn.find( '.compro-dash__copy-label' );
		var text   = $label.data( 'text' ) || $label.text();

		if ( ! navigator.clipboard ) {
			return;
		}

		navigator.clipboard.writeText( $btn.data( 'copy' ) ).then( function() {
			$label.data( 'text', text ).text( data.copied );
			setTimeout( function() {
				$label.text( text );
			}, 1500 );
		} );
	} );

	// Switch a tile between its panels (activity metrics, group rankings).
	$( document ).on( 'click', '.compro-dash__seg button', function() {
		var $btn  = $( this );
		var panel = $btn.data( 'panel' );
		var $card = $btn.closest( '.compro-dash__tile' );

		$btn.addClass( 'is-active' ).attr( 'aria-selected', 'true' )
			.siblings().removeClass( 'is-active' ).attr( 'aria-selected', 'false' );
		$card.find( '.compro-dash__chart, .compro-dash__group-panel' ).removeClass( 'is-active' )
			.filter( '[data-panel="' + panel + '"]' ).addClass( 'is-active' );
	} );

	// Per-bar hover tooltip.
	$( document ).on( 'mouseenter', '.compro-dash__bar', function() {
		var $bar  = $( this );
		var $plot = $bar.closest( '.compro-dash__plot' );
		var root  = $plot[ 0 ].getBoundingClientRect();
		var hit   = $bar.find( '.compro-dash__hit' )[ 0 ].getBoundingClientRect();
		var mark  = $bar.find( 'path' )[ 0 ];
		// Sit above the bar, or above the baseline for an empty day.
		var top   = mark ? mark.getBoundingClientRect().top : hit.bottom;

		$plot.addClass( 'is-hovering' );
		$bar.addClass( 'is-hover' );
		$plot.find( '.compro-dash__tip' ).empty()
			.append( $( '<strong>' ).text( $bar.data( 'value' ) ) )
			.append( $( '<span>' ).text( $bar.data( 'label' ) ) )
			.css( { left: hit.left - root.left + hit.width / 2, top: top - root.top } )
			.prop( 'hidden', false );
	} );

	$( document ).on( 'mouseleave', '.compro-dash__bar', function() {
		var $plot = $( this ).closest( '.compro-dash__plot' );

		$plot.removeClass( 'is-hovering' );
		$( this ).removeClass( 'is-hover' );
		$plot.find( '.compro-dash__tip' ).prop( 'hidden', true );
	} );
} );
