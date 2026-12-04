<?php
/**
 * Clase base para la generación de PDF con Dompdf.
 *
 * @package PickListStockPDF
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Encapsula la configuración de Dompdf y las partes comunes de los documentos
 * (estilos, encabezado con nombre del negocio y fecha/hora, pie de página).
 */
class PSPDF_PDF_Base {

	/**
	 * Reglas que bloquean el acceso directo a las carpetas del plugin.
	 * Compatibles con Apache 2.2, Apache 2.4 y LiteSpeed. Nginx ignora los
	 * .htaccess: allí la protección real son los nombres aleatorios y la
	 * limpieza automática de los documentos.
	 */
	const HTACCESS = "# Pick List & Stock PDF: acceso directo bloqueado.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n";

	/**
	 * Crea (si hace falta) una carpeta del plugin dentro de uploads y se
	 * asegura de que esté protegida. Si el .htaccess existe pero tiene el
	 * formato antiguo, lo actualiza.
	 *
	 * @param string $folder Nombre de la carpeta (pspdf-tmp | pspdf-docs).
	 * @return string Ruta absoluta.
	 */
	public static function prepare_dir( $folder ) {
		$upload = wp_upload_dir();
		$dir    = trailingslashit( $upload['basedir'] ) . $folder;

		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}

		$index = trailingslashit( $dir ) . 'index.php';
		if ( ! file_exists( $index ) ) {
			@file_put_contents( $index, "<?php // Silence is golden.\n" ); // phpcs:ignore
		}

		$htaccess = trailingslashit( $dir ) . '.htaccess';
		if ( ! file_exists( $htaccess ) || self::HTACCESS !== (string) @file_get_contents( $htaccess ) ) { // phpcs:ignore
			@file_put_contents( $htaccess, self::HTACCESS ); // phpcs:ignore
		}

