<?php
declare(strict_types=1);

/**
 * Certificación mensual por cliente. Paso FJ.12.
 *
 * Reemplaza la hoja «CERTIFICACIÓN LOS AZULES» del REG 28. Se siembra el mes
 * pasado con la forma de esa hoja (los nueve puntos, limpiezas de un chofer y
 * desagotes de otro, un remito por visita, la descarga en planta de cada día)
 * y con los casos que la hoja resolvía a mano: un servicio no realizado (que
 * la hoja contaba igual), uno sin remito, un día sin disposición final, un
 * baño fuera del inventario, una parada sin resolver y otra reprogramada.
 * Los nombres y los números son inventados: el repositorio es público.
 *
 * Uso:
 *   npm run build
 *   CAMCA_PRIV=/ruta/a/camca_priv  php tools/prueba_certificacion_mensual.php
 */

require __DIR__ . '/_prueba.php';

Prueba::preparar('camca_prueba_certificacion_mensual');
$ok = [Prueba::class, 'ok'];
$titulo = [Prueba::class, 'titulo'];

$hoy = gmdate('Y-m-d', time() - 3 * 3600);
$mes = gmdate('Y-m', strtotime(substr($hoy, 0, 7) . '-01 00:00:00 UTC -1 month'));
$dia = static fn(int $d): string => $mes . '-' . str_pad((string) $d, 2, '0', STR_PAD_LEFT);
$dm = static fn(int $d): string => str_pad((string) $d, 2, '0', STR_PAD_LEFT) . '/' . substr($mes, 5, 2);

// ===========================================================================
$titulo('1. Un mes de Los Azules con la forma del REG 28');
Db::q("INSERT INTO cliente (nombre, provisorio, registro_por_unidad, creado_utc) VALUES ('Los Azules', 0, 1, UTC_TIMESTAMP())");
$la = Db::insertarId();
Db::q("INSERT INTO cliente (nombre, provisorio, creado_utc) VALUES ('Otra empresa', 0, UTC_TIMESTAMP())");
$otra = Db::insertarId();
$sitio = static function (string $nombre, int $cliente, int $k): int {
    Db::q("INSERT INTO sitio (codigo, nombre, cliente_id, lat, lon, activo, creado_utc) VALUES (:c, :n, :cl, :la, -69.4, 1, UTC_TIMESTAMP())",
          [':c' => 'LA-' . $k, ':n' => $nombre, ':cl' => $cliente, ':la' => -31.4 - $k / 100]);
    return Db::insertarId();
};
$S = [];
foreach (['Predio Calingasta', 'Km 0', 'Km 14', 'Km 19', 'Km 22', 'Km 27', 'Candadito', 'La Virgencita', 'Barrealito'] as $k => $n) {
    $S[$n] = $sitio('Los Azules - ' . $n, $la, $k);
}
$sOtra = $sitio('Otra empresa - Obrador', $otra, 20);
$usuario = static function (string $n): int {
    Db::q("INSERT INTO usuario (nombre, rol, activo, creado_utc) VALUES (:n, 'chofer', 1, UTC_TIMESTAMP())", [':n' => $n]);
    return Db::insertarId();
};
$leo = $usuario('Leandro Prueba');
$ani = $usuario('Aníbal Prueba');
$sup = Prueba::supervisor();
$rutas = array_map('intval', array_column(Db::todas('SELECT id FROM ruta_plantilla ORDER BY id LIMIT 2'), 'id'));

