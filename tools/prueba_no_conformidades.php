<?php
declare(strict_types=1);

/**
 * Verificación ejecutable del paso F4.3 (no conformidades y acciones
 * correctivas, ISO 14001 §10.2).
 *
 * Lo que el plan pide: el ciclo completo abierta → cerrada con evidencia. Se
 * recorre entero por HTTP, con cada atajo que un apurado intentaría: cerrar
 * sin verificar, verificar con acciones pendientes, dar una acción por
 * cumplida sin evidencia, conformarse con la corrección sin tocar la causa,
 * o cerrar la propia. Y la vuelta: una verificación «no eficaz» devuelve la NC
 * a tratamiento y pide otra correctiva.
 *
 * Uso:
 *   CAMCA_PRIV=/ruta/a/camca_priv  php tools/prueba_no_conformidades.php
 */

require __DIR__ . '/_prueba.php';

Prueba::preparar('camca_prueba_f43');
$ok = [Prueba::class, 'ok'];
$titulo = [Prueba::class, 'titulo'];
$A = Prueba::supervisor('direccion@camca.test', 'admin');
$S = Prueba::supervisor('coord@camca.test', 'supervisor');
$post = static fn(string $r, array $d, ?string $t = null) => Prueba::http('POST', '/api/v1/sga/' . $r, $d, $t ?? $S['token']);
$get = static fn(string $r, ?string $t = null) => Prueba::http('GET', '/api/v1/sga/' . $r, null, $t ?? $S['token']);
$codigo = static fn(array $r) => $r['json']['error']['codigo'] ?? ('HTTP ' . $r['estado']);
$estado = static fn(int $id) => Db::col('SELECT estado FROM sga_nc WHERE id = :i', [':i' => $id]);
$hoy = NoConformidad::hoy();
$en = static fn(int $n) => gmdate('Y-m-d', strtotime($hoy . ' 12:00:00 UTC') + $n * 86400);
$subir = static function (int $accionId, string $bytes, string $token): array {
    $ch = curl_init(Prueba::servidor() . '/api/v1/sga/nc/accion/' . $accionId . '/archivo');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => $bytes, CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Bearer ' . $token, 'Content-Type: application/octet-stream',
                               'X-Camca-Nombre: ' . rawurlencode('foto del camión.jpg')]]);
    $c = (string) curl_exec($ch);
    $e = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['estado' => $e, 'json' => json_decode($c, true)];
};

// ===========================================================================
$titulo('1. Abrir');
$r = $post('nc', ['origen' => 'ambiental', 'origen_ref' => 'jornada:906', 'titulo' => 'Jornada sin descarga en planta',
                  'descripcion' => 'La jornada del sábado no tiene descarga registrada y el plazo venció hace diez días.',
                  'gravedad' => 'mayor', 'responsable_id' => $S['id']]);
$nc = (int) ($r['json']['datos']['id'] ?? 0);
$ok($r['estado'] === 201 && ($r['json']['datos']['numero'] ?? '') === 'SGA-NC-000001', 'la coordinación abre la SGA-NC-000001 desde una alerta ambiental');
$ok($estado($nc) === 'abierta', 'nace abierta');
$ok($post('nc', ['origen' => 'inventado', 'titulo' => 'Algo raro', 'descripcion' => 'Una descripción larga'])['estado'] === 422
    && $post('nc', ['origen' => 'otro', 'titulo' => 'Algo', 'descripcion' => 'corta'])['estado'] === 422
    && $post('nc', ['origen' => 'otro', 'titulo' => 'Del futuro', 'descripcion' => 'Una descripción larga', 'detectada_fecha' => $en(3)])['estado'] === 422,
    'un origen inventado, sin descripción o detectada mañana: 422');

