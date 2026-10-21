<?php
declare(strict_types=1);

/**
 * Verificación ejecutable del paso FC.3 (Fase 6): lo que dejaba servicios o
 * plata en un estado falso, cerrado antes de cobrar por abono.
 *
 *  1. Lo que el teléfono manda después de que la oficina verificó la parada
 *     se descartaba: un segundo turno que sumaba un desagote lo perdía. Ahora
 *     queda guardado como «tardío» y no cuenta hasta que la oficina decida.
 *  2. Anular un trabajo dejaba sus baños y desagotes vigentes: seguían en
 *     ambiental, en el portal y en el día de campaña.
 *  3. Un remito de sólo desagote se facturaba como «limpieza de 0 baños» a $0
 *     y quedaba consumido (el desagote ya no se podía cobrar).
 *  4. Los valores manuales del R28 pisaban campos que salen de la jornada.
 *
 * Uso:
 *   CAMCA_PRIV=/ruta/a/camca_priv  php -d extension=sodium tools/prueba_integridad_cobro.php
 */

require __DIR__ . '/_prueba.php';

Prueba::preparar('camca_prueba_integridad_cobro');
$ok = [Prueba::class, 'ok'];
$titulo = [Prueba::class, 'titulo'];
$cod = static fn(array $r): string => (string) ($r['json']['error']['codigo'] ?? ('HTTP ' . $r['estado']));
$fechaDe = static fn(int $atras): string => gmdate('Y-m-d', time() - 3 * 3600 - $atras * 86400);
[$anteayer, $ayer, $hoy] = [$fechaDe(2), $fechaDe(1), $fechaDe(0)];

