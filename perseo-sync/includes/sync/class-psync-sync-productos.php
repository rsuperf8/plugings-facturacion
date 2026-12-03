<?php
/**
 * Perseo → WooCommerce: productos, precios, categoría, IVA y existencias.
 *
 * - Usa las mismas metas que el plugin oficial (PERSEOID, PERSEOCODPROD, PERSEOPORCIVA),
 *   así que reconoce los productos que ese plugin ya creó.
 * - Usa la API de productos de WooCommerce (no SQL directo), de modo que cachés,
 *   tablas de búsqueda y estado de stock quedan siempre coherentes.
 * - Solo actualiza los productos cuya fecha_sync cambió en Perseo.
 * - Si el catálogo es grande, trabaja por tandas con límite de tiempo y continúa
 *   en segundo plano donde se quedó.
 */

defined( 'ABSPATH' ) || exit;

class Psync_Sync_Productos {

	const META_ID       = 'PERSEOID';
	const META_CODIGO   = 'PERSEOCODPROD';
	const META_IVA      = 'PERSEOPORCIVA';
	const META_FECHA    = '_psync_fecha_sync';
	const META_BORRADOR = '_psync_borrador';
	const META_COSTO    = '_psync_costo';
	const META_MEDIDA   = '_psync_medida';
	const META_HASH     = '_psync_hash';

	/** Posibles nombres del costo promedio en la respuesta de Perseo (no está documentado). */
	const CAMPOS_COSTO = array( 'costo', 'costopromedio', 'costo_promedio', 'costoactual', 'ultimocosto' );

	public static function ejecutar( array $args = array() ) {
		global $wpdb;
		$forzar = ! empty( $args['forzar'] );

		if ( $forzar ) {
			// Borrar la marca de sincronización obliga a actualizar todos los productos,
			// y permite continuar por tandas sin repetir los ya procesados.
			$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => self::META_FECHA ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
			$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => self::META_HASH ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
			if ( function_exists( 'wp_cache_flush_group' ) ) {
				wp_cache_flush_group( 'post_meta' );
			} else {
				wp_cache_flush();
			}
		}

		$productos = ( new Psync_Api() )->productos();
		if ( empty( $productos ) ) {
			return 'Perseo no devolvió productos.';
		}
		// El tiempo se mide después de descargar el catálogo, y cada tanda crea o actualiza
		// al menos 20 productos, para que el proceso siempre avance entre tandas.
		$inicio      = microtime( true );
		$presupuesto = (int) apply_filters( 'psync_presupuesto_segundos', 240 );
		$hechos      = 0;

		Psync_Sync_Stock::cargar_existencias();
		$mapa  = self::mapa();
		$vistos = array();
		$cont = array(
			'actualizados' => 0,
			'republicados' => 0,
			'despublicados' => 0,
			'sin_cambios'  => 0,
			'omitidos'     => 0,
			'sin_vincular' => 0,
			'errores'      => 0,
		);
		$sin_vincular = array();
		$cortado = false;

		foreach ( $productos as $p ) {
			if ( $hechos >= 20 && microtime( true ) - $inicio > $presupuesto ) {
				$cortado = true;
				break;
			}
			if ( isset( $p['productosid'] ) ) {
				$vistos[ (string) $p['productosid'] ] = true;
			}
			try {
				$r = self::procesar( $p, $mapa );
				$cont[ $r ]++;
				if ( 'sin_vincular' === $r && count( $sin_vincular ) < 30 ) {
					$sin_vincular[] = isset( $p['productocodigo'] ) ? (string) $p['productocodigo'] : (string) $p['productosid'];
				}
				// Los productos sin cambios se saltan rápido; solo cuenta el trabajo real.
				if ( ! in_array( $r, array( 'sin_cambios', 'omitidos', 'sin_vincular' ), true ) ) {
					$hechos++;
				}
			} catch ( Throwable $e ) {
				$cont['errores']++;
				Psync_Logger::error( 'productos', sprintf( 'Producto %s (%s): %s', isset( $p['productocodigo'] ) ? $p['productocodigo'] : '?', isset( $p['productosid'] ) ? $p['productosid'] : '?', $e->getMessage() ) );
			}
		}

		if ( $cortado ) {
			Psync_Scheduler::encolar( 'psync_run', array( 'productos', false ) );
		} elseif ( Psync_Settings::activo( 'despublicar_inactivos' ) ) {
			$cont['despublicados'] += self::despublicar_ausentes( $mapa, $vistos );
			$cont['despublicados'] += self::despublicar_inactivos( $mapa );
		}

		if ( function_exists( 'wc_delete_product_transients' ) ) {
			wc_delete_product_transients();
		}

		$resumen = sprintf(
			'%d en Perseo: %d actualizados, %d republicados, %d a borrador, %d sin cambios, %d omitidos, %d con error.',
			count( $productos ),
			$cont['actualizados'],
			$cont['republicados'],
			$cont['despublicados'],
			$cont['sin_cambios'],
			$cont['omitidos'],
			$cont['errores']
		);
		if ( $cont['sin_vincular'] ) {
			$resumen .= sprintf( ' %d de Perseo sin producto en la tienda (ningún SKU igual a su código): %s%s.', $cont['sin_vincular'], implode( ', ', $sin_vincular ), $cont['sin_vincular'] > count( $sin_vincular ) ? '…' : '' );
		}
		if ( $cortado ) {
			$resumen .= ' Se alcanzó el límite de tiempo; continúa en segundo plano.';
		}
		return $resumen;
	}

