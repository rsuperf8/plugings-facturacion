<?php
/**
 * Plugin Name: Aldeas Facturacion FWS
 * Description:  Integración automática con la API FWS (Softarch) para facturación electrónica desde WooCommerce.
 * Version:      2.8.0
 * Author:       Desarrollo Interno
 * Text Domain:  aldeas-fws
 */

if ( ! defined( 'ABSPATH' ) ) exit;

// Compatibilidad declarada con HPOS (almacenamiento de pedidos de alto rendimiento)
add_action( 'before_woocommerce_init', function () {
    if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
    }
} );

// ============================================================
// HELPERS GLOBALES
// ============================================================

function afws_log( $msg ) {
    wc_get_logger()->info( $msg, [ 'source' => 'afws-facturacion' ] );
}

/** Determina si un pedido es por transferencia/Deuna (vs tarjeta). */
function afws_es_transferencia( $order ) {
    $pm = $order->get_payment_method();
    return in_array( $pm, [ 'bacs', 'cheque', 'deuna', 'deuna_gateway' ], true )
        || strpos( $pm, 'transfer' ) !== false
        || strpos( $pm, 'deuna' )    !== false;
}

// ── Meta del pedido (compatible con HPOS y con almacenamiento clásico) ──

function afws_meta_vacio( $v ) {
    return $v === '' || $v === null || $v === false || $v === [];
}

/**
 * Lee un meta del pedido. Si no está en el almacenamiento del pedido (HPOS), busca en el
 * postmeta clásico (datos guardados por versiones anteriores) y lo migra automáticamente.
 */
function afws_get_meta( $order_id, $key ) {
    $o = wc_get_order( $order_id );
    $v = $o ? $o->get_meta( $key, true ) : '';
    if ( afws_meta_vacio( $v ) ) {
        $pv = get_post_meta( $order_id, $key, true );
        if ( ! afws_meta_vacio( $pv ) ) {
            if ( $o ) {
                $o->update_meta_data( $key, $pv );
                $o->save_meta_data();
            }
            return $pv;
        }
    }
    return $v;
}

function afws_set_meta( $order_id, $key, $value ) {
    $o = wc_get_order( $order_id );
    if ( $o ) {
        $o->update_meta_data( $key, $value );
        $o->save_meta_data();
    }
    update_post_meta( $order_id, $key, $value ); // mantiene ambos almacenes coherentes
}

function afws_del_meta( $order_id, $key ) {
    $o = wc_get_order( $order_id );
    if ( $o ) {
        $o->delete_meta_data( $key );
        $o->save_meta_data();
    }
    delete_post_meta( $order_id, $key ); // si no, el respaldo "resucitaría" el valor borrado
}

// ── Locks atómicos (INSERT IGNORE sobre wp_options: el nombre es único) ──

function afws_lock_tomar( $name, $intentos = 1 ) {
    global $wpdb;
    for ( $i = 0; $i < $intentos; $i++ ) {
        $ok = $wpdb->query( $wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            $name, (string) time()
        ) );
        if ( $ok ) return true;
        // Lock huérfano (proceso caído): limpiarlo si tiene más de 90 s
        $t = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
        if ( $t && ( time() - $t ) > 90 ) {
            $wpdb->delete( $wpdb->options, [ 'option_name' => $name ] );
            $ok = $wpdb->query( $wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                $name, (string) time()
            ) );
            if ( $ok ) return true;
        }
        if ( $i < $intentos - 1 ) usleep( 250000 );
    }
    return false;
}

function afws_lock_soltar( $name ) {
    global $wpdb;
    $wpdb->delete( $wpdb->options, [ 'option_name' => $name ] );
}

/** Liberar el lock de procesamiento de un pedido. */
function afws_liberar_lock( $order_id ) {
    afws_lock_soltar( 'afws_lk_order_' . (int) $order_id );
}

// ── Secuencia por serie (leída directo de la BD, nunca de caché) ──

function afws_leer_secuencia_serie( $serie, $fallback = 1 ) {
    global $wpdb;
    $v = $wpdb->get_var( $wpdb->prepare(
        "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
        'afws_secuencia_serie_' . sanitize_key( $serie )
    ) );
    $v = (int) $v;
    return $v > 0 ? $v : max( 1, (int) $fallback );
}

/** Fija la próxima secuencia de una serie y la refleja en TODAS las categorías que la usan. */
function afws_set_secuencia_serie( $serie, $nueva ) {
    update_option( 'afws_secuencia_serie_' . sanitize_key( $serie ), (int) $nueva );
    $cats = get_option( 'afws_categorias', [] );
    foreach ( $cats as $id => $cfg ) {
        if ( ( $cfg['serie'] ?? '' ) === $serie ) $cats[ $id ]['secuencia'] = (int) $nueva;
    }
    update_option( 'afws_categorias', $cats );
}

/** Máximo de números ocupados seguidos que el envío automático salta buscando uno libre. */
if ( ! defined( 'AFWS_MAX_SALTOS' ) ) define( 'AFWS_MAX_SALTOS', 10 );

/** true solo si el ERP dice que el NÚMERO DE DOCUMENTO ya existe (no otros "ya existe"). */
function afws_es_numero_ya_registrado( $mensaje ) {
    return (bool) preg_match( '/n[uú]mero\s+de\s+documento\s+ya\s+(est[aá]\s+)?registrad/iu', (string) $mensaje );
}

/** Extrae la secuencia de un número de factura "XXX-XXX-000000055" → 55 (0 si no se puede). */
function afws_secuencia_de_numero( $numero ) {
    return preg_match( '/(\d+)\s*$/', (string) $numero, $m ) ? (int) $m[1] : 0;
}

/**
 * Secuencias indicadas manualmente por el administrador en el panel del pedido
 * ("Secuencia a usar", opcional). Devuelve [ cat_id => secuencia ] solo con valores > 0.
 */
/** Categorías en las que el administrador pidió NO mover la configuración (cubrir un hueco antiguo). */
function afws_overrides_sin_actualizar_config( $order_id ) {
    if ( empty( $_POST['afws_secuencia_forzada'] ) || ! is_array( $_POST['afws_secuencia_forzada'] ) ) return [];
    if ( ! wp_verify_nonce( $_POST['afws_sec_nonce'] ?? '', 'afws_sec_forzada_' . (int) $order_id ) ) return [];
    $marcadas = array_map( 'intval', array_keys( (array) ( $_POST['afws_sec_actualizar_config'] ?? [] ) ) );
    $out = [];
    foreach ( array_keys( $_POST['afws_secuencia_forzada'] ) as $cat_id ) {
        if ( ! in_array( (int) $cat_id, $marcadas, true ) ) $out[] = (int) $cat_id;
    }
    return $out;
}

/** Valida una serie con formato XXX-XXX (ej. 008-010). Devuelve '' si no es válida. */
function afws_serie_valida( $serie ) {
    $serie = trim( (string) $serie );
    return preg_match( '/^\d{3}-\d{3}$/', $serie ) ? $serie : '';
}

/**
 * Series escritas a mano en el panel del pedido ("Serie a usar", opcional).
 * Devuelve [ cat_id => serie ] (serie '' = formato inválido, para avisar).
 */
function afws_series_desde_post( $order_id ) {
    if ( empty( $_POST['afws_serie_forzada'] ) || ! is_array( $_POST['afws_serie_forzada'] ) ) return [];
    if ( ! current_user_can( 'manage_woocommerce' ) ) return [];
    if ( ! wp_verify_nonce( $_POST['afws_sec_nonce'] ?? '', 'afws_sec_forzada_' . (int) $order_id ) ) return [];
    $out = [];
    foreach ( $_POST['afws_serie_forzada'] as $cat_id => $serie ) {
        $serie = trim( sanitize_text_field( wp_unslash( $serie ) ) );
        if ( $serie === '' ) continue;
        $out[ (int) $cat_id ] = afws_serie_valida( $serie );
    }
    return $out;
}

function afws_overrides_desde_post( $order_id ) {
    if ( empty( $_POST['afws_secuencia_forzada'] ) || ! is_array( $_POST['afws_secuencia_forzada'] ) ) return [];
    if ( ! current_user_can( 'manage_woocommerce' ) ) return [];
    if ( ! wp_verify_nonce( $_POST['afws_sec_nonce'] ?? '', 'afws_sec_forzada_' . (int) $order_id ) ) return [];
    $out = [];
    foreach ( $_POST['afws_secuencia_forzada'] as $cat_id => $sec ) {
        $sec = (int) $sec;
        if ( $sec > 0 ) $out[ (int) $cat_id ] = $sec;
    }
    return $out;
}

// ── Categoría configurada de un ítem (usa el producto padre en variaciones) ──

function afws_cat_de_item( $item, $cfg_cats ) {
    $product = $item->get_product();
    if ( ! $product || $product->get_type() === 'grouped' ) return null;
    $pid = $product->get_parent_id() ?: $product->get_id();
    $ids = wp_get_post_terms( $pid, 'product_cat', [ 'fields' => 'ids' ] );
    if ( is_wp_error( $ids ) ) return null;
    foreach ( $ids as $cid ) {
        if ( isset( $cfg_cats[ $cid ] ) ) return (int) $cid;
    }
    return null;
}

/** IDs de categorías configuradas presentes en el pedido. */
function afws_categorias_del_pedido( $order ) {
    $cfg = get_option( 'afws_categorias', [] );
    $out = [];
    foreach ( $order->get_items() as $item ) {
        $cid = afws_cat_de_item( $item, $cfg );
        if ( $cid !== null ) $out[ $cid ] = true;
    }
    return array_keys( $out );
}

/** Busca otro pedido que ya tenga registrada esa factura (detecta duplicados). */
function afws_pedido_con_factura( $numero, $excluir_id = 0 ) {
    $ids = wc_get_orders( [
        'type'       => 'shop_order',
        'status'     => 'any',
        'limit'      => 1,
        'return'     => 'ids',
        'exclude'    => [ (int) $excluir_id ],
        'meta_query' => [
            'relation' => 'OR',
            [ 'key' => '_afws_facturas',           'value' => $numero, 'compare' => 'LIKE' ],
            [ 'key' => '_afws_facturas_parciales', 'value' => $numero, 'compare' => 'LIKE' ],
        ],
    ] );
    return ! empty( $ids ) ? (int) $ids[0] : 0;
}

/**
 * Interpreta la respuesta del ERP.
 * Devuelve [ 'estado' => ok|error|conexion, 'numero' => '', 'mensaje' => '', 'duplicado' => bool ]
 */
function afws_interpretar_respuesta( $resp ) {
    if ( is_wp_error( $resp ) ) {
        return [ 'estado' => 'conexion', 'numero' => '', 'mensaje' => $resp->get_error_message(), 'duplicado' => false ];
    }
    $code = (int) wp_remote_retrieve_response_code( $resp );
    $raw  = (string) wp_remote_retrieve_body( $resp );
    $body = json_decode( $raw, true );

    $lista    = ( is_array( $body ) && isset( $body[0] ) && is_array( $body[0] ) ) ? $body : ( is_array( $body ) ? [ $body ] : [] );
    $primero  = $lista[0] ?? [];
    $err0     = isset( $primero['error'] ) ? strtoupper( trim( (string) $primero['error'] ) ) : null;

    if ( $err0 !== null && strpos( $err0, 'OK' ) === 0 ) {
        return [ 'estado' => 'ok', 'numero' => (string) ( $primero['numero'] ?? '' ), 'mensaje' => '', 'duplicado' => false ];
    }

    $errores = [];
    foreach ( $lista as $it ) {
        if ( ! is_array( $it ) || empty( $it['error'] ) ) continue;
        $pre       = ! empty( $it['codigo'] ) ? '[' . $it['codigo'] . '] ' : '';
        $errores[] = $pre . $it['error'];
    }
    $msg = ! empty( $errores )
        ? implode( ' | ', $errores )
        : 'Respuesta inesperada del ERP (HTTP ' . $code . '): ' . substr( trim( wp_strip_all_tags( $raw ) ), 0, 200 );

    $dup = (bool) preg_match( '/ya\s+(est[aá]\s+)?registrad|ya\s+existe|duplicad/i', $msg );
    return [ 'estado' => 'error', 'numero' => '', 'mensaje' => $msg, 'duplicado' => $dup ];
}

