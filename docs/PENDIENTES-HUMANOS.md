# Pendientes que necesitan una persona

Nada de esto lo puede resolver el código, y **nada de esto detiene el
desarrollo** (protocolo §1.3 de `PLAN-MAESTRO.md`). Está acá para que no se
pierda y para que quede claro quién lo destraba.

Cuando uno se resuelve: se tacha, se anota la fecha y quién lo hizo, y si
cambia algo que se había asumido por defecto, se actualiza `SUPUESTOS.md`.

---

## Bloquean la puesta en producción

| # | Qué | Quién | Por qué no se puede hacer desde acá | Dónde está el procedimiento |
|---|---|---|---|---|
| H1 | **Preflight en hPanel** (21 puntos: versión de PHP, extensiones, `disable_functions`, `open_basedir`, crons, inodos, `.htaccess` de la raíz) | Quien tenga el acceso a hPanel | Necesita entrar al panel de Hostinger | `docs/deploy/RUNBOOK.md` §1 |
| H2 | **Crear la base MySQL** y cargar `camca_priv/config.php` fuera de `public_html` | Ídem | Necesita el panel y credenciales reales | `RUNBOOK.md` §1 y `config.ejemplo.php` |
| H3 | **Casilla del dominio con SPF y DKIM** | Ídem | Sin esto el formulario de contacto queda "arreglado" pero los mails caen en spam | `RUNBOOK.md` §1 |
| H4 | **Token de Wialon de sólo lectura**, emitido y pegado en `camca_priv/config.php` | CAMCA | Es una credencial real; el token da acceso a toda la flota y **nunca** puede ir al repositorio ni al navegador | `RUNBOOK.md` §1.3 |

## Bloquean el cierre de la Fase 0

| # | Qué | Quién | Detalle |
|---|---|---|---|
| H5 | **Aceptación con un chofer y una camioneta**: media ruta del lunes en modo avión, 6 paradas en ≤3 toques cada una, foto y firma en al menos 3 | CAMCA + CIAF | Es el paso 19. Criterio completo en el plan y en `RUNBOOK.md` |
| H6 | **Custodia de la clave privada del backup** | Dirección de CAMCA | La clave se genera con `php tools/generar_claves_backup.php` en la computadora de quien la va a custodiar, **nunca en el servidor**. Recomendación: dos copias en manos distintas más una impresa. Hay que anotar quién tiene cada una y desde cuándo. Un backup cifrado cuya clave nadie sabe dónde está es un archivo de ruido aleatorio con nombre de backup |
| H16 | **Clave de firma de los remitos** | Dirección de CAMCA + CIAF | Se genera con `php -d extension=sodium tools/generar_clave_firma.php` en una computadora de confianza y se sube a `camca_priv/`. A diferencia de la del backup, **tiene que vivir en el servidor** (firma sola). Hay que guardar una copia fuera del servidor y anotar su id: si se pierde, los remitos ya firmados siguen verificando **sólo** si su pública queda listada en `firma.claves_publicas`. Sin esta clave la plataforma no certifica (S10) |

## Bloquean medir el piloto de OCR (F4.4 / F4.5)

| # | Qué | Quién | Detalle |
|---|---|---|---|
| H17 | **Clave de la API de Claude** para el piloto de OCR, con un tope de gasto mensual | CIAF + CAMCA | Se crea en la consola de Anthropic y va en `camca_priv/config.php` (`ocr.anthropic_api_key`), **nunca** en el repositorio. Con la clave: `ANTHROPIC_API_KEY=… php tools/piloto_ocr.php` mide precisión por campo y costo por remito sobre el set etiquetado (menos de 1 USD la corrida) y escribe `docs/piloto-ocr/RESULTADOS.md`. Sin clave, la pantalla de remitos en papel funciona igual con transcripción manual |

## Bloquean el preprod

