// ============================================================
// Servicio por unidad: cada baño por su número con dos fotos, cada desagote
// con sus litros, y los puntos que el chofer agrega en el momento. Paso FJ.6.
//
// Lo que se verifica:
//   - el servidor: el número del baño se reconoce contra el inventario
//     (reservado para la campaña, instalado en el sitio, o único en todo el
//     inventario) y si no, queda «fuera del inventario»; un desagote sin
//     litros o un baño sin número se rechazan con motivo; un servicio de una
//     parada que no llegó se rechaza y se reintenta; reenvíos, una fila; las
//     fotos quedan con su baño y su categoría; reabrir anula y un servicio
//     viejo no revive; una parada agregada no es «cantidad distinta».
//   - el teléfono, SIN SEÑAL: el diálogo pide baño por baño; sin las dos
//     fotos no confirma; si la app se recarga a mitad de un baño, el borrador
//     vuelve entero; un punto se agrega y se cierra; todo llega al volver la
//     señal, con las fotos en JPEG y atadas a su baño.
//
// Uso:
//   npm run build
//   CAMCA_PRIV=/ruta/a/camca_priv node tools/prueba_unidades.mjs
// ============================================================

import { randomUUID, createHash } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { Entorno, ok, titulo, fin, cargarChromium, telefono, esperar, hoyArt } from './_entorno.mjs';

titulo('1. Los Azules con registro por unidad, sus puntos y sus baños');
const e = await Entorno.levantar({ base: 'camca_prueba_unidades', puerto: 8794 });
const HOY = hoyArt();
const d = e.phpJson(`
  $hoy = '${HOY}';
  Db::q("INSERT INTO cliente (nombre, provisorio, registro_por_unidad, creado_utc) VALUES ('Los Azules', 0, 1, UTC_TIMESTAMP())");
  $la = Db::insertarId();
  Db::q("INSERT INTO cliente (nombre, provisorio, creado_utc) VALUES ('Energía Lumager', 0, UTC_TIMESTAMP())");
  $lum = Db::insertarId();
  $sitio = static function (string $cod, string $nom, ?int $cli, float $lat, float $lon): int {
    Db::q("INSERT INTO sitio (codigo, nombre, cliente_id, lat, lon, radio_m, permanencia_seg, creado_utc) VALUES (:c, :n, :cl, :la, :lo, 150, 60, UTC_TIMESTAMP())",
          [':c' => $cod, ':n' => $nom, ':cl' => $cli, ':la' => $lat, ':lo' => $lon]);
    return Db::insertarId();
  };
  $km0 = $sitio('LA-KM0', 'Los Azules - Km 0', $la, -31.3925, -69.7246);
  $km22 = $sitio('LA-KM22', 'Los Azules - Km 22', $la, -31.3292, -69.9187);
  $lumS = $sitio('LUM-1', 'Energía Lumager - Tamberías', $lum, -31.4388, -69.4259);
  $base = (int) Db::col('SELECT id FROM base_operativa ORDER BY id LIMIT 1');
  $b = Recursos::altaActivos('bano', 'B-', 1, 13, $base, null)['ids'];
  Recursos::altaActivos('bano', 'X-', 1, 1, $base, null);   // X-001: otro «1», para la ambigüedad
  foreach ([3, 4, 5, 6] as $i) Recursos::mover($b[$i], $km0, null, 'instalación', null);   // B-004..B-007 en Km 0
  foreach ([7, 8] as $i) Recursos::mover($b[$i], $km22, null, 'instalación', null);         // B-008, B-009 en Km 22
  Db::q("INSERT INTO usuario (nombre, rol, activo, creado_utc) VALUES ('Leo Díaz', 'chofer', 1, UTC_TIMESTAMP())");
  $uLeo = Db::insertarId();
  $per = Recursos::altaPersona(['nombre' => 'Leo Díaz', 'dni' => '35999888', 'rol_operativo' => 'chofer', 'usuario_id' => $uLeo], null)['id'];
  $cu = Recursos::crearCuadrilla('Sur', null)['id'];
  Recursos::agregarMiembro($cu, $per, null);
  $v = Recursos::altaVehiculo(['patente' => 'AH649FI'], null)['id'];
  $A = Asignacion::crearCampana(['nombre' => 'Los Azules — octubre', 'cliente_id' => $la, 'sitio_id' => $km0, 'desde' => $hoy, 'hasta' => $hoy,
                                 'cuadrilla_id' => $cu, 'vehiculo_id' => $v, 'activos' => [$b[12]]], null);
  $ruta = (int) Db::col('SELECT id FROM ruta_plantilla ORDER BY id LIMIT 1');
  Db::q("INSERT INTO jornada (fecha, ruta_id, chofer_id, estado, creado_utc) VALUES (:f, :r, :c, 'planificada', UTC_TIMESTAMP())", [':f' => $hoy, ':r' => $ruta, ':c' => $uLeo]);
  echo json_encode(['J' => $A['jornadas'][0], 'JR' => Db::insertarId(), 'km0' => $km0, 'km22' => $km22, 'lum' => $lumS, 'uLeo' => $uLeo,
                    'tok' => Sesion::crear($uLeo, 'chofer')['token'],
                    'b' => array_combine(array_map(static fn($id) => Db::col('SELECT identificador FROM activo WHERE id = :a', [':a' => $id]), $b), $b)]);`);
