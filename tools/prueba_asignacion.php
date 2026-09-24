<?php
declare(strict_types=1);

/**
 * Verificación ejecutable del paso F3.7 (asignación y traslados).
 *
 * Lo que el plan pide: doble asignación rechazada, y una campaña de 4 días
 * planificada. Además: la misma persona no trabaja dos veces el mismo día
 * aunque cambie de cuadrilla, un baño no se reserva para dos campañas que
 * se pisan, una campaña con un solo día en conflicto no crea ninguno, y un
 * documento que vence en medio de la campaña se advierte en ESE día.
 *
 * Uso:
 *   CAMCA_PRIV=/ruta/a/camca_priv  php tools/prueba_asignacion.php
 */

require __DIR__ . '/_prueba.php';

Prueba::preparar('camca_prueba_f37');
$ok = [Prueba::class, 'ok'];
$titulo = [Prueba::class, 'titulo'];
$S = Prueba::supervisor('coord@camca.test', 'supervisor');
$post = static fn(string $r, array $d) => Prueba::http('POST', '/api/v1/' . $r, $d, $S['token']);
$cod = static fn(array $r) => $r['json']['error']['codigo'] ?? ('HTTP ' . $r['estado']);

// ===========================================================================
$titulo('1. Personal, cuadrillas, camionetas y baños');
$p = static fn(string $n, string $dni, string $rol) => Recursos::altaPersona(['nombre' => $n, 'dni' => $dni, 'rol_operativo' => $rol], null)['id'];
$juan = $p('Juan Pérez', '30123456', 'chofer');
$ana = $p('Ana Gómez', '28111222', 'ayudante');
$leo = $p('Leo Díaz', '35999888', 'chofer');
$eva = $p('Eva Ruiz', '33444555', 'ayudante');
$norte = Recursos::crearCuadrilla('Norte', null)['id'];
$sur = Recursos::crearCuadrilla('Sur', null)['id'];
$vacia = Recursos::crearCuadrilla('Vacía', null)['id'];
Recursos::agregarMiembro($norte, $juan, null);
Recursos::agregarMiembro($norte, $ana, null);
Recursos::agregarMiembro($sur, $leo, null);
Recursos::agregarMiembro($sur, $eva, null);
$v1 = Recursos::altaVehiculo(['patente' => 'AB123CD'], null)['id'];
$v2 = Recursos::altaVehiculo(['patente' => 'AC456EF'], null)['id'];
$base = (int) Db::col('SELECT id FROM base_operativa ORDER BY id LIMIT 1');
$banos = Recursos::altaActivos('bano', 'B-', 1, 6, $base, null)['ids'];
// Todo al día, salvo la licencia de Leo, que vence el tercer día de la campaña.
$D = '2026-10-05';
$dia = static fn(int $n) => gmdate('Y-m-d', strtotime($D . ' 12:00:00 UTC') + $n * 86400);
foreach ([$juan, $leo] as $x) Recursos::cargarVencimiento('persona', $x, 'licencia', $x === $leo ? $dia(2) : '2027-12-31', null, null);
foreach ([$juan, $ana, $leo, $eva] as $x) Recursos::cargarVencimiento('persona', $x, 'apto_medico', '2027-12-31', null, null);
foreach ([$v1, $v2] as $x) { Recursos::cargarVencimiento('vehiculo', $x, 'vtv', '2027-12-31', null, null); Recursos::cargarVencimiento('vehiculo', $x, 'seguro', '2027-12-31', null, null); }
$paradas = Prueba::jornada(7701, $D, 1);
$ok(true, 'dos cuadrillas de dos, dos camionetas, seis baños y la ruta del lunes ' . $D);

// ===========================================================================
$titulo('2. Asignar un día, y lo que no se puede asignar dos veces');
$r = $post('asignacion', ['fecha' => $D, 'cuadrilla_id' => $norte, 'vehiculo_id' => $v1, 'jornada_id' => 7701]);
$ok($r['estado'] === 201, 'Norte con AB123CD a la ruta del lunes', 'HTTP ' . $r['estado']);
$ok((int) Db::col('SELECT vehiculo_id FROM jornada WHERE id = 7701') === $v1, 'y la jornada queda con esa camioneta');
$r = $post('asignacion', ['fecha' => $D, 'cuadrilla_id' => $norte, 'vehiculo_id' => $v2]);
$ok($r['estado'] === 409 && $cod($r) === 'CUADRILLA_OCUPADA', 'la misma cuadrilla dos veces el mismo día → rechazada', $r['json']['error']['mensaje'] ?? '');
$r = $post('asignacion', ['fecha' => $D, 'cuadrilla_id' => $sur, 'vehiculo_id' => $v1]);
$ok($r['estado'] === 409 && $cod($r) === 'VEHICULO_OCUPADO', 'la misma camioneta con otra cuadrilla → rechazada', $r['json']['error']['mensaje'] ?? '');
$r = $post('asignacion', ['fecha' => $D, 'cuadrilla_id' => $sur, 'vehiculo_id' => $v2, 'jornada_id' => 7701]);
$ok($r['estado'] === 409 && $cod($r) === 'JORNADA_ASIGNADA', 'la misma ruta a otra cuadrilla → rechazada');
$r = $post('asignacion', ['fecha' => $dia(1), 'cuadrilla_id' => $sur, 'jornada_id' => 7701]);
$ok($r['estado'] === 422, 'una ruta de otro día, también');
$r = $post('asignacion', ['fecha' => $D, 'cuadrilla_id' => $vacia]);
$ok($r['estado'] === 409 && $cod($r) === 'CUADRILLA_VACIA', 'y una cuadrilla sin nadie no se asigna');