// ===========================================================================
$titulo('2. Los atajos que no existen');
$ok($codigo($post('nc/' . $nc . '/verificacion', [])) === 'TRANSICION_INVALIDA', 'no se envía a verificación sin haber analizado la causa');
$ok($post('nc/' . $nc . '/causa', ['causa' => 'porque sí'])['estado'] === 422, 'una «causa» de dos palabras no es un análisis');
$ok($post('nc/' . $nc . '/causa', ['causa' => 'El chofer del sábado no sabía que el manifiesto se entrega en la oficina el lunes.'])['estado'] === 200
    && $estado($nc) === 'en_tratamiento', 'con la causa escrita pasa a tratamiento');
$corr = (int) ($post('nc/' . $nc . '/accion', ['tipo' => 'correccion', 'descripcion' => 'Pedir el manifiesto a la planta y cargarlo', 'vence' => $en(2)])['json']['datos']['id'] ?? 0);
$ok($corr > 0, 'una corrección: resolver el efecto');
$ok($codigo($post('nc/' . $nc . '/verificacion', [])) === 'ACCIONES_PENDIENTES', 'con la acción pendiente no se envía a verificación');
$ok($post('nc/accion/' . $corr . '/cumplir', ['evidencia' => 'listo'])['estado'] === 422, 'una acción no se cumple con «listo»: sin evidencia no hay acción cumplida');
$ok($subir($corr, 'no soy una foto', $S['token'])['estado'] === 422, 'un archivo que no es PDF ni foto se rechaza');
$foto = "\xFF\xD8\xFF\xE0" . str_repeat('x', 200);
$r = $subir($corr, $foto, $S['token']);
$ok($r['estado'] === 200 && ($r['json']['datos']['sha256'] ?? '') === hash('sha256', $foto), 'la foto del manifiesto entra con su huella');
$ok($post('nc/accion/' . $corr . '/cumplir', ['evidencia' => 'Manifiesto OSSE-00991 cargado el ' . $hoy . '; foto adjunta.'])['estado'] === 200,
    'la corrección se cumple con su evidencia');
$ok($codigo($subir($corr, $foto . 'y', $S['token'])) === 'ACCION_CERRADA', 'cumplida, su evidencia ya no se cambia');
$r = Prueba::http('GET', '/api/v1/sga/nc/accion/' . $corr . '/archivo', null, $S['token']);
$ok($r['estado'] === 200 && $r['cuerpo'] === $foto && ($r['cabeceras']['content-type'] ?? '') === 'image/jpeg', 'y se baja idéntica, como foto');
$ok($codigo($post('nc/' . $nc . '/verificacion', [])) === 'SIN_CORRECTIVA', 'con sólo la corrección no alcanza: falta actuar sobre la causa');
$c1 = (int) ($post('nc/' . $nc . '/accion', ['tipo' => 'correctiva', 'descripcion' => 'Instructivo de fin de jornada en la cabina', 'vence' => $en(-1),
                                             'responsable_id' => $S['id']])['json']['datos']['id'] ?? 0);
$lista = $get('nc')['json']['datos']['no_conformidades'] ?? [];
$ok(($lista[0]['acciones_vencidas'] ?? 0) === 1, 'una acción que vencía ayer figura vencida en la lista');
$ok($post('nc/accion/' . $c1 . '/cumplir', ['evidencia' => 'IT-004 impreso y pegado en las tres cabinas; foto en la carpeta del SGA.'])['estado'] === 200,
    'la correctiva se cumple');
$descartable = (int) ($post('nc/' . $nc . '/accion', ['tipo' => 'correctiva', 'descripcion' => 'Charla con todos los choferes', 'vence' => $en(5)])['json']['datos']['id'] ?? 0);
$ok($post('nc/accion/' . $descartable . '/descartar', ['motivo' => 'Se cubre con el instructivo'])['estado'] === 200, 'otra se descarta con motivo');

