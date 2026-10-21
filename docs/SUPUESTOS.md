# Supuestos adoptados

Cada vez que falta una decisión del cliente, el desarrollo **no se frena**
(`PLAN-MAESTRO.md` §1.2): se adopta el supuesto por defecto, se implementa de
forma **reversible** —configurable, nunca hardcodeado— y se anota acá.

Este archivo es para que CAMCA pueda leer, en una sola página, qué se decidió
en su nombre y qué cuesta cambiarlo. Si un supuesto resulta equivocado, la fila
dice exactamente dónde tocar.

El pendiente humano asociado a cada uno está en `PENDIENTES-HUMANOS.md`.

---

## S1 · Android o iPhone

| | |
|---|---|
| **Falta decidir** | Qué teléfonos van a usar los choferes |
| **Se asumió** | Los dos. Nada del diseño depende de Background Sync, que en iOS no existe |
| **Por qué** | Es el supuesto que sobrevive a las dos respuestas. Al revés no: si se asumiera Android y aparecen iPhones, hay que rediseñar la sincronización oportunista, no ajustarla |
| **Cómo se revierte** | No hace falta revertir nada si son Android; se puede *agregar* Background Sync como optimización sin sacar lo que ya está. Si son iPhone, lo que cambia no es código sino el procedimiento: avisar que la app hay que abrirla al menos una vez cada 7 días o Safari borra IndexedDB |
| **Lo introduce** | Fase 0, pasos 11–13 |
| **Riesgo residual** | La PWA instalada y la pestaña de Safari usan almacenamientos **distintos**: si un chofer arranca la jornada en el navegador y después instala el ícono, abre una app vacía. Por eso el aviso de instalar aparece **antes** de entrar |
| **Humano** | H9 |

## S2 · Cuántas unidades reportan GPS

| | |
|---|---|
| **Falta decidir** | Cuántas de las unidades de la cuenta de Wialon reportan posición |
| **Se asumió** | Entre 0 y N. Todo funciona sin ninguna |
| **Por qué** | El rastro de flota es la red de seguridad ante un teléfono roto, no un requisito. Si se hubiera asumido que todas reportan, el día que una no lo haga la parada quedaría sin evidencia y nadie se enteraría |
| **Cómo se revierte** | Nada que revertir: el conciliador degrada a *sólo teléfono* y **lo muestra**, en vez de simular una doble evidencia que no existe |
| **Lo introduce** | Fase 0 paso 17; se completa en F1.5 |
| **Humano** | H10 |

## S3 · Razón social en los documentos

| | |
|---|---|
| **Falta decidir** | Con qué razón social se emiten remitos y registros: CAMCA o FRAM |
| **Se asumió** | **CAMCA S.A.S., CUIT 30-71792648-6** |
| **Por qué** | Es la razón social del Presupuesto 2 y del ANR. FRAM aparece como nombre de las unidades en Wialon, pero el contrato dice CAMCA |
| **Cómo se revierte** | Una clave en `camca_priv/config.php` (`emisor.razon_social`, `emisor.cuit`, `emisor.domicilio`). Cambiarla no toca documentos ya emitidos: cada registro guarda el emisor con el que se emitió |
| **Lo introduce** | F1.2 (modelo), F1.7 (emisión) |

## S4 · Contenido exacto de R23 y R28

| | |
|---|---|
| **Falta decidir** | Qué campos lleva cada formulario y con qué nombres |
| **Se asumió** | El esquema que sale del dataset real, **versionado**: R23 v1 y R28 v1 en `db/migraciones/0010_formularios.sql` |
| **Por qué** | Es el supuesto más probable de estar equivocado —los formularios son de CAMCA, no nuestros— y por eso es el que más hace falta que sea reversible. Ver abajo |
| **Cómo se revierte** | Se carga una **versión nueva** del formulario. Nunca se edita la vigente. Un registro ya emitido apunta a la versión con la que se emitió y guarda sus valores congelados, así que agregar, sacar o renombrar un campo **no altera nada de lo emitido**. Eso está probado en `tools/prueba_formularios.php` |
| **Lo introduce** | F1.2 |
| **Humano** | H12 |

**Qué es cada uno, como se entendió:**

- **R23 — orden de trabajo planificada.** Lo que se va a hacer: cliente, sitio,
  servicio, cantidad, fecha y ruta. Se emite desde la jornada planificada, o
  sea la noche anterior, cuando el cron la materializa.
- **R28 — registro de ejecución.** Lo que efectivamente se hizo: cantidad real,
  hora de arribo y cierre, origen de la evidencia, motivo si no se hizo, fotos
  y firma. Se deriva de `parada_ejecucion`, pero **no se lee en vivo**: se
  congela al emitir (ver S4bis).

## S4bis · Un registro emitido es una foto, no una consulta

| | |
|---|---|
| **Decisión de diseño** (no falta nada del cliente, pero conviene que esté escrita) | |
| **Se decidió** | `registro.datos_json` guarda los **valores** al momento de emitir, no punteros a las tablas vivas |
| **Por qué** | Si el R28 se armara leyendo `parada_ejecucion` cada vez que se abre, corregir una cantidad tres semanas después cambiaría, en silencio, un documento que el cliente ya firmó. Un registro que cambia solo no sirve como evidencia, y el Objetivo 2 se apoya entero sobre esto |
| **Costo** | Los datos quedan duplicados. Es deliberado: es la diferencia entre un documento y una vista |

## S5 · Generación de PDF

| | |
|---|---|
| **Falta decidir** | Si hace falta PDF o alcanza con imprimir desde el navegador |
| **Se asumió** | HTML con CSS de impresión como **fuente única**, y PDF con una librería PHP chica vendorizada (FPDF o equivalente con licencia compatible), sin Composer en producción |
| **Por qué** | Hostinger compartido: no hay Composer ni binarios como `wkhtmltopdf`, y el preflight todavía no confirmó `disable_functions` |
| **Cómo se revierte** | La fuente es el HTML. Cambiar de librería de PDF no cambia el documento |
| **Lo introduce** | F1.7 |

## S6 · Factura electrónica ante ARCA