ok(d.J > 0, 'una campaña de hoy con su parada en Km 0; B-004..B-007 en Km 0, B-008 y B-009 en Km 22, B-013 reservado, y un X-001');

const ev = (tipo, jornada, orden, datos) => ({ uuid: randomUUID(), tipo, jornada_id: jornada, parada_orden: orden, ronda: 0, ocurrido_ms: Date.now(), datos });
const lote = (eventos) => e.api('POST', '/sync/lote', d.tok, { eventos });
const q = (sql) => e.phpJson(`echo json_encode(Db::todas(${JSON.stringify(sql)}));`);

titulo('2. Un punto agregado en el campo');
const turno = randomUUID();
let r = await lote([ev('turno_iniciado', d.J, null, { turno_uuid: turno, turno: 'manana' })]);
const agregada = ev('parada_agregada', d.J, 2, { sitio_id: d.km22 });
r = await lote([agregada]);
let p2 = q(`SELECT orden, sitio_id, agregada, cantidad_plan, estado FROM parada_ejecucion WHERE jornada_id = ${d.J} AND orden = 2`)[0];
ok((r.datos?.aceptados ?? []).length === 1 && Number(p2?.agregada) === 1 && Number(p2.sitio_id) === d.km22 && Number(p2.cantidad_plan) === 0,
   'Km 22 entra como parada 2, agregada y sin plan');
r = await lote([ev('parada_agregada', d.J, 2, { sitio_id: d.km22 })]);
ok((r.datos?.duplicados ?? []).length === 1, 'el mismo punto otra vez (otro uuid): duplicado');
r = await lote([{ ...ev('parada_agregada', d.J, 2, { sitio_id: d.lum }), ronda: 1 }]);
ok(r.datos?.rechazados?.[0]?.codigo === 'ORDEN_OCUPADO', 'otro punto con el mismo número: rechazado diciendo cuál está', r.datos?.rechazados?.[0]?.motivo);
r = await lote([ev('parada_agregada', d.JR, 50, { sitio_id: d.lum })]);
ok(r.datos?.rechazados?.[0]?.codigo === 'PARADA_NO_APLICA', 'en una ruta planificada no se agregan puntos', r.datos?.rechazados?.[0]?.motivo);

