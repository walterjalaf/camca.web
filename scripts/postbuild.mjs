#!/usr/bin/env node
// ============================================================
// Postbuild. Corre DESPUES de `astro build`.
//
//  1. Copia api-src/ -> dist/api/  (Astro no lo toca: vive fuera de public/
//     a proposito, para que `astro dev` no lo sirva nunca).
//  2. Copia db/migraciones -> dist/api/migraciones con MANIFEST.json de
//     sha256. El runner se niega a aplicar un .sql cuyo hash no coincida:
//     eso es lo que detecta un archivo truncado a medio FTP.
//  3. Escribe dist/api/VERSION con el sha del commit.
//  4. Arma el manifiesto de precache del service worker leyendo el build
//     REAL (recorriendo dist/), no scrapeando el HTML con una regex.
//  5. ASERCION DURA: si falta cualquier pieza de la API, sale con codigo 1.
//     Sin esto, un build incompleto llega al FTP, que SINCRONIZA y borra en
//     destino lo que no viaja — es decir, deja a las cuadrillas sin API.
// ============================================================
import { cpSync, existsSync, mkdirSync, readFileSync, readdirSync, statSync, writeFileSync } from 'node:fs';
import { createHash } from 'node:crypto';
import { execSync } from 'node:child_process';
import { join, relative, sep } from 'node:path';

const raiz = process.cwd();
const dist = join(raiz, 'dist');
const distApi = join(dist, 'api');

if (!existsSync(dist)) { console.error('✖ postbuild: no existe dist/. ¿Corrió astro build?'); process.exit(1); }

// ---- 1. API ----
cpSync(join(raiz, 'api-src'), distApi, { recursive: true });

// ---- 2. Migraciones con manifiesto de integridad ----
const origenMig = join(raiz, 'db', 'migraciones');
const destinoMig = join(distApi, 'migraciones');
const manifiesto = {};
if (existsSync(origenMig)) {
  mkdirSync(destinoMig, { recursive: true });
  for (const f of readdirSync(origenMig).filter((n) => n.endsWith('.sql')).sort()) {
    const contenido = readFileSync(join(origenMig, f));
    if (!contenido.toString('utf8').trimEnd().endsWith('-- FIN')) {
      console.error(`✖ postbuild: ${f} no termina con "-- FIN" (podría estar truncado).`);
      process.exit(1);
    }
    writeFileSync(join(destinoMig, f), contenido);
    manifiesto[f] = createHash('sha256').update(contenido).digest('hex');
  }
  writeFileSync(join(destinoMig, 'MANIFEST.json'), JSON.stringify(manifiesto, null, 2));
}

// ---- 3. Version desplegada ----
let version = 'dev';
try { version = execSync('git rev-parse --short HEAD', { encoding: 'utf8' }).trim(); } catch {}
writeFileSync(join(distApi, 'VERSION'), version + '\n');

// ---- 4. CSP por página, con los hashes de sus propios scripts ----
//
// Va en un <meta http-equiv> y no en una cabecera, por una razón dura: el
// .htaccess de la raíz NO se despliega nunca —hPanel escribe ahí el selector
// de PHP y pisarlo puede hacer que el servidor sirva el código fuente en texto
// plano— así que no hay dónde poner una cabecera para el sitio institucional.
// El <meta> lo aplica el navegador igual, y tiene una ventaja: cada página
// permite EXACTAMENTE sus propios scripts y no los de las demás.
//
// Lo que el <meta> no puede expresar —frame-ancestors, report-uri— va en el
// bloque del .htaccess raíz, que pega una persona una sola vez
// (docs/deploy/htaccess-raiz-camca.txt).
//
// script-src va con HASHES y sin 'unsafe-inline': es la directiva que importa.
// style-src sí lleva 'unsafe-inline', y conviene decir por qué en vez de
// disimularlo: hay ~90 atributos style= sueltos en las páginas. Sacarlos es
// trabajo mecánico y está anotado; mientras tanto, inyección de estilo sin
// HTML de terceros es un riesgo muy menor al lado de inyección de script.
// OJO: si a style-src se le agregaran hashes, el navegador IGNORA
// 'unsafe-inline' y se rompen los 90 atributos. Es uno o lo otro.
function listarHtml(dir) {
  const salida = [];
  if (!existsSync(dir)) return salida;
  for (const n of readdirSync(dir)) {
    const p = join(dir, n);
    if (statSync(p).isDirectory()) salida.push(...listarHtml(p));
    else if (p.endsWith('.html')) salida.push(p);
  }
  return salida;
}

