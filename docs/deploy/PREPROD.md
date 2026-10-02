# Preprod

Un segundo sitio, **`https://preprod.camcasoluciones.com.ar`**, con la misma
plataforma que producción pero con su propia base, su propio `camca_priv` y
datos de prueba. Sirve para dos cosas: recorrer el programa entero sin tocar
nada real, y probar un build antes de publicarlo.

Reemplaza a la sección «Staging en subdominio» de [`STAGING.md`](STAGING.md).
Producción se sigue desplegando como dice [`PRODUCCION.md`](PRODUCCION.md):
nada de lo que hay acá la toca.

## Lo que se decidió, y por qué

| Decisión | Motivo |
|---|---|
| Sitio web aparte, con carpeta propia: `~/domains/preprod.camcasoluciones.com.ar/public_html` (punto 1) | `Config::candidatos()` sube 7 niveles desde `api/lib` buscando `camca_priv`. Con el subdominio **dentro** del `public_html` de producción, el preprod encontraría el `camca_priv` de producción y trabajaría sobre la base real. Con carpeta propia, el único que encuentra es el suyo |
| Base y usuario de MySQL propios | Una migración a medias en preprod dejaría a producción con el esquema roto |
| Sin contraseña de directorio; sólo `noindex` | La app de campo se prueba instalada en un teléfono y sin señal, y ahí el login del navegador estorba. Lo compensa que **ningún usuario sembrado tiene una contraseña conocida**: el sembrador las genera al azar (la de la suite de pruebas está en el repositorio, que es público) |
| Los mails no salen (`mail.modo = archivo`) | El instalador no escribe esa clave. Sin ella, el formulario de contacto del preprod le escribe a la casilla real |
| Serie `P` y leyenda en los remitos | Un remito de preprod no se confunde con uno real ni por el número ni en el papel. Las propuestas de facturación y las notas llevan serie `A` fija: esas se distinguen sólo por la leyenda |
| Wialon directo (`hst-api.wialon.us`), sin el proxy de Cloudflare | El proxy existía por el CORS de los prototipos, que hablaban desde el navegador. Desde PHP no hace falta y el token no pasa por una cuenta ajena |
| No se usa `tools/publicar.mjs` | Publica en la rama `deploy`, que es producción |

## 1. Una sola vez, en hPanel

El preprod se agrega como **sitio web aparte**. hPanel tiene dos caminos para
crear `preprod.camcasoluciones.com.ar` y sólo uno sirve:

| Camino en hPanel | Carpeta que crea | |
|---|---|---|
| **Sitios web → Añadir sitio web**, con `preprod.camcasoluciones.com.ar` como dominio | `~/domains/preprod.camcasoluciones.com.ar/public_html` | **Éste** |
| Panel del sitio principal → **Dominios → Subdominios** | `~/domains/camcasoluciones.com.ar/public_html/preprod` | No: queda **dentro** del sitio real. Desde ahí el preprod encuentra el `camca_priv` de producción y, además, queda publicado en `camcasoluciones.com.ar/preprod/` |

Los otros subdominios que ya tiene la cuenta están hechos por el primer camino:
cada uno con su carpeta en `~/domains/`. `desplegar_preprod.mjs` le pregunta al
servidor antes de subir nada y dice cuál de los dos casos encontró.

1. **Sitios web → Añadir sitio web**. Tipo de sitio: PHP/HTML vacío (ni
   WordPress ni el creador de sitios). Dominio: «usar un dominio existente» y
   escribir `preprod.camcasoluciones.com.ar`. Si ofrece subir archivos, se
   saltea. El DNS del dominio ya está en Hostinger (`*.dns-parking.com`): el
   nombre se crea solo y no hay que tocar nada fuera de hPanel.
2. **SSL**: hPanel emite el certificado del sitio nuevo sin que se lo pidan,
   pero puede tardar de unos minutos a una hora. El instalador rechaza
   `http://`.