$jornadas = [];
$jornada = static function (int $d, int $chofer) use ($dia, $rutas, $leo, &$jornadas): int {
    $clave = $d . '-' . $chofer;
    if (isset($jornadas[$clave])) return $jornadas[$clave];
    Db::q("INSERT INTO jornada (fecha, ruta_id, chofer_id, estado, creado_utc) VALUES (:f, :r, :c, 'cerrada_confirmada', UTC_TIMESTAMP())",
          [':f' => $dia($d), ':r' => $chofer === $leo ? $rutas[0] : $rutas[1], ':c' => $chofer]);
    return $jornadas[$clave] = Db::insertarId();
};
$orden = [];
$parada = static function (int $d, int $chofer, int $sitio, string $estado = 'ejecutada', ?string $motivo = null) use ($jornada, $dia, &$orden): int {
    $j = $jornada($d, $chofer);
    $orden[$j] = ($orden[$j] ?? 0) + 1;
    $t = $dia($d) . sprintf(' %02d:00:00', 11 + $orden[$j]);
    Db::q("INSERT INTO parada_ejecucion (jornada_id, sitio_id, orden, cantidad_plan, cantidad_real, estado, motivo, origen, arribo_utc, cierre_utc, conciliacion)
           VALUES (:j, :s, :o, 0, 0, :e, :m, 'flota', :a, :c, 'doble')",
          [':j' => $j, ':s' => $sitio, ':o' => $orden[$j], ':e' => $estado, ':m' => $motivo,
           ':a' => $estado === 'planificada' ? null : $t, ':c' => $estado === 'planificada' ? null : $t]);
    return Db::insertarId();
};
$unidad = static function (int $p, string $tipo, ?string $numero, ?int $litros = null, int $fuera = 0, string $estado = 'vigente'): void {
    $x = Db::una('SELECT pe.jornada_id, pe.cierre_utc, j.chofer_id FROM parada_ejecucion pe JOIN jornada j ON j.id = pe.jornada_id WHERE pe.id = :p', [':p' => $p]);
    Db::q("INSERT INTO servicio_unidad (uuid, jornada_id, parada_id, tipo, numero, fuera_inventario, litros, hora_utc, fotos_esperadas, estado, chofer_id, creado_utc)
           VALUES (:u, :j, :p, :t, :n, :f, :l, :h, :fe, :e, :c, UTC_TIMESTAMP())",
          [':u' => Prueba::uuid(), ':j' => $x['jornada_id'], ':p' => $p, ':t' => $tipo, ':n' => $numero, ':f' => $fuera, ':l' => $litros,
           ':h' => $x['cierre_utc'], ':fe' => $tipo === 'limpieza' ? 2 : 0, ':e' => $estado, ':c' => $x['chofer_id']]);
    if ($tipo === 'limpieza') Db::q('UPDATE parada_ejecucion SET cantidad_real = cantidad_real + 1 WHERE id = :p', [':p' => $p]);
};
$banios = static function (int $p, array $nums) use ($unidad): int { foreach ($nums as $n) $unidad($p, 'limpieza', $n); return $p; };

// Día 2: limpiezas en Km 0, Km 14 y el predio.
$p = [];
$p['02km0'] = $banios($parada(2, $leo, $S['Km 0']), ['01', '02']);
$p['02km14'] = $banios($parada(2, $leo, $S['Km 14']), ['03']);
$p['02predio'] = $banios($parada(2, $leo, $S['Predio Calingasta']), ['10', '11', '12']);
// Día 3: el desagote del predio, con la atmosférica.
$p['03desag'] = $parada(3, $ani, $S['Predio Calingasta']);
$unidad($p['03desag'], 'desagote', null, 3000);
// Día 4: limpieza Y desagote en la misma parada del predio: un remito, dos renglones.
$p['04barr'] = $banios($parada(4, $leo, $S['Barrealito']), ['20']);
$p['04km0'] = $banios($parada(4, $leo, $S['Km 0']), ['01', '02']);
$p['04predio'] = $banios($parada(4, $leo, $S['Predio Calingasta']), ['10', '11']);
$unidad($p['04predio'], 'desagote', null, 1500);
// Día 7: sin descarga en planta; un baño con un número que no está en el inventario.
$p['07km19'] = $banios($parada(7, $leo, $S['Km 19']), ['30']);
$p['07virg'] = $parada(7, $leo, $S['La Virgencita']);
$unidad($p['07virg'], 'limpieza', '40');
$unidad($p['07virg'], 'limpieza', '99', null, 1);
// Día 9: Km 22 no se hizo (la hoja lo contaba igual); Km 0 se hizo y no tiene remito.
$p['09km22'] = $parada(9, $leo, $S['Km 22'], 'no_ejecutada', 'Camino cortado');
$p['09km0'] = $banios($parada(9, $leo, $S['Km 0']), ['01']);
// Día 10: un desagote de dos cámaras.
$p['10desag'] = $parada(10, $ani, $S['Predio Calingasta']);
$unidad($p['10desag'], 'desagote', null, 2000);
$unidad($p['10desag'], 'desagote', null, 1000);
$unidad($p['10desag'], 'desagote', null, 700, 0, 'anulado');
// Día 11: Km 22 quedó sin resolver; Barrealito se reprogramó a otro día.
$p['11km22'] = $parada(11, $leo, $S['Km 22'], 'planificada');
$p['11barr'] = $banios($parada(11, $leo, $S['Barrealito']), ['20']);
Db::q("UPDATE parada_ejecucion SET flujo = 'reprogramado' WHERE id = :p", [':p' => $p['11barr']]);
// Otro cliente, el mismo día: no es de esta certificación.
$p['02otra'] = $parada(2, $leo, $sOtra);
Db::q('UPDATE parada_ejecucion SET cantidad_real = 4 WHERE id = :p', [':p' => $p['02otra']]);

