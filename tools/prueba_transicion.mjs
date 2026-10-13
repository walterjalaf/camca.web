// ============================================================
// El corte de la app de Juli. Paso FJ.17.
//
// tools/transicion/worker_corte.js reemplaza al Worker de Cloudflare el día
// del corte. Se prueba en Chromium, sirviéndolo desde una dirección local
// como lo serviría Cloudflare:
//   - un teléfono sin nada pendiente va a la plataforma;
//   - uno con un turno sin mandar en la app de Juli (en su IndexedDB) NO se
//     redirige: lo muestra, deja bajarlo como archivo con las fotos adentro y
//     no lo borra;
//   - ese archivo se importa con cli/importar_juli.php --archivo, dos veces,
//     y entra una sola vez, con sus fotos.
//
// Uso:
//   npm run build
//   CAMCA_PRIV=/ruta/a/camca_priv node tools/prueba_transicion.mjs
// ============================================================

import http from 'node:http';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { Entorno, ok, titulo, fin, cargarChromium, esperar, hoyArt } from './_entorno.mjs';

const AQUI = path.dirname(fileURLToPath(import.meta.url));
const worker = (await import(pathToFileURL(path.join(AQUI, 'transicion', 'worker_corte.js')).href)).default;
const CLI = path.join(AQUI, '..', 'dist', 'api', 'cli', 'importar_juli.php');
const ORIGEN = 'http://127.0.0.1:8815';
const env = { DESTINO: ORIGEN + '/destino' };

titulo('1. El Worker de corte');
let r = await worker.fetch(new Request('https://azules.ejemplo.workers.dev/cualquier/cosa'), env);
const html = await r.text();
ok(r.status === 200 && r.headers.get('content-type').startsWith('text/html') && r.headers.get('cache-control') === 'no-store', 'cualquier dirección da la página de la mudanza, sin cache');
ok(html.includes(JSON.stringify(env.DESTINO)) && html.includes('fram_azules_turno_db'), 'con la dirección nueva, y mira el turno que la app de Juli guarda en el teléfono');
ok(!/supabase|eyJ/i.test(html), 'no lleva nada de la app de Juli: ni el Supabase ni claves');
r = await worker.fetch(new Request('https://azules.ejemplo.workers.dev/', { method: 'POST', body: 'x' }), env);
ok(r.status === 405, 'lo que no es una página (un POST): 405');
const raro = await (await worker.fetch(new Request('https://x.dev/'), { DESTINO: 'https://x.dev/</script><script>alert(1)</script>' })).text();
ok(!raro.includes('</script><script>alert(1)'), 'una dirección de destino con «</script>» no rompe la página');

titulo('2. Un teléfono sin nada pendiente');
const servidor = http.createServer(async (req, res) => {
  if (req.url.startsWith('/destino')) {
    res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
    res.end('<!doctype html><title>Plataforma</title><p id="nueva">La app de CAMCA</p>');
    return;
  }
  const w = await worker.fetch(new Request(ORIGEN + req.url, { method: req.method }), env);
  res.writeHead(w.status, Object.fromEntries(w.headers));
  res.end(Buffer.from(await w.arrayBuffer()));
});
await new Promise((ok_) => servidor.listen(8815, '127.0.0.1', ok_));
const chromium = await cargarChromium();
const navegador = await chromium.launch();
const errores = [];
const nuevo = async () => {
  const ctx = await navegador.newContext({ viewport: { width: 390, height: 800 }, acceptDownloads: true });
  const page = await ctx.newPage();
  page.on('pageerror', (er) => errores.push(er.message.slice(0, 200)));
  page.on('dialog', async (x) => { errores.push('DIÁLOGO NATIVO: ' + x.message()); await x.dismiss(); });
  return { ctx, page };
};
const limpio = await nuevo();
await limpio.page.goto(ORIGEN + '/', { waitUntil: 'load' });
await limpio.page.waitForURL('**/destino', { timeout: 8000 });
ok(await limpio.page.isVisible('#nueva'), 'lo lleva a la app de la plataforma');
await limpio.ctx.close();

