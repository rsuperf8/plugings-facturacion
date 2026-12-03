<?php
/**
 * Panel «Perseo Sync»: ajustes por pestañas, estado, ejecución manual y registro.
 */

defined( 'ABSPATH' ) || exit;

class Psync_Admin {

	const SLUG      = 'perseo-sync';
	const CAPACIDAD = 'manage_woocommerce';

	public static function iniciar() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'registrar' ) );
		add_action( 'admin_post_psync_accion', array( __CLASS__, 'accion' ) );
		add_action( 'admin_notices', array( __CLASS__, 'avisos_globales' ) );
		add_action( 'admin_bar_menu', array( __CLASS__, 'barra_admin' ), 90 );
		add_filter( 'option_page_capability_psync', array( __CLASS__, 'capacidad' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( PSYNC_FILE ), array( __CLASS__, 'enlaces_plugin' ) );
	}

	public static function capacidad() {
		return self::CAPACIDAD;
	}

	public static function url( $pestana = 'conexion', array $extra = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG, 'tab' => $pestana ), $extra ), admin_url( 'admin.php' ) );
	}

	public static function enlaces_plugin( $enlaces ) {
		array_unshift( $enlaces, '<a href="' . esc_url( self::url() ) . '">Ajustes</a>' );
		return $enlaces;
	}

	public static function menu() {
		add_menu_page( 'Perseo Sync', 'Perseo Sync', self::CAPACIDAD, self::SLUG, array( __CLASS__, 'pagina' ), 'dashicons-update', 56 );
	}

	public static function registrar() {
		register_setting(
			'psync',
			Psync_Settings::OPCION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanear' ),
			)
		);
	}

	/** Solo sanea lo que viene del formulario del panel; otros update_option pasan intactos. */
	public static function sanear( $entrada ) {
		// phpcs:ignore WordPress.Security.NonceVerification -- options.php ya verificó el nonce.
		if ( empty( $_POST['psync_pestana'] ) || empty( $_POST['option_page'] ) || 'psync' !== $_POST['option_page'] ) {
			return $entrada;
		}
		$pestana = sanitize_key( wp_unslash( $_POST['psync_pestana'] ) ); // phpcs:ignore
		$limpio  = Psync_Settings::sanear( $entrada, $pestana );
		if ( 'conexion' === $pestana ) {
			delete_transient( 'psync_tarifas' );
		}
		return $limpio;
	}

	// ------------------------------------------------------------------
	// Avisos.
	// ------------------------------------------------------------------

	public static function avisar( $mensaje, $tipo = 'success' ) {
		set_transient( 'psync_aviso_' . get_current_user_id(), array( $mensaje, $tipo ), 120 );
	}

	public static function avisos_globales() {
		if ( ! current_user_can( self::CAPACIDAD ) ) {
			return;
		}
		if ( Psync_Plugin::plugin_oficial_activo() ) {
			echo '<div class="notice notice-error"><p><strong>Perseo Sync:</strong> el plugin oficial «Perseo Software» también está activo. Desactívalo: con los dos a la vez los pedidos se enviarían dos veces a Perseo.</p></div>';
		}
		$pantalla = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $pantalla && Psync_Sync_Facturas::activo() && in_array( $pantalla->id, array( 'dashboard', 'edit-shop_order', 'woocommerce_page_wc-orders' ), true ) ) {
			$c = self::conteo_facturas();
			if ( $c['pendientes'] || $c['sin_stock'] ) {
				echo '<div class="notice notice-warning"><p><strong>Perseo:</strong> ';
				if ( $c['pendientes'] ) {
					printf( '%d pedido(s) pagados por facturar. ', (int) $c['pendientes'] );
				}
				if ( $c['sin_stock'] ) {
					printf( '<strong style="color:#d63638">%d sin existencias en Perseo</strong> (¿se vendió en la tienda física?). ', (int) $c['sin_stock'] );
				}
				echo '<a href="' . esc_url( self::url( 'facturas' ) ) . '">Ver y facturar</a></p></div>';
			}
		}
		if ( $pantalla && false !== strpos( (string) $pantalla->id, self::SLUG ) ) {
			$aviso = get_transient( 'psync_aviso_' . get_current_user_id() );
			if ( is_array( $aviso ) ) {
				delete_transient( 'psync_aviso_' . get_current_user_id() );
				printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $aviso[1] ), wp_kses_post( $aviso[0] ) );
			}
		}
	}

	// ------------------------------------------------------------------
	// Página.
	// ------------------------------------------------------------------

	public static function pagina() {
		if ( ! current_user_can( self::CAPACIDAD ) ) {
			return;
		}
		$campos   = Psync_Settings::campos();
		$pestanas = array();
		foreach ( $campos as $k => $c ) {
			$pestanas[ $k ] = $c['titulo'];
		}
		$pestanas['facturas'] = 'Facturas y reservas';
		$pestanas['estado']   = 'Estado y registro';
		// «Avanzado» siempre al final.
		$avanzado = $pestanas['avanzado'];
		unset( $pestanas['avanzado'] );
		$pestanas['avanzado'] = $avanzado;
		$actual             = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'conexion'; // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! isset( $pestanas[ $actual ] ) ) {
			$actual = 'conexion';
		}

		echo '<div class="wrap psync"><h1>Perseo Sync para WooCommerce</h1>';
		self::estilos();

		if ( isset( $_GET['settings-updated'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			echo '<div class="notice notice-success is-dismissible"><p>Ajustes guardados.</p></div>';
		}
		if ( ! Psync_Settings::esta_configurado() && 'conexion' !== $actual ) {
			echo '<div class="notice notice-warning"><p>Primero configura la conexión con Perseo en la pestaña <a href="' . esc_url( self::url() ) . '">Conexión</a>.</p></div>';
		}

		echo '<nav class="nav-tab-wrapper">';
		foreach ( $pestanas as $k => $t ) {
			printf( '<a href="%s" class="nav-tab %s">%s</a>', esc_url( self::url( $k ) ), $k === $actual ? 'nav-tab-active' : '', esc_html( $t ) );
		}
		echo '</nav>';

		if ( 'estado' !== $actual ) {
			self::franja_estado();
		}

		if ( 'estado' === $actual ) {
			self::pagina_estado();
		} elseif ( 'facturas' === $actual ) {
			self::pagina_facturas();
		} else {
			self::pagina_ajustes( $actual, $campos[ $actual ] );
		}
		echo '</div>';
	}

	private static function pagina_ajustes( $pestana, array $def ) {
		// Completar desde Perseo lo que no necesita preguntarse (una sola opción, consumidor final, formas de pago).
		if ( in_array( $pestana, array( 'catalogo', 'pedidos', 'facturacion', 'avanzado' ), true ) && Psync_Settings::esta_configurado() ) {
			$notas = Psync_Catalogos::autoconfigurar();
			if ( $notas ) {
				echo '<div class="notice notice-success inline"><p><strong>Configurado automáticamente desde Perseo:</strong></p><ul style="list-style:disc;margin-left:20px">';
				foreach ( $notas as $n ) {
					echo '<li>' . esc_html( $n ) . '</li>';
				}
				echo '</ul></div>';
			}
		}
		$s = Psync_Settings::todos();
		if ( in_array( $pestana, array( 'pedidos', 'facturacion' ), true ) && Psync_Settings::esta_configurado() && Psync_Catalogos::falta_banco() ) {
			echo '<div class="notice notice-warning inline"><p>Hay métodos de pago que se registran como <strong>depósito / transferencia</strong>: elige la <strong>Cuenta bancaria</strong> en la pestaña <a href="' . esc_url( self::url( 'facturacion' ) ) . '">Facturación</a>. Sin ella esas ventas no se pueden facturar.</p></div>';
		}

		if ( 'catalogo' === $pestana && $s['sync_productos'] && function_exists( 'wc_tax_enabled' ) ) {
			if ( ! wc_tax_enabled() ) {
				echo '<div class="notice notice-info inline"><p><strong>Los impuestos de WooCommerce están desactivados:</strong> el precio se guarda con IVA (el total que paga el cliente) y al facturar se desglosa con el IVA de cada producto en Perseo. Para que la tienda también muestre el IVA igual que Perseo, activa los impuestos (WooCommerce → Ajustes → General), elige «Sí, introduciré los precios con impuestos» y marca aquí «Impuestos (IVA)».</p></div>';
			} elseif ( ! wc_prices_include_tax() ) {
				echo '<div class="notice notice-info inline"><p>WooCommerce está configurado para introducir los precios <strong>sin</strong> IVA: el plugin guarda el precio sin IVA de Perseo y WooCommerce le suma el impuesto de la clase del producto. Si prefieres guardar el precio final, elige «Sí, introduciré los precios con impuestos» en WooCommerce → Ajustes → Impuestos.</p></div>';
			}
		}
		if ( 'pedidos' === $pestana && $s['enviar_pedidos'] && ! $s['campo_identificacion'] && '' === trim( (string) $s['meta_identificacion_extra'] ) ) {
			echo '<div class="notice notice-warning inline"><p>No se está pidiendo la cédula/RUC en el checkout: los pedidos solo se podrán enviar con el cliente «Consumidor final» o con clientes que ya tengan su identificación en el perfil.</p></div>';
		}

		if ( 'datos' === $pestana ) {
			self::datos_antes_del_formulario();
		}

		echo '<form method="post" action="options.php">';
		settings_fields( 'psync' );
		printf( '<input type="hidden" name="psync_pestana" value="%s" />', esc_attr( $pestana ) );

		foreach ( $def['secciones'] as $seccion ) {
			echo '<h2>' . esc_html( $seccion['titulo'] ) . '</h2>';
			if ( ! empty( $seccion['descripcion'] ) ) {
				echo '<p class="description">' . esc_html( $seccion['descripcion'] ) . '</p>';
			}
			echo '<table class="form-table" role="presentation">';
			foreach ( Psync_Settings::campos_de_seccion( $seccion ) as $clave => $campo ) {
				$clase = isset( $campo['clase'] ) ? $campo['clase'] : '';
				printf( '<tr class="%s"><th scope="row"><label for="psync-%s">%s</label></th><td>', esc_attr( $clase ), esc_attr( $clave ), esc_html( $campo['etiqueta'] ) );
				self::campo( $clave, $campo, isset( $s[ $clave ] ) ? $s[ $clave ] : '' );
				if ( ! empty( $campo['despues'] ) && is_callable( $campo['despues'] ) && Psync_Settings::esta_configurado() ) {
					echo '<p>' . wp_kses_post( call_user_func( $campo['despues'] ) ) . '</p>';
				}
				if ( ! empty( $campo['ayuda'] ) ) {
					echo '<p class="description">' . wp_kses_post( $campo['ayuda'] ) . '</p>';
				}
				echo '</td></tr>';
			}
			echo '</table>';
		}
		submit_button( 'Guardar cambios' );
		echo '</form>';

		if ( 'facturacion' === $pestana ) {
			self::catalogos_perseo();
		}
		if ( 'catalogo' === $pestana ) {
			Psync_Excepciones::resumen();
		}
		if ( 'datos' === $pestana ) {
			self::datos_despues_del_formulario();
		}

		if ( 'conexion' === $pestana ) {
			echo '<hr><h2>Probar conexión</h2><p>Guarda primero los cambios. La prueba pide a Perseo la lista de tarifas.</p>';
			self::boton_accion( 'probar', 'Probar conexión', array(), 'button-secondary', ! Psync_Settings::esta_configurado() );
			?>
			<script>
			( function () {
				var tipo = document.getElementById( 'psync-tipo' );
				if ( ! tipo ) { return; }
				function alternar() {
					var pc = tipo.value === 'PC';
					document.querySelectorAll( '.psync-solo-pc' ).forEach( function ( el ) { el.style.display = pc ? '' : 'none'; } );
					document.querySelectorAll( '.psync-solo-web' ).forEach( function ( el ) { el.style.display = pc ? 'none' : ''; } );
				}
				tipo.addEventListener( 'change', alternar );
				alternar();
			} )();
			</script>
			<?php
		}
	}

	private static function campo( $clave, array $c, $valor ) {
		$nombre = Psync_Settings::OPCION . '[' . $clave . ']';
		$id     = 'psync-' . $clave;
		switch ( $c['tipo'] ) {
			case 'checkbox':
				printf(
					'<label><input type="checkbox" id="%s" name="%s" value="1" %s /> %s</label>',
					esc_attr( $id ),
					esc_attr( $nombre ),
					checked( ! empty( $valor ), true, false ),
					esc_html( isset( $c['texto'] ) ? $c['texto'] : '' )
				);
				break;

			case 'checkboxes':
				$valor = (array) $valor;
				echo '<fieldset>';
				foreach ( is_array( $c['opciones'] ) ? $c['opciones'] : Psync_Settings::opciones( $c['opciones'] ) as $k => $t ) {
					printf(
						'<label class="psync-check"><input type="checkbox" name="%s[]" value="%s" %s /> %s</label>',
						esc_attr( $nombre ),
						esc_attr( $k ),
						checked( in_array( (string) $k, array_map( 'strval', $valor ), true ), true, false ),
						esc_html( $t )
					);
				}
				echo '</fieldset>';
				break;

			case 'select':
				$opciones = $c['opciones'];
				if ( is_string( $opciones ) ) {
					$opciones = self::opciones_dinamicas( $opciones, $valor );
					if ( null === $opciones ) {
						printf( '<input type="text" class="small-text" id="%s" name="%s" value="%s" /> ', esc_attr( $id ), esc_attr( $nombre ), esc_attr( $valor ) );
						echo '<span class="description">No se pudieron cargar las tarifas desde Perseo; escribe el <code>tarifasid</code> a mano o revisa la conexión.</span>';
						break;
					}
				}
				printf( '<select id="%s" name="%s">', esc_attr( $id ), esc_attr( $nombre ) );
				foreach ( $opciones as $k => $t ) {
					printf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( (string) $valor, (string) $k, false ), esc_html( $t ) );
				}
				echo '</select>';
				break;

			case 'catalogo':
				$opciones = Psync_Catalogos::opciones( $c['catalogo'] );
				if ( null === $opciones ) {
					printf( '<input type="text" class="small-text" id="%s" name="%s" value="%s" /> ', esc_attr( $id ), esc_attr( $nombre ), esc_attr( $valor ) );
					echo '<span class="description">No se pudo leer la lista desde Perseo (revisa la conexión); puedes escribir el número a mano.</span>';
					break;
				}
				$valor = (string) $valor;
				printf( '<select id="%s" name="%s">', esc_attr( $id ), esc_attr( $nombre ) );
				if ( '' === $valor || ! empty( $c['opcional'] ) || ! isset( $opciones[ $valor ] ) ) {
					printf( '<option value="" %s>%s</option>', selected( $valor, '', false ), esc_html( ! empty( $c['opcional'] ) ? '— Ninguna —' : '— Elige —' ) );
				}
				if ( '' !== $valor && ! isset( $opciones[ $valor ] ) ) {
					printf( '<option value="%s" selected>%s</option>', esc_attr( $valor ), esc_html( $valor . ' — no existe en Perseo' ) );
				}
				foreach ( $opciones as $k => $t ) {
					printf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( $valor, (string) $k, false ), esc_html( $t ) );
				}
				echo '</select>';
				if ( '' !== $valor && ! isset( $opciones[ $valor ] ) ) {
					echo ' <span class="psync-error">El valor guardado no existe en Perseo: elige uno de la lista.</span>';
				} elseif ( empty( $opciones ) ) {
					echo ' <span class="psync-aviso">Perseo no tiene ninguno registrado.</span>';
				}
				break;

			case 'formas_pago':
				$formas  = Psync_Catalogos::opciones( 'formas' );
				$mapa    = Psync_Catalogos::mapa_leer( $valor );
				$metodos = Psync_Catalogos::metodos_woo();
				if ( null === $formas ) {
					printf( '<textarea id="%s" name="%s" rows="4" class="large-text code">%s</textarea>', esc_attr( $id ), esc_attr( $nombre ), esc_textarea( $valor ) );
					echo '<p class="description">No se pudo leer la lista desde Perseo.</p>';
					break;
				}
				$bancos   = Psync_Catalogos::opciones( 'bancos' );
				$tarjetas = Psync_Catalogos::opciones( 'tarjetas' );
				$tipos    = array();
				foreach ( array_keys( $formas ) as $k ) {
					$tipos[ $k ] = Psync_Catalogos::tipo_forma( $k );
				}
				echo '<table class="widefat striped psync-formas" style="max-width:900px"><thead><tr><th>Método de pago de la tienda</th><th>Forma de pago en Perseo</th><th>Cuenta bancaria / tarjeta</th></tr></thead><tbody>';
				// Primero los activos; los inactivos que ya tengan una forma también se muestran.
				uasort(
					$metodos,
					function ( $a, $b ) {
						return (int) $b[1] - (int) $a[1];
					}
				);
				foreach ( $metodos as $metodo => $info ) {
					if ( ! $info[1] && ! isset( $mapa[ $metodo ] ) ) {
						continue;
					}
					$fila   = isset( $mapa[ $metodo ] ) ? $mapa[ $metodo ] : array( '', '', '', '' );
					$actual = (string) $fila[0];
					$base   = $nombre . '[' . $metodo . ']';
					printf( '<tr><td>%s <code>%s</code>%s</td><td><select class="psync-forma" name="%s">', esc_html( $info[0] ), esc_html( $metodo ), $info[1] ? '' : ' <span class="psync-gris">(desactivado)</span>', esc_attr( $base . '[forma]' ) );
					printf( '<option value="" data-tipo="%s">%s</option>', esc_attr( Psync_Catalogos::tipo_forma( Psync_Settings::get( 'forma_pago_empresaid' ) ) ), esc_html( '— La de «Cualquier otro método» —' ) );
					if ( '' !== $actual && ! isset( $formas[ $actual ] ) ) {
						printf( '<option value="%s" selected>%s</option>', esc_attr( $actual ), esc_html( $actual . ' — no existe en Perseo' ) );
					}
					foreach ( $formas as $k => $t ) {
						printf( '<option value="%s" data-tipo="%s" %s>%s</option>', esc_attr( $k ), esc_attr( $tipos[ $k ] ), selected( $actual, (string) $k, false ), esc_html( $t ) );
					}
					echo '</select></td><td>';
					// Cuenta bancaria (solo depósito/transferencia).
					echo '<span class="psync-solo-DP">';
					if ( is_array( $bancos ) && $bancos ) {
						printf( '<select name="%s"><option value="">%s</option>', esc_attr( $base . '[banco]' ), esc_html( '— La cuenta por defecto (Facturación) —' ) );
						foreach ( $bancos as $k => $t ) {
							printf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( (string) $fila[2], (string) $k, false ), esc_html( $t ) );
						}
						echo '</select>';
					} else {
						echo '<span class="psync-gris">Sin cuentas bancarias en Perseo.</span>';
					}
					echo '</span>';
					// Tarjeta (solo tarjeta de crédito).
					echo '<span class="psync-solo-TA">';
					if ( is_array( $tarjetas ) && $tarjetas ) {
						printf( '<select name="%s"><option value="">%s</option>', esc_attr( $base . '[tarjeta]' ), esc_html( '— Sin indicar —' ) );
						foreach ( $tarjetas as $k => $t ) {
							printf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( (string) $fila[3], (string) $k, false ), esc_html( $t ) );
						}
						echo '</select>';
					} else {
						echo '<span class="psync-gris">Se registra en la caja (pestaña Facturación).</span>';
					}
					echo '</span>';
					echo '<span class="psync-solo-otro psync-gris">Se registra en la caja (pestaña Facturación).</span>';
					echo '</td></tr>';
				}
				echo '</tbody></table>';
				?>
				<script>
				( function () {
					function ajustar( sel ) {
						var op = sel.options[ sel.selectedIndex ], tipo = op ? op.getAttribute( 'data-tipo' ) || '' : '', fila = sel.closest( 'tr' );
						fila.querySelector( '.psync-solo-DP' ).style.display = tipo === 'DP' ? '' : 'none';
						fila.querySelector( '.psync-solo-TA' ).style.display = tipo === 'TA' ? '' : 'none';
						fila.querySelector( '.psync-solo-otro' ).style.display = ( tipo === 'DP' || tipo === 'TA' ) ? 'none' : '';
					}
					document.querySelectorAll( '.psync-formas .psync-forma' ).forEach( function ( sel ) {
						ajustar( sel );
						sel.addEventListener( 'change', function () { ajustar( sel ); } );
					} );
				} )();
				</script>
				<?php
				break;

			case 'envios':
				$metodos = Psync_Catalogos::metodos_envio();
				$mapa    = Psync_Catalogos::mapa_envios();
				if ( ! $metodos ) {
					echo '<p class="psync-aviso">No hay métodos de envío configurados en WooCommerce → Ajustes → Envío.</p>';
					break;
				}
				echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>Zona</th><th>Método de envío</th><th>Costo en la tienda</th><th>Código en Perseo</th></tr></thead><tbody>';
				foreach ( $metodos as $k => $m ) {
					$codigo = isset( $mapa[ $k ] ) ? $mapa[ $k ] : '';
					printf(
						'<tr><td>%s</td><td>%s%s</td><td>%s</td><td><input type="text" name="%s[%s]" value="%s" placeholder="%s" style="width:120px"> %s</td></tr>',
						esc_html( $m[0] ),
						esc_html( $m[1] ),
						$m[3] ? '' : ' <span class="psync-gris">(desactivado)</span>',
						esc_html( '' !== $m[2] ? ( is_numeric( $m[2] ) ? '$' . wc_format_decimal( $m[2], 2 ) : $m[2] ) : '—' ),
						esc_attr( $nombre ),
						esc_attr( $k ),
						esc_attr( $codigo ),
						esc_attr( (string) Psync_Settings::get( 'envio_productosid' ) ),
						wp_kses_post( Psync_Catalogos::resumen_codigo( $codigo ) )
					);
				}
				echo '</tbody></table>';
				break;

			case 'number':
				printf(
					'<input type="number" class="small-text" id="%s" name="%s" value="%s" %s %s />',
					esc_attr( $id ),
					esc_attr( $nombre ),
					esc_attr( $valor ),
					isset( $c['min'] ) ? 'min="' . (int) $c['min'] . '"' : '',
					isset( $c['max'] ) ? 'max="' . (int) $c['max'] . '"' : ''
				);
				break;

			case 'textarea':
				printf( '<textarea id="%s" name="%s" rows="4" class="large-text code">%s</textarea>', esc_attr( $id ), esc_attr( $nombre ), esc_textarea( $valor ) );
				break;

			case 'mapa':
				printf( '<input type="text" class="large-text code" id="%s" name="%s" value="%s" list="psync-claves" autocomplete="off" />', esc_attr( $id ), esc_attr( $nombre ), esc_attr( $valor ) );
				break;

			case 'date':
				printf( '<input type="date" id="%s" name="%s" value="%s" />', esc_attr( $id ), esc_attr( $nombre ), esc_attr( $valor ) );
				break;

			case 'password':
				printf(
					'<input type="password" class="regular-text" id="%s" name="%s" value="" autocomplete="new-password" placeholder="%s" />',
					esc_attr( $id ),
					esc_attr( $nombre ),
					'' !== (string) $valor ? esc_attr( 'Guardado (…' . substr( (string) $valor, -4 ) . '). Déjalo vacío para no cambiarlo.' ) : ''
				);
				break;

			default:
				printf( '<input type="text" class="regular-text" id="%s" name="%s" value="%s" />', esc_attr( $id ), esc_attr( $nombre ), esc_attr( $valor ) );
		}
	}

	private static function opciones_dinamicas( $tipo, $valor ) {
		if ( ! Psync_Settings::esta_configurado() ) {
			return null;
		}
		try {
			$tarifas = ( new Psync_Api() )->tarifas_cacheadas();
		} catch ( Throwable $e ) {
			return null;
		}
		$opciones = array();
		if ( 'tarifas_opcional' === $tipo ) {
			$opciones[''] = '— Ninguna —';
		} elseif ( '' === (string) $valor ) {
			$opciones[''] = '— Elige una tarifa —';
		}
		foreach ( $tarifas as $id => $desc ) {
			$opciones[ (string) $id ] = $desc . ' (' . $id . ')';
		}
		if ( '' !== (string) $valor && ! isset( $opciones[ (string) $valor ] ) ) {
			$opciones[ (string) $valor ] = 'Tarifa ' . $valor . ' (ya no existe en Perseo)';
		}
		return $opciones;
	}

	// ------------------------------------------------------------------
	// Pestaña de estado.
	// ------------------------------------------------------------------

	private static function pagina_estado() {
		$estado   = Psync_Plugin::estado();
		$proximas = Psync_Scheduler::proximas();
		$crones   = array(
			'impuestos'  => Psync_Scheduler::CRON_CATALOGO,
			'categorias' => Psync_Scheduler::CRON_CATALOGO,
			'productos'  => Psync_Scheduler::CRON_CATALOGO,
			'stock'      => Psync_Scheduler::CRON_STOCK,
			'clientes'   => Psync_Scheduler::CRON_CLIENTES,
			'pedidos'    => Psync_Scheduler::CRON_PEDIDOS,
			'facturas'   => Psync_Scheduler::CRON_FACTURAS,
		);
		$fmt = function ( $ts ) {
			return $ts ? esc_html( wp_date( 'd/m/Y H:i:s', (int) $ts ) ) : '—';
		};

		echo '<h2>Procesos</h2>';
		if ( Psync_Settings::esta_configurado() ) {
			$api = new Psync_Api();
			echo '<p>Servidor: <code>' . esc_html( $api->url_base() ) . '</code></p>';
		}
		echo '<table class="widefat striped psync-tabla"><thead><tr><th>Proceso</th><th>Última ejecución</th><th>Resultado</th><th>Próxima automática</th><th></th></tr></thead><tbody>';
		foreach ( Psync_Plugin::procesos() as $k => $p ) {
			$e = isset( $estado[ $k ] ) ? $estado[ $k ] : array();
			if ( empty( $e ) ) {
				$res = '<span class="psync-gris">Nunca</span>';
			} elseif ( null === $e['ok'] ) {
				$res = '<span class="psync-gris">En ejecución…</span>';
			} else {
				$res = sprintf( '<span class="psync-%s">%s</span> %s', $e['ok'] ? 'ok' : 'error', $e['ok'] ? '✔' : '✖', esc_html( $e['mensaje'] ) );
			}
			$prox = isset( $proximas[ $crones[ $k ] ] ) && $proximas[ $crones[ $k ] ] ? $fmt( $proximas[ $crones[ $k ] ] ) : '<span class="psync-gris">Desactivada</span>';
			echo '<tr><td><strong>' . esc_html( $p['etiqueta'] ) . '</strong></td><td>' . ( empty( $e['inicio'] ) ? '—' : $fmt( $e['inicio'] ) ) . '</td><td>' . wp_kses_post( $res ) . '</td><td>' . wp_kses_post( $prox ) . '</td><td class="psync-acciones">';
			self::boton_accion( 'ejecutar', 'Ejecutar ahora', array( 'proceso' => $k ), 'button-small', ! Psync_Settings::esta_configurado() );
			if ( 'productos' === $k ) {
				self::boton_accion( 'ejecutar', 'Forzar todo', array( 'proceso' => $k, 'forzar' => 1 ), 'button-small', ! Psync_Settings::esta_configurado(), 'Vuelve a escribir precios, nombres y categorías de todos los productos aunque no hayan cambiado en Perseo. ¿Continuar?' );
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description">«Ejecutar ahora» deja la tarea en cola y se procesa en segundo plano en unos segundos; recarga la página para ver el resultado. Historial completo de tareas en <a href="' . esc_url( admin_url( 'admin.php?page=wc-status&tab=action-scheduler&s=psync' ) ) . '">WooCommerce → Estado → Acciones programadas</a>.</p>';

		if ( Psync_Settings::activo( 'sync_imagenes' ) ) {
			echo '<p>';
			self::boton_accion( 'imagenes', 'Volver a descargar todas las imágenes', array(), 'button-secondary', false, 'Se volverán a revisar las imágenes de todos los productos vinculados. ¿Continuar?' );
			echo '</p>';
		}

		// Bloqueos.
		$bloqueos = Psync_Lock::activos();
		if ( $bloqueos ) {
			echo '<h2>Procesos en curso</h2><p class="description">Cada bloqueo caduca solo. Libéralo a mano solo si sabes que el proceso se detuvo.</p><table class="widefat striped psync-tabla"><thead><tr><th>Bloqueo</th><th>Caduca</th><th></th></tr></thead><tbody>';
			foreach ( $bloqueos as $nombre => $expira ) {
				echo '<tr><td><code>' . esc_html( $nombre ) . '</code></td><td>' . $fmt( $expira ) . '</td><td>'; // phpcs:ignore
				self::boton_accion( 'liberar', 'Liberar', array( 'nombre' => $nombre ), 'button-small' );
				echo '</td></tr>';
			}
			echo '</tbody></table>';
		}

		// Registro.
		echo '<h2>Registro reciente</h2>';
		$log = Psync_Logger::recientes( 200 );
		if ( empty( $log ) ) {
			echo '<p>Sin registros todavía.</p>';
		} else {
			echo '<table class="widefat striped psync-tabla psync-log"><thead><tr><th>Fecha</th><th>Nivel</th><th>Proceso</th><th>Mensaje</th></tr></thead><tbody>';
			foreach ( $log as $l ) {
				printf( '<tr class="psync-nivel-%s"><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>', esc_attr( $l[1] ), $fmt( $l[0] ), esc_html( $l[1] ), esc_html( $l[2] ), esc_html( $l[3] ) ); // phpcs:ignore
			}
			echo '</tbody></table><p>';
			self::boton_accion( 'vaciar_log', 'Vaciar registro', array(), 'button-secondary' );
			echo ' <a href="' . esc_url( admin_url( 'admin.php?page=wc-status&tab=logs&source=perseo-sync' ) ) . '">Registro completo en WooCommerce</a></p>';
		}
	}

	/** Lista de claves detectadas (para autocompletar el mapa) y sugerencia del preset FWS. */
	private static function datos_antes_del_formulario() {
		$claves = Psync_Datos_Cliente::claves_detectadas();
		echo '<datalist id="psync-claves">';
		foreach ( $claves as $k => $c ) {
			printf( '<option value="%s">%s</option>', esc_attr( $k ), esc_html( '' !== $c['ejemplo'] ? 'p. ej. ' . $c['ejemplo'] : '' ) );
		}
		foreach ( array( 'billing_identificacion', '_wc_other/perseo-sync/identificacion' ) as $k ) {
			if ( ! isset( $claves[ $k ] ) ) {
				printf( '<option value="%s">Campo propio del plugin</option>', esc_attr( $k ) );
			}
		}
		echo '</datalist>';

		if ( Psync_Datos_Cliente::detectar_fws( $claves ) && '_billing_numero_id' !== Psync_Settings::get( 'mapa_identificacion' ) ) {
			echo '<div class="notice notice-info inline"><p><strong>Tus pedidos usan los campos del formulario del plugin FWS</strong> (<code>_billing_tipo_id</code>, <code>_billing_numero_id</code>, <code>_billing_ruc</code>, <code>_billing_razon_social</code>). Puedes configurar el mapa para leerlos en un clic; también se desactivará el campo propio para no pedir la cédula dos veces.</p><p>';
			self::boton_accion( 'preset_fws', 'Usar los campos del formulario FWS', array(), 'button-primary' );
			echo '</p></div>';
		}
	}

	/** Campos detectados en pedidos reales y vista previa con un pedido. */
	private static function datos_despues_del_formulario() {
		$claves = Psync_Datos_Cliente::claves_detectadas();
		echo '<hr><h2>Campos encontrados en tus últimos pedidos</h2>';
		if ( empty( $claves ) ) {
			echo '<p>Aún no hay pedidos. Cuando los haya, aquí verás las claves de todos los campos de tu formulario.</p>';
		} else {
			echo '<p class="description">Estas son las claves que puedes usar en el mapa (al escribir en cada casilla aparecen como sugerencia).</p>';
			echo '<table class="widefat striped psync-tabla" style="max-width:900px"><thead><tr><th>Clave</th><th>Valor de ejemplo</th><th>En pedidos</th></tr></thead><tbody>';
			foreach ( $claves as $k => $c ) {
				printf( '<tr><td><code>%s</code>%s</td><td>%s</td><td>%d</td></tr>', esc_html( $k ), $c['estandar'] ? ' <small class="psync-gris">(WooCommerce)</small>' : '', esc_html( $c['ejemplo'] ), (int) $c['pedidos'] );
			}
			echo '</tbody></table>';
		}

		// Vista previa.
		$ids = wc_get_orders( array( 'limit' => 15, 'type' => 'shop_order', 'orderby' => 'date', 'order' => 'DESC', 'return' => 'ids' ) );
		if ( empty( $ids ) ) {
			return;
		}
		$elegido = isset( $_GET['probar'] ) ? absint( $_GET['probar'] ) : (int) $ids[0]; // phpcs:ignore WordPress.Security.NonceVerification
		echo '<h2 id="psync-probar">Probar el mapa con un pedido</h2><form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '#psync-probar">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><input type="hidden" name="tab" value="datos"><select name="probar">';
		foreach ( $ids as $id ) {
			$o = wc_get_order( $id );
			printf( '<option value="%d" %s>#%s — %s — %s</option>', (int) $id, selected( $elegido, (int) $id, false ), esc_html( $o->get_order_number() ), esc_html( $o->get_formatted_billing_full_name() ), esc_html( wp_strip_all_tags( wc_price( $o->get_total() ) ) ) );
		}
		echo '</select> <button class="button">Probar</button></form>';

		$pedido = wc_get_order( $elegido );
		if ( ! $pedido ) {
			return;
		}
		$leido   = Psync_Datos_Cliente::construir( Psync_Datos_Cliente::fuente_pedido( $pedido ), $pedido->get_customer_id() );
		$ficha   = $pedido->get_meta( Psync_Datos_Cliente::META );
		$errores = Psync_Datos_Cliente::validar( $leido, (float) $pedido->get_total() );
		$mapa    = Psync_Datos_Cliente::mapa();
		$etiq    = array(
			'tipo'           => 'Tipo de identificación',
			'identificacion' => 'Identificación',
			'razonsocial'    => 'Nombres / razón social',
			'direccion'      => 'Dirección',
			'ciudad'         => 'Ciudad',
			'provincia'      => 'Provincia',
			'telefono'       => 'Teléfono',
			'email'          => 'Correo',
		);
		$tipos   = array( 'C' => 'Cédula', 'R' => 'RUC', 'P' => 'Pasaporte', 'F' => 'Consumidor final' );
		echo '<table class="widefat striped psync-tabla" style="max-width:1100px"><thead><tr><th>Dato</th><th>Se lee de</th><th>Valor con el mapa actual</th><th>Guardado en el pedido</th><th></th></tr></thead><tbody>';
		foreach ( $etiq as $k => $t ) {
			$expr = 'identificacion' === $k ? $mapa['identificacion'] . ( '' !== $mapa['identificacion_ruc'] ? ' (RUC: ' . $mapa['identificacion_ruc'] . ')' : '' ) : ( 'razonsocial' === $k ? $mapa['razonsocial'] . ( '' !== $mapa['razonsocial_ruc'] ? ' (RUC: ' . $mapa['razonsocial_ruc'] . ')' : '' ) : ( isset( $mapa[ $k ] ) ? $mapa[ $k ] : '' ) );
			$v    = 'tipo' === $k ? $tipos[ $leido['tipo'] ] : $leido[ $k ];
			$g    = is_array( $ficha ) && isset( $ficha[ $k ] ) ? ( 'tipo' === $k && isset( $tipos[ $ficha[ $k ] ] ) ? $tipos[ $ficha[ $k ] ] : $ficha[ $k ] ) : '—';
			$ok   = isset( $errores[ $k ] ) ? '<span class="psync-error">✖ ' . esc_html( $errores[ $k ] ) . '</span>' : ( '' === (string) $v ? '<span class="psync-gris">vacío</span>' : '<span class="psync-ok">✔</span>' );
			printf( '<tr><td><strong>%s</strong></td><td><code>%s</code></td><td>%s</td><td>%s</td><td>%s</td></tr>', esc_html( $t ), esc_html( '' !== $expr ? $expr : '(se deduce)' ), esc_html( $v ), esc_html( $g ), wp_kses_post( $ok ) );
		}
		echo '</tbody></table>';
		if ( is_array( $ficha ) ) {
			echo '<p class="description">«Guardado en el pedido» es la copia que se tomó al crearse el pedido: es la que se envía a Perseo, aunque cambies el mapa o el formulario después.</p>';
		}
	}

	/** Enlace con nonce a una acción (para usar dentro de otros formularios, como el del pedido). */
	public static function url_accion( $hacer, array $args = array() ) {
		return wp_nonce_url( add_query_arg( array_merge( array( 'action' => 'psync_accion', 'hacer' => $hacer ), $args ), admin_url( 'admin-post.php' ) ), 'psync_accion' );
	}

	public static function conteo_facturas() {
		$c = get_transient( 'psync_conteo_facturas' );
		if ( is_array( $c ) ) {
			return $c;
		}
		$c = array(
			'pendientes' => 0,
			'sin_stock'  => 0,
		);
		foreach ( Psync_Sync_Facturas::pendientes( 200 ) as $o ) {
			'sin_stock' === $o->get_meta( Psync_Sync_Facturas::META_ESTADO ) ? $c['sin_stock']++ : $c['pendientes']++;
		}
		set_transient( 'psync_conteo_facturas', $c, 5 * MINUTE_IN_SECONDS );
		return $c;
	}

	/** Tablas de consulta para encontrar los IDs de facturación en Perseo. */
	private static function catalogos_perseo() {
		$catalogos = array(
			'secuencias_consulta'        => 'Secuencias',
			'cajas_consulta'             => 'Cajas',
			'almacenes_consulta'         => 'Almacenes',
			'formapagoempresa_consulta'  => 'Formas de pago (empresa)',
			'formapagosri_consulta'      => 'Formas de pago SRI',
			'bancos_consulta'            => 'Bancos',
			'medidas_consulta'           => 'Unidades de medida',
			'facturadores_consulta'      => 'Facturadores',
			'centrocosto_consulta'       => 'Centros de costo',
		);
		if ( Psync_Settings::esta_configurado() && '' !== trim( (string) Psync_Settings::get( 'secuenciasid' ) ) ) {
			try {
				$n = Psync_Sync_Facturas::numeracion();
				echo '<div class="notice notice-info inline"><p>Próxima factura de la web: <strong>' . esc_html( $n['establecimiento'] . '-' . $n['puntoemision'] . '-' . $n['secuencial'] ) . '</strong>' . ( 'local' === Psync_Settings::get( 'secuencial_modo' ) ? ' (contador propio)' : ' (numeroactual de la secuencia + 1)' ) . '.</p></div>';
			} catch ( Throwable $e ) {
				echo '<div class="notice notice-error inline"><p>Numeración: ' . esc_html( $e->getMessage() ) . '</p></div>';
			}
		}
		echo '<hr><h2>Consultar IDs en Perseo</h2><p>';
		foreach ( $catalogos as $ep => $t ) {
			echo '<a class="button button-small" href="' . esc_url( self::url( 'facturacion', array( 'ver' => $ep ) ) . '#psync-catalogo' ) . '">' . esc_html( $t ) . '</a> ';
		}
		echo '</p>';
		$ver = isset( $_GET['ver'] ) ? sanitize_key( wp_unslash( $_GET['ver'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! isset( $catalogos[ $ver ] ) ) {
			return;
		}
		echo '<h3 id="psync-catalogo">' . esc_html( $catalogos[ $ver ] ) . ' <code>' . esc_html( $ver ) . '</code></h3>';
		try {
			$filas = ( new Psync_Api() )->catalogo( $ver, true );
		} catch ( Throwable $e ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $e->getMessage() ) . '</p></div>';
			return;
		}
		if ( empty( $filas ) ) {
			echo '<p>Perseo no devolvió registros.</p>';
			return;
		}
		$columnas = array();
		foreach ( array_slice( $filas, 0, 50 ) as $f ) {
			foreach ( (array) $f as $k => $v ) {
				if ( is_scalar( $v ) && count( $columnas ) < 10 ) {
					$columnas[ $k ] = true;
				}
			}
		}
		echo '<table class="widefat striped psync-tabla"><thead><tr>';
		foreach ( array_keys( $columnas ) as $k ) {
			echo '<th>' . esc_html( $k ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( array_slice( $filas, 0, 100 ) as $f ) {
			echo '<tr>';
			foreach ( array_keys( $columnas ) as $k ) {
				$v = isset( $f[ $k ] ) && is_scalar( $f[ $k ] ) ? ( is_bool( $f[ $k ] ) ? ( $f[ $k ] ? 'sí' : 'no' ) : (string) $f[ $k ] ) : '';
				echo '<td>' . esc_html( $v ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	/** Pestaña «Facturas y reservas»: lo que falta facturar y lo que la web tiene reservado. */
	private static function pagina_facturas() {
		$fmt = function ( $o ) {
			return $o->get_date_created() ? esc_html( $o->get_date_created()->date_i18n( 'd/m/Y H:i' ) ) : '';
		};

		// Pedidos por facturar.
		echo '<h2>Pedidos por facturar</h2>';
		if ( ! Psync_Sync_Facturas::activo() ) {
			echo '<div class="notice notice-info inline"><p>La facturación está desactivada. Actívala en la pestaña <a href="' . esc_url( self::url( 'facturacion' ) ) . '">Facturación</a>.</p></div>';
		} else {
			delete_transient( 'psync_conteo_facturas' );
			$pend = Psync_Sync_Facturas::pendientes( 100 );
			echo '<p>Los pedidos se facturan y se autorizan en el SRI al pasar a «Procesando» o «Completado».</p>';
			if ( empty( $pend ) ) {
				echo '<p>No hay pedidos pagados sin factura. 👍</p>';
			} else {
				echo '<table class="widefat striped psync-tabla"><thead><tr><th>Pedido</th><th>Fecha</th><th>Cliente</th><th>Cédula/RUC</th><th>Total</th><th>Pago</th><th>Situación</th><th></th></tr></thead><tbody>';
				foreach ( $pend as $o ) {
					$est = (string) $o->get_meta( Psync_Sync_Facturas::META_ESTADO );
					if ( 'sin_stock' === $est ) {
						$sit = '<span class="psync-error">⚠ Sin existencias en Perseo</span><br><small>' . esc_html( (string) $o->get_meta( Psync_Sync_Facturas::META_ERROR ) ) . '</small>';
					} elseif ( 'error' === $est ) {
						$sit = '<span class="psync-error">✖ Error</span><br><small>' . esc_html( (string) $o->get_meta( Psync_Sync_Facturas::META_ERROR ) ) . '</small>';
					} else {
						$sit = '<span class="psync-gris">⏳ Por facturar</span>';
					}
					printf(
						'<tr><td><a href="%s">#%s</a></td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td><a class="button button-small button-primary" href="%s">Facturar</a></td></tr>',
						esc_url( $o->get_edit_order_url() ),
						esc_html( $o->get_order_number() ),
						$fmt( $o ), // phpcs:ignore
						esc_html( $o->get_formatted_billing_full_name() ),
						esc_html( Psync_Checkout::identificacion_de_pedido( $o ) ),
						wp_kses_post( wc_price( $o->get_total() ) ),
						esc_html( $o->get_payment_method_title() ),
						wp_kses_post( $sit ),
						esc_url( self::url_accion( 'facturar', array( 'pedido' => $o->get_id() ) ) )
					);
				}
				echo '</tbody></table><p>';
				self::boton_accion( 'facturar_todos', 'Facturar todos en segundo plano', array(), 'button-primary', false, '¿Emitir en Perseo las facturas de todos los pedidos pendientes?' );
				echo '</p>';
			}

			// SRI pendientes.
			$sri = Psync_Sync_Facturas::con_estado_sri( 'pendiente', 30 );
			if ( $sri ) {
				echo '<h2>Facturas pendientes de autorizar en el SRI</h2><table class="widefat striped psync-tabla"><thead><tr><th>Pedido</th><th>Factura</th><th>Mensaje</th><th></th></tr></thead><tbody>';
				foreach ( $sri as $o ) {
					printf(
						'<tr><td><a href="%s">#%s</a></td><td>%s</td><td>%s</td><td><a class="button button-small" href="%s">Autorizar</a></td></tr>',
						esc_url( $o->get_edit_order_url() ),
						esc_html( $o->get_order_number() ),
						esc_html( (string) $o->get_meta( Psync_Sync_Facturas::META_NUMERO ) ),
						esc_html( (string) $o->get_meta( Psync_Sync_Facturas::META_SRI_MENSAJE ) ),
						esc_url( self::url_accion( 'autorizar', array( 'pedido' => $o->get_id() ) ) )
					);
				}
				echo '</tbody></table>';
			}

			// Últimas facturas.
			$ultimas = wc_get_orders(
				array(
					'limit'      => 15,
					'type'       => 'shop_order',
					'meta_key'   => Psync_Sync_Facturas::META_ESTADO, // phpcs:ignore WordPress.DB.SlowDBQuery
					'meta_value' => 'facturada', // phpcs:ignore WordPress.DB.SlowDBQuery
					'orderby'    => 'date',
					'order'      => 'DESC',
				)
			);
			if ( $ultimas ) {
				echo '<h2>Últimas facturas emitidas</h2><table class="widefat striped psync-tabla"><thead><tr><th>Pedido</th><th>Factura</th><th>Emitida</th><th>SRI</th><th></th></tr></thead><tbody>';
				foreach ( $ultimas as $o ) {
					$sri_estado = (string) $o->get_meta( Psync_Sync_Facturas::META_SRI );
					printf(
						'<tr><td><a href="%s">#%s</a></td><td><strong>%s</strong></td><td>%s</td><td>%s</td><td><a class="button button-small" target="_blank" href="%s">RIDE (PDF)</a></td></tr>',
						esc_url( $o->get_edit_order_url() ),
						esc_html( $o->get_order_number() ),
						esc_html( (string) $o->get_meta( Psync_Sync_Facturas::META_NUMERO ) ),
						esc_html( (string) $o->get_meta( Psync_Sync_Facturas::META_FECHA ) ),
						'autorizada' === $sri_estado ? '<span class="psync-ok">✔ Autorizada</span>' : ( 'pendiente' === $sri_estado ? '<span class="psync-gris">Pendiente</span>' : '—' ),
						esc_url( self::url_accion( 'pdf', array( 'pedido' => $o->get_id() ) ) )
					);
				}
				echo '</tbody></table>';
			}
		}

		// Reservas.
		echo '<h2>Reservas web</h2>';
		if ( ! Psync_Reservas::activo() ) {
			echo '<p>La reserva web está desactivada (Catálogo y stock → Existencias).</p>';
		} else {
			echo '<p class="description">Unidades vendidas en la web que Perseo todavía no descontó porque el pedido no se ha facturado. <strong>En la tienda física, no vendas estas unidades.</strong> La web ya las descuenta de su stock.</p>';
			$detalle = Psync_Reservas::detalle();
			if ( empty( $detalle ) ) {
				echo '<p>No hay unidades reservadas.</p>';
			} else {
				echo '<table class="widefat striped psync-tabla"><thead><tr><th>Producto</th><th>Código Perseo</th><th>Existencias en Perseo*</th><th>Reservadas web</th><th>Disponibles de verdad</th><th>Pedidos</th></tr></thead><tbody>';
				foreach ( $detalle as $pid => $d ) {
					$prod   = wc_get_product( $pid );
					$exist  = $prod ? $prod->get_meta( Psync_Sync_Stock::META_EXISTENCIAS ) : '';
					$links  = array();
					foreach ( $d['pedidos'] as $oid => $q ) {
						$o = wc_get_order( $oid );
						if ( $o ) {
							$links[] = sprintf( '<a href="%s">#%s</a> (%s, %s)', esc_url( $o->get_edit_order_url() ), esc_html( $o->get_order_number() ), wc_stock_amount( $q ), esc_html( wc_get_order_status_name( $o->get_status() ) ) );
						}
					}
					$real = '' !== $exist ? wc_stock_amount( (float) $exist - $d['unidades'] ) : '—';
					printf(
						'<tr><td>%s</td><td>%s</td><td>%s</td><td><strong>%s</strong></td><td>%s</td><td>%s</td></tr>',
						$prod ? '<a href="' . esc_url( get_edit_post_link( $prod->get_parent_id() ? $prod->get_parent_id() : $pid ) ) . '">' . esc_html( $prod->get_name() ) . '</a>' : '#' . (int) $pid,
						esc_html( $prod ? (string) $prod->get_meta( Psync_Sync_Productos::META_CODIGO ) : '' ),
						'' !== $exist ? esc_html( wc_stock_amount( $exist ) ) : '—',
						esc_html( wc_stock_amount( $d['unidades'] ) ),
						is_numeric( $real ) && $real < 0 ? '<span class="psync-error">' . esc_html( $real ) . ' (vendido de más)</span>' : esc_html( $real ),
						wp_kses_post( implode( '<br>', $links ) )
					);
				}
				echo '</tbody></table><p class="description">* Según la última sincronización de existencias.</p>';
			}
		}

		// Herramienta.
		echo '<h2>Marcar pedidos anteriores como facturados</h2><p>Si ya facturaste en Perseo pedidos antiguos (a mano o con otro plugin), márcalos para que no aparezcan como pendientes ni reserven stock. No se envía nada a Perseo.</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(\'¿Marcar como facturados todos los pedidos pagados anteriores a esa fecha?\');">';
		wp_nonce_field( 'psync_accion' );
		echo '<input type="hidden" name="action" value="psync_accion"><input type="hidden" name="hacer" value="marcar_anteriores">';
		echo 'Anteriores al <input type="date" name="fecha" value="' . esc_attr( current_time( 'Y-m-d' ) ) . '" required> ';
		echo '<button class="button">Marcar como facturados</button></form>';
	}

	private static function boton_accion( $hacer, $texto, array $args = array(), $clase = 'button-secondary', $deshabilitado = false, $confirmar = '' ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="psync-inline"' . ( $confirmar ? ' onsubmit="return confirm(' . esc_attr( wp_json_encode( $confirmar ) ) . ');"' : '' ) . '>';
		wp_nonce_field( 'psync_accion' );
		echo '<input type="hidden" name="action" value="psync_accion" />';
		echo '<input type="hidden" name="hacer" value="' . esc_attr( $hacer ) . '" />';
		foreach ( $args as $k => $v ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '" />';
		}
		echo '<button type="submit" class="button ' . esc_attr( $clase ) . '"' . ( $deshabilitado ? ' disabled' : '' ) . '>' . esc_html( $texto ) . '</button></form> ';
	}

	// ------------------------------------------------------------------
	// Acciones.
	// ------------------------------------------------------------------

	public static function accion() {
		if ( ! current_user_can( self::CAPACIDAD ) ) {
			wp_die( 'No tienes permiso.' );
		}
		check_admin_referer( 'psync_accion' );
		// phpcs:disable WordPress.Security.NonceVerification -- verificado arriba con check_admin_referer.
		$hacer   = isset( $_REQUEST['hacer'] ) ? sanitize_key( wp_unslash( $_REQUEST['hacer'] ) ) : '';
		$pedido  = isset( $_REQUEST['pedido'] ) ? wc_get_order( absint( $_REQUEST['pedido'] ) ) : null;
		// phpcs:enable
		$volver  = wp_get_referer() ? wp_get_referer() : self::url( 'estado' );

		switch ( $hacer ) {
			case 'probar':
				$r = ( new Psync_Api() )->probar();
				if ( $r['ok'] ) {
					$notas = Psync_Catalogos::autoconfigurar();
					if ( $notas ) {
						$r['mensaje'] .= ' Configurado automáticamente: ' . implode( ' ', $notas );
					}
				}
				self::avisar( esc_html( $r['mensaje'] ), $r['ok'] ? 'success' : 'error' );
				break;

			case 'ejecutar':
				$proceso = isset( $_REQUEST['proceso'] ) ? sanitize_key( wp_unslash( $_REQUEST['proceso'] ) ) : ''; // phpcs:ignore
				$forzar  = ! empty( $_REQUEST['forzar'] ); // phpcs:ignore
				$procs   = Psync_Plugin::procesos();
				if ( ! isset( $procs[ $proceso ] ) ) {
					self::avisar( 'Proceso desconocido.', 'error' );
					break;
				}
				// Rápidos: se ejecutan en el momento para ver el resultado al volver.
				if ( in_array( $proceso, array( 'impuestos', 'categorias', 'stock' ), true ) ) {
					$r = Psync_Plugin::ejecutar( $proceso );
					self::avisar( esc_html( $procs[ $proceso ]['etiqueta'] . ': ' . $r['mensaje'] ), $r['ok'] ? 'success' : 'error' );
				} else {
					$nuevo = Psync_Scheduler::encolar( 'psync_run', array( $proceso, $forzar ) );
					self::avisar( esc_html( $procs[ $proceso ]['etiqueta'] . ( $nuevo ? ': en cola. Se ejecuta en segundo plano en unos segundos; recarga para ver el resultado.' : ': ya estaba en cola.' ) ), 'info' );
				}
				break;

			case 'imagenes':
				global $wpdb;
				$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => Psync_Sync_Imagenes::META_FIRMA ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
				wp_cache_flush();
				$n = 0;
				foreach ( Psync_Sync_Productos::mapa() as $pid => $post_id ) {
					if ( 'product' === get_post_type( $post_id ) && Psync_Scheduler::encolar( 'psync_imagenes_producto', array( (int) $post_id, (string) $pid ) ) ) {
						$n++;
					}
				}
				self::avisar( sprintf( 'Se programó la revisión de imágenes de %d productos.', $n ), 'info' );
				break;

			case 'reintentar_pedidos':
				$n = 0;
				foreach ( Psync_Sync_Pedidos::con_error( 200 ) as $o ) {
					$o->update_meta_data( Psync_Sync_Pedidos::META_INTENTOS, 0 );
					$o->save();
					Psync_Scheduler::encolar( 'psync_enviar_pedido', array( $o->get_id() ) );
					$n++;
				}
				self::avisar( sprintf( '%d pedidos en cola para reenviar.', $n ), 'info' );
				break;

			case 'liberar':
				$nombre = isset( $_REQUEST['nombre'] ) ? sanitize_key( wp_unslash( $_REQUEST['nombre'] ) ) : ''; // phpcs:ignore
				Psync_Lock::liberar( $nombre );
				self::avisar( 'Bloqueo liberado.' );
				break;

			case 'vaciar_log':
				Psync_Logger::limpiar();
				self::avisar( 'Registro vaciado.' );
				break;

			case 'facturar':
				if ( ! $pedido ) {
					self::avisar( 'Pedido no encontrado.', 'error' );
					break;
				}
				if ( isset( $_REQUEST['cobro'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- verificado arriba.
					Psync_Admin_Pedidos::fijar_cobro( $pedido, sanitize_key( wp_unslash( $_REQUEST['cobro'] ) ) ); // phpcs:ignore
				}
				if ( isset( $_REQUEST['banco'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- verificado arriba.
					Psync_Admin_Pedidos::fijar_cuenta( $pedido, sanitize_text_field( wp_unslash( $_REQUEST['banco'] ) ) ); // phpcs:ignore
				}
				if ( isset( $_REQUEST['comprobante'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- verificado arriba.
					Psync_Admin_Pedidos::fijar_comprobante( $pedido, sanitize_text_field( wp_unslash( $_REQUEST['comprobante'] ) ) ); // phpcs:ignore
				}
				$r = Psync_Sync_Facturas::facturar( $pedido, true );
				self::avisar( esc_html( 'Pedido #' . $pedido->get_order_number() . ': ' . $r['mensaje'] ), $r['ok'] ? 'success' : 'error' );
				delete_transient( 'psync_conteo_facturas' );
				break;

			case 'facturar_todos':
				$n = 0;
				foreach ( Psync_Sync_Facturas::pendientes( 200 ) as $o ) {
					if ( 'sin_stock' !== $o->get_meta( Psync_Sync_Facturas::META_ESTADO ) && Psync_Scheduler::encolar( 'psync_facturar', array( $o->get_id() ) ) ) {
						$n++;
					}
				}
				self::avisar( sprintf( '%d pedidos en cola para facturar. Los marcados «Sin existencias» se facturan uno por uno, después de revisarlos.', $n ), 'info' );
				break;

			case 'autorizar':
				if ( ! $pedido ) {
					self::avisar( 'Pedido no encontrado.', 'error' );
					break;
				}
				$r = Psync_Sync_Facturas::autorizar( $pedido );
				self::avisar( esc_html( 'Pedido #' . $pedido->get_order_number() . ': ' . $r['mensaje'] ), $r['ok'] ? 'success' : 'warning' );
				break;

			case 'pdf':
				if ( ! $pedido ) {
					wp_die( 'Pedido no encontrado.' );
				}
				try {
					$r = Psync_Sync_Facturas::pdf( $pedido );
				} catch ( Throwable $e ) {
					wp_die( esc_html( $e->getMessage() ), 'RIDE', array( 'back_link' => true ) );
				}
				if ( isset( $r['url'] ) ) {
					wp_redirect( $r['url'] ); // phpcs:ignore WordPress.Security.SafeRedirect -- URL entregada por Perseo.
					exit;
				}
				nocache_headers();
				header( 'Content-Type: application/pdf' );
				header( 'Content-Disposition: inline; filename="' . $r['nombre'] . '"' );
				echo $r['contenido']; // phpcs:ignore WordPress.Security.EscapeOutput
				exit;

			case 'preset_fws':
				Psync_Settings::guardar( Psync_Datos_Cliente::preset_fws() );
				self::avisar( 'Mapa configurado para el formulario FWS y campo propio desactivado. Revisa la vista previa con un pedido real.' );
				$volver = self::url( 'datos' ) . '#psync-probar';
				break;

			case 'marcar_anteriores':
				$fecha = isset( $_REQUEST['fecha'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['fecha'] ) ) : ''; // phpcs:ignore
				if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $fecha ) ) {
					self::avisar( 'Fecha no válida.', 'error' );
					break;
				}
				$n = Psync_Sync_Facturas::marcar_anteriores( $fecha );
				delete_transient( 'psync_conteo_facturas' );
				self::avisar( sprintf( '%d pedidos anteriores al %s marcados como facturados (no se envió nada a Perseo).', $n, $fecha ) );
				break;
		}
		Psync_Logger::guardar();
		wp_safe_redirect( $volver );
		exit;
	}

	/**
	 * Resumen de las sincronizaciones automáticas: cuándo corrieron, qué cambiaron y si van atrasadas.
	 *
	 * @return array[] proceso => [etiqueta, inicio, ok, mensaje, cambio, cambio_mensaje, proxima, atrasada]
	 */
	public static function resumen_sincronizacion() {
		$s        = Psync_Settings::todos();
		$estado   = Psync_Plugin::estado();
		$proximas = Psync_Scheduler::proximas();
		$def      = array(
			'stock'     => array( 'Existencias', ! empty( $s['sync_stock'] ), (int) $s['intervalo_stock'], Psync_Scheduler::CRON_STOCK ),
			'productos' => array( 'Precios', ! empty( $s['sync_productos'] ), (int) $s['intervalo_catalogo'], Psync_Scheduler::CRON_CATALOGO ),
			'facturas'  => array( 'Facturas', ! empty( $s['facturar_activo'] ), (int) $s['intervalo_pedidos'], Psync_Scheduler::CRON_FACTURAS ),
		);
		$res = array();
		foreach ( $def as $k => $d ) {
			if ( ! $d[1] ) {
				continue;
			}
			$e        = isset( $estado[ $k ] ) ? $estado[ $k ] : array();
			$inicio   = isset( $e['inicio'] ) ? (int) $e['inicio'] : 0;
			$minutos  = max( 1, $d[2] );
			// Atrasada: no corrió en el triple de su intervalo (mínimo 10 minutos de margen).
			$limite   = max( 3 * $minutos * MINUTE_IN_SECONDS, ( $minutos + 10 ) * MINUTE_IN_SECONDS );
			$res[ $k ] = array(
				'etiqueta'       => $d[0],
				'inicio'         => $inicio,
				'ok'             => isset( $e['ok'] ) ? $e['ok'] : null,
				'mensaje'        => isset( $e['mensaje'] ) ? (string) $e['mensaje'] : '',
				'cambio'         => isset( $e['cambio'] ) ? (int) $e['cambio'] : 0,
				'cambio_mensaje' => isset( $e['cambio_mensaje'] ) ? (string) $e['cambio_mensaje'] : '',
				'proxima'        => isset( $proximas[ $d[3] ] ) ? (int) $proximas[ $d[3] ] : 0,
				'atrasada'       => $inicio > 0 && time() - $inicio > $limite,
				'intervalo'      => $minutos,
			);
		}
		return $res;
	}

	/** «hace 3 min (09:52)» */
	private static function hace( $ts ) {
		if ( ! $ts ) {
			return 'nunca';
		}
		$fecha = wp_date( wp_date( 'Y-m-d' ) === wp_date( 'Y-m-d', $ts ) ? 'H:i' : 'd/m H:i', $ts );
		return ( time() - $ts < 60 ? 'hace menos de 1 min' : 'hace ' . human_time_diff( $ts ) ) . ' (' . $fecha . ')';
	}

	/** Franja arriba de todas las pestañas del plugin. */
	private static function franja_estado() {
		$res = self::resumen_sincronizacion();
		if ( empty( $res ) || ! Psync_Settings::esta_configurado() ) {
			return;
		}
		echo '<div class="psync-franja">';
		foreach ( $res as $k => $r ) {
			if ( ! $r['inicio'] ) {
				$icono = '<span class="psync-gris">●</span>';
				$texto = 'todavía no se ha ejecutado';
			} elseif ( null === $r['ok'] ) {
				$icono = '<span class="psync-gris">●</span>';
				$texto = 'en ejecución…';
			} else {
				$icono = $r['ok'] && ! $r['atrasada'] ? '<span class="psync-ok">●</span>' : ( $r['ok'] ? '<span class="psync-aviso">●</span>' : '<span class="psync-error">●</span>' );
				$texto = 'última revisión ' . esc_html( self::hace( $r['inicio'] ) );
				if ( ! $r['ok'] ) {
					$texto .= ' — <span class="psync-error">falló:</span> ' . esc_html( Psync_Api::recortar( $r['mensaje'], 160 ) );
				} elseif ( 'stock' === $k ) {
					$texto .= $r['cambio'] ? ' · último cambio ' . esc_html( self::hace( $r['cambio'] ) ) . ': ' . esc_html( $r['cambio_mensaje'] ) : '';
				} else {
					$texto .= ': ' . esc_html( Psync_Api::recortar( $r['mensaje'], 200 ) );
				}
				if ( $r['atrasada'] ) {
					$texto .= ' — <span class="psync-aviso"><strong>atrasada</strong></span> (debería correr cada ' . (int) $r['intervalo'] . ' min; sin visitas a la tienda WordPress no ejecuta las tareas: conviene el cron del servidor).';
				}
			}
			if ( $r['proxima'] ) {
				$texto .= ' <span class="psync-gris">· próxima ' . ( $r['proxima'] <= time() ? 'en cuanto haya una visita' : 'en ' . esc_html( human_time_diff( $r['proxima'] ) ) ) . '</span>';
			}
			echo '<div class="psync-franja-fila">' . wp_kses_post( $icono ) . ' <strong>' . esc_html( $r['etiqueta'] ) . ':</strong> ' . wp_kses_post( $texto ) . ' ';
			if ( 'facturas' !== $k ) {
				self::boton_accion( 'ejecutar', 'Actualizar ahora', array( 'proceso' => $k ), 'button-small' );
			}
			echo '</div>';
		}
		echo '</div>';
	}

	/** «Perseo: stock hace 2 min» en la barra superior del escritorio. */
	public static function barra_admin( $barra ) {
		if ( ! current_user_can( self::CAPACIDAD ) || ! Psync_Settings::esta_configurado() ) {
			return;
		}
		$res = self::resumen_sincronizacion();
		if ( ! isset( $res['stock'] ) ) {
			return;
		}
		$r     = $res['stock'];
		$mal   = false === $r['ok'] || $r['atrasada'];
		$texto = 'Perseo: stock ' . ( $r['inicio'] ? ( time() - $r['inicio'] < 60 ? 'hace <1 min' : 'hace ' . human_time_diff( $r['inicio'] ) ) : 'sin ejecutar' );
		$barra->add_node(
			array(
				'id'    => 'psync-estado',
				'title' => ( $mal ? '⚠ ' : '' ) . esc_html( $texto ),
				'href'  => self::url( 'estado' ),
				'meta'  => array( 'title' => $mal ? 'La sincronización de existencias falló o va atrasada. Clic para ver el detalle.' : 'Última actualización de existencias desde Perseo.' ),
			)
		);
	}

	private static function estilos() {
		?>
		<style>
			.psync .form-table th { width: 260px; }
			.psync .psync-check { display: inline-block; padding-right: 18px; }
			.psync .psync-inline { display: inline-block; margin: 0 4px 4px 0; }
			.psync .psync-tabla { margin-top: 8px; }
			.psync .psync-tabla td { vertical-align: top; }
			.psync .psync-acciones { white-space: nowrap; }
			.psync .psync-ok { color: #008a20; font-weight: 600; }
			.psync .psync-error { color: #d63638; font-weight: 600; }
			.psync .psync-gris { color: #787c82; }
			.psync .psync-aviso { color: #b26200; }
			.psync .psync-franja { background: #fff; border: 1px solid #c3c4c7; border-left: 4px solid #2271b1; padding: 6px 12px; margin: 12px 0 4px; }
			.psync .psync-franja-fila { padding: 4px 0; line-height: 2; }
			.psync .psync-franja-fila .psync-inline { margin: 0 0 0 6px; vertical-align: middle; }
			.psync .psync-log td:nth-child(1) { white-space: nowrap; width: 140px; }
			.psync .psync-log td:nth-child(2), .psync .psync-log td:nth-child(3) { width: 80px; }
			.psync tr.psync-nivel-error td { background: #fcf0f1; }
			.psync tr.psync-nivel-warning td { background: #fcf9e8; }
			@media (max-width: 782px) { .psync .form-table th { width: auto; } .psync .psync-acciones { white-space: normal; } }
		</style>
		<?php
	}
}
