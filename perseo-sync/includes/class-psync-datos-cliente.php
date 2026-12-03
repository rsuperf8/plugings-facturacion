<?php
/**
 * Datos del cliente para facturar: de qué campo del formulario sale cada dato,
 * validación en el checkout y «ficha» congelada en cada pedido.
 *
 * Cómo se lee un dato: el mapa indica claves de campos (no etiquetas), por ejemplo
 *   billing_company|billing_first_name+billing_last_name
 *   «|» = si el primero está vacío, probar el siguiente.
 *   «+» = unir varios campos con un espacio.
 * Una clave puede ser un campo estándar de WooCommerce (billing_phone…), la meta de otro
 * plugin (_billing_ruc…) o un campo del checkout por bloques (_wc_other/namespace/campo).
 *
 * Al crearse el pedido se guarda una copia de los datos (meta _psync_datos_cliente). Pedidos
 * y facturas usan esa copia, así que cambiar el formulario después no altera pedidos ya hechos.
 */

defined( 'ABSPATH' ) || exit;

class Psync_Datos_Cliente {

	const META = '_psync_datos_cliente';

	/** Límite del SRI para facturar a consumidor final (Decreto Ejecutivo 586, 2022). */
	const LIMITE_CONSUMIDOR_FINAL = 50.0;

	/**
	 * Datos que se envían a Perseo: clave => [etiqueta, ayuda, mapa por defecto].
	 */
	public static function campos() {
		return array(
			'tipo'               => array( 'Tipo de identificación', 'Opcional. Solo si tu formulario lo pregunta. Acepta C/R/P, Cédula/RUC/Pasaporte o códigos SRI (04, 05, 06, 07). Vacío = se deduce del número (10 dígitos cédula, 13 RUC).', '' ),
			'identificacion'     => array( 'Cédula / RUC / pasaporte', 'Obligatorio en facturas de más de $50.', 'billing_identificacion|_wc_other/perseo-sync/identificacion' ),
			'identificacion_ruc' => array( 'RUC (si va en un campo aparte)', 'Solo si el formulario pide el RUC en otro campo cuando el tipo es RUC.', '' ),
			'razonsocial'        => array( 'Nombres o razón social', 'Nombre que aparece en la factura.', 'billing_company|billing_first_name+billing_last_name' ),
			'razonsocial_ruc'    => array( 'Razón social (si es RUC)', 'Solo si el formulario la pide en otro campo para RUC.', '' ),
			'direccion'          => array( 'Dirección', '', 'billing_address_1+billing_address_2' ),
			'ciudad'             => array( 'Ciudad', '', 'billing_city' ),
			'provincia'          => array( 'Provincia', '', 'billing_state' ),
			'telefono'           => array( 'Teléfono', '', 'billing_phone' ),
			'email'              => array( 'Correo', 'A este correo Perseo envía la factura electrónica.', 'billing_email' ),
		);
	}

	/** Datos que se pueden marcar como obligatorios (la identificación sigue la regla del SRI). */
	public static function obligables() {
		return array(
			'razonsocial' => 'Nombres o razón social',
			'direccion'   => 'Dirección',
			'ciudad'      => 'Ciudad',
			'telefono'    => 'Teléfono',
			'email'       => 'Correo',
		);
	}

