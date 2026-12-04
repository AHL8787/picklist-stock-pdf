<?php
/**
 * Facturas en PDF: numeración propia secuencial, generación individual o
 * combinada, y adjunto automático al correo de "pedido en proceso".
 *
 * Solo se emiten facturas para pedidos pagados (Procesando o Completado). Un
 * pedido que ya tiene número puede regenerar su factura en cualquier estado.
 *
 * @package PickListStockPDF
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Genera las facturas en PDF.
 */
class PSPDF_Invoice extends PSPDF_PDF_Base {

	/**
	 * Instancia única.
	 *
	 * @var PSPDF_Invoice|null
	 */
	private static $instance = null;

	/**
	 * Meta del pedido donde se guarda el número de factura asignado.
	 */
	const META_NUMBER = '_pspdf_invoice_number';

	/**
	 * Meta del pedido con la fecha de emisión (timestamp), fija desde que se
	 * asigna el número.
	 */
	const META_DATE = '_pspdf_invoice_date';

	/**
	 * Nombre del bloqueo de MySQL que serializa la asignación de números.
	 */
	const LOCK_NAME = 'pspdf_invoice_number';

	/**
	 * Tiempo que se conservan los PDF generados para adjuntar a correos.
	 */
	const DOCS_TTL = DAY_IN_SECONDS;

	/**
	 * Caché del HTML del logo durante la petición.
	 *
	 * @var string|null
	 */
	private static $logo_html = null;

	/**
	 * Devuelve la instancia única.
	 *
	 * @return PSPDF_Invoice
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor: registra el adjunto de la factura en el correo.
	 */
	private function __construct() {
		add_filter( 'woocommerce_email_attachments', array( $this, 'attach_to_email' ), 10, 3 );
	}

	/**
	 * Estados de pedido que permiten emitir una factura nueva.
	 *
	 * @return string[] Estados sin el prefijo "wc-".
	 */
	public static function invoice_statuses() {
		return (array) apply_filters( 'pspdf_invoice_statuses', array( 'processing', 'completed' ) );
	}

	/**
	 * Indica si el pedido está en un estado que permite facturar.
	 *
	 * @param WC_Order $order Pedido.
	 * @return bool
	 */
	private function is_paid_status( $order ) {
		return in_array( $order->get_status(), self::invoice_statuses(), true );
	}

	/**
	 * Indica si se puede generar la factura del pedido: ya tiene número, o
	 * está pagado y se le puede asignar uno.
	 *
	 * @param WC_Order $order Pedido.
	 * @return bool
	 */
	public function can_invoice( $order ) {
		return (int) $order->get_meta( self::META_NUMBER ) > 0 || $this->is_paid_status( $order );
	}

	/**
	 * Lee una meta del pedido directamente de la base de datos, sin pasar por
	 * cachés de objeto (necesario dentro del bloqueo de asignación).
	 *
	 * @param int    $order_id ID del pedido.
	 * @param string $key      Clave de la meta.
	 * @return string Valor o cadena vacía.
	 */
	private function read_meta_from_db( $order_id, $key ) {
		global $wpdb;

		$hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

		if ( $hpos ) {
			$table = $wpdb->prefix . 'wc_orders_meta';
			$sql   = $wpdb->prepare( "SELECT meta_value FROM {$table} WHERE order_id = %d AND meta_key = %s ORDER BY id DESC LIMIT 1", $order_id, $key ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		} else {
			$sql = $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id DESC LIMIT 1", $order_id, $key );
		}

		return (string) $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Obtiene el número de factura del pedido, asignándolo si aún no tiene y
	 * el pedido está pagado.
	 *
	 * El número asignado se guarda en el pedido y no cambia aunque la factura
	 * se regenere. La asignación se hace bajo un bloqueo de MySQL y con un
	 * contador atómico, por lo que no se repiten números aunque dos procesos
	 * facturen a la vez.
	 *
	 * @param WC_Order $order Pedido.
	 * @return int Número (sin prefijo) o 0 si el pedido no se puede facturar.
	 */
	public function get_invoice_number( $order ) {
		$number = (int) $order->get_meta( self::META_NUMBER );

		if ( $number > 0 ) {
			return $number;
		}

		if ( ! $this->is_paid_status( $order ) ) {
			return 0;
		}

		global $wpdb;
		$locked = 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', self::LOCK_NAME ) );

		try {
			// ¿Otro proceso lo asignó mientras esperábamos el bloqueo?
			$number = (int) $this->read_meta_from_db( $order->get_id(), self::META_NUMBER );

			if ( $number > 0 ) {
				// Se sincroniza el objeto local sin volver a guardar.
				$order->update_meta_data( self::META_NUMBER, $number );
				$date = (int) $this->read_meta_from_db( $order->get_id(), self::META_DATE );
				if ( $date > 0 ) {
					$order->update_meta_data( self::META_DATE, $date );
				}
				return $number;
			}

			$number = PSPDF_Invoice_Counter::next();

			$order->update_meta_data( self::META_NUMBER, $number );
			$order->update_meta_data( self::META_DATE, time() );
			$order->save_meta_data();
		} finally {
			if ( $locked ) {
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::LOCK_NAME ) );
			}
		}

		return $number;
	}

