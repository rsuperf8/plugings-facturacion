<?php
/**
 * WooCommerce → Perseo: facturas (facturas_crear) y autorización en el SRI (facturas_autorizar).
 *
 * La factura es lo único que descuenta las existencias en Perseo (la API no tiene reservas
 * ni transferencias). Por eso, facturar en cuanto se confirma el pago es lo que «bloquea»
 * la unidad para la tienda física. Mientras tanto, Psync_Reservas la mantiene reservada
 * en la tienda web.
 *
 * Modos:
 * - manual: el pedido queda «por facturar» y se factura con un botón (pedido, listado o masivo).
 * - automático: se factura al pasar a uno de los estados elegidos (como el plugin FWS).
 */

defined( 'ABSPATH' ) || exit;

class Psync_Sync_Facturas {

	const META_ESTADO      = '_psync_factura_estado';    // facturada | manual | error | sin_stock.
	const META_ID          = '_psync_factura_id';
	const META_NUMERO      = '_psync_factura_numero';
	const META_FECHA       = '_psync_factura_fecha';
	const META_ERROR       = '_psync_factura_error';
	const META_INTENTOS    = '_psync_factura_intentos';
	const META_UUID        = '_psync_factura_uuid';
	const META_RESPUESTA   = '_psync_factura_respuesta';
	const META_SRI         = '_psync_factura_sri';       // autorizada | pendiente.
	const META_SRI_AUT     = '_psync_factura_autorizacion';
	const META_SRI_MENSAJE = '_psync_factura_sri_mensaje';
	const META_SRI_INTENTOS = '_psync_factura_sri_intentos';

	/** Formas de pago del SRI (tabla 24 de la ficha técnica de comprobantes electrónicos). */
	const FORMAS_PAGO_SRI = array(
		'01' => '01 – Sin utilización del sistema financiero (efectivo)',
		'15' => '15 – Compensación de deudas',
		'16' => '16 – Tarjeta de débito',
		'17' => '17 – Dinero electrónico',
		'18' => '18 – Tarjeta prepago',
		'19' => '19 – Tarjeta de crédito',
		'20' => '20 – Otros con utilización del sistema financiero (transferencia)',
		'21' => '21 – Endoso de títulos',
	);

