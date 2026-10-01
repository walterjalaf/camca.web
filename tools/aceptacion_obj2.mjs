// ============================================================
// ACEPTACIÓN DEL OBJETIVO 2. Paso F2.6.
//
// El día entero de un remito, de punta a punta, sin atajos:
//
//   el chofer enrola el teléfono  →  SE CORTA LA SEÑAL  →  cierra paradas con
//   la conformidad del cliente (firma, rechazo, sin receptor)  →  vuelve la
//   señal y sube todo, la firma por el carril lento  →  la oficina verifica,
//   emite los remitos y certifica el conforme  →  el QR del papel, leído por
//   un lector que no es nuestro, lleva a la verificación pública  →  otro
//   teléfono, sin cuenta, ve «auténtico y certificado» y su navegador
//   comprueba la firma  →  el ancla de la noche verifica  →  un byte cambiado
//   en la base se delata en el verificador y en la página pública.
//
// Como en la del Objetivo 1, no se siembra nada intermedio: lo que llega al
// remito es lo que salió del teléfono, y lo que se verifica es lo que quedó
// en la base.
//
// Uso:
//   npm run build
//   CAMCA_PRIV=/ruta/a/camca_priv node tools/aceptacion_obj2.mjs
// ============================================================

import fs from 'node:fs';
import path from 'node:path';
import { execSync, spawn, spawnSync } from 'node:child_process';
import jsQR from 'jsqr';

const RAIZ = process.cwd();
const DIST = path.join(RAIZ, 'dist');
const SALIDA = process.env.SALIDA_UI ?? path.join(RAIZ, 'node_modules', '.camca-capturas');
fs.mkdirSync(SALIDA, { recursive: true });

if (!fs.existsSync(path.join(DIST, 'api', 'index.php'))) {
  console.error('Falta dist/api. Corré primero:  npm run build');
  process.exit(1);
}
if (!process.env.CAMCA_PRIV) {
  console.error('Falta CAMCA_PRIV apuntando a una carpeta con config.php.');
  process.exit(1);
}

let fallas = 0;
const ok = (cond, texto, extra = '') => {
  console.log((cond ? '  ok   ' : '  FALLA') + '  ' + texto + (extra ? '   ' + extra : ''));
  if (!cond) fallas++;
};
const titulo = (t) => console.log('\n' + t);
const esperar = (ms) => new Promise((r) => setTimeout(r, ms));

const PHP = (() => {
  for (const c of [process.env.PHP_BIN, 'php', 'C:/xampphp/php/php.exe', 'C:/xampp/php/php.exe'].filter(Boolean)) {
    try {
      if (execSync(`"${c}" -r "echo (int) extension_loaded('pdo_mysql');" 2>&1`, { encoding: 'utf8' }).trim() === '1') return c;
    } catch { /* el siguiente */ }
  }
  console.error('No encontré un PHP con pdo_mysql. Pasalo en PHP_BIN.');
  process.exit(1);
})();
const PHP_ARGS = (() => {
  try {
    if (execSync(`"${PHP}" -r "echo (int) extension_loaded('sodium');"`, { encoding: 'utf8' }).trim() === '1') return [];
    execSync(`"${PHP}" -d extension=sodium -r "exit(extension_loaded('sodium') ? 0 : 1);"`, { stdio: 'ignore' });
    return ['-d', 'extension=sodium'];
  } catch {
    console.error('La aceptación del Objetivo 2 necesita la extensión sodium: sin firma no hay certificación.');
    process.exit(1);
  }
})();

