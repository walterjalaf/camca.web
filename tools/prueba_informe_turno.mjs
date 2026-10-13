// ============================================================
// El informe del turno y el detalle por unidad en el remito. Paso FJ.11.
//
// Es el PDF que hoy manda la app de Juli por WhatsApp al terminar el turno,
// ahora armado por el servidor con lo que llegó del teléfono:
//   - encabezado, chofer, camioneta, horas, odómetro, combustible y totales;
//     cada baño con su foto por fuera y por dentro; lo que no subió dice
//     «pendiente»; el desagote con sus litros;
//   - sólo lo ve el chofer de la jornada (o de su cuadrilla) y la oficina;
//   - el enlace para WhatsApp va firmado: firma mala → 404, vencido → 410;
//   - en el teléfono, «Preparar» y «Compartir» en dos toques;
//   - el remito de la parada dice qué baños y cuántos litros.
//
// Uso:
//   npm run build
//   CAMCA_PRIV=/ruta/a/camca_priv node tools/prueba_informe_turno.mjs
// ============================================================

import { randomUUID, createHash } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { Entorno, ok, titulo, fin, cargarChromium, telefono, esperar, hoyArt } from './_entorno.mjs';

titulo('1. Un turno de Los Azules con baños, fotos, un desagote, odómetro y combustible');
const e = await Entorno.levantar({ base: 'camca_prueba_informe', puerto: 8797 });
const HOY = hoyArt();
const d = e.phpJson(`
  $hoy = '${HOY}';
  Db::q("INSERT INTO cliente (nombre, provisorio, registro_por_unidad, creado_utc) VALUES ('Los Azules', 0, 1, UTC_TIMESTAMP())"); $cli = Db::insertarId();
  Db::q("INSERT INTO sitio (codigo, nombre, cliente_id, lat, lon, radio_m, permanencia_seg, creado_utc) VALUES ('LA-KM0', 'Los Azules - Km 0', :c, -31.3925, -69.7246, 150, 60, UTC_TIMESTAMP())", [':c' => $cli]);
  $km0 = Db::insertarId();
  $base = (int) Db::col('SELECT id FROM base_operativa ORDER BY id LIMIT 1');
  $b = Recursos::altaActivos('bano', 'B-', 1, 13, $base, null)['ids'];
  Recursos::mover($b[12], $km0, null, 'instalación', null);
  $u = static function (string $n): int { Db::q("INSERT INTO usuario (nombre, rol, activo, creado_utc) VALUES (:n, 'chofer', 1, UTC_TIMESTAMP())", [':n' => $n]); return Db::insertarId(); };
  $uLeo = $u('Leandro Alvarez'); $uOtro = $u('Otro chofer');
  $p = Recursos::altaPersona(['nombre' => 'Leandro Alvarez', 'dni' => '35999888', 'rol_operativo' => 'chofer', 'usuario_id' => $uLeo], null)['id'];
  $c = Recursos::crearCuadrilla('Sur', null)['id']; Recursos::agregarMiembro($c, $p, null);
  $v = Recursos::altaVehiculo(['patente' => 'AH649FI'], null)['id'];
  $A = Asignacion::crearCampana(['nombre' => 'Los Azules — octubre', 'cliente_id' => $cli, 'sitio_id' => $km0, 'desde' => $hoy, 'hasta' => $hoy, 'cuadrilla_id' => $c, 'vehiculo_id' => $v], null);
  Db::q("INSERT INTO usuario (nombre, email, rol, pass_hash, activo, creado_utc) VALUES ('Coordinación', 'c@x.test', 'supervisor', 'x', 1, UTC_TIMESTAMP())");
  $uSup = Db::insertarId();
  echo json_encode(['J' => $A['jornadas'][0], 'uLeo' => $uLeo, 'tLeo' => Sesion::crear($uLeo, 'chofer')['token'], 'tOtro' => Sesion::crear($uOtro, 'chofer')['token'],
                    'tSup' => Sesion::crear($uSup, 'supervisor')['token']]);`);