	/** ¿Se debe vender en la tienda? Mismo criterio que el plugin oficial. */
	public static function es_vendible( array $p ) {
		// La API entrega booleanos JSON (true/false); versiones antiguas, 1/0 o texto.
		$v = function ( $k, $defecto ) use ( $p ) {
			if ( ! isset( $p[ $k ] ) || '' === $p[ $k ] ) {
				return $defecto;
			}
			$t = strtolower( trim( (string) ( is_bool( $p[ $k ] ) ? (int) $p[ $k ] : $p[ $k ] ) ) );
			return 'true' === $t ? 1 : ( 'false' === $t ? 0 : (int) $t );
		};
		return 1 === $v( 'venta', 1 ) && 1 === $v( 'estado', 1 ) && 0 === $v( 'servicio', 0 ) && 1 === $v( 'ecommerce_estado', 1 );
	}

	/**
	 * @return string Clave del contador a incrementar.
	 */
	private static function procesar( array $p, array &$mapa ) {
		$pid = isset( $p['productosid'] ) ? trim( (string) $p['productosid'] ) : '';
		if ( '' === $pid ) {
			return 'omitidos';
		}
		$codigo  = isset( $p['productocodigo'] ) ? trim( (string) $p['productocodigo'] ) : '';
		$post_id = isset( $mapa[ $pid ] ) ? $mapa[ $pid ] : 0;

		if ( ! $post_id && '' !== $codigo ) {
			$post_id = (int) wc_get_product_id_by_sku( $codigo );
			$por_sku = $post_id ? wc_get_product( $post_id ) : null;
			if ( $por_sku && ! $por_sku->is_type( array( 'simple', 'variation' ) ) ) {
				// Un producto variable (o agrupado) no tiene precio ni stock propio: se vinculan sus variaciones.
				Psync_Logger::aviso( 'productos', sprintf( 'El SKU %s es de un producto «%s» (#%d); no se vincula. Pon el código de Perseo en el SKU de cada variación.', $codigo, $por_sku->get_type(), $post_id ) );
				$post_id = 0;
			} elseif ( $post_id ) {
				Psync_Logger::info( 'productos', sprintf( 'Producto existente #%d vinculado por SKU %s.', $post_id, $codigo ) );
				$mapa[ $pid ] = $post_id;
			}
		}

		if ( ! self::es_vendible( $p ) ) {
			if ( $post_id && Psync_Settings::activo( 'despublicar_inactivos' ) ) {
				return self::despublicar( $post_id ) ? 'despublicados' : 'sin_cambios';
			}
			return 'omitidos';
		}

		if ( ! $post_id ) {
			// Nunca se crean productos: solo se actualizan los que ya existen en la tienda.
			return 'sin_vincular';
		}

		$producto = wc_get_product( $post_id );
		if ( ! $producto ) {
			unset( $mapa[ $pid ] );
			return 'omitidos';
		}
		if ( ! $producto->is_type( array( 'simple', 'variation' ) ) ) {
			return 'omitidos'; // Variable/agrupado: el precio y el stock van en las variaciones.
		}

		// productos_consulta no trae fecha_sync en la documentación oficial: se compara el contenido.
		$cambiado    = (string) $producto->get_meta( self::META_HASH ) !== self::huella( $p ) || (string) $producto->get_meta( self::META_ID ) !== $pid;
		$republicar  = $producto->get_meta( self::META_BORRADOR ) && 'draft' === $producto->get_status();
		if ( ! $cambiado && ! $republicar ) {
			return 'sin_cambios';
		}
		self::aplicar( $producto, $p );
		return $republicar ? 'republicados' : 'actualizados';
	}

