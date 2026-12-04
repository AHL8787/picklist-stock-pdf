=== Pick List & Stock PDF ===
Contributors: tunombre
Tags: woocommerce, pick list, stock, inventario, pdf, almacen, hpos
Requires at least: 6.0
Tested up to: 6.8
Requires PHP: 7.4
WC requires at least: 7.0
WC tested up to: 10.9
Stable tag: 1.3.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Genera en PDF (tamaño carta) una Pick List consolidada de varios pedidos y un Reporte de Stock del inventario. Compatible con HPOS y bloques.

== Descripción ==

Este plugin añade un menú propio en el panel de WooCommerce con dos herramientas:

1. **Pick List (Lista de surtido):** filtra los pedidos por rango de fechas y
   estado, selecciona los que vas a preparar y genera un PDF que consolida y
   **suma las cantidades de cada producto/variación** a través de todos los
   pedidos seleccionados. Por ejemplo, si un pedido tiene 2 unidades de "Arroz
   Blanco" y otro tiene 3, el documento muestra "Arroz Blanco — 5". Cada
   variación se contabiliza como una línea independiente. Junto a la cantidad
   a surtir muestra la columna "Quedan" con las existencias actuales de cada
   producto (en rojo si están en cero o negativo). Incluye una casilla por
   fila para que el personal del almacén marque lo que va sacando.

2. **Reporte de Stock:** genera el inventario actual en PDF o en CSV (listo
   para Excel), agrupado por categoría (la principal de Rank Math si está
   marcada), con existencias, precio de venta y valor (existencias × precio),
   subtotales por categoría y valor total. Filtros: todos, en existencias,
   stock bajo (menos de 10 o menos de 5) y sin existencias. Incluye únicamente
   los productos y variaciones que tienen la gestión de stock activada.

3. **Facturas PDF:** cada pedido puede facturarse con numeración propia
   secuencial (prefijo y número inicial configurables) mostrando también el
   número del pedido. Solo se emiten para pedidos pagados (Procesando o
   Completado); el estado se puede ampliar con el filtro
   `pspdf_invoice_statuses`. La factura se adjunta automáticamente al correo de
   "pedido en proceso" que recibe el cliente. Desde la lista de Pedidos se
   descargan de una en una (botón en cada fila) o en lote: al seleccionar
   varios pedidos y elegir "Descargar facturas (PDF)" se genera un único PDF
   con todas.

4. **Albaranes de entrega:** documento sin precios con los datos de envío
   (quien recibe; nunca los de facturación) y las cantidades a entregar (descontando reembolsos). Al final
   incluye un bloque de conformidad para completar en la entrega: número de
   carnet de identidad, fecha de entrega y firma del cliente. Igual que las
   facturas: descarga individual o combinada desde la lista de Pedidos.

Los datos del negocio que encabezan facturas y albaranes (logo, nombre,
dirección, teléfono, identificación fiscal, correo y nota al pie) se
configuran en la pestaña Ajustes.

Ambos documentos se generan en tamaño carta, con un encabezado que muestra el
nombre de la tienda y la fecha/hora de generación.

= Compatibilidad =

* **HPOS** (almacenamiento de pedidos de alto rendimiento / custom_order_tables):
  declarado como compatible. Toda la lectura de pedidos usa la API de
  WooCommerce (wc_get_orders / wc_get_order), nunca consultas directas a la
  base de datos.
* **Tecnología de bloques** (cart_checkout_blocks): declarado como compatible.

= Librería de PDF =

El plugin incluye **Dompdf** y sus dependencias empaquetadas, junto con un
autoloader propio. No necesitas Composer ni instalar nada adicional: solo
subir el plugin y activarlo. Las fuentes DejaVu incluidas garantizan que los
acentos y la "ñ" se rendericen correctamente.

== Instalación ==

1. Sube la carpeta `picklist-stock-pdf` al directorio `/wp-content/plugins/`,
   o instala el archivo ZIP desde Plugins > Añadir nuevo > Subir plugin.
2. Activa el plugin desde el menú "Plugins" de WordPress.
3. Ve a **WooCommerce > Pick List & Stock**.

Requiere que el directorio `wp-content/uploads` sea escribible (lo habitual en
cualquier instalación de WordPress), donde se crea una carpeta temporal
protegida para el render del PDF.

== Preguntas frecuentes ==

= ¿Necesito Composer? =
No. La librería de PDF viene empaquetada dentro del plugin.

= ¿Funciona con HPOS activado? =
Sí. El plugin declara compatibilidad con HPOS y lee los pedidos exclusivamente
a través de la API de WooCommerce.

= ¿Qué pasa con las facturas si desinstalo el plugin? =
Se conservan el número y la fecha de cada factura (guardados en el pedido) y
el contador de facturas, para que una reinstalación continúe la numeración.

= ¿Puedo cambiar el límite de pedidos que se listan? =
Sí, con el filtro `pspdf_orders_query_limit` (por defecto 100 por página).

== Registro de cambios ==

