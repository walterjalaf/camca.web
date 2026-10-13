# La plataforma CAMCA y la app de Juli (Los Azules): qué tiene cada una y cómo unificarlas

**Para qué es este documento.** CAMCA tiene hoy dos sistemas que registran el
trabajo en el campo: la plataforma (este repositorio) y una app aparte que hizo
Juli para el proyecto minero Los Azules. Este informe explica qué hace cada uno,
en qué se diferencian y cómo sumar todo lo de la app de Juli a la plataforma
para quedarse con un solo sistema.

> **Estado al 08/10/2026.** Plataforma: rama `plataforma-fase4`, commit
> `9f17c88`. App de Juli: archivo `codigo app los azules.txt` recibido el
> 08/10/2026 (fuera de git, en la carpeta `CAMCA-JULI/`). El plan de
> integración de la sección E es una **propuesta**: nada está aprobado ni
> empezado, y las horas son estimaciones.
>
> **Actualización 09/10/2026.** Walter aprobó unificar («dejar todo en una sola
> plataforma»). El plan se ejecuta como **Fase 5** en la rama
> `plataforma-fase5` y su versión vigente está en `docs/PLAN-MAESTRO.md` §5 bis.
> Cambió una cosa de fondo: el REG 28 real muestra que la certificación con Los
> Azules es **mensual**, no diaria (S28 resuelto, H25 resuelto), así que la
> certificación pasa a ser un documento mensual por cliente (FJ.12) y el plan
> queda en 17 pasos y 180 h.
>
> **Actualización 13/10/2026.** Lo que la plataforma no tenía (sección D) ya
> está hecho y probado (FJ.1 a FJ.16): turnos, baño por baño con dos fotos,
> desagotes con litros, puntos agregados, odómetro, combustible, el informe del
> turno por WhatsApp, la certificación mensual, el panel de campañas, el portal
> del cliente y la importación de lo cargado en la app de Juli. Falta la
> transición (FJ.17) y nada está publicado: este documento queda como el
> análisis que llevó a la decisión.

- **Parte 1 — Resumen para la dirección** (sin términos técnicos).
- **Parte 2 — Anexo técnico**: A. Plataforma · B. App de Juli · C. Comparación
  función por función · D. Lo que le falta a la plataforma · E. Plan de
  integración · F. Decisiones para CAMCA · G. Transición · H. Hallazgos laterales.

---

# Parte 1 — Resumen para la dirección

## Qué es cada sistema

**La plataforma CAMCA** es el sistema central de la empresa. La oficina
planifica rutas y campañas; los choferes registran cada parada desde el celular,
aun sin señal; la oficina verifica y emite remitos firmados digitalmente, que el
cliente puede comprobar con un código QR; y de ahí sale la facturación. Suma el
GPS de los camiones en vivo, la gestión ambiental (ISO 14001) y un portal para
los clientes. Está al 92 % de su plan de trabajo (645 de 700 horas).

**La app de Juli** («Informe de Turno — Los Azules») es una página web para el
celular, hecha a medida para el trabajo en Los Azules. La usan los choferes y
operarios de CAMCA; nadie de Los Azules la usa. El operario abre su turno
(mañana, tarde o noche), registra cada baño atendido por su número con dos fotos
(por fuera y por dentro) y cada cámara séptica con los litros que retiró,
declara el kilometraje y el combustible, y al terminar se arma un PDF que se
manda por WhatsApp. **Para qué sirve:** lo registrado es el respaldo con el que
CAMCA certifica ante Los Azules el trabajo realizado. Los datos van a una base
de datos en la nube (Supabase), separada de la plataforma.

**En una frase:** la plataforma es el sistema completo de la empresa y ya tiene
un circuito de certificación (remito firmado con QR que el cliente puede
comprobar), pero hoy no registra lo que pasa en Los Azules unidad por unidad; la
app de Juli registra justo eso, pero aislada, sin las protecciones de la
plataforma y con un respaldo (un PDF por WhatsApp) que el cliente no puede
verificar.

## Comparación rápida

| | Plataforma CAMCA | App de Juli |
|---|---|---|
| Quién la usa | Choferes, oficina, dirección y clientes | Choferes y operarios de CAMCA en Los Azules (el cliente no la usa) |
| Para qué sirve lo registrado | Verificar, emitir el remito, certificar y facturar | Respaldo para certificar ante Los Azules el trabajo hecho |
| Cómo se entra | Teléfono habilitado por la oficina + PIN personal | Sin usuario: cualquiera con el link; el nombre se escribe a mano |
| Sin señal | Funciona aunque el teléfono cierre y reabra la app | Funciona mientras la página siga abierta; si el teléfono la cierra, no vuelve a abrir hasta tener señal (lo cargado no se pierde) |
| Planificación | Rutas semanales, campañas de varios días, cuadrillas y camiones | No hay: el chofer carga lo que va haciendo |
| Baños | Cantidad atendida en cada parada, hasta 6 fotos optativas | Cada baño por su número, con 2 fotos obligatorias |
| Cámaras sépticas | No existen | Litros retirados en cada cámara |
| Turnos mañana / tarde / noche | No existen (un registro por día y ruta) | Sí |
| Kilómetros | Desde el GPS de los camiones; hoy quedan como «estimados» | El chofer carga el odómetro al empezar y al terminar el día (pero no se guarda en la base) |
| Combustible | No existe | Litros cargados en el turno |
| Informe del día | Texto por WhatsApp | PDF con fotos por WhatsApp |
| Respaldo para certificar con el cliente | Remito firmado digitalmente, con QR que el cliente comprueba en línea; conformidad firmada en el sitio; portal | El PDF del turno: el cliente no puede comprobar que no se haya modificado |
| Remitos con firma del cliente y QR | Sí | No |
| Facturación | Sí | No |
| GPS de la flota en vivo | Sí | No |
| Gestión ambiental | Sí; los litros de los baños se estiman (200 L por baño) | No, pero registra litros reales de las cámaras |
| Portal del cliente | Sí | No |
| Dónde quedan los datos | Servidor propio de CAMCA | Una cuenta de Supabase aparte |

