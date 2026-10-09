<?php
declare(strict_types=1);

/**
 * Las campañas generan jornadas. Paso FJ.4.
 *
 * Una campaña (F3.7, Los Azules: varios días en altura con su cuadrilla, su
 * camioneta y sus baños) creaba una asignación por día y NINGUNA jornada: el
 * chofer no tenía hoja de ruta, no había dónde cargar lo hecho y de ahí no
 * salía R28, remito ni certificación. Ahora cada día tiene su jornada, con
 * `ruta_id` NULL y `campana_id`; todo lo que unía la jornada a su ruta con un
 * JOIN interno la hacía desaparecer de los informes, y se pasó a LEFT JOIN.
 *
 * Uso:
 *   npm run build
 *   CAMCA_PRIV=/ruta/a/camca_priv  php tools/prueba_jornadas_campana.php
 */

require __DIR__ . '/_prueba.php';

Prueba::preparar('camca_prueba_campana');
$ok = [Prueba::class, 'ok'];
$titulo = [Prueba::class, 'titulo'];
$S = Prueba::supervisor('coord@camca.test', 'supervisor');
$post = static fn(string $r, array $d) => Prueba::http('POST', '/api/v1/' . $r, $d, $S['token']);
$get = static fn(string $r, ?string $t = null) => Prueba::http('GET', '/api/v1/' . $r, null, $t ?? $S['token']);
$cod = static fn(array $r) => $r['json']['error']['codigo'] ?? ('HTTP ' . $r['estado']);

