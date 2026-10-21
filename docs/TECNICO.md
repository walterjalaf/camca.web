# Documentación técnica — Plataforma CAMCA

Para quien tenga que mantener, auditar o continuar la plataforma. La lista de
rutas, tablas, claves de configuración, crons y pruebas **se genera del
código** en [`docs/tecnica/REFERENCIA.md`](tecnica/REFERENCIA.md)
(`node tools/doc_tecnica.mjs`); acá está lo que no se puede generar: cómo está
armada y por qué.

---

## 1. Las piezas

```
camcasoluciones.com.ar
├── /                 sitio institucional (Astro, estático)
├── /verificar/       verificación pública de un remito (sin login, F2.4)
├── /app/             la plataforma: PWA (HTML + módulos JS, sin framework)
│   ├── /app/                  entrada: PIN del chofer o email y clave de la oficina
│   ├── /app/campo/            la app del chofer (offline-first)
│   ├── /app/supervisor/       el panel de oficina (coordinación y administración)
│   └── /app/cliente/          el portal del cliente
└── /api/v1/          la API (PHP 8.1+, sin framework ni Composer) → MariaDB/MySQL

fuera de public_html:
camca_priv/           config.php, claves, evidencias, documentos, logs, estado, backups
```

- **Sin dependencias en tiempo de ejecución.** Ni framework de JS ni de PHP,
  ni CDN: el hosting es compartido (Hostinger), sin Composer, y la app de campo
  tiene que abrir sin señal. Las librerías que hacían falta (PDF, QR) están
  escritas o vendorizadas en `api-src/lib/`.
- **Todo lo que la aplicación escribe y todo secreto vive en `camca_priv/`**,
  fuera de `public_html`: un deploy sincroniza `public_html` y borra lo que no
  viaja en `dist/`.
- **El build** (`npm run build`) corre `scripts/guard.mjs` (reglas duras),
  Astro, y `scripts/postbuild.mjs`, que copia `api-src/` a `dist/api/`, las
  migraciones con su manifiesto de hashes, escribe la versión, arma el
  precache del service worker, le escribe la huella del shell y calcula la
  CSP de cada página por hashes.

## 2. La app de campo (offline-first)

El chofer trabaja arriba del cerro sin señal. Todo lo que hace se escribe
primero en IndexedDB (`public/app/js/db.js`, `cola.js`) como **eventos** con
UUID, y se sube por lotes cuando hay red (`sync.js`, `POST /sync/lote`); las
fotos y la firma, por trozos (`/sync/adjunto`). El servidor es idempotente por
UUID y por clave de negocio: un lote repetido no duplica nada.

Reglas que no se negocian (R1–R8 del plan, controladas por `guard.mjs` y por
`npm run prueba:ui`): la cola nunca se borra con trabajo sin subir; se entra
con PIN aun sin señal (verificador local); nada depende de APIs que Safari no
tiene; el vencimiento de la sesión nunca bloquea la captura; el mapa por
defecto es la lista.

**Cómo llega una versión nueva.** El service worker (`public/app/sw.js`) lleva
escrita la huella del contenido del shell (la pone `postbuild.mjs`): cuando
cambia cualquier archivo de la app, cambia el service worker, el navegador lo
nota y precarga el shell nuevo en una cache con ese nombre. Cuándo se activa
depende de la pantalla: en el campo, recién cuando la app se cierra y se vuelve
a abrir (nunca a mitad de jornada); en la oficina, sola si la pantalla recién
se abrió, o con un aviso si alguien ya estaba trabajando. Un cambio que sólo
toca la API no cambia la huella y no le hace bajar nada a ningún teléfono. Lo
prueba `npm run prueba:actualizacion`.

## 3. La API

`api-src/index.php` es el front controller: resuelve la versión, arma la
sesión y despacha con `lib/Router.php` contra la tabla de `rutas.php`. **Los
permisos se aplican en el router, no en el handler** (`lib/Policy.php`): cada
ruta declara sus roles y su límite de tasa, y un handler no se puede olvidar
de chequearlos. Admin puede lo de supervisor; un cliente recibe 404 en todo lo
que no es suyo (nunca 403, que confirmaría que existe).

