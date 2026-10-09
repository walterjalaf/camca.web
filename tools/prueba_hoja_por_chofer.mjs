// ============================================================
// Varias rutas y varios choferes el mismo día. Paso FJ.3.
//
// La plataforma nació con el dataset de un solo camión: una ruta por día de
// la semana (clave única en el esquema), el cron planificaba una sola, GET /dia
// devolvía TODAS las jornadas de la semana a cualquier chofer y la app elegía
// la jornada por fecha. Con Los Azules sale un segundo camión el mismo día:
// cada chofer veía la ruta del otro y la segunda jornada del día no se podía
// abrir.
//
// La regla (Jornada::puedeEscribir y Jornada::condicionVisible): un chofer ve
// y trabaja la jornada que es suya, la de la cuadrilla a la que está asignado
// ese día, o una sin asignar y sin dueño (que toma el primero que la trabaja).
//
// Uso:
//   npm run build
//   CAMCA_PRIV=/ruta/a/camca_priv node tools/prueba_hoja_por_chofer.mjs
// ============================================================

import { randomUUID } from 'node:crypto';
import path from 'node:path';
import { Entorno, ok, titulo, fin, cargarChromium, telefono, hoyArt } from './_entorno.mjs';

titulo('1. Tres jornadas hoy, dos cuadrillas y cuatro choferes');
const e = await Entorno.levantar({ base: 'camca_prueba_hoja', puerto: 8792 });
const HOY = hoyArt();
const d = e.phpJson(`
  $hoy = '${HOY}';
  $rutas = array_map('intval', array_column(Db::todas('SELECT id FROM ruta_plantilla ORDER BY id'), 'id'));
  $jornada = static function (int $ruta) use ($hoy): int {
    Db::q("INSERT INTO jornada (fecha, ruta_id, estado, creado_utc) VALUES (:f, :r, 'planificada', UTC_TIMESTAMP())", [':f' => $hoy, ':r' => $ruta]);
    $j = Db::insertarId();
    Db::q("INSERT INTO parada_ejecucion (jornada_id, sitio_id, orden, cantidad_plan, estado, origen)
           SELECT :j, sitio_id, orden, cantidad, 'planificada', 'ninguno' FROM parada_plantilla WHERE ruta_id = :r", [':j' => $j, ':r' => $ruta]);
    return $j;
  };
  $JA = $jornada($rutas[0]); $JB = $jornada($rutas[1]); $JX = $jornada($rutas[2]);
  $chofer = static function (string $n): int {
    Db::q("INSERT INTO usuario (nombre, rol, activo, creado_utc) VALUES (:n, 'chofer', 1, UTC_TIMESTAMP())", [':n' => $n]);
    return Db::insertarId();
  };
  $u = ['ana' => $chofer('Ana'), 'beto' => $chofer('Beto'), 'caro' => $chofer('Caro'), 'dani' => $chofer('Dani')];
  $persona = static function (string $n, int $usuario, string $dni): int {
    Db::q("INSERT INTO persona (nombre, dni, rol_operativo, usuario_id, activa, creado_utc) VALUES (:n, :d, 'chofer', :u, 1, UTC_TIMESTAMP())",
          [':n' => $n, ':d' => $dni, ':u' => $usuario]);
    return Db::insertarId();
  };
  $p = ['ana' => $persona('Ana', $u['ana'], '30111111'), 'beto' => $persona('Beto', $u['beto'], '30222222'), 'caro' => $persona('Caro', $u['caro'], '30333333')];
  $asignar = static function (string $cuadrilla, int $jornada, array $personas) use ($hoy): void {
    Db::q("INSERT INTO cuadrilla (nombre, activa, creado_utc) VALUES (:n, 1, UTC_TIMESTAMP())", [':n' => $cuadrilla]);
    $c = Db::insertarId();
    Db::q("INSERT INTO asignacion (fecha, cuadrilla_id, jornada_id, estado, cuadrilla_dia, jornada_viva, creado_utc)
           VALUES (:f, :c, :j, 'planificada', :cd, :j2, UTC_TIMESTAMP())", [':f' => $hoy, ':c' => $c, ':j' => $jornada, ':cd' => "$c:$hoy", ':j2' => $jornada]);
    $a = Db::insertarId();
    foreach ($personas as $pid) Db::q("INSERT INTO asignacion_persona (asignacion_id, persona_id, fecha, persona_dia) VALUES (:a, :p, :f, :k)",
                                      [':a' => $a, ':p' => $pid, ':f' => $hoy, ':k' => "$pid:$hoy"]);
  };
  $asignar('Cuadrilla Norte', $JA, [$p['ana'], $p['caro']]);
  $asignar('Cuadrilla Sur', $JB, [$p['beto']]);
  $tok = [];
  foreach ($u as $k => $id) $tok[$k] = Sesion::crear($id, 'chofer')['token'];
  echo json_encode(['rutas' => $rutas, 'JA' => $JA, 'JB' => $JB, 'JX' => $JX, 'u' => $u, 'tok' => $tok]);`);
