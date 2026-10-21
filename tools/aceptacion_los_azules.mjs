// ============================================================
// Aceptación de punta a punta de Los Azules. Fase 5, paso FJ.16.
//
// Un día de campaña entero, con lo que hace cada persona, en Chromium contra
// servidor y base reales:
//
//   el chofer, en el teléfono y SIN SEÑAL: abre el turno con el odómetro,
//     registra baño por baño con sus dos fotos y un desagote, agrega un punto
//     que no estaba planificado, cierra el turno con la llegada y el
//     combustible, y cierra el día. Vuelve la señal y todo llega.
//   la oficina: verifica, emite los remitos, registra la descarga en planta,
//     ve el día en «Campañas» con sus fotos, vincula el número que no estaba
//     en el inventario y emite la certificación del mes.
//   el cliente: ve en su portal los baños del día y la certificación.
//
// Y al final, que los papeles digan lo mismo: el informe del turno, los
// remitos y la certificación.
//
// Uso:
//   npm run build
//   CAMCA_PRIV=/ruta/a/camca_priv node tools/aceptacion_los_azules.mjs
// ============================================================

import fs from 'node:fs';
import path from 'node:path';
import { Entorno, ok, titulo, fin, cargarChromium, telefono, esperar, hoyArt } from './_entorno.mjs';

titulo('1. Los Azules en la plataforma: puntos, baños, campaña, planta y accesos');
const e = await Entorno.levantar({ base: 'camca_aceptacion_los_azules', puerto: 8814 });
const HOY = hoyArt();
const d = e.phpJson(`
  $hoy = '${HOY}';
  Db::q("INSERT INTO cliente (nombre, provisorio, registro_por_unidad, creado_utc) VALUES ('Los Azules', 0, 1, UTC_TIMESTAMP())"); $cli = Db::insertarId();
  $sitio = static function (string $n, string $c, float $lat, float $lon) use ($cli): int {
    Db::q("INSERT INTO sitio (codigo, nombre, cliente_id, lat, lon, radio_m, permanencia_seg, creado_utc) VALUES (:c, :n, :cl, :la, :lo, 150, 60, UTC_TIMESTAMP())",
          [':c' => $c, ':n' => $n, ':cl' => $cli, ':la' => $lat, ':lo' => $lon]);
    return Db::insertarId();
  };
  $km0 = $sitio('Los Azules - Km 0', 'LA-KM0', -31.3925, -69.7246);
  $predio = $sitio('Los Azules - Predio Calingasta', 'LA-PRE', -31.3300, -69.4200);
  $base = (int) Db::col('SELECT id FROM base_operativa ORDER BY id LIMIT 1');
  $b = Recursos::altaActivos('bano', 'B-', 1, 13, $base, null)['ids'];
  Recursos::mover($b[3], $km0, null, 'instalación', null);
  Recursos::mover($b[9], $predio, null, 'instalación', null);
  Db::q("INSERT INTO usuario (nombre, rol, activo, creado_utc) VALUES ('Leandro Alvarez', 'chofer', 1, UTC_TIMESTAMP())"); $leo = Db::insertarId();
  $p = Recursos::altaPersona(['nombre' => 'Leandro Alvarez', 'dni' => '35999888', 'rol_operativo' => 'chofer', 'usuario_id' => $leo], null)['id'];
  $c = Recursos::crearCuadrilla('Los Azules', null)['id']; Recursos::agregarMiembro($c, $p, null);
  $v = Recursos::altaVehiculo(['patente' => 'AH649FI'], null)['id'];
  $A = Asignacion::crearCampana(['nombre' => 'Los Azules — mantenimiento', 'cliente_id' => $cli, 'sitio_id' => $km0, 'desde' => $hoy, 'hasta' => $hoy, 'cuadrilla_id' => $c, 'vehiculo_id' => $v], null);
  $planta = Ambiental::guardarPlanta(['nombre' => 'Planta de tratamiento de prueba', 'habilitacion' => 'H-0001', 'habilitacion_vence' => '2099-12-31'], null)['id'];
  Db::q("INSERT INTO usuario (nombre, email, rol, pass_hash, activo, creado_utc) VALUES ('Coordinación', 'coord@camca.test', 'supervisor', :h, 1, UTC_TIMESTAMP())",
        [':h' => password_hash('clave-de-prueba-12', PASSWORD_BCRYPT)]);
  $uSup = Db::insertarId();
  $acc = Cliente::crearAcceso($cli, 'Obra Los Azules', 'obra@azules.test', null);
  echo json_encode(['J' => $A['jornadas'][0], 'cli' => $cli, 'leo' => $leo, 'v' => $v, 'planta' => $planta, 'base' => $base, 'clave' => $acc['clave'],
                    'tSup' => Sesion::crear($uSup, 'supervisor')['token']]);`);
