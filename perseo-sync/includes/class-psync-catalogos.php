<?php
/**
 * Listas de Perseo con nombres (cajas, bancos, almacenes, vendedores…) para los ajustes,
 * y autoconfiguración: si en Perseo hay una sola opción, se elige sola; el consumidor final,
 * las formas de pago de cada método y los datos de los clientes nuevos se toman de Perseo.
 */

defined( 'ABSPATH' ) || exit;

class Psync_Catalogos {

	/** tipo => [endpoint, clave del ID]. */
	const TIPOS = array(
		'secuencias'   => array( 'secuencias_consulta', 'secuenciasid' ),
		'cajas'        => array( 'cajas_consulta', 'cajasid' ),
		'bancos'       => array( 'bancos_consulta', 'bancoid' ),
		'almacenes'    => array( 'almacenes_consulta', 'almacenesid' ),
		'facturadores' => array( 'facturadores_consulta', 'facturadoresid' ),
		'vendedores'   => array( 'facturadores_consulta', 'facturadoresid' ),
		'cobradores'   => array( 'facturadores_consulta', 'facturadoresid' ),
		'centros'      => array( 'centrocosto_consulta', 'centros_costosid' ),
		'tarifas'      => array( 'tarifas_consulta', 'tarifasid' ),
		'formas'       => array( 'formapagoempresa_consulta', 'forma_pago_empresaid' ),
		'grupos'       => array( 'clientes_consulta_grupos', 'clientes_gruposid' ),
		'zonas'        => array( 'clientes_consulta_zonas', 'clientes_zonasid' ),
		'rutas'        => array( 'clientes_consulta_rutas', 'rutasid' ),
		'medidas'      => array( 'medidas_consulta', 'medidasid' ),
		'tarjetas'     => array( 'tarjetas_consulta', '' ), // La documentación no muestra el formato: el ID se detecta.
	);

	/** Ajuste => tipo de lista. Si la lista tiene una sola opción y el valor guardado no es válido, se elige sola. */
	const AUTO = array(
		'secuenciasid'         => 'secuencias',
		'cajasid'              => 'cajas',
		'bancoid'              => 'bancos',
		'almacenesid'          => 'almacenes',
		'facturadoresid'       => 'facturadores',
		'vendedoresid'         => 'vendedores',
		'centros_costosid'     => 'centros',
		'tarifasid_pedido'     => 'tarifas',
		'cliente_gruposid'     => 'grupos',
		'cliente_zonasid'      => 'zonas',
		'cliente_rutasid'      => 'rutas',
		'cliente_vendedoresid' => 'vendedores',
		'cliente_cobradoresid' => 'cobradores',
		'cliente_tarifasid'    => 'tarifas',
		'medidasid'            => 'medidas',
	);

	/** Tipo de forma de pago de Perseo que corresponde a cada método de WooCommerce. */
	const TIPO_POR_METODO = array(
		'bacs'   => 'DP', // Transferencia bancaria → Depósito.
		'cheque' => 'CH',
		'cod'    => 'EF', // Contra reembolso → Efectivo.
	);

	const TIPOS_FORMA = array(
		'EF' => 'efectivo',
		'CR' => 'crédito',
		'CH' => 'cheque',
		'TA' => 'tarjeta',
		'DP' => 'depósito / transferencia',
	);

	private static $memo = array();

