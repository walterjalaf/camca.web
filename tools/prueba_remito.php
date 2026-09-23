<?php
declare(strict_types=1);

/**
 * Verificación ejecutable del paso F2.1 (remito digital).
 *
 * Lo que el plan pide: el remito de una jornada real del dataset, completo y
 * consistente con el R28.
 *
 * "Consistente" se comprueba campo por campo contra el R28 congelado, y
 * además se comprueba lo que hace que la consistencia no sea casualidad: que
 * corregir la jornada DESPUÉS no mueve ni un byte del remito, y que no sale
 * remito de trabajo sin verificar ni de trabajo que no se hizo.
 *
 * Todo lo que tiene endpoint se prueba POR HTTP, con el servidor levantado.
 *
 * Uso:
 *   CAMCA_PRIV=/ruta/a/camca_priv  php tools/prueba_remito.php
 */

require __DIR__ . '/_prueba.php';

Prueba::preparar('camca_prueba_f21');
$ok = [Prueba::class, 'ok'];
$titulo = [Prueba::class, 'titulo'];

// ===========================================================================
$titulo('1. Una jornada real del dataset, cerrada en el campo');
$paradas = Prueba::jornada(700, '2026-09-21', 1);
$ok(count($paradas) === 13, 'la ruta del lunes tiene sus 13 paradas', (string) count($paradas));