## Lo que aporta la app de Juli

Seis cosas que la plataforma no tiene y que el trabajo en Los Azules necesita:

1. **Turnos** mañana, tarde y noche dentro del mismo día.
2. **Cada baño por su número, con dos fotos obligatorias** (por fuera y por
   dentro): prueba visual de cada unidad, no solo un total.
3. **Cámaras sépticas con los litros retirados**: un dato real que hoy la
   plataforma solo estima.
4. **Kilometraje del odómetro**, declarado por el chofer al empezar y al
   terminar el día.
5. **Cargas de combustible.**
6. **Un PDF del turno con las fotos**, listo para mandar por WhatsApp.

Juntas, esas seis cosas son **el respaldo que Los Azules necesita para aprobar
el trabajo**: qué unidad se atendió, cuándo, dónde y con qué foto, y cuántos
litros se retiraron.

Además tiene una idea de diseño que vale copiar: guarda todo en el teléfono a
cada toque, incluso las fotos del punto que se está cargando.

## Lo que la plataforma tiene y la app de Juli no

- **Seguridad:** cada chofer entra con su PIN en un teléfono habilitado por la
  oficina, y un teléfono perdido se da de baja desde el panel.
- **Funciona sin señal de verdad:** lo cargado se envía solo cuando vuelve la
  conexión, sin perder nada.
- **El circuito completo:** planificación, verificación de la oficina, remitos
  firmados con QR, facturación, flota en vivo, gestión ambiental, no
  conformidades y portal del cliente.

## Riesgos de seguir con dos sistemas

- **Una certificación más débil.** El PDF por WhatsApp no tiene firma digital
  ni código de verificación: ante un reclamo de Los Azules, CAMCA no puede
  probar que el informe no se modificó. El remito de la plataforma sí.
- **Datos partidos.** Lo de Los Azules queda en Supabase y el resto en la
  plataforma: lo que se certifica no se cruza con los remitos, la facturación, la
  flota ni el registro ambiental.
- **Seguridad.** La app de Juli no pide usuario: cualquiera con el link puede
  cargar turnos con cualquier nombre. Qué tan expuesta está la base depende de
  permisos de Supabase que no pudimos revisar. Las fotos son públicas para quien
  tenga el link.
- **Datos que se pierden.** Los kilómetros y la hora de fin del turno solo quedan
  en el PDF: no llegan a la base de datos (se comprobó en una prueba).
- **Doble mantenimiento**, en dos tecnologías distintas.

## Recomendación

Sumar las seis funciones de la app de Juli a la app del chofer de la plataforma,
de modo que **la certificación con Los Azules salga de la plataforma**: cada día
de trabajo con su remito, que lleve el detalle por unidad (número, fotos, litros)
y el QR que el cliente comprueba. La app de Juli se da de baja después de dos
semanas de prueba en paralelo. Se estima en **unas 172 horas** (160 sin pasar los
turnos que ya están cargados en Supabase), en 16 pasos. Es trabajo nuevo, fuera
de las 700 horas del plan actual: hay que aprobarlo como una ampliación.

Antes de sumar funciones hay que resolver en la plataforma algunas cosas que hoy
impiden registrar Los Azules (por ejemplo, los días de campaña no generan hoja
de ruta para el chofer). También hay que arreglar un defecto en el ingreso con
PIN que puede dejar al chofer afuera de la app: conviene hacerlo ya, aparte de
todo esto (sección H).

## Qué tiene que decidir CAMCA

Cada decisión tiene una respuesta por defecto para que el trabajo no se frene;
si CAMCA no dice otra cosa, se usa esa (detalle en la sección F):

| Pregunta | Respuesta por defecto |
|---|---|
| ¿Cómo se certifica hoy con Los Azules: por turno, por día o por mes, y quién firma del lado del cliente? | Por día: el remito de cada día de trabajo, con el detalle por unidad, firmado en el sitio por el responsable del cliente. Hace falta un ejemplo del documento que hoy acepta Los Azules |
| ¿Los turnos se usan solo en campañas como Los Azules? | Sí |
| Si el chofer carga un número de baño que no está en el inventario, ¿se acepta? | Sí, y la oficina lo corrige después |
| ¿Cuántas fotos por baño? | Dos obligatorias (por fuera y por dentro) |
| ¿Hace falta foto del tablero cuando se carga el odómetro? | Optativa |
| ¿Cuánta diferencia se tolera entre el km declarado y el del GPS? | 10 % |
| ¿Cuánto dura el link del informe que se manda por WhatsApp? | 7 días |
| ¿Se pasan a la plataforma los turnos ya cargados en la app de Juli? | Sí, sin los km (no están guardados) |
| ¿El cliente puede ver las fotos en su portal? | Hay que preguntarle al cliente |