3. **Configuración PHP** del sitio nuevo (Panel → Avanzado → Configuración
   PHP): versión 8.3 y, en la pestaña de extensiones, tildar **`sodium`** y
   guardar. Sin `sodium` el preprod funciona pero no certifica remitos, y sin
   certificación no hay facturación (`Facturacion::pendientes()` sólo toma
   remitos certificados): esas dos pantallas quedan vacías. En esta cuenta las
   extensiones se guardan en un archivo por versión de PHP
   (`/opt/alt/php83/link/conf/alt_php.ini`) que comparten todos los sitios que
   usan 8.3, así que queda activa también en producción, que la necesita igual
   (H19). Se comprueba sin entrar al panel:
   `ssh camca '/opt/alt/php83/usr/bin/php -m | grep -i sodium'`.
4. **Bases de datos → Administración**, en el panel del sitio nuevo: una base
   y un usuario nuevos, con un nombre que diga `preprod`. No reusar los de
   producción. hPanel les antepone el prefijo de la cuenta (`u…_`): al
   instalador van los nombres completos.

## 2. Desplegar

```bash
CAMCA_SSH=camca node tools/desplegar_preprod.mjs
```

`camca` es el host de `~/.ssh/config`. El script hace el build, empaqueta
`dist/`, lo sube y lo extrae en el docroot del subdominio. Se niega si:

- hay cambios sin commitear (lo desplegado tiene que ser un commit);
- el destino no es `domains/preprod.<dominio>`;
- alguna migración de `dist/` tiene fin de línea CRLF (ver más abajo);
- el sitio del preprod no existe en el servidor, o se creó con «Dominios →
  Subdominios» y quedó dentro del sitio principal (lo pregunta antes del
  build, sin escribir nada);
- en el servidor hay un `camca_priv` en algún nivel donde el preprod lo
  encontraría antes que el suyo.

En el servidor, después de extraer: `robots.txt` pasa a `Disallow: /`, se
borran los sitemaps y el `.htaccess` raíz recibe **una** vez el bloque
`CAMCA PREPROD` con `X-Robots-Tag: noindex, nofollow`. Lo que hPanel haya
escrito en ese `.htaccess` no se toca. Así `dist/` es byte a byte lo que iría a
producción.

Al final corre las comprobaciones por HTTP (también solas, con `--verificar`).
Antes de instalar, lo correcto es `503 CONFIG_AUSENTE`: un `200` querría decir
que el preprod encontró una configuración ajena.

**CRLF.** `postbuild.mjs` calcula el sha256 de cada migración sobre los bytes
del árbol de trabajo. Un clon de Windows con `core.autocrlf=true` deja el árbol
en CRLF y `MANIFEST.json` sale con otros hashes: una base instalada así rechaza
el siguiente build hecho en LF con «cambió DESPUÉS de aplicarse». Por eso el
repositorio fija LF en `.gitattributes`. Se comprueba con:

```bash
git show origin/deploy:api/migraciones/MANIFEST.json | diff - dist/api/migraciones/MANIFEST.json
```

Sólo pueden aparecer migraciones nuevas, nunca una existente con otro hash.

## 3. Instalar

Abrir `https://preprod.camcasoluciones.com.ar/app/instalar/` y completar el
**mismo token de instalación** que producción (el hash está versionado en
`api-src/instalar.sha256`, así que el token es uno solo), los datos de la base
del preprod y un administrador con una contraseña **distinta** de la de
producción. Los crons que muestra la pantalla al terminar no se cargan: los del
preprod son los del punto 7.

Entre el deploy y la instalación, el instalador queda abierto para quien tenga
el token: conviene instalar enseguida.

## 4. Configuración posterior

`tools/preprod_admin.php` viaja con cada deploy a `~/camca-preprod/`. Sólo
actúa sobre un `camca_priv` de preprod: sobre el de producción se niega, por la
ruta y por el contenido de la configuración.

```bash
ssh camca '/opt/alt/php83/usr/bin/php ~/camca-preprod/preprod_admin.php config-set \
  mail.modo=archivo numeracion.serie=P \
  "remito.leyenda=PREPROD - datos de prueba. Sin validez." \
  "ancla.destinatarios=[\"CASILLA-DE-PRUEBA\"]" \
  wialon.host=https://hst-api.wialon.us'
ssh camca '/opt/alt/php83/usr/bin/php ~/camca-preprod/preprod_admin.php config-ver'
```

