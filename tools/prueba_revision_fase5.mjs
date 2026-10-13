// ============================================================
// Lo que encontró la revisión adversarial de la Fase 5 en el campo.
//
// En Chromium contra servidor y base reales, con dos teléfonos de la misma
// cuadrilla (el turno mañana y el turno tarde) sin señal:
//   - los dos agregan un punto distinto y eligen el mismo número: cada uno
//     queda con su sitio, sus baños y su cierre (antes el segundo se tomaba
//     por un reenvío del primero y sus baños quedaban en el punto del otro);
//   - los dos cierran la misma parada: cuenta los baños de los dos turnos;
//   - «Sumar baños» en una parada ya hecha, y «Deshacer» que anula sólo lo
//     del turno que la deshace;
//   - «3.000» litros son tres mil;
//   - un odómetro de salida menor que el último se avisa y, si se insiste,
//     se manda observado;
//   - un doble toque no agrega el punto dos veces;
//   - abierto con la hoja de ruta de ayer, «hoy» es hoy;
//   - la jornada de ayer con el turno noche abierto sigue llegando.
//
// Uso:
//   npm run build
//   CAMCA_PRIV=/ruta/a/camca_priv node tools/prueba_revision_fase5.mjs
// ============================================================

import { randomUUID } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { Entorno, ok, titulo, fin, cargarChromium, telefono, esperar, hoyArt } from './_entorno.mjs';

titulo('1. Una campaña de Los Azules de ayer y hoy, con dos choferes en la cuadrilla');
const e = await Entorno.levantar({ base: 'camca_prueba_revision_fase5', puerto: 8817 });
const HOY = hoyArt();
const AYER = new Date(Date.parse(HOY + 'T12:00:00Z') - 86400e3).toISOString().slice(0, 10);
const d = e.phpJson(`
  Db::q("INSERT INTO cliente (nombre, provisorio, registro_por_unidad, creado_utc) VALUES ('Los Azules', 0, 1, UTC_TIMESTAMP())"); $la = Db::insertarId();
  $sitio = static function (string $cod, string $nom, float $lat, float $lon) use ($la): int {
    Db::q("INSERT INTO sitio (codigo, nombre, cliente_id, lat, lon, radio_m, permanencia_seg, creado_utc) VALUES (:c, :n, :cl, :la, :lo, 150, 60, UTC_TIMESTAMP())",
          [':c' => $cod, ':n' => $nom, ':cl' => $la, ':la' => $lat, ':lo' => $lon]);
    return Db::insertarId();
  };
  $km0 = $sitio('LA-KM0', 'Los Azules - Km 0', -31.3925, -69.7246);
  $km22 = $sitio('LA-KM22', 'Los Azules - Km 22', -31.3292, -69.9187);
  $pre = $sitio('LA-PRE', 'Los Azules - Predio Calingasta', -31.33, -69.42);
  $base = (int) Db::col('SELECT id FROM base_operativa ORDER BY id LIMIT 1');
  $b = Recursos::altaActivos('bano', 'B-', 1, 13, $base, null)['ids'];
  $u = static function (string $n): int { Db::q("INSERT INTO usuario (nombre, rol, activo, creado_utc) VALUES (:n, 'chofer', 1, UTC_TIMESTAMP())", [':n' => $n]); return Db::insertarId(); };
  $leo = $u('Leo Mañana'); $caro = $u('Caro Tarde');
  $cu = Recursos::crearCuadrilla('Los Azules', null)['id'];
  foreach ([[$leo, 'Leo Mañana', '35999888'], [$caro, 'Caro Tarde', '33444555']] as [$id, $n, $dni]) {
    Recursos::agregarMiembro($cu, Recursos::altaPersona(['nombre' => $n, 'dni' => $dni, 'rol_operativo' => 'chofer', 'usuario_id' => $id], null)['id'], null);
  }
  $v = Recursos::altaVehiculo(['patente' => 'AH649FI'], null)['id'];
  $A = Asignacion::crearCampana(['nombre' => 'Los Azules — revisión', 'cliente_id' => $la, 'sitio_id' => $km0, 'desde' => '${AYER}', 'hasta' => '${HOY}',
                                 'cuadrilla_id' => $cu, 'vehiculo_id' => $v], null);
  // La llegada de ayer de la camioneta: 52.000 km (mal cargada, se va a ver).
  Db::q("INSERT INTO odometro_lectura (uuid, vehiculo_id, fecha, momento, km, estado, leido_utc, creado_utc) VALUES (UUID(), :v, '${AYER}', 'fin', 52000, 'vigente', UTC_TIMESTAMP(), UTC_TIMESTAMP())", [':v' => $v]);
  echo json_encode(['JA' => $A['jornadas'][0], 'J' => $A['jornadas'][1], 'leo' => $leo, 'caro' => $caro, 'km0' => $km0, 'km22' => $km22, 'pre' => $pre, 'v' => $v,
                    'tLeo' => Sesion::crear($leo, 'chofer')['token']]);`);
