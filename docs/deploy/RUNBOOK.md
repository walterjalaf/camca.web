# Runbook — Plataforma CAMCA, Fase 0

Manual operativo del backend y la app de campo. Todo lo de acá se corre una sola
vez para poner en marcha, o cuando algo se rompe.

> **Regla que ordena todo lo demás:** el deploy sube `dist/` por FTP con
> **sincronización**, es decir **borra en destino lo que no viaja en `dist/`**.
> Por eso todo lo que la aplicación escribe en runtime y todo secreto vive
> **fuera de `public_html`**, en `camca_priv/`. Si algo que la app necesita
> escribir termina bajo `public_html`, el próximo deploy se lo lleva.

---

## 1. Preflight — antes de escribir una línea

Nada de esto está verificado todavía. Cada renglón tiene que quedar con un
**valor concreto**; ninguno puede decir "típicamente".

### 1.1 En hPanel

| Qué | Dónde | Por qué importa |
|---|---|---|
| PHP habilitado y versión | Sitio web → Configuración PHP | Todo el backend. Se necesita 8.1+ |
| Extensiones: `pdo_mysql`, `curl`, `openssl`, `mbstring`, `fileinfo`, `zlib`, **`sodium`** | igual | `curl` es Wialon; `openssl` es el backup cifrado; **`sodium` es la firma Ed25519 de los remitos (F2.3)**: sin ella el sistema funciona, pero no certifica (S10) |
| `disable_functions` | probe (abajo) | Si `shell_exec` está deshabilitado, no hay `mysqldump`: el backup va en PHP puro |
| `open_basedir` | probe | Si PHP está encerrado en `public_html`, **no se puede usar `camca_priv/`** y hay que activar el plan B |
| MySQL creado + usuario | Bases de datos → MySQL | La base de la plataforma |
| Versión del motor | phpMyAdmin → `SELECT VERSION()` | MariaDB y MySQL difieren en `IF NOT EXISTS` sobre columnas |
| Cron: intervalo mínimo y cuántos | Avanzado → Trabajos cron | Se necesitan 4. Si el mínimo es 15 min, cambia la latencia de las migraciones |
| IPs del CDN delante del sitio (hcdn) | probe: `$_SERVER['REMOTE_ADDR']` contra la IP del visitante | Van en `red.proxies` de config.php. Sin ellas, detrás del CDN todos los visitantes comparten una IP para los límites por IP; con ellas mal puestas, cualquiera esquiva esos límites |
| Zona horaria del cron | prueba (abajo) | 02:30 ART = 05:30 UTC. Mal programado, el backup corre antes de que exista la evidencia del día |
| Inodos y disco | panel de uso | ~38.000 archivos/año sólo de evidencias con 6 choferes |
| SSH disponible | Avanzado → Terminal SSH | Con SSH las migraciones pueden ser síncronas; sin SSH quedan a cargo del cron |
| Subdominio de staging | Subdominios | Si no se puede, se trabaja con `npm run preview` local + la ventana de deploy |

### 1.2 El probe

Subir **temporalmente** a `public_html/` un archivo con nombre aleatorio (no
`info.php`, que los bots buscan) y borrarlo apenas se lea:

```php
<?php // _probe_<algo-random>.php  — BORRAR DESPUES DE LEER
header('Content-Type: text/plain');
echo 'PHP: ' . PHP_VERSION . "\n";
echo 'SAPI: ' . PHP_SAPI . "\n";
foreach (['pdo_mysql','curl','openssl','mbstring','fileinfo','zlib','gd','sodium'] as $e) {
    echo "ext $e: " . (extension_loaded($e) ? 'si' : 'NO') . "\n";
}
echo 'disable_functions: ' . (ini_get('disable_functions') ?: '(ninguna)') . "\n";
echo 'open_basedir: ' . (ini_get('open_basedir') ?: '(sin restriccion)') . "\n";
echo 'max_execution_time: ' . ini_get('max_execution_time') . "\n";
echo 'memory_limit: ' . ini_get('memory_limit') . "\n";
echo 'post_max_size: ' . ini_get('post_max_size') . "\n";
echo 'upload_max_filesize: ' . ini_get('upload_max_filesize') . "\n";
echo 'argon2id: ' . (defined('PASSWORD_ARGON2ID') ? 'si' : 'NO (se usa bcrypt)') . "\n";
// Lo mas importante: se puede escribir FUERA de public_html?
$priv = dirname($_SERVER['DOCUMENT_ROOT']) . '/camca_priv';
echo "ruta camca_priv: $priv\n";
echo 'escritura fuera de public_html: ' . (@file_put_contents($priv . '/.probe', 'x') !== false ? 'SI' : 'NO -> activar plan B') . "\n";
@unlink($priv . '/.probe');
unlink(__FILE__);   // se autodestruye
```