// ===========================================================================
$titulo('1. Los Azules, su punto y tres días de campaña');
Prueba::clave(true);
Firma::reiniciar();
$cuit = (static function (): string {
    for ($k = 1; ; $k++) {
        $d = '30' . str_pad((string) (71230000 + $k), 8, '0', STR_PAD_LEFT);
        $s = 0;
        foreach ([5, 4, 3, 2, 7, 6, 5, 4, 3, 2] as $i => $w) $s += (int) $d[$i] * $w;
        $v = 11 - $s % 11;
        $v = $v === 11 ? 0 : $v;
        if ($v !== 10) return (string) Cliente::cuit($d . $v);
    }
})();
Db::q("INSERT INTO cliente (nombre, razon_social, cuit, condicion_iva, domicilio_fiscal, provisorio, registro_por_unidad, creado_utc)
       VALUES ('Los Azules', 'Azules Inventada S.A.', :c, 'responsable_inscripto', 'San Juan', 0, 1, UTC_TIMESTAMP())", [':c' => $cuit]);
$la = Db::insertarId();
Db::q("INSERT INTO sitio (codigo, nombre, cliente_id, lat, lon, creado_utc) VALUES ('LA-KM0', 'Los Azules - Km 0', :c, -31.4, -69.4, UTC_TIMESTAMP())", [':c' => $la]);
$km0 = Db::insertarId();
$base = (int) Db::col('SELECT id FROM base_operativa ORDER BY id LIMIT 1');
Recursos::altaActivos('bano', 'B-', 1, 13, $base, null);
Db::q("INSERT INTO usuario (nombre, rol, activo, creado_utc) VALUES ('Leo Prueba', 'chofer', 1, UTC_TIMESTAMP())");
$leo = Db::insertarId();
$cu = Recursos::crearCuadrilla('Cuadrilla Azul', null)['id'];
Recursos::agregarMiembro($cu, Recursos::altaPersona(['nombre' => 'Leo Prueba', 'dni' => '35999888', 'rol_operativo' => 'chofer', 'usuario_id' => $leo], null)['id'], null);
$v = Recursos::altaVehiculo(['patente' => 'AH649FI'], null)['id'];
$jornadas = Asignacion::crearCampana(['nombre' => 'Los Azules — integridad', 'cliente_id' => $la, 'sitio_id' => $km0, 'desde' => $anteayer, 'hasta' => $hoy,
                                     'cuadrilla_id' => $cu, 'vehiculo_id' => $v], null)['jornadas'];
[$jAnte, $jAyer, $jHoy] = $jornadas;
$parada = static fn(int $j): int => (int) Db::col('SELECT id FROM parada_ejecucion WHERE jornada_id = :j AND orden = 1', [':j' => $j]);
[$pAnte, $pAyer, $pHoy] = [$parada($jAnte), $parada($jAyer), $parada($jHoy)];
$ok($pAnte > 0 && $pAyer > 0 && $pHoy > 0, 'tres jornadas, cada una con su parada en Km 0');
Prueba::servidor();
$tLeo = Sesion::crear($leo, 'chofer')['token'];
$sup = Prueba::supervisor();
$S = $sup['token'];
$lote = static fn(array $eventos) => Prueba::http('POST', '/api/v1/sync/lote', ['eventos' => $eventos], $tLeo);

// Un turno del teléfono en la parada de ese día.
$turno = static function (int $j, string $fecha, string $quien, array $servicios, ?int $cantidad) use ($lote): array {
    $t = Prueba::uuid();
    $ms = static fn(string $h): int => (int) strtotime("$fecha $h UTC") * 1000;
    $ev = [Prueba::evento('turno_iniciado', $j, null, ['turno_uuid' => $t, 'turno' => $quien, 'inicio_ms' => $ms($quien === 'manana' ? '11:00:00' : '17:00:00')])];
    foreach ($servicios as $s) {
        $ev[] = Prueba::evento('servicio_registrado', $j, null, $s + ['servicio_uuid' => Prueba::uuid(), 'parada_orden' => 1, 'turno_uuid' => $t, 'fotos' => []]);
    }
    if ($cantidad !== null) $ev[] = Prueba::evento('parada_cerrada', $j, 1, ['cantidad_real' => $cantidad, 'origen' => 'manual', 'turno_uuid' => $t]);
    $ev[] = Prueba::evento('turno_cerrado', $j, null, ['turno_uuid' => $t, 'fin_ms' => $ms($quien === 'manana' ? '16:00:00' : '22:00:00'), 'ultimo_del_dia' => false]);
    return $lote($ev);
};
$verificar = static function (int $p) use ($sup): void {
    Prueba::evidencia($p, 'foto', 'foto de la parada ' . $p . random_bytes(8));
    Trabajo::alinearConCampo($p, $sup['id']);
    Trabajo::mover($p, 'verificado');
};
$estados = static fn(int $p): array => array_column(Db::todas('SELECT tipo, litros, estado FROM servicio_unidad WHERE parada_id = :p ORDER BY id', [':p' => $p]), 'estado');

// ===========================================================================
$titulo('2. Lo que llega después de verificar se guarda como tardío');
$r = $turno($jHoy, $hoy, 'manana', [['tipo' => 'limpieza', 'numero' => '4'], ['tipo' => 'desagote', 'litros' => 3000]], 1);
$ok(($r['json']['datos']['rechazados'] ?? null) === [], 'el turno de la mañana: un baño y un desagote de 3.000 L', 'HTTP ' . $r['estado']);
$verificar($pHoy);
$tarde = Prueba::uuid();
$tardio = Prueba::uuid();
$ms = static fn(string $h): int => (int) strtotime("$hoy $h UTC") * 1000;
$eventosTarde = [
    Prueba::evento('turno_iniciado', $jHoy, null, ['turno_uuid' => $tarde, 'turno' => 'tarde', 'inicio_ms' => $ms('17:00:00')]),
    Prueba::evento('servicio_registrado', $jHoy, null, ['servicio_uuid' => $tardio, 'parada_orden' => 1, 'turno_uuid' => $tarde, 'tipo' => 'desagote', 'litros' => 2000, 'fotos' => []]),
];
$r = $lote($eventosTarde);
$ok(count($r['json']['datos']['aceptados'] ?? []) === 2 && ($r['json']['datos']['rechazados'] ?? null) === [],
    'el teléfono de la tarde manda otro desagote a la parada ya verificada, y se le acepta (no queda trabado)');
$fila = Db::una('SELECT estado, litros FROM servicio_unidad WHERE uuid = :u', [':u' => $tardio]);
$ok(($fila['estado'] ?? null) === 'tardio' && (int) ($fila['litros'] ?? 0) === 2000,
    'queda guardado como tardío (antes se descartaba: no quedaba fila)', json_encode($fila));
$lote($eventosTarde);
$ok((int) Db::col('SELECT COUNT(*) FROM servicio_unidad WHERE uuid = :u', [':u' => $tardio]) === 1, 'el reenvío no lo duplica');
$ok((int) Db::col('SELECT cantidad_real FROM parada_ejecucion WHERE id = :p', [':p' => $pHoy]) === 1, 'la parada sigue con su baño: lo tardío no recuenta');
$det = array_values(array_filter(CertificacionMensual::armar($la, substr($hoy, 0, 7))['detalle'],
    static fn($d) => $d['parada_id'] === $pHoy && $d['actividad'] === 'desagote'));
$ok((int) ($det[0]['litros'] ?? 0) === 3000, 'la certificación cuenta 3.000 L, no 5.000', (string) ($det[0]['litros'] ?? ''));
$tr = array_values(array_filter(Ambiental::trazabilidad($hoy, $hoy)['servicios'], static fn($s) => (int) $s['parada_id'] === $pHoy));
$ok((int) ($tr[0]['litros_desagote'] ?? 0) === 3000, 'ambiental, también 3.000 L');
$enPanel = array_values(array_filter(array_merge(...array_map(static fn($j) => $j['servicios'], PanelCampana::dia($hoy)['jornadas'])),
    static fn($s) => $s['uuid'] === $tardio));
$ok(($enPanel[0]['tardio'] ?? false) === true, 'el día de campaña lo muestra, marcado como llegado después de verificar');

// ===========================================================================
$titulo('3. Anular un trabajo anula sus baños y desagotes');
$antes = (int) Db::col("SELECT COUNT(*) FROM auditoria WHERE entidad = 'parada' AND entidad_id = :p AND accion = 'servicios_anulados'", [':p' => $pHoy]);
Trabajo::mover($pHoy, 'anulado', ['motivo' => 'Se cargó en el día equivocado', 'usuario_id' => $sup['id']]);
$ok($estados($pHoy) === ['anulado', 'anulado', 'tardio'], 'el baño y el desagote quedan anulados; lo tardío sigue esperando a la oficina', implode(', ', $estados($pHoy)));
$ok((int) Db::col("SELECT COUNT(*) FROM auditoria WHERE entidad = 'parada' AND entidad_id = :p AND accion = 'servicios_anulados'", [':p' => $pHoy]) === $antes + 1,
    'y queda el eslabón de auditoría');
$tr = array_filter(Ambiental::trazabilidad($hoy, $hoy)['servicios'], static fn($s) => (int) $s['parada_id'] === $pHoy);
$ok($tr === [], 'ambiental deja de contarlo (antes seguía sumando sus litros y sus baños)');
$enPanel = array_filter(array_merge(...array_map(static fn($j) => $j['servicios'], PanelCampana::dia($hoy)['jornadas'])),
    static fn($s) => !$s['tardio'] && in_array($s['tipo'], ['limpieza', 'desagote'], true));
$ok($enPanel === [], 'el día de campaña tampoco lo muestra como hecho');

// ===========================================================================
$titulo('4. Un remito de sólo desagote no se factura como limpieza de $0');
$certificar = static function (int $p, int $j, string $fecha): void {
    $firma = Prueba::evidencia($p, 'firma', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 300 120"><path d="M10,90Q80,10 150,70L290,40"/></svg>');
    Db::q("INSERT INTO conformidad (parada_id, jornada_id, evento_uuid, resultado, receptor_nombre, firma_uuid, vigente, ocurrido_utc, recibido_utc)
           VALUES (:p, :j, UUID(), 'conforme', 'Receptor Inventado', :f, 1, :o, UTC_TIMESTAMP())",
          [':p' => $p, ':j' => $j, ':f' => $firma['uuid'], ':o' => $fecha . ' 15:00:00']);
};
$turno($jAyer, $ayer, 'manana', [['tipo' => 'desagote', 'litros' => 3000]], 0);
$turno($jAnte, $anteayer, 'manana', [['tipo' => 'limpieza', 'numero' => '5'], ['tipo' => 'desagote', 'litros' => 1000]], 1);
foreach ([[$pAyer, $jAyer, $ayer], [$pAnte, $jAnte, $anteayer]] as [$p, $j, $f]) {
    $certificar($p, $j, $f);
    $verificar($p);
}
$remAyer = Remito::emitir($pAyer, $sup['id']);
$remAnte = Remito::emitir($pAnte, $sup['id']);
foreach ([$pAyer, $pAnte] as $p) Trabajo::mover($p, 'certificado');
$items = Remito::leer((int) $remAyer['id'])['datos']['items'] ?? [];
$ok(count($items) === 1 && ($items[0]['unidad'] ?? '') === 'litros' && (int) $items[0]['cantidad'] === 3000,
    'el remito de una parada con sólo desagote no dice «limpieza… 0 baños»', json_encode(array_column($items, 'unidad')));
$itemsMixto = Remito::leer((int) $remAnte['id'])['datos']['items'] ?? [];
$ok(array_column($itemsMixto, 'unidad') === ['baños', 'litros'] && Remito::baniosDe(['items' => $itemsMixto]) === 1,
    'uno con limpieza y desagote lleva los dos renglones, con su baño');
$ok(Remito::baniosDe(['items' => [['descripcion' => 'Limpieza', 'cantidad' => 4]]]) === 4 && Remito::baniosDe(['items' => [['cantidad' => '0', 'unidad' => 'baños']]]) === 0,
    'los remitos viejos (sin unidad, o con 0 baños) se leen igual que antes');

Db::q("INSERT INTO tarifa (servicio_codigo, precio_unitario_cent, vigente_desde, creado_utc) VALUES ('limpieza', 1500000, '2026-01-01', UTC_TIMESTAMP())");
$p = Facturacion::previsualizar($la, $anteayer, $ayer);
$ok(count($p['lineas']) === 1 && $p['lineas'][0]['remito'] === $remAnte['numero'] && $p['lineas'][0]['cantidad'] === 1,
    'la propuesta lleva una sola línea: la limpieza de anteayer, con su baño', count($p['lineas']) . ' líneas');
$ok(count($p['omitidos']) === 1 && $p['omitidos'][0]['remito'] === $remAyer['numero'] && str_contains($p['omitidos'][0]['motivo'], 'Sólo desagote'),
    'el remito de sólo desagote va a los omitidos, diciendo por qué', $p['omitidos'][0]['motivo'] ?? '');
$ind = Indicadores::calcular($anteayer, $ayer)['facturacion'];
$ok(($ind['por_facturar_solo_desagote'] ?? -1) === 1 && $ind['por_facturar_cent'] === 1500000,
    'el tablero lo cuenta aparte y no lo suma a «por facturar»', json_encode(array_intersect_key($ind, array_flip(['por_facturar_cent', 'por_facturar_solo_desagote']))));
$fila = array_values(array_filter(Facturacion::porFacturar(), static fn($x) => $x['cliente_id'] === $la))[0] ?? [];
$ok(($fila['remitos'] ?? 0) === 1 && ($fila['solo_desagote'] ?? 0) === 1, 'y la lista de «por facturar» también');
try {
    Facturacion::crear($la, $ayer, $ayer, $sup['id']);
    $ok(false, 'una propuesta con sólo ese remito se rechaza');
} catch (ErrorConflicto $e) {
    $ok($e->codigo === 'NADA_PARA_FACTURAR', 'una propuesta con sólo ese remito se rechaza: no hay nada que facturar por visita', $e->codigo);
}
Facturacion::crear($la, $anteayer, $ayer, $sup['id']);
$ok(Db::col('SELECT remito_vivo FROM factura_linea_remito WHERE remito_vivo = :r', [':r' => $remAyer['id']]) === null
    && Db::col('SELECT flujo FROM parada_ejecucion WHERE id = :p', [':p' => $pAyer]) === 'certificado',
    'armada la propuesta del período, el remito del desagote no queda consumido y su trabajo sigue certificado (antes: línea de $0 y «facturado»)');
$ok(Facturacion::verificar() === [], 'y el verificador de facturación no encuentra nada');

// ===========================================================================
$titulo('5. Los valores manuales del R28, sólo donde no hay origen');
$r = Prueba::http('POST', '/api/v1/registro', ['tipo' => 'R28', 'parada_id' => $pAyer, 'borrador' => true,
                                                'valores' => ['fecha_servicio' => '2020-01-01']], $S);
$ok($r['estado'] === 422 && isset($r['json']['error']['campos']['fecha_servicio']),
    'pisar la fecha del servicio a mano se rechaza (antes el R28 salía con otra fecha que su jornada)', $cod($r));
$r = Prueba::http('POST', '/api/v1/registro', ['tipo' => 'R28', 'parada_id' => $pAyer, 'borrador' => true,
                                                'valores' => ['observaciones' => 'Nota de la oficina']], $S);
$ok($r['estado'] === 201, 'las observaciones, que no salen de ningún lado, sí', $cod($r));

$ok(Auditoria::verificarCadena()['problemas'] === [], 'la cadena de auditoría sigue íntegra');
$ok(Prueba::errores500() === 0, 'ningún error 500 en el servidor');
Prueba::fin();
