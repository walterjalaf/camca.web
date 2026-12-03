# Plan maestro — Plataforma CAMCA (700 h, Objetivos 1 a 5)

Este documento **continúa** el plan de la Fase 0 (19 pasos, ver `docs/deploy/ESTADO-FASE0.md`)
hasta cubrir las 700 h del *Presupuesto 2* (cotización CIAF 022). Lo ejecuta Claude Code
**de corrido, sin frenar entre fases**. No hay plazos de calendario: cada paso tarda lo que haga
falta para quedar **bien hecho y verificado**. Las horas de cada paso son la **equivalencia
presupuestaria** (lo que ese trabajo vale contra el presupuesto del ANR), no un límite de tiempo.

> **Hito inmediato — 30 % del proyecto (210 h) para el 23/09/2026.**
> Fase 0 en código (100 h) + Fase 1 bloque A completo (F1.1 a F1.10, 112 h) = **212 h = 30,3 %**.
> Es la prioridad número uno: primero cerrar el bloque A entero y verificado, y después seguir.

---

## 1. Protocolo de ejecución continua (obligatorio)

1. **No se frena al terminar una fase.** Al cerrar un paso se actualiza la tabla de avance (§7),
   se commitea y se arranca el siguiente, en orden. Al cerrar una fase se pasa a la siguiente sin
   pedir permiso.
2. **Una decisión del cliente que falta no bloquea.** Se adopta el **supuesto por defecto** de §6,
   se implementa de forma **reversible** (configurable, no hardcodeado), se anota en
   `docs/SUPUESTOS.md` (qué se asumió, por qué, cómo revertirlo) y se sigue.
3. **Lo que necesita una persona va a `docs/PENDIENTES-HUMANOS.md`** (acceso a hPanel, jornada con
   chofer, custodia de claves, correcciones en campo) y **no detiene** el desarrollo.
4. **Sólo se frena y se pregunta al usuario** ante: un deploy a producción o push a `main`, una
   acción destructiva sobre datos reales, la necesidad de una credencial real, o un riesgo de
   seguridad que no se pueda resolver sin cambiar el alcance.
5. **"Hecho" = verificado.** Cada paso lleva una verificación **ejecutable** (script en `tools/`,
   prueba en CI o captura), con la prueba negativa cuando aplica. Build + `guard` en verde, y
   `npm run prueba:ui` en verde en todo paso que toque la app. Un paso sin verificación no suma
   horas al avance.
6. **Se mantienen las reglas duras R1–R8** de la Fase 0 (cola sagrada, login offline, migraciones
   sólo aditivas con `-- FIN`, rate limit por identidad, nada que dependa de APIs que Safari no
   tiene, el corte de sesión nunca bloquea la captura, guarda de SAPI en `cli/`, sin bulk de tiles
   OSM).
7. **Ramas:** una por fase (`plataforma-fase1`, `plataforma-fase2`…), creada desde la anterior.
   **Nunca merge a `main` ni deploy sin OK del usuario.**
8. **Commits en castellano**, uno por paso o sub-paso, con trailer de trazabilidad para el
   informe del ANR:
   ```
   Obj: 1
   Paso: F1.3
   ```
9. **Revisión adversarial al cerrar cada fase** (`/code-review high` o equivalente). Los hallazgos
   confirmados se arreglan **antes** de dar la fase por cerrada.
10. **Nunca se llama "certificado"** a algo mientras `firma_alg = 'ninguna'`.

---

## 2. Fase 1 — Trazabilidad completa (Obj. 1) · 112 h · **bloque del hito 30 %**

Rama `plataforma-fase1`.

| # | Paso | h | Verificación |
|---|---|---|---|
| F1.1 | **Cierre de deuda de Fase 0**: cero diálogos nativos en la app (el `prompt()` de cantidad/motivo ya lo reemplazó el diálogo de evidencia; queda el `confirm()` de `entrar.js`); actualizar `ESTADO-FASE0.md` con lo commiteado después (cámara/firma, panel de oficina) | 6 | `npm run prueba:ui` en verde, incluida la comprobación de cero `alert`/`confirm`/`prompt` (`promptInstalar.prompt()` es la API de instalación de la PWA y no cuenta) |
| F1.2 | **Modelo R23/R28 configurable**: `formulario_def` (esquema JSON **versionado**; un registro emitido guarda la versión con la que se emitió), R23 = orden de trabajo planificada (cliente, sitio, servicio, cantidades, fecha), R28 = registro de ejecución derivado de `parada_ejecucion` | 14 | Migraciones aditivas aplican desde base vacía y sobre la de Fase 0; cambiar el esquema no altera registros ya emitidos |
| F1.3 | **Máquina de estados del trabajo**: `planificado → asignado → en_curso → ejecutado → verificado → certificado → facturable → facturado`, más `reprogramado`/`anulado` con motivo obligatorio. Una sola función de transición en PHP, tabla de transiciones permitidas, cada cambio auditado | 12 | Prueba de todas las transiciones ilegales → rechazadas; historial completo reconstruible |
| F1.4 | **Numeración formal R23/R28**: correlativo por serie sin huecos, transaccional; un anulado no libera su número | 6 | 50 emisiones concurrentes → 50 números consecutivos únicos; detector de huecos en CLI |
| F1.5 | **Conciliador teléfono vs. flota por parada**: el motor de permanencia corre en el servidor sobre `gps_posicion`; cada parada queda como *doble evidencia* / *sólo flota* / *sólo teléfono* / *contradicción* | 16 | Casos sintéticos de las 4 clases + jornada reconstruida con el dataset real |
| F1.6 | **Vista de desvíos planificado vs. ejecutado** (supervisor): omitidas, fuera de horario, cantidad distinta, fuera de orden, km plan vs. real; por día, semana, ruta y cliente | 16 | Jornada sembrada con desvíos conocidos → la vista muestra exactamente esos |
| F1.7 | **Emisión de R23/R28**: HTML imprimible con CSS de impresión y PDF (ver §6, supuesto S5) con número, versión de formulario y evidencias | 12 | PDF generado para una jornada completa; los números coinciden con F1.4 |
| F1.8 | **Mapa offline por corredor**: teselas sólo del corredor real de las rutas (buffer ~2 km), servidas desde el propio hosting, detrás de un selector; **la lista sigue siendo el modo por defecto** (R8) | 16 | Modo avión: el mapa del corredor se ve; fuera del corredor degrada sin romper; peso total medido y anotado |
| F1.9 | **Staging y CSP en modo enforce**: entorno de preview (subdominio si hPanel lo permite, si no `npm run preview` + checklist), CSP enforce sin romper la app ni el sitio | 6 | Recorrida completa de la app y del sitio con CSP enforce: cero violaciones en consola |
| F1.10 | **Aceptación automatizada del Obj. 1**: jornada completa de punta a punta (planificar → capturar offline → sincronizar → conciliar → desvíos → emitir R28) | 8 | Script único en `tools/` que corre verde; queda como regresión en CI |

**F1.10 cerrado → hito 30 % CUMPLIDO** (212 h de 700 = 30,3 %). Queda la revisión adversarial de la fase antes de pasar a la Fase 2.

---

## 3. Fase 2 — Remito digital y certificación (Obj. 2) · 125 h

Rama `plataforma-fase2`.

| # | Paso | h | Verificación |
|---|---|---|---|
| F2.1 | **Remito digital** generado desde la ejecución verificada: ítems, cantidades, sitio, hora, evidencias; razón social configurable (S3) | 30 | Remito de una jornada real del dataset, completo y consistente con R28 |
| F2.2 | **Conformidad del cliente**: firma (ya capturada en Fase 0), nombre y aclaración del receptor, observaciones, rechazo con motivo; funciona offline | 15 | Firma sin señal → sincroniza → remito conformado; rechazo queda trazado |
| F2.3 | **Certificación**: hash SHA-256 encadenado por remito + firma **Ed25519** del servidor (`sodium`; si falta, `openssl` — ver preflight), clave privada en `camca_priv/`, `firma_alg` real | 35 | Alterar un byte de un remito viejo rompe la cadena y el verificador lo señala exactamente |
| F2.4 | **Verificación pública**: `/verificar/{codigo}` sin login + QR en el PDF; muestra sólo lo necesario (sin datos personales de más) | 15 | Escanear el QR desde otro teléfono verifica; código inexistente → 404 |
| F2.5 | **Anclaje externo y auditoría**: el hash de cabeza diario viaja con el backup cifrado fuera del proveedor y por mail; auditoría consultable | 10 | Restaurar backup + verificar cadena completa contra el ancla |
| F2.6 | **Aceptación Obj. 2** automatizada | 20 | Script de punta a punta en CI |

---

## 4. Fase 3 — Facturación (Obj. 3) y logística + dashboards (Obj. 4) · 225 h

Rama `plataforma-fase3`.

| # | Paso | h | Verificación |
|---|---|---|---|
| F3.1 | **Maestro de clientes normalizado**: herramienta de fusión con confirmación humana (Terusi / Terusi Costanera / Terusi UCC), CUIT con dígito verificador | 15 | Fusión reversible; CUIT inválido rechazado |
| F3.2 | **Tarifario** por cliente × servicio con vigencias (desde/hasta), mínimos, adicionales por km/hora | 20 | Precio correcto en el borde de una vigencia |
| F3.3 | **Motor de propuesta de facturación**: sólo trabajo `certificado`; cada línea apunta a sus remitos; importes en centavos enteros; IVA | 45 | Propiedades: nada se factura dos veces, Σ líneas = total, toda línea tiene remito certificado |
| F3.4 | **Aprobación, cierre y ajustes**: propuesta aprobada queda inmutable; los ajustes van por nota de crédito/débito | 20 | Intentar editar una aprobada → rechazado y auditado |
| F3.5 | **Exportación contable** (CSV/planilla para el sistema contable de CAMCA). Emisión fiscal ARCA: fuera de alcance salvo decisión (S6) | 20 | Export reimportado cuadra al centavo |
| F3.6 | **Cuadrillas, personal y equipos**: alta de `activo` unitario (baños, módulos), personal con vencimientos (licencia, apto médico), vehículos (VTV, seguro) | 25 | Alerta por vencimiento; un activo no puede estar en dos lugares a la vez |
| F3.7 | **Asignación y traslados**: cuadrilla × jornada, campañas multi-día (Los Azules), detección de conflictos | 25 | Doble asignación rechazada; campaña de 4 días planificada |
| F3.8 | **Panel de flota en vivo** para supervisor (Wialon del lado del servidor, el token nunca llega al navegador) | 20 | `grep` de token en `dist/` da cero; posiciones actualizadas |
| F3.9 | **Dashboards de trazabilidad**: cumplimiento, desvíos, km, servicios, facturable vs. facturado | 25 | Números cruzados contra consultas SQL directas |
| F3.10 | **Portal del cliente** (rol cliente): sus remitos, certificados y desvíos; aislamiento probado (recurso ajeno → 404, nunca 403) | 10 | Prueba de aislamiento entre dos clientes |

---

## 5. Fase 4 — ISO 14001 y piloto de IA (Obj. 5) + cierre · 128 h

Rama `plataforma-fase4`.

| # | Paso | h | Verificación |
|---|---|---|---|
| F4.1 | **Documentos controlados**: versión, aprobación, vigencia, distribución | 20 | Documento vencido marcado; historial de versiones |
| F4.2 | **Control operacional ambiental ligado a la operación**: disposición de efluentes de baños químicos (dónde, cuánto, planta habilitada, manifiesto), registros ambientales derivados de la ejecución | 25 | Cada servicio ejecutado tiene su trazabilidad de disposición o una alerta |
| F4.3 | **No conformidades y acciones correctivas** | 10 | Ciclo completo abierta → cerrada con evidencia |
| F4.4 | **Piloto OCR de remitos en papel**: foto → extracción con la API de Claude del lado del servidor (clave en `camca_priv/`) → **borrador** → validación humana obligatoria → registro. Nunca se auto-confirma | 35 | Set etiquetado de remitos; precisión por campo medida; costo por remito medido |
| F4.5 | **Informe del piloto**: precisión, errores típicos, costo, recomendación | 10 | Documento en `docs/` |
| F4.6 | **Cierre del proyecto**: manuales por rol (chofer, supervisor, oficina, cliente), documentación técnica, aceptación integral, **informe final para el ANR** con trazabilidad commit → paso → objetivo (a partir de los trailers `Obj:`/`Paso:`) | 28 | Informe generado desde `git log`; aceptación integral verde |

---

## 5 bis. Fase 5 — Los Azules en la plataforma (ampliación) · 180 h

Rama `plataforma-fase5`. **Fuera de las 700 h del Presupuesto 2**: el 09/10/2026
Walter pidió «dejar todo en una sola plataforma», es decir, que lo que hoy hace
la app aparte de Juli para Los Azules (`docs/CAMCA-JULI-COMPARACION.md`) lo haga
la plataforma, y que la app de Juli se dé de baja. Las horas se cuentan aparte
(§7) y con trailer `Obj: 5bis`.