| # | Qué | Quién | Detalle |
|---|---|---|---|
| ~~H18~~ | ~~**Sitio `preprod` y su base MySQL**~~ | Quien tenga el acceso a hPanel | **Hecho el 01/10/2026.** Agregado como sitio web aparte (Sitios web → Añadir sitio web), con base y usuario propios; **no** por Dominios → Subdominios, que lo deja dentro del `public_html` de producción. Ese mismo día el preprod quedó desplegado (build `71d96c3`), instalado y sembrado. `docs/deploy/PREPROD.md` §1 |
| ~~H19~~ | ~~**Extensión `sodium` en el PHP 8.3 del sitio** (preprod y producción)~~ | Ídem | **Hecho el 01/10/2026**, antes de instalar el preprod, que por eso tiene clave de firma y certifica. Las extensiones se guardan por cuenta y versión de PHP: producción también la carga desde ese día. Lo que le sigue faltando a producción es la **clave** (H16), porque se instaló antes y el instalador no la generó |
| H21 | **Tareas programadas del preprod** | Ídem | Dos, en el panel del sitio `preprod` → Avanzado → Trabajos cron, con el PHP 8.3 de la consola (`PREPROD.md` §7): `planificar_dia.php` una vez por día (sin ella, pasado mañana ya no hay jornadas planificadas para probar la app de campo) y `gps_poll.php` cada 2 minutos (no hace nada hasta que esté el token de H20) |
| H20 | **Token de Wialon vigente** | CAMCA (quien tenga el usuario de Wialon) | El que se probó el 01/10/2026 dio `INVALID_AUTH_TOKEN` en todos los centros de datos: vencido o revocado. Hace falta uno de sólo lectura y sin vencimiento; la dirección para emitirlo está en `PREPROD.md` §5. Completa H4. Un token inválido deja el rastreo en espera 6 horas: no cargarlo sin probarlo |

## Datos que sólo se corrigen en el terreno

| # | Qué | Quién |
|---|---|---|
| H7 | **Las 5 coordenadas sospechosas**: Villa Tacu y Maipú/club Huarpes con 3 decimales (±111 m contra un radio de 50 m); Barrio Aimara y Frente Industrias Melo compartiendo coordenada exacta siendo lugares distintos; Centro Odontológico en dos puntos a 1,8 km | CAMCA, con el GPS en la mano | La app ya las marca como sospechosas y pide marcarlas a mano, así que no rompen nada; simplemente el auto-tildado no las cubre |
| H8 | **Normalización de clientes**: 49 clientes provisorios sin CUIT, y "Terusi" / "Terusi Costanera" / "Terusi UCC" casi seguro son uno | CAMCA | La herramienta de fusión con confirmación humana es F3.1; la decisión de qué se fusiona con qué es de CAMCA |

## Decisiones que cambian el diseño si llegan tarde

| # | Qué | Impacto si se define tarde |
|---|---|---|
| H9 | **Inventario de teléfonos: Android o iPhone** | iOS no tiene Background Sync, Safari borra IndexedDB a los 7 días sin interacción, y la PWA instalada usa un almacenamiento **distinto** del de la pestaña. Mientras tanto se asume S1 (funciona en los dos, sin depender de Background Sync) |
| H10 | **Cuántas unidades reportan GPS** | La red de seguridad ante un teléfono roto sólo cubre a los choferes cuya unidad reporta posición. Mientras tanto se asume S2 (funciona con 0..N unidades y lo muestra) |
| H11 | **Marco legal de la posición del vehículo** | La posición de un camión con un chofer adentro es dato personal (Ley 25.326, AAIP). Es obligación del cliente; no bloquea el desarrollo, pero puede cambiar cuánto tiempo se guardan las posiciones |
| H12 | **Contenido exacto de R23 y R28** | Se propone un esquema a partir del dataset real y **versionado** (S4), para que CAMCA lo valide sin que haya que tocar código |
| H13 | **De dónde salen las teselas del mapa** | Hoy el teléfono no usa teselas (el corredor real son **1.815 teselas ≈ 25 MB**, `node tools/corredor_teselas.mjs`: no se precargan) y el panel de oficina usa las de OpenStreetMap, pedidas a demanda por el servidor y guardadas (S7). Esos servidores son gratuitos y **sin garantía de servicio**. Lo que falta decidir es si alcanza con eso o se contrata un proveedor: es una línea de `camca_priv/config.php` (`mapa.teselas_url`). **No bloquea**: sin teselas, la flota se ve igual sobre fondo liso |
| H14 | **Cabeceras del sitio institucional** | El sitio no tiene dónde poner cabeceras: la CSP viaja en `<meta>`, y el navegador **ignora** `frame-ancestors`, `report-uri` y `sandbox` cuando vienen por meta. Hasta que alguien pegue el bloque de `docs/deploy/htaccess-raiz-camca.txt` (H1), **camcasoluciones.com.ar se puede embeber en un iframe ajeno**. `/app/` y `/api/` sí están protegidos: tienen `.htaccess` propios que sí se despliegan |
| H15 | **Qué clase de remito necesita CAMCA** | La plataforma emite una **constancia de servicio** («no válida como factura», S9). Si para las entregas y retiros de unidades hace falta un remito fiscal de traslado (RG 1415, CAI o ARCA), es un documento aparte que hay que agregar. La constancia de servicio no cambia |
---