// Ana pasa a Sur; Sur ya no puede salir ese día, porque Ana ya trabaja con Norte.
Recursos::quitarMiembro($ana, null);
Recursos::agregarMiembro($sur, $ana, null);
$r = $post('asignacion', ['fecha' => $D, 'cuadrilla_id' => $sur, 'vehiculo_id' => $v2]);
$ok($r['estado'] === 409 && $cod($r) === 'PERSONA_OCUPADA' && str_contains($r['json']['error']['mensaje'] ?? '', 'Ana Gómez'),
    'Ana cambió de cuadrilla, pero ya trabaja ese día con Norte: Sur no sale con ella', $r['json']['error']['mensaje'] ?? '');
try {
    Db::q("INSERT INTO asignacion_persona (asignacion_id, persona_id, fecha, persona_dia)
           SELECT id, :p, fecha, :k FROM asignacion WHERE cuadrilla_dia = :cd",
          [':p' => $ana, ':k' => "$ana:$D", ':cd' => "$norte:$D"]);
    $ok(false, 'la base no deja a una persona dos veces el mismo día');
} catch (PDOException) {
    $ok(true, 'y la base tampoco deja a una persona dos veces el mismo día, aunque se lo intente por SQL');
}
Recursos::quitarMiembro($ana, null);
Recursos::agregarMiembro($norte, $ana, null);

// ===========================================================================
$titulo('3. Seis coordinadores asignando la misma camioneta a la vez');
$c3 = Recursos::crearCuadrilla('Tres', null)['id'];
$c4 = Recursos::crearCuadrilla('Cuatro', null)['id'];
foreach ([['Uno Tres', '40000001', $c3], ['Uno Cuatro', '40000002', $c4]] as [$n, $dni, $c]) Recursos::agregarMiembro($c, $p($n, $dni, 'ayudante'), null);
$api = str_replace('\\', '/', Prueba::$api);
file_put_contents(Prueba::$priv . '/asig_concurrente.php', <<<PHP
<?php
require '$api/lib/bootstrap.php';
\$c = (int) \$argv[1];
try { Asignacion::asignar('{$dia(10)}', \$c, $v2, null, null, null); echo "asignada\\n"; }
catch (ErrorConflicto \$e) { echo \$e->codigo, "\\n"; }
PHP);
$procs = [];
foreach ([$norte, $sur, $c3, $c4, $c3, $c4] as $c) {
    $pr = proc_open(Prueba::php() . ' ' . escapeshellarg(Prueba::$priv . '/asig_concurrente.php') . ' ' . $c,
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tub, null, array_merge(getenv(), ['CAMCA_PRIV' => Prueba::$priv]));
    $procs[] = [$pr, $tub];
}
$salidas = [];
foreach ($procs as [$pr, $tub]) {
    $salidas[] = trim((string) stream_get_contents($tub[1]) . stream_get_contents($tub[2]));
    fclose($tub[1]); fclose($tub[2]); proc_close($pr);
}
$c = array_count_values($salidas);
$ok(($c['asignada'] ?? 0) === 1 && !array_diff(array_keys($c), ['asignada', 'VEHICULO_OCUPADO', 'CUADRILLA_OCUPADA', 'ASIGNACION_SIMULTANEA']),
    'una sola se queda con AC456EF; las demás reciben un conflicto con nombre', implode(', ', array_map(static fn($k, $n) => "{$k}×{$n}", array_keys($c), $c)));
$ok(Asignacion::verificar() === [], 'ni una cuadrilla, camioneta o persona dos veces en un día', implode(' | ', array_column(Asignacion::verificar(), 'detalle')));

// ===========================================================================
$titulo('4. La campaña de Los Azules: cuatro días');
$azules = ['nombre' => 'Los Azules', 'desde' => $dia(1), 'hasta' => $dia(4), 'cuadrilla_id' => $sur, 'vehiculo_id' => $v2,
           'activos' => [$banos[0], $banos[1], $banos[2]], 'nota' => 'Campamento en altura'];
$r = $post('campana', $azules);
$camp = (int) ($r['json']['datos']['id'] ?? 0);
$ok($r['estado'] === 201 && count($r['json']['datos']['asignaciones'] ?? []) === 4, 'se planifica: una asignación por cada uno de los 4 días',
    'HTTP ' . $r['estado'] . ' · ' . ($r['json']['error']['mensaje'] ?? ''));