titulo('3. Baños y desagotes, y el número contra el inventario');
const sv = (datos) => ev('servicio_registrado', d.J, null, { parada_orden: 2, turno_uuid: turno, ronda: 0, servicio_uuid: randomUUID(), ...datos });
const s8 = sv({ tipo: 'limpieza', numero: '08', lat: -31.3292, lon: -69.9187, precision_m: 6, fotos: [{ uuid: randomUUID(), categoria: 'exterior' }, { uuid: randomUUID(), categoria: 'interior' }] });
const s13 = sv({ tipo: 'limpieza', numero: '13' });
const s1 = sv({ tipo: 'limpieza', numero: '1' });
const s99 = sv({ tipo: 'limpieza', numero: '99' });
const sd = sv({ tipo: 'desagote', litros: 850 });
r = await lote([s8, s13, s1, s99, sd]);
ok((r.datos?.aceptados ?? []).length === 5, 'cuatro baños y un desagote', (r.datos?.aceptados ?? []).length + ' aceptados');
const fila = (s) => q(`SELECT su.numero, a.identificador, su.fuera_inventario, su.litros, su.turno_uuid, su.fotos_esperadas, su.lat FROM servicio_unidad su LEFT JOIN activo a ON a.id = su.activo_id WHERE su.uuid = '${s.datos.servicio_uuid}'`)[0] ?? {};
ok(fila(s8).identificador === 'B-008' && Number(fila(s8).fuera_inventario) === 0, '«08» es B-008, el que está instalado en Km 22', fila(s8).identificador);
ok(fila(s13).identificador === 'B-013', '«13» es B-013, el reservado para la campaña', fila(s13).identificador);
ok(fila(s1).identificador === null && Number(fila(s1).fuera_inventario) === 1, '«1» es ambiguo (B-001 y X-001): no se adivina, queda para conciliar');
ok(fila(s99).identificador === null && Number(fila(s99).fuera_inventario) === 1, '«99» no existe: fuera del inventario, pero el baño atendido queda registrado (S21)');
ok(Number(fila(sd).litros) === 850 && fila(sd).turno_uuid === turno, 'el desagote con sus 850 L y en el turno abierto');
ok(Number(fila(s8).fotos_esperadas) === 2 && Math.abs(Number(fila(s8).lat) + 31.3292) < 1e-4, 'el baño sabe cuántas fotos esperar y dónde estaba el teléfono');
r = await lote([s8]);
ok((r.datos?.duplicados ?? []).length === 1 && q(`SELECT COUNT(*) n FROM servicio_unidad WHERE uuid = '${s8.datos.servicio_uuid}'`)[0].n == 1, 'reenviado: una sola fila');
r = await lote([sv({ tipo: 'desagote' })]);
ok(r.datos?.rechazados?.[0]?.codigo === 'SERVICIO_INVALIDO', 'un desagote sin litros: rechazado', r.datos?.rechazados?.[0]?.motivo);
r = await lote([sv({ tipo: 'limpieza', numero: '  ' })]);
ok(r.datos?.rechazados?.[0]?.codigo === 'SERVICIO_INVALIDO', 'un baño sin número: rechazado', r.datos?.rechazados?.[0]?.motivo);
r = await lote([sv({ tipo: 'limpieza', numero: '5', parada_orden: 7 })]);
ok(r.datos?.rechazados?.[0]?.codigo === 'PARADA_DESCONOCIDA', 'de una parada que no llegó: rechazado, el teléfono lo reintenta', r.datos?.rechazados?.[0]?.motivo);

