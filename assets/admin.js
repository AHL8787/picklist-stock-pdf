( function () {
	'use strict';

	/**
	 * Casilla "seleccionar todo" del listado de pedidos de la Pick List.
	 */
	function initSelectAll() {
		var selectAll = document.getElementById( 'pspdf-select-all' );
		if ( ! selectAll ) {
			return;
		}

		var boxes = document.querySelectorAll( '.pspdf-order-cb' );

		selectAll.addEventListener( 'change', function () {
			boxes.forEach( function ( cb ) {
				cb.checked = selectAll.checked;
			} );
		} );

		boxes.forEach( function ( cb ) {
			cb.addEventListener( 'change', function () {
				if ( ! cb.checked ) {
					selectAll.checked = false;
				}
			} );
		} );
	}

	/**
	 * Selector del logo con la Biblioteca de Medios (pestaña Ajustes).
	 * Solo permite PNG y JPG.
	 */
	function initLogoPicker() {
		var select  = document.getElementById( 'pspdf-logo-select' );
		var remove  = document.getElementById( 'pspdf-logo-remove' );
		var input   = document.getElementById( 'pspdf-logo-id' );
		var preview = document.getElementById( 'pspdf-logo-preview' );

		if ( ! select || ! input || ! preview || ! window.wp || ! window.wp.media ) {
			return;
		}

		var frame = null;

		select.addEventListener( 'click', function ( event ) {
			event.preventDefault();

			if ( ! frame ) {
				frame = window.wp.media( {
					title: select.getAttribute( 'data-title' ),
					button: { text: select.getAttribute( 'data-button' ) },
					library: { type: [ 'image/png', 'image/jpeg' ] },
					multiple: false
				} );

				frame.on( 'select', function () {
					var attachment = frame.state().get( 'selection' ).first().toJSON();

					if ( [ 'image/png', 'image/jpeg' ].indexOf( attachment.mime ) === -1 ) {
						return;
					}

					var url = ( attachment.sizes && attachment.sizes.medium ) ? attachment.sizes.medium.url : attachment.url;
					var img = document.createElement( 'img' );
					img.src = url;
					img.alt = '';

					input.value = attachment.id;
					preview.innerHTML = '';
					preview.appendChild( img );

					if ( remove ) {
						remove.style.display = '';
					}
				} );
			}

			frame.open();
		} );

		if ( remove ) {
			remove.addEventListener( 'click', function ( event ) {
				event.preventDefault();
				input.value = '0';
				preview.innerHTML = '';
				remove.style.display = 'none';
			} );
		}
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		initSelectAll();
		initLogoPicker();
	} );
}() );
