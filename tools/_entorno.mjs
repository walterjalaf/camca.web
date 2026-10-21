// ============================================================
// Arnés de las pruebas de navegador de la Fase 5 (Los Azules).
//
// Cada aceptación de las fases anteriores arma su entorno a mano: base limpia,
// carpeta privada, migraciones, servidor PHP que enruta como el .htaccess de
// Hostinger y Chromium. Son 200 líneas iguales en cada archivo. Acá están una
// sola vez, con el mismo criterio que aquellas: nada de atajos, el handler
// recibe la misma REQUEST_URI que en producción y los 500 se cuentan en el log
// de la propia API.
//
// Uso:
//   import { Entorno, ok, titulo, fin } from './_entorno.mjs';
//   const e = await Entorno.levantar({ base: 'camca_prueba_x', puerto: 8790 });
//   ...
//   await fin(e);
// ============================================================

import fs from 'node:fs';
import net from 'node:net';
import path from 'node:path';
import { execSync, spawn } from 'node:child_process';

const RAIZ = process.cwd();
const DIST = path.join(RAIZ, 'dist');
const API = path.join(DIST, 'api');

let fallas = 0;
export const ok = (cond, texto, extra = '') => {
  console.log((cond ? '  ok   ' : '  FALLA') + '  ' + texto + (extra !== '' && extra != null ? '   ' + extra : ''));
  if (!cond) fallas++;
  return !!cond;
};
export const titulo = (t) => console.log('\n' + t);
export const esperar = (ms) => new Promise((r) => setTimeout(r, ms));
export const cantidadFallas = () => fallas;

