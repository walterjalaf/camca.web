// ============================================================
// Odómetro declarado por el chofer. Paso FJ.8.
//
// La app de Juli lo pedía pero no lo guardaba en su base, aceptaba letras,
// leía «45.820» como 45,82 km, no controlaba que el final fuera mayor que el
// inicio, y lo guardaba por fecha y no por camión. Acá:
//   - el servidor: «51.763» es 51763; «51,7» o «abc» no son un odómetro; una
//     lectura repetida con otro número se rechaza diciendo cuál está; lo que
//     no cierra (inicio menor que el último fin, fin menor que el inicio, más
//     de 1.000 km en un día) se guarda OBSERVADO con el porqué; el fin escribe
//     los km de la jornada como «declarados»; sin camioneta no hay odómetro;
//     y si lo declarado no coincide con el GPS es un desvío (S24).
//   - el teléfono, sin señal: lo pide al abrir el primer turno y al cerrar el
//     último, frena lo que no cierra, y la foto del tablero es optativa.
//
// Uso:
//   npm run build
//   CAMCA_PRIV=/ruta/a/camca_priv node tools/prueba_odometro.mjs
// ============================================================

import { randomUUID } from 'node:crypto';
import path from 'node:path';
import { Entorno, ok, titulo, fin, cargarChromium, telefono, esperar, hoyArt } from './_entorno.mjs';

titulo('1. Dos camionetas en campaña hoy, con su último registro de ayer');
const e = await Entorno.levantar({ base: 'camca_prueba_odometro', puerto: 8795 });
const HOY = hoyArt();
const AYER = new Date(Date.parse(HOY + 'T12:00:00Z') - 86400e3).toISOString().slice(0, 10);
const MANIANA = new Date(Date.parse(HOY + 'T12:00:00Z') + 86400e3).toISOString().slice(0, 10);
const d = e.phpJson(`
  $hoy = '${HOY}';
  Db::q("INSERT INTO cliente (nombre, provisorio, creado_utc) VALUES ('Los Azules', 0, UTC_TIMESTAMP())"); $cli = Db::insertarId();
  $u = static function (string $n): int { Db::q("INSERT INTO usuario (nombre, rol, activo, creado_utc) VALUES (:n, 'chofer', 1, UTC_TIMESTAMP())", [':n' => $n]); return Db::insertarId(); };
  $uLeo = $u('Leo Díaz'); $uCaro = $u('Caro Ruiz');
  $cua = static function (string $n, string $dni, int $uid): int {
    $p = Recursos::altaPersona(['nombre' => $n, 'dni' => $dni, 'rol_operativo' => 'chofer', 'usuario_id' => $uid], null)['id'];
    $c = Recursos::crearCuadrilla('Cuadrilla de ' . $n, null)['id']; Recursos::agregarMiembro($c, $p, null); return $c;
  };
  $cLeo = $cua('Leo Díaz', '35999888', $uLeo); $cCaro = $cua('Caro Ruiz', '33444555', $uCaro);
  $v1 = Recursos::altaVehiculo(['patente' => 'AH649FI'], null)['id'];
  $v2 = Recursos::altaVehiculo(['patente' => 'AC456EF'], null)['id'];
  // Con sitio: los desvíos se calculan sobre las paradas de la jornada. Es un
  // punto de Los Azules (una campaña no acepta el de otro cliente) en el mismo
  // lugar que el primero del dataset.
  $s0 = Db::una('SELECT lat, lon FROM sitio ORDER BY id LIMIT 1');
  $sitio = Sitio::guardar(['cliente_id' => $cli, 'nombre' => 'Km 22', 'lat' => $s0['lat'], 'lon' => $s0['lon']], null)['id'];
  $A = Asignacion::crearCampana(['nombre' => 'Los Azules — Leo', 'cliente_id' => $cli, 'sitio_id' => $sitio, 'desde' => $hoy, 'hasta' => '${MANIANA}', 'cuadrilla_id' => $cLeo, 'vehiculo_id' => $v1], null);
  $B = Asignacion::crearCampana(['nombre' => 'Los Azules — Caro', 'cliente_id' => $cli, 'desde' => $hoy, 'hasta' => $hoy, 'cuadrilla_id' => $cCaro, 'vehiculo_id' => $v2], null);
  foreach ([[$v1, 51700], [$v2, 30000]] as [$v, $km]) {
    Db::q("INSERT INTO odometro_lectura (uuid, vehiculo_id, fecha, momento, km, estado, leido_utc, creado_utc) VALUES (UUID(), :v, '${AYER}', 'fin', :k, 'vigente', UTC_TIMESTAMP(), UTC_TIMESTAMP())", [':v' => $v, ':k' => $km]);
  }
  $ruta = (int) Db::col('SELECT id FROM ruta_plantilla ORDER BY id LIMIT 1');
  Db::q("INSERT INTO jornada (fecha, ruta_id, chofer_id, estado, creado_utc) VALUES (:f, :r, :c, 'planificada', UTC_TIMESTAMP())", [':f' => $hoy, ':r' => $ruta, ':c' => $uLeo]);
  echo json_encode(['J1' => $A['jornadas'][0], 'J1b' => $A['jornadas'][1], 'J2' => $B['jornadas'][0], 'JR' => Db::insertarId(), 'v1' => $v1, 'v2' => $v2,
                    'uCaro' => $uCaro, 'tLeo' => Sesion::crear($uLeo, 'chofer')['token']]);`);
