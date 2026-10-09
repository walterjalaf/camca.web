// ============================================================
// Turnos mañana, tarde y noche en las jornadas de campaña. Paso FJ.5.
//
// Lo que se verifica:
//   - el servidor: abrir y cerrar con reenvíos deja una fila; un segundo
//     «mañana» el mismo día se rechaza diciendo quién lo abrió y a qué hora;
//     cerrar uno que no llegó se rechaza (y el teléfono lo reintenta); en una
//     ruta común no hay turnos; otro chofer no puede; uno de la cuadrilla sí.
//   - el teléfono, SIN SEÑAL: sin turno abierto no se cierra una parada; el
//     turno abierto sobrevive a recargar la página; al cerrarlo pregunta si es
//     el último del día; con un turno abierto no se cierra la jornada; y todo
//     llega al servidor cuando vuelve la señal.
//
// Uso:
//   npm run build
//   CAMCA_PRIV=/ruta/a/camca_priv node tools/prueba_turnos.mjs
// ============================================================

import { randomUUID } from 'node:crypto';
import { Entorno, ok, titulo, fin, cargarChromium, telefono, esperar, hoyArt } from './_entorno.mjs';

titulo('1. Dos campañas de Los Azules hoy y una ruta común');
const e = await Entorno.levantar({ base: 'camca_prueba_turnos', puerto: 8793 });
const HOY = hoyArt();
const d = e.phpJson(`
  $hoy = '${HOY}';
  Db::q("INSERT INTO cliente (nombre, provisorio, creado_utc) VALUES ('Los Azules', 0, UTC_TIMESTAMP())");
  $cli = Db::insertarId();
  Db::q("INSERT INTO sitio (codigo, nombre, cliente_id, lat, lon, radio_m, permanencia_seg, creado_utc)
         VALUES ('LA-KM0', 'Los Azules - Km 0', :c, -31.3925, -69.7246, 150, 60, UTC_TIMESTAMP())", [':c' => $cli]);
  $sitio = Db::insertarId();
  $u = static function (string $n): int { Db::q("INSERT INTO usuario (nombre, rol, activo, creado_utc) VALUES (:n, 'chofer', 1, UTC_TIMESTAMP())", [':n' => $n]); return Db::insertarId(); };
  $uLeo = $u('Leo Díaz'); $uCaro = $u('Caro Ruiz'); $uDani = $u('Dani Sosa'); $uOtro = $u('Otro chofer');
  $per = static fn(string $n, string $dni, int $uid) => Recursos::altaPersona(['nombre' => $n, 'dni' => $dni, 'rol_operativo' => 'chofer', 'usuario_id' => $uid], null)['id'];
  $sur = Recursos::crearCuadrilla('Sur', null)['id'];
  $norte = Recursos::crearCuadrilla('Norte', null)['id'];
  Recursos::agregarMiembro($sur, $per('Leo Díaz', '35999888', $uLeo), null);
  Recursos::agregarMiembro($sur, $per('Caro Ruiz', '33444555', $uCaro), null);
  Recursos::agregarMiembro($norte, $per('Dani Sosa', '30123456', $uDani), null);
  $v1 = Recursos::altaVehiculo(['patente' => 'AH649FI'], null)['id'];
  $v2 = Recursos::altaVehiculo(['patente' => 'AC456EF'], null)['id'];
  $A = Asignacion::crearCampana(['nombre' => 'Los Azules — Sur', 'cliente_id' => $cli, 'sitio_id' => $sitio, 'desde' => $hoy, 'hasta' => $hoy, 'cuadrilla_id' => $sur, 'vehiculo_id' => $v1], null);
  $B = Asignacion::crearCampana(['nombre' => 'Los Azules — Norte', 'cliente_id' => $cli, 'sitio_id' => $sitio, 'desde' => $hoy, 'hasta' => $hoy, 'cuadrilla_id' => $norte, 'vehiculo_id' => $v2], null);
  $ruta = (int) Db::col('SELECT id FROM ruta_plantilla ORDER BY id LIMIT 1');
  Db::q("INSERT INTO jornada (fecha, ruta_id, chofer_id, estado, creado_utc) VALUES (:f, :r, :c, 'planificada', UTC_TIMESTAMP())", [':f' => $hoy, ':r' => $ruta, ':c' => $uDani]);
  $JR = Db::insertarId();
  $tok = [];
  foreach (['leo' => $uLeo, 'caro' => $uCaro, 'dani' => $uDani, 'otro' => $uOtro] as $k => $id) $tok[$k] = Sesion::crear($id, 'chofer')['token'];
  echo json_encode(['JA' => $A['jornadas'][0], 'JB' => $B['jornadas'][0], 'JR' => $JR, 'u' => ['leo' => $uLeo, 'caro' => $uCaro, 'dani' => $uDani], 'tok' => $tok]);`);