| | |
|---|---|
| **Falta decidir** | Si CAMCA quiere emitir factura electrónica desde la plataforma |
| **Se asumió** | **Fuera de alcance.** Se entrega la propuesta de facturación aprobada y la exportación contable |
| **Por qué** | El webservice WSFE necesita certificado fiscal, homologación y un ciclo de pruebas propio. No entra en las 700 h sin sacar otra cosa |
| **Cómo se revierte** | La propuesta aprobada ya tiene todo lo que pide WSFE (CUIT, tipo de comprobante, alícuotas, importes en centavos enteros). Es agregar un emisor, no rehacer el motor |
| **Lo introduce** | F3.5 |

## S7 · Proveedor de teselas del mapa

| | |
|---|---|
| **Falta decidir** | De dónde salen las teselas (las imágenes de calles) del mapa, y si CAMCA quiere contratar un proveedor |
| **Se asumió** | Dos mapas, dos respuestas. **El del chofer** (sin señal) no usa teselas: se dibuja con los datos propios. **El de la oficina** (con red) usa las de OpenStreetMap, pedidas **a demanda** por el propio servidor, guardadas en `camca_priv/teselas` y con su atribución |
| **Por qué** | El bulk download de OpenStreetMap viola su política de uso, y un PMTiles del Gran San Juan pesa 45+ MB y **ni siquiera cubre Calingasta**: por eso el teléfono no lleva teselas. La oficina es otro caso: mira el mapa con red, de a una pantalla por vez, y la pregunta que hace —¿por dónde anduvo el camión?— no se contesta sin calles. Pedir la tesela que alguien está mirando, guardarla e identificarse es exactamente el uso que esa política admite |
| **Cómo se revierte** | `mapa.teselas_url` en `camca_priv/config.php`. Vacía, el panel dibuja la flota sobre fondo liso, como antes. Con la dirección de otro proveedor (y su clave), pasa a ese sin tocar código. En el teléfono el mapa sigue detrás de un selector y **la lista sigue siendo el modo por defecto** (R8) |
| **Lo introduce** | F1.8 (el teléfono); F3.8, después del cierre (la oficina) |
| **Medido** | `node tools/corredor_teselas.mjs`: el corredor de las 6 rutas con buffer de 2 km son **1.815 teselas ≈ 25 MB** entre los zooms 12 y 16. Ese número decidió el diseño del teléfono |
| **Humano** | H13 |

**Lo que cambió al medirlo.** 25 MB no se precargan en el teléfono de un chofer:
es más que toda la app, y la cola de evidencia compite por el mismo espacio. Así
que el mapa de F1.8 **no depende de teselas**: dibuja la jornada con los datos
que ya tenemos —paradas, base, posición del GPS— en un SVG de pocos kB que
funciona sin señal desde el primer día y sin pedirle permiso a nadie.

Y además es lo que el chofer necesita: arriba del cerro la pregunta no es «¿cómo
se llama esta calle?» sino «¿dónde estoy respecto de las paradas que me faltan?».
Para eso el nombre de las calles es ruido.

**El mapa de la oficina, y lo que sigue prohibido.** La pestaña Flota del panel
sí lleva calles. Las teselas no las pide el navegador: se las pide el servidor
al proveedor (`api-src/lib/Teselas.php`), de a una, cuando alguien con sesión
está mirando ese cuadro del mapa, y la guarda para todos. Así la CSP del panel
sigue sin dejar al navegador hablar con nadie más que con su propio origen, y el
proveedor no se entera de qué mira cada persona de la oficina. La regla dura R8
sigue en pie y el código no tiene con qué violarla: no hay ninguna función que
recorra una zona para bajarla entera. Lo guardado tiene tope
(`mapa.cache_max_mb`, 200 MB por defecto) y se renueva solo.

**Lo que CAMCA tiene que saber.** Los servidores de teselas de OpenStreetMap son
de una fundación, gratuitos y **sin garantía de servicio**: le pueden cortar el
acceso a quien los use de más o sin identificarse. Para un panel con pocas
personas mirando es un uso chico y permitido. Si el mapa pasa a ser crítico para
la operación, conviene un proveedor pago (H13): es cambiar una línea de
configuración.

## S8 · Custodia de claves

| | |
|---|---|
| **Falta decidir** | Quién guarda la clave privada del backup y la de firma |
| **Se asumió** | Se generan con las herramientas de `tools/`; la custodia queda anotada como pendiente humano |
| **Por qué** | Es lo único que no se puede resolver desde el código: la clave privada **del backup** nunca puede pasar por el servidor, porque entonces quien se lleve el hosting se lleva las dos mitades. La de **firma** es la excepción, y al revés: tiene que vivir en el servidor (ver S10) |
| **Cómo se revierte** | Mientras no haya backups hechos con ella, se puede generar otro par. Después no: perder la privada vuelve ilegibles todos los backups cifrados con ella, sin excepción |
| **Lo introduce** | Fase 0 paso 18; F2.3 para la clave de firma |
| **Humano** | H6 (backup), H16 (firma) |

## S9 · Qué clase de remito emite la plataforma

| | |
|---|---|
| **Falta decidir** | Si el remito digital tiene que ser un comprobante fiscal (RG 1415, con CAI o electrónico ante ARCA) o alcanza con una constancia de servicio |
| **Se asumió** | **Constancia de servicio prestado**: «Remito de servicio. Documento no válido como factura.» No lleva CAI ni ampara traslado de bienes |
| **Por qué** | CAMCA presta un servicio en el sitio del cliente (limpieza y mantenimiento de baños químicos); no traslada mercadería del cliente. El remito fiscal de traslado aplica a bienes en tránsito. La constancia es lo que el cliente firma y lo que después respalda la factura, que es el Objetivo 2 |
| **Cómo se revierte** | La leyenda es una clave de configuración (`remito.leyenda` en `camca_priv/config.php`). Si CAMCA necesita remito fiscal para las **entregas y retiros** de unidades (que sí trasladan un bien propio), eso es otro documento con su CAI o su código ARCA, y se agrega como un tipo nuevo sin tocar este |
| **Lo introduce** | F2.1 |
| **Humano** | H15 |

