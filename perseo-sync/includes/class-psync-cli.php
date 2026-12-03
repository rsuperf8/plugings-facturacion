<?php
/**
 * Comandos WP-CLI: útiles para probar y para ejecutar sincronizaciones desde un cron del servidor.
 *
 *   wp perseo probar
 *   wp perseo sync productos [--forzar]
 *   wp perseo sync stock
 *   wp perseo pedido 1234
 *   wp perseo imagenes 567
 *   wp perseo facturar 1234
 *   wp perseo autorizar 1234
 *   wp perseo reservas
 *   wp perseo estado
 */

defined( 'ABSPATH' ) || exit;

class Psync_CLI {

	public static function registrar() {
		WP_CLI::add_command( 'perseo', __CLASS__ );
	}

	/**
	 * Prueba la conexión con Perseo.
	 */
	public function probar() {
		$r = ( new Psync_Api() )->probar();
		$r['ok'] ? WP_CLI::success( $r['mensaje'] ) : WP_CLI::error( $r['mensaje'] );
	}

	/**
	 * Ejecuta un proceso ahora.
	 *
	 * ## OPTIONS
	 *
	 * <proceso>
	 * : impuestos | categorias | productos | stock | clientes | pedidos | facturas
	 *
	 * [--forzar]
	 * : (productos) Actualiza todos aunque no hayan cambiado.
	 */
	public function sync( $args, $assoc ) {
		$r = Psync_Plugin::ejecutar( $args[0], array( 'forzar' => ! empty( $assoc['forzar'] ) ) );
		$r['ok'] ? WP_CLI::success( $r['mensaje'] ) : WP_CLI::error( $r['mensaje'] );
	}

	/**
	 * Envía un pedido a Perseo.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : ID del pedido.
	 */
	public function pedido( $args ) {
		$pedido = wc_get_order( (int) $args[0] );
		if ( ! $pedido ) {
			WP_CLI::error( 'Pedido no encontrado.' );
		}
		$r = Psync_Sync_Pedidos::enviar( $pedido, true );
		Psync_Logger::guardar();
		$r['ok'] ? WP_CLI::success( $r['mensaje'] ) : WP_CLI::error( $r['mensaje'] );
	}

	/**
	 * Sincroniza las imágenes de un producto.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : ID del producto en WooCommerce.
	 */
	public function imagenes( $args ) {
		$producto = wc_get_product( (int) $args[0] );
		$pid      = $producto ? Psync_Sync_Productos::perseo_id_de( $producto ) : '';
		if ( '' === $pid ) {
			WP_CLI::error( 'Producto no encontrado o sin vínculo con Perseo.' );
		}
		WP_CLI::success( Psync_Sync_Imagenes::sincronizar( $producto->get_id(), $pid, true ) );
	}

	/**
	 * Emite en Perseo la factura de un pedido.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : ID del pedido.
	 */
	public function facturar( $args ) {
		$pedido = wc_get_order( (int) $args[0] );
		if ( ! $pedido ) {
			WP_CLI::error( 'Pedido no encontrado.' );
		}
		$r = Psync_Sync_Facturas::facturar( $pedido, true );
		Psync_Logger::guardar();
		$r['ok'] ? WP_CLI::success( $r['mensaje'] ) : WP_CLI::error( $r['mensaje'] );
	}

	/**
	 * Autoriza en el SRI la factura de un pedido.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : ID del pedido.
	 */
	public function autorizar( $args ) {
		$pedido = wc_get_order( (int) $args[0] );
		if ( ! $pedido ) {
			WP_CLI::error( 'Pedido no encontrado.' );
		}
		$r = Psync_Sync_Facturas::autorizar( $pedido );
		Psync_Logger::guardar();
		$r['ok'] ? WP_CLI::success( $r['mensaje'] ) : WP_CLI::warning( $r['mensaje'] );
	}

	/**
	 * Lista las unidades reservadas por pedidos web sin facturar.
	 */
	public function reservas() {
		$filas = array();
		foreach ( Psync_Reservas::detalle() as $id => $d ) {
			$p       = wc_get_product( $id );
			$filas[] = array(
				'producto' => $p ? $p->get_name() : '#' . $id,
				'id'       => $id,
				'reservadas' => wc_stock_amount( $d['unidades'] ),
				'pedidos'  => implode( ', ', array_keys( $d['pedidos'] ) ),
				'stock_web' => $p ? $p->get_stock_quantity() : '',
			);
		}
		WP_CLI\Utils\format_items( 'table', $filas, array( 'producto', 'id', 'reservadas', 'stock_web', 'pedidos' ) );
	}

	/**
	 * Muestra el resultado de la última ejecución de cada proceso.
	 */
	public function estado() {
		$filas = array();
		foreach ( Psync_Plugin::estado() as $k => $e ) {
			$filas[] = array(
				'proceso' => $k,
				'inicio'  => $e['inicio'] ? wp_date( 'Y-m-d H:i:s', $e['inicio'] ) : '',
				'ok'      => null === $e['ok'] ? '…' : ( $e['ok'] ? 'sí' : 'no' ),
				'mensaje' => $e['mensaje'],
			);
		}
		WP_CLI\Utils\format_items( 'table', $filas, array( 'proceso', 'inicio', 'ok', 'mensaje' ) );
	}
}
