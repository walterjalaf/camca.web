// ============================================================
// Cargas de combustible. Paso FJ.9.
//
// La app de Juli preguntaba al cerrar el turno si se cargó combustible y
// cuántos litros, y guardaba sólo los litros (0 si no hubo). Acá:
//   - el servidor: «85,5» son 85,5 L; dos cargas suman bien; 0 L, más de lo
//     que entra en un tanque, «8,555» o un odómetro con decimales se rechazan
//     con su motivo; reenvíos, una fila; sin camioneta no hay carga.
//   - el teléfono, sin señal: al cerrar el turno pregunta si se cargó; con sí
//     pide los litros, frena lo que no cierra, y el odómetro, el lugar y la
//     foto del ticket son optativos.
//
// Uso:
//   npm run build
//   CAMCA_PRIV=/ruta/a/camca_priv node tools/prueba_combustible.mjs
// ============================================================

import { randomUUID } from 'node:crypto';
import path from 'node:path';
import { Entorno, ok, titulo, fin, cargarChromium, telefono, esperar, hoyArt } from './_entorno.mjs';

titulo('1. Dos choferes en campaña hoy, cada uno con su camioneta');
const e = await Entorno.levantar({ base: 'camca_prueba_combustible', puerto: 8796 });
const HOY = hoyArt();
const d = e.phpJson(`
  $hoy = '${HOY}';
  Db::q("INSERT INTO cliente (nombre, provisorio, creado_utc) VALUES ('Los Azules', 0, UTC_TIMESTAMP())"); $cli = Db::insertarId();
  $u = static function (string $n): int { Db::q("INSERT INTO usuario (nombre, rol, activo, creado_utc) VALUES (:n, 'chofer', 1, UTC_TIMESTAMP())", [':n' => $n]); return Db::insertarId(); };
  $uLeo = $u('Leo Díaz'); $uCaro = $u('Caro Ruiz');
  $cua = static function (string $n, string $dni, int $uid): int {
    $p = Recursos::altaPersona(['nombre' => $n, 'dni' => $dni, 'rol_operativo' => 'chofer', 'usuario_id' => $uid], null)['id'];
    $c = Recursos::crearCuadrilla('Cuadrilla de ' . $n, null)['id']; Recursos::agregarMiembro($c, $p, null); return $c;
  };
  $v1 = Recursos::altaVehiculo(['patente' => 'AH649FI'], null)['id'];
  $v2 = Recursos::altaVehiculo(['patente' => 'AC456EF'], null)['id'];
  $A = Asignacion::crearCampana(['nombre' => 'Los Azules — Leo', 'cliente_id' => $cli, 'desde' => $hoy, 'hasta' => $hoy, 'cuadrilla_id' => $cua('Leo Díaz', '35999888', $uLeo), 'vehiculo_id' => $v1], null);
  $B = Asignacion::crearCampana(['nombre' => 'Los Azules — Caro', 'cliente_id' => $cli, 'desde' => $hoy, 'hasta' => $hoy, 'cuadrilla_id' => $cua('Caro Ruiz', '33444555', $uCaro), 'vehiculo_id' => $v2], null);
  $ruta = (int) Db::col('SELECT id FROM ruta_plantilla ORDER BY id LIMIT 1');
  Db::q("INSERT INTO jornada (fecha, ruta_id, chofer_id, estado, creado_utc) VALUES (:f, :r, :c, 'planificada', UTC_TIMESTAMP())", [':f' => $hoy, ':r' => $ruta, ':c' => $uLeo]);
  echo json_encode(['J1' => $A['jornadas'][0], 'J2' => $B['jornadas'][0], 'JR' => Db::insertarId(), 'v1' => $v1, 'v2' => $v2, 'uCaro' => $uCaro,
                    'tLeo' => Sesion::crear($uLeo, 'chofer')['token']]);`);
ok(d.J1 && d.J2, 'Leo con AH649FI y Caro con AC456EF');

const lote = (eventos) => e.api('POST', '/sync/lote', d.tLeo, { eventos });
const carga = (jornada, datos) => ({ uuid: randomUUID(), tipo: 'combustible_cargado', jornada_id: jornada, parada_orden: null, ronda: 0,
  ocurrido_ms: Date.now(), datos: { carga_uuid: randomUUID(), ...datos } });
const cargas = (v) => e.phpJson(`echo json_encode(Db::todas("SELECT litros, km, lugar FROM carga_combustible WHERE vehiculo_id = ${v} ORDER BY id"));`);

titulo('2. El servidor');
const c1 = carga(d.J1, { litros: '85,5', km: '51.800', lugar: 'YPF Calingasta' });
let r = await lote([c1]);
let l = cargas(d.v1);
ok((r.datos?.aceptados ?? []).length === 1 && l.length === 1 && Number(l[0].litros) === 85.5 && Number(l[0].km) === 51800 && l[0].lugar === 'YPF Calingasta',
   '«85,5» son 85,5 L, con el odómetro «51.800» y el lugar', JSON.stringify(l[0]));
