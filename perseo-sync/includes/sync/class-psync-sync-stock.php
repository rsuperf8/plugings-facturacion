<?php
/**
 * Perseo → WooCommerce: existencias.
 *
 * Proceso ligero y frecuente que actualiza el stock de TODOS los productos vinculados,
 * cambie o no su fecha_sync. (En el plugin oficial la opción «Sincronizar Stock» no
 * estaba conectada a nada y el stock solo cambiaba al editar el producto en Perseo.)
 */

defined( 'ABSPATH' ) || exit;

class Psync_Sync_Stock {

	/** Últimas existencias leídas de Perseo (para el informe de reservas). */
	const META_EXISTENCIAS = '_psync_existencias';

	/** productosid => existencias sumadas de los almacenes configurados (null = usar existenciastotales). */
	private static $por_almacen = null;

	/** true si la última ejecución no cambió ningún stock (no se anota en el registro). */
	public static $sin_cambios = false;

	/** Almacenes indicados en «Stock de estos almacenes». */
	public static function almacenes_configurados() {
		$res = array();
		foreach ( preg_split( '/[;,\s]+/', (string) Psync_Settings::get( 'stock_almacenes' ) ) as $a ) {
			if ( is_numeric( $a ) && (int) $a > 0 ) {
				$res[] = (int) $a;
			}
		}
		return array_values( array_unique( $res ) );
	}

	/**
	 * Lee existencia_producto (todos los productos, por almacén) si se usa stock por almacén.
	 *
	 * @return bool false si se debía leer por almacén y no se pudo (las existencias quedan «desconocidas»).
	 */
	public static function cargar_existencias() {
		self::$por_almacen = null;
		$almacenes         = Psync_Reservas_Perseo::almacenes_stock();
		if ( empty( $almacenes ) ) {
			return true;
		}
		try {
			$todas = ( new Psync_Api() )->existencias();
		} catch ( Psync_Exception $e ) {
			$todas = array();
			Psync_Logger::aviso( 'stock', 'No se pudo leer existencia_producto: ' . $e->getMessage() );
		}
		if ( empty( $todas ) ) {
			// Sin el detalle por almacén no se toca el stock: el total incluiría lo reservado o lo de otros almacenes.
			self::$por_almacen = false;
			return false;
		}
		self::$por_almacen = array();
		foreach ( $todas as $pid => $por ) {
			$suma = 0.0;
			foreach ( $almacenes as $a ) {
				$suma += isset( $por[ $a ] ) ? (float) $por[ $a ] : 0.0;
			}
			self::$por_almacen[ (string) $pid ] = $suma;
		}
		return true;
	}

	/**
	 * Existencias de un producto de Perseo según la fuente configurada.
	 *
	 * @return float|null null si se usa stock por almacén y no se pudo leer.
	 */
	public static function existencias_de( array $p ) {
		$pid = isset( $p['productosid'] ) ? (string) $p['productosid'] : '';
		if ( false === self::$por_almacen ) {
			return null;
		}
		if ( null !== self::$por_almacen ) {
			return isset( self::$por_almacen[ $pid ] ) ? self::$por_almacen[ $pid ] : 0.0;
		}
		return isset( $p['existenciastotales'] ) ? (float) $p['existenciastotales'] : 0.0;
	}