ok(d.JA && d.J, 'la campaña tiene la jornada de ayer y la de hoy');
const q = (sql) => e.phpJson(`echo json_encode(Db::todas(${JSON.stringify(sql)}));`);

titulo('2. El turno noche de ayer, abierto pasada la medianoche');
const noche = randomUUID();
let r = await e.api('POST', '/sync/lote', d.tLeo, { eventos: [{ uuid: randomUUID(), tipo: 'turno_iniciado', jornada_id: d.JA, parada_orden: null, ronda: 0,
  ocurrido_ms: Date.parse(AYER + 'T23:00:00Z'), datos: { turno_uuid: noche, turno: 'noche', inicio_ms: Date.parse(AYER + 'T23:00:00Z') } }] });
let dia = (await e.api('GET', '/dia', d.tLeo)).datos;
ok((dia?.jornadas ?? []).some((j) => j.id === d.JA && j.turnos.some((t) => t.uuid === noche && t.estado === 'abierto')),
   '/dia sigue mandando la jornada de ayer mientras tenga el turno noche abierto');
await e.api('POST', '/sync/lote', d.tLeo, { eventos: [{ uuid: randomUUID(), tipo: 'turno_cerrado', jornada_id: d.JA, parada_orden: null, ronda: 0,
  ocurrido_ms: Date.parse(HOY + 'T03:30:00Z'), datos: { turno_uuid: noche, fin_ms: Date.parse(HOY + 'T03:30:00Z'), ultimo_del_dia: false } }] });
dia = (await e.api('GET', '/dia', d.tLeo)).datos;
ok(!(dia?.jornadas ?? []).some((j) => j.id === d.JA), 'cerrado el turno, ya no');

titulo('3. Los dos teléfonos, sin señal');
const fotoArchivo = path.join(e.PRIV, 'banio.png');
e.phpCodigo(`$i = imagecreatetruecolor(800, 600); imagefill($i, 0, 0, imagecolorallocate($i, 40, 140, 70)); imagepng($i, '${fotoArchivo.split(path.sep).join('/')}');`);
const chromium = await cargarChromium();
const navegador = await chromium.launch();
const A = await telefono(navegador, { geolocation: { latitude: -31.3925, longitude: -69.7246, accuracy: 6 } });
const B = await telefono(navegador, { geolocation: { latitude: -31.3925, longitude: -69.7246, accuracy: 6 } });
await e.activar(A.page, e.codigoPara(d.leo, 'REV1SNA'));
await e.activar(B.page, e.codigoPara(d.caro, 'REV1SNB'));
for (const t of [A, B]) {
  await t.page.waitForSelector('#turno:not([hidden])', { timeout: 15000 });
  await t.ctx.setOffline(true);
  await t.page.evaluate(() => window.dispatchEvent(new Event('offline')));
}