	/**
	 * Devuelve la fecha de emisión (timestamp). Las facturas emitidas antes de
	 * la versión 1.3.0 no la tienen guardada: se toma la fecha de pago (o de
	 * creación) del pedido y se fija para siempre.
	 *
	 * @param WC_Order $order Pedido.
	 * @return int
	 */
	public function get_invoice_timestamp( $order ) {
		$timestamp = (int) $order->get_meta( self::META_DATE );

		if ( $timestamp > 0 ) {
			return $timestamp;
		}

		$date      = $order->get_date_paid() ? $order->get_date_paid() : $order->get_date_created();
		$timestamp = $date ? $date->getTimestamp() : time();

		if ( (int) $order->get_meta( self::META_NUMBER ) > 0 ) {
			$order->update_meta_data( self::META_DATE, $timestamp );
			$order->save_meta_data();
		}

		return $timestamp;
	}

	/**
	 * Devuelve el número de factura formateado con prefijo.
	 *
	 * @param WC_Order $order Pedido.
	 * @return string Ej.: FAC-0001, o cadena vacía si no se puede facturar.
	 */
	public function get_formatted_invoice_number( $order ) {
		$number = $this->get_invoice_number( $order );

		if ( $number < 1 ) {
			return '';
		}

		$prefix = (string) PSPDF_Settings::get( 'invoice_prefix' );

		return $prefix . str_pad( (string) $number, 4, '0', STR_PAD_LEFT );
	}

	/**
	 * Envía como descarga un PDF con las facturas de los pedidos indicados.
	 * Los pedidos no pagados (y sin número previo) se omiten.
	 *
	 * @param int[] $order_ids IDs de pedidos.
	 * @return void
	 */
	public function stream_orders( $order_ids ) {
		$orders = array_values( array_filter( $this->load_orders( $order_ids ), array( $this, 'can_invoice' ) ) );

		if ( empty( $orders ) ) {
			wp_die(
				esc_html__( 'Solo se emiten facturas para pedidos pagados (Procesando o Completado). Ninguno de los pedidos seleccionados cumple esa condición.', 'picklist-stock-pdf' ),
				'',
				array( 'back_link' => true )
			);
		}

		$html = $this->html_for_orders( $orders );

		if ( 1 === count( $orders ) ) {
			$filename = 'factura-' . sanitize_file_name( $this->get_formatted_invoice_number( $orders[0] ) ) . '.pdf';
		} else {
			$filename = 'facturas-' . gmdate( 'Y-m-d-His' ) . '.pdf';
		}

		$this->render_and_stream( $html, $filename );
	}

	/**
	 * Genera el PDF de la factura de un pedido en disco, para adjuntarlo a un
	 * correo. El nombre lleva una parte aleatoria (no se puede adivinar) y los
	 * archivos de más de 24 horas se borran automáticamente.
	 *
	 * @param WC_Order $order Pedido.
	 * @return string Ruta del archivo o cadena vacía si falló.
	 */
	public function pdf_path_for_order( $order ) {
		if ( ! $this->can_invoice( $order ) ) {
			return '';
		}

		$dir = $this->get_docs_dir();
		$this->purge_old_docs( $dir );

		$number = sanitize_file_name( $this->get_formatted_invoice_number( $order ) );
		$path   = trailingslashit( $dir ) . 'factura-' . $number . '-' . wp_generate_password( 16, false ) . '.pdf';

		$html = $this->html_for_orders( array( $order ) );

		if ( $this->render_to_file( $html, $path ) ) {
			return $path;
		}

		return '';
	}