- **Sesión:** token opaco en `Authorization: Bearer` (app) o cookie con CSRF
  (`lib/Csrf.php` exige `Sec-Fetch-Site` y el token).
- **Errores:** los esperables son excepciones tipadas (`lib/Errores.php`) que
  salen como JSON con código propio (`TRANSICION_INVALIDA`, `MANIFIESTO_DUPLICADO`…);
  cualquier otra cosa es un 500 con id de pedido, y se anota en el log.
- **Transacciones:** `Db::txReintentable` reintenta víctimas de deadlock. Los
  bloqueos se toman en orden fijo; los `FOR UPDATE` sobre claves que no existen
  se evitan (bloquean huecos del índice: fue un deadlock real, ver el plan).
- **Numeración formal sin huecos** (`lib/Numerador.php`): R23, R28, remitos,
  propuestas de facturación, notas de crédito y débito, no conformidades. Se
  consume dentro de la misma transacción que emite; `verificar_numeracion.php`
  audita huecos y repetidos.

## 4. Evidencia, certificación y auditoría

- **El registro emitido es una foto, no una consulta** (S4bis): R28 y remito
  guardan sus valores congelados; corregir después no cambia un papel firmado.
- **Cadena de hashes** (`lib/Hash.php`): cada remito y cada eslabón de
  auditoría encadena el hash del anterior. **Firma Ed25519** de los remitos con
  la clave de `camca_priv/` (`lib/Firma.php`, S10). El verificador sólo confía
  en claves de la configuración, nunca en la base.
- **Ancla diaria** (`cli/anclar.php`): la cabeza de las dos cadenas sale
  firmada por mail y dentro del backup cifrado, fuera del proveedor. Es la
  única defensa contra quien robe la clave de firma y reescriba la historia
  (la prueba lo demuestra).
- **Backup** (`cli/backup.php`): cifrado con la clave pública; la privada
  nunca está en el servidor (S8).

## 5. Módulos por objetivo

| Objetivo | Backend (`api-src/lib/`) | Pantalla (`public/app/js/`) |
|---|---|---|
| 1 · Trazabilidad | `Trabajo`, `Numerador`, `Formulario`, `Conciliador`, `Desvios`, `Documento`, `Pdf` | `campo.js`, `supervisor.js` (Cierre, Documentos, Desvíos) |
| 2 · Remito y certificación | `Remito`, `Certificacion`, `Firma`, `Qr`, `Ancla`, `Auditoria`, `Dump` | `supervisor.js` (Documentos, Auditoría), `verificar/verificar.js` |
| 3 · Facturación | `Cliente`, `Tarifa`, `Facturacion`, `Exportacion` | `supervisor.js` (Clientes, Tarifas, Facturación) |
| 4 · Logística y tableros | `Recursos`, `Asignacion`, `WialonClient`, `Flota`, `Teselas`, `Indicadores` | `supervisor.js` (Recursos, Planificación, Indicadores), `flota.js` con `mapa_calles.js` y `teselas.js` (Flota), `cliente.js` |
| 5 · SGA e IA | `SgaDocumento`, `Ambiental`, `NoConformidad`, `Ocr` | `sga.js` (Gestión ambiental), `ocr.js` (Remitos en papel) |
| Fase 5 · Los Azules | `Jornada`, `Turno`, `Servicio`, `Odometro`, `Combustible`, `InformeTurno`, `CertificacionMensual`, `PanelCampana`, `ImportarJuli` | `turno.js` y `unidades.js` (teléfono), `campanas.js` (Campañas), `cliente.js` |
| Fase 6 · Certificación de Juli (en curso) | `Cobro`, `Contrato`, `ImportarCertificacion`, `Parque` | `supervisor.js` (Clientes: contrato y cobro), `campanas.js` (Parque de baños) |

### Fase 5: Los Azules en la plataforma

La app que Juli armó aparte para Los Azules (Cloudflare Worker + Supabase)
pasó a la plataforma. Lo que cambia respecto del modelo de los objetivos 1 a 5:

- **Varias jornadas por día** (0032, 0033). Una ruta deja de ser única por día
  de la semana y una **campaña** genera la jornada de cada uno de sus días,
  sin ruta. `GET /dia` devuelve las jornadas del chofer (la suya, la de su
  cuadrilla o una sin asignar) y la app elige por id, no por fecha.
