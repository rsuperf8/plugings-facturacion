<?php
/**
 * Campo «Cédula / RUC» en el checkout (clásico y por bloques), en el registro de
 * cuentas y en el perfil del usuario. Perseo necesita la identificación para
 * buscar o crear al cliente del pedido.
 */

defined( 'ABSPATH' ) || exit;

class Psync_Checkout {

	/** Id del campo en el checkout por bloques (se guarda como _wc_other/perseo-sync/identificacion). */
	const CAMPO_BLOQUES = 'perseo-sync/identificacion';

	/** Meta de usuario compartida con el plugin oficial. */
	const META_USUARIO = 'PerseoIdentificacion';

	public static function iniciar() {
		// Datos en el perfil del usuario (siempre, para poder corregirlos a mano).
		add_action( 'show_user_profile', array( __CLASS__, 'perfil_campos' ) );
		add_action( 'edit_user_profile', array( __CLASS__, 'perfil_campos' ) );
		add_action( 'personal_options_update', array( __CLASS__, 'perfil_guardar' ) );
		add_action( 'edit_user_profile_update', array( __CLASS__, 'perfil_guardar' ) );

		// Mostrar y editar la identificación en la pantalla del pedido.
		add_filter( 'woocommerce_admin_billing_fields', array( __CLASS__, 'campo_admin' ) );

		if ( Psync_Settings::activo( 'campo_identificacion' ) ) {
			// Checkout clásico y «Mi cuenta → Direcciones».
			add_filter( 'woocommerce_billing_fields', array( __CLASS__, 'campo_clasico' ), 20 );
			add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'validar_checkout_clasico' ), 10, 2 );
			add_action( 'woocommerce_after_save_address_validation', array( __CLASS__, 'validar_direccion' ), 10, 4 );
			add_action( 'woocommerce_checkout_update_customer', array( __CLASS__, 'copiar_a_usuario_clasico' ), 10, 2 );

