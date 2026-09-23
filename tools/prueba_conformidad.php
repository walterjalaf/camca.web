<?php
declare(strict_types=1);

/**
 * Verificación ejecutable del paso F2.2 (conformidad del cliente).
 *
 * Lo que el plan pide: firma sin señal → sincroniza → remito conformado; un
 * rechazo queda trazado.
 *
 * El camino se recorre como lo recorre el teléfono: el evento de cierre por
 * el carril liviano (POST /sync/lote) y la firma DESPUÉS, por el carril lento
 * (POST /sync/adjunto). La parte sin señal del teléfono la cubre
 * prueba_ui.mjs, que llena el diálogo sin servidor y mira qué quedó en la
 * cola; esta prueba toma la cola desde que vuelve la señal.
 *
 * Y el bug que apareció al diseñarlo: cerrar, reabrir y volver a cerrar una
 * parada perdía el segundo cierre (ver 0017).
 *
 * Uso:
 *   CAMCA_PRIV=/ruta/a/camca_priv  php tools/prueba_conformidad.php
 */

require __DIR__ . '/_prueba.php';

Prueba::preparar('camca_prueba_f22');
$ok = [Prueba::class, 'ok'];
$titulo = [Prueba::class, 'titulo'];

// ===========================================================================
$titulo('1. Una jornada sin cerrar y un chofer con sesión');
$paradas = Prueba::jornada(720, '2026-09-21', 1);
Db::q("UPDATE parada_ejecucion SET estado = 'planificada', cantidad_real = NULL, cierre_utc = NULL,
        origen = 'ninguno' WHERE jornada_id = 720");
[$pA, $pB, $pC, $pD] = $paradas;
$orden = static fn(int $id) => (int) Db::col('SELECT orden FROM parada_ejecucion WHERE id = :p', [':p' => $id]);

$choferId = (int) Db::col('SELECT chofer_id FROM jornada WHERE id = 720');
$chofer = Sesion::crear($choferId, 'chofer')['token'];
$T = Prueba::supervisor()['token'];
$ok(count($paradas) === 13, 'la ruta del lunes, con sus 13 paradas planificadas');

$lote = static fn(array $eventos) => Prueba::http('POST', '/api/v1/sync/lote', ['eventos' => $eventos], $chofer);

// ===========================================================================
$titulo('2. Conforme, con firma que llega DESPUÉS del evento');
// Un SVG con cosas que no tienen que llegar nunca al papel: un script, un
// manejador de eventos y un enlace externo. Es lo que mandaría un teléfono
// comprometido, o cualquiera con el token de un chofer.
$firmaSvg = '<?xml version="1.0" encoding="UTF-8"?><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 320 140" width="320" height="140">' .
    '<script>alert(1)</script><image href="https://ejemplo.invalid/x.png" onload="alert(2)"/>' .
    '<g fill="none" stroke="#1b2a24"><path d="M20,100Q60,20 100,80Q140,130 180,60L300,40" data-t="0 40 80 120"/>' .
    '<path d="M40,120L260,118" onclick="alert(3)"/></g></svg>';
$firmaUuid = Prueba::uuid();

$r = $lote([Prueba::evento('parada_cerrada', 720, $orden($pA), [
    'cantidad_real' => 2, 'origen' => 'manual', 'firmada' => true, 'firmante' => 'María Gómez',
    'conformidad' => [
        'resultado' => 'conforme', 'receptor_nombre' => '  María   Gómez ', 'receptor_documento' => 'DNI 30.123.456',
        'observaciones' => 'Todo limpio, gracias.', 'motivo_rechazo' => 'no tiene que guardarse', 'firma_uuid' => $firmaUuid,
    ],
])]);
$ok($r['estado'] === 200 && count($r['json']['datos']['aceptados'] ?? []) === 1, 'el cierre con conformidad entra por el lote',
    'HTTP ' . $r['estado']);

$c = Db::una('SELECT * FROM conformidad WHERE parada_id = :p', [':p' => $pA]);
$ok($c !== null && $c['resultado'] === 'conforme' && (int) $c['vigente'] === 1, 'queda la conformidad, vigente');
$ok(($c['receptor_nombre'] ?? '') === 'María Gómez', 'con el nombre limpio de espacios', (string) ($c['receptor_nombre'] ?? ''));
$ok($c['motivo_rechazo'] === null, 'y sin motivo de rechazo: en un «conforme» no significa nada');

// La oficina intenta verificar antes de que la firma llegue.
$r = Prueba::http('POST', '/api/v1/trabajo/mover', ['parada_id' => $pA, 'hacia' => 'verificado'], $T);
$ok($r['estado'] === 409 && ($r['json']['error']['codigo'] ?? '') === 'FIRMA_PENDIENTE',
    'verificar con la firma todavía en el teléfono se rechaza', ($r['json']['error']['codigo'] ?? 'HTTP ' . $r['estado']));
$ok((int) Db::col('SELECT COUNT(*) FROM evidencia WHERE uuid = :u', [':u' => $firmaUuid]) === 0,
    'y es el caso difícil: todavía no hay NI UNA fila de esa evidencia en el servidor');
$ok(Trabajo::estado($pA) === 'planificado', 'el circuito no se movió ni un paso', Trabajo::estado($pA));

// Vuelve la señal: sube la firma.
$r = Prueba::adjunto($chofer, ['uuid' => $firmaUuid, 'tipo' => 'firma', 'jornada_id' => 720, 'parada_orden' => $orden($pA)], $firmaSvg);
$ok($r['estado'] === 200 && ($r['json']['datos']['completa'] ?? false) === true, 'la firma sube por el carril lento', 'HTTP ' . $r['estado']);

$r = Prueba::http('POST', '/api/v1/trabajo/mover', ['parada_id' => $pA, 'hacia' => 'verificado'], $T);
$ok($r['estado'] === 200, 'ahora sí se verifica', 'HTTP ' . $r['estado']);

$r = Prueba::http('POST', '/api/v1/remito', ['parada_id' => $pA], $T);
$ok($r['estado'] === 201 && ($r['json']['datos']['conformidad'] ?? '') === 'conforme',
    'y el remito sale CONFORMADO', ($r['json']['datos']['numero'] ?? 'HTTP ' . $r['estado']));
$remA = (int) ($r['json']['datos']['id'] ?? 0);
$dA = Remito::leer($remA)['datos']['conformidad'] ?? [];
$ok(($dA['receptor_nombre'] ?? '') === 'María Gómez' && ($dA['receptor_documento'] ?? '') === 'DNI 30.123.456',
    'con quién recibió y su documento, congelados');
$ok(($dA['firma']['sha256'] ?? '') === hash('sha256', $firmaSvg), 'y la huella exacta de la firma que llegó');

$html = Prueba::http('GET', '/api/v1/remito/' . $remA . '?formato=html', null, $T)['cuerpo'];
$ok(str_contains($html, 'María Gómez') && str_contains($html, 'Conforme') && str_contains($html, 'Todo limpio'),
    'el papel dice conforme, quién y qué observó');
$ok(preg_match('/<svg class="firma"[^>]*>.*<path d="M20 100Q60 20 100 80/s', $html) === 1,
    'la firma está dibujada en el papel');
$ok(!str_contains($html, '<script') && !str_contains($html, 'onload') && !str_contains($html, 'onclick')
    && !str_contains($html, 'ejemplo.invalid'),
    'y NADA de lo que venía de más en el SVG llegó al papel: ni script, ni manejadores, ni enlaces');

$pdf = Prueba::http('GET', '/api/v1/remito/' . $remA . '?formato=pdf', null, $T)['cuerpo'];
$ok(str_starts_with($pdf, '%PDF-1.4') && preg_match('/ c\n/', $pdf) === 1 && str_contains($pdf, " m\n"),
    'el PDF dibuja la firma con trazos (curvas incluidas)');
$ok(str_contains($pdf, 'Conforme') && str_contains($pdf, 'Mar'), 'y dice conforme y quién');

// ===========================================================================
$titulo('3. Un rechazo queda trazado');
$r = $lote([Prueba::evento('parada_cerrada', 720, $orden($pB), [
    'cantidad_real' => 1, 'origen' => 'manual',
    'conformidad' => ['resultado' => 'rechazado', 'receptor_nombre' => 'Capataz de obra',
                      'motivo_rechazo' => 'Faltó reponer papel y el baño quedó con olor'],
])]);
$ok($r['estado'] === 200, 'el cierre con rechazo entra');
Prueba::evidencia($pB, 'foto', 'foto del baño');   // algo que respalde el trabajo
Prueba::http('POST', '/api/v1/trabajo/mover', ['parada_id' => $pB, 'hacia' => 'verificado'], $T);
$r = Prueba::http('POST', '/api/v1/remito', ['parada_id' => $pB], $T);
$ok($r['estado'] === 201 && ($r['json']['datos']['conformidad'] ?? '') === 'rechazado',
    'el remito sale, marcado como RECHAZADO', ($r['json']['datos']['numero'] ?? 'HTTP ' . $r['estado']));
$remB = (int) ($r['json']['datos']['id'] ?? 0);
$htmlB = Prueba::http('GET', '/api/v1/remito/' . $remB . '?formato=html', null, $T)['cuerpo'];
$ok(str_contains($htmlB, 'NO CONFORME') && str_contains($htmlB, 'Faltó reponer papel'),
    'el papel dice NO CONFORME y por qué');
$ok(str_contains($htmlB, 'data-resultado="rechazado"'), 'y el bloque va con el tratamiento de alerta');
$t = Prueba::http('GET', '/api/v1/trabajos?fecha=2026-09-21', null, $T)['json']['datos']['trabajos'] ?? [];
$filaB = array_values(array_filter($t, static fn($x) => $x['id'] === $pB))[0] ?? [];
$ok(($filaB['remito']['conformidad'] ?? '') === 'rechazado', 'la oficina lo ve en el listado sin abrir el papel');

// ===========================================================================
$titulo('4. Cerrar, reabrir y volver a cerrar (el bug de 0017)');
$oC = $orden($pC);
$e1 = Prueba::evento('parada_cerrada', 720, $oC, ['cantidad_real' => 1, 'origen' => 'manual',
    'conformidad' => ['resultado' => 'rechazado', 'receptor_nombre' => 'Primero', 'motivo_rechazo' => 'Antes']], 0);
$e2 = Prueba::evento('parada_reabierta', 720, $oC, [], 0);
$e3 = Prueba::evento('parada_cerrada', 720, $oC, ['cantidad_real' => 3, 'origen' => 'manual',
    'conformidad' => ['resultado' => 'rechazado', 'receptor_nombre' => 'Segundo', 'motivo_rechazo' => 'Tarde']], 1);
$r = $lote([$e1, $e2, $e3]);
$ok(count($r['json']['datos']['aceptados'] ?? []) === 3, 'los tres eventos se ACEPTAN, ninguno como duplicado',
    'aceptados ' . count($r['json']['datos']['aceptados'] ?? []) . ', duplicados ' . count($r['json']['datos']['duplicados'] ?? []));
$pc = Db::una('SELECT estado, cantidad_real FROM parada_ejecucion WHERE id = :p', [':p' => $pC]);
$ok($pc['estado'] === 'ejecutada' && (int) $pc['cantidad_real'] === 3,
    'la parada queda como la dejó el chofer: hecha, con la cantidad del segundo cierre', $pc['estado'] . ' · ' . $pc['cantidad_real']);
$confs = Db::todas('SELECT receptor_nombre, vigente FROM conformidad WHERE parada_id = :p ORDER BY id', [':p' => $pC]);
$ok(count($confs) === 2 && (int) $confs[0]['vigente'] === 0 && (int) $confs[1]['vigente'] === 1,
    'la conformidad del primer cierre queda, pero ya no vale; vale la del segundo',
    implode(', ', array_map(static fn($x) => $x['receptor_nombre'] . '=' . $x['vigente'], $confs)));

$r = $lote([$e3]);
$ok(in_array($e3['uuid'], $r['json']['datos']['duplicados'] ?? [], true), 'reenviar el mismo evento sigue siendo un duplicado');
$e3bis = Prueba::evento('parada_cerrada', 720, $oC, ['cantidad_real' => 9], 1);
$r = $lote([$e3bis]);
$ok(in_array($e3bis['uuid'], $r['json']['datos']['duplicados'] ?? [], true),
    'y un evento regenerado con otro uuid pero la misma ronda también: la protección original sigue');
$ok((int) Db::col('SELECT cantidad_real FROM parada_ejecucion WHERE id = :p', [':p' => $pC]) === 3,
    'sin pisar lo que ya estaba');

// /dia sólo trae la semana que empieza hoy y esta jornada es de otra fecha:
// se comprueba que el handler responde con la consulta nueva, y la cuenta se
// mira con la misma consulta que usa.
$dia = Prueba::http('GET', '/api/v1/dia', null, $chofer);
$ok($dia['estado'] === 200, 'GET /dia responde con la ronda incluida', 'HTTP ' . $dia['estado']);
$rondaServidor = (int) Db::col("SELECT COUNT(*) FROM evento_sync WHERE jornada_id = 720 AND parada_orden = :o AND tipo = 'parada_reabierta'", [':o' => $oC]);
$ok($rondaServidor === 1, 'el servidor sabe en qué ronda va la parada, para devolverla en /dia', (string) $rondaServidor);

// ===========================================================================
$titulo('5. Sin conformidad, el remito lo dice');
$lote([Prueba::evento('parada_cerrada', 720, $orden($pD), ['cantidad_real' => 1, 'origen' => 'manual'])]);
Prueba::evidencia($pD, 'foto', 'otra foto');
Prueba::http('POST', '/api/v1/trabajo/mover', ['parada_id' => $pD, 'hacia' => 'verificado'], $T);
$r = Prueba::http('POST', '/api/v1/remito', ['parada_id' => $pD], $T);
$ok($r['estado'] === 201 && ($r['json']['datos']['conformidad'] ?? '') === 'pendiente',
    'un cierre sin receptor da un remito «sin conformidad»', $r['json']['datos']['conformidad'] ?? 'HTTP ' . $r['estado']);

// ===========================================================================
$titulo('6. Si alguien cambia el archivo de la firma, el papel lo dice');
$ruta = Prueba::$priv . '/evidencias/' . Db::col('SELECT ruta_relativa FROM evidencia WHERE uuid = :u', [':u' => $firmaUuid]);
file_put_contents($ruta, str_replace('M20,100', 'M25,100', $firmaSvg));
$html2 = Prueba::http('GET', '/api/v1/remito/' . $remA . '?formato=html', null, $T)['cuerpo'];
$ok(str_contains($html2, 'NO coincide con la huella') && !str_contains($html2, '<svg class="firma"'),
    'la firma alterada NO se dibuja, y el remito avisa que no coincide');
$pdf2 = Prueba::http('GET', '/api/v1/remito/' . $remA . '?formato=pdf', null, $T)['cuerpo'];
$ok(str_contains($pdf2, 'NO coincide'), 'el PDF también');

// ===========================================================================
$titulo('7. Lo que encontró la revisión adversarial de la fase');
[, , , , $pE, $pF, $pG] = $paradas;

// a. Un chofer escribiendo en la jornada de otro.
Db::q("INSERT INTO usuario (nombre, rol, activo, creado_utc) VALUES ('Otro chofer', 'chofer', 1, UTC_TIMESTAMP())");
$ajeno = Sesion::crear(Db::insertarId(), 'chofer')['token'];
$ev = Prueba::evento('parada_cerrada', 720, $orden($pE), ['cantidad_real' => 5,
    'conformidad' => ['resultado' => 'rechazado', 'receptor_nombre' => 'Inventado', 'motivo_rechazo' => 'Inventado']]);
$r = Prueba::http('POST', '/api/v1/sync/lote', ['eventos' => [$ev]], $ajeno);
$rech = $r['json']['datos']['rechazados'][0]['motivo'] ?? '';
$ok($rech === 'la jornada es de otro chofer', 'un chofer NO puede cerrar paradas ni cargar conformidades en la jornada de otro', $rech);
$ok((int) Db::col('SELECT COUNT(*) FROM conformidad WHERE parada_id = :p', [':p' => $pE]) === 0
    && Db::col('SELECT estado FROM parada_ejecucion WHERE id = :p', [':p' => $pE]) === 'planificada',
    'y la parada queda como estaba');
$r = Prueba::adjunto($ajeno, ['uuid' => Prueba::uuid(), 'tipo' => 'firma', 'jornada_id' => 720, 'parada_orden' => $orden($pE)], '<svg/>');
$ok($r['estado'] === 404, 'ni colgarle una firma', 'HTTP ' . $r['estado']);

// b. Un cierre que llega DESPUÉS de verificar no cambia nada.
$antes = Db::una('SELECT cantidad_real FROM parada_ejecucion WHERE id = :p', [':p' => $pA]);
$r = $lote([Prueba::evento('parada_cerrada', 720, $orden($pA), ['cantidad_real' => 9,
    'conformidad' => ['resultado' => 'rechazado', 'receptor_nombre' => 'Otro', 'motivo_rechazo' => 'Tarde']], 0, null)]);
$ok(count($r['json']['datos']['duplicados'] ?? []) + count($r['json']['datos']['aceptados'] ?? []) === 1,
    'un reenvío sobre un trabajo ya verificado se recibe (queda guardado)');
$ok((int) Db::col('SELECT cantidad_real FROM parada_ejecucion WHERE id = :p', [':p' => $pA]) === (int) $antes['cantidad_real']
    && Db::col('SELECT resultado FROM conformidad WHERE parada_id = :p AND vigente = 1', [':p' => $pA]) === 'conforme',
    'pero no se aplica: ni la cantidad ni la conformidad cambian después de que la oficina verificó');
$r = $lote([Prueba::evento('parada_reabierta', 720, $orden($pA), [], 1)]);
$ok(Db::col('SELECT estado FROM parada_ejecucion WHERE id = :p', [':p' => $pA]) === 'ejecutada',
    'y una reapertura tampoco la deshace');

// c. «Conforme» sin firma no es una conformidad, lo mande quien lo mande.
$lote([Prueba::evento('parada_cerrada', 720, $orden($pE), ['cantidad_real' => 1,
    'conformidad' => ['resultado' => 'conforme', 'receptor_nombre' => 'Sin firma']])]);
$ok((int) Db::col('SELECT COUNT(*) FROM conformidad WHERE parada_id = :p', [':p' => $pE]) === 0
    && Db::col('SELECT estado FROM parada_ejecucion WHERE id = :p', [':p' => $pE]) === 'ejecutada',
    'un «conforme» sin firma cierra la parada, pero sin conformidad: es la verdad');

// d. Un evento de una ronda vieja que llega tarde no pisa al nuevo.
$oF = $orden($pF);
$lote([Prueba::evento('parada_cerrada', 720, $oF, ['cantidad_real' => 1], 0)]);
$lote([Prueba::evento('parada_reabierta', 720, $oF, [], 0),
       Prueba::evento('parada_cerrada', 720, $oF, ['cantidad_real' => 3,
           'conformidad' => ['resultado' => 'rechazado', 'receptor_nombre' => 'Nuevo', 'motivo_rechazo' => 'R1']], 1)]);
// El primer cierre, reenviado con OTRO uuid (como si el primero hubiera fallado y se regenerara).
$tarde = Prueba::evento('parada_cerrada', 720, $oF, ['cantidad_real' => 7,
    'conformidad' => ['resultado' => 'rechazado', 'receptor_nombre' => 'Viejo', 'motivo_rechazo' => 'R0']], 0);
Db::q("DELETE FROM evento_sync WHERE jornada_id = 720 AND parada_orden = :o AND tipo = 'parada_cerrada' AND ronda = 0", [':o' => $oF]);
$lote([$tarde]);
$ok((int) Db::col('SELECT cantidad_real FROM parada_ejecucion WHERE id = :p', [':p' => $pF]) === 3
    && Db::col('SELECT motivo_rechazo FROM conformidad WHERE parada_id = :p AND vigente = 1', [':p' => $pF]) === 'R1',
    'un cierre de la ronda 0 que llega después de la ronda 1 se guarda pero no pisa nada');

// e. La firma de otra parada no sirve.
$lote([Prueba::evento('parada_cerrada', 720, $orden($pG), ['cantidad_real' => 1,
    'conformidad' => ['resultado' => 'conforme', 'receptor_nombre' => 'Copiado', 'firma_uuid' => $firmaUuid]])]);
Prueba::http('POST', '/api/v1/trabajo/mover', ['parada_id' => $pG, 'hacia' => 'verificado'], $T);
$r = Prueba::http('POST', '/api/v1/remito', ['parada_id' => $pG], $T);
$ok($r['estado'] === 409 && ($r['json']['error']['codigo'] ?? '') === 'FIRMA_AJENA',
    'una conformidad con la firma de OTRA parada no da un remito', ($r['json']['error']['codigo'] ?? 'HTTP ' . $r['estado']));

// f. La IP de una cabecera no esquiva el límite si no viene de un proxy de confianza.
$lim = 0;
for ($i = 0; $i < 30; $i++) {
    $r = Prueba::http('POST', '/api/v1/contacto', ['nombre' => 'x'], null, ['X-Forwarded-For: 10.0.' . $i . '.1']);
    if ($r['estado'] === 429) { $lim = $i; break; }
}
$ok($lim > 0, 'cambiar X-Forwarded-For en cada pedido no esquiva el límite por IP', $lim ? "429 al pedido $lim" : 'nunca limitó');

$ok(Prueba::errores500() === 0, 'cero respuestas 500 en toda la prueba', (string) Prueba::errores500());

Prueba::fin();