// ============================================================
// 1. MENÚ DE CONFIGURACIÓN
// ============================================================

add_action( 'admin_menu', 'afws_admin_menu' );
function afws_admin_menu() {
    add_options_page( 'Facturación FWS', 'Facturación FWS', 'manage_options', 'afws-settings', 'afws_settings_page' );
}

function afws_settings_page() {

    // Guardar configuración general
    if ( isset( $_POST['afws_save'] ) ) {
        check_admin_referer( 'afws_settings' );
        foreach ( [ 'api_usuario', 'api_password', 'tipo_cobro_transferencia', 'tipo_cobro_tarjeta', 'emisor_tarjeta' ] as $c ) {
            update_option( 'afws_' . $c, sanitize_text_field( $_POST[ 'afws_' . $c ] ?? '' ) );
        }
        echo '<div class="notice notice-success"><p><strong>Configuración guardada.</strong></p></div>';
    }

    // Guardar categoría nueva
    if ( isset( $_POST['afws_cat_save'] ) ) {
        check_admin_referer( 'afws_cat_settings' );
        $cat_id          = (int) $_POST['afws_cat_id'];
        $cats            = get_option( 'afws_categorias', [] );
        $cats[ $cat_id ] = [
            'tipo_cliente'  => sanitize_text_field( $_POST['afws_cat_tipo_cliente'] ?? 'DN' ),
            'almacen'       => sanitize_text_field( $_POST['afws_cat_almacen'] ?? '' ),
            'serie'         => sanitize_text_field( $_POST['afws_cat_serie'] ?? '' ),
            'secuencia'     => (int) $_POST['afws_cat_secuencia'],
            'observaciones' => sanitize_text_field( $_POST['afws_cat_observaciones'] ?? '' ),
        ];
        update_option( 'afws_categorias', $cats );
        echo '<div class="notice notice-success"><p><strong>Categoría guardada.</strong></p></div>';
    }

    // Eliminar categoría
    if ( isset( $_GET['afws_del_cat'] ) && check_admin_referer( 'afws_del_cat' ) ) {
        $cat_id = (int) $_GET['afws_del_cat'];
        $cats   = get_option( 'afws_categorias', [] );
        unset( $cats[ $cat_id ] );
        update_option( 'afws_categorias', $cats );
        echo '<div class="notice notice-success"><p>Categoría eliminada.</p></div>';
    }

    // Actualizar secuencias por serie (antes de leer los valores que se muestran)
    if ( isset( $_POST['afws_sec_serie_save'] ) ) {
        check_admin_referer( 'afws_sec_serie' );
        $orig     = (array) ( $_POST['afws_sec_serie_orig'] ?? [] );
        $cambios  = [];
        $avisos   = [];
        foreach ( (array) ( $_POST['afws_sec_serie_val'] ?? [] ) as $serie_raw => $val ) {
            $serie = sanitize_text_field( wp_unslash( $serie_raw ) );
            $val   = (int) $val;
            $antes = (int) ( $orig[ $serie_raw ] ?? 0 );
            if ( $val <= 0 || $val === $antes ) continue; // no se tocó: no se sobrescribe
            $actual = afws_leer_secuencia_serie( $serie );
            if ( $antes && $actual !== $antes ) {
                $avisos[] = "Serie {$serie}: mientras la página estaba abierta la secuencia cambió de {$antes} a {$actual} (se emitieron facturas). Se guardó {$val} igualmente porque usted la modificó.";
            }
            afws_set_secuencia_serie( $serie, $val );
            afws_log( "Configuración: secuencia de la serie {$serie} cambiada manualmente de {$actual} a {$val}." );
            $cambios[] = "{$serie} → {$val}";
        }
        echo '<div class="notice notice-success"><p><strong>' . ( $cambios ? 'Secuencias actualizadas: ' . esc_html( implode( ', ', $cambios ) ) : 'No se cambió ninguna secuencia.' ) . '</strong></p></div>';
        foreach ( $avisos as $a ) echo '<div class="notice notice-warning"><p>' . esc_html( $a ) . '</p></div>';
    }

    // Marcar pedidos antiguos como facturados
    if ( isset( $_POST['afws_limpiar'] ) ) {
        check_admin_referer( 'afws_limpiar' );
        $fecha = sanitize_text_field( $_POST['afws_fecha_corte'] ?? '' );
        $count = afws_marcar_anteriores( $fecha );
        echo '<div class="notice notice-success"><p><strong>' . $count . ' pedidos marcados como facturados.</strong></p></div>';
    }

    $defaults = [
        'api_usuario'              => '',
        'api_password'             => '',
        'tipo_cobro_transferencia' => '',
        'tipo_cobro_tarjeta'       => '',
        'emisor_tarjeta'           => '',
    ];
    $v    = [];
    foreach ( $defaults as $k => $d ) {
        $v[ $k ] = get_option( 'afws_' . $k, $d );
    }
    $cats                = get_option( 'afws_categorias', [] );
    $all_cats            = get_terms( [ 'taxonomy' => 'product_cat', 'hide_empty' => false ] );
    ?>
    <div class="wrap">
        <h1>Facturación FWS – Configuración</h1>

        <form method="post">
            <?php wp_nonce_field( 'afws_settings' ); ?>
            <h2>Credenciales API</h2>
            <table class="form-table">
                <tr><th>Usuario API</th><td><input class="regular-text" name="afws_api_usuario" value="<?= esc_attr( $v['api_usuario'] ) ?>"></td></tr>
                <tr><th>Contraseña API</th><td><input class="regular-text" type="password" name="afws_api_password" value="<?= esc_attr( $v['api_password'] ) ?>"></td></tr>
            </table>

            <h2>Métodos de pago</h2>
            <table class="form-table">
                <tr>
                    <th>Tipo cobro – Transferencia / Deuna</th>
                    <td>
                        <input class="regular-text" name="afws_tipo_cobro_transferencia" value="<?= esc_attr( $v['tipo_cobro_transferencia'] ) ?>" placeholder="ej: TBA">
                        <p class="description">Se usa para pedidos pagados por transferencia bancaria, Deuna o cheque.</p>
                    </td>
                </tr>
                <tr>
                    <th>Tipo cobro – Tarjeta</th>
                    <td>
                        <input class="regular-text" name="afws_tipo_cobro_tarjeta" value="<?= esc_attr( $v['tipo_cobro_tarjeta'] ) ?>" placeholder="ej: TC">
                        <p class="description">Se usa para pedidos pagados con tarjeta (DataFast, etc.).</p>
                    </td>
                </tr>
                <tr>
                    <th>Emisor tarjeta</th>
                    <td><input class="regular-text" name="afws_emisor_tarjeta" value="<?= esc_attr( $v['emisor_tarjeta'] ) ?>" placeholder="ej: DATAFAST"></td>
                </tr>
            </table>
            <?php submit_button( 'Guardar configuración', 'primary', 'afws_save' ); ?>
        </form>

        <hr>
        <h2>Prueba de conexión</h2>
        <form method="post">
            <?php wp_nonce_field( 'afws_test' );
            if ( isset( $_POST['afws_test'] ) ) {
                check_admin_referer( 'afws_test' );
                delete_transient( 'afws_token' );
                $token = afws_get_token();
                echo $token
                    ? '<div class="notice notice-success"><p>Conexión exitosa. Token obtenido correctamente.</p></div>'
                    : '<div class="notice notice-error"><p>Error de conexión. Revise usuario y contraseña.</p></div>';
            } ?>
            <input type="submit" name="afws_test" class="button button-secondary" value="Probar conexión">
        </form>

        <hr>
        <h2>Categorías de facturación</h2>
        <p>Cada categoría de WooCommerce puede tener su propia serie, almacén y secuencia. Solo se facturan los productos de categorías configuradas aquí.</p>

        <?php if ( ! empty( $cats ) ) : ?>
        <table class="widefat" style="margin-bottom:20px;">
            <thead>
                <tr>
                    <th>Categoría</th>
                    <th>Tipo cliente</th>
                    <th>Almacén</th>
                    <th>Serie</th>
                    <th>Próxima secuencia</th>
                    <th>Observaciones</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ( $cats as $cat_id => $cfg ) :
                $term     = get_term( $cat_id, 'product_cat' );
                $cat_name = $term && ! is_wp_error( $term ) ? $term->name : 'Categoría #' . $cat_id;
                $del_url  = wp_nonce_url( admin_url( 'options-general.php?page=afws-settings&afws_del_cat=' . $cat_id ), 'afws_del_cat' );
                $obs      = $cfg['observaciones'] ?? '';
            ?>
                <tr>
                    <td><strong><?= esc_html( $cat_name ) ?></strong></td>
                    <td><?= esc_html( $cfg['tipo_cliente'] ) ?></td>
                    <td><?= esc_html( $cfg['almacen'] ) ?></td>
                    <td><?= esc_html( $cfg['serie'] ) ?></td>
                    <td><?= (int) afws_leer_secuencia_serie( $cfg['serie'], $cfg['secuencia'] ?? 1 ) ?></td>
                    <td><small><?= esc_html( substr( $obs, 0, 40 ) ) ?><?= strlen( $obs ) > 40 ? '...' : '' ?></small></td>
                    <td><a href="<?= esc_url( $del_url ) ?>" onclick="return confirm('¿Eliminar esta categoría?')" class="button button-small">Eliminar</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php else : ?>
        <p><em>No hay categorías configuradas aún.</em></p>
        <?php endif; ?>

        <h3>Agregar / editar categoría</h3>
        <form method="post">
            <?php wp_nonce_field( 'afws_cat_settings' ); ?>
            <table class="form-table">
                <tr>
                    <th>Categoría WooCommerce</th>
                    <td>
                        <select name="afws_cat_id" required>
                            <option value="">Seleccione...</option>
                            <?php foreach ( $all_cats as $cat ) :
                                $ya_conf = isset( $cats[ $cat->term_id ] ) ? ' (ya configurada)' : '';
                            ?>
                            <option value="<?= esc_attr( $cat->term_id ) ?>"><?= esc_html( $cat->name . $ya_conf ) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th>Tipo de cliente</th>
                    <td><input class="small-text" name="afws_cat_tipo_cliente" value="DN" placeholder="ej: DN">
                    <p class="description">Código en el ERP (ej: DN para Donantes Facturados)</p></td>
                </tr>
                <tr>
                    <th>Almacén</th>
                    <td><input class="small-text" name="afws_cat_almacen" placeholder="ej: A4" required></td>
                </tr>
                <tr>
                    <th>Serie</th>
                    <td><input class="regular-text" name="afws_cat_serie" placeholder="ej: 008-002" required>
                    <p class="description">Formato XXX-XXX</p></td>
                </tr>
                <tr>
                    <th>Próxima secuencia</th>
                    <td><input class="small-text" name="afws_cat_secuencia" type="number" value="1" required>
                    <p class="description">Se incrementa automáticamente. Si la serie ya existe se usa su secuencia actual: para cambiarla use "Secuencias actuales por serie" más abajo.</p></td>
                </tr>
                <tr>
                    <th>Observaciones fijas</th>
                    <td><textarea class="large-text" name="afws_cat_observaciones" rows="2" placeholder="ej: REC;CCR-COR02;NA;69;..."></textarea></td>
                </tr>
            </table>
            <?php submit_button( 'Guardar categoría', 'primary', 'afws_cat_save' ); ?>
        </form>

        <hr>
        <h2>Secuencias actuales por serie</h2>
        <p>Cuando dos categorías comparten la misma serie, la secuencia es compartida y avanza en orden estricto.</p>
        <?php
        $series_unicas = [];
        foreach ( $cats as $cat_id => $cfg ) {
            $serie = $cfg['serie'];
            if ( ! isset( $series_unicas[ $serie ] ) ) {
                $series_unicas[ $serie ] = afws_leer_secuencia_serie( $serie, $cfg['secuencia'] ?? 1 );
            }
        }
        if ( ! empty( $series_unicas ) ) :
        ?>
        <form method="post">
            <?php wp_nonce_field( 'afws_sec_serie' ); ?>
            <table class="widefat" style="max-width:500px;margin-bottom:10px;">
                <thead><tr><th>Serie</th><th>Próxima secuencia</th><th>Categorías que la usan</th></tr></thead>
                <tbody>
                <?php foreach ( $series_unicas as $serie => $sec ) :
                    $cats_de_esta_serie = array_filter( $cats, fn( $c ) => $c['serie'] === $serie );
                    $nombres = array_map( function ( $cat_id ) {
                        $t = get_term( $cat_id, 'product_cat' );
                        return $t && ! is_wp_error( $t ) ? $t->name : 'Cat #' . $cat_id;
                    }, array_keys( $cats_de_esta_serie ) );
                ?>
                <tr>
                    <td><strong><?= esc_html( $serie ) ?></strong></td>
                    <td><input type="number" name="afws_sec_serie_val[<?= esc_attr( $serie ) ?>]" value="<?= esc_attr( $sec ) ?>" style="width:100px;">
                        <input type="hidden" name="afws_sec_serie_orig[<?= esc_attr( $serie ) ?>]" value="<?= esc_attr( $sec ) ?>">
                        <?php $ult = get_option( 'afws_ultima_emitida_' . sanitize_key( $serie ), '' ); if ( $ult ) : ?><br><small>Última emitida desde la web: <?= esc_html( $ult ) ?></small><?php endif; ?></td>
                    <td><small><?= esc_html( implode( ', ', $nombres ) ) ?></small></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php submit_button( 'Actualizar secuencias', 'secondary', 'afws_sec_serie_save', false ); ?>
        </form>
        <?php endif; ?>

        <hr>
        <h2 id="limpiar">Limpiar aviso de pedidos pendientes</h2>
        <p>Si tenías pedidos facturados con una versión anterior del plugin, márcalos como facturados para limpiar el aviso.</p>
        <form method="post">
            <?php wp_nonce_field( 'afws_limpiar' ); ?>
            <table class="form-table">
                <tr>
                    <th>Marcar como facturados todos los pedidos anteriores a</th>
                    <td><input type="date" name="afws_fecha_corte" value="" required>
                    <p class="description"><strong>⚠ Cuidado:</strong> los pedidos se marcarán como facturados SIN enviar nada al ERP, incluidos los que tienen error. Úselo solo para pedidos facturados con versiones antiguas.</p></td>
                </tr>
            </table>
            <?php submit_button( 'Marcar pedidos anteriores como facturados', 'secondary', 'afws_limpiar', true, [ 'onclick' => "return confirm('Se marcarán como FACTURADOS sin enviar nada al ERP (incluidos los pedidos con error). ¿Continuar?')" ] ); ?>
        </form>
    </div>
    <?php
}

