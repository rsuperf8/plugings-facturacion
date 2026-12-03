<?php
/**
 * Registro de actividad: se guarda un historial corto visible en el panel y,
 * además, todo va al registro de WooCommerce (WooCommerce → Estado → Registros, fuente «perseo-sync»).
 */

defined( 'ABSPATH' ) || exit;

class Psync_Logger {

	const OPCION = 'psync_log';
	const MAX    = 400;

	private static $buffer = array();

	public static function iniciar() {
		add_action( 'shutdown', array( __CLASS__, 'guardar' ) );
	}

	public static function info( $proceso, $mensaje ) {
		self::log( 'info', $proceso, $mensaje );
	}

	public static function aviso( $proceso, $mensaje ) {
		self::log( 'warning', $proceso, $mensaje );
	}

	public static function error( $proceso, $mensaje ) {
		self::log( 'error', $proceso, $mensaje );
	}

	public static function debug( $proceso, $mensaje ) {
		if ( Psync_Settings::activo( 'depuracion' ) ) {
			self::log( 'debug', $proceso, $mensaje );
		}
	}

	private static function log( $nivel, $proceso, $mensaje ) {
		self::$buffer[] = array( time(), $nivel, (string) $proceso, (string) $mensaje );
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( $nivel, '[' . $proceso . '] ' . $mensaje, array( 'source' => 'perseo-sync' ) );
		}
		if ( count( self::$buffer ) >= 50 ) {
			self::guardar();
		}
	}

	public static function guardar() {
		if ( empty( self::$buffer ) ) {
			return;
		}
		$log = get_option( self::OPCION, array() );
		if ( ! is_array( $log ) ) {
			$log = array();
		}
		$log          = array_slice( array_merge( $log, self::$buffer ), -self::MAX );
		self::$buffer = array();
		update_option( self::OPCION, $log, false );
	}

	public static function recientes( $n = 150 ) {
		self::guardar();
		$log = get_option( self::OPCION, array() );
		return is_array( $log ) ? array_reverse( array_slice( $log, -$n ) ) : array();
	}

	public static function limpiar() {
		self::$buffer = array();
		delete_option( self::OPCION );
	}
}
