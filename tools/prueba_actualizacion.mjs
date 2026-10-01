// ============================================================
// Que una versión nueva de la app LLEGUE a quien ya la tenía abierta.
//
// Existe por dos fallas que estuvieron en producción sin que nada las
// mostrara, porque mirando la pantalla no se ven:
//
//  1. El service worker era idéntico byte a byte en todos los builds. El
//     navegador sólo instala uno nuevo si el archivo cambió, así que quien ya
//     había abierto la app se quedaba para siempre con el JavaScript del
//     primer día: ningún arreglo publicado le llegaba.
//  2. El nombre de su cache se decidía al instalar y se perdía cuando el
//     navegador lo dormía. Al despertar buscaba en otra cache, vacía: sin
//     señal, la app abría sin lo que se había guardado justamente para eso.
//
// Lo que se comprueba, en un navegador de verdad y sin servidor de API:
//
//   · el build le escribe su huella al service worker, y cambia con el shell;
//   · despertado y sin red, sirve lo que precacheó;
//   · en la oficina la versión nueva se aplica sola si todavía no se tocó
//     nada, y si alguien ya estaba trabajando se le avisa y elige cuándo;
//   · en el campo NO se cambia la app a mitad de uso: entra recién cuando se
//     cierra y se vuelve a abrir.
//
// Uso:   npm run build && node tools/prueba_actualizacion.mjs
// ============================================================

import http from 'node:http';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { execSync } from 'node:child_process';

const DIST = path.resolve(process.cwd(), 'dist');
if (!fs.existsSync(path.join(DIST, 'app', 'sw.js'))) {
  console.error('Falta dist/. Corré primero:  npm run build');
  process.exit(1);
}

// Playwright no es dependencia del proyecto (ver tools/prueba_ui.mjs).
async function cargarChromium() {
  let gRoot = null;
  try { gRoot = execSync('npm root -g').toString().trim(); } catch { /* sin npm global */ }
  const bases = [process.cwd(), gRoot, gRoot && path.join(gRoot, '@playwright', 'mcp')].filter(Boolean);
  for (const nombre of ['playwright', 'playwright-core']) {
    for (const base of bases) {
      // `npm root -g` ya ES un node_modules: ahí el paquete está directo.
      const p = [path.join(base, 'node_modules', nombre, 'index.js'), path.join(base, nombre, 'index.js')].find((c) => fs.existsSync(c));
      if (!p) continue;
      const m = await import('file:///' + p.split(path.sep).join('/'));
      return (m.default ?? m).chromium;
    }
  }
  console.error('Falta Playwright. Instalalo con:  npm i -g playwright');
  process.exit(1);
}
const chromium = await cargarChromium();

let fallas = 0;
const ok = (cond, texto, extra = '') => {
  console.log((cond ? '  ok   ' : '  FALLA') + '  ' + texto + (extra ? '   ' + extra : ''));
  if (!cond) fallas++;
};
const titulo = (t) => console.log('\n' + t);
const esperar = (ms) => new Promise((r) => setTimeout(r, ms));

// ---------------------------------------------------------------- variantes
// Cuatro «publicaciones» de la app. A es el build tal cual; B, C y D son el
// mismo build con un archivo del shell cambiado y la huella que le tocaría:
// lo que deja postbuild cuando cambia cualquier archivo de la app.
const TMP = path.join(os.tmpdir(), 'camca_actualizacion_' + process.pid);
const LINEA_BUILD = /const BUILD = '([^']*)';/;
// LA PRUEBA NEGATIVA: con SW_DE_PRUEBA apuntando a otro service worker (el de
// antes del arreglo, por ejemplo `git show 07993a4:public/app/sw.js`), las
// cuatro publicaciones salen con ESE archivo y esta prueba tiene que fallar.
const swOriginal = fs.readFileSync(process.env.SW_DE_PRUEBA || path.join(DIST, 'app', 'sw.js'), 'utf8');
const huellaA = LINEA_BUILD.exec(swOriginal)?.[1] ?? '';
const buildJson = JSON.parse(fs.readFileSync(path.join(DIST, 'app', 'build.json'), 'utf8'));

function variante(letra) {
  const raiz = path.join(TMP, letra);
  for (const d of ['app', '_astro', 'fonts']) {
    if (fs.existsSync(path.join(DIST, d))) fs.cpSync(path.join(DIST, d), path.join(raiz, d), { recursive: true });
  }
  fs.writeFileSync(path.join(raiz, 'app', 'sw.js'), swOriginal);
  if (letra !== 'A') {
    const huella = 'variante-' + letra.toLowerCase();
    fs.appendFileSync(path.join(raiz, 'app', 'js', 'api.js'), '\n/* publicacion ' + letra + ' */\n');
    fs.writeFileSync(path.join(raiz, 'app', 'sw.js'), swOriginal.replace(LINEA_BUILD, "const BUILD = '" + huella + "';"));
    fs.writeFileSync(path.join(raiz, 'app', 'build.json'), JSON.stringify({ ...buildJson, version: huella, shell: huella }));
  }
  return raiz;
}
const RAICES = Object.fromEntries(['A', 'B', 'C', 'D'].map((l) => [l, variante(l)]));