`config-ver` no muestra los secretos, sólo si están definidos. Hay que mirar
que todas las `rutas.*` queden bajo
`…/preprod.camcasoluciones.com.ar/camca_priv/` y que `db.nombre` sea la base
del preprod.

El **token de Wialon** no se pasa por la línea de comandos (queda en el
historial): se deja en un archivo y `config-set` lo lee y lo borra.

```bash
ssh camca 'umask 077; cat > ~/camca-preprod/wialon.token'      # pegar el token, Enter, Ctrl+D
ssh camca '/opt/alt/php83/usr/bin/php ~/camca-preprod/preprod_admin.php config-set wialon.token=@$HOME/camca-preprod/wialon.token'
```

## 5. Wialon

El token se emite en la página de acceso de Wialon, con permisos de **sólo
lectura** (`0x300`: seguimiento en línea más lectura de datos) y **sin
vencimiento** (`duration=0`). Sin `duration`, un token dura 30 días.

```
https://hosting.wialon.us/login.html?client_id=CAMCA-Plataforma&access_type=0x300&activation_time=0&duration=0&flags=0x1&redirect_uri=https://hosting.wialon.us/post_token.html
```

Después de entrar, la dirección del navegador trae `access_token=` y los 72
caracteres del token.

Probarlo a mano antes de cargar el cron:

```bash
ssh camca '/opt/alt/php83/usr/bin/php ~/domains/preprod.camcasoluciones.com.ar/public_html/api/cli/gps_poll.php'
```

El código de salida es 0 siempre, a propósito. Lo que pasó está en la salida:

| Salida | Qué significa | Qué hacer |
|---|---|---|
| `Unidad nueva: …` y `Posiciones nuevas: N` | Anduvo | — |
| `Posiciones nuevas: 0` en la segunda corrida | Los camiones no se movieron | Nada |
| `No hay token de Wialon configurado.` | Token vacío. Deja una espera de 15 minutos | Cargar el token y limpiar la espera |
| `Wialon error 8` o `error 7` | Token inválido, vencido o sin permisos. Deja una espera de **6 horas** | Emitir otro token y limpiar la espera |
| `En espera por un error anterior: …` | No se llamó a Wialon | Arreglar la causa y limpiar la espera |
| `Wialon no respondio: …` | Red o tiempo agotado | Reintentar más tarde |

Limpiar la espera y mirar el estado:

```bash
echo "UPDATE gps_estado SET backoff_hasta = NULL, ultimo_error = NULL WHERE id = 1" \
  | ssh camca '/opt/alt/php83/usr/bin/php ~/camca-preprod/preprod_admin.php sql --escribir'
echo "SELECT sid_utc, ultimo_ok_utc, ultimo_error, backoff_hasta FROM gps_estado WHERE id = 1" \
  | ssh camca '/opt/alt/php83/usr/bin/php ~/camca-preprod/preprod_admin.php sql'
echo "SELECT nombre, wialon_id, vehiculo_id FROM gps_unidad ORDER BY nombre" \
  | ssh camca '/opt/alt/php83/usr/bin/php ~/camca-preprod/preprod_admin.php sql'
```

Una unidad se enlaza con su vehículo **una sola vez**, cuando aparece, y por
nombre: el nombre de la unidad en Wialon, sin espacios ni guiones, tiene que
ser la patente del vehículo. Por eso Wialon se prueba **antes** de sembrar: el
sembrador da de alta los vehículos de las unidades que ya llegaron y las
enlaza.

En el panel: **Oficina → Flota**. El rastreo figura en vivo si la última
corrida buena tiene menos de 30 minutos **y** el último intento no falló. Si
no, arriba de la pantalla dice por qué: todavía no hay token, Wialon lo
rechazó (con la hora del próximo intento) o el cron no está corriendo.

**Lo que hay que mirar la primera vez que responda el Wialon de verdad.** Hasta
ahora todo se probó contra simulados, y hay dos cosas que sólo los datos reales
contestan:

- **En qué unidad viene el odómetro.** `gps_poll.php` guarda el contador `cnm`
  como metros. Si Wialon lo manda en kilómetros, los «km por odómetro» de la
  pestaña Flota y del recorrido salen mil veces más chicos. Se ve en el acto
  comparando el odómetro de una unidad con el de su tablero:
  `SELECT unidad_id, MAX(odo_m) FROM gps_posicion GROUP BY unidad_id`.