ok(d.J1 && d.J2, 'Leo con AH649FI (ayer terminó en 51.700 km) y Caro con AC456EF (ayer 30.000 km)');

const lote = (eventos) => e.api('POST', '/sync/lote', d.tLeo, { eventos });
const lec = (jornada, momento, km, extra = {}) => ({ uuid: randomUUID(), tipo: 'odometro_declarado', jornada_id: jornada, parada_orden: null, ronda: 0,
  ocurrido_ms: Date.now(), datos: { lectura_uuid: randomUUID(), momento, km, ...extra } });
const fila = (v, f, m) => e.phpJson(`echo json_encode(Db::una("SELECT km, estado, observacion FROM odometro_lectura WHERE vehiculo_id = ${v} AND fecha = '${f}' AND momento = '${m}'") ?? new stdClass);`);
const jor = (j) => e.phpJson(`echo json_encode(Db::una("SELECT km_odo, km_fuente FROM jornada WHERE id = ${j}"));`);

titulo('2. El servidor lee y guarda');
const ini = lec(d.J1, 'inicio', '51.763');
let r = await lote([ini]);
ok((r.datos?.aceptados ?? []).length === 1 && Number(fila(d.v1, HOY, 'inicio').km) === 51763, '«51.763» con punto de miles es 51.763 km, no 51,763', String(fila(d.v1, HOY, 'inicio').km));
ok(fila(d.v1, HOY, 'inicio').estado === 'vigente', 'y es mayor que el último fin (51.700): vigente');
r = await lote([ini]);
ok((r.datos?.duplicados ?? []).length === 1, 'reenviado: duplicado');
r = await lote([lec(d.J1, 'inicio', 51763)]);
ok((r.datos?.aceptados ?? []).length === 1 && e.phpJson(`echo json_encode(['n' => (int) Db::col("SELECT COUNT(*) FROM odometro_lectura WHERE vehiculo_id = ${d.v1} AND fecha = '${HOY}'")]);`).n === 1,
   'el mismo número desde otro teléfono de la cuadrilla: aceptado, sin otra fila');
r = await lote([lec(d.J1, 'inicio', 51790)]);
ok(r.datos?.rechazados?.[0]?.codigo === 'ODOMETRO_REPETIDO' && /51\.763 km/.test(r.datos.rechazados[0].motivo), 'otro número para la misma salida: rechazado diciendo cuál está', r.datos?.rechazados?.[0]?.motivo);
for (const malo of ['51,7', 'abc', '5176300000', '']) {
  r = await lote([lec(d.J1, 'fin', malo)]);
  ok(r.datos?.rechazados?.[0]?.codigo === 'ODOMETRO_INVALIDO', `«${malo}» no es un odómetro`, r.datos?.rechazados?.[0]?.motivo);
}
r = await lote([lec(d.J1, 'fin', 51842)]);
ok(fila(d.v1, HOY, 'fin').estado === 'vigente', 'llegada 51.842: vigente');
const j1 = jor(d.J1);
ok(Number(j1.km_odo) === 79 && j1.km_fuente === 'declarado', 'y la jornada queda con 79 km declarados', JSON.stringify(j1));
r = await e.api('POST', '/sync/lote', d.tLeo, { eventos: [lec(d.JR, 'inicio', 1000)] });
ok(r.datos?.rechazados?.[0]?.codigo === 'SIN_VEHICULO', 'sin camioneta asignada no hay odómetro', r.datos?.rechazados?.[0]?.motivo);
r = await e.api('POST', '/sync/lote', d.tLeo, { eventos: [lec(d.J1b, 'fin', 52000)] });
ok(r.datos?.rechazados?.[0]?.codigo === 'ODOMETRO_SIN_SALIDA', 'una llegada sin salida se rechaza para reintentar (la salida puede venir de otro teléfono)', r.datos?.rechazados?.[0]?.motivo);

