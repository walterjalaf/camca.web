# Puesta en producción — camcasoluciones.com.ar

La guía corta para dejar la plataforma andando en Hostinger. El detalle de
cada pieza está en [`RUNBOOK.md`](RUNBOOK.md); acá va el orden.

> **Cómo se despliega.** Los workflows de GitHub Actions no corren en esta
> cuenta, y aunque corrieran Hostinger bloquea sus conexiones entrantes. Por
> eso el servidor **baja** el código, con el mismo esquema que violet-fox:
> `~/deploy-camca.sh` ([`tools/deploy-servidor.sh`](../../tools/deploy-servidor.sh))
> corre por cron cada 5 minutos y, si la rama **`deploy`** cambió, la aplica
> sobre `public_html`. Esa rama lleva sólo el build (`dist/`) en la raíz; la
> arma `node tools/publicar.mjs` desde el commit actual.

---

## Una sola vez

### 1. Poner el servidor a bajar la rama `deploy`

Hace falta SSH a la cuenta de Hostinger con una llave en `~/.ssh/config`, y
que la llave del servidor (`~/.ssh/id_ed25519`) tenga acceso de lectura al
repositorio en GitHub. Anotar el host en `node_modules/.camca-deploy/ssh.txt`
(o en `CAMCA_SSH`) y:

```bash
node tools/publicar.mjs --instalar-servidor
```

Copia el script a `~/deploy-camca.sh`, respalda `public_html` en
`~/camca-public_html-<fecha>.tar.gz` y lo pone bajo git. El repositorio git
queda en `~/camca-deploy.git`, fuera de `public_html`, para que `/.git` no se
pueda descargar. El `.htaccess` de hPanel no se toca.

Después, en hPanel → Avanzado → **Trabajos cron**, uno cada 5 minutos:

```
/bin/bash /home/<usuario>/deploy-camca.sh
```

Comprobar:

- `https://camcasoluciones.com.ar/` → el sitio, con **Ingresar** arriba a la derecha.
- `https://camcasoluciones.com.ar/app/instalar/` → la pantalla de puesta en marcha.

### 2. Crear la base

hPanel → **Bases de datos → MySQL**: crear una base y su usuario, con una
contraseña larga. Anotar los tres datos (Hostinger les pone un prefijo del
tipo `u123456789_`).

### 3. Instalar

Abrir `https://camcasoluciones.com.ar/app/instalar/`, y completar:

- el **token de instalación** (lo tiene quien hizo el deploy; está también en
  `node_modules/.camca-deploy/TOKEN-INSTALACION.txt` de la computadora del
  desarrollo, fuera del repositorio);
- los tres datos de la base;
- nombre, email y contraseña (12 caracteres o más) del **primer administrador**.

El instalador escribe `camca_priv/config.php` **al lado** de `public_html`
(fuera del sitio), genera la clave de firma de los remitos, crea las tablas
con el dataset real y el administrador. Al terminar muestra:

- **los crons** (paso 4),
- la **clave pública de firma**: guardarla fuera del servidor (H16),
- el **token de salud** del servidor.

Después, la pantalla dice «ya está instalada» y la API del instalador
contesta 404 para siempre.

Si dice que no puede escribir la carpeta privada (`open_basedir`), crear
`camca_priv` al lado de `public_html` con el administrador de archivos de
hPanel y volver a intentar.

Si la instalación se corta a mitad de camino, no queda nada a medias: la
configuración se escribe al final. Se puede reintentar (las migraciones ya
aplicadas no se repiten). El único caso raro: si se cortó justo después de
escribir `config.php`, la pantalla dice «ya está instalada» pero no hay
administrador; se borra `camca_priv/config.php` y se vuelve a instalar.
El instalador se apaga en cuanto **cualquier** `camca_priv` que la
plataforma pueda usar tiene configuración, también una hecha a mano.

### 4. Crons

