<?php
declare(strict_types=1);

/**
 * Verificación ejecutable del paso F3.2 (tarifario).
 *
 * Lo que el plan pide: el precio correcto en el borde de una vigencia.
 *
 * Los bordes son inclusivos: el último día de una tarifa todavía vale ella,
 * y al día siguiente vale la nueva. Y no puede haber un día con dos precios,
 * ni aunque dos personas carguen la misma tarifa en el mismo instante.
 *
 * Uso:
 *   CAMCA_PRIV=/ruta/a/camca_priv  php tools/prueba_tarifas.php
 */

require __DIR__ . '/_prueba.php';

Prueba::preparar('camca_prueba_f32');
$ok = [Prueba::class, 'ok'];
$titulo = [Prueba::class, 'titulo'];

$A = Prueba::supervisor('admin@camca.test', 'admin')['token'];
$S = Prueba::supervisor('coord@camca.test', 'supervisor')['token'];
$terusi = (int) Db::col("SELECT id FROM cliente WHERE nombre = 'Terusi Costanera'");
$rotar = (int) Db::col("SELECT id FROM cliente WHERE nombre = 'Rotar SAS'");
$post = static fn(array $d) => Prueba::http('POST', '/api/v1/tarifa', $d, $A);
$cot = static fn(?int $c, string $f, int $n, float $km = 0, float $h = 0) => Prueba::http('GET',
    '/api/v1/tarifa/cotizar?servicio=limpieza&fecha=' . $f . '&cantidad=' . $n . ($c ? '&cliente_id=' . $c : '') .
    ($km ? '&km=' . $km : '') . ($h ? '&horas=' . $h : ''), null, $S);

// ===========================================================================
$titulo('1. La lista general y una tarifa propia');
$r = $post(['servicio_codigo' => 'limpieza', 'precio_unitario_cent' => 1500000, 'minimo_cent' => 3000000,
            'adicional_km_cent' => 85000, 'adicional_hora_cent' => 1200000, 'vigente_desde' => '2026-01-01',
            'nota' => 'Lista general 2026']);
$ok($r['estado'] === 201, 'se carga la lista general', 'HTTP ' . $r['estado']);
$r = $post(['cliente_id' => $terusi, 'servicio_codigo' => 'limpieza', 'precio_unitario_cent' => 1250000,
            'vigente_desde' => '2026-01-01', 'vigente_hasta' => '2026-03-31', 'nota' => 'Contrato primer trimestre']);
$ok($r['estado'] === 201, 'y la de Terusi Costanera para el primer trimestre');
$primera = (int) ($r['json']['datos']['id'] ?? 0);

$r = Prueba::http('POST', '/api/v1/tarifa', ['servicio_codigo' => 'limpieza', 'precio_unitario_cent' => 1, 'vigente_desde' => '2027-01-01'], $S);
$ok($r['estado'] === 403, 'la coordinación del día no carga precios', 'HTTP ' . $r['estado']);

// ===========================================================================
$titulo('2. El borde de la vigencia');
$r = $post(['cliente_id' => $terusi, 'servicio_codigo' => 'limpieza', 'precio_unitario_cent' => 1400000,
            'vigente_desde' => '2026-03-31']);
$ok($r['estado'] === 409 && ($r['json']['error']['codigo'] ?? '') === 'TARIFA_SUPERPUESTA',
    'una tarifa que empieza el último día de la anterior se rechaza: ese día tendría dos precios',
    $r['json']['error']['mensaje'] ?? '');
$r = $post(['cliente_id' => $terusi, 'servicio_codigo' => 'limpieza', 'precio_unitario_cent' => 1400000,
            'vigente_desde' => '2026-04-01', 'nota' => 'Ajuste de abril']);
$ok($r['estado'] === 201, 'la que empieza el día siguiente, sí');

$d31 = $cot($terusi, '2026-03-31', 4)['json']['datos'] ?? [];
$d01 = $cot($terusi, '2026-04-01', 4)['json']['datos'] ?? [];
$ok(($d31['unitario_cent'] ?? 0) === 1250000 && ($d31['tarifa_id'] ?? 0) === $primera,
    'el 31 de marzo (último día, inclusivo) vale la del trimestre: $ 12.500,00', Tarifa::pesos($d31['unitario_cent'] ?? 0));
$ok(($d01['unitario_cent'] ?? 0) === 1400000, 'el 1 de abril vale la nueva: $ 14.000,00', Tarifa::pesos($d01['unitario_cent'] ?? 0));
$ok(($d31['subtotal_cent'] ?? 0) === 5000000 && ($d31['subtotal'] ?? '') === '$ 50.000,00',
    'y 4 baños el 31 son $ 50.000,00 exactos', $d31['subtotal'] ?? '');

$dic = $cot($terusi, '2025-12-31', 4);
$ok($dic['estado'] === 409 && ($dic['json']['error']['codigo'] ?? '') === 'SIN_TARIFA',
    'antes de toda vigencia no hay precio, y se dice en vez de cobrar cero', $dic['json']['error']['codigo'] ?? '');

// ===========================================================================
$titulo('3. Lista general, mínimo y adicionales');
$g = $cot($rotar, '2026-05-10', 1)['json']['datos'] ?? [];
$ok(($g['origen'] ?? '') === 'lista_general' && ($g['unitario_cent'] ?? 0) === 1500000,
    'un cliente sin tarifa propia paga la lista general', $g['origen'] ?? '');