// ===========================================================================
$titulo('1. Los Azules: cliente, punto de servicio, cuadrilla, camioneta y baños');
$hoy = gmdate('Y-m-d', time() - 3 * 3600);
$dia = static fn(int $n) => gmdate('Y-m-d', strtotime($hoy . ' 12:00:00 UTC') + $n * 86400);
Db::q("INSERT INTO cliente (nombre, provisorio, creado_utc) VALUES ('Los Azules', 0, UTC_TIMESTAMP())");
$cliente = Db::insertarId();
Db::q("INSERT INTO sitio (codigo, nombre, cliente_id, lat, lon, radio_m, permanencia_seg, creado_utc)
       VALUES ('LA-PREDIO', 'Predio Calingasta', :c, -31.3554, -69.4439, 150, 60, UTC_TIMESTAMP())", [':c' => $cliente]);
$sitio = Db::insertarId();
$usuario = static function (string $n): int {
    Db::q("INSERT INTO usuario (nombre, rol, activo, creado_utc) VALUES (:n, 'chofer', 1, UTC_TIMESTAMP())", [':n' => $n]);
    return Db::insertarId();
};
$uLeo = $usuario('Leo Díaz');
$uOtro = $usuario('Otro chofer');
$leo = Recursos::altaPersona(['nombre' => 'Leo Díaz', 'dni' => '35999888', 'rol_operativo' => 'chofer', 'usuario_id' => $uLeo], null)['id'];
$eva = Recursos::altaPersona(['nombre' => 'Eva Ruiz', 'dni' => '33444555', 'rol_operativo' => 'ayudante'], null)['id'];
$sur = Recursos::crearCuadrilla('Sur', null)['id'];
$norte = Recursos::crearCuadrilla('Norte', null)['id'];
Recursos::agregarMiembro($sur, $leo, null);
Recursos::agregarMiembro($sur, $eva, null);
Recursos::agregarMiembro($norte, Recursos::altaPersona(['nombre' => 'Juan Pérez', 'dni' => '30123456', 'rol_operativo' => 'chofer'], null)['id'], null);
$v = Recursos::altaVehiculo(['patente' => 'AC456EF'], null)['id'];
$base = (int) Db::col('SELECT id FROM base_operativa ORDER BY id LIMIT 1');
$banos = Recursos::altaActivos('bano', 'B-', 1, 6, $base, null)['ids'];
$ok(count($banos) === 6, 'un punto de servicio (Predio Calingasta), dos cuadrillas, una camioneta y seis baños');

// ===========================================================================
$titulo('2. Una campaña de cuatro días crea sus cuatro jornadas');
$r = $post('campana', ['nombre' => 'Los Azules — octubre', 'cliente_id' => $cliente, 'sitio_id' => $sitio,
                       'desde' => $dia(0), 'hasta' => $dia(3), 'cuadrilla_id' => $sur, 'vehiculo_id' => $v,
                       'activos' => [$banos[0], $banos[1], $banos[2]]]);
$camp = (int) ($r['json']['datos']['id'] ?? 0);
$ok($r['estado'] === 201 && count($r['json']['datos']['jornadas'] ?? []) === 4, 'la respuesta trae las cuatro jornadas',
    'HTTP ' . $r['estado'] . ' ' . ($r['json']['error']['mensaje'] ?? ''));
$js = Db::todas('SELECT id, fecha, ruta_id, campana_id, vehiculo_id, estado FROM jornada WHERE campana_id = :c ORDER BY fecha', [':c' => $camp]);
$ok(array_column($js, 'fecha') === [$dia(0), $dia(1), $dia(2), $dia(3)], 'una por día, del ' . $dia(0) . ' al ' . $dia(3));
$ok(array_unique(array_map(static fn($j) => $j['ruta_id'] === null && (int) $j['vehiculo_id'] === $v && $j['estado'] === 'planificada', $js)) === [true],
    'sin ruta, con la camioneta de la campaña y planificadas');
$par = Db::todas('SELECT pe.jornada_id, pe.sitio_id, pe.cantidad_plan FROM parada_ejecucion pe JOIN jornada j ON j.id = pe.jornada_id WHERE j.campana_id = :c', [':c' => $camp]);
$ok(count($par) === 4 && array_unique(array_column($par, 'sitio_id')) === [$sitio] && array_unique(array_map('intval', array_column($par, 'cantidad_plan'))) === [3],
    'cada una con una parada en Predio Calingasta y los 3 baños reservados planificados');
$vinc = (int) Db::col("SELECT COUNT(*) FROM asignacion a JOIN jornada j ON j.id = a.jornada_id WHERE a.campana_id = :c AND a.estado = 'planificada' AND j.fecha = a.fecha", [':c' => $camp]);
$ok($vinc === 4, 'y cada asignación apunta a la jornada de su día (de ahí sale quién de la cuadrilla carga)', (string) $vinc);
$aud = json_decode((string) Db::col("SELECT contenido FROM auditoria WHERE entidad = 'campana' AND entidad_id = :c AND accion = 'planificada'", [':c' => $camp]), true);
$ok(count($aud['datos']['jornadas'] ?? []) === 4, 'la auditoría de la campaña nombra las jornadas creadas');

$titulo('3. La base no deja una jornada sin origen, ni dos de la misma campaña el mismo día');
$e1 = null; try { Db::q("INSERT INTO jornada (fecha, estado, creado_utc) VALUES ('2030-01-01', 'planificada', UTC_TIMESTAMP())"); } catch (PDOException $e) { $e1 = $e->getCode(); }
$ok($e1 !== null, 'sin ruta ni campaña: rechazada por la base', (string) $e1);
$e2 = null; try { Db::q("INSERT INTO jornada (fecha, ruta_id, campana_id, estado, creado_utc) VALUES ('2030-01-01', 1, :c, 'planificada', UTC_TIMESTAMP())", [':c' => $camp]); } catch (PDOException $e) { $e2 = $e->getCode(); }
$ok($e2 !== null, 'con las dos: rechazada', (string) $e2);
$e3 = null; try { Db::q("INSERT INTO jornada (fecha, campana_id, estado, creado_utc) VALUES (:f, :c, 'planificada', UTC_TIMESTAMP())", [':f' => $dia(0), ':c' => $camp]); } catch (PDOException $e) { $e3 = $e->getCode(); }
$ok($e3 !== null && Db::esDuplicado($e), 'otra de la misma campaña el mismo día: duplicada', (string) $e3);

// ===========================================================================
$titulo('4. Sin sitio, la jornada nace vacía; el cron no duplica y completa lo que falte');
$r = $post('campana', ['nombre' => 'Refuerzo de puntos', 'cliente_id' => $cliente, 'desde' => $dia(5), 'hasta' => $dia(6), 'cuadrilla_id' => $norte]);
$camp2 = (int) ($r['json']['datos']['id'] ?? 0);
$ok($r['estado'] === 201 && (int) Db::col('SELECT COUNT(*) FROM jornada WHERE campana_id = :c', [':c' => $camp2]) === 2
    && (int) Db::col('SELECT COUNT(*) FROM parada_ejecucion pe JOIN jornada j ON j.id = pe.jornada_id WHERE j.campana_id = :c', [':c' => $camp2]) === 0,
    'una campaña sin sitio: dos jornadas sin paradas (el chofer agrega los puntos, FJ.6)');
// Una campaña de antes de FJ.4: sus días sin jornada.
Db::q('UPDATE asignacion SET jornada_id = NULL, jornada_viva = NULL WHERE campana_id = :c', [':c' => $camp2]);
Db::q('DELETE FROM jornada WHERE campana_id = :c', [':c' => $camp2]);
$antes = (int) Db::col('SELECT COUNT(*) FROM jornada');
$salida = shell_exec(Prueba::php() . ' ' . escapeshellarg(Prueba::$api . '/cli/planificar_dia.php') . ' 2>&1');
$ok((int) Db::col('SELECT COUNT(*) FROM jornada WHERE campana_id = :c', [':c' => $camp2]) === 2, 'el cron le crea las jornadas que le faltaban', trim((string) $salida) === '' ? '' : 'ok');
$despues1 = (int) Db::col('SELECT COUNT(*) FROM jornada WHERE campana_id IS NOT NULL');
shell_exec(Prueba::php() . ' ' . escapeshellarg(Prueba::$api . '/cli/planificar_dia.php') . ' 2>&1');
$ok((int) Db::col('SELECT COUNT(*) FROM jornada WHERE campana_id IS NOT NULL') === $despues1, 'y correrlo de nuevo no duplica nada', $despues1 . ' jornadas de campaña');

// ===========================================================================
$titulo('5. El chofer de la cuadrilla la ve en su hoja de ruta, y nadie más');
$tLeo = Sesion::crear($uLeo, 'chofer')['token'];
$tOtro = Sesion::crear($uOtro, 'chofer')['token'];
$dLeo = $get('dia', $tLeo)['json']['datos']['jornadas'] ?? [];
// El cron de la sección 4 también planificó la ruta común de hoy, sin
// asignar: Leo la ve. Acá importa la de la campaña.
$hoyLeo = array_values(array_filter($dLeo, static fn($j) => $j['fecha'] === $dia(0) && $j['campana']));
$ok(count($hoyLeo) === 1 && $hoyLeo[0]['campana'] === true && $hoyLeo[0]['ruta'] === 'Los Azules — octubre',
    'Leo ve hoy la jornada de la campaña, con su nombre', ($hoyLeo[0]['ruta'] ?? '-') . ' · campaña=' . var_export($hoyLeo[0]['campana'] ?? null, true));
$ok(count($hoyLeo[0]['paradas'] ?? []) === 1 && ($hoyLeo[0]['paradas'][0]['nombre'] ?? '') === 'Predio Calingasta', 'con la parada en Predio Calingasta');
$ok(count(array_filter($dLeo, static fn($j) => $j['campana'])) === 4, 'y los cuatro días de la campaña en la semana');
$dOtro = $get('dia', $tOtro)['json']['datos']['jornadas'] ?? [];
$ok(count(array_filter($dOtro, static fn($j) => $j['campana'])) === 0, 'otro chofer, que no es de la cuadrilla, no ve ninguna');

$j0 = (int) $js[0]['id'];
$r = Prueba::http('POST', '/api/v1/sync/lote', ['eventos' => [Prueba::evento('parada_cerrada', $j0, 1, ['cantidad_real' => 3, 'origen' => 'manual'])]], $tLeo);
$ok(count($r['json']['datos']['aceptados'] ?? []) === 1, 'Leo cierra la parada del primer día');
$r = Prueba::http('POST', '/api/v1/sync/lote', ['eventos' => [Prueba::evento('parada_cerrada', (int) $js[1]['id'], 1, ['cantidad_real' => 3, 'origen' => 'manual'])]], $tOtro);
$ok(($r['json']['datos']['rechazados'][0]['motivo'] ?? '') === 'la jornada es de otro chofer', 'el otro no puede cargar en la campaña');

// ===========================================================================
$titulo('6. La oficina la ve en todos lados, con el nombre de la campaña');
$jor = $get('jornadas?fecha=' . $dia(0))['json']['datos']['jornadas'] ?? [];
$jc = array_values(array_filter($jor, static fn($j) => $j['id'] === $j0));
$ok(count($jc) === 1 && $jc[0]['ruta'] === 'Los Azules — octubre' && $jc[0]['hechas'] === 1,
    'cierre del día (antes no aparecía: JOIN a la ruta)', ($jc[0]['ruta'] ?? '-') . ' · ' . ($jc[0]['hechas'] ?? '?') . ' hecha');
$tr = $get('trabajos?fecha=' . $dia(0))['json']['datos'] ?? [];
$filas = $tr['trabajos'] ?? $tr['filas'] ?? $tr;
$enTrabajos = count(array_filter(is_array($filas) ? $filas : [], static fn($t) => is_array($t) && ($t['ruta'] ?? '') === 'Los Azules — octubre'));
$ok($enTrabajos === 1, 'circuito del trabajo', $enTrabajos . ' fila');
$r = $post('registro', ['tipo' => 'R28', 'parada_id' => (int) Db::col('SELECT id FROM parada_ejecucion WHERE jornada_id = :j', [':j' => $j0])]);
$reg = (int) ($r['json']['datos']['id'] ?? 0);
$ok($r['estado'] === 201 && $reg > 0, 'se emite el R28 de la parada de campaña', 'HTTP ' . $r['estado'] . ' ' . ($r['json']['error']['mensaje'] ?? ''));
$html = Prueba::http('GET', '/api/v1/registro/' . $reg . '?formato=html', null, $S['token'])['cuerpo'];
$ok(str_contains($html, 'Los Azules — octubre') || str_contains($html, 'Los Azules &mdash; octubre') || str_contains($html, 'Los Azules — octubre'),
    'y el R28 dice de qué campaña es');
$pdf = Prueba::http('GET', '/api/v1/registro/' . $reg . '?formato=pdf', null, $S['token']);
$ok($pdf['estado'] === 200 && str_starts_with($pdf['cuerpo'], '%PDF'), 'también en PDF');
foreach (['desvios?desde=' . $dia(0) . '&hasta=' . $dia(6), 'indicadores?desde=' . $dia(0) . '&hasta=' . $dia(6),
          'ambiental?desde=' . $dia(0) . '&hasta=' . $dia(6)] as $q) {
    $r = $get($q);
    $ok($r['estado'] === 200, 'GET /' . strtok($q, '?') . ' responde con jornadas de campaña en el período', 'HTTP ' . $r['estado']);
}
$des = $get('desvios?desde=' . $dia(0) . '&hasta=' . $dia(6))['json']['datos']['desvios'] ?? [];
$vacias = array_filter($des, static fn($d) => ($d['tipo'] ?? '') === 'omitida' && $d['parada_id'] === null && in_array($d['jornada_id'], array_map('intval', array_column(Db::todas('SELECT id FROM jornada WHERE campana_id = :c', [':c' => $camp2]), 'id')), true));
$ok(count($vacias) === 0, 'los días de campaña sin paradas NO salen como «el cron no corrió»');
$amb = $get('ambiental?desde=' . $dia(0) . '&hasta=' . $dia(0))['json']['datos'] ?? [];
$ok(str_contains(json_encode($amb, JSON_UNESCAPED_UNICODE), 'Los Azules — octubre'), 'y el control ambiental la cuenta con su nombre');

// ===========================================================================
$titulo('7. Se cancela la campaña: el día trabajado queda, los demás se van');
$r = $post('campana/cancelar', ['id' => $camp, 'motivo' => 'Se suspende el acceso a la mina']);
$ok($r['estado'] === 200, 'se cancela', 'HTTP ' . $r['estado'] . ' ' . ($r['json']['error']['mensaje'] ?? ''));
$quedan = array_map('intval', array_column(Db::todas('SELECT id FROM jornada WHERE campana_id = :c', [':c' => $camp]), 'id'));
$ok($quedan === [$j0], 'queda sólo la jornada del primer día, que tiene trabajo hecho', implode(',', $quedan));
$ok((int) Db::col("SELECT COUNT(*) FROM parada_ejecucion WHERE jornada_id = :j AND estado = 'ejecutada'", [':j' => $j0]) === 1
    && (int) Db::col('SELECT COUNT(*) FROM registro WHERE parada_id = (SELECT id FROM parada_ejecucion WHERE jornada_id = :j)', [':j' => $j0]) === 1,
    'con su parada hecha y su R28 intactos');
$ok((int) Db::col('SELECT jornada_id FROM asignacion WHERE campana_id = :c AND fecha = :f', [':c' => $camp, ':f' => $dia(0)]) === $j0,
    'y la asignación cancelada de ese día sigue diciendo de qué jornada era');
$aud = json_decode((string) Db::col("SELECT contenido FROM auditoria WHERE entidad = 'campana' AND entidad_id = :c AND accion = 'cancelada'", [':c' => $camp]), true);
$ok(count($aud['datos']['jornadas_retiradas'] ?? []) === 3 && ($aud['datos']['jornadas_con_trabajo'] ?? []) === [$j0],
    'la auditoría dice qué se retiró y qué quedó por tener trabajo');
$dLeo = $get('dia', $tLeo)['json']['datos']['jornadas'] ?? [];
$ok(count(array_filter($dLeo, static fn($j) => $j['campana'] && $j['fecha'] !== $dia(0))) === 0, 'a Leo le desaparecen los días cancelados');
$ok(Asignacion::verificar() === [], 'sin dobles asignaciones', implode(' | ', array_column(Asignacion::verificar(), 'detalle')));

$ok(Prueba::errores500() === 0, 'cero respuestas 500 en toda la prueba', (string) Prueba::errores500());

Prueba::fin();
