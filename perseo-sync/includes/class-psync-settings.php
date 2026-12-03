<?php
/**
 * Ajustes del plugin: valores por defecto, lectura y definición de campos del panel.
 */

defined( 'ABSPATH' ) || exit;

class Psync_Settings {

	const OPCION = 'psync_settings';

	private static $cache = null;

	public static function defaults() {
		return array(
			// Conexión.
			'tipo'                     => 'WEB',
			'servidor'                 => '',
			'protocolo'                => 'http',
			'host'                     => '',
			'token'                    => '',
			'timeout'                  => 120,
			'depuracion'               => 0,

			// Catálogo.
			'sync_impuestos'           => 0,
			'sync_categorias'          => 0,
			'categoria_origen'         => 'lineas',
			'sync_productos'           => 0,
			'intervalo_catalogo'       => 60,
			'actualizar_campos'        => array(), // Avanzado: nombre, descripción, categorías, imágenes. El precio siempre.
			'despublicar_inactivos'    => 0,
			'sync_imagenes'            => 0,
			'tarifa_normal'            => '',
			'tarifa_rebajada'          => '',
			'precios_perseo_con_iva'   => 0,

			// Existencias.
			'sync_stock'               => 0,
			'intervalo_stock'          => 15,
			'descontar_pendientes'     => 1,
			'stock_almacenes'          => '',
			'excluir_precio'           => '',
			'excluir_stock'            => '',
			'reserva_perseo'           => 0,
			'reserva_almacen_origen'   => 1,
			'reserva_almacen_destino'  => '',
			'pedidos_reservan_perseo'  => 0,
			'reserva_dias'             => 30,
			'cancelar_en_espera_horas' => 0,
			'cancelar_metodos'         => 'bacs',

			// Pedidos.
			'enviar_pedidos'           => 1,
			'pedidos_metodos'          => array( 'bacs', 'cod' ),
			'eliminar_pedido_al_facturar' => 1,
			'cod_en_espera'            => 1,
			'envio_inmediato'          => 1,
			'estados_pedido'           => array( 'processing' ),
			'pedidos_desde'            => '',
			'intervalo_pedidos'        => 10,
			'max_intentos'             => 5,
			'forma_pago_empresaid'     => 1,
			'mapa_formas_pago'         => '',
			'facturadoresid'           => 1,
			'almacenesid'              => 1,
			'centros_costosid'         => 1,
			'vendedoresid'             => 1,
			'tarifasid_pedido'         => 1,
			'medidasid'                => 1,
			'envio_productosid'        => '',
			'mapa_envios'              => '',
			'consumidor_final_id'      => '',
			'cliente_modelo'           => '',

			// Clientes (WooCommerce → Perseo).
			'campo_identificacion'     => 1,
			'meta_identificacion_extra' => '',
			'permitir_pasaporte'       => 1,
			'campos_registro'          => 0,
			'exportar_clientes_registro' => 0,
			'cliente_codigocontable'   => '1.1.02.05.01',
			'cliente_gruposid'         => 1,
			'cliente_provinciasid'     => '17',
			'cliente_ciudadesid'       => '1701',
			'cliente_parroquiasid'     => '170150',
			'cliente_zonasid'          => 1,
			'cliente_rutasid'          => 1,
			'cliente_vendedoresid'     => 3,
			'cliente_cobradoresid'     => 3,
			'cliente_tarifasid'        => 1,
			'cliente_forma_pago'       => 1,
			'derivar_provincia'        => 1,

			// Clientes (Perseo → WordPress).
			'importar_clientes'        => 0,

			// Datos del cliente para facturar (de qué campo sale cada dato).
			'mapa_tipo'                => '',
			'mapa_identificacion'      => 'billing_identificacion|_wc_other/perseo-sync/identificacion',
			'mapa_identificacion_ruc'  => '',
			'mapa_razonsocial'         => 'billing_company|billing_first_name+billing_last_name',
			'mapa_razonsocial_ruc'     => '',
			'mapa_direccion'           => 'billing_address_1+billing_address_2',
			'mapa_ciudad'              => 'billing_city',
			'mapa_provincia'           => 'billing_state',
			'mapa_telefono'            => 'billing_phone',
			'mapa_email'               => 'billing_email',
			'validar_datos_checkout'   => 1,
			'datos_obligatorios'       => array( 'razonsocial', 'direccion', 'email' ),
			'permitir_consumidor_final' => 0,

			// Facturación.
			'facturar_activo'          => 0,
			'facturar_modo'            => 'manual',
			'facturar_estados'         => array( 'processing', 'completed' ),
			'facturas_desde'           => '',
			'control_existencia'       => 1,
			'registrar_cobro'          => 1,
			'estado_tras_facturar'     => '',
			'avisar_sin_stock'         => 1,
			'secuenciasid'             => '',
			'establecimiento'          => '001',
			'puntoemision'             => '001',
			'secuencial_modo'          => 'consulta',
			'proximo_secuencial'       => 1,
			'cajasid'                  => 1,
			'bancoid'                  => '',
			'sri_forma_pago'           => '20',
			'empresaid'                => '',
			'usuarioid'                => '',
			'autorizar_sri'            => 0,
			'enviar_correo_sri'        => 1,
		);
	}

	/** Comportamiento fijo: facturar y autorizar al pasar a Procesando o Completado; sin envío de pedidos. */
	const FIJOS = array(
		'facturar_modo'    => 'automatico',
		'facturar_estados' => array( 'processing', 'completed' ),
		'autorizar_sri'    => 1,
		'estados_pedido'   => array( 'on-hold', 'processing' ),
		'envio_inmediato'  => 1,
	);

