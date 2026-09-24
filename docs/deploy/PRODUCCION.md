# Puesta en producción — camcasoluciones.com.ar

La guía corta para dejar la plataforma andando en Hostinger. El detalle de
cada pieza está en [`RUNBOOK.md`](RUNBOOK.md); acá va el orden.

> **Cómo se despliega de verdad (verificado el 24/09/2026).** Los workflows de
> GitHub Actions del repositorio no corren (los trabajos fallan sin llegar a
> arrancar un runner), así que el deploy por FTP de `deploy.yml` nunca llegó a
> producción. El sitio que está en línea lo sirve **hPanel → Git** desde la
> rama **`deploy`** de este repositorio, que lleva sólo el build (`dist/`) en
> la raíz. `node tools/publicar.mjs` arma esa rama desde el commit actual.

---

## Una sola vez

### 1. Publicar el build

```bash
node tools/publicar.mjs --push
```

Si en hPanel → Avanzado → **Git** el despliegue automático no está activado,
tocar **Deploy** en esa pantalla. Comprobar:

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

Sin ellos la plataforma funciona y lo dice: la flota muestra que no hay
posiciones, el OCR deja transcribir a mano, etc.

## Cada versión nueva

```bash
npm run aceptacion:integral          # con CAMCA_PRIV apuntando a una MariaDB de prueba
node tools/publicar.mjs --push       # y Deploy en hPanel si no es automático
```

Las migraciones nuevas las aplica el cron en menos de 5 minutos. **Fuera del
horario de las cuadrillas** (después de las 21 h) si el cambio toca `api/`.
