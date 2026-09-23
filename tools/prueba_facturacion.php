<?php
declare(strict_types=1);

/**
 * Verificación ejecutable del paso F3.3 (propuesta de facturación).
 *
 * Lo que el plan pide, como propiedades y no como ejemplos:
 *   - nada se factura dos veces,
 *   - la suma de las líneas es el total,
 *   - toda línea tiene un remito certificado.
 *
 * Se siembran tres días de ruta reales del dataset con trabajo certificado
 * de verdad (clave Ed25519, remito, conformidad firmada) y se arman,
 * descartan y vuelven a armar propuestas al azar, incluidas carreras entre
 * procesos. Después de CADA paso se corre Facturacion::verificar() sobre toda
 * la base.
 *
 * Uso:
 *   CAMCA_PRIV=/ruta/a/camca_priv  php -d extension=sodium tools/prueba_facturacion.php
 */

require __DIR__ . '/_prueba.php';

if (!function_exists('sodium_crypto_sign_keypair')) {
    fwrite(STDERR, "Esta prueba necesita la extensión sodium. Probá:  php -d extension=sodium tools/prueba_facturacion.php\n");
    exit(1);
}

Prueba::preparar('camca_prueba_f33');
$ok = [Prueba::class, 'ok'];
$titulo = [Prueba::class, 'titulo'];
$propiedades = static function (string $cuando) use ($ok): void {
    $p = Facturacion::verificar();
    $ok($p === [], 'las tres propiedades se sostienen ' . $cuando, implode(' | ', array_column($p, 'detalle')));
};

// Un CUIT válido a partir de 8 dígitos: el dígito verificador se calcula.
$cuit = static function (string $prefijo, int $n): string {
    for ($k = $n; ; $k++) {
        $d = $prefijo . str_pad((string) $k, 8, '0', STR_PAD_LEFT);
        $suma = 0;
        foreach ([5, 4, 3, 2, 7, 6, 5, 4, 3, 2] as $i => $w) $suma += (int) $d[$i] * $w;
        $v = 11 - $suma % 11;
        $v = $v === 11 ? 0 : $v;
        if ($v !== 10) return $d . $v;
    }
};

// ===========================================================================
$titulo('1. Tres días de trabajo certificado de verdad');
Prueba::clave(true);
Firma::reiniciar();
$A = Prueba::supervisor('admin@camca.test', 'admin');
$S = Prueba::supervisor('coord@camca.test', 'supervisor');

$dias = [['2026-09-14', 1, 7301], ['2026-09-15', 2, 7302], ['2026-09-16', 3, 7303]];
$certificadas = [];
$soloVerificadas = [];
$rechazadas = [];
// Rotar SAS se queda con tres sitios de cada día: hace falta un cliente con
// trabajo los tres días para probar períodos que se pisan.
$rotar = (int) Db::col("SELECT id FROM cliente WHERE nombre = 'Rotar SAS'");
$porDia = [];
foreach ($dias as [$fecha, $dia, $jid]) {
    $porDia[$jid] = [$fecha, Prueba::jornada($jid, $fecha, $dia)];
    Db::q('UPDATE sitio SET cliente_id = :c WHERE id IN (SELECT sitio_id FROM parada_ejecucion WHERE jornada_id = :j AND orden IN (3, 4, 5))',
          [':c' => $rotar, ':j' => $jid]);
}
foreach ($porDia as $jid => [$fecha, $paradas]) {
    foreach ($paradas as $k => $p) {
        $esUltima = $k === count($paradas) - 1;
        $rechaza = $k === 1;
        $firma = $rechaza ? null : Prueba::evidencia($p, 'firma',
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 300 120"><path d="M10,90Q80,10 150,70L290,40"/></svg>');
        Db::q("INSERT INTO conformidad (parada_id, jornada_id, evento_uuid, resultado, receptor_nombre, motivo_rechazo,
                                        firma_uuid, vigente, ocurrido_utc, recibido_utc)
               VALUES (:p, :j, UUID(), :r, 'Receptor', :m, :f, 1, :o, UTC_TIMESTAMP())",
              [':p' => $p, ':j' => $jid, ':r' => $rechaza ? 'rechazado' : 'conforme', ':m' => $rechaza ? 'Quedó sucio' : null,
               ':f' => $firma['uuid'] ?? null, ':o' => $fecha . ' 15:00:00']);
        Trabajo::alinearConCampo($p);
        Trabajo::mover($p, 'verificado');
        Remito::emitir($p, null);
        if ($rechaza) { $rechazadas[] = $p; continue; }
        if ($esUltima) { $soloVerificadas[] = $p; continue; }
        Trabajo::mover($p, 'certificado');
        $certificadas[] = $p;
    }
}
$ok(count($certificadas) >= 25, 'trabajo certificado sembrado', count($certificadas) . ' certificados · ' .
    count($soloVerificadas) . ' sólo verificados · ' . count($rechazadas) . ' rechazados por el cliente');