**Si `open_basedir` encierra a PHP en `public_html`:** plan B — `camca_priv/`
pasa a `public_html/_priv/` con un `.htaccess` de `Require all denied`, se
agrega `_priv/**` al `exclude` del workflow **y se deja asentado por escrito**
que un error del pipeline puede exponerlo. No es equivalente, es un mal menor.

### 1.3 Lo que no depende de nosotros

- **Token de Wialon**: ¿se puede emitir uno de sólo lectura, sin vencimiento?
  **Resuelto:** las unidades que aparecen en la cuenta **son las de CAMCA**,
  listadas bajo el nombre FRAM. No hace falta filtrar por cuenta ni por
  cliente: todo lo que devuelve la API es flota propia. El único filtro que
  queda es el de los gemelos de cámara (`*VIDEO*`), que ya está puesto.
  Lo que sigue importando es **cuántas de esas unidades reportan GPS**: la red
  de seguridad ante un teléfono roto sólo cubre a los choferes cuya unidad
  reporta.
- **¿Las unidades reportan el parámetro `odo`?** Sin odómetro, los km son
  estimados por haversine, que infla ~9 % por ruido. Hay que decirlo así.
- **Inventario de teléfonos**: Android o iPhone. iOS no tiene Background Sync,
  Safari borra IndexedDB a los 7 días sin interacción, y la PWA instalada usa un
  bucket de almacenamiento **distinto** del de la pestaña. Esto puede convertir
  un detalle en un rediseño.
- **Casilla del dominio con SPF y DKIM**, probada contra Gmail. Sin esto el
  formulario queda arreglado pero el aviso cae en spam.
- **Quién custodia la clave privada del backup.** Dos copias en manos distintas
  y una impresa. Un backup cifrado sin clave es ruido aleatorio.
- **Dominio canónico**: `camcasoluciones.com.ar`. Si un chofer entra por `www`,
  instala la PWA en **otro origen** y su cola queda en otra IndexedDB.
- **Razón social**: CAMCA y FRAM SRL son la misma empresa, y las unidades
  figuran en Wialon bajo el nombre FRAM. La **interfaz usa marca CAMCA**; los
  datos conservan los nombres reales tal como vienen (la base operativa sigue
  figurando como "Base Operativa FRAM SRL", porque eso es lo que es). Lo único
  que queda por confirmar es qué razón social va impresa en un remito, y eso
  recién hace falta en Fase 1, cuando exista el remito.

---

## 2. Puesta en marcha

### 2.1 Base de datos

hPanel → Bases de datos MySQL → crear base y usuario. Anotar los cuatro valores.

### 2.2 `camca_priv/` fuera de `public_html`

Por FTP, al mismo nivel que `public_html`:

```
/home/uXXXXXXXX/
├── public_html/        <- lo que sube el deploy
└── camca_priv/         <- NUNCA lo toca el deploy
    ├── config.php      <- copiar de docs/deploy/config.ejemplo.php
    ├── evidencias/
    ├── logs/
    ├── estado/
    └── backups/
```

Copiar `docs/deploy/config.ejemplo.php` a `camca_priv/config.php` y completarlo.
Generar los secretos con:

```bash
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"   # pepper_pin
```

### 2.3 Cabeceras de seguridad en el `.htaccess` raíz

**Se pegan a mano.** Ver `docs/deploy/htaccess-raiz-camca.txt`, que explica por
qué no se despliegan y qué verificar después. Resumen: hPanel escribe en ese
archivo el selector de versión de PHP; pisarlo puede hacer que el servidor
devuelva **el código PHP en texto plano**, con las credenciales adentro.

`scripts/guard.mjs` rompe el build si aparece `public/.htaccess`.

### 2.4 Primer deploy

Push a `main`. El workflow build-ea, verifica que `dist/api` viaje completo,
sube el centinela, sincroniza y confirma contra `/api/v1/health`.

### 2.5 Migraciones

Las aplica el cron, no el pipeline: en Hostinger shared MySQL escucha en
`localhost` y la IP del runner de GitHub es efímera.

```
*/5 * * * *  /usr/bin/php /home/uXXXXXXXX/public_html/api/cli/migrar.php
```

La primera corrida crea las 25 tablas y siembra el dataset. Verificar:

```bash
curl -s -H "X-Camca-Health: <health_token>" https://camcasoluciones.com.ar/api/v1/health
```

