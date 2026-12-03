<?php
/**
 * WooCommerce → Perseo: pedidos.
 *
 * Diferencias con el plugin oficial:
 * - clientesid es el ID real del cliente en Perseo (buscado o creado por cédula/RUC).
 * - Se envía el precio realmente cobrado en el pedido, con descuentos de cupones,
 *   no el precio actual del producto.
 * - El envío se puede facturar como un servicio de Perseo.
 * - Incluye pedidos de invitados, funciona con y sin HPOS, y cada pedido se envía y
 *   marca por separado (un error no bloquea a los demás) con reintentos.
 */

defined( 'ABSPATH' ) || exit;

class Psync_Sync_Pedidos {

	const META_ESTADO    = '_psync_estado';      // enviado | error.
	const META_ENVIADO   = '_psync_enviado_en';
	const META_REF       = '_psync_pedido_ref';
	const META_ERROR     = '_psync_error';
	const META_INTENTOS  = '_psync_intentos';
	const META_UUID      = '_psync_uuid';
	const META_RESPUESTA = '_psync_respuesta';
	const META_PEDIDOSID = '_psync_pedidosid';

	public static function iniciar_hooks() {
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'al_cambiar_estado' ), 20, 3 );
	}

	public static function estados() {
		$e = (array) Psync_Settings::get( 'estados_pedido' );
		return $e ? $e : array( 'processing' );
	}

	/** ¿Este pedido se envía a Perseo? (método de pago elegido, sin factura y no marcado «No facturar»). */
	public static function corresponde( WC_Order $pedido ) {
		return Psync_Settings::activo( 'enviar_pedidos' )
			&& in_array( (string) $pedido->get_payment_method(), (array) Psync_Settings::get( 'pedidos_metodos' ), true )
			&& ! Psync_Sync_Facturas::facturada( $pedido )
			&& ! Psync_Catalogos::no_facturar( $pedido )
			&& self::dentro_de_fecha( $pedido );
	}

	/** ID del pedido en Perseo (de la respuesta de pedidos_crear). */
	public static function pedidosid( WC_Order $pedido ) {
		$id = (string) $pedido->get_meta( self::META_PEDIDOSID );
		if ( '' === $id ) {
			$resp = json_decode( (string) $pedido->get_meta( self::META_RESPUESTA ), true );
			$v    = Psync_Sync_Clientes::buscar_clave( $resp, array( 'pedidosid_nuevo', 'pedidosid' ) );
			$id   = null === $v ? '' : (string) $v;
		}
		return $id;
	}

	public static function al_cambiar_estado( $order_id, $de, $a ) {
		if ( ! in_array( $a, self::estados(), true ) ) {
			return;
		}
		$pedido = wc_get_order( $order_id );
		if ( ! $pedido || self::ya_enviado( $pedido ) || ! self::corresponde( $pedido ) ) {
			return;
		}
		Psync_Scheduler::encolar( 'psync_enviar_pedido', array( (int) $order_id ) );
	}

	private static function dentro_de_fecha( WC_Order $pedido ) {
		$desde = (string) Psync_Settings::get( 'pedidos_desde' );
		if ( '' === $desde || ! $pedido->get_date_created() ) {
			return true;
		}
		return $pedido->get_date_created()->date( 'Y-m-d' ) >= $desde;
	}

	public static function ya_enviado( WC_Order $pedido ) {
		if ( 'enviado' === $pedido->get_meta( self::META_ESTADO ) ) {
			return true;
		}
		// Marca del plugin oficial (escribía «EnviadoPerseo» en el post del pedido).
		$post = get_post( $pedido->get_id() );
		return $post && 'EnviadoPerseo' === $post->post_content;
	}

	/** Tarea de Action Scheduler. */
	public static function tarea_enviar( $order_id ) {
		$pedido = wc_get_order( (int) $order_id );
		if ( $pedido && Psync_Settings::activo( 'enviar_pedidos' ) ) {
			self::enviar( $pedido );
		}
		Psync_Logger::guardar();
	}

	/** Revisión periódica: envía los pedidos pendientes y reintenta los que fallaron. */
	public static function enviar_pendientes( array $args = array() ) {
		if ( ! Psync_Settings::activo( 'enviar_pedidos' ) ) {
			return 'El envío de pedidos está desactivado.';
		}
		$consulta = array(
			'status'  => self::estados(),
			'type'    => 'shop_order',
			'limit'   => 100,
			'orderby' => 'date',
			'order'   => 'ASC',
			'return'  => 'ids',
		);
		$desde = (string) Psync_Settings::get( 'pedidos_desde' );
		if ( '' !== $desde ) {
			$consulta['date_created'] = '>=' . strtotime( $desde . ' 00:00:00 ' . wp_timezone_string() );
		}

		$max     = max( 1, (int) Psync_Settings::get( 'max_intentos' ) );
		$inicio  = microtime( true );
		$pagina  = 1;
		$ok      = 0;
		$fallos  = 0;
		$agotados = 0;
		do {
			$consulta['page'] = $pagina;
			$ids              = wc_get_orders( $consulta );
			foreach ( $ids as $id ) {
				$pedido = wc_get_order( $id );
				if ( ! $pedido || self::ya_enviado( $pedido ) || ! self::corresponde( $pedido ) ) {
					continue;
				}
				if ( (int) $pedido->get_meta( self::META_INTENTOS ) >= $max ) {
					$agotados++;
					continue;
				}
				$r = self::enviar( $pedido );
				$r['ok'] ? $ok++ : $fallos++;
				if ( microtime( true ) - $inicio > 200 ) {
					break 2;
				}
			}
			$pagina++;
		} while ( count( $ids ) === $consulta['limit'] && $pagina <= 20 );

		$msg = sprintf( '%d enviados, %d con error.', $ok, $fallos );
		if ( $agotados ) {
			$msg .= sprintf( ' %d sin reintentos automáticos (reenvíalos desde el pedido).', $agotados );
		}
		return $msg;
	}

	/**
	 * Envía un pedido a Perseo.
	 *
	 * @param bool $manual Si es un reenvío manual (ignora el límite de intentos y la fecha).
	 * @return array{ok:bool,mensaje:string}
	 */
	public static function enviar( WC_Order $pedido, $manual = false ) {
		$id = $pedido->get_id();
		if ( self::ya_enviado( $pedido ) ) {
			return array(
				'ok'      => true,
				'mensaje' => 'El pedido ya estaba enviado.',
			);
		}
		if ( ! Psync_Lock::adquirir( 'pedido_' . $id, 300 ) ) {
			return array(
				'ok'      => false,
				'mensaje' => 'El pedido se está enviando en este momento.',
			);
		}

		try {
			$cliente = Psync_Sync_Clientes::resolver_para_pedido( $pedido );
			$armado  = self::construir( $pedido, $cliente );
			$resp    = ( new Psync_Api() )->crear_pedido( $armado['pedido'] );

			$ref = Psync_Sync_Clientes::buscar_clave( $resp, array( 'pedidos_codigo', 'pedidosid_nuevo', 'pedidosid', 'pedido', 'codigo', 'id' ) );
			$pid = Psync_Sync_Clientes::buscar_clave( $resp, array( 'pedidosid_nuevo', 'pedidosid' ) );
			$pedido->update_meta_data( self::META_PEDIDOSID, null === $pid ? '' : (string) $pid );
			$pedido->update_meta_data( self::META_ESTADO, 'enviado' );
			$pedido->update_meta_data( self::META_ENVIADO, time() );
			$pedido->update_meta_data( self::META_REF, null === $ref ? '' : (string) $ref );
			$pedido->update_meta_data( self::META_RESPUESTA, Psync_Api::recortar( wp_json_encode( $resp ), 1000 ) );
			$pedido->delete_meta_data( self::META_ERROR );
			$nota = 'Pedido enviado a Perseo' . ( null !== $ref ? ' (ref. ' . $ref . ')' : '' ) . ' con el cliente ' . $cliente['clientesid'] . '.';
			if ( $armado['avisos'] ) {
				$nota .= ' Avisos: ' . implode( ' ', $armado['avisos'] );
			}
			$pedido->add_order_note( $nota );
			$pedido->save();
			Psync_Logger::info( 'pedidos', sprintf( 'Pedido #%s enviado a Perseo%s.', $pedido->get_order_number(), null !== $ref ? ' (ref. ' . $ref . ')' : '' ) );
			$res = array(
				'ok'      => true,
				'mensaje' => $nota,
			);
		} catch ( Throwable $e ) {
			$intentos = (int) $pedido->get_meta( self::META_INTENTOS ) + 1;
			$pedido->update_meta_data( self::META_ESTADO, 'error' );
			$pedido->update_meta_data( self::META_ERROR, $e->getMessage() );
			$pedido->update_meta_data( self::META_INTENTOS, $intentos );
			// No llenar el historial de notas: solo el primer error y los manuales.
			if ( 1 === $intentos || $manual ) {
				$pedido->add_order_note( 'Error al enviar a Perseo: ' . $e->getMessage() );
			}
			$pedido->save();
			Psync_Logger::error( 'pedidos', sprintf( 'Pedido #%s: %s', $pedido->get_order_number(), $e->getMessage() ) );
			$res = array(
				'ok'      => false,
				'mensaje' => $e->getMessage(),
			);
		} finally {
			Psync_Lock::liberar( 'pedido_' . $id );
		}
		return $res;
	}

	/**
	 * Arma el pedido con la misma estructura que espera pedidos_crear.
	 *
	 * @return array{pedido:array,avisos:string[]}
	 */
	public static function construir( WC_Order $pedido, array $cliente ) {
		$s      = Psync_Settings::todos();
		$armado = self::lineas( $pedido );
		$lineas = $armado['lineas'];
		$avisos = $armado['avisos'];

		$totales  = self::totales( $lineas );
		$detalles = array();
		foreach ( $lineas as $l ) {
			$precio_iva = $l['precio'] * ( 1 + $l['iva'] / 100 );
			// pedidos_crear: «respetar el tipo de dato» → números, no texto.
			$detalles[] = array(
				'pedidosid'          => '',
				'productosid'        => is_numeric( $l['productosid'] ) ? (int) $l['productosid'] : $l['productosid'],
				'cantidaddigitada'   => $l['cantidad'],
				'precio'             => round( $l['precio'], 6 ),
				'iva'                => $l['iva'],
				'precioiva'          => round( $precio_iva, 6 ),
				'centros_costosid'   => (int) $s['centros_costosid'],
				'medidasid'          => isset( $l['medidasid'] ) ? (int) $l['medidasid'] : (int) $s['medidasid'],
				'almacenesid'        => (int) $s['almacenesid'],
				'cantidad'           => $l['cantidad'],
				'cantidadfactor'     => 1,
				'preciovisible'      => round( $precio_iva, 6 ),
				'descuento'          => round( $l['descuento'], 2 ),
				'informacion'        => '',
				'informaciondetalle' => '',
			);
		}

		// Diferencia con el total del pedido (redondeos, cargos no incluidos…).
		$diferencia = abs( (float) $totales['total'] - (float) $pedido->get_total() );
		if ( $diferencia > 0.05 ) {
			$avisos[] = sprintf( 'El total calculado para Perseo (%s) difiere del total del pedido (%s).', $totales['total'], wc_format_decimal( $pedido->get_total(), 2 ) );
		}

		$uuid = (string) $pedido->get_meta( self::META_UUID );
		if ( '' === $uuid ) {
			$uuid = wp_generate_uuid4();
			$pedido->update_meta_data( self::META_UUID, $uuid );
		}

		$fecha       = $pedido->get_date_created() ? $pedido->get_date_created()->date( 'Ymd' ) : current_time( 'Ymd' );
		$metodo      = $pedido->get_payment_method_title() ? $pedido->get_payment_method_title() : $pedido->get_payment_method();
		$observacion = 'Método de pago: ' . ( $metodo ? $metodo : 'N/D' );
		if ( $pedido->get_shipping_method() ) {
			$observacion .= ' | Envío: ' . $pedido->get_shipping_method();
		}
		if ( $pedido->get_customer_note() ) {
			$observacion .= ' | Nota: ' . $pedido->get_customer_note();
		}

		$t        = array_map( 'floatval', $totales );
		$cabecera = array(
			'pedidosid'            => '',
			'pedido_wp_id'         => $pedido->get_id(),
			'emision'              => $fecha,
			'pedidos_codigo'       => '',
			'forma_pago_empresaid' => self::forma_pago( $pedido->get_payment_method() ),
			'facturadoresid'       => (int) $s['facturadoresid'],
			'clientesid'           => is_numeric( $cliente['clientesid'] ) ? (int) $cliente['clientesid'] : $cliente['clientesid'],
			'razonsocial'          => $cliente['razonsocial'],
			'almacenesid'          => (int) $s['almacenesid'],
			'centros_costosid'     => (int) $s['centros_costosid'],
			'vendedoresid'         => (int) $s['vendedoresid'],
			'tarifasid'            => (int) $s['tarifasid_pedido'],
			'documentosid'         => 0,
			'promocionesid'        => 0,
			'estado'               => 0,
			'ecommerceid'          => 1, // Pedido que viene del ecommerce.
			'origen'               => '0',
			'concepto'             => self::corto( 'PEDIDO #' . $pedido->get_order_number() . ' WOOCOMMERCE', 150 ),
			'observacion'          => self::corto( wp_strip_all_tags( $observacion ), 150 ),
			'subtotal'             => $t['subtotal'],
			'subtotalsiniva'       => $t['subtotalNetoSinIva'],
			'subtotalconiva'       => $t['subtotalNetoConIva'],
			'subtotalconiva2'      => $t['subtotalNetoIva5'],
			'total_descuento'      => $t['descuentoTotal'],
			'subtotalneto'         => $t['subtotalNeto'],
			'total_iva'            => $t['totalIVA'],
			'total_iva2'           => $t['totalIVA5'],
			'total'                => $t['total'],
			'usuariocreacion'      => 'WOOCOMMERCE',
			'usuario_creacion'     => 'WOOCOMMERCE',
			'usuariomodificacion'  => 'WOOCOMMERCE',
			'dispositivo'          => 'API',
			'fechacreacion'        => $fecha,
			'uuid'                 => $uuid,
			'uui'                  => $uuid, // Nombre que usa el plugin oficial.
			'detalles'             => $detalles,
		);
		foreach ( array( 'empresaid', 'usuarioid' ) as $k ) {
			if ( '' !== trim( (string) $s[ $k ] ) ) {
				$cabecera[ $k ] = (int) $s[ $k ];
			}
		}

		return array(
			'pedido' => apply_filters( 'psync_payload_pedido', $cabecera, $pedido, $cliente ),
			'avisos' => $avisos,
		);
	}

	/**
	 * Líneas del pedido tal como se cobraron: precio unitario sin IVA antes de descuentos,
	 * % de descuento (cupones), % de IVA y, si se configuró, el envío como servicio.
	 * La usan tanto los pedidos como las facturas.
	 *
	 * @return array{lineas:array,avisos:string[]}
	 */
	public static function lineas( WC_Order $pedido, $estricto = false ) {
		$lineas = array();
		$avisos = array();

		foreach ( $pedido->get_items( 'line_item' ) as $item_id => $item ) {
			/** @var WC_Order_Item_Product $item */
			$cant_original = (float) $item->get_quantity();
			$cantidad      = $cant_original + (float) $pedido->get_qty_refunded_for_item( $item_id );
			if ( $cantidad <= 0 || $cant_original <= 0 ) {
				continue;
			}
			$producto = $item->get_product();
			$pid      = Psync_Sync_Productos::perseo_id_de( $producto );
			if ( '' === $pid ) {
				throw new Psync_Exception( sprintf( 'El producto «%s» no está vinculado a Perseo (no tiene PERSEOID). Vincúlalo o sincroniza los productos.', $item->get_name() ) );
			}
			$subtotal = (float) $item->get_subtotal(); // Antes de descuentos, sin el IVA cobrado por WooCommerce.
			$total    = (float) $item->get_total();    // Después de descuentos.
			$iva      = self::tasa_iva( $producto, (float) $item->get_subtotal_tax(), $subtotal );
			list( $subtotal, $total ) = self::bases( $subtotal, (float) $item->get_subtotal_tax(), $total, (float) $item->get_total_tax(), $iva );
			$lineas[] = array(
				'productosid' => $pid,
				'nombre'      => $item->get_name(),
				'cantidad'    => $cantidad,
				'precio'      => $subtotal / $cant_original,
				'descuento'   => $subtotal > 0 ? max( 0, ( $subtotal - $total ) / $subtotal * 100 ) : 0,
				'iva'         => $iva,
				'servicio'    => false,
				'medidasid'   => self::medida_de( $producto ),
			);
		}

		if ( empty( $lineas ) ) {
			throw new Psync_Exception( 'El pedido no tiene productos para enviar.' );
		}

		// Envío: cada método de envío del pedido se factura con su servicio de Perseo
		// (Pedidos y clientes → Envíos), por el valor cobrado en la tienda.
		foreach ( $pedido->get_items( 'shipping' ) as $item ) {
			/** @var WC_Order_Item_Shipping $item */
			$envio = (float) $item->get_total();
			if ( $envio <= 0 ) {
				continue; // Envío gratis o retiro en tienda.
			}
			$impuesto   = (float) $item->get_total_tax();
			$codigo     = Psync_Catalogos::codigo_envio( $item );
			$prod_envio = '' !== $codigo ? Psync_Catalogos::producto_envio( $codigo ) : null;
			if ( ! $prod_envio ) {
				$falta = '' === $codigo
						? sprintf( 'El envío «%s» (%s) no tiene servicio de Perseo: asígnalo en Pedidos y clientes → Envíos.', $item->get_name(), wc_format_decimal( $envio + $impuesto, 2 ) )
						: sprintf( 'El código de envío «%s» no se encontró en Perseo (revisa el código o que el servicio tenga ecommerce «Visible»).', $codigo );
				// Al facturar, un envío sin servicio detiene la factura (quedaría por menos de lo cobrado).
				if ( $estricto ) {
					throw new Psync_Exception( $falta );
				}
				$avisos[] = $falta;
				continue;
			}
			$iva_cobrado = self::redondear_tasa( $impuesto / $envio * 100 );
			$iva_envio   = null !== $prod_envio[2] ? $prod_envio[2] : self::iva_en_perseo( $prod_envio[0] );
			$iva_envio   = null === $iva_envio ? $iva_cobrado : $iva_envio;
			list( $base ) = self::bases( $envio, $impuesto, $envio, $impuesto, $iva_envio );
			$lineas[] = array(
				'productosid' => $prod_envio[0],
				'nombre'      => 'Envío: ' . $item->get_name(),
				'cantidad'    => 1,
				'precio'      => $base,
				'descuento'   => 0,
				'iva'         => $iva_envio,
				'servicio'    => true,
				'medidasid'   => (int) Psync_Settings::get( 'medidasid' ),
			);
		}
		foreach ( $pedido->get_fees() as $fee ) {
			$avisos[] = sprintf( 'El cargo «%s» (%s) no se incluyó.', $fee->get_name(), wc_format_decimal( $fee->get_total(), 2 ) );
		}

		return array(
			'lineas' => $lineas,
			'avisos' => $avisos,
		);
	}

	/**
	 * Bases sin IVA para Perseo. Si WooCommerce cobró el mismo IVA que tiene el producto en
	 * Perseo, se usan tal cual. Si no (impuestos desactivados en la tienda, o el producto con otra
	 * clase de impuesto), se desglosa lo que pagó el cliente con el IVA de Perseo: así la factura
	 * suma exactamente lo cobrado.
	 *
	 * @return float[] [subtotal, total] sin IVA.
	 */
	public static function bases( $subtotal, $subtotal_iva, $total, $total_iva, $iva ) {
		$cobrado = $subtotal > 0 ? self::redondear_tasa( $subtotal_iva / $subtotal * 100 ) : (float) $iva;
		if ( abs( $cobrado - (float) $iva ) < 0.01 ) {
			return array( $subtotal, $total );
		}
		$factor = 1 + (float) $iva / 100;
		return array( ( $subtotal + $subtotal_iva ) / $factor, ( $total + $total_iva ) / $factor );
	}

	/** % de IVA de un producto de Perseo (para el servicio de envío), cacheado un día. */
	private static function iva_en_perseo( $productosid ) {
		$clave = 'psync_iva_' . md5( (string) $productosid );
		$c     = get_transient( $clave );
		if ( is_numeric( $c ) ) {
			return (float) $c;
		}
		try {
			$p = ( new Psync_Api() )->producto( $productosid );
		} catch ( Psync_Exception $e ) {
			return null;
		}
		if ( ! $p || ! isset( $p['porcentajeiva'] ) || ! is_numeric( $p['porcentajeiva'] ) ) {
			return null;
		}
		set_transient( $clave, (float) $p['porcentajeiva'], DAY_IN_SECONDS );
		return (float) $p['porcentajeiva'];
	}

	/** Unidad de venta del producto en Perseo (unidadventa), o la configurada. */
	public static function medida_de( $producto ) {
		if ( $producto instanceof WC_Product ) {
			$m = $producto->get_meta( Psync_Sync_Productos::META_MEDIDA );
			if ( '' === $m && $producto->get_parent_id() ) {
				$padre = wc_get_product( $producto->get_parent_id() );
				$m     = $padre ? $padre->get_meta( Psync_Sync_Productos::META_MEDIDA ) : '';
			}
			if ( is_numeric( $m ) && (int) $m > 0 ) {
				return (int) $m;
			}
		}
		return (int) Psync_Settings::get( 'medidasid' );
	}

	/** % de IVA de la línea: el de Perseo si se conoce; si no, el cobrado en el pedido. */
	private static function tasa_iva( $producto, $impuesto, $base ) {
		if ( $producto instanceof WC_Product ) {
			$iva = $producto->get_meta( Psync_Sync_Productos::META_IVA );
			if ( '' === $iva && $producto->get_parent_id() ) {
				$padre = wc_get_product( $producto->get_parent_id() );
				$iva   = $padre ? $padre->get_meta( Psync_Sync_Productos::META_IVA ) : '';
			}
			if ( is_numeric( $iva ) ) {
				return (float) $iva;
			}
		}
		return $base > 0 ? self::redondear_tasa( $impuesto / $base * 100 ) : 0.0;
	}

	/** Redondea a una tasa conocida (0, 5, 8, 12, 13, 14, 15) si está cerca. */
	public static function redondear_tasa( $tasa ) {
		foreach ( array( 0, 5, 8, 12, 13, 14, 15 ) as $t ) {
			if ( abs( $tasa - $t ) < 0.3 ) {
				return (float) $t;
			}
		}
		return round( $tasa, 2 );
	}

	/** Mismo cálculo de totales que el plugin oficial, separando IVA 5% del resto. */
	public static function totales( array $lineas, $decimales = 3 ) {
		$t = array(
			'subtotal'           => 0.0,
			'descuentoTotal'     => 0.0,
			'subtotalNetoConIva' => 0.0,
			'subtotalNetoIva5'   => 0.0,
			'subtotalNetoSinIva' => 0.0,
			'totalIVA'           => 0.0,
			'totalIVA5'          => 0.0,
			'total'              => 0.0,
		);
		foreach ( $lineas as $l ) {
			$bruto     = $l['cantidad'] * $l['precio'];
			$descuento = $bruto * ( $l['descuento'] / 100 );
			$neto      = $bruto - $descuento;
			$iva       = $neto * ( $l['iva'] / 100 );

			$t['subtotal']       += $bruto;
			$t['descuentoTotal'] += $descuento;
			if ( $l['iva'] > 0 ) {
				if ( abs( $l['iva'] - 5 ) < 0.001 ) {
					$t['subtotalNetoIva5'] += $neto;
					$t['totalIVA5']        += $iva;
				} else {
					$t['subtotalNetoConIva'] += $neto;
					$t['totalIVA']           += $iva;
				}
			} else {
				$t['subtotalNetoSinIva'] += $neto;
			}
			$t['total'] += $neto + $iva;
		}
		$t['subtotalNeto'] = $t['subtotalNetoConIva'] + $t['subtotalNetoIva5'] + $t['subtotalNetoSinIva'];
		if ( null === $decimales ) {
			return $t; // Valores sin redondear (los redondea quien los usa).
		}
		foreach ( $t as $k => $v ) {
			$t[ $k ] = self::num( $v, $decimales );
		}
		return $t;
	}

	/**
	 * Forma de pago de Perseo para un método de WooCommerce, según el mapa del panel
	 * («metodo=forma_pago_empresaid» o «metodo=forma_pago_empresaid|codigo_sri»).
	 *
	 * @return array{0:int,1:string,2:string} forma_pago_empresaid, código SRI y bancoid ('' si no se indicaron).
	 */
	public static function forma_pago_completa( $metodo ) {
		$mapa = (string) Psync_Settings::get( 'mapa_formas_pago' );
		foreach ( preg_split( '/\r\n|\r|\n/', $mapa ) as $linea ) {
			$partes = array_map( 'trim', explode( '=', $linea, 2 ) );
			if ( 2 !== count( $partes ) || '' === $partes[0] || $partes[0] !== $metodo ) {
				continue;
			}
			$valores = array_map( 'trim', explode( '|', $partes[1] ) );
			if ( is_numeric( $valores[0] ) ) {
				return array( (int) $valores[0], isset( $valores[1] ) ? $valores[1] : '', isset( $valores[2] ) ? $valores[2] : '', isset( $valores[3] ) ? $valores[3] : '' );
			}
		}
		return array( (int) Psync_Settings::get( 'forma_pago_empresaid' ), '', '', '' );
	}

	private static function forma_pago( $metodo ) {
		$fp = self::forma_pago_completa( $metodo );
		return $fp[0];
	}

	/** Recorta un texto a la longitud de la columna en Perseo (sin partir caracteres). */
	public static function corto( $texto, $max ) {
		$texto = trim( preg_replace( '/\s+/', ' ', (string) $texto ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $texto, 0, $max, 'UTF-8' ) : substr( $texto, 0, $max );
	}

	/** Número con punto decimal y sin separador de miles (el oficial usaba «1,234.000»). */
	private static function num( $valor, $decimales ) {
		return number_format( round( (float) $valor, $decimales ), $decimales, '.', '' );
	}

	/** Cuenta de pedidos por estado de envío, para el panel. */
	public static function con_error( $limite = 20 ) {
		return wc_get_orders(
			array(
				'limit'      => $limite,
				'type'       => 'shop_order',
				'meta_key'   => self::META_ESTADO, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value' => 'error', // phpcs:ignore WordPress.DB.SlowDBQuery
				'orderby'    => 'date',
				'order'      => 'DESC',
			)
		);
	}
}