// Los clientes con más remitos certificados, para los papeles de la prueba.
$porCliente = Db::todas("SELECT r.cliente_id AS id, c.nombre, COUNT(*) AS n FROM remito r
                           JOIN parada_ejecucion p ON p.id = r.parada_id JOIN cliente c ON c.id = r.cliente_id
                          WHERE p.flujo = 'certificado' GROUP BY r.cliente_id ORDER BY n DESC, r.cliente_id");
$ok(count($porCliente) >= 5, 'hay al menos cinco clientes con trabajo certificado', (string) count($porCliente));
$otros = array_values(array_filter(array_map(static fn($x) => (int) $x['id'], $porCliente), static fn($id) => $id !== $rotar));
[$cA, $cC, $cD, $cE] = array_slice($otros, 0, 4);
$cB = $rotar;
$nombre = static fn(int $id) => (string) Db::col('SELECT nombre FROM cliente WHERE id = :i', [':i' => $id]);

$completar = static function (int $id, string $iva, int $n) use ($cuit): void {
    Db::q('UPDATE cliente SET razon_social = CONCAT(nombre, \' S.A.\'), cuit = :c, condicion_iva = :i,
                              domicilio_fiscal = \'San Juan\' WHERE id = :id',
          [':c' => Cliente::cuit($cuit('30', $n)), ':i' => $iva, ':id' => $id]);
};
$completar($cA, 'responsable_inscripto', 50000001);
$completar($cB, 'monotributo', 50000101);
$completar($cE, 'responsable_inscripto', 50000201);
// $cC queda sin datos fiscales; $cD se fusiona en $cE más abajo.

Tarifa::crear(['servicio_codigo' => 'limpieza', 'precio_unitario_cent' => 1500000, 'minimo_cent' => 3000000,
               'vigente_desde' => '2026-09-15', 'nota' => 'Lista general'], null);
Tarifa::crear(['cliente_id' => $cA, 'servicio_codigo' => 'limpieza', 'precio_unitario_cent' => 1234567,
               'vigente_desde' => '2026-09-01', 'nota' => 'Contrato'], null);
$propiedades('con la base sembrada y sin ninguna propuesta');

$get = static fn(string $ruta, ?string $t = null) => Prueba::http('GET', '/api/v1' . $ruta, null, $t ?? $S['token']);
$post = static fn(string $ruta, array $d, ?string $t = null) => Prueba::http('POST', '/api/v1' . $ruta, $d, $t ?? $A['token']);

// ===========================================================================
$titulo('2. La vista previa: sólo lo certificado, con su tarifa, y lo que queda afuera');
$pv = $get("/facturacion/previa?cliente_id={$cA}&desde=2026-09-01&hasta=2026-09-30")['json']['datos'] ?? [];
$esperadas = (int) Db::col("SELECT COUNT(*) FROM remito r JOIN parada_ejecucion p ON p.id = r.parada_id
                             WHERE r.cliente_id = :c AND p.flujo = 'certificado'", [':c' => $cA]);
$ok(count($pv['lineas'] ?? []) === $esperadas && $esperadas > 0,
    "«{$nombre($cA)}»: una línea por cada remito certificado, ni una más", count($pv['lineas'] ?? []) . ' de ' . $esperadas);
$nosCert = Db::col("SELECT COUNT(*) FROM remito r JOIN parada_ejecucion p ON p.id = r.parada_id
                     WHERE r.cliente_id = :c AND p.flujo <> 'certificado'", [':c' => $cA]);
$ok(!array_intersect(array_column($pv['lineas'] ?? [], 'remito'), array_column(Db::todas(
        "SELECT r.numero FROM remito r JOIN parada_ejecucion p ON p.id = r.parada_id WHERE p.flujo <> 'certificado'"), 'numero')),
    'ningún remito sólo verificado ni rechazado por el cliente entra', "$nosCert del cliente quedaron afuera");
$suma = array_sum(array_column($pv['lineas'] ?? [], 'neto_cent'));
$ok($suma === ($pv['neto_cent'] ?? -1) && ($pv['iva_cent'] ?? -1) === Facturacion::iva($suma, 2100)
    && ($pv['total_cent'] ?? -1) === $suma + $pv['iva_cent'],
    'Σ líneas = neto, IVA 21 % sobre el neto una sola vez, total = neto + IVA', Tarifa::pesos($pv['total_cent'] ?? 0));
$ok(($pv['tipo_comprobante'] ?? '') === 'A' && ($pv['lineas'][0]['unitario_cent'] ?? 0) === 1234567,
    'responsable inscripto → A, y con su tarifa propia, no la general');

$pvB = $get("/facturacion/previa?cliente_id={$cB}&desde=2026-09-14&hasta=2026-09-16")['json']['datos'] ?? [];
$del14 = array_filter($pvB['omitidos'] ?? [], static fn($o) => $o['fecha'] === '2026-09-14');
$ok($del14 !== [] && !array_filter($pvB['lineas'] ?? [], static fn($l) => $l['fecha'] === '2026-09-14'),
    "«{$nombre($cB)}»: lo del 14 queda afuera con su motivo (la lista general empieza el 15), no a precio cero",
    ($del14 ? array_values($del14)[0]['motivo'] : ''));
$ok(($pvB['tipo_comprobante'] ?? '') === 'B', 'monotributo → B');

// ===========================================================================
$titulo('3. Armarla: todo o nada, y lo que entra ya no vuelve a entrar');
$r = $post('/facturacion', ['cliente_id' => $cA, 'desde' => '2026-09-01', 'hasta' => '2026-09-30'], $S['token']);
$ok($r['estado'] === 403, 'la coordinación del día no arma propuestas', 'HTTP ' . $r['estado']);
$r = $post('/facturacion', ['cliente_id' => $cA, 'desde' => '2026-09-01', 'hasta' => '2026-09-30']);
$pA = $r['json']['datos'] ?? [];
$ok($r['estado'] === 201 && count($pA['lineas'] ?? []) === $esperadas, 'se arma, con las mismas líneas que la vista previa',
    'HTTP ' . $r['estado'] . ' · ' . count($pA['lineas'] ?? []) . ' líneas · ' . Tarifa::pesos($pA['total_cent'] ?? 0));
$ok(($pA['total_cent'] ?? 0) === ($pv['total_cent'] ?? -1), 'y el mismo total, al centavo');
$ok((int) Db::col("SELECT COUNT(*) FROM remito r JOIN parada_ejecucion p ON p.id = r.parada_id
                    WHERE r.cliente_id = :c AND p.flujo = 'facturable'", [':c' => $cA]) === $esperadas,
    'sus trabajos pasan a «facturable», con la transición en el historial');
$r = $post('/facturacion', ['cliente_id' => $cA, 'desde' => '2026-09-01', 'hasta' => '2026-09-30']);
$ok($r['estado'] === 409 && ($r['json']['error']['codigo'] ?? '') === 'NADA_PARA_FACTURAR',
    'armarla otra vez no encuentra nada: nada se factura dos veces', $r['json']['error']['codigo'] ?? '');
$propiedades('después de la primera propuesta');

$r = $post('/facturacion', ['cliente_id' => $cC, 'desde' => '2026-09-01', 'hasta' => '2026-09-30']);
$ok($r['estado'] === 409 && ($r['json']['error']['codigo'] ?? '') === 'CLIENTE_INCOMPLETO',
    "«{$nombre($cC)}» sin CUIT ni condición de IVA no se factura, y se dice qué falta", $r['json']['error']['mensaje'] ?? '');

// ===========================================================================
$titulo('4. Períodos que se pisan');
$r1 = $post('/facturacion', ['cliente_id' => $cB, 'desde' => '2026-09-14', 'hasta' => '2026-09-15']);
$r2 = $post('/facturacion', ['cliente_id' => $cB, 'desde' => '2026-09-15', 'hasta' => '2026-09-16']);
$l1 = array_merge(...array_column($r1['json']['datos']['lineas'] ?? [], 'remitos'));
$l2 = array_merge(...array_column($r2['json']['datos']['lineas'] ?? [], 'remitos'));
$ok($r1['estado'] === 201 && $r2['estado'] === 201 && array_intersect($l1, $l2) === [],
    'dos propuestas con el 15 en común no comparten ni un remito', count($l1) . ' + ' . count($l2) . ' remitos');
$ok(!array_filter($r2['json']['datos']['lineas'] ?? [], static fn($l) => $l['fecha'] === '2026-09-15'),
    'lo del 15 quedó en la primera: la segunda sólo tiene lo del 16');
$propiedades('con períodos superpuestos');

// ===========================================================================
$titulo('5. Descartar un borrador');
$idB1 = (int) ($r1['json']['datos']['id'] ?? 0);
$r = $post('/facturacion/descartar', ['id' => $idB1, 'motivo' => '']);
$ok($r['estado'] === 422, 'sin motivo no se descarta', 'HTTP ' . $r['estado']);
$r = $post('/facturacion/descartar', ['id' => $idB1, 'motivo' => 'Faltaba el ajuste de septiembre']);
$ok($r['estado'] === 200 && ($r['json']['datos']['estado'] ?? '') === 'descartada', 'con motivo, sí');
$ok((int) Db::col("SELECT COUNT(*) FROM trabajo_transicion WHERE desde = 'facturable' AND hacia = 'certificado'
                    AND motivo LIKE 'Propuesta de facturación descartada%'") === count($l1),
    'sus trabajos vuelven a «certificado», cada uno con el motivo en el historial');
$r = $post('/facturacion', ['cliente_id' => $cB, 'desde' => '2026-09-14', 'hasta' => '2026-09-16']);
$l3 = array_merge(...array_column($r['json']['datos']['lineas'] ?? [], 'remitos'));
$ok($r['estado'] === 201 && sort($l3) && $l3 == (static function () use ($l1) { $x = $l1; sort($x); return $x; })(),
    'y sus remitos vuelven a estar disponibles para la siguiente, exactamente esos', count($l3) . ' remitos');
$r = $post('/facturacion/descartar', ['id' => $idB1, 'motivo' => 'otra vez']);
$ok($r['estado'] === 409, 'una descartada no se descarta dos veces');
$propiedades('después de descartar y rearmar');

// ===========================================================================
$titulo('6. El cliente fusionado se factura en el que quedó');
$prev = Cliente::previsualizar($cD, $cE);
Cliente::fusionar($cD, $cE, $prev['confirmacion'], 'Es la misma empresa', null);
$deD = (int) Db::col("SELECT COUNT(*) FROM remito r JOIN parada_ejecucion p ON p.id = r.parada_id
                       WHERE r.cliente_id = :c AND p.flujo = 'certificado' AND r.fecha >= '2026-09-15'", [':c' => $cD]);
$r = $post('/facturacion', ['cliente_id' => $cE, 'desde' => '2026-09-15', 'hasta' => '2026-09-16']);
$nums = array_merge(...array_column($r['json']['datos']['lineas'] ?? [], 'remitos'));
$deDenE = (int) Db::col('SELECT COUNT(*) FROM remito WHERE cliente_id = :c AND numero IN (' .
    ($nums ? implode(',', array_map(static fn($n) => Db::pdo()->quote($n), $nums)) : "''") . ')', [':c' => $cD]);
$ok($r['estado'] === 201 && $deD > 0 && $deDenE === $deD,
    "los remitos de «{$nombre($cD)}», emitidos antes de la fusión, entran en la propuesta de «{$nombre($cE)}»", "$deDenE de $deD");
$r = $post('/facturacion', ['cliente_id' => $cD, 'desde' => '2026-09-01', 'hasta' => '2026-09-30']);
$ok($r['estado'] === 409 && ($r['json']['error']['codigo'] ?? '') === 'CLIENTE_FUSIONADO', 'y al fusionado ya no se le arma nada');
$propiedades('con una fusión de por medio');

// ===========================================================================
$titulo('7. Ocho procesos armando la misma propuesta a la vez');
$borradorE = (int) Db::col("SELECT id FROM factura_propuesta WHERE cliente_id = :c AND estado = 'borrador' ORDER BY id DESC LIMIT 1", [':c' => $cE]);
Facturacion::descartar($borradorE, 'Se vuelve a armar en la carrera', null);
$api = str_replace('\\', '/', Prueba::$api);
file_put_contents(Prueba::$priv . '/factura_concurrente.php', <<<PHP
<?php
require '$api/lib/bootstrap.php';
try {
    \$p = Facturacion::crear($cE, '2026-09-14', '2026-09-16', null);
    echo 'creada:', count(\$p['lineas']), "\\n";
} catch (ErrorConflicto \$e) { echo \$e->codigo, "\\n"; }
PHP);
$procs = [];
for ($i = 0; $i < 8; $i++) {
    $p = proc_open(Prueba::php() . ' ' . escapeshellarg(Prueba::$priv . '/factura_concurrente.php'),
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tub, null, array_merge(getenv(), ['CAMCA_PRIV' => Prueba::$priv]));
    $procs[] = [$p, $tub];
}
$salidas = [];
foreach ($procs as [$p, $tub]) {
    $salidas[] = trim((string) stream_get_contents($tub[1]) . stream_get_contents($tub[2]));
    fclose($tub[1]); fclose($tub[2]); proc_close($p);
}
$creadas = array_filter($salidas, static fn($s) => str_starts_with($s, 'creada:'));
$resto = array_diff($salidas, $creadas);
$ok(count($creadas) === 1 && !array_diff($resto, ['NADA_PARA_FACTURAR', 'YA_FACTURADO', 'TRANSICION_CARRERA']),
    'de 8 procesos, uno solo la arma; los demás reciben un conflicto con nombre, no un error',
    implode(', ', array_map(static fn($k, $n) => "{$k}×{$n}", array_keys(array_count_values($salidas)), array_count_values($salidas))));
$propiedades('después de la carrera');

// ===========================================================================
$titulo('8. Cuarenta pasos al azar');
mt_srand(33);
$clientes = [$cA, $cB, $cE];
$fechas = ['2026-09-14', '2026-09-15', '2026-09-16'];
$pasos = ['creadas' => 0, 'descartadas' => 0, 'conflictos' => 0];
$roto = [];
for ($i = 0; $i < 40; $i++) {
    try {
        if (mt_rand(0, 2) > 0) {
            $d = $fechas[mt_rand(0, 2)];
            $h = $fechas[mt_rand(array_search($d, $fechas, true), 2)];
            Facturacion::crear($clientes[mt_rand(0, 2)], $d, $h, null);
            $pasos['creadas']++;
        } else {
            $b = Db::col("SELECT id FROM factura_propuesta WHERE estado = 'borrador' ORDER BY RAND(" . mt_rand() . ') LIMIT 1');
            if ($b === null) continue;
            Facturacion::descartar((int) $b, 'Paso al azar ' . $i, null);
            $pasos['descartadas']++;
        }
    } catch (ErrorConflicto) {
        $pasos['conflictos']++;
    }
    $p = Facturacion::verificar();
    if ($p !== []) { $roto = [$i, $p]; break; }
}
$ok($roto === [], 'después de cada uno de los 40 pasos, nada dos veces, las sumas cierran y toda línea tiene remito certificado',
    json_encode($pasos) . ($roto ? ' · se rompió en el paso ' . $roto[0] . ': ' . $roto[1][0]['detalle'] : ''));

// Cierre de cuentas: todo remito certificado de un cliente facturable está en
// una propuesta viva o sigue esperando; ninguno se perdió en el camino.
$perdidos = Db::col("SELECT COUNT(*) FROM remito r JOIN parada_ejecucion p ON p.id = r.parada_id
                      WHERE p.flujo = 'facturable'
                        AND NOT EXISTS (SELECT 1 FROM factura_linea_remito f WHERE f.remito_vivo = r.id)");
$huerfanos = Db::col("SELECT COUNT(*) FROM factura_linea_remito f JOIN remito r ON r.id = f.remito_id
                        JOIN parada_ejecucion p ON p.id = r.parada_id
                       WHERE f.remito_vivo IS NOT NULL AND p.flujo <> 'facturable'");
$ok((int) $perdidos === 0 && (int) $huerfanos === 0,
    'ningún trabajo quedó «facturable» sin propuesta, ni propuesta con un trabajo que no esté «facturable»', "$perdidos · $huerfanos");

// ===========================================================================
$titulo('9. El verificador ve lo que se rompe a mano');
$linea = Db::una('SELECT l.id, l.propuesta_id, l.neto_cent FROM factura_linea l JOIN factura_propuesta p ON p.id = l.propuesta_id
                   WHERE p.estado = \'borrador\' LIMIT 1');
Db::q('UPDATE factura_linea SET neto_cent = neto_cent + 1 WHERE id = :l', [':l' => $linea['id']]);
$ok(in_array('SUMA', array_column(Facturacion::verificar(), 'codigo'), true), 'un centavo de más en una línea: la suma no cierra y lo dice');
Db::q('UPDATE factura_linea SET neto_cent = :n WHERE id = :l', [':n' => $linea['neto_cent'], ':l' => $linea['id']]);
Db::q('INSERT INTO factura_linea (propuesta_id, orden, servicio_codigo, descripcion, fecha, cantidad, tarifa_id, unitario_cent, neto_cent)
       SELECT :p, 999, servicio_codigo, \'fantasma\', fecha, 1, tarifa_id, 0, 0 FROM factura_linea WHERE id = :l', [':p' => $linea['propuesta_id'], ':l' => $linea['id']]);
$ok(in_array('SIN_REMITO', array_column(Facturacion::verificar(), 'codigo'), true), 'una línea sin remito: la señala');
Db::q('DELETE FROM factura_linea WHERE orden = 999');
try {
    Db::q('UPDATE factura_propuesta SET total_cent = total_cent + 1 WHERE id = :p', [':p' => $linea['propuesta_id']]);
    $ok(false, 'la base rechaza una cabecera cuyo total no es neto + IVA');
} catch (PDOException) {
    $ok(true, 'la base rechaza una cabecera cuyo total no es neto + IVA (CHECK)');
}
$propiedades('otra vez, con todo restaurado');

// ===========================================================================
$titulo('10. Lectura y auditoría');
$l = $get('/facturacion')['json']['datos'] ?? [];
$ok(count($l['propuestas'] ?? []) >= 5 && isset($l['por_facturar']), 'la lista trae las propuestas y lo que espera facturarse');
$una = $get('/facturacion/' . (int) ($pA['id'] ?? 0))['json']['datos'] ?? [];
$ok(($una['total_cent'] ?? 0) === ($pA['total_cent'] ?? -1) && ($una['lineas'][0]['remitos'][0] ?? '') !== '',
    'una propuesta se lee con cada línea apuntando a su remito', $una['lineas'][0]['remitos'][0] ?? '');
$ok(Db::col("SELECT COUNT(*) FROM auditoria WHERE entidad = 'factura_propuesta'") > 0 && Auditoria::verificarCadena()['problemas'] === [],
    'cada propuesta y cada descarte dejaron su eslabón, y la cadena verifica');
$ok(Prueba::errores500() === 0, 'cero respuestas 500 en toda la prueba', (string) Prueba::errores500());
Prueba::fin();