ok(d.JA > 0 && d.JB > 0, 'campaña Sur (Leo y Caro) y campaña Norte (Dani), las dos hoy; y una ruta común de Dani');

const ev = (tipo, jornada, datos) => ({ uuid: randomUUID(), tipo, jornada_id: jornada, parada_orden: null, ronda: 0, ocurrido_ms: Date.now(), datos });
const lote = (quien, eventos) => e.api('POST', '/sync/lote', d.tok[quien], { eventos });
const turnoDe = (uuid) => e.phpJson(`echo json_encode(Db::una("SELECT t.turno, t.estado, t.inicio_utc, t.fin_utc, t.ultimo_del_dia, u.nombre AS chofer, v.patente FROM turno t JOIN usuario u ON u.id = t.chofer_id LEFT JOIN vehiculo v ON v.id = t.vehiculo_id WHERE t.uuid = '${uuid}'") ?? new stdClass);`);

titulo('2. El servidor: abrir, reenviar, repetir, cerrar');
const t1 = randomUUID();
const abrir1 = ev('turno_iniciado', d.JB, { turno_uuid: t1, turno: 'manana', inicio_ms: Date.now() - 3 * 3600e3 });
let r = await lote('dani', [abrir1]);
ok((r.datos?.aceptados ?? []).length === 1, 'Dani abre el turno mañana en su campaña');
let t = turnoDe(t1);
ok(t.estado === 'abierto' && t.chofer === 'Dani Sosa' && t.patente === 'AC456EF', 'queda abierto, a su nombre y con la camioneta de la campaña', `${t.estado} · ${t.chofer} · ${t.patente}`);
r = await lote('dani', [abrir1]);
ok((r.datos?.duplicados ?? []).length === 1, 'el mismo evento reenviado: duplicado');
r = await lote('dani', [ev('turno_iniciado', d.JB, { turno_uuid: randomUUID(), turno: 'manana' })]);
const motivoRep = r.datos?.rechazados?.[0]?.motivo ?? '';
ok(r.datos?.rechazados?.[0]?.codigo === 'TURNO_REPETIDO' && motivoRep.includes('Dani Sosa'),
   'otro «mañana» el mismo día: rechazado, diciendo quién lo abrió y a qué hora', motivoRep);
ok(e.phpJson(`echo json_encode(['n' => (int) Db::col('SELECT COUNT(*) FROM turno WHERE jornada_id = ${d.JB}')]);`).n === 1, 'y sigue habiendo un solo turno');
r = await lote('dani', [ev('turno_cerrado', d.JB, { turno_uuid: randomUUID(), fin_ms: Date.now() })]);
ok(r.datos?.rechazados?.[0]?.codigo === 'TURNO_DESCONOCIDO', 'cerrar un turno que no llegó: rechazado (el teléfono lo reintenta)', r.datos?.rechazados?.[0]?.motivo);
const cerrar1 = ev('turno_cerrado', d.JB, { turno_uuid: t1, fin_ms: Date.now(), ultimo_del_dia: false });
r = await lote('dani', [cerrar1, ev('turno_cerrado', d.JB, { turno_uuid: t1, fin_ms: Date.now() + 60e3, ultimo_del_dia: true })]);
t = turnoDe(t1);
ok((r.datos?.aceptados ?? []).length === 2 && t.estado === 'cerrado' && Number(t.ultimo_del_dia) === 0,
   'cerrar dos veces: el segundo cierre no pisa al primero', `${t.estado} · último ${t.ultimo_del_dia}`);
