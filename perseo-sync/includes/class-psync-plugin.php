<?php
/**
 * Arranque del plugin y ejecutor central de procesos de sincronización.
 */

defined( 'ABSPATH' ) || exit;

class Psync_Plugin {

	/** Grupo de Action Scheduler para todas las tareas del plugin. */
	const GRUPO = 'perseo-sync';

	/** Opción donde se guarda el resultado de la última ejecución de cada proceso. */
	const OPCION_ESTADO = 'psync_estado';

	private static $iniciado = false;

	public static function cargar_archivos() {
		$base = PSYNC_DIR . 'includes/';
		require_once $base . 'class-psync-exception.php';
		require_once $base . 'class-psync-settings.php';
		require_once $base . 'class-psync-logger.php';
		require_once $base . 'class-psync-lock.php';
		require_once $base . 'class-psync-api.php';
		require_once $base . 'class-psync-identificacion.php';
		require_once $base . 'class-psync-scheduler.php';
		require_once $base . 'class-psync-checkout.php';
		require_once $base . 'class-psync-datos-cliente.php';
		require_once $base . 'class-psync-reservas.php';
		require_once $base . 'class-psync-reservas-perseo.php';
		require_once $base . 'class-psync-excepciones.php';
		require_once $base . 'class-psync-catalogos.php';
		require_once $base . 'sync/class-psync-sync-impuestos.php';
		require_once $base . 'sync/class-psync-sync-categorias.php';
		require_once $base . 'sync/class-psync-sync-productos.php';
		require_once $base . 'sync/class-psync-sync-imagenes.php';
		require_once $base . 'sync/class-psync-sync-stock.php';
		require_once $base . 'sync/class-psync-sync-clientes.php';
		require_once $base . 'sync/class-psync-sync-pedidos.php';
		require_once $base . 'sync/class-psync-sync-facturas.php';
		if ( is_admin() ) {
			require_once $base . 'admin/class-psync-admin.php';
			require_once $base . 'admin/class-psync-admin-pedidos.php';
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			require_once $base . 'class-psync-cli.php';
		}
	}

