<?php
declare(strict_types=1);

/**
 * El cierre del día llega al servidor. Paso FJ.2.
 *
 * El botón «Cerrar la jornada» de la app encolaba un evento `jornada_cerrada`
 * que sync/lote guardaba y no aplicaba, y nadie llamaba a POST /jornada/cerrar:
 * en uso real las jornadas quedaban «en curso» para siempre. Y aunque se
 * hubiera cerrado por HTTP, «cerrada_confirmada» no la alcanzaba nunca un día
 * cerrado sin señal, porque nadie miraba cuándo terminaba de subir la última
 * foto.
 *
 * Uso:
 *   npm run build
 *   CAMCA_PRIV=/ruta/a/camca_priv  php tools/prueba_cierre_jornada.php
 */

require __DIR__ . '/_prueba.php';

Prueba::preparar('camca_prueba_cierre');
$ok = [Prueba::class, 'ok'];
$titulo = [Prueba::class, 'titulo'];

// ===========================================================================
$titulo('1. Una jornada en curso, sin cerrar, y su chofer');
$paradas = Prueba::jornada(720, '2026-09-21', 1);
Db::q("UPDATE jornada SET estado = 'en_curso', cerrada_utc = NULL WHERE id = 720");
Db::q("UPDATE parada_ejecucion SET estado = 'planificada', cantidad_real = NULL, cierre_utc = NULL, origen = 'ninguno' WHERE jornada_id = 720");
$choferId = (int) Db::col('SELECT chofer_id FROM jornada WHERE id = 720');
$chofer = Sesion::crear($choferId, 'chofer')['token'];
$ordenes = array_map(static fn($id) => (int) Db::col('SELECT orden FROM parada_ejecucion WHERE id = :p', [':p' => $id]), $paradas);
$ok(count($ordenes) === 13, 'la ruta del lunes, con sus 13 paradas sin resolver');

$lote = static fn(array $eventos, ?string $t = null) => Prueba::http('POST', '/api/v1/sync/lote', ['eventos' => $eventos], $t ?? $chofer);
$estado = static fn(int $j = 720) => (string) Db::col('SELECT estado FROM jornada WHERE id = :j', [':j' => $j]);
$eslabones = static fn(string $accion, int $j = 720) => (int) Db::col(
    "SELECT COUNT(*) FROM auditoria WHERE entidad = 'jornada' AND entidad_id = :j AND accion = :a", [':j' => $j, ':a' => $accion]);

// ===========================================================================
$titulo('2. Cerrar con paradas sin resolver');
$cierre1 = Prueba::evento('jornada_cerrada', 720, null, ['fecha' => '2026-09-21']);
$r = $lote([$cierre1]);
$rech = $r['json']['datos']['rechazados'][0] ?? [];
$ok(($rech['codigo'] ?? '') === 'PARADAS_SIN_RESOLVER' && str_contains((string) ($rech['motivo'] ?? ''), '13 paradas'),
    'se rechaza diciendo por qué', (string) ($rech['motivo'] ?? 'HTTP ' . $r['estado']));
$ok(!in_array($cierre1['uuid'], $r['json']['datos']['confirmados'] ?? [], true),
    'y no se confirma: el teléfono lo deja en su cola para reintentar');
$ok((int) Db::col('SELECT COUNT(*) FROM evento_sync WHERE uuid = :u', [':u' => $cierre1['uuid']]) === 0,
    'el servidor no se lo guardó: cuando se reintente, entra');
$ok($estado() === 'en_curso', 'la jornada sigue en curso', $estado());

// ===========================================================================
$titulo('3. Las paradas y el cierre en el mismo lote, con una foto sin subir');
// Una foto empezada y sin terminar: el caso normal de un cierre sin señal.
$foto = "\xFF\xD8\xFF\xE0" . random_bytes(1996);
$fotoUuid = Prueba::uuid();
$metaFoto = ['uuid' => $fotoUuid, 'tipo' => 'foto', 'jornada_id' => 720, 'parada_orden' => $ordenes[0],
             'bytes' => strlen($foto), 'sha256' => hash('sha256', $foto)];
$r = Prueba::adjunto($chofer, $metaFoto, substr($foto, 0, 1000));
$ok(($r['json']['datos']['completa'] ?? null) === false, 'la mitad de una foto llegó', 'offset ' . ($r['json']['datos']['offset'] ?? '?'));

$eventos = [];
foreach ($ordenes as $i => $o) {
    $eventos[] = $i === 12
        ? Prueba::evento('parada_no_ejecutada', 720, $o, ['motivo' => 'portón cerrado'])
        : Prueba::evento('parada_cerrada', 720, $o, ['cantidad_real' => 2, 'origen' => 'manual']);
}
$eventos[] = $cierre1;   // el MISMO uuid que se rechazó: el teléfono lo reintenta
$r = $lote($eventos);
$conf = $r['json']['datos']['confirmados'] ?? [];
$ok(count($conf) === 14 && ($r['json']['datos']['rechazados'] ?? []) === [],
    'las 13 paradas y el cierre se aceptan', count($conf) . ' confirmados');
