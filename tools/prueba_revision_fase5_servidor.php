<?php
declare(strict_types=1);

/**
 * Lo que encontró la revisión adversarial de la Fase 5 en el servidor, los
 * documentos y la importación. Cada caso es uno que la revisión mostró que
 * fallaba:
 *   - cancelar una campaña no borra el día de hoy ni los pasados;
 *   - el día cerrado sin señal no queda «confirmado» antes de que lleguen
 *     las fotos que el teléfono tenía en la cola;
 *   - el odómetro de otra camioneta se rechaza;
 *   - las fotos de una jornada de campaña sin chofer no las ve cualquiera;
 *   - la foto de un baño ajeno no se cuelga de ese baño;
 *   - el informe del turno no muestra los puntos de otro cliente;
 *   - el motivo libre del chofer no va a la certificación;
 *   - el portal no da 500 con la dirección armada a mano;
 *   - una imagen enorme en píxeles no tira el PDF, y una fila de tabla más
 *     alta que la hoja se recorta y lo dice;
 *   - la importación: un número no es un sitio de otro cliente, las fotos
 *     que fallaron se recuperan en la corrida siguiente;
 *   - el consumo cuenta los litros de los días que tienen km.
 *
 * Uso:
 *   npm run build
 *   CAMCA_PRIV=/ruta/a/camca_priv  php tools/prueba_revision_fase5_servidor.php
 */

require __DIR__ . '/_prueba.php';

Prueba::preparar('camca_prueba_revision_servidor');
$ok = [Prueba::class, 'ok'];
$titulo = [Prueba::class, 'titulo'];
$hoy = gmdate('Y-m-d', time() - 3 * 3600);
$ayer = gmdate('Y-m-d', time() - 3 * 3600 - 86400);
$anteayer = gmdate('Y-m-d', time() - 3 * 3600 - 2 * 86400);
$manana = gmdate('Y-m-d', time() - 3 * 3600 + 86400);

// ===========================================================================
$titulo('1. Los Azules, otro cliente, una cuadrilla y una campaña de anteayer a mañana');
Db::q("INSERT INTO cliente (nombre, provisorio, registro_por_unidad, creado_utc) VALUES ('Los Azules', 0, 1, UTC_TIMESTAMP())"); $la = Db::insertarId();
Db::q("INSERT INTO cliente (nombre, provisorio, registro_por_unidad, creado_utc) VALUES ('Otra empresa', 0, 1, UTC_TIMESTAMP())"); $otra = Db::insertarId();
$sitio = static function (string $c, string $n, int $cl): int {
    Db::q("INSERT INTO sitio (codigo, nombre, cliente_id, lat, lon, creado_utc) VALUES (:c, :n, :cl, -31.4, -69.4, UTC_TIMESTAMP())", [':c' => $c, ':n' => $n, ':cl' => $cl]);
    return Db::insertarId();
};
$km0 = $sitio('LA-KM0', 'Los Azules - Km 0', $la);
$ajeno = $sitio('OT-1', 'Otra empresa - Obrador', $otra);
$base = (int) Db::col('SELECT id FROM base_operativa ORDER BY id LIMIT 1');
Recursos::altaActivos('bano', 'B-', 1, 13, $base, null);
$usuario = static function (string $n): int { Db::q("INSERT INTO usuario (nombre, rol, activo, creado_utc) VALUES (:n, 'chofer', 1, UTC_TIMESTAMP())", [':n' => $n]); return Db::insertarId(); };
$leo = $usuario('Leo Prueba'); $ajenoU = $usuario('Chofer de otra cuadrilla');
$cu = Recursos::crearCuadrilla('Los Azules', null)['id'];
Recursos::agregarMiembro($cu, Recursos::altaPersona(['nombre' => 'Leo Prueba', 'dni' => '35999888', 'rol_operativo' => 'chofer', 'usuario_id' => $leo], null)['id'], null);
$v = Recursos::altaVehiculo(['patente' => 'AH649FI'], null)['id'];
$v2 = Recursos::altaVehiculo(['patente' => 'AB123CD'], null)['id'];
$A = Asignacion::crearCampana(['nombre' => 'Los Azules — revisión', 'cliente_id' => $la, 'sitio_id' => $km0, 'desde' => $anteayer, 'hasta' => $manana,
                               'cuadrilla_id' => $cu, 'vehiculo_id' => $v], null);