ok(d.J, 'la campaña de hoy con su jornada, Km 0 planificado y los baños B-001 a B-013');
const q = (sql) => e.phpJson(`echo json_encode(Db::todas("${sql.replace(/"/g, '\\"')}"));`);

titulo('2. El chofer, sin señal');
const fotoArchivo = path.join(e.PRIV, 'banio.png');
e.phpCodigo(`$i = imagecreatetruecolor(1600, 1200); imagefill($i, 0, 0, imagecolorallocate($i, 40, 140, 70)); imagepng($i, '${fotoArchivo.split(path.sep).join('/')}');`);
const chromium = await cargarChromium();
const navegador = await chromium.launch();
const tel = await telefono(navegador, { geolocation: { latitude: -31.3925, longitude: -69.7246, accuracy: 6 } });
const page = tel.page;
await e.activar(page, e.codigoPara(d.leo, 'ACEPTA1'));
await page.waitForSelector('#turno-odo:not([hidden])', { timeout: 15000 });
await tel.ctx.setOffline(true);
await page.evaluate(() => window.dispatchEvent(new Event('offline')));
await page.fill('#turno-km-inicio', '51.763');
await page.click('#btn-abrir-turno');
await page.waitForSelector('#turno-abierto:not([hidden])');
ok(/Salida: 51\.763 km/.test(await page.textContent('#turno-odo-dato')), 'abre el turno con la salida del tablero: 51.763 km');

const foto = async (unidad, cat) => {
  const boton = unidad.locator('.unidad-foto[data-cat="' + cat + '"]');
  const [chooser] = await Promise.all([page.waitForEvent('filechooser'), boton.click()]);
  await chooser.setFiles(fotoArchivo);
  await page.waitForFunction(([i, c]) => document.querySelectorAll('.unidad')[i]?.querySelector('.unidad-foto[data-cat="' + c + '"]')?.dataset.tiene === '1',
    [await page.locator('.unidad').count() - 1, cat], { timeout: 10000 });
};
const banio = async (numero) => {
  await page.click('#dlg-agregar-banio');
  const u = page.locator('.unidad').last();
  await u.locator('.unidad-numero').fill(numero);
  await foto(u, 'exterior');
  await foto(u, 'interior');
};
await page.click('.parada[data-orden="1"] [data-accion="hecha"]');
await page.waitForSelector('#dialogo:not([hidden])');
await banio('4');
await banio('99');
await page.click('#dlg-agregar-desagote');
await page.locator('.unidad-litros').last().fill('850');
await page.click('#dlg-confirmar');
await page.waitForSelector('#dialogo', { state: 'hidden' });
const tarjetaKm0 = (await page.textContent('.parada[data-orden="1"] .parada-servicios')).trim();
ok(/Baños 4, 99/.test(tarjetaKm0) && /Desagote 850 L/.test(tarjetaKm0), 'Km 0: el baño 4 y el 99 con sus dos fotos cada uno, y un desagote de 850 L', tarjetaKm0);

await page.click('#btn-agregar-punto');
await page.fill('#pto-buscar', 'Predio');
await page.click('#pto-lista .punto-op');
await page.waitForSelector('.parada[data-orden="2"]');
await page.click('.parada[data-orden="2"] [data-accion="hecha"]');
await page.waitForSelector('#dialogo:not([hidden])');
await banio('10');
await page.click('#dlg-confirmar');
await page.waitForSelector('#dialogo', { state: 'hidden' });
ok(true, 'agrega el Predio Calingasta, que no estaba planificado, y registra el baño 10');