- **Cada cuánto queda una posición.** El muestreo guarda la última de cada
  unidad cada dos minutos. A 40 km/h son 1,3 km entre un punto y el siguiente:
  el recorrido de un día se ve, pero cortando esquinas. Si hace falta más
  detalle, lo que sigue es traer los mensajes completos del día
  (`WialonClient::mensajes()`, que ya está escrito y todavía no se usa).

## 6. Datos de prueba

`tools/sembrar_preprod.php` puebla una instalación recién hecha con un mes de
historia que toca todos los módulos: jornadas cerradas con paradas hechas y no
hechas, fotos y firmas, conformidades, remitos, clientes con datos fiscales,
tarifas, personal, vehículos, baños, cuadrillas, asignaciones, documentos del
SGA, descargas, no conformidades, remitos en papel y un rastro de GPS simulado.
Con firma disponible suma la certificación y la facturación.

Es **aditivo** (no borra ni crea la base) y se niega a correr si la base o la
dirección pública no son de un entorno de prueba, si ya se sembró o si la
instalación ya tiene trabajo cargado. Lo que hace la oficina (verificar, emitir
remitos, certificar, facturar, y todo lo de recursos y del SGA) lo hace
llamando a las mismas librerías que la API: lo sembrado pasa por las mismas
reglas que lo real. Tarda unos 15 segundos.

```bash
CAMCA_SSH=camca node tools/desplegar_preprod.mjs --sin-build --subir-sembrador   # lo deja en camca_tools/, no lo corre
ssh camca
cd ~/domains/preprod.camcasoluciones.com.ar
mysqldump --single-transaction --default-character-set=utf8mb4 -u USUARIO -p BASE | gzip > ~/camca-preprod/antes-de-sembrar.sql.gz
P=/opt/alt/php83/usr/bin/php
# Con sodium y clave de firma (la genera el instalador): el circuito completo.
$P camca_tools/sembrar_preprod.php --preprod --simular --con-firma        # no escribe: dice si se puede y qué haría
$P camca_tools/sembrar_preprod.php --preprod --mantenimiento --con-firma
# Sin sodium: las mismas dos líneas sin --con-firma, y se siembra hasta el remito.
$P camca_tools/sembrar_preprod.php --preprod --informe            # conteos
rm camca_tools/sembrar_preprod.php
```

Cuando la instalación puede firmar hay que elegir, con `--con-firma` o
`--sin-firma`: un mes con unos remitos certificados y otros no, sin que nadie
lo haya decidido, es peor que cualquiera de las dos. `--con-firma` sólo tiene
sentido si el PHP del **sitio** tiene `sodium` (es cuando el instalador genera
la clave): con la consola firmando y el sitio sin poder verificar, el papel
diría «no verifica». Con `sodium` tildada en hPanel la consola también la
carga, porque comparten el archivo de extensiones, y alcanza con `--con-firma`;
`php -d extension=sodium` sólo hace falta si la consola no la tiene.

Al terminar imprime, **una sola vez**, los usuarios que creó con su contraseña
(al azar, salvo `--clave`) y los códigos para activar teléfonos. Si se corta a
mitad, la fase en curso se deshace sola y se retoma con `--reanudar`. No tiene
«deshacer»: para volver atrás se restaura el volcado, o se reinicia el preprod
(punto 8).

Qué deja, para saber qué mirar:

