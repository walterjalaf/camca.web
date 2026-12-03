# App de certificación de Los Azules en camcasoluciones.com.ar/certificados/

La app «Certificación de servicios» de Juli se publica **tal cual** en
`/certificados/`. Es una página estática: corre en el navegador y habla directo
con **su** Supabase (datos, usuarios y fotos) y con **su** puente de Google
Drive (Apps Script). El servidor de Hostinger sólo entrega los archivos: no hay
PHP ni MySQL de por medio, y los datos **no** están en la base de la plataforma.
Pasarlos a MySQL es la Fase 6 (`docs/PLAN-MAESTRO.md` §5 ter).

Decidido por Walter el 03/12/2026: primero publicarla tal cual, después la
adaptación a PHP para tener la base en MySQL.

## Qué se copia

Desde https://github.com/juliauzairciaf-ops/certificados-los-azules (rama `main`):

| Se copia a `public/certificados/` | No se copia (no se publica) |
|---|---|
| `index.html`, `js/`, `assets/` | `sql/` (esquema y datos del cliente), `drive/Codigo.gs` (va en script.google.com), `README.md`, `INSTRUCCIONES.md`, `netlify.toml` |

`public/certificados/.htaccess` es nuestro y hace lo que hacía su `netlify.toml`:
el HTML y los `.js` se revalidan siempre. Además: `noindex`, la cámara permitida
(escáner) y la app no se puede embeber en un marco ajeno.

Copia publicada: commit `46933ba` de Juli (02/12/2026, versión 2026.12.02.3).

## Actualizar cuando Juli cambia su app

```bash
cd C:/Users/gabri/dev/_ext/certificados-los-azules && git pull
cd C:/Users/gabri/dev/camca-web
rm -rf public/certificados/js public/certificados/assets
cp -r ../_ext/certificados-los-azules/{index.html,js,assets} public/certificados/
npm run build    # el postbuild le pone la CSP
```

Antes del commit, revisar si cambió alguna de estas cosas, porque la CSP las
nombra una por una (`EXTRA_CERTIFICADOS` en `scripts/postbuild.mjs`) y lo que
no esté ahí el navegador lo bloquea:

- las versiones de las librerías de CDN: Tailwind `3.4.16`, supabase-js `2.45.4`,
  pdfmake `0.2.10`, JSZip `3.10.1` (`grep -n "cdn" public/certificados/index.html public/certificados/js/*.js`);
- el proyecto de Supabase (`SUPABASE_URL` en `js/config.js`);
- un origen nuevo al que la app haga `fetch`.

Después, probarla con el build (`npx astro preview`): que cargue el ingreso sin
la pantalla de error y sin violaciones de CSP en la consola del navegador. Un
push a `plataforma` la publica en producción: pedir OK antes.

## Lo que hay que saber

- Las cuentas siguen siendo las de la app de Juli (Supabase → Authentication →
  Users). En el dominio nuevo cada uno vuelve a iniciar sesión una vez; la
  dirección del puente de Drive está guardada en Supabase y no hay que volver a
  cargarla.
- Si se da de baja el proyecto de Supabase o el Apps Script de Juli, la app deja
  de andar aunque esté publicada acá (H35, H27).
- El 03/12/2026 el registro público de ese Supabase estaba **desactivado**
  (`/auth/v1/settings` → `disable_signup: true`). Lo que sigue abierto de H38:
  revisar que sólo existan los usuarios que corresponden.