// ===========================================================================
$titulo('3. Verificación de eficacia');
$ok($post('nc/' . $nc . '/verificacion', [])['estado'] === 200 && $estado($nc) === 'en_verificacion', 'sin pendientes y con una correctiva cumplida, pasa a verificación');
$ok($codigo($post('nc/' . $nc . '/accion', ['tipo' => 'correctiva', 'descripcion' => 'Una más', 'vence' => $en(5)])) === 'TRANSICION_INVALIDA',
    'en verificación no se agregan acciones');
$ok($post('nc/' . $nc . '/eficacia', ['eficaz' => true, 'verificacion' => 'Cuatro sábados seguidos con descarga en plazo.'])['estado'] === 403,
    'la coordinación no verifica la eficacia de lo que ella misma trató');
$ok($post('nc/' . $nc . '/eficacia', ['eficaz' => true, 'verificacion' => 'ok'], $A['token'])['estado'] === 422, 'la dirección tiene que decir cómo lo comprobó');
$r = $post('nc/' . $nc . '/eficacia', ['eficaz' => false, 'verificacion' => 'El sábado siguiente volvió a pasar: el instructivo no se lee.'], $A['token']);
$ok($r['estado'] === 200 && $estado($nc) === 'en_tratamiento', 'no fue eficaz: vuelve a tratamiento');
$ok($codigo($post('nc/' . $nc . '/verificacion', [])) === 'SIN_CORRECTIVA', 'y la correctiva que no alcanzó ya no cuenta: hace falta otra');
$ok(Db::col('SELECT descripcion FROM sga_nc_accion WHERE id = :i', [':i' => $c1]) === 'Instructivo de fin de jornada en la cabina'
    && (int) Db::col('SELECT sin_efecto FROM sga_nc_accion WHERE id = :i', [':i' => $c1]) === 1,
    'queda como historia, marcada «sin efecto», sin reescribir lo que se hizo');
$c2 = (int) ($post('nc/' . $nc . '/accion', ['tipo' => 'correctiva', 'descripcion' => 'La planilla de fin de jornada del teléfono pide el manifiesto', 'vence' => $en(10)])['json']['datos']['id'] ?? 0);
$post('nc/accion/' . $c2 . '/cumplir', ['evidencia' => 'Cambio publicado; la planilla no cierra sin el número.']);
$post('nc/' . $nc . '/verificacion', []);
$r = $post('nc/' . $nc . '/eficacia', ['eficaz' => true, 'verificacion' => 'Cuatro sábados seguidos con descarga en plazo (registro de disposición).'], $A['token']);
$ok($r['estado'] === 200 && $estado($nc) === 'cerrada', 'la segunda vez fue eficaz: la dirección la cierra');
$d = $get('nc/' . $nc)['json']['datos'] ?? [];
$ok(($d['cerro'] ?? '') !== '' && $d['eficaz'] === true && count($d['acciones'] ?? []) === 4 && ($d['acciones'][0]['archivo']['mime'] ?? '') === 'image/jpeg',
    'cerrada, con quién la cerró, las cuatro acciones y la foto de la evidencia');
$ok($codigo($post('nc/' . $nc . '/anular', ['motivo' => 'Ya no importa'], $A['token'])) === 'TRANSICION_INVALIDA', 'una cerrada no se anula');

// ===========================================================================
$titulo('4. La base sostiene las reglas');
foreach ([
    'una acción «cumplida» sin evidencia' => "UPDATE sga_nc_accion SET estado = 'cumplida', evidencia = NULL WHERE id = $descartable",
    'una NC «cerrada» sin verificación' => "UPDATE sga_nc SET verificacion = NULL WHERE id = $nc",
] as $que => $sql) {
    try { Db::q($sql); $ok(false, 'la base rechaza ' . $que); }
    catch (PDOException) { $ok(true, 'la base rechaza ' . $que . ', aun por SQL directo'); }
}

