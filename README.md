# CAMCA Servicios Integrales — Sitio web y plataforma

Sitio institucional de **CAMCA Servicios Integrales** (Tamberías, Calingasta, San Juan,
Argentina): soluciones sanitarias móviles para minería, construcción, eventos y
operaciones de alta exigencia. Construido en **Astro 5** (estático), con un design
system propio (sin Tailwind ni librerías UI) y casi nada de JavaScript en el cliente.

Desde la rama `plataforma`, el repositorio también incluye la **plataforma de gestión**
(`/app`): app de campo instalable (PWA, funciona sin señal), panel de oficina, API en
PHP ([`api-src/`](api-src/)) y base de datos ([`db/`](db/)). La guía de desarrollo es
[`docs/PLAN-MAESTRO.md`](docs/PLAN-MAESTRO.md) y la técnica,
[`docs/TECNICO.md`](docs/TECNICO.md).

---

## Ramas

### En GitHub

| Rama | Qué tiene | Cuidado |
|---|---|---|
| `plataforma` | **El código fuente completo**: el sitio y la plataforma, con todo el historial de las fases 0 a 6. Es la copia en GitHub de la rama de la fase en curso (hoy, `plataforma-fase6`). | **Cada push publica en producción.** El workflow [`publicar.yml`](.github/workflows/publicar.yml) controla el código, lo arma y lo deja en `deploy`. El servidor lo aplica a las 21 h de San Juan (si ya pasaron las 21 y no son las 06, a los pocos minutos). Si un control falla, no se publica nada. Es pública: no subir claves ni contraseñas. |
| `main` | El sitio institucional viejo, sólo Astro y sin la plataforma (último cambio: 09/09/2026). | Un push a `main` corre el workflow [`deploy.yml`](.github/workflows/deploy.yml), que sube el sitio por FTP a producción. También hay un build de hPanel conectado a `main`. No se toca sin OK. |
| `deploy` | Sólo el sitio **ya armado** (`dist/`), lo que está publicado en camcasoluciones.com.ar. Hoy es la Fase 5 (build `851276c`, publicado el 21/10/2026). | No se edita a mano: la arma GitHub con cada push a `plataforma` (o `node tools/publicar.mjs` desde la PC), y el servidor la revisa cada 5 minutos (ver [`docs/deploy/PRODUCCION.md`](docs/deploy/PRODUCCION.md)). |

### Sólo en la PC de desarrollo

Una rama por fase del plan. Cada una contiene a las anteriores, así que la última
tiene todo. `plataforma` se creó desde `plataforma-fase6`.

| Rama | Fase |
|---|---|
| `plataforma-fase0` | Base: app de campo offline, API, panel de oficina (100 h) |
| `plataforma-fase1` | Trazabilidad completa (Objetivo 1) |
| `plataforma-fase2` | Remito digital y certificación (Objetivo 2) |
| `plataforma-fase3` | Facturación (Objetivo 3), logística y tableros (Objetivo 4) |
| `plataforma-fase4` | ISO 14001, piloto de IA (Objetivo 5) y cierre |
| `plataforma-fase5` | Los Azules en la plataforma (la app de Juli). Su punta, `851276c`, es lo que está en producción. |
| `plataforma-fase6` | La app de certificación de Juli en la plataforma. **En curso**: pasos FC.0 a FC.6 de FC.17. |

El último cambio de `plataforma-fase5` (`851276c`, un ajuste a `tools/prueba_odometro.mjs`)
no está en el historial de `plataforma-fase6` con ese código, pero el archivo quedó
igual en las dos ramas.

---

## Stack

- **Astro 5** · output estático (`output: 'static'`)
- CSS propio con custom properties → [`src/styles/tokens.css`](src/styles/tokens.css)
- Paleta muestreada del logo real: `--ink #0B3B24` (verde bosque) / `--brand #2E7D53`
  (verde marca) / `--gold #C97D4A` (terracota, color de la cordillera de Calingasta),
  tipografías **Montserrat** (display) + **Open Sans** (body) + **JetBrains Mono**
  (etiquetas), self-hosted en `/public/fonts` (subset latin, `preload`)
- Logo recreado en SVG (`Logo.astro`, sin dependencia de un archivo raster)
- Vanilla JS solo para: reveal on scroll, navbar mobile/dropdown y envío del formulario
- `@astrojs/sitemap` → `sitemap-index.xml`
- Deploy: **Netlify** (`netlify.toml` + Netlify Forms) o **Hostinger** vía FTP
  (`.github/workflows/deploy.yml`)

