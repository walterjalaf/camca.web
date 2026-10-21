// ============================================================
// El panel de campañas de la oficina. Paso FJ.13.
//
// Lo que la oficina miraba en el PDF de Juli y en su planilla, ahora en la
// pestaña «Campañas» del panel, en Chromium contra servidor y base reales:
//   - el día: el turno, cada baño con sus dos fotos (se abren de verdad), el
//     odómetro declarado contra el GPS y el combustible;
//   - los números fuera del inventario: vincular uno lo ata a su equipo, con
//     auditoría; sin elegir equipo no se puede;
//   - el consumo de la camioneta en el mes (L/100 km);
//   - la certificación mensual: vista previa, emitir y anular con motivo,
//     sin diálogos del sistema;
//   - un chofer no entra (403);
//   - el parque de baños (FC.6): cargar diciendo antes cómo queda el punto,
//     un doble clic o una respuesta perdida no cargan dos veces, anular y
//     corregir en la página, a 390 px, y el día argentino a las 23:30.
//
// Uso:
//   npm run build
//   CAMCA_PRIV=/ruta/a/camca_priv node tools/prueba_panel_campanas.mjs
// ============================================================

import { randomUUID, createHash } from 'node:crypto';
import path from 'node:path';
import { Entorno, ok, titulo, fin, cargarChromium, hoyArt } from './_entorno.mjs';

titulo('1. Un día de Los Azules, cargado desde el teléfono');
const e = await Entorno.levantar({ base: 'camca_prueba_panel_campanas', puerto: 8798 });
const HOY = hoyArt();
const d = e.phpJson(`
  $hoy = '${HOY}';
  Db::q("INSERT INTO cliente (nombre, provisorio, registro_por_unidad, creado_utc) VALUES ('Los Azules', 0, 1, UTC_TIMESTAMP())"); $cli = Db::insertarId();
  Db::q("INSERT INTO sitio (codigo, nombre, cliente_id, lat, lon, radio_m, permanencia_seg, creado_utc) VALUES ('LA-KM0', 'Los Azules - Km 0', :c, -31.3925, -69.7246, 150, 60, UTC_TIMESTAMP())", [':c' => $cli]);
  $km0 = Db::insertarId();
  $base = (int) Db::col('SELECT id FROM base_operativa ORDER BY id LIMIT 1');
  $b = Recursos::altaActivos('bano', 'B-', 1, 13, $base, null)['ids'];
  Recursos::mover($b[12], $km0, null, 'instalación', null);
  // Dos baños con el 5 pintado: el teléfono no puede elegir solo.
  $c5 = Recursos::altaActivos('bano', 'C-', 5, 5, $base, null)['ids'][0];
  $u = static function (string $n): int { Db::q("INSERT INTO usuario (nombre, rol, activo, creado_utc) VALUES (:n, 'chofer', 1, UTC_TIMESTAMP())", [':n' => $n]); return Db::insertarId(); };
  $uLeo = $u('Leandro Prueba');
  $p = Recursos::altaPersona(['nombre' => 'Leandro Prueba', 'dni' => '35999888', 'rol_operativo' => 'chofer', 'usuario_id' => $uLeo], null)['id'];
  $c = Recursos::crearCuadrilla('Sur', null)['id']; Recursos::agregarMiembro($c, $p, null);
  $v = Recursos::altaVehiculo(['patente' => 'AH649FI'], null)['id'];
  $A = Asignacion::crearCampana(['nombre' => 'Los Azules — octubre', 'cliente_id' => $cli, 'sitio_id' => $km0, 'desde' => $hoy, 'hasta' => $hoy, 'cuadrilla_id' => $c, 'vehiculo_id' => $v], null);
  // El GPS de la camioneta midió 37 km ese día.
  Db::q("INSERT INTO gps_unidad (wialon_id, nombre, vehiculo_id, reporta_odo, activa, creado_utc) VALUES (101, 'AH649FI', :v, 1, 1, UTC_TIMESTAMP())", [':v' => $v]);
  $gu = Db::insertarId();
  $t0 = strtotime($hoy . ' 11:00:00');
  foreach ([[0, 51763000], [3600, 51780000], [7200, 51800000]] as [$s, $odo]) {
    Db::q("INSERT INTO gps_posicion (unidad_id, ts_utc, lat, lon, velocidad, odo_m) VALUES (:u, :t, -31.39, -69.72, 40, :o)", [':u' => $gu, ':t' => gmdate('Y-m-d H:i:s', $t0 + $s), ':o' => $odo]);
  }
  Db::q("INSERT INTO usuario (nombre, email, rol, pass_hash, activo, creado_utc) VALUES ('Coordinación', 'coord@camca.test', 'supervisor', :h, 1, UTC_TIMESTAMP())",
        [':h' => password_hash('clave-de-prueba-12', PASSWORD_BCRYPT)]);
  $uSup = Db::insertarId();
  echo json_encode(['J' => $A['jornadas'][0], 'cli' => $cli, 'base' => $base, 'c5' => $c5, 'b5' => $b[4], 'v' => $v,
                    'tLeo' => Sesion::crear($uLeo, 'chofer')['token'], 'tSup' => Sesion::crear($uSup, 'supervisor')['token']]);`);