// Marcar pedidos anteriores a una fecha como facturados
function afws_marcar_anteriores( $fecha_corte ) {
    $pedidos = wc_get_orders( [
        'status'       => [ 'processing', 'completed' ],
        'date_before'  => $fecha_corte . ' 23:59:59',
        'meta_key'     => '_afws_facturado',
        'meta_compare' => 'NOT EXISTS',
        'limit'        => -1,
        'return'       => 'ids',
        'type'         => 'shop_order',
    ] );
    foreach ( $pedidos as $id ) {
        afws_set_meta( $id, '_afws_facturado', true );
        afws_set_meta( $id, '_afws_fecha_factura', $fecha_corte );
        afws_set_meta( $id, '_afws_marcado_sin_envio', current_time( 'Y-m-d H:i' ) );
        afws_del_meta( $id, '_afws_pendiente_emision' );
    }
    return count( $pedidos );
}

// ============================================================
// 2. PANEL DE ADMIN EN CADA PEDIDO
// ============================================================

add_action( 'woocommerce_admin_order_data_after_billing_address', 'afws_display_fields_in_admin' );
function afws_display_fields_in_admin( $order ) {
    $oid               = $order->get_id();
    $tipo              = $order->get_meta( '_billing_tipo_id',            true );
    $num               = $order->get_meta( '_billing_numero_id',          true );
    $ruc               = $order->get_meta( '_billing_ruc',                true );
    $responsable       = $order->get_meta( '_billing_cedula_responsable', true );
    $facturas          = afws_get_meta( $oid, '_afws_facturas' );
    $facturas_parc     = afws_get_meta( $oid, '_afws_facturas_parciales' );
    $facturado         = afws_get_meta( $oid, '_afws_facturado' );
    $ultimo_error      = afws_get_meta( $oid, '_afws_ultimo_error' );
    $cats_config       = get_option( 'afws_categorias', [] );

    $etiquetas = [ 'C' => 'Cédula', 'R' => 'RUC', 'P' => 'Pasaporte' ];
    echo '<p><strong>Tipo de ID:</strong> ' . esc_html( $etiquetas[ $tipo ] ?? '–' ) . '</p>';
    if ( $tipo === 'R' ) {
        echo '<p><strong>RUC:</strong> ' . esc_html( $ruc ) . '</p>';
        echo '<p><strong>Cédula representante:</strong> ' . esc_html( $responsable ) . '</p>';
    } else {
        echo '<p><strong>Identificación:</strong> ' . esc_html( $num ) . '</p>';
    }

    $caja_error = function () use ( $ultimo_error ) {
        if ( empty( $ultimo_error ) ) return;
        echo '<div style="background:#fff;border:1px solid #e74c3c;padding:6px 8px;margin:6px 0;font-size:12px;color:#721c24;">';
        echo '<strong>Último error del ERP:</strong><br>' . nl2br( esc_html( $ultimo_error ) );
        echo '</div>';
    };

    // A: completamente facturado
    if ( ! empty( $facturas ) && $facturado ) {
        echo '<div style="background:#eaffea;padding:8px 10px;border-left:4px solid #2ecc71;margin:8px 0;">';
        echo '<strong>✔ Facturas FWS emitidas:</strong><br>';
        foreach ( $facturas as $f ) {
            echo '• <strong>' . esc_html( $f['numero'] ) . '</strong>';
            if ( ! empty( $f['categoria'] ) ) echo ' – ' . esc_html( $f['categoria'] );
            if ( ! empty( $f['fecha'] ) )     echo ' – ' . esc_html( $f['fecha'] );
            if ( ! empty( $f['origen'] ) && $f['origen'] === 'manual' ) echo ' (registrada manualmente desde ERP)';
            echo '<br>';
        }
        echo '</div>';
        afws_render_secuencia_forzada( $oid, $order, $cats_config, [], true );

    // B: parcial
    } elseif ( ! empty( $facturas_parc ) && ! $facturado ) {
        echo '<div style="background:#fff3f3;padding:8px 10px;border-left:4px solid #e74c3c;margin:8px 0;">';
        echo '<strong>✖ Factura NO emitida completa — solo se facturaron algunas categorías (las otras fallaron):</strong><br>';
        foreach ( $facturas_parc as $f ) {
            echo '• <strong>' . esc_html( $f['numero'] ) . '</strong>';
            if ( ! empty( $f['categoria'] ) ) echo ' – ' . esc_html( $f['categoria'] ) . ' ✔';
            echo '<br>';
        }
        echo '<em style="font-size:11px;color:#856404;">Use "Emitir / Reintentar Factura FWS" en Acciones del pedido: solo se reenviarán las categorías que faltan.</em>';
        echo '</div>';
        $caja_error();
        afws_render_secuencia_forzada( $oid, $order, $cats_config, $facturas_parc );
        afws_render_marcar_erp( $oid, $order, $cats_config, $facturas_parc );

    // D: legado
    } elseif ( $facturado ) {
        $secuencia    = afws_get_meta( $oid, '_afws_secuencia' );
        $fecha_fac    = afws_get_meta( $oid, '_afws_fecha_factura' );
        $serie_legacy = ! empty( $cats_config ) ? reset( $cats_config )['serie'] : '000-000';
        $numero       = $serie_legacy . '-' . str_pad( $secuencia, 9, '0', STR_PAD_LEFT );
        $sin_envio    = afws_get_meta( $oid, '_afws_marcado_sin_envio' );
        if ( $sin_envio || ! $secuencia ) {
            echo '<div style="background:#fff8e5;padding:8px 10px;border-left:4px solid #e0a800;margin:8px 0;">';
            echo '<strong>⚠ Marcado como facturado SIN factura registrada</strong><br>';
            echo '<span style="font-size:12px;">Se marcó con "Marcar pedidos anteriores como facturados"' . ( $sin_envio ? ' el ' . esc_html( $sin_envio ) : ' o con una versión antigua' ) . '. No se envió nada al ERP desde aquí. Si la factura no existe en el ERP, use "Reemitir Factura FWS" (puede indicar la secuencia abajo) o "Quitar registro de factura FWS".</span>';
            echo '</div>';
            afws_render_secuencia_forzada( $oid, $order, $cats_config, [], true );
            return;
        }
        echo '<div style="background:#eaffea;padding:8px 10px;border-left:4px solid #2ecc71;margin:8px 0;">';
        echo '<strong>✔ Factura FWS emitida</strong><br>';
        if ( $secuencia ) echo 'Número: <strong>' . esc_html( $numero ) . '</strong><br>';
        echo 'Fecha: ' . esc_html( $fecha_fac );
        echo '</div>';

    // E: pendiente
    } else {
        echo '<div style="background:#fff3f3;padding:8px 10px;border-left:4px solid #e74c3c;margin:8px 0;">';
        echo '<strong>✖ Factura FWS: NO emitida (hubo un error o no se envió)</strong><br>';
        echo '<span style="font-size:12px;color:#721c24;">Use "Emitir / Reintentar Factura FWS" en Acciones del pedido (el pedido debe estar En proceso o Completado).</span>';
        echo '</div>';
        $caja_error();
        afws_render_secuencia_forzada( $oid, $order, $cats_config );
        afws_render_marcar_erp( $oid, $order, $cats_config );
    }
}

/**
 * Bloque "Enviar factura al ERP ahora" con el campo opcional "Secuencia a usar" por categoría.
 * El botón envía en el momento (no hace falta elegir nada en Acciones del pedido) y luego
 * muestra arriba la respuesta exacta del ERP.
 * $ya_facturado = true: el pedido figura como facturado → el botón VUELVE a emitir (pide confirmación).
 */