hPanel → Avanzado → **Trabajos cron**: una entrada por línea de las que dio el
instalador (migraciones, planificación del día, GPS, reintento de mails,
ancla, backup y verificación de cadenas). Los horarios están en UTC.

### 5. Cabeceras del sitio (recomendado)

Pegar al final del `.htaccess` de `public_html` el bloque de
[`htaccess-raiz-camca.txt`](htaccess-raiz-camca.txt) (H14). Hacer antes una
copia del archivo.

### 6. Gente

Entrar por **Ingresar** con el administrador → **Usuarios**: dar de alta a la
coordinación y a los choferes; a cada chofer, **Código para activar un
teléfono**. Manuales por rol en [`docs/manuales/`](../manuales/).

## Lo que se completa después (no bloquea)

Se editan en `camca_priv/config.php` con el administrador de archivos:

| Qué | Clave | Pendiente |
|---|---|---|
| Token de Wialon (flota en vivo) | `wialon.token` | H4 |
| Casilla SMTP (consultas del sitio, ancla diaria) | `mail.*` | H3 |
| Backup cifrado fuera del proveedor | `backup.*` | H6 |
| Clave de la API de Claude (OCR de remitos en papel) | `ocr.anthropic_api_key` | H17 |
| Proveedor del mapa de calles de la pestaña Flota | `mapa.teselas_url` | H13 |

Sin ellos la plataforma funciona y lo dice: la flota dice por qué el rastreo
no está en vivo, el OCR deja transcribir a mano, etc. El mapa de calles no
necesita nada: sin esa clave usa OpenStreetMap (S7), y guarda lo que baja en
`camca_priv/teselas`.

## Cada versión nueva

**Un push a la rama `plataforma` publica.** El workflow
[`publicar.yml`](../../.github/workflows/publicar.yml) corre los controles
(sintaxis PHP, guarda de SAPI, motor de permanencia, dataset, tipos de Astro,
build y sitemap) y, si todos pasan, corre `node tools/publicar.mjs --sin-build --push`,
que deja el build en `deploy`. Si uno falla, no se publica nada. El resultado se ve
en GitHub → **Actions** → «Publicar en produccion».

```bash
npm run aceptacion:integral                       # antes, con CAMCA_PRIV apuntando a una MariaDB de prueba
git push origin plataforma-fase6:plataforma       # publica (vía GitHub)
node tools/publicar.mjs --push                    # o desde la PC, sin GitHub Actions
node tools/publicar.mjs --desplegar               # o sube y despliega ya, por SSH
```

Para que el push llegue solo al sitio, en hPanel tienen que existir al menos estos
dos crons (además de los del paso 4):

```
*/5 * * * *  /bin/bash /home/<usuario>/deploy-camca.sh
*/5 * * * *  /opt/alt/php83/usr/bin/php /home/<usuario>/domains/camcasoluciones.com.ar/public_html/api/cli/migrar.php
```

Cada build escribe su versión en `api/VERSION`, así que para el servidor **todo**
cambio toca la API: entre las 06 y las 21 lo deja en espera y sale a las 21.

Si el cambio toca `api/` y son entre las 06 y las 21 en San Juan, el servidor
lo deja **en espera** hasta las 21: hay cuadrillas usando la API. Para sacarlo
antes, `--desplegar --forzar`. Mientras se escribe la API, `api/MANTENIMIENTO`
hace que conteste 503 en vez de ejecutar código a medias. Las migraciones
nuevas las aplica su propio cron en menos de 5 minutos. Todo queda en
`~/deploy-camca.log`.

A quien ya tenía la app abierta la versión nueva le llega sola. En la oficina,
el panel se recarga al abrirlo, o muestra el aviso «Hay una versión nueva» si
alguien ya estaba trabajando. En los teléfonos entra cuando el chofer cierra
la app y la vuelve a abrir, nunca a mitad de jornada. Si el cambio no toca la
app (sólo la API), los teléfonos no bajan nada.
