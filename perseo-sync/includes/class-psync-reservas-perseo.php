<?php
/**
 * Reserva en Perseo con transferencias de inventario (opcional).
 *
 * La documentación oficial de la API trae transferencia_crear / transferencia_eliminar.
 * Al recibir un pedido web, las unidades pasan del almacén de la tienda (origen) a un
 * almacén «Reservas web» (destino): la tienda física deja de verlas disponibles aunque
 * el pedido todavía no se facture.
 *
 *  - Al facturar: se elimina la transferencia (las unidades vuelven al origen) y se
 *    factura en seguida desde el origen. Si Perseo no deja eliminarla (transferencia
 *    aprobada con «generar ingreso automático»), se factura desde el almacén de reservas.
 *  - Si el pedido se cancela o reembolsa sin facturar: se elimina la transferencia o,
 *    si no se puede, se crea la transferencia inversa.
 */

defined( 'ABSPATH' ) || exit;

class Psync_Reservas_Perseo {

	const META_ID     = '_psync_transfer_id';
	const META_CODIGO = '_psync_transfer_codigo';
	const META_ESTADO = '_psync_transfer_estado'; // reservado | liberado | facturado | sin_stock | error.
	const META_ERROR  = '_psync_transfer_error';
	const META_PARA_FACTURA = '_psync_transfer_liberada_factura';

