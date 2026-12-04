<?php
/**
 * Interfaz de administración: menú con tres pestañas (Pick List, Reporte de
 * Stock y Ajustes), filtros de pedidos compatibles con HPOS y formularios que
 * disparan la generación de los PDF y el CSV vía admin-post.php.
 *
 * @package PickListStockPDF
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Controla la pantalla de administración del plugin.
 */
class PSPDF_Admin {

	/**
	 * Instancia única.
	 *
	 * @var PSPDF_Admin|null
	 */
	private static $instance = null;

	/**
	 * Slug de la página de administración.
	 */
	const PAGE = 'pspdf-tools';

	/**
	 * Devuelve la instancia única.
	 *
	 * @return PSPDF_Admin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor: registra menú y assets.
	 */
	private function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * Registra la página como submenú de WooCommerce.
	 *
	 * @return void
	 */
	public function register_menu() {
		add_submenu_page(
			'woocommerce',
			__( 'Pick List & Stock PDF', 'picklist-stock-pdf' ),
			__( 'Pick List & Stock', 'picklist-stock-pdf' ),
			PSPDF_CAPABILITY,
			self::PAGE,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Carga los estilos y scripts solo en la página del plugin. En la pestaña
	 * Ajustes carga también la Biblioteca de Medios para elegir el logo.
	 *
	 * @param string $hook Hook actual.
	 * @return void
	 */
	public function enqueue_assets( $hook ) {
		if ( 'woocommerce_page_' . self::PAGE !== $hook ) {
			return;
		}

		$deps = array();
		if ( 'ajustes' === $this->get_active_tab() ) {
			wp_enqueue_media();
			$deps[] = 'media-editor';
		}

		wp_enqueue_style( 'pspdf-admin', PSPDF_URL . 'assets/admin.css', array(), PSPDF_VERSION );
		wp_enqueue_script( 'pspdf-admin', PSPDF_URL . 'assets/admin.js', $deps, PSPDF_VERSION, true );
	}

	/**
	 * Devuelve la pestaña activa (validada).
	 *
	 * @return string picklist | stock | ajustes
	 */
	private function get_active_tab() {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'picklist'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return in_array( $tab, array( 'picklist', 'stock', 'ajustes' ), true ) ? $tab : 'picklist';
	}

	/**
	 * Renderiza la página con sus pestañas.
	 *
	 * @return void
	 */
	public function render_page() {
		if ( ! current_user_can( PSPDF_CAPABILITY ) ) {
			return;
		}

		$active_tab = $this->get_active_tab();

		$base_url = admin_url( 'admin.php?page=' . self::PAGE );

		echo '<div class="wrap pspdf-wrap">';
		echo '<h1>' . esc_html__( 'Pick List & Stock PDF', 'picklist-stock-pdf' ) . '</h1>';

		echo '<h2 class="nav-tab-wrapper">';
		printf(
			'<a href="%1$s" class="nav-tab %2$s">%3$s</a>',
			esc_url( add_query_arg( 'tab', 'picklist', $base_url ) ),
			'picklist' === $active_tab ? 'nav-tab-active' : '',
			esc_html__( 'Pick List', 'picklist-stock-pdf' )
		);
		printf(
			'<a href="%1$s" class="nav-tab %2$s">%3$s</a>',
			esc_url( add_query_arg( 'tab', 'stock', $base_url ) ),
			'stock' === $active_tab ? 'nav-tab-active' : '',
			esc_html__( 'Reporte de Stock', 'picklist-stock-pdf' )
		);
		printf(
			'<a href="%1$s" class="nav-tab %2$s">%3$s</a>',
			esc_url( add_query_arg( 'tab', 'ajustes', $base_url ) ),
			'ajustes' === $active_tab ? 'nav-tab-active' : '',
			esc_html__( 'Ajustes', 'picklist-stock-pdf' )
		);
		echo '</h2>';

		if ( 'stock' === $active_tab ) {
			$this->render_stock_tab();
		} elseif ( 'ajustes' === $active_tab ) {
			PSPDF_Settings::render_form();
		} else {
			$this->render_picklist_tab();
		}

		echo '</div>';
	}

	/**
	 * Renderiza la pestaña Pick List: filtros + listado de pedidos.
	 *
	 * @return void
	 */
	private function render_picklist_tab() {
		// Lee filtros desde GET. La búsqueda no modifica datos, no requiere nonce.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$date_from = isset( $_GET['date_from'] ) ? sanitize_text_field( wp_unslash( $_GET['date_from'] ) ) : '';
		$date_to   = isset( $_GET['date_to'] ) ? sanitize_text_field( wp_unslash( $_GET['date_to'] ) ) : '';
		$filtered  = isset( $_GET['pspdf_filter'] );
		$statuses  = isset( $_GET['statuses'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_GET['statuses'] ) ) : array();
		$paged     = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		// Solo estados válidos. "Procesando" por defecto al entrar; si el
		// usuario filtra sin marcar ninguno, se muestran todos los estados.
		$statuses = array_values( array_intersect( $statuses, array_keys( wc_get_order_statuses() ) ) );
		if ( ! $filtered && empty( $statuses ) ) {
			$statuses = array( 'wc-processing' );
		}

		echo '<p class="description">' . esc_html__( 'Filtra los pedidos, selecciona los que vas a surtir y genera la Pick List consolidada.', 'picklist-stock-pdf' ) . '</p>';

		// Formulario de filtros (GET).
		echo '<form method="get" class="pspdf-filters">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '">';
		echo '<input type="hidden" name="tab" value="picklist">';
		echo '<input type="hidden" name="pspdf_filter" value="1">';

		echo '<div class="pspdf-filter-row">';
		echo '<label>' . esc_html__( 'Desde', 'picklist-stock-pdf' ) . '<br><input type="date" name="date_from" value="' . esc_attr( $date_from ) . '"></label>';
		echo '<label>' . esc_html__( 'Hasta', 'picklist-stock-pdf' ) . '<br><input type="date" name="date_to" value="' . esc_attr( $date_to ) . '"></label>';
		echo '</div>';

		echo '<fieldset class="pspdf-statuses"><legend>' . esc_html__( 'Estados del pedido', 'picklist-stock-pdf' ) . '</legend>';
		foreach ( wc_get_order_statuses() as $status_key => $status_label ) {
			$checked = in_array( $status_key, $statuses, true ) ? ' checked' : '';
			printf(
				'<label class="pspdf-status"><input type="checkbox" name="statuses[]" value="%1$s"%2$s> %3$s</label>',
				esc_attr( $status_key ),
				esc_attr( $checked ),
				esc_html( $status_label )
			);
		}
		echo '<p class="description">' . esc_html__( 'Si no marcas ningún estado se muestran todos.', 'picklist-stock-pdf' ) . '</p>';
		echo '</fieldset>';

		submit_button( __( 'Filtrar pedidos', 'picklist-stock-pdf' ), 'secondary', '', false );
		echo '</form>';

		$result = $this->query_orders( $date_from, $date_to, $statuses, $paged );
		$orders = $result->orders;

		echo '<hr>';

		if ( empty( $orders ) ) {
			echo '<p>' . esc_html__( 'No se encontraron pedidos con los filtros aplicados.', 'picklist-stock-pdf' ) . '</p>';
			return;
		}

		// Resumen y navegación de páginas.
		$total     = (int) $result->total;
		$max_pages = max( 1, (int) $result->max_num_pages );

		echo '<p>';
		printf(
			/* translators: 1: página actual, 2: total de páginas, 3: total de pedidos. */
			esc_html__( 'Página %1$d de %2$d — %3$d pedidos en total con estos filtros.', 'picklist-stock-pdf' ),
			(int) $paged,
			(int) $max_pages,
			(int) $total
		);

		if ( $max_pages > 1 ) {
			$nav_base = add_query_arg(
				array(
					'page'         => self::PAGE,
					'tab'          => 'picklist',
					'pspdf_filter' => $filtered ? '1' : false,
					'date_from'    => $date_from,
					'date_to'      => $date_to,
					'statuses'     => $statuses,
				),
				admin_url( 'admin.php' )
			);
			echo ' ';
			if ( $paged > 1 ) {
				printf(
					'<a class="button" href="%1$s">%2$s</a> ',
					esc_url( add_query_arg( 'paged', $paged - 1, $nav_base ) ),
					esc_html__( '« Anteriores', 'picklist-stock-pdf' )
				);
			}
			if ( $paged < $max_pages ) {
				printf(
					'<a class="button" href="%1$s">%2$s</a>',
					esc_url( add_query_arg( 'paged', $paged + 1, $nav_base ) ),
					esc_html__( 'Siguientes »', 'picklist-stock-pdf' )
				);
			}
		}
		echo '</p>';

		// Formulario de generación (POST a admin-post.php).
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" target="_blank">';
		echo '<input type="hidden" name="action" value="' . esc_attr( PSPDF_PickList::ACTION ) . '">';
		wp_nonce_field( PSPDF_PickList::ACTION );

		echo '<p>';
		submit_button( __( 'Generar Pick List PDF', 'picklist-stock-pdf' ), 'primary', '', false );
		echo ' <span class="description">' . esc_html__( 'Se abrirá en una pestaña nueva.', 'picklist-stock-pdf' ) . '</span>';
		echo '</p>';

		echo '<table class="wp-list-table widefat fixed striped">';
		echo '<thead><tr>';
		echo '<td class="check-column"><input type="checkbox" id="pspdf-select-all"></td>';
		echo '<th>' . esc_html__( 'Pedido', 'picklist-stock-pdf' ) . '</th>';
		echo '<th>' . esc_html__( 'Fecha', 'picklist-stock-pdf' ) . '</th>';
		echo '<th>' . esc_html__( 'Estado', 'picklist-stock-pdf' ) . '</th>';
		echo '<th>' . esc_html__( 'Cliente', 'picklist-stock-pdf' ) . '</th>';
		echo '<th>' . esc_html__( 'Artículos', 'picklist-stock-pdf' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $orders as $order ) {
			// Unidades a surtir: pedidas menos reembolsadas.
			$item_count = 0;
			foreach ( $order->get_items() as $item_id => $item ) {
				$item_count += max( 0, (float) $item->get_quantity() + (float) $order->get_qty_refunded_for_item( $item_id ) );
			}

			$customer = trim( $order->get_formatted_billing_full_name() );
			if ( '' === $customer ) {
				$customer = '—';
			}

			$date = $order->get_date_created();

			echo '<tr>';
			echo '<th scope="row" class="check-column"><input type="checkbox" class="pspdf-order-cb" name="order_ids[]" value="' . esc_attr( $order->get_id() ) . '"></th>';
			echo '<td><strong>#' . esc_html( $order->get_order_number() ) . '</strong></td>';
			echo '<td>' . esc_html( $date ? wc_format_datetime( $date ) : '—' ) . '</td>';
			echo '<td>' . esc_html( wc_get_order_status_name( $order->get_status() ) ) . '</td>';
			echo '<td>' . esc_html( $customer ) . '</td>';
			echo '<td>' . esc_html( wc_format_localized_decimal( $item_count ) ) . '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';

		echo '<p>';
		submit_button( __( 'Generar Pick List PDF', 'picklist-stock-pdf' ), 'primary', '', false );
		echo '</p>';
		echo '</form>';
	}

	/**
	 * Consulta los pedidos con la API de WooCommerce (compatible con HPOS).
	 *
	 * Los límites de fecha se interpretan en la zona horaria configurada en el
	 * sitio (wp_timezone), no en la del servidor, para que el día filtrado
	 * coincida con el día real de la tienda.
	 *
	 * @param string   $date_from Fecha desde (Y-m-d) o vacío.
	 * @param string   $date_to   Fecha hasta (Y-m-d) o vacío.
	 * @param string[] $statuses  Estados (claves wc-...).
	 * @param int      $paged     Página actual (1-indexada).
	 * @return object Resultado con propiedades orders, total, max_num_pages.
	 */
	private function query_orders( $date_from, $date_to, $statuses, $paged = 1 ) {
		$args = array(
			'limit'    => apply_filters( 'pspdf_orders_query_limit', 100 ),
			'paged'    => max( 1, $paged ),
			'paginate' => true,
			'orderby'  => 'date',
			'order'    => 'DESC',
			'type'     => 'shop_order',
			'return'   => 'objects',
		);

		// Sin estados marcados: todos los estados de pedido registrados.
		$args['status'] = ! empty( $statuses ) ? $statuses : array_keys( wc_get_order_statuses() );

		$tz      = wp_timezone();
		$from_ts = false;
		$to_ts   = false;

		if ( $date_from ) {
			$from = date_create_immutable( $date_from . ' 00:00:00', $tz );
			if ( $from ) {
				$from_ts = $from->getTimestamp();
			}
		}
		if ( $date_to ) {
			$to = date_create_immutable( $date_to . ' 23:59:59', $tz );
			if ( $to ) {
				$to_ts = $to->getTimestamp();
			}
		}

		if ( $from_ts && $to_ts ) {
			$args['date_created'] = $from_ts . '...' . $to_ts;
		} elseif ( $from_ts ) {
			$args['date_created'] = '>=' . $from_ts;
		} elseif ( $to_ts ) {
			$args['date_created'] = '<=' . $to_ts;
		}

		$result = wc_get_orders( $args );

		if ( is_object( $result ) && isset( $result->orders ) ) {
			return $result;
		}

		// Respaldo por si 'paginate' no fuese respetado.
		return (object) array(
			'orders'        => is_array( $result ) ? $result : array(),
			'total'         => is_array( $result ) ? count( $result ) : 0,
			'max_num_pages' => 1,
		);
	}

	/**
	 * Renderiza la pestaña del Reporte de Stock.
	 *
	 * @return void
	 */
	private function render_stock_tab() {
		echo '<p class="description">' . esc_html__( 'Genera el inventario actual agrupado por categoría, con existencias, precio de venta y valor (existencias × precio). Incluye únicamente los productos y variaciones que tienen la gestión de stock activada.', 'picklist-stock-pdf' ) . '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" target="_blank">';
		echo '<input type="hidden" name="action" value="' . esc_attr( PSPDF_Stock::ACTION ) . '">';
		wp_nonce_field( PSPDF_Stock::ACTION );

		echo '<p><label for="pspdf-stock-filter"><strong>' . esc_html__( 'Mostrar:', 'picklist-stock-pdf' ) . '</strong></label> ';
		echo '<select name="stock_filter" id="pspdf-stock-filter">';
		$options = PSPDF_Stock::filters();

		// Recuerda el último filtro usado por este usuario.
		$saved = get_user_meta( get_current_user_id(), PSPDF_Stock::USER_META, true );
		if ( ! isset( $options[ $saved ] ) ) {
			$saved = 'all';
		}

		foreach ( $options as $value => $label ) {
			printf(
				'<option value="%1$s"%2$s>%3$s</option>',
				esc_attr( $value ),
				selected( $saved, $value, false ),
				esc_html( $label )
			);
		}
		echo '</select></p>';

		echo '<p class="pspdf-stock-actions">';
		printf(
			'<button type="submit" name="pspdf_output" value="pdf" class="button button-primary">%s</button> ',
			esc_html__( 'Generar Reporte de Stock PDF', 'picklist-stock-pdf' )
		);
		printf(
			'<button type="submit" name="pspdf_output" value="csv" class="button">%s</button> ',
			esc_html__( 'Exportar CSV', 'picklist-stock-pdf' )
		);
		echo '<span class="description">' . esc_html__( 'El PDF se abre en una pestaña nueva; el CSV se descarga listo para Excel.', 'picklist-stock-pdf' ) . '</span>';
		echo '</p>';
		echo '</form>';
	}
}