ok(d.JA && d.JB && d.JX, 'jornadas de hoy: A (Cuadrilla Norte: Ana y Caro), B (Cuadrilla Sur: Beto) y X (sin asignar)');

const idsDe = async (quien) => ((await e.api('GET', '/dia', d.tok[quien])).datos?.jornadas ?? []).map((j) => j.id).sort((a, b) => a - b);
const lista = (...ids) => ids.sort((a, b) => a - b).join(',');

titulo('2. Cada uno ve lo suyo');
ok((await idsDe('ana')).join(',') === lista(d.JA, d.JX), 'Ana ve A (su cuadrilla) y X (sin asignar), no B', (await idsDe('ana')).join(','));
ok((await idsDe('beto')).join(',') === lista(d.JB, d.JX), 'Beto ve B y X, no A', (await idsDe('beto')).join(','));
ok((await idsDe('caro')).join(',') === lista(d.JA, d.JX), 'Caro, de la misma cuadrilla que Ana, ve A y X');
ok((await idsDe('dani')).join(',') === lista(d.JX), 'Dani, sin cuadrilla, ve sólo X', (await idsDe('dani')).join(','));

titulo('3. Quién puede cargar en cada una');
const ev = (tipo, jornada, orden, datos = {}) => ({ uuid: randomUUID(), tipo, jornada_id: jornada, parada_orden: orden, ronda: 0, ocurrido_ms: Date.now(), datos });
let r = await e.api('POST', '/sync/lote', d.tok.ana, { eventos: [ev('arribo', d.JA, 1, { desde_ms: Date.now() })] });
ok((r.datos?.aceptados ?? []).length === 1, 'Ana carga en A');
const duenoA = e.phpJson(`echo json_encode(['c' => (int) Db::col('SELECT chofer_id FROM jornada WHERE id = ${d.JA}')]);`).c;
ok(duenoA === d.u.ana, 'y A queda a su nombre', String(duenoA));
r = await e.api('POST', '/sync/lote', d.tok.caro, { eventos: [ev('parada_cerrada', d.JA, 2, { cantidad_real: 1, origen: 'manual' })] });
ok((r.datos?.aceptados ?? []).length === 1, 'Caro, de la misma cuadrilla, también carga en A aunque ya sea de Ana');
r = await e.api('POST', '/sync/lote', d.tok.beto, { eventos: [ev('parada_cerrada', d.JA, 3, { cantidad_real: 1, origen: 'manual' })] });
ok(r.datos?.rechazados?.[0]?.motivo === 'la jornada es de otro chofer', 'Beto no carga en A', r.datos?.rechazados?.[0]?.motivo);
const p3 = e.phpJson(`echo json_encode(['e' => Db::col('SELECT estado FROM parada_ejecucion WHERE jornada_id = ${d.JA} AND orden = 3')]);`).e;
ok(p3 === 'planificada', 'y la parada 3 de A sigue como estaba', p3);
r = await e.api('POST', '/sync/lote', d.tok.dani, { eventos: [ev('parada_cerrada', d.JB, 1, { cantidad_real: 1, origen: 'manual' })] });
ok((r.datos?.rechazados ?? []).length === 1, 'Dani no carga en B, que está asignada a otra cuadrilla aunque no tenga dueño');
const duenoB = e.phpJson(`echo json_encode(['c' => Db::col('SELECT chofer_id FROM jornada WHERE id = ${d.JB}')]);`).c;
ok(duenoB === null, 'y B no queda a nombre de nadie por ese intento', String(duenoB));