[$jAnte, $jAyer, $jHoy, $jManana] = $A['jornadas'];
$campana = (int) Db::col('SELECT id FROM campana ORDER BY id DESC LIMIT 1');
$ok(count($A['jornadas']) === 4, 'cuatro jornadas: anteayer, ayer, hoy y mañana');
Prueba::servidor();
$tLeo = Sesion::crear($leo, 'chofer')['token'];
$tAjeno = Sesion::crear($ajenoU, 'chofer')['token'];
$sup = Prueba::supervisor();
$lote = static fn(string $tok, array $eventos) => Prueba::http('POST', '/api/v1/sync/lote', ['eventos' => $eventos], $tok);

// ===========================================================================
$titulo('2. El día cerrado sin señal espera las fotos que el teléfono tenía en la cola');
$turno = Prueba::uuid();
$servicio = Prueba::uuid();
$foto1 = Prueba::uuid();
$r = $lote($tLeo, [
    Prueba::evento('turno_iniciado', $jHoy, null, ['turno_uuid' => $turno, 'turno' => 'manana', 'inicio_ms' => (time() - 7200) * 1000]),
    Prueba::evento('servicio_registrado', $jHoy, null, ['servicio_uuid' => $servicio, 'parada_orden' => 1, 'turno_uuid' => $turno, 'tipo' => 'limpieza', 'numero' => '4', 'fotos' => [['uuid' => $foto1, 'categoria' => 'exterior']]]),
    Prueba::evento('parada_cerrada', $jHoy, 1, ['cantidad_real' => 1, 'origen' => 'manual', 'turno_uuid' => $turno]),
    Prueba::evento('turno_cerrado', $jHoy, null, ['turno_uuid' => $turno, 'fin_ms' => time() * 1000, 'ultimo_del_dia' => false]),
    Prueba::evento('jornada_cerrada', $jHoy, null, ['fecha' => $hoy, 'adjuntos' => [$foto1]]),
]);
$ok(count($r['json']['datos']['aceptados'] ?? []) === 5, 'el teléfono manda el día entero', json_encode($r['json']['datos']['rechazados'] ?? []));
$ok(Db::col('SELECT estado FROM jornada WHERE id = :j', [':j' => $jHoy]) === 'cerrada', 'queda «cerrada», no «confirmada»: la foto todavía está en el teléfono');
$jpeg = (static function (): string { $i = imagecreatetruecolor(40, 40); ob_start(); imagejpeg($i); return (string) ob_get_clean(); })();
$r = Prueba::adjunto($tLeo, ['uuid' => $foto1, 'tipo' => 'foto', 'jornada_id' => $jHoy, 'parada_orden' => 1, 'servicio_uuid' => $servicio, 'categoria' => 'exterior'], $jpeg);
$ok($r['estado'] === 200 && Db::col('SELECT estado FROM jornada WHERE id = :j', [':j' => $jHoy]) === 'cerrada_confirmada', 'llega la foto: se confirma sola');

