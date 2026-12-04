<?php
/**
 * Pick List: consolida las cantidades de cada producto/variación a través de
 * los pedidos seleccionados y genera el PDF para el almacén.
 *
 * @package PickListStockPDF
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Maneja la generación del PDF de Pick List.
 */
class PSPDF_PickList extends PSPDF_PDF_Base {

	/**
	 * Instancia única.
	 *
	 * @var PSPDF_PickList|null
	 */
	private static $instance = null;

	/**
	 * Acción de admin-post usada por el formulario.
	 */
	const ACTION = 'pspdf_generate_picklist';

	/**
	 * Meta del pedido con la fecha en que se incluyó por primera vez en una
	 * Pick List (evita repetir la nota en cada regeneración).
	 */
	const META_INCLUDED = '_pspdf_picklist_at';

	/**
	 * Devuelve la instancia única.
	 *
	 * @return PSPDF_PickList
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor: registra el manejador de la descarga.
	 */
	private function __construct() {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Maneja la petición: valida, consolida y envía el PDF.
	 *
	 * @return void
	 */
	public function handle() {
		if ( ! current_user_can( PSPDF_CAPABILITY ) ) {
			wp_die( esc_html__( 'No tienes permisos para realizar esta acción.', 'picklist-stock-pdf' ) );
		}

		check_admin_referer( self::ACTION );

		$order_ids = isset( $_POST['order_ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['order_ids'] ) ) : array();
		$order_ids = array_values( array_filter( array_unique( $order_ids ) ) );

		if ( empty( $order_ids ) ) {
			wp_die(
				esc_html__( 'No se seleccionó ningún pedido. Vuelve atrás y selecciona al menos un pedido.', 'picklist-stock-pdf' ),
				'',
				array( 'back_link' => true )
			);
		}

		$data = $this->aggregate_items( $order_ids );

		if ( empty( $data['items'] ) ) {
			wp_die(
				esc_html__( 'Los pedidos seleccionados no contienen productos.', 'picklist-stock-pdf' ),
				'',
				array( 'back_link' => true )
			);
		}

		// Primero se genera el PDF; las notas solo se agregan si salió bien.
		$dompdf = $this->build_pdf_or_die( $this->build_html( $data ) );

		$this->mark_orders( $order_ids );

		$this->stream_pdf( $dompdf, 'pick-list-' . gmdate( 'Y-m-d-His' ) . '.pdf' );
	}

	/**
	 * Deja constancia en cada pedido (una sola vez) de que se incluyó en una
	 * Pick List, para evitar surtirlo dos veces.
	 *
	 * @param int[] $order_ids IDs de pedidos.
	 * @return void
	 */
	private function mark_orders( $order_ids ) {
		$note = sprintf(
			/* translators: %s: fecha y hora. */
			__( 'Incluido en Pick List generada el %s.', 'picklist-stock-pdf' ),
			wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) )
		);

		foreach ( $order_ids as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof WC_Order || $order->get_meta( self::META_INCLUDED ) ) {
				continue;
			}

			$order->update_meta_data( self::META_INCLUDED, time() );
			$order->save_meta_data();
			$order->add_order_note( $note );
		}
	}

	/**
	 * Recorre los pedidos y suma las cantidades por producto/variación.
	 *
	 * Cada variación se contabiliza como una línea independiente. La lectura
	 * se hace siempre con la API de WooCommerce (wc_get_order), por lo que es
	 * compatible con HPOS.
	 *
	 * @param int[] $order_ids IDs de pedidos.
	 * @return array{items: array, order_numbers: array, total_units: float}
	 */
	private function aggregate_items( $order_ids ) {
		$items         = array();
		$order_numbers = array();
		$total_units   = 0;

		foreach ( $order_ids as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof WC_Order ) {
				continue;
			}

			$order_numbers[] = $order->get_order_number();

			foreach ( $order->get_items() as $item_id => $item ) {
				if ( ! $item instanceof WC_Order_Item_Product ) {
					continue;
				}

				// Cantidad efectiva: pedida menos reembolsada.
				// get_qty_refunded_for_item() devuelve un número negativo.
				$qty = (float) $item->get_quantity() + (float) $order->get_qty_refunded_for_item( $item_id );
				if ( $qty <= 0 ) {
					continue; // Línea totalmente reembolsada: no se surte.
				}

				$components = PSPDF_Order_Components::for_item( $item, $qty );
				$rows = array();
				if ( $components ) {
					foreach ( $components as $component ) { $rows[] = $component; }
				} else {
					$product = $item->get_product();
					$rows[] = array( 'id' => $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id(), 'name' => $item->get_name(), 'sku' => $product ? $product->get_sku() : '', 'qty' => $qty, 'product' => $product, 'variation' => (bool) $item->get_variation_id() );
				}
				foreach ( $rows as $row ) {
					$key = $row['id'] ? ( ! empty( $row['variation'] ) ? 'v_' : 'p_' ) . $row['id'] : 'n_' . md5( $row['name'] );
					if ( ! isset( $items[ $key ] ) ) {
						$product = isset( $row['product'] ) ? $row['product'] : ( $row['id'] ? wc_get_product( $row['id'] ) : false );
						$items[ $key ] = array( 'name' => $row['name'], 'sku' => isset( $row['sku'] ) ? $row['sku'] : '', 'qty' => 0, 'stock' => $product ? $this->get_current_stock( $product ) : null );
					}
					$items[ $key ]['qty'] += $row['qty'];
					$total_units += $row['qty'];
				}
			}
		}