function afws_render_secuencia_forzada( $oid, $order, $cats_config, $ya_facturadas = [], $ya_facturado = false ) {
    $ok_ids = array_map( 'intval', array_column( $ya_facturadas, 'cat_id' ) );
    $faltan = array_values( array_diff( afws_categorias_del_pedido( $order ), $ok_ids ) );
    if ( empty( $faltan ) ) return;

    $color = $ya_facturado ? '#e0a800' : '#2271b1';
    $fondo = $ya_facturado ? '#fffde7' : '#f0f6fc';
    echo '<div style="margin-top:8px;padding:10px;border:1px solid ' . $color . ';background:' . $fondo . ';">';
    if ( $ya_facturado ) {
        echo '<p style="margin:0 0 8px;font-size:12px;"><strong>¿La factura NO existe en el ERP? Volver a emitir</strong><br>Escriba la secuencia que corresponde (ej. 55) o déjelo vacío para usar la próxima de la configuración, y pulse <strong>"Volver a emitir factura en el ERP"</strong>. La factura registrada aquí pasa al historial de anuladas.<br><span style="color:#a00;">⚠ Hágalo solo si en el ERP NO existe ninguna factura de este pedido, o se duplicará.</span></p>';
    } else {
        echo '<p style="margin:0 0 8px;font-size:12px;"><strong>Enviar factura al ERP</strong><br>Escriba la secuencia que corresponde (opcional; vacío = próxima de la configuración) y pulse <strong>"Enviar factura al ERP ahora"</strong>. Al usar un número, la configuración pasa a ese número + 1 para que las siguientes facturas automáticas sigan desde ahí.</p>';
    }
    wp_nonce_field( 'afws_sec_forzada_' . $oid, 'afws_sec_nonce' );
    foreach ( $faltan as $cat_id ) {
        $cfg = $cats_config[ $cat_id ] ?? null;
        if ( ! $cfg ) continue;
        $term     = get_term( $cat_id, 'product_cat' );
        $cat_name = $term && ! is_wp_error( $term ) ? $term->name : 'Cat #' . $cat_id;
        $prox     = afws_leer_secuencia_serie( $cfg['serie'], $cfg['secuencia'] ?? 1 );
        echo '<div style="margin-bottom:6px;">';
        echo '<label style="font-size:12px;display:block;margin-bottom:3px;"><strong>' . esc_html( $cat_name ) . '</strong> – Serie ' . esc_html( $cfg['serie'] ) . ' – próxima en configuración: <strong>' . (int) $prox . '</strong></label>';
        echo '<input type="number" min="1" name="afws_secuencia_forzada[' . esc_attr( $cat_id ) . ']" placeholder="' . esc_attr( $prox ) . '" style="width:100%;">';
        echo '<input type="text" name="afws_serie_forzada[' . esc_attr( $cat_id ) . ']" placeholder="Serie a usar (opcional, ej. ' . esc_attr( $cfg['serie'] ) . ')" pattern="\d{3}-\d{3}" title="Formato XXX-XXX, ej. 008-010" style="width:100%;margin-top:4px;">';
        echo '<span style="font-size:11px;color:#666;display:block;">Serie vacía = ' . esc_html( $cfg['serie'] ) . '. Si escribe otra serie, la secuencia es obligatoria y NO se modifica ninguna secuencia de configuración.</span>';
        echo '<label style="font-size:11px;display:block;margin-top:3px;"><input type="checkbox" name="afws_sec_actualizar_config[' . esc_attr( $cat_id ) . ']" value="1" checked> Actualizar la configuración a número + 1 (desmarque solo si está cubriendo un número antiguo que faltó)</label>';
        echo '</div>';
    }
    echo '<input type="hidden" name="afws_order_id_envio" value="' . (int) $oid . '">';
    if ( $ya_facturado ) {
        echo '<button type="submit" name="afws_enviar_ahora" value="reemitir" class="button button-primary" onclick="return confirm(\'Se VOLVERÁ a enviar la factura de este pedido al ERP. Confirme que en el ERP NO existe ninguna factura de este pedido. ¿Continuar?\');">Volver a emitir factura en el ERP</button>';
    } else {
        echo '<button type="submit" name="afws_enviar_ahora" value="emitir" class="button button-primary">Enviar factura al ERP ahora</button>';
    }
    echo '<p style="margin:6px 0 0;font-size:11px;color:#666;">Solo se envía la factura; otros cambios sin guardar del pedido no se guardan con este botón.</p>';
    echo '</div>';
}

/**
 * Bloque "¿Ya se emitió desde el ERP? Registrar aquí".
 * Solo lista las categorías que tiene ESTE pedido y que aún no tienen factura.
 * (Sin <form> propio: el panel ya vive dentro del formulario del pedido.)
 */
function afws_render_marcar_erp( $oid, $order, $cats_config, $ya_facturadas = [] ) {
    $ok_ids   = array_map( 'intval', array_column( $ya_facturadas, 'cat_id' ) );
    $del_ped  = afws_categorias_del_pedido( $order );
    $faltan   = array_values( array_diff( $del_ped, $ok_ids ) );
    if ( empty( $faltan ) ) return;

    echo '<div style="margin-top:8px;">';
    echo '<button type="button" onclick="var el=document.getElementById(\'afws-erp-' . (int) $oid . '\');el.style.display=\'block\';this.style.display=\'none\';" class="button button-small" style="font-size:11px;color:#555;">📋 ¿Ya se emitió desde el ERP? Registrar aquí</button>';
    echo '</div>';

    echo '<div id="afws-erp-' . (int) $oid . '" style="display:none;margin-top:8px;padding:10px;border:1px solid #e0a800;background:#fffde7;">';
    echo '<p style="margin:0 0 8px;font-size:12px;color:#856404;"><strong>⚠️ Solo si la factura ya existe en el ERP y no quedó registrada aquí.</strong><br>Ingrese el número de secuencia que le asignó el ERP a cada categoría. Luego pulse el botón y se guardará el pedido.</p>';
    wp_nonce_field( 'afws_marcar_' . $oid, 'afws_nonce' );
    echo '<input type="hidden" name="afws_order_id" value="' . esc_attr( $oid ) . '">';

    foreach ( $faltan as $cat_id ) {
        $cfg      = $cats_config[ $cat_id ] ?? null;
        if ( ! $cfg ) continue;
        $term     = get_term( $cat_id, 'product_cat' );
        $cat_name = $term && ! is_wp_error( $term ) ? $term->name : 'Cat #' . $cat_id;
        echo '<div style="margin-bottom:8px;">';
        echo '<label style="font-size:12px;display:block;margin-bottom:3px;"><strong>' . esc_html( $cat_name ) . '</strong> – Serie: ' . esc_html( $cfg['serie'] ) . '</label>';
        echo '<input type="number" min="1" name="afws_secuencia_manual[' . esc_attr( $cat_id ) . ']" placeholder="Secuencia en el ERP (vacío = no aplica)" style="width:100%;">';
        echo '<input type="text" name="afws_serie_manual[' . esc_attr( $cat_id ) . ']" value="' . esc_attr( $cfg['serie'] ) . '" pattern="\d{3}-\d{3}" title="Formato XXX-XXX, ej. 008-010" style="width:100%;margin-top:4px;">';
        echo '<span style="font-size:11px;color:#666;">Serie (cámbiela solo si la factura del ERP tiene otra serie; en ese caso no se modifica ninguna secuencia).</span>';
        echo '</div>';
    }
    echo '<input type="submit" name="afws_marcar_facturada" value="Registrar como emitida en ERP" class="button button-primary button-small">';
    echo '</div>';
}

// Botón "Enviar factura al ERP ahora" / "Volver a emitir" (corre en admin_init, antes del guardado del pedido)
add_action( 'admin_init', 'afws_procesar_enviar_ahora' );
function afws_procesar_enviar_ahora() {
    if ( empty( $_POST['afws_enviar_ahora'] ) ) return;
    if ( ! current_user_can( 'manage_woocommerce' ) ) return;
    $oid = (int) ( $_POST['afws_order_id_envio'] ?? 0 );
    if ( ! $oid || ! wp_verify_nonce( $_POST['afws_sec_nonce'] ?? '', 'afws_sec_forzada_' . $oid ) ) return;
    $order = wc_get_order( $oid );
    if ( ! $order ) return;

    $volver = function ( $tipo, $msg ) use ( $order ) {
        set_transient( 'afws_aviso_' . get_current_user_id(), [ 'tipo' => $tipo, 'msg' => $msg ], 120 );
        wp_safe_redirect( $order->get_edit_order_url() );
        exit;
    };

    if ( ! in_array( $order->get_status(), [ 'processing', 'completed' ], true ) ) {
        $volver( 'error', 'No se envió: el pedido está en estado "' . wc_get_order_status_name( $order->get_status() ) . '". Páselo a En proceso o Completado primero.' );
    }

    $antes = array_column( (array) ( afws_get_meta( $oid, '_afws_facturas' ) ?: [] ), 'numero' );

    if ( $_POST['afws_enviar_ahora'] === 'reemitir' && afws_get_meta( $oid, '_afws_facturado' ) ) {
        // Igual que "Reemitir": la factura registrada pasa al historial y se envía de nuevo
        $prev = (array) ( afws_get_meta( $oid, '_afws_facturas' ) ?: [] );
        $hist = (array) ( afws_get_meta( $oid, '_afws_facturas_anuladas' ) ?: [] );
        afws_set_meta( $oid, '_afws_facturas_anuladas', array_merge( $hist, $prev ) );
        afws_del_meta( $oid, '_afws_facturado' );
        afws_del_meta( $oid, '_afws_facturas' );
        afws_del_meta( $oid, '_afws_facturas_parciales' );
        afws_del_meta( $oid, '_afws_marcado_sin_envio' );
        $order->add_order_note( 'FWS: "Volver a emitir" solicitado. Factura anterior pasada a historial: ' . ( $antes ? implode( ', ', $antes ) : 's/n' ) . '.' );
    } else {
        $order->add_order_note( 'FWS: "Enviar factura al ERP ahora" solicitado.' );
    }

    afws_del_meta( $oid, '_afws_ultima_respuesta' );
    afws_enviar_facturas( $oid, true );

    $resp  = (string) afws_get_meta( $oid, '_afws_ultima_respuesta' );
    $err   = (string) afws_get_meta( $oid, '_afws_ultimo_error' );
    $nums  = array_column( (array) ( afws_get_meta( $oid, '_afws_facturas' ) ?: afws_get_meta( $oid, '_afws_facturas_parciales' ) ?: [] ), 'numero' );
    if ( $resp === '' ) {
        $volver( 'error', 'NO se envió nada al ERP. ' . ( $err ?: 'Revise las notas del pedido para ver el motivo.' ) );
    }
    if ( afws_get_meta( $oid, '_afws_facturado' ) ) {
        $volver( 'ok', 'El ERP CONFIRMÓ la factura: ' . implode( ', ', $nums ) . ". Verifíquela en el ERP.\n\n" . $resp );
    }
    $volver( 'error', "El ERP NO confirmó la factura.\n" . ( $err ? $err . "\n\n" : '' ) . $resp );
}

add_action( 'admin_notices', 'afws_mostrar_aviso_envio' );
function afws_mostrar_aviso_envio() {
    $k = 'afws_aviso_' . get_current_user_id();
    $a = get_transient( $k );
    if ( ! $a ) return;
    delete_transient( $k );
    $cls = $a['tipo'] === 'ok' ? 'notice-success' : 'notice-error';
    echo '<div class="notice ' . $cls . '"><p><strong>Facturación FWS:</strong><br>' . nl2br( esc_html( $a['msg'] ) ) . '</p></div>';
}