// «Hoy» en el teléfono: la hoja guardada dice que hoy es ayer.
await A.page.evaluate(async ({ hoy, ayer }) => {
  const { leer, guardar } = await import('/app/js/db.js');
  const r = await leer('jornada', 'actual');
  for (const j of r.datos.jornadas) j.es_hoy = false;
  r.datos.jornadas.unshift({ ...r.datos.jornadas[0], id: 999999, fecha: ayer, es_hoy: true, paradas: [], turnos: [] });
  r.datos.seleccionada = null;
  await guardar('jornada', r);
}, { hoy: HOY, ayer: AYER });
await A.page.reload({ waitUntil: 'load' });
await A.page.waitForSelector('.parada[data-orden="1"]', { timeout: 15000 });
ok(!(await A.page.isHidden('#turno')) && /Km 0/.test(await A.page.textContent('.parada[data-orden="1"]')),
   'con la hoja de ruta de ayer guardada, el teléfono abre la jornada de hoy y su turno (calcula «hoy» él)');
await A.page.evaluate(async () => {
  const { leer, guardar } = await import('/app/js/db.js');
  const r = await leer('jornada', 'actual');
  r.datos.jornadas = r.datos.jornadas.filter((j) => j.id !== 999999);
  await guardar('jornada', r);
});
await A.page.reload({ waitUntil: 'load' });
await A.page.waitForSelector('#turno:not([hidden])', { timeout: 15000 });

// El turno mañana, en el teléfono A: la salida menor que la última.
await A.page.click('[data-turno="manana"]');
await A.page.fill('#turno-km-inicio', '51.763');
await A.page.click('#btn-abrir-turno');
await esperar(150);
ok(/menor que el último de la camioneta: 52\.000 km/.test(await A.page.textContent('#turno-error')) && await A.page.isHidden('#turno-abierto'),
   'una salida menor que la última llegada de la camioneta se avisa, y no abre todavía');
await A.page.click('#btn-abrir-turno');
await A.page.waitForSelector('#turno-abierto:not([hidden])');
ok(true, 'tocando otra vez, abre: es lo que dice el tablero');
await B.page.click('[data-turno="tarde"]');
await B.page.fill('#turno-km-inicio', '52.100');
await B.page.click('#btn-abrir-turno');
await B.page.waitForSelector('#turno-abierto:not([hidden])');

const foto = async (page, unidad, cat) => {
  const [chooser] = await Promise.all([page.waitForEvent('filechooser'), unidad.locator('.unidad-foto[data-cat="' + cat + '"]').click()]);
  await chooser.setFiles(fotoArchivo);
  const i = await page.locator('.unidad').count() - 1;
  await page.waitForFunction(([i, c]) => document.querySelectorAll('.unidad')[i]?.querySelector('.unidad-foto[data-cat="' + c + '"]')?.dataset.tiene === '1', [i, cat]);
};
const banio = async (page, numero) => {
  await page.click('#dlg-agregar-banio');
  const u = page.locator('.unidad').last();
  await u.locator('.unidad-numero').fill(numero);
  await foto(page, u, 'exterior');
  await foto(page, u, 'interior');
};
const cerrarCon = async (page, orden, numeros, litros = null) => {
  await page.click('.parada[data-orden="' + orden + '"] [data-accion="hecha"]');
  await page.waitForSelector('#dialogo:not([hidden])');
  for (const n of numeros) await banio(page, n);
  if (litros) { await page.click('#dlg-agregar-desagote'); await page.locator('.unidad-litros').last().fill(litros); }
  await page.click('#dlg-confirmar');
  await page.waitForSelector('#dialogo', { state: 'hidden' });
};
const agregar = async (page, buscar, doble = false) => {
  const antes = await page.locator('.parada').count();
  await page.click('#btn-agregar-punto');
  await page.fill('#pto-buscar', buscar);
  if (doble) await page.dblclick('#pto-lista .punto-op'); else await page.click('#pto-lista .punto-op');
  await page.waitForSelector('#dialogo-punto', { state: 'hidden' });
  // El diálogo se cierra antes de guardar (es lo que frena el doble toque): se espera el punto nuevo.
  await page.waitForFunction((n) => document.querySelectorAll('.parada').length > n, antes);
};