titulo('4. Las fotos quedan con su baño');
const jpeg = Buffer.concat([Buffer.from([0xff, 0xd8, 0xff, 0xe0]), Buffer.alloc(2000, 7), Buffer.from([0xff, 0xd9])]);
const subir = async (uuid, servicio, categoria) => {
  const res = await fetch(e.url + '/api/v1/sync/adjunto', {
    method: 'POST', body: jpeg,
    headers: { Authorization: 'Bearer ' + d.tok, 'Content-Type': 'application/octet-stream',
      'X-Camca-Adjunto': JSON.stringify({ uuid, tipo: 'foto', bytes: jpeg.length, offset: 0, sha256: createHash('sha256').update(jpeg).digest('hex'),
        jornada_id: d.J, parada_orden: 2, servicio_uuid: servicio, categoria }) },
  });
  return res.status;
};
ok(await subir(s8.datos.fotos[0].uuid, s8.datos.servicio_uuid, 'exterior') === 200 && await subir(s8.datos.fotos[1].uuid, s8.datos.servicio_uuid, 'interior') === 200, 'suben las dos fotos de B-008');
const fotos8 = q(`SELECT categoria, mime FROM evidencia WHERE servicio_uuid = '${s8.datos.servicio_uuid}' AND completa = 1 ORDER BY categoria`);
ok(fotos8.map((x) => x.categoria).join(',') === 'exterior,interior' && fotos8.every((x) => x.mime === 'image/jpeg'), 'atadas al baño, con su categoría y como JPEG');
r = await lote([ev('parada_cerrada', d.J, 2, { cantidad_real: 4, origen: 'manual', turno_uuid: turno })]);
const dia = (await e.api('GET', '/dia', d.tok)).datos.jornadas.find((j) => j.id === d.J);
const pd = dia.paradas.find((p) => p.orden === 2);
ok(pd.registro_por_unidad === true && pd.agregada === true && pd.servicios.length === 5, 'la hoja de ruta trae la parada agregada con sus cinco servicios');
ok(pd.servicios.find((x) => x.numero === '08')?.fotos === 2, 'y el baño 08 con sus 2 fotos');
const p1 = dia.paradas.find((p) => p.orden === 1);
ok(p1.unidades.map((u) => u.identificador).join(',') === 'B-004,B-005,B-006,B-007,B-013', 'en Km 0 ofrece los baños instalados y el reservado', p1.unidades.map((u) => u.identificador).join(','));
ok(dia.agregar_paradas === true && (await e.api('GET', '/dia', d.tok)).datos.puntos[0].nombre.startsWith('Los Azules'), 'se pueden agregar puntos, primero los de Los Azules');
const tSup = e.phpJson(`Db::q("INSERT INTO usuario (nombre, email, rol, activo, creado_utc) VALUES ('Coord', 'c@x.test', 'supervisor', 1, UTC_TIMESTAMP())"); echo json_encode(['t' => Sesion::crear(Db::insertarId(), 'supervisor')['token']]);`).t;
const des = (await e.api('GET', `/desvios?desde=${HOY}&hasta=${HOY}`, tSup)).datos;
ok(!(des?.desvios ?? []).some((x) => x.parada_id && x.orden === 2 && x.jornada_id === d.J && x.tipo === 'cantidad_distinta'),
   'la parada agregada no sale como «cantidad distinta» (0 planificados contra 4)');

titulo('5. Reabrir anula, y un servicio viejo no revive');
r = await lote([ev('parada_reabierta', d.J, 2, {})]);
ok(q(`SELECT COUNT(*) n FROM servicio_unidad WHERE parada_id = (SELECT id FROM parada_ejecucion WHERE jornada_id = ${d.J} AND orden = 2) AND estado = 'vigente'`)[0].n == 0,
   'al reabrir la parada, sus servicios quedan anulados');
const viejo = sv({ tipo: 'limpieza', numero: '09', ronda: 0 });
r = await lote([viejo]);
ok((r.datos?.aceptados ?? []).length === 1 && q(`SELECT COUNT(*) n FROM servicio_unidad WHERE uuid = '${viejo.datos.servicio_uuid}'`)[0].n == 0,
   'uno del cierre anterior que llega tarde se guarda como evento pero no revive');
const nuevo = sv({ tipo: 'limpieza', numero: '09', ronda: 1 });
await lote([nuevo]);
ok(fila(nuevo).identificador === 'B-009', 'el del cierre nuevo sí entra');