	public static function todos() {
		if ( null === self::$cache ) {
			$guardado = get_option( self::OPCION, array() );
			if ( ! is_array( $guardado ) ) {
				$guardado = array();
			}
			self::$cache = array_merge( self::defaults(), $guardado, self::FIJOS );
		}
		return self::$cache;
	}

	public static function get( $clave ) {
		$todos = self::todos();
		return isset( $todos[ $clave ] ) ? $todos[ $clave ] : null;
	}

	public static function activo( $clave ) {
		return ! empty( self::todos()[ $clave ] );
	}

	public static function guardar( array $valores ) {
		update_option( self::OPCION, array_merge( self::todos(), $valores ) );
		self::limpiar_cache();
	}

	public static function limpiar_cache() {
		self::$cache = null;
	}

	public static function esta_configurado() {
		$s = self::todos();
		if ( '' === trim( (string) $s['token'] ) ) {
			return false;
		}
		return 'PC' === $s['tipo'] ? '' !== trim( (string) $s['host'] ) : '' !== trim( (string) $s['servidor'] );
	}

	/**
	 * Definición declarativa de los campos de cada pestaña del panel.
	 * Tipos: text, password, number, select, checkbox, checkboxes, textarea, date,
	 * catalogo (lista con nombres desde Perseo) y formas_pago (forma de Perseo por método de WooCommerce).
	 */
	public static function campos() {
		$estados = function_exists( 'wc_get_order_statuses' ) ? wc_get_order_statuses() : array();
		$opciones_estados = array();
		foreach ( array( 'wc-processing', 'wc-on-hold', 'wc-completed' ) as $st ) {
			if ( isset( $estados[ $st ] ) ) {
				$opciones_estados[ substr( $st, 3 ) ] = $estados[ $st ];
			}
		}

		return array(
			'conexion'  => array(
				'titulo'    => 'Conexión',
				'secciones' => array(
					array(
						'titulo' => 'Conexión con Perseo',
						'campos' => array(
							'tipo'       => array(
								'etiqueta' => 'Tipo de Perseo',
								'tipo'     => 'select',
								'opciones' => array(
									'WEB' => 'Perseo Web (en la nube)',
									'PC'  => 'Perseo PC (servidor propio)',
								),
							),
							'servidor'   => array(
								'etiqueta' => 'Servidor Perseo Web',
								'tipo'     => 'text',
								'clase'    => 'psync-solo-web',
								'ayuda'    => 'URL base del servidor de tu empresa, p. ej. <code>https://miempresa.perseo.app</code>. Es el mismo valor que aparece en el selector «Servidor» del plugin oficial. Sin <code>/api</code> al final.',
							),
							'protocolo'  => array(
								'etiqueta' => 'Protocolo (Perseo PC)',
								'tipo'     => 'select',
								'clase'    => 'psync-solo-pc',
								'opciones' => array(
									'http'  => 'HTTP',
									'https' => 'HTTPS',
								),
							),
							'host'       => array(
								'etiqueta' => 'IP o dominio (Perseo PC)',
								'tipo'     => 'text',
								'clase'    => 'psync-solo-pc',
								'ayuda'    => 'IP pública o dominio del servidor donde corre Perseo PC, con puerto si aplica. P. ej. <code>190.12.34.56:8080</code>.',
							),
							'token'      => array(
								'etiqueta' => 'Token (api_key)',
								'tipo'     => 'password',
								'ayuda'    => 'El token de API que te entrega Perseo.',
							),
							'timeout'    => array(
								'etiqueta' => 'Tiempo de espera (segundos)',
								'tipo'     => 'number',
								'min'      => 10,
								'max'      => 900,
								'ayuda'    => 'Máximo que se espera una respuesta de Perseo. Súbelo si tienes miles de productos.',
							),
							'depuracion' => array(
								'etiqueta' => 'Modo depuración',
								'tipo'     => 'checkbox',
								'texto'    => 'Registrar cada llamada a la API (solo para diagnosticar; genera muchos registros).',
							),
						),
					),
				),
			),
			'catalogo'  => array(
				'titulo'    => 'Catálogo y stock',
				'secciones' => array(
					array(
						'titulo'      => 'Precios',
						'descripcion' => 'El plugin nunca crea productos: solo actualiza los que ya están en la tienda. Se reconocen por el SKU, que debe ser igual al código del producto en Perseo (en productos con variaciones, el SKU de cada variación).',
						'campos'      => array(
							'sync_productos'        => array(
								'etiqueta' => 'Actualizar precios',
								'tipo'     => 'checkbox',
								'texto'    => 'Actualizar el precio de los productos de la tienda con el de Perseo.',
								'ayuda'    => 'Perseo solo entrega los productos activos, de venta y con ecommerce «Visible». El resumen de cada pasada lista los códigos de Perseo que no tienen producto en la tienda.',
							),
							'intervalo_catalogo'    => array(
								'etiqueta' => 'Cada cuántos minutos',
								'tipo'     => 'number',
								'min'      => 5,
								'max'      => 1440,
								'ayuda'    => '1440 = una vez al día. Los productos sin cambios en Perseo no se tocan.',
							),
							'sync_impuestos'        => array(
								'etiqueta' => 'IVA',
								'tipo'     => 'checkbox',
								'texto'    => 'Asignar a cada producto el IVA que tiene en Perseo (crea en WooCommerce las clases IVA 0%, IVA 5%, IVA 15%…).',
								'ayuda'    => 'Recomendado con WooCommerce → Ajustes → Impuestos → «Sí, introduciré los precios con impuestos»: así la tienda muestra el precio total y el IVA coincide con Perseo.',
							),
							'tarifa_normal'          => array(
								'etiqueta' => 'Tarifa para precio normal',
								'tipo'     => 'select',
								'opciones' => 'tarifas',
							),
							'tarifa_rebajada'        => array(
								'etiqueta' => 'Tarifa para precio rebajado',
								'tipo'     => 'select',
								'opciones' => 'tarifas_opcional',
								'ayuda'    => 'Solo se aplica si es menor que el precio normal. Con «Ninguna», las ofertas que pongas en WooCommerce se respetan.',
							),
						),
					),
					array(
						'titulo' => 'Existencias',
						'campos' => array(
							'sync_stock'           => array(
								'etiqueta' => 'Sincronizar existencias',
								'tipo'     => 'checkbox',
								'texto'    => 'Actualizar el stock de todos los productos vinculados con las existencias de Perseo (totales, o de los almacenes indicados abajo).',
							),
							'intervalo_stock'      => array(
								'etiqueta' => 'Cada cuántos minutos',
								'tipo'     => 'number',
								'min'      => 1,
								'max'      => 1440,
								'ayuda'    => 'Mínimo 1. Para que corra de verdad cada minuto hace falta el cron del servidor (ver «Estado y registro»); sin él, WordPress solo ejecuta las tareas cuando alguien visita la tienda.',
							),
							'stock_almacenes'          => array(
								'etiqueta' => 'Stock de estos almacenes',
								'tipo'     => 'text',
								'ayuda'    => 'IDs de almacén separados por «;» (p. ej. <code>1</code> o <code>1;3</code>). Vacío = existencias totales de todos los almacenes. Usa <code>existencia_producto</code>.',
							),
							'descontar_pendientes'     => array(
								'etiqueta' => 'Reservar en la web',
								'tipo'     => 'checkbox',
								'texto'    => 'Stock web = existencias de Perseo − unidades de pedidos web aún sin facturar.',
								'ayuda'    => 'Perseo solo descuenta al facturar. Con esto la tienda online no vuelve a ofrecer una unidad ya vendida mientras espera factura. La reserva se libera al facturar desde el plugin o al marcar el pedido como facturado. Si no facturas desde el plugin, se libera cuando el pedido pasa a «Completado».',
							),
							'pedidos_reservan_perseo'  => array(
								'etiqueta' => 'Pedidos en Perseo',
								'tipo'     => 'checkbox',
								'texto'    => 'En mi Perseo, un pedido ya descuenta la disponibilidad (no reservar otra vez los pedidos enviados).',
								'ayuda'    => 'Compruébalo: crea un pedido en Perseo y mira si baja la existencia del producto. Si no baja, deja esto desmarcado.',
							),
							'reserva_dias'             => array(
								'etiqueta' => 'Reservar pedidos de los últimos (días)',
								'tipo'     => 'number',
								'min'      => 1,
								'max'      => 365,
							),
							'cancelar_en_espera_horas' => array(
								'etiqueta' => 'Cancelar impagos después de (horas)',
								'tipo'     => 'number',
								'min'      => 0,
								'max'      => 720,
								'ayuda'    => 'Pedidos «En espera» (p. ej. transferencia no confirmada) se cancelan solos y liberan la reserva. 0 = nunca.',
							),
							'cancelar_metodos'         => array(
								'etiqueta' => 'Solo para estos métodos de pago',
								'tipo'     => 'text',
								'ayuda'    => 'IDs de WooCommerce separados por comas. <code>bacs</code> = transferencia bancaria.',
							),
						),
					),
					array(
						'titulo'      => 'Excepciones: productos que Perseo no actualiza',
						'descripcion' => 'Un SKU por línea. También se marcan desde cada producto (pestaña Inventario) o variación. El SKU de un producto variable aplica a todas sus variaciones.',
						'campos'      => array(
							'excluir_precio' => array(
								'etiqueta' => 'No actualizar el precio',
								'tipo'     => 'textarea',
								'ayuda'    => 'Precio propio de la tienda online (p. ej. una promoción solo web). Sus existencias sí se actualizan. Para ofertas temporales también puedes usar el «precio rebajado» de WooCommerce: el plugin lo respeta.',
							),
							'excluir_stock'  => array(
								'etiqueta' => 'No actualizar las existencias',
								'tipo'     => 'textarea',
								'ayuda'    => 'Existencias manejadas a mano en la tienda (p. ej. presentaciones de galón que no se envían y deben seguir en 0). Su precio sí se actualiza.',
							),
						),
					),
					array(
						'titulo'      => 'Reserva en Perseo (transferencia a un almacén de reservas)',
						'descripcion' => 'Bloquea la unidad también para la tienda física: al recibir un pedido web, Perseo la mueve del almacén de la tienda a un almacén «Reservas web» (transferencia_crear). Al facturar se anula la transferencia y se factura normal; si el pedido se cancela, se devuelve.',
						'campos'      => array(
							'reserva_perseo'          => array(
								'etiqueta' => 'Reservar en Perseo',
								'tipo'     => 'checkbox',
								'texto'    => 'Crear una transferencia en Perseo por cada pedido web (En espera o Procesando).',
								'ayuda'    => 'Antes, crea en Perseo un almacén «Reservas web». Si en Perseo activas «Permitir transferencia solo si hay stock», el aviso de «ya se vendió en la tienda física» llega en el momento del pedido.',
							),
							'reserva_almacen_origen'  => array(
								'etiqueta' => 'Almacén de la tienda (origen)',
								'tipo'     => 'catalogo',
								'catalogo' => 'almacenes',
							),
							'reserva_almacen_destino' => array(
								'etiqueta' => 'Almacén de reservas (destino)',
								'tipo'     => 'catalogo',
								'catalogo' => 'almacenes',
								'opcional' => true,
								'ayuda'    => 'ID del almacén «Reservas web» (consúltalo en Facturación → Consultar IDs → Almacenes). Con la reserva activa, el stock web se calcula con el almacén de origen.',
							),
						),
					),
				),
			),
			'pedidos'   => array(
				'titulo'    => 'Pedidos y clientes',
				'secciones' => array(
					array(
						'titulo'      => 'Cómo se registran las ventas web en Perseo',
						'descripcion' => 'Las listas vienen de tu Perseo. Si en Perseo hay una sola opción, el plugin la elige solo.',
						'campos'      => array(
							'mapa_formas_pago'     => array(
								'etiqueta' => 'Forma de pago de cada método',
								'tipo'     => 'formas_pago',
								'ayuda'    => 'Con qué forma de pago de Perseo se registra el cobro de cada método de pago de la tienda. Las de tipo «depósito / transferencia» van a una cuenta bancaria (la del método o, si el cliente puede depositar en varias, la que elijas en cada pedido). Las de tarjeta y efectivo van a la caja (pestaña Facturación). Solo aparecen los métodos de pago activos en WooCommerce.',
							),
							'forma_pago_empresaid' => array(
								'etiqueta' => 'Cualquier otro método',
								'tipo'     => 'catalogo',
								'catalogo' => 'formas',
								'ayuda'    => 'Para métodos de pago que no estén en la lista de arriba.',
							),
							'almacenesid'          => array(
								'etiqueta' => 'Bodega',
								'tipo'     => 'catalogo',
								'catalogo' => 'almacenes',
								'ayuda'    => 'De dónde se descuenta la mercadería vendida por la web.',
							),
							'facturadoresid'       => array(
								'etiqueta' => 'Facturador',
								'tipo'     => 'catalogo',
								'catalogo' => 'facturadores',
								'ayuda'    => 'A nombre de quién quedan facturadas las ventas web.',
							),
							'vendedoresid'         => array(
								'etiqueta' => 'Vendedor',
								'tipo'     => 'catalogo',
								'catalogo' => 'vendedores',
								'ayuda'    => 'A qué vendedor se asignan las ventas web.',
							),
							'centros_costosid'     => array(
								'etiqueta' => 'Centro de costos',
								'tipo'     => 'catalogo',
								'catalogo' => 'centros',
							),
							'tarifasid_pedido'     => array(
								'etiqueta' => 'Lista de precios',
								'tipo'     => 'catalogo',
								'catalogo' => 'tarifas',
								'ayuda'    => 'La tarifa con la que se registran las ventas (normalmente la de venta al público).',
							),
							'consumidor_final_id'  => array(
								'etiqueta' => 'Consumidor final',
								'tipo'     => 'text',
								'despues'  => array( 'Psync_Catalogos', 'resumen_consumidor_final' ),
								'ayuda'    => 'Se detecta solo (el cliente con identificación 9999999999999). Se usa en compras sin cédula, hasta $50.',
							),
							'envio_productosid'    => array(
								'etiqueta' => 'Servicio de envío por defecto',
								'tipo'     => 'text',
								'despues'  => array( 'Psync_Catalogos', 'resumen_envio' ),
								'ayuda'    => 'Código en Perseo para los envíos que no tengan uno propio en la tabla de abajo. Vacío = esos envíos no se pueden facturar (avisa en el pedido).',
							),
							'mapa_envios'          => array(
								'etiqueta' => 'Envíos',
								'tipo'     => 'envios',
								'ayuda'    => 'Cada método de envío de tus zonas (WooCommerce → Ajustes → Envío) con el código de su servicio en Perseo. La factura lleva ese servicio con el valor cobrado al cliente. Los servicios deben tener ecommerce «Visible» en Perseo para encontrarlos por código.',
							),
						),
					),
					array(
						'titulo'      => 'Clientes nuevos',
						'descripcion' => 'Cuando compra alguien que no está en Perseo, el plugin lo crea con su cédula/RUC, nombre, dirección, teléfono y correo. El resto (cuenta contable, grupo, zona, vendedor, cobrador) se copia de un cliente que ya existe en Perseo, para que quede igual que los que crean ustedes.',
						'campos'      => array(
							'cliente_modelo'    => array(
								'etiqueta' => 'Copiar la configuración de',
								'tipo'     => 'text',
								'despues'  => array( 'Psync_Catalogos', 'resumen_cliente_modelo' ),
								'ayuda'    => 'Cédula/RUC o ID de un cliente de Perseo. Vacío = el «Consumidor final».',
							),
							'derivar_provincia' => array(
								'etiqueta' => 'Provincia y ciudad',
								'tipo'     => 'checkbox',
								'texto'    => 'Tomarlas de la dirección de facturación del cliente.',
								'ayuda'    => 'Si no, se usan las de la pestaña «Avanzado».',
							),
						),
					),
					array(
						'titulo'      => 'Pedidos en Perseo',
						'descripcion' => 'Los pedidos de estos métodos de pago se envían a Perseo apenas llegan, para que también se puedan facturar desde Perseo. Nunca se facturan dos veces: si se facturan en Perseo, la tienda lo detecta y no vuelve a facturar; si se facturan desde la tienda, el pedido se elimina de Perseo.',
						'campos'      => array(
							'enviar_pedidos'              => array(
								'etiqueta' => 'Enviar pedidos',
								'tipo'     => 'checkbox',
								'texto'    => 'Enviar a Perseo, en cuanto llegan, los pedidos pagados con estos métodos.',
							),
							'pedidos_metodos'             => array(
								'etiqueta' => 'Métodos de pago',
								'tipo'     => 'checkboxes',
								'opciones' => 'metodos_pago',
								'ayuda'    => 'Normalmente transferencia y contra reembolso: los que se cobran después de recibir el pedido.',
							),
							'eliminar_pedido_al_facturar' => array(
								'etiqueta' => 'Al facturar desde la tienda',
								'tipo'     => 'checkbox',
								'texto'    => 'Eliminar el pedido de Perseo, para que nadie lo vuelva a facturar allá.',
							),
							'cod_en_espera'               => array(
								'etiqueta' => 'Contra reembolso',
								'tipo'     => 'checkbox',
								'texto'    => 'Dejar los pedidos contra reembolso «En espera» hasta que se cobren.',
								'ayuda'    => 'WooCommerce los pone en «Procesando» al recibirlos, y se facturarían antes de cobrar.',
							),
						),
					),
					array(
						'titulo' => 'Clientes de Perseo → WordPress',
						'campos' => array(
							'importar_clientes' => array(
								'etiqueta' => 'Importar clientes',
								'tipo'     => 'checkbox',
								'texto'    => 'Crear cuentas de cliente en WordPress para los clientes de Perseo que tengan correo (con contraseña aleatoria y sin enviarles correo).',
								'ayuda'    => 'Normalmente no hace falta: los clientes de la tienda se crean en Perseo con su primer pedido.',
							),
						),
					),
				),
			),
			'datos'       => array(
				'titulo'    => 'Datos del cliente',
				'secciones' => array(
					array(
						'titulo'      => 'De qué campo del formulario sale cada dato',
						'descripcion' => 'Se usan las CLAVES de los campos, no sus etiquetas: puedes cambiar textos, orden o diseño del formulario sin tocar esto. «|» = si está vacío, usar el siguiente; «+» = unir campos. Abajo están los campos detectados en tus pedidos.',
						'campos'      => 'mapa',
					),
					array(
						'titulo' => 'Qué es obligatorio',
						'campos' => array(
							'validar_datos_checkout'    => array(
								'etiqueta' => 'Validar en el checkout',
								'tipo'     => 'checkbox',
								'texto'    => 'No dejar terminar la compra si faltan datos para facturar (checkout clásico y por bloques).',
								'ayuda'    => 'Se valida con este mismo mapa, así que lo que se exige es exactamente lo que luego se envía a Perseo.',
							),
							'datos_obligatorios'        => array(
								'etiqueta' => 'Además de la identificación',
								'tipo'     => 'checkboxes',
								'opciones' => 'obligables',
							),
							'permitir_consumidor_final' => array(
								'etiqueta' => 'Consumidor final',
								'tipo'     => 'checkbox',
								'texto'    => 'Permitir comprar sin identificación (consumidor final) en compras de hasta $50, como permite el SRI.',
								'ayuda'    => 'Necesita el «ID de cliente Consumidor final» de la pestaña Pedidos y clientes. Sobre $50 siempre se exige cédula, RUC o pasaporte.',
							),
							'permitir_pasaporte'        => array(
								'etiqueta' => 'Pasaporte',
								'tipo'     => 'checkbox',
								'texto'    => 'Aceptar pasaportes u otras identificaciones extranjeras (alfanuméricas).',
							),
						),
					),
					array(
						'titulo'      => 'Campo «Cédula / RUC» propio del plugin',
						'descripcion' => 'Desactívalo si tu formulario ya pide la identificación con otro plugin, y apunta el mapa a ese campo.',
						'campos'      => array(
							'campo_identificacion'       => array(
								'etiqueta' => 'Campo en el checkout',
								'tipo'     => 'checkbox',
								'texto'    => 'Agregar «Cédula / RUC» al checkout (clásico: billing_identificacion; bloques: _wc_other/perseo-sync/identificacion).',
							),
							'campos_registro'            => array(
								'etiqueta' => 'Formulario de registro',
								'tipo'     => 'checkbox',
								'texto'    => 'Pedir cédula/RUC, teléfono y dirección al crear una cuenta en «Mi cuenta».',
							),
							'exportar_clientes_registro' => array(
								'etiqueta' => 'Crear cliente al registrarse',
								'tipo'     => 'checkbox',
								'texto'    => 'Crear el cliente en Perseo apenas se registra (si no, se crea con su primer pedido).',
							),
						),
					),
				),
			),
			'facturacion' => array(
				'titulo'    => 'Facturación',
				'secciones' => array(
					array(
						'titulo'      => 'Facturar desde WooCommerce',
						'descripcion' => 'Crea la factura en Perseo (facturas_crear). Al facturar, Perseo descuenta las existencias y la unidad deja de estar disponible en la tienda física.',
						'campos'      => array(
							'facturar_activo'      => array(
								'etiqueta' => 'Facturación',
								'tipo'     => 'checkbox',
								'texto'    => 'Facturar en Perseo y autorizar en el SRI cada pedido al pasar a «Procesando» o «Completado».',
								'ayuda'    => 'Para pasar un pedido a «Procesando» se indica en el pedido cómo se cobró (transferencia con cuenta y número de depósito, contra reembolso o pago en línea) o se marca «No facturar este pedido».',
							),
							'facturas_desde'       => array(
								'etiqueta' => 'Solo pedidos creados desde',
								'tipo'     => 'date',
								'ayuda'    => 'Los pedidos anteriores no aparecen como pendientes de factura.',
							),
							'control_existencia'   => array(
								'etiqueta' => 'Control de existencias',
								'tipo'     => 'checkbox',
								'texto'    => 'No facturar si Perseo no tiene stock suficiente (p. ej. se vendió en la tienda física). El pedido queda marcado «Sin existencias».',
							),
							'avisar_sin_stock'     => array(
								'etiqueta' => 'Aviso por correo',
								'tipo'     => 'checkbox',
								'texto'    => 'Enviar un correo al administrador cuando un pedido no se pueda facturar por falta de existencias.',
							),
							'estado_tras_facturar' => array(
								'etiqueta' => 'Después de facturar',
								'tipo'     => 'select',
								'opciones' => array(
									''          => 'No cambiar el estado del pedido',
									'completed' => 'Pasar el pedido a «Completado»',
								),
							),
						),
					),
					array(
						'titulo'      => 'Numeración, caja y banco',
						'descripcion' => 'Las listas vienen de tu Perseo. Si en Perseo hay una sola opción, el plugin la elige solo.',
						'campos'      => array(
							'secuenciasid' => array(
								'etiqueta' => 'Numeración de las facturas',
								'tipo'     => 'catalogo',
								'catalogo' => 'secuencias',
								'ayuda'    => 'Lo ideal es un punto de emisión solo para la web (p. ej. 001-002), para que no se cruce con la caja.',
							),
							'cajasid'      => array(
								'etiqueta' => 'Caja',
								'tipo'     => 'catalogo',
								'catalogo' => 'cajas',
								'ayuda'    => 'Donde se registran los cobros con tarjeta o efectivo.',
							),
							'bancoid'      => array(
								'etiqueta' => 'Cuenta bancaria por defecto',
								'tipo'     => 'catalogo',
								'catalogo' => 'bancos',
								'opcional' => true,
								'ayuda'    => 'Para los cobros por transferencia o depósito, si el método de pago no tiene su propia cuenta (Pedidos y clientes) y no se eligió otra en el pedido.',
							),
						),
					),
					array(
						'titulo' => 'SRI',
						'campos' => array(
							'enviar_correo_sri' => array(
								'etiqueta' => 'Correo al cliente',
								'tipo'     => 'checkbox',
								'texto'    => 'Que Perseo envíe la factura autorizada al correo del cliente.',
							),
						),
					),
				),
			),
			'avanzado'    => array(
				'titulo'    => 'Avanzado',
				'secciones' => array(
					array(
						'titulo'      => 'Datos del producto que Perseo puede sobrescribir',
						'descripcion' => 'Cuidado: lo que marques aquí reemplaza en tus productos de la tienda lo que hayas escrito en WooCommerce (nombre, descripción, categorías o imágenes). Para actualizar solo precios y existencias, deja todo desmarcado. El plugin nunca crea ni borra productos.',
						'campos'      => array(
							'actualizar_campos'      => array(
								'etiqueta' => 'Perseo también manda en',
								'tipo'     => 'checkboxes',
								'opciones' => array(
									'nombre'      => 'Nombre',
									'descripcion' => 'Descripción (ficha técnica)',
									'categorias'  => 'Categoría',
									'imagenes'    => 'Imágenes',
								),
								'ayuda'    => 'El precio se actualiza siempre (salvo los productos en Excepciones).',
							),
							'sync_categorias'        => array(
								'etiqueta' => 'Categorías de Perseo',
								'tipo'     => 'checkbox',
								'texto'    => 'Crear categorías de producto a partir de Perseo y asignarlas (junto a las tuyas).',
								'ayuda'    => 'Solo tiene efecto si además marcas «Categoría» arriba.',
							),
							'categoria_origen'       => array(
								'etiqueta' => 'Origen de la categoría',
								'tipo'     => 'select',
								'opciones' => array(
									'lineas'        => 'Línea',
									'categorias'    => 'Categoría',
									'subcategorias' => 'Subcategoría',
									'subgrupos'     => 'Subgrupo',
								),
							),
							'sync_imagenes'          => array(
								'etiqueta' => 'Imágenes de Perseo',
								'tipo'     => 'checkbox',
								'texto'    => 'Descargar las imágenes marcadas como ecommerce en Perseo y reemplazar las del producto.',
								'ayuda'    => 'Solo tiene efecto si además marcas «Imágenes» arriba. Las imágenes que subiste a mano no se borran.',
							),
							'despublicar_inactivos'  => array(
								'etiqueta' => 'Productos inactivos',
								'tipo'     => 'checkbox',
								'texto'    => 'Pasar a borrador (ocultar de la tienda) los productos desactivados en Perseo, y volver a publicarlos si se reactivan.',
							),
						),
					),
					array(
						'titulo'      => 'Respaldo para clientes nuevos',
						'descripcion' => 'Se usan si no se encuentra el cliente modelo de «Pedidos y clientes», y para lo que Perseo no informa del modelo (ruta, tarifa, forma de pago).',
						'campos'      => array(
							'cliente_codigocontable' => array(
								'etiqueta' => 'Cuenta contable',
								'tipo'     => 'text',
							),
							'cliente_gruposid'       => array(
								'etiqueta' => 'Grupo',
								'tipo'     => 'catalogo',
								'catalogo' => 'grupos',
							),
							'cliente_zonasid'        => array(
								'etiqueta' => 'Zona',
								'tipo'     => 'catalogo',
								'catalogo' => 'zonas',
							),
							'cliente_rutasid'        => array(
								'etiqueta' => 'Ruta',
								'tipo'     => 'catalogo',
								'catalogo' => 'rutas',
							),
							'cliente_vendedoresid'   => array(
								'etiqueta' => 'Vendedor',
								'tipo'     => 'catalogo',
								'catalogo' => 'vendedores',
							),
							'cliente_cobradoresid'   => array(
								'etiqueta' => 'Cobrador',
								'tipo'     => 'catalogo',
								'catalogo' => 'cobradores',
							),
							'cliente_tarifasid'      => array(
								'etiqueta' => 'Tarifa',
								'tipo'     => 'catalogo',
								'catalogo' => 'tarifas',
							),
							'cliente_forma_pago'     => array(
								'etiqueta' => 'Forma de pago',
								'tipo'     => 'catalogo',
								'catalogo' => 'formas',
							),
							'cliente_provinciasid'   => array(
								'etiqueta' => 'Provincia (código)',
								'tipo'     => 'text',
								'ayuda'    => 'Si no se toma de la dirección. 17 = Pichincha, 09 = Guayas.',
							),
							'cliente_ciudadesid'     => array(
								'etiqueta' => 'Ciudad (código)',
								'tipo'     => 'text',
								'ayuda'    => '1701 = Quito, 0901 = Guayaquil.',
							),
							'cliente_parroquiasid'   => array(
								'etiqueta' => 'Parroquia (código)',
								'tipo'     => 'text',
								'ayuda'    => '170150 = Quito, 090150 = Guayaquil.',
							),
						),
					),
					array(
						'titulo' => 'Facturas',
						'campos' => array(
							'secuencial_modo'    => array(
								'etiqueta' => 'Número de factura',
								'tipo'     => 'select',
								'opciones' => array(
									'consulta' => 'Siguiente de la numeración en Perseo — recomendado',
									'local'    => 'Contador propio del plugin',
								),
							),
							'establecimiento'    => array(
								'etiqueta' => 'Establecimiento',
								'tipo'     => 'text',
								'ayuda'    => 'Solo con contador propio.',
							),
							'puntoemision'       => array(
								'etiqueta' => 'Punto de emisión',
								'tipo'     => 'text',
								'ayuda'    => 'Solo con contador propio.',
							),
							'proximo_secuencial' => array(
								'etiqueta' => 'Próximo secuencial',
								'tipo'     => 'number',
								'min'      => 1,
								'max'      => 999999999,
								'ayuda'    => 'Solo con contador propio.',
							),
							'registrar_cobro'      => array(
								'etiqueta' => 'Cobro',
								'tipo'     => 'checkbox',
								'texto'    => 'Registrar el cobro en la factura (el pedido ya está pagado). Desmarcado = factura a crédito.',
							),
							'sri_forma_pago'     => array(
								'etiqueta' => 'Forma de pago SRI de respaldo',
								'tipo'     => 'select',
								'opciones' => Psync_Sync_Facturas::FORMAS_PAGO_SRI,
								'ayuda'    => 'Normalmente se toma de la forma de pago de Perseo.',
							),
							'medidasid'          => array(
								'etiqueta' => 'Unidad de medida de respaldo',
								'tipo'     => 'catalogo',
								'catalogo' => 'medidas',
								'ayuda'    => 'Normalmente se usa la unidad de venta de cada producto en Perseo.',
							),
							'empresaid'          => array(
								'etiqueta' => 'empresaid',
								'tipo'     => 'text',
								'ayuda'    => 'Solo si tu Perseo lo exige.',
							),
							'usuarioid'          => array(
								'etiqueta' => 'usuarioid',
								'tipo'     => 'text',
								'ayuda'    => 'Solo si tu Perseo lo exige.',
							),
						),
					),
					array(
						'titulo' => 'Tarifas sin precio con IVA',
						'campos' => array(
							'precios_perseo_con_iva' => array(
								'etiqueta' => 'Las tarifas de Perseo',
								'tipo'     => 'select',
								'opciones' => array(
									'0' => 'No incluyen IVA (recomendado por Perseo)',
									'1' => 'Ya incluyen IVA',
								),
								'ayuda'    => 'Solo se usa si tu Perseo no envía «precioiva» en las tarifas. Normalmente lo envía y el precio con IVA se toma exacto.',
							),
						),
					),
				),
			),
		);
	}