		return $dir;
	}

	/**
	 * Devuelve un directorio temporal escribible para Dompdf.
	 *
	 * @return string Ruta absoluta del directorio temporal.
	 */
	protected function get_tmp_dir() {
		return self::prepare_dir( 'pspdf-tmp' );
	}

	/**
	 * Devuelve el directorio protegido donde se guardan los documentos
	 * generados para adjuntar a correos.
	 *
	 * @return string Ruta absoluta.
	 */
	protected function get_docs_dir() {
		return self::prepare_dir( 'pspdf-docs' );
	}

	/**
	 * Construye y renderiza un Dompdf listo (con números de página).
	 *
	 * @param string $html HTML completo del documento.
	 * @return \Dompdf\Dompdf
	 */
	private function build_dompdf( $html ) {
		require_once PSPDF_DIR . 'lib/autoload.php';

		$tmp_dir = $this->get_tmp_dir();

		$options = new \Dompdf\Options();
		$options->set( 'isRemoteEnabled', false );
		$options->set( 'isPhpEnabled', false );
		$options->set( 'isJavascriptEnabled', false );
		// DejaVu Sans está empaquetada y soporta acentos y la ñ.
		$options->set( 'defaultFont', 'DejaVu Sans' );
		$options->set( 'tempDir', $tmp_dir );
		$options->set( 'fontDir', $tmp_dir );
		$options->set( 'fontCache', $tmp_dir );

		$dompdf = new \Dompdf\Dompdf( $options );
		$dompdf->setPaper( 'letter', 'portrait' );
		$dompdf->loadHtml( $html, 'UTF-8' );
		$dompdf->render();

		// Números de página en el pie: "Página X de Y", centrado de verdad.
		$canvas  = $dompdf->getCanvas();
		$metrics = $dompdf->getFontMetrics();
		$font    = $metrics->getFont( 'DejaVu Sans' );
		$size    = 8;
		$text    = __( 'Página {PAGE_NUM} de {PAGE_COUNT}', 'picklist-stock-pdf' );
		$sample  = str_replace( array( '{PAGE_NUM}', '{PAGE_COUNT}' ), array( '99', '99' ), $text );
		$x       = ( $canvas->get_width() - $metrics->getTextWidth( $sample, $font, $size ) ) / 2;

		$canvas->page_text(
			$x,
			$canvas->get_height() - 26,
			$text,
			$font,
			$size,
			array( 0.55, 0.55, 0.55 )
		);

		return $dompdf;
	}

	/**
	 * Construye el PDF o detiene la ejecución con un mensaje claro si Dompdf
	 * falla (en lugar de un error fatal).
	 *
	 * @param string $html HTML completo del documento.
	 * @return \Dompdf\Dompdf
	 */
	protected function build_pdf_or_die( $html ) {
		try {
			return $this->build_dompdf( $html );
		} catch ( \Throwable $e ) {
			wp_die(
				esc_html__( 'No se pudo generar el PDF.', 'picklist-stock-pdf' ) . ' ' . esc_html( $e->getMessage() ),
				esc_html__( 'Error al generar el PDF', 'picklist-stock-pdf' ),
				array( 'back_link' => true )
			);
		}
	}

	/**
	 * Envía un PDF ya construido al navegador como descarga y termina.
	 *
	 * @param \Dompdf\Dompdf $dompdf   Documento renderizado.
	 * @param string         $filename Nombre del archivo a descargar.
	 * @return void
	 */
	protected function stream_pdf( $dompdf, $filename ) {
		// Limpia TODOS los niveles de buffer de salida para no corromper el PDF.
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		$dompdf->stream(
			$filename,
			array(
				'Attachment' => true,
			)
		);

		exit;
	}

	/**
	 * Genera el PDF a partir de HTML y lo envía al navegador como descarga.
	 *
	 * @param string $html     Contenido HTML completo del documento.
	 * @param string $filename Nombre del archivo a descargar.
	 * @return void
	 */
	protected function render_and_stream( $html, $filename ) {
		$this->stream_pdf( $this->build_pdf_or_die( $html ), $filename );
	}

	/**
	 * Genera el PDF a partir de HTML y lo guarda en un archivo.
	 *
	 * @param string $html Contenido HTML completo del documento.
	 * @param string $path Ruta absoluta de destino.
	 * @return bool True si el archivo se escribió correctamente.
	 */
	protected function render_to_file( $html, $path ) {
		try {
			$dompdf = $this->build_dompdf( $html );
			$bytes  = file_put_contents( $path, $dompdf->output() ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			return false !== $bytes && $bytes > 0;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Formatea una cantidad para mostrar: respeta el separador decimal de la
	 * tienda y elimina los ceros finales SOLO de la parte decimal (de modo que
	 * "120" se mantiene como "120" y "5.00" se muestra como "5").
	 *
	 * @param float|int|string $value Cantidad.
	 * @return string Cantidad formateada.
	 */
	protected function format_quantity( $value ) {
		$formatted = wc_format_localized_decimal( (float) $value );
		$separator = wc_get_price_decimal_separator();

		if ( '' !== $separator && false !== strpos( $formatted, $separator ) ) {
			$formatted = rtrim( $formatted, '0' );
			$formatted = rtrim( $formatted, $separator );
		}

		if ( '' === $formatted ) {
			$formatted = '0';
		}

		return $formatted;
	}

	/**
	 * Formatea un importe como texto plano (sin HTML), con la moneda indicada
	 * o la de la tienda.
	 *
	 * @param float  $amount   Importe.
	 * @param string $currency Código de moneda (opcional).
	 * @return string Importe formateado.
	 */
	protected function format_money_plain( $amount, $currency = '' ) {
		$args = '' !== $currency ? array( 'currency' => $currency ) : array();
		$html = wc_price( $amount, $args );

		return html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Devuelve las existencias actuales de un producto o variación.
	 *
	 * Si la variación hereda el stock del producto padre, devuelve el del
	 * padre. Si el producto no gestiona stock, devuelve null.
	 *
	 * @param WC_Product $product Producto o variación.
	 * @return float|null
	 */
	protected function get_current_stock( $product ) {
		$managing = $product->managing_stock();

		if ( ! $managing ) {
			return null;
		}

		if ( 'parent' === $managing && $product->get_parent_id() ) {
			$parent = wc_get_product( $product->get_parent_id() );
			return $parent ? (float) $parent->get_stock_quantity() : null;
		}

		return (float) $product->get_stock_quantity();
	}

	/**
	 * Compara dos textos sin distinguir mayúsculas ni acentos y en orden
	 * natural: "Ácido" queda junto a "Aceite" y "Arroz 2 kg" antes que
	 * "Arroz 10 kg".
	 *
	 * @param string $a Texto A.
	 * @param string $b Texto B.
	 * @return int
	 */
	protected function compare_text( $a, $b ) {
		return strnatcasecmp( remove_accents( (string) $a ), remove_accents( (string) $b ) );
	}

	/**
	 * Devuelve los estilos CSS comunes a todos los documentos.
	 *
	 * @return string CSS.
	 */
	protected function get_styles() {
		return '
			@page { margin: 1.6cm 1.4cm 2.0cm 1.4cm; }
			* { font-family: "DejaVu Sans", sans-serif; }
			body { color: #1a1a1a; font-size: 10pt; }
			.doc-header { border-bottom: 2px solid #2c3e50; padding-bottom: 8px; margin-bottom: 16px; }
			.doc-header .store { font-size: 15pt; font-weight: bold; color: #2c3e50; }
			.doc-header .title { font-size: 13pt; font-weight: bold; margin-top: 2px; }
			.doc-header .meta { font-size: 9pt; color: #555; margin-top: 4px; }
			table { width: 100%; border-collapse: collapse; margin-top: 8px; }
			thead th { background: transparent; color: #555; text-align: left; padding: 6px 8px; font-size: 9.5pt; border-top: 1px solid #bbb; border-bottom: 1px solid #bbb; }
			tbody td { padding: 5px 8px; border-bottom: 1px solid #e0e0e0; font-size: 10pt; vertical-align: top; }
			tbody tr:nth-child(even) td { background: #f7f9fb; }
			.col-qty { text-align: center; font-weight: bold; width: 70px; }
			.col-stock { text-align: center; width: 70px; }
			.col-check { width: 34px; text-align: center; }
			.checkbox { display: inline-block; width: 12px; height: 12px; border: 1px solid #444; }
			.col-sku { width: 110px; color: #444; }
			.col-money { text-align: right; width: 90px; }
			.out-of-stock td { color: #c0392b; }
			.stock-low { color: #c0392b; font-weight: bold; }
			.summary { margin-top: 10px; font-size: 9pt; color: #444; }
			.page-break { page-break-after: always; }
		';
	}

	/**
	 * Devuelve el HTML del encabezado del documento.
	 *
	 * @param string $doc_title Título del documento.
	 * @param string $extra     Texto adicional para la línea de meta (opcional, ya escapado).
	 * @return string HTML del encabezado.
	 */
	protected function get_header_html( $doc_title, $extra = '' ) {
		// Nombre del negocio de Ajustes (por defecto, el nombre del sitio).
		$store_name = (string) PSPDF_Settings::get( 'business_name' );
		if ( '' === $store_name ) {
			$store_name = get_bloginfo( 'name' );
		}

		// Fecha/hora en la zona horaria del sitio.
		$datetime = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );

		$meta = sprintf(
			/* translators: %s: fecha y hora de generación. */
			esc_html__( 'Generado: %s', 'picklist-stock-pdf' ),
			esc_html( $datetime )
		);

		if ( '' !== $extra ) {
			$meta .= ' &nbsp;|&nbsp; ' . $extra;
		}

		return sprintf(
			'<div class="doc-header">
				<div class="store">%1$s</div>
				<div class="title">%2$s</div>
				<div class="meta">%3$s</div>
			</div>',
			esc_html( $store_name ),
			esc_html( $doc_title ),
			$meta
		);
	}

	/**
	 * Envuelve el cuerpo en un documento HTML completo.
	 *
	 * @param string $body      Contenido del cuerpo.
	 * @param string $extra_css CSS adicional específico del documento.
	 * @return string Documento HTML.
	 */
	protected function wrap_document( $body, $extra_css = '' ) {
		return '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>'
			. $this->get_styles()
			. $extra_css
			. '</style></head><body>'
			. $body
			. '</body></html>';
	}
}
