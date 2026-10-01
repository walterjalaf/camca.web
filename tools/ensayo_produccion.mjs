// ============================================================
// Ensayo de la puesta en producción, de punta a punta (cierre, F4.6).
//
// Lo que va a pasar en camcasoluciones.com.ar la primera semana, en orden y
// desde CERO: una base vacía y una carpeta privada vacía, el servidor PHP
// sirviendo dist/ como lo va a servir Hostinger, y cuatro navegadores (la
// dirección, el teléfono del chofer, un tercero que escanea el QR y el
// cliente):
//
//   1. el sitio institucional, con «Ingresar» que lleva a la plataforma;
//   2. la instalación por la pantalla, con el token;
//   3. la dirección entra desde el sitio y da de alta al chofer;
//   4. el chofer activa su teléfono con el código y trabaja SIN SEÑAL;
//   5. vuelve la señal: sube todo;
//   6. la oficina verifica, emite el remito y lo certifica;
//   7. un tercero verifica el papel escaneando el QR;
//   8. la disposición de efluentes del día, trazada;
//   9. el cliente entra al portal desde el sitio y ve su remito.
//
// Uso:
//   npm run build
//   CAMCA_PRIV=/ruta/a/camca_priv  node tools/ensayo_produccion.mjs
// (CAMCA_PRIV sólo para saber cómo entrar a MariaDB: el ensayo arma su propia
// carpeta privada VACÍA y una base VACÍA.)
// ============================================================

import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import crypto from 'node:crypto';
import { execSync, spawn, spawnSync } from 'node:child_process';
import jsQR from 'jsqr';

const RAIZ = process.cwd();
const DIST = path.join(RAIZ, 'dist');
const SALIDA = process.env.SALIDA_UI ?? path.join(RAIZ, 'node_modules', '.camca-capturas');
fs.mkdirSync(SALIDA, { recursive: true });
if (!fs.existsSync(path.join(DIST, 'api', 'index.php'))) { console.error('Falta dist/api. Corré primero:  npm run build'); process.exit(1); }
if (!process.env.CAMCA_PRIV) { console.error('Falta CAMCA_PRIV (sólo para el acceso a MariaDB).'); process.exit(1); }

let fallas = 0;
const ok = (c, t, x = '') => { console.log((c ? '  ok   ' : '  FALLA') + '  ' + t + (x ? '   ' + x : '')); if (!c) fallas++; };
const titulo = (t) => console.log('\n' + t);
const esperar = (ms) => new Promise((r) => setTimeout(r, ms));

const PHP = (() => {
  for (const c of [process.env.PHP_BIN, 'php', 'C:/xampphp/php/php.exe', 'C:/xampp/php/php.exe'].filter(Boolean)) {
    try { if (execSync(`"${c}" -r "echo (int) extension_loaded('pdo_mysql');"`, { encoding: 'utf8' }).trim() === '1') return c; } catch { /* siguiente */ }
  }
  console.error('No encontré un PHP con pdo_mysql.'); process.exit(1);
})();
const PHP_ARGS = (() => {
  try {
    if (execSync(`"${PHP}" -r "echo (int) extension_loaded('sodium');"`, { encoding: 'utf8' }).trim() === '1') return [];
    execSync(`"${PHP}" -d extension=sodium -r "exit(extension_loaded('sodium') ? 0 : 1);"`, { stdio: 'ignore' });
    return ['-d', 'extension=sodium'];
  } catch { console.error('El ensayo necesita sodium: sin firma no hay certificación.'); process.exit(1); }
})();
async function cargarChromium() {
  let g = null;
  try { g = execSync('npm root -g').toString().trim(); } catch { /* sin npm global */ }
  for (const nombre of ['playwright', 'playwright-core']) {
    for (const base of [RAIZ, g, g && path.join(g, '@playwright', 'mcp')].filter(Boolean)) {
      // `npm root -g` ya ES un node_modules: ahí el paquete está directo.
      const p = [path.join(base, 'node_modules', nombre, 'index.js'), path.join(base, nombre, 'index.js')].find((c) => fs.existsSync(c));
      if (p) { const m = await import('file:///' + p.split(path.sep).join('/')); return (m.default ?? m).chromium; }
    }
  }
  console.error('Falta Playwright.'); process.exit(1);
}

