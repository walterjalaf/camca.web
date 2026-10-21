<?php
declare(strict_types=1);

/**
 * Verificación ejecutable del paso FC.6 (Fase 6): el parque de baños por punto
 * (supuesto S39). Datos inventados.
 *
 * Se comprueba que:
 *   - las cuentas (día de Argentina, ventana, tramos, baño-días) dan lo que se
 *     calcula a mano, también en febrero de un año bisiesto;
 *   - nunca se retira lo que no está: al cierre de cada día, lo entregado menos
 *     lo retirado no baja de 0 (con «total >= 0» pasaba un retiro tapado por
 *     una entrega del día siguiente);
 *   - dos oráculos escritos aparte (un calendario en SQL con renglones como los
 *     de la app de Juli, y otro sobre los movimientos con anulaciones al azar)
 *     dan lo mismo que Parque, día por día y mes por mes;
 *   - el mismo envío dos veces no carga dos veces, un envío con la clave de
 *     otro se rechaza, y lo que se parece a algo ya cargado se confirma;
 *   - corregir es atómico, anular deja la historia, y sólo quien lo cargó (en
 *     un día) o administración corrige o anula;
 *   - un punto con parque no se da de baja, y uno de baja no cambia su parque;
 *   - el parque sigue al punto en una fusión y vuelve al deshacerla;
 *   - el control contra lo atendido cuenta como la certificación mensual;
 *   - procesos a la vez, con la prueba sosteniendo el lock del cliente, nunca
 *     dejan un día negativo (procesos de verdad: el servidor de pruebas atiende
 *     de a un pedido por vez en Windows).
 *
 * Uso:
 *   npm run build
 *   CAMCA_PRIV=/ruta/a/camca_priv  php tools/prueba_parque.php
 */

require __DIR__ . '/_prueba.php';

Prueba::preparar('camca_prueba_parque');
$ok = [Prueba::class, 'ok'];
$titulo = [Prueba::class, 'titulo'];
$cod = static fn(array $r): string => (string) ($r['json']['error']['codigo'] ?? ('HTTP ' . $r['estado']));
$err = static function (callable $f): string {
    try { $f(); return 'ok'; } catch (ErrorApi $e) { return $e->codigo; }
};

// Hoy en Argentina con la base de husos horarios, no con la cuenta de Parque.
$hoyTz = static fn(): string => (new DateTimeImmutable('now', new DateTimeZone('America/Argentina/San_Juan')))->format('Y-m-d');
$HOY = $hoyTz();
$dia = static fn(string $f, int $k): string => gmdate('Y-m-d', strtotime($f . " 12:00:00 UTC $k day"));
$mesAnt = gmdate('Y-m', strtotime(substr($HOY, 0, 7) . '-01 12:00:00 UTC -1 month'));
$mesAnt2 = gmdate('Y-m', strtotime(substr($HOY, 0, 7) . '-01 12:00:00 UTC -2 month'));

$k = 0;
$cliente = static function (string $nombre, bool $porUnidad = true): int {
    Db::q('INSERT INTO cliente (nombre, provisorio, registro_por_unidad, creado_utc) VALUES (:n, 0, :u, UTC_TIMESTAMP())',
          [':n' => $nombre, ':u' => $porUnidad ? 1 : 0]);
    return Db::insertarId();
};
$punto = static function (int $cli, string $nombre) use (&$k): int {
    $k++;
    return (int) Sitio::guardar(['cliente_id' => $cli, 'nombre' => $nombre, 'lat' => -31.0 - $k * 0.02, 'lon' => -69.5 - $k * 0.02], null)['id'];
};
// Escribir por la librería (con un «hoy» elegido): las cuentas, sin el límite por hora de la API.
$mov = static function (int $sitio, string $tipo, string $fecha, int $n, ?string $hoy = null, array $extra = []): array {
    return Parque::registrar(['uuid' => Prueba::uuid(), 'sitio_id' => $sitio, 'tipo' => $tipo, 'fecha' => $fecha, 'cantidad' => $n] + $extra,
                             null, true, $hoy);
};
$vigentes = static fn(int $sitio): array => Db::todas("SELECT tipo, fecha, cantidad FROM parque_movimiento WHERE sitio_id = :s AND estado = 'vigente'", [':s' => $sitio]);
$serie = static fn(int $sitio, string $a, string $b): array => Parque::porDia(Parque::tramos($vigentes($sitio)), $a, $b);
$filas = static fn(): int => (int) Db::col('SELECT COUNT(*) FROM parque_movimiento');
$eslabones = static fn(): int => (int) Db::col("SELECT COUNT(*) FROM auditoria WHERE accion LIKE 'parque\\_%'");
$banoDiasDe = static function (int $cli, string $mes, int $sitio): int {
    foreach (Parque::banoDias($cli, $mes)['puntos'] as $p) if ($p['sitio_id'] === $sitio) return $p['bano_dias'];
    return 0;
};

// ===========================================================================
$titulo('1. Las cuentas, sin base ni reloj');
$ok(Parque::hoy() === $HOY, 'el «hoy» de Parque es el de Argentina según la base de husos horarios', Parque::hoy() . ' / ' . $HOY);
foreach ([['2026-10-22 02:30:00', '2026-10-21'], ['2026-10-22 02:59:59', '2026-10-21'], ['2026-10-22 03:00:00', '2026-10-22'],
          ['2028-03-01 02:30:00', '2028-02-29'], ['2027-01-01 02:30:00', '2026-12-31']] as [$utc, $art]) {
    $ok(Parque::hoy(strtotime($utc . ' UTC')) === $art, "a las $utc UTC en Argentina es el $art (un alta a las 23:30 cuenta para el día argentino)");
}
$ok(Parque::ventana('2026-10-21') === ['2024-10-21', '2026-10-21'] && Parque::ventana('2028-02-29') === ['2026-03-01', '2028-02-29'],
    'la ventana de carga: dos años atrás hasta hoy, sin días futuros');
$ok(Parque::efectiva('retiro', '2028-02-28') === '2028-02-29' && Parque::efectiva('retiro', '2028-02-29') === '2028-03-01'
    && Parque::efectiva('retiro', '2026-12-31') === '2027-01-01' && Parque::efectiva('entrega', '2026-10-21') === '2026-10-21',
    'la entrega cuenta desde su día; el retiro deja de contar al día siguiente (29/02 incluido)');
$m = static fn(string $t, string $f, int $n): array => ['tipo' => $t, 'fecha' => $f, 'cantidad' => $n];
$ok(Parque::faltante([]) === null && Parque::faltante([$m('entrega', '2026-10-10', 2), $m('retiro', '2026-10-10', 2)]) === null,
    'entregar y retirar el mismo día vale (el baño cuenta ese día)');
$ok(Parque::faltante([$m('entrega', '2026-10-10', 2), $m('retiro', '2026-10-09', 2)]) === ['fecha' => '2026-10-09', 'habia' => 0, 'retiro' => 2],
    'un retiro el día antes de la entrega que lo «tapa» es retirar lo que no está');
$ok(Parque::faltante([$m('entrega', '2026-10-01', 3), $m('retiro', '2026-10-20', 3), $m('retiro', '2026-10-10', 1)])['fecha'] === '2026-10-20',
    'un retiro anterior que deja corto a uno posterior se nota en el día del posterior');
$t = Parque::tramos([$m('entrega', '2026-08-01', 4), $m('entrega', '2026-08-10', 2), $m('retiro', '2026-08-20', 2), $m('entrega', '2026-08-15', 3)]);
$ok($t === [['desde' => '2026-08-01', 'hasta' => '2026-08-09', 'cantidad' => 4], ['desde' => '2026-08-10', 'hasta' => '2026-08-14', 'cantidad' => 6],
            ['desde' => '2026-08-15', 'hasta' => '2026-08-20', 'cantidad' => 9], ['desde' => '2026-08-21', 'hasta' => null, 'cantidad' => 7]],
    'los tramos: contiguos, cantidades distintas entre vecinos y el último abierto', json_encode($t));
$ok(array_sum(Parque::porDia($t, '2026-08-01', '2026-08-31')) === 197, '4 todo el mes + 2 del 10 al 20 + 3 desde el 15 = 197 baño-días en 31 días');
$ok(Parque::tramos([$m('entrega', '2026-08-01', 3), $m('retiro', '2026-08-05', 1), $m('entrega', '2026-08-06', 1)]) === [['desde' => '2026-08-01', 'hasta' => null, 'cantidad' => 3]],
    'un cambio de baño (sale uno el 05, entra otro el 06) no corta el tramo');