titulo('3. Lo que no cierra se guarda observado, con el porqué');
r = await lote([lec(d.J1b, 'inicio', 51000)]);
let o = fila(d.v1, MANIANA, 'inicio');
ok(o.estado === 'observada' && /Menor que el último fin de la camioneta \(51\.842 km/.test(o.observacion), 'mañana sale con 51.000, menos que hoy al llegar', o.observacion);
r = await lote([lec(d.J1b, 'fin', 50990)]);
o = fila(d.v1, MANIANA, 'fin');
ok(o.estado === 'observada' && /Menor que el de salida/.test(o.observacion), 'y llega con menos de lo que salió', o.observacion);
ok(jor(d.J1b).km_fuente === 'ninguna', 'una llegada observada no escribe los km de la jornada');

titulo('4. Lo declarado contra el GPS');
e.phpCodigo(`
  Db::q("INSERT INTO gps_unidad (wialon_id, nombre, vehiculo_id, reporta_odo, activa, creado_utc) VALUES (101, 'AH649FI', ${d.v1}, 1, 1, UTC_TIMESTAMP())");
  $u = Db::insertarId();
  $t0 = strtotime('${HOY} 11:00:00');
  foreach ([[0, 51763000], [3600, 51780000], [7200, 51800000]] as [$s, $odo]) {
    Db::q("INSERT INTO gps_posicion (unidad_id, ts_utc, lat, lon, velocidad, odo_m) VALUES (:u, :t, -31.39, -69.72, 40, :o)", [':u' => $u, ':t' => gmdate('Y-m-d H:i:s', $t0 + $s), ':o' => $odo]);
  }`);
const tSup = e.phpJson(`Db::q("INSERT INTO usuario (nombre, email, rol, activo, creado_utc) VALUES ('Coord', 'c@x.test', 'supervisor', 1, UTC_TIMESTAMP())"); echo json_encode(['t' => Sesion::crear(Db::insertarId(), 'supervisor')['token']]);`).t;
let des = (await e.api('GET', `/desvios?desde=${HOY}&hasta=${HOY}`, tSup)).datos?.desvios ?? [];
let dk = des.find((x) => x.jornada_id === d.J1 && x.tipo === 'km');
ok(dk && /declaró 79,0 km/.test(dk.detalle) && /GPS registró 37,0 km por odómetro/.test(dk.detalle), '79 declarados contra 37 del GPS: desvío de km', dk?.detalle);
e.phpCodigo(`Db::q("UPDATE gps_posicion SET odo_m = 51841000 WHERE odo_m = 51800000");`);
des = (await e.api('GET', `/desvios?desde=${HOY}&hasta=${HOY}`, tSup)).datos?.desvios ?? [];
ok(!des.some((x) => x.jornada_id === d.J1 && x.tipo === 'km'), '79 contra 78 del GPS: dentro del 10 %, sin desvío');

const od = (await e.api('GET', '/dia', d.tLeo)).datos.jornadas.find((j) => j.id === d.J1).odometro;
ok(od.inicio.km === 51763 && od.fin.km === 51842 && od.ultimo_fin.km === 51700 && od.patente === 'AH649FI', 'la hoja de ruta trae lo cargado hoy y el último fin anterior', JSON.stringify(od));

titulo('5. El teléfono de Caro, sin señal');
const fotoArchivo = path.join(e.PRIV, 'tablero.png');
e.phpCodigo(`$i = imagecreatetruecolor(800, 600); imagefill($i, 0, 0, imagecolorallocate($i, 20, 20, 20)); imagepng($i, '${fotoArchivo.split(path.sep).join('/')}');`);
const chromium = await cargarChromium();
const navegador = await chromium.launch();
const { ctx, page, errores } = await telefono(navegador);
await e.activar(page, e.codigoPara(d.uCaro, 'CAR0DDM'));
await page.waitForSelector('#turno-odo:not([hidden])', { timeout: 15000 });
const nota = await page.textContent('#turno-odo-nota');
ok(/AC456EF/.test(nota) && /30\.000 km/.test(nota), 'pide el odómetro de salida y dice el último de la camioneta', nota);
await ctx.setOffline(true);
await page.evaluate(() => window.dispatchEvent(new Event('offline')));
const abrirCon = async (km) => {
  await page.fill('#turno-km-inicio', km);
  await page.click('#btn-abrir-turno');
  await esperar(150);
  return (await page.textContent('#turno-error')).trim();
};
ok(/menor que el último de la camioneta: 30\.000 km/.test(await abrirCon('29.999')), 'menor que el último: no abre');
ok(/sólo números/.test(await abrirCon('30,5')), 'con decimales: no abre');
ok(/sólo números/.test(await abrirCon('30a12')), 'con letras: no abre');
const [chooser] = await Promise.all([page.waitForEvent('filechooser'), page.click('#turno-odo-foto')]);
await chooser.setFiles(fotoArchivo);
await page.waitForFunction(() => document.getElementById('turno-odo-foto').textContent.includes('cargada'));
ok(true, 'la foto del tablero es optativa y se puede sacar');
ok((await abrirCon('30.120')) === '' && !(await page.isHidden('#turno-abierto')), '30.120: abre el turno');
ok(/Salida: 30\.120 km/.test(await page.textContent('#turno-odo-dato')), 'y la tarjeta muestra la salida');

await page.click('#btn-cerrar-turno');
await page.waitForSelector('#dialogo-turno:not([hidden])');
await page.click('[data-ultimo="si"]');
await page.waitForSelector('#trn-odo:not([hidden])');
// Desde FJ.9 el cierre pregunta si se cargó combustible.
await page.click('[data-combustible="no"]');
const cerrarCon = async (km) => {
  await page.fill('#trn-km-fin', km);
  await page.click('#trn-confirmar');
  await esperar(150);
  return (await page.textContent('#trn-error')).trim();
};
ok(/menor que el de salida \(30\.120 km\)/.test(await cerrarCon('30.050')), 'llegada menor que la salida: no cierra');
ok(/Son 1\.380 km en un día/.test(await cerrarCon('31.500')), 'más de 1.000 km en un día: pide revisar');
ok((await cerrarCon('30.199')) === '' && await page.isHidden('#dialogo-turno'), '30.199: cierra');
ok(/Recorrido: 79 km/.test(await page.textContent('#turno-odo-dato')), 'y la tarjeta dice el recorrido: 79 km');

// La cola sale en el orden en que se cargó (antes salía por uuid, al azar:
// la llegada podía viajar antes que la salida). Con 12 eventos más, la
// chance de que salgan en orden por casualidad es 1 en 479 millones.
await page.evaluate(async () => {
  const c = await import('/app/js/cola.js');
  for (let i = 0; i < 12; i++) await c.encolar('prueba_orden', { i });
});
const orden = await page.evaluate(async () => (await (await import('/app/js/cola.js')).pendientes())
  .map((x) => x.tipo === 'odometro_declarado' ? 'odo:' + x.datos.momento : x.tipo === 'prueba_orden' ? 'p' + x.datos.i : x.tipo));
const esperado = ['turno_iniciado', 'odo:inicio', 'turno_cerrado', 'odo:fin', ...Array.from({ length: 12 }, (_, i) => 'p' + i)];
ok(JSON.stringify(orden) === JSON.stringify(esperado), 'la cola sale en el orden en que se cargó', orden.join(' '));

titulo('6. Vuelve la señal');
await ctx.setOffline(false);
for (let i = 0; i < 3; i++) {
  await page.evaluate(async () => { const { sincronizarAhora } = await import('/app/js/sync.js'); await sincronizarAhora().catch(() => {}); });
  await esperar(700);
}
const lCaro = e.phpJson(`echo json_encode(Db::todas("SELECT o.momento, o.km, o.estado, e.categoria FROM odometro_lectura o LEFT JOIN evidencia e ON e.uuid = o.foto_uuid AND e.completa = 1 WHERE o.vehiculo_id = ${d.v2} AND o.fecha = '${HOY}' ORDER BY o.momento"));`);
ok(lCaro.length === 2 && lCaro[0].momento === 'inicio' && Number(lCaro[0].km) === 30120 && lCaro[0].categoria === 'odometro',
   'el servidor tiene la salida con la foto del tablero', JSON.stringify(lCaro[0]));
ok(lCaro[1]?.momento === 'fin' && Number(lCaro[1].km) === 30199 && lCaro[1].estado === 'vigente', 'y la llegada', JSON.stringify(lCaro[1]));
const j2 = jor(d.J2);
ok(Number(j2.km_odo) === 79 && j2.km_fuente === 'declarado', 'la jornada de Caro: 79 km declarados', JSON.stringify(j2));
ok(errores.length === 0, 'cero errores de JavaScript y cero diálogos nativos', errores.slice(0, 3).join(' | '));
await navegador.close();

await fin(e, 'ODÓMETRO DECLARADO (FJ.8)');