// A: Km 0 con los baños 4 y 5, y agrega Km 22 (con doble toque) con el 8.
await cerrarCon(A.page, 1, ['4', '5']);
await agregar(A.page, 'Km 22', true);
await esperar(300);
ok(await A.page.locator('.parada').count() === 2, 'un doble toque en el punto lo agrega una sola vez');
await cerrarCon(A.page, 2, ['8']);
// B: no sabe nada de A. Km 0 con el 6, y agrega el predio —también como el 2— con el 10.
await cerrarCon(B.page, 1, ['6']);
await agregar(B.page, 'Predio');
ok(await B.page.locator('.parada[data-orden="2"]').count() === 1, 'el teléfono B también le dio el número 2 a su punto',
   (await B.page.$$eval('.parada', (xs) => xs.map((x) => x.dataset.orden))).join(','));
await cerrarCon(B.page, 2, ['10']);

titulo('4. Vuelve la señal: primero A, después B');
const sincronizar = async (t) => {
  await t.ctx.setOffline(false);
  for (let i = 0; i < 30; i++) {
    await t.page.evaluate(async () => { const { sincronizarAhora } = await import('/app/js/sync.js'); await sincronizarAhora().catch(() => {}); });
    if ((await t.page.evaluate(async () => (await import('/app/js/cola.js')).cuantosPendientes())).total === 0) break;
    await esperar(600);
  }
  return (await t.page.evaluate(async () => (await import('/app/js/cola.js')).cuantosPendientes())).total;
};
ok(await sincronizar(A) === 0, 'A manda todo');
ok(await sincronizar(B) === 0, 'B manda todo, sin rechazos que queden en la cola');
const paradas = q(`SELECT pe.orden, s.nombre AS sitio, pe.estado, pe.agregada, pe.cantidad_real,
  (SELECT GROUP_CONCAT(su.numero ORDER BY su.numero) FROM servicio_unidad su WHERE su.parada_id = pe.id AND su.estado = 'vigente') AS banios
  FROM parada_ejecucion pe JOIN sitio s ON s.id = pe.sitio_id WHERE pe.jornada_id = ${d.J} ORDER BY pe.orden`);
const de = (sitio) => paradas.find((p) => p.sitio.endsWith(sitio));
ok(de('Km 22')?.orden === 2 && de('Km 22').banios === '8' && de('Km 22').estado === 'ejecutada',
   'Km 22 (de A) es la parada 2, con su baño 8 y cerrada', JSON.stringify(de('Km 22')));
ok(de('Predio Calingasta')?.orden === 3 && de('Predio Calingasta').banios === '10' && de('Predio Calingasta').estado === 'ejecutada',
   'el predio (de B) pasó a la parada 3, con SU baño 10 y SU cierre: no se tomó por un reenvío del de A', JSON.stringify(de('Predio Calingasta')));
ok(de('Km 0')?.banios === '4,5,6' && Number(de('Km 0').cantidad_real) === 3, 'Km 0, cerrada por los dos turnos: los baños 4, 5 y 6, y la cantidad es 3',
   JSON.stringify(de('Km 0')));
const odo = q(`SELECT momento, km, estado FROM odometro_lectura WHERE vehiculo_id = ${d.v} AND fecha = '${HOY}'`);
ok(odo.length === 1 && odo[0].estado === 'observada' && Number(odo[0].km) === 51763, 'la salida menor que la última llegó, observada para la oficina',
   JSON.stringify(odo));