$ok(Parque::tramos([$m('entrega', '2026-08-01', 2), $m('retiro', '2026-08-05', 2), $m('entrega', '2026-08-10', 1)]) ===
    [['desde' => '2026-08-01', 'hasta' => '2026-08-05', 'cantidad' => 2], ['desde' => '2026-08-10', 'hasta' => null, 'cantidad' => 1]],
    'los días sin baños no son un tramo');
$ok(Parque::recortar([['desde' => '2026-07-20', 'hasta' => '2026-09-05', 'cantidad' => 2]], '2026-08-01', '2026-08-31') ===
    [['desde' => '2026-08-01', 'hasta' => '2026-08-31', 'cantidad' => 2, 'dias' => 31, 'bano_dias' => 62]],
    'un tramo que cruza el mes se recorta al mes, con sus días');
$fuente = (string) file_get_contents(Prueba::$api . '/lib/Parque.php');
$ok(substr_count($fuente, 'time()') === 2 && !preg_match('/CURDATE|UTC_DATE|CURRENT_DATE|SYSDATE|NOW\(\)/i', $fuente),
    'Parque toma la hora sólo en hoy() (y en la ventana de corrección), nunca de la base');

// ===========================================================================
$titulo('2. Lo que entra por la API');
$MIN = $cliente('Minera Inventada');
$OTRO = $cliente('Obrador Inventado');
$P = [];
foreach (['Km 0', 'Km 5', 'Km 9', 'Km 12', 'Km 30', 'Km 33', 'Km 40', 'Km 41', 'Km 44', 'Km 50'] as $nom) $P[$nom] = $punto($MIN, $nom);
$Q = $punto($OTRO, 'Obrador Norte');
Db::q("INSERT INTO sitio (codigo, nombre, cliente_id, lat, lon, creado_utc) VALUES ('SIN-CLI', 'Punto sin cliente', NULL, -31.9, -69.9, UTC_TIMESTAMP())");
$sinCliente = Db::insertarId();

Prueba::servidor();
$Cd = Prueba::supervisor('coord@camca.test', 'supervisor');
$C2d = Prueba::supervisor('coord2@camca.test', 'supervisor');
$Ad = Prueba::supervisor('admin@camca.test', 'admin');
[$C, $C2, $A] = [$Cd['token'], $C2d['token'], $Ad['token']];
Db::q("INSERT INTO usuario (nombre, rol, activo, creado_utc) VALUES ('Chofer Inventado', 'chofer', 1, UTC_TIMESTAMP())");
$CH = Sesion::crear(Db::insertarId(), 'chofer')['token'];
$post = static fn(string $ruta, array $d, string $tok) => Prueba::http('POST', '/api/v1' . $ruta, $d, $tok);
$get = static fn(string $q, ?string $tok) => Prueba::http('GET', '/api/v1/parque?' . $q, null, $tok);
$base = static fn(array $extra = []) => $extra + ['uuid' => Prueba::uuid(), 'sitio_id' => $P['Km 0'], 'tipo' => 'entrega', 'fecha' => $HOY, 'cantidad' => 2];

[$f0, $a0] = [$filas(), $eslabones()];
$malos = [
    ['tipo' => 'cambio'], ['cantidad' => 0], ['cantidad' => 501], ['cantidad' => -1], ['cantidad' => 2.5], ['cantidad' => '2.5'], ['cantidad' => '1e2'],
    ['cantidad' => true], ['cantidad' => null], ['fecha' => '2027-02-29'], ['fecha' => '2026-13-01'], ['fecha' => '21/10/2026'], ['fecha' => ''],
    ['fecha' => [$HOY]], ['fecha' => $dia($HOY, 1)], ['fecha' => $dia($HOY, -731)], ['nota' => str_repeat('ñ', 256)], ['uuid' => 'abc'],
    ['uuid' => str_repeat('z', 36)], ['sitio_id' => 'x'], ['sitio_id' => 0], ['desactivado' => 'si'], ['desactivado' => true],
    ['confirmado' => 'repetido'], ['confirmado' => ['otro']], ['confirmado' => [[]]], ['confirmado' => [['x' => 1]]],
    ['fecha' => $dia($HOY, 1), 'hoy' => $dia($HOY, 5)],
];
$quinientos = 0;
foreach ($malos as $x) {
    $r = $post('/parque/movimiento', $base($x), $C);
    if ($r['estado'] >= 500) $quinientos++;
    $ok($r['estado'] === 422, 'se rechaza ' . json_encode(array_map(static fn($v) => is_string($v) && strlen($v) > 20 ? substr($v, 0, 12) . '…' : $v, $x), JSON_UNESCAPED_UNICODE), $cod($r));
}
$r = $post('/parque/movimiento', array_diff_key($base(), ['uuid' => 1]), $C);
$ok($r['estado'] === 422, 'sin uuid, también', $cod($r));
$ok($filas() === $f0 && $eslabones() === $a0 && $quinientos === 0, 'nada de eso dejó un movimiento ni un eslabón, ni un 500');
$r = $post('/parque/movimiento', $base(['sitio_id' => 999999]), $C);
$ok($r['estado'] === 404, 'un punto que no existe: 404', $cod($r));
$r = $post('/parque/movimiento', $base(['sitio_id' => $sinCliente]), $C);
$ok($r['estado'] === 409 && $cod($r) === 'PUNTO_SIN_CLIENTE', 'un punto del dataset sin cliente: 409', $cod($r));
$r = $post('/parque/movimiento', $base(['nota' => str_repeat('ñ', 255), 'fecha' => $dia($HOY, -730)]), $C);
$ok($r['estado'] === 201, 'una nota de 255 letras y el día de hace dos años: entra', $cod($r));
$r = $post('/parque/movimiento', $base(['fecha' => $HOY, 'cantidad' => '3']), $C);
$ok($r['estado'] === 201 && ($r['json']['datos']['movimiento']['cantidad'] ?? null) === 3, 'hoy, y la cantidad como texto de dígitos', $cod($r));

// ===========================================================================
$titulo('3. Quién puede');
$ok($get("cliente_id=$MIN&mes=" . substr($HOY, 0, 7), null)['estado'] === 401, 'sin sesión: 401');
$ok($get("cliente_id=$MIN&mes=" . substr($HOY, 0, 7), $CH)['estado'] === 403, 'un chofer no ve el parque: 403');
$ok($get("cliente_id=$MIN&mes=" . substr($HOY, 0, 7), $C)['estado'] === 200 && $get("cliente_id=$MIN&mes=" . substr($HOY, 0, 7), $A)['estado'] === 200,
    'coordinación y administración, sí');
$ok($post('/parque/movimiento', $base(), $CH)['estado'] === 403, 'un chofer no carga parque');
$ajeno = $post('/parque/movimiento', $base(['sitio_id' => $P['Km 5'], 'fecha' => $dia($HOY, -3)]), $C2)['json']['datos']['movimiento']['id'] ?? 0;
$a0 = $eslabones();
$r = $post('/parque/anular', ['id' => $ajeno, 'motivo' => 'No es mío'], $C);
$ok($r['estado'] === 403 && $eslabones() === $a0, 'coordinación no anula lo que cargó otra persona (403, sin eslabón)', $cod($r));
$r = $post('/parque/anular', ['id' => $ajeno, 'motivo' => 'Cargado por error'], $C2);
$ok($r['estado'] === 200 && ($r['json']['datos']['cambio'] ?? null) === true, 'quien lo cargó, en el día, lo anula', $cod($r));
$propio = $post('/parque/movimiento', $base(['sitio_id' => $P['Km 5'], 'fecha' => $dia($HOY, -4)]), $C2)['json']['datos']['movimiento']['id'] ?? 0;
Db::q('UPDATE parque_movimiento SET creado_utc = UTC_TIMESTAMP() - INTERVAL 25 HOUR WHERE id = :i', [':i' => $propio]);
$r = $post('/parque/anular', ['id' => $propio, 'motivo' => 'Ya pasó más de un día'], $C2);
$ok($r['estado'] === 403, 'pasadas las 24 horas, ni quien lo cargó', $cod($r));
$r = $post('/parque/anular', ['id' => $propio, 'motivo' => 'Lo anula administración'], $A);
$ok($r['estado'] === 200 && ($r['json']['datos']['cambio'] ?? null) === true, 'administración, siempre', $cod($r));

