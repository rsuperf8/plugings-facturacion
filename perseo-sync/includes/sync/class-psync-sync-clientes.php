<?php
/**
 * Clientes en ambos sentidos.
 *
 * - WooCommerce → Perseo: al enviar un pedido (o al registrarse, si se activa) se busca
 *   el cliente en Perseo por su cédula/RUC y, si no existe, se crea. El pedido se envía
 *   con el clientesid REAL de Perseo (el plugin oficial enviaba el ID de usuario de
 *   WordPress, que no corresponde a ningún cliente de Perseo).
 * - Perseo → WordPress (opcional): crea cuentas de cliente con contraseña aleatoria.
 */

defined( 'ABSPATH' ) || exit;

class Psync_Sync_Clientes {

	/** Provincia de WooCommerce (ISO 3166-2:EC) => código INEC de provincia y capital. */
	const PROVINCIAS = array(
		'A'  => array( '01', '0101' ), // Azuay - Cuenca.
		'B'  => array( '02', '0201' ), // Bolívar - Guaranda.
		'F'  => array( '03', '0301' ), // Cañar - Azogues.
		'C'  => array( '04', '0401' ), // Carchi - Tulcán.
		'X'  => array( '05', '0501' ), // Cotopaxi - Latacunga.
		'H'  => array( '06', '0601' ), // Chimborazo - Riobamba.
		'O'  => array( '07', '0701' ), // El Oro - Machala.
		'E'  => array( '08', '0801' ), // Esmeraldas.
		'G'  => array( '09', '0901' ), // Guayas - Guayaquil.
		'I'  => array( '10', '1001' ), // Imbabura - Ibarra.
		'L'  => array( '11', '1101' ), // Loja.
		'R'  => array( '12', '1201' ), // Los Ríos - Babahoyo.
		'M'  => array( '13', '1301' ), // Manabí - Portoviejo.
		'S'  => array( '14', '1401' ), // Morona Santiago - Macas.
		'N'  => array( '15', '1501' ), // Napo - Tena.
		'Y'  => array( '16', '1601' ), // Pastaza - Puyo.
		'P'  => array( '17', '1701' ), // Pichincha - Quito.
		'T'  => array( '18', '1801' ), // Tungurahua - Ambato.
		'Z'  => array( '19', '1901' ), // Zamora Chinchipe.
		'W'  => array( '20', '2001' ), // Galápagos - San Cristóbal.
		'U'  => array( '21', '2101' ), // Sucumbíos - Lago Agrio.
		'D'  => array( '22', '2201' ), // Orellana.
		'SD' => array( '23', '2301' ), // Santo Domingo de los Tsáchilas.
		'SE' => array( '24', '2401' ), // Santa Elena.
	);

	public static function iniciar_hooks() {
		// El registro desde «Mi cuenta» ya encola la exportación en Psync_Checkout::registro_guardar.
	}

	// ------------------------------------------------------------------
	// WooCommerce → Perseo.
	// ------------------------------------------------------------------

	/**
	 * Devuelve el clientesid de Perseo para el pedido; lo busca o lo crea si hace falta.
	 *
	 * @throws Psync_Exception Si no hay identificación ni consumidor final configurado.
	 */
	public static function resolver_para_pedido( WC_Order $pedido ) {
		$datos = self::datos_desde_pedido( $pedido );
		$ident = $datos['identificacion'];
		$cf    = trim( (string) Psync_Settings::get( 'consumidor_final_id' ) );

		if ( '' === $ident || 'F' === $datos['tipo'] || Psync_Identificacion::CONSUMIDOR_FINAL === $ident ) {
			if ( '' !== $cf ) {
				return array(
					'clientesid'  => $cf,
					'razonsocial' => 'CONSUMIDOR FINAL',
					'consumidor'  => true,
				);
			}
			throw new Psync_Exception( 'El pedido no tiene cédula/RUC y no hay un cliente «Consumidor final» configurado.' );
		}

		$guardado = (string) $pedido->get_meta( '_psync_cliente_id' );
		if ( '' !== $guardado && (string) $pedido->get_meta( '_psync_cliente_ident' ) === $ident ) {
			return array(
				'clientesid'  => $guardado,
				'razonsocial' => $datos['razonsocial'],
				'consumidor'  => false,
			);
		}

		$cliente = self::asegurar( $datos );

		$pedido->update_meta_data( '_psync_cliente_id', $cliente['clientesid'] );
		$pedido->update_meta_data( '_psync_cliente_ident', $ident );
		if ( ! empty( $cliente['diferencias'] ) ) {
			$pedido->update_meta_data( '_psync_cliente_diferencias', $cliente['diferencias'] );
			$pedido->add_order_note( 'El cliente ya existe en Perseo con otros datos: ' . implode( '; ', $cliente['diferencias'] ) . '. Actualízalos en Perseo si corresponde.' );
		} else {
			$pedido->delete_meta_data( '_psync_cliente_diferencias' );
		}

		$user_id = $pedido->get_customer_id();
		if ( $user_id ) {
			$ident_usuario = (string) get_user_meta( $user_id, Psync_Checkout::META_USUARIO, true );
			if ( '' === $ident_usuario || $ident_usuario === $ident ) {
				update_user_meta( $user_id, Psync_Checkout::META_USUARIO, $ident );
				update_user_meta( $user_id, 'PerseoID', $cliente['clientesid'] );
				if ( '' !== $cliente['clientescodigo'] ) {
					update_user_meta( $user_id, 'PerseoCodigo', $cliente['clientescodigo'] );
				}
			}
		}

		return array(
			'clientesid'  => $cliente['clientesid'],
			'razonsocial' => '' !== $cliente['razonsocial'] ? $cliente['razonsocial'] : $datos['razonsocial'],
			'consumidor'  => false,
		);
	}

