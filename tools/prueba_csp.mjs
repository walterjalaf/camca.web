// Verificación ejecutable del paso F1.9 (CSP en modo enforce).
//
// Lo que el plan pide: recorrer la app Y el sitio con la CSP en enforce y
// obtener CERO violaciones en consola.
//
// La trampa de este paso es que una CSP mal escrita no rompe nada visible: la
// página carga, alguien la mira, parece bien, y lo que se rompió fue el
// service worker o un script que sólo corre en una pantalla que nadie abrió en
// la prueba. Por eso acá se cargan TODAS las páginas del build, se escucha
// cada violación con su directiva, y además se comprueba que la política
// efectivamente esté puesta y que NO tenga los escapes que la vuelven adorno
// ('unsafe-inline' en script-src, 'unsafe-eval', o comodines).
//
// Uso:  npm run build && node tools/prueba_csp.mjs

import http from 'node:http';
import fs from 'node:fs';
import path from 'node:path';
import { execSync } from 'node:child_process';

const RAIZ = path.resolve(process.cwd(), 'dist');
if (!fs.existsSync(path.join(RAIZ, 'index.html'))) {
  console.error('Falta dist/. Corré primero:  npm run build');
  process.exit(1);
}

async function cargarChromium() {
  let g = null;
  try { g = execSync('npm root -g').toString().trim(); } catch { /* sin npm global */ }
  for (const nombre of ['playwright', 'playwright-core']) {
    for (const base of [process.cwd(), g, g && path.join(g, '@playwright', 'mcp')].filter(Boolean)) {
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

const MIME = {
  '.html': 'text/html; charset=utf-8', '.js': 'text/javascript; charset=utf-8',
  '.css': 'text/css; charset=utf-8', '.json': 'application/json; charset=utf-8',
  '.webmanifest': 'application/manifest+json', '.svg': 'image/svg+xml',
  '.png': 'image/png', '.woff2': 'font/woff2', '.txt': 'text/plain; charset=utf-8',
  '.xml': 'application/xml; charset=utf-8',
};

const servidor = http.createServer((req, res) => {
  const u = decodeURIComponent(req.url.split('?')[0]);
  if (u.startsWith('/api/')) { res.writeHead(503); res.end('sin servidor'); return; }
  let p = path.join(RAIZ, u);
  if (fs.existsSync(p) && fs.statSync(p).isDirectory()) p = path.join(p, 'index.html');
  if (!fs.existsSync(p)) { res.writeHead(404); res.end('no'); return; }
  res.writeHead(200, { 'Content-Type': MIME[path.extname(p)] ?? 'application/octet-stream' });
  fs.createReadStream(p).pipe(res);
});
await new Promise((r) => servidor.listen(0, '127.0.0.1', r));
const BASE = 'http://127.0.0.1:' + servidor.address().port;

let fallas = 0;
const ok = (cond, texto, extra = '') => {
  console.log((cond ? '  ok   ' : '  FALLA') + '  ' + texto + (extra ? '   ' + extra : ''));
  if (!cond) fallas++;
};

// ---------------------------------------------------------------- páginas
function paginas(dir, salida = []) {
  for (const n of fs.readdirSync(dir)) {
    const p = path.join(dir, n);
    if (fs.statSync(p).isDirectory()) { if (n !== 'api') paginas(p, salida); }
    else if (n === 'index.html') salida.push('/' + path.relative(RAIZ, path.dirname(p)).split(path.sep).join('/'));
  }
  return salida;
}
const rutas = paginas(RAIZ).map((r) => (r === '/.' ? '/' : r + '/')).sort();

console.log('\n1. La política está puesta y no es de adorno');
let sinCsp = [];
let flojas = [];
for (const r of rutas) {
  const archivo = path.join(RAIZ, r === '/' ? '' : r, 'index.html');
  const html = fs.readFileSync(archivo, 'utf8');
  const m = html.match(/<meta http-equiv="Content-Security-Policy" content="([^"]+)"/);
  if (!m) { sinCsp.push(r); continue; }
  const p = m[1];
  const script = (p.match(/script-src([^;]*)/) ?? [])[1] ?? '';
  // Los tres escapes que convierten una CSP en decoración.
  if (script.includes("'unsafe-inline'") || script.includes("'unsafe-eval'") || script.includes('*')) flojas.push(r);
}
ok(rutas.length >= 10, 'hay páginas para revisar', rutas.length + ' páginas');
ok(sinCsp.length === 0, 'todas llevan CSP', sinCsp.join(' '));
ok(flojas.length === 0, "y ninguna deja 'unsafe-inline', 'unsafe-eval' ni comodines en script-src", flojas.join(' '));

// Lo que el <meta> NO puede decir, y por eso tiene que ir como cabecera.
// El servidor de esta prueba no aplica .htaccess, así que se verifica el
// archivo: es la única forma honesta de comprobarlo sin Apache. El guard
// rompe el build si alguno de los dos pierde la directiva.
for (const rel of ['public/app/.htaccess', 'api-src/.htaccess']) {
  const txt = fs.readFileSync(path.join(process.cwd(), rel), 'utf8');
  ok(/frame-ancestors\s+'none'/.test(txt),
     rel + " declara frame-ancestors 'none' como CABECERA");
  ok(/X-Frame-Options["\s]+.*DENY/i.test(txt), rel + ' declara X-Frame-Options DENY');
}
// Y se deja dicho el agujero que queda: el sitio institucional no tiene dónde
// poner cabeceras hasta que alguien pegue el bloque del .htaccess raíz (H1).
ok(!/frame-ancestors/.test(fs.readFileSync(path.join(RAIZ, 'index.html'), 'utf8')),
   'el sitio institucional NO tiene frame-ancestors: el <meta> lo ignora (queda en H14)');

const ejemplo = fs.readFileSync(path.join(RAIZ, 'index.html'), 'utf8')
  .match(/<meta http-equiv="Content-Security-Policy" content="([^"]+)"/)[1];
for (const dir of ["default-src 'self'", "object-src 'none'", "base-uri 'self'",
                   "form-action 'self'", "connect-src 'self'"]) {
  ok(ejemplo.includes(dir), 'incluye ' + dir);
}

// ---------------------------------------------------------------- recorrida
console.log('\n2. Recorrida completa con la CSP en enforce');
const navegador = await chromium.launch();
const ctx = await navegador.newContext({ viewport: { width: 1280, height: 900 } });
const page = await ctx.newPage();

const violaciones = [];
const errores = [];
page.on('console', (msg) => {
  const t = msg.text();
  if (/Content Security Policy|Refused to (load|execute|apply|connect|frame)/i.test(t)) {
    violaciones.push({ url: page.url(), texto: t.slice(0, 200) });
  }
});
page.on('pageerror', (e) => errores.push({ url: page.url(), msg: e.message.slice(0, 160) }));

for (const r of rutas) {
  await page.goto(BASE + r, { waitUntil: 'load' });
  await page.waitForTimeout(250);
}
ok(violaciones.length === 0, 'cero violaciones de CSP en las ' + rutas.length + ' páginas',
   violaciones.slice(0, 3).map((v) => v.texto).join(' | '));
ok(errores.length === 0, 'y cero errores de JavaScript',
   errores.slice(0, 3).map((e) => e.msg).join(' | '));

// ---------------------------------------------------------------- lo que tiene que seguir andando
console.log('\n3. Lo que la CSP no puede haber roto');
await page.goto(BASE + '/app/', { waitUntil: 'load' });
await page.waitForTimeout(400);
const app = await page.evaluate(async () => {
  const r = { modulos: false, sw: false, idb: false, fuente: '' };
  try { await import('/app/js/formato.js'); r.modulos = true; } catch { /* lo dice el flag */ }
  r.sw = 'serviceWorker' in navigator && !!navigator.serviceWorker.controller === false;
  try {
    const db = await import('/app/js/db.js');
    await db.guardar('meta', { prueba: 1 }, 'csp');
    r.idb = true;
  } catch { /* idem */ }
  r.fuente = getComputedStyle(document.body).fontFamily;
  return r;
});
ok(app.modulos, 'los módulos ES siguen cargando');
ok(app.idb, 'IndexedDB sigue funcionando');
ok(!/^s*(Times|serif|"Times)/i.test(app.fuente), 'las fuentes propias siguen aplicándose', app.fuente.slice(0, 40));

// El service worker es el que más fácil se rompe con una CSP: si worker-src no
// está, la app deja de funcionar sin señal y NADIE se entera hasta el cerro.
const sw = await page.evaluate(async () => {
  try {
    const reg = await navigator.serviceWorker.register('/app/sw.js', { scope: '/app/' });
    return { ok: true, scope: reg.scope };
  } catch (e) {
    return { ok: false, msg: String(e).slice(0, 160) };
  }
});
ok(sw.ok, 'el service worker se registra con la CSP puesta', sw.ok ? sw.scope : sw.msg);

// El sitio institucional tampoco puede haberse roto.
await page.goto(BASE + '/', { waitUntil: 'load' });
await page.waitForTimeout(300);
const sitio = await page.evaluate(() => ({
  nav: !!document.querySelector('nav, .site-nav, header'),
  pie: !!document.querySelector('footer'),
  fuente: getComputedStyle(document.body).fontFamily,
  fondo: getComputedStyle(document.body).backgroundColor,
}));
ok(sitio.nav && sitio.pie, 'el sitio institucional sigue armando su navegación y su pie');

// El unico origen ajeno permitido es el mapa de la pagina de contacto, y se
// comprueba que siga siendo el UNICO.
const frames = ejemplo.match(/frame-src([^;]*)/)[1].trim();
ok(frames === 'https://www.openstreetmap.org',
   'frame-src permite exactamente un origen ajeno, el del mapa de contacto', frames);
ok(!/^s*(Times|serif|"Times)/i.test(sitio.fuente), 'con sus fuentes', sitio.fuente.slice(0, 40));

await navegador.close();
servidor.close();

console.log('\n' + (fallas === 0 ? 'TODO VERDE' : fallas + ' FALLAS'));
process.exit(fallas === 0 ? 0 : 1);