const turno = randomUUID();
const ev = (tipo, orden, datos) => ({ uuid: randomUUID(), tipo, jornada_id: d.J, parada_orden: orden, ronda: 0, ocurrido_ms: Date.now(), datos });
const t0 = Date.now() - 3 * 3600e3;
const s13 = randomUUID(), s4 = randomUUID(), s99 = randomUUID(), sd = randomUUID();
const fotos = { [s13]: ['exterior', 'interior'], [s4]: ['exterior', 'interior'], [s99]: ['exterior'] };   // a s99 le falta la de adentro
let r = await e.api('POST', '/sync/lote', d.tLeo, { eventos: [
  ev('turno_iniciado', null, { turno_uuid: turno, turno: 'manana', inicio_ms: t0 }),
  ev('odometro_declarado', null, { lectura_uuid: randomUUID(), momento: 'inicio', km: '51.763', turno_uuid: turno }),
  ev('servicio_registrado', null, { servicio_uuid: s13, parada_orden: 1, turno_uuid: turno, tipo: 'limpieza', numero: '13', lat: -31.43877, lon: -69.4259, hora_ms: t0 + 120e3, fotos: fotos[s13].map((c) => ({ uuid: randomUUID(), categoria: c })) }),
  ev('servicio_registrado', null, { servicio_uuid: s4, parada_orden: 1, turno_uuid: turno, tipo: 'limpieza', numero: '04', hora_ms: t0 + 240e3, fotos: fotos[s4].map((c) => ({ uuid: randomUUID(), categoria: c })) }),
  ev('servicio_registrado', null, { servicio_uuid: s99, parada_orden: 1, turno_uuid: turno, tipo: 'limpieza', numero: '99', hora_ms: t0 + 300e3, fotos: [{ uuid: randomUUID(), categoria: 'exterior' }, { uuid: randomUUID(), categoria: 'interior' }] }),
  ev('servicio_registrado', null, { servicio_uuid: sd, parada_orden: 1, turno_uuid: turno, tipo: 'desagote', litros: 850, hora_ms: t0 + 360e3, fotos: [] }),
  ev('parada_cerrada', 1, { cantidad_real: 3, origen: 'manual', turno_uuid: turno }),
  ev('combustible_cargado', null, { carga_uuid: randomUUID(), litros: '85,5', lugar: 'YPF Calingasta', turno_uuid: turno }),
  ev('turno_cerrado', null, { turno_uuid: turno, fin_ms: t0 + 3.4 * 3600e3, ultimo_del_dia: true }),
  ev('odometro_declarado', null, { lectura_uuid: randomUUID(), momento: 'fin', km: 51842, turno_uuid: turno }),
] });
ok((r.datos?.aceptados ?? []).length === 10, 'el teléfono mandó el turno entero', (r.datos?.aceptados ?? []).length + ' eventos' + JSON.stringify(r.datos?.rechazados ?? []));

// Fotos de verdad (JPEG), como las saca el teléfono.
const jpeg = Buffer.from(e.phpCodigo(`$i = imagecreatetruecolor(750, 1000); imagefill($i, 0, 0, imagecolorallocate($i, 40, 150, 70)); ob_start(); imagejpeg($i, null, 70); echo base64_encode(ob_get_clean());`).trim(), 'base64');
let subidas = 0;
for (const [servicio, cats] of Object.entries(fotos)) {
  for (const categoria of cats) {
    const res = await fetch(e.url + '/api/v1/sync/adjunto', { method: 'POST', body: jpeg, headers: {
      Authorization: 'Bearer ' + d.tLeo, 'Content-Type': 'application/octet-stream',
      'X-Camca-Adjunto': JSON.stringify({ uuid: randomUUID(), tipo: 'foto', bytes: jpeg.length, offset: 0, sha256: createHash('sha256').update(jpeg).digest('hex'),
        jornada_id: d.J, parada_orden: 1, servicio_uuid: servicio, categoria }) } });
    if (res.status === 200) subidas++;
  }
}
ok(subidas === 5, 'subieron 5 fotos: las dos del 13, las dos del 04 y la de afuera del 99');

