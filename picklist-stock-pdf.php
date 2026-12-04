<?php
/**
 * Plugin Name:       Pick List & Stock PDF
 * Plugin URI:        https://example.com/picklist-stock-pdf
 * Description:       Genera en PDF tamaño carta una Pick List consolidada (suma las cantidades de cada producto en los pedidos seleccionados) y un Reporte de Stock del inventario, además de facturas y albaranes. 100% compatible con HPOS y la tecnología de bloques de WooCommerce.
 * Version:           1.3.1
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Tu Nombre
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       picklist-stock-pdf
 * Domain Path:       /languages
 * WC requires at least: 7.0
 * WC tested up to:   10.9
 *
 * @package PickListStockPDF
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PSPDF_VERSION', '1.3.1' );
define( 'PSPDF_FILE', __FILE__ );
define( 'PSPDF_DIR', plugin_dir_path( __FILE__ ) );
define( 'PSPDF_URL', plugin_dir_url( __FILE__ ) );
define( 'PSPDF_CAPABILITY', 'manage_woocommerce' );

/**
 * Declara compatibilidad con las funciones de alto rendimiento de WooCommerce.
 *
 * - custom_order_tables: HPOS (almacenamiento de pedidos de alto rendimiento).
 * - cart_checkout_blocks: tecnología de bloques de carrito y pago.
 *
 * Debe ejecutarse en 'before_woocommerce_init'.
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', PSPDF_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', PSPDF_FILE, true );
		}
	}
);

/**
 * Arranca el plugin una vez que los plugins están cargados, comprobando
 * que WooCommerce esté activo.
 */
add_action(
	'plugins_loaded',
	function () {
		load_plugin_textdomain( 'picklist-stock-pdf', false, dirname( plugin_basename( PSPDF_FILE ) ) . '/languages' );

		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				function () {
					echo '<div class="notice notice-error"><p>';
					echo esc_html__( 'Pick List & Stock PDF requiere que WooCommerce esté instalado y activo.', 'picklist-stock-pdf' );
					echo '</p></div>';
				}
			);
			return;
		}

		require_once PSPDF_DIR . 'includes/class-pspdf-pdf-base.php';
		require_once PSPDF_DIR . 'includes/class-pspdf-order-components.php';
		require_once PSPDF_DIR . 'includes/class-pspdf-settings.php';
		require_once PSPDF_DIR . 'includes/class-pspdf-picklist.php';
		require_once PSPDF_DIR . 'includes/class-pspdf-stock.php';
		require_once PSPDF_DIR . 'includes/class-pspdf-invoice-counter.php';
		require_once PSPDF_DIR . 'includes/class-pspdf-invoice.php';
		require_once PSPDF_DIR . 'includes/class-pspdf-albaran.php';
		require_once PSPDF_DIR . 'includes/class-pspdf-orders-ui.php';
		require_once PSPDF_DIR . 'includes/class-pspdf-admin.php';

		PSPDF_Settings::instance();
		PSPDF_Admin::instance();
		PSPDF_PickList::instance();
		PSPDF_Stock::instance();
		PSPDF_Invoice::instance();
		PSPDF_Albaran::instance();
		PSPDF_Orders_UI::instance();
	}
);

/**
 * En la activación crea las carpetas que necesita el plugin dentro de
 * uploads (temporal de Dompdf y documentos para correos) y las protege
 * frente a accesos directos.
 */
register_activation_hook(
	__FILE__,
	function () {
		require_once PSPDF_DIR . 'includes/class-pspdf-pdf-base.php';

		PSPDF_PDF_Base::prepare_dir( 'pspdf-tmp' );
		PSPDF_PDF_Base::prepare_dir( 'pspdf-docs' );
	}
);