**Lo que mostró el REG 28 real** (`docs/referencias/REG 28-REGISTRO DIARIO
CAMCA .xlsx`, recibido el 09/10/2026, fuera de git): la hoja «CERTIFICACIÓN LOS
AZULES» es el respaldo **mensual** con el que CAMCA certifica ante el cliente.
Resume por **punto de servicio** (Predio Calingasta, Km 0, Km 14, Km 19, Km 22,
Km 27, Candadito, La Virgencita, Barrealito) cuántas **limpiezas** y cuántos
**desagotes** hubo, lista cada servicio con su número de remito, su disposición
final y el operador, y lleva observaciones y las firmas de CAMCA y de Los
Azules. Las observaciones de esa hoja son errores de carga a mano (un remito en
dos desagotes, un número fuera de serie, un nombre de cliente mal escrito):
exactamente lo que la plataforma evita por construcción. Por eso la propuesta
original (certificar por día, supuesto S28) cambia: **se certifica por mes**
(FJ.12), desde los remitos que la plataforma ya emite por parada.

**El modelo.** Los puntos de servicio son **sitios** del cliente; los baños son
**equipos** (`activo`) con su número. Una campaña (F3.7) genera la jornada de
cada día (FJ.4). En esa jornada el chofer abre su **turno**, va agregando los
puntos donde trabaja (paradas no planificadas, FJ.6) y en cada uno registra
**cada baño por su número con dos fotos** (por fuera y por dentro) y cada
**desagote con sus litros**. Odómetro y combustible van por vehículo. Lo que se
certifica sale de lo mismo que ya se certifica: R28 → remito firmado con QR →
certificación mensual.

| # | Paso | h | Verificación |
|---|---|---|---|
| FJ.1 | **Correcciones previas**: el PIN dejaba afuera al chofer después de su primera entrada con señal (la sesión renovada guardaba cifrado un secreto vacío); las fotos JPEG quedaban guardadas como WebP | 4 | `node tools/prueba_ingreso.mjs`: dos entradas con señal seguidas, una sin señal y un PIN equivocado, en Chromium contra servidor y base reales (sin el arreglo: 6 fallas). `php tools/prueba_adjuntos.php`: JPEG, WebP y PNG por sus bytes, por trozos, y lo que no es imagen se guarda como binario sin trabar el carril del teléfono |
| FJ.2 | **El cierre del día llega al servidor**: `sync_batch` aplica `jornada_cerrada` (idempotente, sólo desde «en curso» o «planificada», sólo el chofer de la jornada o de su asignación) | 4 | Mismo lote tres veces → una transición y un eslabón de auditoría; jornada ajena → rechazada con motivo; jornada ya confirmada por la oficina → no cambia |
| FJ.3 | **Varias rutas y varios choferes por día**: migración 0032 (la ruta deja de ser única por día de la semana); `planificar_dia` materializa todas las rutas activas del día (hoy sólo una); `GET /dia` devuelve las jornadas del chofer (la suya, la de su cuadrilla asignada o una sin asignar); la app elige la jornada por id y no por fecha | 8 | Dos choferes el mismo día: cada uno ve sólo la suya; uno sin asignación no ve la asignada a otro; un tercero de la misma cuadrilla sí puede cargar |
| FJ.4 | **Las campañas generan jornadas**: migración 0033 (`jornada.ruta_id` admite NULL, `campana_id`, `asignacion_id`); cada día de la campaña tiene su jornada, con una parada en el sitio de la campaña si lo tiene; los `JOIN ruta_plantilla` pasan a `LEFT JOIN` y la jornada se nombra por la campaña | 12 | Campaña de 4 días → 4 jornadas; repetir no duplica; cancelada → sin jornada; regresión: desvíos, facturación, indicadores, documentos y flota sin cambios |
| FJ.5 | **Turnos** mañana / tarde / noche en las jornadas de campaña: migración 0034 (`turno`, único por jornada y turno), eventos `turno_iniciado` / `turno_cerrado`, pantalla de turno | 14 | Iniciar y cerrar con reenvíos → una fila; turno repetido → rechazo con motivo, nunca silencioso; chofer ajeno → rechazado; en Chromium, sin señal |
| FJ.6 | **Servicio por unidad**: migración 0035 (`servicio_unidad`: limpieza de un baño o desagote, número declarado y equipo, posición, litros; `evidencia.servicio_id` y `categoria`). Baño por número con dos fotos obligatorias en el teléfono (el servidor nunca rechaza por fotos: marca «evidencia incompleta», R1); desagote con litros; puntos agregados en el momento; el diálogo guarda su borrador | 26 | Baño con 2 fotos → 2 evidencias con su categoría y su posición en el servidor; reenvío → 1 fila; número fuera del inventario → `fuera_inventario`; desagote sin litros → rechazado con motivo; en Chromium: cerrar el navegador a mitad de un baño y recuperarlo |
| FJ.7 | **Desagotes en el módulo ambiental**: recolectado = litros reales de los desagotes + baños × litros por baño; el panel dice qué es dato y qué estimación | 6 | Desagote de 3.000 L + 10 baños → 5.000 L; uno anulado no suma |
| FJ.8 | **Odómetro declarado** por vehículo y día: migración 0036, sólo dígitos, fin ≥ inicio, inicio ≥ último fin del vehículo, tope diario; escribe `jornada.km_odo` con fuente `declarado`; desvío si no coincide con el GPS | 12 | 45.820 → 46.010: 190 km declarados; «45.820» con punto se lee 45820; fin menor → bloqueado en el teléfono y marcado en el servidor; diferencia con el GPS mayor que la tolerancia → desvío |
| FJ.9 | **Combustible**: migración 0037, cargas por vehículo y jornada (litros, km optativo, ticket como foto) | 10 | Dos cargas suman bien; 0 L o más del tope → rechazado; uuid repetido → 1 fila |
| FJ.10 | **Imágenes en los PDF**: `Pdf.php` inserta JPEG; WebP → JPEG con GD si está, si no un recuadro «foto no disponible» | 8 | PDF con fotos válido (abre y las muestra); archivo dañado → recuadro y el PDF sale igual |
| FJ.11 | **Informe del turno** (el PDF que hoy manda Juli, ahora del servidor): encabezado, km, combustible, baños y desagotes, detalle con las dos fotos lado a lado; lo que no subió figura «pendiente». En el teléfono, «Preparar» y «Compartir» con un toque reciente (evita el defecto 4 de Juli). El remito de la parada lleva los números de baño y los litros | 14 | Turno con 3 baños y 1 desagote → 6 fotos y los totales; otro chofer → 404; sin fotos subidas → «pendiente» |
| FJ.12 | **Certificación mensual por cliente** (reemplaza la hoja «CERTIFICACIÓN LOS AZULES»): resumen por punto (limpiezas, desagotes, litros), detalle con fecha, remito, disposición final, operador y estado; observaciones automáticas; firmas de CAMCA y del cliente. Se emite congelada y numerada (`CERT-A-000001`), HTML y PDF | 14 | Un mes sembrado con los casos de la hoja real: los conteos por punto coinciden con SQL escrito aparte; corregir una jornada después deja la emitida igual byte a byte; un servicio sin remito o sin disposición aparece en observaciones |
| FJ.13 | **Panel de oficina**: turnos por campaña y día, galería por baño, conciliación de números fuera del inventario, combustible (L/100 km por vehículo y mes), km declarado frente a GPS, certificaciones | 16 | Conciliar un número lo vincula al equipo; el chofer no entra (403); en Chromium |
| FJ.14 | **Portal del cliente**: unidades atendidas por día y sus certificaciones | 6 | Otro cliente → 404 |
| FJ.15 | **Importación desde Supabase** (optativa): `cli/importar_juli.php`, idempotente, contra un Supabase simulado | 12 | Dos corridas dan los mismos conteos; una fila sin puntos se informa |
| FJ.16 | **Documentación y aceptación**: manuales, SUPUESTOS, PENDIENTES, técnica; aceptación de punta a punta de Los Azules sumada a la integral | 8 | `node tools/aceptacion_integral.mjs` en verde |
| FJ.17 | **Transición**: piloto en paralelo, criterio de corte y baja de la app de Juli | 6 | Guía de corte y la redirección lista para que la aplique quien tiene la cuenta de Cloudflare |

**Orden:** FJ.1 a FJ.4 primero (destraban todo lo demás), después FJ.5 y FJ.6,
FJ.7 a FJ.9, FJ.10 a FJ.12, FJ.13 y FJ.14, y al final FJ.15 a FJ.17. Revisión
adversarial al cerrar la fase (§1.9).

### Revisión adversarial de la Fase 5 (13/10/2026)

Cuatro revisiones en paralelo (sincronización y datos; documentos y portal;
el teléfono; panel, importación y corte) sobre `fca0606..2872eb2`. Lo
confirmado se arregló antes de cerrar la fase; las pruebas nuevas son
`prueba_revision_fase5.mjs` (el campo, con dos teléfonos de la misma
cuadrilla) y `prueba_revision_fase5_servidor.php`. Con los arreglos, `node tools/aceptacion_integral.mjs`:
57 de 57, 2.070 comprobaciones. La batería guarda ahora lo que falla en un
primer intento: así apareció que `prueba_numeracion` (Objetivo 1) suponía que
el R28 número 1 era el de una parada fija, y con las emisiones en paralelo a
veces no lo era. Se corrigió la prueba.

| Gravedad | Hallazgo | Cómo quedó |
|---|---|---|
| Alta | **Dos teléfonos de la misma cuadrilla sin señal que agregaban un punto elegían el mismo número**: el segundo se tomaba por un reenvío del primero y sus baños, fotos y cierre quedaban en el punto del otro (lo encontraron dos revisiones por separado) | El punto agregado lleva su uuid (0040); el servidor le asigna el número (el pedido si está libre, si no el siguiente) y resuelve por el uuid todo lo que el teléfono manda de ese punto, antes de guardar el evento |
| Alta | **«Deshacer» una parada anulaba los baños de todos los turnos**; y en una campaña, para cargar los de la tarde había que deshacer los de la mañana | «Sumar baños» en una parada hecha; «Deshacer» anula sólo lo del turno que la deshace; la cantidad de una parada baño por baño son sus baños vigentes |
| Alta | **Con dos turnos abiertos a la vez, el teléfono de la tarde tomaba el turno de la mañana** y le cargaba (y le deshacía) los baños (lo mostró la prueba nueva) | El turno abierto de un teléfono es el de su chofer, o uno abierto ahí que todavía no llegó |
| Alta | **«Hoy» era el del día en que se bajó la hoja de ruta**: abierta al otro día sin señal, el teléfono trabajaba sobre la jornada de ayer | El teléfono calcula «hoy» cada vez que pinta |
| Media | **El turno noche desaparecía a la medianoche**, sin poder cerrarse | `/dia` manda la jornada de ayer mientras tenga un turno abierto, y el teléfono conserva la que tiene algo sin mandar |
| Media | **La salida del odómetro desde el segundo teléfono de la cuadrilla** (que no sabía de la primera) se rechazaba para siempre y le trababa la cola | La salida del día es la primera y la de otro turno se acepta sin pisarla; la llegada es la última |
| Media | **El borrador de los baños se borraba antes de encolar el cierre**, y un error a mitad de camino cerraba el diálogo sin aviso | Se borra con el cierre ya en la cola; el error se muestra en la pantalla |
| Media | **«3.000» litros eran 3** (el campo numérico del navegador) | Se leen como el odómetro: 3.000 son tres mil |
| Media | **«Preparar el informe» armaba el PDF con las fotos todavía subiendo** | Espera la sincronización en curso y dice cuántas fotos faltan |
| Media | **Una salida menor que la última de la camioneta no dejaba abrir el turno**, y sin turno no se cierra ninguna parada | Se avisa; si el chofer insiste, va y el servidor la deja observada |
| Media | **Cancelar una campaña borraba el día de hoy y los pasados** si todavía no había llegado nada del teléfono | Sólo se retiran los días que no empezaron |
| Media | **El día cerrado sin señal quedaba «confirmado» antes de que subiera la primera foto** | El teléfono dice al cerrar qué adjuntos tiene en la cola y el servidor los espera |
| Media | **El informe del turno, que se le manda a Los Azules, mostraba los puntos de otro cliente** atendidos en el mismo viaje | En una campaña, sólo los puntos del cliente |
| Media | **El motivo libre del chofer iba a la certificación** que firma el cliente | Sólo los motivos de la lista habitual, como en el portal (S15) |
| Media | **Importación**: una foto que fallaba no se volvía a intentar; un número escrito como lugar caía en el sitio de otro cliente; un error de base cortaba la corrida | Las fotos que faltan se recuperan en la corrida siguiente; un número es un sitio sólo desde el mapa y del mismo cliente; cada fila se informa por separado |
| Media | **El consumo dividía los litros del mes por los km de los días con odómetro** | Cuenta las cargas de esos mismos días |
| Baja | Un duplicado al aplicar un evento se tomaba por un reenvío; el odómetro aceptaba otra camioneta; un chofer de otra cuadrilla veía las fotos de una jornada de campaña sin chofer; una foto podía colgarse del baño de otra jornada; un servicio podía decir que era de un turno de otra jornada | Cada uno rechazado con su motivo o filtrado por la jornada |
| Baja | PDF: el caché de JPEG podía quedar a medias; una imagen chica en bytes y enorme en píxeles tiraba el informe; una fila de tabla más alta que la hoja se dibujaba fuera del papel | Caché atómico y verificado; tope de 25 millones de píxeles; la fila se recorta y lo dice |
| Baja | Portal con `formato[]=` daba 500; el informe no lo podía abrir el chofer de un turno importado; doble toque en «Agregar un punto»; diálogos sin foco; borradores de baños que nunca se borraban; la galería seguía bajando fotos de un día repintado; la página de corte ignoraba un turno ya enviado, el punto a medio cargar y los km | Arreglados |