titulo('2. El PDF');
const bajar = async (ruta, token) => {
  const res = await fetch(e.url + '/api/v1' + ruta, { headers: token ? { Authorization: 'Bearer ' + token } : {} });
  return { estado: res.status, tipo: res.headers.get('content-type') ?? '', b: Buffer.from(await res.arrayBuffer()) };
};
const pdf = await bajar('/turno/' + turno + '/informe', d.tLeo);
const txt = pdf.b.toString('latin1');
// Los renglones del PDF sin los escapes: adentro, «(850 L)» va como «\(850 L\)».
const textos = [...txt.matchAll(/\(((?:[^()\\]|\\.)*)\) Tj/g)].map((m) => m[1].replace(/\\(.)/g, '$1')).join('\n');
ok(pdf.estado === 200 && pdf.tipo.includes('application/pdf') && txt.startsWith('%PDF'), 'el chofer lo baja como PDF', pdf.b.length + ' bytes');
fs.writeFileSync(path.join(e.PRIV, 'informe.pdf'), pdf.b);
ok((txt.match(/\/Subtype \/Image/g) ?? []).length === 5, 'con las 5 fotos adentro', String((txt.match(/\/Subtype \/Image/g) ?? []).length));
for (const [que, frag] of [
  ['el turno y la fecha', 'Turno ma\xF1ana \x97 ' + HOY.slice(8, 10) + '/' + HOY.slice(5, 7)],
  ['el chofer', 'Leandro Alvarez'], ['la camioneta', 'AH649FI'],
  ['el odómetro del día', 'salida 51.763 km \xB7 llegada 51.842 km \xB7 recorridos 79 km'],
  ['el combustible', '85,5 L (YPF Calingasta)'],
  ['los totales', '3 ba\xF1os \xB7 1 desagote (850 L)'],
  ['cada baño con su número', 'Ba\xF1o 13 \xB7'], ['el GPS del baño', 'GPS: -31.43877, -69.42590'],
  ['el número fuera del inventario, dicho', 'n\xFAmero fuera del inventario'],
  ['el desagote', 'Desagote \xB7 850 L'],
  ['la foto que falta, como pendiente', 'Pendiente: todav\xEDa no subi\xF3'],
  ['cuántas fotos faltan', '1 todav\xEDa no subi\xF3 del tel\xE9fono: figura'],
]) ok(textos.includes(frag), 'dice ' + que);

titulo('3. Quién lo puede ver');
ok((await bajar('/turno/' + turno + '/informe', d.tOtro)).estado === 404, 'otro chofer: 404, como si no existiera');
ok((await bajar('/turno/' + turno + '/informe', d.tSup)).estado === 200, 'la oficina: sí');
ok((await bajar('/turno/' + turno + '/informe', null)).estado === 401, 'sin sesión: 401');
ok((await bajar('/turno/' + randomUUID() + '/informe', d.tLeo)).estado === 404, 'un turno que no existe: 404');

titulo('4. El enlace para WhatsApp');
r = await e.api('POST', '/turno/' + turno + '/enlace', d.tLeo, {});
const ruta = r.datos?.ruta ?? '';
ok(r.estado === 200 && /\?vence=\d+&firma=[0-9a-f]{32}$/.test(ruta) && r.datos?.dias === 7, 'el chofer pide un enlace firmado que vence en 7 días (S25)', ruta.replace(/firma=.*/, 'firma=…'));
const porEnlace = await bajar(ruta.replace('/api/v1', ''), null);
ok(porEnlace.estado === 200 && porEnlace.tipo.includes('application/pdf'), 'quien lo recibe lo abre sin sesión');
ok((await bajar(ruta.replace('/api/v1', '').replace(/firma=./, 'firma=0'), null)).estado === 404, 'con la firma tocada: 404');
ok((await bajar(ruta.replace('/api/v1', '').replace(/vence=\d+/, 'vence=9999999999'), null)).estado === 404, 'cambiando el vencimiento, la firma ya no cierra: 404');
ok((await bajar(ruta.replace('/api/v1', '').replace('vence=', 'vence[]='), null)).estado === 404 &&
   (await bajar(ruta.replace('/api/v1', '').replace('firma=', 'firma[]='), null)).estado === 404, 'con la dirección armada a mano (vence[]=, firma[]=): 404, no un error');
const viejo = e.phpJson(`echo json_encode(InformeTurno::enlace('${turno}', time() - 8 * 86400));`).ruta;
const vencido = await bajar(viejo.replace('/api/v1', ''), null);
ok(vencido.estado === 410 && /venci/.test(vencido.b.toString()), 'uno de hace 8 días: 410, y lo dice', 'HTTP ' + vencido.estado);

