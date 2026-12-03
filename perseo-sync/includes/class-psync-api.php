<?php
/**
 * Cliente de la API de Perseo.
 *
 * Todas las llamadas son POST {servidor}/api/{endpoint} con JSON y el token en el
 * cuerpo como "api_key" (así lo hace el plugin oficial).
 */

defined( 'ABSPATH' ) || exit;

class Psync_Api {

	private $s;

	public function __construct( array $settings = null ) {
		$this->s = null === $settings ? Psync_Settings::todos() : array_merge( Psync_Settings::defaults(), $settings );
	}

	public function url_base() {
		if ( 'PC' === $this->s['tipo'] ) {
			$host = trim( (string) $this->s['host'] );
			$host = preg_replace( '#^https?://#i', '', $host );
			$prot = 'https' === $this->s['protocolo'] ? 'https' : 'http';
			return $prot . '://' . untrailingslashit( $host );
		}
		$srv = trim( (string) $this->s['servidor'] );
		if ( '' !== $srv && ! preg_match( '#^https?://#i', $srv ) ) {
			$srv = 'https://' . $srv;
		}
		return untrailingslashit( preg_replace( '#/api/?$#i', '', untrailingslashit( $srv ) ) );
	}

	/**
	 * Llamada genérica. Devuelve el JSON decodificado o lanza Psync_Exception.
	 */
	public function solicitar( $endpoint, array $cuerpo = array(), $timeout = null ) {
		$token = trim( (string) $this->s['token'] );
		$base  = $this->url_base();
		if ( '' === $token || '' === (string) wp_parse_url( $base, PHP_URL_HOST ) ) {
			throw new Psync_Exception( 'Falta configurar la conexión con Perseo (servidor y token).' );
		}

		$url    = $base . '/api/' . ltrim( $endpoint, '/' );
		$cuerpo = array_merge( array( 'api_key' => $token ), $cuerpo );
		$t0     = microtime( true );

		$resp = wp_remote_post(
			$url,
			array(
				'timeout'   => null === $timeout ? max( 10, (int) $this->s['timeout'] ) : (int) $timeout,
				'headers'   => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
				),
				'body'      => wp_json_encode( $cuerpo ),
				'sslverify' => (bool) apply_filters( 'psync_sslverify', true, $url ),
			)
		);

		if ( is_wp_error( $resp ) ) {
			throw new Psync_Exception( sprintf( 'No se pudo conectar con Perseo (%s): %s', $endpoint, $resp->get_error_message() ) );
		}

		$codigo = (int) wp_remote_retrieve_response_code( $resp );
		$body   = (string) wp_remote_retrieve_body( $resp );

		Psync_Logger::debug(
			'api',
			sprintf( '%s → HTTP %d, %s bytes, %.2fs. Respuesta: %s', $endpoint, $codigo, number_format_i18n( strlen( $body ) ), microtime( true ) - $t0, self::recortar( $body, 300 ) )
		);

		$datos    = json_decode( $body, true );
		$consulta = (bool) preg_match( '/consulta|existencia|obtener/', $endpoint );

		// Una consulta sin resultados llega como HTTP 204 o como fault «Consulta no retorno datos» (HTTP 401):
		// es una lista vacía, no un error.
		if ( $consulta && ( 204 === $codigo || ( $codigo >= 200 && $codigo < 300 && '' === trim( $body ) ) ) ) {
			return array();
		}

		if ( $codigo >= 400 || 0 === $codigo ) {
			// Perseo devuelve los errores como {"fault":{"faultcode","faultstring","detail"}} con HTTP 401/404/409/422/500.
			$error = is_array( $datos ) ? self::detectar_error( $datos ) : null;
			if ( $consulta && null !== $error && preg_match( '/no\s+retorn[oó]\s+datos|no se encontraron/i', $error ) ) {
				return array();
			}
			throw new Psync_Exception(
				null !== $error
					? sprintf( 'Perseo rechazó %s: %s', $endpoint, $error )
					: sprintf( 'Perseo respondió HTTP %d en %s: %s', $codigo, $endpoint, self::recortar( wp_strip_all_tags( $body ), 300 ) )
			);
		}

		if ( ! is_array( $datos ) ) {
			throw new Psync_Exception( sprintf( 'Respuesta no válida de Perseo en %s: %s', $endpoint, self::recortar( wp_strip_all_tags( $body ), 300 ) ) );
		}

		$error = self::detectar_error( $datos );
		if ( null !== $error ) {
			throw new Psync_Exception( sprintf( 'Perseo devolvió un error en %s: %s', $endpoint, $error ) );
		}