	/** Opciones calculadas para campos de selección múltiple. */
	public static function opciones( $tipo ) {
		if ( 'metodos_pago' === $tipo ) {
			$res = array();
			foreach ( Psync_Catalogos::metodos_woo() as $id => $info ) {
				$res[ $id ] = $info[0] . ( $info[1] ? '' : ' (desactivado)' );
			}
			return $res;
		}
		if ( 'obligables' === $tipo ) {
			return Psync_Datos_Cliente::obligables();
		}
		if ( 'estados_pago' === $tipo && function_exists( 'wc_get_order_statuses' ) ) {
			$res = array();
			foreach ( array( 'wc-on-hold', 'wc-processing', 'wc-completed' ) as $st ) {
				$todos = wc_get_order_statuses();
				if ( isset( $todos[ $st ] ) ) {
					$res[ substr( $st, 3 ) ] = $todos[ $st ];
				}
			}
			unset( $res['on-hold'] ); // Un pedido «En espera» todavía no está pagado.
			return $res;
		}
		return array();
	}

	/** Campos de una sección (la sección del mapa se arma con Psync_Datos_Cliente::campos()). */
	public static function campos_de_seccion( array $seccion ) {
		if ( 'mapa' !== $seccion['campos'] ) {
			return $seccion['campos'];
		}
		$res = array();
		foreach ( Psync_Datos_Cliente::campos() as $k => $c ) {
			$res[ 'mapa_' . $k ] = array(
				'etiqueta' => $c[0],
				'tipo'     => 'mapa',
				'ayuda'    => $c[1] . ( '' !== $c[2] ? ( '' !== $c[1] ? ' ' : '' ) . 'Por defecto: <code>' . esc_html( $c[2] ) . '</code>' : '' ),
			);
		}
		return $res;
	}

