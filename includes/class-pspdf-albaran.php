<?php
/**
 * Albaranes de entrega en PDF: datos del destinatario, productos y cantidades
 * (sin precios) y un bloque final para completar en la entrega con número de
 * carnet de identidad, fecha de entrega y firma del cliente.
 *
 * Hereda de PSPDF_Invoice para reutilizar el encabezado con el logo y los
 * datos del negocio, y los estilos de documento.
 *
 * @package PickListStockPDF
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Genera los albaranes de entrega en PDF.
 */
class PSPDF_Albaran extends PSPDF_Invoice {

	/**
	 * Instancia única.
	 *
	 * @var PSPDF_Albaran|null
	 */
	private static $instance = null;

	/**
	 * Devuelve la instancia única.
	 *
	 * @return PSPDF_Albaran
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor: el albarán no engancha filtros propios.
	 */
	private function __construct() {}

	/**
	 * Envía como descarga un PDF con los albaranes de los pedidos indicados.
	 * El albarán no depende del estado de pago.
	 *
	 * @param int[] $order_ids IDs de pedidos.
	 * @return void
	 */
	public function stream_orders( $order_ids ) {
		$orders = $this->load_orders( $order_ids );

		if ( empty( $orders ) ) {
			wp_die(
				esc_html__( 'No se encontraron pedidos válidos.', 'picklist-stock-pdf' ),
				'',
				array( 'back_link' => true )
			);
		}

		$html = $this->html_for_orders( $orders );

		if ( 1 === count( $orders ) ) {
			$filename = 'albaran-pedido-' . sanitize_file_name( $orders[0]->get_order_number() ) . '.pdf';
		} else {
			$filename = 'albaranes-' . gmdate( 'Y-m-d-His' ) . '.pdf';
		}

		$this->render_and_stream( $html, $filename );
	}

	/**
	 * Devuelve el bloque "Entregar a" con los datos de envío del pedido.
	 *
	 * Usa SOLO los datos de envío (quien recibe). Los de facturación son de
	 * quien paga el pedido y nunca se muestran en el albarán. Si el pedido no
	 * tiene dirección de envío, se muestra un aviso visible en lugar de
	 * recurrir a la de facturación.
	 *
	 * @param WC_Order $order Pedido.
	 * @return string HTML.
	 */
	private function get_recipient_html( $order ) {
		// Nombre, empresa, dirección, ciudad, provincia, código postal y país.
		$address = (string) $order->get_formatted_shipping_address();

		// Sin dirección: al menos el nombre y la empresa de envío, si existen.
		if ( '' === $address ) {
			$parts   = array_filter(
				array(
					trim( $order->get_formatted_shipping_full_name() ),
					$order->get_shipping_company(),
				)
			);
			$address = implode( '<br/>', array_map( 'esc_html', $parts ) );
		}

		// Teléfono de envío, sin duplicarlo si la dirección ya lo incluye.
		$phone = method_exists( $order, 'get_shipping_phone' ) ? (string) $order->get_shipping_phone() : '';

		if ( '' !== $phone && '' !== $address ) {
			$plain_address = wp_strip_all_tags( str_replace( array( '<br/>', '<br>' ), ' ', $address ) );
			$digits_phone  = preg_replace( '/\D+/', '', $phone );
			$digits_addr   = preg_replace( '/\D+/', '', $plain_address );
			if ( '' !== $digits_phone && false !== strpos( $digits_addr, $digits_phone ) ) {
				$phone = '';
			}
		}

		$lines = array();

		if ( '' !== $address ) {
			$lines[] = wp_kses( $address, array( 'br' => array() ) );
		}

		if ( '' !== $phone ) {
			/* translators: %s: teléfono. */
			$lines[] = esc_html( sprintf( __( 'Tel.: %s', 'picklist-stock-pdf' ), $phone ) );
		}

		if ( empty( $lines ) ) {
			$lines[] = '<span class="missing">' . esc_html__( 'Este pedido no tiene dirección de envío.', 'picklist-stock-pdf' ) . '</span>';
		} elseif ( '' === (string) $order->get_shipping_address_1() && '' === (string) $order->get_shipping_address_2() ) {
			$lines[] = '<span class="missing">' . esc_html__( 'Falta la dirección de envío.', 'picklist-stock-pdf' ) . '</span>';
		}

		return sprintf(
			'<div class="party"><span class="party-title">%1$s</span><br>%2$s</div>',
			esc_html__( 'Entregar a:', 'picklist-stock-pdf' ),
			implode( '<br>', $lines )
		);
	}