	public static function iniciar_hooks() {
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'al_cambiar_estado' ), 25, 3 );
		// Contra reembolso: «En espera» hasta cobrar (WooCommerce lo pone en «Procesando» y se facturaría antes de cobrar).
		add_filter(
			'woocommerce_cod_process_payment_order_status',
			function ( $estado ) {
				return self::activo() && Psync_Settings::activo( 'cod_en_espera' ) ? 'on-hold' : $estado;
			},
			20
		);
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'recordar_nota_credito' ) );
		add_action( 'woocommerce_order_status_refunded', array( __CLASS__, 'recordar_nota_credito' ) );
	}

	public static function activo() {
		return Psync_Settings::activo( 'facturar_activo' );
	}

	public static function automatico() {
		return self::activo() && 'automatico' === Psync_Settings::get( 'facturar_modo' );
	}

	public static function estados() {
		$e = (array) Psync_Settings::get( 'facturar_estados' );
		return $e ? $e : array( 'processing', 'completed' );
	}

	/** ¿Ya tiene factura (emitida por el plugin o marcada a mano)? */
	public static function facturada( WC_Order $pedido ) {
		return in_array( $pedido->get_meta( self::META_ESTADO ), array( 'facturada', 'manual', 'perseo' ), true );
	}

	private static function dentro_de_fecha( WC_Order $pedido ) {
		$desde = (string) Psync_Settings::get( 'facturas_desde' );
		if ( '' === $desde || ! $pedido->get_date_created() ) {
			return true;
		}
		return $pedido->get_date_created()->date( 'Y-m-d' ) >= $desde;
	}

	/** ¿Está pagado y esperando factura? */
	public static function por_facturar( WC_Order $pedido ) {
		return self::activo()
			&& ! self::facturada( $pedido )
			&& ! Psync_Catalogos::no_facturar( $pedido )
			&& in_array( $pedido->get_status(), self::estados(), true )
			&& self::dentro_de_fecha( $pedido );
	}

	public static function al_cambiar_estado( $order_id, $de, $a ) {
		if ( ! self::automatico() || ! in_array( $a, self::estados(), true ) ) {
			return;
		}
		$pedido = wc_get_order( $order_id );
		if ( $pedido && self::por_facturar( $pedido ) && 'sin_stock' !== $pedido->get_meta( self::META_ESTADO ) ) {
			Psync_Scheduler::encolar( 'psync_facturar', array( (int) $order_id ) );
		}
	}

	/** Tarea de Action Scheduler. */
	public static function tarea_facturar( $order_id ) {
		$pedido = wc_get_order( (int) $order_id );
		if ( $pedido && self::activo() ) {
			self::facturar( $pedido );
		}
		Psync_Logger::guardar();
	}

	public static function tarea_autorizar( $order_id ) {
		$pedido = wc_get_order( (int) $order_id );
		if ( $pedido ) {
			self::autorizar( $pedido );
		}
		Psync_Logger::guardar();
	}

	// ------------------------------------------------------------------
	// Facturar.
	// ------------------------------------------------------------------

	/**
	 * @param bool $manual Pulsado por una persona (reintenta aunque haya fallado antes).
	 * @return array{ok:bool,mensaje:string}
	 */
	public static function facturar( WC_Order $pedido, $manual = false ) {
		$id = $pedido->get_id();
		if ( self::facturada( $pedido ) ) {
			return array(
				'ok'      => true,
				'mensaje' => 'El pedido ya tiene factura: ' . $pedido->get_meta( self::META_NUMERO ),
			);
		}
		if ( Psync_Catalogos::no_facturar( $pedido ) ) {
			return array(
				'ok'      => false,
				'mensaje' => 'El pedido está marcado «No facturar este pedido».',
			);
		}
		// Solo se factura lo que ya está pagado (p. ej. «En espera» = transferencia sin confirmar).
		if ( ! in_array( $pedido->get_status(), self::estados(), true ) ) {
			return array(
				'ok'      => false,
				'mensaje' => sprintf( 'No se puede facturar: el pedido está «%s». Cuando confirmes el pago, pásalo a «%s» y se factura solo.', wc_get_order_status_name( $pedido->get_status() ), wc_get_order_status_name( self::estados()[0] ) ),
			);
		}
		if ( ! Psync_Lock::adquirir( 'factura_' . $id, 300 ) ) {
			return array(
				'ok'      => false,
				'mensaje' => 'La factura de este pedido se está emitiendo en este momento.',
			);
		}

		// ¿Ya lo facturaron en Perseo a partir del pedido enviado? Entonces no se factura otra vez.
		$en_perseo = self::facturada_en_perseo( $pedido );
		if ( $en_perseo ) {
			Psync_Lock::liberar( 'factura_' . $id );
			self::marcar_facturada_en_perseo( $pedido, $en_perseo );
			return array(
				'ok'      => true,
				'mensaje' => 'Ya estaba facturado en Perseo' . ( '' !== $en_perseo['numero'] ? ': ' . $en_perseo['numero'] : '' ) . '. No se facturó otra vez.',
			);
		}

		$control = Psync_Settings::activo( 'control_existencia' );
		try {
			$cliente = Psync_Sync_Clientes::resolver_para_pedido( $pedido );
			if ( ! empty( $cliente['consumidor'] ) && (float) $pedido->get_total() > Psync_Datos_Cliente::LIMITE_CONSUMIDOR_FINAL ) {
				throw new Psync_Exception( sprintf( 'El SRI no permite facturar a consumidor final más de $%s. Corrige la cédula/RUC en «Datos para la factura» del pedido.', number_format( Psync_Datos_Cliente::LIMITE_CONSUMIDOR_FINAL, 2 ) ) );
			}
			$armado = Psync_Sync_Pedidos::lineas( $pedido, true );

			// Si el pedido está reservado en Perseo (transferencia), se libera para facturar.
			$almacen = Psync_Reservas_Perseo::preparar_factura( $pedido );

			if ( $control ) {
				self::verificar_existencias( $armado['lineas'], $almacen );
			}

			$api      = new Psync_Api();
			$sec_id   = (int) Psync_Settings::get( 'secuenciasid' );
			if ( ! self::bloquear_secuencia( $sec_id ) ) {
				throw new Psync_Exception( 'Otra factura se está numerando en este momento; vuelve a intentarlo en unos segundos.' );
			}
			try {
				$intento = 0;
				while ( true ) {
					$num     = self::numeracion();
					$factura = self::construir( $pedido, $cliente, $armado['lineas'], $num, $almacen );
					try {
						$resp = $api->crear_factura( $factura['factura'], $control );
						break;
					} catch ( Psync_Exception $e ) {
						// El control de existencias de Perseo rechaza con un mensaje propio.
						if ( $control && preg_match( '/existenc|stock|negativ|insuficiente|disponib/i', $e->getMessage() ) ) {
							throw new Psync_Sin_Stock_Exception( $e->getMessage() );
						}
						// Número ya usado (p. ej. otra caja facturó con la misma secuencia): se reintenta una vez.
						if ( 0 === $intento++ && 'local' !== Psync_Settings::get( 'secuencial_modo' ) && preg_match( '/secuen|duplic|ya exist|registrad|unique/i', $e->getMessage() ) ) {
							Psync_Logger::aviso( 'facturas', 'Número ' . $num['secuencial'] . ' rechazado; se reintenta con el siguiente: ' . $e->getMessage() );
							continue;
						}
						throw $e;
					}
				}
			} finally {
				self::liberar_secuencia( $sec_id );
			}
			$avisos = array_merge( $armado['avisos'], $factura['avisos'] );

			$fila = Psync_Api::lista( $resp, array( 'facturas' ) );
			$fila = isset( $fila[0] ) ? $fila[0] : $resp;
			$fid  = isset( $fila['facturasid_nuevo'] ) ? $fila['facturasid_nuevo'] : Psync_Sync_Clientes::buscar_clave( $resp, array( 'facturasid_nuevo', 'facturasid' ) );
			if ( null === $fid || '' === (string) $fid ) {
				throw new Psync_Exception( 'Perseo no devolvió el ID de la factura. Respuesta: ' . Psync_Api::recortar( wp_json_encode( $resp ), 300 ) );
			}
			$secuencial = isset( $fila['facturas_secuencia'] ) ? (string) $fila['facturas_secuencia'] : (string) $factura['factura']['secuencial'];
			$numero     = self::numero( $factura['factura']['establecimiento'], $factura['factura']['puntoemision'], $secuencial );

			// El número oficial lo confirma la consulta de la factura, si está disponible.
			try {
				$f = ( new Psync_Api() )->consultar_factura( $fid );
				if ( $f && ! empty( $f['secuencial'] ) ) {
					$numero = self::numero(
						isset( $f['establecimiento'] ) ? $f['establecimiento'] : $factura['factura']['establecimiento'],
						isset( $f['puntoemision'] ) ? $f['puntoemision'] : $factura['factura']['puntoemision'],
						$f['secuencial']
					);
				}
			} catch ( Psync_Exception $e ) {
				Psync_Logger::aviso( 'facturas', 'No se pudo consultar la factura recién creada: ' . $e->getMessage() );
			}

			if ( 'local' === Psync_Settings::get( 'secuencial_modo' ) && ctype_digit( ltrim( $secuencial ) ) ) {
				$siguiente = max( (int) Psync_Settings::get( 'proximo_secuencial' ), (int) $secuencial + 1 );
				Psync_Settings::guardar( array( 'proximo_secuencial' => $siguiente ) );
			}

			$pedido->update_meta_data( self::META_ESTADO, 'facturada' );
			$pedido->update_meta_data( self::META_ID, (string) $fid );
			$pedido->update_meta_data( self::META_NUMERO, $numero );
			$pedido->update_meta_data( self::META_FECHA, current_time( 'Y-m-d H:i:s' ) );
			$pedido->update_meta_data( self::META_RESPUESTA, Psync_Api::recortar( wp_json_encode( $resp ), 1000 ) );
			$pedido->delete_meta_data( self::META_ERROR );
			$nota = sprintf( 'Factura emitida en Perseo: %s (ID %s).', $numero, $fid );
			if ( $avisos ) {
				$nota .= ' Avisos: ' . implode( ' ', $avisos );
			}
			$pedido->add_order_note( $nota );
			Psync_Reservas_Perseo::marcar_facturada( $pedido );
			$pedido->save();
			Psync_Logger::info( 'facturas', sprintf( 'Pedido #%s facturado: %s.', $pedido->get_order_number(), $numero ) );

			if ( Psync_Settings::activo( 'autorizar_sri' ) ) {
				// Se autoriza en el mismo paso; si el SRI aún no responde, se reintenta en segundo plano
				// y el pedido muestra el botón «Autorizar en el SRI».
				$pedido->update_meta_data( self::META_SRI, 'pendiente' );
				$pedido->save();
				$sri = self::autorizar( $pedido );
				if ( $sri['ok'] ) {
					$nota .= ' Autorizada por el SRI.';
				} else {
					$nota .= ' SRI: ' . $sri['mensaje'];
				}
			}
			self::eliminar_pedido_en_perseo( $pedido );
			if ( 'completed' === Psync_Settings::get( 'estado_tras_facturar' ) && 'completed' !== $pedido->get_status() ) {
				$pedido->update_status( 'completed', 'Facturado en Perseo.' );
			}

			$res = array(
				'ok'      => true,
				'mensaje' => $nota,
			);
		} catch ( Psync_Sin_Stock_Exception $e ) {
			$pedido->update_meta_data( self::META_ESTADO, 'sin_stock' );
			$pedido->update_meta_data( self::META_ERROR, $e->getMessage() );
			$pedido->add_order_note( 'No se facturó: Perseo no tiene existencias suficientes. ' . $e->getMessage() . ' Revisa si se vendió en la tienda física y contacta al cliente.' );
			$pedido->save();
			Psync_Reservas_Perseo::rehacer_si_liberada( $pedido );
			Psync_Logger::error( 'facturas', sprintf( 'Pedido #%s sin existencias en Perseo: %s', $pedido->get_order_number(), $e->getMessage() ) );
			self::avisar_sin_stock( $pedido, $e->getMessage() );
			$res = array(
				'ok'      => false,
				'mensaje' => 'Sin existencias en Perseo: ' . $e->getMessage(),
			);
		} catch ( Throwable $e ) {
			$intentos = (int) $pedido->get_meta( self::META_INTENTOS ) + 1;
			$pedido->update_meta_data( self::META_ESTADO, 'error' );
			$pedido->update_meta_data( self::META_ERROR, $e->getMessage() );
			$pedido->update_meta_data( self::META_INTENTOS, $intentos );
			if ( 1 === $intentos || $manual ) {
				$pedido->add_order_note( 'Error al facturar en Perseo: ' . $e->getMessage() );
			}
			$pedido->save();
			Psync_Reservas_Perseo::rehacer_si_liberada( $pedido );
			Psync_Logger::error( 'facturas', sprintf( 'Pedido #%s: %s', $pedido->get_order_number(), $e->getMessage() ) );
			$res = array(
				'ok'      => false,
				'mensaje' => $e->getMessage(),
			);
		} finally {
			Psync_Lock::liberar( 'factura_' . $id );
		}
		return $res;
	}

	public static function numero( $establecimiento, $punto, $secuencial ) {
		$sec = ltrim( (string) $secuencial );
		if ( preg_match( '/^\d{3}-\d{3}-\d+$/', $sec ) ) {
			return $sec; // Ya viene completo.
		}
		return sprintf( '%s-%s-%s', str_pad( (string) $establecimiento, 3, '0', STR_PAD_LEFT ), str_pad( (string) $punto, 3, '0', STR_PAD_LEFT ), str_pad( preg_replace( '/\D/', '', $sec ), 9, '0', STR_PAD_LEFT ) );
	}

	/**
	 * Consulta a Perseo las existencias de cada producto antes de facturar, para dar un
	 * mensaje claro si la tienda física ya vendió la unidad.
	 *
	 * @throws Psync_Sin_Stock_Exception
	 */
	public static function verificar_existencias( array $lineas, $almacen = 0 ) {
		$necesario = array();
		$nombres   = array();
		foreach ( $lineas as $l ) {
			if ( ! empty( $l['servicio'] ) ) {
				continue;
			}
			$necesario[ $l['productosid'] ] = ( isset( $necesario[ $l['productosid'] ] ) ? $necesario[ $l['productosid'] ] : 0 ) + $l['cantidad'];
			$nombres[ $l['productosid'] ]   = $l['nombre'];
		}
		$api   = new Psync_Api();
		$falta = array();
		foreach ( $necesario as $pid => $cant ) {
			$hay   = null;
			$donde = '';
			// Primero, la existencia en el almacén desde el que se factura (existencia_producto).
			if ( $almacen ) {
				try {
					$ex = $api->existencias( $pid );
					if ( isset( $ex[ (string) $pid ] ) ) {
						$hay   = isset( $ex[ (string) $pid ][ (int) $almacen ] ) ? $ex[ (string) $pid ][ (int) $almacen ] : 0.0;
						$donde = ' en el almacén ' . (int) $almacen;
					}
				} catch ( Psync_Exception $e ) {
					$hay = null; // Versiones de Perseo sin existencia_producto: se usa el total.
				}
			}
			if ( null === $hay ) {
				$p = $api->producto( $pid );
				if ( ! $p || ! isset( $p['existenciastotales'] ) ) {
					continue; // Sin dato: decide el control de existencias de Perseo.
				}
				$hay = (float) $p['existenciastotales'];
			}
			if ( $hay < $cant ) {
				$falta[] = sprintf( '«%s» necesita %s y Perseo tiene %s%s', $nombres[ $pid ], wc_stock_amount( $cant ), wc_stock_amount( $hay ), $donde );
			}
		}
		if ( $falta ) {
			throw new Psync_Sin_Stock_Exception( implode( '; ', $falta ) . '.' );
		}
	}

	/**
	 * Arma la factura con la estructura documentada de facturas_crear.
	 *
	 * @return array{factura:array,avisos:string[]}
	 */
	public static function construir( WC_Order $pedido, array $cliente, array $lineas, array $num = null, $almacen = 0 ) {
		$s       = Psync_Settings::todos();
		$avisos  = array();
		$control = (bool) $s['control_existencia'];
		$num     = null === $num ? self::numeracion() : $num;
		$almacen = $almacen ? (int) $almacen : (int) $s['almacenesid'];
		$pago    = self::forma_pago( $pedido );
		$hoy     = current_time( 'Ymd' );
		$t       = Psync_Sync_Pedidos::totales( $lineas, null );

		$detalles = array();
		foreach ( $lineas as $l ) {
			$precio_iva = $l['precio'] * ( 1 + $l['iva'] / 100 );
			$detalle    = array(
				'productosid'        => is_numeric( $l['productosid'] ) ? (int) $l['productosid'] : $l['productosid'],
				'centros_costosid'   => (int) $s['centros_costosid'],
				'almacenesid'        => $almacen,
				'medidasid'          => isset( $l['medidasid'] ) ? (int) $l['medidasid'] : (int) $s['medidasid'],
				'cantidaddigitada'   => $l['cantidad'],
				'cantidadfactor'     => 1,
				'cantidad'           => $l['cantidad'],
				'CtrlNegativos'      => $control,
				'precio'             => round( $l['precio'], 6 ),
				'preciovisible'      => round( $precio_iva, 6 ),
				'precioiva'          => round( $precio_iva, 6 ),
				'descuento'          => round( $l['descuento'], 2 ),
				'descuentovalor'     => round( $l['cantidad'] * $l['precio'] * $l['descuento'] / 100, 4 ),
				'iva'                => $l['iva'],
				'servicio'           => ! empty( $l['servicio'] ),
				'informacion'        => '',
				'informaciondetalle' => '',
			);
			$costo = self::costo( $l['productosid'] );
			if ( null !== $costo ) {
				$detalle['costo'] = $costo;
			}
			$detalles[] = $detalle;
		}

		$iva    = round( $t['totalIVA'], 2 );
		$iva2   = round( $t['totalIVA5'], 2 );
		$total  = round( round( $t['subtotalNeto'], 2 ) + $iva + $iva2, 2 );
		if ( abs( $total - (float) $pedido->get_total() ) > 0.02 ) {
			$avisos[] = sprintf( 'El total facturado (%s) difiere del total del pedido (%s).', wc_format_decimal( $total, 2 ), wc_format_decimal( $pedido->get_total(), 2 ) );
		}

		$uuid = (string) $pedido->get_meta( self::META_UUID );
		if ( '' === $uuid ) {
			// Se conserva entre reintentos: Perseo identifica el documento por su uuid.
			$uuid = wp_generate_uuid4();
			$pedido->update_meta_data( self::META_UUID, $uuid );
			$pedido->save();
		}

		$secuencial = $num['secuencial'];

		$observacion = 'Pedido web #' . $pedido->get_order_number();
		if ( $pedido->get_customer_note() ) {
			$observacion .= ' | Nota: ' . $pedido->get_customer_note();
		}

		$factura = array(
			'secuenciasid'          => (int) $s['secuenciasid'],
			'sri_documentoscodigo'  => '01',
			'forma_pago_empresaid'  => $pago['id'],
			'forma_pago_sri_codigo' => $pago['sri'],
			'cajasid'               => (int) $s['cajasid'],
			'bancosid'              => $pago['bancoid'],
			'centros_costosid'      => (int) $s['centros_costosid'],
			'almacenesid'           => $almacen,
			'facturadoresid'        => (int) $s['facturadoresid'],
			'vendedoresid'          => (int) $s['vendedoresid'],
			'clientesid'            => is_numeric( $cliente['clientesid'] ) ? (int) $cliente['clientesid'] : $cliente['clientesid'],
			'clientes_sucursalesid' => 1,
			'tarifasid'             => (int) $s['tarifasid_pedido'],
			'establecimiento'       => $num['establecimiento'],
			'puntoemision'          => $num['puntoemision'],
			'secuencial'            => $secuencial,
			'emision'               => $hoy,
			'vence'                 => $hoy,
			'subtotal'              => round( $t['subtotal'], 4 ),
			'total_descuento'       => round( $t['descuentoTotal'], 4 ),
			'subtotalconiva'        => round( $t['subtotalNetoConIva'], 4 ),
			'subtotalconiva2'       => round( $t['subtotalNetoIva5'], 4 ),
			'subtotalsiniva'        => round( $t['subtotalNetoSinIva'], 4 ),
			'subtotalneto'          => round( $t['subtotalNeto'], 4 ),
			'total_ice'             => 0,
			'propina'               => 0,
			'total_iva'             => $iva,
			'total_iva2'            => $iva2,
			'total'                 => $total,
			'totalneto'             => $total,
			'concepto'              => Psync_Sync_Pedidos::corto( 'Venta web: pedido #' . $pedido->get_order_number(), 75 ),
			'observacion'           => Psync_Sync_Pedidos::corto( wp_strip_all_tags( $observacion ), 1500 ),
			'uui'                   => $uuid,
			'fechacreacion'         => current_time( 'Y-m-d\TH:i:s' ),
			'usuariocreacion'       => 'WOOCOMMERCE',
			'detalles'              => $detalles,
			'movimiento'            => array(),
		);
		foreach ( array( 'empresaid', 'usuarioid' ) as $k ) {
			if ( '' !== trim( (string) $s[ $k ] ) ) {
				$factura[ $k ] = (int) $s[ $k ];
			}
		}

		// El cobro: el pedido ya está pagado, así que la factura nace cobrada. Según la
		// documentación, efectivo/tarjeta/cheque van con caja y depósito/transferencia con banco.
		if ( $s['registrar_cobro'] && 'CR' !== $pago['tipo'] ) {
			// Comprobante: el número de depósito escrito en el pedido, el ID de la pasarela o «WEB-n.º de pedido».
			$referencia              = (string) $pedido->get_meta( '_psync_comprobante' );
			$referencia              = '' !== $referencia ? $referencia : ( $pedido->get_transaction_id() ? $pedido->get_transaction_id() : 'WEB-' . $pedido->get_order_number() );
			$factura['movimiento'][] = array(
				'forma_pago_empresaid' => $pago['id'],
				'forma_pago_sri'       => $pago['sri'],
				'cajasid'              => 'DP' === $pago['tipo'] ? 0 : (int) $s['cajasid'],
				'bancoid'              => $pago['bancoid'],
				'documentoorigen'      => $secuencial,
				'importe'              => $total,
				'bancotarjetaid'       => $pago['tarjeta'], // Tarjeta de crédito (tarjetas_consulta) si se pagó con tarjeta.
				'fechamovimiento'      => $hoy,
				'numerochequevoucher'  => substr( (string) $referencia, 0, 20 ),
				'fechavence'           => $hoy,
			);
		}

		return array(
			'factura' => apply_filters( 'psync_payload_factura', $factura, $pedido, $cliente ),
			'avisos'  => $avisos,
		);
	}

	/**
	 * Forma de pago de la factura: id de Perseo, código SRI, tipo (EF, CR, CH, TA, DP…) y banco.
	 *
	 * @return array{id:int,sri:string,tipo:string,bancoid:int}
	 */
	public static function forma_pago( WC_Order $pedido ) {
		$s    = Psync_Settings::todos();
		$pago = Psync_Catalogos::pago_de_pedido( $pedido );
		$info = array();
		try {
			$formas = ( new Psync_Api() )->formas_pago();
			$info   = isset( $formas[ $pago['forma'] ] ) ? $formas[ $pago['forma'] ] : array();
		} catch ( Psync_Exception $e ) {
			Psync_Logger::aviso( 'facturas', 'No se pudo leer formapagoempresa_consulta: ' . $e->getMessage() );
		}
		$tipo = isset( $info['tipo'] ) ? $info['tipo'] : $pago['tipo'];
		$sri  = '' !== $pago['sri'] ? $pago['sri'] : ( ! empty( $info['sri'] ) ? $info['sri'] : (string) $s['sri_forma_pago'] );
		if ( 'transferencia' === $pago['cobro'] && ( '' === $pago['banco'] || '' === $pago['comprobante'] ) ) {
			throw new Psync_Exception( 'Falta el cobro de la transferencia: en el pedido (caja «Perseo») elige la cuenta que recibió el pago y escribe el número de depósito.' );
		}
		if ( 'DP' === $tipo && '' === $pago['banco'] ) {
			throw new Psync_Exception( 'El pago se registra como depósito y falta la cuenta bancaria: asígnala al método de pago en Pedidos y clientes, o elige «Cuenta bancaria por defecto» en Facturación.' );
		}
		return array(
			'id'      => $pago['forma'],
			'sri'     => $sri,
			'tipo'    => $tipo,
			'bancoid' => 'DP' === $tipo ? (int) $pago['banco'] : 0,
			'tarjeta' => 'TA' === $tipo && is_numeric( $pago['tarjeta'] ) ? (int) $pago['tarjeta'] : 0,
		);
	}


	/**
	 * Número de la próxima factura.
	 * Por defecto: secuencias_consulta → numeroactual + 1, con numerodigitos, establecimiento
	 * y puntoemision de la secuencia (en los ejemplos oficiales el integrador envía el secuencial).
	 *
	 * @return array{establecimiento:string,puntoemision:string,secuencial:string}
	 */
	public static function numeracion() {
		$s = Psync_Settings::todos();
		if ( 'local' === $s['secuencial_modo'] ) {
			return array(
				'establecimiento' => str_pad( (string) $s['establecimiento'], 3, '0', STR_PAD_LEFT ),
				'puntoemision'    => str_pad( (string) $s['puntoemision'], 3, '0', STR_PAD_LEFT ),
				'secuencial'      => str_pad( (string) max( 1, (int) $s['proximo_secuencial'] ), 9, '0', STR_PAD_LEFT ),
			);
		}
		$sec = ( new Psync_Api() )->secuencia( (int) $s['secuenciasid'] );
		if ( ! $sec ) {
			throw new Psync_Exception( sprintf( 'No existe la secuencia %d en Perseo (secuencias_consulta). Revisa el «ID de secuencia» en Facturación.', (int) $s['secuenciasid'] ) );
		}
		if ( isset( $sec['sri_documentoscodigo'] ) && '' !== (string) $sec['sri_documentoscodigo'] && '01' !== (string) $sec['sri_documentoscodigo'] ) {
			throw new Psync_Exception( sprintf( 'La secuencia %d no es de facturas (código SRI %s).', (int) $s['secuenciasid'], $sec['sri_documentoscodigo'] ) );
		}
		$digitos = isset( $sec['numerodigitos'] ) && (int) $sec['numerodigitos'] > 0 ? (int) $sec['numerodigitos'] : 9;
		$actual  = isset( $sec['numeroactual'] ) ? (int) $sec['numeroactual'] : ( isset( $sec['secuencial'] ) ? (int) $sec['secuencial'] : 0 );
		return array(
			'establecimiento' => str_pad( (string) ( isset( $sec['establecimiento'] ) ? $sec['establecimiento'] : $s['establecimiento'] ), 3, '0', STR_PAD_LEFT ),
			'puntoemision'    => str_pad( (string) ( isset( $sec['puntoemision'] ) ? $sec['puntoemision'] : $s['puntoemision'] ), 3, '0', STR_PAD_LEFT ),
			'secuencial'      => str_pad( (string) ( $actual + 1 ), $digitos, '0', STR_PAD_LEFT ),
		);
	}

	/** Evita que dos facturas de la web tomen el mismo número a la vez (espera hasta ~15 s). */
	private static function bloquear_secuencia( $sec_id ) {
		for ( $i = 0; $i < 15; $i++ ) {
			if ( Psync_Lock::adquirir( 'secuencia_' . (int) $sec_id, 120 ) ) {
				return true;
			}
			sleep( 1 );
		}
		return false;
	}

	private static function liberar_secuencia( $sec_id ) {
		Psync_Lock::liberar( 'secuencia_' . (int) $sec_id );
	}

	/** Costo promedio guardado al sincronizar productos, si Perseo lo entrega. */
	private static function costo( $productosid ) {
		$mapa = Psync_Sync_Productos::mapa();
		if ( ! isset( $mapa[ (string) $productosid ] ) ) {
			return null;
		}
		$c = get_post_meta( $mapa[ (string) $productosid ], Psync_Sync_Productos::META_COSTO, true );
		return is_numeric( $c ) ? round( (float) $c, 6 ) : null;
	}

	// ------------------------------------------------------------------
	// SRI.
	// ------------------------------------------------------------------

	public static function autorizar( WC_Order $pedido ) {
		$fid = (string) $pedido->get_meta( self::META_ID );
		if ( '' === $fid ) {
			return array(
				'ok'      => false,
				'mensaje' => 'El pedido no tiene una factura emitida desde este plugin.',
			);
		}
		if ( 'autorizada' === $pedido->get_meta( self::META_SRI ) ) {
			return array(
				'ok'      => true,
				'mensaje' => 'La factura ya estaba autorizada.',
			);
		}
		try {
			$r          = ( new Psync_Api() )->autorizar_factura( $fid, Psync_Settings::activo( 'enviar_correo_sri' ) );
			$autorizado = ! empty( $r['autorizado'] ) && 'false' !== $r['autorizado'];
			$mensaje    = isset( $r['mensajeerror'] ) ? trim( (string) $r['mensajeerror'] ) : '';
			$pedido->update_meta_data( self::META_SRI_INTENTOS, (int) $pedido->get_meta( self::META_SRI_INTENTOS ) + 1 );
			if ( $autorizado ) {
				$aut = isset( $r['numeroautorizacion'] ) ? (string) $r['numeroautorizacion'] : '';
				$pedido->update_meta_data( self::META_SRI, 'autorizada' );
				$pedido->update_meta_data( self::META_SRI_AUT, $aut );
				$pedido->delete_meta_data( self::META_SRI_MENSAJE );
				$pedido->add_order_note( 'Factura ' . $pedido->get_meta( self::META_NUMERO ) . ' autorizada por el SRI' . ( $aut ? ' (autorización ' . $aut . ')' : '' ) . ( ! empty( $r['enviado'] ) ? '. Enviada por correo al cliente.' : '.' ) );
				$ok = true;
			} else {
				$pedido->update_meta_data( self::META_SRI, 'pendiente' );
				$pedido->update_meta_data( self::META_SRI_MENSAJE, '' !== $mensaje ? $mensaje : 'El SRI aún no la autoriza.' );
				$ok = false;
			}
			$pedido->save();
			Psync_Logger::info( 'facturas', sprintf( 'SRI pedido #%s: %s', $pedido->get_order_number(), $ok ? 'autorizada' : ( '' !== $mensaje ? $mensaje : 'pendiente' ) ) );
			return array(
				'ok'      => $ok,
				'mensaje' => $ok ? 'Factura autorizada por el SRI.' : 'Pendiente en el SRI: ' . ( '' !== $mensaje ? $mensaje : 'sin respuesta todavía' ),
			);
		} catch ( Throwable $e ) {
			$pedido->update_meta_data( self::META_SRI, 'pendiente' );
			$pedido->update_meta_data( self::META_SRI_MENSAJE, $e->getMessage() );
			$pedido->update_meta_data( self::META_SRI_INTENTOS, (int) $pedido->get_meta( self::META_SRI_INTENTOS ) + 1 );
			$pedido->save();
			Psync_Logger::error( 'facturas', sprintf( 'SRI pedido #%s: %s', $pedido->get_order_number(), $e->getMessage() ) );
			return array(
				'ok'      => false,
				'mensaje' => $e->getMessage(),
			);
		}
	}

	/** RIDE (PDF) de la factura desde Perseo: devuelve [contenido, nombre] o lanza excepción. */
	public static function pdf( WC_Order $pedido ) {
		$fid = (string) $pedido->get_meta( self::META_ID );
		if ( '' === $fid ) {
			throw new Psync_Exception( 'El pedido no tiene una factura emitida desde este plugin.' );
		}
		$f   = ( new Psync_Api() )->consultar_factura( $fid, true );
		$pdf = $f ? Psync_Sync_Clientes::buscar_clave( $f, array( 'pdf', 'ride', 'archivo' ) ) : null;
		if ( null === $pdf ) {
			throw new Psync_Exception( 'Perseo no devolvió el PDF de la factura.' );
		}
		$pdf = (string) $pdf;
		if ( preg_match( '#^https?://#i', $pdf ) ) {
			return array( 'url' => $pdf );
		}
		$binario = base64_decode( preg_replace( '#^data:application/pdf;base64,#i', '', $pdf ), true );
		if ( false === $binario || 0 !== strpos( $binario, '%PDF' ) ) {
			throw new Psync_Exception( 'El PDF devuelto por Perseo no tiene un formato reconocido.' );
		}
		return array(
			'contenido' => $binario,
			'nombre'    => 'factura-' . sanitize_file_name( (string) $pedido->get_meta( self::META_NUMERO ) ) . '.pdf',
		);
	}

	// ------------------------------------------------------------------
	// Proceso periódico, listados y utilidades.
	// ------------------------------------------------------------------

	/**
	 * En modo automático factura lo que quedó pendiente (caídas, reintentos), reintenta
	 * las autorizaciones del SRI y libera las reservas de pedidos impagos.
	 */
	public static function proceso( array $args = array() ) {
		$partes = array();
		$inicio = microtime( true );

		if ( self::automatico() ) {
			$max = max( 1, (int) Psync_Settings::get( 'max_intentos' ) );
			$ok  = 0;
			$mal = 0;
			foreach ( self::pendientes( 100 ) as $pedido ) {
				$estado = $pedido->get_meta( self::META_ESTADO );
				if ( 'sin_stock' === $estado || ( 'error' === $estado && (int) $pedido->get_meta( self::META_INTENTOS ) >= $max ) ) {
					continue;
				}
				$r = self::facturar( $pedido );
				$r['ok'] ? $ok++ : $mal++;
				if ( microtime( true ) - $inicio > 200 ) {
					break;
				}
			}
			$partes[] = sprintf( 'Facturas: %d emitidas, %d con error', $ok, $mal );
		}

		if ( self::activo() && Psync_Settings::activo( 'enviar_pedidos' ) ) {
			$en_perseo = self::revisar_facturados_en_perseo();
			if ( $en_perseo ) {
				$partes[] = sprintf( 'Facturados en Perseo: %d', $en_perseo );
			}
		}

		if ( self::activo() ) {
			$aut = 0;
			foreach ( self::con_estado_sri( 'pendiente', 50 ) as $pedido ) {
				if ( (int) $pedido->get_meta( self::META_SRI_INTENTOS ) >= 10 ) {
					continue;
				}
				$r = self::autorizar( $pedido );
				if ( $r['ok'] ) {
					$aut++;
				}
			}
			$partes[] = sprintf( 'SRI: %d autorizadas', $aut );
		}

		if ( Psync_Reservas_Perseo::activo() ) {
			$r = Psync_Reservas_Perseo::reservar_pendientes();
			if ( $r ) {
				$partes[] = sprintf( 'Reservas en Perseo: %d creadas', $r );
			}
		}

		$canceladas = Psync_Reservas::cancelar_impagos();
		if ( $canceladas ) {
			$partes[] = sprintf( '%d pedidos impagos cancelados', $canceladas );
		}

		return $partes ? implode( '. ', $partes ) . '.' : 'Nada que hacer.';
	}

	/** Pedidos pagados que esperan factura (más antiguos primero). */
	public static function pendientes( $limite = 50 ) {
		if ( ! self::activo() ) {
			return array();
		}
		$consulta = array(
			'status'  => self::estados(),
			'type'    => 'shop_order',
			'limit'   => 200,
			'orderby' => 'date',
			'order'   => 'ASC',
		);
		$desde = (string) Psync_Settings::get( 'facturas_desde' );
		if ( '' !== $desde ) {
			$consulta['date_created'] = '>=' . strtotime( $desde . ' 00:00:00 ' . wp_timezone_string() );
		}
		$res = array();
		foreach ( wc_get_orders( $consulta ) as $pedido ) {
			if ( ! self::facturada( $pedido ) ) {
				$res[] = $pedido;
				if ( count( $res ) >= $limite ) {
					break;
				}
			}
		}
		return $res;
	}

	public static function con_estado_sri( $estado, $limite = 50 ) {
		return wc_get_orders(
			array(
				'limit'      => $limite,
				'type'       => 'shop_order',
				'meta_key'   => self::META_SRI, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value' => $estado, // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
	}

	public static function marcar_manual( WC_Order $pedido, $numero ) {
		$numero = sanitize_text_field( (string) $numero );
		$pedido->update_meta_data( self::META_ESTADO, 'manual' );
		$pedido->update_meta_data( self::META_NUMERO, $numero );
		$pedido->update_meta_data( self::META_FECHA, current_time( 'Y-m-d H:i:s' ) );
		$pedido->delete_meta_data( self::META_ERROR );
		$pedido->add_order_note( 'Marcado como facturado manualmente en Perseo' . ( '' !== $numero ? ': ' . $numero : '' ) . '. Se libera la reserva web.' );
		$pedido->save();
	}

	/**
	 * ¿El pedido enviado a Perseo ya se convirtió en factura allá? (pedidos_consulta → documentosid).
	 *
	 * @return array|null [id, numero] de la factura en Perseo.
	 */
	public static function facturada_en_perseo( WC_Order $pedido ) {
		if ( ! Psync_Sync_Pedidos::ya_enviado( $pedido ) ) {
			return null;
		}
		$pid = Psync_Sync_Pedidos::pedidosid( $pedido );
		if ( '' === $pid ) {
			return null;
		}
		try {
			$api = new Psync_Api();
			$p   = $api->consultar_pedido( $pid );
			$doc = $p && isset( $p['documentosid'] ) ? (int) $p['documentosid'] : 0;
			if ( $doc <= 0 ) {
				return null;
			}
			$numero = '';
			$f      = $api->consultar_factura( $doc );
			if ( $f && ! empty( $f['secuencial'] ) ) {
				$numero = self::numero( isset( $f['establecimiento'] ) ? $f['establecimiento'] : '', isset( $f['puntoemision'] ) ? $f['puntoemision'] : '', $f['secuencial'] );
			}
			return array(
				'id'     => (string) $doc,
				'numero' => $numero,
			);
		} catch ( Psync_Exception $e ) {
			Psync_Logger::aviso( 'facturas', sprintf( 'Pedido #%s: no se pudo consultar el pedido %s en Perseo: %s', $pedido->get_order_number(), $pid, $e->getMessage() ) );
			return null;
		}
	}

	public static function marcar_facturada_en_perseo( WC_Order $pedido, array $info ) {
		$pedido->update_meta_data( self::META_ESTADO, 'perseo' );
		$pedido->update_meta_data( self::META_NUMERO, $info['numero'] );
		$pedido->update_meta_data( self::META_ID, $info['id'] );
		$pedido->update_meta_data( self::META_FECHA, current_time( 'Y-m-d H:i:s' ) );
		$pedido->delete_meta_data( self::META_ERROR );
		$pedido->add_order_note( 'Facturado en Perseo a partir del pedido ' . $pedido->get_meta( Psync_Sync_Pedidos::META_REF ) . ( '' !== $info['numero'] ? ': ' . $info['numero'] : '' ) . '. La tienda no lo factura otra vez.' );
		$pedido->save();
		if ( Psync_Reservas_Perseo::reservado( $pedido ) ) {
			Psync_Scheduler::encolar( 'psync_liberar_reserva', array( (int) $pedido->get_id() ) );
		}
		delete_transient( 'psync_conteo_facturas' );
		Psync_Logger::info( 'facturas', sprintf( 'Pedido #%s facturado en Perseo%s.', $pedido->get_order_number(), '' !== $info['numero'] ? ' (' . $info['numero'] . ')' : '' ) );
	}

	/** Tras facturar desde la tienda: se elimina el pedido de Perseo para que nadie lo facture allá. */
	private static function eliminar_pedido_en_perseo( WC_Order $pedido ) {
		if ( ! Psync_Settings::activo( 'eliminar_pedido_al_facturar' ) || ! Psync_Sync_Pedidos::ya_enviado( $pedido ) || $pedido->get_meta( '_psync_pedido_eliminado' ) ) {
			return;
		}
		$pid = Psync_Sync_Pedidos::pedidosid( $pedido );
		$ref = (string) $pedido->get_meta( Psync_Sync_Pedidos::META_REF );
		if ( '' === $pid ) {
			$pedido->add_order_note( 'Atención: elimina en Perseo el pedido ' . $ref . ' (ya se facturó desde la tienda) para no facturarlo dos veces.' );
			$pedido->save();
			return;
		}
		try {
			( new Psync_Api() )->eliminar_pedido( $pid );
			$pedido->update_meta_data( '_psync_pedido_eliminado', 1 );
			$pedido->add_order_note( 'Pedido ' . ( '' !== $ref ? $ref : '#' . $pid ) . ' eliminado de Perseo: ya se facturó desde la tienda.' );
		} catch ( Psync_Exception $e ) {
			$pedido->add_order_note( 'Atención: no se pudo eliminar en Perseo el pedido ' . ( '' !== $ref ? $ref : '#' . $pid ) . ' (' . $e->getMessage() . '). Elimínalo a mano para no facturarlo dos veces.' );
		}
		$pedido->save();
	}

	/** Revisa los pedidos enviados a Perseo y sin factura en la tienda: ¿los facturaron allá? */
	public static function revisar_facturados_en_perseo( $limite = 30 ) {
		$ids = wc_get_orders(
			array(
				'status'       => array( 'on-hold', 'processing', 'pending' ),
				'type'         => 'shop_order',
				'limit'        => $limite,
				'return'       => 'ids',
				'date_created' => '>' . ( time() - 60 * DAY_IN_SECONDS ),
				'meta_key'     => Psync_Sync_Pedidos::META_ESTADO, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'   => 'enviado', // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		$n = 0;
		foreach ( $ids as $id ) {
			$pedido = wc_get_order( $id );
			if ( ! $pedido || self::facturada( $pedido ) ) {
				continue;
			}
			$info = self::facturada_en_perseo( $pedido );
			if ( $info ) {
				self::marcar_facturada_en_perseo( $pedido, $info );
				$n++;
			}
		}
		return $n;
	}

	/** Marca como facturados (sin enviar nada) los pedidos pagados anteriores a una fecha. */
	public static function marcar_anteriores( $fecha ) {
		$ids = wc_get_orders(
			array(
				'status'       => array( 'processing', 'completed', 'on-hold' ),
				'type'         => 'shop_order',
				'limit'        => -1,
				'return'       => 'ids',
				'date_created' => '<' . strtotime( $fecha . ' 00:00:00 ' . wp_timezone_string() ),
			)
		);
		$n = 0;
		foreach ( $ids as $id ) {
			$pedido = wc_get_order( $id );
			if ( $pedido && ! self::facturada( $pedido ) ) {
				$pedido->update_meta_data( self::META_ESTADO, 'manual' );
				$pedido->update_meta_data( self::META_FECHA, current_time( 'Y-m-d H:i:s' ) );
				$pedido->save();
				$n++;
			}
		}
		return $n;
	}

	public static function recordar_nota_credito( $order_id ) {
		$pedido = wc_get_order( $order_id );
		if ( $pedido && 'facturada' === $pedido->get_meta( self::META_ESTADO ) ) {
			$pedido->add_order_note( sprintf( 'Atención: este pedido tiene la factura %s en Perseo. Emite la nota de crédito en Perseo para anularla y devolver las existencias.', $pedido->get_meta( self::META_NUMERO ) ) );
		}
	}

	private static function avisar_sin_stock( WC_Order $pedido, $detalle ) {
		if ( ! Psync_Settings::activo( 'avisar_sin_stock' ) ) {
			return;
		}
		wp_mail(
			get_option( 'admin_email' ),
			sprintf( '[%s] Pedido #%s sin existencias en Perseo', wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), $pedido->get_order_number() ),
			sprintf(
				"El pedido #%s no se pudo facturar porque Perseo no tiene existencias suficientes:\n\n%s\n\nProbablemente se vendió en la tienda física mientras el pedido web esperaba factura. Revisa el pedido y contacta al cliente:\n%s",
				$pedido->get_order_number(),
				$detalle,
				$pedido->get_edit_order_url()
			)
		);
	}
}