r = await lote('dani', [ev('turno_cerrado', d.JB, { turno_uuid: randomUUID().replace(/-/g, ''), fin_ms: Date.now() })]);
ok(r.datos?.rechazados?.[0]?.codigo === 'TURNO_INVALIDO', 'un turno sin uuid válido: rechazado con motivo');

titulo('3. Dónde no hay turnos, y quién no puede');
r = await lote('dani', [ev('turno_iniciado', d.JR, { turno_uuid: randomUUID(), turno: 'tarde' })]);
ok(r.datos?.rechazados?.[0]?.codigo === 'TURNO_NO_APLICA', 'en una ruta común: los turnos son de las campañas (S20)', r.datos?.rechazados?.[0]?.motivo);
r = await lote('otro', [ev('turno_iniciado', d.JA, { turno_uuid: randomUUID(), turno: 'tarde' })]);
ok(r.datos?.rechazados?.[0]?.motivo === 'la jornada es de otro chofer', 'un chofer de otra cuadrilla no abre turnos en la campaña');
const tCaro = randomUUID();
r = await lote('caro', [ev('turno_iniciado', d.JA, { turno_uuid: tCaro, turno: 'tarde', inicio_ms: Date.now() - 60e3 })]);
ok((r.datos?.aceptados ?? []).length === 1 && turnoDe(tCaro).chofer === 'Caro Ruiz', 'Caro, de la cuadrilla, abre la tarde en la campaña de Leo');
await lote('caro', [ev('turno_cerrado', d.JA, { turno_uuid: tCaro, fin_ms: Date.now(), ultimo_del_dia: false })]);

const dia = (await e.api('GET', '/dia', d.tok.leo)).datos.jornadas.find((j) => j.id === d.JA);
ok(dia?.usa_turnos === true && dia.turnos.length === 1 && dia.turnos[0].turno === 'tarde' && dia.turnos[0].chofer === 'Caro Ruiz',
   'la hoja de ruta de Leo trae el turno de Caro', JSON.stringify(dia?.turnos?.map((x) => x.turno + '/' + x.estado)));
const diaR = (await e.api('GET', '/dia', d.tok.dani)).datos.jornadas.find((j) => j.id === d.JR);
ok(diaR?.usa_turnos === false, 'y en la ruta común no los usa');

titulo('4. El teléfono de Leo, sin señal');
const chromium = await cargarChromium();
const navegador = await chromium.launch();
const { ctx, page, errores } = await telefono(navegador);
await e.activar(page, e.codigoPara(d.u.leo, 'TRN0AAA'));
await page.waitForSelector('#turno:not([hidden])', { timeout: 15000 });
ok(true, 'la jornada de campaña muestra la tarjeta del turno');
await ctx.setOffline(true);
await page.evaluate(() => window.dispatchEvent(new Event('offline')));

const estadoTurno = () => page.evaluate(() => ({
  abierto: !document.getElementById('turno-abierto').hidden,
  nombre: document.getElementById('turno-nombre').textContent,
  hechos: [...document.querySelectorAll('#turnos-hechos li')].map((li) => li.textContent),
  chips: [...document.querySelectorAll('[data-turno]')].map((b) => b.dataset.turno + (b.disabled ? ':usado' : '') + (b.getAttribute('aria-pressed') === 'true' ? ':elegido' : '')),
  aviso: document.getElementById('turno-aviso').hidden ? '' : document.getElementById('turno-aviso').textContent,
  dialogo: !document.getElementById('dialogo').hidden,
}));

let s = await estadoTurno();
ok(s.chips.includes('tarde:usado'), 'la tarde ya la hizo Caro: no se puede volver a elegir', s.chips.join(' '));
await page.click('.parada [data-accion="hecha"]');
await esperar(200);
s = await estadoTurno();
ok(s.aviso.includes('Primero abrí el turno') && !s.dialogo, 'sin turno abierto, «Hecha» no abre el diálogo y pide abrir el turno', s.aviso);