## Lo que NO está en el presupuesto

- El **acompañamiento de la primera semana** de operación y la guardia
  posterior. El Presupuesto 2 cubre desarrollo, no operación.
- La **emisión fiscal ante ARCA**. Se entrega la propuesta de facturación
  aprobada y la exportación contable (S6); el webservice WSFE sólo si CAMCA lo
  pide expresamente.

## Decisiones tomadas en la revisión de la Fase 4 (para que CAMCA las confirme)

- **Revocar un teléfono no vence los códigos que el chofer tenga guardados**
  (el sobre de la base, `RUNBOOK.md` §3.1): son la forma de que active otro
  teléfono sin llamar a nadie. Si el teléfono lo robó alguien que también
  tiene acceso al sobre, además de revocarlo hay que **dar de baja y
  reactivar** al chofer, que sí vence todos sus códigos.

## Fase 5 — Los Azules en la plataforma

| # | Qué | Quién | Por qué no se puede hacer desde acá |
|---|---|---|---|
| H22 | Confirmar que el PHP de Hostinger tiene **GD con WebP** (hPanel → Avanzado → Configuración de PHP → Extensiones, o un `phpinfo`) | Walter | Sólo afecta a las fotos de parada viejas (WebP) dentro de un PDF: las fotos de cada baño ya salen en JPEG (S26). Sin GD, esas van como «foto no disponible» |
| H23 | **Acceso de lectura al Supabase de Juli** (la dirección del proyecto y una clave) y, si se quieren pasar los turnos ya cargados (S27), una planilla de lo que la app tiene escrito a mano: chofer ↔ usuario, patente ↔ vehículo y lugar ↔ punto de Los Azules. Con eso se corre `cli/importar_juli.php` (manual de administración), primero con `--simular` | Juli / Walter | Es una credencial de un tercero |
| H24 | Que **Los Azules** apruebe ver las fotos de sus baños en el portal | CAMCA con el cliente | Es una decisión del cliente |
| H25 | ~~Cómo certifica hoy CAMCA con Los Azules~~ — **resuelto el 09/10/2026** con la hoja «CERTIFICACIÓN LOS AZULES» del REG 28: por mes, con firma de las dos partes (S28). Queda saber quién firma del lado del cliente, que va a mano en el papel | Walter | — |
| H26 | **Cargar en la plataforma a Los Azules, sus puntos y sus baños**: el cliente con «Baño por baño» y los nueve puntos del REG 28 con su coordenada (**Clientes → Nuevo cliente** y su ficha, S36); los baños con el número que tienen pintado (el alta por lote en **Recursos** es de administración; la coordinación los instala en su punto con **Mover**) | Coordinación, desde el panel (los lotes de baños, administración) | Son datos reales de la operación. Sin los baños cargados, cada número entra como «fuera del inventario» y la oficina lo concilia después (S21): no frena el uso, pero suma trabajo |
| H28 | **Mostrarle a Los Azules la primera certificación mensual** (CERT-A) antes de dejar la planilla: que las columnas, el resumen por punto y el bloque de firmas les sirvan como la hoja «CERTIFICACIÓN LOS AZULES» | Walter con el cliente | Es el papel que firma el cliente: lo tiene que aceptar él |
| H27 | **Cortar la app de Juli** cuando termine el piloto (FJ.17): guardar el código del Worker actual, pegar `tools/transicion/worker_corte.js` en su lugar y dejar el Supabase en sólo lectura. Los pasos, con dónde tocar, están en `docs/deploy/TRANSICION-LOS-AZULES.md` §4. **Antes, H29**: si el mismo Worker sirve también la app de certificación de Juli, este corte espera al de esa app (Fase 6, FC.16); si sólo comparten el proyecto de Supabase, el corte sigue y sólo la baja del proyecto espera | Juli (o quien tenga la cuenta de Cloudflare y de Supabase) | Son cuentas de un tercero |

## Fase 6 — La certificación de Juli en la plataforma