**Cómo se arma, para que se entienda por qué no puede contradecir al R28.**
El remito se deriva del **R28 congelado**, no de las tablas vivas. Lleva el
número y la huella del R28 del que salió. Y sólo se emite sobre trabajo
**verificado**: alguien de la oficina tiene que haber mirado la evidencia antes
de que exista un papel que el cliente firma. `tools/prueba_remito.php` lo
comprueba campo por campo en los 12 remitos de una jornada real.

## S10 · Con qué se firma

| | |
|---|---|
| **Falta decidir** | Si el hosting tiene la extensión `sodium` de PHP (se confirma en el preflight, H1) |
| **Se asumió** | Firma **Ed25519 con `sodium`**. Sin `sodium` o sin la clave en `camca_priv/`, la plataforma funciona igual —emite y encadena remitos— pero `firma_alg` queda en `'ninguna'`, el papel dice «no es un certificado» y la oficina no puede certificar |
| **Por qué** | El plan pedía `openssl` como segunda opción, pero PHP recién trae Ed25519 por OpenSSL desde la 8.4. En una versión anterior sin `sodium` no hay con qué firmar Ed25519, y firmar con otro algoritmo en silencio cambiaría lo que el papel promete. Se prefirió negarse a certificar antes que simular |
| **Cómo se revierte** | Si Hostinger no tiene `sodium` y sí PHP 8.4+, se agrega el camino de OpenSSL en `Firma::firmar()` y `Firma::verificar()`: la cadena, el formato de los eslabones y el verificador no cambian |
| **Lo introduce** | F2.3 |
| **Humano** | H1 (preflight), H16 (clave) |

**Dónde vive la clave, y por qué es al revés que la del backup.** La del
backup NO puede estar en el servidor: el servidor cifra y no tiene que poder
descifrar. La de firma TIENE que estar: el servidor firma solo, cada vez que la
oficina emite un remito. Por eso su protección no es la custodia sino el
**ancla** (F2.5): la cabeza de la cadena sale firmada todos los días fuera del
proveedor. Quien robe la clave puede firmar remitos nuevos, pero no reescribir
los que ya se anclaron sin que el verificador lo delate.

**En qué claves confía el verificador.** En la de `camca_priv/` y en las
retiradas que liste `firma.claves_publicas` en `config.php`. **Nunca** en la
tabla `firma_clave` de la base: si confiara en ella, cualquiera con acceso a la
base podría cargar su propia clave y volver a firmar la historia entera.
`tools/prueba_certificacion.php` lo prueba haciendo exactamente eso.

## S11 · Qué muestra la verificación pública

| | |
|---|---|
| **Falta decidir** | Qué datos de un remito puede ver cualquiera que tenga el código (o el QR) |
| **Se asumió** | Lo necesario para decir si el papel es auténtico y cotejarlo: número, fecha, emisor, servicio y cantidad, si hubo conformidad, si está anulado, y la prueba criptográfica completa. El cliente va **en iniciales**. **No** se muestran quién recibió ni su DNI, el chofer, el sitio, la dirección, coordenadas, fotos, la firma ni el motivo de un rechazo |
| **Por qué** | El plan pide «sin datos personales de más» (Ley 25.326). Muchos clientes del dataset son personas con nombre y apellido, y muchos sitios son domicilios. Quien verifica tiene el papel en la mano: las iniciales alcanzan para cotejar |
| **Cómo se revierte** | Es un solo archivo: `api-src/handlers/verificar.php`. Agregar un campo es agregarlo ahí |
| **Lo introduce** | F2.4 |

La página no se indexa, no entra al sitemap, no manda el código en el
`Referer` y el endpoint tiene un límite por IP: con 50 bits al azar no hay nada
que recorrer, pero tampoco hay por qué dejar intentarlo.

## S12 · Qué se factura y con qué IVA

| | |
|---|---|
| **Falta decidir** | (a) Qué servicio es cada visita de ruta para el tarifario; (b) la alícuota de IVA y qué comprobante corresponde a cada cliente; (c) si la factura va por visita o agrupada |
| **Se asumió** | (a) Toda visita de ruta es **limpieza y mantenimiento** (`limpieza`): es lo único que ejecuta hoy la app de campo. (b) **IVA 21 %** sobre el neto, calculado **una sola vez** sobre la suma y redondeado al centavo; comprobante **A** si el cliente es responsable inscripto, **B** en cualquier otro caso. Las tarifas son **sin IVA**. (c) **Una línea por visita**, cada una con su remito: el mínimo de la tarifa es por visita y agruparlas escondería dónde se aplicó |
| **Por qué** | Es el caso general de un servicio gravado en Argentina. Una sola fuente de verdad para el IVA (la suma) evita que la factura y el export difieran en un centavo por redondear línea a línea |
| **Cómo se revierte** | (a) `Facturacion::SERVICIO_VISITA`, o un servicio por parada cuando la app registre entregas y retiros. (b) `facturacion.iva_pb` en `camca_priv/config.php` (2100 = 21 %); la alícuota queda guardada en cada propuesta, así que cambiarla no toca las ya armadas. (c) La tabla `factura_linea_remito` ya admite varios remitos por línea |
| **Lo introduce** | F3.3 |

La propuesta **no es la factura**: es lo que la oficina revisa y aprueba (F3.4)
antes de pasarlo al sistema contable (F3.5). La emisión fiscal ante ARCA sigue
fuera de alcance (S6).

Desde FC.5, la factura por visita vale **salvo los meses que a un cliente se le
cobran por abono o con otra app (S38)**: los de abono se cobran con la
certificación con importes, y los externos no se facturan acá.

## S13 · Formato de la exportación contable