// ---------------------------------------------------------------- cero
titulo('0. Desde cero: base vacía, carpeta privada vacía');
const BASE = 'camca_ensayo_produccion';
const PRIV = path.join(os.tmpdir(), 'camca_ensayo_' + process.pid).split(path.sep).join('/');
fs.rmSync(PRIV, { recursive: true, force: true });
fs.mkdirSync(PRIV, { recursive: true });
const origen = process.env.CAMCA_PRIV.split(path.sep).join('/');
const sql = (q) => {
  const f = path.join(os.tmpdir(), 'camca_ensayo_sql_' + process.pid + '.php');
  fs.writeFileSync(f, `<?php $c = require '${origen}/config.php'; $d = $c['db'];
    $p = new PDO('mysql:host=' . $d['host'] . ';charset=utf8mb4', $d['usuario'], $d['clave'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $s = $p->query(${JSON.stringify(q)}); echo json_encode(['db' => $d, 'filas' => $s && $s->columnCount() ? $s->fetchAll(PDO::FETCH_ASSOC) : []]);`);
  const r = spawnSync(PHP, [f], { encoding: 'utf8' });
  fs.rmSync(f, { force: true });
  return JSON.parse(r.stdout);
};
const acceso = sql(`DROP DATABASE IF EXISTS \`${BASE}\``).db;
sql(`CREATE DATABASE \`${BASE}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci`);
ok(fs.readdirSync(PRIV).length === 0, 'base y carpeta privada vacías', PRIV);

const TOKEN = 'CAMCA-ENSAY-OPROD-UCCIO-N0000-11111-22222';
const PUERTO = 9100 + Math.floor(Math.random() * 80);
const URL_BASE = 'http://127.0.0.1:' + PUERTO;
const distFw = DIST.split(path.sep).join('/');
const router = path.join(os.tmpdir(), 'camca_ensayo_router_' + process.pid + '.php');
fs.writeFileSync(router, `<?php
$u = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (str_starts_with($u, '/api/')) { $_SERVER['SCRIPT_NAME'] = '/api/index.php'; require '${distFw}/api/index.php'; return true; }
$f = '${distFw}' . $u;
if (is_dir($f)) $f = rtrim($f, '/') . '/index.html';
if (!is_file($f) && is_file($f . '.html')) $f .= '.html';
if (is_file($f)) {
  $mime = ['html' => 'text/html; charset=utf-8', 'js' => 'text/javascript; charset=utf-8', 'css' => 'text/css; charset=utf-8',
    'json' => 'application/json; charset=utf-8', 'webmanifest' => 'application/manifest+json', 'svg' => 'image/svg+xml',
    'png' => 'image/png', 'jpg' => 'image/jpeg', 'woff2' => 'font/woff2', 'webp' => 'image/webp', 'xml' => 'application/xml'][strtolower(pathinfo($f, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
  header('Content-Type: ' . $mime);
  if (str_ends_with($f, 'sw.js')) header('Service-Worker-Allowed: /app/');
  readfile($f);
  return true;
}
http_response_code(404); echo 'no'; return true;
`);
const servidor = spawn(PHP, [...PHP_ARGS, '-S', '127.0.0.1:' + PUERTO, '-t', DIST, router], {
  env: { ...process.env, CAMCA_PRIV: PRIV, CAMCA_INSTALAR_SHA256: crypto.createHash('sha256').update(TOKEN).digest('hex'), PHP_CLI_SERVER_WORKERS: '4' },
  stdio: ['ignore', 'pipe', 'pipe'],
});
const logServidor = [];
servidor.stdout.on('data', (d) => logServidor.push(String(d)));
servidor.stderr.on('data', (d) => logServidor.push(String(d)));
let vivo = false;
// El cuerpo se lee hasta el final. Con sólo mirar el estado, la portada (que
// pesa decenas de kB) queda a medio leer; `php -S` cierra la conexión, y Node
// 24 se cae con un assert interno de su cliente HTTP en vez de seguir.
for (let i = 0; i < 40 && !vivo; i++) {
  await esperar(250);
  try { const r = await fetch(URL_BASE + '/'); await r.arrayBuffer(); vivo = r.status === 200; } catch { /* todavía no */ }
}
ok(vivo, 'el servidor sirve dist/ como lo va a servir Hostinger', URL_BASE);
if (!vivo) { console.log(logServidor.join('')); servidor.kill(); process.exit(1); }
const php = (cuerpo) => {
  const f = path.join(PRIV, 'ensayo_' + Math.random().toString(36).slice(2) + '.php');
  fs.writeFileSync(f, "<?php\nrequire '" + distFw + "/api/lib/bootstrap.php';\n" + cuerpo + '\n');
  const r = spawnSync(PHP, [...PHP_ARGS, f], { encoding: 'utf8', env: { ...process.env, CAMCA_PRIV: PRIV } });
  fs.rmSync(f, { force: true });
  const s = (r.stdout || '').trim();
  try { return JSON.parse(s.slice(s.indexOf('{'))); } catch { console.error(s.slice(0, 600) + (r.stderr || '')); throw new Error('PHP sin JSON'); }
};