	/**
	 * Borra los PDF de la carpeta de documentos con más antigüedad que
	 * DOCS_TTL. Se conservan 24 horas (y no se borran al instante) porque
	 * algunos plugins SMTP envían los correos en cola, más tarde.
	 *
	 * @param string $dir Carpeta de documentos.
	 * @return void
	 */
	private function purge_old_docs( $dir ) {
		$files = glob( trailingslashit( $dir ) . '*.pdf' );

		if ( ! is_array( $files ) ) {
			return;
		}

		$limit = time() - self::DOCS_TTL;

		foreach ( $files as $file ) {
			if ( is_file( $file ) && filemtime( $file ) < $limit ) {
				wp_delete_file( $file );
			}
		}
	}

	/**
	 * Adjunta la factura al correo de "pedido en proceso" del cliente.
	 *
	 * Cualquier fallo se ignora silenciosamente para no impedir el envío del
	 * correo. Los IDs de correo se pueden ampliar con el filtro
	 * 'pspdf_invoice_email_ids'.
	 *
	 * @param array  $attachments Adjuntos actuales.
	 * @param string $email_id    ID del correo (ej. customer_processing_order).
	 * @param mixed  $object      Objeto del correo (WC_Order en los de pedido).
	 * @return array Adjuntos.
	 */
	public function attach_to_email( $attachments, $email_id, $object ) {
		try {
			$email_ids = apply_filters( 'pspdf_invoice_email_ids', array( 'customer_processing_order' ) );

			if ( ! in_array( $email_id, (array) $email_ids, true ) ) {
				return $attachments;
			}

			if ( ! $object instanceof WC_Order ) {
				return $attachments;
			}

			$path = $this->pdf_path_for_order( $object );

			if ( '' !== $path && file_exists( $path ) ) {
				$attachments[] = $path;
			}
		} catch ( \Throwable $e ) {
			// Nunca impedir el envío del correo por un fallo del PDF.
			unset( $e );
		}

		return $attachments;
	}

	/**
	 * Carga los pedidos válidos a partir de sus IDs.
	 *
	 * @param int[] $order_ids IDs.
	 * @return WC_Order[]
	 */
	protected function load_orders( $order_ids ) {
		$orders = array();

		foreach ( array_unique( array_map( 'absint', (array) $order_ids ) ) as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( $order instanceof WC_Order ) {
				$orders[] = $order;
			}
		}

		return $orders;
	}

	/**
	 * Construye el documento HTML completo para uno o varios pedidos
	 * (uno por página).
	 *
	 * @param WC_Order[] $orders Pedidos.
	 * @return string HTML.
	 */
	public function html_for_orders( $orders ) {
		$bodies = array();

		foreach ( $orders as $order ) {
			$bodies[] = $this->build_doc_html( $order );
		}

		$body = implode( '<div class="page-break"></div>', $bodies );

		return $this->wrap_document( $body, $this->get_doc_styles() );
	}