titulo('5. El teléfono B, con la hoja del servidor');
await B.page.reload({ waitUntil: 'load' });
await B.page.waitForSelector('.parada[data-orden="3"]', { timeout: 15000 });
const ordenesB = await B.page.$$eval('.parada', (xs) => xs.map((x) => x.dataset.orden + ':' + x.querySelector('.parada-nombre, h3, b')?.textContent?.trim()));
ok(ordenesB.length === 3 && new Set(ordenesB.map((x) => x.split(':')[0])).size === 3, 'B ve las tres paradas, cada una con su número', ordenesB.join(' | '));

titulo('6. En la tarde, B suma baños a Km 0 y después la deshace');
await B.page.click('.parada[data-orden="1"] [data-accion="sumar"]');
await B.page.waitForSelector('#dialogo:not([hidden])');
ok(await B.page.isHidden('#dlg-conformidad') && await B.page.isHidden('#dlg-col-fotos') && /Sumar baños/.test(await B.page.textContent('#dlg-titulo')),
   '«Sumar baños»: sólo los baños, sin fotos de la parada ni conformidad');
await banio(B.page, '7');
await B.page.click('#dlg-agregar-desagote');
await B.page.locator('.unidad-litros').last().fill('3.000');
await B.page.click('#dlg-confirmar');
await B.page.waitForSelector('#dialogo', { state: 'hidden' });
ok(await sincronizar(B) === 0, 'B lo manda');
let km0 = q(`SELECT pe.estado, pe.cantidad_real, (SELECT GROUP_CONCAT(COALESCE(su.numero, CONCAT('D', su.litros)) ORDER BY su.id) FROM servicio_unidad su WHERE su.parada_id = pe.id AND su.estado = 'vigente') AS vigentes
  FROM parada_ejecucion pe WHERE pe.jornada_id = ${d.J} AND pe.orden = 1`)[0];
ok(km0.vigentes === '4,5,6,7,D3000' && Number(km0.cantidad_real) === 4 && km0.estado === 'ejecutada',
   'Km 0 sigue hecha: suma el baño 7 (cuatro) y un desagote de «3.000» que son 3.000 L', JSON.stringify(km0));
await B.page.click('.parada[data-orden="1"] [data-accion="reabrir"]');
await esperar(200);
ok(await sincronizar(B) === 0, 'B la deshace y lo manda');
km0 = q(`SELECT pe.estado, (SELECT GROUP_CONCAT(su.numero ORDER BY su.id) FROM servicio_unidad su WHERE su.parada_id = pe.id AND su.estado = 'vigente') AS vigentes
  FROM parada_ejecucion pe WHERE pe.jornada_id = ${d.J} AND pe.orden = 1`)[0];
ok(km0.estado === 'planificada' && km0.vigentes === '4,5', '«Deshacer» del turno tarde anula sólo lo suyo (6, 7 y el desagote): los baños 4 y 5 de la mañana siguen', JSON.stringify(km0));
await cerrarCon(B.page, 1, ['9']);
ok(await sincronizar(B) === 0, 'B la vuelve a cerrar con el 9');
km0 = q(`SELECT pe.cantidad_real, (SELECT GROUP_CONCAT(su.numero ORDER BY su.id) FROM servicio_unidad su WHERE su.parada_id = pe.id AND su.estado = 'vigente') AS vigentes
  FROM parada_ejecucion pe WHERE pe.jornada_id = ${d.J} AND pe.orden = 1`)[0];
ok(km0.vigentes === '4,5,9' && Number(km0.cantidad_real) === 3, 'queda con los de la mañana y el 9: cantidad 3', JSON.stringify(km0));
const borradores = await B.page.evaluate(async () => (await (await import('/app/js/db.js')).claves('meta')).filter((k) => String(k).startsWith('borrador:')));
ok(borradores.length === 0, 'y no queda ningún borrador de baños en el teléfono', borradores.join(' '));

ok(A.errores.length === 0 && B.errores.length === 0, 'cero errores de JavaScript y cero diálogos nativos', [...A.errores, ...B.errores].slice(0, 3).join(' | '));
await navegador.close();
await fin(e, 'REVISIÓN DE LA FASE 5: EL CAMPO');