---

# Parte 2 — Anexo técnico

## A. La plataforma CAMCA

### A.1 Arquitectura

- **Frente:** Astro 5 con salida estática. La plataforma en `/app/` es una PWA
  en JavaScript sin framework (`public/app/js/*.js`), con service worker
  (`public/app/sw.js`) e IndexedDB.
- **Servidor:** PHP 8.1+ sin framework ni Composer. `api-src/index.php` →
  `lib/Router.php` + `rutas.php` (≈110 rutas bajo `/api/v1`); permisos
  centralizados en `lib/Policy.php`; handlers en `api-src/handlers/`; crons en
  `api-src/cli/`.
- **Base:** MariaDB 10.6+ (utf8mb4, horas en UTC), 31 migraciones aditivas en
  `db/migraciones/` (0001–0031).
- **Archivos privados** (fotos, claves, configuración) en `camca_priv/`, fuera de
  `public_html`.
- **Hosting:** Hostinger compartido. Preprod en
  `preprod.camcasoluciones.com.ar`; producción se publica desde la rama `deploy`.
- **Reglas duras R1–R8** (`docs/PLAN-MAESTRO.md`, §1.6), controladas por
  `scripts/guard.mjs`: la cola es sagrada; el PIN funciona sin señal; migraciones
  solo aditivas que terminan en `-- FIN`; rate limit por identidad; nada que
  Safari no tenga; el vencimiento de la sesión nunca bloquea la captura; guarda
  de SAPI en `cli/`; sin descarga masiva de teselas. El guard además prohíbe
  `alert`/`confirm`/`prompt` nativos, dependencias por CDN y que `/app/` se
  pueda embeber en un iframe.
- **Avance:** 645 de 700 h (92,1 %). Solo quedan F4.4 y F4.5 (piloto de OCR,
  falta la clave real de la API).

### A.2 Módulos por rol

| Rol | Dónde | Qué hace |
|---|---|---|
| Chofer | `/app/campo/` | Hoja de ruta de la semana; cierre de paradas con cantidad, fotos, conformidad y firma; «No se hizo» con motivo; tildado automático por GPS; cierre del día con informe por WhatsApp |
| Supervisor / oficina | `/app/supervisor/` (15 pestañas) | Cierre del día; documentos (R23/R28, remito, PDF); flota en vivo y recorrido de un día; desvíos; planificación y campañas; clientes; tarifas; facturación; recursos; indicadores; gestión ambiental; remitos en papel (OCR); usuarios; consultas del sitio; auditoría |
| Admin / dirección | `/app/supervisor/` | Lo anterior, más aprobar facturación y notas de crédito/débito, exportar CSV, aprobar documentos SGA, cerrar no conformidades y habilitar plantas |
| Cliente | `/app/cliente/` | Sus remitos (180 días) y los desvíos en sus sitios (90 días) |
| Cualquiera | `/verificar/{codigo}` | Comprobar un remito por su QR |

### A.3 La app del chofer en detalle

- **Ingreso** (`public/app/js/entrar.js`, `sesion.js`): la oficina dicta un
  código de 8 caracteres que activa el teléfono, y el chofer elige un PIN de 6
  dígitos. Después el PIN se verifica en el propio teléfono (PBKDF2) y se puede
  entrar sin señal. Bloqueo progresivo por intentos fallidos.
- **Jornada:** no hay botón de inicio. `api-src/cli/planificar_dia.php` crea
  cada noche la jornada a partir de la ruta semanal, y `GET /dia`
  (`api-src/handlers/bootstrap_dia.php`) baja la semana completa. El chofer no
  elige patente ni cuadrilla (las asigna la oficina) y no carga odómetro.
- **Parada «Hecha»** (`public/app/js/evidencia.js`): cantidad total de baños (0
  a 99, sin el número de cada uno); 0 a 6 fotos optativas, sin categoría;
  conformidad (conforme con nombre y firma, no conforme con motivo, o no había
  quien firme). «No se hizo» exige motivo (`motivo.js`). La geocerca
  (`geocerca.js`) tilda sola la parada si el chofer permanece en el radio del
  sitio, pero sin fotos ni firma.
- **Fotos** (`camara.js`): cámara en vivo o archivo; respeta la orientación;
  lado mayor de 1600 px; WebP calidad 0,75 (JPEG si el navegador no codifica
  WebP); sello con sitio, hora y coordenadas; SHA-256. Las fotos recién se
  guardan en el teléfono al confirmar la parada (`evidencia.js:309-316`): si el
  sistema cierra el navegador con el diálogo abierto, lo de ese diálogo se
  pierde.
- **Sin señal:** service worker con la app precargada; IndexedDB `camca-campo`
  (sesión, cola, adjuntos y hoja de ruta); la cola solo borra lo que el servidor
  confirmó (`cola.js`). La sincronización tiene dos carriles: eventos en lotes de
  200 (`api-src/handlers/sync_batch.php`) y adjuntos en trozos de 64 KB
  reanudables, verificados con SHA-256 (`sync.js`,
  `api-src/handlers/sync_adjunto.php`).
