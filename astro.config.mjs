// @ts-check
import { defineConfig } from 'astro/config';
import sitemap from '@astrojs/sitemap';

// URL de producción — ajustar si cambia el dominio
const SITE = 'https://camcasoluciones.com.ar';

export default defineConfig({
  site: SITE,
  output: 'static',
  trailingSlash: 'ignore',
  // La plataforma no va al sitemap. Sin este filtro, cualquier pagina nueva
  // bajo src/pages/ se publica sola en sitemap-0.xml.
  integrations: [
    sitemap({ filter: (page) => !new URL(page).pathname.startsWith('/app') }),
  ],
  build: {
    inlineStylesheets: 'auto',
  },
  compressHTML: true,
});