// Remitos de todo lo hecho, menos Km 0 del día 9.
$remitos = [];
foreach (['02km0', '02km14', '02predio', '03desag', '04barr', '04km0', '04predio', '07km19', '07virg', '10desag', '02otra'] as $k) {
    Prueba::evidencia($p[$k], 'foto', 'foto ' . $k . random_bytes(8));
    Trabajo::alinearConCampo($p[$k], $sup['id']);
    Trabajo::mover($p[$k], 'verificado');
    $remitos[$k] = Remito::emitir($p[$k], $sup['id'])['numero'];
}
$ok(count($remitos) === 11 && count(array_unique($remitos)) === 11, 'once remitos emitidos por la plataforma, uno por parada', implode(' ', array_slice($remitos, 0, 3)) . ' …');

// La descarga en planta de cada día, menos el 7.
$planta = Ambiental::guardarPlanta(['nombre' => 'Planta de tratamiento de prueba', 'habilitacion' => 'H-0001', 'habilitacion_vence' => '2099-12-31'], null)['id'];
foreach ([2 => ['M-10472', [$leo]], 3 => ['M-10474', [$ani]], 4 => ['M-10482', [$leo]], 9 => ['M-10499', [$leo]], 10 => ['M-10501', [$ani]]] as $d => [$m, $quienes]) {
    Ambiental::registrar(['fecha' => $dia($d), 'planta_id' => $planta, 'litros' => 3000, 'manifiesto' => $m,
                          'jornadas' => array_map(static fn($q) => $jornadas[$d . '-' . $q], $quienes)], null);
}
$ok(true, 'cinco descargas en planta con su manifiesto (el día 7 no tiene)');

// ===========================================================================
$titulo('2. El resumen por punto');
$c = CertificacionMensual::armar($la, $mes);
$por = array_column($c['puntos'], null, 'punto');
$ok(array_column($c['puntos'], 'punto') === ['Los Azules - Barrealito', 'Los Azules - Candadito', 'Los Azules - Km 0', 'Los Azules - Km 14',
    'Los Azules - Km 19', 'Los Azules - Km 22', 'Los Azules - Km 27', 'Los Azules - La Virgencita', 'Los Azules - Predio Calingasta'],
    'los nueve puntos del cliente, también los que no tuvieron servicio, y en orden (Km 0 antes que Km 14)');
$ok(!isset($por['Otra empresa - Obrador']), 'el punto de otro cliente no aparece');
$fila = static fn(string $n) => array_intersect_key($por['Los Azules - ' . $n], array_flip(['limpiezas', 'banios', 'desagotes', 'litros', 'total']));
$ok($fila('Predio Calingasta') === ['limpiezas' => 2, 'banios' => 5, 'desagotes' => 3, 'litros' => 7500, 'total' => 5],
    'Predio Calingasta: 2 limpiezas (5 baños) y 3 desagotes (7.500 L)', json_encode($fila('Predio Calingasta')));
$ok($fila('Km 0') === ['limpiezas' => 3, 'banios' => 5, 'desagotes' => 0, 'litros' => 0, 'total' => 3], 'Km 0: 3 limpiezas, con la que no tiene remito', json_encode($fila('Km 0')));
$ok($fila('Km 22')['total'] === 0, 'Km 22: cero; el no realizado no se cuenta (la hoja lo contaba) y el sin resolver tampoco');
$ok($fila('Barrealito')['limpiezas'] === 1, 'Barrealito: 1; la reprogramada no cuenta en este día');
$ok($fila('Km 27')['total'] === 0 && $fila('Candadito')['total'] === 0, 'Km 27 y Candadito: sin servicio en el mes');
$ok($c['totales'] === ['limpiezas' => 9, 'banios' => 15, 'desagotes' => 3, 'litros' => 7500, 'total' => 12, 'no_realizados' => 1],
    'totales: 9 limpiezas (15 baños), 3 desagotes, 12 servicios, 1 no realizado', json_encode($c['totales']));