r = await lote([c1]);
ok((r.datos?.duplicados ?? []).length === 1 && cargas(d.v1).length === 1, 'reenviada: una sola fila');
r = await lote([carga(d.J1, { litros: 40 })]);
ok(cargas(d.v1).reduce((a, x) => a + Number(x.litros), 0) === 125.5, 'otra de 40 L: suman 125,5 L');
for (const [malo, que] of [[0, 'cero litros'], ['', 'sin litros'], [500, 'más de lo que entra en un tanque'], ['8,555', 'con tres decimales'], ['abc', 'con letras']]) {
  r = await lote([carga(d.J1, { litros: malo })]);
  ok(r.datos?.rechazados?.[0]?.codigo === 'COMBUSTIBLE_INVALIDO', `${que}: rechazada`, r.datos?.rechazados?.[0]?.motivo);
}
r = await lote([carga(d.J1, { litros: 30, km: '51,8' })]);
ok(r.datos?.rechazados?.[0]?.codigo === 'COMBUSTIBLE_INVALIDO', 'un odómetro con decimales: rechazada', r.datos?.rechazados?.[0]?.motivo);
r = await lote([carga(d.JR, { litros: 30 })]);
ok(r.datos?.rechazados?.[0]?.codigo === 'SIN_VEHICULO', 'sin camioneta: rechazada', r.datos?.rechazados?.[0]?.motivo);
const dia = (await e.api('GET', '/dia', d.tLeo)).datos;
const jd = dia.jornadas.find((j) => j.id === d.J1);
ok(jd.combustible.length === 2 && dia.combustible_tope === 400, 'la hoja de ruta trae las dos cargas del día y el tope', jd.combustible.map((c) => c.litros).join(' + '));

titulo('3. El teléfono de Caro, sin señal');
const ticket = path.join(e.PRIV, 'ticket.png');
e.phpCodigo(`$i = imagecreatetruecolor(600, 900); imagefill($i, 0, 0, imagecolorallocate($i, 240, 240, 240)); imagepng($i, '${ticket.split(path.sep).join('/')}');`);
const chromium = await cargarChromium();
const navegador = await chromium.launch();
const { ctx, page, errores } = await telefono(navegador);
await e.activar(page, e.codigoPara(d.uCaro, 'CAR0CMB'));
await page.waitForSelector('#turno-odo:not([hidden])', { timeout: 15000 });
await ctx.setOffline(true);
await page.evaluate(() => window.dispatchEvent(new Event('offline')));
await page.fill('#turno-km-inicio', '30.120');
await page.click('#btn-abrir-turno');
await page.waitForSelector('#turno-abierto:not([hidden])');
await page.click('#btn-cerrar-turno');
await page.waitForSelector('#dialogo-turno:not([hidden])');
await page.click('[data-ultimo="no"]');
const confirmar = async () => { await page.click('#trn-confirmar'); await esperar(150); return (await page.textContent('#trn-error')).trim(); };
ok(/Decí si cargaste combustible/.test(await confirmar()), 'pregunta si se cargó combustible');
await page.click('[data-combustible="si"]');
ok(!(await page.isHidden('#trn-comb')), 'con «sí» aparecen los litros, el odómetro, el lugar y el ticket');
ok(/Escribí los litros/.test(await confirmar()), 'sin litros: no cierra');
await page.fill('#trn-litros', '600');
ok(/más de 400 L no entra en el tanque/.test(await confirmar()), '600 L: no cierra', (await page.textContent('#trn-error')).trim());
await page.fill('#trn-litros', '85,5');
await page.fill('#trn-comb-km', '30,1');
ok(/sin decimales/.test(await confirmar()), 'un odómetro con decimales: no cierra');
await page.fill('#trn-comb-km', '30.150');
await page.fill('#trn-comb-lugar', 'YPF Calingasta');
const [chooser] = await Promise.all([page.waitForEvent('filechooser'), page.click('#trn-ticket-foto')]);
await chooser.setFiles(ticket);
await page.waitForFunction(() => document.getElementById('trn-ticket-foto').textContent.includes('cargada'));
ok((await confirmar()) === '' && await page.isHidden('#dialogo-turno'), '85,5 L con la foto del ticket: cierra');
ok(/Combustible hoy: 85,5 L/.test(await page.textContent('#turno-odo-dato')), 'y la tarjeta muestra lo cargado hoy', await page.textContent('#turno-odo-dato'));
await page.reload({ waitUntil: 'load' });
await page.waitForSelector('#turno:not([hidden])', { timeout: 15000 });
ok(/Combustible hoy: 85,5 L/.test(await page.textContent('#turno-odo-dato')), 'recargar la app sin señal no lo pierde');

titulo('4. Vuelve la señal');
await ctx.setOffline(false);
for (let i = 0; i < 3; i++) {
  await page.evaluate(async () => { const { sincronizarAhora } = await import('/app/js/sync.js'); await sincronizarAhora().catch(() => {}); });
  await esperar(700);
}
const cc = e.phpJson(`echo json_encode(Db::una("SELECT c.litros, c.km, c.lugar, c.turno_uuid IS NOT NULL AS con_turno, e.categoria FROM carga_combustible c LEFT JOIN evidencia e ON e.uuid = c.ticket_uuid AND e.completa = 1 WHERE c.vehiculo_id = ${d.v2}") ?? new stdClass);`);
ok(Number(cc.litros) === 85.5 && Number(cc.km) === 30150 && cc.lugar === 'YPF Calingasta' && Number(cc.con_turno) === 1 && cc.categoria === 'ticket',
   'el servidor tiene la carga, en su turno, con la foto del ticket', JSON.stringify(cc));
await page.reload({ waitUntil: 'load' });
await page.waitForSelector('#turno:not([hidden])', { timeout: 15000 });
await esperar(600);
ok(/Combustible hoy: 85,5 L/.test(await page.textContent('#turno-odo-dato')), 'y con la hoja de ruta del servidor sigue ahí');
ok(errores.length === 0, 'cero errores de JavaScript y cero diálogos nativos', errores.slice(0, 3).join(' | '));
await navegador.close();

await fin(e, 'COMBUSTIBLE (FJ.9)');