titulo('5. El remito dice qué baños y cuántos litros');
const parada = e.phpJson(`echo json_encode(['p' => (int) Db::col('SELECT id FROM parada_ejecucion WHERE jornada_id = ${d.J} AND orden = 1')]);`).p;
r = await e.api('POST', '/trabajo/mover', d.tSup, { parada_id: parada, hacia: 'verificado' });
ok(r.estado === 200, 'la oficina verifica la parada', 'HTTP ' + r.estado + ' ' + (r.json?.error?.mensaje ?? ''));
r = await e.api('POST', '/remito', d.tSup, { parada_id: parada });
const rem = r.datos?.id;
ok(r.estado === 201 && rem, 'y emite el remito', 'HTTP ' + r.estado + ' ' + (r.json?.error?.mensaje ?? ''));
const html = (await bajar('/remito/' + rem + '?formato=html', d.tSup)).b.toString('utf8');
ok(html.includes('Baños N.º 13, 04, 99'), 'el remito lista los baños por número');
ok(/Desagote<\/td><td class="num">850<\/td><td>litros/.test(html.replace(/\s*<div class="item-detalle">.*?<\/div>/g, '')), 'y un renglón de desagote con sus 850 litros');
const rpdfB = (await bajar('/remito/' + rem + '?formato=pdf', d.tSup)).b;
const rpdf = rpdfB.toString('latin1');
fs.writeFileSync(path.join(e.PRIV, 'remito.html'), html);
fs.writeFileSync(path.join(e.PRIV, 'remito.pdf'), rpdfB);
ok(rpdf.includes('3 ba\xF1os \xB7 Ba\xF1os N.\xBA 13, 04, 99') && rpdf.includes('(850 litros)'), 'el PDF del remito, también: los números del lado de la cantidad');
// Después de emitido, un servicio nuevo no lo cambia.
await e.api('POST', '/sync/lote', d.tLeo, { eventos: [ev('servicio_registrado', null, { servicio_uuid: randomUUID(), parada_orden: 1, turno_uuid: turno, tipo: 'limpieza', numero: '07', fotos: [] })] });
ok((await bajar('/remito/' + rem + '?formato=html', d.tSup)).b.toString('utf8') === html, 'un baño que llega después de verificar no cambia el remito (gana la oficina)');

titulo('6. En el teléfono: preparar y compartir');
const chromium = await cargarChromium();
const navegador = await chromium.launch();
const { page, errores } = await telefono(navegador);
await e.activar(page, e.codigoPara(d.uLeo, 'NF0RME1'));
await page.waitForSelector('#turnos-hechos [data-informe]', { timeout: 15000 });
await page.click('#turnos-hechos [data-informe]');
await page.waitForSelector('#dialogo-informe:not([hidden])');
ok(!(await page.isHidden('#inf-preparar')) && await page.isHidden('#inf-compartir'), 'el informe del turno: primero «Preparar»');
await page.click('#inf-preparar');
await page.waitForSelector('#inf-compartir:not([hidden])', { timeout: 20000 });
const estado = await page.textContent('#inf-estado');
ok(/Listo: \d+ kB/.test(estado) && !(await page.isDisabled('#inf-ver')), 'después, listo para compartir o ver', estado);
// En una computadora no se comparten archivos: va el enlace firmado.
await page.evaluate(() => { window.__abierto = null; const o = HTMLAnchorElement.prototype.click; HTMLAnchorElement.prototype.click = function () { window.__abierto = this.href; }; });
await page.click('#inf-compartir');
const abierto = await page.evaluate(() => window.__abierto);
ok(/^https:\/\/wa\.me\/\?text=/.test(abierto ?? '') && decodeURIComponent(abierto).includes('/api/v1/informe-turno/' + turno + '?vence='),
   'sin compartir archivos, abre WhatsApp con el enlace firmado al informe');
await page.locator('#dialogo-informe .dialogo-caja').screenshot({ path: path.join(e.PRIV, 'informe-telefono.png') });
// En un teléfono sí se comparte el archivo, y en el mismo toque: sin nada
// que esperar antes, que es lo que hacía que la app de Juli descargara el
// PDF en vez de abrir WhatsApp.
await page.evaluate(() => {
  window.__compartido = null;
  navigator.canShare = (x) => Array.isArray(x?.files);
  navigator.share = (x) => {
    window.__compartido = { activo: navigator.userActivation?.isActive ?? null, archivos: x.files.map((a) => [a.name, a.type, a.size]), texto: x.text };
    return Promise.resolve();
  };
});
await page.click('#inf-compartir');
const comp = await page.evaluate(() => window.__compartido);
ok(comp?.archivos?.length === 1 && comp.archivos[0][1] === 'application/pdf' && comp.archivos[0][2] > 10000 &&
   /^Turno_\d{4}-\d{2}-\d{2}_Mañana\.pdf$/.test(comp.archivos[0][0]) && comp.activo === true,
   'en un teléfono comparte el PDF mismo, con el toque todavía vigente', JSON.stringify(comp));
await page.waitForFunction(() => document.getElementById('inf-estado').textContent === 'Compartido.');
ok(true, 'y dice que se compartió');
ok(errores.length === 0, 'cero errores de JavaScript y cero diálogos nativos', errores.slice(0, 3).join(' | '));
await navegador.close();

await fin(e, 'INFORME DEL TURNO (FJ.11)');