// La primera con foto y firma; la última cerrada como NO hecha.
$foto  = Prueba::evidencia($paradas[0], 'foto', 'bytes de una foto de prueba');
$firma = Prueba::evidencia($paradas[0], 'firma', '<svg>firma de prueba</svg>');
$noHecha = $paradas[count($paradas) - 1];
Db::q("UPDATE parada_ejecucion SET estado = 'no_ejecutada', cantidad_real = NULL, motivo = 'Portón cerrado'
        WHERE id = :p", [':p' => $noHecha]);
$hechas = array_slice($paradas, 0, -1);

$sup = Prueba::supervisor();
$T = $sup['token'];

// ===========================================================================
$titulo('2. Sin verificar no hay remito');
$r = Prueba::http('POST', '/api/v1/remito', ['parada_id' => $hechas[0]], $T);
$ok($r['estado'] === 409 && ($r['json']['error']['codigo'] ?? '') === 'SIN_VERIFICAR',
    'emitir sobre trabajo en «planificado» se rechaza', 'HTTP ' . $r['estado'] . ' ' . ($r['json']['error']['codigo'] ?? ''));
$ok((int) Db::col("SELECT ultimo FROM numerador WHERE tipo = 'REM'") === 0,
    'y no consumió ningún número');
$ok((int) Db::col("SELECT COUNT(*) FROM registro") === 0,
    'ni emitió un R28 de paso');

// ===========================================================================
$titulo('3. La oficina verifica por HTTP');
$r = Prueba::http('POST', '/api/v1/trabajo/mover', ['parada_id' => $hechas[0], 'hacia' => 'verificado'], $T);
$ok($r['estado'] === 200, 'POST /trabajo/mover responde', 'HTTP ' . $r['estado'] . ' ' . substr($r['cuerpo'], 0, 160));
$ok(count($r['json']['datos']['alineados'] ?? []) === 2,
    'alinea el circuito con el cierre en el campo: en_curso y ejecutado',
    implode(' → ', array_column($r['json']['datos']['alineados'] ?? [], 'hacia')));
$h = Trabajo::historial($hechas[0]);
$ok(array_column($h['movimientos'], 'hacia') === ['en_curso', 'ejecutado', 'verificado'],
    'el historial tiene los tres pasos, en orden', implode(',', array_column($h['movimientos'], 'hacia')));
$ok($h['coherente'], 'y la columna y el historial cuentan lo mismo');
$ctx = json_decode((string) $h['movimientos'][0]['contexto'], true);
$ok(($ctx['origen'] ?? '') === 'cierre_en_campo', 'el paso alineado dice de dónde salió', $ctx['origen'] ?? '—');

foreach (array_slice($hechas, 1) as $p) {
    Prueba::http('POST', '/api/v1/trabajo/mover', ['parada_id' => $p, 'hacia' => 'verificado'], $T);
}
$verificadas = (int) Db::col("SELECT COUNT(*) FROM parada_ejecucion WHERE jornada_id = 700 AND flujo = 'verificado'");
$ok($verificadas === count($hechas), 'todas las hechas quedan verificadas', $verificadas . ' de ' . count($hechas));

$r = Prueba::http('POST', '/api/v1/trabajo/mover', ['parada_id' => $noHecha, 'hacia' => 'verificado'], $T);
$ok($r['estado'] === 409 && ($r['json']['error']['codigo'] ?? '') === 'SIN_RESULTADO_EN_CAMPO',
    'la NO hecha no se verifica', ($r['json']['error']['codigo'] ?? 'HTTP ' . $r['estado']));
$ok(Trabajo::estado($noHecha) === 'planificado', 'y no se movió ni un paso', Trabajo::estado($noHecha));

// ===========================================================================
$titulo('4. Un remito por cada trabajo verificado');
$remitos = [];
foreach ($hechas as $p) {
    $r = Prueba::http('POST', '/api/v1/remito', ['parada_id' => $p], $T);
    if ($r['estado'] !== 201) {
        $ok(false, 'emisión de la parada ' . $p, 'HTTP ' . $r['estado'] . ' ' . substr($r['cuerpo'], 0, 200));
        continue;
    }
    $remitos[$p] = $r['json']['datos'];
}
$ok(count($remitos) === count($hechas), 'salieron todos por HTTP 201', count($remitos) . ' remitos');
$seqs = array_map(static fn($x) => (int) $x['numero_seq'], array_values($remitos));
$ok($seqs === range(1, count($hechas)), 'con numeración correlativa sin huecos', implode(',', array_slice($seqs, 0, 6)) . '…');
$primero = $remitos[$hechas[0]];
$ok($primero['numero'] === 'REM-A-000001', 'en su propia serie', $primero['numero']);
$ok((int) Db::col("SELECT COUNT(*) FROM registro WHERE tipo = 'R28' AND estado = 'emitido'") === count($hechas),
    'cada remito emitió su R28 en el camino', (string) Db::col("SELECT COUNT(*) FROM registro WHERE tipo = 'R28'"));

$aud = array_values(array_filter(Numerador::auditar(), static fn($s) => $s['tipo'] === 'REM'));
$ok(isset($aud[0]) && $aud[0]['huecos'] === [] && $aud[0]['contador_coherente'],
    'el auditor de numeración da la serie REM sana');

// ===========================================================================
$titulo('5. Consistente con el R28, campo por campo');
$inconsistentes = [];
foreach ($remitos as $p => $x) {
    $rem = Remito::leer((int) $x['id']);
    $r28 = Formulario::leer((int) $rem['registro_id']);
    $d = $rem['datos'];
    $v = $r28['valores'];
    $pares = [
        'número de R28'   => [$d['r28']['numero'], $r28['numero']],
        'huella del R28'  => [$d['r28']['sha'], $r28['sha']],
        'cantidad'        => [$d['items'][0]['cantidad'], $v['cantidad_real']],
        'cantidad plan'   => [$d['items'][0]['cantidad_plan'], $v['cantidad_plan']],
        'sitio'           => [$d['sitio']['nombre'], $v['sitio']],
        'dirección'       => [$d['sitio']['direccion'], $v['direccion']],
        'cliente'         => [$d['cliente'], $v['cliente']],
        'fecha'           => [$d['fecha_servicio'], $v['fecha_servicio']],
        'arribo'          => [$d['ejecucion']['arribo'], $v['arribo']],
        'cierre'          => [$d['ejecucion']['cierre'], $v['cierre']],
        'origen'          => [$d['ejecucion']['origen_marca'], $v['origen_marca']],
        'chofer'          => [$d['responsables']['chofer'], $v['chofer']],
        'emisor'          => [$rem['emisor'], $r28['emisor']],
        'parada'          => [$rem['parada_id'], $p],
    ];
    foreach ($pares as $campo => [$a, $b]) {
        if ($a !== $b) $inconsistentes[] = "$p/$campo: " . json_encode($a) . ' ≠ ' . json_encode($b);
    }
}
$ok($inconsistentes === [], 'los ' . count($remitos) . ' remitos coinciden con su R28 en 14 campos cada uno',
    implode(' | ', array_slice($inconsistentes, 0, 3)));

$d0 = Remito::leer((int) $primero['id'])['datos'];
$shas = array_column($d0['evidencias'], 'sha256');
sort($shas);
$esperado = [$foto['sha256'], $firma['sha256']];
sort($esperado);
$ok($shas === $esperado, 'la evidencia del remito es la que congeló el R28, con su huella', count($shas) . ' evidencias');
$ok($d0['items'][0]['descripcion'] === 'Limpieza y mantenimiento de baño químico',
    'el servicio sale descripto en castellano', $d0['items'][0]['descripcion']);
$ok($d0['conformidad'] === null, 'sin conformidad cargada, el remito lo dice como null (F2.2 la completa)');

// ===========================================================================
$titulo('6. Una sola vez por trabajo');
$antes = (int) Db::col("SELECT ultimo FROM numerador WHERE tipo = 'REM'");
$r = Prueba::http('POST', '/api/v1/remito', ['parada_id' => $hechas[0]], $T);
$ok($r['estado'] === 409 && ($r['json']['error']['codigo'] ?? '') === 'REMITO_DUPLICADO',
    'emitir de nuevo se rechaza', ($r['json']['error']['codigo'] ?? 'HTTP ' . $r['estado']));
$ok(str_contains((string) ($r['json']['error']['mensaje'] ?? ''), 'REM-A-000001'),
    'y el mensaje nombra el remito que ya existe');
$ok((int) Db::col("SELECT ultimo FROM numerador WHERE tipo = 'REM'") === $antes, 'sin gastar un número');

// ===========================================================================
$titulo('7. El remito es una foto: corregir la jornada no lo toca');
$htmlAntes = Prueba::http('GET', '/api/v1/remito/' . $primero['id'] . '?formato=html', null, $T)['cuerpo'];
$pdfAntes  = Prueba::http('GET', '/api/v1/remito/' . $primero['id'] . '?formato=pdf', null, $T)['cuerpo'];
Db::q("UPDATE parada_ejecucion SET cantidad_real = 99, cierre_utc = '2026-09-21 23:59:00' WHERE id = :p", [':p' => $hechas[0]]);
Db::q("UPDATE sitio SET nombre = 'OTRO NOMBRE' WHERE id = (SELECT sitio_id FROM parada_ejecucion WHERE id = :p)", [':p' => $hechas[0]]);
$htmlDespues = Prueba::http('GET', '/api/v1/remito/' . $primero['id'] . '?formato=html', null, $T)['cuerpo'];
$pdfDespues  = Prueba::http('GET', '/api/v1/remito/' . $primero['id'] . '?formato=pdf', null, $T)['cuerpo'];
$ok($htmlAntes === $htmlDespues && $htmlAntes !== '', 'el HTML sale idéntico byte a byte', strlen($htmlAntes) . ' bytes');
// El PDF lleva fecha de creación: se compara sin esa línea.
$sinFecha = static fn($s) => preg_replace('/\/CreationDate \([^)]*\)/', '', $s);
$ok($sinFecha($pdfAntes) === $sinFecha($pdfDespues), 'y el PDF también');
$ok(!str_contains($htmlDespues, 'OTRO NOMBRE') && !str_contains($htmlDespues, '>99<'),
    'ninguno de los dos valores corregidos aparece');

// ===========================================================================
$titulo('8. El papel');
$h = $htmlAntes;
$ok(str_contains($h, 'REM-A-000001'), 'lleva el número');
$ok(str_contains($h, 'Remito de servicio'), 'dice qué es');
$ok(str_contains($h, 'no válido como factura'), 'y qué no es (S9)');
$ok(str_contains($h, 'CAMCA S.A.S.') && str_contains($h, '30-71792648-6'), 'con el emisor y su CUIT');
$ok(str_contains($h, (string) $remitos[$hechas[0]]['r28']['numero']), 'y la referencia al R28 del que salió',
    (string) $remitos[$hechas[0]]['r28']['numero']);
$ok(str_contains($h, 'no dejó conformidad'), 'sin conformidad, lo dice en vez de dejar un hueco en blanco');
$ok(!str_contains($h, '<script') && !preg_match('/<link[^>]+href=["\']http/i', $h),
    'sin JavaScript ni recursos externos');
$ok(str_contains($h, '@page') && str_contains($h, 'A4'), 'con CSS de impresión A4');
// Sin clave de firma (esta prueba no la pone), el papel no se llama
// certificado: lo dice al revés, con todas las letras.
$ok(!str_contains($h, 'Remito certificado') && str_contains($h, 'no es un certificado'),
    'y sin clave de firma no se llama «certificado»: dice que NO lo es');

$ok(str_starts_with($pdfAntes, '%PDF-1.4') && str_ends_with(trim($pdfAntes), '%%EOF'), 'el PDF es un PDF',
    strlen($pdfAntes) . ' bytes');
$r = Prueba::http('GET', '/api/v1/remito/' . $primero['id'] . '?formato=pdf', null, $T);
$ok(str_contains($r['cabeceras']['content-type'] ?? '', 'application/pdf'), 'servido como PDF');
$ok(str_contains($r['cabeceras']['content-disposition'] ?? '', 'REM-A-000001.pdf'), 'con el número como nombre de archivo');

// ===========================================================================
$titulo('9. Anular no libera el número');
$ultimo = end($hechas);
$idUlt = (int) $remitos[$ultimo]['id'];
$r = Prueba::http('POST', '/api/v1/remito?accion=anular', ['remito_id' => $idUlt], $T);
$ok($r['estado'] === 422, 'sin motivo no se anula', 'HTTP ' . $r['estado']);
$r = Prueba::http('POST', '/api/v1/remito?accion=anular', ['remito_id' => $idUlt, 'motivo' => 'Cantidad mal cargada'], $T);
$ok($r['estado'] === 200, 'con motivo sí', 'HTTP ' . $r['estado']);
$anulado = Remito::leer($idUlt);
$ok($anulado['estado'] === 'anulado' && $anulado['numero'] === $remitos[$ultimo]['numero'],
    'queda anulado y con su número', $anulado['numero']);
$r = Prueba::http('POST', '/api/v1/remito', ['parada_id' => $ultimo], $T);
$ok($r['estado'] === 201 && (int) $r['json']['datos']['numero_seq'] === count($hechas) + 1,
    'el reemplazo toma el número SIGUIENTE, no el anulado', $r['json']['datos']['numero'] ?? 'HTTP ' . $r['estado']);
$hAnul = Prueba::http('GET', '/api/v1/remito/' . $idUlt . '?formato=html', null, $T)['cuerpo'];
$ok(str_contains($hAnul, 'ANULADO') && str_contains($hAnul, 'Cantidad mal cargada'),
    'el anulado se sigue pudiendo ver, marcado y con el motivo');

// ===========================================================================
$titulo('10. El listado de la oficina y los permisos');
$r = Prueba::http('GET', '/api/v1/trabajos?fecha=2026-09-21', null, $T);
$ok($r['estado'] === 200 && count($r['json']['datos']['trabajos'] ?? []) === 13, 'GET /trabajos lista las 13 paradas',
    'HTTP ' . $r['estado']);
$t0 = $r['json']['datos']['trabajos'][0] ?? [];
$ok(($t0['remito']['numero'] ?? '') === 'REM-A-000001' && ($t0['r28']['numero'] ?? '') !== '',
    'con su R28 y su remito');
$ok(($t0['permitidos'] ?? []) === Trabajo::permitidos('verificado'),
    'y los movimientos permitidos salen de la misma tabla que usa el servidor');

Db::q("INSERT INTO usuario (nombre, rol, activo, creado_utc) VALUES ('Otro chofer', 'chofer', 1, UTC_TIMESTAMP())");
$chofer = Sesion::crear(Db::insertarId(), 'chofer');
$r = Prueba::http('POST', '/api/v1/remito', ['parada_id' => $hechas[1]], $chofer['token']);
$ok($r['estado'] === 403, 'un chofer no emite remitos', 'HTTP ' . $r['estado']);
$r = Prueba::http('GET', '/api/v1/remito/' . $primero['id'] . '?formato=pdf', null, $chofer['token']);
$ok($r['estado'] === 403, 'ni los lee', 'HTTP ' . $r['estado']);
$r = Prueba::http('GET', '/api/v1/remito/' . $primero['id']);
$ok($r['estado'] === 401, 'y sin sesión, 401', 'HTTP ' . $r['estado']);
$r = Prueba::http('GET', '/api/v1/remito/999999', null, $T);
$ok($r['estado'] === 404, 'un remito que no existe da 404', 'HTTP ' . $r['estado']);

$ok(Prueba::errores500() === 0, 'cero respuestas 500 en toda la prueba', (string) Prueba::errores500());

Prueba::fin();