| | |
|---|---|
| **Falta decidir** | Qué sistema contable usa CAMCA y con qué formato importa comprobantes |
| **Se asumió** | Dos **CSV genéricos** (comprobantes y detalle por línea) con `;`, coma decimal sin separador de miles, UTF-8 con BOM y CRLF, importes positivos (el tipo PF/NC/ND da el signo) y una **fila de control** final con las sumas. Sólo sale lo **aprobado**, filtrado por fecha de aprobación en hora de Argentina |
| **Por qué** | Es lo que abre bien un Excel en castellano y lo que casi cualquier sistema contable importa con un mapeo de columnas. Sin punto de miles, un importe no se puede leer de dos maneras, y la fila de control permite comprobar que llegó todo |
| **Cómo se revierte** | Un formato específico (Tango, Bejerman, Holistor, etc.) es otra función de salida en `api-src/lib/Exportacion.php` sobre las mismas filas; los datos ya están |
| **Lo introduce** | F3.5 |

## S14 · Qué documentos se exigen, y cuándo avisar

| | |
|---|---|
| **Falta decidir** | Qué documentación exige CAMCA (o sus clientes mineros) a cada rol y a cada vehículo, y con cuánta anticipación quiere el aviso |
| **Se asumió** | **Chofer**: licencia de conducir y apto médico. **Ayudante, supervisor, mecánico**: apto médico. **Vehículo**: VTV y seguro. La inducción de seguridad y la habilitación de transporte se pueden cargar y avisan si vencen, pero no inhabilitan. Aviso desde **30 días** antes, **urgente** desde 7; vencido o faltante inhabilita |
| **Por qué** | Es el mínimo legal para circular y trabajar. Un cliente minero suele pedir además su propia inducción: por eso está como tipo cargable |
| **Cómo se revierte** | `Recursos::EXIGIDOS`, `Recursos::TIPOS`, `AVISO_DIAS` y `URGENTE_DIAS` en `api-src/lib/Recursos.php`. Un tipo nuevo es una línea; los ya cargados no cambian |
| **Lo introduce** | F3.6 |

## S15 · Qué ve un cliente en el portal, y quién le da acceso

| | |
|---|---|
| **Falta decidir** | (a) Qué información de la operación puede ver un cliente; (b) quién le da acceso y cómo le llega la contraseña |
| **Se asumió** | (a) **Sus remitos** de los últimos 180 días (HTML y PDF, cuáles están certificados y su código de verificación) y **los desvíos de su servicio** de los últimos 90: parada no hecha, fuera de horario y cantidad distinta. El motivo de una parada no hecha se muestra sólo si es uno de la lista del teléfono («Portón cerrado», «Camino cortado»…); uno escrito a mano por el chofer no llega al cliente, porque es texto sin revisar que puede nombrar gente u otro cliente (revisión de la Fase 3): el cliente lee «consultá con CAMCA». **No** ve «fuera de orden» (es la hoja de ruta de CAMCA, no su servicio), «evidencia» (el control interno sobre el chofer, que la oficina revisa antes de concluir nada), el kilometraje de la ruta, el nombre del chofer, ni nada de otro cliente. (b) Lo da **administración** desde la ficha del cliente; la contraseña se genera al azar, se muestra **una sola vez** y se pasa por un canal seguro. Quitar el acceso corta en el acto las sesiones abiertas; volver a darlo genera otra contraseña |
| **Por qué** | El portal es para que el cliente controle lo que se le presta, no para exponer la trastienda. Un desvío de control interno mostrado antes de que la oficina lo mire puede ser una falsa alarma que el cliente lee como un hecho. Sin mail transaccional confiable todavía (H3), una contraseña que se muestra una vez es más segura que un enlace de invitación que puede caer en spam |
| **Cómo se revierte** | (a) La lista `$visibles` en `api-src/handlers/portal.php` y las ventanas de 180/90 días, en el mismo archivo; los motivos que se muestran, `Desvios::MOTIVOS_FRECUENTES` (tiene que ser la misma lista que `public/app/js/motivo.js`: `prueba_portal` lo controla). (b) `Cliente::crearAcceso()`; un alta por invitación con enlace es otro camino sobre el mismo usuario |
| **Lo introduce** | F3.10 |

**Aislamiento.** Todo se filtra por el cliente de la **sesión**, nunca por un
parámetro. Un remito ajeno contesta lo mismo que uno inexistente (404, mismo
cuerpo), y las rutas de la oficina también le dan 404 —ni siquiera un 405 que
confirme que existen—. Un 403 le diría que ahí hay algo que no le dejan ver.
Lo de un cliente fusionado en él (F3.1) también es suyo; el usuario de un
cliente que se fusionó en otro sigue viendo sólo lo que era de su empresa.
`tools/prueba_portal.php` lo prueba desde los dos lados.

## S16 · Cómo se controla un documento del SGA

| | |
|---|---|
| **Falta decidir** | (a) Quién elabora y quién aprueba los documentos del sistema de gestión ambiental; (b) cada cuánto se revisan; (c) en qué formato se guardan |
| **Se asumió** | (a) Elabora y distribuye la **coordinación**; aprueba, devuelve, confirma la vigencia y retira la **dirección** (rol admin), y **nunca la misma persona que la elaboró, subió el PDF o la envió a revisión** (con sólo «la elaboró», alguien subía su propio archivo a una versión ajena y la aprobaba: revisión de la Fase 4). (b) Cada **12 meses** por defecto, configurable por documento (1 a 60); se avisa desde 30 días antes. (c) **PDF**, guardado por su huella SHA-256 fuera de `public_html`; una versión enviada a revisión ya no acepta otro archivo |
| **Por qué** | ISO 14001 §7.5.3 pide aprobar la adecuación antes de emitir, que la versión vigente esté disponible donde se usa, y evitar el uso de lo obsoleto. En una empresa chica lo que se saltea sin notarlo es la segunda mirada: por eso la regla de las dos personas está en el código. El PDF es lo que nadie edita sin querer al abrirlo |
| **Cómo se revierte** | (a) Los roles, en `api-src/rutas.php` (bloque «Documentos controlados»); si en CAMCA hay una sola persona en la dirección, `sga.permitir_autoaprobacion => true` en `camca_priv/config.php`, y queda en la auditoría quién aprobó. (b) `revision_meses` de cada documento y `SgaDocumento::AVISO_DIAS`. (c) `SgaDocumento::subirArchivo()` |
| **Lo introduce** | F4.1 |