// Procesar registro manual (corre en admin_init, antes del guardado del pedido)
add_action( 'admin_init', 'afws_procesar_marcar_facturada' );
function afws_procesar_marcar_facturada() {
    if ( ! isset( $_POST['afws_marcar_facturada'] ) ) return;
    if ( ! current_user_can( 'manage_woocommerce' ) ) return;
    $order_id = (int) ( $_POST['afws_order_id'] ?? 0 );
    if ( ! $order_id ) return;
    if ( ! wp_verify_nonce( $_POST['afws_nonce'] ?? '', 'afws_marcar_' . $order_id ) ) return;

    $order = wc_get_order( $order_id );
    if ( ! $order ) return;

    $fecha_factura = current_time( 'Y-m-d' );
    $secuencias    = (array) ( $_POST['afws_secuencia_manual'] ?? [] );
    $series        = (array) ( $_POST['afws_serie_manual']     ?? [] );
    $cats_config   = get_option( 'afws_categorias', [] );

    $facturas = array_merge(
        (array) ( afws_get_meta( $order_id, '_afws_facturas' )           ?: [] ),
        (array) ( afws_get_meta( $order_id, '_afws_facturas_parciales' ) ?: [] )
    );
    $ya_ok = array_map( 'intval', array_column( $facturas, 'cat_id' ) );
    $nuevas = 0;

    foreach ( $secuencias as $cat_id => $secuencia ) {
        $cat_id    = (int) $cat_id;
        $secuencia = (int) $secuencia;
        if ( ! $secuencia || ! isset( $cats_config[ $cat_id ] ) ) continue;
        if ( in_array( $cat_id, $ya_ok, true ) ) continue;

        // Serie: la configurada, salvo que se escriba otra válida (en ese caso no se toca ninguna secuencia)
        $serie        = $cats_config[ $cat_id ]['serie'];
        $serie_form   = afws_serie_valida( sanitize_text_field( wp_unslash( $series[ $cat_id ] ?? '' ) ) );
        $serie_manual = $serie_form !== '' && $serie_form !== $serie;
        if ( $serie_manual ) $serie = $serie_form;
        $num      = $serie . '-' . str_pad( $secuencia, 9, '0', STR_PAD_LEFT );
        $term     = get_term( $cat_id, 'product_cat' );
        $cat_name = $term && ! is_wp_error( $term ) ? $term->name : 'Cat #' . $cat_id;

        // Anti-duplicado: ese número no puede estar ya asignado a otro pedido
        $otro = afws_pedido_con_factura( $num, $order_id );
        if ( $otro ) {
            $order->add_order_note( "FWS [{$cat_name}] ✖ No se registró {$num}: esa factura ya está asociada al pedido #{$otro}. Verifique el número en el ERP." );
            continue;
        }

        $facturas[] = [
            'numero'    => $num,
            'categoria' => $cat_name,
            'cat_id'    => $cat_id,
            'serie'     => $serie,
            'secuencia' => $secuencia,
            'fecha'     => $fecha_factura,
            'origen'    => 'manual',
        ];
        $ya_ok[] = $cat_id;
        $nuevas++;
        $order->add_order_note( "FWS [{$cat_name}] ✔ Factura registrada manualmente desde el ERP: {$num}" );

        // Si el ERP ya usó esa secuencia, el contador debe pasar a la siguiente (no con serie manual)
        if ( ! $serie_manual ) {
            $actual = afws_leer_secuencia_serie( $serie, $cats_config[ $cat_id ]['secuencia'] ?? 1 );
            if ( $secuencia >= $actual ) afws_set_secuencia_serie( $serie, $secuencia + 1 );
        }
    }

    if ( $nuevas === 0 ) return;

    $faltan = array_diff( afws_categorias_del_pedido( $order ), $ya_ok );
    afws_set_meta( $order_id, '_afws_fecha_factura', $fecha_factura );
    afws_del_meta( $order_id, '_afws_pendiente_emision' );

    if ( empty( $faltan ) ) {
        afws_set_meta( $order_id, '_afws_facturado', true );
        afws_set_meta( $order_id, '_afws_facturas',  $facturas );
        afws_del_meta( $order_id, '_afws_facturas_parciales' );
        afws_del_meta( $order_id, '_afws_ultimo_error' );
    } else {
        // Quedan categorías sin factura: el pedido sigue como PARCIAL
        afws_set_meta( $order_id, '_afws_facturas_parciales', $facturas );
        afws_del_meta( $order_id, '_afws_facturas' );
        afws_del_meta( $order_id, '_afws_facturado' );
        $order->add_order_note( 'FWS: Registro manual parcial. Aún faltan categorías por facturar en este pedido.' );
    }
}

// ============================================================
// 3. COLUMNA EN LISTA DE PEDIDOS
// ============================================================

add_filter( 'manage_woocommerce_page_wc-orders_columns', 'afws_columna_estado' );
add_filter( 'manage_edit-shop_order_columns',            'afws_columna_estado' );
function afws_columna_estado( $columns ) {
    $new = [];
    foreach ( $columns as $key => $label ) {
        $new[ $key ] = $label;
        if ( $key === 'order_status' ) $new['afws_estado'] = 'Factura FWS';
    }
    return $new;
}

add_action( 'manage_woocommerce_page_wc-orders_custom_column', 'afws_columna_valor', 10, 2 );
add_action( 'manage_shop_order_posts_custom_column',           'afws_columna_valor', 10, 2 );
function afws_columna_valor( $column, $order_or_id ) {
    if ( $column !== 'afws_estado' ) return;
    $order_id          = is_object( $order_or_id ) ? $order_or_id->get_id() : $order_or_id;
    $facturado         = afws_get_meta( $order_id, '_afws_facturado' );
    $facturas          = afws_get_meta( $order_id, '_afws_facturas' );
    $facturas_parc     = afws_get_meta( $order_id, '_afws_facturas_parciales' );

    if ( ! empty( $facturas ) && $facturado ) {
        $nums = array_column( $facturas, 'numero' );
        echo '<span style="color:#2ecc71;font-weight:bold;" title="' . esc_attr( implode( ', ', $nums ) ) . '">✔ Enviada</span>';
    } elseif ( $facturado ) {
        $sec = afws_get_meta( $order_id, '_afws_secuencia' );
        echo '<span style="color:#2ecc71;font-weight:bold;" title="Sec: ' . esc_attr( $sec ) . '">✔ Enviada</span>';
    } elseif ( ! empty( $facturas_parc ) ) {
        $nums = array_column( $facturas_parc, 'numero' );
        $ord_p = wc_get_order( $order_id );
        $tot_p = $ord_p ? count( afws_categorias_del_pedido( $ord_p ) ) : 0;
        $txt_p = $tot_p ? ' (' . count( $nums ) . ' de ' . $tot_p . ')' : '';
        echo '<span style="color:#e74c3c;font-weight:bold;" title="Facturas emitidas: ' . esc_attr( implode( ', ', $nums ) ) . '. Falta facturar el resto de categorías.">✖ No emitida – incompleta' . esc_html( $txt_p ) . '</span>';
    } else {
        $order  = wc_get_order( $order_id );
        $estado = $order ? $order->get_status() : '';
        if ( in_array( $estado, [ 'processing', 'completed' ], true ) ) {
            echo '<span style="color:#e74c3c;font-weight:bold;">✖ Error / sin enviar</span>';
        } else {
            echo '<span style="color:#999;">–</span>';
        }
    }
}

// ============================================================
// 4. AVISO EN EL DASHBOARD
// ============================================================

add_action( 'admin_notices', 'afws_aviso_pendientes' );
function afws_aviso_pendientes() {
    $screen = get_current_screen();
    if ( ! $screen ) return;
    if ( ! in_array( $screen->id, [ 'dashboard', 'edit-shop_order', 'woocommerce_page_wc-orders' ], true ) ) return;

    $pendientes = wc_get_orders( [
        'status'       => [ 'processing', 'completed' ],
        'meta_key'     => '_afws_facturado',
        'meta_compare' => 'NOT EXISTS',
        'limit'        => 50,
        'return'       => 'ids',
        'type'         => 'shop_order',
    ] );
    if ( empty( $pendientes ) ) return;

    $parciales  = 0;
    $con_error  = 0;
    $reales = [];
    foreach ( $pendientes as $pid ) {
        if ( afws_get_meta( $pid, '_afws_facturado' ) ) continue;
        $reales[] = $pid;
        if ( afws_get_meta( $pid, '_afws_facturas_parciales' ) )  $parciales++;
        else                                                          $con_error++;
    }
    if ( empty( $reales ) ) return;
    $mas = count( $pendientes ) >= 50 ? '+' : '';

    $list_url = admin_url( 'admin.php?page=wc-orders&status=processing' );
    $cfg_url  = admin_url( 'options-general.php?page=afws-settings#limpiar' );

    echo '<div class="notice notice-warning"><p><strong>Facturación FWS:</strong> ';
    if ( $parciales )  echo '<strong>' . $parciales . $mas . '</strong> pedido(s) con factura NO emitida completa (solo se facturó parte de las categorías). ';
    if ( $con_error )  echo '<strong>' . $con_error . $mas . '</strong> pedido(s) con error: la factura NO se emitió. ';
    echo '<a href="' . esc_url( $list_url ) . '">Ver pedidos</a> | ';
    echo '<a href="' . esc_url( $cfg_url ) . '">Marcar anteriores como facturados</a></p></div>';
}

// ============================================================
// 5. API: TOKEN Y ENVÍO
// ============================================================

function afws_get_token() {
    $cached = get_transient( 'afws_token' );
    if ( $cached ) return $cached;

    $response = wp_remote_post( 'https://fws-api.app/api/login/Authenticate', [
        'headers' => [ 'Content-Type' => 'application/json' ],
        'body'    => wp_json_encode( [
            'userName' => get_option( 'afws_api_usuario' ),
            'password' => get_option( 'afws_api_password' ),
        ] ),
        'timeout' => 30,
    ] );

    if ( is_wp_error( $response ) ) {
        afws_log( 'Error token: ' . $response->get_error_message() );
        return false;
    }

    $body = json_decode( wp_remote_retrieve_body( $response ), true );
    if ( isset( $body['error'] ) && (int) $body['error'] === 0 && ! empty( $body['respuesta'] ) ) {
        set_transient( 'afws_token', $body['respuesta'], 23 * HOUR_IN_SECONDS );
        return $body['respuesta'];
    }

    afws_log( 'Token inválido: ' . print_r( $body, true ) );
    return false;
}

/** POST /ventas. Si el token caducó (401/403) lo renueva y reintenta una sola vez. */
function afws_post_venta( $payload ) {
    for ( $i = 0; $i < 2; $i++ ) {
        $token = afws_get_token();
        if ( ! $token ) return new WP_Error( 'afws_token', 'No se pudo obtener el token de autenticación' );

        $resp = wp_remote_post( 'https://fws-api.app/api/fws/v1.0/ventas', [
            'headers' => [ 'Content-Type' => 'application/json', 'Access_Token' => $token ],
            'body'    => wp_json_encode( $payload ),
            'timeout' => 30,
        ] );
        if ( $i === 0 && ! is_wp_error( $resp ) && in_array( (int) wp_remote_retrieve_response_code( $resp ), [ 401, 403 ], true ) ) {
            delete_transient( 'afws_token' );
            continue;
        }
        return $resp;
    }
    return $resp;
}

// ============================================================
// 6. HOOKS DE FACTURACIÓN AUTOMÁTICA
// ============================================================

