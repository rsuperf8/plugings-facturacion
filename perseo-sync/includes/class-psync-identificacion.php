<?php
/**
 * Validación de cédula y RUC de Ecuador.
 */

defined( 'ABSPATH' ) || exit;

class Psync_Identificacion {

	const CONSUMIDOR_FINAL = '9999999999999';

	public static function normalizar( $valor ) {
		$valor = strtoupper( trim( (string) $valor ) );
		$sin   = preg_replace( '/[\s\.\-]/', '', $valor );
		return ctype_digit( $sin ) ? $sin : preg_replace( '/\s+/', '', $valor );
	}

	/** C = cédula, R = RUC, P = pasaporte/otro, F = consumidor final (mismo criterio que el plugin oficial). */
	public static function tipo( $valor ) {
		$v = self::normalizar( $valor );
		if ( self::CONSUMIDOR_FINAL === $v ) {
			return 'F';
		}
		if ( ctype_digit( $v ) && 10 === strlen( $v ) ) {
			return 'C';
		}
		if ( ctype_digit( $v ) && 13 === strlen( $v ) ) {
			return 'R';
		}
		return 'P';
	}

	/**
	 * @return true|string true si es válida; si no, el mensaje de error.
	 */
	public static function validar( $valor, $permitir_pasaporte = true, $permitir_consumidor_final = false ) {
		$v = self::normalizar( $valor );
		if ( '' === $v ) {
			return 'La cédula o RUC es obligatoria.';
		}
		if ( self::CONSUMIDOR_FINAL === $v ) {
			return $permitir_consumidor_final ? true : 'Ingresa tu cédula o RUC (no se admite consumidor final).';
		}
		if ( ctype_digit( $v ) && 10 === strlen( $v ) ) {
			return self::cedula_valida( $v ) ? true : 'La cédula ingresada no es válida.';
		}
		if ( ctype_digit( $v ) && 13 === strlen( $v ) ) {
			return self::ruc_valido( $v ) ? true : 'El RUC ingresado no es válido.';
		}
		if ( $permitir_pasaporte && preg_match( '/^[A-Z0-9]{5,20}$/', $v ) ) {
			return true;
		}
		return $permitir_pasaporte
			? 'Ingresa una cédula (10 dígitos), RUC (13 dígitos) o pasaporte válido.'
			: 'Ingresa una cédula (10 dígitos) o RUC (13 dígitos) válido.';
	}

	private static function provincia_valida( $v ) {
		$p = (int) substr( $v, 0, 2 );
		return ( $p >= 1 && $p <= 24 ) || 30 === $p; // 30 = ecuatorianos registrados en el exterior.
	}

	/** Algoritmo módulo 10 del Registro Civil. */
	public static function cedula_valida( $c ) {
		if ( ! ctype_digit( $c ) || 10 !== strlen( $c ) || ! self::provincia_valida( $c ) || (int) $c[2] >= 6 ) {
			return false;
		}
		$suma = 0;
		for ( $i = 0; $i < 9; $i++ ) {
			$n = (int) $c[ $i ] * ( 0 === $i % 2 ? 2 : 1 );
			$suma += $n > 9 ? $n - 9 : $n;
		}
		$verificador = ( 10 - $suma % 10 ) % 10;
		return (int) $c[9] === $verificador;
	}

	/**
	 * RUC: persona natural = cédula válida + establecimiento; sociedades públicas (6) y
	 * privadas (9) se validan por estructura. El dígito verificador módulo 11 de las
	 * sociedades no se exige porque el SRI emite RUC nuevos que no lo cumplen y se
	 * rechazaría a clientes reales.
	 */
	public static function ruc_valido( $r ) {
		if ( ! ctype_digit( $r ) || 13 !== strlen( $r ) || ! self::provincia_valida( $r ) ) {
			return false;
		}
		$tercero = (int) $r[2];
		if ( $tercero < 6 ) {
			return self::cedula_valida( substr( $r, 0, 10 ) ) && '000' !== substr( $r, 10, 3 );
		}
		if ( 6 === $tercero ) {
			return '0000' !== substr( $r, 9, 4 );
		}
		if ( 9 === $tercero ) {
			return '000' !== substr( $r, 10, 3 );
		}
		return false;
	}
}
