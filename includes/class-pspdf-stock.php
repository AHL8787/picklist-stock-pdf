<?php
/**
 * Reporte de Stock: snapshot del inventario, limitado a productos (y variaciones)
 * que gestionan existencias, agrupado por categoría y con el valor del
 * inventario. Se descarga en PDF o en CSV.
 *
 * No depende de los pedidos. Los productos viven en posts/postmeta, por lo que
 * este reporte es ajeno a HPOS.
 *
 * @package PickListStockPDF
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Maneja la generación del Reporte de Stock (PDF y CSV).
 */
class PSPDF_Stock extends PSPDF_PDF_Base {

	/**
	 * Instancia única.
	 *
	 * @var PSPDF_Stock|null
	 */
	private static $instance = null;

	/**
	 * Acción de admin-post usada por el formulario.
	 */
	const ACTION = 'pspdf_generate_stock';

	/**
	 * Meta de usuario donde se recuerda el último filtro elegido.
	 */
	const USER_META = 'pspdf_stock_filter';

	/**
	 * Meta de Rank Math con la categoría principal del producto.
	 */
	const PRIMARY_CAT_META = 'rank_math_primary_product_cat';

	/**
	 * Caché de categoría por ID de producto padre.
	 *
	 * @var array<int,string>
	 */
	private $category_cache = array();

	/**
	 * Devuelve la instancia única.
	 *
	 * @return PSPDF_Stock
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
	 * Filtros disponibles: clave => etiqueta.
	 *
	 * @return array<string,string>
	 */
	public static function filters() {
		return array(
			'all'          => __( 'Todos', 'picklist-stock-pdf' ),
			'in_stock'     => __( 'En existencias (1 o más)', 'picklist-stock-pdf' ),
			'low_10'       => __( 'Stock bajo: menos de 10 (de 1 a 9)', 'picklist-stock-pdf' ),
			'low_5'        => __( 'Stock bajo: menos de 5 (de 1 a 4)', 'picklist-stock-pdf' ),
			'out_of_stock' => __( 'Sin existencias (cero o negativo)', 'picklist-stock-pdf' ),
		);
	}

	/**
	 * Maneja la petición: valida, recopila el stock y envía el PDF o el CSV.
	 *
	 * @return void
	 */
	public function handle() {
		if ( ! current_user_can( PSPDF_CAPABILITY ) ) {
			wp_die( esc_html__( 'No tienes permisos para realizar esta acción.', 'picklist-stock-pdf' ) );
		}

		check_admin_referer( self::ACTION );

		$filters = self::filters();
		$filter  = isset( $_POST['stock_filter'] ) ? sanitize_key( wp_unslash( $_POST['stock_filter'] ) ) : 'all';
		if ( ! isset( $filters[ $filter ] ) ) {
			$filter = 'all';
		}

		$output = ( isset( $_POST['pspdf_output'] ) && 'csv' === sanitize_key( wp_unslash( $_POST['pspdf_output'] ) ) ) ? 'csv' : 'pdf';

		// Recuerda la elección para la próxima vez.
		update_user_meta( get_current_user_id(), self::USER_META, $filter );

		$items = $this->collect_stock( $filter );

		if ( empty( $items ) ) {
			wp_die(
				esc_html__( 'No hay productos que cumplan el filtro seleccionado.', 'picklist-stock-pdf' ),
				'',
				array( 'back_link' => true )
			);
		}

		if ( 'csv' === $output ) {
			$this->stream_csv( $items );
		}

		$this->render_and_stream(
			$this->build_html( $items, $filter ),
			'reporte-stock-' . gmdate( 'Y-m-d-His' ) . '.pdf'
		);
	}