const chromium = await cargarChromium();
const navegador = await chromium.launch();
const erroresJs = [];
const vigilar = (p, quien) => {
  p.on('pageerror', (e) => erroresJs.push(quien + ': ' + e.message.slice(0, 160)));
  p.on('dialog', async (d) => { erroresJs.push(quien + ': DIÁLOGO NATIVO ' + d.message()); await d.dismiss(); });
};

// ---------------------------------------------------------------- 1
titulo('1. El sitio institucional, con «Ingresar»');
const ctxDir = await navegador.newContext({ viewport: { width: 1280, height: 900 }, serviceWorkers: 'block' });
const dir = await ctxDir.newPage();
vigilar(dir, 'dirección');
await dir.goto(URL_BASE + '/', { waitUntil: 'load' });
ok(/Soluciones sanitarias/.test(await dir.innerText('h1')), 'la home de CAMCA, igual que antes');
await dir.click('.nav-ingresar');
await dir.waitForURL('**/app/', { timeout: 10000 });
ok(true, '«Ingresar» lleva a la entrada de la plataforma');

// ---------------------------------------------------------------- 2
titulo('2. La instalación, por la pantalla');
await dir.goto(URL_BASE + '/app/instalar/', { waitUntil: 'load' });
await dir.waitForSelector('#ins-formulario:not([hidden])', { timeout: 10000 });
ok(/se puede escribir/.test(await dir.innerText('#ins-estado')), 'la pantalla muestra que el servidor está en condiciones');
await dir.fill('#ins-token', TOKEN);
await dir.fill('#ins-db-nombre', BASE);
await dir.fill('#ins-db-usuario', acceso.usuario);
await dir.fill('#ins-db-clave', acceso.clave);
await dir.fill('#ins-nombre', 'Dirección CAMCA');
await dir.fill('#ins-email', 'direccion@camcasoluciones.test');
await dir.fill('#ins-clave', 'clave larga de la direccion');
await dir.fill('#ins-repetir', 'clave larga de la direccion');
await dir.click('#ins-enviar');
await dir.waitForSelector('#ins-listo:not([hidden])', { timeout: 120000 });
const listo = await dir.innerText('#ins-listo');
ok(/la plataforma está instalada/i.test(listo) && /migrar\.php/.test(listo), 'instalada: tablas, administrador y la lista de crons para hPanel');
ok(fs.existsSync(path.join(PRIV, 'config.php')) && fs.existsSync(path.join(PRIV, 'firma_ed25519.key')), 'config.php y la clave de firma, fuera del sitio');
await dir.screenshot({ path: path.join(SALIDA, 'ensayo-instalado.png'), fullPage: true });
await dir.goto(URL_BASE + '/app/instalar/', { waitUntil: 'load' });
await dir.waitForFunction(() => /ya está instalada/i.test(document.getElementById('ins-estado')?.innerText ?? ''), null, { timeout: 10000 }).catch(() => {});
ok(/ya está instalada/i.test(await dir.innerText('#ins-estado')), 'volver a abrir el instalador dice que ya está instalada: no hay segunda vez',
   (await dir.innerText('#ins-estado')).slice(0, 120));