		return $datos;
	}

	/** Intenta reconocer respuestas de error con HTTP 200. */
	private static function detectar_error( array $datos ) {
		if ( isset( $datos['fault'] ) && is_array( $datos['fault'] ) ) {
			$f       = $datos['fault'];
			$mensaje = isset( $f['faultstring'] ) ? (string) $f['faultstring'] : '';
			$detalle = isset( $f['detail'] ) ? ( is_scalar( $f['detail'] ) ? (string) $f['detail'] : wp_json_encode( $f['detail'] ) ) : '';
			if ( '' !== $detalle && $detalle !== $mensaje ) {
				$mensaje .= ( '' !== $mensaje ? ' — ' : '' ) . $detalle;
			}
			return self::recortar( '' !== $mensaje ? $mensaje : wp_json_encode( $f ), 400 );
		}
		foreach ( array( 'fault', 'error', 'errores', 'Error' ) as $k ) {
			if ( isset( $datos[ $k ] ) && ! empty( $datos[ $k ] ) && ( is_string( $datos[ $k ] ) || is_array( $datos[ $k ] ) ) ) {
				return is_string( $datos[ $k ] ) ? $datos[ $k ] : self::recortar( wp_json_encode( $datos[ $k ] ), 300 );
			}
		}
		return null;
	}

	/**
	 * Extrae la lista de registros de una respuesta: primero por las claves esperadas
	 * y, si no están, la primera lista de objetos que encuentre.
	 */
	public static function lista( array $datos, array $claves ) {
		foreach ( $claves as $k ) {
			if ( isset( $datos[ $k ] ) && is_array( $datos[ $k ] ) ) {
				return array_values( $datos[ $k ] );
			}
		}
		foreach ( $datos as $v ) {
			if ( is_array( $v ) && ( empty( $v ) || isset( $v[0] ) && is_array( $v[0] ) ) ) {
				return array_values( $v );
			}
		}
		// Respuesta que ya es una lista.
		if ( isset( $datos[0] ) && is_array( $datos[0] ) ) {
			return array_values( $datos );
		}
		return array();
	}

	public static function recortar( $texto, $max ) {
		$texto = (string) $texto;
		return strlen( $texto ) > $max ? substr( $texto, 0, $max ) . '…' : $texto;
	}

	// ---------------------------------------------------------------------
	// Endpoints.
	// ---------------------------------------------------------------------

	public function tarifas() {
		return self::lista( $this->solicitar( 'tarifas_consulta' ), array( 'tarifas' ) );
	}

	/** Tarifas cacheadas 10 minutos para pintar los selectores del panel. */
	public function tarifas_cacheadas( $refrescar = false ) {
		$cache = get_transient( 'psync_tarifas' );
		if ( ! $refrescar && is_array( $cache ) ) {
			return $cache;
		}
		$tarifas = array();
		foreach ( $this->tarifas() as $t ) {
			if ( isset( $t['tarifasid'] ) ) {
				$tarifas[ (string) $t['tarifasid'] ] = isset( $t['descripcion'] ) ? (string) $t['descripcion'] : 'Tarifa ' . $t['tarifasid'];
			}
		}
		set_transient( 'psync_tarifas', $tarifas, 10 * MINUTE_IN_SECONDS );
		return $tarifas;
	}

	public function tipos_iva() {
		return self::lista( $this->solicitar( 'tipoiva_consulta' ), array( 'iva' ) );
	}

	public function categorias( $endpoint, array $claves ) {
		return self::lista( $this->solicitar( $endpoint ), $claves );
	}

	public function productos() {
		$datos = $this->solicitar(
			'productos_consulta',
			array(
				'productosid'    => '',
				'productocodigo' => '',
				'barras'         => '',
				'contenido'      => '',
			)
		);
		return self::lista( $datos, array( 'productos' ) );
	}

	/** Consulta filtrada (la usa el plugin oficial para encontrar productos inactivos). */
	public function productos_movil( array $filtros ) {
		return self::lista( $this->solicitar( 'productos_consulta_movil', $filtros ), array( 'productos' ) );
	}

	public function imagenes( $productosid ) {
		$datos = $this->solicitar( 'productos_imagenes_consulta', array( 'productosid' => (string) $productosid ) );
		return self::lista( $datos, array( 'productos_imagenes' ) );
	}

	public function clientes( array $filtros = array() ) {
		$cuerpo = array_merge(
			array(
				'clienteid'      => '',
				'clientescodigo' => '',
				'identificacion' => '',
				'contenido'      => '',
			),
			$filtros
		);
		return self::lista( $this->solicitar( 'clientes_consulta', $cuerpo ), array( 'clientes' ) );
	}

	public function crear_cliente( array $cliente ) {
		return $this->solicitar(
			'clientes_crear',
			array( 'registros' => array( array( 'clientes' => $cliente ) ) )
		);
	}

	public function crear_pedido( array $pedido ) {
		return $this->solicitar(
			'pedidos_crear',
			array( 'registro' => array( array( 'pedidos' => $pedido ) ) )
		);
	}

	/** Un pedido de Perseo por su ID (pedidos_consulta), o null. */
	public function consultar_pedido( $pedidosid ) {
		$lista = self::lista(
			$this->solicitar(
				'pedidos_consulta',
				array(
					'pedidosid'            => (string) $pedidosid,
					'registros_inicio'     => 0,
					'registros_incremento' => 1,
				)
			),
			array( 'pedidos' )
		);
		foreach ( $lista as $p ) {
			$fila = isset( $p['pedidos'] ) && is_array( $p['pedidos'] ) ? $p['pedidos'] : $p;
			if ( isset( $fila['pedidosid'] ) && (string) $fila['pedidosid'] === (string) $pedidosid ) {
				return $fila;
			}
		}
		return isset( $lista[0] ) && is_array( $lista[0] ) ? $lista[0] : null;
	}

	public function eliminar_pedido( $pedidosid ) {
		return $this->solicitar(
			'pedidos_eliminar',
			array(
				'pedidosid'     => (string) $pedidosid,
				'mesas_movilid' => '',
			)
		);
	}

	/** Un producto por su código (productocodigo), o null. */
	public function producto_por_codigo( $codigo ) {
		$datos = $this->solicitar(
			'productos_consulta',
			array(
				'productosid'    => '',
				'productocodigo' => (string) $codigo,
				'barras'         => '',
				'contenido'      => '',
			)
		);
		foreach ( self::lista( $datos, array( 'productos' ) ) as $p ) {
			if ( isset( $p['productocodigo'] ) && strtoupper( trim( (string) $p['productocodigo'] ) ) === strtoupper( trim( (string) $codigo ) ) ) {
				return $p;
			}
		}
		return null;
	}

	/** Un producto por su productosid (existencias y datos actuales). */
	public function producto( $productosid ) {
		$datos = $this->solicitar(
			'productos_consulta',
			array(
				'productosid'    => (string) $productosid,
				'productocodigo' => '',
				'barras'         => '',
				'contenido'      => '',
			)
		);
		foreach ( self::lista( $datos, array( 'productos' ) ) as $p ) {
			if ( isset( $p['productosid'] ) && (string) $p['productosid'] === (string) $productosid ) {
				return $p;
			}
		}
		return null;
	}

	public function crear_factura( array $factura, $control_existencia = true ) {
		return $this->solicitar(
			'facturas_crear',
			array(
				'controlexistencia' => (bool) $control_existencia,
				'registro'          => array( array( 'facturas' => $factura ) ),
			)
		);
	}

	public function autorizar_factura( $facturasid, $enviar_correo = true ) {
		$r = $this->solicitar(
			'facturas_autorizar',
			array(
				'facturasid'    => (int) $facturasid,
				'tipodocumento' => '01',
				'enviomail'     => (bool) $enviar_correo,
			),
			max( 60, (int) $this->s['timeout'] )
		);
		// La documentación muestra «numeroautorizacion » con un espacio: se normalizan las claves.
		$limpio = array();
		foreach ( $r as $k => $v ) {
			$limpio[ trim( (string) $k ) ] = $v;
		}
		return $limpio;
	}

	public function consultar_factura( $facturasid, $con_pdf = false ) {
		$cuerpo = array( 'facturaid' => (int) $facturasid );
		if ( $con_pdf ) {
			$cuerpo['generarpdf'] = true;
		}
		$lista = self::lista( $this->solicitar( 'facturas_consulta', $cuerpo ), array( 'facturas' ) );
		return isset( $lista[0] ) ? $lista[0] : null;
	}

	/**
	 * Catálogos auxiliares para configurar la facturación (secuencias, cajas, almacenes…).
	 * Cacheados 10 minutos.
	 */
	public function catalogo( $endpoint, $refrescar = false ) {
		$clave = 'psync_cat_' . md5( $endpoint . $this->url_base() );
		$cache = get_transient( $clave );
		if ( ! $refrescar && is_array( $cache ) ) {
			return $cache;
		}
		$lista = self::lista( $this->solicitar( $endpoint ), array() );
		set_transient( $clave, $lista, 10 * MINUTE_IN_SECONDS );
		return $lista;
	}

	/** Una secuencia (secuencias_consulta): establecimiento, puntoemision, numeroactual, numerodigitos. Sin caché. */
	public function secuencia( $secuenciasid ) {
		foreach ( self::lista( $this->solicitar( 'secuencias_consulta' ), array( 'secuencias' ) ) as $sec ) {
			if ( isset( $sec['secuenciasid'] ) && (int) $sec['secuenciasid'] === (int) $secuenciasid ) {
				return $sec;
			}
		}
		return null;
	}

	/**
	 * Formas de pago de la empresa (formapagoempresa_consulta), cacheadas un día:
	 * forma_pago_empresaid => [forma_pago_tipo (EF, CR, CH, TA, DP…), forma_pago_sri_codigo, descripcion].
	 */
	public function formas_pago() {
		$cache = get_transient( 'psync_formas_pago' );
		if ( is_array( $cache ) ) {
			return $cache;
		}
		$res = array();
		foreach ( self::lista( $this->solicitar( 'formapagoempresa_consulta' ), array( 'formapagoempresa' ) ) as $f ) {
			if ( isset( $f['forma_pago_empresaid'] ) ) {
				$res[ (int) $f['forma_pago_empresaid'] ] = array(
					'tipo'        => isset( $f['forma_pago_tipo'] ) ? strtoupper( (string) $f['forma_pago_tipo'] ) : '',
					'sri'         => isset( $f['forma_pago_sri_codigo'] ) ? (string) $f['forma_pago_sri_codigo'] : '',
					'descripcion' => isset( $f['descripcion'] ) ? (string) $f['descripcion'] : '',
				);
			}
		}
		if ( $res ) {
			set_transient( 'psync_formas_pago', $res, DAY_IN_SECONDS );
		}
		return $res;
	}

	/**
	 * Existencias por almacén (existencia_producto). Sin productosid devuelve todos los productos.
	 *
	 * @return array productosid => [almacenesid => existencias]
	 */
	public function existencias( $productosid = null ) {
		$cuerpo = null === $productosid ? array() : array( 'productosid' => (int) $productosid );
		$res    = array();
		foreach ( self::lista( $this->solicitar( 'existencia_producto', $cuerpo ), array( 'existencias' ) ) as $e ) {
			if ( isset( $e['productosid'], $e['almacenesid'] ) ) {
				$res[ (string) $e['productosid'] ][ (int) $e['almacenesid'] ] = isset( $e['existencias'] ) ? (float) $e['existencias'] : 0.0;
			}
		}
		return $res;
	}

	public function crear_transferencia( array $transferencia ) {
		return $this->solicitar( 'transferencia_crear', array( 'registro' => array( array( 'transferencias' => $transferencia ) ) ) );
	}

	public function eliminar_transferencia( $transferenciasid ) {
		$s = $this->s;
		return $this->solicitar(
			'transferencia_eliminar',
			array(
				'transferenciasid'      => (int) $transferenciasid,
				'transferencias_codigo' => '',
				'usuarioid'             => '' !== trim( (string) $s['usuarioid'] ) ? (int) $s['usuarioid'] : '',
				'empresaid'             => '' !== trim( (string) $s['empresaid'] ) ? (int) $s['empresaid'] : '',
				'usuario_modificacion'  => 'WOOCOMMERCE',
				'dispositivo'           => 'API',
			)
		);
	}

	/**
	 * Catálogo geográfico (consulta_provincias / consulta_ciudades / consulta_parroquias), cacheado una semana.
	 */
	public function geografia( $endpoint ) {
		$clave = 'psync_geo_' . $endpoint;
		$cache = get_transient( $clave );
		if ( is_array( $cache ) ) {
			return $cache;
		}
		$lista = self::lista( $this->solicitar( $endpoint ), array( 'grupos' ) );
		if ( $lista ) {
			set_transient( $clave, $lista, WEEK_IN_SECONDS );
		}
		return $lista;
	}

	/**
	 * Prueba la conexión pidiendo las tarifas.
	 *
	 * @return array{ok:bool,mensaje:string}
	 */
	public function probar() {
		try {
			$tarifas = $this->tarifas_cacheadas( true );
			return array(
				'ok'      => true,
				'mensaje' => sprintf( 'Conexión correcta con %s. Tarifas disponibles: %s.', $this->url_base(), $tarifas ? implode( ', ', $tarifas ) : 'ninguna' ),
			);
		} catch ( Psync_Exception $e ) {
			return array(
				'ok'      => false,
				'mensaje' => $e->getMessage(),
			);
		}
	}
}
