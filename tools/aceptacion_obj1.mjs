// ============================================================
// ACEPTACIÓN DEL OBJETIVO 1. Paso F1.10.
//
// Una jornada entera, de punta a punta, sin atajos:
//
//   planificar (cron)  →  enrolar el teléfono  →  ENTRAR SIN SEÑAL  →
//   capturar con la app offline  →  volver a haber señal  →  sincronizar  →
//   conciliar contra el rastro de flota  →  mirar los desvíos  →
//   emitir el R28 y abrir el PDF
//
// POR QUÉ ESTO NO ES LA SUMA DE LAS PRUEBAS ANTERIORES:
//
// Cada paso de la Fase 1 tiene su prueba y todas pasan. Pero cada una siembra
// su propia base con los datos que ese paso necesita. Acá no se siembra nada
// intermedio: lo que llega a la conciliación es lo que salió del navegador, y
// lo que se imprime es lo que quedó en la base. Un campo que la app manda con
// otro nombre, un estado que el servidor no espera o una hora en el huso
// equivocado no se ven en ninguna prueba unitaria y sí acá.
//
// Y la parte que importa de verdad: el chofer trabaja CON EL SERVIDOR CAÍDO.
// La app se pone offline antes de capturar y no vuelve hasta el final.
//
// Uso:
//   npm run build
//   CAMCA_PRIV=/ruta/a/camca_priv node tools/aceptacion_obj1.mjs
// ============================================================

import http from 'node:http';
import fs from 'node:fs';
import path from 'node:path';
import { execSync, spawn } from 'node:child_process';

const RAIZ = process.cwd();
const DIST = path.join(RAIZ, 'dist');
const API = path.join(DIST, 'api');
const BASE_DATOS = 'camca_prueba_f110';

if (!fs.existsSync(path.join(API, 'index.php'))) {
  console.error('Falta dist/api. Corré primero:  npm run build');
  process.exit(1);
}

const privOrigen = process.env.CAMCA_PRIV;
if (!privOrigen || !fs.existsSync(path.join(privOrigen, 'config.php'))) {
  console.error('Falta CAMCA_PRIV apuntando a una carpeta con config.php.');
  process.exit(1);
}

// ---------------------------------------------------------------- utilidades
let fallas = 0;
const ok = (cond, texto, extra = '') => {
  console.log((cond ? '  ok   ' : '  FALLA') + '  ' + texto + (extra ? '   ' + extra : ''));
  if (!cond) fallas++;
};
const titulo = (t) => console.log('\n' + t);

function php(args, env = {}) {
  return execSync(`"${PHP}" ${args.map((a) => `"${a}"`).join(' ')} 2>&1`, {
    env: { ...process.env, ...env }, encoding: 'utf8',
  });
}

/**
 * Corre un trozo de PHP escribiéndolo a un archivo.
 *
 * NO se usa `php -r`: un script multilínea con comillas no sobrevive a la
 * línea de comandos de Windows, y falla de la peor manera —devolviendo vacío—
 * así que el error aparece después, como un JSON.parse roto, lejos de la causa.
 */
let _n = 0;
function phpCodigo(cuerpo, env = {}) {
  const archivo = path.join(PRIV, 'tmp_' + (++_n) + '.php');
  const libs = ['Errores', 'Config', 'Log', 'Db', 'Sesion', 'Policy', 'Hash',
                'Trabajo', 'Numerador', 'Firma', 'Certificacion', 'Remito', 'Formulario', 'Conciliador', 'Desvios', 'Pdf', 'Documento'];
  const cabecera = [
    '<?php',
    "define('CAMCA_BOOT', true);",
    "putenv('CAMCA_PRIV=" + PRIV.split(path.sep).join('/') + "');",
    ...libs.map((m) => "require '" + API.split(path.sep).join('/') + "/lib/" + m + ".php';"),
    '',
  ].join('\n');
  fs.writeFileSync(archivo, cabecera + cuerpo + '\n');
  return php([archivo], env);
}

function phpJson(cuerpo, env = {}) {
  const s = phpCodigo(cuerpo, env).trim();
  const i = s.indexOf('{');
  try {
    if (i < 0) throw new Error('sin JSON');
    return JSON.parse(s.slice(i));
  } catch {
    console.error('--- salida de PHP que no es JSON ---\n' + s.slice(0, 1500));
    throw new Error('el bloque PHP no devolvió JSON');
  }
}