	/**
	 * Copia los datos de Perseo al producto y lo guarda.
	 *
	 * @return int ID del producto.
	 */
	public static function aplicar( WC_Product $producto, array $p ) {
		// El precio siempre; nombre, descripción, categorías e imágenes solo si se marcaron en «Avanzado».
		$campos       = array_merge( array( 'precios' ), array_diff( (array) Psync_Settings::get( 'actualizar_campos' ), array( 'precios' ) ) );
		$es_variacion = $producto->is_type( 'variation' );
		$pid          = trim( (string) $p['productosid'] );
		$codigo       = isset( $p['productocodigo'] ) ? trim( (string) $p['productocodigo'] ) : '';
		$iva          = isset( $p['porcentajeiva'] ) && is_numeric( $p['porcentajeiva'] ) ? (float) $p['porcentajeiva'] : null;

		$producto->update_meta_data( self::META_ID, $pid );
		$producto->update_meta_data( self::META_CODIGO, $codigo );
		if ( null !== $iva ) {
			$producto->update_meta_data( self::META_IVA, $iva );
		}
		$producto->update_meta_data( self::META_FECHA, isset( $p['fecha_sync'] ) ? (string) $p['fecha_sync'] : ( isset( $p['fechamodificacion'] ) ? (string) $p['fechamodificacion'] : '' ) );
		$producto->update_meta_data( self::META_HASH, self::huella( $p ) );
		if ( isset( $p['unidadventa'] ) && is_numeric( $p['unidadventa'] ) && (int) $p['unidadventa'] > 0 ) {
			$producto->update_meta_data( self::META_MEDIDA, (int) $p['unidadventa'] );
		}
		foreach ( self::CAMPOS_COSTO as $campo_costo ) {
			if ( isset( $p[ $campo_costo ] ) && is_numeric( $p[ $campo_costo ] ) ) {
				$producto->update_meta_data( self::META_COSTO, (float) $p[ $campo_costo ] );
				break;
			}
		}

		if ( ! $es_variacion ) {
			$nombre = isset( $p['descripcion'] ) ? trim( wp_strip_all_tags( (string) $p['descripcion'] ) ) : '';
			if ( in_array( 'nombre', $campos, true ) && '' !== $nombre ) {
				$producto->set_name( $nombre );
			}
			$ficha = isset( $p['fichatecnica'] ) ? trim( (string) $p['fichatecnica'] ) : '';
			// Una ficha vacía en Perseo no borra la descripción escrita en WooCommerce.
			if ( in_array( 'descripcion', $campos, true ) && '' !== $ficha ) {
				$producto->set_description( wp_kses_post( $ficha ) );
			}
			if ( in_array( 'categorias', $campos, true ) && Psync_Settings::activo( 'sync_categorias' ) ) {
				self::aplicar_categoria( $producto, $p );
			}
		}

		// El código de Perseo como SKU, si el producto no tiene uno y nadie más lo usa.
		if ( '' !== $codigo && '' === (string) $producto->get_sku( 'edit' ) && ! wc_get_product_id_by_sku( $codigo ) ) {
			try {
				$producto->set_sku( $codigo );
			} catch ( WC_Data_Exception $e ) {
				Psync_Logger::aviso( 'productos', 'SKU ' . $codigo . ' no asignado: ' . $e->getMessage() );
			}
		}

		if ( in_array( 'precios', $campos, true ) && ! Psync_Excepciones::excluido( $producto, 'precio' ) ) {
			self::aplicar_precios( $producto, $p, null === $iva ? 0.0 : $iva );
		}

		$clase = self::clase_impuesto( $iva );
		if ( null !== $clase ) {
			$producto->set_tax_status( 'taxable' );
			$producto->set_tax_class( $clase );
		}

		$existencias = Psync_Sync_Stock::existencias_de( $p );
		if ( null !== $existencias && Psync_Settings::activo( 'sync_stock' ) && ! Psync_Excepciones::excluido( $producto, 'stock' ) ) {
			$producto->update_meta_data( Psync_Sync_Stock::META_EXISTENCIAS, $existencias );
			$producto->set_manage_stock( true );
			$producto->set_stock_quantity( wc_stock_amount( $existencias - Psync_Sync_Stock::reservado( $producto->get_id() ) ) );
		}

		// Volver a publicar lo que este plugin pasó a borrador.
		if ( $producto->get_meta( self::META_BORRADOR ) ) {
			$producto->delete_meta_data( self::META_BORRADOR );
			if ( 'draft' === $producto->get_status() ) {
				$producto->set_status( 'publish' );
			}
		}

		$id = $producto->save();

		if ( ! $es_variacion && Psync_Settings::activo( 'sync_imagenes' ) && in_array( 'imagenes', $campos, true ) ) {
			Psync_Scheduler::encolar( 'psync_imagenes_producto', array( (int) $id, $pid ) );
		}
		return (int) $id;
	}