	/**
	 * Construye el cuerpo HTML del albarán de un pedido.
	 *
	 * @param WC_Order $order Pedido.
	 * @return string HTML.
	 */
	public function build_doc_html( $order ) {
		$order_date = $order->get_date_created();

		$meta = array(
			/* translators: %s: número de pedido. */
			esc_html( sprintf( __( 'Pedido: #%s', 'picklist-stock-pdf' ), $order->get_order_number() ) ),
			/* translators: %s: fecha del pedido. */
			esc_html( sprintf( __( 'Fecha del pedido: %s', 'picklist-stock-pdf' ), $order_date ? wc_format_datetime( $order_date ) : '—' ) ),
			/* translators: %s: fecha de generación. */
			esc_html( sprintf( __( 'Generado: %s', 'picklist-stock-pdf' ), wp_date( get_option( 'date_format' ) ) ) ),
		);

		$html  = $this->get_doc_header( __( 'ALBARÁN DE ENTREGA', 'picklist-stock-pdf' ), $meta );
		$html .= $this->get_recipient_html( $order );

		// Tabla de productos y cantidades (sin precios). Descuenta reembolsos.
		$rows        = '';
		$total_units = 0;

		foreach ( $order->get_items() as $item_id => $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}

			$qty = (float) $item->get_quantity() + (float) $order->get_qty_refunded_for_item( $item_id );
			if ( $qty <= 0 ) {
				continue;
			}

			$product = $item->get_product();
			$sku     = $product ? $product->get_sku() : '';
			$components = PSPDF_Order_Components::for_item( $item, $qty );
			if ( $components ) {
				$rows .= sprintf( '<tr><td class="col-sku">%1$s</td><td>%2$s</td><td class="col-qty">%3$s</td></tr>', esc_html( $sku ? $sku : '—' ), esc_html( $item->get_name() ), esc_html( $this->format_quantity( $qty ) ) );
				foreach ( $components as $component ) { $total_units += $component['qty']; $rows .= sprintf( '<tr><td class="col-sku">%1$s</td><td>&nbsp;&nbsp;↳ %2$s</td><td class="col-qty">%3$s</td></tr>', esc_html( $component['sku'] ? $component['sku'] : '—' ), esc_html( $component['name'] ), esc_html( $this->format_quantity( $component['qty'] ) ) ); }
				continue;
			}
			$total_units += $qty;

			$rows .= sprintf(
				'<tr>
					<td class="col-sku">%1$s</td>
					<td>%2$s</td>
					<td class="col-qty">%3$s</td>
				</tr>',
				esc_html( $sku ? $sku : '—' ),
				esc_html( $item->get_name() ),
				esc_html( $this->format_quantity( $qty ) )
			);
		}

		$html .= sprintf(
			'<table>
				<thead><tr>
					<th class="col-sku">%1$s</th>
					<th>%2$s</th>
					<th class="col-qty">%3$s</th>
				</tr></thead>
				<tbody>%4$s</tbody>
			</table>',
			esc_html__( 'SKU', 'picklist-stock-pdf' ),
			esc_html__( 'Producto', 'picklist-stock-pdf' ),
			esc_html__( 'Cantidad', 'picklist-stock-pdf' ),
			$rows
		);

		$html .= sprintf(
			'<div class="summary"><strong>%1$s</strong> %2$s</div>',
			esc_html__( 'Total de unidades:', 'picklist-stock-pdf' ),
			esc_html( $this->format_quantity( $total_units ) )
		);

		// Nota del cliente si existe.
		$note = $order->get_customer_note();
		if ( $note ) {
			$html .= sprintf(
				'<div class="summary"><strong>%1$s</strong> %2$s</div>',
				esc_html__( 'Nota del cliente:', 'picklist-stock-pdf' ),
				esc_html( $note )
			);
		}

		// Bloque de conformidad para completar en la entrega (activable en Ajustes).
		if ( (int) PSPDF_Settings::get( 'show_delivery_conf' ) ) {
			$html .= '<div class="sign-title">' . esc_html__( 'Conformidad de entrega', 'picklist-stock-pdf' ) . '</div>';
			$html .= sprintf(
				'<table class="sign-box">
					<tr>
						<td colspan="2"><span class="lbl">%1$s</span><div class="line"></div></td>
					</tr>
					<tr>
						<td style="width:50%%;"><span class="lbl">%2$s</span><div class="line"></div></td>
						<td style="width:50%%;"><span class="lbl">%3$s</span><div class="line"></div></td>
					</tr>
					<tr>
						<td colspan="2" class="firma"><span class="lbl">%4$s</span><div class="line"></div></td>
					</tr>
				</table>',
				esc_html__( 'Entregado a:', 'picklist-stock-pdf' ),
				esc_html__( 'Nº de carnet de identidad', 'picklist-stock-pdf' ),
				esc_html__( 'Fecha de entrega', 'picklist-stock-pdf' ),
				esc_html__( 'Firma del cliente', 'picklist-stock-pdf' )
			);
		}

		return $html;
	}
}