	/**
	 * Recopila los productos y variaciones que gestionan stock, aplicando el
	 * filtro de existencias indicado. Ordena por categoría y luego por nombre.
	 *
	 * Reglas para productos variables:
	 * - Si el producto padre gestiona el stock, se lista UNA fila con el
	 *   stock del padre (compartido por sus variaciones).
	 * - Cada variación con stock propio se lista en su propia fila.
	 * - Las variaciones que heredan el stock del padre no se repiten.
	 *
	 * @param string $filter Clave de filtro (ver filters()).
	 * @return array Filas: name, sku, stock, price, value, category, parent_stock.
	 */
	public function collect_stock( $filter = 'all' ) {
		$items = array();

		$paged    = 1;
		$per_page = 200;

		do {
			$products = wc_get_products(
				array(
					'status'   => 'publish',
					'limit'    => $per_page,
					'page'     => $paged,
					'orderby'  => 'title',
					'order'    => 'ASC',
					'paginate' => false,
				)
			);

			foreach ( $products as $product ) {
				if ( $product->is_type( 'variable' ) ) {
					if ( $product->managing_stock() ) {
						$this->maybe_add_row( $items, $product, $filter, true );
					}

					foreach ( $product->get_children() as $variation_id ) {
						$variation = wc_get_product( $variation_id );
						if ( ! $variation ) {
							continue;
						}
						$managing = $variation->managing_stock();
						if ( ! $managing || 'parent' === $managing ) {
							continue;
						}
						$this->maybe_add_row( $items, $variation, $filter );
					}
				} elseif ( $product->managing_stock() ) {
					$this->maybe_add_row( $items, $product, $filter );
				}
			}

			++$paged;
		} while ( count( $products ) === $per_page );

		$none = self::no_category_label();

		usort(
			$items,
			function ( $a, $b ) use ( $none ) {
				if ( $a['category'] !== $b['category'] ) {
					// "Sin categoría" siempre al final.
					if ( $none === $a['category'] ) {
						return 1;
					}
					if ( $none === $b['category'] ) {
						return -1;
					}
					return $this->compare_text( $a['category'], $b['category'] );
				}
				return $this->compare_text( $a['name'], $b['name'] );
			}
		);

		return $items;
	}

	/**
	 * Construye la fila de un producto y la añade si pasa el filtro.
	 *
	 * @param array      $items        Filas acumuladas (por referencia).
	 * @param WC_Product $product      Producto o variación.
	 * @param string     $filter       Filtro aplicado.
	 * @param bool       $parent_stock True si es el stock compartido de un variable.
	 * @return void
	 */
	private function maybe_add_row( &$items, $product, $filter, $parent_stock = false ) {
		$row = $this->build_row( $product, $parent_stock );
		if ( $this->passes_filter( $row['stock'], $filter ) ) {
			$items[] = $row;
		}
	}

	/**
	 * Determina si una cantidad de stock pasa el filtro seleccionado.
	 *
	 * @param float  $stock  Existencias.
	 * @param string $filter Filtro aplicado.
	 * @return bool
	 */
	private function passes_filter( $stock, $filter ) {
		switch ( $filter ) {
			case 'in_stock':
				return $stock > 0;
			case 'low_10':
				return $stock > 0 && $stock < 10;
			case 'low_5':
				return $stock > 0 && $stock < 5;
			case 'out_of_stock':
				return $stock <= 0;
			default:
				return true; // 'all'.
		}
	}

	/**
	 * Construye la fila de stock de un producto/variación.
	 *
	 * El valor es existencias × precio de venta actual (el de oferta si la
	 * tiene). Las existencias negativas no restan valor.
	 *
	 * @param WC_Product $product      Producto o variación.
	 * @param bool       $parent_stock True si es el stock compartido de un variable.
	 * @return array
	 */
	private function build_row( $product, $parent_stock = false ) {
		$name = $product->get_name();
		if ( $product->is_type( 'variation' ) ) {
			// Añade los atributos de la variación al nombre.
			$attrs = wc_get_formatted_variation( $product, true, false );
			if ( $attrs ) {
				$name .= ' (' . $attrs . ')';
			}
		}

		$stock     = (float) $product->get_stock_quantity();
		$raw_price = $product->get_price();
		$price     = ( '' === $raw_price || null === $raw_price ) ? null : (float) $raw_price;
		$value     = null === $price ? 0.0 : max( 0, $stock ) * $price;

		$parent_id = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();

		return array(
			'name'         => $name,
			'sku'          => $product->get_sku(),
			'stock'        => $stock,
			'price'        => $price,
			'value'        => $value,
			'category'     => $this->get_category_name( $parent_id ),
			'parent_stock' => $parent_stock,
		);
	}

	/**
	 * Texto usado para los productos sin categoría.
	 *
	 * @return string
	 */
	private static function no_category_label() {
		return __( 'Sin categoría', 'picklist-stock-pdf' );
	}

