<?php
/**
 * Integración con la lista de Pedidos de WooCommerce: botones de descarga por
 * pedido y acciones masivas para generar un único PDF con varias facturas o
 * albaranes. Compatible con la pantalla HPOS (wc-orders) y con la clásica
 * (edit-shop_order).
 *
 * @package PickListStockPDF
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registra las acciones en la lista de pedidos.
 */
class PSPDF_Orders_UI {

	/**
	 * Instancia única.
	 *
	 * @var PSPDF_Orders_UI|null
	 */
	private static $instance = null;

	/**
	 * Acción de admin-post para las descargas individuales.
	 */
	const ACTION = 'pspdf_download_doc';

	/**
	 * Devuelve la instancia única.
	 *
	 * @return PSPDF_Orders_UI
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor: registra botones, acciones masivas y el endpoint.
	 */
	private function __construct() {
		// Botones en la columna de acciones del listado de pedidos.
		add_filter( 'woocommerce_admin_order_actions', array( $this, 'row_actions' ), 20, 2 );

		// Acciones masivas: pantalla HPOS y pantalla clásica.
		add_filter( 'bulk_actions-woocommerce_page_wc-orders', array( $this, 'register_bulk' ) );
		add_filter( 'handle_bulk_actions-woocommerce_page_wc-orders', array( $this, 'handle_bulk' ), 10, 3 );
		add_filter( 'bulk_actions-edit-shop_order', array( $this, 'register_bulk' ) );
		add_filter( 'handle_bulk_actions-edit-shop_order', array( $this, 'handle_bulk' ), 10, 3 );

		// Endpoint de descarga individual.
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_download' ) );

		// Iconos de los botones.
		add_action( 'admin_head', array( $this, 'buttons_css' ) );
	}

	/**
	 * Añade los botones "Factura" y "Albarán" a cada fila del listado.
	 *
	 * @param array    $actions Acciones actuales.
	 * @param WC_Order $order   Pedido de la fila.
	 * @return array Acciones.
	 */
	public function row_actions( $actions, $order ) {
		if ( ! current_user_can( PSPDF_CAPABILITY ) || ! $order instanceof WC_Order ) {
			return $actions;
		}

		$base = admin_url( 'admin-post.php?action=' . self::ACTION . '&order_ids[]=' . $order->get_id() );

		// La factura solo aparece en pedidos pagados o ya facturados.
		if ( PSPDF_Invoice::instance()->can_invoice( $order ) ) {
			$actions['pspdf_invoice'] = array(
				'url'    => wp_nonce_url( $base . '&doc=invoice', self::ACTION ),
				'name'   => __( 'Factura PDF', 'picklist-stock-pdf' ),
				'action' => 'pspdf-invoice',
			);
		}

		$actions['pspdf_albaran'] = array(
			'url'    => wp_nonce_url( $base . '&doc=albaran', self::ACTION ),
			'name'   => __( 'Albarán PDF', 'picklist-stock-pdf' ),
			'action' => 'pspdf-albaran',
		);

		return $actions;
	}

	/**
	 * Registra las acciones masivas.
	 *
	 * @param array $actions Acciones masivas actuales.
	 * @return array
	 */
	public function register_bulk( $actions ) {
		if ( current_user_can( PSPDF_CAPABILITY ) ) {
			$actions['pspdf_invoices']  = __( 'Descargar facturas (PDF)', 'picklist-stock-pdf' );
			$actions['pspdf_albaranes'] = __( 'Descargar albaranes (PDF)', 'picklist-stock-pdf' );
		}
		return $actions;
	}

	/**
	 * Maneja las acciones masivas: genera y envía el PDF combinado.
	 *
	 * La respuesta es el propio PDF (Content-Disposition: attachment), por lo
	 * que el navegador descarga el archivo y permanece en el listado. En las
	 * facturas, los pedidos no pagados de la selección se omiten.
	 *
	 * @param string $redirect_to URL de redirección por defecto.
	 * @param string $action      Acción elegida.
	 * @param int[]  $ids         IDs de pedidos seleccionados.
	 * @return string URL de redirección (si la acción no es nuestra).
	 */
	public function handle_bulk( $redirect_to, $action, $ids ) {
		if ( 'pspdf_invoices' !== $action && 'pspdf_albaranes' !== $action ) {
			return $redirect_to;
		}

		if ( ! current_user_can( PSPDF_CAPABILITY ) ) {
			wp_die( esc_html__( 'No tienes permisos para realizar esta acción.', 'picklist-stock-pdf' ) );
		}

		$ids = array_map( 'absint', (array) $ids );

		if ( empty( $ids ) ) {
			return $redirect_to;
		}

		if ( 'pspdf_invoices' === $action ) {
			PSPDF_Invoice::instance()->stream_orders( $ids ); // Hace exit.
		}

		PSPDF_Albaran::instance()->stream_orders( $ids ); // Hace exit.

		return $redirect_to; // Inalcanzable; por completitud.
	}

	/**
	 * Maneja la descarga individual desde los botones de fila.
	 *
	 * @return void
	 */
	public function handle_download() {
		if ( ! current_user_can( PSPDF_CAPABILITY ) ) {
			wp_die( esc_html__( 'No tienes permisos para realizar esta acción.', 'picklist-stock-pdf' ) );
		}

		check_admin_referer( self::ACTION );

		$doc = isset( $_GET['doc'] ) ? sanitize_key( wp_unslash( $_GET['doc'] ) ) : '';
		$ids = isset( $_GET['order_ids'] ) ? array_map( 'absint', (array) wp_unslash( $_GET['order_ids'] ) ) : array();
		$ids = array_values( array_filter( $ids ) );

		if ( empty( $ids ) ) {
			wp_die( esc_html__( 'No se indicó ningún pedido.', 'picklist-stock-pdf' ), '', array( 'back_link' => true ) );
		}

		if ( 'albaran' === $doc ) {
			PSPDF_Albaran::instance()->stream_orders( $ids );
		}

		PSPDF_Invoice::instance()->stream_orders( $ids );
	}

	/**
	 * Iconos para los botones del listado (solo en pantallas de pedidos).
	 *
	 * @return void
	 */
	public function buttons_css() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen || ! in_array( $screen->id, array( 'woocommerce_page_wc-orders', 'edit-shop_order' ), true ) ) {
			return;
		}

		echo '<style>
			.wc-action-button-pspdf-invoice::after { font-family: dashicons !important; content: "\f491" !important; }
			.wc-action-button-pspdf-albaran::after { font-family: dashicons !important; content: "\f481" !important; }
		</style>';
	}
}