const turno = randomUUID();
const ev = (tipo, orden, datos) => ({ uuid: randomUUID(), tipo, jornada_id: d.J, parada_orden: orden, ronda: 0, ocurrido_ms: Date.now(), datos });
const t0 = Date.now() - 3 * 3600e3;
const s13 = randomUUID(), s99 = randomUUID(), s5 = randomUUID(), sd = randomUUID();
const servicio = (uuid, numero, min) => ev('servicio_registrado', null, { servicio_uuid: uuid, parada_orden: 1, turno_uuid: turno, tipo: 'limpieza', numero,
  hora_ms: t0 + min * 60e3, fotos: [{ uuid: randomUUID(), categoria: 'exterior' }, { uuid: randomUUID(), categoria: 'interior' }] });
let r = await e.api('POST', '/sync/lote', d.tLeo, { eventos: [
  ev('turno_iniciado', null, { turno_uuid: turno, turno: 'manana', inicio_ms: t0 }),
  ev('odometro_declarado', null, { lectura_uuid: randomUUID(), momento: 'inicio', km: '51.763', turno_uuid: turno }),
  servicio(s13, '13', 2), servicio(s99, '99', 5), servicio(s5, '5', 8),
  ev('servicio_registrado', null, { servicio_uuid: sd, parada_orden: 1, turno_uuid: turno, tipo: 'desagote', litros: 850, hora_ms: t0 + 10 * 60e3, fotos: [] }),
  ev('parada_cerrada', 1, { cantidad_real: 3, origen: 'manual', turno_uuid: turno }),
  ev('combustible_cargado', null, { carga_uuid: randomUUID(), litros: '85,5', lugar: 'YPF Calingasta', turno_uuid: turno }),
  ev('turno_cerrado', null, { turno_uuid: turno, fin_ms: t0 + 2 * 3600e3, ultimo_del_dia: true }),
  ev('odometro_declarado', null, { lectura_uuid: randomUUID(), momento: 'fin', km: 51842, turno_uuid: turno }),
] });
ok((r.datos?.aceptados ?? []).length === 10, 'el turno entero: tres baños (13, 99 y 5), un desagote, odómetro y combustible', JSON.stringify(r.datos?.rechazados ?? []));

// Las fotos: las dos del 13 y la de afuera del 99; al 99 le falta la de adentro.
const jpeg = Buffer.from(e.phpCodigo(`$i = imagecreatetruecolor(300, 400); imagefill($i, 0, 0, imagecolorallocate($i, 40, 150, 70)); ob_start(); imagejpeg($i, null, 70); echo base64_encode(ob_get_clean());`).trim(), 'base64');
let subidas = 0;
for (const [serv, categoria] of [[s13, 'exterior'], [s13, 'interior'], [s99, 'exterior'], [s5, 'exterior'], [s5, 'interior']]) {
  const res = await fetch(e.url + '/api/v1/sync/adjunto', { method: 'POST', body: jpeg, headers: {
    Authorization: 'Bearer ' + d.tLeo, 'Content-Type': 'application/octet-stream',
    'X-Camca-Adjunto': JSON.stringify({ uuid: randomUUID(), tipo: 'foto', bytes: jpeg.length, offset: 0, sha256: createHash('sha256').update(jpeg).digest('hex'),
      jornada_id: d.J, parada_orden: 1, servicio_uuid: serv, categoria }) } });
  if (res.status === 200) subidas++;
}
ok(subidas === 5, 'subieron cinco fotos');
const fueraAntes = e.phpJson(`echo json_encode(Db::todas("SELECT numero, fuera_inventario FROM servicio_unidad WHERE tipo = 'limpieza' ORDER BY hora_utc"));`);
ok(fueraAntes.map((x) => x.numero + ':' + x.fuera_inventario).join(' ') === '13:0 99:1 5:1', 'el 13 se reconoció; el 99 (no está) y el 5 (hay dos) quedaron fuera del inventario',
   fueraAntes.map((x) => x.numero + ':' + x.fuera_inventario).join(' '));