/**
 * Punto único de los hooks automáticos: al aprobarse el pago se emite la factura.
 */
function afws_disparar_o_diferir( $order_id ) {
    afws_log( "Orden #{$order_id} - Disparo automático (" . current_action() . ').' );
    if ( afws_get_meta( $order_id, '_afws_facturado' ) ) {
        afws_log( "Orden #{$order_id} - Ya figura como facturada, no se envía." );
        return;
    }
    // Pago aprobado (tarjeta, o transferencia pasada a En proceso/Completado) → se factura automáticamente
    afws_enviar_facturas( $order_id );
}

add_action( 'woocommerce_payment_complete',        'afws_disparar_o_diferir', 10, 1 );
add_action( 'woocommerce_order_status_processing', 'afws_disparar_o_diferir', 10, 1 );
add_action( 'woocommerce_order_status_completed',  'afws_disparar_o_diferir', 10, 1 );

// ── Respaldo: revisión cada 10 min de pedidos pagados que NUNCA se intentaron facturar ──
// (por si la pasarela cambió el estado sin disparar los hooks de WooCommerce)
add_filter( 'cron_schedules', function ( $s ) {
    $s['afws_10min'] = [ 'interval' => 600, 'display' => 'Cada 10 minutos (Facturación FWS)' ];
    return $s;
} );
add_action( 'init', function () {
    if ( ! wp_next_scheduled( 'afws_cron_pendientes' ) ) {
        wp_schedule_event( time() + 300, 'afws_10min', 'afws_cron_pendientes' );
    }
} );
register_deactivation_hook( __FILE__, function () {
    wp_clear_scheduled_hook( 'afws_cron_pendientes' );
} );

add_action( 'afws_cron_pendientes', 'afws_cron_pendientes' );
function afws_cron_pendientes() {
    $ids = wc_get_orders( [
        'type'         => 'shop_order',
        'status'       => [ 'processing', 'completed' ],
        'date_created' => '>' . ( time() - 3 * DAY_IN_SECONDS ),
        'limit'        => 20,
        'return'       => 'ids',
        'meta_query'   => [
            'relation' => 'AND',
            [ 'key' => '_afws_facturado',       'compare' => 'NOT EXISTS' ],
            [ 'key' => '_afws_ultimo_intento',  'compare' => 'NOT EXISTS' ],
            [ 'key' => '_afws_cron_revisado',   'compare' => 'NOT EXISTS' ],
        ],
    ] );
    foreach ( (array) $ids as $id ) {
        // Doble verificación (por si la consulta usó datos antiguos) y marca para no repetir
        if ( afws_get_meta( $id, '_afws_facturado' ) || afws_get_meta( $id, '_afws_ultimo_intento' ) || afws_get_meta( $id, '_afws_cron_revisado' ) ) continue;
        afws_set_meta( $id, '_afws_cron_revisado', time() );
        afws_log( "Orden #{$id} - Revisión automática: pedido pagado que nunca se intentó facturar. Enviando." );
        $o = wc_get_order( $id );
        if ( $o ) $o->add_order_note( 'FWS: El pedido no se había enviado a facturar al cambiar de estado. Envío automático de respaldo.' );
        afws_enviar_facturas( $id );
    }
}

// ============================================================
// 7. ENVÍO DE FACTURAS POR CATEGORÍA
// ============================================================

/**
 * @param int  $order_id
 * @param bool $manual   true cuando lo dispara un administrador (omite el freno anti-repetición)
 */
