# Informe final — Plataforma CAMCA (ANR, Presupuesto 2)

Generado por `node tools/informe_anr.mjs` el 2026-09-24 desde la historia de git y `docs/PLAN-MAESTRO.md`. **No se edita a mano.**

Cada paso del plan está atado a los commits que lo implementan por el trailer `Paso:` del mensaje de commit, y cada commit a su objetivo por el paso. Las horas son la equivalencia presupuestaria del plan; un paso cuenta como hecho **sólo** con su verificación ejecutable en verde (protocolo §1.5).

## Resumen

| Objetivo | Pasos cerrados | Horas del presupuesto | Hechas y verificadas |
|---|---|---|---|
| Fase 0 — base operativa (código) | — | 100 | 100 |
| 1. Trazabilidad completa de la operación | 10 de 10 | 112 | 112 |
| 2. Remito digital y certificación | 6 de 6 | 125 | 125 |
| 3. Facturación | 5 de 5 | 120 | 120 |
| 4. Logística y dashboards de trazabilidad | 5 de 5 | 105 | 105 |
| 5. Gestión ambiental ISO 14001 y piloto de IA | 4 de 6 | 128 | 83 |
| **Total del proyecto** | | **700** | **645 (92,1 %)** |

**Pasos sin cerrar** (sus horas no se cuentan):

- **F4.4 · Piloto OCR de remitos en papel (35 h).** Hecho en código (`cd74f04`) y probado de punta a punta contra una API de Claude **simulada** que controla la forma exacta del pedido: `npm run prueba:ocr` (40 comprobaciones: nada se auto-confirma, costo por remito exacto con los tokens informados, reintento ante 529, rechazo y clave mala sin frenar la carga, la clave nunca sale del servidor) y `prueba:oficina` §6l desde la pantalla. El set etiquetado (16 fotos) y el medidor están listos y probados. **Falta la medición contra la API real** (precisión por campo y costo por remito): necesita la clave de Anthropic (H17). Se corre con `ANTHROPIC_API_KEY=… php tools/piloto_ocr.php` y escribe `docs/piloto-ocr/RESULTADOS.md`.
- **F4.5 · Informe del piloto (10 h).** `docs/PILOTO-OCR.md`: método, set, cómo se mide, costo **estimado** con su cuenta (2 a 6 centavos de dólar por remito) y recomendación. Se cierra cuando lleve los números medidos de F4.4.

## Objetivo 1 — Trazabilidad completa de la operación

| Paso | Qué | h | Commits | Verificación que lo respalda |
|---|---|---|---|---|
| F1.1 | Cierre de deuda de Fase 0 | 6 de 6 | `045aff2` 2026-09-22<br>`b340b06` 2026-09-22 | `npm run prueba:ui` en verde: cero diálogos nativos en toda la corrida, más la prueba negativa del guard `dialogo-nativo` |
| F1.2 | Modelo R23/R28 configurable | 14 de 14 | `61e6f08` 2026-09-22 | `npm run prueba:formularios`: 31 comprobaciones contra MariaDB real. Migra desde base vacía y sobre la de Fase 0, y una v2 del formulario no altera lo ya emitido |
| F1.3 | Máquina de estados del trabajo | 12 de 12 | `065b5ba` 2026-09-22 | `npm run prueba:flujo`: la matriz ENTERA de 10×10 estados, los invariantes con lo que pasó en el campo, la puerta de «certificado» cerrada sin firma, y la carrera entre dos conexiones reales con lock de InnoDB |
| F1.4 | Numeración formal R23/R28 | 6 de 6 | `aa89258` 2026-09-22 | `npm run prueba:numeracion`: 50 emisiones en 50 procesos concurrentes dan 50 números consecutivos y únicos; el detector de huecos encuentra uno fabricado a mano |
| F1.5 | Conciliador teléfono vs. flota por parada | 16 de 16 | `ba6d242` 2026-09-22 | `npm run prueba:conciliacion`: 41 comprobaciones. El motor de permanencia del servidor, las cinco clases, que sin cobertura NO se inventa una contradicción, coordenadas gemelas, e idempotencia sobre la ruta del lunes real |
| F1.6 | Vista de desvíos planificado vs. ejecutado (supervisor) | 16 de 16 | `f9c2f43` 2026-09-22 | `npm run prueba:desvios`: una jornada sembrada con diez desvíos conocidos da exactamente esos diez, y una jornada correcta da cero |
| F1.7 | Emisión de R23/R28 | 12 de 12 | `33d5f24` 2026-09-22 | `npm run prueba:documento`: 39 comprobaciones. HTML A4 autocontenido y PDF válido, los dos desde el registro congelado; corregir la jornada y publicar una v2 del formulario deja los dos archivos idénticos byte a byte |
| F1.8 | Mapa offline por corredor | 16 de 16 | `8f3d95b` 2026-09-22 | `node tools/corredor_teselas.mjs` mide el corredor (1.815 teselas, 25 MB) y `npm run prueba:ui` comprueba el mapa: modo por defecto LISTA (R8), cero pedidos a la red, ninguna marca tapada por otra |
| F1.9 | Staging y CSP en modo enforce | 6 de 6 | `29ab4b1` 2026-09-22 | `npm run prueba:csp`: recorrida de las 13 páginas con CSP en enforce, cero violaciones y cero errores de JS; además comprueba que la política no tenga los escapes que la vuelven adorno |
| F1.10 | Aceptación automatizada del Obj. 1 | 8 de 8 | `e8d2c22` 2026-09-22<br>`d1ae15b` 2026-09-22 | `npm run aceptacion`: una jornada entera de punta a punta con servidor PHP, MariaDB y navegador reales. Encontró un bug que ninguna prueba anterior podía encontrar |