// ===========================================================================
$titulo('5. Numeración y anulación');
$n2 = (int) ($post('nc', ['origen' => 'reclamo', 'titulo' => 'Baño sin papel en obra', 'descripcion' => 'El cliente reclama que el baño 3 no tenía papel.'])['json']['datos']['id'] ?? 0);
$n3 = (int) ($post('nc', ['origen' => 'auditoria', 'titulo' => 'Registro sin firma', 'descripcion' => 'El registro de capacitación no tiene firma del instructor.'])['json']['datos']['id'] ?? 0);
$ok($post('nc/' . $n2 . '/anular', ['motivo' => 'Duplicada de otra'], $A['token'])['estado'] === 200 && $estado($n2) === 'anulada', 'la dirección anula una duplicada');
$ok(Db::col('SELECT numero FROM sga_nc WHERE id = :i', [':i' => $n3]) === 'SGA-NC-000003', 'la numeración sigue: la anulada conserva su número');
// Revisión de la Fase 4: una NC anulada con una acción pendiente la dejaba
// viva (y vencida) para siempre, y aceptaba evidencia nueva.
$accN3 = (int) ($post('nc/' . $n3 . '/accion', ['tipo' => 'correccion', 'descripcion' => 'Firmar el registro', 'vence' => $en(-2)])['json']['datos']['id'] ?? 0);
$post('nc/' . $n3 . '/anular', ['motivo' => 'Era de otro proceso'], $A['token']);
$acc = Db::una('SELECT estado, descartada_motivo FROM sga_nc_accion WHERE id = :i', [':i' => $accN3]);
$ok($acc['estado'] === 'descartada' && str_contains((string) $acc['descartada_motivo'], 'NC anulada'), 'anular una NC descarta sus acciones pendientes, con el motivo');
$ok(!array_filter($get('nc')['json']['datos']['no_conformidades'] ?? [], static fn($x) => $x['acciones_vencidas'] > 0 && $x['estado'] === 'anulada'),
    'y una anulada no suma «acciones vencidas»');
$ok($codigo($subir($accN3, $foto, $S['token'])) === 'ACCION_CERRADA', 'ni acepta evidencia nueva');
$serie = array_values(array_filter(Numerador::auditar(), static fn($s) => $s['tipo'] === 'SGA'))[0] ?? [];
$ok(($serie['emitidos'] ?? 0) === 3 && ($serie['huecos'] ?? ['x']) === [] && ($serie['repetidos'] ?? 1) === 0 && ($serie['contador_coherente'] ?? false),
    'el auditor de numeración ve la serie SGA-NC sin huecos ni repetidos', json_encode($serie));

// ===========================================================================
$titulo('6. Aislamiento y trazas');
$cli = (int) Db::col('SELECT id FROM cliente ORDER BY id LIMIT 1');
Db::q("INSERT INTO usuario (nombre, email, rol, cliente_id, activo, creado_utc) VALUES ('Cliente', 'cli@x.test', 'cliente', :c, 1, UTC_TIMESTAMP())", [':c' => $cli]);
$C = Sesion::crear(Db::insertarId(), 'cliente');
$ok($get('nc', $C['token'])['estado'] === 404 && $get('nc/' . $nc, $C['token'])['estado'] === 404, 'un cliente no ve las no conformidades: 404');
$acciones = array_column(Db::todas("SELECT accion FROM auditoria WHERE entidad IN ('sga_nc','sga_nc_accion') ORDER BY id"), 'accion');
foreach (['abierta', 'causa', 'alta', 'evidencia_archivo', 'cumplida', 'descartada', 'a_verificacion', 'no_eficaz', 'cerrada', 'anulada'] as $a) {
    $ok(in_array($a, $acciones, true), 'la auditoría tiene «' . $a . '»');
}
$ok(Auditoria::verificarCadena()['problemas'] === [], 'la cadena de auditoría verifica entera');
$ok(Prueba::errores500() === 0, 'cero respuestas 500 en toda la prueba', (string) Prueba::errores500());

Prueba::fin();