// El 99 no estaba cargado: la oficina lo da de alta después.
d.b99 = e.phpJson(`echo json_encode(['id' => Recursos::altaActivos('bano', 'B-', 99, 99, ${d.base}, null)['ids'][0]]);`).id;

titulo('2. Un chofer no entra');
ok((await e.api('GET', '/campanas/dia?fecha=' + HOY, d.tLeo)).estado === 403, 'GET /campanas/dia con sesión de chofer: 403');
ok((await e.api('POST', '/campanas/conciliar', d.tLeo, { servicio_uuid: s99, activo_id: d.b99 })).estado === 403, 'ni puede conciliar');
r = await e.api('POST', '/campanas/conciliar', d.tSup, { servicio_uuid: randomUUID(), activo_id: d.b99 });
ok(r.estado === 404, 'conciliar un baño que no existe: 404');
r = await e.api('POST', '/campanas/conciliar', d.tSup, { servicio_uuid: sd, activo_id: d.b99 });
ok(r.estado === 404, 'un desagote no se concilia con un baño');

titulo('3. La oficina abre «Campañas»');
const chromium = await cargarChromium();
const navegador = await chromium.launch();
const ctx = await navegador.newContext({ viewport: { width: 1280, height: 900 } });
const page = await ctx.newPage();
const errores = [];
page.on('pageerror', (er) => errores.push(er.message.slice(0, 200)));
page.on('dialog', async (x) => { errores.push('DIÁLOGO NATIVO: ' + x.message()); await x.dismiss(); });
page.on('console', (m) => { if (m.type() === 'error' && !/status of 4\d\d/.test(m.text())) errores.push('console: ' + m.text().slice(0, 160)); });
await page.goto(e.url + '/app/', { waitUntil: 'load' });
await page.waitForSelector('#btn-modo', { state: 'visible', timeout: 10000 });
if (await page.isHidden('#pantalla-oficina')) await page.click('#btn-modo');
await page.fill('#email', 'coord@camca.test');
await page.fill('#clave', 'clave-de-prueba-12');
await page.click('#form-oficina button[type=submit]');
await page.waitForURL('**/app/supervisor/**', { timeout: 15000 });
await page.click('.pestana[data-vista="campanas"]');
await page.waitForSelector('#cmp-dia .cmp-jornada', { timeout: 15000 });
const tarjeta = await page.innerText('#cmp-dia');
ok(/Los Azules — octubre/.test(tarjeta) && /AH649FI/.test(tarjeta), 'la jornada de la campaña, con la camioneta');
ok(/79 km declarados/.test(tarjeta) && /GPS 37,0 km/.test(tarjeta) && /no coincide con el GPS/.test(tarjeta), 'el odómetro: 79 km declarados contra 37 del GPS, marcado', tarjeta.match(/Odómetro:[^\n]*/)?.[0]);
ok(/85,5 L \(YPF Calingasta\)/.test(tarjeta), 'el combustible del día');
ok(/Mañana/.test(tarjeta) && /último/.test(tarjeta), 'el turno mañana, último del día');
ok(/Desagote · 850 L/.test(tarjeta) && (await page.locator('#cmp-dia .sello--aviso', { hasText: 'fuera del inventario' }).count()) === 2, 'el desagote, y los dos baños fuera del inventario marcados');