function afws_enviar_facturas( $order_id, $manual = false ) {
    if ( afws_get_meta( $order_id, '_afws_facturado' ) ) return;

    // Lock atómico por pedido: evita doble ejecución simultánea
    if ( ! afws_lock_tomar( 'afws_lk_order_' . (int) $order_id, 1 ) ) {
        afws_log( "Orden #{$order_id} - Ya en proceso, ignorando llamada duplicada." );
        return;
    }
    // A partir de aquí SIEMPRE liberar con afws_liberar_lock() antes de salir.

    $order = wc_get_order( $order_id );
    if ( ! $order ) { afws_liberar_lock( $order_id ); return; }

    // Freno anti-tormenta: los hooks automáticos no repiten un intento hecho hace < 2 min
    if ( ! $manual ) {
        $ult = (int) afws_get_meta( $order_id, '_afws_ultimo_intento' );
        if ( $ult && ( time() - $ult ) < 120 ) {
            afws_log( "Orden #{$order_id} - Intento reciente, se omite el disparo automático." );
            afws_liberar_lock( $order_id );
            return;
        }
    }

    $cats_config = get_option( 'afws_categorias', [] );
    if ( empty( $cats_config ) ) {
        $order->add_order_note( 'FWS: No hay categorías configuradas. Configure en Ajustes → Facturación FWS.' );
        afws_liberar_lock( $order_id );
        return;
    }

    $es_transferencia = afws_es_transferencia( $order );
    $pm               = $order->get_payment_method();
    afws_log( "Orden #{$order_id} - Metodo pago: '{$pm}' - Transferencia: " . ( $es_transferencia ? 'SI' : 'NO' ) );

    $config_errores = [];
    if ( ! get_option( 'afws_api_usuario' ) )  $config_errores[] = 'Usuario API';
    if ( ! get_option( 'afws_api_password' ) ) $config_errores[] = 'Contraseña API';
    if (   $es_transferencia && ! get_option( 'afws_tipo_cobro_transferencia' ) ) $config_errores[] = 'Tipo cobro transferencia';
    if ( ! $es_transferencia && ! get_option( 'afws_tipo_cobro_tarjeta' ) )       $config_errores[] = 'Tipo cobro tarjeta';
    if ( ! empty( $config_errores ) ) {
        $msg = 'Configuración incompleta – ' . implode( ', ', $config_errores );
        $order->add_order_note( 'FWS: ' . $msg );
        afws_set_meta( $order_id, '_afws_ultimo_error', $msg );
        afws_liberar_lock( $order_id );
        return;
    }

    // Datos del cliente (validados ANTES de tocar el ERP)
    $tipo_id     = $order->get_meta( '_billing_tipo_id' )      ?: 'C';
    $num_id      = $order->get_meta( '_billing_numero_id' )    ?: '';
    $ruc_empresa = $order->get_meta( '_billing_ruc' )          ?: '';
    $razon_ruc   = $order->get_meta( '_billing_razon_social' ) ?: '';
    $nombre      = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );

    if ( $tipo_id === 'R' ) {
        $tipo_ruc         = 'R';
        $ruc              = $ruc_empresa;
        $razon_social     = ! empty( $razon_ruc ) ? $razon_ruc : $nombre;
        $nombre_comercial = $razon_social;
    } else {
        $tipo_ruc         = $tipo_id;
        $ruc              = $num_id;
        $razon_social     = $nombre;
        $nombre_comercial = '';
    }
    if ( trim( (string) $ruc ) === '' ) {
        $msg = 'El pedido no tiene número de identificación (cédula/RUC/pasaporte). Corríjalo en el pedido y reintente.';
        $order->add_order_note( 'FWS ✖ ' . $msg );
        afws_set_meta( $order_id, '_afws_ultimo_error', $msg );
        afws_liberar_lock( $order_id );
        return;
    }

    if ( ! afws_get_token() ) {
        $msg = 'No se pudo obtener el token de autenticación (revise usuario/contraseña API o la conexión).';
        $order->add_order_note( 'FWS: ' . $msg . ' Use "Emitir / Reintentar Factura FWS".' );
        afws_set_meta( $order_id, '_afws_ultimo_error', $msg );
        afws_liberar_lock( $order_id );
        return;
    }

    // Agrupar productos por categoría configurada
    $grupos = [];
    foreach ( $order->get_items() as $item ) {
        $product = $item->get_product();
        if ( ! $product ) continue;
        if ( $product->get_type() === 'grouped' ) {
            afws_log( "Orden #{$order_id} - Producto agrupado '{$product->get_name()}' omitido." );
            continue;
        }
        $cid = afws_cat_de_item( $item, $cats_config );
        if ( $cid !== null ) {
            $grupos[ $cid ][] = $item;
        } else {
            afws_log( "Orden #{$order_id} - Producto '{$product->get_name()}' sin categoría configurada, se omite." );
        }
    }
    if ( empty( $grupos ) ) {
        $order->add_order_note( 'FWS: Ningún producto del pedido tiene categoría configurada para facturar.' );
        afws_liberar_lock( $order_id );
        return;
    }

    // Categorías ya facturadas en intentos anteriores: NO se reenvían (evita duplicados)
    $facturas_ok_previas   = (array) ( afws_get_meta( $order_id, '_afws_facturas' )           ?: [] );
    $facturas_parc_previas = (array) ( afws_get_meta( $order_id, '_afws_facturas_parciales' ) ?: [] );
    $facturas_emitidas     = array_merge( $facturas_ok_previas, $facturas_parc_previas );
    $cats_ya_facturadas    = array_map( 'intval', array_column( $facturas_emitidas, 'cat_id' ) );

    $tipo_cobro = $es_transferencia
        ? get_option( 'afws_tipo_cobro_transferencia', '' )
        : get_option( 'afws_tipo_cobro_tarjeta', '' );
    $emisor = $es_transferencia ? '' : get_option( 'afws_emisor_tarjeta', '' );

    $fecha_factura = current_time( 'Y-m-d' );
    $errores_cat   = [];
    $hubo_error    = false;
    $overrides     = afws_overrides_desde_post( $order_id ); // "Secuencia a usar" (opcional) del panel del pedido
    $no_mover_cfg  = afws_overrides_sin_actualizar_config( $order_id );
    $series_ovr    = afws_series_desde_post( $order_id ); // "Serie a usar" (opcional): no altera ninguna secuencia
    $usadas_run    = [];
    $respuestas_run = [];

    afws_set_meta( $order_id, '_afws_ultimo_intento', time() );

    foreach ( $grupos as $cat_id => $items ) {
        $cfg      = $cats_config[ $cat_id ];
        $term     = get_term( $cat_id, 'product_cat' );
        $cat_name = $term && ! is_wp_error( $term ) ? $term->name : 'Cat #' . $cat_id;

        if ( in_array( (int) $cat_id, $cats_ya_facturadas, true ) ) {
            afws_log( "Orden #{$order_id} - Cat [{$cat_name}] ya facturada, se omite para evitar duplicado." );
            continue;
        }

        // Totales del grupo
        $productos            = [];
        $subtotal_imponible   = 0.0;
        $subtotal_noimponible = 0.0;
        $total_iva            = 0.0;

        foreach ( $items as $item ) {
            $product = $item->get_product();
            if ( ! $product || $product->get_type() === 'grouped' ) continue;

            $qty            = (int) $item->get_quantity();
            $sub_item       = round( (float) $item->get_total(),    4 );
            $subtotal_bruto = round( (float) $item->get_subtotal(), 4 );

            $iva_item = 0.0;
            $taxes    = $item->get_taxes();
            foreach ( (array) ( $taxes['total'] ?? [] ) as $t ) $iva_item += (float) $t;
            $iva_item = round( $iva_item, 4 );

            if ( $iva_item > 0 ) $subtotal_imponible   += $sub_item;
            else                 $subtotal_noimponible += $sub_item;
            $total_iva += $iva_item;

            $desc_valor = round( $subtotal_bruto - $sub_item, 4 );
            $desc_pct   = $subtotal_bruto > 0 ? round( $desc_valor / $subtotal_bruto * 100, 2 ) : 0;
            $sku        = $product->get_sku();
            $codigo     = ! empty( $sku ) ? substr( $sku, 0, 25 ) : substr( 'PROD-' . $product->get_id(), 0, 25 );
            $pvp        = $qty > 0 ? round( $subtotal_bruto / $qty, 4 ) : 0;

            $productos[] = [
                'codigo'      => $codigo,
                'pvp'         => $pvp,
                'cantidad'    => $qty,
                'factor'      => 1,
                'subtotal'    => $sub_item,
                'iva'         => $iva_item,
                'porcentajes' => [ 'descuento_1' => $desc_pct, 'descuento_2' => 0 ],
                'descuentos'  => [ 'descuento_1' => $desc_valor, 'descuento_2' => 0 ],
                'comentarios' => substr( $item->get_name(), 0, 300 ),
            ];
        }

        if ( empty( $productos ) ) {
            afws_log( "Orden #{$order_id} - Cat [{$cat_name}] - Sin productos válidos, se omite." );
            continue;
        }

        $subtotal_imponible   = round( $subtotal_imponible,   2 );
        $subtotal_noimponible = round( $subtotal_noimponible, 2 );
        $total_iva            = round( $total_iva,            2 );
        $total_grupo          = round( $subtotal_imponible + $subtotal_noimponible + $total_iva, 2 );

        // Serie manual (opcional): se usa solo para este envío y NO altera ninguna secuencia de configuración
        $serie        = $cfg['serie'];
        $serie_manual = false;
        if ( array_key_exists( (int) $cat_id, $series_ovr ) ) {
            $sm = $series_ovr[ (int) $cat_id ];
            $m  = '';
            if ( $sm === '' ) {
                $m = 'La serie escrita no tiene el formato correcto (debe ser XXX-XXX, ej. 008-010). No se envió nada.';
            } elseif ( (int) ( $overrides[ $cat_id ] ?? 0 ) <= 0 ) {
                $m = "Indicó la serie {$sm} pero no la secuencia. Con una serie manual la secuencia es obligatoria. No se envió nada.";
            }
            if ( $m !== '' ) {
                $order->add_order_note( "FWS [{$cat_name}] ✖ {$m}" );
                $errores_cat[] = "[{$cat_name}] {$m}";
                $hubo_error    = true;
                continue;
            }
            if ( $sm !== $serie ) {
                $serie        = $sm;
                $serie_manual = true;
                $order->add_order_note( "FWS [{$cat_name}] Se usará la serie indicada manualmente: {$sm} (configurada: {$cfg['serie']}). No se modificará ninguna secuencia de configuración." );
                afws_log( "Orden #{$order_id} - Cat [{$cat_name}] - Serie manual {$sm} (config: {$cfg['serie']})." );
            }
        }

        // Lock por SERIE: dos pedidos simultáneos no pueden tomar la misma secuencia
        if ( ! afws_lock_tomar( 'afws_lk_serie_' . sanitize_key( $serie ), 20 ) ) {
            $m = "La serie {$serie} está ocupada por otro proceso. Reintente en un momento.";
            $order->add_order_note( "FWS [{$cat_name}] ✖ {$m}" );
            $errores_cat[] = "[{$cat_name}] {$m}";
            $hubo_error    = true;
            continue;
        }

        $sec_config = afws_leer_secuencia_serie( $serie, $cfg['secuencia'] ?? 1 );
        $secuencia  = $sec_config;
        $forzada    = (int) ( $overrides[ $cat_id ] ?? 0 );

        if ( $forzada > 0 ) {
            $num_forz = $serie . '-' . str_pad( $forzada, 9, '0', STR_PAD_LEFT );
            $otro     = afws_pedido_con_factura( $num_forz, $order_id );
            if ( $otro || in_array( $forzada, $usadas_run[ $serie ] ?? [], true ) ) {
                afws_lock_soltar( 'afws_lk_serie_' . sanitize_key( $serie ) );
                $m = $otro
                    ? "La secuencia indicada {$forzada} ({$num_forz}) ya está asociada al pedido #{$otro}. No se envió nada."
                    : "La secuencia indicada {$forzada} ya se usó para otra categoría de este mismo pedido. No se envió nada.";
                $order->add_order_note( "FWS [{$cat_name}] ✖ {$m}" );
                $errores_cat[] = "[{$cat_name}] {$m}";
                $hubo_error    = true;
                continue;
            }
            $secuencia = $forzada;
            $order->add_order_note( $serie_manual
                ? "FWS [{$cat_name}] Se usará la secuencia indicada manualmente: {$forzada} con la serie {$serie}."
                : "FWS [{$cat_name}] Se usará la secuencia indicada manualmente: {$forzada} (la configuración tenía {$sec_config})." );
            afws_log( "Orden #{$order_id} - Cat [{$cat_name}] - Secuencia manual {$forzada} (config: {$sec_config})." );
        }

        $payload = [
            'almacen'              => $cfg['almacen'],
            'serie'                => $serie,
            'secuencia'            => $secuencia,
            'tipo_documento'       => 'FV',
            'fecha_emision'        => $fecha_factura,
            'fecha_vencimiento'    => $fecha_factura,
            'subtotal_imponible'   => $subtotal_imponible,
            'subtotal_noimponible' => $subtotal_noimponible,
            'vendedor'             => 'Web',
            'descuento'            => 0,
            'porcentajes'          => [ 'descuento' => 0, 'iva' => 15, 'servicio' => 0 ],
            'impuesto'             => $total_iva,
            'ice'                  => 0,
            'servicio'             => 0,
            'total'                => $total_grupo,
            'observaciones'        => $cfg['observaciones'] ?? '',
            'numero_pedido'        => (string) $order->get_order_number(),
            'numero_guia'          => '',
            'adicionales'          => [],
            'electronico'          => [ 'clave_acceso' => '', 'autorizacion' => '', 'fecha-hora' => '' ],
            'cliente'              => [
                'tipo_cliente'       => $cfg['tipo_cliente'],
                'tipo_ruc'           => $tipo_ruc,
                'ruc'                => $ruc,
                'razon_social'       => $razon_social,
                'nombre_comercial'   => $nombre_comercial,
                'direccion'          => [
                    'calle_principal' => $order->get_billing_address_1() ?: '',
                    'numero'          => '',
                    'interseccion'    => $order->get_billing_address_2() ?: '',
                    'edificio'        => '',
                    'piso'            => '',
                    'oficina'         => '',
                    'ciudad'          => $order->get_billing_city() ?: '',
                ],
                'telefono'           => $order->get_billing_phone() ?: '',
                'celular'            => $order->get_billing_phone() ?: '',
                'correo_electronico' => $order->get_billing_email() ?: '',
            ],
            'productos' => $productos,
            'cobros'    => [ [
                'tipo_cobro'   => $tipo_cobro,
                'emisor'       => $emisor,
                'autorizacion' => '',
                'lote'         => '',
                'referencia'   => (string) $order->get_order_number(),
                'valor'        => $total_grupo,
            ] ],
        ];

        // Envío. Si el ERP responde EXACTAMENTE "Número de documento ya registrado" (el número ya
        // existe en el ERP, p.ej. emitido directamente allí) y la secuencia NO la escribió el
        // administrador, se prueba con la siguiente, hasta AFWS_MAX_SALTOS veces. Ese mensaje no crea
        // nada en el ERP, así que no se pierde ningún número libre. Cualquier otro error se detiene.
        $saltadas = [];
        for ( $intento = 0; ; $intento++ ) {
            $payload['secuencia'] = $secuencia;
            afws_log( "Orden #{$order_id} - Cat [{$cat_name}] - Sec {$secuencia} - Payload: " . wp_json_encode( $payload ) );

            $resp = afws_post_venta( $payload );
            $r    = afws_interpretar_respuesta( $resp );
            $resp_txt = is_wp_error( $resp ) ? 'Error de conexión: ' . $resp->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code( $resp ) . ' – ' . wp_remote_retrieve_body( $resp );
            afws_log( "Orden #{$order_id} - Cat [{$cat_name}] - Respuesta: " . $resp_txt );
            $respuestas_run[] = "[{$cat_name}] Secuencia enviada: {$secuencia}. Respuesta del ERP: " . substr( $resp_txt, 0, 600 );

            $numero_ocupado = $r['estado'] === 'error' && afws_es_numero_ya_registrado( $r['mensaje'] );
            if ( ! $numero_ocupado || $forzada > 0 || $serie_manual || $intento >= AFWS_MAX_SALTOS - 1 ) break;

            $saltadas[] = $secuencia;
            afws_log( "Orden #{$order_id} - Cat [{$cat_name}] - Sec {$secuencia} ya existe en el ERP; se prueba con " . ( $secuencia + 1 ) . '.' );
            $secuencia++;
        }
        if ( $saltadas ) {
            $order->add_order_note( "FWS [{$cat_name}] ⚠ Los números " . implode( ', ', $saltadas ) . " de la serie {$serie} ya existían en el ERP (emitidos fuera de la web). Se usó el siguiente libre: {$secuencia}." );
            if ( $r['estado'] !== 'ok' ) {
                // No se encontró número libre: dejar la configuración después del último comprobado como ocupado
                afws_set_secuencia_serie( $serie, $numero_ocupado ? $secuencia + 1 : $secuencia );
            }
        }

        if ( $r['estado'] === 'ok' && trim( $r['numero'] ) === '' ) {
            // Antes se inventaba el número (serie + secuencia) y el pedido quedaba "facturado"
            // aunque el ERP no hubiera devuelto ningún número. Ahora se trata como no confirmado.
            $r = [ 'estado' => 'sin_numero', 'numero' => '', 'mensaje' => '', 'duplicado' => false ];
        }

        if ( $r['estado'] === 'ok' ) {
            $numero = $r['numero'];

            // Si el ERP asignó un número distinto al enviado, la secuencia real es la del ERP
            $sec_real = afws_secuencia_de_numero( $numero );
            if ( $sec_real > 0 && $sec_real !== $secuencia ) {
                $order->add_order_note( "FWS [{$cat_name}] ⚠ Se envió la secuencia {$secuencia} pero el ERP emitió {$numero}. Se sincronizó la próxima secuencia con el ERP." );
                afws_log( "Orden #{$order_id} - Cat [{$cat_name}] - Enviada {$secuencia}, ERP emitió {$numero}." );
                $secuencia = $sec_real;
            }

            // Actualizar la configuración a la siguiente de la emitida.
            // - Envío automático: siempre secuencia + 1.
            // - Secuencia manual: también número + 1 (aunque sea menor: el número manual manda),
            //   salvo que el administrador desmarcara la casilla para cubrir un hueco antiguo.
            $sec_actual = afws_leer_secuencia_serie( $serie, $cfg['secuencia'] ?? 1 );
            $fue_manual = $forzada > 0;
            if ( $serie_manual ) {
                $order->add_order_note( "FWS [{$cat_name}] Emitida con serie manual {$serie}: no se modificó ninguna secuencia de configuración." );
            } elseif ( $fue_manual && in_array( (int) $cat_id, $no_mover_cfg, true ) ) {
                $order->add_order_note( "FWS [{$cat_name}] Secuencia {$secuencia} usada para cubrir un hueco; la configuración se mantiene en {$sec_actual} (casilla desmarcada)." );
            } else {
                afws_set_secuencia_serie( $serie, $secuencia + 1 );
                if ( $sec_actual !== $secuencia + 1 ) {
                    $order->add_order_note( "FWS [{$cat_name}] Próxima secuencia de configuración actualizada de {$sec_actual} a " . ( $secuencia + 1 ) . '.' );
                }
            }
            if ( ! $serie_manual ) update_option( 'afws_ultima_emitida_' . sanitize_key( $serie ), $numero . ' (pedido #' . $order->get_order_number() . ', ' . current_time( 'Y-m-d H:i' ) . ')', false );
            afws_lock_soltar( 'afws_lk_serie_' . sanitize_key( $serie ) );
            $usadas_run[ $serie ][] = $secuencia;

            $facturas_emitidas[] = [
                'numero'    => $numero,
                'categoria' => $cat_name,
                'cat_id'    => (int) $cat_id,
                'serie'     => $serie,
                'secuencia' => $secuencia,
                'fecha'     => $fecha_factura,
            ];
            // Guardar de inmediato: si algo falla después, esta factura no se pierde ni se repite
            afws_set_meta( $order_id, '_afws_facturas_parciales', $facturas_emitidas );
            $order->add_order_note( "FWS [{$cat_name}] ✔ Factura emitida: {$numero} – Fecha: {$fecha_factura}" );
            afws_log( "Orden #{$order_id} - Cat [{$cat_name}] - Emitida: {$numero}" );
            continue;
        }

        // ── Error ────────────────────────────────────────────────
        $hubo_error = true;
        if ( $r['estado'] === 'sin_numero' ) {
            $m = "El ERP respondió OK pero SIN número de factura (secuencia enviada {$secuencia}). NO se marcó como facturado y la secuencia no cambió. Verifique en el ERP antes de reintentar.";
        } elseif ( $r['estado'] === 'conexion' ) {
            // No se sabe si el ERP llegó a registrar la factura: se avisa claramente
            $m = "Error de conexión con el ERP: {$r['mensaje']}. Es posible que la factura SÍ se haya registrado: verifique en el ERP (serie {$serie}, secuencia {$secuencia}) antes de reintentar; si existe, use \"Ya se emitió desde el ERP\".";
        } elseif ( afws_es_numero_ya_registrado( $r['mensaje'] ) ) {
            if ( $forzada > 0 || $serie_manual ) {
                $m = "El número {$serie}-" . str_pad( $secuencia, 9, '0', STR_PAD_LEFT ) . " YA EXISTE en el ERP. Si corresponde a este pedido, regístrelo con \"Ya se emitió desde el ERP\"; si no, escriba otra secuencia. No se modificó la configuración.";
            } else {
                $m = 'Se probaron ' . ( count( $saltadas ) + 1 ) . " números seguidos de la serie {$serie} (hasta el {$secuencia}) y TODOS ya existen en el ERP. " .
                     'La próxima secuencia de configuración quedó en ' . afws_leer_secuencia_serie( $serie ) . '. Revise en el ERP cuál es la última factura emitida y ajústela en Ajustes → Facturación FWS; luego use "Enviar factura al ERP ahora".';
            }
            afws_log( "Orden #{$order_id} - Cat [{$cat_name}] - {$m}" );
        } elseif ( $r['duplicado'] ) {
            // Antes se avanzaba la secuencia automáticamente (+1 en cada intento). Eso provocaba saltos
            // (ej: configurada 50 y se facturaba la 55), sobre todo cuando el "ya existe" del ERP se
            // refería a otra cosa (p.ej. el cliente). Ahora NO se toca el contador: el administrador
            // indica la secuencia correcta en el campo "Secuencia a usar" del pedido.
            $m = "El ERP indica que algo ya existe (posible secuencia {$secuencia} de la serie {$serie} ya usada). " .
                 "NO se modificó la secuencia. Verifique en el ERP: si esa factura corresponde a ESTE pedido, regístrela con \"Ya se emitió desde el ERP\"; " .
                 "si no, escriba la secuencia correcta en \"Secuencia a usar\" del pedido y use \"Emitir / Reintentar\". Detalle del ERP: {$r['mensaje']}";
            afws_log( "Orden #{$order_id} - Cat [{$cat_name}] - Sec {$secuencia}: ERP reporta duplicado. Secuencia sin cambios." );
        } else {
            $m = $r['mensaje'];
        }
        afws_lock_soltar( 'afws_lk_serie_' . sanitize_key( $serie ) );

        $order->add_order_note( "FWS [{$cat_name}] ✖ Error: {$m}" );
        afws_log( "Orden #{$order_id} - Cat [{$cat_name}] - Error: {$m}" );
        $errores_cat[] = "[{$cat_name}] {$m}";
    } // end foreach

    if ( ! empty( $respuestas_run ) ) {
        afws_set_meta( $order_id, '_afws_ultima_respuesta', '(' . current_time( 'Y-m-d H:i' ) . ")\n" . implode( "\n", $respuestas_run ) );
    }

    // Se intentó la emisión: el flag de "por emitir" ya no aplica
    afws_del_meta( $order_id, '_afws_pendiente_emision' );

    if ( ! empty( $errores_cat ) ) {
        afws_set_meta( $order_id, '_afws_ultimo_error', '(' . current_time( 'Y-m-d H:i' ) . ")\n" . implode( "\n", $errores_cat ) );
    } else {
        afws_del_meta( $order_id, '_afws_ultimo_error' );
    }

    if ( ! empty( $facturas_emitidas ) && ! $hubo_error ) {
        afws_set_meta( $order_id, '_afws_facturado',     true );
        afws_set_meta( $order_id, '_afws_facturas',      $facturas_emitidas );
        afws_set_meta( $order_id, '_afws_fecha_factura', $fecha_factura );
        afws_del_meta( $order_id, '_afws_facturas_parciales' );
    } elseif ( ! empty( $facturas_emitidas ) && $hubo_error ) {
        afws_set_meta( $order_id, '_afws_facturas_parciales', $facturas_emitidas );
        $ok_cats = implode( ', ', array_column( $facturas_emitidas, 'categoria' ) );
        $order->add_order_note( "FWS: Facturación parcial. OK: [{$ok_cats}]. Use \"Emitir / Reintentar Factura FWS\": solo se reenviarán las categorías que faltan." );
    } elseif ( ! $hubo_error ) {
        $order->add_order_note( 'FWS: No había nada que facturar en este pedido.' );
    }

    afws_liberar_lock( $order_id );
}