titulo('4. La jornada sin asignar la toma el primero');
r = await e.api('POST', '/sync/lote', d.tok.dani, { eventos: [ev('arribo', d.JX, 1, { desde_ms: Date.now() })] });
ok((r.datos?.aceptados ?? []).length === 1, 'Dani carga en X');
ok((await idsDe('ana')).join(',') === lista(d.JA), 'desde ahí Ana ya no ve X', (await idsDe('ana')).join(','));
ok((await idsDe('dani')).join(',') === lista(d.JX), 'y Dani la sigue viendo');
r = await e.api('POST', '/sync/lote', d.tok.ana, { eventos: [ev('arribo', d.JX, 2, { desde_ms: Date.now() })] });
ok(r.datos?.rechazados?.[0]?.motivo === 'la jornada es de otro chofer', 'ni puede cargar en ella');

titulo('5. El estado de sincronización, de la jornada propia');
r = await e.api('GET', '/sync/estado', d.tok.beto);
ok(r.datos?.jornada?.id === d.JB, 'Beto recibe el estado de B, no el de la primera jornada del día', String(r.datos?.jornada?.id));
r = await e.api('GET', '/sync/estado?jornada_id=' + d.JA, d.tok.beto);
ok(r.datos?.jornada === null, 'pidiendo A, que no es suya, no recibe nada');
r = await e.api('GET', '/sync/estado?jornada_id=' + d.JA, d.tok.caro);
ok(r.datos?.jornada?.id === d.JA, 'Caro sí, porque es de su cuadrilla');

titulo('6. El cron planifica TODAS las rutas del día');
const pl = e.phpJson(`
  $f = gmdate('Y-m-d', time() - 3 * 3600 + 86400);
  if ((int) date('N', strtotime($f)) === 7) $f = gmdate('Y-m-d', time() - 3 * 3600);
  $dia = (int) date('N', strtotime($f));
  $rutas = array_map('intval', array_column(Db::todas('SELECT id FROM ruta_plantilla ORDER BY id'), 'id'));
  $dos = [$rutas[3], $rutas[4]];
  Db::q('UPDATE ruta_plantilla SET dia_semana = :d WHERE id IN (' . implode(',', $dos) . ')', [':d' => $dia]);
  echo json_encode(['f' => $f, 'dos' => $dos, 'en_ese_dia' => (int) Db::col('SELECT COUNT(*) FROM ruta_plantilla WHERE dia_semana = :d AND activa = 1', [':d' => $dia])]);`);
ok(pl.en_ese_dia >= 2, 'dos rutas activas el mismo día de la semana (antes el esquema no lo permitía)', pl.en_ese_dia + ' rutas');
const contar = () => e.phpJson(`echo json_encode(['n' => (int) Db::col("SELECT COUNT(*) FROM jornada WHERE fecha = '${pl.f}' AND ruta_id IN (${pl.dos.join(',')})"),
  'p' => (int) Db::col("SELECT COUNT(*) FROM parada_ejecucion pe JOIN jornada j ON j.id = pe.jornada_id WHERE j.fecha = '${pl.f}' AND j.ruta_id IN (${pl.dos.join(',')})"),
  'pp' => (int) Db::col("SELECT COUNT(*) FROM parada_plantilla WHERE ruta_id IN (${pl.dos.join(',')}) AND activa = 1")]);`);