titulo('4. La galería de fotos');
await page.click('#cmp-dia button[data-cmp="fotos"]');
await page.waitForFunction(() => {
  const imgs = [...document.querySelectorAll('.cmp-galeria img')];
  return imgs.length > 0 && imgs.every((i) => i.complete && i.naturalWidth > 0);
}, null, { timeout: 15000 });
const fotos = await page.evaluate(() => [...document.querySelectorAll('.cmp-galeria img')].map((i) => [i.alt, i.naturalWidth]));
ok(fotos.length === 5 && fotos.every(([, w]) => w === 300), 'las cinco fotos se abren de verdad (pasan por la sesión)', fotos.map(([a]) => a).join(' | '));
const falta = await page.locator('.cmp-galeria .cmp-foto-falta').allInnerTexts();
ok(falta.length === 1 && falta[0] === 'Pendiente', 'la de adentro del 99 dice «Pendiente»');
ok(await page.getAttribute('#cmp-dia button[data-cmp="fotos"]', 'aria-expanded') === 'true', 'el botón dice que la galería está abierta');

titulo('5. Los números fuera del inventario');
await page.waitForSelector('#cmp-fuera tr[data-servicio]');
ok(await page.locator('#cmp-fuera tr[data-servicio]').count() === 2, 'dos pendientes: el 99 y el 5');
const opciones5 = await page.locator('#cmp-eq-' + s5 + ' optgroup[label="Con el mismo número"] option').allInnerTexts();
ok(opciones5.join(',') === 'B-005,C-005', 'para el 5, los dos baños con ese número primero', opciones5.join(','));
ok(await page.inputValue('#cmp-eq-' + s5) === '', 'y ninguno elegido: con dos, decide la persona');
await page.click('button[data-cmp="conciliar"][data-uuid="' + s5 + '"]');
ok(/Elegí a qué baño/.test(await page.innerText('#cmp-fuera-error')), 'sin elegir equipo no se vincula, y lo dice');
await page.selectOption('#cmp-eq-' + s5, String(d.c5));
await page.click('button[data-cmp="conciliar"][data-uuid="' + s5 + '"]');
await page.waitForFunction(() => /quedó vinculado a C-005/.test(document.getElementById('cmp-fuera-estado').textContent));
ok(await page.locator('#cmp-fuera tr[data-servicio]').count() === 1, 'vinculado: sale de la lista');
const su = e.phpJson(`echo json_encode(Db::una("SELECT activo_id, fuera_inventario, conciliado_por IS NOT NULL AS por, conciliado_utc IS NOT NULL AS cuando FROM servicio_unidad WHERE uuid = '${s5}'"));`);
ok(Number(su.activo_id) === d.c5 && Number(su.fuera_inventario) === 0 && Number(su.por) === 1 && Number(su.cuando) === 1, 'en el servidor: atado a C-005, con quién y cuándo', JSON.stringify(su));
const aud = e.phpJson(`echo json_encode(Db::una("SELECT contenido FROM auditoria WHERE entidad = 'servicio_unidad' AND accion = 'conciliado' ORDER BY id DESC LIMIT 1"));`);
ok(/"identificador":"C-005"/.test(aud?.contenido ?? '') && /"numero":"5"/.test(aud?.contenido ?? ''), 'y un eslabón de auditoría con el número anotado y el equipo');
await page.waitForFunction(() => document.querySelectorAll('#cmp-dia .sello--aviso').length > 0 &&
  [...document.querySelectorAll('#cmp-dia .sello--aviso')].filter((x) => x.textContent === 'fuera del inventario').length === 1);
ok(/Baño 5 \(C-005\)/.test(await page.innerText('#cmp-dia')), 'y el día se actualiza: el 5 dice su equipo');
await page.waitForFunction(() => [...document.querySelectorAll('.cmp-galeria img')].filter((i) => i.complete && i.naturalWidth > 0).length === 5);
ok(await page.getAttribute('#cmp-dia button[data-cmp="fotos"]', 'aria-expanded') === 'true', 'la galería abierta sigue abierta, con sus fotos');
ok(await page.inputValue('#cmp-eq-' + s99) === String(d.b99), 'para el 99, el único baño con ese número (recién cargado) ya viene elegido');
await page.click('button[data-cmp="conciliar"][data-uuid="' + s99 + '"]');
await page.waitForFunction(() => /No hay números pendientes/.test(document.getElementById('cmp-fuera').textContent));
ok(true, 'vinculado el 99, no queda ninguno pendiente');