**Riesgos que quedan anotados:**

- Un evento que el servidor rechaza para siempre (por ejemplo, un segundo
  «mañana» en la misma jornada) sigue en la cola del teléfono con su motivo:
  el chofer lo ve, pero la oficina no. Mostrar en el panel los rechazos que
  no se van a resolver solos es trabajo aparte.
- Dos teléfonos que cierran la misma parada en el mismo turno de cierre: el
  segundo cierre (y su conformidad) se toma por un reenvío. Los baños de los
  dos sí quedan.
- El borrador de los baños guarda las fotos dentro del registro: con muchos
  baños por parada cada guardado reescribe varios MB. Se guarda medio segundo
  después de la última tecla y se borra al cerrar la parada.

---

## 5 ter. Fase 6 — La certificación de Juli en la plataforma (ampliación) · 260 h

Rama `plataforma-fase6`, creada desde `plataforma-fase5`. **Fuera de las 700 h
del Presupuesto 2**, como la Fase 5: commits con trailer `Obj: 5ter` y
`Paso: FC.n`. El 20/10/2026 Walter pasó el HTML de una **segunda** app de Juli,
«Certificación de servicios» de Los Azules, que ya se usa con datos reales; el
21/10 llegó su código y su esquema (todo fuera de git, en
`docs/certificacion-juli/`: es código de un tercero y trae datos del cliente).
El plan aprobado está en `C:\Users\User\.claude\plans\quiero-que-analices-docs-certificacion-j-mellow-taco.md`;
su §9 dice qué cambió al leer el código real.

**Lo que hace esa app y la plataforma no:** la oficina carga cada servicio con
el N.º de remito de papel, el N.º y la fecha de la disposición final OSSE y las
fotos de los dos papeles; lleva un **parque de baños** por ubicación con fechas;
y cierra el mes con un **certificado con importes** en la moneda del contrato:
**abono mensual por baño instalado**, prorrateado por días (las limpiezas no se
cobran: son el respaldo), **desagotes por evento según el predio**, IVA y total,
un **control financiero del contrato** (acumulado, saldo y % consumido),
numeración propia del contrato y un **anexo con las fotos** de los remitos y de
los certificados OSSE.

**El modelo.** Los servicios se siguen registrando desde el teléfono (FJ.6): la
carga manual de la oficina no se trae, porque dos fuentes del mismo servicio
cuentan y cobran doble. La oficina completa el respaldo y corrige. Cada cliente
tiene a lo sumo un **contrato** vigente (N.º de OC, proyecto, moneda, monto y
serie de certificación). El cobro va por cliente y por mes (por visita, abono o
externo); el parque es declarado por punto, con el total de baños y fechas en
hora argentina; el abono se prorratea por baño-día; el desagote se cobra por
evento con el precio de su **predio** (una zona de precio). La certificación
mensual suma un formato 2 con importes congelados, y de ella sale la propuesta.

| # | Paso | h | Verificación |
|---|---|---|---|
| FC.0 | **Cerrar S36** (deuda de la Fase 5, sus horas no suman acá) | (10) | `php tools/prueba_sitios.php`; `prueba_oficina.mjs` §6 |
| FC.1 | Usuario y «Salir» en el panel de oficina | 4 | `prueba_oficina.mjs` §7b |
| FC.2 | Candados de lo congelado: pruebas de oro; una certificación alterada no se dibuja; emitir confirma la vista previa | 8 | `php tools/prueba_congelados.php` |
| FC.3 | Defectos antes de cobrar (0041): lo tardío se guarda; anular un trabajo anula sus servicios; remito de sólo desagote; valores del R28 con origen | 12 | `php tools/prueba_integridad_cobro.php` |
| FC.4 | **Leer la app de certificación** (sólo lectura): inicia sesión con un usuario de la app, lee las seis tablas con columnas explícitas (o los CSV exportados), lista los textos de ubicación y destino, los meses ya certificados y los renglones superpuestos; «0 filas» es «sin acceso», nunca «vacía» | 6 | `node tools/prueba_leer_certificacion.mjs` (Supabase simulado con RLS y Storage privado, datos inventados) |
| FC.5 | **Contrato, moneda y modo de cobro** (0042): tabla `contrato` (una vigente por cliente); historia del modo por mes (por visita, abono, externo); servicios «abono» y «desagote»; lo carga administración | 20 | `php tools/prueba_modalidad_cobro.php` |
| FC.6 | Parque de baños por punto (0043): entrega y retiro con fecha (la entrega dice cuántos baños se suman), baño-días por punto y por día | 18 | `php tools/prueba_parque.php` |
| FC.7 | **Predios y tarifas** (0044): lista de predios con su punto; desagote por predio; abono por cliente; tarifas en la moneda del cliente, sin caer en la lista general si es otra moneda; prorrateo con un redondeo; activa los servicios «abono» y «desagote», que FC.5 dejó inactivos | 12 | `php tools/prueba_tarifas_predio.php` |
| FC.8 | Archivos de oficina (certificado OSSE en la descarga) y backup de `documentos/` con tope por corrida (0045) | 16 | `php tools/prueba_adjuntos_oficina.php` |
| FC.9 | Lo que la oficina completa (0046): remito de papel con su N.º y su foto (sin OCR obligatorio), cámara en la oficina, nota interna | 10 | `php tools/prueba_respaldo_parada.php` |
| FC.10 | Lo que la oficina corrige: anular servicio, tardíos, anular remito y devolver a ejecutado | 12 | `prueba_oficina.mjs` |
| FC.11 | Certificación formato 2, sin plata (0047), con el orden y los nombres que el cliente ya recibe, contrato, proyecto, logo del cliente | 18 | `php tools/prueba_certificacion_formato2.php` |
| FC.11b | **Anexo fotográfico** congelado por huella: remitos de papel y certificados OSSE | 10 | `php tools/prueba_anexo_certificacion.php` |
| FC.12 | **Certificación con importes** (0048): abono, desagotes, IVA y total; control financiero; serie del contrato; firmante; reglas de emisión (mes terminado, remitos, OSSE, precios no nulos); con abono se emite aun sin servicios | 30 | `php tools/prueba_certificacion_valorizada.php` |
| FC.13 | Conformidad del cliente (0049) | 8 | `php tools/prueba_conformidad_certificacion.php` |
| FC.14 | Facturación desde la certificación (0050), en la moneda del contrato. Separable | 26 | `php tools/prueba_facturacion_certificacion.php` |
| FC.15 | **Importar la app** (0051): contrato, parque (las filas superpuestas se suman como en la app), certificaciones externas, tarifas a un CSV, servicios y fotos a un archivo | 26 | `node tools/prueba_importar_certificacion.mjs` |
| FC.16 | Corte: M = primer mes sin certificado en la app; sólo lectura por sus políticas; comparación por punto y mes | 10 | `prueba_transicion.mjs` ampliada |
| FC.17 | Aceptación de punta a punta, documentación y revisión adversarial | 14 | `node tools/aceptacion_cobro_los_azules.mjs` y la batería integral |

**El certificado, igual al de la app de Juli (Walter, 21/10/2026).** El papel
mensual que firma Los Azules tiene que ser el mismo que hoy le arma la app de
Juli (`pdf.js`): 1. Alquiler de sanitarios portátiles (ubicación, período
instalado, días, baños, limpiezas, precio mensual, factor, importe), 2. Desagote
de cámaras (fecha, detalle, destino, cantidad, precio por evento, importe),
3. Respaldo documental (N.º de remito y de disposición final OSSE, con sus
fechas), 4. Control financiero del contrato, 5. Resumen de certificación
(subtotal neto, IVA, total), firmas y el anexo con las fotos de los remitos y
de los certificados OSSE. Mismas secciones, columnas, textos y orden, con el
logo, la letra y los colores de CAMCA de los demás papeles de la plataforma.
Las pantallas de carga de su app no se traen: los servicios siguen llegando
del teléfono. Es lo que ya decían FC.11, FC.11b y FC.12; queda confirmado.

**Mientras tanto, la app de Juli tal cual en el servidor (Walter, 03/12/2026).**
Antes de la adaptación a PHP, la app se publica sin cambios en
`camcasoluciones.com.ar/certificados/` (`public/certificados/`), con sus datos
en su Supabase y su Drive. No suma horas a la fase. Cómo se copia y se
actualiza: `docs/deploy/CERTIFICADOS.md`. Juli siguió cambiando la app después
del 21/10 (escáner, Drive, cierre de meses, retiro parcial de baños, números de
baños, documentos repetidos): el plan de FC.7 en adelante tiene que releerla
antes de seguir.

**Orden:** el de la tabla, salvo FC.10, que pasa después de FC.12: el
certificado necesita el parque (FC.6), las tarifas (FC.7), los certificados
OSSE adjuntos (FC.8) y los remitos de papel (FC.9), y no lo que corrige la
oficina. FC.14 se puede postergar: sin ella, Los Azules se factura fuera de la
plataforma con el total de la certificación. Los pendientes humanos de la fase
son H29 a H38 (`docs/PENDIENTES-HUMANOS.md`). Revisión adversarial al cerrar la
fase (§1.9).

---

## 6. Supuestos por defecto (se aplican sin frenar; todos reversibles)

| # | Decisión que falta | Supuesto por defecto |
|---|---|---|
| S1 | Android o iPhone | Se diseña para **ambos**: sin depender de Background Sync, sync al abrir/volver al foco, aviso si la cola lleva >24 h sin subir, prueba en WebKit con Playwright |
| S2 | Cuántas unidades reportan GPS | Todo funciona con **0..N** unidades; el conciliador degrada a *sólo teléfono* y lo muestra |
| S3 | Razón social en el remito | CAMCA S.A.S., CUIT 30-71792648-6, **configurable** |
| S4 | Contenido exacto de R23/R28 | Esquema propuesto a partir del dataset real, **versionado**, para que CAMCA lo valide sin tocar código |
| S5 | Generación de PDF | HTML con CSS de impresión como fuente única; PDF con una librería PHP chica vendorizada con licencia compatible (p. ej. FPDF), sin Composer en producción |
| S6 | Factura electrónica ARCA | Fuera de alcance: se entrega propuesta aprobada + export. WSFE sólo si el cliente lo pide |
| S7 | Proveedor de teselas | El teléfono no usa teselas (mapa propio, sin señal). La oficina usa las de OpenStreetMap, pedidas a demanda por el servidor y guardadas; el proveedor es una clave de configuración |
| S8 | Custodia de claves (backup, firma) | Se generan con las herramientas de `tools/`; la custodia queda en PENDIENTES-HUMANOS |

---

## 7. Avance (se actualiza en cada commit que cierra un paso)

| Bloque | h presupuesto | Hecho y verificado | % del total (700 h) |
|---|---|---|---|
| Fase 0 (código) | 100 | 100 | 14,3 % |
| Fase 0 (preflight + aceptación con chofer, humanos) | 10 | 0 | — |
| **Fase 1 — bloque A** | **112** | **112** | **16,0 %** |
| **Fase 2** | **125** | **125** | **17,9 %** |
| **Fase 3** | **225** | **225** | **32,1 %** |
| Fase 4 + cierre | 128 | 83 | 11,9 % (F4.4 y F4.5, 45 h: hechos y probados contra la API simulada; se cuentan cuando se midan con la clave real, H17) |
| **Total** | **700** | **645** | **92,1 %** (hito del 30 % cumplido) |
| Fase 5 — Los Azules (ampliación, aparte de las 700 h) | 180 | 180 | FJ.1 a FJ.17 cerrados y la revisión adversarial hecha, con sus hallazgos arreglados: **fase cerrada**. Publicada en producción el 21/10/2026 con el OK de Walter (`851276c`, con FC.0; batería integral 58 de 58), migraciones 0031 a 0040 aplicadas a mano porque producción todavía no tiene los crons |
| Fase 6 — la certificación de Juli (ampliación, aparte de las 700 h) | 260 | 68 | Plan aprobado el 21/10/2026 (§5 ter). FC.0, que cierra S36, va en la Fase 5. FC.1 a FC.6 cerrados |

### Fase 6 — pasos cerrados