## Objetivo 2 — Remito digital y certificación

| Paso | Qué | h | Commits | Verificación que lo respalda |
|---|---|---|---|---|
| F2.1 | Remito digital generado desde la ejecución verificada | 30 de 30 | `d6c6ca3` 2026-09-23<br>`0f0ce32` 2026-09-23 | `npm run prueba:remito`: los 12 remitos de una jornada real del dataset coinciden con su R28 en 14 campos cada uno, todo por HTTP; corregir la jornada después deja el remito idéntico byte a byte. `npm run prueba:oficina`: verificar y emitir desde el panel en un navegador real |
| F2.2 | Conformidad del cliente | 15 de 15 | `59d255b` 2026-09-23<br>`04a693f` 2026-09-23 | `npm run prueba:conformidad`: el cierre con conformidad entra por el lote y la firma después por el carril lento, como en el teléfono; no se verifica sin la firma; el remito sale conformado o rechazado; un SVG con script no llega al papel. `npm run prueba:ui` §8: el diálogo sin servidor y lo que queda en la cola |
| F2.3 | Certificación | 35 de 35 | `b6abd45` 2026-09-23<br>`9ec2047` 2026-09-23 | `npm run prueba:certificacion`: alterar un byte de un remito viejo da exactamente UN problema, nombrado (REM-A-000002, su contenido). Además resiste recalcular todas las huellas, borrar un eslabón, «desanular» y firmar con una clave propia cargada en la base; 17 emisiones concurrentes dejan una sola cadena; un tercero verifica una firma con sólo la clave pública |
| F2.4 | Verificación pública | 15 de 15 | `57b493e` 2026-09-23<br>`60b944f` 2026-09-23 | `npm run prueba:verificacion`: el QR del HTML y el del PDF, leídos con jsQR, llevan a la verificación de ese remito; nada personal en la respuesta; código inexistente → 404; recorrer códigos → 429. `npm run prueba:oficina`: otro teléfono sin sesión abre la dirección del QR y su navegador comprueba la firma Ed25519 |
| F2.5 | Anclaje externo y auditoría | 10 de 10 | `3bf3d9b` 2026-09-23<br>`77f458b` 2026-09-23 | `npm run prueba:ancla`: cron del ancla, mail, backup cifrado, descifrado con la privada, restauración en base limpia y verificación contra el ancla del paquete. La historia reescrita y refirmada con la clave robada pasa el verificador sin ancla y el ancla la delata |
| F2.6 | Aceptación Obj. 2 automatizada | 20 de 20 | `a1f7798` 2026-09-23<br>`58fbfdc` 2026-09-23 | `npm run aceptacion:obj2`: el día entero de un remito con teléfono offline, oficina y un tercer teléfono, contra servidor PHP, MariaDB y navegador reales. Queda en CI (job `integracion`) junto con todas las pruebas de base de las fases 1 y 2 |

## Objetivo 3 — Facturación

| Paso | Qué | h | Commits | Verificación que lo respalda |
|---|---|---|---|---|
| F3.1 | Maestro de clientes normalizado | 15 de 15 | `003f0d0` 2026-09-23<br>`5a3d7bd` 2026-09-23 | `npm run prueba:clientes`: CUIT inválido rechazado (dígito verificador) y duplicado rechazado por la base; la fusión confirma sólo lo que se previsualizó, y deshacerla devuelve exactamente los sitios movidos y los datos heredados; los documentos emitidos no cambian. `npm run prueba:oficina`: lo mismo desde la pantalla |
| F3.2 | Tarifario por cliente × servicio con vigencias (desde/hasta), mínimos, adicionales por km/hora | 20 de 20 | `5fc35c0` 2026-09-23<br>`1eb7cf1` 2026-09-23<br>`3f2a50b` 2026-09-23 | `npm run prueba:tarifas`: el 31 de marzo (último día, inclusivo) vale la tarifa del trimestre y el 1 de abril la nueva; una que empieza el último día de otra se rechaza; sin tarifa se dice `SIN_TARIFA` en vez de cobrar cero; mínimo y adicionales exactos en centavos; de 8 procesos cargando la misma tarifa, uno solo la carga. `npm run prueba:oficina` §6b: cotizar, cargar, superposición y cierre desde la pantalla |
| F3.3 | Motor de propuesta de facturación | 45 de 45 | `08fa80c` 2026-09-23<br>`65201dc` 2026-09-23 | `npm run prueba:facturacion`: tres días reales de trabajo certificado de verdad (Ed25519, conformidad firmada); sólo entra lo certificado; Σ líneas = neto y total = neto + IVA al centavo; períodos que se pisan no comparten remitos; descartar devuelve exactamente esos remitos; lo del cliente fusionado entra en el que quedó; de 8 procesos a la vez uno solo arma la propuesta; 40 pasos al azar con las tres propiedades verificadas sobre toda la base después de cada uno; el verificador ve un centavo de más y una línea sin remito, y la base rechaza un total que no cierra. `npm run prueba:oficina` §6c: desde la pantalla |
| F3.4 | Aprobación, cierre y ajustes | 20 de 20 | `036be2a` 2026-09-23<br>`739ba0c` 2026-09-23 | `npm run prueba:aprobacion`: quitar, descartar y reaprobar una propuesta aprobada → 409 `PROPUESTA_APROBADA` y **tres eslabones de auditoría** con la acción y el usuario; la propuesta queda idéntica. Un espacio en una descripción o el nombre del cliente cambiado por la base rompen la huella y el verificador lo señala. NC y ND con número propio e IVA exacto; saldo = total − NC + ND; una NC que dejaría saldo negativo se rechaza, y de 6 NC simultáneas por todo el saldo se emite una. PF/NC/ND sin huecos en la auditoría de numeración. `npm run prueba:oficina` §6c: aprobar y emitir una NC desde la pantalla |
| F3.5 | Exportación contable (CSV/planilla para el sistema contable de CAMCA). Emisión fiscal ARCA | 20 de 20 | `e898089` 2026-09-23<br>`811ad1d` 2026-09-23 | `npm run prueba:exportacion`: el CSV bajado por HTTP y releído sin float cuadra al centavo fila por fila y en la fila de control (total del período con las NC restando = lo que queda por cobrar); el borrador no sale; una razón social con fórmula, «;» y comillas vuelve entera y escapada, y ninguna celda del archivo empieza con = + o @. `npm run prueba:oficina` §6c: se baja desde la pantalla |