- **Informe del día:** texto armado en el teléfono (`informe.js`) y enviado con
  un link `wa.me` (`campo.js:588`). No hay PDF en el teléfono.
- **Posición:** el servidor no recibe la latitud y longitud de la parada; solo
  quedan grabadas en el sello de la foto.

### A.4 Modelo de datos (lo que importa para Los Azules)

| Tabla (migración) | Qué guarda | Nota para la integración |
|---|---|---|
| `jornada` (0005) | Un día de una ruta: `UNIQUE (fecha, ruta_id)`, estado, chofer, vehículo, `km_odo`, `km_hav`, `km_fuente` | Nada escribe los km. Una sola jornada por ruta y día; `ruta_id` es obligatorio |
| `parada_ejecucion` (0005, 0012, 0014) | Cada parada: sitio, cantidad planificada y real, estado, origen, flujo (planificado → … → facturado) | Es el «trabajo». No tiene litros ni unidades |
| `evidencia` (0006) | Fotos, firmas y notas: uuid, parada, tipo, ruta del archivo, sha256 | Sin categoría (exterior/interior) ni vínculo con una unidad |
| `activo` (0003, 0024) | Equipos: tipo (`bano`, `modulo_sanitario`, `modulo_habitacional`, `garita`, `biodigestor`), identificador (p. ej. `B-001`), estado, ubicación | No está vinculado con paradas, fotos, remitos ni facturación |
| `campana`, `asignacion`, `campana_activo` (0025) | Campañas de varios días (Los Azules): cuadrilla, vehículo y equipos reservados para cada día | Los días de campaña **no generan jornada ni paradas**: `asignacion.jornada_id` queda en NULL (`api-src/lib/Asignacion.php:218`) |
| `vehiculo` (0003) | Patente única y normalizada | En la app de Juli se escribe a mano |
| `gps_posicion` (0007) | Últimas posiciones de Wialon, con `odo_m` | La unidad del odómetro de Wialon todavía no está verificada |
| `amb_disposicion` (0027) | Descargas en planta: litros (1 a 60.000), manifiesto, jornadas que vacía | Lo recolectado en el campo se **estima** como baños × 200 L (supuesto S17) |

### A.5 Documentos y PDF

- `api-src/lib/Pdf.php` es un motor propio (Hostinger no tiene Composer). Hace
  texto, tablas y dibujo vectorial, pero **no inserta imágenes** (lo dice su
  encabezado). Por eso ningún PDF de la plataforma lleva fotos.
- Genera PDF de R23/R28 y del remito (con QR y la firma redibujada). El registro
  ambiental es HTML para imprimir.

## B. La app de Juli

### B.1 Qué es por dentro

- Un solo archivo para Cloudflare Workers: `export default { fetch }` devuelve
  una página HTML guardada adentro en base64 (≈470 KB).
- De esa página, ≈950 líneas son el código propio. El resto es la librería jsPDF
  4.2.1 incrustada (revisada: sin conexiones extrañas). La librería de Supabase
  (`supabase-js@2`) se baja de jsDelivr sin versión fija.
- **Datos:** el Supabase de Juli, con la tabla `informes_turnos` y el bucket
  público `fotos-turnos`. No vimos el esquema real de la tabla; se deduce del
  código.
- **Guardado local:** IndexedDB `fram_azules_turno_db` (el turno completo, con
  sus fotos y el punto a medio cargar) y `localStorage` para el km de inicio del
  día. Los nombres «fram_» sugieren que se adaptó de una app anterior.

### B.2 Cómo la usa el chofer

La usan choferes y operarios de CAMCA; Los Azules no entra a la app. Lo que
queda registrado (sobre todo el PDF del turno) es el respaldo con el que CAMCA
certifica el trabajo ante el cliente.

1. **Inicia el turno:** chofer (texto libre), patente (texto libre), fecha,
   turno (Mañana / Tarde / Noche) y km del odómetro al iniciar la jornada (solo
   en el primer turno de esa fecha).
2. **Registra puntos:**
   - **Baño:** número (texto), ubicación (texto), GPS y las fotos exterior e
     interior, obligatorias (reducidas a 1000 px, JPEG calidad 0,62).
   - **Cámara:** ubicación, GPS y litros retirados.
3. **Finaliza:** ¿es el último turno del día? (si lo es: km final y km
   recorridos) y ¿cargó combustible? (litros).
4. **Envía:** sube las fotos (con una ruta fija por turno y punto, que se
   reemplaza si se reintenta), inserta el turno y arma el PDF en el teléfono.
   Después lo comparte (Web Share → WhatsApp) o lo descarga. Recién ahí borra el
   turno del teléfono.

### B.3 Qué guarda en la base (comprobado en la prueba local)

```
informes_turnos: chofer, patente, fecha, turno, inicio, combustible,
                 puntos_atendidos (json: orden, tipo, ubicacion, lat, lon, hora,
                                   numero, foto_exterior, foto_interior | litros)

fotos-turnos/turno_<fecha>_<turno>_<marca>/<nn>_bano_<numero>_{exterior|interior}.jpg
```

