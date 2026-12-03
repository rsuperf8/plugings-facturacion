<?php
/**
 * Perseo → WooCommerce: imágenes de producto.
 *
 * Perseo entrega las imágenes en base64 (una llamada por producto). Se procesan en
 * segundo plano, una tarea por producto, y solo se descargan si cambiaron (se compara
 * una huella de su contenido). Solo se borran imágenes creadas por este plugin o por
 * el plugin oficial; las que subas a mano en WooCommerce se respetan.
 */

defined( 'ABSPATH' ) || exit;

class Psync_Sync_Imagenes {

	const META_HASH  = '_psync_img_hash';
	const META_FIRMA = '_psync_img_firma';

	/** Tarea de Action Scheduler. */
	public static function tarea( $post_id, $productosid ) {
		if ( ! Psync_Lock::adquirir( 'img_' . (int) $post_id, 300 ) ) {
			return;
		}
		try {
			$r = self::sincronizar( (int) $post_id, (string) $productosid );
			if ( 'sin_cambios' !== $r ) {
				Psync_Logger::info( 'imagenes', sprintf( 'Producto #%d: %s', $post_id, $r ) );
			}
		} catch ( Throwable $e ) {
			Psync_Logger::error( 'imagenes', sprintf( 'Producto #%d: %s', $post_id, $e->getMessage() ) );
		} finally {
			Psync_Lock::liberar( 'img_' . (int) $post_id );
		}
	}

	public static function sincronizar( $post_id, $productosid, $forzar = false ) {
		$producto = wc_get_product( $post_id );
		if ( ! $producto ) {
			return 'producto inexistente';
		}

		$imagenes = ( new Psync_Api() )->imagenes( $productosid );
		$validas  = array();
		foreach ( $imagenes as $img ) {
			$ecommerce = isset( $img['ecommerce'] ) ? (int) $img['ecommerce'] : 1;
			if ( 1 === $ecommerce && ! empty( $img['imagen'] ) && is_string( $img['imagen'] ) ) {
				$validas[] = $img;
			}
		}
		// La marcada como «primera» va primero (será la imagen destacada).
		usort(
			$validas,
			function ( $a, $b ) {
				return (int) ( ! empty( $b['primera'] ) ) - (int) ( ! empty( $a['primera'] ) );
			}
		);

		$hashes = array();
		foreach ( $validas as $img ) {
			$hashes[] = md5( $img['imagen'] );
		}
		$firma = md5( implode( '|', $hashes ) );
		if ( ! $forzar && (string) $producto->get_meta( self::META_FIRMA ) === $firma ) {
			return 'sin_cambios';
		}

		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';

		$existentes = self::adjuntos_propios( $post_id );
		$ids        = array();
		foreach ( $validas as $i => $img ) {
			$hash = $hashes[ $i ];
			if ( isset( $existentes[ $hash ] ) ) {
				$ids[] = $existentes[ $hash ];
				continue;
			}
			$id = self::subir( $img['imagen'], $post_id, $productosid, $i + 1, $hash, $producto->get_name() );
			if ( $id ) {
				$ids[] = $id;
			}
		}
		$ids = array_values( array_unique( $ids ) );

		// Borrar imágenes propias que ya no están en Perseo.
		$borradas = 0;
		foreach ( $existentes as $att_id ) {
			if ( ! in_array( $att_id, $ids, true ) ) {
				wp_delete_attachment( $att_id, true );
				$borradas++;
			}
		}
		// Imágenes que dejó el plugin oficial («{productosid}_imagen_N.png»).
		if ( $ids ) {
			$borradas += self::borrar_legado( $post_id, $productosid );
		}

		$destacada_propia = in_array( (int) $producto->get_image_id(), array_map( 'intval', $existentes ), true );
		if ( $ids ) {
			$producto->set_image_id( $ids[0] );
			$producto->set_gallery_image_ids( array_slice( $ids, 1 ) );
		} elseif ( $destacada_propia || ! $producto->get_image_id() ) {
			$producto->set_image_id( '' );
			$producto->set_gallery_image_ids( array() );
		}
		$producto->update_meta_data( self::META_FIRMA, $firma );
		$producto->save();

		if ( empty( $validas ) && 0 === $borradas ) {
			return 'sin_cambios';
		}
		return sprintf( '%d imágenes en Perseo, %d nuevas, %d eliminadas.', count( $validas ), count( array_diff( $ids, $existentes ) ), $borradas );
	}

	/** hash => attachment_id de las imágenes creadas por este plugin para el producto. */
	private static function adjuntos_propios( $post_id ) {
		$ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_parent'    => $post_id,
				'post_status'    => 'inherit',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_key'       => self::META_HASH, // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		$res = array();
		foreach ( $ids as $id ) {
			$res[ (string) get_post_meta( $id, self::META_HASH, true ) ] = (int) $id;
		}
		return $res;
	}

	private static function borrar_legado( $post_id, $productosid ) {
		$n   = 0;
		$ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_parent'    => $post_id,
				'post_status'    => 'inherit',
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		);
		$prefijo = sanitize_file_name( $productosid . '_imagen_' );
		foreach ( $ids as $id ) {
			if ( get_post_meta( $id, self::META_HASH, true ) ) {
				continue;
			}
			if ( 0 === strpos( (string) get_the_title( $id ), $prefijo ) ) {
				wp_delete_attachment( $id, true );
				$n++;
			}
		}
		return $n;
	}

	private static function subir( $base64, $post_id, $productosid, $n, $hash, $titulo ) {
		// La API puede entregar el base64 con saltos de línea (\r\n): se quitan antes de decodificar.
		$datos = base64_decode( preg_replace( '/\s+/', '', preg_replace( '#^data:image/[\w.+-]+;base64,#i', '', trim( $base64 ) ) ), true );
		if ( false === $datos || '' === $datos ) {
			Psync_Logger::aviso( 'imagenes', sprintf( 'Imagen %d del producto %s: base64 no válido.', $n, $productosid ) );
			return 0;
		}
		$info = @getimagesizefromstring( $datos ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$ext  = array(
			'image/jpeg' => 'jpg',
			'image/png'  => 'png',
			'image/gif'  => 'gif',
			'image/webp' => 'webp',
		);
		if ( ! $info || ! isset( $ext[ $info['mime'] ] ) ) {
			Psync_Logger::aviso( 'imagenes', sprintf( 'Imagen %d del producto %s: formato no reconocido.', $n, $productosid ) );
			return 0;
		}

		$archivo = sanitize_file_name( sprintf( 'perseo-%s-%d-%s.%s', $productosid, $n, substr( $hash, 0, 8 ), $ext[ $info['mime'] ] ) );
		$subida  = wp_upload_bits( $archivo, null, $datos );
		if ( ! empty( $subida['error'] ) ) {
			throw new Psync_Exception( 'No se pudo guardar la imagen: ' . $subida['error'] );
		}

		$att_id = wp_insert_attachment(
			array(
				'post_mime_type' => $info['mime'],
				'post_title'     => $titulo,
				'post_content'   => '',
				'post_status'    => 'inherit',
			),
			$subida['file'],
			$post_id,
			true
		);
		if ( is_wp_error( $att_id ) ) {
			throw new Psync_Exception( 'No se pudo registrar la imagen: ' . $att_id->get_error_message() );
		}
		wp_update_attachment_metadata( $att_id, wp_generate_attachment_metadata( $att_id, $subida['file'] ) );
		update_post_meta( $att_id, self::META_HASH, $hash );
		update_post_meta( $att_id, '_wp_attachment_image_alt', $titulo );
		return (int) $att_id;
	}
}