	public static function iniciar() {
		// Ficha congelada al crearse el pedido (después de que otros plugins guarden sus campos).
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'congelar_clasico' ), 5, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'congelar' ), 5 );

		// Validación en el checkout.
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'validar_clasico' ), 20, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'validar_bloques' ), 99, 2 );

		// Corrección desde la pantalla del pedido.
		add_action( 'woocommerce_process_shop_order_meta', array( __CLASS__, 'guardar_edicion_admin' ), 60 );
	}

	// ------------------------------------------------------------------
	// Lectura.
	// ------------------------------------------------------------------

	public static function mapa() {
		$s   = Psync_Settings::todos();
		$res = array();
		foreach ( self::campos() as $k => $c ) {
			$res[ $k ] = isset( $s[ 'mapa_' . $k ] ) ? trim( (string) $s[ 'mapa_' . $k ] ) : $c[2];
		}
		return $res;
	}

	/** Evalúa una expresión del mapa («a|b+c») con una función que devuelve el valor de una clave. */
	public static function valor( $expresion, callable $fuente ) {
		foreach ( explode( '|', (string) $expresion ) as $alternativa ) {
			$partes = array();
			foreach ( explode( '+', $alternativa ) as $clave ) {
				$clave = trim( $clave );
				if ( '' === $clave ) {
					continue;
				}
				$v = trim( (string) call_user_func( $fuente, $clave ) );
				if ( '' !== $v ) {
					$partes[] = $v;
				}
			}
			$v = trim( preg_replace( '/\s+/', ' ', implode( ' ', $partes ) ) );
			if ( '' !== $v ) {
				return $v;
			}
		}
		return '';
	}

	/** Lee claves de un pedido: getters de WooCommerce para billing_*, si no, metas (con y sin «_»). */
	public static function fuente_pedido( WC_Order $pedido ) {
		return function ( $clave ) use ( $pedido ) {
			// Campos estándar (billing_phone o _billing_phone): siempre con su getter, nunca como meta.
			$metodo = 'get_' . ltrim( $clave, '_' );
			if ( preg_match( '/^_?(billing|shipping)_[a-z0-9_]+$/', $clave ) && is_callable( array( $pedido, $metodo ) ) ) {
				$v = $pedido->$metodo();
				return is_scalar( $v ) ? trim( (string) $v ) : '';
			}
			foreach ( array_unique( array( $clave, '_' . ltrim( $clave, '_' ), ltrim( $clave, '_' ) ) ) as $k ) {
				$v = $pedido->get_meta( $k );
				if ( is_scalar( $v ) && '' !== trim( (string) $v ) ) {
					return (string) $v;
				}
			}
			return '';
		};
	}

	/** Lee claves de lo enviado en el checkout clásico (antes de que exista el pedido). */
	public static function fuente_post( array $datos ) {
		return function ( $clave ) use ( $datos ) {
			foreach ( array_unique( array( $clave, ltrim( $clave, '_' ) ) ) as $k ) {
				if ( isset( $datos[ $k ] ) && is_scalar( $datos[ $k ] ) && '' !== trim( (string) $datos[ $k ] ) ) {
					return (string) $datos[ $k ];
				}
				// phpcs:ignore WordPress.Security.NonceVerification -- WooCommerce ya verificó el checkout.
				if ( isset( $_POST[ $k ] ) && is_scalar( $_POST[ $k ] ) && '' !== trim( (string) wp_unslash( $_POST[ $k ] ) ) ) {
					return sanitize_text_field( wp_unslash( $_POST[ $k ] ) ); // phpcs:ignore
				}
			}
			return '';
		};
	}

	/**
	 * Construye los datos normalizados a partir de una fuente.
	 *
	 * @return array{tipo:string,identificacion:string,razonsocial:string,direccion:string,ciudad:string,provincia:string,telefono:string,email:string}
	 */
	public static function construir( callable $fuente, $user_id = 0 ) {
		$m     = self::mapa();
		$ident = self::valor( $m['identificacion'], $fuente );

		// Compatibilidad con el ajuste antiguo «Meta de cédula de otro plugin».
		$extra = trim( (string) Psync_Settings::get( 'meta_identificacion_extra' ) );
		if ( '' === $ident && '' !== $extra ) {
			$ident = self::valor( $extra, $fuente );
		}
		if ( '' === $ident && $user_id ) {
			$ident = (string) get_user_meta( $user_id, Psync_Checkout::META_USUARIO, true );
		}

		$tipo_raw     = self::valor( $m['tipo'], $fuente );
		$tipo         = self::normalizar_tipo( $tipo_raw, Psync_Identificacion::normalizar( $ident ) );
		$tipo_elegido = '' === trim( $tipo_raw ) ? '' : $tipo; // Lo que el cliente marcó en el formulario.
		if ( 'R' === $tipo && '' !== $m['identificacion_ruc'] ) {
			$ruc = self::valor( $m['identificacion_ruc'], $fuente );
			if ( '' !== $ruc ) {
				$ident = $ruc;
			}
		}
		$ident = Psync_Identificacion::normalizar( $ident );
		$tipo  = self::coherente( $tipo, $ident );

		$razon = '';
		if ( 'R' === $tipo && '' !== $m['razonsocial_ruc'] ) {
			$razon = self::valor( $m['razonsocial_ruc'], $fuente );
		}
		if ( '' === $razon ) {
			$razon = self::valor( $m['razonsocial'], $fuente );
		}

		return array(
			'tipo'           => $tipo,
			'tipo_elegido'   => $tipo_elegido,
			'identificacion' => $ident,
			'razonsocial'    => $razon,
			'direccion'      => self::valor( $m['direccion'], $fuente ),
			'ciudad'         => self::valor( $m['ciudad'], $fuente ),
			'provincia'      => self::valor( $m['provincia'], $fuente ),
			'telefono'       => self::valor( $m['telefono'], $fuente ),
			'email'          => sanitize_email( self::valor( $m['email'], $fuente ) ),
		);
	}

	/** C = cédula, R = RUC, P = pasaporte/exterior, F = consumidor final. */
	public static function normalizar_tipo( $valor, $ident ) {
		$v = strtoupper( trim( remove_accents( (string) $valor ) ) );
		if ( '' === $v ) {
			return '' === $ident ? 'F' : Psync_Identificacion::tipo( $ident );
		}
		$tabla = array(
			'C' => array( 'C', 'CI', 'CEDULA', 'CEDULA DE IDENTIDAD', '05' ),
			'R' => array( 'R', 'RUC', '04' ),
			'P' => array( 'P', 'PASAPORTE', 'PASSPORT', '06', '08', 'E', 'EXTRANJERO', 'IDENTIFICACION DEL EXTERIOR' ),
			'F' => array( 'F', 'CF', '07', 'CONSUMIDOR FINAL' ),
		);
		foreach ( $tabla as $tipo => $valores ) {
			if ( in_array( $v, $valores, true ) ) {
				return $tipo;
			}
		}
		foreach ( array( 'RUC' => 'R', 'CED' => 'C', 'PAS' => 'P', 'CONSUMIDOR' => 'F' ) as $aguja => $tipo ) {
			if ( false !== strpos( $v, $aguja ) ) {
				return $tipo;
			}
		}
		return '' === $ident ? 'F' : Psync_Identificacion::tipo( $ident );
	}

	/** Corrige el tipo si no cuadra con el número (p. ej. «Cédula» con 13 dígitos). */
	private static function coherente( $tipo, $ident ) {
		if ( '' === $ident || Psync_Identificacion::CONSUMIDOR_FINAL === $ident ) {
			return 'F';
		}
		$digitos = ctype_digit( $ident ) ? strlen( $ident ) : 0;
		if ( 'C' === $tipo && 13 === $digitos ) {
			return 'R';
		}
		if ( ( 'R' === $tipo || 'F' === $tipo ) && 10 === $digitos ) {
			return 'C';
		}
		if ( 'F' === $tipo ) {
			return Psync_Identificacion::tipo( $ident );
		}
		return $tipo;
	}

	// ------------------------------------------------------------------
	// Ficha del pedido.
	// ------------------------------------------------------------------

	/** Datos del pedido: la ficha congelada si existe; si no, se lee del pedido y se guarda. */
	public static function de_pedido( WC_Order $pedido, $guardar = true ) {
		$guardado = $pedido->get_meta( self::META );
		if ( is_array( $guardado ) && isset( $guardado['identificacion'] ) ) {
			return array_merge( self::vacio(), $guardado );
		}
		$d                   = self::construir( self::fuente_pedido( $pedido ), $pedido->get_customer_id() );
		$filtrada            = Psync_Identificacion::normalizar( apply_filters( 'psync_identificacion_pedido', $d['identificacion'], $pedido ) );
		if ( $filtrada !== $d['identificacion'] ) {
			$d['identificacion'] = $filtrada;
			$d['tipo']           = self::coherente( '' === $filtrada ? 'F' : Psync_Identificacion::tipo( $filtrada ), $filtrada );
		}
		$d['origen'] = 'formulario';
		$d['fecha']  = time();
		if ( $guardar && $pedido->get_id() ) {
			$pedido->update_meta_data( self::META, $d );
			$pedido->save_meta_data();
		}
		return $d;
	}

	public static function vacio() {
		return array(
			'tipo'           => 'F',
			'tipo_elegido'   => '',
			'identificacion' => '',
			'razonsocial'    => '',
			'direccion'      => '',
			'ciudad'         => '',
			'provincia'      => '',
			'telefono'       => '',
			'email'          => '',
			'origen'         => '',
			'fecha'          => 0,
		);
	}

	public static function congelar_clasico( $order_id, $posted = array(), $pedido = null ) {
		$pedido = $pedido instanceof WC_Order ? $pedido : wc_get_order( $order_id );
		if ( $pedido ) {
			self::congelar( $pedido );
		}
	}

	/** Lee los datos del formulario y los guarda en el pedido (reemplaza una ficha anterior). */
	public static function congelar( $pedido ) {
		if ( ! $pedido instanceof WC_Order ) {
			return;
		}
		$pedido->delete_meta_data( self::META );
		self::de_pedido( $pedido, true );
	}

	// ------------------------------------------------------------------
	// Validación.
	// ------------------------------------------------------------------

	/**
	 * @param float $total Total del pedido (para la regla del consumidor final).
	 * @return string[] Mensajes de error (vacío = todo bien).
	 */
	public static function validar( array $d, $total ) {
		$errores = array();
		$s       = Psync_Settings::todos();
		$cf_ok   = ! empty( $s['permitir_consumidor_final'] ) && '' !== trim( (string) $s['consumidor_final_id'] ) && (float) $total <= self::LIMITE_CONSUMIDOR_FINAL;

		if ( '' === $d['identificacion'] || 'F' === $d['tipo'] ) {
			if ( ! $cf_ok ) {
				$errores['identificacion'] = (float) $total > self::LIMITE_CONSUMIDOR_FINAL
					? sprintf( 'Para compras de más de $%s el SRI exige tu cédula, RUC o pasaporte en la factura.', number_format( self::LIMITE_CONSUMIDOR_FINAL, 2 ) )
					: 'Ingresa tu cédula, RUC o pasaporte para la factura.';
			}
		} else {
			$r = Psync_Identificacion::validar( $d['identificacion'], ! empty( $s['permitir_pasaporte'] ), false );
			if ( true !== $r ) {
				$errores['identificacion'] = $r;
			}
		}

		// Eligió RUC pero el número no es un RUC (p. ej. dejó vacío el campo del RUC).
		if ( ! isset( $errores['identificacion'] ) && isset( $d['tipo_elegido'] ) && 'R' === $d['tipo_elegido'] && 'R' !== $d['tipo'] ) {
			$errores['identificacion'] = 'Elegiste factura con RUC: ingresa el número de RUC (13 dígitos).';
		}

		$obligatorios = (array) $s['datos_obligatorios'];
		foreach ( self::obligables() as $k => $etiqueta ) {
			if ( in_array( $k, $obligatorios, true ) && '' === trim( (string) $d[ $k ] ) ) {
				$errores[ $k ] = sprintf( '%s: es obligatorio para tu factura.', $etiqueta );
			}
		}
		if ( '' !== $d['email'] && ! is_email( $d['email'] ) ) {
			$errores['email'] = 'El correo no es válido; ahí te llegará la factura electrónica.';
		}
		return $errores;
	}

	public static function validar_clasico( $datos, $errores ) {
		if ( ! self::validacion_activa() ) {
			return;
		}
		$d      = self::construir( self::fuente_post( (array) $datos ), get_current_user_id() );
		$total  = WC()->cart ? (float) WC()->cart->get_total( 'edit' ) : 0;
		$codigos = $errores->get_error_codes();
		$mapa   = self::mapa();
		foreach ( self::validar( $d, $total ) as $campo => $mensaje ) {
			// Si WooCommerce ya marcó como obligatorio el mismo campo, no repetir el aviso.
			$repetido = false;
			$expr     = isset( $mapa[ $campo ] ) ? $mapa[ $campo ] : '';
			foreach ( preg_split( '/[|+]/', $expr ) as $clave ) {
				$clave = ltrim( trim( $clave ), '_' );
				if ( '' !== $clave && ( in_array( $clave . '_required', $codigos, true ) || in_array( $clave . '_validation', $codigos, true ) ) ) {
					$repetido = true;
				}
			}
			if ( ! $repetido ) {
				$errores->add( 'psync_' . $campo, $mensaje );
			}
		}
	}

	public static function validar_bloques( $pedido, $request ) {
		if ( ! self::validacion_activa() || ! $pedido instanceof WC_Order || ! $request instanceof WP_REST_Request || 'POST' !== $request->get_method() ) {
			return;
		}
		$d       = self::construir( self::fuente_pedido( $pedido ), $pedido->get_customer_id() );
		$errores = self::validar( $d, (float) $pedido->get_total() );
		if ( $errores && class_exists( '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException' ) ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'psync_datos_factura', esc_html( implode( ' ', $errores ) ), 400 );
		}
	}

	/** Se valida si se envían pedidos o se factura (si no, los datos no se usan). */
	public static function validacion_activa() {
		return Psync_Settings::activo( 'validar_datos_checkout' ) && ( Psync_Settings::activo( 'enviar_pedidos' ) || Psync_Settings::activo( 'facturar_activo' ) );
	}

	// ------------------------------------------------------------------
	// Edición desde el pedido.
	// ------------------------------------------------------------------

	public static function guardar_edicion_admin( $order_id ) {
		// phpcs:disable WordPress.Security.NonceVerification -- WooCommerce verifica su nonce antes de esta acción.
		if ( ! current_user_can( 'edit_shop_orders' ) || ( empty( $_POST['psync_datos'] ) && empty( $_POST['psync_datos_releer'] ) ) ) {
			return;
		}
		$pedido = wc_get_order( $order_id );
		if ( ! $pedido || Psync_Sync_Facturas::facturada( $pedido ) ) {
			return; // Con factura emitida, los datos ya no se cambian.
		}
		if ( ! empty( $_POST['psync_datos_releer'] ) ) {
			self::congelar( $pedido );
			$pedido->add_order_note( 'Datos de facturación releídos del pedido.' );
			return;
		}
		$actual  = self::de_pedido( $pedido );
		$entrada = (array) wp_unslash( $_POST['psync_datos'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$nuevo   = $actual;
		foreach ( array( 'tipo', 'identificacion', 'razonsocial', 'direccion', 'ciudad', 'telefono', 'email' ) as $k ) {
			if ( isset( $entrada[ $k ] ) ) {
				$nuevo[ $k ] = 'email' === $k ? sanitize_email( $entrada[ $k ] ) : sanitize_text_field( $entrada[ $k ] );
			}
		}
		$nuevo['identificacion'] = Psync_Identificacion::normalizar( $nuevo['identificacion'] );
		$nuevo['tipo']           = self::coherente( in_array( $nuevo['tipo'], array( 'C', 'R', 'P', 'F' ), true ) ? $nuevo['tipo'] : 'F', $nuevo['identificacion'] );
		$nuevo['tipo_elegido']   = $nuevo['tipo'];
		$cambios = array();
		foreach ( $nuevo as $k => $v ) {
			if ( ! in_array( $k, array( 'origen', 'fecha', 'tipo_elegido' ), true ) && (string) $v !== (string) $actual[ $k ] ) {
				$cambios[] = $k . ': «' . $actual[ $k ] . '» → «' . $v . '»';
			}
		}
		if ( $cambios ) {
			$nuevo['origen'] = 'editado';
			$nuevo['fecha']  = time();
			$pedido->update_meta_data( self::META, $nuevo );
			// El cliente de Perseo se vuelve a resolver con la identificación corregida.
			$pedido->delete_meta_data( '_psync_cliente_id' );
			$pedido->save_meta_data();
			$pedido->add_order_note( 'Datos de facturación corregidos: ' . implode( '; ', $cambios ) );
		}
		// phpcs:enable
	}

	// ------------------------------------------------------------------
	// Detección de campos para el panel.
	// ------------------------------------------------------------------

	/**
	 * Claves de campos encontradas en los últimos pedidos: clave => [pedidos, ejemplo].
	 */
	public static function claves_detectadas( $n = 30 ) {
		global $wpdb;
		$ids = wc_get_orders(
			array(
				'limit'   => $n,
				'type'    => 'shop_order',
				'orderby' => 'date',
				'order'   => 'DESC',
				'return'  => 'ids',
			)
		);
		$res = array();
		if ( empty( $ids ) ) {
			return $res;
		}

		// Campos estándar (con HPOS no son metas, se leen con los getters).
		$ultimo = wc_get_order( $ids[0] );
		foreach ( array( 'billing_first_name', 'billing_last_name', 'billing_company', 'billing_address_1', 'billing_address_2', 'billing_city', 'billing_state', 'billing_postcode', 'billing_country', 'billing_email', 'billing_phone' ) as $k ) {
			$metodo    = 'get_' . $k;
			$res[ $k ] = array( 'pedidos' => count( $ids ), 'ejemplo' => $ultimo ? (string) $ultimo->$metodo() : '', 'estandar' => true );
		}

		$hpos  = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$tabla = $hpos ? $wpdb->prefix . 'wc_orders_meta' : $wpdb->postmeta;
		$col   = $hpos ? 'order_id' : 'post_id';
		$in    = implode( ',', array_map( 'intval', $ids ) );
		$filas = $wpdb->get_results( "SELECT meta_key, COUNT(DISTINCT {$col}) AS n, MAX(meta_value) AS ejemplo FROM {$tabla} WHERE {$col} IN ({$in}) GROUP BY meta_key" ); // phpcs:ignore
		foreach ( (array) $filas as $f ) {
			$k = (string) $f->meta_key;
			if ( isset( $res[ ltrim( $k, '_' ) ] ) || 0 === strpos( $k, '_psync' ) ) {
				continue;
			}
			if ( ! preg_match( '/billing|shipping|ced|ruc|ident|razon|tipo|document|dni|telef|phone|direcc|_wc_other\/|_wc_billing\//i', $k ) ) {
				continue;
			}
			if ( preg_match( '/^_(billing|shipping)_(first_name|last_name|company|address_[12]|city|state|postcode|country|email|phone)$/', $k ) || preg_match( '/(_hash|_index)$/', $k ) ) {
				continue; // Ya listados como estándar.
			}
			$res[ $k ] = array( 'pedidos' => (int) $f->n, 'ejemplo' => wp_html_excerpt( (string) $f->ejemplo, 40 ), 'estandar' => false );
		}
		return $res;
	}

	/** ¿El formulario usa los campos del plugin FWS/Aldeas? */
	public static function detectar_fws( array $claves ) {
		return isset( $claves['_billing_numero_id'] ) || isset( $claves['_billing_tipo_id'] );
	}

	public static function preset_fws() {
		return array(
			'mapa_tipo'               => '_billing_tipo_id',
			'mapa_identificacion'     => '_billing_numero_id',
			'mapa_identificacion_ruc' => '_billing_ruc',
			'mapa_razonsocial'        => 'billing_first_name+billing_last_name',
			'mapa_razonsocial_ruc'    => '_billing_razon_social|billing_company',
			'campo_identificacion'    => 0, // Ese formulario ya pide la identificación.
		);
	}
}
