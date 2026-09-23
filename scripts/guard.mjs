#!/usr/bin/env node
// ============================================================
// Guardián de build. Corre ANTES de `astro build` y rompe la
// compilación si alguna de las reglas duras del plan se violó.
// Cada regla acá nació de una falla bloqueante concreta: no son
// preferencias de estilo, son cosas que rompen producción.
// ============================================================
import { readFileSync, existsSync, readdirSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';

const raiz = process.cwd();
const fallas = [];
const err = (regla, msg) => fallas.push({ regla, msg });

/** Lista recursiva de archivos bajo `dir` (vacía si no existe). */
function archivos(dir, filtro = () => true) {
  if (!existsSync(dir)) return [];
  const salida = [];
  for (const entrada of readdirSync(dir)) {
    const p = join(dir, entrada);
    if (statSync(p).isDirectory()) salida.push(...archivos(p, filtro));
    else if (filtro(p)) salida.push(p);
  }
  return salida;
}

// ---- R-htaccess: nunca desplegar un .htaccess a la raíz del docroot ----
// hPanel escribe ahí el selector de versión de PHP y el forzado de HTTPS.
// Pisarlo puede hacer que el servidor devuelva el CÓDIGO PHP en texto plano.
if (existsSync(join(raiz, 'public/.htaccess'))) {
  err(
    'htaccess-raiz',
    'Existe public/.htaccess. Astro lo copiaría a dist/ y el deploy FTP pisaría el .htaccess\n' +
      '    que hPanel administra (selector de PHP + HTTPS). Los headers del sitio se pegan A MANO\n' +
      '    una sola vez entre los marcadores CAMCA BEGIN/END — ver docs/deploy/htaccess-raiz-camca.txt.\n' +
      '    Los .htaccess propios van scoped: api-src/.htaccess y public/app/.htaccess.'
  );
}

// ---- R7: los scripts de cli/ son alcanzables por HTTP si no llevan guarda de SAPI ----
const GUARDA_SAPI = "php_sapi_name() !== 'cli'";
for (const f of archivos(join(raiz, 'api-src/cli'), (p) => p.endsWith('.php'))) {
  const cabeza = readFileSync(f, 'utf8').split('\n').slice(0, 12).join('\n');
  if (!cabeza.includes(GUARDA_SAPI)) {
    err('cli-sapi', `${relative(raiz, f)} no tiene la guarda de SAPI en las primeras líneas.\n` +
      `    Sin ella es ejecutable por HTTP desde /api/cli/<archivo>.php.`);
  }
}

// ---- R3: una migración truncada a medio FTP se detecta por el marcador final ----
for (const f of archivos(join(raiz, 'db/migraciones'), (p) => p.endsWith('.sql'))) {
  const txt = readFileSync(f, 'utf8').trimEnd();
  if (!txt.endsWith('-- FIN')) {
    err('migracion-fin', `${relative(raiz, f)} no termina con el marcador "-- FIN".\n` +
      `    Ese marcador es lo único que distingue un .sql completo de uno truncado a mitad de subida.`);
  }
}

// ---- Integridad de api-src: si falta una pieza, el deploy borraría la API en producción ----
if (existsSync(join(raiz, 'api-src'))) {
  for (const req of ['index.php', 'rutas.php', 'lib/bootstrap.php', 'lib/Config.php', 'lib/Db.php']) {
    if (!existsSync(join(raiz, 'api-src', req))) {
      err('api-incompleta', `Falta api-src/${req}. El sync FTP borra en destino lo que no viaja en dist/.`);
    }
  }
}

// ---- Toda ruta declarada tiene que tener su handler en disco ----
// Si falta, el router responde 503 HANDLER_AUSENTE y la ruta esta muerta sin
// que nada lo avise hasta que alguien la llama. Paso de verdad con dos rutas.
{
  const rutasPath = join(raiz, 'api-src/rutas.php');
  if (existsSync(rutasPath)) {
    const rutas = readFileSync(rutasPath, 'utf8');
    // [^']* en vez de \s*=>\s* a propósito: evita escapes, y entre 'handler'
    // y el nombre nunca hay comillas, así que es igual de preciso.
    const referidos = [...rutas.matchAll(/'handler'[^']*'([a-z_]+)'/g)].map((m) => m[1]);
    for (const h of [...new Set(referidos)]) {
      if (!existsSync(join(raiz, 'api-src/handlers', h + '.php'))) {
        err('handler-ausente', `rutas.php declara el handler '${h}' pero no existe api-src/handlers/${h}.php.
` +
          '    La ruta responderia 503 y nadie se enteraria hasta que alguien la llame.');
      }
    }
  }
}

// ---- Custodia del token de Wialon: nunca en el árbol que se publica ----
const SOSPECHOSO = /\b[0-9a-f]{64,72}\b/i;
for (const f of [
  ...archivos(join(raiz, 'src'), (p) => /\.(astro|ts|js|css)$/.test(p)),
  ...archivos(join(raiz, 'public'), (p) => /\.(js|json|webmanifest)$/.test(p) && !p.includes('vendor')),
  ...archivos(join(raiz, 'api-src'), (p) => p.endsWith('.php')),
]) {
  const txt = readFileSync(f, 'utf8');
  if (SOSPECHOSO.test(txt)) {
    err('secreto-filtrado', `${relative(raiz, f)} contiene una cadena hexadecimal de 64+ caracteres.\n` +
      `    Si es el token de Wialon, da acceso a TODA la flota y no puede viajar en el bundle.`);
  }
}

// ---- R1: la cola de salida no puede depender del módulo de sesión ----
// Si cola.js importa sesion.js, un 401 puede terminar tocando la cola. La cola es sagrada.
const cola = join(raiz, 'public/app/js/cola.js');
if (existsSync(cola) && /from\s+['"]\.\/sesion\.js['"]/.test(readFileSync(cola, 'utf8'))) {
  err('cola-sagrada', 'public/app/js/cola.js importa sesion.js. La cola tiene que ser independiente\n' +
    '    de la sesión: si el PIN vence o el refresh falla, no se toca ni un evento (R1).');
}

// ---- La app no puede quedar embebible en un marco ajeno ----
// /app/ tiene el login por PIN y la captura de firma del cliente: dentro de un
// iframe ajeno, alguien superpone su propia interfaz encima y cosecha PIN o
// firmas. La protección TIENE que ir como cabecera: el navegador IGNORA
// frame-ancestors cuando la política viene en un <meta>, y X-Frame-Options no
// se puede expresar por meta en absoluto. Por eso esto no lo cubre el <meta>
// que escribe postbuild, y por eso esta regla existe.
for (const rel of ['public/app/.htaccess', 'api-src/.htaccess']) {
  const f = join(raiz, rel);
  if (!existsSync(f)) { err('sin-htaccess', `Falta ${rel}.`); continue; }
  const txt = readFileSync(f, 'utf8');
  if (!/frame-ancestors\s+'none'/.test(txt)) {
    err('embebible', `${rel} no declara frame-ancestors 'none' como cabecera.\n` +
      `    Sin eso la pantalla se puede embeber en un marco ajeno, y el <meta> NO alcanza.`);
  }
  if (!/X-Frame-Options["\s]+.*DENY/i.test(txt)) {
    err('embebible', `${rel} no declara X-Frame-Options DENY.`);
  }
}

// ---- El estilo suelto no puede seguir creciendo ----
// style-src conserva 'unsafe-inline' por estos atributos, y mientras existan
// la CSP de estilo es decorativa. Migrarlos a clases es deuda anotada; lo que
// esta regla impide es que la cuenta AUMENTE mientras tanto, que es como una
// deuda pasa de temporal a permanente.
{
  const TOPE = 51;
  let cuenta = 0;
  const archivos = [
    ...archivos_(join(raiz, 'src'), (p) => p.endsWith('.astro')),
    ...archivos_(join(raiz, 'public/app/js'), (p) => p.endsWith('.js')),
  ];
  for (const f of archivos) cuenta += (readFileSync(f, 'utf8').match(/\sstyle="/g) ?? []).length;
  if (cuenta > TOPE) {
    err('estilo-suelto', `Hay ${cuenta} atributos style= sueltos y el tope es ${TOPE}.\n` +
      `    Cada uno obliga a mantener 'unsafe-inline' en style-src. Si agregaste uno,\n` +
      `    sacá otro o movelo a una clase; el tope sólo puede BAJAR.`);
  }
}
function archivos_(dir, filtro) { return existsSync(dir) ? archivos(dir, filtro) : []; }

// ---- Ningún diálogo nativo en la app de campo ----
// alert(), confirm() y prompt() congelan el hilo del navegador entero: nada
// responde hasta que alguien toque el botón del sistema. En un teléfono con
// guantes, al sol y con la app en modo standalone eso es peor que inútil, y
// además el diálogo del sistema no tiene lugar para decir CUÁL parada falta ni
// que la cola no se borra. Los tres estaban en producción.
// promptInstalar.prompt() NO cuenta: es la API de instalación de PWA.
for (const f of archivos(join(raiz, 'public/app/js'), (p) => p.endsWith('.js'))) {
  const txt = readFileSync(f, 'utf8')
    .replace(/\/\*[\s\S]*?\*\//g, ' ')
    .replace(/^\s*\/\/.*$/gm, ' ');
  const m = txt.match(/(^|[^.\w])(alert|confirm|prompt)\s*\(/m);
  if (m) {
    err('dialogo-nativo', `${relative(raiz, f)} llama a ${m[2]}(). Congela el hilo entero del\n` +
      `    navegador y no puede decir qué falta. Va un aviso en la pantalla, con role="alert".`);
  }
}

// ---- Clases de la app que nadie define ----
// Dos bugs reales salieron de aca: .app-barra-inner estaba estilada y no
// existia en el HTML (la barra no se centraba en escritorio), y el boton
// "Deshacer" pedia .ancho cuando el modificador se llama .app-btn--ancho (se
// quedaba angosto en un monitor). Los dos son invisibles: no rompen nada,
// solo se ven mal, y por eso sobreviven meses.
{
  // De un .astro se toma SOLO lo que hay adentro de <style>. Sacarle los
  // comentarios al archivo entero no funciona: un atributo como
  // accept="image/*" abre un comentario que se come la hoja de estilos hasta
  // el proximo */, y entonces el guard da por indefinida media app.
  const soloCss = (texto, esAstro) => {
    const fuente = esAstro
      ? [...texto.matchAll(/<style[^>]*>([\s\S]*?)<\/style>/g)].map((m) => m[1]).join('\n')
      : texto;
    // Una frase con un punto pegado a una palabra alcanzaria para dar por
    // definida una clase que no existe.
    return fuente.replace(/\/\*[\s\S]*?\*\//g, ' ');
  };

  const css = [
    ...archivos(join(raiz, 'src/styles'), (p) => p.endsWith('.css')),
    ...archivos(join(raiz, 'src/pages/app'), (p) => p.endsWith('.astro')),
    ...archivos(join(raiz, 'src/layouts'), (p) => p.endsWith('.astro')),
  ].map((p) => soloCss(readFileSync(p, 'utf8'), p.endsWith('.astro'))).join('\n');

  const definidas = new Set((css.match(/\.[a-z][a-z0-9_-]*/gi) ?? []).map((c) => c.slice(1)));

  // Sin lista blanca de prefijos a proposito: la primera version filtraba por
  // prefijo conocido y por eso dejaba pasar exactamente el caso que la motivo
  // (una clase inventada como .ancho). /app/ no carga mas CSS que este, asi que
  // toda clase que use tiene que estar definida aca.

  const usadas = new Map();
  for (const p of [
    ...archivos(join(raiz, 'public/app/js'), (x) => x.endsWith('.js')),
    ...archivos(join(raiz, 'src/pages/app'), (x) => x.endsWith('.astro')),
    ...archivos(join(raiz, 'src/layouts'), (x) => x.endsWith('.astro')),
  ]) {
    const txt = readFileSync(p, 'utf8');
    for (const m of txt.matchAll(/class(?:Name)?\s*=\s*["'`]([^"'`]+)["'`]/g)) {
      for (const c of m[1].split(/\s+/).filter(Boolean)) {
        // Las clases armadas por interpolacion no se pueden verificar en estatico.
        if (!c.includes('{') && !c.includes('$')) usadas.set(c, relative(raiz, p));
      }
    }
  }

  for (const [clase, donde] of usadas) {
    if (!definidas.has(clase)) {
      err('clase-sin-css', `${donde} usa la clase ".${clase}" y ningun CSS la define.\n` +
        `    No rompe el build: simplemente se ve mal y nadie se entera.`);
    }
  }
}

// ---- Resultado ----
if (fallas.length) {
  console.error(`\n✖ guard.mjs — ${fallas.length} regla(s) violada(s), el build no sale:\n`);
  for (const { regla, msg } of fallas) console.error(`  [${regla}] ${msg}\n`);
  process.exit(1);
}
console.log('✔ guard.mjs — reglas duras OK');