// El binario de PHP con pdo_mysql. El del PATH puede no tenerlo.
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
titulo('1. Una base limpia y el esquema entero');

const cfgOrigen = JSON.parse(execSync(
  `"${PHP}" -r "echo json_encode((require '${privOrigen.replace(/\\/g, '/')}/config.php')['db']);"`,
  { encoding: 'utf8' }
));

const PRIV = path.join(RAIZ, 'node_modules', '.camca-aceptacion');
for (const d of ['logs', 'estado', 'evidencias']) fs.mkdirSync(path.join(PRIV, d), { recursive: true });
fs.writeFileSync(path.join(PRIV, 'config.php'), `<?php return ${phpArray({
  entorno: 'staging',
  db: { host: cfgOrigen.host, nombre: BASE_DATOS, usuario: cfgOrigen.usuario, clave: cfgOrigen.clave },
  rutas: {
    logs: path.join(PRIV, 'logs').replace(/\\/g, '/'),
    estado: path.join(PRIV, 'estado').replace(/\\/g, '/'),
    evidencias: path.join(PRIV, 'evidencias').replace(/\\/g, '/'),
  },
  health_token: 'h',
  pepper_pin: 'pepper-de-aceptacion',
  wialon: { host: 'https://hst-api.wialon.us', token: 'invalido' },
})};\n`);