El chofer no entra a esta pestaña: trabaja con el teléfono en la mano y el PIN.
Su toma de conocimiento la **registra la oficina** («entregado en mano»), y
queda quién la registró.

## S17 · Cómo se traza la disposición de efluentes

| | |
|---|---|
| **Falta decidir** | (a) Cuántos litros se sacan de un baño por servicio; (b) en cuánto tiempo hay que llevar lo recolectado a planta; (c) quién carga la descarga y con qué comprobante |
| **Se asumió** | (a) **200 L por baño atendido**, para *estimar*; lo que cuenta como dato es lo que la planta dice que recibió. (b) **2 días** desde la jornada; pasado eso sin descarga, alerta alta. Una diferencia de más del **35 %** entre lo recibido y lo estimado se señala («volumen bajo»). (c) La **oficina** carga la descarga con el **número de manifiesto** que da la planta y marca de qué jornadas es; sólo en plantas con la habilitación vigente ese día |
| **Por qué** | ISO 14001 §8.1 pide controlar el proceso donde está el aspecto ambiental significativo (el efluente de los baños), y poder mostrarlo. El manifiesto de la planta es el comprobante que ya existe hoy; pedirle al chofer que lo cargue en el teléfono sumaba otra pantalla al campo por algo que igual vuelve en papel a la oficina |
| **Cómo se revierte** | (a)(b) `ambiental.litros_por_bano`, `ambiental.plazo_dias` y `ambiental.tolerancia` en `camca_priv/config.php`: cambian las alertas, no lo cargado. (c) Si CAMCA quiere que la cargue el chofer, es un evento más del lote de sincronización que llama a `Ambiental::registrar()` |
| **Lo introduce** | F4.2 |

Una descarga puede vaciar varias jornadas, y una jornada puede repartirse en
dos descargas: lo recibido se reparte entre las jornadas de cada descarga en
proporción a lo estimado. Anular una descarga no la borra; libera su
manifiesto para cargarlo bien, y la jornada vuelve a figurar sin descarga.

## S18 · Quién cierra una no conformidad, y con qué

| | |
|---|---|
| **Falta decidir** | (a) Quién puede dar por cerrada una no conformidad; (b) qué alcanza como evidencia; (c) qué pasa si lo que se hizo no funcionó |
| **Se asumió** | (a) La trabaja la **coordinación** (causa, acciones, evidencia) y la cierra la **dirección**, verificando la eficacia por escrito. (b) Toda acción cumplida lleva el **texto** de qué se hizo y dónde se comprueba (obligatorio) y, si se quiere, **una foto o un PDF** (JPG, PNG o PDF, hasta 10 MB, guardado por su huella). (c) «No fue eficaz» la devuelve a tratamiento, marca las correctivas que no alcanzaron —sin reescribirlas— y **exige una correctiva nueva** para volver a verificar. Corregir el efecto (una *corrección*) nunca alcanza sola para cerrar |
| **Por qué** | ISO 14001 §10.2 pide reaccionar, eliminar la causa, revisar la eficacia y conservar la evidencia. Lo que se saltea en la práctica es la eficacia: se cumple la tarea y se cierra. Por eso cerrar es de otra persona y pide decir cómo se comprobó |
| **Cómo se revierte** | Los roles, en `api-src/rutas.php` (bloque «No conformidades»). Los tipos de archivo, en `NoConformidad::FIRMAS`. Las reglas de cierre viven en `NoConformidad::aVerificacion()` y en un `CHECK` de la migración 0028 |
| **Lo introduce** | F4.3 |

Las no conformidades llevan numeración formal sin huecos (`SGA-NC-000001`),
con el mismo numerador que los R28 y los remitos, y entran en la auditoría de
numeración. Se pueden abrir desde una alerta de la disposición de efluentes.

## S19 · Piloto de OCR: con qué modelo, y qué hace la persona

| | |
|---|---|
| **Falta decidir** | (a) Con qué modelo se leen las fotos y cuánto se está dispuesto a gastar por remito; (b) qué papel se digitaliza (remitos viejos, los que todavía se hacen a mano); (c) quién valida |
| **Se asumió** | (a) **`claude-opus-5`**, con salida estructurada (esquema JSON fijo de nueve campos más «dudosos») y *fallbacks* del lado del servidor ante un rechazo de seguridad. El costo por foto se calcula con los tokens que informa la API y la tabla de precios de junio de 2026 (5 / 25 USD por millón de tokens de entrada / salida). **Tope de gasto de 5 USD por día** (`ocr.tope_diario_usd`): alcanzado, las fotos quedan para transcribir a mano; la misma foto subida dos veces no se vuelve a leer, y una foto se reserva antes de llamar a la API para que dos pedidos a la vez no paguen dos veces (revisión de la Fase 4). (b) Cualquier remito de servicio en papel: la foto la saca la oficina. (c) La **coordinación** valida, mirando la foto al lado del borrador; lo que el modelo no leyó con seguridad viene marcado «revisar» |
| **Por qué** | El modelo más capaz es el punto de partida correcto para medir; bajar de modelo es una decisión de costo que se toma con la medición en la mano, no antes. Validar mirando la foto es la condición del plan («nunca se auto-confirma») y además es lo que mide el piloto en operación: cada corrección de una persona es un error del modelo, campo por campo |
| **Cómo se revierte** | (a) `ocr.modelo`, `ocr.effort`, `ocr.fallbacks`, `ocr.precios` y `ocr.tope_diario_usd` en `camca_priv/config.php`. (b)(c) Los roles, en `api-src/rutas.php` (bloque «Piloto de OCR») |
| **Lo introduce** | F4.4 |
| **Humano** | H17 (la clave de la API y el tope de gasto) |

Se habla con la API por HTTP (curl), no con el SDK de PHP: el hosting
compartido no tiene Composer (S5). Sin clave configurada nada se rompe: la
foto se guarda y se transcribe a mano en el mismo formulario.

---

# Fase 5 — Los Azules en la plataforma

Vienen de la propuesta de `docs/CAMCA-JULI-COMPARACION.md` (sección F), con lo
que cambió al ver el REG 28 real el 09/10/2026.

## S20 · Turnos mañana, tarde y noche