await page.click('#btn-cerrar-turno');
await page.waitForSelector('#dialogo-turno:not([hidden])');
await page.click('[data-ultimo="si"]');
await page.waitForSelector('#trn-odo:not([hidden])');
await page.fill('#trn-km-fin', '51.842');
await page.click('[data-combustible="si"]');
await page.fill('#trn-litros', '85,5');
await page.fill('#trn-comb-lugar', 'YPF Calingasta');
await page.click('#trn-confirmar');
await page.waitForSelector('#dialogo-turno', { state: 'hidden' });
ok(/Recorrido: 79 km/.test(await page.textContent('#turno-odo-dato')), 'cierra el turno: llegada 51.842 km (79 km) y 85,5 L de combustible');
await page.waitForSelector('#dialogo-informe:not([hidden])');
ok(/Sin señal/.test(await page.textContent('#inf-estado')), 'el informe del turno espera la señal, sin perder nada');
await page.click('#inf-cerrar');
await page.click('#btn-cerrar');
await esperar(300);
const cola = await page.evaluate(async () => (await import('/app/js/cola.js')).cuantosPendientes());
ok(cola.total > 0, 'cierra el día: todo queda en la cola del teléfono', JSON.stringify(cola));

titulo('3. Vuelve la señal');
await tel.ctx.setOffline(false);
// Diecinueve cosas, seis de ellas fotos: con la máquina cargada (la batería
// integral) cuatro segundos no alcanzaban. Se espera a que se vacíe, con tope.
for (let i = 0; i < 30; i++) {
  await page.evaluate(async () => { const { sincronizarAhora } = await import('/app/js/sync.js'); await sincronizarAhora().catch(() => {}); });
  if ((await page.evaluate(async () => (await import('/app/js/cola.js')).cuantosPendientes())).total === 0) break;
  await esperar(700);
}
ok((await page.evaluate(async () => (await import('/app/js/cola.js')).cuantosPendientes())).total === 0, 'la cola queda vacía');
const srv = q(`SELECT su.tipo, su.numero, su.litros, su.fuera_inventario, s.nombre AS sitio,
  (SELECT COUNT(*) FROM evidencia e WHERE e.servicio_uuid = su.uuid AND e.completa = 1 AND e.mime = 'image/jpeg') AS fotos
  FROM servicio_unidad su JOIN parada_ejecucion pe ON pe.id = su.parada_id JOIN sitio s ON s.id = pe.sitio_id WHERE su.jornada_id = ${d.J} ORDER BY su.hora_utc, su.id`);
ok(srv.map((x) => (x.numero ?? 'D' + x.litros) + ':' + x.fotos).join(' ') === '4:2 99:2 D850:0 10:2', 'en el servidor: los tres baños con sus dos fotos en JPEG y el desagote', srv.map((x) => (x.numero ?? 'D' + x.litros) + ':' + x.fotos).join(' '));
ok(Number(srv[1].fuera_inventario) === 1, 'el 99 no está en el inventario: queda para conciliar');
const jor = q(`SELECT estado, km_odo, km_fuente FROM jornada WHERE id = ${d.J}`)[0];
ok(['cerrada', 'cerrada_confirmada'].includes(jor.estado) && Number(jor.km_odo) === 79 && jor.km_fuente === 'declarado', 'la jornada cerrada, con 79 km declarados', JSON.stringify(jor));
ok(q(`SELECT litros FROM carga_combustible WHERE vehiculo_id = ${d.v}`).map((x) => Number(x.litros)).join() === '85.5', 'y la carga de 85,5 L en AH649FI');