**No se guardan:** km de inicio y de fin, km recorridos, hora de fin, si fue el
último turno, ni si hubo carga de combustible (solo los litros, con 0 si no
hubo).

### B.4 Defectos

| # | Defecto | Gravedad |
|---|---|---|
| 1 | Los km, la hora de fin y «último turno» no llegan a la base: solo quedan en el PDF | Alta |
| 2 | Sin autenticación: nombre y patente se escriben a mano. La seguridad depende de las reglas de Supabase, que no revisamos. Las fotos tienen URL pública | Alta |
| 3 | Sin service worker: si el teléfono cierra el navegador sin señal, la página no vuelve a abrir hasta tener señal (los datos no se pierden) | Alta en minería |
| 4 | «Compartir» se llama después de subir todas las fotos, y el navegador exige un toque reciente: con muchas fotos probablemente descarga el PDF en vez de abrir WhatsApp (deducido del código; falta probarlo en un celular) | Media |
| 5 | El km no se valida: acepta letras, lee «45.820» como 45,82 y no controla que el final sea mayor que el inicial | Media |
| 6 | El km de inicio se guarda por fecha y no por camión: dos patentes en el mismo teléfono el mismo día comparten el km | Media |
| 7 | Si se corta la señal justo después de insertar, el reintento duplica el turno | Media |
| 8 | Si a la tabla le falta la columna de puntos, guarda el turno sin el detalle y no avisa | Media |
| 9 | Guarda el turno entero, con todas las fotos, a cada tecla; `supabase-js` por CDN sin versión fija; usa `confirm`/`alert` nativos | Baja |

### B.5 Prueba local

`CAMCA-JULI/local/servidor.mjs` ejecuta el Worker sin cambios y reemplaza
Supabase por uno falso que guarda en `CAMCA-JULI/local/datos/`. Se abre con
`iniciar.bat`, y lo guardado se ve en `http://localhost:8787/datos`.

Se probó un turno completo con un navegador automático: inicio, un baño con dos
fotos y GPS, una cámara con 850 L, recarga a mitad de turno (se recuperó todo) y
cierre con km y combustible. El PDF salió correcto, con 45820 → 45882 km (62 km),
pero la fila guardada no tenía ningún km (defecto 1).

## C. Comparación función por función

| Concepto | Plataforma | App de Juli | Qué hay que cubrir |
|---|---|---|---|
| Identidad del chofer | Usuario + teléfono activado + PIN (`usuario`, `dispositivo`) | Nombre escrito | Nada: la plataforma es mejor |
| Vehículo | Lo asigna la oficina (`jornada.vehiculo_id`, `asignacion`) | Patente escrita | El chofer ve y confirma la patente asignada |
| Unidad de trabajo | Jornada por fecha y ruta | Turno | Turnos dentro de la jornada |
| Planificación de Los Azules | Campaña con equipos reservados, sin jornada | No hay | Que la campaña genere jornada |
| Puntos | Paradas planificadas por sitio | Puntos libres durante el turno | Puntos no planificados dentro de la jornada de campaña |
| Baño | Cantidad por parada | Número + 2 fotos | Registro por unidad, con el número vinculado a `activo.identificador` |
| Fotos | 0 a 6 por parada, sin categoría, WebP 1600 px | 2 por baño (exterior/interior), JPEG 1000 px | Categoría de foto, vínculo con la unidad y obligatoriedad en el teléfono |
| GPS del punto | Solo en el sello de la foto | Latitud y longitud en el registro | Enviar la posición al servidor |
| Cámara séptica | No existe | Litros retirados | Nuevo tipo de servicio que alimente el módulo ambiental |
| Km | Wialon (calculado al vuelo, sin guardar) | Odómetro declarado (sin guardar) | Lectura de odómetro por vehículo que escriba `jornada.km_odo` y se compare con el GPS |
| Combustible | No existe | Litros por turno | Registro de cargas |
| Cierre | Botón de cierre, pero el servidor ignora el evento | Finalizar turno | Procesar el cierre en el servidor |
| Informe | Texto por WhatsApp | PDF con fotos por WhatsApp | PDF del servidor con imágenes y una forma de compartirlo |
| Certificación con el cliente | R28 congelado → remito con firma Ed25519, cadena de hashes y QR (`/verificar/{codigo}`); conformidad firmada en el sitio; flujo verificado → certificado → facturable | El PDF del turno, sin firma ni verificación | Que el R28 y el remito de la jornada de campaña lleven el detalle por unidad (número, fotos, litros); hoy el R28 solo cuenta fotos |
| Guardado local | Cola y adjuntos en IndexedDB; el diálogo abierto no se guarda | Todo, incluido el punto a medio cargar | Guardar el borrador del diálogo de cierre |
| Sin señal | Garantizado (service worker) | Solo con la página abierta | Nada: la plataforma es mejor |
| Base de datos | MariaDB propia | Supabase | Pasar los datos ya cargados (opcional) |

## D. Lo que le falta a la plataforma para recibir la app de Juli

Estas brechas son previas a cualquier función nueva:

1. **Defecto de PIN** (ver H.1).
2. **El cierre del día no llega al servidor.** `sync_batch.php` solo aplica
   `parada_cerrada`, `parada_no_ejecutada`, `parada_reabierta` y `arribo`
   (líneas 170–236). El evento `jornada_cerrada` que encola `campo.js` se guarda
   pero no se aplica, y nadie llama a `POST /jornada/cerrar`. Ya está anotado en
   `docs/PLAN-MAESTRO.md` («Lo que sigue sin hacerse»).