const CSP_BASE = [
  "default-src 'self'",
  "base-uri 'self'",
  "form-action 'self'",
  "object-src 'none'",
  // El sitio no embebe nada ajeno; las imágenes pueden venir en data: por el
  // sello de la cámara y las miniaturas.
  "img-src 'self' data: blob:",
  "font-src 'self'",
  "style-src 'self' 'unsafe-inline'",
  // El teléfono habla sólo con su propio origen. Si esto se abriera, el token
  // de Wialon podría salir del servidor por el navegador.
  "connect-src 'self'",
  "worker-src 'self'",
  "manifest-src 'self'",
  // La pagina de contacto embebe el mapa de OpenStreetMap con la direccion de
  // la base. Es una funcion real del sitio, asi que se permite ESE origen y
  // ninguno mas, en vez de abrir frame-src o sacar el mapa.
  //
  // Queda anotado el costo: el iframe le da al visitante a openstreetmap.org
  // —su IP y la pagina que estaba mirando— sin que el lo elija. Reemplazarlo
  // por una imagen estatica con un enlace lo cerraria del todo.
  "frame-src https://www.openstreetmap.org",
  "upgrade-insecure-requests",
];

// La app de certificación de Juli (public/certificados/, publicada tal cual,
// ver docs/deploy/CERTIFICADOS.md) carga sus librerías de CDN y habla con su
// Supabase y con su puente de Google Drive. Se abren ESOS orígenes, sólo en
// sus páginas, y con la versión exacta de cada librería en la ruta: un
// jsdelivr o un cdnjs entero dejaría correr cualquier paquete publicado ahí.
// Si Juli cambia una versión o el proyecto de Supabase, hay que cambiarlo acá.
const EXTRA_CERTIFICADOS = {
  'script-src': [
    'https://cdn.tailwindcss.com/3.4.16',
    'https://cdn.jsdelivr.net/npm/@supabase/supabase-js@2.45.4/',
    'https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.10/',
    'https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/',
  ],
  'connect-src': [
    'https://nplsuupltevkyhrkfbsy.supabase.co',
    // El puente de Drive es un Apps Script: /exec responde con una
    // redirección a script.googleusercontent.com.
    'https://script.google.com',
    'https://script.googleusercontent.com',
  ],
};

function politicaPara(archivo, hashes) {
  const directivas = [...CSP_BASE, "script-src 'self' " + [...hashes].sort().join(' ')];
  const rel = relative(dist, archivo).split(sep);
  if (rel[0] !== 'certificados') return directivas.join('; ');
  return directivas
    .map((d) => {
      const extra = EXTRA_CERTIFICADOS[d.split(' ')[0]];
      return extra ? `${d} ${extra.join(' ')}` : d;
    })
    .join('; ');
}

