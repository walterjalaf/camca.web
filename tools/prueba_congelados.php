<?php
declare(strict_types=1);

/**
 * Pruebas de oro de lo congelado (Fase 6, paso FC.2).
 *
 * La Fase 6 le suma importes a la certificación mensual y arma propuestas de
 * factura desde ella. Antes de tocar nada se fija cómo salen HOY una
 * certificación emitida con el formato 1 (HTML y PDF), una anulada, y el
 * contenido de una propuesta de factura aprobada. Las huellas de ORO se
 * tomaron con el código anterior a la Fase 6: si un cambio posterior mueve un
 * solo byte de lo ya emitido o aprobado, esta prueba lo dice. Lo emitido no
 * se reescribe: un documento nuevo lleva otro formato.
 *
 * Los datos son inventados y fijos (ids, fechas y montos), así el resultado
 * no depende del día en que corre. Si un cambio es a propósito, se regeneran
 * con ORO=generar y el commit explica por qué.
 *
 * Uso:
 *   CAMCA_PRIV=/ruta/a/camca_priv  php tools/prueba_congelados.php
 */

require __DIR__ . '/_prueba.php';

// Tomadas el 21/10/2026 con el código de 9034493 (antes de tocar la
// certificación y la facturación), y repetidas para confirmar que no
// dependen del momento en que se corre.
const ORO = [
    'cert_emitida_html' => '6184ff98eedbf33b2f919a6d31ba92c500d74d54cef64d7395eee6776e8e05a2',
    'cert_emitida_pdf'  => 'd0ae7347211bcab65c71bbaa2495e90c0ca3c3045e6fcb94f13f41db34d6ef16',
    'cert_anulada_html' => 'd94982b6eff2ef0cf994474d2446746d56c7d4d0db8e249bdac0accdda98870c',
    'cert_anulada_pdf'  => 'bae334ebde074b92daa3ee830b4a022005a89f401963f9624b062e824600b2b4',
    'propuesta'         => 'e25a7b5e78fec0bd41c51584e0c4c0452c65562e69f650ac958acc3627073881',
];

Prueba::preparar('camca_prueba_congelados');
$ok = [Prueba::class, 'ok'];
$titulo = [Prueba::class, 'titulo'];
$generar = getenv('ORO') === 'generar';
$S = Prueba::supervisor('coord@camca.test', 'supervisor')['token'];

$comparar = static function (string $clave, string $sha, string $texto) use ($ok, $generar): void {
    if ($generar) {
        echo "    '$clave' => '$sha',\n";
        return;
    }
    $ok(hash_equals(ORO[$clave], $sha), $texto, $sha === ORO[$clave] ? '' : 'huella ' . substr($sha, 0, 16) . '… (esperada ' . substr(ORO[$clave], 0, 16) . '…)');
};

// ---------------------------------------------------------------------------
// Datos fijos con nombres inventados.
// ---------------------------------------------------------------------------
Db::q("INSERT INTO cliente (id, nombre, razon_social, provisorio, activo, creado_utc)
       VALUES (9001, 'Cliente de Oro', 'Oro Inventado S.A.', 1, 1, '2026-08-01 12:00:00')");

$detalle = [
    ['parada_id' => 1, 'fecha' => '2026-08-05', 'sitio_id' => 901, 'punto' => 'Km 0', 'remito' => 'REM-A-000101',
     'disposicion' => 'M-0001', 'operador' => 'Chofer Inventado', 'realizado' => true, 'motivo' => null,
     'actividad' => 'limpieza', 'cantidad' => 3, 'litros' => null, 'detalle' => 'Baños N.º 01, 02, 03'],
    ['parada_id' => 1, 'fecha' => '2026-08-05', 'sitio_id' => 901, 'punto' => 'Km 0', 'remito' => 'REM-A-000101',
     'disposicion' => 'M-0001', 'operador' => 'Chofer Inventado', 'realizado' => true, 'motivo' => null,
     'actividad' => 'desagote', 'cantidad' => 1, 'litros' => 850, 'detalle' => null],
    ['parada_id' => 2, 'fecha' => '2026-08-12', 'sitio_id' => 901, 'punto' => 'Km 0', 'remito' => 'REM-A-000102',
     'disposicion' => null, 'operador' => 'Chofer Inventado', 'realizado' => true, 'motivo' => null,
     'actividad' => 'limpieza', 'cantidad' => 2, 'litros' => null, 'detalle' => 'Baños N.º 04, 05'],
    ['parada_id' => 3, 'fecha' => '2026-08-20', 'sitio_id' => 902, 'punto' => 'Predio Norte', 'remito' => null,
     'disposicion' => null, 'operador' => 'Chofer Inventado', 'realizado' => false, 'motivo' => 'Sin acceso al punto',
     'actividad' => 'limpieza', 'cantidad' => null, 'litros' => null, 'detalle' => null],
];
$datos = static fn(string $periodo, string $mes, string $hasta): array => [
    'formato'       => 1,
    'cliente'       => ['id' => 9001, 'nombre' => 'Cliente de Oro', 'cuit' => null],
    'periodo'       => $periodo,
    'mes'           => $mes,
    'desde'         => $periodo . '-01',
    'hasta'         => $hasta,
    'al'            => '2026-09-02',
    'puntos'        => [
        ['sitio_id' => 901, 'punto' => 'Km 0', 'limpiezas' => 2, 'banios' => 5, 'desagotes' => 1, 'litros' => 850, 'total' => 3],
        ['sitio_id' => 902, 'punto' => 'Predio Norte', 'limpiezas' => 0, 'banios' => 0, 'desagotes' => 0, 'litros' => 0, 'total' => 0],
    ],
    'totales'       => ['limpiezas' => 2, 'banios' => 5, 'desagotes' => 1, 'litros' => 850, 'total' => 3, 'no_realizados' => 1],
    'observaciones' => ['Km 0, el 12/08: la jornada no tiene descarga en planta registrada.'],
    'detalle'       => $detalle,
];
$emisor = Hash::canonical(['razon_social' => 'CAMCA S.A.S.', 'cuit' => '30-71792648-6', 'domicilio' => 'Calingasta, San Juan']);

$certificacion = static function (int $seq, array $d, string $estado) use ($emisor): int {
    $json = Hash::canonical($d);
    Db::q("INSERT INTO certificacion_mensual (numero, numero_seq, serie, estado, cliente_id, periodo, limpiezas, desagotes,
                                              datos_json, datos_sha, emisor_json, emitido_utc, anulado_utc, anulado_motivo,
                                              unico_activo, creado_utc)
           VALUES (:n, :s, 'A', :e, 9001, :p, 2, 1, :j, :sha, :em, '2026-09-02 14:30:00', :au, :am, :v, '2026-09-02 14:30:00')",
          [':n' => sprintf('CERT-A-%06d', $seq), ':s' => $seq, ':e' => $estado, ':p' => $d['periodo'], ':j' => $json,
           ':sha' => hash('sha256', $json), ':em' => $emisor,
           ':au' => $estado === 'anulada' ? '2026-09-03 10:00:00' : null,
           ':am' => $estado === 'anulada' ? 'Faltaba un remito de la semana del 12' : null,
           ':v' => $estado === 'emitida' ? 'CERT-9001-' . $d['periodo'] : null]);
    return Db::insertarId();
};
$emitida = $certificacion(901, $datos('2026-08', 'agosto de 2026', '2026-08-31'), 'emitida');
$anulada = $certificacion(902, $datos('2026-07', 'julio de 2026', '2026-07-31'), 'anulada');

