=== Perseo Sync para WooCommerce ===
Requires at least: 6.0
Requires PHP: 7.4
WC requires at least: 7.1
WC tested up to: 11.2
Stable tag: 1.4.2
License: GPLv2 or later

Conecta WooCommerce con el sistema contable Perseo (Web o PC) usando su API.
Plugin independiente, no afiliado a Perseo Soft S.A.

== Qué sincroniza ==

De Perseo a WooCommerce (solo a los productos que ya existen en la tienda; el plugin nunca crea productos):
* Precio normal y rebajado (por tarifa), con o sin IVA según cómo muestre la tienda los precios.
* IVA de cada producto (clases IVA 0 %, 5 %, 15 %…).
* Existencias: proceso propio y frecuente (totales o de los almacenes que elijas).
* Los productos se reconocen por el SKU = código del producto en Perseo (en productos con variaciones, el SKU de cada variación).
* Pestaña «Avanzado» (todo apagado por defecto): nombre, descripción, categorías, imágenes y ocultar productos desactivados en Perseo.
* Clientes (opcional).

De WooCommerce a Perseo:
* Pedidos, con el cliente real de Perseo (buscado o creado por cédula/RUC), los precios cobrados, los descuentos de cupones y el envío.
* Facturas (facturas_crear) con el cobro registrado y autorizadas en el SRI (facturas_autorizar), en un solo paso al pasar el pedido a «Procesando» o «Completado».
* Clientes nuevos (al registrarse o con su primer pedido).
* Reservas de stock (opcional): transferencia al almacén «Reservas web» mientras el pedido espera factura.

== Excepciones: productos que Perseo no actualiza ==

* No actualizar el precio: para un precio especial solo en la tienda online. Las existencias sí se actualizan.
* No actualizar las existencias: para productos cuyo stock manejas a mano (p. ej. presentaciones de galón que no se envían y deben quedar en 0). El precio sí se actualiza.
* Se marcan en cada producto (pestaña Inventario) o variación, o pegando los SKU en Catálogo y stock → Excepciones. Al final de esa pestaña hay una tabla con todos los productos en excepción.
* El mismo SKU puede tener un precio online y otro en la tienda física: la factura de un pedido web se emite con el precio cobrado en la web.

== Datos del cliente para facturar (pestaña «Datos del cliente») ==

Qué se envía a Perseo y de dónde sale cada dato:

* Tipo de identificación (C cédula, R RUC, P pasaporte, F consumidor final): de un campo del formulario si lo hay; si no, se deduce del número.
* Cédula / RUC / pasaporte: obligatoria en facturas de más de $50 (Decreto Ejecutivo 586, 2022).
* Nombres o razón social, dirección, ciudad, provincia, teléfono y correo (al correo llega la factura electrónica).

El mapa usa CLAVES de campos, no etiquetas, así que puedes cambiar textos, orden o diseño del formulario sin tocarlo:
* «|» = si el campo está vacío, usar el siguiente: billing_company|billing_first_name+billing_last_name
* «+» = unir campos: billing_address_1+billing_address_2
* Sirven campos estándar (billing_phone), metas de otros plugins (_billing_ruc) y campos del checkout por bloques (_wc_other/namespace/campo).
* Si el formulario pide el RUC y la razón social en campos aparte, se indican en «RUC (si va en un campo aparte)» y «Razón social (si es RUC)».
* Si tus pedidos usan los campos del formulario FWS (_billing_tipo_id, _billing_numero_id, _billing_ruc, _billing_razon_social), el panel lo detecta y lo configura con un botón.

Protecciones:
* Validación en el checkout (clásico y por bloques) con el mismo mapa: si falta un dato obligatorio, el cliente no puede terminar la compra. Si elige RUC, debe ingresar un RUC válido.
* Ficha congelada: al crearse el pedido se guarda una copia de los datos. Pedidos y facturas usan esa copia, así que cambiar el formulario o el mapa después no altera pedidos ya hechos. Se puede corregir desde el pedido antes de facturar; con factura emitida queda bloqueada.
* Vista previa: elige un pedido real y ve qué valor se enviaría en cada dato.
* Si cambias el formulario: revisa la tabla «Campos encontrados en tus últimos pedidos», ajusta el mapa y usa «Probar el mapa con un pedido».