$ok($estado() === 'cerrada', 'la jornada queda CERRADA, todavía no confirmada: falta subir una foto', $estado());
$ok($eslabones('cerrada') === 1, 'con un eslabón de auditoría', (string) $eslabones('cerrada'));
$aud = json_decode((string) Db::col("SELECT contenido FROM auditoria WHERE entidad = 'jornada' AND entidad_id = 720 AND accion = 'cerrada'"), true);
$ok(($aud['datos']['origen'] ?? '') === 'telefono' && (int) ($aud['datos']['evidencias_pendientes'] ?? -1) === 1,
    'que dice que vino del teléfono y que faltaba una evidencia');
$cerradaUtc = (string) Db::col('SELECT cerrada_utc FROM jornada WHERE id = 720');
$ok($cerradaUtc === (string) Db::col('SELECT ocurrido_utc FROM evento_sync WHERE uuid = :u', [':u' => $cierre1['uuid']]),
    'la hora de cierre es la del teléfono, no la de llegada', $cerradaUtc);

// ===========================================================================
$titulo('4. Reenvíos y un segundo toque');
for ($i = 0; $i < 3; $i++) $r = $lote($eventos);
$ok(count($r['json']['datos']['duplicados'] ?? []) === 14, 'el mismo lote tres veces: todo duplicado');
$cierre2 = Prueba::evento('jornada_cerrada', 720, null, ['fecha' => '2026-09-21']);
$r = $lote([$cierre2]);
$ok(in_array($cierre2['uuid'], $r['json']['datos']['aceptados'] ?? [], true),
    'un segundo cierre (otro uuid, el chofer tocó dos veces) se acepta');
$ok($eslabones('cerrada') === 1 && $estado() === 'cerrada', 'pero no cambia nada ni deja otro eslabón', $eslabones('cerrada') . ' eslabón');

// ===========================================================================
$titulo('5. Sube la última foto');
$r = Prueba::adjunto($chofer, $metaFoto + ['offset' => 1000], substr($foto, 1000));
$ok(($r['json']['datos']['completa'] ?? null) === true, 'la foto termina de subir');
$ok($estado() === 'cerrada_confirmada', 'y la jornada pasa sola a CONFIRMADA', $estado());
$ok($eslabones('confirmada') === 1, 'con su eslabón', (string) $eslabones('confirmada'));
$r = $lote([Prueba::evento('jornada_cerrada', 720, null, [])]);
$ok($estado() === 'cerrada_confirmada' && $eslabones('cerrada') === 1,
    'un cierre que llega tarde no la mueve de confirmada');

// ===========================================================================
$titulo('6. Otro chofer');
Db::q("INSERT INTO usuario (nombre, rol, activo, creado_utc) VALUES ('Otro chofer', 'chofer', 1, UTC_TIMESTAMP())");
$ajeno = Sesion::crear(Db::insertarId(), 'chofer')['token'];
$paradas2 = Prueba::jornada(721, '2026-09-22', 2);
Db::q("UPDATE jornada SET estado = 'en_curso', cerrada_utc = NULL WHERE id = 721");
$r = $lote([Prueba::evento('jornada_cerrada', 721, null, [])], $ajeno);
$ok(($r['json']['datos']['rechazados'][0]['motivo'] ?? '') === 'la jornada es de otro chofer',
    'no puede cerrar la jornada de otro', (string) ($r['json']['datos']['rechazados'][0]['motivo'] ?? ''));
$ok($estado(721) === 'en_curso', 'que sigue en curso');
$r = Prueba::http('POST', '/api/v1/jornada/cerrar', ['jornada_id' => 721], $ajeno);
$ok($r['estado'] === 404, 'y por HTTP le da 404, como si no existiera', 'HTTP ' . $r['estado']);

// ===========================================================================
$titulo('7. El cierre por HTTP pasa por el mismo lugar');
$chofer2 = Sesion::crear((int) Db::col('SELECT chofer_id FROM jornada WHERE id = 721'), 'chofer')['token'];
Db::q("UPDATE parada_ejecucion SET estado = 'planificada' WHERE jornada_id = 721 AND orden = 1");
$r = Prueba::http('POST', '/api/v1/jornada/cerrar', ['jornada_id' => 721], $chofer2);
$ok($r['estado'] === 409 && ($r['json']['error']['codigo'] ?? '') === 'PARADAS_SIN_RESOLVER',
    'con una parada sin resolver: 409', ($r['json']['error']['mensaje'] ?? 'HTTP ' . $r['estado']));
Db::q("UPDATE parada_ejecucion SET estado = 'ejecutada' WHERE jornada_id = 721 AND orden = 1");
$r = Prueba::http('POST', '/api/v1/jornada/cerrar', ['jornada_id' => 721], $chofer2);
$ok($r['estado'] === 200 && ($r['json']['datos']['estado'] ?? '') === 'cerrada_confirmada',
    'resuelta, cierra y confirma (no faltan fotos)', (string) ($r['json']['datos']['estado'] ?? ''));
$r = Prueba::http('POST', '/api/v1/jornada/cerrar', ['jornada_id' => 721], $chofer2);
$ok($r['estado'] === 200 && $eslabones('cerrada', 721) === 1, 'dos veces: un solo eslabón', (string) $eslabones('cerrada', 721));

$ok(Prueba::errores500() === 0, 'cero respuestas 500 en toda la prueba', (string) Prueba::errores500());

Prueba::fin();