// Un turno que ya había llegado a la base de la app vieja (faltaba WhatsApp):
// no hay nada que rescatar.
const enviado = await nuevo();
await enviado.page.goto(ORIGEN + '/destino', { waitUntil: 'load' });
await enviado.page.evaluate(() => new Promise((resolver) => {
  const p = indexedDB.open('fram_azules_turno_db', 1);
  p.onupgradeneeded = () => p.result.createObjectStore('shift_state');
  p.onsuccess = () => {
    const tx = p.result.transaction('shift_state', 'readwrite');
    tx.objectStore('shift_state').put({ id: 'x', chofer: 'Leandro Alvarez', fecha: '2026-10-12', turno: 'Tarde', puntos: [{ tipo: 'bano', numero: '4' }], enviadoNube: true }, 'current_shift');
    tx.oncomplete = () => resolver();
  };
}));
await enviado.page.goto(ORIGEN + '/', { waitUntil: 'load' });
await enviado.page.waitForURL('**/destino', { timeout: 8000 });
ok(true, 'un turno que ya había llegado a la base de la app vieja no se ofrece bajar: lo lleva a la app nueva');
await enviado.ctx.close();

titulo('3. Un teléfono con un turno sin mandar');
const e = await Entorno.levantar({ base: 'camca_prueba_transicion', puerto: 8816 });
const AYER = new Date(Date.parse(hoyArt() + 'T12:00:00Z') - 86400e3).toISOString().slice(0, 10);
const jpeg = e.phpCodigo(`$i = imagecreatetruecolor(300, 400); imagefill($i, 0, 0, imagecolorallocate($i, 40, 150, 70)); ob_start(); imagejpeg($i, null, 70); echo base64_encode(ob_get_clean());`).trim();
const tel = await nuevo();
await tel.page.goto(ORIGEN + '/destino', { waitUntil: 'load' });
// Lo que dejó la app de Juli: la misma base, el mismo almacén y la misma clave.
await tel.page.evaluate(({ ayer, foto }) => new Promise((resolver, fallar) => {
  const p = indexedDB.open('fram_azules_turno_db', 1);
  p.onupgradeneeded = () => p.result.createObjectStore('shift_state');
  p.onerror = () => fallar(p.error);
  p.onsuccess = () => {
    const tx = p.result.transaction('shift_state', 'readwrite');
    tx.objectStore('shift_state').put({
      id: ayer + '_Mañana_1791549708834', chofer: 'Leandro Alvarez', patente: 'AH649FI', fecha: ayer, turno: 'Mañana', kmInicioJornada: 51763,
      inicioHora: new Date(ayer + 'T11:00:00Z'), puntoEnCurso: null, litrosCombustible: 30,
      puntos: [
        { tipo: 'bano', numero: '4', ubicacion: 'campameno 1', lat: -31.43, lon: -69.42, fotoExt: 'data:image/jpeg;base64,' + foto, fotoInt: 'data:image/jpeg;base64,' + foto, hora: new Date(ayer + 'T11:20:00Z') },
        { tipo: 'camara', ubicacion: 'campameno 1', lat: null, lon: null, litros: 500, hora: new Date(ayer + 'T11:40:00Z') },
      ],
    }, 'current_shift');
    tx.oncomplete = () => resolver();
    tx.onerror = () => fallar(tx.error);
  };
}), { ayer: AYER, foto: jpeg });
await tel.page.goto(ORIGEN + '/', { waitUntil: 'load' });
await tel.page.waitForSelector('#pendiente:not([hidden])', { timeout: 8000 });
await tel.page.screenshot({ path: path.join(e.PRIV, 'corte-pendiente.png'), fullPage: true });
ok(/Turno mañana del \d{2}\/\d{2}\/\d{4}, Leandro Alvarez, con 2 puntos/.test(await tel.page.textContent('#detalle')), 'avisa que quedó un turno sin mandar, con lo que tiene', await tel.page.textContent('#detalle'));
await esperar(3500);
ok(!tel.page.url().includes('/destino'), 'y no lo saca de la página: no se redirige con un turno pendiente');
const [descarga] = await Promise.all([tel.page.waitForEvent('download'), tel.page.click('#bajar')]);
const archivo = path.join(e.PRIV, descarga.suggestedFilename());
await descarga.saveAs(archivo);
const filas = JSON.parse(fs.readFileSync(archivo, 'utf8'));
ok(/^turno_pendiente_\d{4}-\d{2}-\d{2}_Manana\.json$/.test(descarga.suggestedFilename()) && filas.length === 1 &&
   filas[0].puntos_atendidos[0].foto_exterior.startsWith('data:image/jpeg;base64,') && filas[0].inicio === AYER + 'T11:00:00.000Z',
   '«Bajar el turno» da un archivo con el turno y las fotos adentro', descarga.suggestedFilename());
