<?php
/**
 * Ajustes del plugin: datos del negocio y logo para los documentos (facturas
 * y albaranes) y configuración de la numeración de facturas.
 *
 * @package PickListStockPDF
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Gestiona el almacenamiento y la pantalla de ajustes.
 */
class PSPDF_Settings {

	/**
	 * Instancia única.
	 *
	 * @var PSPDF_Settings|null
	 */
	private static $instance = null;

	/**
	 * Nombre de la opción en la base de datos.
	 */
	const OPTION = 'pspdf_settings';

	/**
	 * Acción de admin-post para guardar.
	 */
	const ACTION = 'pspdf_save_settings';

	/**
	 * Formatos de imagen admitidos para el logo.
	 */
	const LOGO_MIMES = array( 'image/png', 'image/jpeg' );

	/**
	 * Devuelve la instancia única.
	 *
	 * @return PSPDF_Settings
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor: registra el guardado.
	 */
	private function __construct() {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'save' ) );
	}

	/**
	 * Valores por defecto.
	 *
	 * El próximo número de factura ya no vive aquí: tiene su propia opción
	 * con incremento atómico (ver PSPDF_Invoice_Counter).
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'business_name'      => get_bloginfo( 'name' ),
			'address'            => '',
			'phone'              => '',
			'tax_id'             => '',
			'email'              => get_option( 'admin_email' ),
			'logo_id'            => 0,
			'invoice_prefix'     => 'FAC-',
			'invoice_footer'     => '',
			'show_delivery_conf' => 1,
		);
	}

	/**
	 * Obtiene todos los ajustes o uno concreto.
	 *
	 * @param string|null $key Clave concreta u omitir para todos.
	 * @return mixed
	 */
	public static function get( $key = null ) {
		$saved    = get_option( self::OPTION, array() );
		$settings = wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );

		if ( null === $key ) {
			return $settings;
		}

		return isset( $settings[ $key ] ) ? $settings[ $key ] : '';
	}

	/**
	 * Guarda el formulario de ajustes.
	 *
	 * @return void
	 */
	public function save() {
		if ( ! current_user_can( PSPDF_CAPABILITY ) ) {
			wp_die( esc_html__( 'No tienes permisos para realizar esta acción.', 'picklist-stock-pdf' ) );
		}

		check_admin_referer( self::ACTION );

		// Migra el contador antiguo antes de reescribir los ajustes.
		PSPDF_Invoice_Counter::peek();

		$logo_id = isset( $_POST['logo_id'] ) ? absint( wp_unslash( $_POST['logo_id'] ) ) : 0;
		if ( $logo_id && ! in_array( get_post_mime_type( $logo_id ), self::LOGO_MIMES, true ) ) {
			$logo_id = 0;
		}

		$settings = array(
			'business_name'      => isset( $_POST['business_name'] ) ? sanitize_text_field( wp_unslash( $_POST['business_name'] ) ) : '',
			'address'            => isset( $_POST['address'] ) ? sanitize_textarea_field( wp_unslash( $_POST['address'] ) ) : '',
			'phone'              => isset( $_POST['phone'] ) ? sanitize_text_field( wp_unslash( $_POST['phone'] ) ) : '',
			'tax_id'             => isset( $_POST['tax_id'] ) ? sanitize_text_field( wp_unslash( $_POST['tax_id'] ) ) : '',
			'email'              => isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '',
			'logo_id'            => $logo_id,
			'invoice_prefix'     => isset( $_POST['invoice_prefix'] ) ? sanitize_text_field( wp_unslash( $_POST['invoice_prefix'] ) ) : 'FAC-',
			'invoice_footer'     => isset( $_POST['invoice_footer'] ) ? sanitize_textarea_field( wp_unslash( $_POST['invoice_footer'] ) ) : '',
			'show_delivery_conf' => isset( $_POST['show_delivery_conf'] ) ? 1 : 0,
		);

		if ( '' === $settings['business_name'] ) {
			$settings['business_name'] = get_bloginfo( 'name' );
		}

		update_option( self::OPTION, $settings );

		$redirect = array(
			'page'    => PSPDF_Admin::PAGE,
			'tab'     => 'ajustes',
			'updated' => '1',
		);

		// El contador solo cambia si el usuario editó el campo, y nunca hacia
		// abajo: así guardar los ajustes no puede repetir números de factura.
		if ( isset( $_POST['next_invoice_number'], $_POST['next_invoice_number_orig'] ) ) {
			$requested = max( 1, absint( wp_unslash( $_POST['next_invoice_number'] ) ) );
			$original  = absint( wp_unslash( $_POST['next_invoice_number_orig'] ) );

			if ( $requested !== $original && ! PSPDF_Invoice_Counter::raise_to( $requested ) ) {
				$redirect['invoice_error'] = PSPDF_Invoice_Counter::peek();
			}
		}

		wp_safe_redirect( add_query_arg( $redirect, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Renderiza el formulario de la pestaña de ajustes.
	 *
	 * @return void
	 */
	public static function render_form() {
		$s    = self::get();
		$next = PSPDF_Invoice_Counter::peek();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['updated'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Ajustes guardados.', 'picklist-stock-pdf' ) . '</p></div>';
		}

		if ( isset( $_GET['invoice_error'] ) ) {
			$min = absint( wp_unslash( $_GET['invoice_error'] ) );
			echo '<div class="notice notice-error"><p>' . esc_html(
				sprintf(
					/* translators: 1: número mínimo permitido, 2: último número emitido. */
					__( 'El próximo número de factura no puede ser menor que %1$d (ya hay facturas emitidas hasta el %2$d). El número no se cambió; el resto de ajustes sí se guardó.', 'picklist-stock-pdf' ),
					$min,
					max( 0, $min - 1 )
				)
			) . '</p></div>';
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		echo '<p class="description">' . esc_html__( 'Estos datos aparecen en el encabezado de las facturas y albaranes.', 'picklist-stock-pdf' ) . '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		wp_nonce_field( self::ACTION );

		echo '<table class="form-table" role="presentation">';

		// Logo.
		$logo_id  = (int) $s['logo_id'];
		$logo_url = $logo_id ? wp_get_attachment_image_url( $logo_id, 'medium' ) : '';

		echo '<tr><th scope="row">' . esc_html__( 'Logo', 'picklist-stock-pdf' ) . '</th><td>';
		echo '<div id="pspdf-logo-preview" class="pspdf-logo-preview">';
		if ( $logo_url ) {
			echo '<img src="' . esc_url( $logo_url ) . '" alt="">';
		}
		echo '</div>';
		echo '<input type="hidden" id="pspdf-logo-id" name="logo_id" value="' . esc_attr( $logo_id ) . '">';
		printf(
			'<button type="button" class="button" id="pspdf-logo-select" data-title="%1$s" data-button="%2$s">%3$s</button> ',
			esc_attr__( 'Elegir el logo del negocio', 'picklist-stock-pdf' ),
			esc_attr__( 'Usar este logo', 'picklist-stock-pdf' ),
			esc_html__( 'Elegir logo', 'picklist-stock-pdf' )
		);
		printf(
			'<button type="button" class="button-link button-link-delete" id="pspdf-logo-remove"%1$s>%2$s</button>',
			$logo_id ? '' : ' style="display:none"',
			esc_html__( 'Quitar logo', 'picklist-stock-pdf' )
		);
		echo '<p class="description">' . esc_html__( 'PNG o JPG. Aparece en facturas y albaranes, a la izquierda del nombre del negocio (máximo 170 × 60 px en el documento).', 'picklist-stock-pdf' ) . '</p>';
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="business_name">' . esc_html__( 'Nombre del negocio', 'picklist-stock-pdf' ) . '</label></th>';
		echo '<td><input type="text" class="regular-text" id="business_name" name="business_name" value="' . esc_attr( $s['business_name'] ) . '"></td></tr>';

		echo '<tr><th scope="row"><label for="address">' . esc_html__( 'Dirección', 'picklist-stock-pdf' ) . '</label></th>';
		echo '<td><textarea class="regular-text" id="address" name="address" rows="3">' . esc_textarea( $s['address'] ) . '</textarea></td></tr>';

		echo '<tr><th scope="row"><label for="phone">' . esc_html__( 'Teléfono', 'picklist-stock-pdf' ) . '</label></th>';
		echo '<td><input type="text" class="regular-text" id="phone" name="phone" value="' . esc_attr( $s['phone'] ) . '"></td></tr>';

		echo '<tr><th scope="row"><label for="tax_id">' . esc_html__( 'Identificación fiscal (NIF/CI/RUC)', 'picklist-stock-pdf' ) . '</label></th>';
		echo '<td><input type="text" class="regular-text" id="tax_id" name="tax_id" value="' . esc_attr( $s['tax_id'] ) . '"></td></tr>';

		echo '<tr><th scope="row"><label for="email">' . esc_html__( 'Correo electrónico', 'picklist-stock-pdf' ) . '</label></th>';
		echo '<td><input type="email" class="regular-text" id="email" name="email" value="' . esc_attr( $s['email'] ) . '"></td></tr>';

		echo '<tr><th scope="row"><label for="invoice_prefix">' . esc_html__( 'Prefijo de factura', 'picklist-stock-pdf' ) . '</label></th>';
		echo '<td><input type="text" class="small-text" id="invoice_prefix" name="invoice_prefix" value="' . esc_attr( $s['invoice_prefix'] ) . '"> <span class="description">' . esc_html__( 'Ej.: FAC-0001', 'picklist-stock-pdf' ) . '</span></td></tr>';

		echo '<tr><th scope="row"><label for="next_invoice_number">' . esc_html__( 'Próximo número de factura', 'picklist-stock-pdf' ) . '</label></th>';
		echo '<td><input type="number" min="' . esc_attr( $next ) . '" class="small-text" id="next_invoice_number" name="next_invoice_number" value="' . esc_attr( $next ) . '">';
		echo '<input type="hidden" name="next_invoice_number_orig" value="' . esc_attr( $next ) . '">';
		echo '<p class="description">' . esc_html__( 'Solo afecta a facturas nuevas. No puede ser menor que el número actual, para no repetir facturas.', 'picklist-stock-pdf' ) . '<br>';
		echo esc_html__( 'Las facturas solo se emiten para pedidos pagados (Procesando o Completado).', 'picklist-stock-pdf' ) . '</p></td></tr>';

		echo '<tr><th scope="row"><label for="invoice_footer">' . esc_html__( 'Nota al pie de la factura', 'picklist-stock-pdf' ) . '</label></th>';
		echo '<td><textarea class="large-text" id="invoice_footer" name="invoice_footer" rows="2">' . esc_textarea( $s['invoice_footer'] ) . '</textarea><p class="description">' . esc_html__( 'Texto opcional, por ejemplo condiciones o agradecimiento.', 'picklist-stock-pdf' ) . '</p></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Conformidad de entrega', 'picklist-stock-pdf' ) . '</th>';
		echo '<td><label for="show_delivery_conf"><input type="checkbox" id="show_delivery_conf" name="show_delivery_conf" value="1"' . checked( 1, (int) $s['show_delivery_conf'], false ) . '> ';
		echo esc_html__( 'Incluir en el albarán el bloque de conformidad de entrega (Entregado a, Nº de carnet de identidad, fecha de entrega y firma del cliente).', 'picklist-stock-pdf' );
		echo '</label></td></tr>';

		echo '</table>';

		submit_button( __( 'Guardar ajustes', 'picklist-stock-pdf' ) );
		echo '</form>';
	}
}