- **Turnos** (0034, 0039). Sólo en jornadas de campaña: mañana, tarde, noche,
  únicos por jornada. Un turno importado de la app de Juli lleva
  `origen = 'juli'`: su fin es el del último punto.
- **Servicio por unidad** (0035). En los clientes con `registro_por_unidad`,
  cada baño es una fila de `servicio_unidad` con el número que escribió el
  chofer y el equipo que se reconoció (o `fuera_inventario`, para que la
  oficina lo concilie), y cada desagote, con sus litros. Las fotos se atan al
  servicio (`evidencia.servicio_uuid` y `categoria`) y salen del teléfono
  en JPEG para que el PDF las inserte sin GD.
- **Odómetro y combustible** (0036, 0037), por camioneta y día. El odómetro
  declarado escribe `jornada.km_odo` con fuente `declarado` y se compara con
  el GPS con `Odometro::difiere` (el desvío y el panel usan la misma regla).
- **Eventos de sincronización con muchos por parada.** La clave de negocio de
  un evento es (jornada, parada, tipo, ronda): los que son varios por parada
  (un baño, una lectura, una carga) viajan con `parada_orden` NULL y llevan la
  parada en `datos`. Un rechazo de negocio (`ErrorConflicto`) vuelve con
  motivo y código y el teléfono reintenta. La cola sale en el orden en que se
  cargó (`seq`), no por uuid.
- **Documentos.** `Pdf.php` inserta JPEG (`fotos`), arma tablas de varias
  columnas, párrafos y el bloque de firmas. El **informe del turno** se arma
  en el servidor y se comparte por un enlace firmado con HMAC que vence
  (`/informe-turno/{uuid}?vence=&firma=`, 410 vencido). La **certificación
  mensual** (0038, serie `CERT`) se congela como el remito: `datos_json` con
  su huella, una viva por cliente y mes.
- **Importación** (`cli/importar_juli.php`): idempotente por uuid derivado del
  id de la fila de Juli; sólo baja fotos del mismo servidor que el Supabase.

### Fase 6: la certificación de Juli en la plataforma (en curso)

La segunda app de Juli (certificación mensual con abono, en Supabase) se suma
por pasos (`docs/PLAN-MAESTRO.md` §5 ter). Lo que ya está:

- **Lo congelado tiene candado** (FC.2). `tools/prueba_congelados.php` guarda
  las huellas de una CERT-A y de una propuesta aprobada hechas con el código
  anterior a la fase. Una certificación alterada en la base no se dibuja
  (409) y emitir confirma la huella de la vista previa.
- **Tardío** (0041). Lo que el teléfono manda para una parada que la oficina
  ya verificó queda con `servicio_unidad.estado = 'tardio'`: no cuenta, porque
  todo filtra `vigente`, hasta que la oficina lo resuelva (FC.10).
- **Contrato y modo de cobro** (0042). `contrato` es uno por cliente y por
  día, en pesos o en dólares. `cliente_cobro` guarda el modo por mes en forma
  canónica, sólo los meses en que cambia. `Facturacion::pendientes`,
  `porFacturar` e `Indicadores` dejan afuera los meses que no son por visita,
  y `Facturacion::verificar` lo controla sobre toda la base (`COBRO_CRUZADO`).
  **El lock del cobro** es la fila del cliente (`Cobro::bloquear`, un `SELECT
  … FOR UPDATE` dentro de la transacción). Lo toman cambiar el modo, «baño
  por baño», el contrato y armar una propuesta, siempre antes que las
  tarifas y las filas.
- **Leer la app de certificación** (`cli/importar_certificacion.php
  --leer`): sólo lectura. Inicia sesión con un usuario de la app, porque sus
  tablas son sólo para usuarios con sesión, o lee los CSV exportados.