| Paso | h | Commit | Verificación que lo respalda |
|---|---|---|---|
| FC.6 | 18 | (este commit) | `php tools/prueba_parque.php` (nueva, 159 comprobaciones, datos inventados). Las cuentas sin base ni reloj: el día argentino a las 02:30 UTC, la ventana de dos años sin días futuros, el retiro que cuenta hasta su día, el 29/02. Números hechos a mano: 4 baños todo el mes + 2 del 10 al 20 + 3 desde el 15 = 197, 190, 176 y 183 baño-días en meses de 31, 30, 28 y 29 días, también día por día. Entrega y retiro el mismo día cuentan un día. La regla que cuida la plata (al cierre de cada día, lo entregado menos lo retirado no baja de 0), con los casos que «total ≥ 0» dejaba pasar. Dos oráculos escritos aparte: renglones al azar como los de la app de Juli contra un calendario en SQL (701 días, día por día, y mes por mes con la cuenta de Juli), y anulaciones al azar con la regla calculada aparte. Corregir es atómico y deja dos eslabones; corrige o anula quien lo cargó en el día, y administración siempre. Un punto con parque no se da de baja, y uno de baja no cambia su parque pero su historia sigue contando y se ve, también si sólo tuvo limpiezas. La fusión lleva el parque y deshacerla lo devuelve. El control contra lo atendido cuenta como la certificación mensual. El mismo envío dos veces carga una sola vez; con otros datos, 409; lo repetido y un mes externo se confirman antes. Carreras con procesos de verdad y la prueba sosteniendo el lock: 8 retiros sobre 3 (entran 3), leer después del lock, anular contra retirar, 8 veces el mismo envío, una fusión mientras se espera, y baja contra entrega. El verificador encuentra lo cambiado por SQL. Hay un límite por persona y leer no lo comparte. Con ocho roturas a propósito la prueba falla donde debe (25, 23, 8, 4, 1, 3, 1 y 1 fallas). `prueba_panel_campanas.mjs` §9 (59 comprobaciones en total): la tarjeta «Parque de baños» dice cómo queda el punto antes de guardar; un doble clic o una respuesta perdida no cargan dos veces; un retiro de más se explica sin perder lo escrito; anular y corregir en la página, sin diálogos; a 390 px; y a las 23:30 de Argentina del último día de un mes, el día y el mes argentinos. Una revisión adversarial del paso (cinco ángulos, cada uno con su verificador) encontró 14 defectos, todos arreglados antes del commit. Migración 0043. También: la conexión de la consola aguanta 10 minutos quieta (el MySQL de Hostinger corta a los 20 s y cortaba `importar_juli.php`); se reintenta el error 1020 de MariaDB; deshacer una fusión bloquea primero los clientes; mover un equipo bloquea el punto; una fecha que llega como lista da 422 y no 500. `prueba_oficina.mjs` (169), `prueba_sitios.php` (47), `prueba_modalidad_cobro.php` (59), `prueba_ui` y `guard` en verde |
| FC.5 | 20 | `b275e9e` | `php tools/prueba_modalidad_cobro.php` (nueva, 58 comprobaciones por HTTP, datos inventados). Contratos: uno en dólares y otro en pesos que no se pisan (409 si se superponen), corregir uno deja su eslabón con el antes y el después, y uno nunca cambia de cliente; coordinación no carga contratos ni cobro (403). Modo de cobro por mes: abono sin «Baño por baño» → 409 y destildarlo mientras dure el abono → 409; volver a cargar lo mismo no cambia nada; los meses con abono o externos no entran a la propuesta por visita, a «por facturar» ni al tablero, que los cuenta aparte; pasar a otro cobro un mes con remitos en una propuesta da 409 COBRO_RETROACTIVO (también si el cambio empieza antes), y con la propuesta descartada se puede; la historia queda con una fila por cambio; volver de externo a por visita avisa que esos meses se cobraban con otra app, y el abono sin contrato vigente avisa que la certificación lo va a pedir. Ocho procesos a la vez con el mismo cambio dejan una fila y un eslabón; una propuesta y un cambio de modo a la vez nunca dejan en la propuesta un remito de un mes con abono. No se fusionan clientes que se cobran distinto ni un origen con contrato; un cliente fusionado no recibe contrato ni cobro (409). Un remito de un mes con abono metido por SQL en una propuesta lo marca el verificador (COBRO_CRUZADO). Con dos roturas a propósito (la propuesta sin el filtro del modo; el cambio sin el control de lo ya propuesto) la prueba da 17 fallas. `prueba_oficina.mjs` §6 (167 comprobaciones): «Contrato y cobro» en la ficha a 390 px sin desborde, un contrato en dólares, el error sin motivo, el abono desde el mes que viene y coordinación que lo ve sin poder cargarlo. Migración 0042. Batería integral: 60 de 63; las tres que fallaron no eran de este paso: la de cobro corría con el build anterior al último aviso (con el build de ahora, todo verde), `actualizacion` falló una vez el paso de «Actualizar ahora» (sola pasa entera) y `odometro` encontró su puerto ocupado por el servidor local ajeno |
| FC.4 | 6 | `9dbc4b3` | `node tools/prueba_leer_certificacion.mjs` (nueva, 28 comprobaciones) contra un Supabase simulado con la forma de `schema.sql` y `03-parque-sanitarios` de la app, datos inventados, RLS (sin sesión las tablas vienen vacías y sin error) y el bucket privado: con un usuario de la app, el informe da los conteos, el abono en 0 como «sin precio», los meses certificados con su número y el corte propuesto, los textos de ubicación con sus variantes, los destinos aparte, los renglones superpuestos, el servicio del esquema anterior, lo que es del corte en adelante y si las fotos se bajan (se prueba con una). Sin usuario no se intenta; una contraseña mala, las tablas vacías por permisos («falta de acceso», nunca «vacía»), http y un corte mal escrito se rechazan; un usuario sin permiso en Storage se avisa. Ni la contraseña ni el token salen, sólo inicia sesión y lee, y la plataforma no cambia; de los CSV sale el mismo informe. Con dos roturas a propósito (sin el control de acceso; el bucket siempre «se lee») la prueba falla donde debe |
| FC.3 | 12 | `e897cbb` | `php tools/prueba_integridad_cobro.php` (nueva, 26 comprobaciones por HTTP): un segundo turno que manda un desagote a una parada ya verificada queda guardado como **tardío** (antes no quedaba ninguna fila) y no cuenta en la parada, la certificación ni ambiental; el día de campaña lo marca «llegó después de verificar»; anular un trabajo anula sus baños y desagotes con su eslabón de auditoría, y ambiental y el día de campaña dejan de contarlos; un remito de sólo desagote ya no dice «Limpieza… 0 baños», no se factura a $0 ni queda consumido (va a los omitidos con el porqué y el tablero lo cuenta aparte), y los remitos viejos se leen igual; pisar a mano un campo del R28 que sale de la jornada se rechaza. Migración 0041. Batería integral: 59 de 61; las dos que fallaron eran de las pruebas, no del código: `prueba_flujo.php` y `prueba_formularios.php` no cargaban `Servicio` (ahora `Trabajo` lo usa) y `prueba_odometro.mjs` armaba su campaña en un punto de otro cliente, que FC.0 ya no acepta; arregladas, pasan solas. El arnés avisa si el puerto de una prueba lo usa otro programa (el de `odometro` lo tenía un servidor local ajeno) |
| FC.2 | 8 | `071684e` | `php tools/prueba_congelados.php` (nueva, 11 comprobaciones): una CERT-A emitida y una anulada con el formato 1 salen en HTML y PDF con las mismas huellas que con el código anterior a la Fase 6, y el contenido de una propuesta aprobada también; los datos son inventados y fijos, y las huellas se tomaron dos veces para confirmar que no dependen del momento. `php tools/prueba_certificacion_mensual.php` §9 (70 comprobaciones): la vista previa trae su huella; confirmar una vista previa vieja da 409 PREVIA_DESACTUALIZADA sin gastar número; con la de ahora emite exactamente eso; una certificación tocada en la base ya no se dibuja (HTML, PDF y portal: 409, antes salía con el contenido tocado), la lista la marca, el verificador y la verificación de Auditoría la nombran, y la marca de la base coincide con la de PHP. `node tools/prueba_panel_campanas.mjs` (41): «Emitir» muestra el resumen y avisa del mes en curso; si el mes cambia mientras se mira, no emite y vuelve a mostrar el de ahora; se confirma y emite. Portal, oficina, revisión de la Fase 5, Los Azules de punta a punta y `prueba_ui` en verde |
| FC.1 | 4 | `9034493` | `node tools/prueba_oficina.mjs` §7 y §7b en Chromium (161 comprobaciones, todo verde): el panel dice quién está conectado y con qué rol; a 390 px «Salir» está a la vista; el token de la sesión sirve antes de salir y da 401 después (antes quedaba vivo hasta un día); «Salir» vuelve al formulario de oficina sin el aviso de sesión vencida y sin sesión guardada; deja su eslabón de auditoría. El «Salir» del portal del cliente tampoco dice ya «Tu sesión venció» (la entrada distingue `?salio` de `?vencida`). `npm run prueba:ui`: todo verde |

### Fase 5 — pasos cerrados