	public static function iniciar_hooks() {
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'al_cambiar_estado' ), 22, 3 );
	}

	public static function activo() {
		$s = Psync_Settings::todos();
		return ! empty( $s['reserva_perseo'] )
			&& (int) $s['reserva_almacen_origen'] > 0
			&& (int) $s['reserva_almacen_destino'] > 0
			&& (int) $s['reserva_almacen_origen'] !== (int) $s['reserva_almacen_destino'];
	}

	public static function reservado( WC_Order $pedido ) {
		return 'reservado' === $pedido->get_meta( self::META_ESTADO ) && '' !== (string) $pedido->get_meta( self::META_ID );
	}

	public static function al_cambiar_estado( $order_id, $de, $a ) {
		$pedido = wc_get_order( $order_id );
		if ( ! $pedido ) {
			return;
		}
		if ( in_array( $a, array( 'cancelled', 'refunded', 'failed' ), true ) ) {
			if ( self::reservado( $pedido ) && ! Psync_Sync_Facturas::facturada( $pedido ) ) {
				Psync_Scheduler::encolar( 'psync_liberar_reserva', array( (int) $order_id ) );
			}
			return;
		}
		if ( self::activo() && in_array( $a, array( 'on-hold', 'processing' ), true ) && ! self::reservado( $pedido ) && ! Psync_Sync_Facturas::facturada( $pedido ) && ! Psync_Catalogos::no_facturar( $pedido ) && '' === (string) $pedido->get_meta( self::META_ESTADO ) ) {
			Psync_Scheduler::encolar( 'psync_reservar', array( (int) $order_id ) );
		}
	}

	public static function tarea_reservar( $order_id ) {
		$pedido = wc_get_order( (int) $order_id );
		if ( $pedido && self::activo() ) {
			self::reservar( $pedido );
		}
		Psync_Logger::guardar();
	}

	public static function tarea_liberar( $order_id ) {
		$pedido = wc_get_order( (int) $order_id );
		if ( $pedido ) {
			self::liberar( $pedido, 'Pedido ' . wc_get_order_status_name( $pedido->get_status() ) . '.' );
		}
		Psync_Logger::guardar();
	}

	/**
	 * Crea la transferencia origen → reservas con las unidades del pedido.
	 *
	 * @return array{ok:bool,mensaje:string}
	 */
	public static function reservar( WC_Order $pedido, $origen = null, $destino = null, $concepto = null ) {
		$s       = Psync_Settings::todos();
		$inversa = null !== $origen; // Devolución de una reserva (no es una reserva nueva).
		$origen  = null === $origen ? (int) $s['reserva_almacen_origen'] : (int) $origen;
		$destino = null === $destino ? (int) $s['reserva_almacen_destino'] : (int) $destino;
		if ( ! Psync_Lock::adquirir( 'reserva_' . $pedido->get_id(), 120 ) ) {
			return array( 'ok' => false, 'mensaje' => 'La reserva de este pedido se está procesando.' );
		}
		try {
			$transf = self::armar( $pedido, $origen, $destino, $concepto );
			if ( empty( $transf['detalles'] ) ) {
				return array( 'ok' => true, 'mensaje' => 'El pedido no tiene artículos que reservar.' );
			}
			$resp = ( new Psync_Api() )->crear_transferencia( $transf );
			$fila = Psync_Api::lista( $resp, array( 'transferencias' ) );
			$fila = isset( $fila[0] ) ? $fila[0] : $resp;
			$id   = isset( $fila['transferenciasid'] ) ? (string) $fila['transferenciasid'] : '';
			if ( '' === $id ) {
				throw new Psync_Exception( 'Perseo no devolvió el ID de la transferencia: ' . Psync_Api::recortar( wp_json_encode( $resp ), 200 ) );
			}
			$codigo = isset( $fila['transferenciascodigo'] ) ? (string) $fila['transferenciascodigo'] : '';
			$estado = isset( $fila['observacion'] ) ? (string) $fila['observacion'] : '';
			$pedido->update_meta_data( self::META_ID, $id );
			$pedido->update_meta_data( self::META_CODIGO, $codigo );
			$pedido->update_meta_data( self::META_ESTADO, 'reservado' );
			$pedido->delete_meta_data( self::META_ERROR );
			if ( ! $inversa && 'sin_stock' === $pedido->get_meta( Psync_Sync_Facturas::META_ESTADO ) ) {
				// Volvió a haber existencias: se quita el aviso para poder facturar.
				$pedido->delete_meta_data( Psync_Sync_Facturas::META_ESTADO );
				$pedido->delete_meta_data( Psync_Sync_Facturas::META_ERROR );
			}
			$pedido->add_order_note( sprintf( '%s: transferencia %s del almacén %d al %d%s.', $inversa ? 'Devolución en Perseo' : 'Reservado en Perseo', '' !== $codigo ? $codigo : '#' . $id, $origen, $destino, '' !== $estado ? ' (' . $estado . ')' : '' ) );
			$pedido->save();
			Psync_Logger::info( 'reservas', sprintf( 'Pedido #%s reservado en Perseo (transferencia %s).', $pedido->get_order_number(), '' !== $codigo ? $codigo : $id ) );
			return array( 'ok' => true, 'mensaje' => 'Reservado (transferencia ' . ( '' !== $codigo ? $codigo : $id ) . ').' );
		} catch ( Throwable $e ) {
			$sin_stock = (bool) preg_match( '/existenc|stock|insuficiente|disponib/i', $e->getMessage() );
			$repetido  = (string) $pedido->get_meta( self::META_ERROR ) === $e->getMessage(); // Reintento con el mismo error: sin nota nueva.
			$pedido->update_meta_data( self::META_ERROR, $e->getMessage() );
			if ( $inversa ) {
				$pedido->save();
				Psync_Logger::error( 'reservas', sprintf( 'Pedido #%s (devolución de reserva): %s', $pedido->get_order_number(), $e->getMessage() ) );
				return array( 'ok' => false, 'mensaje' => $e->getMessage() );
			}
			$pedido->update_meta_data( self::META_ESTADO, $sin_stock ? 'sin_stock' : 'error' );
			if ( $sin_stock && ! Psync_Sync_Facturas::facturada( $pedido ) ) {
				// Aviso temprano: la tienda física ya no tiene la unidad.
				$pedido->update_meta_data( Psync_Sync_Facturas::META_ESTADO, 'sin_stock' );
				$pedido->update_meta_data( Psync_Sync_Facturas::META_ERROR, $e->getMessage() );
				$repetido || $pedido->add_order_note( 'No se pudo reservar en Perseo por falta de existencias: ' . rtrim( $e->getMessage(), '. ' ) . '. Revisa si se vendió en la tienda física.' );
			} elseif ( ! $repetido ) {
				$pedido->add_order_note( 'No se pudo reservar en Perseo: ' . $e->getMessage() );
			}
			$pedido->save();
			$repetido || Psync_Logger::error( 'reservas', sprintf( 'Pedido #%s: %s', $pedido->get_order_number(), $e->getMessage() ) );
			return array( 'ok' => false, 'mensaje' => $e->getMessage() );
		} finally {
			Psync_Lock::liberar( 'reserva_' . $pedido->get_id() );
		}
	}

	/** Estructura de transferencia_crear (documentación oficial). */
	private static function armar( WC_Order $pedido, $origen, $destino, $concepto ) {
		$s        = Psync_Settings::todos();
		$armado   = Psync_Sync_Pedidos::lineas( $pedido );
		$detalles = array();
		$total    = 0.0;
		foreach ( $armado['lineas'] as $l ) {
			if ( ! empty( $l['servicio'] ) ) {
				continue; // El envío no es inventario.
			}
			$costo      = self::costo( $l['productosid'] );
			$total     += $costo * $l['cantidad'];
			$detalles[] = array(
				'productosid' => is_numeric( $l['productosid'] ) ? (int) $l['productosid'] : $l['productosid'],
				'medidasid'   => isset( $l['medidasid'] ) ? (int) $l['medidasid'] : (int) $s['medidasid'],
				'cantidad'    => $l['cantidad'],
				'costo'       => round( $costo, 6 ),
				'iva'         => round( $costo * $l['iva'] / 100, 6 ),
			);
		}
		return array(
			'transferenciasid'      => (int) $pedido->get_id(), // ID local; Perseo devuelve el suyo (transferenciasid_viejo = este).
			'transferencias_codigo' => '',
			'fecha'                 => current_time( 'Ymd' ),
			'origen_almacen_id'     => (int) $origen,
			'destino_almacen_id'    => (int) $destino,
			'concepto'              => Psync_Sync_Pedidos::corto( null !== $concepto ? $concepto : 'Reserva pedido web #' . $pedido->get_order_number(), 200 ),
			'observacion'           => Psync_Sync_Pedidos::corto( 'WooCommerce', 75 ),
			'total'                 => round( $total, 6 ),
			'usuarioid'             => '' !== trim( (string) $s['usuarioid'] ) ? (int) $s['usuarioid'] : '',
			'empresaid'             => '' !== trim( (string) $s['empresaid'] ) ? (int) $s['empresaid'] : '',
			'usuario_creacion'      => 'WOOCOMMERCE',
			'dispositivo'           => 'API',
			'detalles'              => $detalles,
		);
	}

	private static function costo( $productosid ) {
		$mapa = Psync_Sync_Productos::mapa();
		if ( ! isset( $mapa[ (string) $productosid ] ) ) {
			return 0.0;
		}
		$c = get_post_meta( $mapa[ (string) $productosid ], Psync_Sync_Productos::META_COSTO, true );
		return is_numeric( $c ) ? (float) $c : 0.0;
	}

	/**
	 * Deshace la reserva: elimina la transferencia o, si Perseo no lo permite, crea la inversa.
	 *
	 * @return bool true si las unidades volvieron al almacén de origen.
	 */
	public static function liberar( WC_Order $pedido, $motivo = '' ) {
		if ( ! self::reservado( $pedido ) ) {
			return true;
		}
		$id     = (string) $pedido->get_meta( self::META_ID );
		$codigo = (string) $pedido->get_meta( self::META_CODIGO );
		$s      = Psync_Settings::todos();
		try {
			try {
				( new Psync_Api() )->eliminar_transferencia( $id );
				$nota = 'Reserva en Perseo liberada: transferencia %s eliminada. %s';
			} catch ( Psync_Exception $e ) {
				if ( ! self::ya_no_existe( $e ) ) {
					throw $e;
				}
				$nota = 'La transferencia %s ya no existe en Perseo (se anuló allí): reserva liberada. %s';
			}
			$pedido->update_meta_data( self::META_ESTADO, 'liberado' );
			$pedido->add_order_note( sprintf( $nota, '' !== $codigo ? $codigo : '#' . $id, $motivo ) );
			$pedido->save();
			return true;
		} catch ( Psync_Exception $e ) {
			// Aprobada y no eliminable: transferencia inversa (reservas → tienda).
			$pedido->update_meta_data( self::META_ESTADO, 'liberando' );
			$pedido->save();
			$r = self::reservar( $pedido, (int) $s['reserva_almacen_destino'], (int) $s['reserva_almacen_origen'], 'Devolución reserva pedido web #' . $pedido->get_order_number() );
			if ( $r['ok'] ) {
				$pedido->update_meta_data( self::META_ESTADO, 'liberado' );
				$pedido->add_order_note( sprintf( 'Reserva en Perseo liberada con transferencia inversa (no se pudo eliminar %s: %s).', '' !== $codigo ? $codigo : '#' . $id, $e->getMessage() ) );
				$pedido->save();
				return true;
			}
			$pedido->update_meta_data( self::META_ESTADO, 'reservado' );
			$pedido->update_meta_data( self::META_ID, $id );
			$pedido->update_meta_data( self::META_ERROR, $e->getMessage() );
			$pedido->add_order_note( 'No se pudo liberar la reserva en Perseo: ' . $e->getMessage() . ' Anula la transferencia ' . $codigo . ' a mano.' );
			$pedido->save();
			return false;
		}
	}

	/**
	 * Antes de facturar: si está reservado, intenta devolver las unidades al origen.
	 *
	 * @return int Almacén desde el que se debe facturar.
	 */
	public static function preparar_factura( WC_Order $pedido ) {
		$s = Psync_Settings::todos();
		$pedido->delete_meta_data( self::META_PARA_FACTURA );
		if ( ! self::reservado( $pedido ) ) {
			return (int) $s['almacenesid'];
		}
		$id = (string) $pedido->get_meta( self::META_ID );
		try {
			try {
				( new Psync_Api() )->eliminar_transferencia( $id );
			} catch ( Psync_Exception $e ) {
				if ( ! self::ya_no_existe( $e ) ) {
					throw $e;
				}
				// Anulada a mano en Perseo: las unidades ya están en el origen.
				Psync_Logger::aviso( 'reservas', sprintf( 'Pedido #%s: la transferencia %s ya no existe en Perseo; se factura desde el almacén de origen.', $pedido->get_order_number(), $id ) );
			}
			$pedido->update_meta_data( self::META_ESTADO, 'liberado' );
			$pedido->update_meta_data( self::META_PARA_FACTURA, 1 ); // Si la factura falla, se vuelve a reservar.
			$pedido->save_meta_data();
			return (int) $s['reserva_almacen_origen'];
		} catch ( Psync_Exception $e ) {
			// Transferencia aprobada no eliminable: las unidades están en el almacén de reservas.
			Psync_Logger::info( 'reservas', sprintf( 'Pedido #%s: se factura desde el almacén de reservas (%s).', $pedido->get_order_number(), $e->getMessage() ) );
			return (int) $s['reserva_almacen_destino'];
		}
	}

	/** transferencia_eliminar responde 404 «No existe el registro» si ya se anuló en Perseo. */
	private static function ya_no_existe( Psync_Exception $e ) {
		return (bool) preg_match( '/no existe el registro|no se encontr[oó] un registro/i', $e->getMessage() );
	}

	public static function liberada_para_factura( WC_Order $pedido ) {
		return (bool) $pedido->get_meta( self::META_PARA_FACTURA );
	}

	/** Si la factura falló después de liberar la reserva, se vuelve a reservar. */
	public static function rehacer_si_liberada( WC_Order $pedido ) {
		if ( self::liberada_para_factura( $pedido ) ) {
			$pedido->delete_meta_data( self::META_PARA_FACTURA );
			$pedido->save_meta_data();
			self::reservar( $pedido );
		}
	}

	public static function marcar_facturada( WC_Order $pedido ) {
		$estado = (string) $pedido->get_meta( self::META_ESTADO );
		if ( '' !== $estado ) {
			$pedido->update_meta_data( self::META_ESTADO, 'facturado' );
			$pedido->delete_meta_data( self::META_PARA_FACTURA );
		}
	}

	/** Reserva los pedidos recientes que quedaron sin reservar (tarea fallida), con error o sin existencias. */
	public static function reservar_pendientes() {
		$ids = wc_get_orders(
			array(
				'status'       => array( 'on-hold', 'processing' ),
				'type'         => 'shop_order',
				'limit'        => 50,
				'return'       => 'ids',
				'date_created' => '>' . ( time() - 7 * DAY_IN_SECONDS ),
			)
		);
		$n = 0;
		foreach ( $ids as $id ) {
			$pedido = wc_get_order( $id );
			if ( ! $pedido || Psync_Sync_Facturas::facturada( $pedido ) ) {
				continue;
			}
			$estado = (string) $pedido->get_meta( self::META_ESTADO );
			// sin_stock también se reintenta: si la tienda repone, la reserva entra y se quita el aviso.
			if ( in_array( $estado, array( '', 'error', 'sin_stock' ), true ) ) {
				$r = self::reservar( $pedido );
				if ( $r['ok'] ) {
					$n++;
				}
			}
		}
		return $n;
	}

	/** Almacenes cuyo stock ve la web cuando la reserva en Perseo está activa. */
	public static function almacenes_stock() {
		$lista = Psync_Sync_Stock::almacenes_configurados();
		if ( empty( $lista ) && self::activo() ) {
			$lista = array( (int) Psync_Settings::get( 'reserva_almacen_origen' ) );
		}
		return $lista;
	}
}