async function cargarChromium() {
  let g = null;
  try { g = execSync('npm root -g').toString().trim(); } catch { /* sin npm global */ }
  for (const nombre of ['playwright', 'playwright-core']) {
    for (const base of [RAIZ, g, g && path.join(g, '@playwright', 'mcp')].filter(Boolean)) {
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

// ---------------------------------------------------------------- preparación
titulo('1. Lo que existe a la mañana: la jornada planificada, un chofer y la oficina');

const PUERTO = 8900 + Math.floor(Math.random() * 90);
const URL_BASE = 'http://127.0.0.1:' + PUERTO;
const sem = JSON.parse(execSync(
  `"${PHP}" ${PHP_ARGS.join(' ')} tools/sembrar_obj2.php camca_prueba_obj2 ${URL_BASE}`,
  { encoding: 'utf8', env: process.env }
).trim().split('\n').pop());
ok(sem.paradas > 3 && sem.firma, 'jornada de hoy con ' + sem.paradas + ' paradas, y la clave de firma del servidor', sem.fecha);

/** Corre un trozo de PHP con la plataforma cargada, y devuelve su JSON. */
let nTmp = 0;
function php(cuerpo) {
  const archivo = path.join(sem.priv, 'obj2_' + (++nTmp) + '.php');
  fs.writeFileSync(archivo, "<?php\nrequire '" + DIST.split(path.sep).join('/') + "/api/lib/bootstrap.php';\n" + cuerpo + '\n');
  const r = spawnSync(PHP, [...PHP_ARGS, archivo], { encoding: 'utf8', env: { ...process.env, CAMCA_PRIV: sem.priv } });
  const s = (r.stdout || '').trim();
  try { return JSON.parse(s.slice(s.indexOf('{'))); } catch { console.error(s.slice(0, 800) + (r.stderr || '')); throw new Error('PHP sin JSON'); }
}
function cli(script, args = []) {
  const r = spawnSync(PHP, [...PHP_ARGS, path.join(DIST, 'api', 'cli', script), ...args],
    { encoding: 'utf8', env: { ...process.env, CAMCA_PRIV: sem.priv } });
  return { codigo: r.status, salida: (r.stdout || '') + (r.stderr || '') };
}

const router = path.join(sem.priv, 'router_obj2.php');
const distFw = DIST.split(path.sep).join('/');
fs.writeFileSync(router, `<?php
$u = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (str_starts_with($u, '/api/')) { $_SERVER['SCRIPT_NAME'] = '/api/index.php'; require '${distFw}/api/index.php'; return true; }
$f = '${distFw}' . $u;
if (is_dir($f)) $f = rtrim($f, '/') . '/index.html';
if (is_file($f)) {
  $mime = ['html' => 'text/html; charset=utf-8', 'js' => 'text/javascript; charset=utf-8', 'css' => 'text/css; charset=utf-8',
    'json' => 'application/json; charset=utf-8', 'webmanifest' => 'application/manifest+json', 'svg' => 'image/svg+xml',
    'png' => 'image/png', 'woff2' => 'font/woff2', 'webp' => 'image/webp'][strtolower(pathinfo($f, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
  header('Content-Type: ' . $mime);
  if (str_ends_with($f, 'sw.js')) header('Service-Worker-Allowed: /app/');
  readfile($f);
  return true;
}
http_response_code(404); echo 'no'; return true;
`);
const servidor = spawn(PHP, [...PHP_ARGS, '-S', '127.0.0.1:' + PUERTO, '-t', DIST, router], {
  env: { ...process.env, CAMCA_PRIV: sem.priv, PHP_CLI_SERVER_WORKERS: '4' }, stdio: ['ignore', 'pipe', 'pipe'],
});
const logServidor = [];
servidor.stdout.on('data', (d) => logServidor.push(String(d)));
servidor.stderr.on('data', (d) => logServidor.push(String(d)));
let vivo = false;
for (let i = 0; i < 40 && !vivo; i++) {
  await esperar(250);
  try { vivo = (await fetch(URL_BASE + '/api/v1/health?token=h')).status < 500; } catch { /* todavía no */ }
}
ok(vivo, 'el servidor responde', URL_BASE);
if (!vivo) { console.log(logServidor.join('')); servidor.kill(); process.exit(1); }

const chromium = await cargarChromium();
const navegador = await chromium.launch();
const erroresJs = [];
const vigilar = (p, quien) => {
  p.on('pageerror', (e) => erroresJs.push(quien + ': ' + e.message.slice(0, 160)));
  p.on('dialog', async (d) => { erroresJs.push(quien + ': DIÁLOGO NATIVO ' + d.message()); await d.dismiss(); });
};

// ---------------------------------------------------------------- teléfono
titulo('2. El chofer, sin señal, cierra paradas con la conformidad del cliente');
const ctxTel = await navegador.newContext({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });
const tel = await ctxTel.newPage();
vigilar(tel, 'teléfono');

await tel.goto(URL_BASE + '/app/', { waitUntil: 'load' });
await tel.waitForSelector('#pantalla-enrolar:not([hidden])', { timeout: 15000 });
await tel.fill('#codigo', sem.codigo);
await tel.fill('#pin-nuevo', '135790');
await tel.fill('#pin-repetir', '135790');
await tel.click('#form-enrolar button[type=submit]');
await tel.waitForURL('**/app/campo/**', { timeout: 15000 });
await tel.waitForSelector('#resumen:not([hidden])', { timeout: 15000 });
ok(await tel.locator('.parada').count() === sem.paradas, 'enrola el teléfono y baja la hoja de ruta', sem.paradas + ' paradas');

await ctxTel.setOffline(true);
await tel.evaluate(() => window.dispatchEvent(new Event('offline')));

const abrirCierre = async (orden) => {
  await tel.click(`.parada[data-orden="${orden}"] [data-accion="hecha"]`);
  await tel.waitForSelector('#dialogo:not([hidden])', { timeout: 5000 });
};
const firmar = async () => {
  await tel.locator('#dlg-firma').scrollIntoViewIfNeeded();
  const c = await tel.locator('#dlg-firma').boundingBox();
  await tel.mouse.move(c.x + 25, c.y + c.height * 0.7);
  await tel.mouse.down();
  for (let i = 1; i <= 14; i++) {
    await tel.mouse.move(c.x + 25 + i * 17, c.y + c.height * (0.65 - Math.sin(i / 2.2) * 0.3), { steps: 2 });
  }
  await tel.mouse.up();
};
// Una foto «de la cámara»: el diálogo la procesa igual que una de verdad
// (la achica, le quema el sello y la encola). Sin foto ni conciliación, una
// parada cerrada a mano no tiene respaldo y la oficina no la puede verificar.
const FOTO = path.join(RAIZ, 'public', 'app', 'icono-512.png');
const sacarFoto = async () => {
  await tel.setInputFiles('#dlg-archivo', FOTO);
  await tel.waitForFunction(() => document.querySelectorAll('#dlg-miniaturas .miniatura').length > 0, null, { timeout: 8000 });
};
const confirmar = async () => {
  await tel.click('#dlg-confirmar');
  return tel.waitForSelector('#dialogo', { state: 'hidden', timeout: 5000 }).then(() => true, () => false);
};

// 1: conforme, con aclaración, documento, observaciones y firma.
await abrirCierre(1);
await tel.click('[data-conf="conforme"]');
await tel.fill('#dlg-firmante', 'María Gómez');
await tel.fill('#dlg-receptor-doc', 'DNI 30.123.456');
await tel.fill('#dlg-observaciones', 'Quedaron impecables');
await firmar();
ok(await confirmar(), 'parada 1: el encargado firma CONFORME');

// 2: no conforme, con motivo y sin firma.
await abrirCierre(2);
await tel.click('[data-conf="rechazado"]');
await tel.fill('#dlg-firmante', 'Capataz de obra');
await tel.fill('#dlg-motivo-rechazo', 'Faltó reponer papel');
await sacarFoto();
ok(await confirmar(), 'parada 2: el cliente NO está conforme, y dice por qué');

// 3: no había nadie. Dos toques.
await abrirCierre(3);
await sacarFoto();
ok(await confirmar(), 'parada 3: no había quien firme; una foto y listo');

// 4: no se hizo.
await tel.click('.parada[data-orden="4"] [data-accion="no-hecha"]');
await tel.waitForSelector('#dialogo-motivo:not([hidden])', { timeout: 5000 });
await tel.fill('#mot-texto', 'Portón cerrado');
await tel.click('#mot-confirmar');
await tel.waitForSelector('#dialogo-motivo', { state: 'hidden', timeout: 5000 });
ok(true, 'parada 4: no se hizo, con motivo');

// El diálogo se cierra y DESPUÉS se escriben el estado y la cola (dos
// escrituras de IndexedDB de milisegundos). Se espera a que terminen: contar
// en el mismo instante en que se cierra el diálogo daba 6 algunos días.
const enCola = await tel.evaluate(async () => {
  const cola = await import('/app/js/cola.js');
  let n = await cola.cuantosPendientes();
  for (let i = 0; i < 25 && n.total < 7; i++) {
    await new Promise((r) => setTimeout(r, 200));
    n = await cola.cuantosPendientes();
  }
  return n;
});
ok(enCola.total >= 7, 'todo queda en el teléfono, sin señal: cuatro cierres, una firma y dos fotos', JSON.stringify(enCola));

// ---------------------------------------------------------------- vuelve la señal
titulo('3. Vuelve la señal: sube todo, la firma por el carril lento');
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

const srv = php(`
  $j = ${sem.jornada};
  echo json_encode([
    'conformidades' => Db::todas("SELECT p.orden, c.resultado, c.receptor_nombre, c.motivo_rechazo, c.firma_uuid,
                                         (SELECT completa FROM evidencia e WHERE e.uuid = c.firma_uuid) AS firma_completa
                                    FROM conformidad c JOIN parada_ejecucion p ON p.id = c.parada_id
                                   WHERE c.jornada_id = $j AND c.vigente = 1 ORDER BY p.orden"),
    'estados' => Db::todas("SELECT orden, estado FROM parada_ejecucion WHERE jornada_id = $j AND orden <= 4 ORDER BY orden"),
  ]);`);
const c1 = srv.conformidades.find((c) => Number(c.orden) === 1);
const c2 = srv.conformidades.find((c) => Number(c.orden) === 2);
ok(c1?.resultado === 'conforme' && c1.receptor_nombre === 'María Gómez' && Number(c1.firma_completa) === 1,
   'en el servidor: la conformidad de la 1, con su firma completa', JSON.stringify(c1));
ok(c2?.resultado === 'rechazado' && c2.motivo_rechazo === 'Faltó reponer papel', 'el rechazo de la 2, con su motivo');
ok(srv.conformidades.length === 2, 'y nada inventado para la 3, que no tuvo receptor', srv.conformidades.length + ' conformidades');
ok(srv.estados.map((e) => e.estado).join(',') === 'ejecutada,ejecutada,ejecutada,no_ejecutada',
   'las cuatro paradas quedan como las cerró el chofer', srv.estados.map((e) => e.estado).join(','));
await ctxTel.close();

// ---------------------------------------------------------------- oficina
titulo('4. La oficina verifica, emite los remitos y certifica');
const ctxOf = await navegador.newContext({ viewport: { width: 1280, height: 900 } });
const of = await ctxOf.newPage();
vigilar(of, 'oficina');
await of.goto(URL_BASE + '/app/', { waitUntil: 'load' });
await of.waitForSelector('#btn-modo', { state: 'visible', timeout: 10000 });
if (await of.isHidden('#pantalla-oficina')) await of.click('#btn-modo');
await of.fill('#email', sem.email);
await of.fill('#clave', sem.clave);
await of.click('#form-oficina button[type=submit]');
await of.waitForURL('**/app/supervisor/**', { timeout: 15000 });
await of.click('.pestana[data-vista="trabajos"]');
await of.waitForSelector('#trabajos table', { timeout: 10000 });
await of.click('#trb-verificar-todas');
await of.waitForFunction(() => document.querySelectorAll('button[data-accion="remito"]').length >= 3, null, { timeout: 30000 })
  .catch(() => {});
ok(await of.locator('button[data-accion="remito"]').count() === 3, 'verifica las tres hechas; la no hecha, no');

const fila = (orden) => of.locator('#trabajos tbody tr').nth(orden - 1);
for (const orden of [1, 2, 3]) {
  await fila(orden).locator('button[data-accion="remito"]').click();
  await of.waitForFunction((o) => /REM-A-/.test(document.querySelectorAll('#trabajos tbody tr')[o - 1]?.innerText ?? ''), orden, { timeout: 15000 });
}
const textos = await Promise.all([1, 2, 3].map((o) => fila(o).innerText()));
ok(/REM-A-000001/.test(textos[0]) && /conforme/i.test(textos[0]) && !/no conforme/i.test(textos[0]), 'remito de la 1: conforme', (textos[0].match(/REM-A-\d+/) ?? [''])[0]);
ok(/rechazado/i.test(textos[1]), 'remito de la 2: rechazado');
ok(/sin conformidad/i.test(textos[2]), 'remito de la 3: sin conformidad');

ok(await fila(1).locator('button[data-accion="certificar"]').count() === 1 &&
   await fila(2).locator('button[data-accion="certificar"]').count() === 0 &&
   await fila(3).locator('button[data-accion="certificar"]').count() === 0,
   'sólo el conforme ofrece certificar');
await fila(1).locator('button[data-accion="certificar"]').click();
await of.waitForFunction(() => document.querySelectorAll('#trabajos tbody tr')[0]?.children[3]?.innerText.trim() === 'certificado', null, { timeout: 15000 }).catch(() => {});
ok((await fila(1).locator('td').nth(3).innerText()).trim() === 'certificado', 'y queda certificado');

const [papel] = await Promise.all([
  ctxOf.waitForEvent('page'),
  fila(1).locator('button[data-accion="abrir"]', { hasText: 'Remito' }).click(),
]);
await papel.waitForLoadState('load');
await papel.waitForFunction(() => document.body && document.body.innerText.length > 50, null, { timeout: 10000 });
const textoPapel = await papel.innerText('body');
ok(/Remito certificado/i.test(textoPapel) && /María Gómez/.test(textoPapel) && /Quedaron impecables/.test(textoPapel),
   'el papel: certificado, con quién conformó y qué observó');
ok(await papel.locator('svg.firma path').count() === 1, 'con la firma que se dibujó en el teléfono, redibujada');
await papel.screenshot({ path: path.join(SALIDA, 'obj2-remito.png'), fullPage: true });

// ---------------------------------------------------------------- QR y otro teléfono
titulo('5. El QR del papel, desde el teléfono de otra persona');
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
const qr = jsQR(Uint8ClampedArray.from(px), 360, 360);
ok(qr?.data?.startsWith(URL_BASE + '/verificar/?c='), 'el QR se lee con un lector que no es nuestro', qr?.data ?? 'ilegible');

const ctxOtro = await navegador.newContext({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });
const otro = await ctxOtro.newPage();
vigilar(otro, 'otro teléfono');
const verVerificacion = async () => {
  await otro.goto(qr.data, { waitUntil: 'load' });
  await otro.waitForSelector('.verif-veredicto', { timeout: 10000 });
  await otro.waitForFunction(() => !/Comprobando/.test(document.getElementById('verif-navegador')?.textContent ?? 'x'), null, { timeout: 10000 }).catch(() => {});
  return otro.evaluate(() => ({
    nivel: document.querySelector('.verif-veredicto')?.dataset.nivel,
    titulo: document.querySelector('.verif-veredicto h2')?.textContent,
    navegador: document.getElementById('verif-navegador')?.textContent ?? '',
    cuerpo: document.body.innerText,
  }));
};
let vista = await verVerificacion();
ok(vista.nivel === 'certificado', 'sin cuenta, ve «' + vista.titulo + '»');
ok(/comprobó la firma/.test(vista.navegador), 'y su navegador comprueba la firma Ed25519 por su cuenta', vista.navegador);
ok(!/María Gómez|30\.123\.456|Juan Pérez|Quedaron impecables/.test(vista.cuerpo), 'sin ver ningún dato personal');
await otro.screenshot({ path: path.join(SALIDA, 'obj2-verificar.png'), fullPage: true });

// ---------------------------------------------------------------- ancla y alteración
titulo('6. La noche: el ancla; y un byte cambiado se delata');
let r = cli('anclar.php');
ok(r.codigo === 0 && /firmada/.test(r.salida), 'el cron del ancla la firma y la manda por mail');
const mail = fs.readdirSync(path.join(sem.priv, 'correo')).map((f) => fs.readFileSync(path.join(sem.priv, 'correo', f), 'utf8')).join('\n');
const bloque = mail.match(/-{20,}\r?\n(\{[\s\S]*?\})\r?\n-{20,}/);
const anclaArchivo = path.join(sem.priv, 'ancla-del-mail.json');
fs.writeFileSync(anclaArchivo, bloque ? bloque[1] : '{}');
r = cli('verificar_cadena.php', ['--ancla=' + anclaArchivo]);
ok(r.codigo === 0 && /sigue intacta/.test(r.salida), 'la base verifica entera, y contra el ancla del mail', 'código ' + r.codigo);

php(`Db::q("UPDATE remito SET datos_json = REPLACE(datos_json, 'Quedaron impecables', 'Quedaron impecablEs') WHERE numero = 'REM-A-000001'"); echo '{}';`);
r = cli('verificar_cadena.php', ['--ancla=' + anclaArchivo]);
ok(r.codigo === 1 && /REM-A-000001/.test(r.salida), 'un byte cambiado en el REM-A-000001: el verificador lo nombra', 'código ' + r.codigo);
vista = await verVerificacion();
ok(vista.nivel === 'no_verifica', 'y quien escanea el QR ahora ve «' + vista.titulo + '»');
await ctxOtro.close();
await ctxOf.close();

// ---------------------------------------------------------------- limpieza
titulo('7. Nada se rompió por el camino');
ok(erroresJs.length === 0, 'cero errores de JavaScript y cero diálogos nativos, en los tres navegadores', erroresJs.slice(0, 3).join(' | '));
// Los 500 se cuentan en el log de la PROPIA API (eventos «excepcion» y
// «fatal»), no en el del servidor: en Windows `php -S` sólo anota
// «Accepted/Closing», sin el código de estado, y este control daba siempre
// cero, pasara lo que pasara.
const erroresApi = (priv) => fs.readdirSync(path.join(priv, 'logs'))
  .filter((f) => f.endsWith('.ndjson'))
  .reduce((n, f) => n + (fs.readFileSync(path.join(priv, 'logs', f), 'utf8').match(/"evento":"(excepcion|fatal)"/g) ?? []).length, 0);
const e500 = erroresApi(sem.priv);
ok(e500 === 0, 'cero respuestas 500 del servidor en todo el día', String(e500));

await navegador.close();
servidor.kill();
console.log('\n' + (fallas === 0 ? 'ACEPTACIÓN DEL OBJETIVO 2: TODO VERDE' : fallas + ' FALLAS — el Objetivo 2 NO está aceptado'));
process.exit(fallas === 0 ? 0 : 1);