titulo('6. El consumo del mes');
await page.waitForSelector('#cmp-consumo table');
const consumo = await page.innerText('#cmp-consumo tbody tr');
ok(/AH649FI/.test(consumo) && /85,5/.test(consumo) && /79 \(1 día\)/.test(consumo) && /108,2/.test(consumo), 'AH649FI: 85,5 L en 79 km declarados, 108,2 L/100 km', consumo.replace(/\s+/g, ' '));
ok(/37,0/.test(consumo) && /231,1/.test(consumo), 'y con los 37 km del GPS, 231,1 L/100 km');

await page.waitForSelector('#cmp-cert-cliente');
// Después de vincular el 99 el día se repinta: se espera esa galería, no la anterior.
await page.waitForFunction(() => /Baño 99 \(B-099\)/.test(document.getElementById('cmp-dia').innerText) &&
  [...document.querySelectorAll('.cmp-galeria img')].filter((i) => i.complete && i.naturalWidth > 0).length === 5);
await page.locator('[data-panel="campanas"]').screenshot({ path: path.join(e.PRIV, 'campanas.png') });
await page.locator('.cmp-galeria').scrollIntoViewIfNeeded();
await page.screenshot({ path: path.join(e.PRIV, 'galeria.png') });
await page.setViewportSize({ width: 390, height: 900 });
ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), 'en el ancho de un teléfono la página no se corre de costado');
await page.locator('[data-panel="campanas"]').screenshot({ path: path.join(e.PRIV, 'campanas-telefono.png') });
await page.setViewportSize({ width: 1280, height: 900 });

titulo('7. La certificación mensual');
await page.waitForSelector('#cmp-cert-cliente');
ok(await page.inputValue('#cmp-cert-cliente') === String(d.cli), 'Los Azules primero: lleva registro baño por baño');
await page.fill('#cmp-cert-mes', HOY.slice(0, 7));
const [previa] = await Promise.all([ctx.waitForEvent('page'), page.click('button[data-cmp="cert-previa"]')]);
await previa.waitForLoadState();
await previa.waitForFunction(() => /BORRADOR/.test(document.body?.innerText ?? ''), null, { timeout: 15000 });
ok(/Certificación de servicios/.test(await previa.innerText('body')), 'la vista previa se abre en otra pestaña, marcada BORRADOR');
await previa.close();
// FC.2: emitir muestra antes lo que va a salir y se confirma eso.
await page.click('button[data-cmp="cert-emitir"]');
await page.waitForSelector('button[data-cmp="cert-confirmar"]', { timeout: 15000 });
const resumenEmision = await page.innerText('#cmp-panel');
ok(/Emitir la certificación de/i.test(resumenEmision) && /1 limpieza \(3 baños\) y 1 desagote/.test(resumenEmision) && /todavía no terminó/.test(resumenEmision),
   'emitir muestra antes lo que va a salir, y avisa que el mes todavía no terminó', resumenEmision.replace(/\s+/g, ' ').slice(0, 300));
ok(e.phpJson(`echo json_encode([(int) Db::col("SELECT COUNT(*) FROM certificacion_mensual")]);`)[0] === 0, 'mirar el resumen no emite nada');
// Mientras se mira, cambia algo del mes: la confirmación ya no vale.
e.phpJson(`Db::q("UPDATE sitio SET nombre = 'Punto renombrado' WHERE id = (SELECT id FROM (SELECT MIN(id) AS id FROM sitio WHERE cliente_id = ${d.cli}) x)"); echo json_encode([true]);`);
await page.click('button[data-cmp="cert-confirmar"]');
await page.waitForFunction(() => /El mes cambió desde que lo miraste/.test(document.getElementById('cmp-panel')?.innerText ?? ''), null, { timeout: 15000 });
ok(e.phpJson(`echo json_encode([(int) Db::col("SELECT COUNT(*) FROM certificacion_mensual")]);`)[0] === 0,
   'si el mes cambió mientras se miraba, no emite y vuelve a mostrar el resumen de ahora');