## Objetivo 4 — Logística y dashboards de trazabilidad

| Paso | Qué | h | Commits | Verificación que lo respalda |
|---|---|---|---|---|
| F3.6 | Cuadrillas, personal y equipos | 25 de 25 | `4e5725b` 2026-09-23<br>`c6da131` 2026-09-23 | `npm run prueba:recursos`: licencia vencida ayer → «vencido», apto a 5 días → «urgente», a 20 → «próximo», seguro faltante → «falta»; el chofer queda inhabilitado hasta renovar, y la renovada deja la anterior como historia. Un activo no está en dos lugares: la base rechaza un INSERT de una segunda ubicación abierta, y ocho movimientos simultáneos del mismo baño dejan una sola abierta y una historia sin solapes. Una persona en dos cuadrillas se rechaza. `npm run prueba:oficina` §6d: desde la pantalla |
| F3.7 | Asignación y traslados | 25 de 25 | `a7830d8` 2026-09-23<br>`b2012ff` 2026-09-23 | `npm run prueba:asignacion`: doble asignación rechazada por cuadrilla, camioneta, ruta y persona (Ana cambió de cuadrilla y aun así no trabaja dos veces el mismo día; la base lo rechaza también por SQL directo); de 6 coordinadores por la misma camioneta, uno. Campaña «Los Azules» de 4 días planificada con 3 baños reservados; otra que se pisa un día con un baño o dos días con la camioneta se rechaza sin crear ninguno de sus días, diciendo cuáles; la licencia que vence el tercer día se advierte desde ese día. `npm run prueba:oficina` §6e: desde la pantalla |
| F3.8 | Panel de flota en vivo para supervisor (Wialon del lado del servidor, el token nunca llega al navegador) | 20 de 20 | `3a5af10` 2026-09-23<br>`d74988e` 2026-09-23 | `npm run prueba:flota`: el cron real contra un Wialon simulado; lo que el simulado mueve, el panel lo muestra, con el rastro y la cuadrilla del día. `grep` del token en `dist/`: cero en 185 archivos, y tampoco aparece en las respuestas, los logs, la auditoría ni el error de un token rechazado; el JS del panel no conoce la dirección de Wialon y la CSP no lo deja salir. `npm run prueba:oficina` §6f: posición nueva sin recargar la página |
| F3.9 | Dashboards de trazabilidad | 25 de 25 | `b34970c` 2026-09-23<br>`6cb3e17` 2026-09-23 | `npm run prueba:indicadores`: 16 cifras del tablero (cumplimiento, baños, remitos, km estimados y medidos, etapas del circuito, facturado y por facturar) iguales a consultas SQL escritas aparte, día por día, sin el día fuera del período; los desvíos, los mismos que la pestaña Desvíos. Un mes sin jornadas da cero y el % vacío. Paleta validada con el script de visualización. `npm run prueba:oficina` §6g |
| F3.10 | Portal del cliente (rol cliente) | 10 de 10 | `7afaccd` 2026-09-23<br>`c2c4df7` 2026-09-23 | `npm run prueba:portal`: 41 comprobaciones con dos clientes y un tercero fusionado en uno de ellos. Cada remito ajeno, en HTML y en PDF y desde los dos lados, da 404, y la respuesta es idéntica byte a byte a la de uno inexistente; recorriendo los ids sólo contestan los propios; las 10 rutas de la oficina le dan 404 y un método equivocado no devuelve 405. Cada uno ve exactamente sus desvíos sembrados, y ninguno de control interno. Quitar el acceso corta en el acto la sesión abierta, y reactivarlo no revive ninguna (la prueba negativa falla sin el arreglo). `npm run prueba:oficina` §6h: desde la pantalla, también a 390 px |