	public static function iniciar() {
		if ( self::$iniciado ) {
			return;
		}
		self::$iniciado = true;

		self::cargar_archivos();

		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				function () {
					echo '<div class="notice notice-error"><p><strong>Perseo Sync:</strong> necesita WooCommerce instalado y activo.</p></div>';
				}
			);
			return;
		}

		Psync_Logger::iniciar();
		Psync_Checkout::iniciar();
		Psync_Datos_Cliente::iniciar();
		Psync_Scheduler::iniciar();
		Psync_Sync_Pedidos::iniciar_hooks();
		Psync_Sync_Facturas::iniciar_hooks();
		Psync_Reservas_Perseo::iniciar_hooks();
		Psync_Excepciones::iniciar();
		Psync_Sync_Clientes::iniciar_hooks();

		if ( is_admin() ) {
			Psync_Admin::iniciar();
			Psync_Admin_Pedidos::iniciar();
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			Psync_CLI::registrar();
		}
	}

	public static function activar() {
		self::cargar_archivos();
		$actual = get_option( Psync_Settings::OPCION );
		if ( ! is_array( $actual ) ) {
			$actual = array();
		}
		// Por seguridad, solo se envían pedidos creados desde la activación: así no se
		// reenvían pedidos antiguos que ya pudo haber enviado el plugin oficial.
		if ( empty( $actual['pedidos_desde'] ) ) {
			$actual['pedidos_desde'] = current_time( 'Y-m-d' );
		}
		if ( empty( $actual['facturas_desde'] ) ) {
			$actual['facturas_desde'] = current_time( 'Y-m-d' );
		}
		update_option( Psync_Settings::OPCION, array_merge( Psync_Settings::defaults(), $actual ) );
		delete_option( Psync_Scheduler::OPCION_FIRMA );
	}

	public static function desactivar() {
		self::cargar_archivos();
		Psync_Scheduler::desprogramar_todo();
		delete_option( Psync_Scheduler::OPCION_FIRMA );
	}

	/**
	 * Procesos disponibles. La clave es el nombre interno usado en bloqueos, registros y CLI.
	 */
	public static function procesos() {
		return array(
			'impuestos'  => array(
				'etiqueta' => 'Impuestos (IVA)',
				'callback' => array( 'Psync_Sync_Impuestos', 'ejecutar' ),
				'ttl'      => 600,
			),
			'categorias' => array(
				'etiqueta' => 'Categorías',
				'callback' => array( 'Psync_Sync_Categorias', 'ejecutar' ),
				'ttl'      => 900,
			),
			'productos'  => array(
				'etiqueta' => 'Productos y precios',
				'callback' => array( 'Psync_Sync_Productos', 'ejecutar' ),
				'ttl'      => 1800,
			),
			'stock'      => array(
				'etiqueta' => 'Existencias',
				'callback' => array( 'Psync_Sync_Stock', 'ejecutar' ),
				'ttl'      => 900,
			),
			'clientes'   => array(
				'etiqueta' => 'Importar clientes de Perseo',
				'callback' => array( 'Psync_Sync_Clientes', 'importar' ),
				'ttl'      => 1800,
			),
			'pedidos'    => array(
				'etiqueta' => 'Enviar pedidos a Perseo',
				'callback' => array( 'Psync_Sync_Pedidos', 'enviar_pendientes' ),
				'ttl'      => 900,
			),
			'facturas'   => array(
				'etiqueta' => 'Facturas, SRI y reservas',
				'callback' => array( 'Psync_Sync_Facturas', 'proceso' ),
				'ttl'      => 900,
			),
		);
	}

	/**
	 * Ejecuta un proceso con bloqueo (para que no corran dos a la vez) y guarda su resultado.
	 *
	 * @return array{ok:bool,mensaje:string}
	 */
	public static function ejecutar( $proceso, array $args = array() ) {
		$procesos = self::procesos();
		if ( ! isset( $procesos[ $proceso ] ) ) {
			return array(
				'ok'      => false,
				'mensaje' => 'Proceso desconocido: ' . $proceso,
			);
		}
		$def = $procesos[ $proceso ];

		if ( ! Psync_Settings::esta_configurado() ) {
			Psync_Logger::aviso( $proceso, 'Conexión con Perseo sin configurar; proceso omitido.' );
			return array(
				'ok'      => false,
				'mensaje' => 'Falta configurar la conexión con Perseo.',
			);
		}

		if ( ! Psync_Lock::adquirir( $proceso, $def['ttl'] ) ) {
			Psync_Logger::aviso( $proceso, 'Ya hay una ejecución en curso; se omite esta.' );
			return array(
				'ok'      => false,
				'mensaje' => 'Ya hay una ejecución en curso.',
			);
		}

		$inicio = time();
		self::guardar_estado(
			$proceso,
			array(
				'inicio'  => $inicio,
				'fin'     => 0,
				'ok'      => null,
				'mensaje' => 'En ejecución…',
			)
		);

		$ok      = false;
		$mensaje = '';
		try {
			if ( function_exists( 'wc_set_time_limit' ) ) {
				wc_set_time_limit( 0 );
			}
			$mensaje = (string) call_user_func( $def['callback'], $args );
			$ok      = true;
			// El stock puede correr cada minuto: solo se anota cuando cambió algo (el estado sí se actualiza).
			if ( 'stock' !== $proceso || ! Psync_Sync_Stock::$sin_cambios ) {
				Psync_Logger::info( $proceso, sprintf( '%s (%ds)', $mensaje, time() - $inicio ) );
			}
		} catch ( Throwable $e ) {
			$mensaje = $e->getMessage();
			Psync_Logger::error( $proceso, 'Falló: ' . $mensaje );
		} finally {
			Psync_Lock::liberar( $proceso );
			// «Último cambio»: la última pasada que de verdad cambió algo (el stock suele correr sin cambios).
			$previo = self::estado();
			$previo = isset( $previo[ $proceso ] ) ? $previo[ $proceso ] : array();
			$cambio = $ok && ( 'stock' !== $proceso || ! Psync_Sync_Stock::$sin_cambios );
			self::guardar_estado(
				$proceso,
				array(
					'inicio'         => $inicio,
					'fin'            => time(),
					'ok'             => $ok,
					'mensaje'        => $mensaje,
					'cambio'         => $cambio ? time() : ( isset( $previo['cambio'] ) ? $previo['cambio'] : 0 ),
					'cambio_mensaje' => $cambio ? $mensaje : ( isset( $previo['cambio_mensaje'] ) ? $previo['cambio_mensaje'] : '' ),
				)
			);
			Psync_Logger::guardar();
		}

		return array(
			'ok'      => $ok,
			'mensaje' => $mensaje,
		);
	}

	public static function guardar_estado( $proceso, array $datos ) {
		$estado = get_option( self::OPCION_ESTADO, array() );
		if ( ! is_array( $estado ) ) {
			$estado = array();
		}
		// Se combina con lo anterior para no perder datos como el «último cambio».
		$estado[ $proceso ] = array_merge( isset( $estado[ $proceso ] ) && is_array( $estado[ $proceso ] ) ? $estado[ $proceso ] : array(), $datos );
		update_option( self::OPCION_ESTADO, $estado, false );
	}

	public static function estado() {
		$estado = get_option( self::OPCION_ESTADO, array() );
		return is_array( $estado ) ? $estado : array();
	}

	/** ¿Está activo también el plugin oficial? Ambos a la vez duplicarían pedidos y productos. */
	public static function plugin_oficial_activo() {
		return function_exists( 'fperseo_runmaster' ) || class_exists( 'CPerseo_Master' );
	}
}