| Paso | h | Commit | Verificación que lo respalda |
|---|---|---|---|
| FJ.17 | 6 | (este commit) | `docs/deploy/TRANSICION-LOS-AZULES.md`: antes del piloto, el piloto de dos semanas, las cinco condiciones de corte, el día del corte con dónde tocar en Cloudflare y en Supabase, cómo volver atrás y qué se conserva (S34, H27). `tools/transicion/worker_corte.js`, para pegar en lugar del Worker de Juli. `node tools/prueba_transicion.mjs`: 15 comprobaciones; sirve el Worker como Cloudflare y lo abre en Chromium. Cualquier dirección da la página de la mudanza, sin cache y sin nada de la app de Juli; un POST, 405; un destino con «</script>» no la rompe. Un teléfono sin nada pendiente va a la plataforma. Uno con un turno sin mandar en la base de la app de Juli (`fram_azules_turno_db`) no se redirige: lo muestra, «Bajar el turno» da un archivo con las fotos adentro y el turno sigue en el teléfono. Ese archivo se importa con `--archivo` (la importación acepta ahora fotos `data:`): entra el baño 4 como B-004 con sus dos fotos, la cámara y el combustible, y dos veces entra una sola. `node tools/aceptacion_integral.mjs`: 55 de 55, 2.023 comprobaciones |
| FJ.16 | 8 | `80df66e` | `node tools/aceptacion_los_azules.mjs`: 34 comprobaciones, un día de Los Azules de punta a punta en Chromium contra servidor y base reales. El chofer, sin señal: abre el turno con 51.763 km, registra los baños 4 y 99 con sus dos fotos y un desagote de 850 L en Km 0, agrega el Predio Calingasta con el baño 10, cierra el turno con 51.842 km y 85,5 L y cierra el día; vuelve la señal y todo llega (seis fotos en JPEG, 79 km declarados). La oficina verifica y emite los dos remitos, registra la descarga en planta, ve el día en «Campañas» con las seis fotos, vincula el 99 a B-099 y emite CERT-A-000001. Los papeles dicen lo mismo: la certificación (2 limpiezas, 3 baños, 1 desagote de 850 L, cada renglón con su remito, el manifiesto y el operador, sin observaciones), el informe del turno (seis fotos, 79 km) y el remito de Km 0 (baños 4 y 99, desagote de 850 L). El cliente ve la certificación y los baños del día en su portal. Manuales del chofer, la coordinación, el cliente y administración; `TECNICO.md` con la Fase 5; `REFERENCIA.md` regenerada (124 rutas, 69 tablas). `node tools/aceptacion_integral.mjs`: 54 de 54, 2.008 comprobaciones; la aceptación nueva pasó al segundo intento. Se le alargó la espera de sincronización y la batería integral pasó a guardar lo que falla en un primer intento; con eso, en la corrida de FJ.17 apareció la causa real: la consulta de la prueba ordenaba los servicios sólo por hora, y los tres de un mismo diálogo se registran en el mismo segundo. Los informes de la plataforma ya desempatan por id; la prueba ahora también |
| FJ.15 | 12 | `933361b` | `node tools/prueba_importar_juli.mjs`: 31 comprobaciones contra un Supabase SIMULADO que levanta la prueba, con la forma real de las filas de `informes_turnos` y las fotos del bucket. `--simular` dice que importaría tres turnos y no escribe ni baja nada. La corrida: de cinco filas entran tres turnos; «leandro  alvarez» y «AH 649 FI» se reconocen; el baño 4 es B-004 en la parada planificada de Km 0 con sus dos fotos (enteras, con su huella), el 77 queda fuera del inventario en el predio (por el mapa), la cámara es un desagote de 2.000 L, la carga de 40 L va a AH649FI. Se informan con su fila: la que no tiene puntos (entra el turno solo), el chofer desconocido, la cámara sin litros, el día fuera de la campaña, la foto que da 404 (queda pendiente) y la de otro servidor (no se pide). El lugar escrito a mano que no es un sitio va al de la campaña y se dice. La segunda corrida da los mismos conteos con los mismos uuid; cada corrida real deja su eslabón de auditoría. La clave viaja al Supabase y no aparece en la salida; una dirección sin https se rechaza. Lo importado entra en la certificación del mes. Los turnos importados se marcan «app anterior» (0039): el fin es el del último punto, porque esa app no lo guardaba. `node tools/aceptacion_integral.mjs`: 53 de 53, 1.974 comprobaciones |
| FJ.14 | 6 | `4adf65e` | `node tools/prueba_portal_unidades.mjs`: 22 comprobaciones con servidor, base y Chromium. El portal de Los Azules trae hoy 2 baños y 1 desagote de 850 L (el anulado no cuenta), cada uno con su número, su punto y la hora argentina, y ninguna foto ni referencia a fotos (S33); nada de los baños de otro cliente. Sus dos certificaciones, la anulada marcada, en HTML y PDF; la de otro cliente da 404 con exactamente la misma respuesta que una que no existe, y la ruta de la oficina también; cada una abierta deja su eslabón de auditoría. En la pantalla: las secciones nuevas, el día se despliega con cada baño, el PDF se abre en otra pestaña, en el teléfono no se corre de costado; un cliente común ve su portal como estaba. `prueba_portal` y `prueba_oficina` siguen en verde |
| FJ.13 | 16 | `29afcd0` | `node tools/prueba_panel_campanas.mjs`: 38 comprobaciones con servidor, base y Chromium. Un día de Los Azules mandado desde el teléfono (tres baños, un desagote, odómetro, combustible y cinco fotos), con el GPS de la camioneta. En la pestaña «Campañas»: la jornada con su camioneta; «79 km declarados · GPS 37,0 km», marcado como que no coincide (el mismo criterio que el desvío de FJ.8, ahora en `Odometro::difiere`); el combustible; el turno mañana con su informe PDF. La galería abre las cinco fotos de verdad (pasan por la sesión, de a cuatro) y la que falta dice «Pendiente»; sigue abierta cuando el día se repinta. Números fuera del inventario: el 5 (hay dos baños con ese número) ofrece los dos y no elige; sin elegir no se vincula y lo dice; vinculado, sale de la lista, queda atado al equipo con quién y cuándo y deja un eslabón de auditoría con el número anotado; el 99, cargado después en el inventario, viene elegido solo. Consumo de octubre: 85,5 L en 79 km declarados, 108,2 L/100 km (231,1 con los km del GPS). Certificación: Los Azules primero, vista previa en otra pestaña marcada BORRADOR, emitir CERT-A-000001 y anularla con motivo, sin diálogos del sistema. Un chofer: 403. En el ancho de un teléfono la página no se corre de costado. `node tools/aceptacion_integral.mjs`: 51 de 51, 1.921 comprobaciones |
| FJ.12 | 14 | `5414914` | `php tools/prueba_certificacion_mensual.php`: 56 comprobaciones con base y servidor. El mes pasado sembrado con la forma de la hoja real: los nueve puntos (también Km 27 y Candadito, sin servicio, como «–»), limpiezas de un chofer y desagotes de otro, once remitos de la plataforma y la descarga en planta de cada día. Predio Calingasta: 2 limpiezas (5 baños) y 3 desagotes (7.500 L); totales 9 + 3 = 12. Los conteos por punto coinciden con SQL escrito aparte. Limpieza y desagote en la misma parada son dos renglones con el mismo remito; el desagote anulado no suma; lo reprogramado y lo sin resolver no van al detalle; el punto de otro cliente no aparece. Las cinco observaciones salen solas y con nombre: sin remito, sin disposición final, no realizado (no se cuenta: la hoja real sí lo contaba), baño fuera del inventario, parada sin resolver; el mes en curso lo dice. Emitida por la oficina: CERT-A-000001 (un chofer, 403); otra del mismo mes, 409 diciendo cuál está y sin gastar número. Corregir una jornada, sumar un baño y renombrar un punto: la emitida sigue igual byte a byte, en HTML y en PDF, y la vista previa (marcada BORRADOR) sí cambia; si alguien toca el contenido en la base, deja de estar intacta. Anulada con motivo, la siguiente es CERT-A-000002; la auditoría de numeración la incluye sin huecos. Un mes sin servicios, uno futuro o «2026-13»: no se emiten ni gastan número. `Pdf.php` suma tablas de varias columnas (el encabezado se repite en cada página y una fila no se corta), párrafos y el bloque de firmas. `node tools/aceptacion_integral.mjs`: 50 de 50, 1.883 comprobaciones |
| FJ.11 | 14 | `6464cec` | `node tools/prueba_informe_turno.mjs`: 39 comprobaciones con servidor, base y Chromium. Un turno con tres baños (uno fuera del inventario y con una foto sin subir), un desagote de 850 L, odómetro y combustible: el PDF lleva las 5 fotos, el turno y la fecha, chofer, camioneta, «salida 51.763 km · llegada 51.842 km · recorridos 79 km», «85,5 L (YPF Calingasta)», los totales, el GPS de cada baño y la foto que falta como «pendiente». Otro chofer: 404; la oficina sí; sin sesión: 401. El enlace firmado para WhatsApp abre sin sesión; con la firma o el vencimiento tocados, 404; uno de hace 8 días, 410 y lo dice (S25); con la dirección armada a mano (`vence[]=`), 404 y no un error 500, que es lo que daba antes de esta revisión. Sin ningún secreto configurado el servidor se niega a firmar, en vez de firmar con una clave conocida. El remito de la parada dice «Baños N.º 13, 04, 99» y un renglón de desagote de 850 litros, en HTML y en PDF; un baño que llega después de emitido no lo cambia. En el teléfono, «Preparar» manda lo que falta y baja el PDF; «Compartir» comparte el archivo con el toque todavía vigente (lo que fallaba en la app de Juli), y donde no se pueden compartir archivos abre WhatsApp con el enlace. **Encontró un defecto previo** en todos los remitos (ver hallazgos); `prueba_pdf_imagenes` pasa a 21 comprobaciones |
| FJ.10 | 8 | `5815740` | `php tools/prueba_pdf_imagenes.php`: 19 comprobaciones, sin base ni servidor. El tamaño y el color de un JPEG salen de su encabezado, sin GD; un WebP o un PNG pasan a JPEG con GD y la conversión queda guardada por su huella; un JPEG entra tal cual, sin recomprimir. Un PDF de tres páginas con 16 fotos, un archivo dañado y una foto que no subió: la tabla xref apunta a cada objeto, cada imagen declara su largo exacto, todas van como JPEG y lo que falta va en un recuadro que dice por qué. El título de un baño no queda solo al pie de una página y ninguna foto pisa el renglón de arriba (las dos cosas pasaban y se vieron mirando el PDF, no con la prueba: ahora la prueba las mide) |
| FJ.9 | 10 | `84a6bca` | `node tools/prueba_combustible.mjs`: 24 comprobaciones con servidor, base y Chromium. «85,5» son 85,5 L con el odómetro «51.800» y el lugar; reenviada, una fila; dos cargas suman 125,5 L; cero, sin litros, 500 L (más de lo que entra en un tanque), tres decimales, letras o un odómetro con decimales se rechazan con motivo; sin camioneta, también. En el teléfono sin señal, al cerrar el turno pregunta si se cargó combustible, como la app de Juli; con «sí» pide los litros y frena lo que no cierra; odómetro, lugar y foto del ticket optativos; sobrevive a recargar la app; al volver la señal el servidor tiene la carga en su turno y con el ticket |
| FJ.8 | 12 | `212681b` | `node tools/prueba_odometro.mjs`: 37 comprobaciones con servidor, base y Chromium. «51.763» es 51.763 km (la app de Juli leía 51,763); «51,7», «abc», 10 dígitos o vacío no son un odómetro; la misma salida con otro número se rechaza diciendo cuál está; desde otro teléfono de la cuadrilla con el mismo número, una sola fila; una llegada sin salida se rechaza para reintentar; lo que no cierra (salida menor que el último fin, llegada menor que la salida) queda observado con el porqué y no escribe km; el fin escribe 79 km declarados en la jornada; sin camioneta no hay odómetro. Contra el GPS: 79 declarados y 37 medidos es un desvío; 79 y 78, no. En el teléfono sin señal: pide la salida en el primer turno con el último de la camioneta a la vista, frena menor, con decimales o con letras; la foto del tablero es optativa y llega atada a la lectura; la llegada no puede ser menor que la salida ni pasar 1.000 km; la tarjeta dice el recorrido. **Encontró un defecto previo**: la cola del teléfono mandaba los eventos ordenados por uuid, al azar, no en el orden en que se cargaron; ahora sale en orden y la prueba lo comprueba con 16 eventos |
| FJ.7 | 6 | `413cc9f` | `php tools/prueba_desagotes_ambiental.php`: 13 comprobaciones. 10 baños y un desagote de 3.000 L son 2.000 estimados + 3.000 medidos = 5.000 recolectados; un desagote anulado no suma. Una descarga de 4.000 L entre esa jornada y otra de 1.000 L se reparte 3.333 y 667. Un desagote de 3.000 L con 1.500 recibidos es volumen bajo (antes, sin baños, se estimaban 0 L). El resumen del panel y el registro imprimible separan lo estimado de lo medido. `prueba_ambiental` y `prueba_oficina` siguen en verde |
| FJ.6 | 26 | `bd04856` | `node tools/prueba_unidades.mjs`: 47 comprobaciones con servidor, base y Chromium. El número del baño se reconoce contra el inventario (reservado para la campaña, instalado en el sitio, o único): «08» es B-008, «13» es B-013, «1» ambiguo y «99» inexistente quedan «fuera del inventario» y registrados (S21). Desagote sin litros, baño sin número, servicio de una parada que no llegó: rechazados con motivo. Reenvíos: una fila. Las fotos llegan atadas a su baño, con categoría y en JPEG. Reabrir anula los servicios y uno viejo no revive. Un punto agregado entra como parada sin plan y no es «cantidad distinta»; en una ruta planificada no se agrega. En el teléfono sin señal: el diálogo pide baño por baño y no confirma sin las dos fotos; recargar la app a mitad de un baño devuelve el borrador entero (número y foto); un punto de otro cliente se agrega y se cierra con la cantidad; al volver la señal, todo en el servidor y la cola vacía |
| FJ.5 | 14 | `4d7e63f` | `node tools/prueba_turnos.mjs`: 29 comprobaciones con servidor, base y Chromium. Abrir y cerrar con reenvíos deja una fila; un segundo «mañana» se rechaza diciendo quién lo abrió y a qué hora; cerrar uno que no llegó se rechaza y se reintenta; en una ruta común no hay turnos (S20); otro chofer no, uno de la cuadrilla sí. En el teléfono sin señal: sin turno abierto «Hecha» no abre el diálogo y lo pide; el turno abierto sobrevive a recargar la app; cerrar pregunta si es el último del día; con un turno abierto no se cierra la jornada; al volver la señal el servidor tiene el turno y la cola queda vacía. En una jornada con turnos el GPS sólo anota la llegada: lo hecho lo carga el chofer. `node tools/aceptacion_integral.mjs`: 43 de 43, 1.649 comprobaciones |
| FJ.4 | 12 | `eacb14e` | `php tools/prueba_jornadas_campana.php`: 37 comprobaciones. Una campaña de 4 días crea sus 4 jornadas, sin ruta, con la camioneta y una parada en su sitio con los baños reservados; cada asignación apunta a la jornada de su día. La base rechaza una jornada sin ruta ni campaña, con las dos, o dos de la misma campaña el mismo día. Sin sitio, nace vacía; el cron completa las que falten y no duplica. Sólo la cuadrilla la ve y carga. La oficina la ve con el nombre de la campaña en el cierre del día, el circuito del trabajo, el R28 (HTML y PDF), desvíos, indicadores y ambiental, y un día de campaña sin paradas no sale como «el cron no corrió». Cancelada: el día trabajado queda con su parada y su R28, los demás se retiran, y la auditoría lo dice. `node tools/aceptacion_integral.mjs`: 43 de 43, 1.649 comprobaciones |
| FJ.3 | 8 | `a7b3513` | `node tools/prueba_hoja_por_chofer.mjs`: 30 comprobaciones con servidor, base y Chromium reales. Tres jornadas hoy y dos cuadrillas: cada chofer ve sólo la suya, la de su cuadrilla o una sin asignar; la sin asignar la toma el primero que la trabaja y deja de aparecerle a los demás; uno de otra cuadrilla no carga (ni le pone dueño a la jornada con el intento); `/sync/estado` da la jornada propia. El cron arma las dos rutas activas del mismo día y no duplica. En el teléfono, dos jornadas el mismo día se abren cada una por su pestaña (por fecha se abría siempre la primera). `node tools/aceptacion_integral.mjs`: 40 de 40 verdes, 1.554 comprobaciones |
| FJ.2 | 4 | `b5b24bb` | `php tools/prueba_cierre_jornada.php`: 25 comprobaciones. Con paradas sin resolver, el cierre se rechaza con el motivo y queda en la cola del teléfono; reintentado junto con las paradas entra, con la hora del teléfono. Tres reenvíos y un segundo toque: un solo eslabón. Con una foto a medio subir queda «cerrada», y la última foto la confirma sola. Otro chofer: rechazado por el lote y 404 por HTTP. El cierre por HTTP pasa por la misma función (`Jornada::cerrar`) |
| FJ.1 | 4 | `d6dae17` | `node tools/prueba_ingreso.mjs`: el PIN entra con señal dos veces seguidas, sin señal, y rechaza uno equivocado; sin el arreglo, 6 fallas (la segunda entrada daba «PIN incorrecto»). `php tools/prueba_adjuntos.php`: 18 comprobaciones; JPEG → `.jpg`/`image/jpeg`, WebP, PNG, por trozos, y lo que no es imagen queda como binario con aviso, sin trabar el carril del teléfono |

