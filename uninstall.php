<?php
/**
 * Desinstalación: elimina las carpetas creadas por el plugin, los ajustes y
 * las preferencias de usuario.
 *
 * Se conservan a propósito:
 * - El número y la fecha de cada factura emitida (guardados en el pedido).
 * - El contador de facturas (opción pspdf_invoice_counter), para que una
 *   reinstalación continúe la numeración y nunca repita números.
 *
 * @package PickListStockPDF
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$pspdf_upload = wp_upload_dir();

foreach ( array( 'pspdf-tmp', 'pspdf-docs' ) as $pspdf_folder ) {
	$pspdf_dir = trailingslashit( $pspdf_upload['basedir'] ) . $pspdf_folder;

	if ( ! is_dir( $pspdf_dir ) ) {
		continue;
	}

	// scandir incluye los archivos ocultos (.htaccess), que glob('*') omite.
	$pspdf_entries = scandir( $pspdf_dir );
	if ( is_array( $pspdf_entries ) ) {
		foreach ( $pspdf_entries as $pspdf_entry ) {
			if ( '.' === $pspdf_entry || '..' === $pspdf_entry ) {
				continue;
			}
			$pspdf_path = trailingslashit( $pspdf_dir ) . $pspdf_entry;
			if ( is_file( $pspdf_path ) ) {
				wp_delete_file( $pspdf_path );
			}
		}
	}

	@rmdir( $pspdf_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
}

// Ajustes del negocio.
delete_option( 'pspdf_settings' );

// Último filtro del Reporte de Stock recordado por cada usuario.
delete_metadata( 'user', 0, 'pspdf_stock_filter', '', true );