// ===========================================================================
$titulo('3. Odómetro, fotos y baños ajenos');
$r = $lote($tLeo, [Prueba::evento('odometro_declarado', $jAyer, null, ['lectura_uuid' => Prueba::uuid(), 'momento' => 'inicio', 'km' => '10.000', 'vehiculo_id' => $v2])]);
$ok(($r['json']['datos']['rechazados'][0]['codigo'] ?? '') === 'VEHICULO_AJENO', 'la lectura de otra camioneta que la de la jornada: rechazada');
Db::q('UPDATE jornada SET chofer_id = NULL WHERE id = :j', [':j' => $jAyer]);
$fotoAyer = Prueba::uuid();
Prueba::adjunto($tLeo, ['uuid' => $fotoAyer, 'tipo' => 'foto', 'jornada_id' => $jAyer], $jpeg);
$ok(Prueba::http('GET', '/api/v1/evidencia/' . $fotoAyer, null, $tAjeno)['estado'] === 404, 'una jornada de campaña sin chofer: un chofer de otra cuadrilla no ve sus fotos');
$ok(Prueba::http('GET', '/api/v1/evidencia/' . $fotoAyer, null, $tLeo)['estado'] === 200, 'uno de la cuadrilla sí');
$r = Prueba::adjunto($tLeo, ['uuid' => Prueba::uuid(), 'tipo' => 'foto', 'jornada_id' => $jAyer, 'servicio_uuid' => $servicio, 'categoria' => 'interior'], $jpeg);
$ok($r['estado'] === 404, 'una foto para el baño de otra jornada: 404, no se cuelga de ese baño');

// ===========================================================================
$titulo('4. El informe del turno no muestra los puntos de otro cliente');
$t2 = Prueba::uuid();
$pAj = Prueba::uuid();
$lote($tLeo, [
    Prueba::evento('turno_iniciado', $jAyer, null, ['turno_uuid' => $t2, 'turno' => 'noche', 'inicio_ms' => (time() - 80000) * 1000]),
    Prueba::evento('parada_agregada', $jAyer, null, ['sitio_id' => $ajeno, 'orden' => 2, 'parada_uuid' => $pAj]),
    Prueba::evento('servicio_registrado', $jAyer, null, ['servicio_uuid' => Prueba::uuid(), 'parada_orden' => 2, 'parada_uuid' => $pAj, 'turno_uuid' => $t2, 'tipo' => 'limpieza', 'numero' => '77', 'fotos' => []]),
    Prueba::evento('parada_cerrada', $jAyer, 2, ['cantidad_real' => 1, 'origen' => 'manual', 'turno_uuid' => $t2, 'parada_uuid' => $pAj]),
    Prueba::evento('servicio_registrado', $jAyer, null, ['servicio_uuid' => Prueba::uuid(), 'parada_orden' => 1, 'turno_uuid' => $t2, 'tipo' => 'limpieza', 'numero' => '5', 'fotos' => []]),
    Prueba::evento('parada_cerrada', $jAyer, 1, ['cantidad_real' => 1, 'origen' => 'manual', 'turno_uuid' => $t2]),
]);
$pdf = InformeTurno::pdf($t2);
$textos = implode("\n", array_map(static fn($m) => $m[1], (preg_match_all('/\((.*?)\) Tj/', $pdf, $mm, PREG_SET_ORDER) ? $mm : [])));
$ok(!str_contains($textos, 'Otra empresa') && !str_contains($textos, 'Ba' . "\xF1" . 'o 77') && str_contains($textos, 'Ba' . "\xF1" . 'o 5'),
    'el informe de Los Azules tiene su baño 5 y no el punto ni el baño de la otra empresa');
$d = InformeTurno::datos($t2);
$ok($d['banios'] === 1, 'y el total atendido es 1, no 2', (string) $d['banios']);