| Dónde | Qué hay |
|---|---|
| Cierre del día | 24 jornadas cerradas (cuatro semanas, de lunes a sábado), más hoy y mañana planificadas |
| Documentos | La última jornada está como llegó del campo (falta verificar); la anterior, verificada y sin remito; las más viejas, con remito y, con firma, certificadas. Hay remitos anulados y vueltos a emitir, y trabajos sin respaldo que la plataforma no deja verificar |
| Flota | Dos unidades «SIMULADA …» con el rastro de 22 jornadas. Las dos jornadas más viejas no tienen rastro: muestran cómo queda un día sin la flota |
| Desvíos | Paradas no hechas con y sin motivo, cantidades distintas, salidas antes de las 6 (los lunes), paradas fuera de orden (los miércoles), dos jornadas con kilómetros de más y contradicciones entre el teléfono y el camión |
| Clientes | Los tres «Terusi» fusionados en uno; diez clientes con datos fiscales **de prueba** (CUIT con prefijo 55, razón social que lo dice); dos accesos al portal |
| Tarifas y facturación | Lista general y tres contratos. Con firma: propuestas aprobadas, en borrador y una descartada, una nota de crédito y una de débito |
| Recursos y planificación | 8 personas, 3 vehículos, 30 baños (instalados, en mantenimiento, uno de baja), vencimientos al día, por vencer, vencidos y uno que falta, 3 cuadrillas, las asignaciones del mes y una campaña futura |
| Gestión ambiental | Documentos vigentes, obsoletos y en revisión; 2 plantas y las descargas del mes (una anulada, una fuera de plazo, una con volumen bajo); 4 no conformidades en distintos estados; 3 fotos de remitos en papel |

Las paradas de sitios pegados entre sí (los «clusters» del dataset) quedan
siempre como ambiguas y sin evidencia independiente: es lo que hace el
Conciliador con dos sitios que comparten radio, también con datos reales.

**Las unidades reales de Wialon.** El sondeo enlaza una unidad con su vehículo
una sola vez, al verla por primera vez. Si Wialon se conecta después de sembrar,
las unidades quedan sueltas; esto da de alta sus vehículos y las enlaza, y se
puede correr las veces que haga falta:

```bash
$P camca_tools/sembrar_preprod.php --preprod --enlazar-flota
```

## 7. Crons

En hPanel, en el panel del sitio `preprod` → Avanzado → Trabajos cron, de tipo
personalizado. Los horarios van en UTC.

```
45 3 * * *       /opt/alt/php83/usr/bin/php /home/u998159076/domains/preprod.camcasoluciones.com.ar/public_html/api/cli/planificar_dia.php
*/2 * * * *      /opt/alt/php83/usr/bin/php /home/u998159076/domains/preprod.camcasoluciones.com.ar/public_html/api/cli/gps_poll.php
```

`planificar_dia` es la que mantiene vivo el preprod: el sembrador deja
planificados hoy y mañana, y sin esta tarea al tercer día no hay jornadas para
probar la app de campo.

`gps_poll` se puede cargar antes de tener el token: sin token no llama a
Wialon, anota «No hay token de Wialon configurado» y espera 15 minutos. Por eso,
al cargar el token hay que limpiar la espera (punto 5). Va cada 2 minutos,
igual que en producción, y no más espaciado: la sesión de Wialon se reusa
mientras tenga menos de 4 minutos, así que con este intervalo hay un solo login
y con uno de 5 minutos habría un login por corrida.

`migrar.php` no hace falta programarla: `desplegar_preprod.mjs` aplica las
migraciones al final de cada despliegue.

| No se programa | Motivo |
|---|---|
| `reintentar_mail.php` | Con `mail.modo = archivo` el envío nunca falla |
| `anclar.php` | El ancla custodia la historia real: no se anclan datos de prueba |
| `backup.php` | Sin clave pública de backup falla cada noche; con ella mezclaría paquetes de prueba con los reales |
| `verificar_cadena.php` | Se corre a mano cuando se prueba certificación |

No chocan con los de producción: los locks van en el `camca_priv` de cada
instalación y la base es otra. Lo compartido es la cuenta de Wialon.

## 8. Volver a desplegar, reiniciar, pausar, dar de baja

**Otro build.** El mismo comando del punto 2, desde el commit a probar.
Persisten la base, el `camca_priv` y el `.htaccess` raíz. Las migraciones las
aplica el script al final. En `~/camca-preprod/` quedan los tres últimos
paquetes, por si hay que volver a uno anterior.

**Reiniciar** (dejarlo como recién desplegado, para volver a instalar y
sembrar). El usuario de MySQL de Hostinger no puede borrar la base, así que se
borran las tablas:

```bash
ssh camca '/opt/alt/php83/usr/bin/php ~/camca-preprod/preprod_admin.php reset --confirmo=NOMBRE_DE_LA_BASE'
# reinstalar por la web (punto 3) y reponer lo que se había ajustado:
ssh camca '/opt/alt/php83/usr/bin/php ~/camca-preprod/preprod_admin.php config-copiar \
  --desde=$HOME/camca-preprod/config.prev.php wialon mail numeracion remito ancla'
```