// ===========================================================================
$titulo('4. Números hechos a mano, en meses de 31, 30, 28 y 29 días');
$NUM = $cliente('Cuentas Inventadas');
// «Hoy» puesto en marzo de 2028 por parámetro (nunca desde un pedido): así se escribe febrero bisiesto.
$casos = [['2026-08', 197], ['2026-09', 190], ['2027-02', 176], ['2028-02', 183]];
foreach ($casos as [$mes, $esperado]) {
    $s = $punto($NUM, 'Cuentas ' . $mes);
    $fin = gmdate('Y-m-t', strtotime($mes . '-01 12:00:00 UTC'));
    $mov($s, 'entrega', "$mes-01", 4, '2028-03-05');
    $mov($s, 'entrega', "$mes-10", 2, '2028-03-05');
    $mov($s, 'retiro', "$mes-20", 2, '2028-03-05');
    $mov($s, 'entrega', "$mes-15", 3, '2028-03-05');
    $dias = $serie($s, "$mes-01", $fin);
    $ok($banoDiasDe($NUM, $mes, $s) === $esperado, "$mes: $esperado baño-días", (string) $banoDiasDe($NUM, $mes, $s));
    $ok([$dias["$mes-09"], $dias["$mes-10"], $dias["$mes-15"], $dias["$mes-20"], $dias["$mes-21"], $dias[$fin]] === [4, 6, 9, 9, 7, 7],
        "$mes día por día: 09 → 4, 10 → 6, 15 → 9, 20 → 9 (el retiro cuenta), 21 → 7, último → 7");
    $siguiente = $dia($fin, 1);
    $ok($serie($s, $siguiente, $siguiente)[$siguiente] === 7, "$mes: el parque sigue el 1.º del mes siguiente");
    $mov($s, 'retiro', $fin, 7, '2028-03-05');
    $ok($banoDiasDe($NUM, $mes, $s) === $esperado && $banoDiasDe($NUM, substr($siguiente, 0, 7), $s) === 0,
        "retirado todo el último día: $mes no cambia y el mes siguiente queda en 0");
}
$r = $get("cliente_id=$NUM&mes=2028-02", $C);
$ok($r['estado'] === 200 && ($r['json']['datos']['totales']['bano_dias'] ?? null) === 183, 'GET /parque lee febrero de 2028 (leer no tiene ventana): 183', $cod($r));
$ok(Parque::banoDias($NUM, '2028-02')['dias'] === 29 && Parque::banoDias($NUM, '2027-02')['dias'] === 28, 'febrero tiene 29 días en 2028 y 28 en 2027');

// ===========================================================================
$titulo('5. El mismo día');
$D = $dia($HOY, -40);
$mov($P['Km 9'], 'entrega', $D, 2);
$mov($P['Km 9'], 'retiro', $D, 2);
$s9 = $serie($P['Km 9'], $D, $dia($D, 1));
$ok($s9[$D] === 2 && $s9[$dia($D, 1)] === 0 && Parque::tramos($vigentes($P['Km 9'])) === [['desde' => $D, 'hasta' => $D, 'cantidad' => 2]],
    'entregados y retirados el mismo día: ese día cuentan 2, el siguiente 0, un tramo de un día');
$ok($err(fn() => $mov($P['Km 12'], 'retiro', $D, 2)) === 'PARQUE_NEGATIVO', 'retirar de un punto vacío: 409');
$mov($P['Km 12'], 'entrega', $dia($D, -5), 3);
$mov($P['Km 12'], 'retiro', $D, 1);
$mov($P['Km 12'], 'entrega', $D, 1);
$s12 = $serie($P['Km 12'], $D, $dia($D, 1));
$ok($s12[$D] === 4 && $s12[$dia($D, 1)] === 3, 'un recambio el mismo día: ese día cuentan los dos (4), después 3 (S40, los dos extremos)');

// ===========================================================================
$titulo('6. Nunca se retira lo que no está');
$D1 = $dia($HOY, -60);
$sA = $P['Km 30'];
$mov($sA, 'entrega', $dia($D1, 1), 2);
[$f0, $a0] = [$filas(), $eslabones()];
$ok($err(fn() => $mov($sA, 'retiro', $D1, 2)) === 'PARQUE_NEGATIVO', '(a) un retiro el día antes de la entrega: 409 (con «total >= 0» pasaba)');
$ok($filas() === $f0 && $eslabones() === $a0, 'el 409 no deja movimiento ni eslabón');
$sB = $P['Km 33'];
$e1 = $mov($sB, 'entrega', $D1, 2)['movimiento']['id'];
$mov($sB, 'retiro', $dia($D1, 8), 2);
$ok($err(fn() => Parque::anular($e1, 'Prueba de la regla', null, true)) === 'PARQUE_NEGATIVO', '(b1) anular la entrega que un retiro necesita: 409');
$mov($sB, 'entrega', $dia($D1, 9), 2);
$ok($err(fn() => Parque::anular($e1, 'Prueba de la regla', null, true)) === 'PARQUE_NEGATIVO',
    '(b2) también con otra entrega el día siguiente al retiro (con «total >= 0» pasaba)');
$sC = $P['Km 40'];
$mov($sC, 'entrega', $D1, 3);
$mov($sC, 'retiro', $dia($D1, 19), 3);
$ok($err(fn() => $mov($sC, 'retiro', $dia($D1, 9), 1)) === 'PARQUE_NEGATIVO',
    '(c) un retiro que deja corto a uno posterior: 409 aunque su propio día alcance');
$sD = $P['Km 41'];
$mov($sD, 'entrega', $D1, 3);
$r = $mov($sD, 'retiro', $dia($D1, 3), 3);
$ok($r['cambio'] === true && $serie($sD, $dia($D1, 3), $dia($D1, 4)) === [$dia($D1, 3) => 3, $dia($D1, 4) => 0], '(d) retirar justo lo que hay: vale, y queda en 0');
$ok(str_contains($r['mensaje'], 'no quedan baños'), 'y lo dice', $r['mensaje']);

// ===========================================================================
$titulo('7. Anular y corregir');
$sE = $P['Km 44'];
$ent = $mov($sE, 'entrega', $dia($HOY, -20), 5)['movimiento']['id'];
$mov($sE, 'retiro', $dia($HOY, -5), 2);
foreach ([['  ab ', 422], [str_repeat('x', 256), 422]] as [$motivo, $esperado]) {
    $r = $post('/parque/anular', ['id' => $ent, 'motivo' => $motivo], $A);
    $ok($r['estado'] === $esperado, 'motivo ' . json_encode(mb_substr($motivo, 0, 10)) . ": $esperado", $cod($r));
}
$ok($post('/parque/anular', ['id' => 99999999, 'motivo' => 'No existe'], $A)['estado'] === 404, 'un movimiento que no existe: 404');
$r = $post('/parque/anular', ['id' => $ent, 'motivo' => 'Se cargó con el día mal'], $A);
$ok($r['estado'] === 409 && $cod($r) === 'PARQUE_NEGATIVO', 'anular la entrega que el retiro necesita: 409', $cod($r));
$a0 = $eslabones();
$r = $post('/parque/movimiento', ['uuid' => Prueba::uuid(), 'sitio_id' => $sE, 'tipo' => 'entrega', 'fecha' => $dia($HOY, -22), 'cantidad' => 5,
                                  'reemplaza_id' => $ent, 'motivo' => 'El día era el anterior'], $A);
$x = $r['json']['datos'] ?? [];
$viejo = Db::una('SELECT estado, motivo_anulacion FROM parque_movimiento WHERE id = :i', [':i' => $ent]);
$ok($r['estado'] === 201 && $viejo['estado'] === 'anulado' && $viejo['motivo_anulacion'] === 'El día era el anterior'
    && ($x['movimiento']['reemplaza_id'] ?? null) === $ent && $eslabones() === $a0 + 2,
    'corregir el día: anula y carga en una sola transacción, con dos eslabones y el vínculo', $cod($r) . ' ' . json_encode($viejo));
$ok(str_starts_with($x['mensaje'] ?? '', 'Corregido:'), 'y lo dice', $x['mensaje'] ?? '');
$sx = $serie($sE, $dia($HOY, -22), $dia($HOY, -4));
$ok($sx[$dia($HOY, -22)] === 5 && $sx[$dia($HOY, -5)] === 5 && $sx[$dia($HOY, -4)] === 3, 'la serie queda corrida: 5 desde el día nuevo, 3 después del retiro');
$r = $post('/parque/movimiento', ['uuid' => Prueba::uuid(), 'sitio_id' => $sE, 'tipo' => 'entrega', 'fecha' => $dia($HOY, -22), 'cantidad' => 1,
                                  'reemplaza_id' => $x['movimiento']['id'] ?? 0, 'motivo' => 'Eran menos'], $A);
