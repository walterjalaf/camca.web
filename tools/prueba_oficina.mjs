// ============================================================
// El panel de oficina, en un navegador de verdad, contra servidor y base reales.
//
// prueba_ui.mjs mira la app SIN servidor, que es lo que importa en el campo.
// La oficina es lo contrario: siempre tiene red, y lo que se prueba es que los
// botones hagan lo que dicen contra el servidor de verdad. Un botón que manda
// el campo con otro nombre, o un documento que se abre en blanco porque el
// enlace no lleva la sesión, sólo se ven así.
//
// Uso:
//   npm run build
//   CAMCA_PRIV=/ruta/a/camca_priv node tools/prueba_oficina.mjs
// ============================================================

import http from 'node:http';
import fs from 'node:fs';
import path from 'node:path';
import { execSync, spawn } from 'node:child_process';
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

// El PHP con pdo_mysql, y con sodium si existe (la firma de F2.3 lo necesita).
const PHP = (() => {
  const candidatos = [process.env.PHP_BIN, 'php', 'C:/xampphp/php/php.exe', 'C:/xampp/php/php.exe'].filter(Boolean);
  for (const c of candidatos) {
    try {
      const v = execSync(`"${c}" -r "echo (int) extension_loaded('pdo_mysql');" 2>&1`, { encoding: 'utf8' });
      if (v.trim() === '1') return c;
    } catch { /* probar el siguiente */ }
  }
  console.error('No encontré un PHP con pdo_mysql. Pasalo en PHP_BIN.');
  process.exit(1);
})();
const PHP_ARGS = (() => {
  try {
    const s = execSync(`"${PHP}" -r "echo (int) extension_loaded('sodium');"`, { encoding: 'utf8' }).trim();
    if (s === '1') return [];
    execSync(`"${PHP}" -d extension=sodium -r "exit(extension_loaded('sodium') ? 0 : 1);"`, { stdio: 'ignore' });
    return ['-d', 'extension=sodium'];
  } catch { return []; }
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

// ---------------------------------------------------------------- base y servidor
titulo('1. Base sembrada y servidor PHP sirviendo dist/');

// El puerto se elige ANTES de sembrar: la dirección pública va en la
// configuración, y es a donde apunta el QR de cada remito (F2.4).
const PUERTO = 8790 + Math.floor(Math.random() * 100);
const URL_BASE = 'http://127.0.0.1:' + PUERTO;
const extraCfg = path.join(SALIDA, 'oficina-config.json');
// La API de Claude simulada (tools/ocr_mock.php), para la pestaña de remitos
// en papel (F4.4): controla la forma del pedido y contesta con la etiqueta.
const PUERTO_OCR = PUERTO + 300;
const ocrDir = path.join(SALIDA, 'ocr-mock');
fs.mkdirSync(ocrDir, { recursive: true });
fs.writeFileSync(path.join(ocrDir, 'clave.txt'), 'sk-ant-OFICINA-de-prueba');
const ocrMock = spawn(PHP, ['-S', '127.0.0.1:' + PUERTO_OCR, 'tools/ocr_mock.php'],
  { env: { ...process.env, OCR_MOCK_DIR: ocrDir }, stdio: 'ignore' });
// El proveedor del mapa de calles, simulado (Flota, §6f): una imagen de un
// píxel, y la cuenta de qué se le pidió y quién dijo ser el que pedía. Una
// prueba no le pide mapas a OpenStreetMap.
const teselasPedidas = [];
const mapaMock = http.createServer((req, res) => {
  teselasPedidas.push(req.url + '|' + (req.headers['user-agent'] ?? ''));
  res.writeHead(200, { 'Content-Type': 'image/png' });
  res.end(Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', 'base64'));
});
await new Promise((r) => mapaMock.listen(0, '127.0.0.1', r));
fs.writeFileSync(extraCfg, JSON.stringify({ sitio: { url_publica: URL_BASE },
  mapa: { teselas_url: 'http://127.0.0.1:' + mapaMock.address().port + '/{z}/{x}/{y}.png' },
  ocr: { anthropic_api_key: 'sk-ant-OFICINA-de-prueba', url: 'http://127.0.0.1:' + PUERTO_OCR + '/v1/messages' } }));

const sem = JSON.parse(execSync(
  `"${PHP}" ${PHP_ARGS.join(' ')} tools/sembrar_oficina.php camca_prueba_oficina "${extraCfg}"`,
  { encoding: 'utf8', env: process.env }
).trim().split('\n').pop());
ok(sem.paradas.length > 0, 'jornada de hoy sembrada', sem.paradas.length + ' paradas · ' + sem.fecha);

const router = path.join(sem.priv, 'router_oficina.php');
const distFw = DIST.split(path.sep).join('/');
fs.writeFileSync(router, `<?php
$u = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (str_starts_with($u, '/api/')) {
    $_SERVER['SCRIPT_NAME'] = '/api/index.php';
    require '${distFw}/api/index.php';
    return true;
}
$f = '${distFw}' . $u;
if (is_dir($f)) $f = rtrim($f, '/') . '/index.html';
if (is_file($f)) {
    $mime = ['html' => 'text/html; charset=utf-8', 'js' => 'text/javascript; charset=utf-8',
      'css' => 'text/css; charset=utf-8', 'json' => 'application/json; charset=utf-8',
      'webmanifest' => 'application/manifest+json', 'svg' => 'image/svg+xml',
      'png' => 'image/png', 'woff2' => 'font/woff2', 'webp' => 'image/webp'][strtolower(pathinfo($f, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
    header('Content-Type: ' . $mime);
    readfile($f);
    return true;
}
http_response_code(404);
echo 'no';
return true;
`);

const servidor = spawn(PHP, [...PHP_ARGS, '-S', '127.0.0.1:' + PUERTO, '-t', DIST, router], {
  env: { ...process.env, CAMCA_PRIV: sem.priv, PHP_CLI_SERVER_WORKERS: '4' },
  stdio: ['ignore', 'pipe', 'pipe'],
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
if (!vivo) { console.log(logServidor.join('')); servidor.kill(); ocrMock.kill(); process.exit(1); }

// ---------------------------------------------------------------- navegador
const chromium = await cargarChromium();
const navegador = await chromium.launch();
// Sin service worker: la oficina no es offline-first, y con él de por medio
// page.route no ve las llamadas a la API (sección 2b).
const ctx = await navegador.newContext({ viewport: { width: 1280, height: 900 }, serviceWorkers: 'block' });
const page = await ctx.newPage();
const erroresJs = [];
page.on('pageerror', (e) => erroresJs.push(e.message.slice(0, 160)));
page.on('dialog', async (d) => { erroresJs.push('DIÁLOGO NATIVO: ' + d.message()); await d.dismiss(); });
// Un 4xx que la prueba provoca a propósito (un CUIT inválido, una fusión sin
// motivo) Chrome lo anota como error de consola: eso no es un error de la app.
page.on('console', (m) => {
  if (m.type() === 'error' && !/status of 4\d\d/.test(m.text())) erroresJs.push('console: ' + m.text().slice(0, 160));
});

titulo('2. La oficina entra con email y contraseña');
await page.goto(URL_BASE + '/app/', { waitUntil: 'load' });
await page.waitForSelector('#btn-modo', { state: 'visible', timeout: 10000 });
if (await page.isHidden('#pantalla-oficina')) await page.click('#btn-modo');
await page.fill('#email', sem.email);
await page.fill('#clave', sem.clave);
await page.click('#form-oficina button[type=submit]');
await page.waitForURL('**/app/supervisor/**', { timeout: 15000 });
ok(true, 'entra al panel');

titulo('2b. Cierre y Documentos miran el mismo día');
// El día sembrado está completo y no tiene alertas: para probar que una
// alerta lleva a su jornada se le agrega una a la respuesta, una sola vez.
await page.route(/\/api\/v1\/jornadas\?/, async (r) => {
  const resp = await r.fetch();
  const j = await resp.json();
  const d = j.datos ?? j;
  if (d.jornadas?.[0]) { d.jornadas[0].alertas = ['1 parada sin resolver']; d.jornadas[0].confiable = false; }
  await r.fulfill({ response: resp, json: j });
});
await page.reload();
await page.waitForSelector('#jornadas .jornada', { timeout: 10000 });
ok(await page.isVisible('#filtro-dia'), 'el cierre muestra el selector de día');
const irA = page.locator('button[data-ir-jornada]').first();
ok(await irA.count() === 1, "la jornada con alertas ofrece ir a sus paradas");
if (await irA.count()) {
  // Una alerta lleva a las paradas de su jornada, en el mismo día.
  const idJ = await irA.getAttribute('data-ir-jornada');
  await irA.click();
  await page.waitForSelector('#trb-j-' + idJ + '[data-destacada]', { timeout: 10000 });
  ok(await page.evaluate(() => document.activeElement?.classList.contains('jornada-titulo')),
     'la alerta abre Documentos en su jornada, destacada y con el foco en ella');
} else {
  await page.click('.pestana[data-vista="trabajos"]');
}
ok(await page.isVisible('#filtro-dia') && await page.locator('input[type=date]:visible').count() === 1,
   'Documentos usa el mismo selector de día, no uno propio');
await page.click('.pestana[data-vista="clientes"]');
ok(await page.isHidden('#filtro-dia'), 'y en las pestañas que no son del día, el selector no aparece');

await page.unrouteAll();

titulo('3. Documentos: verificar lo que el campo dio por hecho');
await page.click('.pestana[data-vista="trabajos"]');
await page.waitForSelector('#trabajos table', { timeout: 10000 });
const filas = await page.locator('#trabajos tbody tr').count();
ok(filas === sem.paradas.length, 'lista todas las paradas del día', filas + ' filas');
ok(await page.isEnabled('#trb-verificar-todas'), 'el botón de verificar en bloque está habilitado');
ok(await page.locator('button[data-accion="remito"]').count() === 0,
   'antes de verificar no se ofrece emitir remito');

await page.click('#trb-verificar-todas');
await page.waitForFunction(() => document.querySelectorAll('button[data-accion="remito"]').length > 0, null, { timeout: 30000 });
const conRemito = await page.locator('button[data-accion="remito"]').count();
ok(conRemito === sem.paradas.length - 1, 'las hechas quedan verificadas y ofrecen remito',
   conRemito + ' de ' + (sem.paradas.length - 1));
const filaNoHecha = page.locator(`tr[data-fila="${sem.no_hecha}"]`);
ok(await filaNoHecha.locator('button[data-accion]').count() === 0,
   'la NO hecha no ofrece verificar ni remito');
ok((await filaNoHecha.innerText()).includes('Portón cerrado'), 'y muestra el motivo que dio el chofer');

titulo('4. Emitir un remito y abrirlo');
const primera = page.locator(`tr[data-fila="${sem.paradas[0]}"]`);
await primera.locator('button[data-accion="remito"]').click();
await page.waitForFunction((id) => document.querySelector(`tr[data-fila="${id}"]`)?.innerText.includes('REM-A-'),
  sem.paradas[0], { timeout: 15000 });
const textoFila = await page.locator(`tr[data-fila="${sem.paradas[0]}"]`).innerText();
ok(/REM-A-000001/.test(textoFila), 'la fila muestra el número del remito', (textoFila.match(/REM-A-\d+/) ?? ['—'])[0]);
ok(/R28-A-\d{6}/.test(textoFila), 'y el del R28 que se emitió con él', (textoFila.match(/R28-A-\d+/) ?? ['—'])[0]);
ok(/conforme/i.test(textoFila), 'con la conformidad del cliente a la vista');
await page.waitForFunction(() => /REM-A-000001/.test(document.getElementById('trb-estado')?.textContent ?? ''), null, { timeout: 5000 }).catch(() => {});
ok(/REM-A-000001/.test(await page.textContent('#trb-estado')), 'y lo anuncia en la región de estado', await page.textContent('#trb-estado'));
const foco = await page.evaluate(() => {
  const a = document.activeElement;
  return a?.dataset?.accion ? a.dataset.accion + '@' + a.closest('tr')?.dataset.fila : a?.tagName;
});
ok(/^(certificar|remito)@\d+$/.test(foco), 'el foco queda en la acción siguiente, no en el body', foco);

const [pestanaRemito] = await Promise.all([
  ctx.waitForEvent('page'),
  page.locator(`tr[data-fila="${sem.paradas[0]}"] button[data-accion="abrir"]`, { hasText: 'Remito' }).click(),
]);
await pestanaRemito.waitForLoadState('load');
await pestanaRemito.waitForFunction(() => document.body && document.body.innerText.length > 50, null, { timeout: 10000 });
const textoRemito = await pestanaRemito.innerText('body');
ok(textoRemito.includes('REM-A-000001'), 'el remito se abre en otra pestaña, con la sesión', pestanaRemito.url().slice(0, 30));
ok(textoRemito.includes('no válido como factura'), 'y es el documento, no una página de error');
await pestanaRemito.screenshot({ path: path.join(SALIDA, 'remito-1280.png'), fullPage: true });
await pestanaRemito.close();

// Chromium sin interfaz no tiene visor de PDF: el blob se DESCARGA en vez de
// mostrarse. Se comprueba lo que importa —que el servidor entregó un PDF con
// la sesión y que el navegador lo recibió entero— y no el visor.
const respPdf = page.waitForResponse((r) => r.url().includes('/remito/') && r.url().includes('formato=pdf'));
const descarga = ctx.waitForEvent('page').then((p) => p.waitForEvent('download', { timeout: 8000 }).catch(() => null));
await page.locator(`tr[data-fila="${sem.paradas[0]}"] button[data-accion="abrir"]`, { hasText: 'PDF' }).click();
const rp = await respPdf;
ok(rp.status() === 200 && (rp.headers()['content-type'] ?? '').includes('application/pdf'),
   'el PDF sale del servidor con la sesión', 'HTTP ' + rp.status());
const d = await descarga;
ok(d !== null, 'el navegador lo entrega al usuario (acá, como descarga)', d ? d.suggestedFilename() : 'sin descarga');
const bytesPdf = d ? fs.readFileSync(await d.path()) : Buffer.alloc(0);
if (d) fs.writeFileSync(path.join(SALIDA, 'remito.pdf'), bytesPdf);
ok(bytesPdf.subarray(0, 8).toString() === '%PDF-1.4' && bytesPdf.toString('latin1').trimEnd().endsWith('%%EOF'),
   'y lo que recibió es el PDF entero', bytesPdf.length + ' bytes');

titulo('5. Certificar (F2.3)');
if (sem.firma) {
  const boton = page.locator(`tr[data-fila="${sem.paradas[0]}"] button[data-accion="certificar"]`);
  ok(await boton.count() === 1, 'con clave de firma y el cliente conforme, se ofrece certificar');
  const sinConf = page.locator(`tr[data-fila="${sem.paradas[1]}"] button[data-accion="certificar"]`);
  ok(await sinConf.count() === 0, 'una parada sin conformidad no lo ofrece');
  await boton.click();
  await page.waitForFunction((id) => /certificado/.test(document.querySelector(`tr[data-fila="${id}"]`)?.children[3]?.innerText ?? ''),
    sem.paradas[0], { timeout: 15000 }).catch(() => {});
  const circuito = await page.locator(`tr[data-fila="${sem.paradas[0]}"] td`).nth(3).innerText();
  ok(circuito.trim() === 'certificado', 'y el trabajo queda certificado', circuito.trim());
  const [pc] = await Promise.all([
    ctx.waitForEvent('page'),
    page.locator(`tr[data-fila="${sem.paradas[0]}"] button[data-accion="abrir"]`, { hasText: 'Remito' }).click(),
  ]);
  await pc.waitForLoadState('load');
  await pc.waitForFunction(() => document.body && document.body.innerText.length > 50, null, { timeout: 10000 });
  const t = await pc.innerText('body');
  ok(/remito certificado/i.test(t) && /María Gómez/.test(t), 'el papel dice «Remito certificado» y quién conformó');
  await pc.screenshot({ path: path.join(SALIDA, 'remito-certificado-1280.png'), fullPage: true });

  // ------------------------------------------------ F2.4: el QR, desde otro teléfono
  // Se «fotografía» el QR tal como se ve en el papel: el SVG se pasa a
  // píxeles en el propio navegador y los lee jsQR, que no es nuestro.
  const px = await pc.evaluate(async () => {
    const svg = document.querySelector('svg.qr');
    if (!svg) return null;
    const img = new Image();
    img.src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(svg.outerHTML);
    await img.decode();
    const lado = 400;
    const cv = document.createElement('canvas');
    cv.width = lado; cv.height = lado;
    const g = cv.getContext('2d');
    g.drawImage(img, 0, 0, lado, lado);
    return { lado, datos: Array.from(g.getImageData(0, 0, lado, lado).data) };
  });
  await pc.close();
  const leido = px ? jsQR(Uint8ClampedArray.from(px.datos), px.lado, px.lado) : null;
  ok(leido?.data?.startsWith(URL_BASE + '/verificar/?c='), 'el QR del papel se lee y lleva a la verificación', leido?.data ?? 'ilegible');

  if (leido?.data) {
    // Otro teléfono: sin sesión, sin nada guardado, con pantalla de teléfono.
    const ajeno = await navegador.newContext({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });
    const tel = await ajeno.newPage();
    const erroresTel = [];
    tel.on('pageerror', (e) => erroresTel.push(e.message));
    await tel.goto(leido.data, { waitUntil: 'load' });
    await tel.waitForSelector('.verif-veredicto', { timeout: 10000 });
    await tel.waitForFunction(() => !/Comprobando/.test(document.getElementById('verif-navegador')?.textContent ?? ''),
      null, { timeout: 10000 }).catch(() => {});
    const vista = await tel.evaluate(() => ({
      veredicto: document.querySelector('.verif-veredicto h2')?.textContent ?? '',
      nivel: document.querySelector('.verif-veredicto')?.dataset.nivel,
      cuerpo: document.body.innerText,
      navegador: document.getElementById('verif-navegador')?.textContent ?? '',
      referrer: document.querySelector('meta[name="referrer"]')?.content,
      desborde: document.documentElement.scrollWidth - document.documentElement.clientWidth,
    }));
    ok(vista.nivel === 'certificado', 'otro teléfono, sin sesión, ve «' + vista.veredicto + '»');
    ok(/recalculó la huella/.test(vista.navegador), 'y su propio navegador rehace la cuenta', vista.navegador);
    ok(!/María Gómez|30\.123\.456|Juan Pérez/.test(vista.cuerpo), 'sin datos personales: ni quién recibió, ni su DNI, ni el chofer');
    ok(vista.referrer === 'no-referrer', 'y el código de la dirección no se filtra a otros sitios por el Referer');
    ok(vista.desborde <= 0, 'la página entra en 390 px', vista.desborde + ' px');
    await tel.screenshot({ path: path.join(SALIDA, 'verificar-390.png'), fullPage: true });

    await tel.goto(URL_BASE + '/verificar/?c=ABCDE-FGHJK', { waitUntil: 'load' });
    await tel.waitForSelector('.verif-veredicto', { timeout: 10000 });
    ok(/No hay ningún remito/.test(await tel.innerText('.verif-veredicto')), 'un código que no existe lo dice');
    ok(erroresTel.length === 0, 'sin errores de JavaScript en la página pública', erroresTel.join(' | '));
    await ajeno.close();
  }
} else {
  console.log('  (sin sodium en este PHP: la certificación no se puede probar acá)');
}

titulo('6. Clientes (F3.1)');
await page.click('.pestana[data-vista="clientes"]');
await page.waitForSelector('#clientes table', { timeout: 10000 });
ok(await page.locator('#clientes tbody tr').count() >= 40, 'lista los clientes, con lo que le falta a cada uno para facturarle');
ok(await page.locator('button[data-cli="previa"]').count() === 0, 'la coordinación del día no ve la fusión: es de administración');
const filaNaveda = page.locator('#clientes tbody tr', { hasText: 'Dario Naveda' });
await filaNaveda.locator('button[data-cli="editar"]').click();
await page.fill('#cli-cuit', '20-12345678-0');
await page.click('button[data-cli="guardar"]');
await page.waitForSelector('#cli-error:not([hidden])', { timeout: 5000 });
ok(/verificador/.test(await page.textContent('#cli-error')), 'un CUIT inválido se dice en la pantalla', await page.textContent('#cli-error'));
await page.fill('#cli-cuit', '20-12345678-6');
await page.fill('#cli-razon', 'Darío Naveda');
await page.selectOption('#cli-iva', 'monotributo');
await page.click('button[data-cli="guardar"]');
await page.waitForFunction(() => /20-12345678-6/.test(document.querySelector('#clientes')?.innerText ?? ''), null, { timeout: 8000 });
ok(!/Falta/.test(await page.locator('#clientes tbody tr', { hasText: 'Dario Naveda' }).innerText()),
   'con CUIT, razón social e IVA, deja de faltarle algo');

// S36: un cliente nuevo y sus puntos, desde la pantalla (antes, sólo por SQL).
await page.click('button[data-cli="nuevo"]');
await page.fill('#cli-nuevo-nombre', 'Los Azules Prueba');
await page.click('button[data-cli="crear"]');
await page.waitForSelector('#cli-puntos', { timeout: 8000 });
ok(/Todavía no tiene puntos/.test(await page.innerText('#cli-puntos')), '«Nuevo cliente» lo crea y abre su ficha, todavía sin puntos');
const agregarPunto = async (nombre, coord) => {
  await page.fill('#pt-nombre', nombre);
  await page.fill('#pt-coord', coord);
  await page.click('#pt-guardar');
  await page.waitForFunction((n) => new RegExp(n).test(document.querySelector('#cli-puntos')?.innerText ?? ''), nombre, { timeout: 8000 });
};
await agregarPunto('Km 0', '-30.25, -70.45');
ok(/guardado/.test(await page.innerText('#pt-aviso')), 'se agrega un punto con la coordenada copiada de Google Maps');
await agregarPunto('Km 22', '30°20\'00.0"S 70°30\'00.0"O');
ok(/-30\.33333, -70\.50000/.test(await page.innerText('#cli-puntos')), 'también en grados, minutos y segundos');
await page.locator('#cli-puntos li', { hasText: 'Km 0' }).locator('button[data-cli="punto-editar"]').click();
ok(await page.textContent('#pt-guardar') === 'Guardar la corrección', '«Corregir» carga el punto en el formulario');
await page.fill('#pt-coord', '-30.2505, -70.4505');
await page.click('#pt-guardar');
await page.waitForFunction(() => /-30\.25050/.test(document.querySelector('#cli-puntos')?.innerText ?? ''), null, { timeout: 8000 });
ok(await page.textContent('#pt-guardar') === 'Agregar el punto', 'y la corrección queda guardada');
await page.locator('#cli-puntos li', { hasText: 'Km 22' }).locator('button[data-cli="punto-estado"]').click();
// «Dar de baja» ya dice «de baja»: se espera el botón que lo reemplaza.
await page.waitForFunction(() => /Volver a dar de alta/.test(document.querySelector('#cli-puntos')?.innerText ?? ''), null, { timeout: 8000 });
ok(await page.locator('#cli-puntos li', { hasText: 'Km 22' }).locator('.sello--aviso').count() === 1,
   'un punto se da de baja (con su sello) y se puede volver a dar de alta');
await page.check('#cli-unidad');
await page.click('button[data-cli="guardar"]');
await page.waitForFunction(() => /Baño por baño/.test(document.querySelector('#clientes tbody')?.innerText ?? ''), null, { timeout: 8000 });
await page.locator('#clientes tbody tr', { hasText: 'Los Azules Prueba' }).locator('button[data-cli="editar"]').click();
ok(await page.isChecked('#cli-unidad'), '«Baño por baño» queda guardado al volver a abrir la ficha');
await page.setViewportSize({ width: 390, height: 844 });
await esperar(300);
const desbordeFicha = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
ok(desbordeFicha <= 0, 'la ficha con sus puntos no se desborda a 390 px', desbordeFicha + ' px');
await page.screenshot({ path: path.join(SALIDA, 'oficina-cliente-puntos-390.png'), fullPage: true });
await page.setViewportSize({ width: 1280, height: 900 });
await page.click('button[data-cli="cerrar"]');

// Administración: revisar, confirmar y deshacer una fusión desde la pantalla.
const ctxAdm = await navegador.newContext({ viewport: { width: 1280, height: 900 } });
const adm = await ctxAdm.newPage();
adm.on('pageerror', (e) => erroresJs.push('admin: ' + e.message));
await adm.goto(URL_BASE + '/app/', { waitUntil: 'load' });
await adm.waitForSelector('#btn-modo', { state: 'visible', timeout: 10000 });
if (await adm.isHidden('#pantalla-oficina')) await adm.click('#btn-modo');
await adm.fill('#email', sem.admin);
await adm.fill('#clave', sem.clave);
await adm.click('#form-oficina button[type=submit]');
await adm.waitForURL('**/app/supervisor/**', { timeout: 15000 });
await adm.click('.pestana[data-vista="clientes"]');
await adm.waitForSelector('button[data-cli="previa"]', { timeout: 10000 });
await adm.locator('li', { hasText: '«Terusi» y «Terusi Costanera»' }).locator('button').click();
await adm.waitForSelector('button[data-cli="fusionar"]', { timeout: 8000 });
ok(/Pasan \d+ sitios? de «Terusi»/.test(await adm.innerText('#cli-panel')), 'la previsualización dice qué se mueve antes de moverlo');
await adm.click('button[data-cli="fusionar"]');
await adm.waitForSelector('#cli-error:not([hidden])', { timeout: 5000 });
ok(/por qué/.test(await adm.textContent('#cli-error')), 'sin motivo no se confirma');
await adm.fill('#cli-motivo', 'Es la misma empresa');
await adm.click('button[data-cli="fusionar"]');
await adm.waitForSelector('button[data-cli="deshacer"]', { timeout: 8000 });
const activos = await adm.$$eval('#clientes tbody tr td:first-child b', (bs) => bs.map((b) => b.textContent.trim()));
ok(!activos.includes('Terusi') && activos.includes('Terusi Costanera'), '«Terusi» ya no aparece como cliente activo');
await adm.screenshot({ path: path.join(SALIDA, 'oficina-clientes-1280.png'), fullPage: true });
await adm.click('button[data-cli="deshacer"]');
await adm.waitForFunction(() => !document.querySelector('button[data-cli="deshacer"]'), null, { timeout: 8000 });
ok(true, 'y se deshace desde la misma pantalla');

// FC.5: el contrato y el cobro, en la ficha. Los carga administración.
await adm.locator('#clientes tbody tr', { hasText: 'Los Azules Prueba' }).locator('button[data-cli="editar"]').click();
await adm.waitForSelector('#ctr-form', { timeout: 8000 });
ok(/Sin contrato cargado/.test(await adm.innerText('#cli-cobro')) && /se le cobra por visita/.test(await adm.innerText('#cli-cobro')),
   'la ficha dice que no tiene contrato y que este mes se le cobra por visita');
await adm.fill('#ctr-numero', 'OC-PRUEBA-77');
await adm.fill('#ctr-proyecto', 'Proyecto de Prueba');
await adm.selectOption('#ctr-moneda', 'USD');
await adm.fill('#ctr-monto', '120.000,50');
await adm.fill('#ctr-desde', '2026-01-01');
await adm.click('#ctr-guardar');
await adm.waitForFunction(() => /OC-PRUEBA-77/.test(document.querySelector('#cli-cobro')?.innerText ?? ''), null, { timeout: 8000 });
ok(/US\$ 120\.000,50/.test(await adm.innerText('#cli-cobro')), 'administración carga el contrato en dólares, y se ve con su moneda',
   await adm.innerText('#cli-cobro'));
const mesHoy = new Date(Date.now() - 3 * 3600e3).toISOString().slice(0, 7);
const [anioHoy, nMes] = mesHoy.split('-').map(Number);
const mesProx = nMes === 12 ? `${anioHoy + 1}-01` : `${anioHoy}-${String(nMes + 1).padStart(2, '0')}`;
await adm.fill('#cobro-desde', mesProx);
await adm.selectOption('#cobro-modo', 'abono');
await adm.click('button[data-cli="cobro-guardar"]');
await adm.waitForSelector('#cobro-error:not([hidden])', { timeout: 5000 });
ok(/por qué/.test(await adm.textContent('#cobro-error')), 'sin motivo no cambia el cobro, y lo dice en la pantalla');
await adm.fill('#cobro-motivo', 'Abono desde el corte (prueba)');
await adm.click('button[data-cli="cobro-guardar"]');
await adm.waitForFunction(() => /Cobro guardado/.test(document.querySelector('#cobro-aviso')?.innerText ?? ''), null, { timeout: 8000 });
ok(await adm.innerText('#cli-cobro').then((t) => t.includes('Desde ' + mesProx.slice(5) + '/' + mesProx.slice(0, 4) + ': por abono mensual')),
   'el abono desde el mes que viene queda en la historia del cobro');
await adm.setViewportSize({ width: 390, height: 844 });
await esperar(300);
const desbordeCobro = await adm.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
ok(desbordeCobro <= 0, 'la ficha con el contrato y el cobro no se desborda a 390 px', desbordeCobro + ' px');
await adm.screenshot({ path: path.join(SALIDA, 'oficina-cliente-cobro-390.png'), fullPage: true });
await adm.setViewportSize({ width: 1280, height: 900 });
// Cada pestaña carga sus datos una vez: la coordinación recarga para ver lo nuevo.
await page.reload({ waitUntil: 'load' });
if (await page.isHidden('#clientes table')) await page.click('.pestana[data-vista="clientes"]');
await page.waitForFunction(() => /Los Azules Prueba/.test(document.querySelector('#clientes tbody')?.innerText ?? ''), null, { timeout: 10000 });
await page.locator('#clientes tbody tr', { hasText: 'Los Azules Prueba' }).locator('button[data-cli="editar"]').click();
await page.waitForSelector('#cli-cobro', { timeout: 8000 });
ok(/OC-PRUEBA-77/.test(await page.innerText('#cli-cobro')) && await page.locator('#ctr-form, #cobro-form').count() === 0,
   'la coordinación ve el contrato y el cobro, sin poder cambiarlos');
await page.click('button[data-cli="cerrar"]');

titulo('6b. Tarifas (F3.2)');
await adm.click('.pestana[data-vista="tarifas"]');
await adm.waitForSelector('button[data-tar="nueva"]', { timeout: 10000 });
ok(/Sin tarifa vigente no se puede facturar/.test(await adm.innerText('#tarifas')), 'sin tarifas, lo dice y dice por qué importa');
await adm.click('button[data-tar="nueva"]');
await adm.fill('#tar-f-unit', '12,505');
await adm.click('button[data-tar="guardar"]');
await adm.waitForSelector('#tar-error:not([hidden])', { timeout: 5000 });
ok(/no es un importe/.test(await adm.textContent('#tar-error')), 'un importe con tres decimales se rechaza antes de mandarlo');
await adm.fill('#tar-f-unit', '15.000');
await adm.fill('#tar-f-min', '30.000,00');
await adm.fill('#tar-f-nota', 'Lista general de prueba');
await adm.click('button[data-tar="guardar"]');
await adm.waitForSelector('#tarifas tr[data-tarifa]', { timeout: 8000 });
const filaTar = await adm.innerText('#tarifas tr[data-tarifa]');
ok(/\$ 15\.000,00/.test(filaTar) && /\$ 30\.000,00/.test(filaTar) && /vale hoy/.test(filaTar),
   'se carga la lista general y se lee en pesos, con su vigencia', filaTar.replace(/\s+/g, ' ').slice(0, 90));

await adm.selectOption('#cot-cliente', { label: 'Rotar SAS' });
await adm.fill('#cot-cantidad', '1');
await adm.click('button[data-tar="cotizar"]');
await adm.waitForFunction(() => /Subtotal/.test(document.getElementById('cot-resultado')?.innerText ?? ''), null, { timeout: 8000 });
const cot = await adm.innerText('#cot-resultado');
ok(/Mínimo por visita/.test(cot) && /\$ 30\.000,00/.test(cot) && /lista general/.test(cot),
   'la cotización de 1 baño cobra el mínimo y dice de qué lista sale', cot.replace(/\s+/g, ' ').slice(0, 90));

await adm.click('button[data-tar="nueva"]');
await adm.fill('#tar-f-unit', '16.000');
await adm.click('button[data-tar="guardar"]');
await adm.waitForSelector('#tar-error:not([hidden])', { timeout: 5000 });
ok(/Ya hay una tarifa/.test(await adm.textContent('#tar-error')), 'una superpuesta se rechaza con el motivo a la vista');
await adm.click('button[data-tar="cancelar"]');

await adm.click('button[data-tar="cerrar"]');
await adm.waitForSelector('button[data-tar="confirmar-cierre"]', { timeout: 5000 });
await adm.click('button[data-tar="confirmar-cierre"]');
await adm.waitForFunction(() => document.querySelector('#tarifas tr[data-tarifa]') && !document.querySelector('button[data-tar="cerrar"]'), null, { timeout: 8000 });
ok(/→ \d\d\/\d\d\/\d{4}/.test(await adm.innerText('#tarifas tr[data-tarifa]')), 'se cierra con fecha, y cerrada ya no ofrece cerrarse de nuevo');
await adm.screenshot({ path: path.join(SALIDA, 'oficina-tarifas-1280.png'), fullPage: true });

await page.click('.pestana[data-vista="tarifas"]');
await page.waitForSelector('#tarifas tr[data-tarifa]', { timeout: 10000 });
ok(await page.locator('button[data-tar="nueva"], button[data-tar="cerrar"]').count() === 0,
   'la coordinación ve y cotiza, pero no carga ni cierra precios');

titulo('6c. Facturación (F3.3)');
if (sem.firma) {
  await adm.click('.pestana[data-vista="facturacion"]');
  await adm.waitForSelector('button[data-fac="elegir"]', { timeout: 10000 });
  const cliFac = (await adm.locator('button[data-fac="elegir"]').first().locator('xpath=ancestor::tr').locator('td b').innerText()).trim();
  ok(cliFac !== '', 'lo certificado del día aparece en «Por facturar», con su cliente', cliFac);
  await adm.locator('button[data-fac="elegir"]').first().click();
  await adm.waitForFunction(() => /falta|Neto/.test(document.getElementById('fac-previa')?.innerText ?? ''), null, { timeout: 8000 });
  if (/le falta/.test(await adm.innerText('#fac-previa'))) {
    ok(await adm.locator('button[data-fac="armar"]').count() === 0, 'a un cliente sin datos fiscales no se le ofrece armar, y se dice qué falta');
    // Se completan sus datos desde Clientes, como lo haría la oficina.
    await adm.click('.pestana[data-vista="clientes"]');
    await adm.waitForSelector('#clientes table', { timeout: 10000 });
    const exacto = new RegExp('^' + cliFac.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '$');
    await adm.locator('#clientes tbody tr').filter({ has: adm.locator('td:first-child b', { hasText: exacto }) })
      .locator('button[data-cli="editar"]').click();
    await adm.fill('#cli-razon', cliFac + ' S.A.');
    await adm.fill('#cli-cuit', '30-71792648-6');
    await adm.selectOption('#cli-iva', 'responsable_inscripto');
    await adm.click('button[data-cli="guardar"]');
    await adm.waitForSelector('#cli-form', { state: 'detached', timeout: 8000 });
    await adm.click('.pestana[data-vista="facturacion"]');
    await adm.locator('button[data-fac="elegir"]').first().click();
  }
  await adm.waitForSelector('button[data-fac="armar"]', { timeout: 8000 });
  const previa = await adm.innerText('#fac-previa');
  ok(/Neto/.test(previa) && /IVA 21 %/.test(previa) && /factura A/.test(previa),
     'la vista previa muestra las líneas, el neto, el IVA y el tipo de factura', (previa.match(/Total[^\n]*\n?[^\n]*/) ?? [''])[0].replace(/\s+/g, ' '));
  await adm.click('button[data-fac="armar"]');
  await adm.waitForSelector('#facturacion tr[data-propuesta]', { timeout: 8000 });
  ok(/borrador/.test(await adm.innerText('#facturacion tr[data-propuesta]')), 'se arma, y queda como borrador');
  ok(await adm.locator('button[data-fac="elegir"]').count() === 0, 'y ese trabajo ya no está «por facturar»');
  await adm.click('#facturacion tr[data-propuesta] button[data-fac="ver"]');
  await adm.waitForSelector('#facturacion .fac-detalle table', { timeout: 8000 });
  ok(/REM-A-\d{6}/.test(await adm.innerText('#facturacion .fac-detalle')), 'cada línea dice de qué remito sale');
  await adm.screenshot({ path: path.join(SALIDA, 'oficina-facturacion-1280.png'), fullPage: true });
  await adm.click('#facturacion tr[data-propuesta] button[data-fac="descartar"]');
  await adm.click('button[data-fac="confirmar-descarte"]');
  await adm.waitForSelector('#fac-error:not([hidden])', { timeout: 5000 });
  ok(true, 'descartar sin motivo no se puede');
  await adm.fill('#fac-motivo', 'Prueba de la pantalla');
  await adm.click('button[data-fac="confirmar-descarte"]');
  await adm.waitForFunction(() => /descartada/.test(document.querySelector('#facturacion tr[data-propuesta]')?.innerText ?? ''), null, { timeout: 8000 });
  ok(await adm.locator('button[data-fac="elegir"]').count() > 0, 'descartada, su trabajo vuelve a estar por facturar');

  // F3.4: se vuelve a armar, se aprueba y se corrige con una nota de crédito.
  await adm.locator('button[data-fac="elegir"]').first().click();
  await adm.waitForSelector('button[data-fac="armar"]', { timeout: 8000 });
  await adm.click('button[data-fac="armar"]');
  await adm.waitForSelector('#facturacion button[data-fac="aprobar"]', { timeout: 8000 });
  await adm.click('#facturacion button[data-fac="ver"] >> nth=0');
  await adm.waitForSelector('#facturacion .fac-detalle table', { timeout: 8000 });
  ok(await adm.locator('#facturacion .fac-detalle button[data-fac="quitar"]').count() > 0, 'un borrador ofrece quitar líneas');
  await adm.click('#facturacion button[data-fac="aprobar"]');
  await adm.waitForFunction(() => /PF-A-\d{6}/.test(document.querySelector('#facturacion tr[data-propuesta]')?.innerText ?? ''), null, { timeout: 8000 });
  const filaAp = await adm.innerText('#facturacion tr[data-propuesta]');
  ok(/aprobada/.test(filaAp) && !/Descartar|Aprobar/.test(filaAp), 'aprobada: toma número PF-A y ya no ofrece ni aprobar ni descartar',
     (filaAp.match(/PF-A-\d+/) ?? [''])[0]);
  await adm.click('#facturacion tr[data-propuesta] button[data-fac="ver"]');
  await adm.waitForSelector('#aj-form', { timeout: 8000 });
  ok(await adm.locator('#facturacion .fac-detalle button[data-fac="quitar"]').count() === 0, 'y no ofrece quitar líneas: se corrige con notas');
  await adm.fill('#aj-desc', 'Descuento acordado');
  await adm.fill('#aj-importe', '5.000,555');
  await adm.fill('#aj-motivo', 'Acuerdo comercial');
  await adm.click('button[data-fac="ajustar"]');
  await adm.waitForSelector('#fac-error:not([hidden])', { timeout: 5000 });
  ok(/15\.000,00/.test(await adm.textContent('#fac-error')), 'un importe mal escrito se frena antes de mandarlo');
  await adm.fill('#aj-importe', '5.000');
  await adm.click('button[data-fac="ajustar"]');
  await adm.waitForFunction(() => /NC-A-\d{6}/.test(document.querySelector('#facturacion .fac-ajustes')?.innerText ?? ''), null, { timeout: 8000 });
  const aj = await adm.innerText('#facturacion .fac-ajustes');
  ok(/NC-A-000001/.test(aj) && /\$ 6\.050,00/.test(aj) && /Queda por cobrar/.test(aj),
     'la NC sale con su número, $ 5.000 + IVA = $ 6.050, y el saldo a la vista', (aj.match(/Queda por cobrar: [^\n]*/) ?? [''])[0]);
  await adm.screenshot({ path: path.join(SALIDA, 'oficina-facturacion-aprobada-1280.png'), fullPage: true });

  // F3.5: la planilla contable se baja desde la misma pantalla.
  const [bajada] = await Promise.all([
    adm.waitForEvent('download', { timeout: 10000 }).catch(() => null),
    adm.click('button[data-fac="exportar"][data-tipo="comprobantes"]'),
  ]);
  const csv = bajada ? fs.readFileSync(await bajada.path(), 'utf8') : '';
  ok(/^﻿tipo;numero;/.test(csv) && /PF-A-000001/.test(csv) && /NC-A-000001/.test(csv) && /\r\nTOTAL 2;/.test(csv),
     'la planilla contable se baja con la PF, la NC y su fila de control', bajada ? bajada.suggestedFilename() : 'sin descarga');
} else {
  console.log('  (sin sodium no hay trabajo certificado que facturar)');
}

titulo('6d. Recursos (F3.6)');
await adm.click('.pestana[data-vista="recursos"]');
await adm.waitForSelector('button[data-rec="nueva-persona"]', { timeout: 10000 });
await adm.click('button[data-rec="nueva-persona"]');
await adm.fill('#rp-nombre', 'Chofer de Prueba');
await adm.fill('#rp-dni', '31.222.333');
await adm.selectOption('#rp-rol', 'chofer');
await adm.click('button[data-rec="guardar-persona"]');
await adm.waitForFunction(() => /Chofer de Prueba/.test(document.getElementById('recursos')?.innerText ?? ''), null, { timeout: 8000 });
const alertasRec = await adm.innerText('#recursos .rec-alertas');
ok(/falta[\s\S]*Chofer de Prueba[\s\S]*Licencia/.test(alertasRec), 'un chofer nuevo aparece arriba: le falta la licencia');
await adm.locator('#recursos .rec-alertas li', { hasText: 'Licencia' }).filter({ hasText: 'Chofer de Prueba' }).locator('button').click();
const ayer = new Date(Date.now() - 27 * 3600e3).toISOString().slice(0, 10);
await adm.fill('#rv-vence', ayer);
await adm.click('button[data-rec="guardar-venc"]');
await adm.waitForFunction(() => /vencido/.test(document.querySelector('#recursos .rec-alertas')?.innerText ?? ''), null, { timeout: 8000 });
ok(/vencido[\s\S]*Chofer de Prueba/.test(await adm.innerText('#recursos .rec-alertas')), 'cargada vencida ayer, pasa a «vencido»');
ok(/no habilitada/.test(await adm.locator('#recursos tr', { hasText: 'Chofer de Prueba' }).innerText()), 'y la persona figura no habilitada');

await adm.click('button[data-rec="nuevos-activos"]');
await adm.fill('#ra-hasta', '3');
await adm.click('button[data-rec="guardar-activos"]');
await adm.waitForSelector('#recursos tr[data-activo]', { timeout: 8000 });
ok(await adm.locator('#recursos tr[data-activo]').count() === 3, 'se dan de alta B-001 a B-003');
await adm.locator('#recursos tr[data-activo]').first().locator('button[data-rec="mover"]').click();
await adm.selectOption('#rm-destino', { index: 2 });
await adm.click('button[data-rec="confirmar-mover"]');
await adm.waitForFunction(() => /instalado/.test(document.querySelector('#recursos tr[data-activo]')?.innerText ?? ''), null, { timeout: 8000 });
ok(true, 'y B-001 se mueve a un sitio: queda «instalado»');
await adm.fill('#rec-cua-nombre', 'Cuadrilla Norte');
await adm.click('button[data-rec="cuadrilla"]');
await adm.waitForSelector('button[data-rec="sumar"]', { timeout: 8000 });
await adm.click('button[data-rec="sumar"]');
await adm.waitForFunction(() => /Sacar/.test(document.querySelector('#recursos .rec-cuadrilla')?.innerText ?? ''), null, { timeout: 8000 });
ok(true, 'se arma una cuadrilla y se le suma una persona');
await adm.screenshot({ path: path.join(SALIDA, 'oficina-recursos-1280.png'), fullPage: true });

titulo('6e. Planificación (F3.7)');
await adm.click('.pestana[data-vista="planificacion"]');
await adm.waitForSelector('button[data-plan="nueva-asig"]', { timeout: 10000 });
await adm.click('button[data-plan="nueva-asig"]');
await adm.selectOption('#pa-ruta', { index: 1 });
await adm.selectOption('#pa-vehiculo', { index: 1 });
await adm.click('button[data-plan="guardar-asig"]');
await adm.waitForSelector('#planificacion .plan-asig', { timeout: 8000 });
ok(/Cuadrilla Norte/.test(await adm.innerText('#planificacion .plan-dia')), 'hoy: la cuadrilla asignada a la ruta del día');
ok(/Chofer de Prueba[\s\S]*Licencia de conducir vencida/.test(await adm.innerText('#planificacion')),
   'y la advertencia: su chofer tiene la licencia vencida');
await adm.click('button[data-plan="nueva-asig"]');
await adm.click('button[data-plan="guardar-asig"]');
await adm.waitForSelector('#plan-error:not([hidden])', { timeout: 5000 });
ok(/ya está asignada/.test(await adm.textContent('#plan-error')), 'la misma cuadrilla dos veces el mismo día se rechaza en la pantalla',
   await adm.textContent('#plan-error'));
await adm.click('button[data-plan="cerrar"]');
await adm.click('button[data-plan="nueva-campana"]');
await adm.fill('#pc-nombre', 'Los Azules');
ok(await adm.isDisabled('#pc-sitio'), 'sin cliente elegido, el punto no se puede elegir');
await adm.selectOption('#pc-cliente', { label: 'Los Azules Prueba' });
const puntosCampana = await adm.$$eval('#pc-sitio option', (os) => os.map((o) => o.textContent));
ok(puntosCampana.includes('Km 0') && !puntosCampana.includes('Km 22'),
   'la campaña ofrece los puntos activos de su cliente (no el dado de baja)', puntosCampana.join(' | '));
await adm.selectOption('#pc-sitio', { label: 'Km 0' });
await adm.locator('.plan-activos input').nth(1).check();
await adm.click('button[data-plan="guardar-campana"]');
await adm.waitForFunction(() => /Los Azules/.test(document.getElementById('planificacion')?.innerText ?? ''), null, { timeout: 8000 });
ok(await adm.locator('#planificacion .plan-asig--campana').count() === 4, 'la campaña de Los Azules ocupa sus cuatro días en la grilla');
await adm.screenshot({ path: path.join(SALIDA, 'oficina-planificacion-1280.png'), fullPage: true });

titulo('6f. Flota en vivo (F3.8)');
// Una unidad con dos posiciones, como las deja el cron de Wialon (que acá no
// corre: prueba_flota lo prueba contra un Wialon simulado).
const gps = path.join(SALIDA, 'gps_sembrar.php');
const posicion = (lat) => {
  fs.writeFileSync(gps, `<?php require '${distFw}/api/lib/bootstrap.php';
$u = Db::col("SELECT id FROM gps_unidad WHERE wialon_id = 777");
if ($u === null) { Db::q("INSERT INTO gps_unidad (wialon_id, nombre, vehiculo_id, activa, creado_utc) VALUES (777, 'AH102HY', (SELECT id FROM vehiculo WHERE patente = 'AH102HY'), 1, UTC_TIMESTAMP())"); $u = Db::insertarId(); }
Db::q("INSERT INTO gps_posicion (unidad_id, ts_utc, lat, lon, velocidad) VALUES (:u, UTC_TIMESTAMP(), :la, -68.53, 35)", [':u' => $u, ':la' => ${lat}]);
Db::q("INSERT INTO gps_estado (id, ultimo_ok_utc) VALUES (1, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE ultimo_ok_utc = UTC_TIMESTAMP()");`);
  execSync(`"${PHP}" ${PHP_ARGS.join(' ')} "${gps}"`, { env: { ...process.env, CAMCA_PRIV: sem.priv } });
};
posicion(-31.5401);
await page.setViewportSize({ width: 1280, height: 900 });
// Desde acá y hasta el final de la sección: todo pedido del navegador a un
// origen que no sea el propio. Con el mapa de calles no tiene que haber ninguno.
const ajenosFlota = [];
const anotarAjeno = (r) => { if (/^https?:/.test(r.url()) && !r.url().startsWith(URL_BASE)) ajenosFlota.push(r.url()); };
page.on('request', anotarAjeno);
await page.click('.pestana[data-vista="flota"]');
await page.click('#flota-actualizar').catch(() => {});
await page.waitForSelector('#flota .flota-unidad', { timeout: 10000 });
ok(await page.locator('#flota .flota-unidad').count() === 1 && /AH102HY/.test(await page.innerText('#flota table')),
   'la unidad aparece en el mapa y en la tabla');
ok(/se actualiza sola cada 30 s/.test(await page.innerText('#flota-hora')), 'y la pantalla dice cada cuánto se actualiza');
await esperar(1100);
posicion(-31.5300);
await page.click('#flota-actualizar');
await page.waitForFunction(() => /-31\.53000/.test(document.querySelector('#flota table')?.innerText ?? ''), null, { timeout: 8000 });
ok(await page.locator('#flota .flota-rastro').count() === 1, 'la nueva posición llega sin recargar la página, con el rastro de la última hora');

// --- El mapa de calles: las teselas llegan por el propio servidor.
await page.waitForSelector('#flota-mapa .mc-tesela--lista', { timeout: 20000 }).catch(() => {});

ok(await page.locator('#flota-mapa .mc-tesela--lista').count() > 0 && /OpenStreetMap/.test(await page.innerText('#flota-mapa .mc-atribucion')),
   'el mapa tiene calles debajo, y dice de quién es el mapa');
ok(teselasPedidas.length > 0 && teselasPedidas.every((t) => t.includes('|CAMCA-Plataforma/')),
   'las teselas se las pide el servidor al proveedor, identificándose', teselasPedidas.length + ' teselas');

// --- La rueda del mouse es de la página, siempre. El mapa mide más de media
// pantalla: si se la quedara, quien baja por el panel quedaría atrapado en él.
// Lo acerca sólo con Ctrl. Con la rueda de verdad, que es lo que ninguna otra
// prueba hacía.
await page.setViewportSize({ width: 1280, height: 620 });
await esperar(300);
const zoomMapa = () => page.$eval('#flota-mapa', (m) => Number(m.dataset.zoom));
const yPanel = () => page.evaluate(() => Math.round(window.scrollY));
// Deja el mapa arriba de la ventana (queda página para subir) y devuelve un
// punto suyo que no sea la unidad, que está en el centro, ni un botón.
const mapaArriba = async () => {
  await page.$eval('#flota-mapa', (m) => m.scrollIntoView({ block: 'start' }));
  await esperar(200);
  return page.$eval('#flota-mapa', (m) => { const r = m.getBoundingClientRect(); return { x: r.left + r.width * 0.75, y: r.top + r.height * 0.6 }; });
};
const rodar = async (delta) => { const y = await yPanel(); await page.mouse.wheel(0, delta); await esperar(500); return (await yPanel()) - y; };

await page.evaluate(() => window.scrollTo(0, 0));
await page.mouse.move(640, 30);
const bajoPanel = await rodar(200);
ok(bajoPanel >= 150, 'la rueda del mouse baja el panel', bajoPanel + ' px');

let pm = await mapaArriba();
const zoomAntes = await zoomMapa();
await page.mouse.move(pm.x, pm.y);
const sinClic = await rodar(-200);
ok(sinClic <= -100 && await zoomMapa() === zoomAntes,
   'con el puntero sobre el mapa la rueda sigue moviendo la página', sinClic + ' px · zoom ' + await zoomMapa());

// El caso que atrapaba: se arrastra el mapa, o se le hace clic, y después se
// quiere seguir bajando sin sacar el puntero de encima.
pm = await mapaArriba();
await page.mouse.move(pm.x, pm.y);
await page.mouse.down();
await page.mouse.move(pm.x - 60, pm.y - 20, { steps: 4 });
await page.mouse.up();
const trasArrastrar = await rodar(-200);
ok(trasArrastrar <= -100 && await zoomMapa() === zoomAntes,
   'también después de arrastrarlo o de hacerle clic: la rueda no queda atrapada en el mapa', trasArrastrar + ' px · zoom ' + await zoomMapa());

pm = await mapaArriba();
await page.mouse.move(pm.x, pm.y);
await page.keyboard.down('Control');
const conCtrl = await rodar(-200);
const acercado = await zoomMapa();
const conCtrlVuelta = await rodar(200);
await page.keyboard.up('Control');
ok(conCtrl === 0 && acercado === zoomAntes + 1,
   'con Ctrl apretada la rueda acerca el mapa y la página queda quieta', conCtrl + ' px · zoom ' + zoomAntes + ' → ' + acercado);
ok(conCtrlVuelta === 0 && await zoomMapa() === zoomAntes, 'y hacia el otro lado lo aleja', 'zoom ' + await zoomMapa());
const ayudaMapa = await page.$eval('#flota-mapa .mc-ayuda', (p) => ({ texto: p.textContent, visible: getComputedStyle(p).display !== 'none' && p.getBoundingClientRect().height > 0 }));
ok(ayudaMapa.visible && /Ctrl/.test(ayudaMapa.texto), 'y el mapa lo dice, que no se adivina', ayudaMapa.texto);
await page.click('#flota-mapa button[data-mapa="todo"]');
await page.mouse.move(5, 5);
await page.evaluate(() => window.scrollTo(0, 0));
await page.setViewportSize({ width: 1280, height: 900 });
await esperar(300);

// --- El recorrido de un día. Hoy: las dos posiciones de recién, con la ruta
// que ese camión tiene asignada. Ayer: un viaje con una detención de doce
// minutos en un sitio conocido, un día sin ruta.
fs.writeFileSync(gps, `<?php require '${distFw}/api/lib/bootstrap.php';
$u = (int) Db::col("SELECT id FROM gps_unidad WHERE wialon_id = 777");
Db::q("UPDATE jornada SET vehiculo_id = (SELECT id FROM vehiculo WHERE patente = 'AH102HY') WHERE id = 800");
$s = Db::una('SELECT s.nombre, s.lat, s.lon FROM parada_ejecucion pe JOIN sitio s ON s.id = pe.sitio_id WHERE pe.jornada_id = 800 ORDER BY pe.orden LIMIT 1');
$b = Db::una('SELECT lat, lon FROM base_operativa ORDER BY id LIMIT 1');
$t0 = strtotime(gmdate('Y-m-d', time() - 3 * 3600 - 86400) . ' 13:00:00');
$en = static fn(float $f): array => [$b['lat'] + ($s['lat'] - $b['lat']) * $f, $b['lon'] + ($s['lon'] - $b['lon']) * $f];
$pts = [[0, $en(0), 0], [2, $en(0.25), 40], [4, $en(0.5), 42], [6, $en(0.75), 38]];
for ($k = 0; $k < 7; $k++) $pts[] = [10 + 2 * $k, $en(1), 0];
array_push($pts, [26, $en(0.6), 41], [30, $en(0.2), 40], [34, $en(0), 0]);
foreach ($pts as [$m, $c, $v]) {
  Db::q('INSERT INTO gps_posicion (unidad_id, ts_utc, lat, lon, velocidad) VALUES (:u, FROM_UNIXTIME(:t), :la, :lo, :v)',
        [':u' => $u, ':t' => $t0 + $m * 60, ':la' => $c[0], ':lo' => $c[1], ':v' => $v]);
}
echo json_encode(['unidad' => $u, 'sitio' => $s['nombre']]);`);
const recFlota = JSON.parse(execSync(`"${PHP}" ${PHP_ARGS.join(' ')} "${gps}"`, { encoding: 'utf8', env: { ...process.env, CAMCA_PRIV: sem.priv } }).trim());

await page.click('#flota button[data-flota="recorrido"][data-unidad="' + recFlota.unidad + '"]');
await page.waitForFunction(() => /Recorrido de hoy/.test(document.getElementById('flota-hora')?.textContent ?? ''), null, { timeout: 10000 });
ok(await page.locator('#flota .flota-parada').count() === sem.paradas.length && await page.locator('#flota .flota-traza').count() >= 1,
   '«Ver recorrido» abre el de hoy de esa unidad, con las paradas de la ruta que tiene asignada', await page.locator('#flota .flota-parada').count() + ' paradas');
ok(await page.locator('#flota-dias .flota-dia').count() === 2 && await page.inputValue('#flota-unidad') === String(recFlota.unidad),
   'y ofrece los días que tienen recorrido, sin que haya que adivinarlos');

await page.locator('#flota-dias .flota-dia').nth(1).click();
await page.waitForFunction(() => /Recorrido del /.test(document.getElementById('flota-hora')?.textContent ?? ''), null, { timeout: 10000 });
const detFlota = page.locator('#flota-detalle table tbody tr');
ok(await detFlota.count() === 1 && (await detFlota.first().innerText()).includes(recFlota.sitio) && /12 min/.test(await detFlota.first().innerText()),
   'el día anterior: una sola detención, de doce minutos, con el nombre del sitio', (await detFlota.first().innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 90));
ok(await page.locator('#flota-resumen .conteos li').count() === 6 && /no tenía una ruta asignada/.test(await page.innerText('#flota-resumen'))
   && /aproximado por posiciones/.test(await page.innerText('#flota-resumen')),
   'con el resumen del día, que dice que los km son aproximados (esa unidad no reporta odómetro) y que no había ruta');

// El deslizador corre el camión por el recorrido, y se puede reproducir.
const marcaCursor = () => page.getAttribute('#flota-cursor-m', 'transform');
const alFinal = { hora: await page.innerText('#flota-cursor-hora'), marca: await marcaCursor() };
await page.$eval('#flota-cursor', (el) => { el.value = '2'; el.dispatchEvent(new Event('input', { bubbles: true })); });
ok(/^10:04 · 4\d km\/h$/.test(await page.innerText('#flota-cursor-hora')) && await marcaCursor() !== alFinal.marca,
   'al mover el deslizador la marca del camión va a ese punto, y dice la hora y la velocidad', await page.innerText('#flota-cursor-hora'));
// El clic y la lectura van en el mismo paso: el recorrido de prueba es corto
// y termina en medio segundo.
const alReproducir = await page.$eval('#flota button[data-flota="reproducir"]', (b) => { b.click(); return b.textContent; });
ok(alReproducir === 'Pausar', '«Reproducir el recorrido» lo pone en marcha', alReproducir);
await page.waitForFunction(() => document.querySelector('#flota button[data-flota="reproducir"]')?.textContent === 'Reproducir el recorrido', null, { timeout: 10000 });
ok(await page.innerText('#flota-cursor-hora') === alFinal.hora && await marcaCursor() === alFinal.marca,
   'y termina solo, en la última posición del día', await page.innerText('#flota-cursor-hora'));

// Del cierre del día al mapa: el camión de esa ruta, ese día.
await page.click('.pestana[data-vista="jornadas"]');
await page.click('#btn-hoy');
await page.waitForSelector('#jornadas button[data-recorrido]', { timeout: 10000 });
await page.click('#jornadas button[data-recorrido]');
await page.waitForFunction(() => /Recorrido de hoy/.test(document.getElementById('flota-hora')?.textContent ?? ''), null, { timeout: 10000 });
ok(await page.getAttribute('.pestana[data-vista="flota"]', 'aria-pressed') === 'true' && await page.inputValue('#flota-fecha') === sem.fecha
   && await page.inputValue('#flota-unidad') === String(recFlota.unidad),
   'desde el cierre del día, «Ver el recorrido del camión» abre el de esa unidad en esa fecha');

// Cuando el rastreo no está en vivo, la pantalla dice por qué.
const estadoGps = (sql) => {
  fs.writeFileSync(gps, `<?php require '${distFw}/api/lib/bootstrap.php'; Db::q("${sql}");`);
  execSync(`"${PHP}" ${PHP_ARGS.join(' ')} "${gps}"`, { env: { ...process.env, CAMCA_PRIV: sem.priv } });
};
estadoGps("UPDATE gps_estado SET ultimo_error = 'Wialon error 8: token invalido o vencido', backoff_hasta = UTC_TIMESTAMP() + INTERVAL 6 HOUR WHERE id = 1");
await page.click('#flota button[data-vista="vivo"]');
await page.click('#flota-actualizar');
await page.waitForFunction(() => /no está respondiendo/.test(document.getElementById('flota-aviso')?.textContent ?? ''), null, { timeout: 10000 }).catch(() => {});
const avisoFlota = await page.innerText('#flota-aviso');
ok(/token invalido o vencido/.test(avisoFlota) && /Se vuelve a intentar el/.test(avisoFlota) && /hay que cargar uno nuevo/.test(avisoFlota),
   'con Wialon rechazando el token, el aviso dice la causa, cuándo se reintenta y qué hay que hacer', avisoFlota.slice(0, 110));
estadoGps("UPDATE gps_estado SET ultimo_error = NULL, backoff_hasta = NULL, ultimo_ok_utc = UTC_TIMESTAMP() WHERE id = 1");
await page.click('#flota-actualizar');
await page.waitForFunction(() => (document.getElementById('flota-aviso')?.textContent ?? '') === '', null, { timeout: 10000 }).catch(() => {});
ok(await page.innerText('#flota-aviso') === '', 'y cuando vuelve a responder, el aviso se va');

page.off('request', anotarAjeno);
ok(ajenosFlota.length === 0, 'en toda la sección el navegador no le pidió nada a otro origen: ni a Wialon ni al proveedor del mapa', ajenosFlota.slice(0, 2).join(' '));
await page.screenshot({ path: path.join(SALIDA, 'oficina-flota-1280.png'), fullPage: true });

titulo('6g. Indicadores (F3.9)');
await page.click('.pestana[data-vista="indicadores"]');
await page.waitForSelector('#indicadores .ind-hero', { timeout: 10000 });
ok(await page.locator('#indicadores .ind-fig').count() === 4 && /Cumplimiento/.test(await page.innerText('#indicadores .ind-tile--hero')),
   'el tablero abre con el cumplimiento arriba y los cuatro gráficos');
await page.locator('#indicadores .ind-hit').first().hover();
ok(!(await page.isHidden('#ind-tip')) && /:/.test(await page.textContent('#ind-tip')), 'pasar por un día muestra su valor', await page.textContent('#ind-tip'));
await page.locator('#indicadores .ind-tabla summary').first().click();
ok(await page.locator('#indicadores .ind-tabla[open] tbody tr').count() > 0, 'y cada gráfico tiene su tabla');
await page.click('#ind-filtro button[data-dias="7"]');
await page.waitForFunction(() => document.querySelectorAll('#indicadores .ind-tabla tbody')[0]?.children.length === 7, null, { timeout: 8000 });
ok(true, 'el filtro de 7 días rige todo lo de abajo');
await page.screenshot({ path: path.join(SALIDA, 'oficina-indicadores-1280.png'), fullPage: true });

titulo('6i. Documentos controlados (F4.1)');
await page.click('.pestana[data-vista="ambiente"]');
await page.waitForSelector('button[data-sga="nuevo"]', { timeout: 10000 });
await page.click('button[data-sga="nuevo"]');
await page.fill('#sga-codigo', 'pr-amb-001');
await page.fill('#sga-titulo', 'Disposición de efluentes de baños químicos');
await page.click('button[data-sga="crear"]');
await page.waitForSelector('#amb-panel input[type=file]', { timeout: 8000 });
ok(/PR-AMB-001/.test(await page.innerText('#amb-panel')), 'la coordinación crea PR-AMB-001 y se abre su ficha con la v1 en borrador');
ok(await page.isDisabled('#amb-panel button[data-sga="enviar"]'), 'sin PDF no se puede enviar a revisión');
await page.setInputFiles('#amb-panel input[type=file]', { name: 'pr-amb-001.pdf', mimeType: 'application/pdf',
  buffer: Buffer.from('%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n') });
await page.click('#amb-panel button[data-sga="subir"]');
await page.waitForSelector('#amb-panel button[data-sga="enviar"]:not([disabled])', { timeout: 8000 });
ok(/sha256/.test(await page.innerText('#amb-panel')), 'sube el PDF y la ficha muestra su huella');
await page.click('#amb-panel button[data-sga="enviar"]');
await page.waitForFunction(() => /en revisión/.test(document.getElementById('amb-panel')?.innerText ?? ''), null, { timeout: 8000 });
ok(await page.locator('#amb-panel button[data-sga="aprobar"]').count() === 0, 'la envía a revisión, y la coordinación no ve «Aprobar»');
await page.locator('#amb-panel input[name="sga-dest"]').first().check();
await page.locator('#amb-panel input[name="sga-dest"]').nth(1).check();
await page.click('#amb-panel button[data-sga="destinatarios"]');
await page.waitForFunction(() => document.querySelectorAll('#amb-panel input[name="sga-dest"]:checked').length === 2, null, { timeout: 8000 });
ok(true, 'arma la lista de distribución');
await adm.click('.pestana[data-vista="ambiente"]');
await adm.waitForSelector('#ambiente tr[data-doc]', { timeout: 10000 });
await adm.locator('#ambiente tr[data-doc]', { hasText: 'PR-AMB-001' }).locator('button[data-sga="ver"]').click();
await adm.waitForSelector('#amb-panel button[data-sga="aprobar"]', { timeout: 8000 });
await adm.click('#amb-panel button[data-sga="aprobar"]');
await adm.waitForFunction(() => /vigente/.test(document.querySelector('#amb-panel tbody')?.innerText ?? ''), null, { timeout: 8000 });
ok(/Toma de conocimiento de la v1/.test(await adm.textContent('#amb-panel')) && /falta leer/.test(await adm.innerText('#amb-panel')),
   'la dirección la aprueba: v1 vigente, y la distribución pide tomar conocimiento');
ok(/en fecha/.test(await adm.innerText('#ambiente tr[data-doc]')), 'en la lista, con la revisión en fecha');
await adm.screenshot({ path: path.join(SALIDA, 'oficina-ambiente-1280.png'), fullPage: true });
await page.click('.pestana[data-vista="clientes"]');
await page.evaluate(() => { location.hash = ''; });
await page.reload({ waitUntil: 'load' });
await page.click('.pestana[data-vista="ambiente"]');
const leer = page.locator('#ambiente button[data-sga="leido"]');
if (await leer.count()) {
  await leer.first().click();
  await page.waitForFunction(() => !document.querySelector('#ambiente button[data-sga="leido"]'), null, { timeout: 8000 });
  ok(true, 'quien está en la lista ve «Tenés que leer», toma conocimiento, y el pendiente desaparece');
} else {
  ok(/Lo leí|Registrar entrega/.test(await adm.innerText('#amb-panel')), 'la toma de conocimiento queda pendiente para los destinatarios');
}

titulo('6j. Disposición de efluentes (F4.2)');
await adm.waitForSelector('#amb-disp .tar-cabeza', { timeout: 10000 });
ok(/No hay plantas cargadas/.test(await adm.innerText('#amb-disp')), 'sin plantas, la pantalla dice que no se puede registrar ninguna descarga');
await adm.click('#amb-disp .tar-cabeza button[data-sga="amb-nueva"]');
ok(await adm.isDisabled('#amb-planta') && /cargala primero/.test(await adm.innerText('#amb-panel'))
   && !(await adm.locator('#amb-panel button[data-sga="amb-guardar"]').count()),
   'sin plantas, el formulario de descarga no ofrece «Registrar» y la lista de plantas dice por qué está vacía');
await adm.click('#amb-panel button[data-sga="amb-planta"]');
await adm.waitForSelector('#pl-nombre', { timeout: 5000 });
ok(true, 'administración pasa del formulario de descarga al alta de la planta');
await adm.fill('#pl-nombre', 'Planta depuradora OSSE Rawson');
await adm.fill('#pl-hab', 'Res. 123/2025');
await adm.fill('#pl-vence', new Date(Date.now() + 200 * 86400e3).toISOString().slice(0, 10));
await adm.click('#amb-panel button[data-sga="amb-guardar-planta"]');
await adm.waitForFunction(() => /OSSE Rawson/.test(document.getElementById('amb-disp')?.innerText ?? ''), null, { timeout: 8000 });
ok(/vigente/.test(await adm.innerText('#amb-disp')), 'administración carga la planta habilitada');
await page.click('#amb-disp button[data-sga="amb-ver"]');
await page.waitForFunction(() => /OSSE Rawson/.test(document.getElementById('amb-disp')?.innerText ?? ''), null, { timeout: 8000 });
ok(/en plazo/.test(await page.innerText('#amb-disp tr[data-jornada]')), 'la jornada de hoy figura «en plazo»: todavía sin descarga, sin alarma');
await page.click('#amb-disp tr[data-jornada] button[data-sga="amb-nueva"]');
await page.fill('#amb-litros', '6000');
await page.fill('#amb-manifiesto', 'osse-00123');
ok(await page.isChecked('#amb-panel input[name="amb-jornada"]'), 'el formulario llega con la jornada ya marcada');
await page.click('#amb-panel button[data-sga="amb-guardar"]');
await page.waitForFunction(() => /OSSE-00123/.test(document.getElementById('amb-disp')?.innerText ?? '')
  || !(document.getElementById('sga-error')?.hidden ?? true), null, { timeout: 8000 });
if (await page.locator('#sga-error:not([hidden])').count()) console.log('  error en pantalla: ' + await page.textContent('#sga-error'));
ok(/OSSE-00123/.test(await page.innerText('#amb-disp')) && /trazada/.test(await page.innerText('#amb-disp tr[data-jornada]')),
   'la coordinación registra la descarga con su manifiesto y la jornada queda trazada');
const [registroAmb] = await Promise.all([ctx.waitForEvent('page'), page.click('#amb-disp button[data-sga="amb-registro"]')]);
await registroAmb.waitForFunction(() => document.body && /Registro de disposición/.test(document.body.innerText), null, { timeout: 10000 });
ok(/OSSE-00123/.test(await registroAmb.innerText('body')), 'y el registro del período se abre para imprimir, con la descarga');
await registroAmb.close();
await page.screenshot({ path: path.join(SALIDA, 'oficina-disposicion-1280.png'), fullPage: true });

titulo('6k. No conformidades (F4.3)');
await page.click('#amb-nc button[data-sga="nc-nueva"]');
await page.fill('#nc-titulo', 'Baño sin papel en la obra de Terusi');
await page.selectOption('#nc-origen', 'reclamo');
await page.fill('#nc-desc', 'El cliente reclama que el baño 3 no tenía papel el martes.');
await page.click('#amb-panel button[data-sga="nc-crear"]');
await page.waitForFunction(() => /SGA-NC-000001/.test(document.getElementById('amb-panel')?.textContent ?? ''), null, { timeout: 8000 });
ok(true, 'la coordinación abre la SGA-NC-000001 y se abre su ficha');
await page.fill('#nc-causa', 'La reposición de papel no está en la lista de la parada del teléfono.');
await page.click('#amb-panel button[data-sga="nc-causa"]');
await page.waitForSelector('#amb-panel button[data-sga="nc-a-verificar"]', { timeout: 8000 });
await page.fill('#nca-desc', 'Sumar «reponer papel» a la lista de la parada');
await page.click('#amb-panel button[data-sga="nc-accion"]');
await page.waitForSelector('#amb-panel tr[data-accion] button[data-sga="nc-cumplir"]', { timeout: 8000 });
await page.click('#amb-panel button[data-sga="nc-a-verificar"]');
await page.waitForSelector('#sga-error:not([hidden])', { timeout: 8000 });
ok(/pendiente/.test(await page.textContent('#sga-error')), 'con la acción pendiente, la pantalla dice por qué no se puede verificar', await page.textContent('#sga-error'));
const idAccion = await page.getAttribute('#amb-panel tr[data-accion]', 'data-accion');
await page.fill('#nca-ev-' + idAccion, 'Lista de la parada v2 publicada; se ve en el teléfono.');
await page.click('#amb-panel button[data-sga="nc-cumplir"]');
await page.waitForFunction(() => /cumplida/.test(document.querySelector('#amb-panel tr[data-accion]')?.innerText ?? ''), null, { timeout: 8000 });
await page.click('#amb-panel button[data-sga="nc-a-verificar"]');
await page.waitForFunction(() => /La verifica la dirección/.test(document.getElementById('amb-panel')?.innerText ?? ''), null, { timeout: 8000 });
ok(true, 'cumplida la acción con su evidencia, pasa a verificación; la coordinación no la cierra');
await adm.reload({ waitUntil: 'load' });
await adm.click('.pestana[data-vista="ambiente"]');
await adm.waitForSelector('#amb-nc tr[data-nc] button[data-sga="nc-ver"]', { timeout: 10000 });
await adm.click('#amb-nc tr[data-nc] button[data-sga="nc-ver"]');
await adm.waitForSelector('#nc-verif', { timeout: 8000 });
await adm.fill('#nc-verif', 'Dos semanas de visitas a Terusi con papel repuesto, sin reclamos.');
await adm.click('#amb-panel button[data-sga="nc-eficaz"]');
await adm.waitForFunction(() => /cerrada/.test(document.querySelector('#amb-nc tr[data-nc]')?.innerText ?? ''), null, { timeout: 8000 });
ok(true, 'la dirección verifica la eficacia y la cierra');
await adm.screenshot({ path: path.join(SALIDA, 'oficina-no-conformidad-1280.png'), fullPage: true });

titulo('6l. Remitos en papel (F4.4)');
await page.click('.pestana[data-vista="papel"]');
await page.waitForSelector('#ocr-foto', { timeout: 10000 });
const etiquetasOcr = JSON.parse(fs.readFileSync(path.join(RAIZ, 'tools', 'ocr_set', 'etiquetas.json'), 'utf8'));
const e3 = etiquetasOcr[2].campos;
await page.setInputFiles('#ocr-foto', path.join(RAIZ, 'tools', 'ocr_set', 'remito-03.jpg'));
await page.click('button[data-ocr="subir"]');
await page.waitForSelector('#papel-panel button[data-ocr="validar"]', { timeout: 20000 });
ok(await page.inputValue('#ocr-cantidad') === String(e3.cantidad + 3) && await page.locator('#papel-panel .ocr-dudoso #ocr-cantidad').count() === 1,
   'la foto vuelve con el borrador al lado, y la cantidad mal leída viene marcada «revisar»');
ok(await page.inputValue('#ocr-cliente') === e3.cliente, 'el resto de los campos, precargado', await page.inputValue('#ocr-cliente'));
await page.waitForFunction(() => (document.getElementById('ocr-img')?.naturalWidth ?? 0) > 0, null, { timeout: 8000 });
ok(true, 'la foto se ve al lado del formulario');
ok(/borrador/.test(await page.innerText('#papel tr[data-foto]')), 'y en la lista figura como borrador: todavía no se registró nada');
await page.screenshot({ path: path.join(SALIDA, 'oficina-papel-1280.png'), fullPage: true });
await page.fill('#ocr-cantidad', String(e3.cantidad));
await page.click('#papel-panel button[data-ocr="validar"]');
await page.waitForFunction(() => /Registrado por/.test(document.getElementById('papel-panel')?.innerText ?? ''), null, { timeout: 8000 });
ok(/Corrigió: Cantidad de baños/.test(await page.innerText('#papel-panel')), 'la persona corrige la cantidad y confirma: queda registrado, con lo que corrigió');
ok(/100 %|50 %/.test(await page.innerText('#papel')) && /registrado/.test(await page.innerText('#papel tr[data-foto]')),
   'la medición del piloto se actualiza con esa validación');

titulo('6m. Usuarios y teléfonos (cierre)');
await adm.click('.pestana[data-vista="usuarios"]');
await adm.waitForSelector('#usuarios button[data-usu="nuevo"]', { timeout: 10000 });
await adm.click('#usuarios button[data-usu="nuevo"]');
await adm.selectOption('#usu-rol', 'chofer');
await adm.fill('#usu-nombre', 'Chofer Nuevo');
await adm.click('#usu-panel button[data-usu="crear"]');
await adm.waitForSelector('#usu-panel button[data-usu="codigo"]', { timeout: 8000 });
ok(/Chofer Nuevo ya está dado de alta/.test(await adm.textContent('#usu-panel')), 'administración da de alta un chofer desde la pantalla');
await adm.click('#usu-panel button[data-usu="codigo"]');
await adm.waitForSelector('#usu-panel .usu-secreto', { timeout: 8000 });
const codigoTel = (await adm.textContent('#usu-panel .usu-secreto')).trim();
ok(/^[0-9A-Z]{4}-[0-9A-Z]{4}$/.test(codigoTel), 'y le emite el código para activar su teléfono, grande para dictarlo', codigoTel);
const ctxTel = await navegador.newContext({ viewport: { width: 390, height: 844 }, serviceWorkers: 'block' });
const tel = await ctxTel.newPage();
tel.on('pageerror', (e) => erroresJs.push('teléfono: ' + e.message));
await tel.goto(URL_BASE + '/app/', { waitUntil: 'load' });
await tel.waitForSelector('#pantalla-enrolar:not([hidden])', { timeout: 10000 });
await tel.fill('#codigo', codigoTel.toLowerCase());
await tel.fill('#pin-nuevo', '482915');
await tel.fill('#pin-repetir', '482915');
await tel.click('#form-enrolar button[type=submit]');
await tel.waitForURL('**/app/campo/**', { timeout: 15000 });
ok(true, 'el chofer tipea el código en su teléfono, elige el PIN y entra a su app');
await adm.click('#usu-panel button[data-usu="cerrar"]');
await adm.click('.pestana[data-vista="clientes"]');
await adm.click('.pestana[data-vista="usuarios"]');
await adm.reload({ waitUntil: 'load' });
await adm.click('.pestana[data-vista="usuarios"]');
await adm.waitForSelector('#usuarios tr[data-usuario] button[data-usu="pedir-revocar"]', { timeout: 10000 });
ok(/Chofer Nuevo[\s\S]*visto|Chofer Nuevo[\s\S]*activado/.test(await adm.innerText('#usuarios')), 'su teléfono aparece en la lista');
await adm.locator('#usuarios tr[data-usuario]', { hasText: 'Chofer Nuevo' }).locator('button[data-usu="pedir-revocar"]').click();
await adm.click('#usu-panel button[data-usu="revocar"]');
await adm.waitForFunction(() => /Ninguno/.test([...document.querySelectorAll('#usuarios tr[data-usuario]')].find((t) => /Chofer Nuevo/.test(t.innerText))?.innerText ?? ''), null, { timeout: 8000 });
ok(true, 'se pierde el teléfono: se revoca desde la pantalla, confirmando antes, y deja de figurar');
// Que la sesión de ese teléfono deja de valer en el servidor lo prueba
// prueba_usuarios.php §2 contra la API; acá importa el circuito de pantalla.
await ctxTel.close();
await adm.click('#usuarios button[data-usu="nuevo"]');
await adm.selectOption('#usu-rol', 'supervisor');
await adm.fill('#usu-nombre', 'Laura Coordinadora');
await adm.fill('#usu-email', 'laura@camca.test');
await adm.click('#usu-panel button[data-usu="crear"]');
await adm.waitForSelector('#usu-panel .usu-secreto', { timeout: 8000 });
const claveLaura = (await adm.textContent('#usu-panel .usu-secreto')).trim();
ok(/^Camca-/.test(claveLaura) && /no se vuelve a mostrar/.test(await adm.textContent('#usu-panel')), 'a la oficina se le muestra su contraseña una sola vez');
const r = await fetch(URL_BASE + '/api/v1/auth/clave', { method: 'POST', headers: { 'Content-Type': 'application/json' },
  body: JSON.stringify({ email: 'laura@camca.test', clave: claveLaura }) });
ok(r.status === 200, 'y con esa contraseña entra', String(r.status));
await adm.screenshot({ path: path.join(SALIDA, 'oficina-usuarios-1280.png'), fullPage: true });

titulo('6h. Portal del cliente (F3.10)');
await adm.click('.pestana[data-vista="clientes"]');
await adm.waitForSelector('#clientes table', { timeout: 10000 });
await adm.locator('#clientes tbody tr').filter({ has: adm.locator('td:first-child b', { hasText: /^Terusi Costanera$/ }) })
  .locator('button[data-cli="editar"]').click();
await adm.fill('#cli-acc-email', 'obra@terusi.test');
await adm.click('button[data-cli="acceso"]');
await adm.waitForSelector('#cli-acc-resultado .aviso', { timeout: 8000 });
const claveCliente = ((await adm.innerText('#cli-acc-resultado')).match(/Camca-[a-z2-9]{4}-[a-z2-9]{4}-[a-z2-9]{4}/) ?? [''])[0];
ok(claveCliente !== '', 'administración da acceso al portal y ve la contraseña una sola vez');
const ctxCli = await navegador.newContext({ viewport: { width: 1280, height: 900 }, serviceWorkers: 'block' });
const cli = await ctxCli.newPage();
cli.on('pageerror', (e) => erroresJs.push('cliente: ' + e.message));
await cli.goto(URL_BASE + '/app/', { waitUntil: 'load' });
await cli.waitForSelector('#btn-modo', { state: 'visible', timeout: 10000 });
if (await cli.isHidden('#pantalla-oficina')) await cli.click('#btn-modo');
await cli.fill('#email', 'obra@terusi.test');
await cli.fill('#clave', claveCliente);
await cli.click('#form-oficina button[type=submit]');
await cli.waitForURL('**/app/cliente/**', { timeout: 15000 });
await cli.waitForSelector('#portal-remitos table', { timeout: 10000 });
// textContent y no innerText: el título va en mayúsculas por CSS.
ok(/REM-A-\d{6}/.test(await cli.innerText('#portal-remitos')) && /Terusi/.test(await cli.textContent('#portal-cliente')),
   'el cliente entra a SU portal y ve sus remitos', await cli.textContent('#portal-cliente'));
ok(await cli.getAttribute('#app-estado', 'data-estado') === 'en-linea', 'y el encabezado dice que está conectado, no «sin red»',
   await cli.textContent('#app-estado'));
const [vista] = await Promise.all([ctxCli.waitForEvent('page'), cli.locator('button[data-formato="html"]').first().click()]);
await vista.waitForLoadState('load');
// La pestaña nace en blanco (se abre dentro del click) y después carga el blob.
await vista.waitForFunction(() => document.body && document.body.innerText.length > 50, null, { timeout: 10000 });
ok(/REM-A-\d{6}/.test(await vista.innerText('body')) && (await vista.innerText('body')).includes('no válido como factura'),
   'y abre el remito: el documento, no una página de error');
await vista.close();
await cli.screenshot({ path: path.join(SALIDA, 'portal-cliente-1280.png'), fullPage: true });
await cli.setViewportSize({ width: 390, height: 844 });
const desbordePortal = await cli.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
ok(desbordePortal <= 0, 'en un teléfono (390 px) el portal no se desborda', desbordePortal + ' px');
// Que la página no se desborde no alcanza: con la tabla, «Ver» quedaba
// adentro de un scroll lateral, fuera de la pantalla.
const bordeVer = await cli.evaluate(() => document.querySelector('button[data-formato="html"]').getBoundingClientRect().right);
ok(bordeVer <= 390, 'y «Ver» se ve sin deslizar nada: cada remito es una tarjeta', Math.round(bordeVer) + ' px');
await cli.screenshot({ path: path.join(SALIDA, 'portal-cliente-390.png'), fullPage: true });
await cli.setViewportSize({ width: 1280, height: 900 });
await cli.goto(URL_BASE + '/app/supervisor/', { waitUntil: 'load' });
await cli.waitForURL('**/app/cliente/**', { timeout: 10000 });
ok(true, 'si escribe la dirección del panel de la oficina, vuelve a su portal');
await adm.locator('#cli-accesos li').filter({ hasText: 'obra@terusi.test' }).locator('button[data-cli="quitar-acceso"]').click();
await adm.waitForFunction(() => /Acceso quitado/.test(document.querySelector('#cli-acc-resultado')?.textContent ?? ''), null, { timeout: 8000 });
ok(!(await adm.innerText('#cli-accesos')).includes('obra@terusi.test'), 'administración le quita el acceso y deja de figurar');
await cli.reload({ waitUntil: 'load' });
await cli.waitForURL((u) => new URL(u).pathname === '/app/', { timeout: 10000 });
ok(true, 'y el cliente, al recargar, vuelve a la entrada: su sesión ya no vale');
await ctxCli.close();
await ctxAdm.close();

titulo('7. En un teléfono');
await page.setViewportSize({ width: 390, height: 844 });
await esperar(300);
const desborde = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
ok(desborde <= 0, 'la página no se desborda a 390 px (la tabla hace scroll adentro de su tarjeta)', desborde + ' px');
ok(await page.isVisible('#oficina-salir'), '«Salir» está a la vista a 390 px');
await page.screenshot({ path: path.join(SALIDA, 'oficina-documentos-390.png'), fullPage: true });
await page.setViewportSize({ width: 1280, height: 900 });
await page.screenshot({ path: path.join(SALIDA, 'oficina-documentos-1280.png'), fullPage: true });

titulo('7b. Salir (FC.1)');
const quien = (await page.textContent('#oficina-usuario')).trim();
ok(/ · coordinación$/.test(quien), 'el panel dice quién está conectado y con qué rol', quien);
const sesionDe = (p) => p.evaluate(async () => {
  const s = await import('/app/js/sesion.js');
  return { token: await s.token(), guardada: !!(await s.actual()) };
});
const tokenViejo = (await sesionDe(page)).token;
// El cuerpo se lee siempre: si no, el fetch de Node se cae cuando `php -S`
// cierra la conexión con la respuesta a medio consumir.
const conToken = (t) => fetch(URL_BASE + '/api/v1/clientes', { headers: { Authorization: 'Bearer ' + t, Accept: 'application/json' } })
  .then(async (r) => { await r.arrayBuffer(); return r.status; });
ok(await conToken(tokenViejo) === 200, 'antes de salir, el token de la sesión sirve');
const contarSalidas = path.join(SALIDA, 'oficina_salidas.php');
fs.writeFileSync(contarSalidas, `<?php require '${distFw}/api/lib/bootstrap.php';
echo (int) Db::col("SELECT COUNT(*) FROM auditoria WHERE accion = 'logout'");`);
const salidas = () => Number(execSync(`"${PHP}" ${PHP_ARGS.join(' ')} "${contarSalidas}"`, { encoding: 'utf8', env: { ...process.env, CAMCA_PRIV: sem.priv } }).trim());
const salidasAntes = salidas();
await page.click('#oficina-salir');
await page.waitForURL((u) => new URL(u).pathname === '/app/', { timeout: 10000 });
await page.waitForSelector('#pantalla-oficina:not([hidden])', { timeout: 10000 });
ok(!/venció/.test(await page.innerText('body')), '«Salir» vuelve al formulario de oficina, sin el aviso de sesión vencida');
ok(!(await sesionDe(page)).guardada, 'y sin sesión guardada en el navegador');
ok(await conToken(tokenViejo) === 401, 'el token de la sesión cerrada ya no sirve (antes quedaba vivo hasta un día)');
ok(salidas() === salidasAntes + 1, 'salir deja su eslabón de auditoría');

titulo('8. Nada se rompió por el camino');
ok(erroresJs.length === 0, 'cero errores de JavaScript y cero diálogos nativos', erroresJs.slice(0, 3).join(' | '));
// Los 500 se cuentan en el log de la PROPIA API (eventos «excepcion» y
// «fatal»), no en el del servidor: en Windows `php -S` sólo anota
// «Accepted/Closing», sin el código de estado, y este control daba siempre
// cero, pasara lo que pasara.
const erroresApi = (priv) => fs.readdirSync(path.join(priv, 'logs'))
  .filter((f) => f.endsWith('.ndjson'))
  .reduce((n, f) => n + (fs.readFileSync(path.join(priv, 'logs', f), 'utf8').match(/"evento":"(excepcion|fatal)"/g) ?? []).length, 0);
const e500 = erroresApi(sem.priv);
ok(e500 === 0, 'cero respuestas 500 del servidor', String(e500));

await navegador.close();
servidor.kill();
mapaMock.close();
console.log('\nCapturas en ' + SALIDA);
console.log(fallas === 0 ? 'TODO VERDE' : fallas + ' FALLAS');
process.exit(fallas === 0 ? 0 : 1);