Es destructivo y no tiene vuelta atrás. Los teléfonos de prueba tienen que
borrar los datos del sitio, porque cambian la base y el pepper de los PIN.

**Pausar.** Con el centinela la API contesta 503 y los crons no hacen nada (ni
llaman a Wialon). El deploy conserva la pausa.

```bash
ssh camca 'echo "PAUSA preprod" > ~/domains/preprod.camcasoluciones.com.ar/public_html/api/MANTENIMIENTO'
ssh camca 'rm ~/domains/preprod.camcasoluciones.com.ar/public_html/api/MANTENIMIENTO'   # reanudar
```

**Dar de baja.** En hPanel: borrar los crons, el sitio del preprod, la base y su
usuario. Después, `~/camca-preprod/` en el servidor.

## 9. Ensayo en la computadora

Lo mismo, sin servidor: sirve para probar el sembrador y para recorrer el
programa con `sodium` (certificación y facturación incluidas) aunque el hosting
no lo tenga. Hace falta PHP 8.1 o más con `pdo_mysql`, y un MySQL o MariaDB
local.

1. `npm run build`.
2. Crear una base vacía cuyo nombre diga `local` o `preprod` (el sembrador lo
   exige) y una carpeta fuera del repositorio con un `camca_priv/` vacío.
3. Servir `dist/` con el router que arma `tools/ensayo_produccion.mjs`
   (reescribe `/api/` a `api/index.php`):
   `CAMCA_PRIV=<camca_priv> CAMCA_INSTALAR_SHA256=<sha256 de un token inventado> php -S 127.0.0.1:8099 -t dist router.php`
4. Instalar por `http://127.0.0.1:8099/app/instalar/` con ese token. El
   instalador acepta `http://` sólo en `localhost` y `127.0.0.1`.
5. `CAMCA_PRIV=<camca_priv> php tools/sembrar_preprod.php --preprod --con-firma`
6. **La flota en vivo, sin Wialon.** `tools/simulador_wialon.php` contesta como
   Wialon con unidades que se mueven en tiempo real: el camión que hoy tiene
   una ruta sale de la base, se detiene en cada parada y vuelve; los demás
   quedan en la base. No escribe en la base: las posiciones entran por el cron
   de verdad, que es lo que se quiere ver andar.

   ```bash
   CAMCA_PRIV=<camca_priv> php -S 127.0.0.1:8098 tools/simulador_wialon.php    # el Wialon simulado
   php tools/preprod_admin.php --priv=<camca_priv> config-set wialon.host=http://127.0.0.1:8098 wialon.token=SIMULADOR
   CAMCA_PRIV=<camca_priv> php dist/api/cli/gps_poll.php                         # cada 30 segundos
   CAMCA_PRIV=<camca_priv> php tools/simulador_wialon.php --itinerario           # qué va a hacer hoy cada unidad
   ```

   El simulador se niega a correr sobre una instalación que no parezca de
   prueba. **No va al preprod del servidor**: ahí la flota es la real, con su
   token.

## Límites conocidos

- Tres textos de la app nombran el dominio de producción aunque se esté en
  preprod: el aviso de alta de un usuario de oficina (`supervisor.js`), el del
  código para activar un teléfono (`usuarios.js`) y el del portal del cliente
  (`cliente.astro`). Quien pruebe tiene que entrar por la dirección del preprod.
- Las URL canónicas del sitio institucional apuntan a producción. Para un
  espejo es lo correcto.
- La consola del servidor trae PHP 8.2 en `/usr/bin/php`; el 8.3 está en
  `/opt/alt/php83/usr/bin/php`. Los crons que imprime el instalador usan el
  primero.
- El preprod comparte con producción la cuenta de Hostinger (procesos, disco)
  y la cuenta de Wialon.
- El mapa de calles de la pestaña Flota le pide las teselas a OpenStreetMap
  desde el servidor, a demanda, y las guarda en `camca_priv/teselas` (supuesto
  S7). El preprod guarda las suyas aparte de las de producción. Para apagarlo:
  `config-set mapa.teselas_url=` (vacío).