$ok(($g['minimo_aplicado'] ?? false) === true && ($g['base_cent'] ?? 0) === 3000000,
    '1 baño a $ 15.000 queda por debajo del mínimo por visita: se cobra el mínimo, $ 30.000', Tarifa::pesos($g['base_cent'] ?? 0));
$g3 = $cot($rotar, '2026-05-10', 3, 12.5, 1.5)['json']['datos'] ?? [];
$ok(($g3['base_cent'] ?? 0) === 4500000 && ($g3['minimo_aplicado'] ?? true) === false, '3 baños superan el mínimo: $ 45.000');
$ok(($g3['km_cent'] ?? 0) === 1062500, '12,5 km a $ 850 son $ 10.625,00 exactos', Tarifa::pesos($g3['km_cent'] ?? 0));
$ok(($g3['horas_cent'] ?? 0) === 1800000, '1,5 horas de espera a $ 12.000 son $ 18.000,00', Tarifa::pesos($g3['horas_cent'] ?? 0));
$ok(($g3['subtotal_cent'] ?? 0) === 4500000 + 1062500 + 1800000, 'y el total es la suma exacta, en centavos', $g3['subtotal'] ?? '');
$red = Tarifa::cotizar($rotar, 'limpieza', '2026-05-10', 3, 0.3333);
$ok($red['km_cent'] === 28331, 'un km con decimales se redondea al centavo una sola vez (0,3333 × 85.000 = 28.330,5 → 28.331)', (string) $red['km_cent']);
$ok(Tarifa::cotizar($rotar, 'limpieza', '2026-05-10', 0)['subtotal_cent'] === 0, 'y cero baños no cobra el mínimo');

// ===========================================================================
$titulo('4. Una tarifa no se edita: se cierra y se carga otra');
$abierta = (int) Db::col("SELECT id FROM tarifa WHERE cliente_id = :c AND vigente_hasta IS NULL", [':c' => $terusi]);
$r = Prueba::http('POST', '/api/v1/tarifa/cerrar', ['id' => $abierta, 'hasta' => '2026-03-15'], $A);
$ok($r['estado'] === 422, 'no se cierra antes del día en que empezó', 'HTTP ' . $r['estado']);
$r = Prueba::http('POST', '/api/v1/tarifa/cerrar', ['id' => $abierta, 'hasta' => '2026-06-30'], $A);
$ok($r['estado'] === 200, 'se cierra al 30 de junio');
$r = Prueba::http('POST', '/api/v1/tarifa/cerrar', ['id' => $abierta, 'hasta' => '2026-12-31'], $A);
$ok($r['estado'] === 409 && ($r['json']['error']['codigo'] ?? '') === 'TARIFA_CERRADA', 'y cerrada no se reabre ni se mueve: eso sería editarla');
$ok(($cot($terusi, '2026-07-01', 1)['json']['datos']['origen'] ?? '') === 'lista_general',
    'desde el 1 de julio Terusi vuelve a la lista general, hasta que se le cargue otra');

// ===========================================================================
$titulo('5. Dos personas cargando la misma tarifa a la vez');
$api = str_replace('\\', '/', Prueba::$api);
file_put_contents(Prueba::$priv . '/tarifa_concurrente.php', <<<PHP
<?php
require '$api/lib/bootstrap.php';
try {
    Tarifa::crear(['cliente_id' => $rotar, 'servicio_codigo' => 'entrega', 'precio_unitario_cent' => 900000,
                   'vigente_desde' => '2026-08-01'], null);
    echo "creada\\n";
} catch (ErrorConflicto \$e) { echo \$e->codigo, "\\n"; }
PHP);
$procs = [];
for ($i = 0; $i < 8; $i++) {
    $p = proc_open(Prueba::php() . ' ' . escapeshellarg(Prueba::$priv . '/tarifa_concurrente.php'),
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tub, null, array_merge(getenv(), ['CAMCA_PRIV' => Prueba::$priv]));
    $procs[] = [$p, $tub];
}
$salidas = [];
foreach ($procs as [$p, $tub]) {
    $salidas[] = trim((string) stream_get_contents($tub[1]) . stream_get_contents($tub[2]));
    fclose($tub[1]); fclose($tub[2]); proc_close($p);
}
$creadas = count(array_filter($salidas, static fn($s) => $s === 'creada'));
$ok($creadas === 1, 'de 8 procesos simultáneos, uno solo la carga', implode(',', array_count_values($salidas) ? array_map(
    static fn($k, $n) => "{$k}×{$n}", array_keys(array_count_values($salidas)), array_count_values($salidas)) : []));
$ok((int) Db::col("SELECT COUNT(*) FROM tarifa WHERE cliente_id = :c AND servicio_codigo = 'entrega'", [':c' => $rotar]) === 1,
    'y en la base queda una sola');

// ===========================================================================
$titulo('6. Auditoría');
$ok((int) Db::col("SELECT COUNT(*) FROM auditoria WHERE entidad = 'tarifa'") >= 5 && Auditoria::verificarCadena()['problemas'] === [],
    'cada alta y cada cierre dejaron su eslabón, y la cadena verifica');
$ok(Prueba::errores500() === 0, 'cero respuestas 500 en toda la prueba', (string) Prueba::errores500());
Prueba::fin();
