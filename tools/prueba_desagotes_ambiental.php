<?php
declare(strict_types=1);

/**
 * Los desagotes en el control ambiental. Paso FJ.7.
 *
 * Lo recolectado en el campo se ESTIMABA como baños atendidos × 200 L
 * (supuesto S17). Un desagote de Los Azules trae los litros medidos por el
 * chofer: eso es un dato. Ahora lo recolectado es lo estimado por baños más lo
 * medido en desagotes, y la descarga en planta se compara y se reparte contra
 * ese total. El panel y el registro imprimible dicen qué parte es dato.
 *
 * Uso:
 *   npm run build
 *   CAMCA_PRIV=/ruta/a/camca_priv  php tools/prueba_desagotes_ambiental.php
 */

require __DIR__ . '/_prueba.php';

Prueba::preparar('camca_prueba_desagotes');
$ok = [Prueba::class, 'ok'];
$titulo = [Prueba::class, 'titulo'];

// ===========================================================================
$titulo('1. Tres jornadas: baños con un desagote, sólo baños, y sólo un desagote');
$sitio = (int) Db::col('SELECT id FROM sitio ORDER BY id LIMIT 1');
$rutas = array_map('intval', array_column(Db::todas('SELECT id FROM ruta_plantilla ORDER BY id LIMIT 3'), 'id'));
$jornada = static function (string $fecha, int $ruta, int $banos) use ($sitio): array {
    Db::q("INSERT INTO jornada (fecha, ruta_id, estado, creado_utc) VALUES (:f, :r, 'cerrada', UTC_TIMESTAMP())", [':f' => $fecha, ':r' => $ruta]);
    $j = Db::insertarId();
    Db::q("INSERT INTO parada_ejecucion (jornada_id, sitio_id, orden, cantidad_plan, cantidad_real, estado, origen)
           VALUES (:j, :s, 1, :n, :n2, 'ejecutada', 'manual')", [':j' => $j, ':s' => $sitio, ':n' => $banos, ':n2' => $banos]);
    return [$j, Db::insertarId()];
};
$desagote = static function (int $j, int $p, int $litros, string $estado = 'vigente'): void {
    Db::q("INSERT INTO servicio_unidad (uuid, jornada_id, parada_id, tipo, litros, hora_utc, estado, creado_utc)
           VALUES (:u, :j, :p, 'desagote', :l, UTC_TIMESTAMP(), :e, UTC_TIMESTAMP())",
          [':u' => Prueba::uuid(), ':j' => $j, ':p' => $p, ':l' => $litros, ':e' => $estado]);
};
[$j1, $p1] = $jornada('2026-09-21', $rutas[0], 10);
$desagote($j1, $p1, 3000);
$desagote($j1, $p1, 999, 'anulado');
[$j2, $p2] = $jornada('2026-09-21', $rutas[1], 5);
[$j3, $p3] = $jornada('2026-09-22', $rutas[2], 0);
$desagote($j3, $p3, 3000);
$ok(true, 'J1: 10 baños y un desagote de 3.000 L (y otro anulado de 999); J2: 5 baños; J3: un desagote de 3.000 L sin baños');

$t = Ambiental::trazabilidad('2026-09-21', '2026-09-22', '2026-09-30');
$por = array_column($t['jornadas'], null, 'jornada_id');
$ok($por[$j1]['litros_estimados'] === 2000 && $por[$j1]['litros_desagote'] === 3000 && $por[$j1]['litros_recolectados'] === 5000,
    'J1: 2.000 L estimados por baños + 3.000 L medidos = 5.000 L recolectados', json_encode(array_intersect_key($por[$j1], array_flip(['litros_estimados', 'litros_desagote', 'litros_recolectados']))));
$ok($por[$j2]['litros_desagote'] === 0 && $por[$j2]['litros_recolectados'] === 1000, 'J2: sólo baños, 1.000 L estimados');
$ok($por[$j3]['litros_estimados'] === 0 && $por[$j3]['litros_recolectados'] === 3000, 'J3: 3.000 L medidos y ninguno estimado');
$ok(count(array_filter($t['servicios'], static fn($s) => $s['litros_desagote'] === 999)) === 0, 'el desagote anulado no suma en ningún lado');

// ===========================================================================
$titulo('2. Una descarga se reparte en proporción a lo recolectado');
$planta = Ambiental::guardarPlanta(['nombre' => 'Planta de tratamiento Calingasta', 'habilitacion' => 'H-1234', 'habilitacion_vence' => '2027-12-31'], null)['id'];
Ambiental::registrar(['fecha' => '2026-09-22', 'planta_id' => $planta, 'litros' => 4000, 'manifiesto' => 'M-0001', 'jornadas' => [$j1, $j2]], null);
$t = Ambiental::trazabilidad('2026-09-21', '2026-09-22', '2026-09-30');
$por = array_column($t['jornadas'], null, 'jornada_id');
$ok($por[$j1]['litros_dispuestos'] === 3333 && $por[$j2]['litros_dispuestos'] === 667,
    '4.000 L entre J1 (5.000 recolectados) y J2 (1.000): 3.333 y 667, que suman lo que recibió la planta',
    $por[$j1]['litros_dispuestos'] . ' + ' . $por[$j2]['litros_dispuestos']);
$ok(array_filter($por[$j1]['alertas'], static fn($a) => $a['codigo'] === 'volumen_bajo') === [], 'J1 no tiene volumen bajo');

$titulo('3. El volumen bajo mira lo medido');
Ambiental::registrar(['fecha' => '2026-09-23', 'planta_id' => $planta, 'litros' => 1500, 'manifiesto' => 'M-0002', 'jornadas' => [$j3]], null);
$t = Ambiental::trazabilidad('2026-09-21', '2026-09-22', '2026-09-30');
$por = array_column($t['jornadas'], null, 'jornada_id');
$bajo = array_values(array_filter($por[$j3]['alertas'], static fn($a) => $a['codigo'] === 'volumen_bajo'));
$ok(count($bajo) === 1 && str_contains($bajo[0]['texto'], '3000 medidos en desagotes'),
    'J3: 1.500 L recibidos de 3.000 medidos es volumen bajo (antes, sin baños, se estimaban 0 L y no saltaba)', $bajo[0]['texto'] ?? '');

// ===========================================================================
$titulo('4. El panel y el registro imprimible dicen qué es dato');
$S = Prueba::supervisor();
$r = Prueba::http('GET', '/api/v1/ambiental?desde=2026-09-21&hasta=2026-09-22', null, $S['token']);
$res = $r['json']['datos']['resumen'] ?? [];
$ok($r['estado'] === 200 && ($res['litros_desagote'] ?? 0) === 6000 && ($res['litros_recolectados'] ?? 0) === 9000 && ($res['litros_estimados'] ?? 0) === 3000,
    'el resumen del panel: 3.000 estimados + 6.000 medidos = 9.000 recolectados', json_encode(array_intersect_key($res, array_flip(['litros_estimados', 'litros_desagote', 'litros_recolectados']))));
$html = Prueba::http('GET', '/api/v1/ambiental/registro?desde=2026-09-21&hasta=2026-09-22', null, $S['token'])['cuerpo'];
$ok(str_contains($html, 'Desagotes (L medidos)') && str_contains($html, '6000 L medidos en desagotes'),
    'el registro imprimible tiene la columna de lo medido y lo suma en el resumen');
$ok(str_contains($html, 'son un dato, no una estimación'), 'y explica la diferencia');

$ok(Prueba::errores500() === 0, 'cero respuestas 500 en toda la prueba', (string) Prueba::errores500());

Prueba::fin();