// ---------------------------------------------------------------- servidor
const MIME = {
  '.html': 'text/html; charset=utf-8', '.js': 'text/javascript; charset=utf-8', '.css': 'text/css; charset=utf-8',
  '.json': 'application/json; charset=utf-8', '.webmanifest': 'application/manifest+json', '.svg': 'image/svg+xml',
  '.png': 'image/png', '.woff2': 'font/woff2',
};
const estado = { publicada: 'A', sinRed: false, lento: false };
const servidor = http.createServer(async (req, res) => {
  // Sin red de verdad: la conexión se corta, no llega un 503 prolijo.
  if (estado.sinRed) { req.socket.destroy(); return; }
  const u = decodeURIComponent(req.url.split('?')[0]);
  if (u.startsWith('/api/')) { res.writeHead(503); res.end('sin servidor'); return; }
  // Instalación lenta: da tiempo a que alguien empiece a usar la pantalla
  // antes de que la versión nueva termine de bajar.
  if (estado.lento && u === '/app/build.json') await esperar(1500);
  let p = path.join(RAICES[estado.publicada], u);
  if (fs.existsSync(p) && fs.statSync(p).isDirectory()) p = path.join(p, 'index.html');
  if (!fs.existsSync(p)) { res.writeHead(404); res.end('no'); return; }
  res.writeHead(200, { 'Content-Type': MIME[path.extname(p)] ?? 'application/octet-stream', 'Cache-Control': 'no-cache' });
  fs.createReadStream(p).pipe(res);
});
await new Promise((r) => servidor.listen(0, '127.0.0.1', r));
const BASE = 'http://127.0.0.1:' + servidor.address().port;

const navegador = await chromium.launch();
const ctx = await navegador.newContext({ viewport: { width: 1280, height: 900 } });
let page = await ctx.newPage();

/**
 * Una pregunta a la página que aguanta una recarga en el medio: si la página
 * se está recargando justo en ese momento (es lo que esta prueba provoca), se
 * vuelve a preguntar en vez de morir.
 */
async function preguntar(pg, fn, porDefecto) {
  for (let i = 0; i < 40; i++) {
    try { return await pg.evaluate(fn); } catch { await esperar(250); }
  }
  return porDefecto;
}
/** Qué publicación está sirviendo de verdad el service worker: se le pide un archivo del shell y se mira cuál es. */
const publicacion = (pg = page) => preguntar(pg, async () => {
  try {
    const t = await (await fetch('/app/js/api.js')).text();
    return /publicacion ([B-D])/.exec(t)?.[1] ?? 'A';
  } catch { return 'sin respuesta'; }
}, 'sin respuesta');
const guardadas = (pg = page) => preguntar(pg, async () => (await window.caches.keys()).filter((n) => n.startsWith('camca-shell-')).sort(), []);
const controlada = (pg = page) => pg.waitForFunction(() => navigator.serviceWorker.controller !== null, null, { timeout: 15000 }).then(() => true, () => false);
const hasta = async (fn, ms = 20000) => {
  const fin = Date.now() + ms;
  while (Date.now() < fin) {
    try { if (await fn()) return true; } catch { /* la página se está recargando */ }
    await esperar(250);
  }
  return false;
};

// ===========================================================================
titulo('1. El build le escribe su huella al service worker');
ok(/^[0-9a-f]{12}$/.test(huellaA) && buildJson.shell === huellaA,
   'dist/app/sw.js lleva la huella del shell, la misma que build.json', huellaA || '(sin huella)');
ok(!swOriginal.includes("const BUILD = 'dev'") && fs.readFileSync(path.resolve('public/app/sw.js'), 'utf8').includes("const BUILD = 'dev';"),
   'en el fuente sigue la marca que el build reemplaza, y en el build ya no está');

// ===========================================================================
titulo('2. Primera vez: se instala sin recargar la pantalla');
await page.goto(BASE + '/app/instalar/', { waitUntil: 'load' });
ok(await controlada(), 'el service worker toma la pantalla');
ok(await hasta(async () => (await guardadas()).join() === 'camca-shell-' + huellaA), 'y guarda el shell en una cache con el nombre de la huella', (await guardadas()).join(', '));
ok(await page.evaluate(() => performance.getEntriesByType('navigation')[0].type) === 'navigate',
   'sin recargar la página: que se instale por primera vez no es una actualización');