Tiene que decir `"schema_version": 9` y `"ok": true`.

### 2.6 El resto de los crons

```
*/5  * * * *  php .../api/cli/migrar.php
*/15 * * * *  php .../api/cli/reintentar_mail.php
30   3 * * *  php .../api/cli/planificar_dia.php     # 00:30 ART
*/2  * * * *  php .../api/cli/gps_poll.php
20   5 * * *  php .../api/cli/anclar.php             # 02:20 ART, antes del backup
30   5 * * *  php .../api/cli/backup.php             # 02:30 ART
0    6 * * *  php .../api/cli/verificar_cadena.php   # 03:00 ART, después del backup
```

`verificar_cadena.php` recorre las cadenas de remitos y de auditoría y sale con
código 1 si algo no coincide, diciendo qué remito y qué eslabón. Su latido
aparece en `/api/v1/health`; si deja de latir, el health lo marca.

`anclar.php` toma la cabeza de las dos cadenas, la firma y la manda por mail a
`ancla.destinatarios`; el backup la vuelve a llevar, cifrada, fuera del
proveedor. **Esos mails se guardan**: si algún día alguien reescribe la historia
con la clave de firma robada, es la única prueba. Para verificar una base
restaurada contra un ancla:

```
php api/cli/verificar_cadena.php --ancla=ancla.json          # la del mail, o el ancla.json del backup
php api/cli/verificar_cadena.php --ancla=ancla.json --todas  # contra todas las del backup
```

> Los horarios de cron en hPanel suelen interpretarse en **UTC**. ART es UTC−3:
> 02:30 ART = **05:30 UTC**. Verificarlo con un cron de prueba que escriba
> `date` a un log antes de confiar en el backup.

### 2.7 Primer administrador

```bash
php .../api/cli/crear_admin.php
```

Pide el PIN por stdin. **Nunca** hay un PIN por defecto en un `.sql`
versionado: eso es una credencial publicada.

---

## 3. Operación

### 3.1 Alta de un teléfono

1. Supervisor entra a `/app/` → Dispositivos → genera un código.
2. El código es alfanumérico corto y **dictable por teléfono o VHF**: reponer
   un celular roto no puede depender de que dos personas tengan señal y
   pantalla al mismo tiempo a las 6 de la mañana en Tamberías.
3. El chofer lo tipea en el teléfono nuevo y define su PIN.

**Contingencia sin señal:** dejar cada viernes un sobre cerrado con códigos
pre-emitidos de 30 días en la base. Es un procedimiento humano, no un
mecanismo: si nadie prepara los sobres, el lunes no hay plataforma.

### 3.2 Teléfono perdido o robado

Supervisor → Dispositivos → Revocar. Eso invalida el secreto del dispositivo y
todas sus sesiones. La evidencia que ya había sincronizado no se toca.

### 3.3 Token de Wialon vencido (códigos 7 y 8)

La app de campo **no se entera y no le importa**: corre contra el GPS del propio
teléfono. Lo que se pierde es la segunda fuente de evidencia y los km por
odómetro. Emitir un token nuevo, actualizar `camca_priv/config.php` y correr
`gps_poll.php` a mano para confirmar.

### 3.4 Restaurar un backup

**Este procedimiento está probado de punta a punta.** Un backup que nunca se
restauró no es un backup: es un archivo grande.

```bash
# 1. Bajar el .enc del repositorio privado de backups.
# 2. Descifrar EN LA LAPTOP de quien custodia la clave privada.
#    El servidor NO puede hacer esto: solo tiene la pública.
php tools/descifrar_backup.php camca-AAAA-MM-DD.enc privada.pem paquete.tar
#    Verifica el HMAC antes de escribir nada. Si el archivo fue alterado,
#    sale con código 2 y NO produce salida.

# 3. Abrir y cargar.
tar -xf paquete.tar
gunzip base.sql.gz
mysql --default-character-set=utf8mb4 -u USUARIO -p BASE_NUEVA < base.sql

# 4. Comparar. Tienen que coincidir con producción.
mysql -u USUARIO -p BASE_NUEVA -e "
  SELECT 'sitio', COUNT(*) FROM sitio UNION ALL
  SELECT 'parada_ejecucion', COUNT(*) FROM parada_ejecucion UNION ALL
  SELECT 'evidencia', COUNT(*) FROM evidencia UNION ALL
  SELECT 'auditoria', COUNT(*) FROM auditoria;"

# 5. Las evidencias del paquete van a camca_priv/evidencias/
tar -xf evidencias.tar -C /home/uXXXXXXXX/camca_priv/evidencias/
```