// ===========================================================================
$titulo('1. Una certificación mensual emitida con el formato 1');
foreach (['emitida' => $emitida, 'anulada' => $anulada] as $estado => $id) {
    foreach (['html', 'pdf'] as $formato) {
        $r = Prueba::http('GET', "/api/v1/certificacion-mensual/$id?formato=$formato", null, $S);
        $ok($r['estado'] === 200, "la $estado se abre en $formato", 'HTTP ' . $r['estado']);
        $comparar("cert_{$estado}_{$formato}", hash('sha256', $r['cuerpo']),
            "la $estado sale igual byte a byte en $formato que con el código anterior a la Fase 6");
    }
}

// ===========================================================================
$titulo('2. Una propuesta de factura aprobada');
Db::q("INSERT INTO tarifa (id, cliente_id, servicio_codigo, precio_unitario_cent, vigente_desde, creado_utc)
       VALUES (9001, 9001, 'limpieza', 1500000, '2026-01-01', '2026-01-01 12:00:00')");
$clienteJson = Hash::canonical(['razon_social' => 'Oro Inventado S.A.', 'cuit' => '30-71234567-1', 'condicion_iva' => 'responsable_inscripto',
                                'domicilio_fiscal' => 'Calle Inventada 123, San Juan', 'email_facturacion' => 'facturas@oro.test']);
Db::q("INSERT INTO factura_propuesta (id, serie, numero_seq, numero, cliente_id, desde, hasta, estado, tipo_comprobante, cliente_json,
                                       iva_alicuota_pb, neto_cent, iva_cent, total_cent, omitidos_json, creado_utc, aprobada_utc)
       VALUES (9001, 'A', 901, 'PF-A-000901', 9001, '2026-08-01', '2026-08-31', 'aprobada', 'A', :c,
               2100, 4500000, 945000, 5445000, '[]', '2026-09-03 09:00:00', '2026-09-03 09:30:00')", [':c' => $clienteJson]);
foreach ([[1, 'Limpieza y mantenimiento de baño químico · Km 0 · REM-A-000101', '2026-08-05', 2, 3000000],
          [2, 'Limpieza y mantenimiento de baño químico · Km 0 · REM-A-000102', '2026-08-12', 1, 1500000]] as [$orden, $desc, $fecha, $cant, $neto]) {
    Db::q("INSERT INTO factura_linea (propuesta_id, orden, servicio_codigo, descripcion, fecha, cantidad, tarifa_id, unitario_cent, minimo_aplicado, neto_cent)
           VALUES (9001, :o, 'limpieza', :d, :f, :c, 9001, 1500000, 0, :n)",
          [':o' => $orden, ':d' => $desc, ':f' => $fecha, ':c' => $cant, ':n' => $neto]);
}
$huella = hash('sha256', Hash::canonical(Facturacion::contenido(9001)));
$comparar('propuesta', $huella, 'su contenido sale igual que con el código anterior a la Fase 6');
Db::q("UPDATE factura_propuesta SET contenido_sha = :h WHERE id = 9001", [':h' => $huella]);
$alterada = array_filter(Facturacion::verificar(), static fn($p) => $p['codigo'] === 'ALTERADA');
$ok($alterada === [], 'y el verificador de facturación no la marca alterada');

if ($generar) {
    echo PHP_EOL . 'ORO generado: copiar las líneas de arriba en la constante ORO.' . PHP_EOL;
    Prueba::apagar();
    exit(0);
}
$ok(Prueba::errores500() === 0, 'ningún error 500 en el servidor');
Prueba::fin();