// ===========================================================================
titulo('3. Dormido y sin red, sirve lo que guardó');
// El navegador duerme al service worker a los 30 segundos sin uso. Acá se lo
// duerme a mano: es lo que borraba el nombre de la cache.
const cdp = await ctx.newCDPSession(page);
await cdp.send('ServiceWorker.enable');
await cdp.send('ServiceWorker.stopAllWorkers');
estado.sinRed = true;
// La pantalla de entrada: es la que el chofer abre a la mañana, sin señal.
await page.goto(BASE + '/app/', { waitUntil: 'load' }).catch(() => {});
const sinRed = await page.evaluate(async () => ({
  titulo: document.title,
  barra: !!document.querySelector('.app-shell'),
  modulo: await fetch('/app/js/api.js').then((r) => r.ok, () => false),
  fuente: await fetch('/fonts/inter.woff2').then((r) => r.ok, () => false),
})).catch(() => ({}));
ok(/CAMCA/.test(sinRed.titulo ?? '') && sinRed.barra === true, 'la pantalla abre sin red después de que el service worker se durmió', sinRed.titulo ?? '(no abrió)');
ok(sinRed.modulo === true && sinRed.fuente === true, 'con su JavaScript y sus fuentes: sale todo de la cache precargada');
ok((await guardadas()).join() === 'camca-shell-' + huellaA, 'y no aparece una segunda cache con otro nombre', (await guardadas()).join(', '));
estado.sinRed = false;

// ===========================================================================
titulo('4. Oficina, pantalla recién abierta: la versión nueva se aplica sola');
estado.publicada = 'B';
await page.goto(BASE + '/app/instalar/', { waitUntil: 'load' });
ok(await hasta(async () => (await publicacion()) === 'B'), 'publicada la B, la pantalla termina sirviendo el JavaScript de la B sin que nadie haga nada', 'sirve la ' + await publicacion());
ok(await hasta(async () => (await guardadas()).join() === 'camca-shell-variante-b'), 'y la cache de la versión anterior se borra', (await guardadas()).join(', '));
ok(await page.evaluate(() => document.getElementById('app-actualizacion')?.hidden) === true, 'sin mostrar ningún aviso: no había nada que interrumpir');

// ===========================================================================
titulo('5. Oficina, con alguien trabajando: avisa y espera');
estado.publicada = 'C';
estado.lento = true;
await page.reload({ waitUntil: 'load' });
// Mientras la versión nueva todavía se está bajando, alguien empieza a usar la pantalla.
await page.mouse.click(640, 700);
const aviso = page.locator('#app-actualizacion');
ok(await aviso.waitFor({ state: 'visible', timeout: 20000 }).then(() => true, () => false),
   'aparece el aviso «Hay una versión nueva» en vez de recargar la pantalla');
await esperar(1500);
ok((await publicacion()) === 'B', 'y mientras no se acepte, la pantalla sigue con la versión que tenía: no se le cambia nada a mitad de trabajo', 'sirve la ' + await publicacion());
// Si el aviso no apareció ya quedó anotado arriba: que la prueba siga y lo cuente, no que muera acá.
await aviso.locator('button').click({ timeout: 3000 }).catch(() => {});
ok(await hasta(async () => (await publicacion()) === 'C'), 'al tocar «Actualizar ahora» entra la versión nueva', 'sirve la ' + await publicacion());
ok(await hasta(async () => (await guardadas()).join() === 'camca-shell-variante-c'), 'con una sola cache, la suya', (await guardadas()).join(', '));
estado.lento = false;

// ===========================================================================
titulo('6. Campo: la app no cambia a mitad de uso');
// La pantalla de entrada y la hoja de ruta comparten la regla del campo.
await page.goto(BASE + '/app/', { waitUntil: 'load' });
await controlada();
estado.publicada = 'D';
await page.reload({ waitUntil: 'load' });
const esperando = await hasta(() => page.evaluate(async () => !!(await navigator.serviceWorker.getRegistration('/app/'))?.waiting), 20000);
ok(esperando, 'publicada la D, la versión nueva queda bajada y en espera');
await esperar(1500);
ok((await publicacion()) === 'C' && await page.evaluate(() => document.getElementById('app-actualizacion')) === null,
   'la pantalla sigue con la versión que tenía, sin aviso y sin recargarse', 'sirve la ' + await publicacion());

// Se cierra la app del todo y se vuelve a abrir, como al día siguiente.
await page.close();
await esperar(1000);
page = await ctx.newPage();
await page.goto(BASE + '/app/', { waitUntil: 'load' });
await controlada();
ok(await hasta(async () => (await publicacion()) === 'D'), 'al cerrarla y volver a abrirla entra la versión nueva', 'sirve la ' + await publicacion());
ok(await hasta(async () => (await guardadas()).join() === 'camca-shell-variante-d'), 'y queda una sola cache', (await guardadas()).join(', '));

await navegador.close();
servidor.close();
fs.rmSync(TMP, { recursive: true, force: true });

console.log('\n' + (fallas === 0 ? 'TODO VERDE' : fallas + ' FALLAS'));
process.exit(fallas === 0 ? 0 : 1);