$ok($r['estado'] === 409 && $cod($r) === 'PARQUE_NEGATIVO' && Db::col('SELECT estado FROM parque_movimiento WHERE id = :i', [':i' => $x['movimiento']['id'] ?? 0]) === 'vigente',
    'una corrección que dejaría corto al retiro se rechaza entera (nada queda a medias)', $cod($r));
$r = $post('/parque/movimiento', ['uuid' => Prueba::uuid(), 'sitio_id' => $sE, 'tipo' => 'entrega', 'fecha' => $dia($HOY, -22), 'cantidad' => 6,
                                  'reemplaza_id' => $x['movimiento']['id'] ?? 0], $A);
$ok($r['estado'] === 422, 'corregir sin decir por qué: 422', $cod($r));
$r = $post('/parque/movimiento', ['uuid' => Prueba::uuid(), 'sitio_id' => $sE, 'tipo' => 'entrega', 'fecha' => $dia($HOY, -22), 'cantidad' => 6,
                                  'reemplaza_id' => $x['movimiento']['id'] ?? 0, 'motivo' => 'No me corresponde'], $C);
$ok($r['estado'] === 403, 'coordinación no corrige lo que cargó administración', $cod($r));
$ret = (int) Db::col("SELECT id FROM parque_movimiento WHERE sitio_id = :s AND tipo = 'retiro' AND estado = 'vigente'", [':s' => $sE]);
$a0 = $eslabones();
$r1 = $post('/parque/anular', ['id' => $ret, 'motivo' => 'El retiro no se hizo'], $A);
$r2 = $post('/parque/anular', ['id' => $ret, 'motivo' => 'Otra vez'], $A);
$ok($r1['estado'] === 200 && ($r2['json']['datos']['cambio'] ?? null) === false && $eslabones() === $a0 + 1
    && Db::col('SELECT motivo_anulacion FROM parque_movimiento WHERE id = :i', [':i' => $ret]) === 'El retiro no se hizo',
    'anular dos veces: la segunda no cambia nada ni deja otro eslabón');
$e = Parque::estado($MIN, substr($dia($HOY, -5), 0, 7), $Ad['id'], true);
$listado = array_values(array_filter($e['movimientos'], static fn($m) => $m['id'] === $ret))[0] ?? [];
$ok(($listado['estado'] ?? null) === 'anulado' && ($listado['motivo'] ?? null) === 'El retiro no se hizo' && ($listado['anulado_por'] ?? null) === 'Coordinación',
    'lo anulado sigue a la vista, con el motivo y quién', json_encode($listado, JSON_UNESCAPED_UNICODE));
$ok($serie($sE, $dia($HOY, -4), $dia($HOY, -4))[$dia($HOY, -4)] === 5, 'y no cuenta: sin el retiro, el punto vuelve a 5');

// ===========================================================================
$titulo('8. Oráculo A: renglones como los de la app de Juli, contra un calendario en SQL');
$ORA = $cliente('Oráculo Inventado');
$po = [$punto($ORA, 'Oráculo 1'), $punto($ORA, 'Oráculo 2'), $punto($ORA, 'Oráculo 3')];
$semilla = random_int(1, 999999);
mt_srand($semilla);
echo "    (semilla $semilla)\n";
Db::q('CREATE TABLE oraculo_renglon (sitio INT, desde DATE, hasta DATE NULL, cantidad INT)');
$inicio = $dia($HOY, -700);
$renglones = [];
for ($i = 0; $i < 40; $i++) {
    $s = $po[$i % 3];
    $desde = $dia($inicio, mt_rand(0, 480));
    $hasta = mt_rand(1, 4) === 1 ? null : min($dia($desde, mt_rand(0, 120)), $HOY);
    $q = mt_rand(1, 5);
    // Como la app de Juli: renglones superpuestos se suman; desde = hasta es un día.
    // Dos renglones pueden dar el mismo movimiento: se confirma que es otro.
    $mov($s, 'entrega', $desde, $q, null, ['confirmado' => ['repetido']]);
    if ($hasta !== null) $mov($s, 'retiro', $hasta, $q, null, ['confirmado' => ['repetido']]);
    Db::q('INSERT INTO oraculo_renglon VALUES (:s, :d, :h, :q)', [':s' => $s, ':d' => $desde, ':h' => $hasta, ':q' => $q]);
    $renglones[] = [$s, $desde, $hasta, $q];
}
$fin = $HOY;
$cal = Db::todas(
    "WITH RECURSIVE cal(d) AS (SELECT CAST(:a AS DATE) UNION ALL SELECT d + INTERVAL 1 DAY FROM cal WHERE d < CAST(:b AS DATE))
     SELECT s.id AS sitio, cal.d AS dia,
            (SELECT COALESCE(SUM(o.cantidad), 0) FROM oraculo_renglon o WHERE o.sitio = s.id AND o.desde <= cal.d AND (o.hasta IS NULL OR cal.d <= o.hasta)) AS n
       FROM cal JOIN sitio s ON s.cliente_id = :c",
    [':a' => $inicio, ':b' => $fin, ':c' => $ORA]
);
$dif = [];
$calendario = [];
foreach ($cal as $f) $calendario[(int) $f['sitio']][$f['dia']] = (int) $f['n'];
foreach ($po as $s) {
    $mio = $serie($s, $inicio, $fin);
    foreach ($calendario[$s] as $d => $n) if ($mio[$d] !== $n) $dif[] = "$s $d: calendario $n, Parque {$mio[$d]}";
}
$ok(count($cal) === 3 * (count($calendario[$po[0]])) && $dif === [], 'día por día, en ' . count($calendario[$po[0]]) . ' días de tres puntos, Parque = calendario', implode(' | ', array_slice($dif, 0, 3)));
// Mes por mes, con la cuenta de la app de Juli (diasSolapados: los dos extremos, sin fin = fin de mes).
$solapados = static function (string $a, string $b, string $ini, string $fin): int {
    $x = max(strtotime($a), strtotime($ini));
    $y = min(strtotime($b), strtotime($fin));
    return $y < $x ? 0 : (int) round(($y - $x) / 86400) + 1;
};
$malMes = [];
for ($t = strtotime(substr($inicio, 0, 7) . '-01 12:00:00 UTC'); gmdate('Y-m', $t) <= substr($HOY, 0, 7); $t = strtotime('+1 month', $t)) {
    $mes = gmdate('Y-m', $t);
    [$ini, $finMes] = CertificacionMensual::rango($mes);
    foreach ($po as $s) {
        $juli = 0;
        foreach ($renglones as [$rs, $d0, $h0, $q]) if ($rs === $s) $juli += $q * $solapados($d0, $h0 ?? $finMes, $ini, $finMes);
        if ($juli !== $banoDiasDe($ORA, $mes, $s)) $malMes[] = "$mes $s: Juli $juli, Parque " . $banoDiasDe($ORA, $mes, $s);
    }
}
$ok($malMes === [], 'mes por mes, los baño-días de Parque = la cuenta de la app de Juli', implode(' | ', array_slice($malMes, 0, 3)));