## Requisitos

- Node 20+ (probado en Node 24)

## Comandos

```bash
npm install        # instalar dependencias
npm run dev        # servidor de desarrollo (http://localhost:4321)
npm run build      # build de producción → dist/
npm run preview    # previsualizar el build
```

Script auxiliar (se corre a mano, no en cada build):

```bash
node scripts/gen-og.mjs   # regenera public/og-image.png (1200×630)
```

## Estructura

```
src/
  data/         # ÚNICA fuente de contenido (editar acá)
    site.ts         → contacto, navegación, KPIs, claim
    servicios.ts     → los 8 servicios, beneficios, diferenciales
    clientes.ts      → clientes reales (sin logos disponibles → placeholder)
    industrias.ts    → contenido de las 6 verticales (dolores, FAQ, caso…)
    icons.ts          → iconos SVG de línea
  components/    # Navbar, Footer, PageHero, Card, LogoMarquee, KpiStat,
                 # ServiceBlock, FaqAccordion, CtaBanner, SectionHeading, Seo, Logo
  layouts/       # BaseLayout.astro (head + SEO + reveal)
  pages/         # index, servicios, nosotros, contacto, 404
    industrias/[slug].astro  → genera las 6 verticales
  styles/        # tokens.css, global.css
public/
  fonts/         # montserrat.woff2, opensans.woff2, jetbrains.woff2
  fotos/         # fotos reales de CAMCA (equipos, módulos, industrias)
  favicon.svg, og-image.png, robots.txt
```

## Editar contenido

Todo el contenido vive en `src/data/`. No hace falta tocar los componentes.

- **Datos de contacto / dirección:** [`src/data/site.ts`](src/data/site.ts) (`CONTACT`).
  El número de WhatsApp y teléfono se definen una sola vez ahí.
- **Servicios:** [`src/data/servicios.ts`](src/data/servicios.ts)
- **Industrias (verticales):** [`src/data/industrias.ts`](src/data/industrias.ts) —
  cada objeto genera su página en `/industrias/<slug>`.
- **Clientes:** [`src/data/clientes.ts`](src/data/clientes.ts) — hoy son 4 clientes
  reales sin archivo de logo (se muestran como placeholder tipográfico). Para cargar un
  logo real, agregá el archivo a `public/clientes/` y poné su ruta en `logo`.

## Formulario de contacto (Netlify Forms)

El formulario de [`/contacto`](src/pages/contacto.astro) usa Netlify Forms:
`data-netlify="true"`, honeypot `bot-field` y un input oculto `form-name`. El envío se
hace por `fetch` y muestra un mensaje de éxito en la misma página.

- Netlify detecta el formulario automáticamente en el primer deploy.
- Las respuestas quedan en **Netlify → Forms**. Configurá ahí las notificaciones por email.

## Deploy

- **Netlify:** Netlify lee [`netlify.toml`](netlify.toml): build `npm run build`,
  publish `dist`. En **Site settings → Forms**, verificá que `contacto` aparezca.
- **Hostinger (FTP):** [`.github/workflows/deploy.yml`](.github/workflows/deploy.yml)
  sube `dist/` por FTP en cada push a `main`. Requiere los secrets `FTP_SERVER`,
  `FTP_USERNAME`, `FTP_PASSWORD`, `FTP_SERVER_DIR` en GitHub.
- El dominio de producción es `camcasoluciones.com.ar`. Está en `astro.config.mjs`,
  `src/data/site.ts`, `public/robots.txt` y `scripts/gen-og.mjs` (queda escrito dentro
  de la imagen OG). Si alguna vez cambia, actualizá los cuatro y volvé a correr
  `node scripts/gen-og.mjs`.

## SEO

- Metas únicas, canonical, Open Graph y Twitter en todas las páginas (`Seo.astro`).
- **JSON-LD**: `ProfessionalService` + `WebSite` (home), `Service` + `BreadcrumbList`
  (servicios y verticales), `FAQPage` (verticales), `OfferCatalog` (servicios).
- `sitemap-index.xml` y `robots.txt` se generan/sirven en el build.

## Reglas de contenido

- No inventar clientes, testimonios ni números. Datos citables: los 4 clientes de
  `clientes.ts` (Los Azules, Clínica El Castaño, Parque · Parador de Montaña, 4R
  Ferretería y Bulonería) y las cifras de `STATS` en `site.ts`.
- Fuente de la identidad y el contenido institucional: [`docs/referencias/`](docs/referencias)
  (manual de marca, presentación institucional y flyer de CAMCA).