3. **`km_odo` y `km_hav` nunca se escriben** (mismo apartado del plan).
4. **Una sola ruta por día.** `GET /dia` no filtra por chofer, y `/sync/estado`
   toma la primera jornada del día. En Los Azules puede haber varios camiones el
   mismo día.
5. **Los días de campaña no generan jornada.** Además `jornada.ruta_id` es
   obligatorio, y hay 13 `JOIN ruta_plantilla` en 10 archivos de `api-src` que
   habría que pasar a `LEFT JOIN`.
6. **`activo` no está vinculado con la ejecución:** una parada no sabe qué
   equipos se atendieron.
7. **`Pdf.php` no inserta imágenes**, y `api-src` no usa GD ni Imagick. Para
   pasar las fotos WebP a JPEG hace falta confirmar que Hostinger tiene GD con
   WebP.
8. **Fotos JPEG guardadas como WebP** (ver H.2).

## E. Plan de integración propuesto

### E.1 Modelo: el turno es hijo de la jornada

**El objetivo** es que lo que hoy hace el PDF de Juli —respaldar ante Los Azules
el trabajo hecho— lo haga la cadena de certificación que la plataforma ya tiene:
R28 congelado → remito firmado con QR → certificado → facturable. El PDF del
turno se mantiene como comunicación diaria, pero lo que se certifica es el
remito.

No conviene convertir la jornada en turno. La jornada sigue siendo «la campaña
ese día, con esa asignación», y de ella siguen colgando los desvíos, el registro
ambiental, los R23/R28, la certificación y la facturación. El turno es un tramo de esa jornada con
su propio chofer: la cuadrilla de la asignación puede rotar. Las rutas semanales
comunes no usan turnos.

### E.2 Pasos

Todos respetan R1–R8. Cada migración es nueva, aditiva y termina en `-- FIN`, y
cada paso se cierra con una prueba ejecutable que incluye un caso negativo.