	/** Tarea: crear en Perseo el cliente recién registrado. */
	public static function exportar_usuario( $user_id ) {
		$user_id = (int) $user_id;
		$ident   = (string) get_user_meta( $user_id, Psync_Checkout::META_USUARIO, true );
		if ( '' === $ident || get_user_meta( $user_id, 'PerseoID', true ) ) {
			return;
		}
		try {
			$c        = new WC_Customer( $user_id );
			$nombre   = trim( $c->get_billing_first_name() . ' ' . $c->get_billing_last_name() );
			$usuario  = get_userdata( $user_id );
			$cliente  = self::asegurar(
				array(
					'identificacion' => Psync_Identificacion::normalizar( $ident ),
					'razonsocial'    => '' !== $c->get_billing_company() ? $c->get_billing_company() : ( '' !== $nombre ? $nombre : ( $usuario ? $usuario->display_name : '' ) ),
					'email'          => '' !== $c->get_billing_email() ? $c->get_billing_email() : $c->get_email(),
					'telefono'       => $c->get_billing_phone(),
					'direccion'      => trim( $c->get_billing_address_1() . ' ' . $c->get_billing_address_2() . ' ' . $c->get_billing_city() ),
					'provincia_wc'   => 'EC' === $c->get_billing_country() ? $c->get_billing_state() : '',
				)
			);
			update_user_meta( $user_id, 'PerseoID', $cliente['clientesid'] );
			update_user_meta( $user_id, 'PerseoCodigo', $cliente['clientescodigo'] );
			Psync_Logger::info( 'clientes', sprintf( 'Usuario #%d vinculado al cliente %s de Perseo.', $user_id, $cliente['clientesid'] ) );
		} catch ( Throwable $e ) {
			Psync_Logger::error( 'clientes', sprintf( 'No se pudo crear el usuario #%d en Perseo: %s', $user_id, $e->getMessage() ) );
		}
		Psync_Logger::guardar();
	}

	/** Datos del cliente del pedido (ficha congelada) en el formato que usa asegurar()/payload(). */
	public static function datos_desde_pedido( WC_Order $pedido ) {
		$d = Psync_Datos_Cliente::de_pedido( $pedido );
		return array(
			'tipo'           => $d['tipo'],
			'identificacion' => $d['identificacion'],
			'razonsocial'    => $d['razonsocial'],
			'email'          => $d['email'],
			'telefono'       => $d['telefono'],
			'direccion'      => trim( $d['direccion'] . ( '' !== $d['ciudad'] && false === stripos( $d['direccion'], $d['ciudad'] ) ? ' ' . $d['ciudad'] : '' ) ),
			'provincia_wc'   => $d['provincia'],
			'ciudad'         => $d['ciudad'],
		);
	}