titulo('4. La oficina: verifica, emite los remitos y registra la descarga');
const paradas = q(`SELECT id, orden FROM parada_ejecucion WHERE jornada_id = ${d.J} ORDER BY orden`);
const remitos = [];
for (const p of paradas) {
  let r = await e.api('POST', '/trabajo/mover', d.tSup, { parada_id: Number(p.id), hacia: 'verificado' });
  ok(r.estado === 200, 'verifica la parada ' + p.orden, 'HTTP ' + r.estado + ' ' + (r.json?.error?.mensaje ?? ''));
  r = await e.api('POST', '/remito', d.tSup, { parada_id: Number(p.id) });
  ok(r.estado === 201, 'emite su remito: ' + (r.datos?.numero ?? '—'), r.json?.error?.mensaje ?? '');
  remitos.push(r.datos?.numero);
}
let r = await e.api('POST', '/ambiental/descarga', d.tSup, { fecha: HOY, planta_id: d.planta, vehiculo_id: d.v, litros: 1800, manifiesto: 'M-10472', jornadas: [d.J] });
ok(r.estado === 200 || r.estado === 201, 'registra la descarga en planta con el manifiesto M-10472', 'HTTP ' + r.estado + ' ' + (r.json?.error?.mensaje ?? ''));
const b99 = e.phpJson(`echo json_encode(['id' => Recursos::altaActivos('bano', 'B-', 99, 99, ${d.base}, null)['ids'][0]]);`).id;
ok(b99, 'y da de alta el baño B-099, que faltaba en el inventario');

titulo('5. La oficina, en «Campañas»');
const ofi = await navegador.newContext({ viewport: { width: 1280, height: 900 } });
const panel = await ofi.newPage();
const erroresPanel = [];
panel.on('pageerror', (er) => erroresPanel.push(er.message.slice(0, 200)));
panel.on('dialog', async (x) => { erroresPanel.push('DIÁLOGO NATIVO: ' + x.message()); await x.dismiss(); });
await panel.goto(e.url + '/app/', { waitUntil: 'load' });
await panel.waitForSelector('#btn-modo', { state: 'visible', timeout: 10000 });
if (await panel.isHidden('#pantalla-oficina')) await panel.click('#btn-modo');
await panel.fill('#email', 'coord@camca.test');
await panel.fill('#clave', 'clave-de-prueba-12');
await panel.click('#form-oficina button[type=submit]');
await panel.waitForURL('**/app/supervisor/**', { timeout: 15000 });
await panel.click('.pestana[data-vista="campanas"]');
await panel.waitForSelector('#cmp-dia .cmp-jornada', { timeout: 15000 });
const dia = await panel.innerText('#cmp-dia');
ok(/79 km declarados/.test(dia) && /85,5 L \(YPF Calingasta\)/.test(dia) && /Mañana|Tarde|Noche/.test(dia), 'el día: el turno, 79 km declarados y el combustible');
await panel.click('#cmp-dia button[data-cmp="fotos"]');
await panel.waitForFunction(() => [...document.querySelectorAll('.cmp-galeria img')].filter((i) => i.complete && i.naturalWidth > 0).length === 6, null, { timeout: 20000 });
ok(true, 'la galería abre las seis fotos de los tres baños');
await panel.waitForSelector('#cmp-fuera tr[data-servicio]');
const uuid99 = await panel.getAttribute('#cmp-fuera tr[data-servicio]', 'data-servicio');
ok(await panel.inputValue('#cmp-eq-' + uuid99) === String(b99), 'el 99 ofrece B-099, el único con ese número');
await panel.click('#cmp-fuera button[data-cmp="conciliar"]');
await panel.waitForFunction(() => /No hay números pendientes/.test(document.getElementById('cmp-fuera').textContent));
ok(true, 'lo vincula y no queda ninguno pendiente');
await panel.waitForSelector('#cmp-cert-cliente');
await panel.fill('#cmp-cert-mes', HOY.slice(0, 7));
await panel.click('button[data-cmp="cert-emitir"]');
await panel.click('button[data-cmp="cert-confirmar"]', { timeout: 15000 });   // FC.2: se confirma lo que se vio
await panel.waitForFunction(() => /Emitida la CERT-A-000001/.test(document.getElementById('cmp-cert-estado')?.textContent ?? ''), null, { timeout: 15000 });
ok(true, 'emite la certificación del mes: CERT-A-000001');
ok(erroresPanel.length === 0, 'el panel sin errores de JavaScript ni diálogos nativos', erroresPanel.slice(0, 3).join(' | '));

