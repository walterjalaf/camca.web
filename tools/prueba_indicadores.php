<?php
declare(strict_types=1);

/**
 * Verificación ejecutable del paso F3.9 (dashboards de trazabilidad).
 *
 * Lo que el plan pide: los números del tablero, cruzados contra consultas SQL
 * directas. Cada cifra que muestra la pestaña Indicadores se vuelve a calcular
 * acá con una consulta escrita aparte, sin pasar por Indicadores.php, y se
 * compara. Si alguien cambia cómo se cuenta algo en un lado y no en el otro,
 * esto lo ve.
 *
 * Uso:
 *   CAMCA_PRIV=/ruta/a/camca_priv  php -d extension=sodium tools/prueba_indicadores.php
 */

require __DIR__ . '/_prueba.php';

if (!function_exists('sodium_crypto_sign_keypair')) {
    fwrite(STDERR, "Esta prueba necesita la extensión sodium. Probá:  php -d extension=sodium tools/prueba_indicadores.php\n");
    exit(1);
}

Prueba::preparar('camca_prueba_f39');
$ok = [Prueba::class, 'ok'];
$titulo = [Prueba::class, 'titulo'];
$S = Prueba::supervisor('coord@camca.test', 'supervisor');
$ind = static fn(string $d, string $h) => Prueba::http('GET', "/api/v1/indicadores?desde=$d&hasta=$h", null, $S['token']);

// ===========================================================================
$titulo('1. Tres días con de todo, y uno afuera del período');
Prueba::clave(true);
Firma::reiniciar();
$dias = [['2026-09-14', 1, 7901], ['2026-09-15', 2, 7902], ['2026-09-16', 3, 7903], ['2026-09-10', 4, 7904]];
$paradas = [];
foreach ($dias as [$f, $d, $j]) $paradas[$j] = Prueba::jornada($j, $f, $d);
// El 15: dos no hechas (con motivo) y una sin resolver.
Db::q("UPDATE parada_ejecucion SET estado = 'no_ejecutada', cantidad_real = NULL, motivo = 'Portón cerrado' WHERE id IN (:a, :b)",
      [':a' => $paradas[7902][0], ':b' => $paradas[7902][1]]);
Db::q("UPDATE parada_ejecucion SET estado = 'planificada', cantidad_real = NULL, arribo_utc = NULL, cierre_utc = NULL WHERE id = :a",
      [':a' => $paradas[7902][2]]);