$titulo('8b. Oráculo B: anulaciones al azar, con la regla calculada aparte');
$saldoNegativo = static function (int $sitio, int $sin): bool {
    // Al cierre de cada día con movimientos: entregas <= d − retiros <= d, sin el candidato.
    return (int) Db::col(
        "SELECT COUNT(*) FROM (SELECT DISTINCT fecha FROM parque_movimiento WHERE sitio_id = :s1 AND estado = 'vigente') f
          WHERE (SELECT COALESCE(SUM(IF(tipo = 'entrega', cantidad, -cantidad)), 0) FROM parque_movimiento
                  WHERE sitio_id = :s2 AND estado = 'vigente' AND id <> :x AND fecha <= f.fecha) < 0",
        [':s1' => $sitio, ':s2' => $sitio, ':x' => $sin]) > 0;
};
$aciertos = 0;
$fallos = [];
for ($i = 0; $i < 18; $i++) {
    $c = Db::una("SELECT id, sitio_id FROM parque_movimiento WHERE sitio_id IN ({$po[0]}, {$po[1]}, {$po[2]}) AND estado = 'vigente' ORDER BY RAND(:r) LIMIT 1",
                 [':r' => mt_rand()]);
    $espera = $saldoNegativo((int) $c['sitio_id'], (int) $c['id']) ? 'PARQUE_NEGATIVO' : 'ok';
    $dio = $err(fn() => Parque::anular((int) $c['id'], 'Anulación de prueba', null, true));
    if ($dio === $espera) $aciertos++; else $fallos[] = "{$c['id']}: esperaba $espera, dio $dio";
}
$ok($fallos === [], "las $aciertos anulaciones al azar hicieron lo que predice la regla calculada aparte", implode(' | ', $fallos));
$dif = [];
foreach (Db::todas(
    "WITH RECURSIVE cal(d) AS (SELECT CAST(:a AS DATE) UNION ALL SELECT d + INTERVAL 1 DAY FROM cal WHERE d < CAST(:b AS DATE))
     SELECT s.id AS sitio, cal.d AS dia,
            (SELECT COALESCE(SUM(cantidad), 0) FROM parque_movimiento m WHERE m.sitio_id = s.id AND m.estado = 'vigente' AND m.tipo = 'entrega' AND m.fecha <= cal.d) -
            (SELECT COALESCE(SUM(cantidad), 0) FROM parque_movimiento m WHERE m.sitio_id = s.id AND m.estado = 'vigente' AND m.tipo = 'retiro' AND m.fecha < cal.d) AS n
       FROM cal JOIN sitio s ON s.cliente_id = :c", [':a' => $inicio, ':b' => $fin, ':c' => $ORA]) as $f) {
    $mio = $serie((int) $f['sitio'], $f['dia'], $f['dia'])[$f['dia']];
    if ($mio !== (int) $f['n']) $dif[] = "{$f['sitio']} {$f['dia']}: SQL {$f['n']}, Parque $mio";
}
$ok($dif === [], 'después de anular, el total de cada día escrito con subconsultas = Parque', implode(' | ', array_slice($dif, 0, 3)));
$ok(Parque::verificar() === [], 'y el verificador no encuentra ningún día negativo');

// ===========================================================================
$titulo('9. Un punto de baja');
$sF = $P['Km 50'];
$mov($sF, 'entrega', $dia($HOY, -15), 2);
$baja = static fn(int $s, bool $activo) => Prueba::http('POST', '/api/v1/sitio/estado', ['id' => $s, 'activo' => $activo], $C);
$r = $baja($sF, false);
$ok($r['estado'] === 409 && $cod($r) === 'PUNTO_CON_PARQUE', 'con baños en el parque no se da de baja', $cod($r));
$retHoy = $mov($sF, 'retiro', $HOY, 2)['movimiento']['id'];
$r = $baja($sF, false);
$ok($r['estado'] === 200, 'con el retiro de hoy (hoy todavía cuenta) se da de baja: desde mañana no hay baños', $cod($r));
$ok($err(fn() => $mov($sF, 'entrega', $HOY, 1)) === 'PUNTO_DE_BAJA', 'de baja, no recibe entregas');
$ok($err(fn() => Parque::anular($retHoy, 'Volvería a tener baños', null, true)) === 'PUNTO_DE_BAJA',
    'ni se anula el retiro que lo dejó vacío (le volverían los baños)');
$ok($banoDiasDe($MIN, substr($dia($HOY, -15), 0, 7), $sF) > 0 && in_array($sF, array_column(Parque::estado($MIN, substr($HOY, 0, 7), null, true)['puntos'], 'sitio_id'), true),
    'su historia sigue contando y se ve, marcada de baja');
$r = $baja($sF, true);
$ok($r['estado'] === 200 && $err(fn() => $mov($sF, 'entrega', $HOY, 1)) === 'ok', 'dado de alta otra vez, recibe una entrega');
$ok($err(fn() => $mov($P['Km 0'], 'entrega', $HOY, 1, $HOY)) === 'ok' && $baja($P['Km 0'], false)['estado'] === 409, 'una entrega de hoy también frena la baja');

// ===========================================================================
$titulo('10. Una fusión mueve el parque y deshacerla lo devuelve');
$ORI = $cliente('Origen Inventado');
$DES = $cliente('Destino Inventado');
$so = $punto($ORI, 'Puesto del origen');
$mov($so, 'entrega', $dia($HOY, -10), 3);
$antes = $serie($so, $dia($HOY, -10), $HOY);
$pre = Cliente::previsualizar($ORI, $DES);
$fus = Cliente::fusionar($ORI, $DES, $pre['confirmacion'], 'Es el mismo cliente', null);
$ok($banoDiasDe($DES, substr($HOY, 0, 7), $so) > 0 && $serie($so, $dia($HOY, -10), $HOY) === $antes, 'fusionado: el destino tiene el parque del punto, igual día por día');
$m2 = $mov($so, 'entrega', $HOY, 1);
$ok(str_contains((string) Db::col("SELECT contenido FROM auditoria WHERE accion = 'parque_entrega' ORDER BY id DESC LIMIT 1"), '"cliente":' . $DES),
    'una entrega en el punto ya fusionado queda a nombre del destino');
Parque::anular((int) $m2['movimiento']['id'], 'Era de prueba', null, true);
Cliente::deshacer((int) $fus['fusion'], null);
$ok($banoDiasDe($ORI, substr($HOY, 0, 7), $so) > 0 && $banoDiasDe($DES, substr($HOY, 0, 7), $so) === 0 && $serie($so, $dia($HOY, -10), $HOY) === $antes,
    'deshecha: el parque vuelve al origen, igual que antes');
$ok($get('cliente_id=999999&mes=' . substr($HOY, 0, 7), $C)['estado'] === 404, 'un cliente que no existe: 404');
$ok($get("cliente_id=$MIN&mes=2026-13", $C)['estado'] === 422 && $get('mes=2026-10', $C)['estado'] === 422, 'un mes mal escrito o sin cliente: 422');
$e = Parque::estado($MIN, substr($HOY, 0, 7), null, true);
$ok(!in_array($Q, array_column($e['puntos'], 'sitio_id'), true), 'los puntos de otro cliente no aparecen');

// ===========================================================================
$titulo('11. El control contra lo atendido, contado como la certificación');
$CTL = $cliente('Control Inventado');
$c1 = $punto($CTL, 'Control 1');
$c2 = $punto($CTL, 'Control 2');
$mesC = $mesAnt;
$mov($c1, 'entrega', "$mesC-01", 5);
Db::q("INSERT INTO usuario (nombre, rol, activo, creado_utc) VALUES ('Chofer Control', 'chofer', 1, UTC_TIMESTAMP())");
$chofer = Db::insertarId();
// Una jornada es de una ruta o de una campaña (ck_jor_origen): la de este cliente.
Db::q("INSERT INTO campana (nombre, cliente_id, sitio_id, desde, hasta, cuadrilla_id, estado, creado_utc)
       VALUES ('Control', :c, :s, :d, :h, :q, 'planificada', UTC_TIMESTAMP())",
      [':c' => $CTL, ':s' => $c1, ':d' => "$mesC-01", ':h' => "$mesC-28", ':q' => (int) Recursos::crearCuadrilla('Control', null)['id']]);
$campCtl = Db::insertarId();
$limpiezas = static function (int $sitio, string $fecha, array $numeros, array $anulados = []) use ($chofer, $campCtl): void {
    Db::q("INSERT INTO jornada (fecha, ruta_id, campana_id, chofer_id, estado, creado_utc) VALUES (:f, NULL, :k, :c, 'cerrada', UTC_TIMESTAMP())",
          [':f' => $fecha, ':k' => $campCtl, ':c' => $chofer]);
    $j = Db::insertarId();
    Db::q("INSERT INTO parada_ejecucion (jornada_id, sitio_id, orden, cantidad_plan, cantidad_real, estado, origen, agregada, arribo_utc, cierre_utc)
           VALUES (:j, :s, 1, 0, :n, 'ejecutada', 'manual', 1, :a, :a2)",
          [':j' => $j, ':s' => $sitio, ':n' => count($numeros) + count($anulados), ':a' => $fecha . ' 13:00:00', ':a2' => $fecha . ' 13:30:00']);
    $p = Db::insertarId();
    foreach ([...array_map(static fn($n) => [$n, 'vigente'], $numeros), ...array_map(static fn($n) => [$n, 'anulado'], $anulados)] as [$n, $estado]) {
        Db::q("INSERT INTO servicio_unidad (uuid, jornada_id, parada_id, turno_uuid, tipo, numero, fuera_inventario, hora_utc, fotos_esperadas, estado, chofer_id, creado_utc)
               VALUES (:u, :j, :p, :t, 'limpieza', :n, 1, :h, 2, :e, :c, UTC_TIMESTAMP())",
              [':u' => Prueba::uuid(), ':j' => $j, ':p' => $p, ':t' => Prueba::uuid(), ':n' => $n, ':h' => $fecha . ' 13:10:00', ':e' => $estado, ':c' => $chofer]);
    }
};
$limpiezas($c1, "$mesC-05", ['1', '2', '3']);
$limpiezas($c1, "$mesC-12", ['1', '2', '3', '4', '5', '6']);
$limpiezas($c1, "$mesC-13", ['1'], ['2']);
$limpiezas($c2, "$mesC-14", ['9']);
$e = Parque::estado($CTL, $mesC, null, true);
$p1 = array_values(array_filter($e['puntos'], static fn($p) => $p['sitio_id'] === $c1))[0] ?? [];
$p2 = array_values(array_filter($e['puntos'], static fn($p) => $p['sitio_id'] === $c2))[0] ?? [];
$ok(($p1['limpiezas'] ?? null) === 10 && str_contains(implode(' ', $p1['avisos'] ?? []), Parque::dm("$mesC-12") . ' (6 de 5)')
    && !str_contains(implode(' ', $p1['avisos'] ?? []), Parque::dm("$mesC-05")),
    'en Control 1: 10 baños atendidos (el anulado no cuenta) y el aviso nombra el día con 6 de 5', json_encode([$p1['limpiezas'] ?? null, $p1['avisos'] ?? []], JSON_UNESCAPED_UNICODE));
$cert = CertificacionMensual::armar($CTL, $mesC);
$banCert = array_values(array_filter($cert['puntos'], static fn($p) => $p['sitio_id'] === $c1))[0]['banios'] ?? null;
$ok($banCert === ($p1['limpiezas'] ?? -1), 'los mismos baños atendidos que la certificación mensual del mes', "cert $banCert");
$ok(str_contains(implode(' ', $p2['avisos'] ?? []), 'parque en 0: ' . Parque::dm("$mesC-14")), 'en Control 2, una limpieza con el parque en 0, con su día',
    json_encode($p2['avisos'] ?? [], JSON_UNESCAPED_UNICODE));
// Un punto que se limpió sin parque cargado y después se dio de baja: es el parque que nadie cargó.
$c3 = $punto($CTL, 'Control 3');
$limpiezas($c3, "$mesC-15", ['4', '5']);
$ok($err(fn() => Sitio::cambiarEstado($c3, false, null)) === 'ok', 'sin parque cargado, el punto se da de baja');
$p3 = array_values(array_filter(Parque::estado($CTL, $mesC, null, true)['puntos'], static fn($p) => $p['sitio_id'] === $c3))[0] ?? [];
$ok(($p3['activo'] ?? null) === false && str_contains(implode(' ', $p3['avisos'] ?? []), 'parque en 0: ' . Parque::dm("$mesC-15")),
    'dado de baja, sigue a la vista con el aviso de limpiezas sin parque', json_encode($p3, JSON_UNESCAPED_UNICODE));
$p1 = array_values(array_filter(Parque::estado($CTL, substr($HOY, 0, 7), null, true)['puntos'], static fn($p) => $p['sitio_id'] === $c1))[0] ?? [];
$ok(!str_contains(implode(' ', $p1['avisos'] ?? []), 'inventario'), 'un cliente sin inventario numerado: no avisa de inventario en cada punto',
    json_encode($p1['avisos'] ?? [], JSON_UNESCAPED_UNICODE));
$b = (int) Db::col('SELECT id FROM base_operativa ORDER BY id LIMIT 1');
foreach (Recursos::altaActivos('bano', 'CT-', 1, 2, $b, null)['ids'] as $id) Recursos::mover($id, $c1, null, 'instalación', null);
$e = Parque::estado($CTL, substr($HOY, 0, 7), null, true);
$p1 = array_values(array_filter($e['puntos'], static fn($p) => $p['sitio_id'] === $c1))[0] ?? [];
$ok(str_contains(implode(' ', $p1['avisos']), 'El inventario tiene 2 baños numerados en este punto (CT-001, CT-002) y el parque dice 5'),
    'el inventario numerado contra el parque de hoy: avisa, con los números', json_encode($p1['avisos'], JSON_UNESCAPED_UNICODE));
$ok(str_contains($e['modo_texto'], 'por visita') && ($e['modo'] ?? null) === 'visita', 'y dice que a este cliente se le cobra por visita: el parque es informativo');

// ===========================================================================
$titulo('12. El mismo envío dos veces, y lo que se parece a algo ya cargado');
$s = $P['Km 5'];
$u = Prueba::uuid();
$cuerpo = ['uuid' => $u, 'sitio_id' => $s, 'tipo' => 'entrega', 'fecha' => $dia($HOY, -2), 'cantidad' => 2, 'nota' => 'Remito 123'];
[$f0, $a0] = [$filas(), $eslabones()];
$r1 = $post('/parque/movimiento', $cuerpo, $C);
$r2 = $post('/parque/movimiento', $cuerpo, $C);
$r3 = $post('/parque/movimiento', ['uuid' => strtoupper($u)] + $cuerpo, $C);
$ok($r1['estado'] === 201 && $r2['estado'] === 200 && ($r2['json']['datos']['cambio'] ?? null) === false && $r3['estado'] === 200
    && $filas() === $f0 + 1 && $eslabones() === $a0 + 1, 'el mismo envío dos veces (también con el uuid en mayúsculas): una fila, un eslabón', $r2['json']['datos']['mensaje'] ?? '');
$r = $post('/parque/movimiento', ['cantidad' => 3] + $cuerpo, $C);
$ok($r['estado'] === 409 && $cod($r) === 'UUID_REUSADO' && $filas() === $f0 + 1, 'el mismo uuid con otra cantidad: 409, nunca «ya estaba»', $cod($r));
$r = $post('/parque/movimiento', ['sitio_id' => $P['Km 9']] + $cuerpo, $C);
$ok($r['estado'] === 409 && $cod($r) === 'UUID_REUSADO', 'ni en otro punto', $cod($r));
$post('/parque/anular', ['id' => $r1['json']['datos']['movimiento']['id'], 'motivo' => 'Prueba de idempotencia'], $C);
$r = $post('/parque/movimiento', $cuerpo, $C);
$ok($r['estado'] === 200 && ($r['json']['datos']['movimiento']['estado'] ?? null) === 'anulado' && str_contains($r['json']['datos']['mensaje'] ?? '', 'se anuló'),
    'el mismo envío después de anulado: lo devuelve anulado, no lo revive', $r['json']['datos']['mensaje'] ?? '');
// Un baño que quedó en el lugar sin uso: un retiro marcado.
$sd = $punto($MIN, 'Km 70');
$mov($sd, 'entrega', $dia($HOY, -12), 3);
$des = ['uuid' => Prueba::uuid(), 'sitio_id' => $sd, 'tipo' => 'retiro', 'fecha' => $dia($HOY, -6), 'cantidad' => 1, 'desactivado' => true];
$r = $post('/parque/movimiento', $des, $C);
$ok($r['estado'] === 201 && ($r['json']['datos']['movimiento']['desactivado'] ?? null) === true
    && (int) Db::col('SELECT desactivado FROM parque_movimiento WHERE uuid = :u', [':u' => $des['uuid']]) === 1
    && str_contains((string) Db::col("SELECT contenido FROM auditoria WHERE accion = 'parque_retiro' ORDER BY id DESC LIMIT 1"), '"desactivado":true'),
    'un retiro de un baño desactivado en el lugar: queda marcado, también en su eslabón', $cod($r));
$ok($post('/parque/movimiento', ['desactivado' => false] + $des, $C)['estado'] === 409 && ($post('/parque/movimiento', $des, $C)['json']['datos']['cambio'] ?? null) === false,
    'el mismo envío sin la marca es otro pedido (409); igual, ya estaba');
// El mismo aviso cargado dos veces: un retiro que vacía el punto, con otro uuid.
$sv = $punto($MIN, 'Km 80');
$mov($sv, 'entrega', $dia($HOY, -14), 2);
$mov($sv, 'retiro', $dia($HOY, -7), 2);
$doble = ['sitio_id' => $sv, 'tipo' => 'retiro', 'fecha' => $dia($HOY, -7), 'cantidad' => 2];
$r = $post('/parque/movimiento', ['uuid' => Prueba::uuid()] + $doble, $C);
$ok($r['estado'] === 409 && $cod($r) === 'CONFIRMAR' && ($r['json']['error']['campos']['avisos'][0]['codigo'] ?? null) === 'repetido',
    'el retiro cargado dos veces: primero pregunta si es otro', $cod($r));
$r = $post('/parque/movimiento', ['uuid' => Prueba::uuid(), 'confirmado' => ['repetido']] + $doble, $C);
$ok($r['estado'] === 409 && $cod($r) === 'PARQUE_NEGATIVO' && str_contains($r['json']['error']['mensaje'] ?? '', 'ya hay retiros por 2 ese día: no quedan 2 para sacar'),
    'y si dicen que es otro, explica con los números que escribieron', $r['json']['error']['mensaje'] ?? '');
$vacio = $punto($MIN, 'Km 60');
$mov($vacio, 'entrega', $dia($HOY, -9), 2);
$ultimo = ['uuid' => Prueba::uuid(), 'sitio_id' => $vacio, 'tipo' => 'retiro', 'fecha' => $dia($HOY, -3), 'cantidad' => 2];
$r1 = $post('/parque/movimiento', $ultimo, $C);
$r2 = $post('/parque/movimiento', $ultimo, $C);
$ok($r1['estado'] === 201 && $r2['estado'] === 200 && ($r2['json']['datos']['cambio'] ?? null) === false,
    'el retiro que vació el punto, enviado otra vez: «ya estaba», no «no hay baños» (el uuid se mira antes que la regla)', $cod($r2));
$igual = ['uuid' => Prueba::uuid(), 'sitio_id' => $s, 'tipo' => 'entrega', 'fecha' => $dia($HOY, -1), 'cantidad' => 4];
$post('/parque/movimiento', $igual, $C2);
$r = $post('/parque/movimiento', ['uuid' => Prueba::uuid()] + $igual, $C);
$avisos = $r['json']['error']['campos']['avisos'] ?? [];
$ok($r['estado'] === 409 && $cod($r) === 'CONFIRMAR' && ($avisos[0]['codigo'] ?? null) === 'repetido' && str_contains($avisos[0]['texto'] ?? '', 'Coordinación'),
    'otro envío igual a uno ya cargado (otra persona, el mismo día y cantidad): se confirma', $avisos[0]['texto'] ?? $cod($r));
$r = $post('/parque/movimiento', ['uuid' => Prueba::uuid(), 'confirmado' => ['repetido']] + $igual, $C);
$ok($r['estado'] === 201, 'confirmado («es otra»), entra', $cod($r));
$EXT = $cliente('Externo Inventado');
$sx = $punto($EXT, 'Punto externo');
Cobro::fijar($EXT, $mesAnt2, 'externo', 'Lo factura otra app', null);
$r = $post('/parque/movimiento', ['uuid' => Prueba::uuid(), 'sitio_id' => $sx, 'tipo' => 'entrega', 'fecha' => "$mesAnt2-10", 'cantidad' => 2], $C);
$ok($r['estado'] === 409 && ($r['json']['error']['campos']['avisos'][0]['codigo'] ?? null) === 'externo', 'un mes que factura otra app: se confirma antes', $cod($r));
$r = $post('/parque/movimiento', ['uuid' => Prueba::uuid(), 'sitio_id' => $sx, 'tipo' => 'entrega', 'fecha' => "$mesAnt2-10", 'cantidad' => 2, 'confirmado' => ['externo']], $C);
$ok($r['estado'] === 201, 'y confirmado, entra', $cod($r));
$r = $get("cliente_id=$EXT&mes=$mesAnt2", $C);
$ok(str_contains($r['json']['datos']['modo_texto'] ?? '', 'app anterior'), 'la tarjeta dice que ese mes lo factura la app anterior', $r['json']['datos']['modo_texto'] ?? '');

// ===========================================================================
$titulo('13. Procesos a la vez, con la prueba sosteniendo el lock');
$api = str_replace('\\', '/', Prueba::$api);
$lanzar = static function (string $codigo, array $args) use ($api): array {
    file_put_contents(Prueba::$priv . '/carrera_parque.php', "<?php\nrequire '$api/lib/bootstrap.php';\n" .
        "set_error_handler(static function (int \$n, string \$m) { throw new ErrorException(\$m, 0, \$n); });\n\$que = \$argv[1] ?? '';\n" .
        "try {\n$codigo\n} catch (ErrorApi \$e) { echo \$e->codigo; } catch (PDOException \$e) { echo 'PDO:' . (\$e->errorInfo[1] ?? '?'); }" .
        " catch (Throwable \$e) { echo get_class(\$e) . ': ' . \$e->getMessage(); }\n");
    $procs = [];
    foreach ($args as $a) {
        $p = proc_open(Prueba::php() . ' ' . escapeshellarg(Prueba::$priv . '/carrera_parque.php') . ' ' . escapeshellarg($a),
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tub, null, array_merge(getenv(), ['CAMCA_PRIV' => Prueba::$priv]));
        $procs[] = [$p, $tub];
    }
    return $procs;
};
$juntar = static function (array $procs): array {
    $salidas = [];
    foreach ($procs as [$p, $tub]) {
        $salidas[] = trim((string) stream_get_contents($tub[1]) . stream_get_contents($tub[2]));
        fclose($tub[1]);
        fclose($tub[2]);
        proc_close($p);
    }
    sort($salidas);
    return $salidas;
};
$esperanLock = static function (int $n): bool {
    $t0 = microtime(true);
    while (microtime(true) - $t0 < 25) {
        $k = (int) Db::col("SELECT COUNT(*) FROM information_schema.INNODB_TRX t JOIN information_schema.PROCESSLIST p ON p.ID = t.trx_mysql_thread_id
                             WHERE t.trx_state = 'LOCK WAIT' AND p.DB = DATABASE()");
        if ($k >= $n) return true;
        usleep(100000);
    }
    return false;
};
$CAR = $cliente('Carreras Inventadas');
$sr = [$punto($CAR, 'Carrera 1'), $punto($CAR, 'Carrera 2'), $punto($CAR, 'Carrera 3'), $punto($CAR, 'Carrera 4')];
$dR = $dia($HOY, -30);
$mov($sr[0], 'entrega', $dR, 3);
$a0 = $eslabones();
// Retiros iguales a propósito: se mandan confirmados, para que decida la regla del parque.
$retiro = static fn(int $s, string $f, int $n): string => "echo Parque::registrar(['uuid' => Prueba_uuid(), 'sitio_id' => $s, 'tipo' => 'retiro', 'fecha' => '$f', 'cantidad' => $n, 'confirmado' => ['repetido']], null, true)['cambio'] ? 'cambio' : 'igual';";
$uuidHijo = "function Prueba_uuid(): string { \$b = random_bytes(16); \$b[6] = chr((ord(\$b[6]) & 0x0f) | 0x40); \$b[8] = chr((ord(\$b[8]) & 0x3f) | 0x80); return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex(\$b), 4)); }\n";

// R1: ocho retiros de 1 sobre un punto con 3, todos esperando el lock del cliente.
Db::pdo()->beginTransaction();
Db::una('SELECT id FROM cliente WHERE id = :c FOR UPDATE', [':c' => $CAR]);
$procs = $lanzar($uuidHijo . $retiro($sr[0], $dia($dR, 5), 1), array_fill(0, 8, 'r'));
$bloqueados = $esperanLock(8);
Db::pdo()->commit();
$sal = $juntar($procs);
$ok($bloqueados, 'los ocho procesos esperaron el lock del cliente (si alguno no espera, saltea el lock del cobro)');
$ok(count(array_keys($sal, 'cambio')) === 3 && count(array_keys($sal, 'PARQUE_NEGATIVO')) === 5, 'ocho retiros de 1 sobre 3: exactamente 3 entran y 5 no', implode(',', $sal));
$ok(Parque::faltante($vigentes($sr[0])) === null && $eslabones() === $a0 + 3, 'ningún día negativo y 3 eslabones');

// R2: la foto de la base se saca después del lock. La prueba agrega un retiro mientras los hijos esperan.
$mov($sr[1], 'entrega', $dR, 5);
Db::pdo()->beginTransaction();
Db::una('SELECT id FROM cliente WHERE id = :c FOR UPDATE', [':c' => $CAR]);
$procs = $lanzar($uuidHijo . $retiro($sr[1], $dia($dR, 3), 2), array_fill(0, 3, 'r'));
$bloqueados = $esperanLock(3);
Db::q("INSERT INTO parque_movimiento (uuid, sitio_id, tipo, fecha, cantidad, creado_utc) VALUES (:u, :s, 'retiro', :f, 2, UTC_TIMESTAMP())",
      [':u' => Prueba::uuid(), ':s' => $sr[1], ':f' => $dia($dR, 3)]);
Db::pdo()->commit();
$sal = $juntar($procs);
$ok($bloqueados && count(array_keys($sal, 'cambio')) === 1 && count(array_keys($sal, 'PARQUE_NEGATIVO')) === 2,
    'con un retiro agregado mientras esperaban, de tres retiros de 2 sobre 5 entra uno: leyeron después del lock', implode(',', $sal));
$ok(Parque::faltante($vigentes($sr[1])) === null, 'y el punto nunca queda negativo');

// R3: anular la entrega contra un retiro que la necesita: gana uno solo.
$eR = $mov($sr[2], 'entrega', $dR, 2)['movimiento']['id'];
Db::pdo()->beginTransaction();
Db::una('SELECT id FROM cliente WHERE id = :c FOR UPDATE', [':c' => $CAR]);
$procs = $lanzar($uuidHijo . "if (\$que === 'anular') { echo Parque::anular($eR, 'Carrera', null, true)['cambio'] ? 'cambio' : 'igual'; } else { " . $retiro($sr[2], $dia($dR, 4), 2) . ' }',
                 ['anular', 'retiro']);
$bloqueados = $esperanLock(2);
Db::pdo()->commit();
$sal = $juntar($procs);
$ok($bloqueados && count(array_keys($sal, 'cambio')) === 1 && Parque::faltante($vigentes($sr[2])) === null,
    'anular una entrega y retirar sus baños a la vez: gana uno y el punto no queda negativo', implode(',', $sal));

// R4: ocho veces el mismo envío.
$uR = Prueba::uuid();
Db::pdo()->beginTransaction();
Db::una('SELECT id FROM cliente WHERE id = :c FOR UPDATE', [':c' => $CAR]);
$procs = $lanzar("echo Parque::registrar(['uuid' => '$uR', 'sitio_id' => {$sr[3]}, 'tipo' => 'entrega', 'fecha' => '$dR', 'cantidad' => 3], null, true)['cambio'] ? 'cambio' : 'igual';",
                 array_fill(0, 8, 'x'));
$bloqueados = $esperanLock(8);
Db::pdo()->commit();
$sal = $juntar($procs);
$ok($bloqueados && count(array_keys($sal, 'cambio')) === 1 && count(array_keys($sal, 'igual')) === 7
    && (int) Db::col('SELECT COUNT(*) FROM parque_movimiento WHERE uuid = :u', [':u' => $uR]) === 1,
    'el mismo envío ocho veces a la vez: una fila, y siete «ya estaba»', implode(',', $sal));

// R6: una fusión mueve el punto mientras la entrega espera el lock del cliente viejo.
$NUEVO = $cliente('Carreras Destino');
$sm = $punto($CAR, 'Carrera que se muda');
Db::pdo()->beginTransaction();
Db::una('SELECT id FROM cliente WHERE id = :c FOR UPDATE', [':c' => $CAR]);
$procs = $lanzar($uuidHijo . "echo Parque::registrar(['uuid' => Prueba_uuid(), 'sitio_id' => $sm, 'tipo' => 'entrega', 'fecha' => '$dR', 'cantidad' => 2], null, true)['cambio'] ? 'cambio' : 'igual';",
                 ['x']);
$bloqueados = $esperanLock(1);
Db::q('UPDATE sitio SET cliente_id = :d WHERE id = :s', [':d' => $NUEVO, ':s' => $sm]);   // lo que hace una fusión
Db::pdo()->commit();
$sal = $juntar($procs);
$cont = (string) Db::col("SELECT contenido FROM auditoria WHERE accion = 'parque_entrega' ORDER BY id DESC LIMIT 1");
$ok($bloqueados && $sal === ['cambio'] && str_contains($cont, '"cliente":' . $NUEVO),
    'el punto cambió de cliente mientras esperaba: la entrega se vuelve a hacer con el cliente nuevo y queda a su nombre', implode(',', $sal));

// R5: dar de baja un punto y entregarle baños a la vez, con la prueba sosteniendo el punto.
$sb = $punto($CAR, 'Carrera baja');
Db::pdo()->beginTransaction();
Db::una('SELECT id FROM sitio WHERE id = :s FOR UPDATE', [':s' => $sb]);
$procs = $lanzar($uuidHijo . "if (\$que === 'baja') { Sitio::cambiarEstado($sb, false, null); echo 'baja'; } else { echo Parque::registrar(['uuid' => Prueba_uuid(), 'sitio_id' => $sb, 'tipo' => 'entrega', 'fecha' => '$HOY', 'cantidad' => 1], null, true)['cambio'] ? 'cambio' : 'igual'; }",
                 ['baja', 'entrega']);
$bloqueados = $esperanLock(2);
Db::pdo()->commit();
$sal = $juntar($procs);
$x = Parque::alCierre($sb, $HOY);
$inactivo = (int) Db::col('SELECT activo FROM sitio WHERE id = :s', [':s' => $sb]) === 0;
$ok($bloqueados && !($inactivo && $x['saldo'] > 0) && count(array_intersect($sal, ['baja', 'cambio', 'PUNTO_DE_BAJA', 'PUNTO_CON_PARQUE'])) === 2,
    'baja y entrega a la vez: nunca queda un punto de baja con baños', implode(',', $sal));
$ok(Prueba::errores500() === 0, 'ningún proceso dejó un error interno');

// ===========================================================================
$titulo('14. La base cierra');
$ok($eslabones() === $filas() + (int) Db::col("SELECT COUNT(*) FROM parque_movimiento WHERE estado = 'anulado'") - 1,
    'un eslabón por movimiento y otro por anulación (salvo el retiro que la prueba metió por SQL)');
$ok(Parque::verificar() === [], 'el verificador del parque no encuentra nada', json_encode(Parque::verificar()));
Db::q("INSERT INTO parque_movimiento (uuid, sitio_id, tipo, fecha, cantidad, creado_utc) VALUES (:u, :s, 'retiro', :f, 9, UTC_TIMESTAMP())",
      [':u' => Prueba::uuid(), ':s' => $sr[3], ':f' => $dR]);
$v = Parque::verificar();
$ok(count($v) === 1 && $v[0]['codigo'] === 'PARQUE_NEGATIVO' && $v[0]['sitio_id'] === $sr[3], 'un retiro metido por SQL que deja un día negativo: el verificador lo nombra', json_encode($v));
Db::q("DELETE FROM parque_movimiento WHERE sitio_id = :s AND tipo = 'retiro' AND cantidad = 9", [':s' => $sr[3]]);
Db::q("UPDATE sitio SET activo = 0 WHERE id = :s", [':s' => $sr[3]]);
$v = Parque::verificar();
$ok(count($v) === 1 && $v[0]['codigo'] === 'PARQUE_EN_PUNTO_DE_BAJA', 'un punto dado de baja por SQL con baños: también', json_encode($v));
Db::q("UPDATE sitio SET activo = 1 WHERE id = :s", [':s' => $sr[3]]);
$ok(Facturacion::verificar() === [], 'la facturación cierra (el parque no toca la facturación por visita)');
$ok(Auditoria::verificarCadena()['problemas'] === [], 'la cadena de auditoría sigue íntegra');
// El límite cuenta por hora de reloj: si la vuelta cruza la hora, se repite con otra persona.
for ($vuelta = 0; $vuelta < 2; $vuelta++) {
    $hora = intdiv(time(), 3600);
    $LIM = Prueba::supervisor("limite$vuelta@camca.test", 'supervisor')['token'];
    $estados = [];
    for ($i = 0; $i < 241; $i++) $estados[] = $post('/parque/movimiento', ['uuid' => 'x'], $LIM)['estado'];
    if (intdiv(time(), 3600) === $hora) break;
}
$ok(count(array_keys($estados, 422)) === 240 && end($estados) === 429, 'cargar tiene un límite por persona: el pedido 241 de la hora es 429', (string) end($estados));
$ok($get("cliente_id=$MIN&mes=" . substr($HOY, 0, 7), $LIM)['estado'] === 200, 'leer no comparte ese límite: la tarjeta se puede seguir mirando');
$ok(Prueba::errores500() === 0, 'ningún error 500 en el servidor');
$ok($hoyTz() === $HOY, 'la prueba no cruzó la medianoche argentina (si la cruzó, correrla de nuevo)');

Prueba::fin();