**Generar el par de claves** (una sola vez, en la máquina de quien custodia la
privada, **nunca en el servidor**):

```bash
php tools/generar_claves_backup.php [carpeta]
```

Imprime las instrucciones completas y se niega a pisar un par existente
(perder la privada de un backup ya hecho lo vuelve ilegible para siempre).

#### Quién custodia la clave privada

Si todavía no está decidido, esta es la recomendación. Hacen falta **dos copias
en manos de personas distintas**, para que ni un equipo perdido ni una persona
ausente dejen a CAMCA sin poder restaurar:

| Copia | Quién | Dónde |
|---|---|---|
| 1 | Dirección de CAMCA | Gestor de contraseñas, o pendrive bajo llave en la oficina |
| 2 | Quien lleve sistemas en CAMCA | Otro lugar físico, distinto del anterior |
| 3 | **Impresa en papel** | Caja fuerte o con el contador — son unas 50 líneas |

El papel no es pintoresquismo: sobrevive a un ransomware y a un disco quemado.

CIAF puede tener una copia operativa para poder asistir en una restauración,
pero **no debería ser la única**: el día que CAMCA cambie de proveedor de
software, la capacidad de restaurar sus propios backups se tiene que quedar
con CAMCA.

**Nunca**: por mail, por WhatsApp, en el servidor, ni en el repositorio de
backups. Y anotar en algún lado **quién tiene cada copia y desde cuándo**.

> **Trampa en Windows:** `openssl_pkey_new` falla con
> `configuration file routines::no such file` si no encuentra `openssl.cnf`.
> Se resuelve exportando `OPENSSL_CONF` con la ruta al archivo. En Linux
> viene configurado.

### 3.5 Volver atrás un deploy

Cada deploy guarda `dist/` como artifact por 14 días. Descargar
`dist-<sha anterior>` de la pestaña Actions y subirlo por FTP.

---

## 4. Cuando algo se rompe

| Síntoma | Causa probable | Qué hacer |
|---|---|---|
| Todo `/api/` da 503 | Centinela huérfano | Borrar `public_html/api/MANTENIMIENTO` por FTP |
| `/api/` da 500 y en el log hay `CONFIG_AUSENTE` | `camca_priv/config.php` no se encuentra o no se lee | Verificar ruta y permisos; mirar `open_basedir` |
| `health` dice `MIGRACION_FALLIDA` | Una migración quedó a medias | Ver `camca_priv/MIGRACION_FALLIDA`, arreglar a mano, borrar el archivo y la fila con `terminada_utc IS NULL` |
| El cron de migraciones no avanza | Centinela puesto, o lock tomado | `_cli.php` se saltea la corrida a propósito durante un deploy |
| El sitio sirve **código PHP en texto plano** | Se pisó el `.htaccess` raíz | **Urgente**: restaurar el `.htaccess` desde la copia y **rotar todas las credenciales** de `config.php` |
| Las consultas del formulario no llegan | SMTP o SPF/DKIM | **No se perdieron**: están en `consulta_web`. Mirar `estado` y `ultimo_error` |
| Un chofer no puede entrar sin señal | Verificador local de PIN ausente | Sólo pasa si nunca entró online en ese teléfono. Enrolar en la base antes de salir |

### Trampa conocida: acentos y el cliente `mysql` de Windows

Aplicar un `.sql` a mano con el cliente `mysql` sin
`--default-character-set=utf8mb4` **corrompe los acentos**. Pasó durante las
pruebas: insertó un `Ure?a Construcciones` duplicado junto al correcto. El
runner (PDO con utf8mb4) no tiene el problema.

```bash
mysql --default-character-set=utf8mb4 -u USER -p BASE < archivo.sql
```

---

## 5. Lo que hay que saber antes de prometer nada

- **Si el teléfono se rompe con eventos sin subir, esos eventos se pierden.**
  Está mitigado (sincronización agresiva del carril liviano y el rastro de
  flota del lado servidor), pero el riesgo residual existe y hay que decirlo
  **por escrito antes de la puesta en marcha**, no después del primer teléfono
  perdido.
- **El acompañamiento de la primera semana no está dentro de las 110 horas de
  la Fase 0**, ni la guardia posterior. El presupuesto cubre desarrollo.
- **Marco legal**: la posición de un camión con un chofer adentro es dato
  personal (Ley 25.326). Hace falta inscripción ante la AAIP, política escrita
  y notificación a los choferes. Es obligación del cliente y no bloquea el
  desarrollo, pero puede cambiar la retención.