	public static function ejecutar( array $args = array() ) {
		global $wpdb;
		self::$sin_cambios = false;

		$productos = ( new Psync_Api() )->productos();
		$mapa      = Psync_Sync_Productos::mapa();
		$nuevos    = Psync_Sync_Productos::vincular_por_sku( $productos, $mapa );
		if ( empty( $mapa ) ) {
			self::$sin_cambios = true;
			$ejemplos          = array();
			foreach ( array_slice( $productos, 0, 5 ) as $p ) {
				if ( ! empty( $p['productocodigo'] ) ) {
					$ejemplos[] = $p['productocodigo'];
				}
			}
			return $productos
				? sprintf( 'Ningún producto de la tienda tiene un SKU igual a un código de Perseo (Perseo envió %d productos; p. ej. %s). Revisa los SKU.', count( $productos ), implode( ', ', $ejemplos ) )
				: 'Perseo no devolvió productos: revisa que tengan ecommerce «Visible» y estén activos en Perseo.';
		}
		Psync_Reservas::limpiar_cache(); // Recalcular reservas en cada ejecución.
		if ( ! self::cargar_existencias() ) {
			throw new Psync_Exception( 'No se pudo leer el stock por almacén (existencia_producto); no se cambió ningún stock. Se reintentará en la próxima ejecución.' );
		}

		// Stock actual de todos los productos vinculados, en una sola consulta.
		$actual = array();
		$filas  = $wpdb->get_results(
			"SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key IN ('_stock','_manage_stock','_psync_existencias') AND post_id IN (" . implode( ',', array_map( 'intval', $mapa ) ) . ')'
		);
		foreach ( (array) $filas as $f ) {
			$actual[ (int) $f->post_id ][ $f->meta_key ] = $f->meta_value;
		}

		$actualizados = 0;
		$vinculados   = 0;
		$errores      = 0;
		$excluidos = Psync_Excepciones::excluidos( array_values( $mapa ), 'stock' );
		foreach ( $productos as $p ) {
			$pid = isset( $p['productosid'] ) ? (string) $p['productosid'] : '';
			if ( '' === $pid || ! isset( $mapa[ $pid ] ) ) {
				continue;
			}
			$vinculados++;
			$post_id     = $mapa[ $pid ];
			if ( isset( $excluidos[ $post_id ] ) ) {
				continue; // Excepción: existencias manejadas a mano en la tienda.
			}
			$existencias = self::existencias_de( $p );
			$nuevo       = wc_stock_amount( $existencias - self::reservado( $post_id ) );
			if ( ! isset( $actual[ $post_id ][ self::META_EXISTENCIAS ] ) || (float) $actual[ $post_id ][ self::META_EXISTENCIAS ] !== $existencias ) {
				update_post_meta( $post_id, self::META_EXISTENCIAS, $existencias );
			}

			$gestiona = isset( $actual[ $post_id ]['_manage_stock'] ) && 'yes' === $actual[ $post_id ]['_manage_stock'];
			$stock    = isset( $actual[ $post_id ]['_stock'] ) && '' !== $actual[ $post_id ]['_stock'] ? wc_stock_amount( $actual[ $post_id ]['_stock'] ) : null;
			if ( $gestiona && null !== $stock && $stock === $nuevo ) {
				continue;
			}

			try {
				$producto = wc_get_product( $post_id );
				if ( ! $producto || ! $producto->is_type( array( 'simple', 'variation' ) ) ) {
					continue; // Un producto variable lleva el stock en sus variaciones.
				}
				if ( ! $producto->get_manage_stock() ) {
					$producto->set_manage_stock( true );
					$producto->save();
				}
				wc_update_product_stock( $producto, $nuevo, 'set' );
				$actualizados++;
			} catch ( Throwable $e ) {
				$errores++;
				Psync_Logger::error( 'stock', sprintf( 'Producto #%d: %s', $post_id, $e->getMessage() ) );
			}
		}

		self::$sin_cambios = 0 === $actualizados && 0 === $errores && 0 === $nuevos;
		return sprintf( '%s%d productos vinculados revisados; %d con stock actualizado%s%s.', $nuevos ? $nuevos . ' vinculados ahora por SKU; ' : '', $vinculados, $actualizados, $excluidos ? ', ' . count( $excluidos ) . ' en excepciones (no se tocan)' : '', $errores ? ", {$errores} con error" : '' );
	}

	/** Unidades reservadas por pedidos web sin facturar (ver Psync_Reservas). */
	public static function reservado( $post_id ) {
		return Psync_Reservas::unidades( $post_id );
	}
}