		// Ordena alfabéticamente (sin distinguir acentos) para facilitar el surtido.
		uasort(
			$items,
			function ( $a, $b ) {
				return $this->compare_text( $a['name'], $b['name'] );
			}
		);

		return array(
			'items'         => $items,
			'order_numbers' => $order_numbers,
			'total_units'   => $total_units,
		);
	}

	/**
	 * Construye el HTML del documento Pick List.
	 *
	 * Columnas: casilla, Producto, Cant. (a surtir) y Quedan (existencias
	 * actuales en WooCommerce, que ya descuentan los pedidos pagados).
	 *
	 * @param array $data Datos consolidados.
	 * @return string HTML.
	 */
	private function build_html( $data ) {
		$rows = '';
		foreach ( $data['items'] as $item ) {
			if ( null === $item['stock'] ) {
				$stock_html = '—';
			} else {
				$stock_html = esc_html( $this->format_quantity( $item['stock'] ) );
				if ( $item['stock'] <= 0 ) {
					$stock_html = '<span class="stock-low">' . $stock_html . '</span>';
				}
			}

			$rows .= sprintf(
				'<tr>
					<td class="col-check"><span class="checkbox"></span></td>
					<td>%1$s%4$s</td>
					<td class="col-qty">%2$s</td>
					<td class="col-stock">%3$s</td>
				</tr>',
				esc_html( $item['name'] ),
				esc_html( $this->format_quantity( $item['qty'] ) ),
				$stock_html,
				! empty( $item['sku'] ) ? '<br><span class="sku-inline">SKU: ' . esc_html( $item['sku'] ) . '</span>' : ''
			);
		}

		$header = $this->get_header_html(
			__( 'Lista de Surtido (Pick List)', 'picklist-stock-pdf' ),
			sprintf(
				/* translators: %d: número de pedidos. */
				esc_html__( 'Pedidos incluidos: %d', 'picklist-stock-pdf' ),
				count( $data['order_numbers'] )
			)
		);

		$table = sprintf(
			'<table>
				<thead>
					<tr>
						<th class="col-check"></th>
						<th>%1$s</th>
						<th class="col-qty">%2$s</th>
						<th class="col-stock">%3$s</th>
					</tr>
				</thead>
				<tbody>%4$s</tbody>
			</table>',
			esc_html__( 'Producto', 'picklist-stock-pdf' ),
			esc_html__( 'Cant.', 'picklist-stock-pdf' ),
			esc_html__( 'Quedan', 'picklist-stock-pdf' ),
			$rows
		);

		$order_list = implode( ', ', array_map( 'sanitize_text_field', $data['order_numbers'] ) );

		$summary = sprintf(
			'<div class="summary"><strong>%1$s</strong> %2$s<br><strong>%3$s</strong> %4$d &nbsp;&nbsp; <strong>%5$s</strong> %6$s<br>%7$s</div>',
			esc_html__( 'Pedidos:', 'picklist-stock-pdf' ),
			esc_html( $order_list ),
			esc_html__( 'Productos distintos:', 'picklist-stock-pdf' ),
			count( $data['items'] ),
			esc_html__( 'Unidades totales:', 'picklist-stock-pdf' ),
			esc_html( $this->format_quantity( $data['total_units'] ) ),
			esc_html__( '"Quedan" son las existencias actuales en la tienda; "—" indica que el producto no gestiona stock.', 'picklist-stock-pdf' )
		);

		return $this->wrap_document( $header . $table . $summary );
	}
}