| Id | Paso | Qué cambia | h | Verificación |
|---|---|---|---|---|
| FJ.1 | Correcciones previas | `entrar.js`: guardar el secreto del teléfono al renovar la sesión (H.1). `sync_adjunto.php`: detectar el formato por los bytes (JPEG → `.jpg` / `image/jpeg`) (H.2) | 4 | Entrar con PIN con señal y después **sin señal** → entra; PIN incorrecto → rechazado. Un JPEG queda como `image/jpeg`; bytes basura → 422 |
| FJ.2 | Cierre real de la jornada | `sync_batch.php` aplica `jornada_cerrada` (idempotente, solo desde `en_curso`) | 4 | Mismo lote 3 veces → una sola transición. Jornada de otro chofer → rechazado con motivo |
| FJ.3 | Hoja de ruta por chofer | `bootstrap_dia.php` filtra por chofer o asignación; `/sync/estado` recibe la jornada; `campo.js` maneja varias jornadas por día | 8 | Dos choferes el mismo día: cada uno ve solo la suya. Chofer sin asignación → lista vacía, nunca la de otro |
| FJ.4 | Las campañas generan jornada | Migración 0032: `jornada.ruta_id` admite NULL, `campana_id`, `asignacion_id` único. `planificar_dia.php` crea la jornada y una parada en el sitio de la campaña. Revisar los 13 JOIN | 12 | Campaña de 4 días → 4 jornadas; correrlo otra vez no duplica. Asignación cancelada → sin jornada. Las rutas semanales siguen igual (regresión de desvíos y facturación) |
| FJ.5 | Turnos | Migración 0033: tabla `turno` (uuid, jornada, turno mañana/tarde/noche, chofer, vehículo, inicio, fin, último del día) con `UNIQUE (jornada, turno)`. Eventos `turno_iniciado` / `turno_cerrado`. Pantalla de turno en `campo.js`, solo en jornadas de campaña | 14 | Iniciar y cerrar con reenvíos → una fila. Turno repetido → rechazo con motivo, nunca silencioso. Chofer fuera de la asignación → rechazado |
| FJ.6 | Servicio por unidad | Migración 0034: tabla `servicio_unidad` (tipo baño/cámara, equipo o número declarado, `fuera_maestro`, ubicación, latitud/longitud, litros solo para cámara). `evidencia` suma `servicio_id` y `categoria` (exterior, interior, ticket, odómetro, otra). El número se busca en los equipos de la campaña. Las 2 fotos son obligatorias en el teléfono, pero el servidor nunca rechaza por fotos faltantes (R1): marca «evidencia incompleta». Puntos no planificados y borrador guardado del diálogo, reutilizando `camara.js` y `geo.js` | 26 | Baño con 2 fotos → 2 evidencias con su categoría y la posición en el servidor. Reenvío → 1 fila. Número inexistente → `fuera_maestro`. Cámara sin litros → rechazo con motivo |
| FJ.7 | Cámaras en el módulo ambiental | `Ambiental.php`: recolectado = litros reales de cámaras + baños × litros por baño. El panel muestra si el dato es real o estimado | 6 | Cámara de 3000 L + 10 baños → 5000 L. Una cámara anulada no suma |
| FJ.8 | Odómetro declarado | Migración 0035: tabla `odometro_lectura` (vehículo, fecha, inicio o fin del día, km, foto optativa). `km_fuente` suma `declarado`. Se pide por vehículo y fecha; solo dígitos; fin ≥ inicio; inicio ≥ último fin; tope diario configurable. Escribe `jornada.km_odo`; desvío si no coincide con Wialon | 12 | 45820 → 46010: `km_odo` = 190 con fuente `declarado`. Fin menor que inicio → bloqueado en el teléfono y marcado en el servidor. Diferencia con el GPS mayor que la tolerancia → desvío |
| FJ.9 | Combustible | Migración 0036: tabla `carga_combustible` (vehículo, jornada/turno, litros, km optativo, lugar, ticket como foto). Evento `combustible_cargado` | 10 | Dos cargas → suma correcta. 0 L o más del tope → rechazo. uuid repetido → 1 fila |
| FJ.10 | Imágenes en los PDF | `Pdf.php` inserta JPEG (DCTDecode). El WebP se pasa a JPEG con GD si está, con caché por sha256; si no hay GD, un recuadro «foto no disponible» | 8 | PDF con 2 fotos → 2 imágenes y abre bien. Archivo dañado → recuadro, y el PDF sale igual |
| FJ.11 | Respaldo de certificación e informe del turno | **Certificación:** nueva versión del R28 (los formularios ya son versionados, F1.2) con el detalle por unidad (número, hora, posición, litros y referencia a las 2 fotos), y el remito de la jornada de campaña que lo muestra con las fotos (usa FJ.10). Así lo que se certifica ante Los Azules sale firmado y con QR. **Informe del turno:** PDF del servidor (encabezado, km, combustible, cantidades, litros y detalle con las 2 fotos lado a lado; las fotos que todavía no subieron figuran como «pendiente»). En el teléfono, dos toques: «Preparar» lo descarga y «Compartir» lo pasa a WhatsApp con un toque reciente, que evita el defecto 4 de Juli. Si no hay Web Share, link `wa.me` con un enlace firmado que vence | 20 | R28 v2 de una jornada con 3 baños y 1 cámara → 3 unidades con sus fotos y 1 cámara con litros; los R28 v1 ya emitidos no cambian. Remito → 6 fotos, QR que verifica. Turno → totales correctos. Otro chofer → 403. Enlace vencido → 410 |
| FJ.12 | Panel de oficina | Turnos por campaña y día; galería por unidad (filtro por `B-xxx`); conciliación de los números fuera del inventario; combustible con L/100 km por vehículo y mes; km declarado frente a GPS; historial de servicios por equipo | 16 | Conciliar un número fuera del inventario lo vincula al equipo. El rol chofer no entra (403) |
| FJ.13 | Portal del cliente | Unidades atendidas por día, fotos e informe PDF, solo para el cliente de la campaña, con rate limit (R4) | 6 | Otro cliente → 404 |
| FJ.14 | Importación desde Supabase (optativa) | `cli/importar_juli.php` (con guarda de SAPI, R7): lee `informes_turnos`, baja las fotos, asocia chofer y patente con una planilla y el número con el inventario. Idempotente. Los km no se pueden importar | 12 | Correrlo dos veces da los mismos conteos. Una fila sin puntos se informa; no se saltea en silencio |
| FJ.15 | Documentación y aceptación | Manuales de chofer, coordinación y cliente; SUPUESTOS y PENDIENTES; tabla y §7 del plan; pruebas sumadas a `tools/aceptacion_integral.mjs` | 8 | Guard y aceptación integral en verde |
| FJ.16 | Transición | Piloto en paralelo, criterio de corte y baja de la app de Juli (sección G) | 6 | Después del corte, un insert con la clave pública de Supabase → rechazado |
| | **Total** | | **172** | 160 h sin FJ.14 |

**Orden:** FJ.1 a FJ.4 primero, porque bloquean todo lo demás. Después FJ.5 y
FJ.6; FJ.7 a FJ.9 pueden ir en paralelo; luego FJ.10 y FJ.11; después FJ.12 y
FJ.13; y al final FJ.14 a FJ.16.

**Cómo se trabaja** (protocolo de `docs/PLAN-MAESTRO.md` §1): rama propia
(`plataforma-fase5`), un commit por paso con `Paso: FJ.x`, pruebas sumadas a la
aceptación integral, revisión adversarial al cerrar, y nada de merge a `main`
ni deploy sin el OK de Walter.

## F. Decisiones para CAMCA

Se proponen como supuestos con el formato de `docs/SUPUESTOS.md`. Se asientan
allí recién cuando se apruebe la integración.

