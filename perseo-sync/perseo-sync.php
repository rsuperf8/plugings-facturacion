<?php
/**
 * Plugin Name:          Perseo Sync para WooCommerce
 * Description:          Sincroniza productos, precios, existencias, categorías, impuestos y clientes desde el sistema contable Perseo (Web o PC) hacia WooCommerce, envía los pedidos de WooCommerce a Perseo, emite las facturas y reserva el stock de pedidos web hasta facturarlos. Plugin independiente, no afiliado a Perseo Soft S.A.
 * Version:              1.4.2
 * Requires at least:    6.0
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * WC requires at least: 7.1
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          perseo-sync
 */

defined( 'ABSPATH' ) || exit;

define( 'PSYNC_VERSION', '1.4.2' );
define( 'PSYNC_FILE', __FILE__ );
define( 'PSYNC_DIR', plugin_dir_path( __FILE__ ) );
define( 'PSYNC_URL', plugin_dir_url( __FILE__ ) );

require_once PSYNC_DIR . 'includes/class-psync-plugin.php';

// Compatibilidad declarada con HPOS (tablas de pedidos) y con el checkout por bloques.
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', PSYNC_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', PSYNC_FILE, true );
		}
	}
);

register_activation_hook( __FILE__, array( 'Psync_Plugin', 'activar' ) );
register_deactivation_hook( __FILE__, array( 'Psync_Plugin', 'desactivar' ) );

add_action( 'plugins_loaded', array( 'Psync_Plugin', 'iniciar' ), 20 );