### Pasos abiertos

- **F4.4 · Piloto OCR de remitos en papel (35 h).** Hecho en código (`cd74f04`) y probado de punta a punta contra una API de Claude **simulada** que controla la forma exacta del pedido: `npm run prueba:ocr` (40 comprobaciones: nada se auto-confirma, costo por remito exacto con los tokens informados, reintento ante 529, rechazo y clave mala sin frenar la carga, la clave nunca sale del servidor) y `prueba:oficina` §6l desde la pantalla. El set etiquetado (16 fotos) y el medidor están listos y probados. **Falta la medición contra la API real** (precisión por campo y costo por remito): necesita la clave de Anthropic (H17). Se corre con `ANTHROPIC_API_KEY=… php tools/piloto_ocr.php` y escribe `docs/piloto-ocr/RESULTADOS.md`.
- **F4.5 · Informe del piloto (10 h).** `docs/PILOTO-OCR.md`: método, set, cómo se mide, costo **estimado** con su cuenta (2 a 6 centavos de dólar por remito) y recomendación. Se cierra cuando lleve los números medidos de F4.4.

### Pasos cerrados

| Paso | h | Commit | Verificación que lo respalda |
|---|---|---|---|
| F1.1 | 6 | `045aff2` | `npm run prueba:ui` en verde: cero diálogos nativos en toda la corrida, más la prueba negativa del guard `dialogo-nativo` |
| F1.2 | 14 | `61e6f08` | `npm run prueba:formularios`: 31 comprobaciones contra MariaDB real. Migra desde base vacía y sobre la de Fase 0, y una v2 del formulario no altera lo ya emitido |
| F1.3 | 12 | `065b5ba` | `npm run prueba:flujo`: la matriz ENTERA de 10×10 estados, los invariantes con lo que pasó en el campo, la puerta de «certificado» cerrada sin firma, y la carrera entre dos conexiones reales con lock de InnoDB |
| F1.4 | 6 | `aa89258` | `npm run prueba:numeracion`: 50 emisiones en 50 procesos concurrentes dan 50 números consecutivos y únicos; el detector de huecos encuentra uno fabricado a mano |
| F1.5 | 16 | `ba6d242` | `npm run prueba:conciliacion`: 41 comprobaciones. El motor de permanencia del servidor, las cinco clases, que sin cobertura NO se inventa una contradicción, coordenadas gemelas, e idempotencia sobre la ruta del lunes real |
| F1.6 | 16 | `f9c2f43` | `npm run prueba:desvios`: una jornada sembrada con diez desvíos conocidos da exactamente esos diez, y una jornada correcta da cero |
| F1.7 | 12 | `33d5f24` | `npm run prueba:documento`: 39 comprobaciones. HTML A4 autocontenido y PDF válido, los dos desde el registro congelado; corregir la jornada y publicar una v2 del formulario deja los dos archivos idénticos byte a byte |
| F1.8 | 16 | `8f3d95b` | `node tools/corredor_teselas.mjs` mide el corredor (1.815 teselas, 25 MB) y `npm run prueba:ui` comprueba el mapa: modo por defecto LISTA (R8), cero pedidos a la red, ninguna marca tapada por otra |
| F1.9 | 6 | `29ab4b1` | `npm run prueba:csp`: recorrida de las 13 páginas con CSP en enforce, cero violaciones y cero errores de JS; además comprueba que la política no tenga los escapes que la vuelven adorno |
| F1.10 | 8 | `e8d2c22` | `npm run aceptacion`: una jornada entera de punta a punta con servidor PHP, MariaDB y navegador reales. Encontró un bug que ninguna prueba anterior podía encontrar |
| F2.1 | 30 | `d6c6ca3` | `npm run prueba:remito`: los 12 remitos de una jornada real del dataset coinciden con su R28 en 14 campos cada uno, todo por HTTP; corregir la jornada después deja el remito idéntico byte a byte. `npm run prueba:oficina`: verificar y emitir desde el panel en un navegador real |
| F2.2 | 15 | `59d255b` | `npm run prueba:conformidad`: el cierre con conformidad entra por el lote y la firma después por el carril lento, como en el teléfono; no se verifica sin la firma; el remito sale conformado o rechazado; un SVG con script no llega al papel. `npm run prueba:ui` §8: el diálogo sin servidor y lo que queda en la cola |
| F2.3 | 35 | `b6abd45` | `npm run prueba:certificacion`: alterar un byte de un remito viejo da exactamente UN problema, nombrado (REM-A-000002, su contenido). Además resiste recalcular todas las huellas, borrar un eslabón, «desanular» y firmar con una clave propia cargada en la base; 17 emisiones concurrentes dejan una sola cadena; un tercero verifica una firma con sólo la clave pública |
| F2.4 | 15 | `57b493e` | `npm run prueba:verificacion`: el QR del HTML y el del PDF, leídos con jsQR, llevan a la verificación de ese remito; nada personal en la respuesta; código inexistente → 404; recorrer códigos → 429. `npm run prueba:oficina`: otro teléfono sin sesión abre la dirección del QR y su navegador comprueba la firma Ed25519 |
| F2.5 | 10 | `3bf3d9b` | `npm run prueba:ancla`: cron del ancla, mail, backup cifrado, descifrado con la privada, restauración en base limpia y verificación contra el ancla del paquete. La historia reescrita y refirmada con la clave robada pasa el verificador sin ancla y el ancla la delata |
| F2.6 | 20 | `a1f7798` | `npm run aceptacion:obj2`: el día entero de un remito con teléfono offline, oficina y un tercer teléfono, contra servidor PHP, MariaDB y navegador reales. Queda en CI (job `integracion`) junto con todas las pruebas de base de las fases 1 y 2 |
| F3.1 | 15 | `003f0d0` | `npm run prueba:clientes`: CUIT inválido rechazado (dígito verificador) y duplicado rechazado por la base; la fusión confirma sólo lo que se previsualizó, y deshacerla devuelve exactamente los sitios movidos y los datos heredados; los documentos emitidos no cambian. `npm run prueba:oficina`: lo mismo desde la pantalla |
| F3.2 | 20 | `1eb7cf1` | `npm run prueba:tarifas`: el 31 de marzo (último día, inclusivo) vale la tarifa del trimestre y el 1 de abril la nueva; una que empieza el último día de otra se rechaza; sin tarifa se dice `SIN_TARIFA` en vez de cobrar cero; mínimo y adicionales exactos en centavos; de 8 procesos cargando la misma tarifa, uno solo la carga. `npm run prueba:oficina` §6b: cotizar, cargar, superposición y cierre desde la pantalla |
| F3.3 | 45 | `08fa80c` | `npm run prueba:facturacion`: tres días reales de trabajo certificado de verdad (Ed25519, conformidad firmada); sólo entra lo certificado; Σ líneas = neto y total = neto + IVA al centavo; períodos que se pisan no comparten remitos; descartar devuelve exactamente esos remitos; lo del cliente fusionado entra en el que quedó; de 8 procesos a la vez uno solo arma la propuesta; 40 pasos al azar con las tres propiedades verificadas sobre toda la base después de cada uno; el verificador ve un centavo de más y una línea sin remito, y la base rechaza un total que no cierra. `npm run prueba:oficina` §6c: desde la pantalla |
| F3.4 | 20 | `036be2a` | `npm run prueba:aprobacion`: quitar, descartar y reaprobar una propuesta aprobada → 409 `PROPUESTA_APROBADA` y **tres eslabones de auditoría** con la acción y el usuario; la propuesta queda idéntica. Un espacio en una descripción o el nombre del cliente cambiado por la base rompen la huella y el verificador lo señala. NC y ND con número propio e IVA exacto; saldo = total − NC + ND; una NC que dejaría saldo negativo se rechaza, y de 6 NC simultáneas por todo el saldo se emite una. PF/NC/ND sin huecos en la auditoría de numeración. `npm run prueba:oficina` §6c: aprobar y emitir una NC desde la pantalla |
| F3.5 | 20 | `e898089` | `npm run prueba:exportacion`: el CSV bajado por HTTP y releído sin float cuadra al centavo fila por fila y en la fila de control (total del período con las NC restando = lo que queda por cobrar); el borrador no sale; una razón social con fórmula, «;» y comillas vuelve entera y escapada, y ninguna celda del archivo empieza con = + o @. `npm run prueba:oficina` §6c: se baja desde la pantalla |
| F3.6 | 25 | `4e5725b` | `npm run prueba:recursos`: licencia vencida ayer → «vencido», apto a 5 días → «urgente», a 20 → «próximo», seguro faltante → «falta»; el chofer queda inhabilitado hasta renovar, y la renovada deja la anterior como historia. Un activo no está en dos lugares: la base rechaza un INSERT de una segunda ubicación abierta, y ocho movimientos simultáneos del mismo baño dejan una sola abierta y una historia sin solapes. Una persona en dos cuadrillas se rechaza. `npm run prueba:oficina` §6d: desde la pantalla |
| F3.7 | 25 | `a7830d8` | `npm run prueba:asignacion`: doble asignación rechazada por cuadrilla, camioneta, ruta y persona (Ana cambió de cuadrilla y aun así no trabaja dos veces el mismo día; la base lo rechaza también por SQL directo); de 6 coordinadores por la misma camioneta, uno. Campaña «Los Azules» de 4 días planificada con 3 baños reservados; otra que se pisa un día con un baño o dos días con la camioneta se rechaza sin crear ninguno de sus días, diciendo cuáles; la licencia que vence el tercer día se advierte desde ese día. `npm run prueba:oficina` §6e: desde la pantalla |
| F3.8 | 20 | `3a5af10` | `npm run prueba:flota`: el cron real contra un Wialon simulado; lo que el simulado mueve, el panel lo muestra, con el rastro y la cuadrilla del día. `grep` del token en `dist/`: cero en 185 archivos, y tampoco aparece en las respuestas, los logs, la auditoría ni el error de un token rechazado; el JS del panel no conoce la dirección de Wialon y la CSP no lo deja salir. `npm run prueba:oficina` §6f: posición nueva sin recargar la página |
| F3.9 | 25 | `b34970c` | `npm run prueba:indicadores`: 16 cifras del tablero (cumplimiento, baños, remitos, km estimados y medidos, etapas del circuito, facturado y por facturar) iguales a consultas SQL escritas aparte, día por día, sin el día fuera del período; los desvíos, los mismos que la pestaña Desvíos. Un mes sin jornadas da cero y el % vacío. Paleta validada con el script de visualización. `npm run prueba:oficina` §6g |
| F3.10 | 10 | `7afaccd` | `npm run prueba:portal`: 41 comprobaciones con dos clientes y un tercero fusionado en uno de ellos. Cada remito ajeno, en HTML y en PDF y desde los dos lados, da 404, y la respuesta es idéntica byte a byte a la de uno inexistente; recorriendo los ids sólo contestan los propios; las 10 rutas de la oficina le dan 404 y un método equivocado no devuelve 405. Cada uno ve exactamente sus desvíos sembrados, y ninguno de control interno. Quitar el acceso corta en el acto la sesión abierta, y reactivarlo no revive ninguna (la prueba negativa falla sin el arreglo). `npm run prueba:oficina` §6h: desde la pantalla, también a 390 px |
| F4.1 | 20 | `e273936` | `npm run prueba:sga`: 66 comprobaciones. Un documento con la revisión vencida figura «vencido» (y a 10 días «por vencer»); la historia conserva cada versión con qué cambió, quién la elaboró y quién la aprobó, y la v1 obsoleta se sigue abriendo byte a byte. Una sola vigente: la base la sostiene aun por SQL directo, y de seis aprobaciones simultáneas entra una con un solo eslabón de auditoría. Quien elaboró no aprueba; la v2 vuelve a pedir la toma de conocimiento; un cliente no ve nada (404). `npm run prueba:oficina` §6i: el ciclo desde la pantalla, coordinación y dirección en dos navegadores |
| F4.2 | 25 | `c4d1b01` | `npm run prueba:ambiental`: 40 comprobaciones sobre una semana sembrada con los cinco casos (trazada al manifiesto M-0001, fuera de plazo, volumen bajo, en plazo con un aviso y no una alarma, sin descarga con alerta alta) y la **propiedad sobre toda la base**: ningún servicio ejecutado sin descarga ni alerta. Planta vencida, manifiesto repetido (escrito como sea), descarga anterior a la jornada o de una jornada sin servicios: rechazados; la base sostiene el manifiesto único y los litros aun por SQL directo. Lo de un viaje se reparte en proporción y la suma da lo que recibió la planta; anular libera el manifiesto y la jornada vuelve a «sin descarga». `npm run prueba:oficina` §6j: planta, descarga y registro imprimible desde la pantalla |
| F4.3 | 10 | `281d70b` | `npm run prueba:nc`: 46 comprobaciones. El ciclo entero por HTTP, de SGA-NC-000001 abierta a cerrada con la foto de la evidencia, y cada atajo rechazado con su código: verificar sin causa (TRANSICION_INVALIDA), con una acción pendiente (ACCIONES_PENDIENTES), con sólo la corrección (SIN_CORRECTIVA), cumplir con «listo», cambiar la evidencia de una cumplida, que la coordinación cierre lo que trató. «No eficaz» vuelve a tratamiento y la correctiva que no alcanzó deja de contar sin reescribirse. La base rechaza por SQL una cumplida sin evidencia y una cerrada sin verificación; la serie SGA-NC sale sana del auditor de numeración con una anulada. `npm run prueba:oficina` §6k: desde la pantalla, coordinación y dirección |
| F4.6 | 28 | `96f4b0f` | `node tools/aceptacion_integral.mjs`: las 37 verificaciones del plan en una pasada (reglas duras, build, dataset, 27 pruebas de backend de las cuatro fases y del cierre, interfaz, CSP y cuatro aceptaciones de punta a punta), **1.415 comprobaciones en verde** (después de la revisión adversarial). `node tools/ensayo_produccion.mjs`: la puesta en producción desde cero con cuatro navegadores —instalar por la pantalla con el token, entrar desde el «Ingresar» del sitio, alta del chofer y su teléfono, un día sin señal, remito certificado verificado por QR desde otro teléfono, disposición trazada y el cliente en su portal—, cero errores de JS y cero 500. Manuales por rol (`docs/manuales/`), documentación técnica (`docs/TECNICO.md` y la referencia que se genera del código), e informe final del ANR generado desde los trailers de git (`node tools/informe_anr.mjs` → `docs/INFORME-FINAL-ANR.md`) |

