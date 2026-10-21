<?php
declare(strict_types=1);

/**
 * Verificación ejecutable del paso FC.5 (Fase 6): contrato, moneda y modo de
 * cobro (supuestos S37 y S38).
 *
 * Con trabajo certificado de verdad en los tres meses anteriores al actual,
 * de un cliente inventado, se comprueba que:
 *   - el contrato lo carga administración: uno por día y por cliente, en
 *     pesos o en dólares, y se corrige con su eslabón;
 *   - el modo de cobro va por mes: un remito de un mes con abono o externo
 *     no entra a la propuesta por visita, ni a «por facturar», ni al tablero;
 *   - un mes con remitos en una propuesta por visita no cambia de modo;
 *   - abono exige «baño por baño», y mientras dure no se destilda;
 *   - no se fusionan clientes que se cobran distinto, ni uno con contrato;
 *   - varios procesos a la vez dejan una sola fila, y una propuesta armada
 *     al mismo tiempo que un cambio de modo nunca cobra un mes dos veces;
 *   - la facturación lo verifica sobre toda la base, también si alguien
 *     cruza un mes por SQL.
 *
 * Uso:
 *   npm run build
 *   CAMCA_PRIV=/ruta/a/camca_priv  php -d extension=sodium tools/prueba_modalidad_cobro.php
 */

require __DIR__ . '/_prueba.php';

if (!function_exists('sodium_crypto_sign_keypair')) {
    fwrite(STDERR, "Esta prueba necesita la extensión sodium. Probá:  php -d extension=sodium tools/prueba_modalidad_cobro.php\n");
    exit(1);
}

Prueba::preparar('camca_prueba_modalidad_cobro');
$ok = [Prueba::class, 'ok'];
$titulo = [Prueba::class, 'titulo'];
$cod = static fn(array $r): string => (string) ($r['json']['error']['codigo'] ?? ('HTTP ' . $r['estado']));
$propiedades = static function (string $cuando) use ($ok): void {
    $p = Facturacion::verificar();
    $ok($p === [], 'la facturación cierra ' . $cuando, implode(' | ', array_column($p, 'detalle')));
};
// Los meses se cuentan desde el actual en Argentina: la prueba vale el día que se corra.
$mes = static fn(int $k): string => gmdate('Y-m', strtotime(Cobro::mesActual() . "-01 00:00:00 UTC $k month"));
$finDe = static fn(string $m): string => gmdate('Y-m-t', strtotime($m . '-01 00:00:00 UTC'));
[$m3, $m2, $m1, $m0] = [$mes(-3), $mes(-2), $mes(-1), $mes(0)];

$cuit = static function (int $n): string {
    for ($k = $n; ; $k++) {
        $d = '30' . str_pad((string) $k, 8, '0', STR_PAD_LEFT);
        $s = 0;
        foreach ([5, 4, 3, 2, 7, 6, 5, 4, 3, 2] as $i => $w) $s += (int) $d[$i] * $w;
        $v = 11 - $s % 11;
        $v = $v === 11 ? 0 : $v;
        if ($v !== 10) return (string) Cliente::cuit($d . $v);
    }
};
$nuevo = static function (string $nombre, ?string $cuit): int {
    Db::q("INSERT INTO cliente (nombre, razon_social, cuit, cuit_activo, condicion_iva, domicilio_fiscal, provisorio, creado_utc)
           VALUES (:n, :r, :c, :c2, 'responsable_inscripto', 'San Juan', 0, UTC_TIMESTAMP())",
          [':n' => $nombre, ':r' => $nombre . ' S.A.', ':c' => $cuit, ':c2' => $cuit]);
    return Db::insertarId();
};