titulo('6. Los papeles dicen lo mismo');
const cert = (await e.api('GET', '/certificacion-mensual/1', d.tSup)).datos;
const det = cert?.datos?.detalle ?? [];
ok(cert?.datos?.totales?.limpiezas === 2 && cert.datos.totales.banios === 3 && cert.datos.totales.desagotes === 1 && cert.datos.totales.litros === 850,
   'la certificación: 2 limpiezas (3 baños) y 1 desagote de 850 L', JSON.stringify(cert?.datos?.totales));
ok(det.find((x) => x.actividad === 'limpieza' && /Km 0/.test(x.punto))?.detalle === 'Baños N.º 4, 99', 'Km 0 dice los baños 4 y 99');
ok(det.every((x) => remitos.includes(x.remito) && x.disposicion === 'M-10472' && x.operador === 'Leandro Alvarez'), 'cada renglón con su remito, el manifiesto de la planta y el operador',
   det.map((x) => x.remito + '/' + x.disposicion).join(' '));
ok((cert?.datos?.observaciones ?? []).every((o) => /todavía no terminó/.test(o)), 'sin observaciones (salvo que el mes sigue): nada sin remito, sin disposición ni fuera del inventario',
   (cert?.datos?.observaciones ?? []).join(' | '));
const turno = q(`SELECT uuid FROM turno WHERE jornada_id = ${d.J}`)[0].uuid;
const inf = await fetch(e.url + '/api/v1/turno/' + turno + '/informe', { headers: { Authorization: 'Bearer ' + d.tSup } });
const infTxt = Buffer.from(await inf.arrayBuffer()).toString('latin1');
ok(inf.status === 200 && (infTxt.match(/\/Subtype \/Image/g) ?? []).length === 6 && infTxt.includes('recorridos 79 km'), 'el informe del turno: las seis fotos y los 79 km');
const rem1 = (await e.api('GET', '/remito/1', d.tSup)).datos;
ok((rem1?.datos?.items ?? []).some((x) => x.detalle === 'Baños N.º 4, 99') && (rem1?.datos?.items ?? []).some((x) => x.descripcion === 'Desagote' && x.cantidad === 850),
   'el remito de Km 0: los baños 4 y 99 y el desagote de 850 L');

titulo('7. El cliente, en su portal');
const cli = await navegador.newContext({ viewport: { width: 390, height: 900 } });
const portal = await cli.newPage();
const erroresPortal = [];
portal.on('pageerror', (er) => erroresPortal.push(er.message.slice(0, 200)));
await portal.goto(e.url + '/app/', { waitUntil: 'load' });
await portal.waitForSelector('#btn-modo', { state: 'visible', timeout: 10000 });
if (await portal.isHidden('#pantalla-oficina')) await portal.click('#btn-modo');
await portal.fill('#email', 'obra@azules.test');
await portal.fill('#clave', d.clave);
await portal.click('#form-oficina button[type=submit]');
await portal.waitForURL('**/app/cliente/**', { timeout: 15000 });
await portal.waitForSelector('#portal-cert-sec:not([hidden])', { timeout: 15000 });
ok(/CERT-A-000001/.test(await portal.innerText('#portal-cert')), 've la certificación del mes');
await portal.click('#portal-unidades details summary');
const unidades = await portal.innerText('#portal-unidades');
ok(/3 baños · 1 desagote \(850 L\)/.test(unidades) && /Baño 4/.test(unidades) && /Baño 99/.test(unidades) && /Baño 10/.test(unidades), 'y los baños del día por su número');
await portal.screenshot({ path: path.join(e.PRIV, 'portal.png'), fullPage: true });
ok(erroresPortal.length === 0 && tel.errores.length === 0, 'el teléfono y el portal sin errores de JavaScript ni diálogos nativos', [...tel.errores, ...erroresPortal].slice(0, 3).join(' | '));

await navegador.close();
await fin(e, 'LOS AZULES DE PUNTA A PUNTA (FJ.16)');