// ---------------------------------------------------------------- 3
titulo('3. La dirección entra desde el sitio y da de alta al chofer');
await dir.goto(URL_BASE + '/', { waitUntil: 'load' });
await dir.click('.nav-ingresar');
await dir.waitForSelector('#btn-modo', { state: 'visible', timeout: 10000 });
if (await dir.isHidden('#pantalla-oficina')) await dir.click('#btn-modo');
await dir.fill('#email', 'direccion@camcasoluciones.test');
await dir.fill('#clave', 'clave larga de la direccion');
await dir.click('#form-oficina button[type=submit]');
await dir.waitForURL('**/app/supervisor/**', { timeout: 15000 });
ok(true, 'entra al panel de operaciones');
await dir.click('.pestana[data-vista="usuarios"]');
await dir.waitForSelector('#usuarios button[data-usu="nuevo"]', { timeout: 10000 });
await dir.click('#usuarios button[data-usu="nuevo"]');
await dir.selectOption('#usu-rol', 'chofer');
await dir.fill('#usu-nombre', 'Chofer Ensayo');
await dir.click('#usu-panel button[data-usu="crear"]');
await dir.waitForSelector('#usu-panel button[data-usu="codigo"]', { timeout: 8000 });
await dir.click('#usu-panel button[data-usu="codigo"]');
await dir.waitForSelector('#usu-panel .usu-secreto', { timeout: 8000 });
const codigo = (await dir.textContent('#usu-panel .usu-secreto')).trim();
ok(/^[0-9A-Z]{4}-[0-9A-Z]{4}$/.test(codigo), 'da de alta al chofer y le emite el código del teléfono', codigo);

// La jornada de hoy, como la deja el cron de planificación (sin dueño: se le
// asigna al chofer que la trabaja).
const jor = php(`
  $hoy = gmdate('Y-m-d', time() - 3 * 3600);
  $ruta = (int) Db::col('SELECT id FROM ruta_plantilla WHERE dia_semana = 3');
  Db::q("INSERT INTO jornada (fecha, ruta_id, estado, creado_utc) VALUES (:f, :r, 'planificada', UTC_TIMESTAMP())", [':f' => $hoy, ':r' => $ruta]);
  $j = Db::insertarId();
  Db::q("INSERT INTO parada_ejecucion (jornada_id, sitio_id, orden, cantidad_plan, estado, origen)
         SELECT :j, pp.sitio_id, pp.orden, pp.cantidad, 'planificada', 'ninguno' FROM parada_plantilla pp WHERE pp.ruta_id = :r", [':j' => $j, ':r' => $ruta]);
  echo json_encode(['jornada' => $j, 'paradas' => (int) Db::col('SELECT COUNT(*) FROM parada_ejecucion WHERE jornada_id = :j', [':j' => $j])]);`);
ok(jor.paradas > 3, 'la jornada de hoy planificada, con ' + jor.paradas + ' paradas');