	/**
	 * Busca el cliente por identificación y lo crea si no existe.
	 *
	 * @return array{clientesid:string,clientescodigo:string,razonsocial:string,creado:bool}
	 */
	public static function asegurar( array $datos ) {
		$api      = new Psync_Api();
		$ident    = $datos['identificacion'];
		$existente = self::buscar( $api, $ident );
		if ( $existente ) {
			$existente['diferencias'] = self::diferencias( $existente, $datos );
			return $existente + array( 'creado' => false );
		}

		$respuesta = $api->crear_cliente( self::payload( $datos ) );
		Psync_Logger::info( 'clientes', sprintf( 'Cliente %s (%s) creado en Perseo.', $ident, $datos['razonsocial'] ) );

		// Respuesta documentada: {"clientes":[{"clientesid_viejo","clientesid_nuevo","clientes_codigo"}]}.
		$id = self::buscar_clave( $respuesta, array( 'clientesid_nuevo', 'clientesid', 'clienteid' ) );
		if ( null !== $id && (int) $id > 0 ) {
			return array(
				'clientesid'     => (string) $id,
				'clientescodigo' => (string) self::buscar_clave( $respuesta, array( 'clientes_codigo', 'clientescodigo' ) ),
				'razonsocial'    => $datos['razonsocial'],
				'diferencias'    => array(),
				'creado'         => true,
			);
		}
		$creado = self::buscar( $api, $ident );
		if ( ! $creado ) {
			throw new Psync_Exception( 'Perseo no devolvió el cliente recién creado (' . $ident . '). Respuesta: ' . Psync_Api::recortar( wp_json_encode( $respuesta ), 200 ) );
		}
		return $creado + array( 'diferencias' => array(), 'creado' => true );
	}

	private static function buscar( Psync_Api $api, $ident ) {
		foreach ( $api->clientes( array( 'identificacion' => $ident ) ) as $c ) {
			if ( isset( $c['identificacion'], $c['clientesid'] ) && Psync_Identificacion::normalizar( $c['identificacion'] ) === $ident ) {
				return array(
					'clientesid'     => (string) $c['clientesid'],
					'clientescodigo' => isset( $c['clientescodigo'] ) ? (string) $c['clientescodigo'] : '',
					'razonsocial'    => isset( $c['razonsocial'] ) ? (string) $c['razonsocial'] : '',
					'email'          => isset( $c['email'] ) ? (string) $c['email'] : '',
				);
			}
		}
		return null;
	}

	/**
	 * Datos del pedido que no coinciden con los del cliente ya registrado en Perseo.
	 * No se editan solos: clientes_consulta no devuelve tarifa, ruta ni forma de pago, y
	 * clientes_editar los pisaría. Se avisa para corregirlos en Perseo.
	 */
	private static function diferencias( array $perseo, array $datos ) {
		$dif     = array();
		$norm    = function ( $t ) {
			return strtoupper( trim( preg_replace( '/\s+/', ' ', remove_accents( (string) $t ) ) ) );
		};
		$correos = array_filter( array_map( 'trim', preg_split( '/[\r\n,;]+/', strtolower( (string) $perseo['email'] ) ) ) );
		if ( '' !== $datos['email'] && ! in_array( strtolower( $datos['email'] ), $correos, true ) ) {
			$dif[] = sprintf( 'correo en Perseo «%s», en el pedido «%s» (la factura electrónica irá al de Perseo)', '' !== $perseo['email'] ? $perseo['email'] : 'vacío', $datos['email'] );
		}
		if ( '' !== $datos['razonsocial'] && '' !== $perseo['razonsocial'] && $norm( $perseo['razonsocial'] ) !== $norm( $datos['razonsocial'] ) ) {
			$dif[] = sprintf( 'nombre en Perseo «%s», en el pedido «%s»', $perseo['razonsocial'], $datos['razonsocial'] );
		}
		return $dif;
	}

	/** Busca recursivamente la primera clave escalar de la lista. */
	public static function buscar_clave( $datos, array $claves ) {
		if ( ! is_array( $datos ) ) {
			return null;
		}
		foreach ( $claves as $k ) {
			if ( isset( $datos[ $k ] ) && is_scalar( $datos[ $k ] ) && '' !== (string) $datos[ $k ] ) {
				return $datos[ $k ];
			}
		}
		foreach ( $datos as $v ) {
			if ( is_array( $v ) ) {
				$r = self::buscar_clave( $v, $claves );
				if ( null !== $r ) {
					return $r;
				}
			}
		}
		return null;
	}

