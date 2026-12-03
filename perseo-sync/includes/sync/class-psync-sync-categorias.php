<?php
/**
 * Perseo → WooCommerce: categorías de producto (líneas, categorías, subcategorías o subgrupos).
 *
 * Cada categoría creada guarda en la meta «psync_perseo_id» su origen e ID en Perseo
 * (p. ej. «lineas:12»). También reconoce las categorías que creó el plugin oficial
 * (lo guardaba en la descripción como «12-Perseo-linea»), para no duplicarlas.
 */

defined( 'ABSPATH' ) || exit;

class Psync_Sync_Categorias {

	const META = 'psync_perseo_id';

	const ORIGENES = array(
		'lineas'        => array(
			'endpoint' => 'productos_lineas_consulta',
			'claves'   => array( 'lineas' ),
			'campo'    => 'productos_lineasid',
			'singular' => 'linea',
		),
		'categorias'    => array(
			'endpoint' => 'productos_categorias_consulta',
			'claves'   => array( 'categorias' ),
			'campo'    => 'productos_categoriasid',
			'singular' => 'categoria',
		),
		'subcategorias' => array(
			'endpoint' => 'productos_subcategorias_consulta',
			'claves'   => array( 'subcategorias' ),
			'campo'    => 'productos_subcategoriasid',
			'singular' => 'subcategoria',
		),
		'subgrupos'     => array(
			'endpoint' => 'productos_subgrupos_consulta',
			'claves'   => array( 'subgrupo', 'subgrupos' ),
			'campo'    => 'productos_subgruposid',
			'singular' => 'subgrupo',
		),
	);

	private static $mapa = null;

	public static function origen_actual() {
		$o = (string) Psync_Settings::get( 'categoria_origen' );
		return isset( self::ORIGENES[ $o ] ) ? $o : 'lineas';
	}

	public static function ejecutar( array $args = array() ) {
		$origen = self::origen_actual();
		$def    = self::ORIGENES[ $origen ];
		$lista  = ( new Psync_Api() )->categorias( $def['endpoint'], $def['claves'] );
		$mapa   = self::mapa( true );

		$creadas = 0;
		$renombradas = 0;
		foreach ( $lista as $c ) {
			$id     = isset( $c[ $def['campo'] ] ) ? trim( (string) $c[ $def['campo'] ] ) : '';
			$nombre = isset( $c['descripcion'] ) ? trim( wp_strip_all_tags( (string) $c['descripcion'] ) ) : '';
			if ( '' === $id || '' === $nombre ) {
				continue;
			}
			$clave = $origen . ':' . $id;

			if ( isset( $mapa[ $clave ] ) ) {
				$term = get_term( $mapa[ $clave ], 'product_cat' );
				if ( $term && ! is_wp_error( $term ) && $term->name !== $nombre ) {
					wp_update_term( $term->term_id, 'product_cat', array( 'name' => $nombre ) );
					$renombradas++;
				}
				continue;
			}

			$term_id = self::crear( $nombre, $clave, $id );
			if ( $term_id ) {
				self::$mapa[ $clave ] = $term_id;
				$creadas++;
			}
		}

		return sprintf( '%d en Perseo (%s); %d creadas, %d renombradas.', count( $lista ), $origen, $creadas, $renombradas );
	}

	private static function crear( $nombre, $clave, $id ) {
		$r = wp_insert_term( $nombre, 'product_cat' );
		if ( is_wp_error( $r ) ) {
			if ( 'term_exists' !== $r->get_error_code() ) {
				Psync_Logger::error( 'categorias', 'No se pudo crear «' . $nombre . '»: ' . $r->get_error_message() );
				return 0;
			}
			$term_id = (int) $r->get_error_data();
			// Si ya pertenece a otra categoría de Perseo con el mismo nombre, se crea una distinta.
			$otra = (string) get_term_meta( $term_id, self::META, true );
			if ( '' !== $otra && $otra !== $clave ) {
				$r = wp_insert_term( $nombre, 'product_cat', array( 'slug' => sanitize_title( $nombre . '-' . $id ) ) );
				if ( is_wp_error( $r ) ) {
					Psync_Logger::error( 'categorias', 'No se pudo crear «' . $nombre . '»: ' . $r->get_error_message() );
					return 0;
				}
				$term_id = (int) $r['term_id'];
			}
		} else {
			$term_id = (int) $r['term_id'];
		}
		update_term_meta( $term_id, self::META, $clave );
		return $term_id;
	}

	/** clave Perseo («lineas:12») => term_id. */
	public static function mapa( $refrescar = false ) {
		if ( null !== self::$mapa && ! $refrescar ) {
			return self::$mapa;
		}
		global $wpdb;
		self::$mapa = array();

		$filas = $wpdb->get_results( $wpdb->prepare( "SELECT term_id, meta_value FROM {$wpdb->termmeta} WHERE meta_key = %s", self::META ) );
		foreach ( (array) $filas as $f ) {
			self::$mapa[ (string) $f->meta_value ] = (int) $f->term_id;
		}

		// Categorías creadas por el plugin oficial: descripción «{id}-Perseo-{linea|categoria|…}».
		$singular_a_origen = array();
		foreach ( self::ORIGENES as $o => $d ) {
			$singular_a_origen[ $d['singular'] ] = $o;
		}
		$legado = $wpdb->get_results(
			"SELECT term_id, description FROM {$wpdb->term_taxonomy} WHERE taxonomy = 'product_cat' AND description LIKE '%-Perseo-%'"
		);
		foreach ( (array) $legado as $f ) {
			if ( preg_match( '/^(.+)-Perseo-([a-z]+)$/', trim( $f->description ), $m ) && isset( $singular_a_origen[ $m[2] ] ) ) {
				$clave = $singular_a_origen[ $m[2] ] . ':' . $m[1];
				if ( ! isset( self::$mapa[ $clave ] ) ) {
					self::$mapa[ $clave ] = (int) $f->term_id;
					update_term_meta( (int) $f->term_id, self::META, $clave );
				}
			}
		}
		return self::$mapa;
	}

	/** term_id de la categoría que corresponde a un producto de Perseo (0 si no hay). */
	public static function term_para_producto( array $p ) {
		$origen = self::origen_actual();
		$campo  = self::ORIGENES[ $origen ]['campo'];
		if ( ! isset( $p[ $campo ] ) || '' === (string) $p[ $campo ] ) {
			return 0;
		}
		$mapa  = self::mapa();
		$clave = $origen . ':' . $p[ $campo ];
		return isset( $mapa[ $clave ] ) ? $mapa[ $clave ] : 0;
	}

	/** ¿Es una categoría gestionada por Perseo? */
	public static function es_de_perseo( $term_id ) {
		return in_array( (int) $term_id, array_map( 'intval', self::mapa() ), true );
	}
}