await page.click('button[data-cmp="cert-confirmar"]');
await page.waitForFunction(() => /Emitida la CERT-A-000001/.test(document.getElementById('cmp-cert-estado')?.textContent ?? ''), null, { timeout: 15000 });
ok(true, 'confirmado, emitida desde el panel: CERT-A-000001');
ok(/CERT-A-000001/.test(await page.innerText('#cmp-cert table')) && /emitida/.test(await page.innerText('#cmp-cert table')), 'y figura en la lista');
await page.click('button[data-cmp="pedir-anular"]');
await page.waitForSelector('#cmp-motivo');
await page.click('button[data-cmp="anular"]');
ok(/Escribí por qué/.test(await page.innerText('#cmp-anular-error')), 'anular pide el motivo, en la pantalla');
await page.fill('#cmp-motivo', 'Prueba de anulación');
await page.click('button[data-cmp="anular"]');
await page.waitForFunction(() => /anulada/.test(document.querySelector('#cmp-cert table')?.innerText ?? ''));
ok(e.phpJson(`echo json_encode(Db::una("SELECT estado, anulado_motivo FROM certificacion_mensual WHERE numero = 'CERT-A-000001'"));`).estado === 'anulada', 'anulada en el servidor, con su motivo');

titulo('8. El informe de un turno, desde el panel');
// En Chromium sin pantalla un PDF no se muestra, se descarga: la pestaña
// nueva no cambia de dirección. Se comprueba lo que hace el panel: abre la
// pestaña en el mismo clic, pide el informe y no muestra ningún error.
const [informe, resp] = await Promise.all([
  ctx.waitForEvent('page'),
  page.waitForResponse((x) => x.url().includes('/turno/' + turno + '/informe')),
  page.click('#cmp-dia button[data-cmp="abrir"]'),
]);
ok(resp.status() === 200 && (resp.headers()['content-type'] ?? '').includes('application/pdf') && await page.isHidden('#cmp-dia-error'),
   'el informe PDF del turno: otra pestaña en el mismo clic y el PDF del servidor', resp.status() + ' ' + resp.headers()['content-type']);
await informe.close();

titulo('9. El parque de baños (FC.6)');
const pq = e.phpJson(`
  $km0 = (int) Db::col("SELECT id FROM sitio WHERE cliente_id = ${d.cli} ORDER BY id LIMIT 1");
  Db::q("INSERT INTO usuario (nombre, email, rol, activo, creado_utc) VALUES ('Administración', 'admin@camca.test', 'admin', 1, UTC_TIMESTAMP())");
  $adm = Db::insertarId();
  // Uno cargado por administración: coordinación lo ve sin «Corregir» ni «Anular».
  $m = Parque::registrar(['uuid' => '${randomUUID()}', 'sitio_id' => $km0, 'tipo' => 'entrega', 'fecha' => '${HOY}', 'cantidad' => 1], $adm, true);
  echo json_encode(['km0' => $km0, 'ajeno' => $m['movimiento']['id']]);`);
const filasParque = () => e.phpJson(`echo json_encode([(int) Db::col('SELECT COUNT(*) FROM parque_movimiento')]);`)[0];
// La tarjeta se cargó al abrir Campañas: el movimiento de recién se ve al volver a pedir el mes.
await page.waitForSelector('#prq-form', { timeout: 15000 });
await page.dispatchEvent('#prq-mes', 'change');
await page.waitForFunction(() => /Hoy 1 baño/.test(document.getElementById('prq-datos')?.innerText ?? ''), null, { timeout: 15000 });
ok(await page.inputValue('#prq-cliente') === String(d.cli), 'la tarjeta arranca con Los Azules (baño por baño primero)');
ok(await page.inputValue('#prq-fecha') === HOY && await page.inputValue('#prq-mes') === HOY.slice(0, 7), 'el día es hoy en Argentina y el mes, el de hoy');
ok(await page.getAttribute('#prq-fecha', 'max') === HOY, 'no se cargan días futuros: son hechos, no planes');
let tarjetaParque = await page.innerText('#prq-datos');
ok(/Hoy 1 baño/.test(tarjetaParque) && !(await page.locator('#prq-datos button[data-cmp="prq-anular"][data-id="' + pq.ajeno + '"]').count()),
   'el baño que cargó administración: se ve, sin botones para coordinación', tarjetaParque.replace(/\s+/g, ' ').slice(0, 200));
await page.fill('#prq-cantidad', '3');
ok(new RegExp('el ' + HOY.slice(8, 10) + '/' + HOY.slice(5, 7) + ' pasa de 1 baño a 4 baños').test(await page.innerText('#prq-eco')),
   'antes de guardar dice cómo queda el punto', await page.innerText('#prq-eco'));