e.php([path.join(process.cwd(), 'dist', 'api', 'cli', 'planificar_dia.php')]);
const c1 = contar();
ok(c1.n === 2, 'el cron crea las dos jornadas', c1.n + ' jornadas el ' + pl.f);
ok(c1.p === c1.pp, 'con todas sus paradas', c1.p + ' de ' + c1.pp);
e.php([path.join(process.cwd(), 'dist', 'api', 'cli', 'planificar_dia.php')]);
const c2 = contar();
ok(c2.n === 2 && c2.p === c1.p, 'correrlo de nuevo no duplica nada', c2.n + ' jornadas, ' + c2.p + ' paradas');

titulo('7. En el teléfono: dos jornadas el mismo día');
// Una cuarta jornada de hoy, sin asignar: Caro ve A (su cuadrilla) y esta.
const JY = e.phpJson(`
  $r = (int) Db::col('SELECT id FROM ruta_plantilla ORDER BY id DESC LIMIT 1');
  Db::q("INSERT INTO jornada (fecha, ruta_id, estado, creado_utc) VALUES ('${HOY}', :r, 'planificada', UTC_TIMESTAMP())", [':r' => $r]);
  $j = Db::insertarId();
  Db::q("INSERT INTO parada_ejecucion (jornada_id, sitio_id, orden, cantidad_plan, estado, origen)
         SELECT :j, sitio_id, orden, cantidad, 'planificada', 'ninguno' FROM parada_plantilla WHERE ruta_id = :r", [':j' => $j, ':r' => $r]);
  echo json_encode(['id' => $j, 'ruta' => Db::col('SELECT nombre FROM ruta_plantilla WHERE id = :r', [':r' => $r]),
                    'paradas' => (int) Db::col('SELECT COUNT(*) FROM parada_ejecucion WHERE jornada_id = :j', [':j' => $j])]);`);
const chromium = await cargarChromium();
const navegador = await chromium.launch();
const { page, errores } = await telefono(navegador);
await e.activar(page, e.codigoPara(d.u.caro, 'CAR0AAA'));
await page.waitForSelector('#resumen:not([hidden])', { timeout: 15000 });
// Las de mañana que planificó el cron en la sección 6 también son suyas (sin
// asignar): lo que importa es que HOY hay dos.
const pestanias = await page.$$eval('#dias .dia-tab', (bs) => bs.map((b) => b.textContent));
ok(pestanias.filter((t) => t.includes('(hoy)')).length === 2, 'Caro ve dos pestañas de hoy', pestanias.join(' | '));
await page.click('#dias .dia-tab:nth-child(2)');
await page.waitForTimeout(300);
const segunda = await page.evaluate(() => ({ ruta: document.getElementById('resumen-ruta').textContent, paradas: document.querySelectorAll('.parada').length }));
const primera = (await e.api('GET', '/dia', d.tok.caro)).datos.jornadas;
const esperada = primera[1];
ok(segunda.ruta === esperada.ruta && segunda.paradas === esperada.paradas.length,
   'tocar la segunda abre la segunda (antes, por fecha, se abría siempre la primera)', segunda.ruta + ' · ' + segunda.paradas + ' paradas');
await page.click('#dias .dia-tab:nth-child(1)');
await page.waitForTimeout(300);
const vuelta = await page.evaluate(() => document.getElementById('resumen-ruta').textContent);
ok(vuelta === primera[0].ruta, 'y la primera vuelve a la primera', vuelta);
ok(JY.id > 0, 'la jornada sin asignar es la de ' + JY.ruta);
ok(errores.length === 0, 'cero errores de JavaScript', errores.slice(0, 3).join(' | '));
await navegador.close();

await fin(e, 'HOJA DE RUTA POR CHOFER (FJ.3)');
