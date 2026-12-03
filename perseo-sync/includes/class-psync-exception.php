<?php
/**
 * Error controlado del plugin (conexión, datos de Perseo, validaciones).
 */

defined( 'ABSPATH' ) || exit;

class Psync_Exception extends Exception {
}

/**
 * Perseo no tiene existencias suficientes para facturar (p. ej. se vendió en la tienda física).
 */
class Psync_Sin_Stock_Exception extends Psync_Exception {
}
