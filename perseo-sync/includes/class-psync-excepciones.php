<?php
/**
 * Excepciones: productos de la tienda a los que Perseo no les cambia el precio o las existencias.
 *
 * Dos listas independientes de SKU (pestaña «Catálogo y stock» o casillas en cada producto):
 *  - precio: precio propio de la tienda online (p. ej. una promoción solo web). El stock sí se actualiza.
 *  - stock:  existencias manejadas a mano (p. ej. presentaciones de galón que no se envían). El precio sí se actualiza.
 * El SKU de un producto variable aplica a todas sus variaciones.
 */

defined( 'ABSPATH' ) || exit;

class Psync_Excepciones {

	const CLAVES = array(
		'precio' => 'excluir_precio',
		'stock'  => 'excluir_stock',
	);

	const TEXTOS = array(
		'precio' => 'No actualizar el precio desde Perseo',
		'stock'  => 'No actualizar las existencias desde Perseo',
	);

	public static function iniciar() {
		add_action( 'woocommerce_product_options_inventory_product_data', array( __CLASS__, 'casillas_producto' ) );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'guardar_producto' ) );
		add_action( 'woocommerce_variation_options_pricing', array( __CLASS__, 'casillas_variacion' ), 20, 3 );
		add_action( 'woocommerce_save_product_variation', array( __CLASS__, 'guardar_variacion' ), 20, 2 );
	}

	public static function normalizar( $sku ) {
		return strtoupper( trim( (string) $sku ) );
	}

	/** SKU de la lista de un tipo, como conjunto: SKU => true. */
	public static function lista( $tipo ) {
		return array_fill_keys( self::sku_de_texto( Psync_Settings::get( self::CLAVES[ $tipo ] ) ), true );
	}

	/** ¿El producto (o su producto variable padre) está en la lista? */
	public static function excluido( $producto, $tipo ) {
		$lista = self::lista( $tipo );
		if ( empty( $lista ) ) {
			return false;
		}
		$producto = $producto instanceof WC_Product ? $producto : wc_get_product( $producto );
		if ( ! $producto ) {
			return false;
		}
		if ( isset( $lista[ self::normalizar( $producto->get_sku( 'edit' ) ) ] ) ) {
			return true;
		}
		if ( $producto->get_parent_id() ) {
			$sku_padre = get_post_meta( $producto->get_parent_id(), '_sku', true );
			return '' !== (string) $sku_padre && isset( $lista[ self::normalizar( $sku_padre ) ] );
		}
		return false;
	}

	/**
	 * IDs (de la lista dada) excluidos de un tipo, con dos consultas en total.
	 *
	 * @param int[] $ids IDs de productos o variaciones.
	 * @return array post_id => true
	 */
	public static function excluidos( array $ids, $tipo ) {
		global $wpdb;
		$lista = self::lista( $tipo );
		$ids   = array_filter( array_map( 'intval', $ids ) );
		if ( empty( $lista ) || empty( $ids ) ) {
			return array();
		}
		$filas = $wpdb->get_results(
			"SELECT p.ID, p.post_parent, pm.meta_value AS sku, pp.meta_value AS sku_padre FROM {$wpdb->posts} p
			 LEFT JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_sku'
			 LEFT JOIN {$wpdb->postmeta} pp ON pp.post_id = p.post_parent AND pp.meta_key = '_sku' AND p.post_parent > 0
			 WHERE p.ID IN (" . implode( ',', $ids ) . ')' // phpcs:ignore WordPress.DB.PreparedSQL
		);
		$res = array();
		foreach ( (array) $filas as $f ) {
			if ( isset( $lista[ self::normalizar( $f->sku ) ] ) || ( '' !== (string) $f->sku_padre && isset( $lista[ self::normalizar( $f->sku_padre ) ] ) ) ) {
				$res[ (int) $f->ID ] = true;
			}
		}
		return $res;
	}

	/** Añade o quita un SKU de la lista. */
	public static function marcar( $sku, $tipo, $excluir ) {
		$sku = self::normalizar( $sku );
		if ( '' === $sku ) {
			return false;
		}
		$lista = self::lista( $tipo );
		if ( $excluir === isset( $lista[ $sku ] ) ) {
			return false; // Sin cambios.
		}
		if ( $excluir ) {
			$lista[ $sku ] = true;
		} else {
			unset( $lista[ $sku ] );
		}
		$claves = array_keys( $lista );
		sort( $claves, SORT_NATURAL );
		Psync_Settings::guardar( array( self::CLAVES[ $tipo ] => implode( "\n", $claves ) ) );
		return true;
	}

	/** Casillas en la pestaña «Inventario» del producto (simple o variable). */
	public static function casillas_producto() {
		global $product_object;
		if ( ! $product_object instanceof WC_Product ) {
			return;
		}
		$sku = $product_object->get_sku( 'edit' );
		echo '<div class="options_group psync-excepciones"><input type="hidden" name="_psync_excluir_presente" value="1" />';
		echo '<p class="form-field"><strong>Perseo</strong><br><span class="description">' . esc_html( $product_object->is_type( 'variable' ) ? 'Aplica a todas las variaciones. También puedes marcarlo en cada variación.' : 'Se guarda por SKU en «Perseo Sync → Catálogo y stock → Excepciones».' ) . ( '' === $sku ? ' <strong>' . esc_html__( 'Necesita un SKU.', 'perseo-sync' ) . '</strong>' : '' ) . '</span></p>';
		foreach ( self::TEXTOS as $tipo => $texto ) {
			woocommerce_wp_checkbox(
				array(
					'id'          => '_psync_excluir_' . $tipo,
					'label'       => '',
					'description' => $texto,
					'value'       => '' !== $sku && isset( self::lista( $tipo )[ self::normalizar( $sku ) ] ) ? 'yes' : 'no',
				)
			);
		}
		echo '</div>';
	}

	public static function guardar_producto( $producto ) {
		// phpcs:disable WordPress.Security.NonceVerification -- WooCommerce verifica el nonce del producto antes de este hook.
		if ( ! isset( $_POST['_psync_excluir_presente'] ) ) {
			return;
		}
		foreach ( array_keys( self::TEXTOS ) as $tipo ) {
			self::aplicar_cambio( $producto, $tipo, ! empty( $_POST[ '_psync_excluir_' . $tipo ] ) );
		}
		// phpcs:enable
	}

	public static function casillas_variacion( $loop, $datos, $variacion ) {
		$sku = get_post_meta( $variacion->ID, '_sku', true );
		echo '<div class="form-row form-row-full psync-excepciones">';
		foreach ( self::TEXTOS as $tipo => $texto ) {
			printf(
				'<label style="display:block"><input type="checkbox" name="_psync_excluir_%1$s[%2$d]" value="1" %3$s /> %4$s%5$s</label>',
				esc_attr( $tipo ),
				(int) $loop,
				checked( '' !== $sku && isset( self::lista( $tipo )[ self::normalizar( $sku ) ] ), true, false ),
				esc_html( $texto ),
				'' === (string) $sku ? ' <em>(necesita SKU propio)</em>' : ''
			);
		}
		echo '</div>';
	}

	public static function guardar_variacion( $variation_id, $i ) {
		$variacion = wc_get_product( $variation_id );
		if ( ! $variacion ) {
			return;
		}
		foreach ( array_keys( self::TEXTOS ) as $tipo ) {
			// phpcs:ignore WordPress.Security.NonceVerification -- WooCommerce verifica el nonce al guardar variaciones.
			self::aplicar_cambio( $variacion, $tipo, ! empty( $_POST[ '_psync_excluir_' . $tipo ][ $i ] ) );
		}
	}

	private static function aplicar_cambio( WC_Product $producto, $tipo, $excluir ) {
		$sku = $producto->get_sku( 'edit' );
		if ( '' !== (string) $sku ) {
			self::marcar( $sku, $tipo, $excluir );
		}
	}

	/**
	 * Al guardar los ajustes: a los productos que salieron de una lista se les borra la huella para
	 * que la próxima sincronización les aplique de nuevo el precio y el stock de Perseo.
	 *
	 * @return int Productos afectados.
	 */
	public static function reactivar( array $antes, array $despues ) {
		$n = 0;
		foreach ( self::CLAVES as $clave ) {
			$a       = isset( $antes[ $clave ] ) ? (string) $antes[ $clave ] : '';
			$d       = isset( $despues[ $clave ] ) ? (string) $despues[ $clave ] : '';
			$quitados = array_diff( self::sku_de_texto( $a ), self::sku_de_texto( $d ) );
			foreach ( $quitados as $sku ) {
				$id       = wc_get_product_id_by_sku( $sku );
				$producto = $id ? wc_get_product( $id ) : null;
				if ( ! $producto ) {
					continue;
				}
				$ids = array_merge( array( $producto->get_id() ), $producto->is_type( 'variable' ) ? $producto->get_children() : array() );
				foreach ( $ids as $pid ) {
					delete_post_meta( $pid, Psync_Sync_Productos::META_HASH );
					$n++;
				}
			}
		}
		return $n;
	}

	private static function sku_de_texto( $texto ) {
		$res = array();
		foreach ( preg_split( '/[\r\n,;]+/', (string) $texto ) as $sku ) {
			$sku = self::normalizar( $sku );
			if ( '' !== $sku ) {
				$res[] = $sku;
			}
		}
		return array_unique( $res );
	}

	/** Tabla con los productos de la tienda que están en cada lista (pestaña Catálogo y stock). */
	public static function resumen() {
		$filas = array();
		foreach ( array_keys( self::CLAVES ) as $tipo ) {
			foreach ( array_keys( self::lista( $tipo ) ) as $sku ) {
				$filas[ $sku ][ $tipo ] = true;
			}
		}
		echo '<h2>Productos en las excepciones</h2>';
		if ( empty( $filas ) ) {
			echo '<p>No hay productos en las excepciones: Perseo actualiza el precio y las existencias de todos los productos vinculados.</p>';
			return;
		}
		ksort( $filas, SORT_NATURAL );
		echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>SKU</th><th>Producto en la tienda</th><th>Precio</th><th>Existencias</th></tr></thead><tbody>';
		foreach ( $filas as $sku => $tipos ) {
			$id       = wc_get_product_id_by_sku( $sku );
			$producto = $id ? wc_get_product( $id ) : null;
			$nombre = $producto ? sprintf( '<a href="%s">%s</a>', esc_url( get_edit_post_link( $producto->get_parent_id() ? $producto->get_parent_id() : $producto->get_id() ) ), esc_html( wp_strip_all_tags( $producto->get_formatted_name() ) ) ) : '<em>No hay ningún producto con este SKU</em>';
			printf(
				'<tr><td><code>%s</code></td><td>%s</td><td>%s</td><td>%s</td></tr>',
				esc_html( $sku ),
				wp_kses_post( $nombre ),
				isset( $tipos['precio'] ) ? 'Precio propio (no se actualiza)' : 'Desde Perseo',
				isset( $tipos['stock'] ) ? 'A mano (no se actualizan)' : 'Desde Perseo'
			);
		}
		echo '</tbody></table>';
	}
}