	/**
	 * Limpia los valores enviados desde una pestaña y los combina con lo guardado.
	 */
	public static function sanear( $entrada, $pestana ) {
		$actual = self::todos();
		$campos = self::campos();
		if ( ! isset( $campos[ $pestana ] ) || ! is_array( $entrada ) ) {
			return $actual;
		}
		foreach ( $campos[ $pestana ]['secciones'] as $seccion ) {
			foreach ( self::campos_de_seccion( $seccion ) as $clave => $def ) {
				$valor = isset( $entrada[ $clave ] ) ? $entrada[ $clave ] : null;
				switch ( $def['tipo'] ) {
					case 'checkbox':
						$actual[ $clave ] = empty( $valor ) ? 0 : 1;
						break;
					case 'checkboxes':
						$opciones_def     = is_array( $def['opciones'] ) ? $def['opciones'] : self::opciones( $def['opciones'] );
						$permitidos       = array_keys( $opciones_def );
						$valor            = is_array( $valor ) ? array_map( 'sanitize_key', $valor ) : array();
						$actual[ $clave ] = array_values( array_intersect( $valor, $permitidos ) );
						break;
					case 'number':
						$n = is_numeric( $valor ) ? (int) $valor : (int) self::defaults()[ $clave ];
						if ( isset( $def['min'] ) ) {
							$n = max( (int) $def['min'], $n );
						}
						if ( isset( $def['max'] ) ) {
							$n = min( (int) $def['max'], $n );
						}
						$actual[ $clave ] = $n;
						break;
					case 'textarea':
						$actual[ $clave ] = sanitize_textarea_field( (string) $valor );
						break;
					case 'catalogo':
						$actual[ $clave ] = trim( sanitize_text_field( (string) $valor ) );
						break;
					case 'envios':
						$lineas = array();
						foreach ( ( is_array( $valor ) ? $valor : array() ) as $metodo => $codigo ) {
							$metodo = preg_replace( '/[^a-z0-9_:\-]/i', '', (string) $metodo );
							$codigo = trim( sanitize_text_field( (string) $codigo ) );
							if ( '' !== $metodo && '' !== $codigo ) {
								$lineas[] = $metodo . '=' . $codigo;
							}
						}
						$actual[ $clave ] = implode( "\n", $lineas );
						break;
					case 'formas_pago':
						// metodo => forma desde los desplegables; se conservan el código SRI y el banco que hubiera por línea.
						if ( is_string( $valor ) ) { // Sin conexión con Perseo se edita como texto.
							$actual[ $clave ] = sanitize_textarea_field( $valor );
							break;
						}
						$previo = Psync_Catalogos::mapa_leer( isset( $actual[ $clave ] ) ? $actual[ $clave ] : '' );
						foreach ( ( is_array( $valor ) ? $valor : array() ) as $metodo => $fila ) {
							$metodo  = sanitize_text_field( (string) $metodo );
							$fila    = is_array( $fila ) ? $fila : array( 'forma' => $fila );
							$solo    = function ( $k ) use ( $fila ) {
								return isset( $fila[ $k ] ) ? preg_replace( '/[^0-9]/', '', (string) $fila[ $k ] ) : '';
							};
							$forma   = $solo( 'forma' );
							if ( '' === $forma ) {
								unset( $previo[ $metodo ] );
								continue;
							}
							$tipo    = Psync_Catalogos::tipo_forma( $forma );
							$igual   = isset( $previo[ $metodo ] ) && $previo[ $metodo ][0] === $forma;
							$previo[ $metodo ] = array(
								$forma,
								$igual ? $previo[ $metodo ][1] : '', // Código SRI (solo si se escribió a mano antes).
								'DP' === $tipo ? $solo( 'banco' ) : '',
								'TA' === $tipo ? $solo( 'tarjeta' ) : '',
							);
						}
						$actual[ $clave ] = Psync_Catalogos::mapa_texto( $previo );
						break;
					case 'mapa':
						$actual[ $clave ] = trim( preg_replace( '/\s*([|+])\s*/', '$1', preg_replace( '#[^A-Za-z0-9_\-/|+. ]#', '', (string) $valor ) ) );
						break;
					case 'date':
						$valor            = sanitize_text_field( (string) $valor );
						$actual[ $clave ] = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $valor ) ? $valor : '';
						break;
					case 'password':
						// Un campo de contraseña vacío conserva el token guardado.
						$valor = trim( sanitize_text_field( (string) $valor ) );
						if ( '' !== $valor ) {
							$actual[ $clave ] = $valor;
						}
						break;
					default:
						$valor = trim( sanitize_text_field( (string) $valor ) );
						if ( 'servidor' === $clave && '' !== $valor ) {
							$valor = esc_url_raw( preg_match( '#^https?://#i', $valor ) ? $valor : 'https://' . $valor );
						}
						$actual[ $clave ] = $valor;
				}
			}
		}
		return $actual;
	}
}
