// ============================================================
// Despliega dist/ en el PREPROD (preprod.camcasoluciones.com.ar) por SSH.
//
// No es publicar.mjs: aquél publica en la rama `deploy`, que es PRODUCCIÓN.
// Esto no toca git, ni la rama deploy, ni nada de producción: empaqueta dist/,
// lo sube por scp y lo extrae en el docroot del subdominio. La base, el
// camca_priv y lo que hPanel haya escrito en el .htaccess raíz no se tocan.
//
//   node tools/desplegar_preprod.mjs                 build + sube + extrae + verifica
//   node tools/desplegar_preprod.mjs --sin-build     usa el dist/ que ya está
//   node tools/desplegar_preprod.mjs --verificar     sólo las comprobaciones por HTTP
//   --subir-sembrador                                además deja tools/sembrar_preprod.php en camca_tools/ (no lo corre)
//
// Entorno:
//   CAMCA_SSH           host de ~/.ssh/config, igual que publicar.mjs
//   CAMCA_PREPROD_DIR   carpeta del subdominio bajo el home (domains/preprod.camcasoluciones.com.ar)
//   CAMCA_PREPROD_URL   dirección pública (https://preprod.camcasoluciones.com.ar)
//   CAMCA_PREPROD_PHP   PHP de la consola del servidor (/opt/alt/php83/usr/bin/php)
//
// En el servidor, después de extraer, robots.txt pasa a «Disallow: /», se
// borran los sitemaps y el .htaccess raíz recibe UNA vez el bloque noindex.
// Así dist/ es byte a byte lo que iría a producción, y el preprod no compite
// con el sitio real en Google.
//
// Se niega si hay cambios sin commitear: lo desplegado tiene que ser un commit.
//
// Antes del build le pregunta al servidor, sin escribir nada, si el sitio del
// preprod existe y está donde tiene que estar. Si no, dice qué encontró y no
// sube nada (ver prevuelo()).
// ============================================================

import fs from 'node:fs';
import path from 'node:path';
import { execSync, spawnSync } from 'node:child_process';