// ===========================================================================
$titulo('1. Trabajo certificado de verdad en los tres meses anteriores');
Prueba::clave(true);
Firma::reiniciar();
$M = $nuevo('Minera Inventada', $cuit(71240001));
$O = $nuevo('Obrador Inventado', null);
foreach ([[8101, $m3 . '-15'], [8102, $m2 . '-15'], [8103, $m1 . '-15']] as [$jid, $fecha]) {
    $paradas = Prueba::jornada($jid, $fecha, (int) gmdate('N', strtotime($fecha . ' 12:00:00 UTC')));
    Db::q('UPDATE sitio SET cliente_id = :c WHERE id IN (SELECT sitio_id FROM parada_ejecucion WHERE jornada_id = :j AND orden IN (1, 2, 3))',
          [':c' => $M, ':j' => $jid]);
    foreach (array_slice($paradas, 0, 3) as $p) {
        $firma = Prueba::evidencia($p, 'firma', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 300 120"><path d="M10,90Q80,10 150,70L290,40"/></svg>');
        Db::q("INSERT INTO conformidad (parada_id, jornada_id, evento_uuid, resultado, receptor_nombre, firma_uuid, vigente, ocurrido_utc, recibido_utc)
               VALUES (:p, :j, UUID(), 'conforme', 'Receptor', :f, 1, :o, UTC_TIMESTAMP())",
              [':p' => $p, ':j' => $jid, ':f' => $firma['uuid'], ':o' => $fecha . ' 15:00:00']);
        Trabajo::alinearConCampo($p);
        Trabajo::mover($p, 'verificado');
        Remito::emitir($p, null);
        Trabajo::mover($p, 'certificado');
    }
}
$certificados = (int) Db::col("SELECT COUNT(*) FROM remito r JOIN parada_ejecucion p ON p.id = r.parada_id
                                WHERE r.cliente_id = :c AND p.flujo = 'certificado'", [':c' => $M]);
$ok($certificados === 9, 'tres remitos certificados por mes, de un cliente inventado', (string) $certificados);
Tarifa::crear(['servicio_codigo' => 'limpieza', 'precio_unitario_cent' => 1500000, 'vigente_desde' => $mes(-4) . '-01', 'nota' => 'Lista general de prueba'], null);

Prueba::servidor();
$A = Prueba::supervisor('admin@camca.test', 'admin')['token'];
$S = Prueba::supervisor('coord@camca.test', 'supervisor')['token'];
$post = static fn(string $ruta, array $d, string $t) => Prueba::http('POST', '/api/v1' . $ruta, $d, $t);
$previa = static fn() => Prueba::http('GET', "/api/v1/facturacion/previa?cliente_id=$M&desde=$m3-01&hasta=" . $finDe($m1), null, $S);
$meses = static fn(array $lineas): array => array_values(array_unique(array_map(static fn($l) => substr((string) $l['fecha'], 0, 7), $lineas)));
$r = $previa();
$ok($meses($r['json']['datos']['lineas'] ?? []) === [$m3, $m2, $m1], 'por visita, la propuesta trae los tres meses (como hasta ahora)',
    json_encode($meses($r['json']['datos']['lineas'] ?? [])));
$propiedades('con la base sembrada');

// ===========================================================================
$titulo('2. El contrato: lo carga administración, uno por día');
$contrato = ['cliente_id' => $M, 'numero' => 'OC-INVENTADA-1', 'proyecto' => 'Proyecto de Prueba', 'descripcion' => 'Alquiler de sanitarios y desagote',
             'moneda' => 'USD', 'monto_cent' => 10000000, 'vigente_desde' => $m3 . '-01'];
$r = $post('/contrato', $contrato, $S);
$ok($r['estado'] === 403, 'la coordinación no carga contratos', 'HTTP ' . $r['estado']);
$r = $post('/contrato', $contrato, $A);
$k1 = $r['json']['datos'] ?? [];
$ok($r['estado'] === 201 && ($k1['moneda'] ?? null) === 'USD' && ($k1['monto_cent'] ?? null) === 10000000 && $k1['vigente_hasta'] === null,
    'administración lo carga, en dólares y con su monto', $cod($r));
$r = $post('/contrato', ['numero' => 'OC-INVENTADA-2', 'vigente_desde' => $m0 . '-01'] + $contrato, $A);
$ok($r['estado'] === 409 && $cod($r) === 'CONTRATO_SUPERPUESTO', 'otro que se pisa con ese se rechaza', $cod($r));
$r = $post('/contrato', ['id' => $k1['id'], 'vigente_hasta' => $finDe($m0)] + $contrato, $A);
$ok($r['estado'] === 200 && ($r['json']['datos']['vigente_hasta'] ?? null) === $finDe($m0), 'cerrado el primero a fin de este mes…', $cod($r));
$r = $post('/contrato', ['numero' => 'OC-INVENTADA-2', 'vigente_desde' => $mes(1) . '-01', 'moneda' => 'ARS', 'monto_cent' => null] + $contrato, $A);
$k2 = $r['json']['datos'] ?? [];
$ok($r['estado'] === 201 && ($k2['moneda'] ?? null) === 'ARS' && array_key_exists('monto_cent', $k2) && $k2['monto_cent'] === null,
    '…el segundo empieza el mes que viene, en pesos y sin monto', $cod($r));
$ok((Contrato::vigente($M, $m0 . '-10')['id'] ?? null) === $k1['id'] && (Contrato::vigente($M, $mes(1) . '-10')['id'] ?? null) === $k2['id']
    && Contrato::vigente($M, $mes(-4) . '-10') === null, 'el de cada día se busca por fecha, sin elegirlo');
foreach ([['moneda' => 'EUR'], ['vigente_desde' => $m2 . '-01', 'vigente_hasta' => $m3 . '-01'], ['monto_cent' => -1], ['numero' => ''],
          ['vigente_desde' => [$m0 . '-01']]] as $malo) {
    $r = $post('/contrato', $malo + ['cliente_id' => $M, 'numero' => 'OC-X', 'moneda' => 'ARS', 'vigente_desde' => $mes(6) . '-01'], $A);
    $ok($r['estado'] === 422, 'se rechaza ' . json_encode($malo, JSON_UNESCAPED_UNICODE), $cod($r));
}
$ok((int) Db::col("SELECT COUNT(*) FROM auditoria WHERE entidad = 'contrato' AND entidad_id = :k AND accion = 'corregido'", [':k' => $k1['id']]) === 1,
    'la corrección deja su eslabón de auditoría');
$ficha = static function (int $id, string $t): array {
    $g = Prueba::http('GET', '/api/v1/clientes', null, $t);
    return array_values(array_filter($g['json']['datos']['clientes'] ?? [], static fn($c) => $c['id'] === $id))[0] ?? [];
};
$c = $ficha($M, $S);
$ok(count($c['contratos'] ?? []) === 2 && ($c['cobro']['actual'] ?? null) === 'visita' && ($c['cobro']['historia'] ?? null) === [],
    'la coordinación ve los dos contratos en la ficha, y que se le cobra por visita');

// ===========================================================================
$titulo('3. El modo de cobro va por mes');
$cobro = static fn(string $desde, string $modo, string $t, string $motivo = 'Cambio de prueba') =>
    Prueba::http('POST', '/api/v1/cliente/cobro', ['cliente_id' => $M, 'desde' => $desde, 'modo' => $modo, 'motivo' => $motivo], $t);
$historia = static fn(): array => array_map(static fn($f) => $f['desde'] . ' ' . $f['modo'], Cobro::historia($M));
$r = $cobro($m1, 'abono', $S);
$ok($r['estado'] === 403, 'la coordinación no cambia el cobro', 'HTTP ' . $r['estado']);
foreach ([['desde' => '2026-13'], ['desde' => [$m0]], ['motivo' => ''], ['modo' => 'trueque']] as $malo) {
    $r = Prueba::http('POST', '/api/v1/cliente/cobro', $malo + ['cliente_id' => $M, 'desde' => $m0, 'modo' => 'externo', 'motivo' => 'De prueba'], $A);
    $ok($r['estado'] === 422, 'se rechaza ' . json_encode($malo, JSON_UNESCAPED_UNICODE), implode(' ', $r['json']['error']['campos'] ?? []) ?: $cod($r));
}
$r = $cobro($m1, 'abono', $A);
$ok($r['estado'] === 409 && $cod($r) === 'ABONO_SIN_UNIDAD', 'por abono sin «baño por baño», no', $cod($r));
$r = $post('/cliente', ['id' => $M, 'registro_por_unidad' => true], $S);
$ok($r['estado'] === 200, 'la coordinación lo pasa a baño por baño', $cod($r));
$r = $cobro($m1, 'abono', $A, 'Abono desde el corte');
$ok($r['estado'] === 200 && ($r['json']['datos']['cambio'] ?? null) === true && $historia() === ["$m1 abono"] && $r['json']['datos']['aviso'] === null,
    "por abono desde $m1: una fila, y sin aviso porque hay contrato ese mes", json_encode($r['json']['datos'] ?? $cod($r)));
$r = $cobro($m1, 'abono', $A);
$ok($r['estado'] === 200 && ($r['json']['datos']['cambio'] ?? null) === false && $historia() === ["$m1 abono"], 'cargarlo otra vez no cambia nada');
$r = $post('/cliente', ['id' => $M, 'registro_por_unidad' => false], $S);
$ok($r['estado'] === 409 && $cod($r) === 'ABONO_EXIGE_UNIDAD', 'mientras dure el abono, «baño por baño» no se destilda', $cod($r));
$r = $previa();
$ok($meses($r['json']['datos']['lineas'] ?? []) === [$m3, $m2], "la propuesta por visita ya no trae $m1, que se cobra por abono",
    json_encode($meses($r['json']['datos']['lineas'] ?? [])));

$r = $cobro($m3, 'externo', $A, 'Lo factura la app de certificación hasta el corte');
$ok($r['estado'] === 200 && $historia() === ["$m3 externo", "$m1 abono"], "externo desde $m3: vale hasta el próximo cambio, el de $m1", json_encode($historia()));
$ok(($previa()['json']['datos']['lineas'] ?? null) === [], 'ya no queda nada para facturar por visita');
$r = $post('/facturacion', ['cliente_id' => $M, 'desde' => $m3 . '-01', 'hasta' => $finDe($m1)], $A);
$ok($r['estado'] === 409 && $cod($r) === 'NADA_PARA_FACTURAR', 'y armar la propuesta lo dice', $cod($r));
$g = Prueba::http('GET', '/api/v1/facturacion', null, $S);
$ok(!in_array($M, array_column($g['json']['datos']['por_facturar'] ?? [], 'cliente_id'), true), '«por facturar» no lo lista');
$ind = Prueba::http('GET', "/api/v1/indicadores?desde=$m3-01&hasta=" . $finDe($m1), null, $S)['json']['datos']['facturacion'] ?? [];
$ok(($ind['por_facturar_otro_cobro'] ?? null) === 9 && ($ind['por_facturar_cent'] ?? null) === 0, 'y el tablero tampoco lo suma: lo cuenta aparte',
    json_encode(array_intersect_key($ind, ['por_facturar_cent' => 1, 'por_facturar_otro_cobro' => 1])));

$r = $cobro($m2, 'visita', $A, 'Este mes se factura por visita');
$ok($r['estado'] === 200 && $historia() === ["$m3 externo", "$m2 visita", "$m1 abono"], "por visita sólo $m2", json_encode($historia()));
$ok(str_contains((string) ($r['json']['datos']['aviso'] ?? ''), 'otra app'),
    'y avisa que ese mes se cobraba con otra app: si ya se facturó allá, acá se cobraría dos veces', (string) ($r['json']['datos']['aviso'] ?? ''));
$r = $post('/facturacion', ['cliente_id' => $M, 'desde' => $m3 . '-01', 'hasta' => $finDe($m1)], $A);
$prop = $r['json']['datos'] ?? [];
$ok($r['estado'] === 201 && $meses($prop['lineas'] ?? []) === [$m2], "la propuesta de los tres meses lleva sólo los remitos de $m2", $cod($r));
foreach (['externo', 'abono'] as $modo) {
    $r = $cobro($m2, $modo, $A);
    $ok($r['estado'] === 409 && $cod($r) === 'COBRO_RETROACTIVO', "$m2, con remitos en esa propuesta, no pasa a $modo", $cod($r));
}
$r = $cobro($m3, 'visita', $A);
$ok($r['estado'] === 200 && $historia() === ["$m1 abono"], "volver $m3 a por visita deja la historia canónica: sólo los cambios", json_encode($historia()));
$r = $cobro($m3, 'externo', $A);
$ok($r['estado'] === 409 && $cod($r) === 'COBRO_RETROACTIVO', "un cambio desde $m3 que alcanza a $m2 tampoco", $cod($r));
$r = $post('/facturacion/descartar', ['id' => $prop['id'], 'motivo' => 'Se cobra con la otra app'], $A);
$ok($r['estado'] === 200, 'descartada la propuesta…', $cod($r));
$r = $cobro($m3, 'externo', $A);
$ok($r['estado'] === 200 && $historia() === ["$m3 externo", "$m1 abono"], "…$m3 y $m2 pasan a externo", json_encode($historia()));
$r = $cobro($m0, 'abono', $A);
$ok(($r['json']['datos']['cambio'] ?? null) === false, 'pedir por abono un mes que ya va por abono no cambia nada');
$r = $cobro($mes(-4), 'abono', $A, 'Abono de un mes sin contrato');
$ok($r['estado'] === 200 && str_contains((string) ($r['json']['datos']['aviso'] ?? ''), 'contrato'),
    'por abono un mes sin contrato: se carga, y avisa que la certificación lo va a pedir', (string) ($r['json']['datos']['aviso'] ?? $cod($r)));
$r = $cobro($mes(-4), 'visita', $A, 'Vuelve como estaba');
$ok($r['estado'] === 200 && $r['json']['datos']['aviso'] === null && $historia() === ["$m3 externo", "$m1 abono"],
    'y deshecho, la historia vuelve a la de antes', json_encode($historia()));
$propiedades('después de cambiar el modo de ida y de vuelta');

// ===========================================================================
$titulo('4. Varios procesos a la vez');
$api = str_replace('\\', '/', Prueba::$api);
$carrera = static function (string $codigo, array $args) use ($api): array {
    file_put_contents(Prueba::$priv . '/carrera_cobro.php', "<?php\nrequire '$api/lib/bootstrap.php';\n\$que = \$argv[1] ?? '';\n$codigo\n");
    $procs = [];
    foreach ($args as $a) {
        $p = proc_open(Prueba::php() . ' ' . escapeshellarg(Prueba::$priv . '/carrera_cobro.php') . ' ' . escapeshellarg($a),
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tub, null, array_merge(getenv(), ['CAMCA_PRIV' => Prueba::$priv]));
        $procs[] = [$p, $tub];
    }
    $salidas = [];
    foreach ($procs as [$p, $tub]) {
        $salidas[] = trim((string) stream_get_contents($tub[1]) . stream_get_contents($tub[2]));
        fclose($tub[1]); fclose($tub[2]); proc_close($p);
    }
    return $salidas;
};
$cuenta = static fn(array $s): string => implode(', ', array_map(static fn($k, $n) => "{$k}×{$n}", array_keys(array_count_values($s)), array_count_values($s)));
$m2mas = $mes(2);
$s = $carrera("try { echo Cobro::fijar($M, '$m2mas', 'externo', 'Carrera', null)['cambio'] ? 'cambio' : 'igual'; } catch (ErrorApi \$e) { echo \$e->codigo; }",
              array_fill(0, 8, 'cobro'));
$ok(count(array_keys($s, 'cambio', true)) === 1 && count(array_keys($s, 'igual', true)) === 7
    && (int) Db::col('SELECT COUNT(*) FROM cliente_cobro WHERE cliente_id = :c AND desde = :d', [':c' => $M, ':d' => $m2mas]) === 1,
    'ocho procesos cargando lo mismo: una fila, un solo cambio, y los demás ven que ya estaba', $cuenta($s));

$cobro($m3, 'visita', $A, 'Vuelve a por visita para la carrera');
$hasta = $finDe($m2);
$s = $carrera("try {
    if (\$que === 'cobro') { echo Cobro::fijar($M, '$m3', 'externo', 'Carrera con la propuesta', null)['cambio'] ? 'cambio' : 'igual'; }
    else { Facturacion::crear($M, '$m3-01', '$hasta', null); echo 'propuesta'; }
} catch (ErrorApi \$e) { echo \$e->codigo; }", ['cobro', 'propuesta', 'cobro', 'propuesta', 'cobro', 'propuesta', 'cobro', 'propuesta']);
$viva = (int) Db::col("SELECT COUNT(*) FROM factura_propuesta WHERE cliente_id = :c AND estado = 'borrador'", [':c' => $M]);
$modo = Cobro::modoDelMes($M, $m3);
$ok(!array_diff($s, ['cambio', 'igual', 'propuesta', 'COBRO_RETROACTIVO', 'NADA_PARA_FACTURAR', 'YA_FACTURADO'])
    && (($viva === 1 && $modo === 'visita') || ($viva === 0 && $modo === 'externo')),
    'una propuesta y un cambio de modo a la vez: gana uno, y el mes nunca queda en los dos', $cuenta($s) . " · propuestas vivas $viva · $m3 $modo");
$propiedades('después de las carreras');

// ===========================================================================
$titulo('5. Fusiones');
$previaFusion = static fn(int $o, int $d) => Prueba::http('POST', '/api/v1/clientes/fusion', ['origen_id' => $o, 'destino_id' => $d], $A);
$fusionar = static fn(int $o, int $d, array $p) => Prueba::http('POST', '/api/v1/clientes/fusion',
    ['origen_id' => $o, 'destino_id' => $d, 'confirmacion' => $p['json']['datos']['confirmacion'] ?? str_repeat('0', 64), 'motivo' => 'Son el mismo cliente'], $A);
$p = $previaFusion($O, $M);
$ok(str_contains((string) ($p['json']['datos']['aviso_cobro'] ?? ''), 'no se les cobra igual'), 'la previsualización avisa que se les cobra distinto', $cod($p));
$r = $fusionar($O, $M, $p);
$ok($r['estado'] === 409 && $cod($r) === 'COBRO_DISTINTO', 'y la fusión se rechaza: lo de uno pasaría a cobrarse como el otro', $cod($r));
$p = $previaFusion($M, $O);
$r = $fusionar($M, $O, $p);
$ok($r['estado'] === 409 && $cod($r) === 'CONTRATO_EN_ORIGEN' && str_contains((string) ($p['json']['datos']['aviso_cobro'] ?? ''), 'contrato'),
    'un cliente con contrato no se fusiona en otro', $cod($r));
$P = $nuevo('Pañol Inventado', null);
$Q = $nuevo('Pañol Inventado Norte', null);
$p = $previaFusion($P, $Q);
$r = $fusionar($P, $Q, $p);
$ok(array_key_exists('aviso_cobro', $p['json']['datos'] ?? []) && $p['json']['datos']['aviso_cobro'] === null && $r['estado'] === 200,
    'dos clientes por visita y sin contrato se fusionan como siempre', $cod($r));
$r = Prueba::http('POST', '/api/v1/cliente/cobro', ['cliente_id' => $P, 'desde' => $m0, 'modo' => 'externo', 'motivo' => 'De prueba'], $A);
$ok($r['estado'] === 409 && $cod($r) === 'CLIENTE_FUSIONADO', 'el cobro de un cliente fusionado se carga en el que quedó', $cod($r));
$r = $post('/contrato', ['cliente_id' => $P, 'numero' => 'OC-P', 'moneda' => 'ARS', 'vigente_desde' => $m0 . '-01'], $A);
$ok($r['estado'] === 409 && $cod($r) === 'CLIENTE_FUSIONADO', 'y su contrato también', $cod($r));

// ===========================================================================
$titulo('6. Lo que se cruza por SQL, el verificador lo encuentra');
// La carrera pudo dejar la propuesta o el mes externo: se deja una propuesta viva de los dos meses.
$cobro($m3, 'visita', $A, 'Por visita para la última propuesta');
if ((int) Db::col("SELECT COUNT(*) FROM factura_propuesta WHERE cliente_id = :c AND estado = 'borrador'", [':c' => $M]) === 0) {
    $post('/facturacion', ['cliente_id' => $M, 'desde' => $m3 . '-01', 'hasta' => $finDe($m2)], $A);
}
$ok(count(Facturacion::verificar()) === 0, "una propuesta viva con $m3 y $m2, por visita");
$antes = Db::todas('SELECT cliente_id, desde, modo, motivo, creado_utc FROM cliente_cobro WHERE cliente_id = :c', [':c' => $M]);
Db::q("INSERT INTO cliente_cobro (cliente_id, desde, modo, motivo, creado_utc) VALUES (:c, :d, 'abono', 'Cruce por SQL', UTC_TIMESTAMP())
       ON DUPLICATE KEY UPDATE modo = 'abono'", [':c' => $M, ':d' => $m2]);
$cruces = array_filter(Facturacion::verificar(), static fn($x) => $x['codigo'] === 'COBRO_CRUZADO');
$ok(count($cruces) === 3, "si alguien pasa $m2 a abono por SQL, el verificador nombra sus tres remitos", implode(' | ', array_column($cruces, 'detalle')));
Db::q('DELETE FROM cliente_cobro WHERE cliente_id = :c', [':c' => $M]);
foreach ($antes as $f) {
    Db::q('INSERT INTO cliente_cobro (cliente_id, desde, modo, motivo, creado_utc) VALUES (:c, :d, :m, :mo, :t)',
          [':c' => $f['cliente_id'], ':d' => $f['desde'], ':m' => $f['modo'], ':mo' => $f['motivo'], ':t' => $f['creado_utc']]);
}
$propiedades('con la base como estaba');

// ===========================================================================
$titulo('7. Sin rastros raros');
$ok(Auditoria::verificarCadena()['problemas'] === [], 'la cadena de auditoría sigue íntegra');
$ok(Prueba::errores500() === 0, 'ningún error 500 en el servidor');
Prueba::fin();