	private static function clase_impuesto( $iva ) {
		if ( null === $iva ) {
			return null;
		}
		return Psync_Sync_Impuestos::clase_para( $iva );
	}

	/** Reemplaza la categoría de Perseo conservando las categorías puestas a mano. */
	private static function aplicar_categoria( WC_Product $producto, array $p ) {
		$term = Psync_Sync_Categorias::term_para_producto( $p );
		if ( ! $term ) {
			return;
		}
		$actuales = array_filter(
			$producto->get_category_ids(),
			function ( $id ) {
				return ! Psync_Sync_Categorias::es_de_perseo( $id ) && (int) get_option( 'default_product_cat' ) !== (int) $id;
			}
		);
		$actuales[] = $term;
		$producto->set_category_ids( array_values( array_unique( array_map( 'intval', $actuales ) ) ) );
	}

	/** Tarifas del producto: tarifasid => precio sin IVA. */
	public static function tarifas_de( array $p ) {
		$res = array();
		foreach ( self::tarifas_completas( $p ) as $id => $t ) {
			$res[ $id ] = $t['precio'];
		}
		return $res;
	}

	/**
	 * Tarifas con precio y precioiva. Acepta el formato de la documentación oficial
	 * (lista) y el de versiones nuevas (tarifas.unidadinterna).
	 *
	 * @return array tarifasid => ['precio' => float, 'precioiva' => float|null]
	 */
	public static function tarifas_completas( array $p ) {
		$t = isset( $p['tarifas'] ) && is_array( $p['tarifas'] ) ? $p['tarifas'] : array();
		if ( isset( $t['unidadinterna'] ) && is_array( $t['unidadinterna'] ) ) {
			$t = $t['unidadinterna'];
		}
		$res = array();
		foreach ( $t as $fila ) {
			if ( is_array( $fila ) && isset( $fila['tarifasid'], $fila['precio'] ) && is_numeric( $fila['precio'] ) ) {
				$res[ (string) $fila['tarifasid'] ] = array(
					'precio'    => (float) $fila['precio'],
					'precioiva' => isset( $fila['precioiva'] ) && is_numeric( $fila['precioiva'] ) ? (float) $fila['precioiva'] : null,
				);
			}
		}
		return $res;
	}

