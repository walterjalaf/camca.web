<?php
declare(strict_types=1);

/**
 * Verificación ejecutable del paso F3.5 (exportación contable).
 *
 * Lo que el plan pide: el export, reimportado, cuadra al centavo. Se baja el
 * CSV por HTTP como lo bajaría la oficina, se vuelve a leer como lo leería un
 * sistema contable (sin float, con la coma decimal) y se compara fila por
 * fila y en total contra la base. Además: nada que no esté aprobado sale, y
 * una razón social con una fórmula no se ejecuta al abrir la planilla.
 *
 * Uso:
 *   CAMCA_PRIV=/ruta/a/camca_priv  php -d extension=sodium tools/prueba_exportacion.php
 */

require __DIR__ . '/_prueba.php';

if (!function_exists('sodium_crypto_sign_keypair')) {
    fwrite(STDERR, "Esta prueba necesita la extensión sodium. Probá:  php -d extension=sodium tools/prueba_exportacion.php\n");
    exit(1);
}

Prueba::preparar('camca_prueba_f35');
$ok = [Prueba::class, 'ok'];
$titulo = [Prueba::class, 'titulo'];

// ===========================================================================
$titulo('1. Dos clientes con propuestas aprobadas, notas y un borrador');
Prueba::clave(true);
Firma::reiniciar();
$A = Prueba::supervisor('admin@camca.test', 'admin');
$S = Prueba::supervisor('coord@camca.test', 'supervisor');
$c1 = (int) Db::col("SELECT id FROM cliente WHERE nombre = 'Rotar SAS'");
$c2 = (int) Db::col("SELECT id FROM cliente WHERE nombre = 'Terusi'");
// La razón social del segundo trae una fórmula, un punto y coma y comillas:
// las tres cosas que rompen una planilla mal armada.
$trampa = '=HIPERVINCULO("http://x.test";"clic") S.A.; "la de siempre"';
Db::q("UPDATE cliente SET razon_social = 'Rotar S.A.S.', cuit = '30-71792648-6', condicion_iva = 'responsable_inscripto' WHERE id = :c", [':c' => $c1]);
Db::q("UPDATE cliente SET razon_social = :r, cuit = '20-12345678-6', condicion_iva = 'monotributo' WHERE id = :c", [':r' => $trampa, ':c' => $c2]);