$ok((int) Db::col("SELECT COUNT(DISTINCT fecha) FROM asignacion WHERE campana_id = :c AND estado = 'planificada'", [':c' => $camp]) === 4
    && (int) Db::col('SELECT COUNT(*) FROM asignacion_persona ap JOIN asignacion a ON a.id = ap.asignacion_id WHERE a.campana_id = :c', [':c' => $camp]) === 8,
    'del ' . $dia(1) . ' al ' . $dia(4) . ', con Leo y Eva los cuatro días');
$ok((int) Db::col('SELECT COUNT(*) FROM campana_activo WHERE campana_id = :c', [':c' => $camp]) === 3, 'y B-001, B-002 y B-003 reservados');

$l = Prueba::http('GET', '/api/v1/asignaciones?desde=' . $dia(1) . '&hasta=' . $dia(4), null, $S['token'])['json']['datos'] ?? [];
$adv = array_values(array_filter($l['advertencias'] ?? [], static fn($a) => $a['quien'] === 'Leo Díaz'));
$ok(array_column($adv, 'fecha') === [$dia(3), $dia(4)],
    'la licencia de Leo vence el tercer día: se advierte el ' . $dia(3) . ' y el ' . $dia(4) . ', no antes', implode(', ', array_column($adv, 'fecha')));

// ===========================================================================
$titulo('5. Campañas que se pisan');
$antes = (int) Db::col('SELECT COUNT(*) FROM asignacion');
$r = $post('campana', ['nombre' => 'Otra obra', 'desde' => $dia(4), 'hasta' => $dia(6), 'cuadrilla_id' => $c3, 'activos' => [$banos[2], $banos[3]]]);
$ok($r['estado'] === 409 && $cod($r) === 'ACTIVO_RESERVADO' && str_contains($r['json']['error']['mensaje'] ?? '', 'B-003'),
    'un baño reservado para Los Azules no se reserva para otra que se pisa un día', $r['json']['error']['mensaje'] ?? '');
$r = $post('campana', ['nombre' => 'Refuerzo', 'desde' => $dia(3), 'hasta' => $dia(7), 'cuadrilla_id' => $c4, 'vehiculo_id' => $v2]);
$ok($r['estado'] === 409 && str_contains($r['json']['error']['mensaje'] ?? '', Asignacion::fecha($dia(3))) && str_contains($r['json']['error']['mensaje'] ?? '', Asignacion::fecha($dia(4))),
    'una campaña que quiere la camioneta dos días ocupados dice cuáles', $r['json']['error']['mensaje'] ?? '');
$ok((int) Db::col('SELECT COUNT(*) FROM asignacion') === $antes, 'y no crea NINGUNO de sus días: todo o nada');
$r = $post('campana', ['nombre' => 'Después', 'desde' => $dia(5), 'hasta' => $dia(6), 'cuadrilla_id' => $c3, 'activos' => [$banos[2]]]);
$ok($r['estado'] === 201, 'el mismo baño, el día después de que termina Los Azules, sí');

// ===========================================================================
$titulo('6. Cancelar libera');
$r = $post('asignacion/cancelar', ['id' => (int) Db::col('SELECT id FROM asignacion WHERE campana_id = :c LIMIT 1', [':c' => $camp]), 'motivo' => 'x']);
$ok($r['estado'] === 409 && $cod($r) === 'ES_DE_CAMPANA', 'un día de una campaña no se cancela suelto');
$ok($post('campana/cancelar', ['id' => $camp, 'motivo' => ''])['estado'] === 422, 'sin motivo no se cancela');
$r = $post('campana/cancelar', ['id' => $camp, 'motivo' => 'Nevada en la cordillera']);
$ok($r['estado'] === 200 && (int) Db::col("SELECT COUNT(*) FROM asignacion WHERE campana_id = :c AND estado = 'planificada'", [':c' => $camp]) === 0,
    'cancelada Los Azules, sus cuatro días quedan cancelados');
$r = $post('campana', ['nombre' => 'Otra obra', 'desde' => $dia(4), 'hasta' => $dia(4), 'cuadrilla_id' => $c4, 'activos' => [$banos[0]], 'vehiculo_id' => $v2]);
$ok($r['estado'] === 201, 'y la camioneta, la cuadrilla y los baños quedan libres para otra');
$t0 = microtime(true);
$r = $post('campana', ['nombre' => 'Eterna', 'desde' => '0001-01-01', 'hasta' => '9999-12-31', 'cuadrilla_id' => $c4]);
$ok($r['estado'] === 422 && microtime(true) - $t0 < 3, 'una campaña del año 1 al 9999 se rechaza en el acto, sin armar 3,6 millones de días (revisión de la Fase 3)',
    'HTTP ' . $r['estado'] . ' en ' . round((microtime(true) - $t0) * 1000) . ' ms');
$ok(Asignacion::verificar() === [] && Auditoria::verificarCadena()['problemas'] === [], 'todo verifica al final, y cada paso quedó auditado');
$ok(Prueba::errores500() === 0, 'cero respuestas 500 en toda la prueba', (string) Prueba::errores500());
Prueba::fin();