// El binario de PHP con pdo_mysql. El del PATH puede no tenerlo.
export const PHP = (() => {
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

export async function cargarChromium() {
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

function phpArray(o, ind = '  ') {
  if (o === null || o === undefined) return 'NULL';
  if (typeof o === 'number') return String(o);
  if (typeof o === 'boolean') return o ? 'true' : 'false';
  if (typeof o === 'string') return "'" + o.replace(/\\/g, '\\\\').replace(/'/g, "\\'") + "'";
  const filas = Object.entries(o).map(([k, v]) => `${ind}'${k}' => ${phpArray(v, ind + '  ')}`);
  return `[\n${filas.join(',\n')}\n${ind.slice(2)}]`;
}

function mezclar(a, b) {
  const r = { ...a };
  for (const [k, v] of Object.entries(b ?? {})) {
    r[k] = v && typeof v === 'object' && !Array.isArray(v) && a[k] && typeof a[k] === 'object' ? mezclar(a[k], v) : v;
  }
  return r;
}

/** Fecha de hoy en Argentina (UTC-3), AAAA-MM-DD. */
export const hoyArt = () => new Date(Date.now() - 3 * 3600 * 1000).toISOString().slice(0, 10);

export class Entorno {
  /**
   * Base limpia, carpeta privada propia, migraciones y servidor PHP.
   * @param {{base: string, puerto: number, config?: object}} op
   */
  static async levantar({ base, puerto, config = {} }) {
    const e = new Entorno();
    if (!fs.existsSync(path.join(API, 'index.php'))) {
      console.error('Falta dist/api. Corré primero:  npm run build');
      process.exit(1);
    }
    const privOrigen = process.env.CAMCA_PRIV;
    if (!privOrigen || !fs.existsSync(path.join(privOrigen, 'config.php'))) {
      console.error('Falta CAMCA_PRIV apuntando a una carpeta con config.php.');
      process.exit(1);
    }
    // Con el puerto tomado por otro programa, el health de más abajo le
    // contestaba a ese y la prueba fallaba con 404 sin decir por qué.
    const libre = await new Promise((resolver) => {
      const s = net.createServer().once('error', () => resolver(false)).once('listening', () => s.close(() => resolver(true)));
      s.listen(puerto, '127.0.0.1');
    });
    if (!libre) {
      console.error(`El puerto ${puerto} lo está usando otro programa: cerralo y volvé a correr la prueba.`);
      process.exit(1);
    }
    const cfgOrigen = JSON.parse(execSync(
      `"${PHP}" -r "echo json_encode((require '${privOrigen.replace(/\\/g, '/')}/config.php')['db']);"`,
      { encoding: 'utf8' }
    ));

    e.base = base;
    e.PRIV = path.join(RAIZ, 'node_modules', '.camca-' + base);
    fs.rmSync(e.PRIV, { recursive: true, force: true });
    for (const d of ['logs', 'estado', 'evidencias', 'documentos']) fs.mkdirSync(path.join(e.PRIV, d), { recursive: true });
    const cfg = mezclar({
      entorno: 'staging',
      db: { host: cfgOrigen.host, nombre: base, usuario: cfgOrigen.usuario, clave: cfgOrigen.clave },
      rutas: {
        logs: path.join(e.PRIV, 'logs').replace(/\\/g, '/'),
        estado: path.join(e.PRIV, 'estado').replace(/\\/g, '/'),
        evidencias: path.join(e.PRIV, 'evidencias').replace(/\\/g, '/'),
        documentos: path.join(e.PRIV, 'documentos').replace(/\\/g, '/'),
      },
      health_token: 'h',
      pepper_pin: 'pepper-de-prueba',
      wialon: { host: 'https://hst-api.wialon.us', token: 'invalido' },
    }, config);
    fs.writeFileSync(path.join(e.PRIV, 'config.php'), `<?php return ${phpArray(cfg)};\n`);
    e.ENV = { CAMCA_PRIV: e.PRIV };

    execSync(`"${PHP}" -r "$p=new PDO('mysql:host=${cfgOrigen.host};charset=utf8mb4','${cfgOrigen.usuario}','${cfgOrigen.clave}');` +
      `$p->exec('DROP DATABASE IF EXISTS \`${base}\`');` +
      `$p->exec('CREATE DATABASE \`${base}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');"`, { encoding: 'utf8' });

    const salidaMig = e.php([path.join(API, 'cli', 'migrar.php')]);
    const aplicadas = (salidaMig.match(/Aplicada \S+/g) ?? []).length;
    if (!/Listo\.|sin pendientes/.test(salidaMig)) {
      console.error(salidaMig);
      throw new Error('las migraciones no aplicaron');
    }
    e.migraciones = aplicadas;

    // Enruta como el .htaccess de producción: todo /api/ al front controller,
    // el resto como archivo estático.
    const router = path.join(e.PRIV, 'router.php');
    const distPhp = DIST.split(path.sep).join('/');
    fs.writeFileSync(router, `<?php
$u = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (str_starts_with($u, '/api/')) {
    $_SERVER['SCRIPT_NAME'] = '/api/index.php';
    require '${distPhp}/api/index.php';
    return true;
}
$f = '${distPhp}' . $u;
if (is_dir($f)) $f = rtrim($f, '/') . '/index.html';
if (is_file($f)) {
    $mime = [
      'html' => 'text/html; charset=utf-8', 'js' => 'text/javascript; charset=utf-8',
      'css' => 'text/css; charset=utf-8', 'json' => 'application/json; charset=utf-8',
      'webmanifest' => 'application/manifest+json', 'svg' => 'image/svg+xml',
      'png' => 'image/png', 'woff2' => 'font/woff2', 'webp' => 'image/webp', 'jpg' => 'image/jpeg',
    ][strtolower(pathinfo($f, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
    header('Content-Type: ' . $mime);
    if (str_ends_with($f, 'sw.js')) header('Service-Worker-Allowed: /app/');
    readfile($f);
    return true;
}
http_response_code(404);
echo 'no';
return true;
`);

    e.servidor = spawn(PHP, ['-S', '127.0.0.1:' + puerto, '-t', DIST, router], {
      env: { ...process.env, ...e.ENV, PHP_CLI_SERVER_WORKERS: '4' },
      stdio: ['ignore', 'pipe', 'pipe'],
    });
    e.logServidor = [];
    e.servidor.stdout.on('data', (d) => e.logServidor.push(String(d)));
    e.servidor.stderr.on('data', (d) => e.logServidor.push(String(d)));
    e.url = 'http://127.0.0.1:' + puerto;

    let vivo = false;
    for (let i = 0; i < 40 && !vivo; i++) {
      await esperar(250);
      try { vivo = (await fetch(e.url + '/api/v1/health?token=h')).status < 500; } catch { /* todavía no */ }
    }
    if (!vivo) {
      console.log(e.logServidor.join(''));
      e.servidor.kill();
      throw new Error('el servidor PHP no levantó');
    }
    return e;
  }

  php(args) {
    return execSync(`"${PHP}" ${args.map((a) => `"${a}"`).join(' ')} 2>&1`, {
      env: { ...process.env, ...this.ENV }, encoding: 'utf8',
    });
  }

  /**
   * Corre un trozo de PHP con todas las librerías cargadas.
   * Se escribe a un archivo: `php -r` multilínea no sobrevive a Windows.
   */
  phpCodigo(cuerpo) {
    this._n = (this._n ?? 0) + 1;
    const archivo = path.join(this.PRIV, 'tmp_' + this._n + '.php');
    const cabecera = [
      '<?php',
      "putenv('CAMCA_PRIV=" + this.PRIV.split(path.sep).join('/') + "');",
      "require '" + API.split(path.sep).join('/') + "/lib/bootstrap.php';",
      '',
    ].join('\n');
    fs.writeFileSync(archivo, cabecera + cuerpo + '\n');
    return this.php([archivo]);
  }

  phpJson(cuerpo) {
    const s = this.phpCodigo(cuerpo).trim();
    const i = s.search(/[[{]/);
    try {
      if (i < 0) throw new Error('sin JSON');
      return JSON.parse(s.slice(i));
    } catch {
      console.error('--- salida de PHP que no es JSON ---\n' + s.slice(0, 2000));
      throw new Error('el bloque PHP no devolvió JSON');
    }
  }

  /**
   * Un chofer con su código de enrolamiento (con dígito verificador, como lo
   * emite el panel) y un supervisor que lo emitió. El cuerpo usa sólo letras del
   * alfabeto Crockford (sin I, L, O ni U): con otra, el handler lo rechaza.
   */
  choferConCodigo(nombre = 'Leandro Prueba', cuerpo = 'CHAFER1') {
    return this.phpJson(`
      Db::q("INSERT INTO usuario (nombre, rol, activo, creado_utc) VALUES (:n, 'chofer', 1, UTC_TIMESTAMP())", [':n' => ${JSON.stringify(nombre)}]);
      $u = Db::insertarId();
      $s = (int) Db::col("SELECT id FROM usuario WHERE rol = 'supervisor' ORDER BY id LIMIT 1");
      if ($s === 0) {
        Db::q("INSERT INTO usuario (nombre, email, rol, activo, creado_utc) VALUES ('Coordinación', 'coord@camca.test', 'supervisor', 1, UTC_TIMESTAMP())");
        $s = Db::insertarId();
      }
      $ALF = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
      $cuerpo = ${JSON.stringify(cuerpo)};
      $suma = 0;
      foreach (str_split($cuerpo) as $i => $c) $suma += strpos($ALF, $c) * ($i + 1);
      $cod = substr($cuerpo, 0, 4) . '-' . substr($cuerpo, 4) . $ALF[$suma % strlen($ALF)];
      Db::q("INSERT INTO codigo_enrolamiento (codigo, usuario_id, emitido_por, emitido_utc, expira_utc)
             VALUES (:c, :u, :e, UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 7 DAY))",
            [':c' => $cod, ':u' => $u, ':e' => $s]);
      echo json_encode(['chofer' => $u, 'supervisor' => $s, 'codigo' => $cod]);`);
  }

  /** Código de activación para un usuario que ya existe. */
  codigoPara(usuarioId, cuerpo) {
    return this.phpJson(`
      $s = (int) Db::col("SELECT id FROM usuario WHERE rol = 'supervisor' ORDER BY id LIMIT 1");
      if ($s === 0) {
        Db::q("INSERT INTO usuario (nombre, email, rol, activo, creado_utc) VALUES ('Coordinación', 'coord@camca.test', 'supervisor', 1, UTC_TIMESTAMP())");
        $s = Db::insertarId();
      }
      $ALF = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
      $cuerpo = ${JSON.stringify(cuerpo)};
      $suma = 0;
      foreach (str_split($cuerpo) as $i => $c) $suma += strpos($ALF, $c) * ($i + 1);
      $cod = substr($cuerpo, 0, 4) . '-' . substr($cuerpo, 4) . $ALF[$suma % strlen($ALF)];
      Db::q("INSERT INTO codigo_enrolamiento (codigo, usuario_id, emitido_por, emitido_utc, expira_utc)
             VALUES (:c, :u, :e, UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 7 DAY))",
            [':c' => $cod, ':u' => ${Number(usuarioId)}, ':e' => $s]);
      echo json_encode(['codigo' => $cod]);`).codigo;
  }

  /** Activa el teléfono en el navegador con un código y un PIN; queda en la hoja de ruta. */
  async activar(page, codigo, pin = '246810') {
    await page.goto(this.url + '/app/', { waitUntil: 'load' });
    await page.waitForSelector('#pantalla-enrolar:not([hidden])', { timeout: 10000 });
    await page.fill('#codigo', codigo);
    await page.fill('#pin-nuevo', pin);
    await page.fill('#pin-repetir', pin);
    await page.click('#form-enrolar button[type=submit]');
    await page.waitForURL('**/app/campo/**', { timeout: 15000 });
  }

  /** Pedido a la API con el token de una sesión. */
  async api(metodo, ruta, token, cuerpo) {
    const r = await fetch(this.url + '/api/v1' + ruta, {
      method: metodo,
      headers: { Accept: 'application/json', ...(token ? { Authorization: 'Bearer ' + token } : {}),
                 ...(cuerpo !== undefined ? { 'Content-Type': 'application/json' } : {}) },
      body: cuerpo !== undefined ? JSON.stringify(cuerpo) : undefined,
    });
    let json = null;
    try { json = await r.json(); } catch { /* no era JSON */ }
    return { estado: r.status, json, datos: json?.datos ?? null };
  }

  /** Eventos «excepcion» y «fatal» en el log de la API: los 500 de verdad. */
  errores500() {
    const dir = path.join(this.PRIV, 'logs');
    return fs.readdirSync(dir).filter((f) => f.endsWith('.ndjson'))
      .reduce((n, f) => n + (fs.readFileSync(path.join(dir, f), 'utf8').match(/"evento":"(excepcion|fatal)"/g) ?? []).length, 0);
  }

  async apagar() {
    try { this.servidor?.kill(); } catch { /* ya estaba */ }
    await esperar(300);
  }
}

/** Contexto de navegador con el teléfono del chofer y registro de errores. */
export async function telefono(navegador, op = {}) {
  const ctx = await navegador.newContext({
    viewport: { width: 390, height: 800 },
    permissions: ['geolocation'],
    geolocation: { latitude: -31.5, longitude: -68.5, accuracy: 8 },
    ...op,
  });
  const page = await ctx.newPage();
  const errores = [];
  page.on('pageerror', (er) => errores.push(er.message.slice(0, 200)));
  page.on('dialog', async (d) => { errores.push('DIÁLOGO NATIVO: ' + d.message()); await d.dismiss(); });
  return { ctx, page, errores };
}

export async function fin(entorno, nombre) {
  if (entorno) {
    const n500 = entorno.errores500();
    ok(n500 === 0, 'cero respuestas 500 del servidor', String(n500));
    await entorno.apagar();
  }
  console.log('\n' + (fallas === 0 ? (nombre ? nombre + ': ' : '') + 'TODO VERDE' : fallas + ' FALLAS'));
  process.exit(fallas === 0 ? 0 : 1);
}