	/** Huella del contenido que importa a la tienda (sin existencias), para saber si cambió. */
	public static function huella( array $p ) {
		$c = array();
		foreach ( array( 'productocodigo', 'descripcion', 'fichatecnica', 'porcentajeiva', 'estado', 'venta', 'servicio', 'productos_lineasid', 'productos_categoriasid', 'productos_subcategoriasid', 'productos_subgruposid', 'unidadventa', 'costoactual', 'fecha_sync', 'fechamodificacion' ) as $k ) {
			$c[ $k ] = isset( $p[ $k ] ) ? $p[ $k ] : null;
		}
		$c['tarifas'] = self::tarifas_completas( $p );
		return md5( wp_json_encode( $c ) );
	}

	private static function aplicar_precios( WC_Product $producto, array $p, $iva ) {
		$tarifas = self::tarifas_completas( $p );
		if ( empty( $tarifas ) ) {
			return;
		}
		$id_normal = (string) Psync_Settings::get( 'tarifa_normal' );
		if ( '' === $id_normal ) {
			$id_normal = (string) array_key_first( $tarifas );
		}
		if ( ! isset( $tarifas[ $id_normal ] ) ) {
			Psync_Logger::aviso( 'productos', sprintf( 'El producto %s no tiene la tarifa %s; no se cambió su precio.', $p['productosid'], $id_normal ) );
			return;
		}
		$normal = self::precio_para_woo( $tarifas[ $id_normal ], $iva );

		$id_rebajada = (string) Psync_Settings::get( 'tarifa_rebajada' );
		$rebajado    = '' !== $id_rebajada && isset( $tarifas[ $id_rebajada ] ) ? self::precio_para_woo( $tarifas[ $id_rebajada ], $iva ) : null;

		$producto->set_regular_price( wc_format_decimal( $normal ) );
		if ( '' === $id_rebajada ) {
			// Sin tarifa de oferta: se respetan las ofertas puestas en WooCommerce, salvo que ya no sean más baratas.
			$oferta = $producto->get_sale_price( 'edit' );
			if ( '' !== (string) $oferta && (float) $oferta >= $normal ) {
				$producto->set_sale_price( '' );
			}
		} elseif ( null !== $rebajado && $rebajado > 0 && $rebajado < $normal ) {
			$producto->set_sale_price( wc_format_decimal( $rebajado ) );
		} else {
			$producto->set_sale_price( '' );
		}
	}

	/**
	 * Precio para WooCommerce desde una tarifa: si la tienda introduce precios con IVA y
	 * Perseo entrega precioiva, se usa tal cual (exacto); si no, se convierte.
	 */
	public static function precio_para_woo( array $tarifa, $iva ) {
		$woo_con = self::woo_precios_con_iva();
		if ( null !== $tarifa['precioiva'] ) {
			return $woo_con ? round( $tarifa['precioiva'], wc_get_price_decimals() ) : round( $tarifa['precio'], 6 );
		}
		return self::convertir_precio( $tarifa['precio'], $iva );
	}

	/**
	 * ¿El precio que se guarda en WooCommerce es el precio final con IVA?
	 * Sí si se introducen con impuestos, y también si los impuestos están desactivados
	 * (entonces el precio guardado es el que ve y paga el cliente).
	 */
	public static function woo_precios_con_iva() {
		if ( ! function_exists( 'wc_tax_enabled' ) ) {
			return false;
		}
		return ! wc_tax_enabled() || wc_prices_include_tax();
	}

