/* Custom Product FAQ - admin repeater */
( function ( $ ) {
	'use strict';

	function makeSortable( $rows ) {
		if ( ! $.fn.sortable ) {
			return;
		}
		$rows.sortable( {
			items: '> .cpf-row',
			handle: '.cpf-handle',
			axis: 'y',
			cursor: 'move',
			placeholder: 'cpf-placeholder',
			forcePlaceholderSize: true,
			tolerance: 'pointer'
		} );
	}

	$( function () {
		$( '.cpf-repeater .cpf-rows' ).each( function () {
			makeSortable( $( this ) );
		} );

		$( document ).on( 'click', '.cpf-add', function ( e ) {
			e.preventDefault();
			var $repeater = $( this ).closest( '.cpf-repeater' );
			var template = $repeater.find( '.cpf-template' ).html();
			if ( ! template ) {
				return;
			}
			// Unique index so new rows never collide with saved ones.
			var index = Date.now() + Math.floor( Math.random() * 1000 );
			var $row = $( $.trim( template.replace( /__INDEX__/g, index ) ) );
			$repeater.find( '.cpf-rows' ).append( $row );
			$row.find( '.cpf-q' ).trigger( 'focus' );
		} );

		$( document ).on( 'click', '.cpf-remove', function ( e ) {
			e.preventDefault();
			var message = ( window.cpfFaq && window.cpfFaq.confirmRemove ) || 'Remove this FAQ?';
			if ( window.confirm( message ) ) {
				$( this ).closest( '.cpf-row' ).remove();
			}
		} );
	} );
} )( jQuery );
