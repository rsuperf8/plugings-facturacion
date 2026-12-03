<?php
/**
 * Integración en la pantalla de pedidos: caja «Perseo» (pedido, factura, SRI y reserva),
 * acciones «Enviar a Perseo» / «Facturar en Perseo» / «Autorizar en el SRI», columna en
 * el listado y acciones masivas. Funciona con HPOS y con el almacenamiento clásico.
 */

defined( 'ABSPATH' ) || exit;

class Psync_Admin_Pedidos {

	public static function iniciar() {
		add_action( 'add_meta_boxes', array( __CLASS__, 'meta_box' ) );
		add_filter( 'woocommerce_order_actions', array( __CLASS__, 'acciones_pedido' ) );
		add_action( 'woocommerce_order_action_psync_facturar', array( __CLASS__, 'accion_facturar' ) );
		add_action( 'woocommerce_order_action_psync_autorizar', array( __CLASS__, 'accion_autorizar' ) );
		add_action( 'woocommerce_process_shop_order_meta', array( __CLASS__, 'guardar_marca_manual' ), 50 );
		// Antes de que WooCommerce cambie el estado (prioridad 40): la cuenta ya está guardada cuando se factura.
		add_action( 'woocommerce_process_shop_order_meta', array( __CLASS__, 'guardar_cobro' ), 10 );

		// Columna en el listado (HPOS y clásico).
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( __CLASS__, 'columnas' ) );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( __CLASS__, 'columna_hpos' ), 10, 2 );
		add_filter( 'manage_edit-shop_order_columns', array( __CLASS__, 'columnas' ) );
		add_action( 'manage_shop_order_posts_custom_column', array( __CLASS__, 'columna_clasica' ), 10, 2 );

		// Acciones masivas.
		add_filter( 'bulk_actions-woocommerce_page_wc-orders', array( __CLASS__, 'acciones_masivas' ) );
		add_filter( 'bulk_actions-edit-shop_order', array( __CLASS__, 'acciones_masivas' ) );
		add_filter( 'handle_bulk_actions-woocommerce_page_wc-orders', array( __CLASS__, 'procesar_masiva' ), 10, 3 );
		add_filter( 'handle_bulk_actions-edit-shop_order', array( __CLASS__, 'procesar_masiva' ), 10, 3 );
		add_action( 'admin_notices', array( __CLASS__, 'aviso_masiva' ) );
	}

	private static function pantalla_pedidos() {
		if ( function_exists( 'wc_get_container' ) && class_exists( '\Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController' ) ) {
			$controlador = wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class );
			if ( $controlador->custom_orders_table_usage_is_enabled() ) {
				return wc_get_page_screen_id( 'shop-order' );
			}
		}
		return 'shop_order';
	}

	public static function meta_box() {
		add_meta_box( 'psync-pedido', 'Perseo', array( __CLASS__, 'pintar_meta_box' ), self::pantalla_pedidos(), 'side', 'high' );
	}

	public static function pintar_meta_box( $objeto ) {
		$pedido = $objeto instanceof WC_Order ? $objeto : wc_get_order( $objeto->ID );
		if ( ! $pedido ) {
			return;
		}
		echo '<style>.psync-caja{padding:8px 10px;margin:0 0 10px;border-left:4px solid #c3c4c7;background:#f6f7f7}.psync-caja.ok{border-color:#00a32a;background:#edfaef}.psync-caja.mal{border-color:#d63638;background:#fcf0f1}.psync-caja.pend{border-color:#dba617;background:#fcf9e8}.psync-caja p{margin:.3em 0}</style>';

		// --- Factura ---
		if ( Psync_Sync_Facturas::activo() || $pedido->get_meta( Psync_Sync_Facturas::META_ESTADO ) ) {
			$est = (string) $pedido->get_meta( Psync_Sync_Facturas::META_ESTADO );
			$num = (string) $pedido->get_meta( Psync_Sync_Facturas::META_NUMERO );
			if ( in_array( $est, array( 'facturada', 'manual', 'perseo' ), true ) ) {
				$origen = array(
					'manual' => ' (marcado a mano)',
					'perseo' => ' en Perseo (desde el pedido enviado)',
				);
				echo '<div class="psync-caja ok"><p><strong>✔ Facturado</strong>' . esc_html( isset( $origen[ $est ] ) ? $origen[ $est ] : '' ) . '</p>';
				if ( '' !== $num ) {
					echo '<p>Factura: <strong>' . esc_html( $num ) . '</strong></p>';
				}
				echo '<p><small>' . esc_html( (string) $pedido->get_meta( Psync_Sync_Facturas::META_FECHA ) ) . '</small></p>';
				if ( 'facturada' === $est ) {
					$sri = (string) $pedido->get_meta( Psync_Sync_Facturas::META_SRI );
					if ( 'autorizada' === $sri ) {
						echo '<p>SRI: <strong style="color:#00a32a">autorizada</strong><br><small style="word-break:break-all">' . esc_html( (string) $pedido->get_meta( Psync_Sync_Facturas::META_SRI_AUT ) ) . '</small></p>';
					} else {
						echo '<p>SRI: ' . ( 'pendiente' === $sri ? 'pendiente — ' . esc_html( (string) $pedido->get_meta( Psync_Sync_Facturas::META_SRI_MENSAJE ) ) : 'sin enviar' ) . '</p>';
						echo '<p><a class="button button-small" href="' . esc_url( Psync_Admin::url_accion( 'autorizar', array( 'pedido' => $pedido->get_id() ) ) ) . '">Autorizar en el SRI</a></p>';
					}
					echo '<p><a class="button button-small" target="_blank" href="' . esc_url( Psync_Admin::url_accion( 'pdf', array( 'pedido' => $pedido->get_id() ) ) ) . '">Ver RIDE (PDF)</a></p>';
				}
				echo '</div>';
			} else {
				self::pintar_cobro( $pedido, $est );
			}
		}

		// --- Pedido en Perseo ---
		if ( Psync_Sync_Pedidos::ya_enviado( $pedido ) ) {
			$ref = (string) $pedido->get_meta( Psync_Sync_Pedidos::META_REF );
			if ( $pedido->get_meta( '_psync_pedido_eliminado' ) ) {
				echo '<p>Pedido en Perseo ' . esc_html( $ref ) . ': <span style="color:#787c82">eliminado al facturar desde la tienda.</span></p>';
			} elseif ( ! Psync_Sync_Facturas::facturada( $pedido ) ) {
				echo '<p>📋 <strong>Pedido en Perseo: ' . esc_html( '' !== $ref ? $ref : 'enviado' ) . '</strong><br><small>Se puede facturar desde Perseo; la tienda lo detecta y no lo factura otra vez.</small></p>';
			}
		} elseif ( 'error' === $pedido->get_meta( Psync_Sync_Pedidos::META_ESTADO ) ) {
			echo '<p style="color:#d63638">✖ No se pudo enviar el pedido a Perseo: ' . esc_html( (string) $pedido->get_meta( Psync_Sync_Pedidos::META_ERROR ) ) . '<br><small>Se reintenta solo.</small></p>';
		}

		// --- Reserva ---
		$transf = (string) $pedido->get_meta( Psync_Reservas_Perseo::META_ESTADO );
		if ( '' !== $transf ) {
			$cod    = (string) $pedido->get_meta( Psync_Reservas_Perseo::META_CODIGO );
			$textos = array(
				'reservado' => '🔒 <strong>Reservado en Perseo</strong> (transferencia %s al almacén de reservas): la tienda física no lo ve disponible.',
				'liberado'  => 'Reserva en Perseo liberada (transferencia %s).',
				'facturado' => 'Reserva en Perseo cerrada al facturar (transferencia %s).',
				'sin_stock' => '<span style="color:#d63638">⚠ No se pudo reservar en Perseo: sin existencias%s.</span>',
				'error'     => '<span style="color:#d63638">✖ Error al reservar en Perseo%s.</span>',
			);
			if ( isset( $textos[ $transf ] ) ) {
				echo '<p>' . wp_kses_post( sprintf( $textos[ $transf ], in_array( $transf, array( 'sin_stock', 'error' ), true ) ? '' : esc_html( '' !== $cod ? $cod : '#' . $pedido->get_meta( Psync_Reservas_Perseo::META_ID ) ) ) ) . '</p>';
			}
			if ( in_array( $transf, array( 'sin_stock', 'error' ), true ) ) {
				echo '<p><small>' . esc_html( (string) $pedido->get_meta( Psync_Reservas_Perseo::META_ERROR ) ) . '</small></p>';
			}
		}
		if ( Psync_Reservas::activo() && Psync_Reservas::reserva( $pedido ) ) {
			echo '<p>🔒 <strong>Reserva web activa</strong>: sus unidades no se ofrecen en la tienda online hasta que se facture.</p>';
		}
		$dif = $pedido->get_meta( '_psync_cliente_diferencias' );
		if ( is_array( $dif ) && $dif ) {
			echo '<p style="color:#996800">⚠ El cliente existe en Perseo con otros datos: ' . esc_html( implode( '; ', $dif ) ) . '.</p>';
		}

		self::pintar_datos( $pedido );
	}

	/** «Datos para la factura»: la ficha congelada del pedido, con corrección antes de facturar. */
	private static function pintar_datos( WC_Order $pedido ) {
		$d       = Psync_Datos_Cliente::de_pedido( $pedido );
		$errores = Psync_Datos_Cliente::validar( $d, (float) $pedido->get_total() );
		$tipos   = array( 'C' => 'Cédula', 'R' => 'RUC', 'P' => 'Pasaporte', 'F' => 'Consumidor final' );
		$cliente = (string) $pedido->get_meta( '_psync_cliente_id' );
		$fijo    = Psync_Sync_Facturas::facturada( $pedido );

		echo '<hr><p><strong>Datos para la factura</strong>' . ( 'editado' === $d['origen'] ? ' <small>(corregidos a mano)</small>' : '' ) . '</p>';
		echo '<p style="line-height:1.6">';
		printf( '%s: <strong>%s</strong><br>', esc_html( $tipos[ $d['tipo'] ] ), esc_html( '' !== $d['identificacion'] ? $d['identificacion'] : '—' ) );
		printf( '%s<br>', esc_html( '' !== $d['razonsocial'] ? $d['razonsocial'] : '— sin nombre —' ) );
		printf( '<small>%s%s<br>%s · %s</small>', esc_html( $d['direccion'] ), '' !== $d['ciudad'] ? esc_html( ', ' . $d['ciudad'] ) : '', esc_html( '' !== $d['email'] ? $d['email'] : 'sin correo' ), esc_html( '' !== $d['telefono'] ? $d['telefono'] : 'sin teléfono' ) );
		if ( '' !== $cliente ) {
			echo '<br>Cliente en Perseo: <strong>' . esc_html( $cliente ) . '</strong>';
		}
		echo '</p>';
		foreach ( $errores as $e ) {
			echo '<p style="color:#d63638">✖ ' . esc_html( $e ) . '</p>';
		}
		if ( $fijo ) {
			return; // Con factura emitida ya no se editan.
		}
		echo '<details' . ( $errores ? ' open' : '' ) . '><summary><small>Corregir datos para la factura</small></summary>';
		echo '<p><select name="psync_datos[tipo]" style="width:100%">';
		foreach ( $tipos as $k => $t ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( $d['tipo'], $k, false ), esc_html( $t ) );
		}
		echo '</select></p>';
		$campos = array(
			'identificacion' => 'Cédula / RUC / pasaporte',
			'razonsocial'    => 'Nombres o razón social',
			'direccion'      => 'Dirección',
			'ciudad'         => 'Ciudad',
			'telefono'       => 'Teléfono',
			'email'          => 'Correo',
		);
		foreach ( $campos as $k => $t ) {
			printf( '<p><label style="font-size:11px">%s</label><input type="text" name="psync_datos[%s]" value="%s" style="width:100%%"></p>', esc_html( $t ), esc_attr( $k ), esc_attr( $d[ $k ] ) );
		}
		echo '<p><label><input type="checkbox" name="psync_datos_releer" value="1"> Volver a leerlos del pedido (con el mapa actual)</label></p>';
		echo '<p><small>Se guardan al pulsar «Actualizar».</small></p></details>';
	}

	/**
	 * Cobro del pedido: cómo se pagó (transferencia con cuenta y número, contra reembolso o pago en línea)
	 * o «No facturar este pedido». La factura sale sola al pasar a «Procesando» o «Completado».
	 */
	private static function pintar_cobro( WC_Order $pedido, $est ) {
		$pago   = Psync_Catalogos::pago_de_pedido( $pedido );
		$cobro  = $pago['cobro'];
		$pagado = in_array( $pedido->get_status(), Psync_Sync_Facturas::estados(), true );
		if ( 'no_facturar' === $cobro ) {
			$clase  = '';
			$titulo = '🚫 No se factura';
		} elseif ( 'sin_stock' === $est ) {
			$clase  = 'mal';
			$titulo = '⚠ Sin existencias en Perseo';
		} elseif ( 'error' === $est ) {
			$clase  = 'mal';
			$titulo = '✖ No se pudo facturar';
		} elseif ( $pagado ) {
			$clase  = 'pend';
			$titulo = '⏳ Por facturar';
		} else {
			$clase  = '';
			$titulo = '💳 Esperando el pago';
		}
		echo '<div class="psync-caja ' . esc_attr( $clase ) . '" id="psync-cobro"><p><strong>' . esc_html( $titulo ) . '</strong></p>';
		if ( $pedido->get_meta( '_psync_aviso_cobro' ) ) {
			echo '<p style="color:#d63638;font-weight:600">⚠ El pedido no se pasó a «Procesando»: falta la cuenta que recibió el pago o el número de depósito.</p>';
			$pedido->delete_meta_data( '_psync_aviso_cobro' );
			$pedido->save_meta_data();
		}
		if ( 'no_facturar' !== $cobro && in_array( $est, array( 'sin_stock', 'error' ), true ) ) {
			echo '<p>' . esc_html( (string) $pedido->get_meta( Psync_Sync_Facturas::META_ERROR ) ) . '</p>';
		}

		echo '<p style="margin-top:10px"><strong>¿Cómo se cobró?</strong></p>';
		$opciones = array(
			'transferencia' => 'Transferencia o depósito',
			'efectivo'      => 'Contra reembolso (efectivo)',
		);
		$metodo = (string) $pedido->get_payment_method();
		if ( '' !== $metodo && ! in_array( $metodo, array( 'bacs', 'cod' ), true ) ) {
			$opciones['pasarela'] = 'Pagado con ' . ( '' !== $pedido->get_payment_method_title() ? $pedido->get_payment_method_title() : $metodo );
		}
		$opciones['no_facturar'] = 'No facturar este pedido';
		foreach ( $opciones as $valor => $texto ) {
			printf( '<label style="display:block;margin:4px 0"><input type="radio" name="psync_cobro" value="%s" %s> %s</label>', esc_attr( $valor ), checked( $cobro, $valor, false ), esc_html( $texto ) );
			if ( 'transferencia' === $valor ) {
				self::pintar_transferencia( $pedido, $pago );
			}
		}
		echo '<input type="hidden" name="psync_cobro_presente" value="1">';

		if ( 'no_facturar' === $cobro ) {
			echo '<p><small>Este pedido no se factura ni reserva stock. Para facturarlo, elige cómo se cobró y pulsa «Actualizar».</small></p>';
		} elseif ( $pagado ) {
			echo '<p><a class="button button-primary psync-facturar" href="' . esc_url( Psync_Admin::url_accion( 'facturar', array( 'pedido' => $pedido->get_id() ) ) ) . '">Facturar ahora</a></p>';
		} else {
			echo '<p><small>Al pasar el pedido a «Procesando» o «Completado» y pulsar «Actualizar», se factura en Perseo y se autoriza en el SRI.</small></p>';
		}

		// Marca manual (se guarda con el botón «Actualizar» del pedido).
		echo '<details><summary><small>¿Ya se facturó en Perseo? Marcar a mano</small></summary>';
		echo '<p><input type="text" name="psync_factura_manual" placeholder="Número, p. ej. 001-001-000000123" style="width:100%"></p>';
		echo '<p><label><input type="checkbox" name="psync_factura_manual_ok" value="1"> Confirmo que ya existe en Perseo</label></p>';
		echo '<p><small>Se guarda al pulsar «Actualizar». Libera la reserva web sin enviar nada.</small></p></details>';
		echo '</div>';
		?>
		<script>
		jQuery( function () {
			var caja = document.getElementById( 'psync-cobro' );
			if ( ! caja ) { return; }
			function cobro() { var r = caja.querySelector( 'input[name=psync_cobro]:checked' ); return r ? r.value : ''; }
			function ajustar() {
				var t = caja.querySelector( '.psync-solo-transferencia' );
				if ( t ) { t.style.display = cobro() === 'transferencia' ? '' : 'none'; }
			}
			caja.querySelectorAll( 'input[name=psync_cobro]' ).forEach( function ( r ) { r.addEventListener( 'change', ajustar ); } );
			ajustar();
			function faltaTransferencia() {
				if ( cobro() !== 'transferencia' ) { return null; }
				var b = document.getElementById( 'psync-bancoid' ), n = document.getElementById( 'psync-comprobante' );
				if ( b && ! b.value ) { return b; }
				if ( n && ! n.value.trim() ) { return n; }
				return null;
			}
			var aviso = 'Para facturar la transferencia elige la cuenta que recibió el pago y escribe el número de depósito. Si no se factura, marca «No facturar este pedido».';
			// Al pasar a Procesando o Completado, el cobro debe estar completo.
			var estado = document.getElementById( 'order_status' );
			if ( estado && estado.form ) {
				var inicial = estado.value;
				estado.form.addEventListener( 'submit', function ( e ) {
					var v = estado.value;
					if ( v === inicial || ( v !== 'wc-processing' && v !== 'wc-completed' ) ) { return; }
					var falta = faltaTransferencia();
					if ( falta ) {
						e.preventDefault();
						e.stopImmediatePropagation();
						window.alert( aviso );
						caja.scrollIntoView( { block: 'center' } );
						falta.focus();
					}
				}, true );
			}
			var boton = caja.querySelector( 'a.psync-facturar' );
			if ( boton ) {
				boton.addEventListener( 'click', function ( e ) {
					var falta = faltaTransferencia();
					if ( falta ) { e.preventDefault(); window.alert( aviso ); falta.focus(); return; }
					if ( ! window.confirm( '¿Facturar este pedido en Perseo y autorizarlo en el SRI?' ) ) { e.preventDefault(); return; }
					var b = document.getElementById( 'psync-bancoid' ), n = document.getElementById( 'psync-comprobante' );
					this.href += '&cobro=' + encodeURIComponent( cobro() );
					if ( b ) { this.href += '&banco=' + encodeURIComponent( b.value ); }
					if ( n ) { this.href += '&comprobante=' + encodeURIComponent( n.value ); }
				} );
			}
		} );
		</script>
		<?php
	}

	/** Cuenta que recibió el pago y número de depósito (solo para transferencias). */
	private static function pintar_transferencia( WC_Order $pedido, array $pago ) {
		$bancos = Psync_Catalogos::opciones( 'bancos' );
		echo '<div class="psync-solo-transferencia" style="margin:4px 0 8px 22px">';
		if ( is_array( $bancos ) && $bancos ) {
			$banco = '' !== $pago['banco'] ? $pago['banco'] : ( 1 === count( $bancos ) ? (string) array_key_first( $bancos ) : '' );
			echo '<label for="psync-bancoid"><small>Cuenta que recibió el pago</small></label><br><select id="psync-bancoid" name="psync_bancoid" style="width:100%">';
			if ( '' === $banco ) {
				echo '<option value="">— Elige la cuenta —</option>';
			}
			foreach ( $bancos as $k => $t ) {
				printf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( $banco, (string) $k, false ), esc_html( $t ) );
			}
			echo '</select>';
		} else {
			echo '<small class="psync-gris">No se pudieron leer las cuentas bancarias de Perseo.</small>';
		}
		printf(
			'<br><label for="psync-comprobante"><small>Número de depósito / transferencia</small></label><br><input type="text" id="psync-comprobante" name="psync_comprobante" value="%s" maxlength="20" style="width:100%%" placeholder="Comprobante del banco">',
			esc_attr( $pago['comprobante'] )
		);
		echo '</div>';
	}

	/**
	 * Guarda el cobro elegido. Si se intenta pasar a Procesando/Completado una transferencia sin
	 * cuenta o sin número de depósito, el estado no cambia y se avisa.
	 */
	public static function guardar_cobro( $order_id ) {
		// phpcs:disable WordPress.Security.NonceVerification -- WooCommerce verifica su nonce antes de esta acción.
		if ( empty( $_POST['psync_cobro_presente'] ) || ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}
		$pedido = wc_get_order( $order_id );
		if ( ! $pedido || Psync_Sync_Facturas::facturada( $pedido ) ) {
			return;
		}
		$cobro = isset( $_POST['psync_cobro'] ) ? sanitize_key( wp_unslash( $_POST['psync_cobro'] ) ) : '';
		if ( isset( Psync_Catalogos::COBROS[ $cobro ] ) ) {
			self::fijar_cobro( $pedido, $cobro );
		}
		if ( 'transferencia' === Psync_Catalogos::cobro_de_pedido( $pedido ) ) {
			if ( isset( $_POST['psync_bancoid'] ) ) {
				self::fijar_cuenta( $pedido, sanitize_text_field( wp_unslash( $_POST['psync_bancoid'] ) ) );
			}
			if ( isset( $_POST['psync_comprobante'] ) ) {
				self::fijar_comprobante( $pedido, sanitize_text_field( wp_unslash( $_POST['psync_comprobante'] ) ) );
			}
		}

		// No dejar pasar a «pagado» una transferencia sin los datos del cobro.
		$nuevo = isset( $_POST['order_status'] ) ? preg_replace( '/^wc-/', '', sanitize_key( wp_unslash( $_POST['order_status'] ) ) ) : $pedido->get_status();
		if ( Psync_Sync_Facturas::activo() && $nuevo !== $pedido->get_status() && in_array( $nuevo, Psync_Sync_Facturas::estados(), true ) ) {
			$pago = Psync_Catalogos::pago_de_pedido( $pedido );
			if ( 'transferencia' === $pago['cobro'] && ( '' === $pago['banco'] || '' === $pago['comprobante'] ) ) {
				$_POST['order_status'] = 'wc-' . $pedido->get_status();
				// También dentro de la caja «Perseo» (WooCommerce puede mostrar sus avisos en un panel aparte).
				$pedido->update_meta_data( '_psync_aviso_cobro', 1 );
				$pedido->save_meta_data();
				WC_Admin_Meta_Boxes::add_error( sprintf( 'Perseo: el pedido no se pasó a «%s». Para facturar la transferencia elige la cuenta que recibió el pago y escribe el número de depósito (caja «Perseo»), o marca «Contra reembolso» o «No facturar este pedido».', wc_get_order_status_name( $nuevo ) ) );
			}
		}
		// phpcs:enable
	}

	/** Guarda cómo se cobró el pedido (solo si cambia respecto de lo que corresponde por su método de pago). */
	public static function fijar_cobro( WC_Order $pedido, $cobro ) {
		if ( ! isset( Psync_Catalogos::COBROS[ $cobro ] ) || Psync_Catalogos::cobro_de_pedido( $pedido ) === $cobro ) {
			return;
		}
		$antes = Psync_Catalogos::no_facturar( $pedido );
		$pedido->update_meta_data( '_psync_cobro', $cobro );
		$texto = 'pasarela' === $cobro ? 'Pagado con ' . $pedido->get_payment_method_title() : Psync_Catalogos::COBROS[ $cobro ];
		$pedido->add_order_note( 'Cobro: ' . $texto . '.' );
		if ( 'no_facturar' === $cobro ) {
			$pedido->delete_meta_data( Psync_Sync_Facturas::META_ERROR );
			if ( in_array( $pedido->get_meta( Psync_Sync_Facturas::META_ESTADO ), array( 'error', 'sin_stock' ), true ) ) {
				$pedido->delete_meta_data( Psync_Sync_Facturas::META_ESTADO );
			}
		}
		$pedido->save();
		if ( 'no_facturar' === $cobro && Psync_Reservas_Perseo::reservado( $pedido ) ) {
			Psync_Scheduler::encolar( 'psync_liberar_reserva', array( (int) $pedido->get_id() ) );
		}
		if ( $antes && 'no_facturar' !== $cobro ) {
			delete_transient( 'psync_conteo_facturas' );
		}
	}

	/** Guarda el número de depósito/transferencia (máx. 20 caracteres, como en Perseo). */
	public static function fijar_comprobante( WC_Order $pedido, $numero ) {
		$numero = substr( trim( preg_replace( '/\s+/', ' ', (string) $numero ) ), 0, 20 );
		if ( (string) $pedido->get_meta( '_psync_comprobante' ) === $numero ) {
			return;
		}
		if ( '' === $numero ) {
			$pedido->delete_meta_data( '_psync_comprobante' );
		} else {
			$pedido->update_meta_data( '_psync_comprobante', $numero );
			$pedido->add_order_note( sprintf( 'Número de depósito / transferencia: %s.', $numero ) );
		}
		$pedido->save();
	}

	/** Guarda la cuenta del pedido; si es la misma que tocaría por defecto, no se fija. */
	public static function fijar_cuenta( WC_Order $pedido, $banco ) {
		$banco = preg_replace( '/[^0-9]/', '', (string) $banco );
		if ( '' === $banco || (string) $pedido->get_meta( '_psync_bancoid' ) === $banco ) {
			return;
		}
		$bancos = Psync_Catalogos::opciones( 'bancos' );
		$pedido->update_meta_data( '_psync_bancoid', $banco );
		$pedido->add_order_note( sprintf( 'Cuenta que recibió el pago: %s.', is_array( $bancos ) && isset( $bancos[ $banco ] ) ? $bancos[ $banco ] : '#' . $banco ) );
		$pedido->save();
	}

	public static function guardar_marca_manual( $order_id ) {
		// phpcs:disable WordPress.Security.NonceVerification -- WooCommerce verifica su nonce antes de esta acción.
		if ( empty( $_POST['psync_factura_manual_ok'] ) || ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}
		$pedido = wc_get_order( $order_id );
		if ( $pedido && ! Psync_Sync_Facturas::facturada( $pedido ) ) {
			$numero = isset( $_POST['psync_factura_manual'] ) ? sanitize_text_field( wp_unslash( $_POST['psync_factura_manual'] ) ) : '';
			Psync_Sync_Facturas::marcar_manual( $pedido, $numero );
			delete_transient( 'psync_conteo_facturas' );
		}
		// phpcs:enable
	}

	public static function acciones_pedido( $acciones ) {
		if ( Psync_Sync_Facturas::activo() ) {
			$acciones['psync_facturar']  = 'Facturar en Perseo';
			$acciones['psync_autorizar'] = 'Autorizar factura en el SRI';
		}
		return $acciones;
	}

	public static function accion_enviar( $pedido ) {
		if ( ! $pedido instanceof WC_Order ) {
			return;
		}
		if ( Psync_Sync_Pedidos::ya_enviado( $pedido ) ) {
			$pedido->add_order_note( 'Perseo: el pedido ya estaba enviado; no se reenvió para evitar duplicados.' );
			return;
		}
		Psync_Sync_Pedidos::enviar( $pedido, true );
		Psync_Logger::guardar();
	}

	public static function accion_facturar( $pedido ) {
		if ( $pedido instanceof WC_Order ) {
			$r = Psync_Sync_Facturas::facturar( $pedido, true );
			if ( ! $r['ok'] ) {
				// Desde «Acciones del pedido» no hay otro lugar donde mostrar el motivo.
				$pedido->add_order_note( 'Perseo: ' . $r['mensaje'] );
				if ( is_admin() && class_exists( 'WC_Admin_Meta_Boxes' ) ) {
					WC_Admin_Meta_Boxes::add_error( 'Perseo: ' . $r['mensaje'] );
				}
			}
			delete_transient( 'psync_conteo_facturas' );
			Psync_Logger::guardar();
		}
	}

	public static function accion_autorizar( $pedido ) {
		if ( $pedido instanceof WC_Order ) {
			$r = Psync_Sync_Facturas::autorizar( $pedido );
			if ( ! $r['ok'] ) {
				$pedido->add_order_note( 'SRI: ' . $r['mensaje'] );
			}
			Psync_Logger::guardar();
		}
	}

	public static function columnas( $columnas ) {
		$nuevas = array();
		foreach ( $columnas as $k => $v ) {
			$nuevas[ $k ] = $v;
			if ( 'order_status' === $k ) {
				$nuevas['psync'] = 'Perseo';
			}
		}
		if ( ! isset( $nuevas['psync'] ) ) {
			$nuevas['psync'] = 'Perseo';
		}
		return $nuevas;
	}

	public static function columna_hpos( $columna, $pedido ) {
		if ( 'psync' === $columna && $pedido instanceof WC_Order ) {
			self::pintar_columna( $pedido );
		}
	}

	public static function columna_clasica( $columna, $post_id ) {
		if ( 'psync' === $columna ) {
			$pedido = wc_get_order( $post_id );
			if ( $pedido ) {
				self::pintar_columna( $pedido );
			}
		}
	}

	private static function pintar_columna( WC_Order $pedido ) {
		$lineas = array();

		// Factura.
		$fest = (string) $pedido->get_meta( Psync_Sync_Facturas::META_ESTADO );
		if ( in_array( $fest, array( 'facturada', 'manual', 'perseo' ), true ) ) {
			$num      = (string) $pedido->get_meta( Psync_Sync_Facturas::META_NUMERO );
			$sri      = 'autorizada' === $pedido->get_meta( Psync_Sync_Facturas::META_SRI ) ? ' · SRI ✔' : '';
			$lineas[] = '<span style="color:#008a20" title="Factura">🧾 ' . esc_html( '' !== $num ? $num : 'Facturado' ) . esc_html( $sri ) . '</span>';
		} elseif ( 'sin_stock' === $fest ) {
			$lineas[] = '<span style="color:#d63638;font-weight:600" title="' . esc_attr( (string) $pedido->get_meta( Psync_Sync_Facturas::META_ERROR ) ) . '">⚠ Sin existencias</span>';
		} elseif ( 'error' === $fest ) {
			$lineas[] = '<span style="color:#d63638" title="' . esc_attr( (string) $pedido->get_meta( Psync_Sync_Facturas::META_ERROR ) ) . '">✖ Error factura</span>';
		} elseif ( Psync_Catalogos::no_facturar( $pedido ) ) {
			$lineas[] = '<span style="color:#787c82">🚫 No se factura</span>';
		} elseif ( Psync_Sync_Facturas::por_facturar( $pedido ) ) {
			$lineas[] = '<span style="color:#996800;font-weight:600">⏳ Por facturar</span>';
		} elseif ( Psync_Sync_Facturas::activo() && 'on-hold' === $pedido->get_status() ) {
			$lineas[] = '<span style="color:#787c82">💳 Esperando el pago</span>';
		}
		if ( ! in_array( $fest, array( 'facturada', 'manual', 'perseo' ), true ) && Psync_Sync_Pedidos::ya_enviado( $pedido ) ) {
			$lineas[] = '<span style="color:#2271b1" title="Pedido enviado a Perseo">📋 ' . esc_html( (string) $pedido->get_meta( Psync_Sync_Pedidos::META_REF ) ) . '</span>';
		}

		echo $lineas ? implode( '<br>', $lineas ) : '<span style="color:#787c82">—</span>'; // phpcs:ignore WordPress.Security.EscapeOutput
	}

	public static function acciones_masivas( $acciones ) {
		if ( Psync_Sync_Facturas::activo() ) {
			$acciones['psync_facturar'] = 'Facturar en Perseo';
		}
		return $acciones;
	}

	public static function procesar_masiva( $redirigir, $accion, $ids ) {
		if ( ! in_array( $accion, array( 'psync_enviar', 'psync_facturar' ), true ) || ! current_user_can( 'edit_shop_orders' ) ) {
			return $redirigir;
		}
		$n        = 0;
		$sin_pago = array();
		foreach ( (array) $ids as $id ) {
			$pedido = wc_get_order( $id );
			if ( ! $pedido ) {
				continue;
			}
			if ( 'psync_enviar' === $accion && ! Psync_Sync_Pedidos::ya_enviado( $pedido ) ) {
				$pedido->update_meta_data( Psync_Sync_Pedidos::META_INTENTOS, 0 );
				$pedido->save();
				Psync_Scheduler::encolar( 'psync_enviar_pedido', array( (int) $id ) );
				$n++;
			} elseif ( 'psync_facturar' === $accion && Psync_Sync_Facturas::por_facturar( $pedido ) ) {
				Psync_Scheduler::encolar( 'psync_facturar', array( (int) $id ) );
				$n++;
			} elseif ( 'psync_facturar' === $accion && ! Psync_Sync_Facturas::facturada( $pedido ) && ! in_array( $pedido->get_status(), Psync_Sync_Facturas::estados(), true ) ) {
				$sin_pago[] = '#' . $pedido->get_order_number();
			}
		}
		return add_query_arg(
			array(
				'psync_encolados' => $n,
				'psync_sin_pago'  => implode( ',', array_slice( $sin_pago, 0, 20 ) ),
				'psync_accion'    => 'psync_facturar' === $accion ? 'facturar' : 'enviar',
			),
			$redirigir
		);
	}

	public static function aviso_masiva() {
		// phpcs:disable WordPress.Security.NonceVerification
		if ( isset( $_GET['psync_encolados'] ) ) {
			$n     = (int) $_GET['psync_encolados'];
			$texto = isset( $_GET['psync_accion'] ) && 'facturar' === $_GET['psync_accion']
				? 'pedidos en cola para facturar. Los ya facturados o no pagados se omiten.'
				: 'pedidos en cola para enviar. Los ya enviados se omiten.';
			echo '<div class="notice notice-info is-dismissible"><p>Perseo: ' . (int) $n . ' ' . esc_html( $texto ) . '</p></div>';
			$sin_pago = isset( $_GET['psync_sin_pago'] ) ? sanitize_text_field( wp_unslash( $_GET['psync_sin_pago'] ) ) : '';
			if ( '' !== $sin_pago ) {
				echo '<div class="notice notice-warning is-dismissible"><p>Perseo: no se facturaron porque todavía no están pagados (p. ej. «En espera»): ' . esc_html( str_replace( ',', ', ', $sin_pago ) ) . '. Pásalos a «Procesando» cuando confirmes el pago.</p></div>';
			}
		}
		// phpcs:enable
	}
}