let antes = filasParque();
await page.dblclick('#prq-guardar');
await page.waitForFunction(() => /Guardado: entrega de 3 baños/.test(document.getElementById('prq-estado')?.textContent ?? ''), null, { timeout: 15000 });
ok(filasParque() === antes + 1 && /Hoy 4 baños/.test(await page.innerText('#prq-datos')), 'un doble clic en «Guardar»: un solo movimiento, y la tarjeta dice 4');
ok(await page.evaluate(() => document.activeElement?.id) === 'prq-cantidad' && await page.inputValue('#prq-cantidad') === '', 'queda listo para la línea siguiente');
// Se pierde la respuesta: el servidor guardó, la pantalla no se enteró. El reintento lleva el mismo uuid.
await page.fill('#prq-cantidad', '2');
let perdida = true;
await page.route('**/api/v1/parque/movimiento', async (ruta) => {
  if (!perdida) return ruta.continue();
  perdida = false;
  await ruta.fetch();
  await ruta.abort();
});
antes = filasParque();
await page.click('#prq-guardar');
await page.waitForFunction(() => !document.getElementById('prq-error').hidden, null, { timeout: 15000 });
await page.click('#prq-guardar');
await page.waitForFunction(() => /Ya estaba cargado/.test(document.getElementById('prq-estado')?.textContent ?? ''), null, { timeout: 15000 });
ok(filasParque() === antes + 1, 'una respuesta perdida y otro clic: una sola fila, y dice que ya estaba');
await page.unroute('**/api/v1/parque/movimiento');
// El navegador anota en la consola el pedido cortado a propósito: ése no es un error de la página.
const cortado = errores.findIndex((x) => /ERR_FAILED/.test(x));
if (cortado >= 0) errores.splice(cortado, 1);
await page.check('input[name="prq-tipo"][value="retiro"]');
ok(/Día del retiro \(ese día todavía cuenta\)/.test(await page.innerText('label[for="prq-fecha"]')), 'la etiqueta del día cambia con el retiro');
await page.fill('#prq-cantidad', '40');
await page.click('#prq-guardar');
await page.waitForFunction(() => !document.getElementById('prq-error').hidden, null, { timeout: 15000 });
ok(/no se pueden sacar 40/.test(await page.innerText('#prq-error')) && await page.inputValue('#prq-cantidad') === '40',
   'retirar más de lo que hay: el motivo en la pantalla, y lo escrito se mantiene', await page.innerText('#prq-error'));
await page.fill('#prq-cantidad', '2');
await page.click('#prq-guardar');
await page.waitForFunction(() => /Guardado: retiro de 2 baños/.test(document.getElementById('prq-estado')?.textContent ?? ''), null, { timeout: 15000 });
ok(/desde mañana 4 baños/.test(await page.innerText('#prq-datos')), 'un retiro de hoy: hoy siguen contando, desde mañana quedan 4');
// Anular el propio, con el motivo en la página y Enter.
const propio = e.phpJson(`echo json_encode([(int) Db::col("SELECT id FROM parque_movimiento WHERE tipo = 'retiro' AND estado = 'vigente' ORDER BY id DESC LIMIT 1")]);`)[0];
await page.click('#prq-datos button[data-cmp="prq-anular"][data-id="' + propio + '"]');
await page.fill('#prq-motivo-' + propio, 'ab');
await page.press('#prq-motivo-' + propio, 'Enter');
ok(/Escribí por qué se anula/.test(await page.innerText('#prq-anular-' + propio)), 'anular pide el motivo, en la página (Enter no recarga)');
await page.fill('#prq-motivo-' + propio, 'Se cargó dos veces');
await page.press('#prq-motivo-' + propio, 'Enter');
await page.waitForFunction(() => /Anulado: retiro de 2 baños/.test(document.getElementById('prq-estado')?.textContent ?? ''), null, { timeout: 15000 });
ok(e.phpJson(`echo json_encode(Db::una("SELECT estado, motivo_anulacion FROM parque_movimiento WHERE id = ${propio}"));`).estado === 'anulado'
   && /Anulados \(1\)/.test(await page.innerText('#prq-datos')), 'anulado en el servidor, con su motivo, y queda a la vista entre los anulados');