	/** Ajusta el precio de Perseo a cómo WooCommerce espera los precios (con o sin IVA). */
	public static function convertir_precio( $precio, $iva ) {
		$precio       = (float) $precio;
		$factor       = 1 + ( (float) $iva / 100 );
		$perseo_con   = Psync_Settings::activo( 'precios_perseo_con_iva' );
		$woo_con      = self::woo_precios_con_iva();
		if ( $perseo_con && ! $woo_con ) {
			return round( $precio / $factor, 4 );
		}
		if ( ! $perseo_con && $woo_con ) {
			return round( $precio * $factor, wc_get_price_decimals() );
		}
		return round( $precio, 4 );
	}

	/** Pasa a borrador un producto que estaba publicado y lo marca para republicarlo luego. */
	public static function despublicar( $post_id ) {
		$producto = wc_get_product( $post_id );
		if ( ! $producto || 'publish' !== $producto->get_status() ) {
			return false;
		}
		if ( $producto->is_type( 'variation' ) ) {
			return false;
		}
		$producto->set_status( 'draft' );
		$producto->update_meta_data( self::META_BORRADOR, 1 );
		$producto->save();
		Psync_Logger::info( 'productos', sprintf( 'Producto #%d («%s») pasado a borrador: inactivo en Perseo.', $post_id, $producto->get_name() ) );
		return true;
	}

	/**
	 * productos_consulta solo devuelve productos activos y visibles en ecommerce: los vinculados
	 * que ya no vienen se pasan a borrador. Si faltan más de la mitad, se asume una respuesta
	 * incompleta y no se toca nada.
	 */
	private static function despublicar_ausentes( array $mapa, array $vistos ) {
		if ( empty( $vistos ) ) {
			return 0;
		}
		$ausentes = array_diff_key( $mapa, $vistos );
		if ( count( $ausentes ) > max( 3, count( $mapa ) / 2 ) ) {
			Psync_Logger::aviso( 'productos', sprintf( 'Faltan %d de %d productos vinculados en la respuesta de Perseo; por seguridad no se pasan a borrador.', count( $ausentes ), count( $mapa ) ) );
			return 0;
		}
		$n = 0;
		foreach ( $ausentes as $pid => $post_id ) {
			if ( 'product' === get_post_type( $post_id ) && self::despublicar( $post_id ) ) {
				$n++;
			}
		}
		return $n;
	}

	/** Consulta a Perseo los productos inactivos o sin ecommerce (como el plugin oficial). */
	private static function despublicar_inactivos( array $mapa ) {
		if ( get_transient( 'psync_sin_consulta_movil' ) ) {
			return 0;
		}
		$api = new Psync_Api();
		$ids = array();
		foreach ( array( array( 'estado' => '0' ), array( 'ecommerce_estado' => '2' ) ) as $filtro ) {
			try {
				foreach ( $api->productos_movil( $filtro ) as $p ) {
					if ( isset( $p['productosid'] ) ) {
						$ids[ (string) $p['productosid'] ] = true;
					}
				}
			} catch ( Psync_Exception $e ) {
				// productos_consulta_movil no figura en la documentación oficial; si no existe, basta con los ausentes.
				Psync_Logger::debug( 'productos', 'productos_consulta_movil no disponible: ' . $e->getMessage() );
				set_transient( 'psync_sin_consulta_movil', 1, DAY_IN_SECONDS );
				break;
			}
		}
		$n = 0;
		foreach ( array_keys( $ids ) as $pid ) {
			if ( isset( $mapa[ $pid ] ) && self::despublicar( $mapa[ $pid ] ) ) {
				$n++;
			}
		}
		return $n;
	}