// Km: el 14 con odómetro, el 15 por posiciones, el 16 sin medir.
Db::q("UPDATE jornada SET km_odo = 212.4, km_fuente = 'odometro' WHERE id = 7901");
Db::q("UPDATE jornada SET km_hav = 188.9, km_fuente = 'haversine' WHERE id = 7902");
Db::q("UPDATE jornada SET km_odo = 999 WHERE id = 7904");
// Circuito: el 14, cinco certificadas; de ésas, las de un cliente facturadas.
foreach (array_slice($paradas[7901], 0, 5) as $p) {
    $firma = Prueba::evidencia($p, 'firma', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 300 120"><path d="M10,90L290,40"/></svg>');
    Db::q("INSERT INTO conformidad (parada_id, jornada_id, evento_uuid, resultado, receptor_nombre, firma_uuid, vigente, ocurrido_utc, recibido_utc)
           VALUES (:p, 7901, UUID(), 'conforme', 'R', :f, 1, '2026-09-14 15:00:00', UTC_TIMESTAMP())", [':p' => $p, ':f' => $firma['uuid']]);
    Trabajo::alinearConCampo($p);
    Trabajo::mover($p, 'verificado');
    Remito::emitir($p, null);
    Trabajo::mover($p, 'certificado');
}
// Dos más del 16, sólo verificadas.
foreach (array_slice($paradas[7903], 0, 2) as $p) { Trabajo::alinearConCampo($p); Trabajo::mover($p, 'verificado'); }
Tarifa::crear(['servicio_codigo' => 'limpieza', 'precio_unitario_cent' => 1000000, 'vigente_desde' => '2026-01-01'], null);
$cli = (int) Db::col('SELECT cliente_id FROM remito ORDER BY id LIMIT 1');
Db::q("UPDATE cliente SET razon_social = 'X S.A.', cuit = '30-71792648-6', condicion_iva = 'responsable_inscripto' WHERE id = :c", [':c' => $cli]);
$prop = Facturacion::crear($cli, '2026-09-14', '2026-09-14', null);
Facturacion::aprobar($prop['id'], null);
$ok(true, 'sembrado: 3 días en el período (con no hechas, sin resolver, km medidos y trabajo facturado) y el 10 afuera');

// ===========================================================================
$titulo('2. Cada número, contra su consulta');
$r = $ind('2026-09-14', '2026-09-16');
$d = $r['json']['datos'] ?? [];
$ok($r['estado'] === 200, 'el tablero responde', 'HTTP ' . $r['estado']);
$P = [':d' => '2026-09-14', ':h' => '2026-09-16'];
$sql = static fn(string $q, array $p = []) => Db::col($q, $p + $GLOBALS['P']);
$GLOBALS['P'] = $P;
$base = 'FROM parada_ejecucion pe JOIN jornada j ON j.id = pe.jornada_id WHERE j.fecha BETWEEN :d AND :h';
$checks = [
    'paradas planificadas'  => [$d['cumplimiento']['total']['planificadas'] ?? null, (int) $sql("SELECT COUNT(*) $base")],
    'hechas'                => [$d['cumplimiento']['total']['hechas'] ?? null, (int) $sql("SELECT COUNT(*) $base AND pe.estado = 'ejecutada'")],
    'no hechas'             => [$d['cumplimiento']['total']['no_hechas'] ?? null, (int) $sql("SELECT COUNT(*) $base AND pe.estado = 'no_ejecutada'")],
    'sin resolver'          => [$d['cumplimiento']['total']['sin_resolver'] ?? null, (int) $sql("SELECT COUNT(*) $base AND pe.estado = 'planificada'")],
    'baños atendidos'       => [$d['servicios']['banos'] ?? null, (int) $sql("SELECT COALESCE(SUM(pe.cantidad_real), 0) $base AND pe.estado = 'ejecutada'")],
    'remitos emitidos'      => [$d['servicios']['remitos'] ?? null, (int) $sql("SELECT COUNT(*) FROM remito WHERE estado = 'emitido' AND fecha BETWEEN :d AND :h")],
    'km estimados (×10)'    => [(int) round(10 * ($d['km']['total']['estimado'] ?? -1)), (int) round(10 * (float) $sql('SELECT SUM(r.km_estimado) FROM jornada j JOIN ruta_plantilla r ON r.id = j.ruta_id WHERE j.fecha BETWEEN :d AND :h'))],
    'km medidos (×10)'      => [(int) round(10 * ($d['km']['total']['medido'] ?? -1)), (int) round(10 * (float) $sql('SELECT SUM(COALESCE(km_odo, km_hav)) FROM jornada WHERE fecha BETWEEN :d AND :h'))],
    'jornadas medidas'      => [$d['km']['total']['con_medicion'] ?? null, (int) $sql('SELECT COUNT(*) FROM jornada WHERE fecha BETWEEN :d AND :h AND COALESCE(km_odo, km_hav) IS NOT NULL')],
    'visitas verificadas'   => [$d['facturacion']['etapas']['verificado'] ?? null, (int) $sql("SELECT COUNT(*) $base AND pe.estado = 'ejecutada' AND pe.flujo = 'verificado'")],
    'visitas certificadas'  => [$d['facturacion']['etapas']['certificado'] ?? null, (int) $sql("SELECT COUNT(*) $base AND pe.estado = 'ejecutada' AND pe.flujo = 'certificado'")],
    'visitas facturadas'    => [$d['facturacion']['etapas']['facturado'] ?? null, (int) $sql("SELECT COUNT(*) $base AND pe.estado = 'ejecutada' AND pe.flujo = 'facturado'")],
    'facturado (centavos)'  => [$d['facturacion']['facturado_cent'] ?? null, (int) $sql("SELECT COALESCE(SUM(l.neto_cent), 0) FROM factura_linea l JOIN factura_propuesta p ON p.id = l.propuesta_id WHERE p.estado = 'aprobada' AND l.fecha BETWEEN :d AND :h")],
    // Con tarifa plana sin mínimo, lo certificado sin propuesta vale cantidad × $ 10.000.
    'por facturar (centavos)' => [$d['facturacion']['por_facturar_cent'] ?? null, (int) $sql("SELECT COALESCE(SUM(CAST(JSON_EXTRACT(r.datos_json, '$.items[0].cantidad') AS UNSIGNED)), 0) * 1000000
                                                                                    FROM remito r JOIN parada_ejecucion pe ON pe.id = r.parada_id
                                                                                   WHERE pe.flujo = 'certificado' AND r.cliente_id IS NOT NULL AND r.fecha BETWEEN :d AND :h")],
    // Lo de sitios sin cliente no se puede facturar: se cuenta aparte, no se suma.
    'por facturar, sin cliente' => [$d['facturacion']['por_facturar_sin_cliente'] ?? null, (int) $sql("SELECT COUNT(*) FROM remito r JOIN parada_ejecucion pe ON pe.id = r.parada_id
                                                                                   WHERE pe.flujo = 'certificado' AND r.cliente_id IS NULL AND r.fecha BETWEEN :d AND :h")],
];
foreach ($checks as $que => [$tablero, $directo]) {
    $ok($tablero === $directo, "$que: el tablero dice lo mismo que la consulta directa", "$tablero = $directo");
}
$suma = array_sum($d['facturacion']['etapas'] ?? []);
$ok($suma === $checks['hechas'][1], 'las etapas del circuito suman exactamente las visitas hechas', "$suma");
$ok(($d['cumplimiento']['porcentaje'] ?? null) === round(100 * $checks['hechas'][1] / $checks['paradas planificadas'][1], 1),
    'y el % de cumplimiento es hechas / planificadas', (string) ($d['cumplimiento']['porcentaje'] ?? ''));

// Día por día.
$mal = [];
foreach ($d['cumplimiento']['por_dia'] ?? [] as $x) {
    $n = (int) Db::col('SELECT COUNT(*) FROM parada_ejecucion pe JOIN jornada j ON j.id = pe.jornada_id WHERE j.fecha = :f', [':f' => $x['fecha']]);
    $h = (int) Db::col("SELECT COUNT(*) FROM parada_ejecucion pe JOIN jornada j ON j.id = pe.jornada_id WHERE j.fecha = :f AND pe.estado = 'ejecutada'", [':f' => $x['fecha']]);
    if ($x['planificadas'] !== $n || $x['hechas'] !== $h) $mal[] = $x['fecha'];
}
$ok(count($d['cumplimiento']['por_dia'] ?? []) === 3 && $mal === [], 'cada día del gráfico coincide con su consulta, y el 10 no aparece', implode(',', $mal));

// Desvíos: los mismos que la pestaña Desvíos.
$dv = Prueba::http('GET', '/api/v1/desvios?desde=2026-09-14&hasta=2026-09-16', null, $S['token'])['json']['datos'] ?? [];
$ok(($d['desvios']['total'] ?? -1) === ($dv['resumen']['total'] ?? -2) && ($d['desvios']['total'] ?? 0) > 0,
    'los desvíos son los mismos que muestra la pestaña Desvíos', ($d['desvios']['total'] ?? '?') . ' = ' . ($dv['resumen']['total'] ?? '?'));
$omit = array_values(array_filter($d['desvios']['por_tipo'] ?? [], static fn($x) => $x['tipo'] === 'omitida'))[0]['n'] ?? -1;
// «Omitida» es la no hecha Y la que quedó sin resolver en una jornada cerrada.
$ok($omit === $checks['no hechas'][1] + $checks['sin resolver'][1], 'y cada parada no hecha o sin resolver en un día cerrado es un desvío «omitida»', "$omit");

// ===========================================================================
$titulo('3. El período se valida');
$ok($ind('2026-09-16', '2026-09-14')['estado'] === 422, 'al revés, no');
$ok($ind('2026-01-01', '2026-06-30')['estado'] === 422, 'más de 92 días, no');
// Revisión de la Fase 3: se armaba la lista de días ANTES de mirar el tope, y
// del año 1 al 9999 son 3,6 millones de fechas: sin memoria, un 500.
$t0 = microtime(true);
$r = $ind('0001-01-01', '9999-12-31');
$ok($r['estado'] === 422 && microtime(true) - $t0 < 3, 'del año 1 al 9999 se rechaza en el acto, sin quedarse sin memoria',
    'HTTP ' . $r['estado'] . ' en ' . round((microtime(true) - $t0) * 1000) . ' ms');
$vacio = $ind('2025-01-01', '2025-01-31')['json']['datos'] ?? [];
$ok(array_key_exists('porcentaje', $vacio['cumplimiento'] ?? []) && $vacio['cumplimiento']['porcentaje'] === null && ($vacio['cumplimiento']['total']['planificadas'] ?? -1) === 0,
    'un mes sin jornadas da cero, y el porcentaje queda vacío en vez de inventar un 0 % o un 100 %');
$ok(Prueba::errores500() === 0, 'cero respuestas 500 en toda la prueba', (string) Prueba::errores500());
Prueba::fin();