	/**
	 * Opciones de una lista: ID => nombre. null si Perseo no responde.
	 */
	public static function opciones( $tipo, $refrescar = false ) {
		if ( ! $refrescar && array_key_exists( $tipo, self::$memo ) ) {
			return self::$memo[ $tipo ];
		}
		if ( ! isset( self::TIPOS[ $tipo ] ) || ! Psync_Settings::esta_configurado() ) {
			return null;
		}
		list( $endpoint, $clave ) = self::TIPOS[ $tipo ];
		try {
			$filas = ( new Psync_Api() )->catalogo( $endpoint, $refrescar );
		} catch ( Psync_Exception $e ) {
			Psync_Logger::debug( 'catalogos', $endpoint . ': ' . $e->getMessage() );
			self::$memo[ $tipo ] = null;
			return null;
		}
		if ( '' === $clave && isset( $filas[0] ) && is_array( $filas[0] ) ) {
			foreach ( array_keys( $filas[0] ) as $k ) {
				if ( preg_match( '/id$/i', (string) $k ) ) {
					$clave = $k;
					break;
				}
			}
		}
		$res      = array();
		$marcados = array();
		// Facturadores, vendedores y cobradores salen de la misma lista de agentes, marcados con su rol.
		$roles = array(
			'facturadores' => 'facturador',
			'vendedores'   => 'vendedor',
			'cobradores'   => 'cobrador',
		);
		foreach ( $filas as $f ) {
			if ( ! is_array( $f ) || ! isset( $f[ $clave ] ) ) {
				continue;
			}
			$id = (string) $f[ $clave ];
			if ( 'secuencias' === $tipo && isset( $f['sri_documentoscodigo'] ) && '' !== (string) $f['sri_documentoscodigo'] && '01' !== (string) $f['sri_documentoscodigo'] ) {
				continue; // Solo secuencias de facturas.
			}
			$res[ $id ] = self::etiqueta( $tipo, $f );
			if ( isset( $roles[ $tipo ] ) && ! empty( $f[ $roles[ $tipo ] ] ) ) {
				$marcados[ $id ] = $res[ $id ];
			}
		}
		if ( $marcados ) {
			$res = $marcados; // Si nadie tiene el rol marcado, se muestran todos los agentes.
		}
		self::$memo[ $tipo ] = $res;
		return $res;
	}

	private static function etiqueta( $tipo, array $f ) {
		$nombre = '';
		foreach ( array( 'descripcion', 'nombres', 'nombre' ) as $k ) {
			if ( isset( $f[ $k ] ) && '' !== trim( (string) $f[ $k ] ) ) {
				$nombre = trim( (string) $f[ $k ] );
				break;
			}
		}
		if ( 'secuencias' === $tipo ) {
			$num    = ( isset( $f['establecimiento'] ) ? $f['establecimiento'] : '' ) . '-' . ( isset( $f['puntoemision'] ) ? $f['puntoemision'] : '' );
			$nombre = trim( $num . ' · ' . $nombre, ' ·-' );
			if ( isset( $f['numeroactual'] ) ) {
				$nombre .= sprintf( ' (última: %s)', $f['numeroactual'] );
			}
		}
		if ( 'formas' === $tipo && isset( $f['forma_pago_tipo'] ) ) {
			$t       = strtoupper( (string) $f['forma_pago_tipo'] );
			// «Deposito — depósito / transferencia»; no se repite si el nombre ya lo dice («Efectivo»).
			if ( isset( self::TIPOS_FORMA[ $t ] ) && false === stripos( remove_accents( $nombre ), remove_accents( strtok( self::TIPOS_FORMA[ $t ], ' ' ) ) ) ) {
				$nombre .= ' — ' . self::TIPOS_FORMA[ $t ];
			}
		}
		return '' !== $nombre ? $nombre : '#' . ( isset( $f[ self::TIPOS[ $tipo ][1] ] ) ? $f[ self::TIPOS[ $tipo ][1] ] : '?' );
	}

	// ------------------------------------------------------------------
	// Formas de pago por método de WooCommerce (se guardan como «metodo=forma|sri|banco»).
	// ------------------------------------------------------------------

	/** @return array metodo => [forma, sri, banco] */
	public static function mapa_leer( $texto = null ) {
		$texto = null === $texto ? (string) Psync_Settings::get( 'mapa_formas_pago' ) : (string) $texto;
		$res   = array();
		foreach ( preg_split( '/\r\n|\r|\n/', $texto ) as $linea ) {
			$partes = array_map( 'trim', explode( '=', $linea, 2 ) );
			if ( 2 !== count( $partes ) || '' === $partes[0] ) {
				continue;
			}
			$v                  = array_map( 'trim', explode( '|', $partes[1] ) );
			$res[ $partes[0] ] = array_pad( array_slice( $v, 0, 4 ), 4, '' ); // forma | código SRI | cuenta bancaria | tarjeta.
		}
		return $res;
	}

