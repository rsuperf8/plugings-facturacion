<?php
/**
 * Al desinstalar se borran los ajustes, el registro y las tareas programadas.
 * Se conservan los vínculos de productos, clientes y pedidos (metas PERSEOID, etc.),
 * para no perder el historial ni duplicar nada si se vuelve a instalar.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

foreach ( array( 'psync_settings', 'psync_log', 'psync_estado', 'psync_programacion' ) as $opcion ) {
	delete_option( $opcion );
}
delete_transient( 'psync_tarifas' );
delete_transient( 'psync_revision_programacion' );
delete_transient( 'psync_formas_pago' );

global $wpdb;
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'psync\_lock\_%' OR option_name LIKE '\_transient\_psync\_%' OR option_name LIKE '\_transient\_timeout\_psync\_%'" ); // phpcs:ignore

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	foreach ( array( 'psync_cron_catalogo', 'psync_cron_stock', 'psync_cron_pedidos', 'psync_cron_clientes', 'psync_cron_facturas', 'psync_run', 'psync_imagenes_producto', 'psync_enviar_pedido', 'psync_exportar_cliente', 'psync_facturar', 'psync_autorizar_factura', 'psync_reservar', 'psync_liberar_reserva' ) as $hook ) {
		as_unschedule_all_actions( $hook );
	}
}