			// Checkout por bloques.
			add_action( 'woocommerce_init', array( __CLASS__, 'registrar_campo_bloques' ) );
			add_action( 'woocommerce_validate_additional_field', array( __CLASS__, 'validar_campo_bloques' ), 10, 3 );
			add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'copiar_desde_bloques' ) );
		}

		if ( Psync_Settings::activo( 'campos_registro' ) ) {
			add_action( 'woocommerce_register_form', array( __CLASS__, 'registro_campos' ) );
			add_filter( 'woocommerce_registration_errors', array( __CLASS__, 'registro_validar' ), 10, 3 );
			add_action( 'woocommerce_created_customer', array( __CLASS__, 'registro_guardar' ) );
		}
	}

	private static function permitir_consumidor_final() {
		return '' !== trim( (string) Psync_Settings::get( 'consumidor_final_id' ) );
	}

	public static function validar( $valor ) {
		return Psync_Identificacion::validar( $valor, Psync_Settings::activo( 'permitir_pasaporte' ), self::permitir_consumidor_final() );
	}

	// ------------------------------------------------------------------
	// Checkout clásico.
	// ------------------------------------------------------------------

	/** El campo es obligatorio salvo que se permita consumidor final (hasta $50). */
	private static function requerido() {
		return ! Psync_Settings::activo( 'permitir_consumidor_final' );
	}

	public static function campo_clasico( $campos ) {
		$campos['billing_identificacion'] = array(
			'label'       => 'Cédula / RUC',
			'required'    => self::requerido(),
			'class'       => array( 'form-row-wide' ),
			'priority'    => 25,
			'maxlength'   => 20,
			'placeholder' => 'Para tu factura electrónica',
		);
		return $campos;
	}

	public static function validar_checkout_clasico( $datos, $errores ) {
		if ( Psync_Datos_Cliente::validacion_activa() ) {
			return; // La validación completa (con el mapa de datos) ya revisa la identificación.
		}
		if ( ! isset( $datos['billing_identificacion'] ) || '' === trim( (string) $datos['billing_identificacion'] ) ) {
			return; // WooCommerce ya avisa de que es obligatorio.
		}
		$r = self::validar( $datos['billing_identificacion'] );
		if ( true !== $r ) {
			$errores->add( 'billing_identificacion_invalida', $r, array( 'id' => 'billing_identificacion' ) );
		}
	}

	public static function validar_direccion( $user_id, $tipo, $direccion, $cliente = null ) {
		if ( 'billing' !== $tipo || empty( $_POST['billing_identificacion'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$r = self::validar( wp_unslash( $_POST['billing_identificacion'] ) ); // phpcs:ignore
		if ( true !== $r ) {
			wc_add_notice( $r, 'error' );
		} else {
			update_user_meta( $user_id, self::META_USUARIO, Psync_Identificacion::normalizar( wp_unslash( $_POST['billing_identificacion'] ) ) ); // phpcs:ignore
		}
	}

	public static function copiar_a_usuario_clasico( $cliente, $datos ) {
		if ( ! empty( $datos['billing_identificacion'] ) && $cliente instanceof WC_Customer && $cliente->get_id() ) {
			update_user_meta( $cliente->get_id(), self::META_USUARIO, Psync_Identificacion::normalizar( $datos['billing_identificacion'] ) );
		}
	}

	public static function campo_admin( $campos ) {
		$campos['identificacion'] = array(
			'label' => 'Cédula / RUC',
			'show'  => true,
		);
		return $campos;
	}

	// ------------------------------------------------------------------
	// Checkout por bloques.
	// ------------------------------------------------------------------

	public static function registrar_campo_bloques() {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}
		try {
			woocommerce_register_additional_checkout_field(
				array(
					'id'         => self::CAMPO_BLOQUES,
					'label'      => 'Cédula / RUC',
					'location'   => 'contact',
					'type'       => 'text',
					'required'   => self::requerido(),
					'attributes' => array(
						'autocomplete' => 'off',
						'maxLength'    => 20,
					),
				)
			);
		} catch ( Throwable $e ) {
			Psync_Logger::aviso( 'checkout', 'No se pudo registrar el campo en el checkout por bloques: ' . $e->getMessage() );
		}
	}

	public static function validar_campo_bloques( $errores, $id, $valor ) {
		if ( self::CAMPO_BLOQUES !== $id || '' === trim( (string) $valor ) ) {
			return;
		}
		$r = self::validar( $valor );
		if ( true !== $r ) {
			$errores->add( 'psync_identificacion_invalida', $r );
		}
	}

	/** Copia la identificación del checkout por bloques a la meta estándar del pedido y del usuario. */
	public static function copiar_desde_bloques( $pedido ) {
		if ( ! $pedido instanceof WC_Order ) {
			return;
		}
		$v = Psync_Identificacion::normalizar( $pedido->get_meta( '_wc_other/' . self::CAMPO_BLOQUES ) );
		if ( '' === $v ) {
			return;
		}
		$pedido->update_meta_data( '_billing_identificacion', $v );
		$pedido->save();
		if ( $pedido->get_customer_id() ) {
			update_user_meta( $pedido->get_customer_id(), self::META_USUARIO, $v );
			update_user_meta( $pedido->get_customer_id(), 'billing_identificacion', $v );
		}
	}

	// ------------------------------------------------------------------
	// Lectura unificada.
	// ------------------------------------------------------------------

	/** Identificación del cliente de un pedido (de la ficha de datos del pedido). */
	public static function identificacion_de_pedido( WC_Order $pedido ) {
		$d = Psync_Datos_Cliente::de_pedido( $pedido );
		return $d['identificacion'];
	}

	// ------------------------------------------------------------------
	// Registro de cuenta (Mi cuenta).
	// ------------------------------------------------------------------

	public static function registro_campos() {
		$val = function ( $k ) {
			return isset( $_POST[ $k ] ) ? esc_attr( sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		};
		?>
		<p class="woocommerce-form-row woocommerce-form-row--wide form-row form-row-wide">
			<label for="reg_billing_identificacion">Cédula / RUC&nbsp;<span class="required">*</span></label>
			<input type="text" class="woocommerce-Input input-text" name="billing_identificacion" id="reg_billing_identificacion" maxlength="20" value="<?php echo $val( 'billing_identificacion' ); // phpcs:ignore ?>" />
		</p>
		<p class="woocommerce-form-row woocommerce-form-row--wide form-row form-row-wide">
			<label for="reg_billing_phone">Teléfono&nbsp;<span class="required">*</span></label>
			<input type="tel" class="woocommerce-Input input-text" name="billing_phone" id="reg_billing_phone" value="<?php echo $val( 'billing_phone' ); // phpcs:ignore ?>" />
		</p>
		<p class="woocommerce-form-row woocommerce-form-row--wide form-row form-row-wide">
			<label for="reg_billing_address_1">Dirección&nbsp;<span class="required">*</span></label>
			<input type="text" class="woocommerce-Input input-text" name="billing_address_1" id="reg_billing_address_1" value="<?php echo $val( 'billing_address_1' ); // phpcs:ignore ?>" />
		</p>
		<?php
	}

	public static function registro_validar( $errores, $usuario, $email ) {
		// phpcs:disable WordPress.Security.NonceVerification
		$ident = isset( $_POST['billing_identificacion'] ) ? Psync_Identificacion::normalizar( wp_unslash( $_POST['billing_identificacion'] ) ) : '';
		$r     = self::validar( $ident );
		if ( true !== $r ) {
			$errores->add( 'billing_identificacion_error', $r );
		} elseif ( self::usuario_por_identificacion( $ident ) ) {
			$errores->add( 'billing_identificacion_error', 'Ya existe una cuenta con esa cédula o RUC.' );
		}
		if ( empty( $_POST['billing_phone'] ) ) {
			$errores->add( 'billing_phone_error', 'El teléfono es obligatorio.' );
		}
		if ( empty( $_POST['billing_address_1'] ) ) {
			$errores->add( 'billing_address_1_error', 'La dirección es obligatoria.' );
		}
		// phpcs:enable
		return $errores;
	}

	public static function registro_guardar( $user_id ) {
		// phpcs:disable WordPress.Security.NonceVerification
		if ( isset( $_POST['billing_identificacion'] ) ) {
			$v = Psync_Identificacion::normalizar( wp_unslash( $_POST['billing_identificacion'] ) );
			update_user_meta( $user_id, self::META_USUARIO, $v );
			update_user_meta( $user_id, 'billing_identificacion', $v );
		}
		foreach ( array( 'billing_phone', 'billing_address_1' ) as $k ) {
			if ( isset( $_POST[ $k ] ) ) {
				update_user_meta( $user_id, $k, sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) );
			}
		}
		// phpcs:enable
		if ( Psync_Settings::activo( 'exportar_clientes_registro' ) ) {
			Psync_Scheduler::encolar( 'psync_exportar_cliente', array( (int) $user_id ) );
		}
	}

	public static function usuario_por_identificacion( $ident ) {
		if ( '' === $ident ) {
			return 0;
		}
		$ids = get_users(
			array(
				'meta_key'   => self::META_USUARIO, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value' => $ident, // phpcs:ignore WordPress.DB.SlowDBQuery
				'fields'     => 'ID',
				'number'     => 1,
			)
		);
		return $ids ? (int) $ids[0] : 0;
	}

	// ------------------------------------------------------------------
	// Perfil del usuario en el escritorio.
	// ------------------------------------------------------------------

	public static function perfil_campos( $user ) {
		$campos = array(
			self::META_USUARIO => array( 'Cédula / RUC', 'Identificación con la que se busca al cliente en Perseo.' ),
			'PerseoID'         => array( 'ID en Perseo', 'clientesid en Perseo (se completa solo).' ),
			'PerseoCodigo'     => array( 'Código en Perseo', 'clientescodigo en Perseo (se completa solo).' ),
		);
		echo '<h2>Perseo</h2><table class="form-table" role="presentation">';
		foreach ( $campos as $k => $c ) {
			printf(
				'<tr><th><label for="%1$s">%2$s</label></th><td><input type="text" name="%1$s" id="%1$s" class="regular-text" value="%3$s" /><p class="description">%4$s</p></td></tr>',
				esc_attr( $k ),
				esc_html( $c[0] ),
				esc_attr( get_user_meta( $user->ID, $k, true ) ),
				esc_html( $c[1] )
			);
		}
		echo '</table>';
	}

	public static function perfil_guardar( $user_id ) {
		if ( ! current_user_can( 'edit_user', $user_id ) ) {
			return;
		}
		check_admin_referer( 'update-user_' . $user_id );
		foreach ( array( self::META_USUARIO, 'PerseoID', 'PerseoCodigo' ) as $k ) {
			if ( isset( $_POST[ $k ] ) ) {
				$v = sanitize_text_field( wp_unslash( $_POST[ $k ] ) );
				update_user_meta( $user_id, $k, self::META_USUARIO === $k ? Psync_Identificacion::normalizar( $v ) : $v );
			}
		}
	}
}
