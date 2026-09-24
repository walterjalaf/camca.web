<?php
declare(strict_types=1);

/**
 * Verificación ejecutable del paso F3.4 (aprobación, cierre y ajustes).
 *
 * Lo que el plan pide: intentar editar una propuesta aprobada se rechaza y
 * queda auditado. Y además: lo aprobado tiene número sin huecos y huella, lo
 * que se altera por la base se detecta, y las correcciones van por notas de
 * crédito y débito que no pueden dejar el saldo negativo, ni siquiera con
 * varias emitiéndose a la vez.
 *
 * Uso:
 *   CAMCA_PRIV=/ruta/a/camca_priv  php -d extension=sodium tools/prueba_aprobacion.php
 */

require __DIR__ . '/_prueba.php';

if (!function_exists('sodium_crypto_sign_keypair')) {
    fwrite(STDERR, "Esta prueba necesita la extensión sodium. Probá:  php -d extension=sodium tools/prueba_aprobacion.php\n");
    exit(1);
}

Prueba::preparar('camca_prueba_f34');
$ok = [Prueba::class, 'ok'];
$titulo = [Prueba::class, 'titulo'];
$propiedades = static function (string $cuando) use ($ok): void {
    $p = Facturacion::verificar();
    $ok($p === [], 'el verificador no encuentra nada ' . $cuando, implode(' | ', array_column($p, 'detalle')));
};