	/**
	 * Devuelve la categoría con la que se agrupa un producto: la principal
	 * marcada en Rank Math si existe; si no, la primera por orden alfabético.
	 *
	 * @param int $product_id ID del producto (padre en las variaciones).
	 * @return string Nombre de la categoría.
	 */
	private function get_category_name( $product_id ) {
		if ( isset( $this->category_cache[ $product_id ] ) ) {
			return $this->category_cache[ $product_id ];
		}

		$name    = '';
		$primary = (int) get_post_meta( $product_id, self::PRIMARY_CAT_META, true );

		if ( $primary && has_term( $primary, 'product_cat', $product_id ) ) {
			$term = get_term( $primary, 'product_cat' );
			if ( $term && ! is_wp_error( $term ) ) {
				$name = $term->name;
			}
		}

		if ( '' === $name ) {
			$terms = get_the_terms( $product_id, 'product_cat' );
			if ( is_array( $terms ) && ! empty( $terms ) ) {
				$name = $terms[0]->name;
			}
		}

		$name = '' === $name ? self::no_category_label() : html_entity_decode( $name, ENT_QUOTES, 'UTF-8' );

		$this->category_cache[ $product_id ] = $name;

		return $name;
	}

	/**
	 * Agrupa las filas (ya ordenadas) por categoría.
	 *
	 * @param array $items Filas.
	 * @return array<string,array> Categoría => filas.
	 */
	private function group_by_category( $items ) {
		$groups = array();
		foreach ( $items as $item ) {
			$groups[ $item['category'] ][] = $item;
		}
		return $groups;
	}