| | |
|---|---|
| **Falta decidir** | Si los turnos se usan en todas las jornadas o sólo en Los Azules |
| **Se asumió** | Sólo en las **jornadas de campaña** (Los Azules es una campaña, F3.7). Las rutas semanales siguen como están |
| **Por qué** | Es como se trabaja hoy: la app de Juli tiene turnos y las rutas de la ciudad no |
| **Cómo se revierte** | `campo.turnos_en_rutas` = true en `camca_priv/config.php` |
| **Lo introduce** | FJ.5 |

## S21 · Un número de baño que no está en el inventario

| | |
|---|---|
| **Falta decidir** | Qué pasa si el chofer escribe un número de baño que la plataforma no conoce |
| **Se asumió** | Se acepta como **número declarado**, queda marcado «fuera del inventario» y la oficina lo concilia con el equipo correcto |
| **Por qué** | Arriba del cerro no hay a quién preguntar; rechazarlo deja un baño atendido sin registrar, que es peor que un número para revisar |
| **Cómo se revierte** | `unidades.aceptar_fuera_inventario` = false: el teléfono sólo deja elegir de la lista |
| **Lo introduce** | FJ.6 |

## S22 · Fotos por baño

| | |
|---|---|
| **Falta decidir** | Cuántas fotos por baño y si son obligatorias |
| **Se asumió** | **Dos obligatorias en el teléfono**, por fuera y por dentro, como en la app de Juli. El servidor no rechaza un baño sin fotos (R1: lo hecho no se pierde): lo marca «evidencia incompleta». Los desagotes, sin mínimo |
| **Por qué** | Es lo que el cliente ya recibe hoy en el PDF del turno |
| **Cómo se revierte** | `unidades.fotos_por_banio` en `camca_priv/config.php` |
| **Lo introduce** | FJ.6 |

## S23 · Foto del tablero al declarar el odómetro

| | |
|---|---|
| **Se asumió** | Optativa |
| **Cómo se revierte** | `odometro.foto_obligatoria` = true |
| **Lo introduce** | FJ.8 |

## S24 · Diferencia tolerada entre el km declarado y el del GPS

| | |
|---|---|
| **Se asumió** | **10 %**. Más que eso es un desvío para la oficina, no un rechazo |
| **Cómo se revierte** | `odometro.tolerancia` |
| **Lo introduce** | FJ.8 |

## S25 · Cuánto dura el enlace del informe del turno

| | |
|---|---|
| **Se asumió** | **7 días**. El enlace va firmado; vencido, da 410 |
| **Cómo se revierte** | `informe_turno.dias_enlace` |
| **Lo introduce** | FJ.11 |

## S26 · Formato de las fotos de cada baño

| | |
|---|---|
| **Se asumió** | **JPEG de 1.000 px de lado mayor**, calidad 0,7, igual que las de la app de Juli, que el cliente ya acepta. Así el PDF del turno las inserta tal cual, sin depender de que el hosting convierta WebP. Las demás fotos siguen en WebP |
| **Cómo se revierte** | La constante `FOTO_UNIDAD` de `public/app/js/camara.js` |
| **Lo introduce** | FJ.6 y FJ.10 |
| **Humano** | H22 |

## S27 · Los turnos ya cargados en la app de Juli

| | |
|---|---|
| **Se asumió** | Se importan con una herramienta de consola, **sin los km** (la app de Juli nunca los guardó en su base). Cada turno entra a una **campaña que elige la oficina** (la del cliente y esas fechas). Como esa app tampoco guardaba la hora de fin, el fin de un turno importado es la hora de su último punto, y el turno queda marcado «app anterior» (`turno.origen = 'juli'`, migración 0039) para que el informe y el panel lo digan. Chofer, patente y lugar se reconocen por el nombre; lo que no, se resuelve con un mapa CSV, y un lugar escrito a mano que no es un sitio va al de la campaña y se informa agrupado. Lo que no se puede importar se informa con su fila, nunca se adivina |
| **Cómo se revierte** | No correr `cli/importar_juli.php` |
| **Lo introduce** | FJ.15 |
| **Humano** | H23 |

## S28 · Cómo se certifica con Los Azules — RESUELTO con el REG 28

| | |
|---|---|
| **Se había asumido** | Por día, con el remito de cada jornada |
| **Lo que mostró el REG 28** | **Por mes.** La hoja «CERTIFICACIÓN LOS AZULES» resume por punto de servicio las limpiezas y los desagotes, lista cada servicio con remito, disposición final y operador, y lleva las firmas de CAMCA y de Los Azules |
| **Qué se hace** | La certificación mensual por cliente (FJ.12), emitida congelada y numerada desde los remitos que la plataforma ya hace por parada. El PDF del turno queda como comunicación del día |
| **Lo introduce** | FJ.12 |

## S29 · Qué clientes llevan registro baño por baño

| | |
|---|---|
| **Falta decidir** | Si el detalle por unidad (número, dos fotos, desagotes) es sólo para Los Azules |
| **Se asumió** | Se activa **por cliente** (`cliente.registro_por_unidad`). Los Azules sí; el resto sigue con la cantidad por parada |
| **Cómo se revierte** | Activarlo o no desde la ficha del cliente |
| **Lo introduce** | FJ.6 |

## S30 · Puntos que el chofer agrega en el momento

| | |
|---|---|
| **Falta decidir** | Qué pasa con un punto que no estaba planificado |
| **Se asumió** | En las jornadas de campaña el chofer puede **agregar una parada** eligiendo un sitio cargado (primero los del cliente de la campaña). Queda marcada «agregada en el campo» y no genera desvío de cantidad ni de orden: no tenía plan contra el cual medirse |
| **Por qué** | En Los Azules el chofer decide en el lugar qué puntos atiende; planificar los nueve todos los días llenaría el día de «no se hizo» falsos |
| **Cómo se revierte** | `campo.agregar_paradas` = false |
| **Lo introduce** | FJ.6 |

## S31 · Los desagotes y la facturación