const sigue = await tel.page.evaluate(() => new Promise((resolver) => {
  const p = indexedDB.open('fram_azules_turno_db', 1);
  p.onsuccess = () => { const g = p.result.transaction('shift_state').objectStore('shift_state').get('current_shift'); g.onsuccess = () => resolver(!!g.result); };
}));
ok(sigue, 'y el turno sigue guardado en el teléfono: la página no borra nada');
await tel.ctx.close();

titulo('4. La oficina importa el archivo');
const d = e.phpJson(`
  Db::q("INSERT INTO cliente (nombre, provisorio, registro_por_unidad, creado_utc) VALUES ('Los Azules', 0, 1, UTC_TIMESTAMP())"); $cli = Db::insertarId();
  Db::q("INSERT INTO sitio (codigo, nombre, cliente_id, lat, lon, creado_utc) VALUES ('LA-KM0', 'Los Azules - Km 0', :c, -31.39, -69.72, UTC_TIMESTAMP())", [':c' => $cli]);
  $km0 = Db::insertarId();
  Recursos::altaActivos('bano', 'B-', 1, 13, (int) Db::col('SELECT id FROM base_operativa ORDER BY id LIMIT 1'), null);
  Db::q("INSERT INTO usuario (nombre, rol, activo, creado_utc) VALUES ('Leandro Alvarez', 'chofer', 1, UTC_TIMESTAMP())"); $leo = Db::insertarId();
  $p = Recursos::altaPersona(['nombre' => 'Leandro Alvarez', 'dni' => '35999888', 'rol_operativo' => 'chofer', 'usuario_id' => $leo], null)['id'];
  $c = Recursos::crearCuadrilla('Sur', null)['id']; Recursos::agregarMiembro($c, $p, null);
  $v = Recursos::altaVehiculo(['patente' => 'AH649FI'], null)['id'];
  Asignacion::crearCampana(['nombre' => 'Los Azules — corte', 'cliente_id' => $cli, 'sitio_id' => $km0, 'desde' => '${AYER}', 'hasta' => '${AYER}', 'cuadrilla_id' => $c, 'vehiculo_id' => $v], null);
  echo json_encode(['campana' => (int) Db::col('SELECT id FROM campana ORDER BY id DESC LIMIT 1')]);`);
let salida = e.php([CLI, '--campana=' + d.campana, '--archivo=' + archivo]);
ok(/turnos importados: 1/.test(salida) && /Baños: 1 · desagotes: 1 · fotos: 2 · cargas de combustible: 1/.test(salida), 'entra el turno con su baño, sus dos fotos, la cámara y el combustible',
   salida.match(/Baños:[^\n]*/)?.[0]);
const banio = e.phpJson(`echo json_encode(Db::una("SELECT a.identificador, (SELECT COUNT(*) FROM evidencia e WHERE e.servicio_uuid = su.uuid AND e.completa = 1 AND e.mime = 'image/jpeg') AS fotos
  FROM servicio_unidad su JOIN activo a ON a.id = su.activo_id WHERE su.tipo = 'limpieza'"));`);
ok(banio?.identificador === 'B-004' && Number(banio.fotos) === 2, 'el baño 4 es B-004, con sus dos fotos guardadas', JSON.stringify(banio));
salida = e.php([CLI, '--campana=' + d.campana, '--archivo=' + archivo]);
ok(/turnos importados: 0 · ya estaban: 1/.test(salida), 'si la oficina lo importa dos veces, entra una sola', salida.match(/Filas:[^\n]*/)?.[0]);

ok(errores.length === 0, 'cero errores de JavaScript y cero diálogos nativos', errores.slice(0, 3).join(' | '));
await navegador.close();
servidor.close();
await fin(e, 'CORTE DE LA APP DE JULI (FJ.17)');