await page.click('[data-turno="noche"]');
// Desde FJ.8 el primer turno del día de la camioneta pide el odómetro de salida.
ok(!(await page.isHidden('#turno-odo')), 'el primer turno del día pide el odómetro de salida (FJ.8)');
await page.fill('#turno-km-inicio', '51763');
await page.click('#btn-abrir-turno');
await esperar(200);
s = await estadoTurno();
ok(s.abierto && s.nombre === 'Turno noche', 'abre el turno noche sin señal', s.nombre);

await page.reload({ waitUntil: 'load' });
await page.waitForSelector('#turno:not([hidden])', { timeout: 15000 });
s = await estadoTurno();
ok(s.abierto && s.nombre === 'Turno noche', 'recargar la app sin señal no lo pierde');

await page.click('.parada [data-accion="hecha"]');
await esperar(200);
s = await estadoTurno();
ok(s.dialogo, 'con el turno abierto, «Hecha» abre el diálogo de la parada');
await page.click('#dlg-cancelar');

await page.click('#btn-cerrar');
await esperar(200);
const errCierre = await page.textContent('#cierre-error');
ok(/Cerrá primero el turno/.test(errCierre), 'con el turno abierto no se cierra la jornada', errCierre.trim());

await page.click('#btn-cerrar-turno');
await page.waitForSelector('#dialogo-turno:not([hidden])');
await page.click('#trn-confirmar');
const errTurno = await page.textContent('#trn-error');
ok(/último turno/.test(errTurno), 'cerrar sin decir si es el último: lo pide', errTurno);
await page.click('[data-ultimo="no"]');
// Desde FJ.9 el cierre pregunta si se cargó combustible.
await page.click('[data-combustible="no"]');
await page.click('#trn-confirmar');
await esperar(200);
s = await estadoTurno();
ok(!s.abierto && s.hechos.some((h) => h.includes('Noche')) && s.chips.includes('noche:usado'),
   'el turno queda cerrado, figura entre los hechos y la noche ya no se elige', s.hechos.join(' | '));
const cola = await page.evaluate(async () => (await import('/app/js/cola.js')).pendientes().then((p) => p.map((x) => x.tipo)));
ok(cola.includes('turno_iniciado') && cola.includes('turno_cerrado'), 'la apertura y el cierre esperan en la cola', cola.join(', '));

titulo('5. Vuelve la señal');
await ctx.setOffline(false);
await page.evaluate(async () => {
  window.dispatchEvent(new Event('online'));
  const { sincronizarAhora } = await import('/app/js/sync.js');
  await sincronizarAhora().catch(() => {});
});
await esperar(1500);
const noche = e.phpJson(`echo json_encode(Db::una("SELECT t.estado, t.ultimo_del_dia, u.nombre AS chofer FROM turno t JOIN usuario u ON u.id = t.chofer_id WHERE t.jornada_id = ${d.JA} AND t.turno = 'noche'") ?? new stdClass);`);
ok(noche.estado === 'cerrado' && Number(noche.ultimo_del_dia) === 0 && noche.chofer === 'Leo Díaz',
   'el servidor tiene el turno noche de Leo, cerrado y no último', JSON.stringify(noche));
const quedan = await page.evaluate(async () => (await import('/app/js/cola.js')).cuantosPendientes());
ok(quedan.total === 0, 'la cola queda vacía', String(quedan.total));
await page.reload({ waitUntil: 'load' });
await page.waitForSelector('#turno:not([hidden])', { timeout: 15000 });
await esperar(800);
s = await estadoTurno();
ok(s.hechos.length === 2 && s.chips.includes('noche:usado') && s.chips.includes('tarde:usado'),
   'con la hoja de ruta del servidor: la tarde de Caro y la noche de Leo', s.hechos.join(' | '));
ok(errores.length === 0, 'cero errores de JavaScript y cero diálogos nativos', errores.slice(0, 3).join(' | '));
await navegador.close();

await fin(e, 'TURNOS (FJ.5)');