	/**
	 * CSS específico de la factura y el albarán.
	 *
	 * @return string CSS.
	 */
	protected function get_doc_styles() {
		return '
			.dhead { width: 100%; border-bottom: 2px solid #2c3e50; padding-bottom: 10px; margin-bottom: 14px; }
			.dhead td { vertical-align: top; }
			.dhead .logo { margin-bottom: 6px; }
			.dhead .store { font-size: 14pt; font-weight: bold; color: #2c3e50; }
			.dhead .biz-lines { font-size: 9pt; color: #444; margin-top: 4px; line-height: 1.5; }
			.dhead .doc-type { font-size: 16pt; font-weight: bold; color: #2c3e50; text-align: right; }
			.dhead .doc-meta { font-size: 9.5pt; color: #333; text-align: right; margin-top: 4px; line-height: 1.6; }
			.party { font-size: 9.5pt; color: #333; margin: 10px 0 4px 0; line-height: 1.55; }
			.party .party-title { font-weight: bold; color: #2c3e50; }
			.party .missing { color: #c0392b; font-weight: bold; }
			.totals { width: 46%; margin-left: 54%; margin-top: 6px; border-collapse: collapse; }
			.totals td { padding: 3px 8px; font-size: 9.5pt; border: none; }
			.totals tr td { background: transparent !important; }
			.totals td.lbl { color: #555; text-align: right; }
			.totals td.val { text-align: right; width: 110px; }
			.totals tr.grand td { font-weight: bold; font-size: 11pt; border-top: 1px solid #999; color: #2c3e50; }
			.pay-line { margin-top: 10px; font-size: 9pt; color: #444; }
			.inv-footer { margin-top: 16px; font-size: 8.5pt; color: #777; font-style: italic; border-top: 1px solid #ddd; padding-top: 6px; }
			.sku-inline { color: #888; font-size: 8.5pt; }
			.sign-box { margin-top: 26px; width: 100%; border: 1px solid #bbb; border-collapse: collapse; }
			.sign-box td { border: 1px solid #bbb; padding: 10px 12px 6px 12px; vertical-align: bottom; }
			.sign-box .lbl { display: block; font-size: 8.5pt; color: #555; margin-bottom: 26px; }
			.sign-box .line { border-bottom: 1px solid #333; height: 1px; }
			.sign-box td.firma .lbl { margin-bottom: 54px; }
			.sign-title { margin-top: 22px; font-size: 10pt; font-weight: bold; color: #2c3e50; }
		';
	}

	/**
	 * Devuelve la etiqueta <img> del logo del negocio, incrustada en el propio
	 * PDF (data URI). Solo admite PNG y JPG: así no hace falta abrir a Dompdf
	 * el acceso a la carpeta uploads, y se evita SVG, que es el formato usado
	 * en una de las vulnerabilidades conocidas de Dompdf.
	 *
	 * @return string HTML o cadena vacía si no hay logo válido.
	 */
	protected function get_logo_html() {
		if ( null !== self::$logo_html ) {
			return self::$logo_html;
		}

		self::$logo_html = '';

		$logo_id = (int) PSPDF_Settings::get( 'logo_id' );
		$allowed = PSPDF_Settings::LOGO_MIMES;

		if ( $logo_id < 1 || ! in_array( get_post_mime_type( $logo_id ), $allowed, true ) ) {
			return self::$logo_html;
		}

		$file = get_attached_file( $logo_id );

		// Prefiere el tamaño "medium" (más ligero) si existe en PNG/JPG.
		$medium = image_get_intermediate_size( $logo_id, 'medium' );
		if ( is_array( $medium ) && ! empty( $medium['path'] ) ) {
			$upload    = wp_upload_dir();
			$candidate = trailingslashit( $upload['basedir'] ) . $medium['path'];
			$type      = wp_check_filetype( $candidate );
			if ( is_readable( $candidate ) && in_array( $type['type'], $allowed, true ) ) {
				$file = $candidate;
			}
		}

		if ( ! $file || ! is_readable( $file ) || filesize( $file ) > 2 * MB_IN_BYTES ) {
			return self::$logo_html;
		}

		$type = wp_check_filetype( $file );
		$size = @getimagesize( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		if ( ! in_array( $type['type'], $allowed, true ) || ! $size || $size[0] < 1 || $size[1] < 1 ) {
			return self::$logo_html;
		}

		// Cabe en una caja de 170 × 60 px sin deformarse ni agrandarse.
		$ratio  = min( 170 / $size[0], 60 / $size[1], 1 );
		$width  = max( 1, (int) round( $size[0] * $ratio ) );
		$height = max( 1, (int) round( $size[1] * $ratio ) );

		$data = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( false === $data ) {
			return self::$logo_html;
		}

		self::$logo_html = sprintf(
			'<div class="logo"><img src="data:%1$s;base64,%2$s" style="width:%3$dpx;height:%4$dpx;" alt=""></div>',
			esc_attr( $type['type'] ),
			base64_encode( $data ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			$width,
			$height
		);

		return self::$logo_html;
	}

	/**
	 * Encabezado común de factura/albarán con el logo y los datos del negocio.
	 *
	 * @param string $doc_type  Título grande (FACTURA / ALBARÁN DE ENTREGA).
	 * @param array  $meta_rows Líneas de meta (ya escapadas) para la derecha.
	 * @return string HTML.
	 */
	protected function get_doc_header( $doc_type, $meta_rows ) {
		$s = PSPDF_Settings::get();

		$biz_lines = array();
		if ( '' !== $s['address'] ) {
			$biz_lines[] = nl2br( esc_html( $s['address'] ) );
		}
		if ( '' !== $s['phone'] ) {
			/* translators: %s: teléfono. */
			$biz_lines[] = esc_html( sprintf( __( 'Tel.: %s', 'picklist-stock-pdf' ), $s['phone'] ) );
		}
		if ( '' !== $s['tax_id'] ) {
			/* translators: %s: identificación fiscal. */
			$biz_lines[] = esc_html( sprintf( __( 'ID fiscal: %s', 'picklist-stock-pdf' ), $s['tax_id'] ) );
		}
		if ( '' !== $s['email'] ) {
			$biz_lines[] = esc_html( $s['email'] );
		}

		return sprintf(
			'<table class="dhead"><tr>
				<td style="width:55%%;">
					%1$s
					<div class="store">%2$s</div>
					<div class="biz-lines">%3$s</div>
				</td>
				<td style="width:45%%;">
					<div class="doc-type">%4$s</div>
					<div class="doc-meta">%5$s</div>
				</td>
			</tr></table>',
			$this->get_logo_html(),
			esc_html( $s['business_name'] ),
			implode( '<br>', $biz_lines ),
			esc_html( $doc_type ),
			implode( '<br>', $meta_rows )
		);
	}

	/**
	 * Formatea un importe con la moneda del pedido, en texto plano.
	 *
	 * @param float    $amount Importe.
	 * @param WC_Order $order  Pedido.
	 * @return string Importe formateado.
	 */
	protected function format_money( $amount, $order ) {
		return $this->format_money_plain( $amount, $order->get_currency() );
	}

	/**
	 * Fila de la tabla de totales.
	 *
	 * @param string $label Etiqueta (sin escapar).
	 * @param string $value Valor (sin escapar).
	 * @param string $class Clase CSS de la fila (opcional).
	 * @return string HTML.
	 */
	private function totals_row( $label, $value, $class = '' ) {
		return sprintf(
			'<tr%1$s><td class="lbl">%2$s</td><td class="val">%3$s</td></tr>',
			'' !== $class ? ' class="' . esc_attr( $class ) . '"' : '',
			esc_html( $label ),
			esc_html( $value )
		);
	}

	/**
	 * Construye el cuerpo HTML de la factura de un pedido.
	 *
	 * Las líneas muestran el precio y el importe ANTES de descuentos e
	 * impuestos; el descuento, el envío, los cargos adicionales y los
	 * impuestos se suman o restan en la tabla de totales, de modo que todo
	 * cuadra con el TOTAL.
	 *
	 * @param WC_Order $order Pedido.
	 * @return string HTML.
	 */
	public function build_doc_html( $order ) {
		$order_date = $order->get_date_created();

		$meta = array(
			/* translators: %s: número de factura. */
			esc_html( sprintf( __( 'Factura Nº: %s', 'picklist-stock-pdf' ), $this->get_formatted_invoice_number( $order ) ) ),
			/* translators: %s: número de pedido. */
			esc_html( sprintf( __( 'Pedido: #%s', 'picklist-stock-pdf' ), $order->get_order_number() ) ),
			/* translators: %s: fecha del pedido. */
			esc_html( sprintf( __( 'Fecha del pedido: %s', 'picklist-stock-pdf' ), $order_date ? wc_format_datetime( $order_date ) : '—' ) ),
			/* translators: %s: fecha de emisión. */
			esc_html( sprintf( __( 'Emitida: %s', 'picklist-stock-pdf' ), wp_date( get_option( 'date_format' ), $this->get_invoice_timestamp( $order ) ) ) ),
		);

		$html = $this->get_doc_header( __( 'FACTURA', 'picklist-stock-pdf' ), $meta );

		// Bloque del cliente (dirección de facturación).
		$billing = $order->get_formatted_billing_address();
		$contact = array_filter(
			array(
				$order->get_billing_phone(),
				$order->get_billing_email(),
			)
		);

		$html .= sprintf(
			'<div class="party"><span class="party-title">%1$s</span><br>%2$s%3$s</div>',
			esc_html__( 'Facturar a:', 'picklist-stock-pdf' ),
			wp_kses( $billing ? $billing : '—', array( 'br' => array() ) ),
			$contact ? '<br>' . esc_html( implode( ' · ', $contact ) ) : ''
		);

		// Tabla de artículos (precios antes de descuento e impuestos).
		$rows = '';
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}

			$product = $item->get_product();
			$sku     = $product ? $product->get_sku() : '';
			$components = PSPDF_Order_Components::for_item( $item, max( 0, (float) $item->get_quantity() ) );
			$detail = '';
			if ( $components ) {
				$lines = array();
				foreach ( $components as $component ) { $lines[] = esc_html( $this->format_quantity( $component['qty'] ) . ' × ' . $component['name'] ) . ( $component['sku'] ? ' <span class="sku-inline">SKU: ' . esc_html( $component['sku'] ) . '</span>' : '' ); }
				$detail = '<br><small><strong>' . esc_html__( 'Incluye:', 'picklist-stock-pdf' ) . '</strong><br>' . implode( '<br>', $lines ) . '</small>';
			}

			$rows .= sprintf(
				'<tr>
					<td>%1$s%2$s%6$s</td>
					<td class="col-qty">%3$s</td>
					<td class="col-money">%4$s</td>
					<td class="col-money">%5$s</td>
				</tr>',
				esc_html( $item->get_name() ),
				$sku ? '<br><span class="sku-inline">SKU: ' . esc_html( $sku ) . '</span>' : '',
				esc_html( $this->format_quantity( $item->get_quantity() ) ),
				esc_html( $this->format_money( $order->get_item_subtotal( $item, false, true ), $order ) ),
				esc_html( $this->format_money( $order->get_line_subtotal( $item, false, true ), $order ) ),
				$detail
			);
		}

		$html .= sprintf(
			'<table>
				<thead><tr>
					<th>%1$s</th>
					<th class="col-qty">%2$s</th>
					<th class="col-money">%3$s</th>
					<th class="col-money">%4$s</th>
				</tr></thead>
				<tbody>%5$s</tbody>
			</table>',
			esc_html__( 'Producto', 'picklist-stock-pdf' ),
			esc_html__( 'Cant.', 'picklist-stock-pdf' ),
			esc_html__( 'Precio', 'picklist-stock-pdf' ),
			esc_html__( 'Importe', 'picklist-stock-pdf' ),
			$rows
		);

		// Totales: subtotal − descuento + envío + cargos + impuestos = TOTAL.
		$totals_rows = $this->totals_row( __( 'Subtotal', 'picklist-stock-pdf' ), $this->format_money( (float) $order->get_subtotal(), $order ) );

		if ( (float) $order->get_discount_total() > 0 ) {
			$totals_rows .= $this->totals_row( __( 'Descuento', 'picklist-stock-pdf' ), '-' . $this->format_money( (float) $order->get_discount_total(), $order ) );
		}

		if ( (float) $order->get_shipping_total() > 0 ) {
			$totals_rows .= $this->totals_row( __( 'Envío', 'picklist-stock-pdf' ), $this->format_money( (float) $order->get_shipping_total(), $order ) );
		}

		foreach ( $order->get_fees() as $fee ) {
			$totals_rows .= $this->totals_row( $fee->get_name(), $this->format_money( (float) $fee->get_total(), $order ) );
		}

		foreach ( (array) $order->get_tax_totals() as $tax ) {
			$totals_rows .= $this->totals_row( $tax->label, html_entity_decode( wp_strip_all_tags( $tax->formatted_amount ), ENT_QUOTES, 'UTF-8' ) );
		}

		$totals_rows .= $this->totals_row( __( 'TOTAL', 'picklist-stock-pdf' ), $this->format_money( (float) $order->get_total(), $order ), 'grand' );

		$refunded = (float) $order->get_total_refunded();
		if ( $refunded > 0 ) {
			$totals_rows .= $this->totals_row( __( 'Reembolsado', 'picklist-stock-pdf' ), '-' . $this->format_money( $refunded, $order ) );
			$totals_rows .= $this->totals_row( __( 'Total neto', 'picklist-stock-pdf' ), $this->format_money( (float) $order->get_total() - $refunded, $order ) );
		}

		$html .= '<table class="totals">' . $totals_rows . '</table>';

		// Método de pago.
		$payment = $order->get_payment_method_title();
		if ( $payment ) {
			$html .= sprintf(
				'<div class="pay-line">%1$s %2$s</div>',
				esc_html__( 'Método de pago:', 'picklist-stock-pdf' ),
				esc_html( $payment )
			);
		}

		// Nota al pie configurable.
		$footer = (string) PSPDF_Settings::get( 'invoice_footer' );
		if ( '' !== $footer ) {
			$html .= '<div class="inv-footer">' . nl2br( esc_html( $footer ) ) . '</div>';
		}

		return $html;
	}
}