	/** productosid de Perseo => ID de producto en WooCommerce (excluye la papelera). */
	public static function mapa() {
		global $wpdb;
		$filas = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.meta_value AS pid, pm.post_id FROM {$wpdb->postmeta} pm
				 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				 WHERE pm.meta_key = %s AND p.post_type IN ('product','product_variation') AND p.post_status <> 'trash'
				 ORDER BY pm.post_id ASC",
				self::META_ID
			)
		);
		$mapa = array();
		foreach ( (array) $filas as $f ) {
			$pid = trim( (string) $f->pid );
			if ( '' === $pid ) {
				continue;
			}
			if ( isset( $mapa[ $pid ] ) ) {
				Psync_Logger::aviso( 'productos', sprintf( 'El ID de Perseo %s está en dos productos (#%d y #%d); se usa el primero.', $pid, $mapa[ $pid ], $f->post_id ) );
				continue;
			}
			$mapa[ $pid ] = (int) $f->post_id;
		}
		return $mapa;
	}

	/**
	 * Vincula por SKU (= código de Perseo) los productos de la tienda que aún no lo están.
	 * Lo usan precios y existencias, así el stock no espera a la sincronización diaria de precios.
	 *
	 * @param array $productos Lista de productos_consulta.
	 * @param array $mapa      productosid => post_id (se completa).
	 * @return int Productos vinculados ahora.
	 */
	public static function vincular_por_sku( array $productos, array &$mapa ) {
		global $wpdb;
		$por_sku = array();
		$filas   = $wpdb->get_results(
			"SELECT pm.post_id, pm.meta_value, p.post_type FROM {$wpdb->postmeta} pm
			 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			 WHERE pm.meta_key = '_sku' AND pm.meta_value <> '' AND p.post_type IN ('product','product_variation') AND p.post_status <> 'trash'"
		);
		foreach ( (array) $filas as $f ) {
			$por_sku[ strtoupper( trim( (string) $f->meta_value ) ) ] = (int) $f->post_id;
		}
		$vinculados = array_flip( $mapa );
		$n          = 0;
		foreach ( $productos as $p ) {
			$pid    = isset( $p['productosid'] ) ? trim( (string) $p['productosid'] ) : '';
			$codigo = isset( $p['productocodigo'] ) ? strtoupper( trim( (string) $p['productocodigo'] ) ) : '';
			if ( '' === $pid || '' === $codigo || isset( $mapa[ $pid ] ) || ! isset( $por_sku[ $codigo ] ) ) {
				continue;
			}
			$post_id = $por_sku[ $codigo ];
			if ( isset( $vinculados[ $post_id ] ) ) {
				continue; // Ya vinculado a otro producto de Perseo.
			}
			$producto = wc_get_product( $post_id );
			if ( ! $producto || ! $producto->is_type( array( 'simple', 'variation' ) ) ) {
				continue; // Variable o agrupado: se vinculan sus variaciones.
			}
			update_post_meta( $post_id, self::META_ID, $pid );
			update_post_meta( $post_id, self::META_CODIGO, isset( $p['productocodigo'] ) ? trim( (string) $p['productocodigo'] ) : '' );
			$mapa[ $pid ]           = $post_id;
			$vinculados[ $post_id ] = $pid;
			$n++;
			Psync_Logger::info( 'productos', sprintf( 'Producto #%d («%s») vinculado por SKU %s.', $post_id, $producto->get_name(), $codigo ) );
		}
		return $n;
	}

	/** productosid de Perseo de un producto o variación de WooCommerce. */
	public static function perseo_id_de( $producto ) {
		if ( ! $producto instanceof WC_Product ) {
			return '';
		}
		$pid = trim( (string) $producto->get_meta( self::META_ID ) );
		if ( '' === $pid && $producto->get_parent_id() ) {
			$padre = wc_get_product( $producto->get_parent_id() );
			$pid   = $padre ? trim( (string) $padre->get_meta( self::META_ID ) ) : '';
		}
		return $pid;
	}
}
