<?php
/**
 * Programación de tareas con Action Scheduler (incluido en WooCommerce).
 *
 * Es más fiable que WP-Cron: guarda historial, reintenta y no depende de que la
 * tarea termine dentro de una sola visita.
 */

defined( 'ABSPATH' ) || exit;

class Psync_Scheduler {

	const OPCION_FIRMA = 'psync_programacion';

	const CRON_CATALOGO = 'psync_cron_catalogo';
	const CRON_STOCK    = 'psync_cron_stock';
	const CRON_PEDIDOS  = 'psync_cron_pedidos';
	const CRON_CLIENTES = 'psync_cron_clientes';
	const CRON_FACTURAS = 'psync_cron_facturas';

	public static function iniciar() {
		add_action( self::CRON_CATALOGO, array( __CLASS__, 'cron_catalogo' ) );
		add_action( self::CRON_STOCK, array( __CLASS__, 'cron_stock' ) );
		add_action( self::CRON_PEDIDOS, array( __CLASS__, 'cron_pedidos' ) );
		add_action( self::CRON_CLIENTES, array( __CLASS__, 'cron_clientes' ) );
		add_action( self::CRON_FACTURAS, array( __CLASS__, 'cron_facturas' ) );

		// Tareas sueltas (manuales, continuaciones y en segundo plano).
		add_action( 'psync_run', array( __CLASS__, 'run' ), 10, 2 );
		add_action( 'psync_imagenes_producto', array( 'Psync_Sync_Imagenes', 'tarea' ), 10, 2 );
		add_action( 'psync_enviar_pedido', array( 'Psync_Sync_Pedidos', 'tarea_enviar' ) );
		add_action( 'psync_exportar_cliente', array( 'Psync_Sync_Clientes', 'exportar_usuario' ) );
		add_action( 'psync_facturar', array( 'Psync_Sync_Facturas', 'tarea_facturar' ) );
		add_action( 'psync_autorizar_factura', array( 'Psync_Sync_Facturas', 'tarea_autorizar' ) );
		add_action( 'psync_reservar', array( 'Psync_Reservas_Perseo', 'tarea_reservar' ) );
		add_action( 'psync_liberar_reserva', array( 'Psync_Reservas_Perseo', 'tarea_liberar' ) );

		add_action( 'admin_init', array( __CLASS__, 'sincronizar_programacion' ) );
		add_action( 'update_option_' . Psync_Settings::OPCION, array( __CLASS__, 'al_guardar_ajustes' ), 20, 2 );
	}

	public static function disponible() {
		return function_exists( 'as_schedule_recurring_action' ) && function_exists( 'as_enqueue_async_action' );
	}

	/** Intervalo deseado (segundos) de cada tarea recurrente; 0 = desactivada. */
	public static function programacion_deseada() {
		$s        = Psync_Settings::todos();
		$ok       = Psync_Settings::esta_configurado();
		$catalogo = $ok && ( $s['sync_productos'] || $s['sync_categorias'] || $s['sync_impuestos'] );
		return array(
			self::CRON_CATALOGO => $catalogo ? max( 5, (int) $s['intervalo_catalogo'] ) * MINUTE_IN_SECONDS : 0,
			self::CRON_STOCK    => $ok && $s['sync_stock'] ? max( 1, (int) $s['intervalo_stock'] ) * MINUTE_IN_SECONDS : 0,
			self::CRON_PEDIDOS  => $ok && $s['enviar_pedidos'] ? max( 5, (int) $s['intervalo_pedidos'] ) * MINUTE_IN_SECONDS : 0,
			self::CRON_CLIENTES => $ok && $s['importar_clientes'] ? 6 * HOUR_IN_SECONDS : 0,
			self::CRON_FACTURAS => $ok && ( $s['facturar_activo'] || $s['reserva_perseo'] || (int) $s['cancelar_en_espera_horas'] > 0 ) ? max( 5, (int) $s['intervalo_pedidos'] ) * MINUTE_IN_SECONDS : 0,
		);
	}

	public static function sincronizar_programacion( $forzar = false ) {
		if ( ! self::disponible() ) {
			return;
		}
		$deseada = self::programacion_deseada();
		$firma   = md5( wp_json_encode( $deseada ) );

		if ( ! $forzar && get_option( self::OPCION_FIRMA ) === $firma ) {
			// Revisión ligera cada hora por si alguien borró las tareas a mano.
			if ( get_transient( 'psync_revision_programacion' ) ) {
				return;
			}
			set_transient( 'psync_revision_programacion', 1, HOUR_IN_SECONDS );
			$faltan = false;
			foreach ( $deseada as $hook => $intervalo ) {
				if ( $intervalo && ! as_has_scheduled_action( $hook, array(), Psync_Plugin::GRUPO ) ) {
					$faltan = true;
				}
			}
			if ( ! $faltan ) {
				return;
			}
		}

		foreach ( $deseada as $hook => $intervalo ) {
			as_unschedule_all_actions( $hook );
			if ( $intervalo > 0 ) {
				as_schedule_recurring_action( time() + 60, $intervalo, $hook, array(), Psync_Plugin::GRUPO );
			}
		}
		update_option( self::OPCION_FIRMA, $firma, false );
	}