| Id | Falta decidir | Se asumiría | Cómo se revierte |
|---|---|---|---|
| S20 | ¿Turnos en todas las jornadas o solo en campañas? | Solo en campañas | Habilitarlos por configuración para otras rutas |
| S21 | Número de baño que no está en el inventario | Se acepta como número declarado y la oficina lo concilia | Configuración: rechazarlo en el teléfono |
| S22 | Fotos por baño | 2 obligatorias (exterior e interior); en las cámaras, sin mínimo | Constante de configuración |
| S23 | Foto del tablero al cargar el odómetro | Optativa | Volverla obligatoria por configuración |
| S24 | Tolerancia entre km declarado y GPS | 10 % | Clave de configuración |
| S25 | Vencimiento del enlace del informe por WhatsApp | 7 días | Clave de configuración |
| S26 | Formato de las fotos | Se mantiene WebP; si Hostinger no tiene GD con WebP, JPEG calidad 0,62 solo para fotos de unidades | Cambiar la constante en `camara.js` |
| S27 | Turnos ya cargados en la app de Juli | Se importan, sin km | No correr FJ.14 |
| S28 | Cómo se certifica con Los Azules (por turno, día o mes) y quién firma del lado del cliente | Por día: el remito de la jornada de campaña con el detalle por unidad, firmado en el sitio por el responsable del cliente. El PDF del turno queda como comunicación diaria | Si se certifica por mes: un resumen del período que agrupe los remitos ya certificados (paso adicional, a estimar) |

**Pendientes humanos** (se numeran desde H22, porque H21 ya existe):

| Id | Qué | Quién |
|---|---|---|
| H22 | Confirmar que el PHP de Hostinger tiene GD con soporte WebP (`phpinfo`) | Walter |
| H23 | Acceso de lectura al Supabase de Juli y una planilla chofer ↔ usuario y patente ↔ vehículo | Juli / Walter |
| H24 | Que el cliente apruebe ver las fotos en su portal | CAMCA con el cliente |
| H25 | Cómo certifica hoy CAMCA con Los Azules: cada cuánto, quién firma del lado del cliente y un ejemplo del documento (o PDF) que el cliente acepta | Walter |

## G. Transición

**Ya, mientras la app de Juli se siga usando:**

- Revisar las reglas de Supabase: que la clave pública solo pueda insertar
  turnos y subir fotos, sin leer ni modificar lo de otros.
- Conservar los PDF que mandan los choferes: son el respaldo de lo que ya se
  certificó con Los Azules y el único lugar donde quedan los km.
- Averiguar con Juli cuántos turnos hay cargados y desde cuándo.

**Piloto (FJ.16):** dos semanas con una cuadrilla en la plataforma y otra en la
app de Juli, comparando los informes. El corte se hace cuando se cumplan las
tres condiciones:

- 10 turnos seguidos sin fotos perdidas;
- el ingreso sin señal funcionando;
- Walter aprobó el PDF.

**Baja de la app de Juli:**

1. El Worker pasa a redirigir a `/app/`.
2. Supabase queda en solo lectura (sin insert para la clave pública) y se rota
   esa clave.
3. Se importan los datos (FJ.14), si se aprobó.
4. El bucket de fotos se borra 90 días después de la importación.

## H. Hallazgos laterales sobre la plataforma

Aparecieron al relevar la plataforma para este informe. No dependen de la
integración.

### H.1 El chofer puede quedar afuera después de su primera entrada con señal — gravedad alta

1. Al activar el teléfono, el servidor devuelve un secreto del dispositivo que
   la app guarda cifrado con el PIN.
2. En cada entrada con señal, `entrar.js:162-163` renueva la sesión con
   `sesion.establecer(datos, pin)`, usando la respuesta de `POST /auth/pin`
   (`api-src/handlers/auth_pin.php:47-61`). Esa respuesta **no trae** el campo
   `dispositivo`.
3. `sesion.js` cifra entonces `enc.encode(undefined)`, que es una cadena vacía.
4. En la entrada siguiente, `verificarLocal` descifra `""`, que se toma como
   falso, y la pantalla dice «PIN incorrecto», aunque el PIN esté bien y cada
   intento sume al bloqueo.

Conclusión: después de la primera entrada con señal, el chofer no puede volver
a entrar en ese teléfono hasta que la oficina le dé un código nuevo. Ninguna
prueba hace dos entradas seguidas desde el navegador; está confirmado por
lectura del código, no en un teléfono. El arreglo es de una línea
(`sesion.establecer({ ...datos, dispositivo: secreto }, pin)`) más la prueba de
dos entradas. Afecta a preprod y muy probablemente a producción. **Conviene
arreglarlo antes de cualquier prueba con choferes reales**, aparte de la
integración.

### H.2 Las fotos JPEG quedan guardadas como WebP — gravedad media

Cuando el navegador no codifica WebP (por ejemplo, Safari en iPhone),
`camara.js` manda JPEG. Pero `sync_adjunto.php:70-92` guarda toda foto con
extensión `.webp` y tipo `image/webp`. Los navegadores la muestran igual, pero
cualquier proceso que confíe en la extensión (el PDF con fotos de FJ.10, una
conversión, una descarga) va a fallar.

### H.3 La cámara en vivo saltea el tope de fotos — gravedad baja

El botón «Tomar foto» de la cámara en vivo (`evidencia.js:221-230`) agrega la
foto sin los controles que sí tiene el camino del archivo (`evidencia.js:159-166`):
el tope de 6 fotos por parada y el aviso de poco espacio.

### H.4 Ya anotados en el plan

- `jornada_cerrada` se ignora (D.2).
- `cli/conciliar.php` no está en ningún cron.
- `km_odo` y `km_hav` nunca se escriben.

Los tres siguen en «Lo que sigue sin hacerse» de `docs/PLAN-MAESTRO.md`.