// Los mismos conteos con una consulta escrita aparte, sin pasar por la librería.
$sql = Db::todas(
    "SELECT s.nombre,
            SUM(EXISTS (SELECT 1 FROM servicio_unidad u WHERE u.parada_id = pe.id AND u.estado = 'vigente' AND u.tipo = 'limpieza')
                OR NOT EXISTS (SELECT 1 FROM servicio_unidad u WHERE u.parada_id = pe.id AND u.estado = 'vigente')) AS limpiezas,
            SUM(EXISTS (SELECT 1 FROM servicio_unidad u WHERE u.parada_id = pe.id AND u.estado = 'vigente' AND u.tipo = 'desagote')) AS desagotes
       FROM parada_ejecucion pe JOIN jornada j ON j.id = pe.jornada_id JOIN sitio s ON s.id = pe.sitio_id
      WHERE s.cliente_id = :c AND pe.estado = 'ejecutada' AND pe.flujo NOT IN ('reprogramado', 'anulado')
        AND j.fecha BETWEEN :d AND :h
      GROUP BY s.nombre", [':c' => $la, ':d' => $mes . '-01', ':h' => gmdate('Y-m-t', strtotime($mes . '-01 00:00:00 UTC'))]);
$distintos = array_filter($sql, static fn($r) => (int) $r['limpiezas'] !== $por[$r['nombre']]['limpiezas'] || (int) $r['desagotes'] !== $por[$r['nombre']]['desagotes']);
$ok(count($sql) === 6 && $distintos === [], 'los conteos por punto coinciden con SQL escrito aparte', count($sql) . ' puntos con servicio');

// ===========================================================================
$titulo('3. El detalle, renglón por renglón');
$det = $c['detalle'];
$ok(count($det) === 13, 'trece renglones: 9 limpiezas, 3 desagotes y el no realizado', (string) count($det));
$de = static fn(string $k, string $act) => array_values(array_filter($det, static fn($x) => $x['parada_id'] === $p[$k] && $x['actividad'] === $act))[0] ?? null;
$ok(($de('04predio', 'limpieza')['remito'] ?? 1) === $remitos['04predio'] && ($de('04predio', 'desagote')['remito'] ?? 2) === $remitos['04predio'],
    'limpieza y desagote en la misma parada: dos renglones con el mismo remito', $remitos['04predio']);
$ok(($de('02predio', 'limpieza')['detalle'] ?? '') === 'Baños N.º 10, 11, 12' && $de('02predio', 'limpieza')['cantidad'] === 3, 'la limpieza dice qué baños');
$ok(($de('10desag', 'desagote')['litros'] ?? 0) === 3000 && $de('10desag', 'desagote')['detalle'] === '2 cámaras', 'el desagote de dos cámaras: 3.000 L (el anulado no suma)');
$ok(($de('02km0', 'limpieza')['disposicion'] ?? '') === 'M-10472' && $de('02km0', 'limpieza')['operador'] === 'Leandro Prueba', 'cada servicio con su disposición final y su operador');
$ok(($de('03desag', 'desagote')['operador'] ?? '') === 'Aníbal Prueba', 'el desagote, con el operador de la atmosférica');
$nr = $de('09km22', 'limpieza');
$ok($nr !== null && $nr['realizado'] === false && $nr['motivo'] === 'Camino cortado' && $nr['disposicion'] === null, 'el no realizado figura con su motivo, sin disposición');
$ok($de('11km22', 'limpieza') === null && $de('11barr', 'limpieza') === null, 'lo sin resolver y lo reprogramado no van al detalle');
$fechas = array_column($det, 'fecha');
$ordenadas = $fechas;
sort($ordenadas);
$ok($fechas === $ordenadas, 'en orden de fecha', $dm(2) . ' a ' . $dm(10));

// ===========================================================================
$titulo('4. Las observaciones, solas');
$obs = implode("\n", $c['observaciones']);
$ok(str_contains($obs, 'Un servicio no tiene remito: ' . $dm(9) . ' Los Azules - Km 0.'), 'el servicio sin remito, nombrado');
$ok(str_contains($obs, '2 servicios no tienen disposición final registrada: ' . $dm(7) . ' Los Azules - Km 19; ' . $dm(7) . ' Los Azules - La Virgencita.'), 'el día sin descarga en planta, con sus dos servicios');
$ok(str_contains($obs, 'Un servicio no se realizó y no se cuenta en el resumen: ' . $dm(9) . ' Los Azules - Km 22 (Camino cortado).'), 'el no realizado, con su motivo');
$ok(str_contains($obs, 'Un baño tiene un número que no está en el inventario: ' . $dm(7) . ' Los Azules - La Virgencita N.º 99.'), 'el baño fuera del inventario');
$ok(str_contains($obs, 'Queda una parada del mes sin resolver: ' . $dm(11) . ' Los Azules - Km 22.'), 'la parada sin resolver');
$ok(!str_contains($obs, 'todavía no terminó') && count($c['observaciones']) === 5, 'el mes pasado ya terminó: cinco observaciones y ninguna más', (string) count($c['observaciones']));
$ok(!str_contains($obs, $remitos['04predio']), 'la parada con limpieza y desagote no aparece dos veces');
$parcial = CertificacionMensual::armar($la, substr($hoy, 0, 7));
$ok(str_contains(implode(' ', $parcial['observaciones']), 'El mes todavía no terminó') || substr($hoy, 8, 2) === gmdate('t', strtotime($hoy)),
    'el mes en curso lo dice');

// ===========================================================================
$titulo('5. Se emite congelada y numerada');
Prueba::servidor();
$T = $sup['token'];
$tChofer = Sesion::crear($leo, 'chofer')['token'];
$r = Prueba::http('POST', '/api/v1/certificacion-mensual', ['cliente_id' => $la, 'periodo' => $mes], $tChofer);
$ok($r['estado'] === 403, 'un chofer no emite', 'HTTP ' . $r['estado']);
$r = Prueba::http('GET', '/api/v1/certificacion-mensual/previa?cliente_id=' . $la . '&periodo=' . $mes, null, $T);
$ok($r['estado'] === 200 && ($r['json']['datos']['previa']['totales']['total'] ?? 0) === 12 && $r['json']['datos']['emitida'] === null,
    'la vista previa: lo que saldría hoy, sin emitida todavía');
$r = Prueba::http('GET', '/api/v1/certificacion-mensual/previa?cliente_id=' . $la . '&periodo=' . $mes . '&formato=html', null, $T);
$ok($r['estado'] === 200 && str_contains($r['cuerpo'], '<div class="marca">BORRADOR</div>'), 'la vista previa en HTML dice BORRADOR');

$r = Prueba::http('POST', '/api/v1/certificacion-mensual', ['cliente_id' => $la, 'periodo' => $mes], $T);
$cert = $r['json']['datos'] ?? [];
$ok($r['estado'] === 201 && ($cert['numero'] ?? '') === 'CERT-A-000001', 'la oficina la emite: CERT-A-000001', 'HTTP ' . $r['estado'] . ' ' . ($cert['numero'] ?? substr($r['cuerpo'], 0, 160)));
$id1 = (int) ($cert['id'] ?? 0);
$r = Prueba::http('POST', '/api/v1/certificacion-mensual', ['cliente_id' => $la, 'periodo' => $mes], $T);
$ok($r['estado'] === 409 && ($r['json']['error']['codigo'] ?? '') === 'CERTIFICACION_DUPLICADA' && str_contains($r['json']['error']['mensaje'] ?? '', 'CERT-A-000001'),
    'otra del mismo mes: rechazada, diciendo cuál está');
$ok((int) Db::col("SELECT ultimo FROM numerador WHERE tipo = 'CERT'") === 1, 'y no gastó un número');

$html1 = Prueba::http('GET', '/api/v1/certificacion-mensual/' . $id1 . '?formato=html', null, $T);
$ok($html1['estado'] === 200 && str_contains($html1['cuerpo'], 'CERT-A-000001') && str_contains($html1['cuerpo'], 'Por Los Azules')
    && !str_contains($html1['cuerpo'], 'BORRADOR'), 'el HTML: número, firmas de las dos partes y sin la marca de borrador');
$pdf1 = Prueba::http('GET', '/api/v1/certificacion-mensual/' . $id1 . '?formato=pdf', null, $T);
$ok($pdf1['estado'] === 200 && str_starts_with($pdf1['cuerpo'], '%PDF') && str_contains($pdf1['cuerpo'], 'CERT-A-000001'), 'el PDF', strlen($pdf1['cuerpo']) . ' bytes');
$nombreMes = CertificacionMensual::nombreMes($mes);
$ok(str_contains($html1['cuerpo'], '<td>' . mb_strtoupper(mb_substr($nombreMes, 0, 1)) . mb_substr($nombreMes, 1) . '</td>') && !str_contains($html1['cuerpo'], ' De ' . substr($mes, 0, 4)),
    'el mes escrito como se escribe: «' . mb_strtoupper(mb_substr($nombreMes, 0, 1)) . mb_substr($nombreMes, 1) . '»');
file_put_contents(Prueba::$priv . '/certificacion.html', $html1['cuerpo']);
file_put_contents(Prueba::$priv . '/certificacion.pdf', $pdf1['cuerpo']);
$ok(str_contains($pdf1['cuerpo'], '(Por Los Azules)') && str_contains($pdf1['cuerpo'], '(Aclaraci'), 'el PDF lleva el bloque de firmas');

// ===========================================================================
$titulo('6. Corregir una jornada después no cambia la emitida');
$banios($p['02km14'], ['05']);                                                  // un baño más en Km 14
Db::q("UPDATE servicio_unidad SET estado = 'anulado' WHERE parada_id = :p", [':p' => $p['03desag']]);   // un desagote menos
Db::q("UPDATE sitio SET nombre = 'Los Azules - Km 14 (nuevo)' WHERE id = :s", [':s' => $S['Km 14']]);
$html2 = Prueba::http('GET', '/api/v1/certificacion-mensual/' . $id1 . '?formato=html', null, $T);
$ok($html2['cuerpo'] === $html1['cuerpo'], 'la emitida sigue igual byte a byte', strlen($html2['cuerpo']) . ' bytes');
$ok(Prueba::http('GET', '/api/v1/certificacion-mensual/' . $id1 . '?formato=pdf', null, $T)['cuerpo'] === $pdf1['cuerpo'], 'y el PDF también');
$prev = CertificacionMensual::armar($la, $mes);
$ok($prev['totales']['banios'] === 16 && $prev['totales']['desagotes'] === 2, 'la vista previa sí cambia: 16 baños y 2 desagotes');
$leida = CertificacionMensual::leer($id1);
$ok($leida['intacto'] && $leida['limpiezas'] === 9 && $leida['desagotes'] === 3, 'intacta, con lo que se emitió');
Db::q("UPDATE certificacion_mensual SET datos_json = REPLACE(datos_json, '\"litros\":7500', '\"litros\":9500') WHERE id = :i", [':i' => $id1]);
$ok(!CertificacionMensual::leer($id1)['intacto'], 'si alguien toca el contenido en la base, deja de estar intacta');
Db::q("UPDATE certificacion_mensual SET datos_json = REPLACE(datos_json, '\"litros\":9500', '\"litros\":7500') WHERE id = :i", [':i' => $id1]);

// ===========================================================================
$titulo('7. Anular y volver a emitir');
$r = Prueba::http('POST', '/api/v1/certificacion-mensual?accion=anular', ['certificacion_id' => $id1, 'motivo' => 'Faltaba un baño de Km 14'], $T);
$ok($r['estado'] === 200, 'se anula con motivo', 'HTTP ' . $r['estado']);
$h = Prueba::http('GET', '/api/v1/certificacion-mensual/' . $id1 . '?formato=html', null, $T)['cuerpo'];
$ok(str_contains($h, '<div class="marca">ANULADA</div>') && str_contains($h, 'Faltaba un baño de Km 14'), 'la anulada lo dice, con el motivo');
$r = Prueba::http('POST', '/api/v1/certificacion-mensual', ['cliente_id' => $la, 'periodo' => $mes], $T);
$ok($r['estado'] === 201 && ($r['json']['datos']['numero'] ?? '') === 'CERT-A-000002' && ($r['json']['datos']['datos']['totales']['banios'] ?? 0) === 16,
    'la nueva sale con otro número y lo corregido', $r['json']['datos']['numero'] ?? '');
$l = Prueba::http('GET', '/api/v1/certificaciones-mensuales?cliente_id=' . $la, null, $T)['json']['datos']['certificaciones'] ?? [];
$ok(array_column($l, 'numero') === ['CERT-A-000002', 'CERT-A-000001'] && array_column($l, 'estado') === ['emitida', 'anulada'], 'la lista tiene las dos');
$aud = array_values(array_filter(Numerador::auditar(), static fn($s) => ($s['tipo'] ?? '') === 'CERT'));
$ok(count($aud) === 1 && ($aud[0]['huecos'] ?? null) === [] && (int) ($aud[0]['emitidos'] ?? 0) === 2, 'la auditoría de numeración la incluye, sin huecos');
$ok((int) Db::col("SELECT COUNT(*) FROM auditoria WHERE entidad = 'certificacion_mensual'") === 3, 'tres eslabones de auditoría: emitida, anulada, emitida');

// ===========================================================================
$titulo('8. Lo que no se emite');
$antes = (int) Db::col("SELECT ultimo FROM numerador WHERE tipo = 'CERT'");
$vacio = gmdate('Y-m', strtotime($mes . '-01 00:00:00 UTC -1 month'));
$r = Prueba::http('POST', '/api/v1/certificacion-mensual', ['cliente_id' => $la, 'periodo' => $vacio], $T);
$ok($r['estado'] === 409 && ($r['json']['error']['codigo'] ?? '') === 'SIN_SERVICIOS', 'un mes sin servicios: no hay nada que certificar', $r['json']['error']['mensaje'] ?? '');
$futuro = gmdate('Y-m', strtotime(substr($hoy, 0, 7) . '-01 00:00:00 UTC +1 month'));
$r = Prueba::http('POST', '/api/v1/certificacion-mensual', ['cliente_id' => $la, 'periodo' => $futuro], $T);
$ok($r['estado'] === 422, 'un mes que no empezó: no', 'HTTP ' . $r['estado']);
$r = Prueba::http('POST', '/api/v1/certificacion-mensual', ['cliente_id' => $la, 'periodo' => '2026-13'], $T);
$ok($r['estado'] === 422, 'un mes que no existe: no', 'HTTP ' . $r['estado']);
$ok((int) Db::col("SELECT ultimo FROM numerador WHERE tipo = 'CERT'") === $antes, 'y ninguno gastó número');
$r = Prueba::http('GET', '/api/v1/certificacion-mensual/999999', null, $T);
$ok($r['estado'] === 404, 'una que no existe: 404');
$r = Prueba::http('GET', '/api/v1/certificacion-mensual/previa?cliente_id[]=1&periodo=' . $mes, null, $T);
$ok($r['estado'] === 422, 'la dirección armada a mano: un aviso, no un error', 'HTTP ' . $r['estado']);

// ===========================================================================
$titulo('9. Se emite lo que se vio, y una alterada no se dibuja (FC.2)');
$viva = (int) Db::col('SELECT id FROM certificacion_mensual WHERE unico_activo = :v', [':v' => 'CERT-' . $la . '-' . $mes]);
CertificacionMensual::anular($viva, 'Para probar la emisión confirmada', $sup['id']);
$previa = static fn() => Prueba::http('GET', '/api/v1/certificacion-mensual/previa?cliente_id=' . $la . '&periodo=' . $mes, null, $T)['json']['datos'] ?? [];
$v1 = $previa();
$ok(preg_match('/^[0-9a-f]{64}$/', (string) ($v1['sha'] ?? '')) === 1 && $v1['sha'] === CertificacionMensual::huella($v1['previa']),
    'la vista previa trae la huella de lo que muestra');
$banios($p['04km0'], ['06']);                                                   // llega un baño después de mirar
$antes = (int) Db::col("SELECT ultimo FROM numerador WHERE tipo = 'CERT'");
$r = Prueba::http('POST', '/api/v1/certificacion-mensual', ['cliente_id' => $la, 'periodo' => $mes, 'confirmacion' => $v1['sha']], $T);
$ok($r['estado'] === 409 && ($r['json']['error']['codigo'] ?? '') === 'PREVIA_DESACTUALIZADA',
    'confirmar una vista previa que ya no es la del mes no emite', ($r['json']['error']['codigo'] ?? 'HTTP ' . $r['estado']));
$ok((int) Db::col("SELECT ultimo FROM numerador WHERE tipo = 'CERT'") === $antes, 'y no gasta número');
$r = Prueba::http('POST', '/api/v1/certificacion-mensual', ['cliente_id' => $la, 'periodo' => $mes, 'confirmacion' => 'corta'], $T);
$ok($r['estado'] === 422, 'una confirmación que no es una huella se rechaza', 'HTTP ' . $r['estado']);
$v2 = $previa();
$r = Prueba::http('POST', '/api/v1/certificacion-mensual', ['cliente_id' => $la, 'periodo' => $mes, 'confirmacion' => $v2['sha']], $T);
$id3 = (int) ($r['json']['datos']['id'] ?? 0);
$ok($r['estado'] === 201 && ($r['json']['datos']['numero'] ?? '') === 'CERT-A-000003' && ($r['json']['datos']['sha'] ?? '') === $v2['sha'],
    'con la vista previa de ahora, emite exactamente eso', $r['json']['datos']['numero'] ?? ('HTTP ' . $r['estado']));
$aud = array_values(array_filter(Numerador::auditar(), static fn($s) => ($s['tipo'] ?? '') === 'CERT'));
$ok(($aud[0]['huecos'] ?? null) === [] && (int) ($aud[0]['emitidos'] ?? 0) === 3, 'la numeración sigue sin huecos');

Db::q("UPDATE certificacion_mensual SET datos_json = REPLACE(datos_json, 'Barrealito', 'Barrealito (tocado)') WHERE id = :i", [':i' => $id3]);
foreach (['html', 'pdf'] as $f) {
    $r = Prueba::http('GET', "/api/v1/certificacion-mensual/$id3?formato=$f", null, $T);
    $ok($r['estado'] === 409 && ($r['json']['error']['codigo'] ?? '') === 'CERTIFICACION_ALTERADA',
        "una certificación tocada en la base no se dibuja en $f (antes salía con el contenido tocado)", ($r['json']['error']['codigo'] ?? 'HTTP ' . $r['estado']));
}
$lista = Prueba::http('GET', '/api/v1/certificaciones-mensuales?cliente_id=' . $la, null, $T)['json']['datos']['certificaciones'] ?? [];
$marcadas = array_column(array_filter($lista, static fn($c) => $c['alterada']), 'numero');
$ok($marcadas === ['CERT-A-000003'], 'la lista la marca alterada, y sólo a ella', implode(', ', $marcadas));
$coinciden = array_filter($lista, static fn($c) => $c['alterada'] === !CertificacionMensual::leer((int) $c['id'])['intacto']);
$ok(count($coinciden) === count($lista), 'la marca que calcula la base coincide con la que calcula PHP');
$prob = CertificacionMensual::verificar();
$ok(count($prob) === 1 && $prob[0]['codigo'] === 'ALTERADA' && str_contains($prob[0]['detalle'], 'CERT-A-000003'), 'el verificador la nombra');
$vAud = Prueba::http('GET', '/api/v1/auditoria?verificar=1&limite=1', null, $T)['json']['datos']['verificacion'] ?? [];
$ok(count($vAud['certificaciones']['problemas'] ?? []) === 1 && ($vAud['ok'] ?? true) === false, 'y la verificación de Auditoría también');
Db::q("INSERT INTO usuario (rol, nombre, email, pass_hash, cliente_id, activo, creado_utc)
       VALUES ('cliente', 'Portal', 'portal@azules.test', :h, :c, 1, UTC_TIMESTAMP())",
      [':h' => password_hash('clave-de-prueba-12', PASSWORD_BCRYPT), ':c' => $la]);
$P = Sesion::crear(Db::insertarId(), 'cliente')['token'];
$vistas = static fn() => (int) Db::col("SELECT COUNT(*) FROM auditoria WHERE entidad = 'portal' AND accion = 'certificacion_vista'");
$antesV = $vistas();
$r = Prueba::http('GET', '/api/v1/portal/certificacion/' . $id3, null, $P);
$ok($r['estado'] === 409 && $vistas() === $antesV, 'el cliente tampoco la ve en su portal, y no queda como vista', 'HTTP ' . $r['estado']);
Db::q("UPDATE certificacion_mensual SET datos_json = REPLACE(datos_json, 'Barrealito (tocado)', 'Barrealito') WHERE id = :i", [':i' => $id3]);
$r = Prueba::http('GET', "/api/v1/certificacion-mensual/$id3?formato=html", null, $T);
$ok($r['estado'] === 200 && CertificacionMensual::verificar() === [], 'devuelto el contenido emitido, vuelve a abrirse y el verificador queda limpio');

$ok(Prueba::errores500() === 0, 'cero respuestas 500 del servidor', (string) Prueba::errores500());
echo PHP_EOL . 'La certificación: ' . Prueba::$priv . '/certificacion.pdf' . PHP_EOL;
Prueba::fin();