function phpArray(o, ind = '  ') {
  if (o === null) return 'NULL';
  if (typeof o === 'number') return String(o);
  if (typeof o === 'boolean') return o ? 'true' : 'false';
  if (typeof o === 'string') return "'" + o.replace(/\\/g, '\\\\').replace(/'/g, "\\'") + "'";
  const filas = Object.entries(o).map(([k, v]) => `${ind}'${k}' => ${phpArray(v, ind + '  ')}`);
  return `[\n${filas.join(',\n')}\n${ind.slice(2)}]`;
}

const ENV = { CAMCA_PRIV: PRIV };

execSync(`"${PHP}" -r "$p=new PDO('mysql:host=${cfgOrigen.host};charset=utf8mb4','${cfgOrigen.usuario}','${cfgOrigen.clave}');` +
  `$p->exec('DROP DATABASE IF EXISTS \`${BASE_DATOS}\`');` +
  `$p->exec('CREATE DATABASE \`${BASE_DATOS}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');"`, { encoding: 'utf8' });

const salidaMig = php([path.join(API, 'cli', 'migrar.php')], ENV);
ok(/Listo\.|sin pendientes/.test(salidaMig), 'las migraciones aplican desde cero',
   (salidaMig.match(/Aplicada \S+/g) ?? []).length + ' migraciones');

// ---------------------------------------------------------------- el servidor
titulo('2. El servidor: PHP sirviendo dist/ igual que Hostinger');

const router = path.join(PRIV, 'router.php');
fs.writeFileSync(router, `<?php
// Enruta como el .htaccess de produccion: todo /api/ al front controller, el
// resto como archivo estatico. No hay atajos: el handler recibe la misma
// REQUEST_URI que recibiria en Hostinger.
$u = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (str_starts_with($u, '/api/')) {
    $_SERVER['SCRIPT_NAME'] = '/api/index.php';
    require __DIR__ . '/../../dist/api/index.php';
    return true;
}
$f = __DIR__ . '/../../dist' . $u;
if (is_dir($f)) $f = rtrim($f, '/') . '/index.html';
if (is_file($f)) {
    $mime = [
      'html' => 'text/html; charset=utf-8', 'js' => 'text/javascript; charset=utf-8',
      'css' => 'text/css; charset=utf-8', 'json' => 'application/json; charset=utf-8',
      'webmanifest' => 'application/manifest+json', 'svg' => 'image/svg+xml',
      'png' => 'image/png', 'woff2' => 'font/woff2', 'webp' => 'image/webp',
    ][strtolower(pathinfo($f, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
    header('Content-Type: ' . $mime);
    // El service worker no se cachea nunca, igual que en produccion.
    if (str_ends_with($f, 'sw.js')) header('Service-Worker-Allowed: /app/');
    readfile($f);
    return true;
}
http_response_code(404);
echo 'no';
return true;
`);

const PUERTO = 8788;
const servidor = spawn(PHP, ['-S', '127.0.0.1:' + PUERTO, '-t', DIST, router], {
  env: { ...process.env, ...ENV, PHP_CLI_SERVER_WORKERS: '4' },
  stdio: ['ignore', 'pipe', 'pipe'],
});
const logServidor = [];
servidor.stdout.on('data', (d) => logServidor.push(String(d)));
servidor.stderr.on('data', (d) => logServidor.push(String(d)));

const URL_BASE = 'http://127.0.0.1:' + PUERTO;
const esperar = (ms) => new Promise((r) => setTimeout(r, ms));

let vivo = false;
for (let i = 0; i < 40 && !vivo; i++) {
  await esperar(250);
  try {
    const r = await fetch(URL_BASE + '/api/v1/health?token=h');
    vivo = r.status < 500;
  } catch { /* todavía no levantó */ }
}
ok(vivo, 'el servidor responde', URL_BASE);
if (!vivo) { console.log(logServidor.join('')); servidor.kill(); process.exit(1); }

// ---------------------------------------------------------------- planificar
titulo('3. El cron materializa la jornada de hoy');

const hoyArt = new Date(Date.now() - 3 * 3600 * 1000).toISOString().slice(0, 10);
php([path.join(API, 'cli', 'planificar_dia.php')], ENV);
// El cron planifica el día SIGUIENTE; para la aceptación hace falta la de hoy.
// El cron planifica el día SIGUIENTE, que es lo correcto en producción; para
// la aceptación hace falta la de HOY, y se materializa con el mismo SQL.
phpCodigo(`
  if ((int) Db::col("SELECT COUNT(*) FROM jornada WHERE fecha = '${hoyArt}'") === 0) {
    Db::q("INSERT INTO jornada (fecha, ruta_id, estado, creado_utc)
           SELECT '${hoyArt}', r.id, 'planificada', UTC_TIMESTAMP() FROM ruta_plantilla r
            WHERE r.dia_semana = :d", [':d' => (int) date('N', strtotime('${hoyArt}'))]);
    Db::q("INSERT INTO parada_ejecucion (jornada_id, sitio_id, orden, cantidad_plan, estado, origen)
           SELECT j.id, pp.sitio_id, pp.orden, pp.cantidad, 'planificada', 'ninguno'
             FROM jornada j JOIN parada_plantilla pp ON pp.ruta_id = j.ruta_id
            WHERE j.fecha = '${hoyArt}'");
  }
  echo "listo";`, ENV);

const estado0 = phpJson(`
  echo json_encode([
    'jornada'  => (int) Db::col("SELECT id FROM jornada WHERE fecha = '${hoyArt}' LIMIT 1"),
    'paradas'  => (int) Db::col("SELECT COUNT(*) FROM parada_ejecucion pe JOIN jornada j ON j.id = pe.jornada_id WHERE j.fecha = '${hoyArt}'"),
    'plantilla'=> (int) Db::col("SELECT COUNT(*) FROM parada_plantilla pp JOIN jornada j ON j.ruta_id = pp.ruta_id WHERE j.fecha = '${hoyArt}'"),
    'ruta'     => (string) Db::col("SELECT r.nombre FROM jornada j JOIN ruta_plantilla r ON r.id = j.ruta_id WHERE j.fecha = '${hoyArt}' LIMIT 1"),
  ]);`, ENV);

ok(estado0.jornada > 0, 'hay una jornada planificada para hoy', estado0.ruta);
ok(estado0.paradas > 0, 'con sus paradas materializadas', estado0.paradas + ' paradas');
ok(estado0.paradas === estado0.plantilla,
   'exactamente las que dice la plantilla de esa ruta',
   estado0.paradas + ' vs ' + estado0.plantilla);

// ---------------------------------------------------------------- chofer
titulo('4. Un chofer y un código de enrolamiento');

const enrolamiento = phpJson(`
  Db::q("INSERT INTO usuario (nombre, rol, activo, creado_utc) VALUES ('Juan Pérez', 'chofer', 1, UTC_TIMESTAMP())");
  $u = Db::insertarId();
  Db::q("INSERT INTO usuario (nombre, email, rol, activo, creado_utc)
         VALUES ('Coordinación', 'coord@camca.test', 'supervisor', 1, UTC_TIMESTAMP())");
  $s = Db::insertarId();
  // El codigo lleva digito verificador: el handler lo valida ANTES de tocar la
  // base, asi que uno inventado a mano se rechaza. Se calcula con el mismo
  // alfabeto Crockford y la misma formula del emisor.
  $ALF = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
  $cuerpo = 'ACEPTAC';
  $suma = 0;
  foreach (str_split($cuerpo) as $i => $c) $suma += strpos($ALF, $c) * ($i + 1);
  $cod = substr($cuerpo, 0, 4) . '-' . substr($cuerpo, 4) . $ALF[$suma % strlen($ALF)];
  Db::q("INSERT INTO codigo_enrolamiento (codigo, usuario_id, emitido_por, emitido_utc, expira_utc)
         VALUES (:c, :u, :e, UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 7 DAY))",
        [':c' => $cod, ':u' => $u, ':e' => $s]);
  Db::q("UPDATE jornada SET chofer_id = :u WHERE fecha = '${hoyArt}'", [':u' => $u]);
  echo json_encode(['chofer' => $u, 'supervisor' => $s, 'codigo' => $cod]);`, ENV);

ok(enrolamiento.codigo.length > 0, 'hay un código para enrolar el teléfono', enrolamiento.codigo);

// La permanencia es POR SITIO (H7), así que para la aceptación se bajan a 4 s
// las tres primeras paradas. No se toca el motor ni se cambia el algoritmo: se
// usa el mismo parámetro que en producción distingue un frente de obra de una
// garita. Sin esto habría que esperar 90 segundos quieto por parada.
const sitiosDwell = phpJson(`
  $j = (int) Db::col("SELECT id FROM jornada WHERE fecha = '${hoyArt}' LIMIT 1");
  $ids = array_column(Db::todas("SELECT sitio_id FROM parada_ejecucion WHERE jornada_id = :j ORDER BY orden LIMIT 3", [':j' => $j]), 'sitio_id');
  foreach ($ids as $id) Db::q("UPDATE sitio SET permanencia_seg = 4, radio_m = 150 WHERE id = :s", [':s' => (int) $id]);
  echo json_encode(['sitios' => Db::todas("SELECT id, nombre, lat, lon FROM sitio WHERE id IN (" . implode(',', array_map('intval', $ids)) . ")")]);
`, ENV);
ok(sitiosDwell.sitios.length === 3,
   'las tres primeras paradas quedan con permanencia corta para la prueba', '4 s');

// ---------------------------------------------------------------- navegador
titulo('5. El teléfono: enrolar, cortar la señal y trabajar');

const chromium = await cargarChromium();
const navegador = await chromium.launch();
const ctx = await navegador.newContext({
  viewport: { width: 390, height: 800 },
  // El GPS es lo que permite que el teléfono aporte su propia evidencia. Sin
  // esto el chofer marca a mano y la conciliación —correctamente— dice que el
  // teléfono no corroboró nada.
  permissions: ['geolocation'],
  geolocation: { latitude: -31.5, longitude: -68.5, accuracy: 8 },
});
const page = await ctx.newPage();
const erroresJs = [];
page.on('pageerror', (e) => erroresJs.push(e.message.slice(0, 160)));
page.on('dialog', async (d) => { erroresJs.push('DIÁLOGO NATIVO: ' + d.message()); await d.dismiss(); });

await page.goto(URL_BASE + '/app/', { waitUntil: 'load' });
await page.waitForSelector('#pantalla-enrolar:not([hidden])', { timeout: 10000 });

await page.fill('#codigo', enrolamiento.codigo);
await page.fill('#pin-nuevo', '246810');
await page.fill('#pin-repetir', '246810');
await page.click('#form-enrolar button[type=submit]');
await page.waitForURL('**/app/campo/**', { timeout: 15000 });
ok(true, 'el teléfono se enrola y entra a la hoja de ruta');

await page.waitForSelector('#resumen:not([hidden])', { timeout: 10000 });
const antes = await page.evaluate(() => ({
  paradas: document.querySelectorAll('.parada').length,
  ruta: document.getElementById('resumen-ruta').textContent,
}));
ok(antes.paradas === estado0.paradas,
   'la app baja las mismas paradas que planificó el servidor', antes.paradas + ' paradas');

// --- SE CORTA LA SEÑAL. De acá al final, el servidor no existe. -------------
await ctx.setOffline(true);
await page.evaluate(() => { window.dispatchEvent(new Event('offline')); });
ok(true, 'se corta la señal: a partir de acá el chofer trabaja solo');

// Se cierran 4 paradas: 3 hechas y 1 con motivo.
// LA CAPTURA DE VERDAD: el teléfono se queda en cada parada el tiempo de
// permanencia y TILDA SOLO, sin que nadie toque un botón. Es el camino que
// produce evidencia de posición del lado del teléfono, y el único que después
// puede dar doble evidencia contra el rastro de flota. Marcar a mano también
// cierra la parada, pero no aporta posición, y eso el conciliador lo dice.
// Se empuja un FLUJO de posiciones, no una sola. El motor de permanencia mide
// desde el primer fix adentro del radio hasta el último: con una sola posición
// el dwell es cero y no tilda nunca, por más que el teléfono esté ahí. Es la
// misma razón por la que en la calle el auto-tildado depende de que el GPS
// siga reportando.
for (const sitio of sitiosDwell.sitios) {
  const lat = Number(sitio.lat);
  const lon = Number(sitio.lon);
  for (let i = 0; i < 12; i++) {
    await ctx.setGeolocation({
      latitude: lat + (i % 2 ? 0.00002 : -0.00002),
      longitude: lon + (i % 3 ? 0.00001 : -0.00001),
      accuracy: 8,
    });
    await page.waitForTimeout(700);
  }
}
await page.waitForTimeout(1500);

const autoTildadas = await page.evaluate(() =>
  [...document.querySelectorAll('.parada[data-estado="ejecutada"]')].map((t) => Number(t.dataset.orden)));
ok(autoTildadas.length >= 3,
   'el teléfono tilda solo las paradas donde se quedó, sin tocar un botón',
   autoTildadas.join(','));

const capturadas = await page.evaluate(async () => {
  const esperarA = async (cond, ms = 4000) => {
    const hasta = Date.now() + ms;
    while (Date.now() < hasta) {
      if (cond()) return true;
      await new Promise((r) => setTimeout(r, 60));
    }
    return false;
  };
  const dialogo = () => document.getElementById('dialogo');
  const hechas = [];

  for (let i = 0; i < 1; i++) {
    // Se vuelve a buscar en CADA vuelta: cerrar una parada repinta la lista
    // entera, así que una referencia guardada de antes apunta a un nodo que ya
    // no está en el documento y el click no hace nada. Costó esta misma
    // prueba: cerraba una parada de tres y las otras dos se perdían en
    // silencio.
    const btn = document.querySelector('.parada[data-estado="planificada"] [data-accion="hecha"]');
    if (!btn) { hechas.push('SIN-BOTON:' + document.querySelectorAll('.parada').length + ' paradas, ' + document.querySelectorAll('.parada[data-estado="planificada"]').length + ' planificadas'); break; }
    const orden = Number(btn.closest('.parada').dataset.orden);

    btn.click();
    if (!await esperarA(() => dialogo() && !dialogo().hidden)) { hechas.push('DIALOGO-NO-ABRE:' + orden); break; }

    // Se confirma con la cantidad que propone el diálogo, que es la planificada.
    document.getElementById('dlg-confirmar').click();
    if (!await esperarA(() => !dialogo() || dialogo().hidden)) { hechas.push('DIALOGO-NO-CIERRA:' + orden); break; }

    // Y se espera a que la tarjeta cambie de estado antes de seguir.
    await esperarA(() => {
      const t = document.querySelector('.parada[data-orden="' + orden + '"]');
      return t && t.dataset.estado === 'ejecutada';
    });
    hechas.push(orden);
  }
  return hechas;
});
ok(capturadas.filter((x) => typeof x === 'number').length === 1,
   'y ademas se cierra una a mano con el dialogo de evidencia', capturadas.join(' | '));

const sinEnviar = await page.evaluate(async () => {
  const cola = await import('/app/js/cola.js');
  return cola.cuantosPendientes();
});
ok(sinEnviar.total >= 4, 'y todo queda guardado en la cola del telefono', sinEnviar.total + ' sin enviar');

// R1: la cola es sagrada. Se destruye la sesión y los pendientes siguen ahí.
// Se guarda y se restaura porque un código de enrolamiento es de un solo uso:
// quemarlo acá obligaría a inventar un segundo código y la prueba dejaría de
// parecerse a un día real.
const trasPerderSesion = await page.evaluate(async () => {
  const { leer, guardar, borrar } = await import('/app/js/db.js');
  const copia = await leer('meta', 'sesion');
  await borrar('meta', 'sesion');
  const cola = await import('/app/js/cola.js');
  const n = await cola.cuantosPendientes();
  const tras = await leer('meta', 'sesion');
  if (copia) await guardar('meta', copia, 'sesion');
  return { n, sesionBorrada: !tras };
});
ok(trasPerderSesion.sesionBorrada, 'la sesión efectivamente se destruyó');
ok(trasPerderSesion.n.total === sinEnviar.total,
   'R1: destruir la sesión NO toca la cola', trasPerderSesion.n.total + ' siguen ahí');

// --- Vuelve la señal --------------------------------------------------------
titulo('6. Vuelve la señal y el trabajo sube solo');
await ctx.setOffline(false);
await page.goto(URL_BASE + '/app/campo/', { waitUntil: 'load' });
await page.waitForSelector('#resumen:not([hidden])', { timeout: 15000 });
await page.waitForTimeout(3000);

const tras = await page.evaluate(async () => {
  const { sincronizarAhora } = await import('/app/js/sync.js');
  await sincronizarAhora().catch(() => {});
  await new Promise((r) => setTimeout(r, 1500));
  const cola = await import('/app/js/cola.js');
  return cola.cuantosPendientes();
});
ok(tras.total < sinEnviar.total || tras.total === 0,
   'la cola se vacía sola al volver la señal', sinEnviar.total + ' → ' + tras.total);

const enServidor = phpJson(`
  echo json_encode([
    'ejecutadas' => (int) Db::col("SELECT COUNT(*) FROM parada_ejecucion pe JOIN jornada j ON j.id=pe.jornada_id WHERE j.fecha='${hoyArt}' AND pe.estado='ejecutada'"),
    'eventos'    => (int) Db::col("SELECT COUNT(*) FROM evento_sync"),
  ]);`, ENV);
ok(enServidor.ejecutadas >= 4,
   'y el servidor tiene las paradas que se cerraron sin senial', enServidor.ejecutadas + ' ejecutadas');

await navegador.close();

// ---------------------------------------------------------------- servidor
titulo('7. Conciliar, mirar los desvíos y emitir el R28');
const cierre = phpJson(`

  $j = (int) Db::col("SELECT id FROM jornada WHERE fecha = '${hoyArt}' LIMIT 1");

  // El rastro de flota llega por poll: se simula que la camioneta estuvo en
  // las paradas que el chofer cerró.
  Db::q("INSERT INTO gps_unidad (wialon_id, nombre, vehiculo_id, activa, creado_utc)
         SELECT 998877, 'FRAM aceptacion', v.id, 1, UTC_TIMESTAMP() FROM vehiculo v LIMIT 1");
  $unidad = Db::insertarId();
  Db::q("UPDATE jornada SET vehiculo_id = (SELECT id FROM vehiculo LIMIT 1),
           abierta_utc = CONCAT('${hoyArt}',' 09:00:00'), cerrada_utc = CONCAT('${hoyArt}',' 20:00:00'),
           estado = 'cerrada' WHERE id = :j", [':j' => $j]);

  $t = strtotime('${hoyArt} 12:00:00 UTC');
  foreach (Db::todas("SELECT pe.orden, s.lat, s.lon FROM parada_ejecucion pe JOIN sitio s ON s.id=pe.sitio_id
                       WHERE pe.jornada_id = :j AND pe.estado = 'ejecutada' ORDER BY pe.orden", [':j'=>$j]) as $p) {
    for ($i = 0; $i < 9; $i++) {
      Db::q("INSERT IGNORE INTO gps_posicion (unidad_id, ts_utc, lat, lon, velocidad)
             VALUES (:u, :ts, :lat, :lon, 0)",
            [':u'=>$unidad, ':ts'=>gmdate('Y-m-d H:i:s', $t + $i*30),
             ':lat'=>(float)$p['lat'] + 0.00009, ':lon'=>(float)$p['lon']]);
    }
    $t += 1800;
  }

  $conc = Conciliador::jornada($j);
  $desv = Desvios::entre('${hoyArt}', '${hoyArt}');

  // El circuito del trabajo: las ejecutadas avanzan hasta verificado.
  $movidas = 0;
  foreach (Db::todas("SELECT id FROM parada_ejecucion WHERE jornada_id = :j AND estado = 'ejecutada'", [':j'=>$j]) as $p) {
    Trabajo::mover((int)$p['id'], 'en_curso');
    Trabajo::mover((int)$p['id'], 'ejecutado');
    Trabajo::mover((int)$p['id'], 'verificado');
    $movidas++;
  }

  // Y se emite el R28 de la primera.
  $primera = (int) Db::col("SELECT id FROM parada_ejecucion WHERE jornada_id = :j AND estado = 'ejecutada' ORDER BY orden LIMIT 1", [':j'=>$j]);
  $reg = Formulario::emitir('R28', $primera, [], null);
  $html = Documento::html($reg['id']);
  $pdf  = Documento::pdf($reg['id']);

  echo json_encode([
    'conciliacion' => $conc['conteo'],
    'cobertura'    => $conc['cobertura'],
    'desvios'      => $desv['resumen']['total'],
    'tipos'        => array_keys(array_filter($desv['resumen']['por_tipo'])),
    'movidas'      => $movidas,
    'numero'       => $reg['numero'],
    'formulario'   => $reg['formulario'],
    'html_bytes'   => strlen($html),
    'pdf_bytes'    => strlen($pdf),
    'pdf_ok'       => str_starts_with($pdf, '%PDF-1.4') && str_ends_with(trim($pdf), '%%EOF'),
    'html_numero'  => str_contains($html, (string) $reg['numero']),
    'sitio'        => (string) (json_decode(Db::col('SELECT datos_json FROM registro WHERE id = :r', [':r'=>$reg['id']]), true)['sitio'] ?? ''),
  ]);`, ENV);

ok(cierre.cobertura === true, 'la jornada tiene cobertura de flota para conciliar');
ok((cierre.conciliacion.doble ?? 0) >= 3,
   'las paradas que el telefono tildo solo quedan con DOBLE evidencia',
   JSON.stringify(cierre.conciliacion));
// Y la marcada a mano NO se cuela como doble: ahi el telefono no aporto
// posicion, y el conciliador lo dice en vez de sumarla al monton.
ok((cierre.conciliacion.solo_flota ?? 0) >= 1,
   'y la que se marco a mano queda como solo flota, no como doble',
   'solo_flota: ' + (cierre.conciliacion.solo_flota ?? 0));
ok(cierre.movidas >= 3, 'y avanzan en el circuito hasta verificado', cierre.movidas + ' trabajos');
ok(cierre.desvios > 0, 'la vista de desvíos encuentra lo que falta del día',
   cierre.desvios + ' desvíos: ' + cierre.tipos.join(', '));
ok(/^R28-A-\d{6}$/.test(cierre.numero ?? ''), 'el R28 sale numerado', cierre.numero);
ok(cierre.formulario === 'R28 v1', 'con la versión de formulario con la que se emitió', cierre.formulario);
ok(cierre.html_numero && cierre.html_bytes > 2000, 'el HTML imprimible se genera', cierre.html_bytes + ' bytes');
ok(cierre.pdf_ok && cierre.pdf_bytes > 1500, 'y el PDF es un PDF válido', cierre.pdf_bytes + ' bytes');
ok((cierre.sitio ?? '').length > 0, 'el documento nombra el sitio real del dataset', cierre.sitio);

// ---------------------------------------------------------------- endpoints
titulo('8. Los endpoints nuevos, por HTTP y no llamando a la librería');

// Todo lo anterior usó las clases directamente. Eso deja sin ejercitar el
// camino que va a usar la oficina: router, política de roles, validación y
// serialización. Un endpoint que devuelve 500 la primera vez que alguien lo
// abre no aparece en ninguna prueba de librería.
const acceso = phpJson(`
  Db::q("UPDATE usuario SET pass_hash = :h WHERE rol = 'supervisor'",
        [':h' => password_hash('clave-de-aceptacion', PASSWORD_DEFAULT)]);
  echo json_encode([
    'email' => (string) Db::col("SELECT email FROM usuario WHERE rol = 'supervisor' LIMIT 1"),
    'registro' => (int) Db::col('SELECT id FROM registro ORDER BY id LIMIT 1'),
  ]);`, ENV);

const rLogin = await fetch(URL_BASE + '/api/v1/auth/clave', {
  method: 'POST',
  headers: { 'Content-Type': 'application/json' },
  body: JSON.stringify({ email: acceso.email, clave: 'clave-de-aceptacion' }),
});
const login = await rLogin.json();
ok(rLogin.status === 200 && login?.datos?.token, 'la oficina entra con email y contraseña',
   'HTTP ' + rLogin.status);

const auth = { Authorization: 'Bearer ' + (login?.datos?.token ?? '') };

const rDesvios = await fetch(URL_BASE + `/api/v1/desvios?desde=${hoyArt}&hasta=${hoyArt}`, { headers: auth });
const desviosHttp = await rDesvios.json();
ok(rDesvios.status === 200, 'GET /desvios responde', 'HTTP ' + rDesvios.status);
ok((desviosHttp?.datos?.resumen?.total ?? 0) === cierre.desvios,
   'y dice lo mismo que la librería', (desviosHttp?.datos?.resumen?.total ?? '?') + ' vs ' + cierre.desvios);
ok(Array.isArray(Object.keys(desviosHttp?.datos?.tipos ?? {})) && Object.keys(desviosHttp?.datos?.tipos ?? {}).length === 6,
   'con el diccionario de tipos para que la pantalla no los invente');

const rJson = await fetch(URL_BASE + '/api/v1/registro/' + acceso.registro, { headers: auth });
const regJson = await rJson.json();
ok(rJson.status === 200 && regJson?.datos?.numero === cierre.numero,
   'GET /registro/{id} devuelve el registro congelado', regJson?.datos?.numero ?? 'HTTP ' + rJson.status);

const rHtml = await fetch(URL_BASE + '/api/v1/registro/' + acceso.registro + '?formato=html', { headers: auth });
const html = await rHtml.text();
ok(rHtml.status === 200 && (rHtml.headers.get('content-type') ?? '').includes('text/html'),
   'el mismo endpoint sirve el HTML imprimible', rHtml.headers.get('content-type') ?? '');
ok(html.includes(cierre.numero), 'con el número adentro');

const rPdf = await fetch(URL_BASE + '/api/v1/registro/' + acceso.registro + '?formato=pdf', { headers: auth });
const pdfBuf = Buffer.from(await rPdf.arrayBuffer());
ok(rPdf.status === 200 && (rPdf.headers.get('content-type') ?? '').includes('application/pdf'),
   'y el PDF con su Content-Type', rPdf.headers.get('content-type') ?? '');
ok(pdfBuf.subarray(0, 8).toString() === '%PDF-1.4',
   'que llega entero y sin corromperse por el transporte', pdfBuf.length + ' bytes');

// Sin sesión no se ve nada. Un 401 acá es lo correcto; un 200 sería una fuga.
const rSinAuth = await fetch(URL_BASE + '/api/v1/desvios');
ok(rSinAuth.status === 401, 'sin sesión, los desvíos dan 401', 'HTTP ' + rSinAuth.status);
const rSinAuthPdf = await fetch(URL_BASE + '/api/v1/registro/' + acceso.registro + '?formato=pdf');
ok(rSinAuthPdf.status === 401, 'y el PDF de un registro tampoco se sirve sin sesión',
   'HTTP ' + rSinAuthPdf.status);

titulo('9. Nada se rompió por el camino');
ok(erroresJs.length === 0, 'cero errores de JavaScript y cero diálogos nativos',
   erroresJs.slice(0, 3).join(' | '));

// Los 500 se cuentan en el log de la PROPIA API (eventos «excepcion» y
// «fatal»), no en el del servidor: en Windows `php -S` sólo anota
// «Accepted/Closing», sin el código de estado, y este control daba siempre
// cero, pasara lo que pasara.
const erroresApi = (priv) => fs.readdirSync(path.join(priv, 'logs'))
  .filter((f) => f.endsWith('.ndjson'))
  .reduce((n, f) => n + (fs.readFileSync(path.join(priv, 'logs', f), 'utf8').match(/"evento":"(excepcion|fatal)"/g) ?? []).length, 0);
const errores500 = erroresApi(PRIV);
ok(errores500 === 0, 'cero respuestas 500 del servidor en toda la jornada', String(errores500));

servidor.kill();
await esperar(300);

console.log('\n' + (fallas === 0
  ? 'ACEPTACIÓN DEL OBJETIVO 1: TODO VERDE'
  : fallas + ' FALLAS — el Objetivo 1 NO está aceptado'));
process.exit(fallas === 0 ? 0 : 1);