	/**
	 * Construye el HTML del documento de Reporte de Stock.
	 *
	 * @param array  $items  Filas de stock.
	 * @param string $filter Filtro aplicado.
	 * @return string HTML.
	 */
	private function build_html( $items, $filter = 'all' ) {
		$rows           = '';
		$total_units    = 0;
		$total_value    = 0;
		$has_parent_row = false;

		foreach ( $this->group_by_category( $items ) as $category => $group ) {
			$cat_units = 0;
			$cat_value = 0;

			$rows .= sprintf(
				'<tr class="cat-row"><td colspan="5">%s</td></tr>',
				esc_html( $category )
			);

			foreach ( $group as $item ) {
				$cat_units += max( 0, $item['stock'] );
				$cat_value += $item['value'];

				if ( $item['parent_stock'] ) {
					$has_parent_row = true;
				}

				$rows .= sprintf(
					'<tr%1$s>
						<td class="col-sku">%2$s</td>
						<td>%3$s%4$s</td>
						<td class="col-qty">%5$s</td>
						<td class="col-money">%6$s</td>
						<td class="col-money">%7$s</td>
					</tr>',
					( $item['stock'] <= 0 ) ? ' class="out-of-stock"' : '',
					esc_html( $item['sku'] ? $item['sku'] : '—' ),
					esc_html( $item['name'] ),
					$item['parent_stock'] ? ' <span class="note-mark">*</span>' : '',
					esc_html( $this->format_quantity( $item['stock'] ) ),
					null === $item['price'] ? '—' : esc_html( $this->format_money_plain( $item['price'] ) ),
					esc_html( $this->format_money_plain( $item['value'] ) )
				);
			}

			$rows .= sprintf(
				'<tr class="cat-total">
					<td colspan="2">%1$s</td>
					<td class="col-qty">%2$s</td>
					<td></td>
					<td class="col-money">%3$s</td>
				</tr>',
				/* translators: %s: nombre de la categoría. */
				esc_html( sprintf( __( 'Subtotal %s', 'picklist-stock-pdf' ), $category ) ),
				esc_html( $this->format_quantity( $cat_units ) ),
				esc_html( $this->format_money_plain( $cat_value ) )
			);

			$total_units += $cat_units;
			$total_value += $cat_value;
		}

		$filters      = self::filters();
		$filter_label = isset( $filters[ $filter ] ) ? $filters[ $filter ] : $filters['all'];

		$header = $this->get_header_html(
			__( 'Reporte de Stock', 'picklist-stock-pdf' ),
			esc_html(
				sprintf(
					/* translators: 1: filtro aplicado, 2: número de productos. */
					__( 'Filtro: %1$s | Productos: %2$d', 'picklist-stock-pdf' ),
					$filter_label,
					count( $items )
				)
			)
		);

		$table = sprintf(
			'<table>
				<thead>
					<tr>
						<th class="col-sku">%1$s</th>
						<th>%2$s</th>
						<th class="col-qty">%3$s</th>
						<th class="col-money">%4$s</th>
						<th class="col-money">%5$s</th>
					</tr>
				</thead>
				<tbody>%6$s</tbody>
			</table>',
			esc_html__( 'SKU', 'picklist-stock-pdf' ),
			esc_html__( 'Producto', 'picklist-stock-pdf' ),
			esc_html__( 'Existencias', 'picklist-stock-pdf' ),
			esc_html__( 'Precio', 'picklist-stock-pdf' ),
			esc_html__( 'Valor', 'picklist-stock-pdf' ),
			$rows
		);

		$notes = array(
			esc_html__( 'Valor = existencias × precio de venta actual (el de oferta si lo tiene). Los productos agotados o con stock negativo no suman valor.', 'picklist-stock-pdf' ),
		);
		if ( $has_parent_row ) {
			$notes[] = esc_html__( '* Stock compartido por todas las variaciones del producto; el valor usa el precio más bajo de sus variaciones.', 'picklist-stock-pdf' );
		}

		$summary = sprintf(
			'<div class="summary"><strong>%1$s</strong> %2$d &nbsp;&nbsp; <strong>%3$s</strong> %4$s &nbsp;&nbsp; <strong>%5$s</strong> %6$s<br>%7$s</div>',
			esc_html__( 'Productos:', 'picklist-stock-pdf' ),
			count( $items ),
			esc_html__( 'Unidades en existencia:', 'picklist-stock-pdf' ),
			esc_html( $this->format_quantity( $total_units ) ),
			esc_html__( 'Valor total del inventario:', 'picklist-stock-pdf' ),
			esc_html( $this->format_money_plain( $total_value ) ),
			implode( '<br>', $notes )
		);

		$css = '
			tr.cat-row td { background: #e8eef4 !important; color: #2c3e50; font-weight: bold; font-size: 10.5pt; padding-top: 8px; }
			tr.cat-total td { background: #ffffff !important; color: #2c3e50; font-weight: bold; font-size: 9pt; border-bottom: 1px solid #999; }
			.note-mark { color: #888; }
		';

		return $this->wrap_document( $header . $table . $summary, $css );
	}

	/**
	 * Envía el reporte como CSV (separador ";" y codificación UTF-8 con BOM,
	 * para que Excel en español lo abra correctamente) y termina.
	 *
	 * @param array $items Filas de stock.
	 * @return void
	 */
	private function stream_csv( $items ) {
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		nocache_headers();
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="reporte-stock-' . gmdate( 'Y-m-d-His' ) . '.csv"' );

		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		$this->csv_row(
			$out,
			array(
				__( 'Categoría', 'picklist-stock-pdf' ),
				__( 'SKU', 'picklist-stock-pdf' ),
				__( 'Producto', 'picklist-stock-pdf' ),
				__( 'Existencias', 'picklist-stock-pdf' ),
				__( 'Precio', 'picklist-stock-pdf' ),
				__( 'Valor', 'picklist-stock-pdf' ),
			)
		);

		foreach ( $items as $item ) {
			$this->csv_row(
				$out,
				array(
					$this->csv_text( $item['category'] ),
					$this->csv_text( $item['sku'] ),
					$this->csv_text( $item['name'] . ( $item['parent_stock'] ? ' *' : '' ) ),
					$this->format_quantity( $item['stock'] ),
					null === $item['price'] ? '' : $this->csv_number( $item['price'] ),
					$this->csv_number( $item['value'] ),
				)
			);
		}

		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	/**
	 * Escribe una fila CSV con separador ";".
	 *
	 * @param resource $out    Recurso de salida.
	 * @param array    $fields Campos.
	 * @return void
	 */
	private function csv_row( $out, $fields ) {
		fputcsv( $out, $fields, ';', '"', '' );
	}

	/**
	 * Neutraliza textos que Excel interpretaría como fórmula (=, +, -, @).
	 *
	 * @param string $text Texto.
	 * @return string
	 */
	private function csv_text( $text ) {
		$text = (string) $text;
		if ( '' !== $text && in_array( $text[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
			$text = "'" . $text;
		}
		return $text;
	}

	/**
	 * Número con los decimales y el separador decimal de la tienda, sin
	 * separador de miles (para que Excel lo trate como número).
	 *
	 * @param float $number Número.
	 * @return string
	 */
	private function csv_number( $number ) {
		return number_format( (float) $number, wc_get_price_decimals(), wc_get_price_decimal_separator(), '' );
	}
}