## Objetivo 5 — Gestión ambiental ISO 14001 y piloto de IA

| Paso | Qué | h | Commits | Verificación que lo respalda |
|---|---|---|---|---|
| F4.1 | Documentos controlados | 20 de 20 | `e273936` 2026-09-23 | `npm run prueba:sga`: 66 comprobaciones. Un documento con la revisión vencida figura «vencido» (y a 10 días «por vencer»); la historia conserva cada versión con qué cambió, quién la elaboró y quién la aprobó, y la v1 obsoleta se sigue abriendo byte a byte. Una sola vigente: la base la sostiene aun por SQL directo, y de seis aprobaciones simultáneas entra una con un solo eslabón de auditoría. Quien elaboró no aprueba; la v2 vuelve a pedir la toma de conocimiento; un cliente no ve nada (404). `npm run prueba:oficina` §6i: el ciclo desde la pantalla, coordinación y dirección en dos navegadores |
| F4.2 | Control operacional ambiental ligado a la operación | 25 de 25 | `c4d1b01` 2026-09-23 | `npm run prueba:ambiental`: 40 comprobaciones sobre una semana sembrada con los cinco casos (trazada al manifiesto M-0001, fuera de plazo, volumen bajo, en plazo con un aviso y no una alarma, sin descarga con alerta alta) y la **propiedad sobre toda la base**: ningún servicio ejecutado sin descarga ni alerta. Planta vencida, manifiesto repetido (escrito como sea), descarga anterior a la jornada o de una jornada sin servicios: rechazados; la base sostiene el manifiesto único y los litros aun por SQL directo. Lo de un viaje se reparte en proporción y la suma da lo que recibió la planta; anular libera el manifiesto y la jornada vuelve a «sin descarga». `npm run prueba:oficina` §6j: planta, descarga y registro imprimible desde la pantalla |
| F4.3 | No conformidades y acciones correctivas | 10 de 10 | `281d70b` 2026-09-23 | `npm run prueba:nc`: 46 comprobaciones. El ciclo entero por HTTP, de SGA-NC-000001 abierta a cerrada con la foto de la evidencia, y cada atajo rechazado con su código: verificar sin causa (TRANSICION_INVALIDA), con una acción pendiente (ACCIONES_PENDIENTES), con sólo la corrección (SIN_CORRECTIVA), cumplir con «listo», cambiar la evidencia de una cumplida, que la coordinación cierre lo que trató. «No eficaz» vuelve a tratamiento y la correctiva que no alcanzó deja de contar sin reescribirse. La base rechaza por SQL una cumplida sin evidencia y una cerrada sin verificación; la serie SGA-NC sale sana del auditor de numeración con una anulada. `npm run prueba:oficina` §6k: desde la pantalla, coordinación y dirección |
| F4.4 | Piloto OCR de remitos en papel | 0 de 35 | `cd74f04` 2026-09-24 | *Sin cerrar.* Pedida: Set etiquetado de remitos; precisión por campo medida; costo por remito medido |
| F4.5 | Informe del piloto | 0 de 10 | — | *Sin cerrar.* Pedida: Documento en `docs/` |
| F4.6 | Cierre del proyecto | 28 de 28 | `d9f5a53` 2026-09-24<br>`d32f08c` 2026-09-24<br>`b043fa3` 2026-09-24<br>`1bb4b15` 2026-09-24<br>`96f4b0f` 2026-09-24 | `node tools/aceptacion_integral.mjs`: las 37 verificaciones del plan en una pasada (reglas duras, build, dataset, 27 pruebas de backend de las cuatro fases y del cierre, interfaz, CSP y cuatro aceptaciones de punta a punta), **1.415 comprobaciones en verde** (después de la revisión adversarial). `node tools/ensayo_produccion.mjs`: la puesta en producción desde cero con cuatro navegadores —instalar por la pantalla con el token, entrar desde el «Ingresar» del sitio, alta del chofer y su teléfono, un día sin señal, remito certificado verificado por QR desde otro teléfono, disposición trazada y el cliente en su portal—, cero errores de JS y cero 500. Manuales por rol (`docs/manuales/`), documentación técnica (`docs/TECNICO.md` y la referencia que se genera del código), e informe final del ANR generado desde los trailers de git (`node tools/informe_anr.mjs` → `docs/INFORME-FINAL-ANR.md`) |

## Revisiones adversariales y trabajo transversal

No suman horas propias (corrigen pasos ya contabilizados), pero son parte de lo que respalda que cada fase quedó bien hecha.

