<?php
/**
 * Bloqueos con caducidad para que un mismo proceso no corra dos veces a la vez.
 *
 * El plugin oficial usaba transients sin caducidad: si un proceso moría a la mitad,
 * quedaba bloqueado para siempre (de ahí su botón «Limpiar bloqueos»). Aquí cada
 * bloqueo caduca solo, y se toma con un INSERT IGNORE atómico.
 */

defined( 'ABSPATH' ) || exit;

class Psync_Lock {

	const PREFIJO = 'psync_lock_';

	public static function adquirir( $nombre, $ttl = 600 ) {
		global $wpdb;
		$opcion = self::PREFIJO . sanitize_key( $nombre );
		$ahora  = time();

		$insertado = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				$opcion,
				(string) ( $ahora + (int) $ttl )
			)
		);
		if ( 1 === (int) $insertado ) {
			return true;
		}

		// Existe: si ya caducó, se reemplaza de forma atómica.
		$expira = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $opcion )
		);
		if ( $expira && $expira < $ahora ) {
			$actualizado = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
					(string) ( $ahora + (int) $ttl ),
					$opcion,
					(string) $expira
				)
			);
			return 1 === (int) $actualizado;
		}
		return false;
	}

	public static function liberar( $nombre ) {
		global $wpdb;
		$opcion = self::PREFIJO . sanitize_key( $nombre );
		$wpdb->delete( $wpdb->options, array( 'option_name' => $opcion ) );
		wp_cache_delete( $opcion, 'options' );
	}

	/** Bloqueos vigentes: nombre => timestamp de caducidad. */
	public static function activos() {
		global $wpdb;
		$filas = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( self::PREFIJO ) . '%'
			)
		);
		$res = array();
		foreach ( (array) $filas as $f ) {
			if ( (int) $f->option_value >= time() ) {
				$res[ substr( $f->option_name, strlen( self::PREFIJO ) ) ] = (int) $f->option_value;
			}
		}
		return $res;
	}
}