	public static function mapa_texto( array $mapa ) {
		$lineas = array();
		foreach ( $mapa as $metodo => $v ) {
			if ( '' === (string) $v[0] ) {
				continue;
			}
			$v        = array_pad( array_values( $v ), 4, '' );
			$lineas[] = $metodo . '=' . rtrim( implode( '|', array_slice( $v, 0, 4 ) ), '|' );
		}
		return implode( "\n", $lineas );
	}

	/** Métodos de pago de WooCommerce: id => [título, activo]. */
	public static function metodos_woo() {
		$res = array();
		if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) {
			return $res;
		}
		foreach ( WC()->payment_gateways()->payment_gateways() as $id => $g ) {
			$titulo     = method_exists( $g, 'get_method_title' ) && '' !== $g->get_method_title() ? $g->get_method_title() : $g->get_title();
			$res[ $id ] = array( wp_strip_all_tags( (string) $titulo ), 'yes' === $g->enabled );
		}
		return $res;
	}

	/** Tipo de forma de pago que corresponde a un método de WooCommerce por su ID. */
	public static function tipo_para_metodo( $metodo ) {
		if ( isset( self::TIPO_POR_METODO[ $metodo ] ) ) {
			return self::TIPO_POR_METODO[ $metodo ];
		}
		if ( preg_match( '/deuna|transfer|deposit|banco|bank|pichincha|qr/i', $metodo ) ) {
			return 'DP'; // Pagos que llegan directo a una cuenta bancaria (Deuna, transferencias).
		}
		if ( preg_match( '/cod|efectivo|cash/i', $metodo ) ) {
			return 'EF';
		}
		return 'TA'; // Pasarelas en línea (PayPhone, Datafast, Kushki, PayPal…) = tarjeta.
	}

	/** Primera forma de pago de Perseo de un tipo (EF, TA, DP…). */
	public static function forma_de_tipo( $tipo ) {
		try {
			foreach ( ( new Psync_Api() )->formas_pago() as $id => $f ) {
				if ( $tipo === $f['tipo'] ) {
					return (string) $id;
				}
			}
		} catch ( Psync_Exception $e ) {
			return '';
		}
		return '';
	}

	// ------------------------------------------------------------------
	// Consumidor final, producto de envío y cliente modelo.
	// ------------------------------------------------------------------

	/** clientesid del cliente 9999999999999, o ''. */
	public static function buscar_consumidor_final() {
		try {
			foreach ( ( new Psync_Api() )->clientes( array( 'identificacion' => '9999999999999' ) ) as $c ) {
				if ( isset( $c['identificacion'], $c['clientesid'] ) && '9999999999999' === trim( (string) $c['identificacion'] ) ) {
					return (string) $c['clientesid'];
				}
			}
		} catch ( Psync_Exception $e ) {
			return '';
		}
		return '';
	}

	/** Un cliente de Perseo por ID o por cédula/RUC (cacheado un día). */
	public static function cliente( $valor ) {
		$valor = trim( (string) $valor );
		if ( '' === $valor ) {
			return null;
		}
		$clave = 'psync_cli_' . md5( $valor );
		$c     = get_transient( $clave );
		if ( is_array( $c ) ) {
			return $c ? $c : null;
		}
		$por_ident = ctype_digit( $valor ) && strlen( $valor ) >= 10;
		try {
			$lista = ( new Psync_Api() )->clientes( $por_ident ? array( 'identificacion' => $valor ) : array( 'clienteid' => $valor ) );
		} catch ( Psync_Exception $e ) {
			return null; // Sin caché: se reintenta.
		}
		$res = array();
		foreach ( $lista as $fila ) {
			$coincide = $por_ident ? ( isset( $fila['identificacion'] ) && trim( (string) $fila['identificacion'] ) === $valor ) : ( isset( $fila['clientesid'] ) && (string) $fila['clientesid'] === $valor );
			if ( $coincide ) {
				$res = $fila;
				break;
			}
		}
		set_transient( $clave, $res, $res ? DAY_IN_SECONDS : 10 * MINUTE_IN_SECONDS );
		return $res ? $res : null;
	}

	/**
	 * Valores que se copian del cliente modelo a los clientes nuevos: los que clientes_consulta devuelve.
	 *
	 * @return array clave del payload => valor (solo los que vienen con dato).
	 */
	public static function valores_cliente_modelo() {
		$modelo = trim( (string) Psync_Settings::get( 'cliente_modelo' ) );
		$c      = self::cliente( '' !== $modelo ? $modelo : Psync_Settings::get( 'consumidor_final_id' ) );
		if ( ! $c ) {
			return array();
		}
		$res = array();
		foreach ( array( 'codigocontable', 'clientes_gruposid', 'clientes_zonasid', 'clientes_rutasid', 'vendedoresid', 'cobradoresid', 'tarifasid', 'forma_pago_empresaid' ) as $k ) {
			if ( isset( $c[ $k ] ) && '' !== trim( (string) $c[ $k ] ) && '0' !== (string) $c[ $k ] ) {
				$res[ $k ] = 'codigocontable' === $k ? (string) $c[ $k ] : (int) $c[ $k ];
			}
		}
		return $res;
	}

	/**
	 * Producto de Perseo para el envío, a partir de lo escrito en el ajuste (código o ID).
	 *
	 * @return array|null [productosid, descripcion, iva|null]
	 */
	public static function producto_envio( $codigo = null ) {
		$valor = trim( (string) ( null === $codigo ? Psync_Settings::get( 'envio_productosid' ) : $codigo ) );
		if ( '' === $valor ) {
			return null;
		}
		$clave = 'psync_envio_' . md5( $valor );
		$c     = get_transient( $clave );
		if ( is_array( $c ) ) {
			return $c;
		}
		$api = new Psync_Api();
		$p   = null;
		try {
			$p = $api->producto_por_codigo( $valor );
			if ( ! $p && ctype_digit( $valor ) ) {
				$p = $api->producto( $valor );
			}
		} catch ( Psync_Exception $e ) {
			$p = null;
		}
		if ( $p && isset( $p['productosid'] ) ) {
			$res = array( (string) $p['productosid'], isset( $p['descripcion'] ) ? (string) $p['descripcion'] : '', isset( $p['porcentajeiva'] ) && is_numeric( $p['porcentajeiva'] ) ? (float) $p['porcentajeiva'] : null );
			set_transient( $clave, $res, DAY_IN_SECONDS );
			return $res;
		}
		// No se encontró (p. ej. el servicio no está visible en ecommerce): si es un número, se usa como ID.
		return ctype_digit( $valor ) ? array( $valor, '', null ) : null;
	}

	// ------------------------------------------------------------------
	// Envíos: cada método de envío de la tienda → servicio de Perseo (código).
	// ------------------------------------------------------------------

	/**
	 * Métodos de envío configurados en las zonas de WooCommerce.
	 *
	 * @return array clave «metodo:instancia» => [zona, título, costo, activo]
	 */
	public static function metodos_envio() {
		$res = array();
		if ( ! class_exists( 'WC_Shipping_Zones' ) ) {
			return $res;
		}
		$zonas   = WC_Shipping_Zones::get_zones();
		$resto   = new WC_Shipping_Zone( 0 );
		$zonas[] = array(
			'zone_name'        => $resto->get_zone_name(),
			'shipping_methods' => $resto->get_shipping_methods(),
		);
		foreach ( $zonas as $z ) {
			foreach ( (array) $z['shipping_methods'] as $m ) {
				$costo = method_exists( $m, 'get_option' ) ? (string) $m->get_option( 'cost', '' ) : '';
				$res[ $m->id . ':' . $m->instance_id ] = array(
					(string) $z['zone_name'],
					wp_strip_all_tags( (string) $m->get_title() ),
					'free_shipping' === $m->id ? 'Gratis' : $costo,
					'yes' === $m->enabled,
				);
			}
		}
		return $res;
	}

	/** @return array «metodo:instancia» => código de Perseo */
	public static function mapa_envios() {
		$res = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) Psync_Settings::get( 'mapa_envios' ) ) as $linea ) {
			$p = array_map( 'trim', explode( '=', $linea, 2 ) );
			if ( 2 === count( $p ) && '' !== $p[0] && '' !== $p[1] ) {
				$res[ $p[0] ] = $p[1];
			}
		}
		return $res;
	}

	/** Código de Perseo para un envío del pedido: el de su método o el de por defecto. */
	public static function codigo_envio( WC_Order_Item_Shipping $item ) {
		$mapa  = self::mapa_envios();
		$clave = $item->get_method_id() . ':' . $item->get_instance_id();
		if ( isset( $mapa[ $clave ] ) ) {
			return $mapa[ $clave ];
		}
		return trim( (string) Psync_Settings::get( 'envio_productosid' ) );
	}

	/** Texto bajo un código: «✔ Envío Quito · IVA 15%» o el error. */
	public static function resumen_codigo( $codigo ) {
		if ( '' === trim( (string) $codigo ) ) {
			return '';
		}
		$p = self::producto_envio( $codigo );
		if ( ! $p ) {
			return '<span class="psync-error">No se encontró en Perseo</span>';
		}
		if ( '' === $p[1] ) {
			return '<span class="psync-aviso">ID ' . esc_html( $p[0] ) . ' sin confirmar</span>';
		}
		return '✔ ' . esc_html( $p[1] ) . ( null !== $p[2] ? ' <span class="psync-gris">· IVA ' . esc_html( wc_format_decimal( $p[2] ) ) . '%</span>' : '' );
	}

	// ------------------------------------------------------------------
	// Autoconfiguración.
	// ------------------------------------------------------------------

	/**
	 * Completa lo que se puede deducir de Perseo sin preguntar. No cambia valores válidos.
	 *
	 * @return string[] Qué se configuró (para mostrarlo).
	 */
	public static function autoconfigurar() {
		if ( ! Psync_Settings::esta_configurado() ) {
			return array();
		}
		$s       = Psync_Settings::todos();
		$cambios = array();
		$notas   = array();

		foreach ( self::AUTO as $clave => $tipo ) {
			$opc = self::opciones( $tipo );
			if ( ! is_array( $opc ) || 1 !== count( $opc ) ) {
				continue;
			}
			$actual = trim( (string) $s[ $clave ] );
			if ( '' !== $actual && isset( $opc[ $actual ] ) ) {
				continue;
			}
			$id               = (string) array_key_first( $opc );
			$cambios[ $clave ] = $id;
			$notas[]          = sprintf( '%s: «%s» (es la única en Perseo).', self::nombre_ajuste( $clave ), $opc[ $id ] );
		}

		// Consumidor final.
		$cf = trim( (string) $s['consumidor_final_id'] );
		if ( '' === $cf || ! self::cliente( $cf ) ) {
			$id = self::buscar_consumidor_final();
			if ( '' !== $id && $id !== $cf ) {
				$cambios['consumidor_final_id'] = $id;
				$notas[]                       = 'Cliente «Consumidor final»: encontrado en Perseo.';
			}
		}

		// Formas de pago de los métodos activos que todavía no tienen una.
		$mapa = self::mapa_leer( $s['mapa_formas_pago'] );
		$antes = $mapa;
		foreach ( self::metodos_woo() as $metodo => $info ) {
			if ( ! $info[1] || ( isset( $mapa[ $metodo ] ) && '' !== $mapa[ $metodo ][0] ) ) {
				continue;
			}
			$tipo  = self::tipo_para_metodo( $metodo );
			$forma = self::forma_de_tipo( $tipo );
			if ( '' !== $forma ) {
				$mapa[ $metodo ] = array( $forma, '', '', '' );
				$formas          = self::opciones( 'formas' );
				$notas[]         = sprintf( 'Forma de pago de «%s»: «%s». Revísala abajo.', $info[0], isset( $formas[ $forma ] ) ? $formas[ $forma ] : $forma );
			}
		}
		if ( $mapa !== $antes ) {
			$cambios['mapa_formas_pago'] = self::mapa_texto( $mapa );
		}

		if ( $cambios ) {
			Psync_Settings::guardar( $cambios );
			Psync_Logger::info( 'ajustes', 'Configurado automáticamente desde Perseo: ' . implode( ' ', $notas ) );
		}
		return $notas;
	}

	/** Tipo de una forma de pago de Perseo (EF, TA, DP…), o ''. */
	public static function tipo_forma( $forma_id ) {
		try {
			$formas = ( new Psync_Api() )->formas_pago();
		} catch ( Psync_Exception $e ) {
			return '';
		}
		return isset( $formas[ (int) $forma_id ] ) ? (string) $formas[ (int) $forma_id ]['tipo'] : '';
	}

	/** ¿Hay métodos que se registran como depósito sin cuenta propia ni cuenta por defecto? */
	public static function falta_banco() {
		if ( '' !== trim( (string) Psync_Settings::get( 'bancoid' ) ) ) {
			return false;
		}
		if ( 'DP' === self::tipo_forma( Psync_Settings::get( 'forma_pago_empresaid' ) ) ) {
			return true;
		}
		foreach ( self::mapa_leer() as $v ) {
			if ( '' === $v[2] && 'DP' === self::tipo_forma( $v[0] ) ) {
				return true;
			}
		}
		return false;
	}

	const COBROS = array(
		'transferencia' => 'Transferencia o depósito',
		'efectivo'      => 'Contra reembolso (efectivo)',
		'pasarela'      => 'Pagado en línea',
		'no_facturar'   => 'No facturar este pedido',
	);

	/** Cómo se cobró el pedido: lo elegido en el pedido o, si no, según su método de pago. */
	public static function cobro_de_pedido( WC_Order $pedido ) {
		$c = (string) $pedido->get_meta( '_psync_cobro' );
		if ( isset( self::COBROS[ $c ] ) ) {
			return $c;
		}
		$metodo = (string) $pedido->get_payment_method();
		if ( 'bacs' === $metodo ) {
			return 'transferencia';
		}
		if ( 'cod' === $metodo ) {
			return 'efectivo';
		}
		return '' === $metodo ? 'efectivo' : 'pasarela';
	}

	public static function no_facturar( WC_Order $pedido ) {
		return 'no_facturar' === (string) $pedido->get_meta( '_psync_cobro' );
	}

	/**
	 * Forma de pago de Perseo, cuenta bancaria y tarjeta para el cobro del pedido.
	 *
	 * @return array{cobro:string,forma:int,sri:string,tipo:string,banco:string,tarjeta:string,comprobante:string}
	 */
	public static function pago_de_pedido( WC_Order $pedido ) {
		$cobro = self::cobro_de_pedido( $pedido );
		// Transferencia y efectivo usan la forma de «bacs» y «cod» (o la primera de su tipo en Perseo);
		// los pagos en línea, la del método con que se pagó.
		$metodo = 'transferencia' === $cobro ? 'bacs' : ( 'efectivo' === $cobro ? 'cod' : (string) $pedido->get_payment_method() );
		$mapa   = self::mapa_leer();
		if ( isset( $mapa[ $metodo ] ) && '' !== $mapa[ $metodo ][0] ) {
			$fp = $mapa[ $metodo ];
		} else {
			$tipo = array(
				'transferencia' => 'DP',
				'efectivo'      => 'EF',
			);
			$id   = isset( $tipo[ $cobro ] ) ? self::forma_de_tipo( $tipo[ $cobro ] ) : '';
			$fp   = array( '' !== $id ? $id : (string) Psync_Settings::get( 'forma_pago_empresaid' ), '', '', '' );
		}
		$propia = 'transferencia' === $cobro ? (string) $pedido->get_meta( '_psync_bancoid' ) : '';
		$banco  = '' !== $propia ? $propia : ( '' !== (string) $fp[2] ? (string) $fp[2] : trim( (string) Psync_Settings::get( 'bancoid' ) ) );
		return array(
			'cobro'       => $cobro,
			'forma'       => (int) $fp[0],
			'sri'         => (string) $fp[1],
			'tipo'        => self::tipo_forma( $fp[0] ),
			'banco'       => $banco,
			'tarjeta'     => (string) $fp[3],
			'comprobante' => trim( (string) $pedido->get_meta( '_psync_comprobante' ) ),
		);
	}

	/** Etiqueta de un ajuste, para los mensajes. */
	private static function nombre_ajuste( $clave ) {
		foreach ( Psync_Settings::campos() as $pestana ) {
			foreach ( $pestana['secciones'] as $sec ) {
				if ( is_array( $sec['campos'] ) && isset( $sec['campos'][ $clave ]['etiqueta'] ) ) {
					return $sec['campos'][ $clave ]['etiqueta'];
				}
			}
		}
		return $clave;
	}

	// ------------------------------------------------------------------
	// Textos que se muestran debajo de algunos campos.
	// ------------------------------------------------------------------

	public static function resumen_consumidor_final() {
		$id = trim( (string) Psync_Settings::get( 'consumidor_final_id' ) );
		if ( '' === $id ) {
			return '<span class="psync-aviso">No se encontró en Perseo un cliente con identificación 9999999999999.</span> Sin él, las compras sin cédula no se pueden facturar.';
		}
		$c = self::cliente( $id );
		return $c ? '✔ ' . esc_html( isset( $c['razonsocial'] ) ? $c['razonsocial'] : '' ) . ' <span class="psync-gris">(' . esc_html( isset( $c['identificacion'] ) ? $c['identificacion'] : '' ) . ')</span>' : '<span class="psync-error">No existe en Perseo un cliente con ese ID.</span>';
	}

	public static function resumen_envio() {
		if ( '' === trim( (string) Psync_Settings::get( 'envio_productosid' ) ) ) {
			return 'Vacío: el costo del envío no se incluye en la factura (la factura quedaría por menos de lo cobrado).';
		}
		$p = self::producto_envio();
		if ( ! $p ) {
			return '<span class="psync-error">No se encontró ese código en Perseo.</span> Revisa el código, o que el servicio tenga ecommerce «Visible» en Perseo.';
		}
		if ( '' === $p[1] ) {
			return '<span class="psync-aviso">Se usará el producto con ID ' . esc_html( $p[0] ) . ' (Perseo no lo devolvió en la consulta; comprueba que exista).</span>';
		}
		return '✔ ' . esc_html( $p[1] ) . ( null !== $p[2] ? ' <span class="psync-gris">· IVA ' . esc_html( wc_format_decimal( $p[2] ) ) . '%</span>' : '' );
	}

	public static function resumen_cliente_modelo() {
		$modelo = trim( (string) Psync_Settings::get( 'cliente_modelo' ) );
		$c      = self::cliente( '' !== $modelo ? $modelo : Psync_Settings::get( 'consumidor_final_id' ) );
		if ( ! $c ) {
			return '<span class="psync-aviso">No se encontró el cliente modelo en Perseo:</span> se usan los valores de respaldo de la pestaña «Avanzado».';
		}
		$v      = self::valores_cliente_modelo();
		$grupos = self::opciones( 'grupos' );
		$zonas  = self::opciones( 'zonas' );
		$agentes = self::opciones( 'vendedores' );
		$cobr   = self::opciones( 'cobradores' );
		$partes = array();
		if ( isset( $v['codigocontable'] ) ) {
			$partes[] = 'cuenta contable ' . $v['codigocontable'];
		}
		if ( isset( $v['clientes_gruposid'] ) ) {
			$partes[] = 'grupo ' . ( isset( $grupos[ $v['clientes_gruposid'] ] ) ? $grupos[ $v['clientes_gruposid'] ] : $v['clientes_gruposid'] );
		}
		if ( isset( $v['clientes_zonasid'] ) ) {
			$partes[] = 'zona ' . ( isset( $zonas[ $v['clientes_zonasid'] ] ) ? $zonas[ $v['clientes_zonasid'] ] : $v['clientes_zonasid'] );
		}
		if ( isset( $v['vendedoresid'] ) ) {
			$partes[] = 'vendedor ' . ( isset( $agentes[ $v['vendedoresid'] ] ) ? $agentes[ $v['vendedoresid'] ] : $v['vendedoresid'] );
		}
		if ( isset( $v['cobradoresid'] ) ) {
			$partes[] = 'cobrador ' . ( isset( $cobr[ $v['cobradoresid'] ] ) ? $cobr[ $v['cobradoresid'] ] : $v['cobradoresid'] );
		}
		return sprintf( '✔ Se copian de «%s»: %s.', esc_html( isset( $c['razonsocial'] ) ? $c['razonsocial'] : '' ), esc_html( $partes ? implode( ', ', $partes ) : 'sin datos' ) ) . ' <span class="psync-gris">Lo que Perseo no informa (ruta, tarifa, forma de pago) sale de «Avanzado».</span>';
	}
}