= 1.3.1 =
* Nuevo: incluye componentes de snapshots MiCombo en picklist consolidada, facturas y albaranes; cantidades multiplicadas por combos netos entregados, atributos de variación y SKU. Sin snapshot no infiere composición. La picklist reemplaza combo por componentes para no duplicar surtido; invoice conserva una sola línea de precio del combo.
* API de integración con MiCombo por filtro estructurado; acceso a pedido/item mediante WooCommerce, compatible con HPOS.

= 1.3.0 =
* Nuevo: la Pick List muestra la columna "Quedan" (existencias actuales) junto a la cantidad, y ya no muestra el SKU.
* Nuevo: Reporte de Stock agrupado por categoría, con precio, valor del inventario, subtotales y filtros de stock bajo (menos de 10 y menos de 5).
* Nuevo: exportación del Reporte de Stock a CSV (separador ";" y UTF-8 para Excel).
* Nuevo: logo del negocio (PNG o JPG) en facturas y albaranes, elegido desde la Biblioteca de Medios.
* Corregido: la numeración de facturas ya no se puede repetir ni retroceder (contador atómico y bloqueo; guardar Ajustes ya no sobrescribe el contador).
* Corregido: solo se emiten facturas para pedidos pagados (Procesando o Completado).
* Corregido: la fecha de emisión de la factura se guarda y no cambia al regenerarla.
* Corregido: las líneas de la factura muestran el importe antes de descuento, y los cargos adicionales aparecen en los totales, para que todo cuadre con el TOTAL.
* Corregido: el albarán usa únicamente la dirección de envío y avisa si falta.
* Corregido: el Reporte de Stock ya no repite el stock del producto padre en cada variación.
* Corregido: la Pick List ya no mezcla bajo un mismo nombre productos eliminados distintos.
* Corregido: los PDF adjuntos a correos tienen nombre aleatorio y se borran a las 24 horas; .htaccess compatible con Apache 2.2/2.4 y LiteSpeed.
* Corregido: los errores de generación del PDF muestran un mensaje claro en lugar de un error fatal.
* Mejora: la nota "Incluido en Pick List" se añade una sola vez por pedido; la columna Artículos descuenta reembolsos; se puede filtrar por todos los estados.
* Mejora: la Pick List y el Reporte de Stock usan el "Nombre del negocio" de Ajustes; ordenación sin distinguir acentos; números de página centrados.
* Mantenimiento: JavaScript del PDF desactivado; desinstalación completa (carpetas, ajustes y preferencias).

= 1.2.3 =
* Nuevo: casilla en Ajustes para incluir u ocultar el bloque de Conformidad de entrega en los albaranes (activado por defecto).

= 1.2.2 =
* Nuevo: el bloque de Conformidad de entrega del albarán incluye una primera línea "Entregado a:" para anotar a quién se entrega el pedido.

= 1.2.1 =
* Corregido: el albarán mostraba también el teléfono de facturación (quien envía). Ahora muestra únicamente el teléfono de envío (quien recibe) y evita duplicarlo si la dirección ya lo incluye.

= 1.2.0 =
* Nuevo: Facturas PDF con numeración propia secuencial (prefijo y número inicial configurables) que muestran también el número del pedido, precios, descuentos, envío, impuestos, reembolsos y método de pago.
* Nuevo: la factura se adjunta automáticamente al correo de "pedido en proceso" del cliente (ampliable a otros correos con el filtro pspdf_invoice_email_ids).
* Nuevo: Albaranes de entrega sin precios, con los datos del destinatario, cantidades (descontando reembolsos), nota del cliente y bloque de conformidad para completar en la entrega: Nº de carnet de identidad, fecha de entrega y firma del cliente.
* Nuevo: botones "Factura PDF" y "Albarán PDF" en cada fila de la lista de Pedidos, y acciones masivas que generan un único PDF combinado (una factura o albarán por página). Compatible con la pantalla HPOS y la clásica.
* Nuevo: pestaña Ajustes con los datos del negocio (nombre, dirección, teléfono, identificación fiscal, correo), prefijo y próximo número de factura, y nota al pie.

= 1.1.0 =
* Dompdf actualizado a la serie 3.x (3.1.6), la única con soporte activo de seguridad.
* Corregido: el filtro de fechas de la Pick List ahora usa la zona horaria de la tienda (antes usaba la del servidor, desplazando pedidos al día equivocado).
* Corregido: la Pick List descuenta las cantidades reembolsadas; las líneas totalmente reembolsadas ya no se surten.
* Nuevo: números de página ("Página X de Y") al pie de ambos documentos.
* Nuevo: al generar una Pick List se agrega una nota interna a cada pedido incluido, para evitar surtirlo dos veces.
* Nuevo: paginación y conteo total en el listado de pedidos del admin.
* Nuevo: el Reporte de Stock recuerda el último filtro elegido por cada usuario.
* Robustez: limpieza completa de buffers de salida anidados antes de enviar el PDF.
* Mantenimiento: carga del text domain, limpieza de código sin uso y compatibilidad probada con WooCommerce 10.9.

= 1.0.0 =
* Versión inicial: Pick List consolidada y Reporte de Stock en PDF tamaño carta.
* Compatibilidad declarada con HPOS y bloques de WooCommerce.
* Dompdf empaquetado (sin necesidad de Composer).