### Lo que las pruebas encontraron, que es la parte que justifica las horas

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
| Después del cierre | **Ningún arreglo publicado le llegaba a quien ya había abierto la app.** El service worker era idéntico byte a byte en todos los builds, así que el navegador nunca instalaba uno nuevo: el HTML llegaba nuevo por la red y los módulos, los del primer día, por la cache. No lo veía ninguna prueba porque todas arrancan con un navegador limpio. Lo mostró el primer cambio que hubo que enseñarle a alguien que ya tenía el panel abierto |
| Después del cierre | Dormido el service worker (el navegador lo hace a los 30 segundos sin uso), el nombre de su cache volvía a `dev` y lo precargado quedaba huérfano: **sin señal, la app no abría con lo que se había guardado para eso**. La prueba nueva lo duerme a mano y corta la red; con el service worker anterior da 13 fallas |
| Después del cierre | `prueba_conciliacion` dio verde hasta el 28/09/2026 y rojo desde el día siguiente sin que nadie tocara nada: pedía conciliar «3650 días», el cron acepta hasta 60 y con cualquier otro valor vuelve a 7, y las jornadas de la prueba tienen fecha fija. **Una prueba con fechas fijas es una prueba con vencimiento** |
| FJ.11 | **En el PDF de todos los remitos la descripción del servicio pisaba la cantidad.** «Limpieza y mantenimiento de baño químico» es más ancha que la columna de etiquetas de `Pdf::fila()`, que no se partía: seguía de largo por debajo del valor. Ninguna prueba lo veía porque todas buscan el texto adentro del PDF, y el texto estaba. Se vio mirando el PDF como imagen, igual que una foto que pisaba el título de arriba en FJ.10. Ahora la etiqueta se parte en renglones y la prueba del motor lo mide |
| FJ.8 | **La cola del teléfono no salía en el orden en que se cargó.** `cola.pendientes()` leía el índice por estado, que ordena por la clave (el uuid): al azar. El servidor lo aguantaba rechazando y reintentando, pero una llegada del odómetro que viajaba antes que la salida quedaba «observada». Ninguna prueba lo veía porque casi todas mandan un solo tipo de evento por vez |
| Después del cierre | **Ninguna pantalla de la app se desplazaba con la rueda del mouse ni con el dedo.** `html` y `body` compartían `overflow-x: hidden` y `overscroll-behavior: contain`; eso hace de `body` un contenedor de desplazamiento que no le pasa el gesto a la página, y Chromium empezó a aplicarlo también cuando el contenedor no tiene nada que desplazar. No lo veía ninguna prueba porque todas mueven la página por código, que seguía andando. Lo dijo un usuario en su primera hora con el panel: **lo que hace una persona con la mano hay que probarlo con la mano**, y desde entonces la rueda, el teclado y el dedo se prueban de verdad |

> **Sobre el sistema visual** (commits `0be113b` y `df94797`, rama
> `plataforma-fase0`): no suma horas propias porque corrige la Fase 0, que ya
> estaba contabilizada. Pero es lo que habilita la regla §1.5 —`npm run
> prueba:ui` obligatorio— y lo que deja el vocabulario visual (capa de roles,
> tres niveles de aviso, jerarquía de evidencia, iconos propios) sobre el que
> se montan todas las pantallas de la Fase 1.

### Revisión adversarial (§1.9)

Hecha sobre el diff de `plataforma-fase1` con dos lentes independientes
—seguridad y corrección— y verificación propia de cada hallazgo antes de
tocar nada. Commits `4b77088`, `fce403e` y `9409942`.

| # | Hallazgo | Gravedad |
|---|---|---|
| 1 | **Un trabajo NO HECHO llegaba a facturarse**: el invariante sólo rechazaba `planificada`, así que una parada cerrada como no hecha pasaba limpio hasta `facturado` | crítica |
| 2 | **Verificar sin nada que lo respalde**: la barrera contaba evidencias *incompletas*, y sin ninguna evidencia eso da cero | crítica |
| 3 | **Un chofer podía cerrar la jornada de otro y adjudicársela**, con la auditoría firmando que la cerró él; y el 409 era un oráculo de jornadas ajenas | alta |
| 4 | **`/app/` se podía embeber en un iframe** (login por PIN y firma del cliente): el `<meta>` ignora `frame-ancestors` | alta |
| 5 | **`POST /registro` estaba muerto**: literal mayor que `PHP_INT_MAX` → *float* → `TypeError` bajo `strict_types` | alta |
| 6 | **Contradicciones falsas todos los días**: la cobertura de flota se medía sobre la jornada entera, no sobre la franja de cada parada | alta |
| 7 | **Doble evidencia acreditada al cliente equivocado**: una marca que el propio teléfono dejó como ambigua se usaba de desempate | alta |
| 8 | **El tramo más largo no es el de la visita**: el R28 decía «arribo 09:00» con el celular marcando 18:00 | media |
| 9 | **Una parada adelantada ensuciaba a todas las demás**: diez desvíos falsos por un solo hecho | media |
| 10 | Cinco menores: km de la ruta en informes por cliente · jornada sin paradas invisible · fecha inexistente evadía el tope de 92 días · hueco de *cola* de la numeración reportado como sano · redacción del log sin cubrir el mensaje crudo de una excepción | media |

Todos arreglados y con prueba propia. El revisor de seguridad además confirmó
que NO hay SQL injection, XSS en el documento imprimible, path traversal ni
inyección en el PDF — eso también es resultado de la revisión.

### Lo que falta para cerrar la fase

1. ~~Revisión adversarial de la Fase 1 (§1.9)~~ — hecha, 10 hallazgos arreglados. La `ultra` la puede lanzar el usuario como segunda opinión.
2. Los pendientes humanos que siguen abiertos: `docs/PENDIENTES-HUMANOS.md`.
3. **Nunca merge a `main` ni deploy sin el OK del usuario** (§1.4 y §1.7).

### Revisión adversarial de la Fase 2 (§1.9)

Hecha sobre el diff de `plataforma-fase2` con dos lentes independientes —seguridad y
corrección— y verificación propia de cada hallazgo antes de tocar nada. Commit `e9dab9b`.

| Lente | Hallazgo más serio | Resultado |
|---|---|---|
| Seguridad | El sync no controlaba que la jornada fuera del chofer: uno podía escribirle a otro la conformidad del cliente, que después se certifica | 5 hallazgos, los 5 arreglados y probados |
| Corrección | Un cierre que llegaba después de verificar cambiaba cantidad y conformidad de un trabajo con remito ya emitido | 8 hallazgos, los 8 arreglados; 5 con prueba propia, las carreras y la foto consistente razonadas sobre el orden de los bloqueos |

Al probar los arreglos apareció un bug de Fase 0: un `parada_cerrada` sin `origen` se rechazaba para siempre.

### Revisión adversarial de la Fase 3 (§1.9)

Hecha sobre el diff de `plataforma-fase3` (F3.1 a F3.10) con dos lentes independientes
—seguridad y corrección— y verificación propia de cada hallazgo contra el código antes de
tocar nada. Cada arreglo tiene su prueba, y cada prueba usa un código de error o una medida
que sólo existe con el arreglo: sin él, falla.

| # | Hallazgo | Gravedad | Prueba |
|---|---|---|---|
| 1 | **Un supervisor se hacía admin**: emitía un código de enrolamiento a nombre de un admin y lo canjeaba él (el canje crea la sesión con el rol del destinatario). Con eso aprobaba facturas, emitía notas de crédito y daba accesos al portal. Venía de la Fase 0, pero rompía la separación supervisor/admin de toda la Fase 3. Ahora sólo se enrola el teléfono de un chofer, y el canje y el PIN rechazan cualquier otro rol | alta | `prueba_aprobacion` §9 |
| 2 | **`/trabajo/mover` movía estados de facturación**: un supervisor marcaba trabajo «facturado» sin factura (nunca se cobraba) o trababa un borrador para siempre | alta | `prueba_aprobacion` §9 |
| 3 | **Una fusión, o su deshacer, con un borrador abierto facturaba al cliente equivocado**: `aprobar` no volvía a mirar de quién era cada remito | alta | `prueba_aprobacion` §9 |
| 4 | **`/facturacion/%65xportar`**: el router comparaba la ruta cruda y el handler la decodificaba; un supervisor bajaba la planilla contable de admin. Ahora un `%` en la ruta es 404 para todas | media | `prueba_aprobacion` §9 |
| 5 | **Tarifas cambiadas por debajo de lo facturado** (cerrar con fecha anterior, o una propia del cliente con fecha para atrás), y un borrador que se aprobaba con el precio o los datos fiscales viejos. `aprobar` vuelve a cotizar bajo el mismo lock que la tarifa | media | `prueba_aprobacion` §9 |
| 6 | **Deadlock al cargar vencimientos**: `FOR UPDATE` sobre una clave única que no existe bloquea un hueco; 5 de 16 cargas simultáneas se reintentaban. Ahora 0. El mismo patrón estaba en el alta de accesos del portal (F3.10) | media | `prueba_recursos` §6 |
| 7 | Deshacer una fusión borraba correcciones hechas después, y con el CUIT tomado por otro daba un 500 | baja | `prueba_clientes` |
| 8 | Un lote de equipos con otro ancho de numeración (M-0610 = M-610) creaba el mismo equipo con dos nombres | baja | `prueba_recursos` §7 |
| 9 | Un equipo dado de baja en obra quedaba «instalado» para siempre | baja | `prueba_recursos` §7 |
| 10 | Del año 1 al 9999 en indicadores o campañas: 3,6 millones de fechas antes de mirar el tope, sin memoria, 500 | baja | `prueba_indicadores`, `prueba_asignacion` |
| 11 | CSV: una coma antes de una fórmula la dejaba viva en una planilla en inglés. **El primer arreglo (comillas) no alcanzaba** y lo mostró la prueba nueva: para ese separador las comillas abren a mitad de campo y no cuentan | baja | `prueba_exportacion` |
| 12 | La fila de control del detalle sumaba las NC en vez de restarlas | baja | `prueba_exportacion` |
| 13 | El tablero sumaba «por facturar» lo que la facturación no puede armar (sitios sin cliente) | baja | `prueba_indicadores` |
| 14 | El portal mostraba el motivo escrito a mano por el chofer; ahora sólo los de la lista del teléfono (S15) | baja | `prueba_portal` |
| 15 | CUIT genéricos del exterior (50, 51, 55) rechazados | baja | `prueba_clientes` |

**El arreglo 4 rompió una prueba de la Fase 2, y la batería completa lo vio.** Rechazar todo
`%` en la ruta dejaba en 404 un código de verificación tipeado con un espacio en vez del guion
(`prueba_verificacion` §5, de F2.4). Quedó una sola excepción, explícita: espacios en
`/verificar/{codigo}`, que es pública y no tiene permisos que confundir. Un guion codificado
ahí, o un espacio en cualquier otra ruta, sigue siendo 404 (dos comprobaciones nuevas).

**Descartados, con la razón:** la cantidad «sin tope» que desbordaría la cotización no
existe (`cantidad_real` es `SMALLINT UNSIGNED` con la base en modo estricto); y la
migración 0020 que no copia `cuit` a `cuit_activo` no tiene datos que corregir (antes de
F3.1 no había forma de cargar un CUIT). **Confirmado sin hallazgos** por las dos lentes:
inyección SQL, XSS en el panel y el portal, aislamiento del portal, doble facturación,
sumas y saldos, numeración y orden de los bloqueos.