const RAIZ = process.cwd();
const sh = (c, opts = {}) => execSync(c, { cwd: RAIZ, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'], ...opts }).trim();
const tiene = (bandera) => process.argv.includes(bandera);
const morir = (msg) => { console.error(msg); process.exit(1); };

const DIR = process.env.CAMCA_PREPROD_DIR || 'domains/preprod.camcasoluciones.com.ar';
const URL_PREPROD = (process.env.CAMCA_PREPROD_URL || 'https://preprod.camcasoluciones.com.ar').replace(/\/+$/, '');
const PHP = process.env.CAMCA_PREPROD_PHP || '/opt/alt/php83/usr/bin/php';

// La guarda que importa: este script sólo sabe escribir en un subdominio
// «preprod.». Con cualquier otro destino no hace nada, ni siquiera el build.
if (!/^domains\/preprod\.[a-z0-9.-]+$/.test(DIR)) morir(`CAMCA_PREPROD_DIR tiene que ser domains/preprod.<dominio>, y «${DIR}» no lo es. Esto no despliega en ningún otro lado.`);
if (!/^https:\/\/preprod\.[a-z0-9.-]+$/.test(URL_PREPROD)) morir(`CAMCA_PREPROD_URL tiene que ser https://preprod.<dominio>, y «${URL_PREPROD}» no lo es.`);
if (!/^[\w./-]+$/.test(PHP)) morir('CAMCA_PREPROD_PHP no es una ruta.');

function servidorSsh() {
  const archivo = path.join(RAIZ, 'node_modules', '.camca-deploy', 'ssh.txt');
  const host = process.env.CAMCA_SSH || (fs.existsSync(archivo) ? fs.readFileSync(archivo, 'utf8').trim() : '');
  if (!host) morir('Falta el servidor: CAMCA_SSH=<host de ~/.ssh/config> o node_modules/.camca-deploy/ssh.txt');
  if (!/^[\w.@-]+$/.test(host)) morir('CAMCA_SSH no es un nombre de host.');
  return host;
}

// Config::candidatos() sube 7 niveles desde api/lib buscando camca_priv. El
// tercero es el del propio preprod, al lado de public_html. Cualquier otro que
// exista en el camino es una configuración ajena: los dos de más adentro la
// taparían siempre, y los de más afuera, mientras el preprod no esté instalado.
const PRIV_AJENOS = '"$W/api/camca_priv" "$W/camca_priv" "$HOME/domains/camca_priv" "$HOME/camca_priv" /home/camca_priv /camca_priv';

// ------------------------------------------------------------
// Prevuelo en el servidor. Sólo lee, y va antes del build: si el sitio todavía
// no existe, o existe en el lugar equivocado, no se sube nada.
//
// En hPanel hay dos maneras de crear «preprod.<dominio>» y sólo una sirve:
//   Sitios web → Añadir sitio web      ~/domains/preprod.<dominio>/public_html
//   Dominios → Subdominios             ~/domains/<dominio>/public_html/preprod
// La segunda lo deja DENTRO del sitio real: desde ahí el preprod encontraría el
// camca_priv de producción y trabajaría sobre su base.
// ------------------------------------------------------------
function prevuelo(ssh) {
  const guion = [
    'set -u',
    'W="$HOME/$DIR/public_html"',
    'if [ ! -d "$W" ]; then',
    '  P="$HOME/domains/${DIR#domains/preprod.}/public_html/preprod"',
    '  if [ -d "$P" ]; then echo "ADENTRO $P"; else echo "FALTA $W"; fi',
    '  exit 0',
    'fi',
    '[ "$(readlink -f "$W")" = "$W" ] || { echo "ENLACE $(readlink -f "$W")"; exit 0; }',
    'for c in ' + PRIV_AJENOS + '; do',
    '  if [ -e "$c" ]; then echo "PRIV $c"; exit 0; fi',
    'done',
    'echo "OK $W"',
    '',
  ].join('\n');
  let salida;
  try {
    salida = execSync(`ssh ${ssh} "DIR=${DIR} bash -s"`, { cwd: RAIZ, input: guion, encoding: 'utf8', stdio: ['pipe', 'pipe', 'pipe'] }).trim();
  } catch (e) {
    morir(`No se pudo consultar el servidor por SSH (${ssh}):\n` + String(e.stderr || e.message).trim());
  }
  const [caso, ...resto] = (salida.split('\n').pop() ?? '').split(' ');
  const dato = resto.join(' ');
  const sitio = DIR.replace(/^domains\//, '');
  if (caso === 'OK') { console.log('Servidor: el sitio del preprod existe (' + dato + ').'); return; }
  if (caso === 'FALTA') {
    morir(`El sitio del preprod todavía no existe en el servidor: no está ${dato}.\n` +
      `Se crea en hPanel como SITIO WEB aparte: Sitios web → Añadir sitio web → PHP/HTML vacío → usar un dominio existente → ${sitio}\n` +
      'No por «Dominios → Subdominios», que lo deja dentro del sitio principal. Ver docs/deploy/PREPROD.md §1.\n' +
      'No se subió nada.');
  }
  if (caso === 'ADENTRO') {
    morir(`El subdominio se creó con «Dominios → Subdominios» y quedó DENTRO del sitio principal: ${dato}\n` +
      'Desde ahí el preprod leería la configuración y la base de producción. No se despliega.\n' +
      `En hPanel: borrar ese subdominio y agregar ${sitio} como sitio web aparte (docs/deploy/PREPROD.md §1).\n` +
      'No se subió nada.');
  }
  if (caso === 'ENLACE') morir(`El docroot del preprod no es una carpeta propia sino un enlace a ${dato}. No se despliega.`);
  if (caso === 'PRIV') morir(`Hay un camca_priv en ${dato}: el preprod usaría esa configuración. No se despliega.`);
  morir('El servidor contestó algo inesperado al prevuelo:\n' + salida);
}

// ------------------------------------------------------------
// Comprobaciones por HTTP. Todas de sólo lectura.
// ------------------------------------------------------------
async function pedir(url) {
  try {
    const r = await fetch(url, { redirect: 'manual', signal: AbortSignal.timeout(20000) });
    return { estado: r.status, cabeceras: r.headers, cuerpo: await r.text() };
  } catch (e) {
    return { estado: 0, cabeceras: new Headers(), cuerpo: String(e.cause?.code ?? e.message) };
  }
}

async function verificar(sha) {
  let fallas = 0;
  const ok = (cond, texto, extra = '') => { console.log((cond ? '  ok     ' : '  FALLA  ') + texto + (extra ? '   ' + extra : '')); if (!cond) fallas++; };
  const json = (r) => { try { return JSON.parse(r.cuerpo); } catch { return null; } };
  console.log('\nVerificación de ' + URL_PREPROD);

  const salud = await pedir(URL_PREPROD + '/api/v1/health');
  const instalar = await pedir(URL_PREPROD + '/api/v1/instalar');
  const instalado = salud.estado === 200;
  if (salud.estado === 0) {
    // Un sitio recién agregado en hPanel tarda en tener nombre y certificado.
    console.log(`  El sitio no contesta (${salud.cuerpo}). Si se acaba de agregar en hPanel, el nombre y el certificado`);
    console.log('  pueden tardar unos minutos: lo desplegado no se pierde, se vuelve a comprobar con --verificar.');
  }
  if (instalado) {
    ok(json(salud)?.datos?.build === sha, 'la API responde con el build desplegado', `build ${json(salud)?.datos?.build ?? '?'} (esperado ${sha})`);
    ok(instalar.estado === 404, 'el instalador está apagado', 'HTTP ' + instalar.estado);
  } else {
    // Sin instalar, lo único correcto es 503 CONFIG_AUSENTE. Un 200 acá querría
    // decir que el preprod encontró un camca_priv ajeno y está usando su base.
    // Si el cuerpo del 503 no llega como JSON (una CDN puede reemplazarlo por
    // su propia página), alcanza con el código: el instalador, que contesta
    // 200, confirma abajo que no hay nada instalado.
    const codigo = json(salud)?.error?.codigo;
    ok(salud.estado === 503 && (codigo === 'CONFIG_AUSENTE' || json(salud) === null), 'la API está desplegada y todavía sin instalar', `HTTP ${salud.estado} ${codigo ?? '(sin cuerpo JSON)'}`);
    const d = json(instalar)?.datos;
    ok(instalar.estado === 200 && d?.instalado === false && d?.php_ok === true && d?.destino_escribible === true,
      'el instalador está listo', d ? `PHP ${d.php} · sodium ${d.extensiones?.sodium ? 'sí' : 'NO (sin certificación ni facturación)'} · carpeta privada ${d.destino_escribible ? 'escribible' : 'NO escribible'}` : 'HTTP ' + instalar.estado);
  }
  ok(/noindex/i.test(salud.cabeceras.get('x-robots-tag') ?? ''), 'la API no se indexa');

  for (const ruta of ['/', '/app/']) {
    const r = await pedir(URL_PREPROD + ruta);
    ok(r.estado === 200 && /noindex/i.test(r.cabeceras.get('x-robots-tag') ?? ''), `${ruta} responde y lleva X-Robots-Tag: noindex`, `HTTP ${r.estado} · ${r.cabeceras.get('x-robots-tag') ?? 'sin cabecera'}`);
  }
  const robots = await pedir(URL_PREPROD + '/robots.txt');
  ok(robots.estado === 200 && /^User-agent: \*\s+Disallow: \/\s*$/.test(robots.cuerpo), 'robots.txt prohíbe todo', robots.cuerpo.trim().replace(/\s+/g, ' ').slice(0, 60));
  ok((await pedir(URL_PREPROD + '/sitemap-index.xml')).estado === 404, 'no hay sitemap');
  const build = json(await pedir(URL_PREPROD + '/app/build.json'));
  ok(build?.version === sha, 'la app es la del build desplegado', `build.json ${build?.version ?? '?'}`);
  // 404 cuando contesta el front controller; 403 donde hay un «Require all
  // denied» propio (api/cli y api/lib llevan el suyo, y así contesta
  // producción). Las dos quieren decir lo mismo: no se sirve.
  for (const ruta of ['/api/cli/gps_poll.php', '/api/lib/Config.php', '/api/instalar.sha256', '/api/migraciones/MANIFEST.json']) {
    const r = await pedir(URL_PREPROD + ruta);
    ok(r.estado === 404 || r.estado === 403, `${ruta} no se sirve`, 'HTTP ' + r.estado);
  }

  // Producción no se tocó: sólo se informa qué build tiene.
  const prod = json(await pedir('https://camcasoluciones.com.ar/api/v1/health'));
  console.log('\nProducción (sólo se mira): build ' + (prod?.datos?.build ?? 'sin respuesta'));
  if (!instalado && fallas === 0) console.log(`\nFalta instalar: ${URL_PREPROD}/app/instalar/ (token de instalación, la base del preprod y un administrador).`);
  console.log(fallas === 0 ? '\nTODO VERDE' : `\n${fallas} FALLAS`);
  return fallas === 0;
}

// ------------------------------------------------------------
const sucio = sh('git status --porcelain --untracked-files=no');
if (sucio && !tiene('--verificar')) morir('Hay cambios sin commitear:\n' + sucio + '\nLo desplegado tiene que ser un commit.');
const sha = sh('git rev-parse --short HEAD');
if (!/^[0-9a-f]{7,40}$/.test(sha)) morir('No se pudo leer el commit actual.');

// Sin process.exit() después de un fetch: en Windows, Node aborta con una
// aserción de libuv («UV_HANDLE_CLOSING», salida 127) si se lo corta con
// conexiones todavía cerrándose. Se anota el código y el proceso termina solo.
if (tiene('--verificar')) process.exitCode = (await verificar(sha)) ? 0 : 1;
else await desplegar();

async function desplegar() {
  const ssh = servidorSsh();
  prevuelo(ssh);

  if (!tiene('--sin-build')) {
    console.log('Build de ' + sha + ' (' + sh('git rev-parse --abbrev-ref HEAD') + ')…');
    execSync('npm run build', { cwd: RAIZ, stdio: 'inherit' });
  }
  const dist = path.join(RAIZ, 'dist');
  const version = fs.existsSync(path.join(dist, 'api', 'VERSION')) ? fs.readFileSync(path.join(dist, 'api', 'VERSION'), 'utf8').trim() : '';
  if (version !== sha) morir(`dist/ es del build ${version || '(ninguno)'} y HEAD es ${sha}: corré sin --sin-build.`);
  if (fs.existsSync(path.join(dist, '.htaccess'))) morir('dist/.htaccess pisaría el de hPanel: no se despliega.');
  for (const f of ['index.html', 'app/index.html', 'app/instalar/index.html', 'app/build.json', 'api/index.php', 'api/rutas.php', 'api/.htaccess', 'api/cli/migrar.php', 'api/migraciones/MANIFEST.json', 'api/instalar.sha256']) {
    if (!fs.existsSync(path.join(dist, f))) morir('Falta dist/' + f + ': el build está incompleto.');
  }
  // Un .sql con CRLF tiene otro sha256 que el mismo archivo en LF: la base
  // instalada con ese build rechazaría el siguiente con «cambió DESPUÉS de
  // aplicarse». Pasa cuando el clon se bajó con core.autocrlf=true.
  for (const f of fs.readdirSync(path.join(dist, 'api', 'migraciones'))) {
    if (f.endsWith('.sql') && fs.readFileSync(path.join(dist, 'api', 'migraciones', f)).includes(13)) {
      morir(`dist/api/migraciones/${f} tiene fin de línea CRLF: los hashes de MANIFEST.json no serían los de producción. Ver .gitattributes.`);
    }
  }

  // Empaquetado y subida. Rutas relativas a propósito: tar y scp leen «C:\…»
  // como «host C», y con relativas no hay dos puntos.
  const temporal = path.join('node_modules', '.camca-deploy');
  fs.mkdirSync(path.join(RAIZ, temporal), { recursive: true });
  for (const viejo of fs.readdirSync(path.join(RAIZ, temporal))) if (/^preprod-.*\.tgz$/.test(viejo)) fs.rmSync(path.join(RAIZ, temporal, viejo), { force: true });
  const paquete = `node_modules/.camca-deploy/preprod-${sha}.tgz`;
  if (spawnSync('tar', ['-czf', paquete, '-C', 'dist', '.'], { cwd: RAIZ, stdio: 'inherit' }).status !== 0) morir('No se pudo empaquetar dist/.');
  console.log(`Paquete: ${paquete} (${Math.round(fs.statSync(path.join(RAIZ, paquete)).size / 1024)} kB)`);

  const correr = (c, opts = {}) => execSync(c, { cwd: RAIZ, stdio: 'inherit', ...opts });
  correr(`ssh ${ssh} "mkdir -p ~/camca-preprod && chmod 700 ~/camca-preprod"`);
  correr(`scp -q "${paquete}" ${ssh}:camca-preprod/build-${sha}.tgz`);
  correr(`scp -q tools/preprod_admin.php ${ssh}:camca-preprod/preprod_admin.php`);

  // El bloque remoto viaja por la entrada estándar y con LF: bash no corre un
  // script con \r.
  const remoto = [
    'set -eu',
    'W="$HOME/$DIR/public_html"',
    'A="$HOME/camca-preprod"',
    'case "$DIR" in domains/preprod.*) ;; *) echo "Destino inesperado: $DIR"; exit 1 ;; esac',
    '[ -d "$W" ] || { echo "No existe $W: falta agregar el sitio del preprod en hPanel (docs/deploy/PREPROD.md, punto 1)."; exit 1; }',
    '[ "$(readlink -f "$W")" = "$W" ] || { echo "Docroot inesperado: $(readlink -f "$W")"; exit 1; }',
    '# El único camca_priv que puede existir en el camino es el del propio preprod,',
    '# al lado de public_html (ver PRIV_AJENOS). Se vuelve a mirar acá, justo antes',
    '# de escribir: el prevuelo pudo haber corrido hace rato.',
    'for c in ' + PRIV_AJENOS + '; do',
    '  if [ -e "$c" ]; then echo "Hay un camca_priv en $c: el preprod usaría esa configuración. No se despliega."; exit 1; fi',
    'done',
    '[ -f "$A/build-$SHA.tgz" ] || { echo "Falta $A/build-$SHA.tgz"; exit 1; }',
    'pausa=0',
    'if [ -f "$W/api/MANTENIMIENTO" ] && grep -q "^PAUSA" "$W/api/MANTENIMIENTO"; then pausa=1; fi',
    'if [ -f "$W/.htaccess" ]; then cp -p "$W/.htaccess" "$A/htaccess-antes-$(date -u +%Y%m%d-%H%M%S).txt"; fi',
    '# El docroot queda igual al build. Se conservan el .htaccess (lo administra',
    '# hPanel) y .well-known (la validación del certificado).',
    'find "$W" -mindepth 1 -maxdepth 1 ! -name .htaccess ! -name .well-known -exec rm -rf {} +',
    'mkdir -p "$W/api"',
    'echo "Deploy preprod $SHA" > "$W/api/MANTENIMIENTO"',
    'tar -xzf "$A/build-$SHA.tgz" -C "$W"',
    '# Un tar hecho en Windows puede traer modos 666/777.',
    'find "$W" -type d -exec chmod 755 {} +',
    'find "$W" -type f -exec chmod 644 {} +',
    'printf "User-agent: *\\nDisallow: /\\n" > "$W/robots.txt"',
    'rm -f "$W"/sitemap-*.xml',
    'if ! grep -q "CAMCA PREPROD BEGIN" "$W/.htaccess" 2>/dev/null; then',
    '  {',
    '    echo ""',
    '    echo "# === CAMCA PREPROD BEGIN - no borrar esta marca ==="',
    '    echo "# El preprod no se indexa: competiria con el sitio real en Google."',
    '    echo "<IfModule mod_headers.c>"',
    '    echo "  Header always set X-Robots-Tag \\"noindex, nofollow\\""',
    '    echo "</IfModule>"',
    '    echo "# === CAMCA PREPROD END ==="',
    '  } >> "$W/.htaccess"',
    'fi',
    'if [ "$pausa" = 1 ]; then',
    '  echo "PAUSA (conservada tras el deploy $SHA)" > "$W/api/MANTENIMIENTO"',
    'else',
    '  rm -f "$W/api/MANTENIMIENTO"',
    '  if [ -f "$HOME/$DIR/camca_priv/INSTALADO" ]; then',
    '    if [ -x "$PHP" ]; then "$PHP" "$W/api/cli/migrar.php" || echo "AVISO: migrar.php terminó con error. Revisar antes de usar el preprod."',
    '    else echo "AVISO: no existe $PHP. Las migraciones quedan para el cron."; fi',
    '  fi',
    'fi',
    'ls -1t "$A"/build-*.tgz 2>/dev/null | tail -n +4 | xargs -r rm -f',
    'ls -1t "$A"/htaccess-antes-*.txt 2>/dev/null | tail -n +6 | xargs -r rm -f',
    'echo "Desplegado en $W: build $(cat "$W/api/VERSION")"',
    '',
  ].join('\n');
  correr(`ssh ${ssh} "SHA=${sha} DIR=${DIR} PHP=${PHP} bash -s"`, { input: remoto, stdio: ['pipe', 'inherit', 'inherit'] });

  if (tiene('--subir-sembrador')) {
    if (!fs.existsSync(path.join(RAIZ, 'tools', 'sembrar_preprod.php'))) morir('No existe tools/sembrar_preprod.php.');
    correr(`ssh ${ssh} "mkdir -p ~/${DIR}/camca_tools && chmod 700 ~/${DIR}/camca_tools"`);
    correr(`scp -q tools/sembrar_preprod.php ${ssh}:${DIR}/camca_tools/sembrar_preprod.php`);
    console.log(`Sembrador subido a ~/${DIR}/camca_tools/ (no se corrió). Ver docs/deploy/PREPROD.md.`);
  }

  process.exitCode = (await verificar(sha)) ? 0 : 1;
}