// ============================================================
// 8. ACCIONES DEL PEDIDO: EMITIR / REINTENTAR / REEMITIR
// ============================================================

add_filter( 'woocommerce_order_actions', 'afws_add_order_action' );
function afws_add_order_action( $actions ) {
    global $theorder;
    $actions['afws_retry'] = 'Emitir / Reintentar Factura FWS';
    if ( is_object( $theorder ) && afws_get_meta( $theorder->get_id(), '_afws_facturado' ) ) {
        $actions['afws_force'] = 'Reemitir Factura FWS (solo si fue anulada o NO existe en el ERP)';
        $actions['afws_unmark'] = 'Quitar registro de factura FWS (no envía nada al ERP)';
    }
    return $actions;
}

/** Emite lo que falte. Nunca reenvía categorías ya facturadas ni pedidos ya facturados. */
add_action( 'woocommerce_order_action_afws_retry', 'afws_retry_invoice' );
function afws_retry_invoice( $order ) {
    $oid = $order->get_id();

    if ( afws_get_meta( $oid, '_afws_facturado' ) ) {
        $order->add_order_note( 'FWS: El pedido YA está facturado; no se envió nada para evitar duplicados. Si la factura fue anulada en el ERP, use "Reemitir Factura FWS".' );
        return;
    }

    // Una transferencia no aprobada (en espera) no se factura
    if ( ! in_array( $order->get_status(), [ 'processing', 'completed' ], true ) ) {
        $order->add_order_note( 'FWS: No se emitió la factura porque el pedido está en estado "' . wc_get_order_status_name( $order->get_status() ) . '". Apruebe el pago (En proceso) primero.' );
        return;
    }

    afws_del_meta( $oid, '_afws_pendiente_emision' );

    $parc = (array) ( afws_get_meta( $oid, '_afws_facturas_parciales' ) ?: [] );
    if ( ! empty( $parc ) ) {
        $order->add_order_note( 'FWS: Reintento manual. Se omiten las categorías ya emitidas: [' . implode( ', ', array_column( $parc, 'categoria' ) ) . '].' );
    } else {
        $order->add_order_note( 'FWS: Emisión/reintento manual solicitado.' );
    }
    afws_enviar_facturas( $oid, true );
}

/** Reemisión completa: solo para facturas anuladas en el ERP. Guarda historial de las anteriores. */
add_action( 'woocommerce_order_action_afws_force', 'afws_force_invoice' );
function afws_force_invoice( $order ) {
    $oid = $order->get_id();
    if ( ! in_array( $order->get_status(), [ 'processing', 'completed' ], true ) ) {
        $order->add_order_note( 'FWS: No se reemitió: el pedido no está En proceso/Completado.' );
        return;
    }
    $prev = (array) ( afws_get_meta( $oid, '_afws_facturas' ) ?: [] );
    $nums = implode( ', ', array_column( $prev, 'numero' ) );

    $hist = (array) ( afws_get_meta( $oid, '_afws_facturas_anuladas' ) ?: [] );
    afws_set_meta( $oid, '_afws_facturas_anuladas', array_merge( $hist, $prev ) );

    afws_del_meta( $oid, '_afws_facturado' );
    afws_del_meta( $oid, '_afws_facturas' );
    afws_del_meta( $oid, '_afws_facturas_parciales' );
    afws_del_meta( $oid, '_afws_pendiente_emision' );
    afws_del_meta( $oid, '_afws_marcado_sin_envio' );

    $order->add_order_note( 'FWS: Reemisión forzada solicitada. Facturas anteriores (se asumen anuladas en el ERP): ' . ( $nums ?: 's/n' ) . '.' );
    afws_enviar_facturas( $oid, true );
}

/**
 * Quita el registro local de la factura sin enviar nada al ERP.
 * Para cuando el plugin la marcó como emitida pero en el ERP no existe.
 * Las facturas quitadas quedan en el historial (_afws_facturas_anuladas).
 */
add_action( 'woocommerce_order_action_afws_unmark', 'afws_unmark_invoice' );
function afws_unmark_invoice( $order ) {
    $oid  = $order->get_id();
    $prev = array_merge(
        (array) ( afws_get_meta( $oid, '_afws_facturas' )           ?: [] ),
        (array) ( afws_get_meta( $oid, '_afws_facturas_parciales' ) ?: [] )
    );
    $nums = implode( ', ', array_column( $prev, 'numero' ) );
    $hist = (array) ( afws_get_meta( $oid, '_afws_facturas_anuladas' ) ?: [] );
    afws_set_meta( $oid, '_afws_facturas_anuladas', array_merge( $hist, $prev ) );

    afws_del_meta( $oid, '_afws_facturado' );
    afws_del_meta( $oid, '_afws_facturas' );
    afws_del_meta( $oid, '_afws_facturas_parciales' );
    afws_del_meta( $oid, '_afws_marcado_sin_envio' );
    // Evita que el cambio de estado al guardar vuelva a facturar automáticamente en este mismo guardado
    afws_set_meta( $oid, '_afws_ultimo_intento', time() );

    $order->add_order_note( 'FWS: Registro de factura quitado manualmente (' . ( $nums ?: 's/n' ) . '). No se envió nada al ERP. ' .
        'La secuencia de configuración NO se modificó: ajústela en Ajustes → Facturación FWS si corresponde. ' .
        'Para emitir de nuevo use "Emitir / Reintentar Factura FWS" (puede indicar la secuencia).' );
    afws_log( "Orden #{$oid} - Registro de factura quitado manualmente: {$nums}" );
}
