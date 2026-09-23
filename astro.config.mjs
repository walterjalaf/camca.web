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
    // /verificar tampoco: cada resultado es de un papel concreto (F2.4).
    sitemap({ filter: (page) => !/^\/(app|verificar)(\/|$)/.test(new URL(page).pathname) }),
  ],
  build: {
    inlineStylesheets: 'auto',
  },
  compressHTML: true,
});