// ---------------------------------------------------------------- 4
titulo('4. El chofer activa su teléfono y trabaja sin señal');
const ctxTel = await navegador.newContext({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });
const tel = await ctxTel.newPage();
vigilar(tel, 'teléfono');
await tel.goto(URL_BASE + '/', { waitUntil: 'load' });
await tel.click('.nav-ingresar');
await tel.waitForSelector('#pantalla-enrolar:not([hidden])', { timeout: 15000 });
await tel.fill('#codigo', codigo.toLowerCase());
await tel.fill('#pin-nuevo', '135790');
await tel.fill('#pin-repetir', '135790');
await tel.click('#form-enrolar button[type=submit]');
await tel.waitForURL('**/app/campo/**', { timeout: 15000 });
await tel.waitForSelector('#resumen:not([hidden])', { timeout: 15000 });
ok(await tel.locator('.parada').count() === jor.paradas, 'desde el «Ingresar» del sitio: tipea el código, elige el PIN y baja su hoja de ruta');
await ctxTel.setOffline(true);
await tel.evaluate(() => window.dispatchEvent(new Event('offline')));
await tel.click('.parada[data-orden="1"] [data-accion="hecha"]');
await tel.waitForSelector('#dialogo:not([hidden])', { timeout: 5000 });
await tel.click('[data-conf="conforme"]');
await tel.fill('#dlg-firmante', 'Encargado de obra');
await tel.locator('#dlg-firma').scrollIntoViewIfNeeded();
const c = await tel.locator('#dlg-firma').boundingBox();
await tel.mouse.move(c.x + 25, c.y + c.height * 0.7);
await tel.mouse.down();
for (let i = 1; i <= 14; i++) await tel.mouse.move(c.x + 25 + i * 17, c.y + c.height * (0.65 - Math.sin(i / 2.2) * 0.3), { steps: 2 });
await tel.mouse.up();
await tel.setInputFiles('#dlg-archivo', path.join(RAIZ, 'public', 'app', 'icono-512.png'));
await tel.waitForFunction(() => document.querySelectorAll('#dlg-miniaturas .miniatura').length > 0, null, { timeout: 8000 });
await tel.click('#dlg-confirmar');
await tel.waitForSelector('#dialogo', { state: 'hidden', timeout: 5000 });
await tel.click('.parada[data-orden="2"] [data-accion="no-hecha"]');
await tel.waitForSelector('#dialogo-motivo:not([hidden])', { timeout: 5000 });
await tel.fill('#mot-texto', 'Portón cerrado');
await tel.click('#mot-confirmar');
await tel.waitForSelector('#dialogo-motivo', { state: 'hidden', timeout: 5000 });
const enCola = await tel.evaluate(async () => {
  const cola = await import('/app/js/cola.js');
  let n = await cola.cuantosPendientes();
  for (let i = 0; i < 25 && n.total < 4; i++) { await new Promise((r) => setTimeout(r, 200)); n = await cola.cuantosPendientes(); }
  return n;
});
ok(enCola.total >= 4, 'sin señal: una parada hecha con firma y foto, otra no hecha; todo queda en el teléfono', JSON.stringify(enCola));

// ---------------------------------------------------------------- 5
titulo('5. Vuelve la señal');
await ctxTel.setOffline(false);
await tel.goto(URL_BASE + '/app/campo/', { waitUntil: 'load' });
await tel.waitForSelector('#resumen:not([hidden])', { timeout: 15000 });
let restan = enCola.total;
for (let i = 0; i < 12 && restan > 0; i++) {
  restan = await tel.evaluate(async () => {
    const { sincronizarAhora } = await import('/app/js/sync.js');
    await sincronizarAhora().catch(() => {});
    const cola = await import('/app/js/cola.js');
    return (await cola.cuantosPendientes()).total;
  });
  if (restan > 0) await esperar(800);
}
ok(restan === 0, 'la cola del teléfono se vacía sola', enCola.total + ' → ' + restan);
const srv = php(`echo json_encode(Db::una("SELECT j.chofer_id, (SELECT estado FROM parada_ejecucion WHERE jornada_id = j.id AND orden = 1) AS p1,
  (SELECT estado FROM parada_ejecucion WHERE jornada_id = j.id AND orden = 2) AS p2, u.nombre
  FROM jornada j LEFT JOIN usuario u ON u.id = j.chofer_id WHERE j.id = ${jor.jornada}"));`);
// La jornada se le adjudica al chofer cuando él cierra el día (jornada.php),
// no con la primera parada: a media ruta todavía no tiene dueño.
ok(srv.p1 === 'ejecutada' && srv.p2 === 'no_ejecutada', 'en el servidor, las dos paradas como las cerró el chofer', JSON.stringify(srv));
await ctxTel.close();