let paginas = 0;
let hashesTotales = 0;
for (const archivo of listarHtml(dist)) {
  let html = readFileSync(archivo, 'utf8');
  const hashes = new Set();
  for (const m of html.matchAll(/<script(?![^>]*\bsrc=)[^>]*>([\s\S]*?)<\/script>/g)) {
    // El navegador convierte CRLF y CR sueltos a LF antes de calcular el hash
    // (HTML, «preprocesar el flujo de entrada»). Un HTML con CRLF, como el que
    // llega de una PC con Windows, daría otro hash y su script quedaría bloqueado.
    const codigo = m[1].replace(/\r\n?/g, '\n');
    hashes.add("'sha256-" + createHash('sha256').update(codigo, 'utf8').digest('base64') + "'");
  }
  const politica = politicaPara(archivo, hashes);
  const meta = '<meta http-equiv="Content-Security-Policy" content="' +
    politica.replace(/"/g, '&quot;') + '">';

  if (!html.includes('<head>')) {
    console.error('✖ postbuild: ' + archivo + ' no tiene <head>: no se le puede poner CSP.');
    process.exit(1);
  }
  // Va lo más arriba posible: el navegador aplica la política a lo que viene
  // DESPUÉS del meta.
  html = html.replace('<head>', '<head>' + meta);
  writeFileSync(archivo, html);
  paginas++;
  hashesTotales += hashes.size;
}

// ---- 5. Manifiesto de precache del service worker ----
function listar(dir, base = dir) {
  if (!existsSync(dir)) return [];
  const salida = [];
  for (const e of readdirSync(dir)) {
    const p = join(dir, e);
    if (statSync(p).isDirectory()) salida.push(...listar(p, base));
    else salida.push('/' + relative(dist, p).split(sep).join('/'));
  }
  return salida;
}
const precache = [
  ...listar(join(dist, 'app')),
  ...listar(join(dist, '_astro')),
  ...listar(join(dist, 'fonts')),
].filter((u) => {
  // El service worker no se precachea a si mismo, build.json se lee siempre
  // fresco, y los dotfiles (.htaccess) son configuracion del servidor: el
  // navegador no tiene que pedirlos nunca, y pedirlos ensucia el precache con
  // un 403 que cuenta como fallo.
  if (u.endsWith('/sw.js') || u.endsWith('/build.json')) return false;
  if (u.startsWith('/app/tiles/')) return false;
  if (u.split('/').some((seg) => seg.startsWith('.'))) return false;
  return true;
});

const pesoBytes = precache.reduce((a, u) => {
  try { return a + statSync(join(dist, u.slice(1))).size; } catch { return a; }
}, 0);

// dist/app/ puede no existir todavia (la PWA llega en el paso 10).
mkdirSync(join(dist, 'app'), { recursive: true });

// La huella del shell: cambia si cambia CUALQUIER archivo que el service
// worker guarda, y sólo entonces. Es lo que nombra su cache y lo que hace que
// el navegador note que hay una versión nueva (ver el comentario de BUILD en
// public/app/sw.js). No es el sha del commit a propósito: un cambio que sólo
// toca la API no tiene por qué hacerle bajar la app de nuevo a cada teléfono.
const huella = createHash('sha256');
for (const u of [...precache].sort()) {
  huella.update(u + '\n');
  huella.update(readFileSync(join(dist, u.slice(1))));
}
const shell = huella.digest('hex').slice(0, 12);
writeFileSync(join(dist, 'app', 'build.json'), JSON.stringify({ version, shell, precache, bytes: pesoBytes }, null, 2));

const swRuta = join(dist, 'app', 'sw.js');
if (existsSync(swRuta)) {
  const MARCA = "const BUILD = 'dev';";
  const sw = readFileSync(swRuta, 'utf8');
  // Si la línea no está (o está dos veces), la huella no se escribiría y la
  // app dejaría de actualizarse sin que nada lo avise. Mejor que no salga el build.
  if (sw.split(MARCA).length !== 2) {
    console.error('✖ postbuild: dist/app/sw.js no tiene exactamente una línea «' + MARCA + '»: no se le puede escribir la versión.');
    process.exit(1);
  }
  writeFileSync(swRuta, sw.replace(MARCA, "const BUILD = '" + shell + "';"));
}

// Presupuesto del shell: si crece sin control, el chofer no lo baja en la base.
const MAX_MB = 4;
if (pesoBytes > MAX_MB * 1024 * 1024) {
  console.error(`✖ postbuild: el shell pesa ${(pesoBytes / 1048576).toFixed(1)} MB (tope ${MAX_MB} MB).`);
  process.exit(1);
}

// ---- 6. Asercion de integridad ----
const obligatorios = ['index.php', 'rutas.php', 'VERSION', 'lib/bootstrap.php', 'lib/Config.php', 'lib/Db.php', 'lib/Router.php'];
const faltan = obligatorios.filter((f) => !existsSync(join(distApi, f)));
if (faltan.length) {
  console.error('✖ postbuild: dist/api incompleto, falta: ' + faltan.join(', '));
  console.error('  El deploy FTP SINCRONIZA: subir esto borraría la API en producción.');
  process.exit(1);
}
const nHandlers = existsSync(join(distApi, 'handlers')) ? readdirSync(join(distApi, 'handlers')).filter((f) => f.endsWith('.php')).length : 0;
if (nHandlers === 0) { console.error('✖ postbuild: dist/api/handlers no tiene ningún handler.'); process.exit(1); }

console.log(`✔ postbuild — api(${nHandlers} handlers) · migraciones(${Object.keys(manifiesto).length}) · precache(${precache.length} archivos, ${(pesoBytes / 1024).toFixed(0)} kB) · csp(${paginas} páginas, ${hashesTotales} hashes) · build ${version} · shell ${shell}`);