	/** Estructura de cliente que espera clientes_crear (la misma del plugin oficial). */
	public static function payload( array $d ) {
		$s         = Psync_Settings::todos();
		$provincia = (string) $s['cliente_provinciasid'];
		$ciudad    = (string) $s['cliente_ciudadesid'];
		$parroquia = (string) $s['cliente_parroquiasid'];
		// WooCommerce usa «EC-P» en versiones recientes y «P» en anteriores.
		$prov_wc = strtoupper( preg_replace( '/^EC-/i', '', (string) ( isset( $d['provincia_wc'] ) ? $d['provincia_wc'] : '' ) ) );
		if ( $s['derivar_provincia'] && isset( self::PROVINCIAS[ $prov_wc ] ) ) {
			list( $provincia, $ciudad ) = self::PROVINCIAS[ $prov_wc ];
			// Si la ciudad del cliente está en el catálogo de Perseo (consulta_ciudades), se usa esa.
			$real = self::ciudad_en_perseo( $provincia, isset( $d['ciudad'] ) ? $d['ciudad'] : '' );
			if ( '' !== $real ) {
				$ciudad = $real;
			}
			$parroquia = $ciudad . '50'; // Cabecera cantonal (p. ej. 090150 Guayaquil, 170150 Quito).
		}
		$razon  = '' !== trim( (string) $d['razonsocial'] ) ? $d['razonsocial'] : $d['identificacion'];
		// Cuenta contable, grupo, zona, vendedor y cobrador: los del cliente modelo de Perseo; si no, los de respaldo.
		$modelo = Psync_Catalogos::valores_cliente_modelo();
		$m      = function ( $clave, $respaldo ) use ( $modelo ) {
			return isset( $modelo[ $clave ] ) ? $modelo[ $clave ] : $respaldo;
		};
		$tipo  = isset( $d['tipo'] ) && in_array( $d['tipo'], array( 'C', 'R', 'P' ), true ) ? $d['tipo'] : Psync_Identificacion::tipo( $d['identificacion'] );

		return apply_filters(
			'psync_payload_cliente',
			array(
				'clientesid'            => '',
				'clientescodigo'        => '',
				'codigocontable'        => (string) $m( 'codigocontable', (string) $s['cliente_codigocontable'] ),
				'clientes_gruposid'     => (int) $m( 'clientes_gruposid', (int) $s['cliente_gruposid'] ),
				'provinciasid'          => $provincia,
				'ciudadesid'            => $ciudad,
				'parroquiasid'          => $parroquia,
				'razonsocial'           => self::mayus( $razon, 300 ),
				'nombrecomercial'       => self::mayus( $razon, 300 ),
				'clientes_zonasid'      => (int) $m( 'clientes_zonasid', (int) $s['cliente_zonasid'] ),
				'direccion'             => self::mayus( '' !== trim( (string) $d['direccion'] ) ? $d['direccion'] : 'SIN DIRECCION', 300 ),
				'identificacion'        => $d['identificacion'],
				'tipoidentificacion'    => 'F' === $tipo ? 'C' : $tipo,
				'email'                 => sanitize_email( (string) $d['email'] ),
				'telefono1'             => substr( preg_replace( '/[^0-9+]/', '', (string) $d['telefono'] ), 0, 15 ),
				'telefono2'             => '',
				'telefono3'             => '',
				'tipodestino'           => '1',
				'vendedoresid'          => (int) $m( 'vendedoresid', (int) $s['cliente_vendedoresid'] ),
				'cobradoresid'          => (int) $m( 'cobradoresid', (int) $s['cliente_cobradoresid'] ),
				'creditocupo'           => 0,
				'creditodias'           => 0,
				'estado'                => true,
				'tarifasid'             => (int) $m( 'tarifasid', (int) $s['cliente_tarifasid'] ),
				'forma_pago_empresaid'  => (int) $m( 'forma_pago_empresaid', (int) $s['cliente_forma_pago'] ),
				'ordenvisita'           => 0,
				'latitud'               => '',
				'longitud'              => '',
				'clientes_rutasid'      => (int) $m( 'clientes_rutasid', (int) $s['cliente_rutasid'] ),
				'usuariocreacion'       => 'WOOCOMMERCE',
				'fechacreacion'         => current_time( 'YmdHis' ), // Obligatorio según la documentación.
			),
			$d
		);
	}

	/** ciudadesid de Perseo para el nombre de la ciudad dentro de la provincia (o ''). */
	public static function ciudad_en_perseo( $provincia, $nombre ) {
		$buscar = strtoupper( trim( remove_accents( (string) $nombre ) ) );
		if ( '' === $buscar ) {
			return '';
		}
		try {
			$ciudades = ( new Psync_Api() )->geografia( 'consulta_ciudades' );
		} catch ( Psync_Exception $e ) {
			return '';
		}
		foreach ( $ciudades as $c ) {
			if ( ! isset( $c['ciudadesid'], $c['ciudad'] ) || 0 !== strpos( (string) $c['ciudadesid'], (string) $provincia ) ) {
				continue;
			}
			if ( strtoupper( trim( remove_accents( (string) $c['ciudad'] ) ) ) === $buscar ) {
				return (string) $c['ciudadesid'];
			}
		}
		return '';
	}