foreach ([['2026-09-14', 1, 7501], ['2026-09-15', 2, 7502]] as [$fecha, $dia, $jid]) {
    $paradas = Prueba::jornada($jid, $fecha, $dia);
    // Las paradas 1 a 4 de Rotar, las 5 a 8 de Terusi.
    Db::q('UPDATE sitio SET cliente_id = :c WHERE id IN (SELECT sitio_id FROM parada_ejecucion WHERE jornada_id = :j AND orden BETWEEN 1 AND 4)',
          [':c' => $c1, ':j' => $jid]);
    Db::q('UPDATE sitio SET cliente_id = :c WHERE id IN (SELECT sitio_id FROM parada_ejecucion WHERE jornada_id = :j AND orden BETWEEN 5 AND 8)',
          [':c' => $c2, ':j' => $jid]);
    foreach (array_slice($paradas, 0, 8) as $p) {
        $firma = Prueba::evidencia($p, 'firma', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 300 120"><path d="M10,90L290,40"/></svg>');
        Db::q("INSERT INTO conformidad (parada_id, jornada_id, evento_uuid, resultado, receptor_nombre, firma_uuid, vigente, ocurrido_utc, recibido_utc)
               VALUES (:p, :j, UUID(), 'conforme', 'Receptor', :f, 1, :o, UTC_TIMESTAMP())",
              [':p' => $p, ':j' => $jid, ':f' => $firma['uuid'], ':o' => $fecha . ' 15:00:00']);
        Trabajo::alinearConCampo($p);
        Trabajo::mover($p, 'verificado');
        Remito::emitir($p, null);
        Trabajo::mover($p, 'certificado');
    }
}
Tarifa::crear(['servicio_codigo' => 'limpieza', 'precio_unitario_cent' => 1234567, 'minimo_cent' => 3000001, 'vigente_desde' => '2026-01-01'], null);

$p1 = Facturacion::crear($c1, '2026-09-14', '2026-09-14', null);
$p1 = Facturacion::aprobar($p1['id'], null);
$p2 = Facturacion::crear($c2, '2026-09-14', '2026-09-15', null);
$p2 = Facturacion::aprobar($p2['id'], null);
Facturacion::ajustar($p1['id'], 'credito', 'Visita mal cargada', [['descripcion' => 'Devolución; parcial', 'neto_cent' => 333333]], null);
// El motivo trae una coma antes de la fórmula: en una planilla configurada
// en inglés, sin comillas, eso es una celda nueva que empieza con «=».
Facturacion::ajustar($p2['id'], 'debito', 'Espera, =HIPERVINCULO("http://x.test")', [['descripcion' => '=1+1', 'neto_cent' => 100001], ['descripcion' => 'Otra', 'neto_cent' => 7]], null);
$borr = Facturacion::crear($c1, '2026-09-15', '2026-09-15', null);
$ok($p1['numero'] === 'PF-A-000001' && $p2['numero'] === 'PF-A-000002' && $borr['estado'] === 'borrador',
    'dos aprobadas, una NC, una ND de dos líneas y un borrador', $p1['numero'] . ' · ' . $p2['numero']);

// ===========================================================================
$titulo('2. Bajar la planilla de comprobantes');
$hoy = gmdate('Y-m-d', time() - 3 * 3600);
$url = static fn(string $tipo, string $d, string $h) => "/api/v1/facturacion/exportar?tipo=$tipo&desde=$d&hasta=$h";
$r = Prueba::http('GET', $url('comprobantes', $hoy, $hoy), null, $S['token']);
$ok($r['estado'] === 403, 'la coordinación del día no baja la planilla contable', 'HTTP ' . $r['estado']);
$r = Prueba::http('GET', $url('comprobantes', $hoy, $hoy), null, $A['token']);
$csv = $r['cuerpo'];
$ok($r['estado'] === 200 && str_starts_with($csv, "\xEF\xBB\xBF") && str_contains($csv, "\r\n"),
    'sale en UTF-8 con BOM y fin de línea CRLF: Excel en castellano la abre sin romper los acentos', strlen($csv) . ' bytes');

// «Reimportar»: leerlo como un sistema contable, sin saber nada de la base.
$leer = static function (string $csv): array {
    $filas = [];
    foreach (explode("\r\n", substr($csv, 3)) as $l) if ($l !== '') $filas[] = str_getcsv($l, ';', '"', '');
    $cab = array_shift($filas);
    $control = array_pop($filas);
    return [$cab, array_map(static fn($f) => array_combine($cab, $f), $filas), array_combine($cab, $control)];
};
[$cab, $filas, $control] = $leer($csv);
$ok($cab === Exportacion::COMPROBANTES, 'con las columnas documentadas', implode(';', $cab));
$tipos = array_count_values(array_column($filas, 'tipo'));
$ok(count($filas) === 4 && ($tipos['PF'] ?? 0) === 2 && ($tipos['NC'] ?? 0) === 1 && ($tipos['ND'] ?? 0) === 1,
    'dos PF, una NC y una ND: el borrador no sale', json_encode($tipos));

// ===========================================================================
$titulo('3. Cuadra al centavo');
$mal = [];
foreach ($filas as $f) {
    $db = $f['tipo'] === 'PF'
        ? Db::una('SELECT neto_cent, iva_cent, total_cent FROM factura_propuesta WHERE numero = :n', [':n' => $f['numero']])
        : Db::una('SELECT neto_cent, iva_cent, total_cent FROM factura_ajuste WHERE numero = :n', [':n' => $f['numero']]);
    foreach (['neto', 'iva', 'total'] as $k) {
        if (Exportacion::leerImporte($f[$k]) !== (int) $db[$k . '_cent']) $mal[] = "{$f['numero']} $k: {$f[$k]} ≠ {$db[$k . '_cent']}";
    }
    if (Exportacion::leerImporte($f['neto']) + Exportacion::leerImporte($f['iva']) !== Exportacion::leerImporte($f['total'])) {
        $mal[] = "{$f['numero']}: neto + IVA ≠ total";
    }
}
$ok($mal === [], 'cada importe releído es exactamente el de la base, y en cada fila neto + IVA = total', implode(' | ', $mal));
$esperado = Facturacion::saldo($p1['id']) + Facturacion::saldo($p2['id']);
$ok($control['tipo'] === 'TOTAL 4' && Exportacion::leerImporte($control['total']) === $esperado,
    'la fila de control da el total del período con las NC restando: lo que queda por cobrar, al centavo',
    $control['total'] . ' = ' . Exportacion::importe($esperado));
$suma = 0;
foreach ($filas as $f) $suma += ($f['tipo'] === 'NC' ? -1 : 1) * Exportacion::leerImporte($f['total']);
$ok($suma === Exportacion::leerImporte($control['total']), 'y sumar las filas releídas da la misma fila de control');
$ok(!preg_match('/\d\.\d{3}/', implode(';', array_column($filas, 'neto'))) && Exportacion::leerImporte('12.345,67') === null,
    'sin punto de miles: «12345,67» no se puede leer de dos maneras');

// ===========================================================================
$titulo('4. Una celda no es una fórmula');
$f2 = array_values(array_filter($filas, static fn($f) => $f['numero'] === 'PF-A-000002'))[0] ?? [];
$ok(($f2['razon_social'] ?? '') === "'" . $trampa, 'la razón social con «=» sale con apóstrofo adelante y entera, con su «;» y sus comillas',
    $f2['razon_social'] ?? '');
$ok(!preg_match('/(^|;)[=+@]/m', substr($csv, 3)), 'en todo el archivo ninguna celda empieza con = + o @');
$ok(($f2['cuit'] ?? '') === '20-12345678-6', 'el CUIT, que empieza con un dígito, no se toca');
$celdasComa = [];
foreach (explode("\r\n", substr($csv, 3)) as $l) {
    if ($l === '') continue;
    foreach (str_getcsv($l, ',', '"', '') as $celda) if (preg_match('/^\s*[=+@]/', (string) $celda)) $celdasComa[] = $celda;
}
$ok($celdasComa === [], 'y abierto con coma como separador (una planilla en inglés) tampoco aparece ninguna fórmula',
    implode(' | ', $celdasComa));

// ===========================================================================
$titulo('5. Las líneas');
$r = Prueba::http('GET', $url('lineas', $hoy, $hoy), null, $A['token']);
[$cabL, $lineas, $controlL] = $leer($r['cuerpo']);
$porNumero = [];
foreach ($lineas as $l) $porNumero[$l['numero']] = ($porNumero[$l['numero']] ?? 0) + Exportacion::leerImporte($l['neto']);
$mal = [];
foreach ($filas as $f) if (($porNumero[$f['numero']] ?? -1) !== Exportacion::leerImporte($f['neto'])) $mal[] = $f['numero'];
$ok($r['estado'] === 200 && $mal === [], 'las líneas de cada comprobante suman su neto', count($lineas) . ' líneas · ' . implode(',', $mal));
$ok(!array_filter($lineas, static fn($l) => str_starts_with($l['numero'], 'PF-') && !preg_match('/^REM-A-\d{6}( REM-A-\d{6})*$/', $l['remitos'])),
    'toda línea de una PF dice de qué remito sale');
$ok(in_array("'=1+1", array_column($lineas, 'detalle'), true), 'y un detalle de ND que empieza con «=» también sale escapado');
$ok(Exportacion::leerImporte($controlL['neto']) === Exportacion::leerImporte($control['neto']),
    'la fila de control de las líneas da el mismo neto que la de comprobantes: las NC restan en las dos',
    $controlL['neto'] . ' = ' . $control['neto']);

// ===========================================================================
$titulo('6. El período filtra, y queda constancia');
$ayer = gmdate('Y-m-d', time() - 27 * 3600);
[, $vacias, $controlV] = $leer(Prueba::http('GET', $url('comprobantes', $ayer, $ayer), null, $A['token'])['cuerpo']);
$ok($vacias === [] && $controlV['tipo'] === 'TOTAL 0', 'ayer no se aprobó nada: la planilla sale vacía, con su control en cero');
$r = Prueba::http('GET', $url('comprobantes', $hoy, $ayer), null, $A['token']);
$ok($r['estado'] === 422, 'un período al revés se rechaza');
$ok((int) Db::col("SELECT COUNT(*) FROM auditoria WHERE entidad = 'exportacion'") === 3,
    'cada planilla bajada quedó en la auditoría, con la huella del archivo');
$ok(Auditoria::verificarCadena()['problemas'] === [] && Facturacion::verificar() === [], 'y todo sigue verificando');
$ok(Prueba::errores500() === 0, 'cero respuestas 500 en toda la prueba', (string) Prueba::errores500());
Prueba::fin();