Importante: si el cliente ya existe en Perseo (misma cédula/RUC), Perseo usa los datos que tiene guardados (nombre, correo). El plugin no los edita solo (clientes_editar reemplazaría también tarifa, ruta y forma de pago del cliente): si el correo o el nombre del pedido no coinciden, lo avisa en el pedido para que los corrijas en Perseo.

== Facturación y reservas de stock ==

Perseo descuenta existencias al FACTURAR. Para que la tienda física no venda una unidad ya pagada en la web hay tres capas, que se pueden combinar:

* Reserva en Perseo (recomendada; Catálogo y stock → «Reserva en Perseo»): al recibir el pedido (En espera o Procesando) el plugin crea una transferencia (transferencia_crear) del almacén de la tienda a un almacén «Reservas web». La tienda física deja de verla disponible al instante. Al facturar, se anula la transferencia y se factura desde la tienda; si el pedido se cancela, se anula (o se crea la transferencia inversa). Si en Perseo está activo «Permitir transferencia solo si hay stock», el aviso de «ya se vendió en la tienda física» llega en el momento del pedido.
* Facturar en cuanto se confirma el pago. Con el modo automático, al marcar la transferencia como recibida (Procesando) la factura se crea en Perseo al instante.
* Mientras un pedido no se factura ni se reserva en Perseo, la web lo reserva: stock web = existencias de Perseo − unidades de pedidos web sin facturar. La tienda online no vuelve a vender esa unidad aunque Perseo la siga mostrando.
* Si la tienda física vendió la unidad antes de facturar, el plugin no factura: marca el pedido «Sin existencias en Perseo», avisa por correo y lo muestra en rojo para que lo resuelvas con el cliente.
* La pestaña «Facturas y reservas» lista los pedidos por facturar (con botón «Facturar»), las facturas emitidas (con su RIDE en PDF) y las unidades reservadas por la web, para consultarlas desde la tienda física.
* Opcional: cancelar automáticamente las transferencias no confirmadas después de N horas, para liberar la reserva.

Configuración (pestaña Facturación):
1. Usa «Consultar IDs en Perseo» para ver tus secuencias, cajas y formas de pago.
2. Indica la secuencia y la caja. El número de factura es el «numeroactual» de la secuencia + 1 (secuencias_consulta), con su establecimiento y punto de emisión. Lo ideal es un punto de emisión propio para la web.
3. En «Pedidos y clientes → Forma de pago por método», indica la forma de pago de Perseo: bacs=5 (Depósito), cod=1 (Efectivo). El código SRI y el tipo se leen de Perseo (formapagoempresa_consulta). Para depósitos/transferencias indica también el «Banco para transferencias» (bancos_consulta): según la documentación, esos cobros van con banco, no con caja.
4. Haz un pedido de prueba, indica en el pedido cómo se cobró, pásalo a «Procesando» y revisa la factura en Perseo antes de abrir la tienda.
5. Si ya facturaste pedidos antiguos, usa «Marcar pedidos anteriores como facturados» para que no reserven stock.

Si vienes del plugin FWS: misma idea (factura al confirmarse el pago, columna «Pendiente/Emitida», aviso de pendientes, reintento y marcado manual), pero contra Perseo y con reserva de stock.

== Requisitos ==

* WooCommerce activo.
* Perseo Web o Perseo PC con la API habilitada y un token (api_key).

== Instalación ==

1. Plugins → Añadir nuevo → Subir plugin → elige perseo-sync.zip → Activar.
2. Si tienes el plugin oficial «Perseo Software», DESACTÍVALO. Con los dos activos los pedidos se enviarían dos veces.
3. Ve a «Perseo Sync» en el menú del escritorio.

== Configuración recomendada (en este orden) ==