Juli tiene una segunda app, la de **certificación de servicios** de Los Azules
(contratos, parque de baños, remitos y certificados OSSE, cierre mensual con
importes), que ya se usa con datos reales. La Fase 6 (`docs/PLAN-MAESTRO.md`
§5 ter) la suma a la plataforma. Nada de esto frena el desarrollo: todo se
prueba con datos inventados y un Supabase simulado.

| # | Qué | Quién | Qué destraba |
|---|---|---|---|
| H29 | **Acceso a la app de certificación para importar**: con la clave pública que trae la página no se lee nada (las tablas y las fotos son sólo para usuarios con sesión). Hace falta **un usuario de la app, idealmente de sólo lectura** (su correo y contraseña, que CIAF usa sin guardarlos), **o** cada tabla exportada a CSV **y** una copia del bucket de fotos «respaldos». Además: ¿dónde está publicada (es una página estática: Netlify, Vercel, Cloudflare Pages, GitHub Pages) y usa el mismo proyecto de Supabase que la app de turnos? ¿Lo publicado es exactamente el código que se subió el 21/10? Con el acceso, CIAF corre primero la lectura (`importar_certificacion.php --leer`, manual de administración): no escribe nada y confirma que se leen las tablas y las fotos | Juli / Walter | La importación real (FC.15) y el corte (FC.16). Usar la credencial es un punto en que se frena y se pregunta |
| H30 | Con Los Azules y administración: **el precio real del abono** por baño y por mes (en la app está en 0, «pendiente»); **si se factura en dólares o en pesos** (y con qué tipo de cambio); si el abono se prorratea por día o va el mes completo; si cuentan el día de entrega y el de retiro; si un baño desactivado en el lugar se cobra; **qué es el predio** del desagote (la zona donde está la cámara, y qué puntos caen en cada uno, o el lugar adonde se lleva lo recolectado); y si una cámara que necesita dos viajes son uno o dos desagotes | Walter con el cliente y administración | Las tarifas reales y la moneda; confirma S39 a S42 |
| H31 | Que Los Azules confirme que sigue con **el formato de certificado que ya recibe** (con importes, control financiero y anexo de fotos), si **el primer certificado de la plataforma sigue la numeración** del contrato, si exige el anexo en el mismo PDF, si acepta el remito digital en lugar de la foto del remito de papel, y cómo figura (razón social, CUIT, proyecto, N.º de OC); quién firma y cómo devuelve la copia (amplía H28) | Walter con el cliente | Activar el abono en producción |
| H32 | **El parque real por punto**, si no sale entero de la importación, conciliado con la tabla «Parque actual» de la app | Coordinación | La primera certificación con importes |
| H33 | Confirmar el **mes de corte** (por defecto, el primero sin certificado en la app de Juli) y desde qué mes el teléfono atiende a Los Azules (esos meses quedan «externos»: los factura la app de Juli). Hasta el sólo lectura, no emitir en la app ningún mes desde el de corte | Walter y administración | El modo de cobro de Los Azules y el corte |
| H34 | Crear en **Usuarios** las cuentas de quienes usan hoy la app de certificación | Administración | El uso real |
| H35 | Dejar la app de certificación en **sólo lectura al cerrar el mes anterior al corte**, y darla de baja sólo cuando CIAF confirme los conteos y cero fotos pendientes, con el archivo ya respaldado y los PDF de sus cierres bajados | Juli (o quien tenga las cuentas), con CIAF | Cerrar la transición |
| H36 | Mirar las **primeras corridas del backup** con `documentos/` | CIAF | Nada del desarrollo |
| H37 | Decidir si la oficina **deja de cargar servicios** en la app de Juli después del corte y si el **talonario de remitos de papel** sigue | Walter | La guía de corte y los manuales |
| H38 | **Urgente, aunque no dependa de la Fase 6:** en el Supabase de la app de certificación, cualquier usuario con sesión puede leer, cambiar y borrar todos los datos y fotos. Revisar que el **registro público esté desactivado** (Authentication → Providers → Email → desactivar «Allow new users to sign up», como recomienda el README de la app) y que sólo existan los usuarios que corresponden. **03/12/2026:** el registro público ya está desactivado (`/auth/v1/settings` da `disable_signup: true`); falta revisar los usuarios | Juli (o quien tenga la cuenta de Supabase) | La seguridad de los datos de Los Azules mientras la app siga en uso |