titulo('6. El teléfono, sin señal');
// Una foto de verdad: el teléfono la reescala y la sella.
const fotoArchivo = path.join(e.PRIV, 'banio.png');
e.phpCodigo(`$i = imagecreatetruecolor(1600, 1200); imagefill($i, 0, 0, imagecolorallocate($i, 40, 140, 70)); imagepng($i, '${fotoArchivo.split(path.sep).join('/')}');`);
ok(fs.existsSync(fotoArchivo), 'una foto de prueba de 1600×1200');
const chromium = await cargarChromium();
const navegador = await chromium.launch();
const { ctx, page, errores } = await telefono(navegador, { geolocation: { latitude: -31.3925, longitude: -69.7246, accuracy: 6 } });
await e.activar(page, e.codigoPara(d.uLeo, 'VN1DAD0'));
await page.waitForSelector('#turno:not([hidden])', { timeout: 15000 });
await ctx.setOffline(true);
await page.evaluate(() => window.dispatchEvent(new Event('offline')));
// La mañana la abrió este mismo chofer en la sección 2 y sigue abierta: el
// teléfono la toma del servidor y se sigue cargando en ella.
const turnoTel = await page.textContent('#turno-nombre');
ok(!(await page.isHidden('#turno-abierto')) && turnoTel === 'Turno mañana', 'el teléfono toma el turno mañana que sigue abierto en el servidor', turnoTel);

const foto = async (selector) => {
  const [chooser] = await Promise.all([page.waitForEvent('filechooser'), page.click(selector)]);
  await chooser.setFiles(fotoArchivo);
  await page.waitForFunction((sel) => document.querySelector(sel)?.dataset.tiene === '1', selector, { timeout: 10000 });
};
await page.click('.parada[data-orden="1"] [data-accion="hecha"]');
await page.waitForSelector('#dialogo:not([hidden])');
const modo = await page.evaluate(() => ({ unidades: !document.getElementById('dlg-unidades').hidden, cantidad: !document.getElementById('dlg-cantidad-campo').hidden }));
ok(modo.unidades && !modo.cantidad, 'en Km 0 (Los Azules) el diálogo pide baño por baño, no una cantidad');
await page.click('#dlg-confirmar');
ok(/al menos un baño/.test(await page.textContent('#dlg-error')), 'vacío no confirma', await page.textContent('#dlg-error'));
await page.click('#dlg-agregar-banio');
await page.fill('.unidad-numero', '4');
await page.click('#dlg-confirmar');
ok(/le falta la foto por fuera/.test(await page.textContent('#dlg-error')), 'sin fotos no confirma', await page.textContent('#dlg-error'));
await foto('.unidad-foto[data-cat="exterior"]');
ok(true, 'saca la foto por fuera');

// El sistema mata el navegador a mitad del baño.
await page.reload({ waitUntil: 'load' });
await page.waitForSelector('#turno:not([hidden])', { timeout: 15000 });
await page.click('.parada[data-orden="1"] [data-accion="hecha"]');
await page.waitForSelector('#dialogo:not([hidden])');
await page.waitForSelector('#dlg-unidades-recuperado:not([hidden])', { timeout: 5000 });
const rec = await page.evaluate(() => ({
  numero: document.querySelector('.unidad-numero')?.value,
  exterior: document.querySelector('.unidad-foto[data-cat="exterior"]')?.dataset.tiene,
}));
ok(rec.numero === '4' && rec.exterior === '1', 'al volver, el borrador está entero: el número y la foto por fuera', JSON.stringify(rec));
await foto('.unidad-foto[data-cat="interior"]');
await page.click('#dlg-agregar-desagote');
await page.fill('.unidad-litros', '850');
await page.click('#dlg-confirmar');
await page.waitForSelector('#dialogo', { state: 'hidden' });
const tarjeta = await page.textContent('.parada[data-orden="1"] .parada-servicios');
ok(/Baño 4/.test(tarjeta) && /Desagote 850 L/.test(tarjeta), 'la tarjeta muestra lo cargado', tarjeta.trim());

