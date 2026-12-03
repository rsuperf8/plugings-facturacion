<?php
/**
 * Reservas web: unidades vendidas en la tienda online que Perseo todavía no descontó.
 *
 * Perseo solo descuenta existencias al facturar, y su API no permite reservar ni
 * mover stock entre bodegas. Entonces:
 *   stock web = existencias en Perseo − unidades de pedidos web aún sin facturar
 * Así la tienda online nunca vuelve a ofrecer una unidad que ya vendió, aunque Perseo
 * la siga mostrando disponible. Al facturar (o marcar como facturado) la reserva se libera,
 * porque desde ese momento Perseo ya la descontó.
 *
 * Una unidad está reservada si:
 *  - WooCommerce la descontó del stock al hacerse el pedido (meta _reduced_stock de la línea),
 *  - el pedido está En espera, Procesando o Completado y no tiene factura en Perseo,
 *  - no se envió como pedido a Perseo cuando la opción indica que en tu Perseo los pedidos ya
 *    descuentan la disponibilidad,
 *  - y es de los últimos N días (para que pedidos viejos facturados a mano no reserven siempre).
 */

defined( 'ABSPATH' ) || exit;

class Psync_Reservas {

	private static $cache = null;

	public static function activo() {
		return Psync_Settings::activo( 'descontar_pendientes' );
	}

	public static function limpiar_cache() {
		self::$cache = null;
	}

	/** ¿Este pedido mantiene reservadas sus unidades? */
	public static function reserva( WC_Order $pedido ) {
		if ( ! in_array( $pedido->get_status(), array( 'on-hold', 'processing', 'completed' ), true ) ) {
			return false;
		}
		if ( Psync_Sync_Facturas::facturada( $pedido ) ) {
			return false;
		}
		if ( Psync_Catalogos::no_facturar( $pedido ) ) {
			return false;
		}
		if ( Psync_Settings::activo( 'pedidos_reservan_perseo' ) && Psync_Sync_Pedidos::ya_enviado( $pedido ) ) {
			return false;
		}
		// Sin facturación desde el plugin, «Completado» se toma como facturado en Perseo.
		if ( ! Psync_Sync_Facturas::activo() && 'completed' === $pedido->get_status() ) {
			return false;
		}
		// Reservado en Perseo con transferencia: si la web lee el stock del almacén de la tienda,
		// esas unidades ya salieron de ahí y no hay que restarlas otra vez.
		if ( Psync_Reservas_Perseo::reservado( $pedido ) ) {
			$almacenes = Psync_Reservas_Perseo::almacenes_stock();
			if ( $almacenes && ! in_array( (int) Psync_Settings::get( 'reserva_almacen_destino' ), $almacenes, true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Detalle de reservas: producto => ['unidades' => n, 'pedidos' => [order_id => n]].
	 */
	public static function detalle() {
		if ( null !== self::$cache ) {
			return self::$cache;
		}
		self::$cache = array();
		$dias        = max( 1, (int) Psync_Settings::get( 'reserva_dias' ) );
		$pedidos     = wc_get_orders(
			array(
				'status'       => array( 'on-hold', 'processing', 'completed' ),
				'type'         => 'shop_order',
				'limit'        => -1,
				'date_created' => '>' . ( time() - $dias * DAY_IN_SECONDS ),
			)
		);
		foreach ( $pedidos as $pedido ) {
			if ( ! self::reserva( $pedido ) ) {
				continue;
			}
			foreach ( $pedido->get_items( 'line_item' ) as $item_id => $item ) {
				$reducido = (float) $item->get_meta( '_reduced_stock', true );
				if ( $reducido <= 0 ) {
					continue; // WooCommerce no descontó stock para esta línea.
				}
				$vigente = (float) $item->get_quantity() + (float) $pedido->get_qty_refunded_for_item( $item_id );
				$q       = min( $reducido, $vigente );
				if ( $q <= 0 ) {
					continue;
				}
				$id = $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id();
				if ( ! isset( self::$cache[ $id ] ) ) {
					self::$cache[ $id ] = array(
						'unidades' => 0,
						'pedidos'  => array(),
					);
				}
				self::$cache[ $id ]['unidades']                     += $q;
				self::$cache[ $id ]['pedidos'][ $pedido->get_id() ] = ( isset( self::$cache[ $id ]['pedidos'][ $pedido->get_id() ] ) ? self::$cache[ $id ]['pedidos'][ $pedido->get_id() ] : 0 ) + $q;
			}
		}
		return self::$cache;
	}

	/** Unidades reservadas de un producto (0 si la opción está desactivada). */
	public static function unidades( $post_id ) {
		if ( ! $post_id || ! self::activo() ) {
			return 0;
		}
		$d = self::detalle();
		return isset( $d[ $post_id ] ) ? $d[ $post_id ]['unidades'] : 0;
	}

	/**
	 * Cancela los pedidos «En espera» sin pago después de N horas (solo los métodos
	 * configurados, p. ej. transferencia). WooCommerce devuelve el stock al cancelar.
	 *
	 * @return int Pedidos cancelados.
	 */
	public static function cancelar_impagos() {
		$horas = (int) Psync_Settings::get( 'cancelar_en_espera_horas' );
		if ( $horas <= 0 ) {
			return 0;
		}
		$metodos = array_filter( array_map( 'trim', explode( ',', (string) Psync_Settings::get( 'cancelar_metodos' ) ) ) );
		$ids     = wc_get_orders(
			array(
				'status'       => array( 'on-hold' ),
				'type'         => 'shop_order',
				'limit'        => 100,
				'return'       => 'ids',
				'date_created' => '<' . ( time() - $horas * HOUR_IN_SECONDS ),
			)
		);
		$n = 0;
		foreach ( $ids as $id ) {
			$pedido = wc_get_order( $id );
			if ( ! $pedido || ( $metodos && ! in_array( $pedido->get_payment_method(), $metodos, true ) ) || Psync_Sync_Facturas::facturada( $pedido ) || $pedido->is_paid() ) {
				continue;
			}
			$nota = sprintf( 'Cancelado automáticamente: no se confirmó el pago en %d horas. Se liberó la reserva de stock.', $horas );
			if ( Psync_Sync_Pedidos::ya_enviado( $pedido ) ) {
				$nota .= ' El pedido ya estaba en Perseo (ref. ' . $pedido->get_meta( Psync_Sync_Pedidos::META_REF ) . '): anúlalo también allá.';
			}
			$pedido->update_status( 'cancelled', $nota );
			Psync_Logger::info( 'reservas', sprintf( 'Pedido #%s cancelado por falta de pago.', $pedido->get_order_number() ) );
			$n++;
		}
		self::limpiar_cache();
		return $n;
	}
}
