<?php
/**
 * Contador de facturas con incremento atómico en la base de datos.
 *
 * El "próximo número" vive en su propia opción (sin carga automática) y se
 * incrementa con una sola sentencia SQL, de modo que dos procesos simultáneos
 * nunca reciben el mismo número.
 *
 * @package PickListStockPDF
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Gestiona el contador secuencial de facturas.
 */
class PSPDF_Invoice_Counter {

	/**
	 * Opción que guarda el próximo número a asignar.
	 */
	const OPTION = 'pspdf_invoice_counter';

	/**
	 * Crea la opción si no existe. En instalaciones anteriores a 1.3.0 toma
	 * el valor que estaba guardado en los ajustes (next_invoice_number).
	 *
	 * @return void
	 */
	private static function ensure() {
		global $wpdb;

		$exists = $wpdb->get_var(
			$wpdb->prepare( "SELECT option_id FROM {$wpdb->options} WHERE option_name = %s", self::OPTION )
		);

		if ( $exists ) {
			return;
		}

		$legacy = get_option( PSPDF_Settings::OPTION, array() );
		$start  = ( is_array( $legacy ) && isset( $legacy['next_invoice_number'] ) ) ? max( 1, (int) $legacy['next_invoice_number'] ) : 1;

		add_option( self::OPTION, (string) $start, '', false );
	}

	/**
	 * Devuelve el próximo número que se asignará, sin consumirlo.
	 *
	 * @return int
	 */
	public static function peek() {
		global $wpdb;

		self::ensure();

		$value = $wpdb->get_var(
			$wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION )
		);

		return max( 1, (int) $value );
	}

	/**
	 * Consume y devuelve el siguiente número de factura de forma atómica.
	 *
	 * @return int
	 */
	public static function next() {
		global $wpdb;

		self::ensure();

		// LAST_INSERT_ID(expr) guarda el nuevo valor para esta conexión, así
		// que la lectura posterior no se ve afectada por otros procesos.
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = LAST_INSERT_ID( CAST( option_value AS UNSIGNED ) + 1 ) WHERE option_name = %s",
				self::OPTION
			)
		);

		self::flush_cache();

		if ( 1 === (int) $updated ) {
			$after = (int) $wpdb->get_var( 'SELECT LAST_INSERT_ID()' );
			if ( $after > 1 ) {
				return $after - 1;
			}
		}

		// Respaldo (no debería ocurrir): incremento no atómico.
		$current = self::peek();
		update_option( self::OPTION, (string) ( $current + 1 ), false );
		self::flush_cache();

		return $current;
	}

	/**
	 * Fija el próximo número, pero solo hacia arriba: nunca por debajo del
	 * valor actual, para no repetir números ya emitidos.
	 *
	 * @param int $number Nuevo próximo número.
	 * @return bool False si el número pedido es menor que el actual.
	 */
	public static function raise_to( $number ) {
		global $wpdb;

		$number = max( 1, (int) $number );

		if ( $number < self::peek() ) {
			return false;
		}

		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = GREATEST( CAST( option_value AS UNSIGNED ), %d ) WHERE option_name = %s",
				$number,
				self::OPTION
			)
		);

		self::flush_cache();

		return true;
	}

	/**
	 * Limpia la caché de la opción tras escribir directamente en la tabla.
	 *
	 * @return void
	 */
	private static function flush_cache() {
		wp_cache_delete( self::OPTION, 'options' );
	}
}