// ===========================================================================
$titulo('5. La certificación no lleva el motivo libre del chofer');
$lote($tLeo, [Prueba::evento('parada_no_ejecutada', $jHoy, 2, ['motivo' => 'no fui porque Pérez me mandó al obrador de otro cliente'])]);
Db::q("INSERT INTO parada_ejecucion (jornada_id, sitio_id, orden, cantidad_plan, estado, motivo, origen) VALUES (:j, :s, 3, 0, 'no_ejecutada', 'Camino cortado', 'manual')", [':j' => $jHoy, ':s' => $km0]);
Db::q("INSERT INTO parada_ejecucion (jornada_id, sitio_id, orden, cantidad_plan, estado, motivo, origen) VALUES (:j, :s, 4, 0, 'no_ejecutada', 'no fui porque Pérez me mandó al obrador de otro cliente', 'manual')", [':j' => $jHoy, ':s' => $km0]);
$motivos = array_column(array_filter(CertificacionMensual::armar($la, substr($hoy, 0, 7))['detalle'], static fn($x) => !$x['realizado']), 'motivo');
$ok(in_array('Camino cortado', $motivos, true) && in_array('otro motivo: consultá con CAMCA', $motivos, true) && !str_contains(implode(' ', $motivos), 'Pérez'),
    'los motivos de la lista van tal cual; el texto libre no', implode(' | ', $motivos));

// ===========================================================================
$titulo('6. El portal y la dirección armada a mano');
$acc = Cliente::crearAcceso($la, 'Obra Los Azules', 'obra@azules.test', null);
$tCli = Sesion::crear($acc['usuario_id'], 'cliente')['token'];
$cert = CertificacionMensual::emitir($la, substr($hoy, 0, 7), $sup['id']);
$r = Prueba::http('GET', '/api/v1/portal/certificacion/' . $cert['id'] . '?formato[]=pdf', null, $tCli);
$ok($r['estado'] === 200, '?formato[]= en el portal: la certificación en HTML, no un 500', 'HTTP ' . $r['estado']);

// ===========================================================================
$titulo('7. El PDF con imágenes enormes y filas larguísimas');
$ihdr = 'IHDR' . pack('NN', 20000, 20000) . "\x08\x02\x00\x00\x00";
$png = "\x89PNG\r\n\x1a\n" . pack('N', 13) . $ihdr . pack('N', crc32($ihdr)) . pack('N', 0) . 'IEND' . pack('N', crc32('IEND'));
$antes = memory_get_peak_usage();
$ok(Pdf::comoJpeg($png) === null && memory_get_peak_usage() - $antes < 50_000_000, 'una imagen de 20.000 × 20.000 de pocos bytes no se convierte (no se intenta abrir en memoria)');
$doc = new Pdf();
$doc->tabla([['titulo' => 'Punto', 'ancho' => 0.3], ['titulo' => 'Baños', 'ancho' => 0.7]],
            [['celdas' => ['Km 0', implode(', ', array_map(static fn($i) => 'B-' . str_pad((string) $i, 3, '0', STR_PAD_LEFT), range(1, 900)))]]], 7.5);
$salida = $doc->salida();
preg_match_all('/([\d.]+) ([\d.]+) Td/', $salida, $ys);
$ok(str_contains($salida, 'renglones m') && min(array_map('floatval', $ys[2])) >= 40, 'una fila más alta que la hoja se recorta, lo dice, y nada queda fuera del papel');

// ===========================================================================
$titulo('8. La importación de la app de Juli');
$otroSitio = (int) Db::col('SELECT id FROM sitio WHERE cliente_id <> :c ORDER BY id LIMIT 1', [':c' => $la]);
$campana2 = $campana;
$fila = static fn(string $foto) => [[
    'id' => 501, 'chofer' => 'Leo Prueba', 'patente' => 'AH649FI', 'fecha' => $hoy, 'turno' => 'Tarde', 'inicio' => $hoy . 'T18:00:00Z', 'combustible' => 0,
    'puntos_atendidos' => [['orden' => 1, 'tipo' => 'bano', 'ubicacion' => (string) $otroSitio, 'hora' => $hoy . 'T18:10:00Z', 'numero' => '6',
                            'foto_exterior' => $foto, 'foto_interior' => $foto]],
]];
$r1 = ImportarJuli::importar($fila('data:image/jpeg;base64,esto-no-es-base64!!'), $campana2);
$s6 = Db::una("SELECT su.uuid, s.cliente_id FROM servicio_unidad su JOIN parada_ejecucion pe ON pe.id = su.parada_id JOIN sitio s ON s.id = pe.sitio_id WHERE su.numero = '6'");
$ok($r1['turnos'] === 1 && (int) $s6['cliente_id'] === $la && isset($r1['al_sitio_de_la_campana'][(string) $otroSitio]),
    'un lugar escrito «' . $otroSitio . '» no es el sitio ' . $otroSitio . ' de otro cliente: va al de la campaña y se informa');