| Paso | Commits |
|---|---|
| F0.20 | `df94797` Sistema visual: jerarquia de evidencia, tres niveles de aviso e iconos propios |
| F1-revision | `4b77088` F1-revision Clickjacking: la app se podia embeber en un marco ajeno<br>`fce403e` F1-revision Los endpoints nuevos se prueban por HTTP, no llamando a la libreria<br>`9409942` F1-revision Ocho hallazgos de la revision adversarial, verificados y arreglados<br>`d20bfdc` Anota la revision adversarial en la tabla de avance |
| F2-revision | `e9dab9b` F2-revision Trece hallazgos de la revisión adversarial, arreglados y probados<br>`2784445` Revisión adversarial de la Fase 2 anotada en el plan: fase cerrada |
| F3 | `de7943c` Diseño: tipografía y forma del panel y la app (typeset + quieter)<br>`9d4b3d7` Diseño: un solo día para Cierre y Documentos, alertas que llevan a su jornada<br>`2102e27` Diseño: Documentos cambia solo la fila, anuncia el resultado y lleva el foco<br>`87733d5` Diseño: remito y R28 con la identidad CAMCA<br>`b7074dc` Diseño: la barra de permanencia avanza con scaleX, no con width |
| F3-revision | `a3d558d` F3-revision: quince hallazgos de la revisión adversarial, arreglados y probados |
| F4-revision | `634f4df` F4-revision: veinte hallazgos de la revisión adversarial, arreglados y probados |

## Lo que encontraron las pruebas

| Paso | Qué apareció |
|---|---|
| F1.4 | **Dos deadlocks reales** bajo 50 emisiones concurrentes: `INSERT … ON DUPLICATE KEY UPDATE` sobre el contador, e `INSERT … SELECT` sobre una tabla vacía |
| F1.5 | La ruta del lunes daba 8 paradas en doble evidencia con 7 detenciones del camión: el dataset tiene **paradas que comparten coordenada**, y la gemela sin marcar se estaba llevando evidencia ajena |
| F1.6 | La parada atendida a las 23:30 está fuera de horario **y** fuera de secuencia: dos hechos distintos sobre la misma parada |
| F1.7 | La nota de un campo se imprimía debajo de un «No», diciendo lo contrario de la respuesta, en un papel que ve el cliente |
| F1.9 | `frame-src 'none'` **rompía el mapa de la página de contacto**. No se veía mirando la pantalla, sólo escuchando la consola |
| F1.10 | El botón «Confirmar» quedaba muerto después de la primera parada: **un chofer podía cerrar exactamente una parada por sesión de app**, sin ningún aviso |
| F2.1 | **La prueba de F1.4 fallaba en 3 de cada 6 corridas.** `Hash::auditar` tomaba la cabeza de la cadena con `ORDER BY id DESC LIMIT 1 FOR UPDATE`, que bloquea el hueco del final del índice: deadlock entre escritores, sin reintento, y el documento quedaba emitido mientras el proceso informaba error. Arreglado con una fila cabeza por cadena (0016) |
| F2.1 | El auditor de numeración sólo miraba la tabla `registro`: una serie nueva en otra tabla (los remitos) quedaba afuera sin que nadie lo notara |
| F2.1 | `Trabajo::mover()` estaba probado pero **ningún handler lo llamaba**: la oficina no tenía cómo verificar un trabajo, y sin verificar no hay remito |
| F2.2 | **Cerrar, reabrir y volver a cerrar una parada perdía el segundo cierre** (bug de Fase 0): la clave de negocio del sync lo tomaba como duplicado, se le confirmaba al teléfono y nunca se aplicaba. Hecha en el teléfono, sin hacer en la oficina, sin ningún aviso |
| F2.2 | Verificar una parada con la firma todavía en el teléfono pasaba: la fila de la evidencia nace con el primer trozo, así que contar las incompletas no la ve. Y un 409 al verificar dejaba igual el trabajo movido dos casilleros |
| F2.3 | El R28 decía «Firmado digitalmente» con sólo activar la firma en la configuración, **sin llevar firma alguna**: la leyenda miraba lo que la instalación podía hacer y no lo que el papel era |
| F2.3 | Un trabajo con remito ya en manos del cliente podía volver a «ejecutado» o anularse, dejando el papel afirmando algo que la oficina ya no sostenía |
| F2.5 | La firma sola no alcanza: con la clave (que vive en el servidor) la historia se reescribe y se refirma entera y **el verificador sin ancla no encuentra nada**. La prueba lo demuestra y deja el ancla como la única defensa contra ese caso |
| F2.6 | La aceptación del Objetivo 1 **no estaba en CI** aunque el plan decía que sí: ninguna prueba con base corría fuera de la máquina de desarrollo |
| F3.2 | **El control «cero respuestas 500» nunca funcionó en Windows**: `php -S` ahí no anota el código de estado, así que contaba siempre cero. Pasado a los eventos `excepcion`/`fatal` del log de la API, apareció en el acto un 500 real (una interpolación `«$servicio»` que PHP leía como otra variable) |
| F3.3 | Por F3.1 un remito conserva el cliente que tenía al emitirse. **Sin buscar las fusiones, el trabajo de un cliente fusionado no se le facturaba nunca a nadie**: no aparecía en la propuesta del que quedó, y al fusionado ya no se le puede armar una |
| F3.9 | **El verde de «hecha» y el marrón de «con motivo» de la barra de la jornada (Fase 1) son el mismo color para un daltónico** (ΔE 0,8 con deuteranopía). Ahí lo salva el rayado obligatorio que ya tenía; los gráficos nuevos se diseñaron para no depender de ese par |
| F3.10 | En el teléfono, **«Ver» y «PDF» del portal quedaban fuera de la pantalla**, dentro del scroll lateral de la tabla, y la comprobación de siempre («la página no se desborda») pasaba igual: la página no se desbordaba, la tabla sí. Lo mostró la captura, no la aserción; ahora se comprueba que el botón esté a la vista. Y el encabezado del portal decía «sin red» estando conectado |
| F4.2 | El formulario de descarga, **sin ninguna planta habilitada, ofrecía «Registrar»** y terminaba en «Tiene que estar entre 1 y 9223372036854775807»: un número que no le dice nada a nadie. Ahora dice que falta la planta y sólo ofrece cerrar |
| F4.4 | **La siembra del panel de oficina usaba la ruta del día de la semana**: el jueves la primera parada era de otro cliente y la prueba del portal (F3.10) no encontraba su remito. La batería había dado verde todos los días en que se corrió… que eran miércoles. Ahora siembra siempre la misma ruta |
| Cierre | **No existía la pantalla de usuarios y teléfonos** que el runbook de la Fase 0 mandaba usar («Dispositivos → generar código / revocar»). Dar de alta un chofer, o cortar un teléfono robado, necesitaba la consola del servidor, que en Hostinger compartido puede no haber. Apareció al escribir el manual del chofer contra la pantalla real |
| Cierre | **El deploy nunca había llegado a producción por el camino documentado**: los trabajos de GitHub Actions de la cuenta fallan sin arrancar un runner, y el sitio en línea lo sirve hPanel → Git desde la rama `deploy`. El backend no estaba publicado (`/api/` daba 404). De ahí `tools/publicar.mjs` y el instalador de un solo uso |
| Cierre | En la aceptación del Obj. 2 el diálogo de «no se hizo» se cerraba y la cola se contaba en el mismo instante: entre cerrar el diálogo y escribir la cola hay dos escrituras de IndexedDB de milisegundos. La prueba ahora espera; **queda anotado como riesgo residual** que un cierre en esa ventana exacta (la app muerta en esos milisegundos) mostraría la parada cerrada sin su evento en la cola. Cerrarla del todo pide escribir estado y cola en una sola transacción de IndexedDB |
| Cierre | Dos bajas cruzadas de administradores se trababan entre sí (cada una bloqueaba su fila y después quería la del otro) y dependían del reintento por deadlock. Ahora se bloquean todos los administradores activos en orden de id antes que nada: se ordenan, y la segunda ve que queda uno solo |