// ---------------------------------------------------------------- 6
titulo('6. La oficina verifica, emite y certifica');
await dir.click('.pestana[data-vista="trabajos"]');
await dir.waitForSelector('#trabajos table', { timeout: 10000 });
await dir.click('#trb-verificar-todas');
await dir.waitForFunction(() => document.querySelectorAll('button[data-accion="remito"]').length >= 1, null, { timeout: 30000 }).catch(() => {});
const fila1 = dir.locator('#trabajos tbody tr').first();
await fila1.locator('button[data-accion="remito"]').click();
await dir.waitForFunction(() => /REM-A-000001/.test(document.querySelector('#trabajos tbody tr')?.innerText ?? ''), null, { timeout: 15000 });
await fila1.locator('button[data-accion="certificar"]').click();
await dir.waitForFunction(() => document.querySelector('#trabajos tbody tr')?.children[3]?.innerText.trim() === 'certificado', null, { timeout: 15000 }).catch(() => {});
ok((await fila1.locator('td').nth(3).innerText()).trim() === 'certificado', 'verifica la parada hecha, emite el REM-A-000001 y lo certifica');
const [papel] = await Promise.all([ctxDir.waitForEvent('page'), fila1.locator('button[data-accion="abrir"]', { hasText: 'Remito' }).click()]);
await papel.waitForFunction(() => document.body && document.body.innerText.length > 50, null, { timeout: 10000 });
ok(/Remito certificado/i.test(await papel.innerText('body')), 'el papel dice «certificado»');
const px = await papel.evaluate(async () => {
  const svg = document.querySelector('svg.qr');
  const img = new Image();
  img.src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(svg.outerHTML);
  await img.decode();
  const cv = document.createElement('canvas');
  cv.width = 360; cv.height = 360;
  cv.getContext('2d').drawImage(img, 0, 0, 360, 360);
  return Array.from(cv.getContext('2d').getImageData(0, 0, 360, 360).data);
});
await papel.close();

// ---------------------------------------------------------------- 7
titulo('7. Un tercero verifica el papel con el QR');
const qr = jsQR(Uint8ClampedArray.from(px), 360, 360);
ok(qr?.data?.startsWith(URL_BASE + '/verificar/?c='), 'el QR lleva a la verificación pública del sitio', qr?.data ?? 'ilegible');
const ctxOtro = await navegador.newContext({ viewport: { width: 390, height: 844 }, isMobile: true });
const otro = await ctxOtro.newPage();
vigilar(otro, 'tercero');
await otro.goto(qr.data, { waitUntil: 'load' });
await otro.waitForSelector('.verif-veredicto', { timeout: 10000 });
await otro.waitForFunction(() => !/Comprobando/.test(document.getElementById('verif-navegador')?.textContent ?? 'x'), null, { timeout: 10000 }).catch(() => {});
ok(await otro.getAttribute('.verif-veredicto', 'data-nivel') === 'certificado' && /comprobó la firma/.test(await otro.textContent('#verif-navegador')),
   'sin cuenta: «certificado», y su propio navegador comprueba la firma');
await ctxOtro.close();

// ---------------------------------------------------------------- 8
titulo('8. La disposición de efluentes del día');
await dir.click('.pestana[data-vista="ambiente"]');
await dir.waitForSelector('#amb-disp button[data-sga="amb-planta"]:not([data-id])', { timeout: 10000 });
await dir.click('#amb-disp button[data-sga="amb-planta"]:not([data-id])');
await dir.fill('#pl-nombre', 'Planta depuradora OSSE');
await dir.fill('#pl-hab', 'Res. 123/2025');
await dir.click('#amb-panel button[data-sga="amb-guardar-planta"]');
await dir.waitForSelector('#amb-disp tr[data-jornada] button[data-sga="amb-nueva"]', { timeout: 10000 });
await dir.waitForFunction(() => /OSSE/.test(document.getElementById('amb-disp')?.innerText ?? ''), null, { timeout: 8000 });
await dir.click('#amb-disp tr[data-jornada] button[data-sga="amb-nueva"]');
await dir.fill('#amb-litros', '400');
await dir.fill('#amb-manifiesto', 'OSSE-0001');
await dir.click('#amb-panel button[data-sga="amb-guardar"]');
await dir.waitForFunction(() => /trazada/.test(document.querySelector('#amb-disp tr[data-jornada]')?.innerText ?? ''), null, { timeout: 8000 }).catch(() => {});
ok(/trazada/.test(await dir.innerText('#amb-disp tr[data-jornada]')), 'la descarga en planta con su manifiesto: el día queda trazado');