// Corregir: el formulario se llena con el movimiento y pide por qué.
const corregible = e.phpJson(`echo json_encode([(int) Db::col("SELECT id FROM parque_movimiento WHERE tipo = 'entrega' AND estado = 'vigente' AND cantidad = 3 ORDER BY id DESC LIMIT 1")]);`)[0];
await page.click('#prq-datos button[data-cmp="prq-corregir"][data-id="' + corregible + '"]');
ok(await page.inputValue('#prq-cantidad') === '3' && /^Corregir: /.test(await page.textContent('#prq-form-titulo')), 'corregir llena el formulario con lo cargado',
   await page.inputValue('#prq-cantidad') + ' · ' + await page.textContent('#prq-form-titulo'));
await page.fill('#prq-cantidad', '5');
await page.click('#prq-guardar');
ok(/Escribí por qué se corrige/.test(await page.innerText('#prq-error')), 'y pide por qué');
await page.fill('#prq-motivo', 'Eran cinco');
await page.click('#prq-guardar');
await page.waitForFunction(() => /Corregido: entrega de 5 baños/.test(document.getElementById('prq-estado')?.textContent ?? ''), null, { timeout: 15000 });
// 1 de administración + 5 (corregido de 3) + 2 de la respuesta perdida.
ok(/Hoy 8 baños/.test(await page.innerText('#prq-datos')), 'corregido en una sola operación: la tarjeta dice 8', (await page.innerText('#prq-datos')).match(/Hoy[^\n]*/)?.[0]);
await page.setViewportSize({ width: 390, height: 900 });
await page.locator('#prq-tarjeta').scrollIntoViewIfNeeded();
const borde = await page.evaluate(() => {
  const der = (s) => document.querySelector(s)?.getBoundingClientRect().right ?? 0;
  return { pagina: document.documentElement.scrollWidth - document.documentElement.clientWidth,
           guardar: der('#prq-guardar'), anular: der('#prq-datos button[data-cmp="prq-anular"]') };
});
ok(borde.pagina <= 0 && borde.guardar <= 390 && borde.anular > 0 && borde.anular <= 390, 'a 390 px: la página no se corre y «Guardar» y «Anular» quedan a la vista', JSON.stringify(borde));
await page.locator('#prq-tarjeta').screenshot({ path: path.join(e.PRIV, 'parque-telefono.png') });
await page.setViewportSize({ width: 1280, height: 900 });
// A las 23:30 de Argentina del último día de un mes (en UTC ya es el mes siguiente), el día y el mes son los argentinos.
const finMesAnt = new Date(Date.parse(HOY.slice(0, 7) + '-01T12:00:00Z') - 86400e3).toISOString().slice(0, 10);
const ctx2 = await navegador.newContext({ viewport: { width: 1280, height: 900 }, timezoneId: 'UTC' });
const tarde = await ctx2.newPage();
await tarde.clock.setFixedTime(new Date(finMesAnt + 'T23:30:00-03:00'));
await tarde.goto(e.url + '/app/', { waitUntil: 'load' });
await tarde.waitForSelector('#btn-modo', { state: 'visible', timeout: 10000 });
if (await tarde.isHidden('#pantalla-oficina')) await tarde.click('#btn-modo');
await tarde.fill('#email', 'coord@camca.test');
await tarde.fill('#clave', 'clave-de-prueba-12');
await tarde.click('#form-oficina button[type=submit]');
await tarde.waitForURL('**/app/supervisor/**', { timeout: 15000 });
await tarde.waitForTimeout(1500);
await tarde.click('.pestana[data-vista="campanas"]');
await tarde.waitForSelector('#prq-mes', { timeout: 15000 });
ok(await tarde.inputValue('#prq-mes') === finMesAnt.slice(0, 7) && await tarde.inputValue('#cmp-fecha') === finMesAnt,
   'con el reloj a las 23:30 de Argentina del ' + finMesAnt + ' (en UTC, ya el mes siguiente), el día y el mes son los de Argentina',
   await tarde.inputValue('#prq-mes') + ' · ' + await tarde.inputValue('#cmp-fecha'));
await ctx2.close();

ok(errores.length === 0, 'cero errores de JavaScript y cero diálogos nativos', errores.slice(0, 3).join(' | '));
await navegador.close();
await fin(e, 'PANEL DE CAMPAÑAS (FJ.13)');