	private static function mayus( $texto, $max ) {
		$texto = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) $texto ) ) );
		$texto = function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $texto, 'UTF-8' ) : strtoupper( $texto );
		return function_exists( 'mb_substr' ) ? mb_substr( $texto, 0, $max, 'UTF-8' ) : substr( $texto, 0, $max );
	}

	// ------------------------------------------------------------------
	// Perseo → WordPress.
	// ------------------------------------------------------------------

	public static function importar( array $args = array() ) {
		global $wpdb;
		$clientes = ( new Psync_Api() )->clientes();

		$existentes = array_flip(
			array_map(
				'strval',
				$wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->usermeta} WHERE meta_key = %s", Psync_Checkout::META_USUARIO ) )
			)
		);

		$creados = 0;
		$vinculados = 0;
		$omitidos = 0;
		$inicio = microtime( true );
		foreach ( $clientes as $c ) {
			if ( $creados + $vinculados >= 20 && microtime( true ) - $inicio > 240 ) {
				Psync_Scheduler::encolar( 'psync_run', array( 'clientes', false ) );
				break;
			}
			$ident = isset( $c['identificacion'] ) ? Psync_Identificacion::normalizar( $c['identificacion'] ) : '';
			$email = '';
			if ( ! empty( $c['email'] ) ) {
				$partes = preg_split( '/[\r\n,;]+/', (string) $c['email'] );
				$email  = sanitize_email( trim( (string) $partes[0] ) );
			}
			if ( '' === $ident || Psync_Identificacion::CONSUMIDOR_FINAL === $ident || isset( $existentes[ $ident ] ) || ! is_email( $email ) ) {
				$omitidos++;
				continue;
			}

			$user_id = email_exists( $email );
			if ( $user_id ) {
				$vinculados++;
			} else {
				$login = sanitize_user( current( explode( '@', $email ) ), true );
				if ( '' === $login || username_exists( $login ) ) {
					$login = sanitize_user( $email, true );
				}
				if ( username_exists( $login ) ) {
					$login .= '-' . wp_rand( 100, 999 );
				}
				$user_id = wp_insert_user(
					array(
						'user_login' => $login,
						'user_email' => $email,
						'user_pass'  => wp_generate_password( 24 ),
						'role'       => 'customer',
					)
				);
				if ( is_wp_error( $user_id ) ) {
					Psync_Logger::error( 'clientes', sprintf( 'No se pudo crear la cuenta de %s: %s', $ident, $user_id->get_error_message() ) );
					continue;
				}
				$creados++;
				$razon  = isset( $c['razonsocial'] ) ? trim( (string) $c['razonsocial'] ) : '';
				$partes = preg_split( '/\s+/', $razon, 2 );
				$cust   = new WC_Customer( $user_id );
				$cust->set_billing_first_name( isset( $partes[0] ) ? $partes[0] : '' );
				$cust->set_billing_last_name( isset( $partes[1] ) ? $partes[1] : '' );
				$cust->set_first_name( isset( $partes[0] ) ? $partes[0] : '' );
				$cust->set_last_name( isset( $partes[1] ) ? $partes[1] : '' );
				$cust->set_billing_email( $email );
				$cust->set_billing_country( 'EC' );
				if ( ! empty( $c['direccion'] ) ) {
					$cust->set_billing_address_1( (string) $c['direccion'] );
				}
				if ( ! empty( $c['telefono1'] ) ) {
					$cust->set_billing_phone( (string) $c['telefono1'] );
				}
				$cust->save();
			}

			update_user_meta( $user_id, Psync_Checkout::META_USUARIO, $ident );
			update_user_meta( $user_id, 'billing_identificacion', $ident );
			update_user_meta( $user_id, 'PerseoID', isset( $c['clientesid'] ) ? (string) $c['clientesid'] : '' );
			update_user_meta( $user_id, 'PerseoCodigo', isset( $c['clientescodigo'] ) ? (string) $c['clientescodigo'] : '' );
			$existentes[ $ident ] = true;
		}

		return sprintf( '%d clientes en Perseo: %d cuentas creadas, %d vinculadas a cuentas existentes, %d omitidos (sin correo o ya vinculados).', count( $clientes ), $creados, $vinculados, $omitidos );
	}
}