// ---------------------------------------------------------------- 9
titulo('9. El cliente entra al portal desde el sitio');
const cli = php(`echo json_encode(Db::una("SELECT c.id, c.nombre FROM remito r JOIN cliente c ON c.id = r.cliente_id WHERE r.numero = 'REM-A-000001'"));`);
await dir.click('.pestana[data-vista="clientes"]');
await dir.waitForSelector('#clientes table', { timeout: 10000 });
await dir.locator('#clientes tbody tr').filter({ has: dir.locator('td:first-child b', { hasText: new RegExp('^' + cli.nombre.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '$') }) })
  .locator('button[data-cli="editar"]').click();
await dir.fill('#cli-acc-email', 'obra@cliente.test');
await dir.click('button[data-cli="acceso"]');
await dir.waitForSelector('#cli-acc-resultado .aviso', { timeout: 8000 });
const claveCli = ((await dir.innerText('#cli-acc-resultado')).match(/Camca-[a-z2-9]{4}-[a-z2-9]{4}-[a-z2-9]{4}/) ?? [''])[0];
ok(claveCli !== '', 'la dirección le da acceso al portal a ' + cli.nombre);
const ctxCli = await navegador.newContext({ viewport: { width: 390, height: 844 }, serviceWorkers: 'block' });
const cl = await ctxCli.newPage();
vigilar(cl, 'cliente');
await cl.goto(URL_BASE + '/', { waitUntil: 'load' });
await cl.click('.nav-ingresar');
await cl.waitForSelector('#btn-modo', { state: 'visible', timeout: 10000 });
if (await cl.isHidden('#pantalla-oficina')) await cl.click('#btn-modo');
await cl.fill('#email', 'obra@cliente.test');
await cl.fill('#clave', claveCli);
await cl.click('#form-oficina button[type=submit]');
await cl.waitForURL('**/app/cliente/**', { timeout: 15000 });
await cl.waitForSelector('#portal-remitos table, #portal-remitos .portal-tabla', { timeout: 10000 }).catch(() => {});
ok(/REM-A-000001/.test(await cl.innerText('#portal-remitos')), 'entra por el «Ingresar» del sitio y ve su remito certificado');
await cl.screenshot({ path: path.join(SALIDA, 'ensayo-portal-390.png'), fullPage: true });
await ctxCli.close();

// ---------------------------------------------------------------- cierre
titulo('10. Nada se rompió por el camino');
ok(erroresJs.length === 0, 'cero errores de JavaScript y cero diálogos nativos, en los cuatro navegadores', erroresJs.slice(0, 3).join(' | '));
const logs = path.join(PRIV, 'logs');
const e500 = fs.existsSync(logs) ? fs.readdirSync(logs).filter((f) => f.endsWith('.ndjson'))
  .reduce((n, f) => n + (fs.readFileSync(path.join(logs, f), 'utf8').match(/"evento":"(excepcion|fatal)"/g) ?? []).length, 0) : 0;
ok(e500 === 0, 'cero respuestas 500 del servidor', String(e500));

await ctxDir.close();
await navegador.close();
servidor.kill();
sql(`DROP DATABASE IF EXISTS \`${BASE}\``);
fs.rmSync(PRIV, { recursive: true, force: true });
fs.rmSync(router, { force: true });
console.log('\n' + (fallas === 0 ? 'ENSAYO DE PRODUCCIÓN: TODO VERDE' : fallas + ' FALLAS en el ensayo de producción'));
process.exit(fallas === 0 ? 0 : 1);