### Revisión adversarial de la Fase 4 y del cierre (§1.9)

Hecha sobre el diff de `plataforma-fase4` (F4.1 a F4.6, con el instalador) con dos lentes
independientes —seguridad y corrección— y verificación propia de cada hallazgo contra el
código antes de tocar nada. Los veinte se confirmaron; los arreglos van en la migración
0030 y en el código, cada uno con su prueba.

| # | Hallazgo | Lente | Gravedad | Prueba |
|---|---|---|---|---|
| 1 | **El instalador seguía vivo si `camca_priv` estaba en otro nivel** (el que dice el runbook para una instalación a mano): con el token, alguien ponía una carpeta más cercana y la plataforma pasaba a su base, su pepper y su administrador. Ahora se apaga si CUALQUIER `camca_priv` que la plataforma pueda usar tiene configuración | seguridad | media | `prueba_instalar` §1 |
| 2 | **La regla de las dos personas (S16) se eludía**: el que aprobaba sólo se comparaba con quien abrió la versión; la dirección subía su propio PDF a una versión ajena, la enviaba y la aprobaba. Ahora tampoco aprueba quien subió o envió | las dos | media | `prueba_sga` §6b |
| 3 | **El OCR no tenía tope de gasto**: la misma foto se volvía a pagar, dos reprocesos a la vez hacían dos llamadas, sin presupuesto diario. Ahora: tope diario (5 USD por defecto), foto repetida sin llamar, reserva atómica antes de la API y `max_tokens` acotado | seguridad | media | `prueba_ocr` §4b |
| 4 | Una foto de OCR podía quedar trabada «leyendo» sin nada que hacer en la pantalla; y la pantalla esperaba 180 s mientras el servidor podía tardar 360, la persona volvía a subir la foto y se pagaba dos veces. Ahora la reserva vence a los 10 minutos, la pantalla ofrece leer de nuevo o transcribir a mano, y el servidor tarda como mucho 140 s | corrección | media | `prueba_ocr` §4b |
| 5 | El instalador podía quedar sin salida: `config.php` escrito antes de migrar, dos instalaciones a la vez se pisaban, y un corte dejaba la plataforma sin administrador con el instalador ya apagado. Ahora hay un lock, `config.php` se escribe al final (antes del commit del administrador) y el error dice la verdad sin mostrar SQL ni rutas | las dos | media | `prueba_instalar`, `ensayo_produccion` |
| 6 | Los orígenes permitidos perdían el dominio sin www si se instalaba desde www: todo POST desde el otro, el login incluido, daba 403 | corrección | media | revisión de código |
| 7 | Anular una no conformidad dejaba sus acciones pendientes vivas —y vencidas para siempre— y aceptando evidencia nueva | corrección | media | `prueba_nc` §5 |
| 8 | Regenerar contraseñas y tocar cuentas de administración no pedía la propia contraseña: con una sesión robada se dejaba afuera a los demás administradores | seguridad | baja | `prueba_usuarios` §3-4 |
| 9 | Los cambios de usuarios se auditaban después del commit: si el eslabón fallaba, quedaba un cambio de privilegios sin rastro y una contraseña generada que nadie vio | las dos | baja | revisión de código |
| 10 | El reparto de litros redondeaba cada parte por separado: 1.000 L entre tres jornadas daban 999; 1.001 entre dos, 1.002 | corrección | baja | `prueba_ambiental` §3 |
| 11 | OCR: el mismo remito escrito «1-4500» y «0001-00004500» se registraba dos veces, sin clave única | corrección | baja | `prueba_ocr` §4b |
| 12 | Orden de bloqueos invertido (aprobar/retirar un documento; cumplir una acción/verificar su NC): se trababan y salvaba el reintento | corrección | baja | revisión de código |
| 13 | La serie SGA-NC no se creaba en la migración: dos altas simultáneas en una base nueva se trababan | corrección | baja | 0030 |
| 14 | Se tomaba conocimiento de una versión ya obsoleta desde una pantalla vieja | corrección | baja | `prueba_sga` §6b |
| 15 | Los archivos (PDF, evidencia) se escribían en disco antes de validar la versión o la acción: con ids inventados, archivos huérfanos | seguridad | baja | revisión de código |
| 16 | `GET /instalar` mostraba la ruta del servidor sin token, y el token inválido dormía 2 s ocupando un proceso | seguridad | baja | `prueba_instalar` §1 |
| 17 | `dispositivo.php` (Fase 0) leía la ruta con la query: un pedido anónimo distinguía qué ids eran choferes activos | seguridad | baja | revisión de código |
| 18 | El cron de migraciones latía «sin pendientes» aunque no hubiera carpeta de migraciones, escondiendo un deploy roto | corrección | baja | revisión de código |
| 19 | `GROUP_CONCAT` cortaba en silencio la lista de jornadas de una descarga larga | corrección | baja | revisión de código |
| 20 | El instalador sin API (hosting sin PHP) reventaba con una excepción en vez de decirlo | recorrida de CSP | baja | `prueba_csp` |

**Decidido y no cambiado, con la razón:** revocar un teléfono no vence los códigos que el
chofer tiene guardados en el sobre de la base, porque son la contingencia sin señal
(`PENDIENTES-HUMANOS.md`). **Confirmado sin hallazgos** por las dos lentes: ninguna escalada
de supervisor a administración ni de chofer o cliente a la oficina, SQL siempre
parametrizado, XSS (todo pasa por `esc()`), subidas por firma de archivo con `nosniff`, la
clave de la API y los secretos no salen del servidor, sin SSRF, CSRF en todas las rutas que
escriben.

### Después del cierre: lo que mostró el uso

Con la plataforma instalada y sembrada con un mes de datos de prueba, el primer
recorrido del panel por parte de un usuario mostró cosas que ninguna prueba
miraba. No suman horas al avance: quedan anotadas para que se sepa qué cambió
después del informe final y con qué se verificó cada cosa.

| Qué | Commit | Verificación que lo respalda |
|---|---|---|
| **Flota: mapa de calles, recorrido de un día y por qué el rastreo no está en vivo** (extiende F3.8). El mapa era un punto sobre fondo liso, no había forma de ver por dónde había andado un camión, y el aviso «no está respondiendo» era el mismo sin token, con el token rechazado o con el cron parado. Las teselas las pide el servidor, a demanda, y las guarda (S7): el navegador sigue sin hablar con terceros y R8 sigue en pie | `a2f8de2`, `556163c` | `npm run prueba:flota`: 55 comprobaciones (eran 18), con Wialon y el proveedor del mapa simulados. Un día armado a mano con un caso de cada cosa da exactamente cuatro detenciones, un tramo sin datos y los km del odómetro; la tesela se pide una sola vez, identificándose; con el proveedor caído falta la tesela y no un 500. `npm run prueba:oficina` §6f: 16 comprobaciones en Chromium, y en toda la sección el navegador no le pide nada a otro origen |
| **Una versión nueva de la app ahora le llega a quien ya la tenía abierta** (deuda de la Fase 0). El build le escribe al service worker la huella del shell; en el campo la versión nueva entra al cerrar y reabrir la app, en la oficina sola o con un aviso | `3b6ecfa` | `npm run prueba:actualizacion`: 19 comprobaciones en Chromium, y la negativa: con el service worker anterior, 13 fallas. Está en la aceptación integral |
| Simulador de Wialon para el ensayo local: la flota se mueve en tiempo real por la ruta del día, y las posiciones entran por el cron de verdad | `117f0b5` | `php tools/simulador_wialon.php --itinerario`; el panel local lo muestra «en vivo» |
| Arnés: las pruebas de navegador corren con el Playwright global y con Node 24; `prueba_conciliacion` ya no depende del día en que se corre | `f549fbe`, `103f4d4` | `node tools/aceptacion_integral.mjs`: 38 de 38 verdes, 1.486 comprobaciones |
| **Preprod: el camino correcto en hPanel y un despliegue ensayado de punta a punta.** La guía mandaba a crear el subdominio por «Dominios → Subdominios», que lo deja dentro del sitio real; va como sitio web aparte. `desplegar_preprod.mjs` ahora le pregunta al servidor antes de subir nada, termina limpio en Windows y no da una falla falsa por el 403 de `api/cli` | `96ca77d`, `2f52c89`, `5041a17` | Despliegue completo contra un servidor de mentira (`ssh` y `scp` reemplazados, la estructura de carpetas que deja hPanel): el prevuelo en sus cuatro casos, build, subida, instalación con el instalador real, configuración, sembrado con firma, las 15 pestañas y el portal sin errores de navegador, llegada del token y un segundo despliegue. `verificar()` contra producción, sólo con GET |
| **La app vuelve a desplazarse con la rueda, el teclado y el dedo.** `html` y `body` compartían dos reglas que dejaban a `body` como un contenedor que no le pasa el gesto a la página; quedan sólo en `html`. En el mapa de Flota la rueda es siempre de la página: el mapa se acerca con Ctrl + rueda, y lo dice (la primera regla, «después de un clic», atrapaba a quien tocaba un camión y quería bajar a leer su recorrido) | `8c070b6`, `05ed581` | `prueba_ui` (+6) mueve la hoja de ruta con la rueda, con AvPág y Fin y con el dedo en un contexto táctil; `prueba_oficina` (+6), el panel y el mapa. Con la hoja de estilos anterior: 4 fallas. `node tools/aceptacion_integral.mjs`: 38 de 38 verdes, 1.498 comprobaciones. Con la rueda de verdad contra los sitios: producción no baja; el preprod y el ensayo local, con el build nuevo, bajan en las 15 pestañas |
| **Con la sesión vencida, el panel vuelve a la entrada.** La sesión de oficina dura un día; al vencer, el panel decía «Volvé a entrar» pero `/app/` veía la sesión guardada y devolvía al panel, y sólo se salía borrando los datos del sitio. Ahora borra la sesión local y abre el formulario de oficina con el aviso; el portal de clientes, igual | `5de28ca` | Prueba en Chromium contra el ensayo local, con la sesión vencida en la base: al cambiar de pestaña, al recargar, al abrir Flota y en el portal; vuelve al formulario con el aviso, sin sesión guardada, y se vuelve a entrar sin errores (36 comprobaciones). `prueba_ui`: 88, todo verde |
| **Alta de clientes y de sus puntos desde el panel (S36, paso FC.0).** Los Azules no está en el dataset de la instalación y la publicación de la Fase 5 en el preprod mostró que sólo se podía cargar por SQL. La API ya estaba; faltaba conectar la pantalla («Nuevo cliente», los botones de los puntos y la casilla «Baño por baño» no hacían nada), dos clases sin CSS rompían `guard` y el build, un punto dado de baja podía recibir un baño, la ficha contaba cualquier equipo como baño y la campaña no dejaba elegir su punto. Además: los archivos con datos reales salen de git (`.gitignore`) y el corte de la app de turnos (H27) espera a saber si comparte algo con la app de certificación (H29) | `8d713eb` | `php tools/prueba_sitios.php`: 47 comprobaciones por HTTP (alta y repetidos sin distinguir mayúsculas ni acentos, (0,0), radios, un punto no cambia de cliente, cliente fusionado, «Baño por baño» y lo que ofrece el teléfono, baja con equipos o con campaña, un baño a un punto de baja → 409 y sin el arreglo pasa: 4 fallas, roles). `prueba_oficina.mjs` §6 y §6e en Chromium: el recorrido entero en pantalla, la ficha a 390 px sin desborde y la campaña con su punto (154 comprobaciones, todo verde) |

**Lo que sigue sin hacerse y hay que decidir** (hallazgos del mismo recorrido,
verificados en el código y sin tocar):

- ~~La app del chofer no cierra la jornada en el servidor~~ — resuelto en FJ.2:
  `sync_batch.php` aplica `jornada_cerrada` y la última foto confirma el día.
- `cli/conciliar.php` no está en ninguna lista de crons (ni la del instalador
  ni la de `PRODUCCION.md`): la doble evidencia no se calcula sola.
- Nada escribe `jornada.km_odo` ni `km_hav`: los km del cierre del día y de los
  indicadores quedan en «estimados». El recorrido de la pestaña Flota los
  calcula al vuelo, pero no los guarda.
- **Producción sigue con tres defectos que ya están corregidos acá** y que se
  van con la próxima publicación: las pantallas de la app no se desplazan con
  la rueda ni con el dedo en un navegador Chromium actual, una versión nueva
  no le llega a quien ya tenía la app abierta, y al día de entrar el panel de
  oficina queda atrapado en «sesión vencida». Publicar necesita el OK del
  usuario.
- El preprod está desplegado, instalado y sembrado desde el 01/10/2026
  (`https://preprod.camcasoluciones.com.ar`, build `71d96c3`, con `sodium` y
  clave de firma). Le faltan dos cosas que dependen de personas: el token de
  Wialon (H20; mientras tanto la pestaña Flota muestra el mapa, el recorrido
  sembrado de dos camiones y el aviso de que falta el token) y sus dos tareas
  programadas en hPanel (H21).
- Con Wialon de verdad hay dos cosas por mirar la primera vez (`PREPROD.md`
  §5): en qué unidad viene el odómetro y cada cuánto queda una posición.