// ===========================================================================
$titulo('1. Dos días certificados de un cliente con sus datos fiscales');
Prueba::clave(true);
Firma::reiniciar();
$A = Prueba::supervisor('admin@camca.test', 'admin');
$S = Prueba::supervisor('coord@camca.test', 'supervisor');
$rotar = (int) Db::col("SELECT id FROM cliente WHERE nombre = 'Rotar SAS'");
Db::q("UPDATE cliente SET razon_social = 'Rotar S.A.S.', cuit = '30-71792648-6', condicion_iva = 'responsable_inscripto',
                          domicilio_fiscal = 'San Juan' WHERE id = :c", [':c' => $rotar]);
foreach ([['2026-09-14', 1, 7401], ['2026-09-15', 2, 7402]] as [$fecha, $dia, $jid]) {
    $paradas = Prueba::jornada($jid, $fecha, $dia);
    Db::q('UPDATE sitio SET cliente_id = :c WHERE id IN (SELECT sitio_id FROM parada_ejecucion WHERE jornada_id = :j AND orden <= 5)',
          [':c' => $rotar, ':j' => $jid]);
    foreach (array_slice($paradas, 0, 5) as $p) {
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
Tarifa::crear(['servicio_codigo' => 'limpieza', 'precio_unitario_cent' => 1500000, 'minimo_cent' => 3000000,
               'vigente_desde' => '2026-01-01'], null);
$post = static fn(string $ruta, array $d, ?string $t = null) => Prueba::http('POST', '/api/v1' . $ruta, $d, $t ?? $A['token']);
$r = $post('/facturacion', ['cliente_id' => $rotar, 'desde' => '2026-09-14', 'hasta' => '2026-09-15']);
$prop = $r['json']['datos'] ?? [];
$id = (int) ($prop['id'] ?? 0);
$ok($r['estado'] === 201 && count($prop['lineas'] ?? []) === 10, 'un borrador con las diez visitas', count($prop['lineas'] ?? []) . ' líneas · ' . Tarifa::pesos($prop['total_cent'] ?? 0));

// ===========================================================================
$titulo('2. Mientras es borrador, se corrige directamente');
$r = $post('/facturacion/quitar', ['id' => $id, 'orden' => 3, 'motivo' => '']);
$ok($r['estado'] === 422, 'quitar una línea sin motivo, no');
$quitada = $prop['lineas'][2] ?? [];
$r = $post('/facturacion/quitar', ['id' => $id, 'orden' => 3, 'motivo' => 'Se factura aparte con la orden de compra 118']);
$b = $r['json']['datos'] ?? [];
$ok($r['estado'] === 200 && count($b['lineas'] ?? []) === 9 && ($b['neto_cent'] ?? 0) === ($prop['neto_cent'] ?? 0) - ($quitada['neto_cent'] ?? 0),
    'con motivo sí: nueve líneas y el neto baja exactamente lo que valía la línea', Tarifa::pesos($b['total_cent'] ?? 0));
$ok(str_contains(json_encode($b['omitidos'] ?? [], JSON_UNESCAPED_UNICODE), 'orden de compra 118'), 'y queda anotada entre lo que quedó afuera, con su motivo');
$ok(Db::col("SELECT flujo FROM parada_ejecucion pe JOIN remito r ON r.parada_id = pe.id WHERE r.numero = :n",
            [':n' => $quitada['remitos'][0] ?? '']) === 'certificado', 'su trabajo vuelve a «certificado»: se puede facturar en otra');
$propiedades('con el borrador corregido');

// ===========================================================================
$titulo('3. Aprobar');
$r = $post('/facturacion/aprobar', ['id' => $id], $S['token']);
$ok($r['estado'] === 403, 'la coordinación del día no aprueba facturas');
$r = $post('/facturacion/aprobar', ['id' => $id]);
$ap = $r['json']['datos'] ?? [];
$ok($r['estado'] === 200 && ($ap['estado'] ?? '') === 'aprobada' && ($ap['numero'] ?? '') === 'PF-A-000001',
    'se aprueba y toma número propio', ($ap['numero'] ?? '') . ' · ' . Tarifa::pesos($ap['total_cent'] ?? 0));
$ok(preg_match('/^[0-9a-f]{64}$/', (string) ($ap['contenido_sha'] ?? '')) === 1, 'con la huella de su contenido', substr((string) ($ap['contenido_sha'] ?? ''), 0, 16));
$ok((int) Db::col("SELECT COUNT(*) FROM remito r JOIN factura_linea_remito f ON f.remito_id = r.id
                    JOIN parada_ejecucion pe ON pe.id = r.parada_id WHERE f.propuesta_id = :p AND pe.flujo = 'facturado'", [':p' => $id]) === 9,
    'sus nueve trabajos pasan a «facturado»');
$pe = (int) Db::col("SELECT pe.id FROM remito r JOIN factura_linea_remito f ON f.remito_id = r.id JOIN parada_ejecucion pe ON pe.id = r.parada_id
                      WHERE f.propuesta_id = :p LIMIT 1", [':p' => $id]);
try { Trabajo::mover($pe, 'verificado', ['motivo' => 'x']); $ok(false, 'un trabajo facturado es final'); }
catch (ErrorConflicto $e) { $ok($e->codigo === 'TRANSICION_INVALIDA', 'y «facturado» es final: de ahí no se sale', $e->codigo); }
$propiedades('con la propuesta aprobada');

// ===========================================================================
$titulo('4. Intentar editar una aprobada: rechazado y auditado');
$antes = (int) Db::col("SELECT COUNT(*) FROM auditoria WHERE entidad = 'factura_propuesta' AND accion = 'modificacion_rechazada'");
$intentos = [
    'quitar una línea' => $post('/facturacion/quitar', ['id' => $id, 'orden' => 1, 'motivo' => 'Me equivoqué']),
    'descartarla'      => $post('/facturacion/descartar', ['id' => $id, 'motivo' => 'Mejor no']),
    'aprobarla de nuevo' => $post('/facturacion/aprobar', ['id' => $id]),
];
foreach ($intentos as $que => $r) {
    $ok($r['estado'] === 409 && ($r['json']['error']['codigo'] ?? '') === 'PROPUESTA_APROBADA', "$que → rechazado", $r['json']['error']['mensaje'] ?? '');
}
$despues = (int) Db::col("SELECT COUNT(*) FROM auditoria WHERE entidad = 'factura_propuesta' AND accion = 'modificacion_rechazada'");
$ok($despues - $antes === 3, 'y cada uno de los tres intentos quedó en la auditoría, con quién y qué intentó', ($despues - $antes) . ' eslabones');
$ult = json_decode((string) Db::col("SELECT contenido FROM auditoria WHERE accion = 'modificacion_rechazada' ORDER BY id DESC LIMIT 1"), true)['datos'] ?? [];
$ok(($ult['accion'] ?? '') === 'aprobar' && ($ult['usuario'] ?? null) === $A['id'], 'el eslabón dice la acción y el usuario', json_encode($ult));
$ok(Auditoria::verificarCadena()['problemas'] === [], 'la cadena de auditoría sigue verificando');
$l = Prueba::http('GET', '/api/v1/facturacion/' . $id, null, $S['token'])['json']['datos'] ?? [];
$ok(($l['total_cent'] ?? 0) === ($ap['total_cent'] ?? -1) && count($l['lineas'] ?? []) === 9, 'y la propuesta quedó exactamente como estaba');

// ===========================================================================
$titulo('5. Lo que se altera por la base, se ve');
$lin = Db::una('SELECT id, neto_cent FROM factura_linea WHERE propuesta_id = :p ORDER BY orden LIMIT 1', [':p' => $id]);
Db::q('UPDATE factura_linea SET descripcion = CONCAT(descripcion, \' \') WHERE id = :l', [':l' => $lin['id']]);
$ok(in_array('ALTERADA', array_column(Facturacion::verificar(), 'codigo'), true), 'un espacio agregado a una descripción rompe la huella de la aprobada');
Db::q('UPDATE factura_linea SET descripcion = TRIM(TRAILING \' \' FROM descripcion) WHERE id = :l', [':l' => $lin['id']]);
Db::q('UPDATE factura_propuesta SET cliente_json = REPLACE(cliente_json, \'Rotar\', \'Rotor\') WHERE id = :p', [':p' => $id]);
$ok(in_array('ALTERADA', array_column(Facturacion::verificar(), 'codigo'), true), 'cambiar el nombre del cliente guardado, también');
Db::q('UPDATE factura_propuesta SET cliente_json = REPLACE(cliente_json, \'Rotor\', \'Rotar\') WHERE id = :p', [':p' => $id]);
$propiedades('con todo restaurado');

// ===========================================================================
$titulo('6. Notas de crédito y de débito');
$total = (int) $ap['total_cent'];
$remito1 = $ap['lineas'][0]['remitos'][0];
$r = $post('/facturacion/ajuste', ['propuesta_id' => $id, 'tipo' => 'credito', 'motivo' => 'Visita cobrada dos veces por error del cliente',
    'lineas' => [['descripcion' => 'Visita del 14 no correspondía', 'neto_cent' => 1500000, 'remito' => $remito1]]]);
$nc = $r['json']['datos'] ?? [];
$aj = $nc['ajustes'][0] ?? [];
$ok($r['estado'] === 201 && ($aj['numero'] ?? '') === 'NC-A-000001' && ($aj['iva_cent'] ?? 0) === 315000 && ($aj['total_cent'] ?? 0) === 1815000,
    'una NC de $ 15.000 + IVA: número propio, IVA 21 % exacto', ($aj['numero'] ?? '') . ' · ' . Tarifa::pesos($aj['total_cent'] ?? 0));
$ok(($nc['saldo_cent'] ?? 0) === $total - 1815000, 'el saldo de la propuesta baja eso', Tarifa::pesos($nc['saldo_cent'] ?? 0));
$ok(($nc['total_cent'] ?? 0) === $total, 'y la propuesta en sí no cambia: la corrección es otro documento');
$r = $post('/facturacion/ajuste', ['propuesta_id' => $id, 'tipo' => 'debito', 'motivo' => 'Hora de espera no cobrada',
    'lineas' => [['descripcion' => 'Espera en Rotar, 14/09', 'neto_cent' => 1200000]]]);
$ok($r['estado'] === 201 && ($r['json']['datos']['ajustes'][1]['numero'] ?? '') === 'ND-A-000001', 'una ND, con su propia serie');
$saldo = $r['json']['datos']['saldo_cent'] ?? 0;
$ok($saldo === $total - 1815000 + 1452000, 'saldo = total − NC + ND, al centavo', Tarifa::pesos($saldo));

$r = $post('/facturacion/ajuste', ['propuesta_id' => $id, 'tipo' => 'credito', 'motivo' => 'Todo',
    'lineas' => [['descripcion' => 'Más de lo que queda', 'neto_cent' => $saldo]]]);
$ok($r['estado'] === 409 && ($r['json']['error']['codigo'] ?? '') === 'SALDO_INSUFICIENTE',
    'una NC que dejaría el saldo negativo se rechaza (con IVA supera lo que queda)', $r['json']['error']['mensaje'] ?? '');
$r = $post('/facturacion/ajuste', ['propuesta_id' => $id, 'tipo' => 'credito', 'motivo' => 'x',
    'lineas' => [['descripcion' => 'Remito ajeno', 'neto_cent' => 100, 'remito' => 'REM-A-999999']]]);
$ok($r['estado'] === 422, 'una línea que nombra un remito que no está en la propuesta, no');
$r = $post('/facturacion/ajuste', ['propuesta_id' => $id, 'tipo' => 'credito', 'motivo' => 'x',
    'lineas' => [['descripcion' => 'Con decimales', 'neto_cent' => 10.5]]]);
$ok($r['estado'] === 422, 'ni un importe que no sea centavos enteros');
$r = $post('/facturacion/ajuste', ['propuesta_id' => $id, 'tipo' => 'credito', 'motivo' => '', 'lineas' => [['descripcion' => 'a', 'neto_cent' => 1]]]);
$ok($r['estado'] === 422, 'ni una nota sin motivo');

// Un borrador no se ajusta: se corrige.
$r2 = $post('/facturacion', ['cliente_id' => $rotar, 'desde' => '2026-09-14', 'hasta' => '2026-09-15']);
$idBorr = (int) ($r2['json']['datos']['id'] ?? 0);
$r = $post('/facturacion/ajuste', ['propuesta_id' => $idBorr, 'tipo' => 'credito', 'motivo' => 'x', 'lineas' => [['descripcion' => 'a', 'neto_cent' => 1]]]);
$ok($r2['estado'] === 201 && $r['estado'] === 409 && ($r['json']['error']['codigo'] ?? '') === 'PROPUESTA_NO_APROBADA',
    'sobre un borrador no hay notas: se corrige directamente', $r['json']['error']['codigo'] ?? '');
$propiedades('con notas de crédito y débito');

// ===========================================================================
$titulo('7. Seis NC por todo el saldo, a la vez');
$saldo = Facturacion::saldo($id);
// Neto tal que neto + IVA = el saldo o lo más cerca por debajo.
$neto = intdiv($saldo * 10000, 12100);
while ($neto + Facturacion::iva($neto, 2100) > $saldo) $neto--;
$api = str_replace('\\', '/', Prueba::$api);
file_put_contents(Prueba::$priv . '/nc_concurrente.php', <<<PHP
<?php
require '$api/lib/bootstrap.php';
try {
    Facturacion::ajustar($id, 'credito', 'Anulación total', [['descripcion' => 'Todo', 'neto_cent' => $neto]], null);
    echo "emitida\\n";
} catch (ErrorConflicto \$e) { echo \$e->codigo, "\\n"; }
PHP);
$procs = [];
for ($i = 0; $i < 6; $i++) {
    $p = proc_open(Prueba::php() . ' ' . escapeshellarg(Prueba::$priv . '/nc_concurrente.php'),
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tub, null, array_merge(getenv(), ['CAMCA_PRIV' => Prueba::$priv]));
    $procs[] = [$p, $tub];
}
$salidas = [];
foreach ($procs as [$p, $tub]) {
    $salidas[] = trim((string) stream_get_contents($tub[1]) . stream_get_contents($tub[2]));
    fclose($tub[1]); fclose($tub[2]); proc_close($p);
}
$c = array_count_values($salidas);
$ok(($c['emitida'] ?? 0) === 1 && ($c['SALDO_INSUFICIENTE'] ?? 0) === 5,
    'una sola se emite; las otras cinco ven que ya no hay saldo', implode(', ', array_map(static fn($k, $n) => "{$k}×{$n}", array_keys($c), $c)));
$ok(Facturacion::saldo($id) >= 0 && Facturacion::saldo($id) < 100, 'el saldo queda en cero (o en los centavos que no llegan a una NC), nunca negativo',
    Tarifa::pesos(Facturacion::saldo($id)));
$propiedades('después de la carrera');

// ===========================================================================
$titulo('8. Numeración y cierre');
Facturacion::aprobar($idBorr, null);
$series = [];
foreach (Numerador::auditar() as $s) $series[$s['tipo']] = $s;
$ok(isset($series['PF'], $series['NC'], $series['ND']) && !array_filter($series, static fn($s) => ($s['huecos'] ?? []) !== [] || ($s['repetidos'] ?? 0) > 0),
    'PF, NC y ND entran en la auditoría de numeración, sin huecos ni repetidos',
    implode(' · ', array_map(static fn($s) => $s['tipo'] . ' ' . $s['emitidos'], $series)));
$nc = Db::una("SELECT id, neto_cent FROM factura_ajuste WHERE numero = 'NC-A-000001'");
Db::q('UPDATE factura_ajuste_linea SET neto_cent = neto_cent - 1 WHERE ajuste_id = :a', [':a' => $nc['id']]);
$ok(in_array('AJUSTE_ALTERADO', array_column(Facturacion::verificar(), 'codigo'), true), 'un centavo menos en una NC emitida, también se ve');
Db::q('UPDATE factura_ajuste_linea SET neto_cent = neto_cent + 1 WHERE ajuste_id = :a', [':a' => $nc['id']]);
// ===========================================================================
$titulo('9. Lo que encontró la revisión de la Fase 3');
// Un día certificado de un cliente, igual que en §1.
$certificar = static function (int $jid, string $fecha, int $dia, int $cliente, int $n): array {
    $paradas = array_slice(Prueba::jornada($jid, $fecha, $dia), 0, $n);
    Db::q('UPDATE sitio SET cliente_id = :c WHERE id IN (SELECT sitio_id FROM parada_ejecucion WHERE id IN (' . implode(',', $paradas) . '))', [':c' => $cliente]);
    foreach ($paradas as $p) {
        $firma = Prueba::evidencia($p, 'firma', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 300 120"><path d="M10,90L290,40"/></svg>');
        Db::q("INSERT INTO conformidad (parada_id, jornada_id, evento_uuid, resultado, receptor_nombre, firma_uuid, vigente, ocurrido_utc, recibido_utc)
               VALUES (:p, :j, UUID(), 'conforme', 'Receptor', :f, 1, :o, UTC_TIMESTAMP())",
              [':p' => $p, ':j' => $jid, ':f' => $firma['uuid'], ':o' => $fecha . ' 15:00:00']);
        Trabajo::alinearConCampo($p);
        Trabajo::mover($p, 'verificado');
        Remito::emitir($p, null);
        Trabajo::mover($p, 'certificado');
    }
    return $paradas;
};
$codigo = static fn(array $r) => $r['estado'] . ' ' . ($r['json']['error']['codigo'] ?? '');
$cuit = static function (string $base): string {       // el dígito que falta, con el mismo algoritmo
    for ($v = 0; $v <= 9; $v++) if (($c = Cliente::cuit($base . $v)) !== null) return $c;
    throw new LogicException("Sin dígito para $base");
};

// --- La coordinación no llega a lo de administración ------------------------
$d16 = $certificar(7403, '2026-09-16', 3, $rotar, 3);
$r = $post('/trabajo/mover', ['parada_id' => $d16[0], 'hacia' => 'facturado'], $S['token']);
$ok($codigo($r) === '409 SOLO_FACTURACION' && Db::col('SELECT flujo FROM parada_ejecucion WHERE id = :p', [':p' => $d16[0]]) === 'certificado',
    'un supervisor ya no marca trabajo como «facturado» sin factura por /trabajo/mover', $codigo($r));
$r = Prueba::http('GET', '/api/v1/facturacion/%65xportar?desde=2026-09-01&hasta=2026-09-30', null, $S['token']);
$ok($r['estado'] === 404 && !str_contains($r['cuerpo'], 'numero;'), 'ni baja la planilla contable disfrazando «exportar» como %65xportar', 'HTTP ' . $r['estado']);
$adminId = (int) Db::col("SELECT id FROM usuario WHERE email = 'admin@camca.test'");
$r = $post('/dispositivo/codigo', ['usuario_id' => $adminId], $S['token']);
$ok($r['estado'] === 404 && !isset($r['json']['datos']['codigo']), 'ni se emite un código de enrolamiento a nombre de un admin para canjearlo él', $codigo($r));
Db::q("INSERT INTO usuario (nombre, rol, activo, creado_utc) VALUES ('Chofer Nuevo', 'chofer', 1, UTC_TIMESTAMP())");
$r = $post('/dispositivo/codigo', ['usuario_id' => Db::insertarId()], $S['token']);
$ok($r['estado'] === 201, 'para un chofer, sí: es para lo que existe');
// Un código que quedó a nombre de un admin (emitido antes del arreglo): el
// canje no lo acepta. Se toma uno válido del chofer y se lo pasa al admin.
Db::q('UPDATE codigo_enrolamiento SET usuario_id = :u WHERE codigo = :c', [':u' => $adminId, ':c' => $r['json']['datos']['codigo']]);
$canje = Prueba::http('POST', '/api/v1/dispositivo/reclamar', ['codigo' => $r['json']['datos']['codigo'], 'pin' => '482915']);
$ok($canje['estado'] === 401 && !isset($canje['json']['datos']['token']), 'y un código que quedó a nombre de un admin no se canjea por una sesión de admin', $codigo($canje));

// --- Lo que cambió entre armar y aprobar ------------------------------------
$r = $post('/facturacion', ['cliente_id' => $rotar, 'desde' => '2026-09-16', 'hasta' => '2026-09-16']);
$b16 = (int) ($r['json']['datos']['id'] ?? 0);
$r = $post('/trabajo/mover', ['parada_id' => $d16[1], 'hacia' => 'verificado', 'motivo' => 'Revisar la firma'], $S['token']);
$ok($codigo($r) === '409 EN_FACTURACION', 'un trabajo que está en un borrador no se mueve por afuera de la facturación', $codigo($r));
$post('/cliente', ['id' => $rotar, 'domicilio_fiscal' => 'Av. Libertador 123, San Juan']);
$r = $post('/facturacion/aprobar', ['id' => $b16]);
$ok($codigo($r) === '409 CLIENTE_CAMBIO', 'cambió el domicilio fiscal después de armarla: no se aprueba con el viejo', $codigo($r));
$post('/cliente', ['id' => $rotar, 'domicilio_fiscal' => 'San Juan']);
$r = $post('/tarifa', ['cliente_id' => $rotar, 'servicio_codigo' => 'limpieza', 'precio_unitario_cent' => 1700000, 'vigente_desde' => '2026-09-16']);
$ok($r['estado'] === 201, 'una tarifa propia de Rotar desde el 16: ese día no tiene nada aprobado todavía');
$r = $post('/facturacion/aprobar', ['id' => $b16]);
$ok($codigo($r) === '409 TARIFA_CAMBIO', 'y el borrador armado con la general ya no se aprueba: el precio de ese día cambió', $codigo($r));
$post('/facturacion/descartar', ['id' => $b16, 'motivo' => 'Se rearma con la tarifa nueva']);
$r = $post('/facturacion', ['cliente_id' => $rotar, 'desde' => '2026-09-16', 'hasta' => '2026-09-16']);
$b16 = (int) ($r['json']['datos']['id'] ?? 0);
$r = $post('/facturacion/aprobar', ['id' => $b16]);
$ok($r['estado'] === 200 && ($r['json']['datos']['lineas'][0]['unitario_cent'] ?? 0) === 1700000, 'rearmada, se aprueba con el precio nuevo', $codigo($r));

// --- Una tarifa no se cambia debajo de lo ya facturado ----------------------
$general = (int) Db::col("SELECT id FROM tarifa WHERE cliente_id IS NULL AND servicio_codigo = 'limpieza' AND vigente_desde = '2026-01-01'");
$r = $post('/tarifa/cerrar', ['id' => $general, 'hasta' => '2026-09-13']);
$ok($codigo($r) === '409 TARIFA_FACTURADA', 'la general no se cierra el 13 si ya se facturó con ella el 14 y el 15', $codigo($r));
$r = $post('/tarifa', ['cliente_id' => $rotar, 'servicio_codigo' => 'limpieza', 'precio_unitario_cent' => 900000,
                       'vigente_desde' => '2026-09-01', 'vigente_hasta' => '2026-09-15']);
$ok($codigo($r) === '409 TARIFA_RETROACTIVA', 'ni se carga para Rotar un precio de septiembre que pisa lo que ya se le facturó', $codigo($r));

// --- Fusiones que cambian entre armar y aprobar -----------------------------
$mut = (int) Db::col("SELECT id FROM cliente WHERE nombre = 'Mut'");
$d17 = $certificar(7404, '2026-09-17', 4, $mut, 3);
$prev = Cliente::previsualizar($mut, $rotar);
Cliente::fusionar($mut, $rotar, $prev['confirmacion'], 'Es la misma empresa', null);
$r = $post('/facturacion', ['cliente_id' => $rotar, 'desde' => '2026-09-17', 'hasta' => '2026-09-17']);
$b17 = (int) ($r['json']['datos']['id'] ?? 0);
$ok(count($r['json']['datos']['lineas'] ?? []) === 3, 'fusionada Mut en Rotar, el borrador de Rotar trae los 3 trabajos de Mut');
Cliente::deshacer((int) Db::col('SELECT id FROM cliente_fusion WHERE origen_id = :o AND deshecha_utc IS NULL', [':o' => $mut]), null);
$r = $post('/facturacion/aprobar', ['id' => $b17]);
$ok($codigo($r) === '409 REMITO_DE_OTRO_CLIENTE', 'se deshace la fusión: ese borrador ya no se le aprueba a Rotar con el trabajo de Mut', $codigo($r));
$post('/facturacion/descartar', ['id' => $b17, 'motivo' => 'Se deshizo la fusión']);
Db::q('UPDATE cliente SET razon_social = :r, cuit = :c, cuit_activo = :c2, condicion_iva = :i, provisorio = 0 WHERE id = :m',
      [':r' => 'Mut S.R.L.', ':c' => $cuit('3071111111'), ':c2' => $cuit('3071111111'), ':i' => 'responsable_inscripto', ':m' => $mut]);
$r = $post('/facturacion', ['cliente_id' => $mut, 'desde' => '2026-09-17', 'hasta' => '2026-09-17']);
$bMut = (int) ($r['json']['datos']['id'] ?? 0);
$terusi = (int) Db::col("SELECT id FROM cliente WHERE nombre = 'Terusi'");
$prev = Cliente::previsualizar($mut, $terusi);
Cliente::fusionar($mut, $terusi, $prev['confirmacion'], 'Mut ahora es Terusi', null);
$r = $post('/facturacion/aprobar', ['id' => $bMut]);
$ok($codigo($r) === '409 PROPUESTA_DESACTUALIZADA', 'y al revés: el borrador de Mut armado antes de fusionarla en Terusi no se aprueba a nombre de Mut', $codigo($r));
$post('/facturacion/descartar', ['id' => $bMut, 'motivo' => 'Mut se fusionó en Terusi']);

$propiedades('al final');
$ok(Auditoria::verificarCadena()['problemas'] === [], 'la cadena de auditoría verifica entera');
$ok(Prueba::errores500() === 0, 'cero respuestas 500 en toda la prueba', (string) Prueba::errores500());
Prueba::fin();