1. Conexión: elige Perseo Web (URL del servidor, p. ej. https://miempresa.perseo.app) o Perseo PC (IP:puerto) y pega el token. Guarda y pulsa «Probar conexión».
2. WooCommerce → Ajustes → General: activa los impuestos. En la pestaña Impuestos, elige si introduces los precios con o sin IVA (el plugin toma «precio» o «precioiva» de cada tarifa de Perseo según eso).
3. Catálogo y stock: activa «Actualizar precios» e «IVA», elige la tarifa de precio normal y marca en Excepciones los productos con precio o stock propio. En «Estado y registro», pulsa «Ejecutar ahora» en Impuestos y luego en Productos.
4. Revisa algunos productos. Si todo está bien, activa Existencias.
5. Pedidos y clientes: revisa las formas de pago de cada método, la bodega, el facturador y el vendedor (listas con los nombres de Perseo) y escribe el código del servicio de envío.
6. Haz un pedido de prueba y revisa en Perseo que llegó bien (cliente, precios, IVA y totales).

== Si vienes del plugin oficial ==

* Se reconocen los productos que ya creó (meta PERSEOID), sus categorías y los clientes (PerseoIdentificacion): no se duplica nada.
* Solo se envían pedidos creados desde la fecha de activación (ajustable en «Solo pedidos creados desde»). Los que el oficial ya marcó como enviados se respetan.
* Las imágenes antiguas del oficial se reemplazan la primera vez que se sincronizan las imágenes de cada producto.

== Qué conviene verificar con tu Perseo real ==

Las llamadas siguen la documentación oficial de la API de Perseo (colección Postman). Aun así, conviene confirmar con tu servidor:
* Numeración: que «numeroactual» de secuencias_consulta sea el último número emitido (el plugin usa numeroactual + 1). Si choca con otra factura, el plugin vuelve a leer la secuencia y reintenta una vez.
* Depósitos: el «Banco para transferencias» (bancoid) y que el cobro quede asociado a la factura.
* Reserva en Perseo: crea antes el almacén «Reservas web» y revisa en Administración → Productos los parámetros «En Transferencias Generar Ingreso Automáticamente» (si está activo, la transferencia queda aprobada y no se puede anular: se factura desde el almacén de reservas y, si se cancela, se hace la inversa) y «Permitir Transferencia Solo si Hay Stock» (activo = aviso inmediato de falta de stock).
* empresaid y usuarioid: la documentación los muestra en pedidos y transferencias; si tu Perseo los exige, indícalos en Facturación.
* Si activas «Provincia según la dirección», confirma con un pedido de prueba los códigos de provincia, ciudad y parroquia (se toman de consulta_ciudades).
* Los IDs por defecto (facturador, almacén, vendedor, tarifa, unidad, grupo/zona/ruta del cliente); ajústalos si tu empresa usa otros.
* Si en tu Perseo los pedidos descuentan disponibilidad: crea un pedido de prueba en Perseo y mira la existencia del producto.

== Tareas programadas ==

Usa Action Scheduler de WooCommerce (historial en WooCommerce → Estado → Acciones programadas, buscar «psync»). En tiendas con poco tráfico, para que las tareas corran a tiempo, conviene un cron real del servidor:

    */5 * * * * cd /ruta/a/wordpress && wp action-scheduler run --quiet

== WP-CLI ==

    wp perseo probar
    wp perseo sync impuestos|categorias|productos|stock|clientes|pedidos|facturas [--forzar]
    wp perseo pedido <id>
    wp perseo facturar <id>
    wp perseo autorizar <id>
    wp perseo reservas
    wp perseo imagenes <id_producto>
    wp perseo estado

== Para desarrolladores ==

Filtros:
* psync_payload_pedido ( $pedido, WC_Order $order, $cliente ): modifica el pedido antes de enviarlo.
* psync_payload_factura ( $factura, WC_Order $order, $cliente ): modifica la factura antes de enviarla.
* psync_payload_cliente ( $cliente, $datos ): modifica el cliente antes de crearlo.
* psync_identificacion_pedido ( $ident, WC_Order $order ): toma la cédula/RUC de otro plugin.
* psync_presupuesto_segundos ( 240 ): tiempo por tanda de la sincronización de productos.
* psync_sslverify ( true, $url ): desactiva la verificación SSL para un Perseo PC con certificado propio.

Metas: productos PERSEOID / PERSEOCODPROD / PERSEOPORCIVA; usuarios PerseoIdentificacion / PerseoID / PerseoCodigo; pedidos _billing_identificacion, _psync_* (pedido) y _psync_factura_* (estado, número, ID, SRI).

== Registro de cambios ==

= 1.4.2 =
* Envíos: en Pedidos y clientes → Envíos, cada método de envío de las zonas de WooCommerce se asocia al código de su servicio en Perseo (p. ej. TRA-001). La factura lleva ese servicio con el valor cobrado al cliente, desglosando el IVA del servicio en Perseo.
* Si un envío cobrado no tiene servicio asignado, la factura no se emite y el pedido indica qué falta (antes se facturaba sin el envío).

= 1.4.1 =
* Los pedidos por transferencia y contra reembolso (métodos configurables) se envían solos a Perseo en cuanto llegan, para poder facturarlos también desde Perseo.
* Sin doble factura: si el pedido se factura en Perseo, la tienda lo detecta (pedidos_consulta → documentosid), lo marca «Facturado en Perseo» con su número y no lo factura otra vez; si se factura desde la tienda, el pedido se elimina de Perseo (pedidos_eliminar).
* Contra reembolso queda «En espera» hasta cobrarse (WooCommerce lo ponía en «Procesando» y se facturaba antes de cobrar).

= 1.4.0 =
Flujo de facturación simplificado:
* Cada pedido se factura y se autoriza en el SRI en un solo paso al pasar a «Procesando» o «Completado» (ya no hay modo manual ni paso aparte para autorizar; si el SRI no responde, el pedido muestra «Autorizar en el SRI» y se reintenta solo).
* En el pedido, «¿Cómo se cobró?»: transferencia o depósito (cuenta y número de depósito obligatorios), contra reembolso, pagado en línea (PayPhone, Deuna…) o «No facturar este pedido». Una transferencia sin cuenta o sin número no se deja pasar a «Procesando».
* «No facturar este pedido»: no se factura ni reserva stock.
* No se factura un pedido que no está pagado («En espera»), desde ningún botón.

= 1.3.8 =
* Campo «Número de depósito / transferencia» en el pedido (caja «Perseo»), junto a la cuenta que recibió el pago. Va a Perseo como número de comprobante del cobro.
* Opción en Facturación para no facturar transferencias sin ese número.

= 1.3.7 =
* Formas de pago: cada método de pago tiene su cuenta bancaria (depósitos, transferencias, Deuna) o su tarjeta (tarjetas_consulta: Visa, Mastercard…) para el cobro en Perseo.
* Varias cuentas para transferencias: en cada pedido se elige «Cuenta que recibió el pago» (se guarda con «Actualizar» o viaja con el botón «Facturar en Perseo»). Prioridad: la del pedido, la del método y la de por defecto.
* Deuna y los métodos de transferencia se asignan solos a «Depósito»; las pasarelas en línea, a «Tarjeta».

= 1.3.6 =
* Las existencias vinculan por SKU por su cuenta: ya no esperan a la sincronización de precios (que puede correr una vez al día).
* Si ningún SKU coincide, el mensaje lo dice y muestra ejemplos de códigos de Perseo para comparar.

= 1.3.5 =
* Pedidos y Facturación con listas desplegables que vienen de Perseo, con nombres: numeración de facturas, caja, cuenta bancaria, bodega, facturador, vendedor, centro de costos, tarifa y formas de pago. Si en Perseo hay una sola opción, se elige sola; si el valor guardado no existe en Perseo, se avisa.
* Formas de pago: una lista por cada método de pago de la tienda, asignada sola por tipo (transferencia → depósito, contra entrega → efectivo, pasarelas → tarjeta).
* Consumidor final detectado solo (identificación 9999999999999).
* Producto de envío por su código en Perseo (p. ej. TRANSPORTE), con su IVA.
* Clientes nuevos: cuenta contable, grupo, zona, vendedor y cobrador se copian de un cliente existente de Perseo (por defecto, el Consumidor final). Los valores fijos pasan a «Avanzado» como respaldo, junto con la numeración propia, empresaid y usuarioid.
* Aviso si un método de pago se registra como depósito y falta la cuenta bancaria.

= 1.3.4 =
* Franja de estado arriba de todas las pestañas: última revisión de existencias, precios y facturas («hace 3 min»), último cambio real de stock, próxima ejecución, aviso si va atrasada y botón «Actualizar ahora».
* Indicador «Perseo: stock hace N min» en la barra superior del escritorio (con ⚠ si falló o va atrasada).
* «Actualizar ahora» de existencias se ejecuta en el momento y muestra el resultado.

= 1.3.3 =
* Se elimina la creación de productos: el plugin solo actualiza los productos que ya están en la tienda (por SKU). Ya no hay ningún ajuste que pueda llenar la tienda con el catálogo de Perseo.
* Nueva pestaña «Avanzado»: nombre, descripción, categorías, imágenes y ocultar inactivos, todo apagado por defecto. «Catálogo y stock» queda con precios, IVA, existencias, excepciones y reservas.

= 1.3.2 =
* Excepciones por producto, en dos listas independientes: «No actualizar el precio» (precio propio de la tienda online; el stock sí se actualiza) y «No actualizar las existencias» (stock manejado a mano, p. ej. presentaciones de galón; el precio sí se actualiza). Se marcan en cada producto o variación, o pegando SKU en Catálogo y stock. El SKU de un producto variable aplica a todas sus variaciones.
* Precios siempre con IVA cuando la tienda muestra el precio final: se usa «precioiva» de Perseo también con los impuestos de WooCommerce desactivados.
* Facturas: lo que pagó el cliente se desglosa con el IVA de cada producto en Perseo, así la factura suma exactamente lo cobrado aunque la tienda no cobre impuestos o el producto tenga otra clase de impuesto.
* Guardar ajustes o una excepción ya no reinicia las tareas programadas.

= 1.3.1 =
* «Productos nuevos → No crear»: solo se actualizan los productos que ya están en la tienda (vinculados por SKU); el resumen lista los códigos de Perseo sin producto en la tienda.
* Los productos variables no se vinculan como tales: el precio y el stock van en cada variación (SKU = código de Perseo).
* Sin tarifa de oferta se respetan las ofertas puestas en WooCommerce.
* Stock cada minuto (mínimo 1); las pasadas sin cambios no llenan el registro.

= 1.3.0 =
Revisión contra la documentación oficial de la API (Postman):
* Factura: número = numeroactual de la secuencia + 1 (con sus dígitos, establecimiento y punto de emisión), bloqueo para no repetir número y reintento si choca; cobro por depósito con bancoid (sin caja); tipo y código SRI de la forma de pago leídos de Perseo; medidasid por producto; almacén correcto en cabecera y detalle.
* Consultas sin resultados: Perseo responde «Consulta no retorno datos» (HTTP 401) o 204; ahora se tratan como lista vacía. Antes, un cliente nuevo podía fallar al buscarlo.
* Clientes: lee clientesid_nuevo y clientes_codigo de la respuesta, fechacreacion en formato AAAAMMDDhhmmss, ciudad desde consulta_ciudades y aviso si el cliente existente tiene otro correo o nombre.
* Productos: tarifas en lista con precioiva (precio exacto con IVA), booleanos JSON, detección de cambios por contenido (la API no trae fecha de sincronización), los que dejan de venir pasan a borrador.
* Stock por almacén (existencia_producto). Si no se puede leer, no se toca el stock.
* Reserva en Perseo con transferencias (transferencia_crear / transferencia_eliminar): bloquea la unidad para la tienda física desde el pedido; se anula al facturar o cancelar; reintento automático de reservas fallidas o sin stock.
* Pedidos: campos de la documentación (estado, ecommerceid, uuid, dispositivo, usuario) y tipos numéricos.

= 1.2.0 =
* Pestaña «Datos del cliente»: mapa configurable de campos (con detección de los campos de tus pedidos y preset para el formulario FWS), vista previa con un pedido real.
* Ficha de datos de facturación congelada en cada pedido y editable antes de facturar.
* Validación de datos obligatorios en el checkout clásico y por bloques, regla del SRI de consumidor final hasta $50 y control de «RUC elegido sin número de RUC».

= 1.1.0 =
* Facturación en Perseo desde WooCommerce (manual o automática), cobro, autorización SRI y RIDE.
* Reserva web de unidades de pedidos sin facturar, informe «Reservas web» y cancelación de impagos.
* Control de existencias: los pedidos que la tienda física ya vendió quedan marcados «Sin existencias».
* Interfaz al estilo FWS: caja de factura en el pedido, columna, aviso de pendientes, acción masiva y marcado manual.
* Mensajes de error de Perseo (fault/detail) legibles.

= 1.0.0 =
* Primera versión.
