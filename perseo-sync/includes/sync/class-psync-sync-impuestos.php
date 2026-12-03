<?php
/**
 * Perseo → WooCommerce: tarifas de IVA.
 *
 * Crea una clase de impuesto por tasa (iva-0, iva-5, iva-15…) con su tasa para
 * Ecuador, usando la API de WooCommerce en vez de escribir directo en la base.
 */

defined( 'ABSPATH' ) || exit;

class Psync_Sync_Impuestos {

	private static $aseguradas = array();

	public static function ejecutar( array $args = array() ) {
		$tipos   = ( new Psync_Api() )->tipos_iva();
		$tasas   = array();
		$creadas = 0;
		foreach ( $tipos as $t ) {
			if ( ! isset( $t['valor'] ) || ! is_numeric( $t['valor'] ) ) {
				continue;
			}
			$tasa = (float) $t['valor'];
			if ( isset( $tasas[ (string) $tasa ] ) ) {
				continue;
			}
			$tasas[ (string) $tasa ] = true;
			if ( self::asegurar_clase( $tasa ) ) {
				$creadas++;
			}
		}
		return sprintf( '%d tasas de IVA en Perseo (%s); %d clases o tasas nuevas en WooCommerce.', count( $tasas ), implode( ', ', array_map( array( __CLASS__, 'formato' ), array_keys( $tasas ) ) ), $creadas );
	}

	public static function formato( $tasa ) {
		return rtrim( rtrim( number_format( (float) $tasa, 2, '.', '' ), '0' ), '.' ) . '%';
	}

	public static function slug_para( $tasa ) {
		return 'iva-' . str_replace( '.', '-', rtrim( rtrim( number_format( (float) $tasa, 2, '.', '' ), '0' ), '.' ) );
	}

	/**
	 * Garantiza que exista la clase y su tasa para Ecuador.
	 *
	 * @return bool true si tuvo que crear algo.
	 */
	public static function asegurar_clase( $tasa ) {
		$tasa = (float) $tasa;
		$slug = self::slug_para( $tasa );
		if ( isset( self::$aseguradas[ $slug ] ) ) {
			return false;
		}
		$nombre = 'IVA ' . self::formato( $tasa );
		$creada = false;

		if ( ! in_array( $slug, WC_Tax::get_tax_class_slugs(), true ) ) {
			$r = WC_Tax::create_tax_class( $nombre, $slug );
			if ( is_wp_error( $r ) && 'tax_class_exists' !== $r->get_error_code() ) {
				throw new Psync_Exception( 'No se pudo crear la clase de impuesto ' . $nombre . ': ' . $r->get_error_message() );
			}
			$creada = true;
			Psync_Logger::info( 'impuestos', 'Clase de impuesto creada: ' . $nombre );
		}

		$existe = false;
		foreach ( WC_Tax::get_rates_for_tax_class( $slug ) as $rate ) {
			if ( 'EC' === $rate->tax_rate_country && abs( (float) $rate->tax_rate - $tasa ) < 0.0001 ) {
				$existe = true;
				break;
			}
		}
		if ( ! $existe ) {
			WC_Tax::_insert_tax_rate(
				array(
					'tax_rate_country'  => 'EC',
					'tax_rate_state'    => '',
					'tax_rate'          => number_format( $tasa, 4, '.', '' ),
					'tax_rate_name'     => $nombre,
					'tax_rate_priority' => 1,
					'tax_rate_compound' => 0,
					'tax_rate_shipping' => $tasa > 0 ? 1 : 0,
					'tax_rate_order'    => 0,
					'tax_rate_class'    => $slug,
				)
			);
			$creada = true;
			Psync_Logger::info( 'impuestos', 'Tasa creada: ' . $nombre . ' (Ecuador)' );
		}

		self::$aseguradas[ $slug ] = true;
		return $creada;
	}

	/**
	 * Clase de impuesto para un producto según su % de IVA en Perseo,
	 * o null si la sincronización de impuestos está desactivada.
	 */
	public static function clase_para( $porcentaje ) {
		if ( ! Psync_Settings::activo( 'sync_impuestos' ) || ! is_numeric( $porcentaje ) ) {
			return null;
		}
		self::asegurar_clase( (float) $porcentaje );
		return self::slug_para( (float) $porcentaje );
	}
}