## Trazabilidad completa: commit → paso → objetivo

| Commit | Fecha | Paso | Objetivo | Asunto |
|---|---|---|---|---|
| `71beb7a` | 2026-06-16 | — | — | Configura deploy automático a Hostinger vía GitHub Actions |
| `134d307` | 2026-07-10 | — | — | Rebrand site from CIAF to CAMCA Servicios Integrales |
| `3f69f34` | 2026-09-09 | — | — | Agrega foto del camion CAMCA y corrige anios de experiencia a 4 |
| `35ea550` | 2026-09-09 | — | — | Corrige el dominio canonico a camcasoluciones.com.ar |
| `7acee8d` | 2026-09-22 | — | — | Plataforma Fase 0: nucleo del backend PHP y red de verificacion |
| `fd80b8b` | 2026-09-22 | — | — | Plataforma Fase 0: esquema MySQL, runner de migraciones y seed del dataset real |
| `7df8fc9` | 2026-09-22 | — | — | Arregla el formulario de contacto, que descartaba todas las consultas en silencio |
| `2666f0d` | 2026-09-22 | — | — | Endurece el pipeline de deploy y agrega el runbook |
| `9a0b8bc` | 2026-09-22 | — | — | Plataforma Fase 0: identidad por PIN sobre dispositivo enrolado |
| `be6c098` | 2026-09-22 | — | — | Plataforma Fase 0: shell de la PWA, cola de salida y arranque offline |
| `3415c5e` | 2026-09-22 | — | — | Plataforma Fase 0: planificacion del dia, hoja de ruta y sincronizacion de dos carriles |
| `37adb9b` | 2026-09-22 | — | — | Plataforma Fase 0: hoja de ruta, motor de permanencia y sincronizacion en vivo |
| `b834c2d` | 2026-09-22 | — | — | Plataforma Fase 0: service worker, la app abre sin servidor |
| `15a18f5` | 2026-09-22 | — | — | Plataforma Fase 0: Wialon del lado del servidor, con el token fuera del navegador |
| `9ef1f73` | 2026-09-22 | — | — | Plataforma Fase 0: backup cifrado que sale del proveedor, con restauracion probada |
| `7889f71` | 2026-09-22 | — | — | Agrega los dos handlers que faltaban y la regla de guard que los detecta |
| `68ae581` | 2026-09-22 | — | — | Documenta el estado de la Fase 0: que se construyo, que falta y que decisiones bloquean |
| `de2e700` | 2026-09-22 | — | — | Camara y firma, y la app pasa a version web |
| `c978824` | 2026-09-22 | — | — | Panel de oficina: cierre del dia, flota y las consultas del sitio |
| `f9adc45` | 2026-09-22 | — | — | Herramienta para el par de claves del backup, y quien custodia la privada |
| `d9ec6d7` | 2026-09-22 | — | — | Registra que las unidades de Wialon son de CAMCA bajo el nombre FRAM |
| `0be113b` | 2026-09-22 | — | — | Arregla seis defectos de presentacion verificados y los blinda con el guard |
| `df94797` | 2026-09-22 | F0.20 | Fase 0 | Sistema visual: jerarquia de evidencia, tres niveles de aviso e iconos propios |
| `045aff2` | 2026-09-22 | F1.1 | 1 | F1.1 Cierra la deuda de Fase 0: cero dialogos nativos y estado al dia |
| `b340b06` | 2026-09-22 | F1.1 | 1 | Actualiza la tabla de avance: F1.1 cerrado |
| `61e6f08` | 2026-09-22 | F1.2 | 1 | F1.2 Modelo R23/R28 versionado: un registro emitido es una foto, no una consulta |
| `065b5ba` | 2026-09-22 | F1.3 | 1 | F1.3 Maquina de estados del trabajo, con la matriz entera probada |
| `aa89258` | 2026-09-22 | F1.4 | 1 | F1.4 Numeracion correlativa sin huecos, y dos deadlocks reales que encontro |
| `ba6d242` | 2026-09-22 | F1.5 | 1 | F1.5 Conciliador telefono vs. flota, parada por parada |
| `f9c2f43` | 2026-09-22 | F1.6 | 1 | F1.6 Vista de desvios: lo planificado contra lo ejecutado |
| `33d5f24` | 2026-09-22 | F1.7 | 1 | F1.7 Emision imprimible de R23/R28: HTML A4 y PDF sin dependencias |
| `8f3d95b` | 2026-09-22 | F1.8 | 1 | F1.8 Mapa de la jornada, sin teselas, despues de medir el corredor |
| `29ab4b1` | 2026-09-22 | F1.9 | 1 | F1.9 CSP en modo enforce, con los hashes de cada pagina |
| `e8d2c22` | 2026-09-22 | F1.10 | 1 | F1.10 Aceptacion del Objetivo 1 de punta a punta, y el bug que encontro |
| `d1ae15b` | 2026-09-22 | F1.10 | 1 | Reescribe la tabla de avance: el hito del 30 % queda cerrado |
| `4b77088` | 2026-09-22 | F1-revision | 1 | F1-revision Clickjacking: la app se podia embeber en un marco ajeno |
| `fce403e` | 2026-09-22 | F1-revision | 1 | F1-revision Los endpoints nuevos se prueban por HTTP, no llamando a la libreria |
| `9409942` | 2026-09-23 | F1-revision | 1 | F1-revision Ocho hallazgos de la revision adversarial, verificados y arreglados |
| `d20bfdc` | 2026-09-23 | F1-revision | 1 | Anota la revision adversarial en la tabla de avance |
| `d6c6ca3` | 2026-09-23 | F2.1 | 2 | F2.1 Remito digital desde el R28 congelado, y la oficina puede verificar |
| `0f0ce32` | 2026-09-23 | F2.1 | 2 | Avance: F2.1 cerrado (242 h, 34,6 %) |
| `59d255b` | 2026-09-23 | F2.2 | 2 | F2.2 Conformidad del cliente, sin señal, hasta el remito |
| `04a693f` | 2026-09-23 | F2.2 | 2 | Avance: F2.2 cerrado (257 h, 36,7 %) |
| `b6abd45` | 2026-09-23 | F2.3 | 2 | F2.3 Certificación: cadena de remitos firmada con Ed25519 |
| `9ec2047` | 2026-09-23 | F2.3 | 2 | Avance: F2.3 cerrado (292 h, 41,7 %) |
| `57b493e` | 2026-09-23 | F2.4 | 2 | F2.4 Verificación pública: /verificar y el QR en el remito |
| `60b944f` | 2026-09-23 | F2.4 | 2 | Avance: F2.4 cerrado (307 h, 43,9 %) |
| `3bf3d9b` | 2026-09-23 | F2.5 | 2 | F2.5 Ancla diaria fuera del servidor y auditoría consultable |
| `77f458b` | 2026-09-23 | F2.5 | 2 | Avance: F2.5 cerrado (317 h, 45,3 %) |
| `a1f7798` | 2026-09-23 | F2.6 | 2 | F2.6 Aceptación del Objetivo 2 de punta a punta, y en CI |
| `58fbfdc` | 2026-09-23 | F2.6 | 2 | Avance: F2.6 cerrado, Fase 2 completa (337 h, 48,1 %) |
| `e9dab9b` | 2026-09-23 | F2-revision | 2 | F2-revision Trece hallazgos de la revisión adversarial, arreglados y probados |
| `2784445` | 2026-09-23 | F2-revision | 2 | Revisión adversarial de la Fase 2 anotada en el plan: fase cerrada |
| `003f0d0` | 2026-09-23 | F3.1 | 3 | F3.1 Maestro de clientes: CUIT validado y fusión reversible con confirmación |
| `5a3d7bd` | 2026-09-23 | F3.1 | 3 | Avance: F3.1 cerrado (352 h, 50,3 %) |
| `5fc35c0` | 2026-09-23 | F3.2 | 3 | F3.2 Tarifario (backend) y el control de errores 500 que no controlaba |
| `de7943c` | 2026-09-23 | F3 (transversal) | 3 y 4 | Diseño: tipografía y forma del panel y la app (typeset + quieter) |
| `9d4b3d7` | 2026-09-23 | F3 (transversal) | 3 y 4 | Diseño: un solo día para Cierre y Documentos, alertas que llevan a su jornada |
| `2102e27` | 2026-09-23 | F3 (transversal) | 3 y 4 | Diseño: Documentos cambia solo la fila, anuncia el resultado y lleva el foco |
| `87733d5` | 2026-09-23 | F3 (transversal) | 3 y 4 | Diseño: remito y R28 con la identidad CAMCA |
| `b7074dc` | 2026-09-23 | F3 (transversal) | 3 y 4 | Diseño: la barra de permanencia avanza con scaleX, no con width |
| `1eb7cf1` | 2026-09-23 | F3.2 | 3 | F3.2: pantalla de Tarifas (cotizar, cargar y cerrar) |
| `3f2a50b` | 2026-09-23 | F3.2 | 3 | Plan: F3.2 cerrado (372 h, 53,1 %) |
| `08fa80c` | 2026-09-23 | F3.3 | 3 | F3.3: motor de propuesta de facturación |
| `65201dc` | 2026-09-23 | F3.3 | 3 | Plan: F3.3 cerrado (417 h, 59,6 %) |
| `036be2a` | 2026-09-23 | F3.4 | 3 | F3.4: aprobación, cierre y notas de crédito y débito |
| `739ba0c` | 2026-09-23 | F3.4 | 3 | Plan: F3.4 cerrado (437 h, 62,4 %) |
| `e898089` | 2026-09-23 | F3.5 | 3 | F3.5: exportación contable |
| `811ad1d` | 2026-09-23 | F3.5 | 3 | Plan: F3.5 cerrado (457 h, 65,3 %) |
| `4e5725b` | 2026-09-23 | F3.6 | 4 | F3.6: cuadrillas, personal y equipos |
| `c6da131` | 2026-09-23 | F3.6 | 4 | Plan: F3.6 cerrado (482 h, 68,9 %) |
| `a7830d8` | 2026-09-23 | F3.7 | 4 | F3.7: asignación diaria y campañas de varios días |
| `b2012ff` | 2026-09-23 | F3.7 | 4 | Plan: F3.7 cerrado (507 h, 72,4 %) |
| `3a5af10` | 2026-09-23 | F3.8 | 4 | F3.8: panel de flota en vivo |
| `d74988e` | 2026-09-23 | F3.8 | 4 | Plan: F3.8 cerrado (527 h, 75,3 %) |
| `b34970c` | 2026-09-23 | F3.9 | 4 | F3.9: dashboards de trazabilidad |
| `6cb3e17` | 2026-09-23 | F3.9 | 4 | Plan: F3.9 cerrado (552 h, 78,9 %) |
| `7afaccd` | 2026-09-23 | F3.10 | 4 | F3.10: portal del cliente |
| `c2c4df7` | 2026-09-23 | F3.10 | 4 | Plan: F3.10 cerrado (562 h, 80,3 %) |
| `a3d558d` | 2026-09-23 | F3-revision | 3 y 4 | F3-revision: quince hallazgos de la revisión adversarial, arreglados y probados |
| `e273936` | 2026-09-23 | F4.1 | 5 | F4.1: documentos controlados del SGA |
| `883b5cd` | 2026-09-23 | — | — | Plan: F4.1 cerrado (582 h, 83,1 %) |
| `b28052b` | 2026-09-23 | — | — | Plan: F4.1, la cuenta exacta de comprobaciones |
| `c4d1b01` | 2026-09-23 | F4.2 | 5 | F4.2: disposición de efluentes ligada a la operación |
| `7e7c46c` | 2026-09-23 | — | — | Plan: F4.2 cerrado |
| `281d70b` | 2026-09-23 | F4.3 | 5 | F4.3: no conformidades y acciones correctivas |
| `2d27ed2` | 2026-09-23 | — | — | Plan: F4.3 cerrado |
| `cd74f04` | 2026-09-24 | F4.4 | 5 | F4.4: piloto de OCR de remitos en papel |
| `d9f5a53` | 2026-09-24 | F4.6 | 5 | Cierre: usuarios y teléfonos desde el panel |
| `d32f08c` | 2026-09-24 | F4.6 | 5 | Sitio: «Ingresar» a la plataforma desde la barra de navegación |
| `b043fa3` | 2026-09-24 | F4.6 | 5 | Cierre: manuales por rol y documentación técnica |
| `1bb4b15` | 2026-09-24 | F4.6 | 5 | Cierre: instalador de un solo uso, aceptación integral y ensayo de producción |
| `96f4b0f` | 2026-09-24 | F4.6 | 5 | Cierre: guía de producción, script de publicación y el instalador sin API |
| `634f4df` | 2026-09-24 | F4-revision | 5 | F4-revision: veinte hallazgos de la revisión adversarial, arreglados y probados |
| `1fddff3` | 2026-09-24 | — | — | Plan: F4.6 cerrado y revisión de la Fase 4 (645 h, 92,1 %) |

95 commits en total; 68 con trailer de paso. Los que no lo tienen son del sitio institucional previo a la plataforma, de la Fase 0 (anterior al protocolo del plan) y de avance del plan.