$ok($r1['fotos'] === 0, 'la primera corrida no pudo con las fotos');
$r2 = ImportarJuli::importar($fila('data:image/jpeg;base64,' . base64_encode($jpeg)), $campana2);
$ok($r2['ya_estaban'] === 1 && $r2['fotos'] === 2 && (int) Db::col("SELECT COUNT(*) FROM evidencia WHERE servicio_uuid = :s AND completa = 1", [':s' => $s6['uuid']]) === 2,
    'la siguiente corrida saltea el turno pero recupera sus dos fotos');

// ===========================================================================
$titulo('9. El consumo cuenta las cargas de los días con km');
$mes = substr($hoy, 0, 7);
$diaA = $mes . '-01'; $diaB = $mes . '-02';
Db::q("DELETE FROM carga_combustible"); Db::q("DELETE FROM odometro_lectura WHERE vehiculo_id = :v", [':v' => $v2]);
foreach ([[$diaA, 'inicio', 1000], [$diaA, 'fin', 1100]] as [$f, $m, $k]) {
    Db::q("INSERT INTO odometro_lectura (uuid, vehiculo_id, fecha, momento, km, estado, leido_utc, creado_utc) VALUES (UUID(), :v, :f, :m, :k, 'vigente', UTC_TIMESTAMP(), UTC_TIMESTAMP())",
          [':v' => $v2, ':f' => $f, ':m' => $m, ':k' => $k]);
}
foreach ([[$diaA, 10], [$diaB, 30]] as [$f, $l]) {
    Db::q("INSERT INTO carga_combustible (uuid, vehiculo_id, fecha, litros, estado, cargado_utc, creado_utc) VALUES (UUID(), :v, :f, :l, 'vigente', UTC_TIMESTAMP(), UTC_TIMESTAMP())",
          [':v' => $v2, ':f' => $f, ':l' => $l]);
}
$c = array_values(array_filter(PanelCampana::consumo($mes)['vehiculos'], static fn($x) => $x['vehiculo_id'] === $v2))[0] ?? null;
$ok($c !== null && $c['litros'] == 40 && $c['l100_declarados'] == 10.0, '40 L en el mes, pero 10 L/100 km: los 30 L de un día sin odómetro no se cuentan contra 100 km',
    json_encode($c === null ? null : array_intersect_key($c, array_flip(['litros', 'litros_con_km', 'km_declarados', 'l100_declarados']))));

// ===========================================================================
$titulo('10. Cancelar la campaña no borra lo que se pudo trabajar sin señal');
Asignacion::cancelarCampana($campana, 'Se suspendió la obra', $sup['id']);
$quedan = array_map('intval', array_column(Db::todas('SELECT id FROM jornada WHERE campana_id = :c ORDER BY fecha', [':c' => $campana]), 'id'));
$ok($quedan === [$jAnte, $jAyer, $jHoy], 'quedan anteayer (aunque no tenga nada del teléfono todavía), ayer y hoy; mañana se retira', json_encode($quedan));
$r = $lote($tLeo, [Prueba::evento('turno_iniciado', $jAnte, null, ['turno_uuid' => Prueba::uuid(), 'turno' => 'tarde', 'inicio_ms' => (time() - 2 * 86400) * 1000])]);
$ok(count($r['json']['datos']['aceptados'] ?? []) === 1, 'y lo que llega después de anteayer entra, en vez de rebotar para siempre');

$ok(Prueba::errores500() === 0, 'cero respuestas 500 del servidor', (string) Prueba::errores500());
Prueba::fin();