| | |
|---|---|
| **Se asumió** | El desagote se registra y se certifica como servicio aparte (como en el REG 28), pero **la facturación no cambia** (sigue por baño) hasta que haya una tarifa de desagote cargada |
| **Cómo se revierte** | ~~Cargar el servicio «desagote» en el tarifario~~ — **no alcanzaba**: la facturación por visita cobra sólo «limpieza» y lee el primer renglón del remito (lo encontró la verificación de la Fase 6). El desagote se cobra con el cobro por abono de la Fase 6 (S38, S42). Por visita sigue sin cobrarse, y desde FC.3 un remito de sólo desagote ya no se factura como «limpieza de 0 baños» a $0 ni queda consumido: va a los omitidos y el trabajo sigue certificado |
| **Lo introduce** | FJ.6 y FJ.12 (corregido en FC.3) |

## S32 · Qué es la certificación mensual y qué cuenta

| | |
|---|---|
| **Falta decidir** | Si la certificación mensual mueve los trabajos a «certificado», y qué cuenta como un servicio |
| **Se asumió** | Es un **documento**, no un paso del circuito: no mueve los trabajos a «certificado», que pide la conformidad firmada de cada visita, y Los Azules firma una vez por mes en el papel. Como en el REG 28, un renglón es una **visita**: la limpieza de un punto un día (con los números de los baños) y, aparte, el desagote, aunque compartan la parada y el remito. Lo **no realizado** figura en el detalle y **no se cuenta** (la hoja real lo contaba igual: Km 22, el 21/09). La disposición final es el manifiesto de la descarga en planta que vació esa jornada. Se emite desde el mes que ya empezó y con al menos un servicio; corregirla es anularla y emitir otra, con otro número |
| **Cómo se revierte** | Si Los Azules quiere que la firma mensual certifique cada trabajo, mover a «certificado» los trabajos con remito al emitir; el contenido congelado no cambia |
| **Lo introduce** | FJ.12 |

## S33 · Qué ve Los Azules de su servicio baño por baño

| | |
|---|---|
| **Falta decidir** | Si el cliente ve en su portal las fotos de cada baño (H24) |
| **Se asumió** | El portal muestra los baños atendidos **día por día con su número**, los desagotes con sus litros (últimos 60 días) y sus **certificaciones mensuales**, emitidas y anuladas, para ver y bajar. **Las fotos no**, hasta que Los Azules apruebe verlas: son imágenes de su obra, y hoy las recibe sólo en el PDF del turno que le mandan por WhatsApp. Una certificación de otro cliente da 404, igual que una que no existe, y cada una que se abre deja un eslabón de auditoría, como el remito |
| **Cómo se revierte** | Agregar las fotos a la lista de baños del portal, servidas por una ruta del portal que filtre por el cliente de la sesión (no la de la oficina) |
| **Lo introduce** | FJ.14 |
| **Humano** | H24 |

## S34 · Cómo se corta la app de Juli

| | |
|---|---|
| **Falta decidir** | Cuándo y cómo se deja de usar la app de Juli |
| **Se asumió** | Dos semanas de **piloto** (una cuadrilla en la plataforma, otra en la app de Juli) y el corte cuando se cumplen cinco condiciones medibles (`docs/deploy/TRANSICION-LOS-AZULES.md` §3). El día del corte el Worker de Juli se reemplaza por una página que **no redirige a ciegas**: si el teléfono tiene un turno sin mandar en la app vieja, lo dice, deja bajarlo como archivo (con las fotos) y no lo borra; la oficina lo importa con `--archivo`. El Supabase queda en sólo lectura 90 días después de la importación |
| **Por qué** | La app de Juli guarda el turno en curso en el teléfono y lo borra recién cuando lo manda: una redirección directa lo dejaría atrapado en un origen que ya no carga la app |
| **Cómo se revierte** | Volver a pegar el código del Worker guardado el día del corte (§5 de la guía) |
| **Lo introduce** | FJ.17 |
| **Humano** | H27 |

## S35 · Dos turnos de la misma cuadrilla, sin señal

| | |
|---|---|
| **Falta decidir** | Qué vale cuando dos choferes de la cuadrilla (turno mañana y turno tarde, cada uno con su teléfono) cargan lo mismo sin enterarse del otro |
| **Se asumió** | **Odómetro:** la salida del día es la primera que llega; la de otro turno se acepta sin pisarla. La llegada es la última: si dos turnos dijeron «último del día», gana la lectura más tardía. **Paradas:** cada turno suma sus baños a la misma parada («Sumar baños») y la cantidad son los baños vigentes de todos; «Deshacer» anula sólo lo del turno que deshace. **Puntos agregados:** cada uno es suyo aunque los dos teléfonos hayan elegido el mismo número; el servidor le da otro al segundo. **Turno abierto:** el de cada teléfono es el de su chofer |
| **Por qué** | Lo encontró la revisión de la Fase 5: rechazar la segunda lectura la dejaba trabada en el teléfono para siempre, y deshacer una parada borraba lo de otro turno |
| **Cómo se revierte** | `Odometro::declarar`, `Servicio::anularDeParada` y `turnoAbierto` en `turno.js` |
| **Lo introduce** | Revisión de la Fase 5 |

## S36 · Quién da de alta los clientes y sus puntos

| | |
|---|---|
| **Falta decidir** | Quién carga un cliente nuevo y sus puntos de servicio, que hasta acá salían sólo del dataset de la instalación |
| **Se asumió** | **La coordinación**, desde el panel: en **Clientes → Nuevo cliente** sólo con el nombre (nace provisorio) y, en su ficha, los datos fiscales, la casilla «Baño por baño» y los puntos con su coordenada (copiada de Google Maps, también en grados, minutos y segundos) y su radio. Un punto no cambia de cliente (eso es una fusión), no se borra: se da de baja, y sólo sin equipos instalados, sin ruta, sin campaña vigente y sin paradas planificadas; un punto dado de baja no recibe equipos. Fusionar clientes, las tarifas y la facturación siguen siendo de administración |
| **Por qué** | Los Azules no está en el dataset y la publicación de la Fase 5 en el preprod mostró que sólo se podía cargar por SQL, sin las validaciones ni la auditoría. H26 ya ponía la carga en manos de la coordinación |
| **Cómo se revierte** | Los roles de `POST /cliente/nuevo`, `/sitio` y `/sitio/estado` en `api-src/rutas.php` |
| **Lo introduce** | Cierre de la Fase 5 (FC.0) |
| **Humano** | H26 |