- **Parque de baños** (0043, `Parque.php`). Se guardan movimientos (entrega
  y retiro, con día y cantidad), no renglones: `total(d) = entregas con fecha
  <= d − retiros con fecha < d`, y la regla es que al cierre de cada día
  entregas `<= d` menos retiros `<= d` no baja de 0 (`Parque::faltante`). Tres
  capas: cuentas puras sin base (`tramos`, `porDia`, `recortar`, `ventana`,
  `efectiva`; las reusan FC.7, FC.11, FC.12 y FC.15), lecturas (`banoDias`
  en forma canónica, `estado` para la tarjeta de Campañas, `alCierre`) y una
  sola escritura (`escribir`: alta, anulación o las dos, que es corregir).
  **La forma de la escritura**: el cliente del punto se busca antes de abrir
  la transacción; adentro, `Cobro::bloquear` y el `FOR UPDATE` del punto
  van primero y recién después se leen los movimientos. Si una fusión movió
  el punto mientras se esperaba, se vuelve a empezar con el cliente nuevo.
  `uuid` es la clave de idempotencia (mismo envío → `cambio=false`; otros
  datos → `UUID_REUSADO`) y se mira antes que la regla. Todo lo que usa «hoy»
  lo recibe por parámetro. `Parque::verificar` revisa la base entera.
  `Sitio::cambiarEstado` no da de baja un punto con baños desde mañana.
- **La conexión de la consola** aguanta 10 minutos quieta (`wait_timeout`):
  el MySQL de Hostinger corta a los 20 segundos. `Db::txReintentable`
  reintenta también el error 1020 de MariaDB (`innodb_snapshot_isolation`).

## 6. Datos

MariaDB 10.6+ o MySQL 8, `utf8mb4`, InnoDB, **todo en UTC** (se muestra en
hora de Argentina). Las migraciones de `db/migraciones/` son **sólo aditivas**
(nunca se borra ni renombra una columna en producción) y terminan en `-- FIN`
para detectar un archivo truncado. Las aplica el cron `migrar.php`, que
verifica el sha256 de cada una contra el manifiesto del build. Las reglas que
importan están también en la base (claves únicas «que se apagan», `CHECK`),
no sólo en el código: las pruebas intentan romperlas por SQL directo.

## 7. Seguridad

- CSP por página con hashes de script, sin `unsafe-inline` en `script-src`
  (`postbuild.mjs`); `/app/` y `/api/` con `.htaccess` propios
  (`frame-ancestors 'none'`, `X-Frame-Options: DENY`). Las cabeceras del sitio
  institucional van en el `.htaccess` raíz, que se pega a mano
  (`docs/deploy/htaccess-raiz-camca.txt`).
- Secretos sólo en `camca_priv/config.php`: base, pepper del PIN, token de
  Wialon, SMTP, clave de firma, clave de la API de Claude. La prueba de flota
  y la de OCR buscan el token y la clave en `dist/`, en las respuestas, en los
  logs y en la auditoría.
- Límites de tasa por identidad (R4); la IP es sólo un tope alto, porque con
  CGNAT una cuadrilla entera comparte IP.
- El navegador no habla con terceros: ni con Wialon (lo consulta el cron y la
  pantalla lee de la base) ni con el proveedor del mapa de calles (las teselas
  se las pide el servidor, a demanda, y las guarda en `camca_priv/teselas`;
  supuesto S7). `connect-src` e `img-src` siguen en `'self'`.
- Los logs redactan campos sensibles (`lib/Log.php`).

## 8. Pruebas

Cada paso del plan tiene su verificación ejecutable (lista completa en la
referencia generada). Las de backend levantan una base propia y el servidor
PHP de verdad, y prueban por HTTP; las de interfaz usan Chromium real con
Playwright. La **aceptación integral** las corre todas en orden:

```bash
npm run build
CAMCA_PRIV=/ruta/a/camca_priv node tools/aceptacion_integral.mjs
```

`CAMCA_PRIV` apunta a una carpeta con un `config.php` que sólo necesita el
acceso a una MariaDB de prueba (cada prueba crea y borra su propia base).

## 9. Puesta en producción

Procedimiento completo en [`docs/deploy/RUNBOOK.md`](deploy/RUNBOOK.md) y
[`docs/deploy/PRODUCCION.md`](deploy/PRODUCCION.md). En resumen: base MySQL y
`camca_priv/config.php` (una sola vez, desde hPanel), `dist/` publicado en
`public_html`, crons de §2.6 del runbook, y el primer administrador con
`cli/crear_admin.php`.