await page.click('#btn-agregar-punto');
await page.fill('#pto-buscar', 'Lumager');
await page.click('#pto-lista .punto-op');
await page.waitForSelector('.parada[data-orden="3"]');
await page.click('.parada[data-orden="3"] [data-accion="hecha"]');
await page.waitForSelector('#dialogo:not([hidden])');
const modo3 = await page.evaluate(() => !document.getElementById('dlg-cantidad-campo').hidden && document.getElementById('dlg-unidades').hidden);
ok(modo3, 'un punto agregado de otro cliente (Lumager) se cierra con la cantidad, como siempre');
await page.fill('#dlg-cantidad', '2');
await page.click('#dlg-confirmar');
await page.waitForSelector('#dialogo', { state: 'hidden' });
const cola = await page.evaluate(async () => {
  const c = await import('/app/js/cola.js');
  return { ev: (await c.pendientes()).map((x) => x.tipo), ad: (await c.adjuntosPendientes()).map((a) => a.categoria + ':' + (a.servicio_uuid ? 'baño' : '-') + ':' + a.mime) };
});
ok(cola.ev.filter((t) => t === 'servicio_registrado').length === 2 && cola.ev.includes('parada_agregada'), 'en la cola: los dos servicios, el punto y los cierres', cola.ev.join(', '));
ok([...cola.ad].sort().join(' ') === 'exterior:baño:image/jpeg interior:baño:image/jpeg', 'y las dos fotos, en JPEG y atadas al baño', cola.ad.join(' '));

titulo('7. Vuelve la señal');
await ctx.setOffline(false);
for (let i = 0; i < 3; i++) {
  await page.evaluate(async () => { const { sincronizarAhora } = await import('/app/js/sync.js'); await sincronizarAhora().catch(() => {}); });
  await esperar(800);
}
const srv = q(`SELECT pe.orden, pe.estado, pe.cantidad_real, pe.agregada, s.nombre FROM parada_ejecucion pe JOIN sitio s ON s.id = pe.sitio_id WHERE pe.jornada_id = ${d.J} AND pe.orden IN (1, 3) ORDER BY pe.orden`);
ok(srv[0]?.estado === 'ejecutada' && Number(srv[0].cantidad_real) === 1, 'Km 0 hecha, con 1 baño', JSON.stringify(srv[0]));
ok(srv[1]?.estado === 'ejecutada' && Number(srv[1].agregada) === 1 && Number(srv[1].cantidad_real) === 2 && /Lumager/.test(srv[1].nombre), 'Lumager agregada y hecha con 2', JSON.stringify(srv[1]));
const s4 = q(`SELECT su.tipo, su.numero, a.identificador, su.litros, (SELECT GROUP_CONCAT(e.categoria ORDER BY e.categoria) FROM evidencia e WHERE e.servicio_uuid = su.uuid AND e.completa = 1 AND e.mime = 'image/jpeg') AS fotos
               FROM servicio_unidad su LEFT JOIN activo a ON a.id = su.activo_id JOIN parada_ejecucion pe ON pe.id = su.parada_id WHERE pe.jornada_id = ${d.J} AND pe.orden = 1 ORDER BY su.tipo = 'desagote'`);
ok(s4[0]?.identificador === 'B-004' && s4[0].fotos === 'exterior,interior', 'el baño 4 es B-004, con su foto por fuera y por dentro en el servidor', JSON.stringify(s4[0]));
ok(s4[1]?.tipo === 'desagote' && Number(s4[1].litros) === 850, 'y el desagote de 850 L', JSON.stringify(s4[1]));
const quedan = await page.evaluate(async () => (await import('/app/js/cola.js')).cuantosPendientes());
ok(quedan.total === 0, 'la cola queda vacía', String(quedan.total));
ok(errores.length === 0, 'cero errores de JavaScript y cero diálogos nativos', errores.slice(0, 3).join(' | '));
await navegador.close();

await fin(e, 'SERVICIO POR UNIDAD (FJ.6)');
