<?php
/** Snapshot de componentes MiCombo normalizado para documentos. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
class PSPDF_Order_Components {
    public static function for_item( $item, $combo_qty ) {
        if ( ! $item instanceof WC_Order_Item_Product || $combo_qty <= 0 ) { return array(); }
        $rows = apply_filters( 'micombo_order_item_components', null, $item, $combo_qty );
        if ( ! is_array( $rows ) ) {
            $snapshot = $item->get_meta( '_micombo_items', true );
            if ( ! is_array( $snapshot ) || ! $snapshot ) { return array(); }
            $rows = array();
            foreach ( $snapshot as $c ) {
                if ( ! is_array( $c ) || empty( $c['name'] ) || ! isset( $c['qty'] ) ) { continue; }
                $id = ! empty( $c['variation_id'] ) ? absint( $c['variation_id'] ) : absint( isset( $c['id'] ) ? $c['id'] : 0 );
                $product = $id ? wc_get_product( $id ) : false;
                $rows[] = array( 'id' => $id, 'name' => $c['name'], 'sku' => $product ? $product->get_sku() : '', 'variation' => $product && $product->is_type( 'variation' ), 'qty' => (float) $c['qty'] * (float) $combo_qty );
            }
        }
        $out = array();
        foreach ( $rows as $r ) {
            if ( ! is_array( $r ) || empty( $r['name'] ) || empty( $r['qty'] ) || (float) $r['qty'] <= 0 ) { continue; }
            $out[] = array( 'id' => isset( $r['id'] ) ? absint( $r['id'] ) : 0, 'name' => sanitize_text_field( $r['name'] ), 'sku' => isset( $r['sku'] ) ? sanitize_text_field( $r['sku'] ) : '', 'variation' => ! empty( $r['variation'] ), 'qty' => (float) $r['qty'] );
        }
        return $out;
    }
}