## S37 · El contrato de un cliente

| | |
|---|---|
| **Falta decidir** | Si la plataforma necesita los «contratos» de la app de certificación de Juli, y con qué datos |
| **Se asumió** | Un **contrato** por cliente y por día, mínimo: N.º de contrato u orden de compra, proyecto, descripción, **moneda (pesos o dólares)**, monto neto total (optativo) y desde/hasta. Dos contratos del mismo cliente no se pisan: primero se cierra el anterior. El de un mes se busca por fecha, sin elegirlo en ninguna pantalla. Lo carga y lo corrige **administración**, con su eslabón de auditoría; cada certificación con importes congela el suyo (FC.12). Un cliente con contrato no se fusiona en otro |
| **Por qué** | El certificado que hoy recibe Los Azules lleva el N.º de orden de compra, el proyecto, la moneda del contrato y un control financiero contra el monto total. En la app de Juli hay un solo contrato activo: con uno por cliente y por día alcanza, pero la moneda y el monto tienen que estar en algún lado |
| **Cómo se revierte** | La tabla `contrato` (0042) es aditiva: sin contratos cargados, nada cambia. Varios contratos a la vez para un mismo cliente pedirían elegirlo al certificar |
| **Lo introduce** | FC.5 |
| **Humano** | H30 (si se factura en dólares o en pesos) y H31 (cómo figura Los Azules: razón social, CUIT, proyecto, N.º de orden de compra) |

## S38 · Cómo se le cobra a cada cliente cada mes

| | |
|---|---|
| **Falta decidir** | Cómo convive el cobro por visita (S12) con el abono mensual de Los Azules, y qué pasa con los meses que se facturan con la app de Juli |
| **Se asumió** | Un **modo de cobro por cliente y por mes entero**, desde un mes en adelante: **por visita** (como hasta ahora: sin cargar nada, todos los clientes van así), **por abono mensual** (se cobra el parque de baños con la certificación con importes, FC.12; exige «Baño por baño», que mientras dure no se destilda) o **externo** (lo factura otra app: los meses de Los Azules hasta el corte, S48). Un remito de un mes con abono o externo no entra a la propuesta por visita, ni a «por facturar», ni al tablero, que lo cuenta aparte. Un mes que ya tiene remitos en una propuesta por visita (borrador o aprobada) no pasa a abono ni a externo. Lo carga **administración**, con el motivo; no se fusionan clientes que se cobran distinto algún mes |
| **Por qué** | Los Azules paga un abono por baño instalado y las limpiezas no se le cobran: facturarle además cada visita sería cobrarle dos veces. Por mes entero, porque el certificado y la factura son mensuales |
| **Cómo se revierte** | Cargar «por visita» desde el mes que corresponda: sin filas, todo vuelve a ser por visita. La tabla `cliente_cobro` (0042) es aditiva |
| **Lo introduce** | FC.5 |
| **Humano** | H33 (el mes de corte y desde qué mes el teléfono atiende a Los Azules) |

## S39 · El parque de baños de cada punto

| | |
|---|---|
| **Falta decidir** | Cómo se lleva el parque instalado que se cobra por abono (H30): cuántos baños hay en cada punto, desde y hasta qué día, y cómo se corrige lo mal cargado |
| **Se asumió** | Se guardan **movimientos**, no renglones: cada **entrega** y cada **retiro** con su día de Argentina y cuántos baños suma o saca. El total de un punto un día sale de ellos, así que dos renglones nunca se superponen (los renglones superpuestos de la app de Juli se suman, como en ella). **Los dos extremos cuentan**: la entrega desde su día, el retiro hasta su día inclusive. **Nunca se retira lo que no está**: al cierre de cada día, lo entregado menos lo retirado no baja de 0. Se cargan **hechos**: del día de hoy hasta dos años atrás, nunca días futuros. Lo carga **coordinación** en Campañas → Parque de baños, viendo antes cómo queda el punto; quien lo cargó lo corrige o lo anula **en las primeras 24 horas**, y administración siempre, siempre con el motivo y sin borrar nada. Un movimiento igual a uno ya cargado, o con fecha en un mes que factura la app anterior (externo), se confirma antes de guardar. Un baño **desactivado en el lugar** se carga como retiro, marcado. Un punto con baños desde mañana no se da de baja, y uno de baja no cambia su parque (se da de alta, se corrige y se da de baja otra vez). El parque es del punto: una fusión lo lleva con el punto y deshacerla lo devuelve. Controles que avisan y nunca frenan: más baños atendidos que el parque, una limpieza con el parque en 0, y el inventario numerado distinto del parque de hoy. Un traslado de un punto a otro el mismo día cuenta ese día en los dos (los dos extremos) |
| **Por qué** | Así lo cuenta la app de Juli (calculos.js: los dos extremos, renglones sumados) y así llegan los avisos a la oficina: «hoy entregamos 2», «sacamos 1». Con movimientos, cada cambio dice quién y cuándo, una corrección no pisa nada y la certificación con importes (FC.12) bloquea un mes con una sola comparación de fechas. La regla del cierre del día es más fuerte que «el total nunca es negativo»: con ésa pasaba un retiro tapado por una entrega del día siguiente, y esos baños no se cobraban |
| **Cómo se revierte** | La tabla `parque_movimiento` (0043) es aditiva. Si Los Azules dice que el día del retiro no se cobra, o que un baño desactivado sí, cambia la cuenta en `Parque::tramos` sin tocar los datos: el retiro y la marca de desactivado ya están guardados. Las 24 horas son `Parque::HORAS_CORRECCION`. Cargar días futuros (con un estado «programado» que no cuente) sería una columna aditiva |
| **Lo introduce** | FC.6 |
| **Humano** | H30 (si cuentan los dos extremos, si un baño desactivado se cobra) y H32 (el parque real de cada punto) |