	public static function al_guardar_ajustes( $antes, $despues ) {
		Psync_Settings::limpiar_cache();
		// Solo se reprograma si cambió algún intervalo (guardar una excepción no reinicia las tareas).
		delete_transient( 'psync_revision_programacion' );
		self::sincronizar_programacion( false );

		// Productos que salieron de las excepciones: vuelven a tomar precio y stock de Perseo en la próxima pasada.
		if ( is_array( $antes ) && is_array( $despues ) && Psync_Excepciones::reactivar( $antes, $despues ) && ! empty( $despues['sync_productos'] ) ) {
			self::encolar( 'psync_run', array( 'productos', false ) );
		}

		// Si cambian las tarifas o el criterio de IVA, hay que repasar todos los precios.
		$claves = array( 'tarifa_normal', 'tarifa_rebajada', 'precios_perseo_con_iva' );
		if ( is_array( $antes ) && is_array( $despues ) && ! empty( $despues['sync_productos'] ) ) {
			foreach ( $claves as $k ) {
				$a = isset( $antes[ $k ] ) ? (string) $antes[ $k ] : '';
				$d = isset( $despues[ $k ] ) ? (string) $despues[ $k ] : '';
				if ( $a !== $d && '' !== $a ) {
					Psync_Logger::info( 'productos', 'Cambió la configuración de precios: se programa una actualización completa.' );
					self::encolar( 'psync_run', array( 'productos', true ) );
					break;
				}
			}
		}
	}

	public static function desprogramar_todo() {
		if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}
		foreach ( array( self::CRON_CATALOGO, self::CRON_STOCK, self::CRON_PEDIDOS, self::CRON_CLIENTES, self::CRON_FACTURAS, 'psync_run', 'psync_imagenes_producto', 'psync_enviar_pedido', 'psync_exportar_cliente', 'psync_facturar', 'psync_autorizar_factura', 'psync_reservar', 'psync_liberar_reserva' ) as $hook ) {
			as_unschedule_all_actions( $hook ); // Todas, sin importar argumentos.
		}
	}

	/**
	 * Encola una tarea en segundo plano. Si Action Scheduler no está, la ejecuta ya.
	 */
	public static function encolar( $hook, array $args = array(), $unica = true ) {
		if ( ! self::disponible() ) {
			do_action_ref_array( $hook, $args );
			return true;
		}
		// Solo se miran las pendientes: una tarea que se está ejecutando puede necesitar
		// encolar su propia continuación (as_has_scheduled_action también cuenta las «en curso»).
		if ( $unica ) {
			$pendientes = as_get_scheduled_actions(
				array(
					'hook'     => $hook,
					'args'     => $args,
					'group'    => Psync_Plugin::GRUPO,
					'status'   => ActionScheduler_Store::STATUS_PENDING,
					'per_page' => 1,
				),
				'ids'
			);
			if ( ! empty( $pendientes ) ) {
				return false;
			}
		}
		as_enqueue_async_action( $hook, $args, Psync_Plugin::GRUPO );
		return true;
	}

	/** Próxima ejecución de cada tarea recurrente (timestamp o false). */
	public static function proximas() {
		$res = array();
		foreach ( array_keys( self::programacion_deseada() ) as $hook ) {
			$res[ $hook ] = self::disponible() ? as_next_scheduled_action( $hook, array(), Psync_Plugin::GRUPO ) : false;
		}
		return $res;
	}

	public static function cron_catalogo() {
		if ( Psync_Settings::activo( 'sync_impuestos' ) ) {
			Psync_Plugin::ejecutar( 'impuestos' );
		}
		if ( Psync_Settings::activo( 'sync_categorias' ) ) {
			Psync_Plugin::ejecutar( 'categorias' );
		}
		if ( Psync_Settings::activo( 'sync_productos' ) ) {
			Psync_Plugin::ejecutar( 'productos' );
		}
	}

	public static function cron_stock() {
		Psync_Plugin::ejecutar( 'stock' );
	}

	public static function cron_pedidos() {
		Psync_Plugin::ejecutar( 'pedidos' );
	}

	public static function cron_clientes() {
		Psync_Plugin::ejecutar( 'clientes' );
	}

	public static function cron_facturas() {
		Psync_Plugin::ejecutar( 'facturas' );
	}

	public static function run( $proceso, $forzar = false ) {
		Psync_Plugin::ejecutar( (string) $proceso, array( 'forzar' => (bool) $forzar ) );
	}
}
