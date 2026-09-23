<?php
declare(strict_types=1);

/**
 * Verificación ejecutable del paso F2.3 (certificación).
 *
 * Lo que el plan pide: alterar un byte de un remito viejo rompe la cadena y el
 * verificador lo señala EXACTAMENTE.
 *
 * Se prueba contra los ataques en orden de sofisticación, porque el primero
 * lo detecta cualquier hash y el que importa es el último:
 *
 *   1. alguien cambia un byte del contenido;
 *   2. lo cambia Y recalcula todas las huellas del remito y de su eslabón;
 *   3. borra el eslabón entero;
 *   4. «desanula» un remito en la base;
 *   5. firma con su propia clave, que agregó a la base.
 *
 * Y lo que hace que la certificación no sea un adorno: sin clave no hay
 * certificado, y sin conformidad del cliente no hay nada que certificar.
 *
 * Uso:
 *   CAMCA_PRIV=/ruta/a/camca_priv  php -d extension=sodium tools/prueba_certificacion.php
 */

require __DIR__ . '/_prueba.php';

if (!function_exists('sodium_crypto_sign_keypair')) {
    fwrite(STDERR, "Esta prueba necesita la extensión sodium. Probá:  php -d extension=sodium tools/prueba_certificacion.php\n");
    exit(1);
}

Prueba::preparar('camca_prueba_f23');
$ok = [Prueba::class, 'ok'];
$titulo = [Prueba::class, 'titulo'];

// ===========================================================================
$titulo('1. Una clave de firma y una jornada con conformidades');
$publica = Prueba::clave(true);
Firma::reiniciar();
$ok(Firma::alg() === 'ed25519', 'con la clave en camca_priv/ el servidor firma con Ed25519', Firma::alg() . ' · ' . Firma::claveId());

$paradas = Prueba::jornada(730, '2026-09-21', 1);
$T = Prueba::supervisor()['token'];

// Conformidades como las deja el sync (F2.2): 4 conformes con firma, 1
// rechazada, 1 sin receptor.
$conf = static function (int $p, string $resultado, bool $conFirma) {
    $firma = $conFirma ? Prueba::evidencia($p, 'firma',
        '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 300 120"><path d="M10,90Q80,10 150,70L290,40"/></svg>') : null;
    Db::q("INSERT INTO conformidad (parada_id, jornada_id, evento_uuid, resultado, receptor_nombre, motivo_rechazo,
                                    firma_uuid, vigente, ocurrido_utc, recibido_utc)
           VALUES (:p, 730, UUID(), :r, 'Receptor de prueba', :m, :f, 1, '2026-09-21 13:00:00', UTC_TIMESTAMP())",
          [':p' => $p, ':r' => $resultado, ':m' => $resultado === 'rechazado' ? 'Quedó sucio' : null,
           ':f' => $firma['uuid'] ?? null]);
};
foreach ([0, 1, 2, 3] as $i) $conf($paradas[$i], 'conforme', true);
$conf($paradas[4], 'rechazado', false);
// $paradas[5]: sin conformidad.

$remitos = [];
foreach (array_slice($paradas, 0, 6) as $p) {
    Prueba::http('POST', '/api/v1/trabajo/mover', ['parada_id' => $p, 'hacia' => 'verificado'], $T);
    $r = Prueba::http('POST', '/api/v1/remito', ['parada_id' => $p], $T);
    $remitos[$p] = $r['json']['datos'] ?? [];
}
$ok(count(array_filter($remitos, static fn($x) => ($x['firma_alg'] ?? '') === 'ed25519')) === 6,
    'los 6 remitos salen firmados', implode(',', array_map(static fn($x) => $x['numero'] ?? '?', $remitos)));
$primero = $remitos[$paradas[0]];
$ok(preg_match('/^[0-9A-HJKMNP-TV-Z]{5}-[0-9A-HJKMNP-TV-Z]{5}$/', (string) ($primero['codigo'] ?? '')) === 1,
    'cada uno con su código de verificación, sin letras que se confunden', (string) ($primero['codigo'] ?? ''));

// ===========================================================================
$titulo('2. La cadena entera verifica');
$v = Certificacion::verificarCadena();
$ok($v['eslabones'] === 6 && $v['firmados'] === 6, 'seis eslabones, seis firmas válidas', $v['eslabones'] . '/' . $v['firmados']);
$ok($v['problemas'] === [], 'ningún problema', implode(' | ', array_column($v['problemas'], 'detalle')));

// Un tercero, con SÓLO la clave pública y el eslabón, puede verificar la firma.
$e1 = Db::una("SELECT hash, firma FROM remito_eslabon ORDER BY id LIMIT 1");
$ok(sodium_crypto_sign_verify_detached(base64_decode($e1['firma']), 'CAMCA-REMITO-1|' . $e1['hash'], base64_decode($publica)),
    'un tercero verifica la firma con sólo la clave pública, sin nuestro código');

exec(Prueba::php() . ' ' . escapeshellarg(Prueba::$api . '/cli/verificar_cadena.php') . ' 2>&1', $salida, $codigo);
$ok($codigo === 0 && str_contains(implode("\n", $salida), 'Todo coincide'), 'el verificador de línea de comandos dice que todo coincide',
    'código ' . $codigo);

// ===========================================================================
$titulo('3. Certificar: sólo lo que el cliente conformó');
$r = Prueba::http('POST', '/api/v1/trabajo/mover', ['parada_id' => $paradas[0], 'hacia' => 'certificado'], $T);
$ok($r['estado'] === 200, 'un trabajo con remito conforme y firmado se certifica', 'HTTP ' . $r['estado'] . ' ' . substr($r['cuerpo'], 0, 120));
$r = Prueba::http('POST', '/api/v1/trabajo/mover', ['parada_id' => $paradas[4], 'hacia' => 'certificado'], $T);
$ok($r['estado'] === 409 && ($r['json']['error']['codigo'] ?? '') === 'SIN_CONFORMIDAD',
    'uno rechazado por el cliente, no', ($r['json']['error']['codigo'] ?? 'HTTP ' . $r['estado']));
$r = Prueba::http('POST', '/api/v1/trabajo/mover', ['parada_id' => $paradas[5], 'hacia' => 'certificado'], $T);
$ok($r['estado'] === 409 && ($r['json']['error']['codigo'] ?? '') === 'SIN_CONFORMIDAD',
    'ni uno sin conformidad', ($r['json']['error']['codigo'] ?? 'HTTP ' . $r['estado']));

$h0 = Prueba::http('GET', '/api/v1/remito/' . $primero['id'] . '?formato=html', null, $T)['cuerpo'];
$ok(str_contains($h0, 'Remito certificado') && str_contains($h0, 'Ed25519') && str_contains($h0, (string) $primero['codigo']),
    'el papel del conforme dice «Remito certificado», con el algoritmo y el código');
$h4 = Prueba::http('GET', '/api/v1/remito/' . $remitos[$paradas[4]]['id'] . '?formato=html', null, $T)['cuerpo'];
$ok(str_contains($h4, 'Firmado digitalmente') && str_contains($h4, 'NO estuvo conforme') && !str_contains($h4, 'Remito certificado'),
    'el del rechazado dice que está firmado, pero que NO certifica conformidad');

$r = Prueba::http('POST', '/api/v1/remito?accion=anular', ['remito_id' => $primero['id'], 'motivo' => 'Probar'], $T);
$ok($r['estado'] === 409 && ($r['json']['error']['codigo'] ?? '') === 'REMITO_CERTIFICADO',
    'un remito certificado no se anula con un botón', ($r['json']['error']['codigo'] ?? 'HTTP ' . $r['estado']));

$r = Prueba::http('POST', '/api/v1/trabajo/mover', ['parada_id' => $paradas[4], 'hacia' => 'ejecutado', 'motivo' => 'Revisar'], $T);
$ok($r['estado'] === 409 && ($r['json']['error']['codigo'] ?? '') === 'REMITO_VIVO',
    'un trabajo con remito vivo no vuelve atrás sin anular el papel antes', ($r['json']['error']['codigo'] ?? 'HTTP ' . $r['estado']));
$remRech = (int) $remitos[$paradas[4]]['id'];
$r = Prueba::http('POST', '/api/v1/remito?accion=anular', ['remito_id' => $remRech, 'motivo' => 'El cliente lo rechazó; se rehace'], $T);
$ok($r['estado'] === 200, 'el remito rechazado se anula');
$r = Prueba::http('POST', '/api/v1/trabajo/mover', ['parada_id' => $paradas[4], 'hacia' => 'ejecutado', 'motivo' => 'Revisar'], $T);
$ok($r['estado'] === 200, 'y recién ahí el trabajo vuelve atrás');
$v = Certificacion::verificarCadena();
$ok($v['eslabones'] === 7 && $v['problemas'] === [], 'la anulación es un eslabón más, y la cadena sigue entera', $v['eslabones'] . ' eslabones');

// ===========================================================================
$titulo('4. Ataque 1: un byte del contenido de un remito viejo');
$dos = Db::una("SELECT id, numero, datos_json FROM remito WHERE numero = 'REM-A-000002'");
$alterado = preg_replace('/"cantidad":(\d)/', '"cantidad":9', (string) $dos['datos_json'], 1);
$ok($alterado !== $dos['datos_json'], 'se cambia la cantidad del REM-A-000002: un solo byte');
Db::q('UPDATE remito SET datos_json = :d WHERE id = :id', [':d' => $alterado, ':id' => $dos['id']]);

$v = Certificacion::verificarCadena();
$ok(count($v['problemas']) === 1, 'el verificador encuentra exactamente UN problema', (string) count($v['problemas']));
$p = $v['problemas'][0] ?? [];
$ok(($p['remito'] ?? '') === 'REM-A-000002' && ($p['codigo'] ?? '') === 'remito_alterado',
    'y lo señala exactamente: el REM-A-000002, su contenido', ($p['detalle'] ?? ''));
unset($salida);
exec(Prueba::php() . ' ' . escapeshellarg(Prueba::$api . '/cli/verificar_cadena.php') . ' 2>&1', $salida, $codigo);
$ok($codigo === 1 && str_contains(implode("\n", $salida), 'REM-A-000002'), 'el de línea de comandos sale con error y lo nombra',
    'código ' . $codigo);
$hAlt = Prueba::http('GET', '/api/v1/remito/' . $dos['id'] . '?formato=html', null, $T)['cuerpo'];
$ok(str_contains($hAlt, 'NO verifica'), 'y el propio papel avisa que no verifica');
$r = Prueba::http('POST', '/api/v1/trabajo/mover', ['parada_id' => $paradas[1], 'hacia' => 'certificado'], $T);
$ok($r['estado'] === 409 && ($r['json']['error']['codigo'] ?? '') === 'REMITO_NO_VERIFICA',
    'un remito alterado no se puede certificar', ($r['json']['error']['codigo'] ?? 'HTTP ' . $r['estado']));
Db::q('UPDATE remito SET datos_json = :d WHERE id = :id', [':d' => $dos['datos_json'], ':id' => $dos['id']]);
$ok(Certificacion::verificarCadena()['problemas'] === [], 'restaurado el byte, vuelve a verificar');

// ===========================================================================
$titulo('5. Ataque 2: cambiar el contenido Y recalcular todas las huellas');
// Lo que haría alguien que leyó este código: cambia el contenido, recalcula
// la huella del remito, reescribe lo que su eslabón afirma y recalcula la
// huella del eslabón. Lo único que no puede rehacer es la firma.
$sha = hash('sha256', $alterado);
Db::q('UPDATE remito SET datos_json = :d, datos_sha = :s WHERE id = :id', [':d' => $alterado, ':s' => $sha, ':id' => $dos['id']]);
$e2 = Db::una("SELECT id, contenido, hash_prev, hash FROM remito_eslabon WHERE remito_id = :r AND tipo = 'emision'", [':r' => $dos['id']]);
$c2 = json_decode($e2['contenido'], true);
$c2['datos_sha'] = $sha;
$c2c = Hash::canonical($c2);
$h2 = hash('sha256', $e2['hash_prev'] . '|' . $c2c);
Db::q('UPDATE remito_eslabon SET contenido = :c, hash = :h WHERE id = :id', [':c' => $c2c, ':h' => $h2, ':id' => $e2['id']]);

$v = Certificacion::verificarCadena();
$codigos = array_map(static fn($x) => ($x['remito'] ?? '') . ':' . $x['codigo'], $v['problemas']);
$ok(in_array('REM-A-000002:firma_invalida', $codigos, true),
    'la firma del eslabón del REM-A-000002 ya no corresponde', implode(', ', $codigos));
$ok(in_array('REM-A-000003:cadena_cortada', $codigos, true),
    'y el eslabón siguiente, el del REM-A-000003, sigue apuntando a la huella vieja: la cadena se corta AHÍ');
$ok(!in_array('REM-A-000002:remito_alterado', $codigos, true),
    'el contenido «cuadra» con su eslabón, que es justo lo que el atacante quería, y aun así se detecta');
Db::q('UPDATE remito SET datos_json = :d, datos_sha = :s WHERE id = :id',
      [':d' => $dos['datos_json'], ':s' => hash('sha256', $dos['datos_json']), ':id' => $dos['id']]);
Db::q('UPDATE remito_eslabon SET contenido = :c, hash = :h WHERE id = :id', [':c' => $e2['contenido'], ':h' => $e2['hash'], ':id' => $e2['id']]);
$ok(Certificacion::verificarCadena()['problemas'] === [], 'restaurado, verifica');

// ===========================================================================
$titulo('6. Ataque 3: borrar un eslabón entero');
$cuatro = (int) Db::col("SELECT id FROM remito WHERE numero = 'REM-A-000004'");
$e4 = Db::una("SELECT * FROM remito_eslabon WHERE remito_id = :r", [':r' => $cuatro]);
Db::q('DELETE FROM remito_eslabon WHERE id = :id', [':id' => $e4['id']]);
$codigos = array_map(static fn($x) => ($x['remito'] ?? '') . ':' . $x['codigo'], Certificacion::verificarCadena()['problemas']);
$ok(in_array('REM-A-000004:sin_eslabon', $codigos, true), 'el REM-A-000004 aparece fuera de la cadena', implode(', ', $codigos));
$ok(in_array('REM-A-000005:cadena_cortada', $codigos, true), 'y el corte se ve en el eslabón siguiente');
$cols = array_keys($e4);
Db::q('INSERT INTO remito_eslabon (' . implode(',', $cols) . ') VALUES (' . implode(',', array_map(static fn($c) => ':' . $c, $cols)) . ')',
      array_combine(array_map(static fn($c) => ':' . $c, $cols), array_values($e4)));
$ok(Certificacion::verificarCadena()['problemas'] === [], 'restaurado, verifica');

// ===========================================================================
$titulo('7. Ataque 4: «desanular» un remito en la base');
Db::q("UPDATE remito SET estado = 'emitido', anulado_utc = NULL, anulado_motivo = NULL, unico_activo = :v WHERE id = :id",
      [':v' => 'REM-' . $paradas[4], ':id' => $remRech]);
$codigos = array_map(static fn($x) => $x['codigo'], Certificacion::verificarCadena()['problemas']);
$ok(in_array('anulacion_deshecha', $codigos, true), 'la anulación no se puede borrar: su eslabón sigue ahí y lo dice', implode(', ', $codigos));
$vr = Certificacion::verificarRemito($remRech);
$ok(!$vr['valido'], 'y el remito, mirado solo, tampoco verifica');
Db::q("UPDATE remito SET estado = 'anulado', anulado_utc = (SELECT JSON_UNQUOTE(JSON_EXTRACT(contenido, '$.anulado_utc')) FROM remito_eslabon WHERE remito_id = :r AND tipo = 'anulacion'),
       anulado_motivo = 'El cliente lo rechazó; se rehace', unico_activo = NULL WHERE id = :id", [':r' => $remRech, ':id' => $remRech]);
$ok(Certificacion::verificarCadena()['problemas'] === [], 'restaurado, verifica');

// ===========================================================================
$titulo('8. Ataque 5: firmar con una clave propia');
$intruso = sodium_crypto_sign_keypair();
$pubIntruso = sodium_crypto_sign_publickey($intruso);
$idIntruso = substr(hash('sha256', $pubIntruso), 0, 16);
// Se registra en la tabla de claves, que es lo que haría quien tiene la base.
Db::q("INSERT INTO firma_clave (clave_id, algoritmo, publica, creada_utc) VALUES (:i, 'ed25519', :p, UTC_TIMESTAMP())",
      [':i' => $idIntruso, ':p' => base64_encode($pubIntruso)]);
$e3 = Db::una("SELECT e.* FROM remito_eslabon e JOIN remito r ON r.id = e.remito_id WHERE r.numero = 'REM-A-000003' AND e.tipo = 'emision'");
$firmaIntrusa = base64_encode(sodium_crypto_sign_detached('CAMCA-REMITO-1|' . $e3['hash'], sodium_crypto_sign_secretkey($intruso)));
Db::q('UPDATE remito_eslabon SET firma = :f, clave_id = :k WHERE id = :id', [':f' => $firmaIntrusa, ':k' => $idIntruso, ':id' => $e3['id']]);
$v = Certificacion::verificarCadena();
$codigos = array_map(static fn($x) => ($x['remito'] ?? '') . ':' . $x['codigo'], $v['problemas']);
$ok(in_array('REM-A-000003:clave_desconocida', $codigos, true),
    'una firma matemáticamente válida con una clave que NO es de confianza se señala', implode(', ', $codigos));
$ok($v['firmados'] === 6, 'y no se cuenta como firmada', $v['firmados'] . ' firmas de confianza');
Db::q('UPDATE remito_eslabon SET firma = :f, clave_id = :k WHERE id = :id', [':f' => $e3['firma'], ':k' => $e3['clave_id'], ':id' => $e3['id']]);

// El código del QR también está protegido.
$codOrig = Db::col('SELECT codigo_verificacion FROM remito WHERE id = :id', [':id' => $primero['id']]);
Db::q("UPDATE remito SET codigo_verificacion = 'AAAAAAAAAA' WHERE id = :id", [':id' => $primero['id']]);
$v = Certificacion::verificarCadena();
$ok(($v['problemas'][0]['remito'] ?? '') === 'REM-A-000001' && str_contains($v['problemas'][0]['detalle'] ?? '', 'código de verificación'),
    'cambiar el código de verificación de un remito también rompe la cadena, y se dice cuál', $v['problemas'][0]['detalle'] ?? '');
Db::q('UPDATE remito SET codigo_verificacion = :c WHERE id = :id', [':c' => $codOrig, ':id' => $primero['id']]);
$ok(Certificacion::verificarCadena()['problemas'] === [], 'restaurado, verifica');

// ===========================================================================
$titulo('9. Sin clave no hay certificado');
Prueba::clave(false);
$p7 = $paradas[6];
$conf($p7, 'conforme', true);
Prueba::http('POST', '/api/v1/trabajo/mover', ['parada_id' => $p7, 'hacia' => 'verificado'], $T);
$r = Prueba::http('POST', '/api/v1/remito', ['parada_id' => $p7], $T);
$ok($r['estado'] === 201 && ($r['json']['datos']['firma_alg'] ?? '') === 'ninguna',
    'sin la clave, el remito igual sale y se encadena, pero sin firma', ($r['json']['datos']['firma_alg'] ?? 'HTTP ' . $r['estado']));
$sinFirma = (int) ($r['json']['datos']['id'] ?? 0);
$hs = Prueba::http('GET', '/api/v1/remito/' . $sinFirma . '?formato=html', null, $T)['cuerpo'];
$ok(str_contains($hs, 'no es un certificado') && !str_contains($hs, 'Remito certificado'),
    'y el papel dice con todas las letras que no es un certificado');
$r = Prueba::http('POST', '/api/v1/trabajo/mover', ['parada_id' => $p7, 'hacia' => 'certificado'], $T);
$ok($r['estado'] === 409 && ($r['json']['error']['codigo'] ?? '') === 'SIN_FIRMA',
    'certificar sin clave se rechaza', ($r['json']['error']['codigo'] ?? 'HTTP ' . $r['estado']));
$lista = Prueba::http('GET', '/api/v1/trabajos?fecha=2026-09-21', null, $T)['json']['datos'] ?? [];
$ok(($lista['firma'] ?? '') === 'ninguna', 'y la oficina sabe que no hay firma: el botón no se ofrece');

Prueba::clave(true);
$r = Prueba::http('POST', '/api/v1/trabajo/mover', ['parada_id' => $p7, 'hacia' => 'certificado'], $T);
$ok($r['estado'] === 409 && ($r['json']['error']['codigo'] ?? '') === 'REMITO_SIN_FIRMA',
    'con la clave de vuelta, el remito que salió sin firma sigue sin poder certificarse: hay que rehacerlo',
    ($r['json']['error']['codigo'] ?? 'HTTP ' . $r['estado']));
$ok(Certificacion::verificarCadena()['problemas'] === [], 'un eslabón sin firma no es un problema de la cadena: es un remito sin certificar');

// ===========================================================================
$titulo('10. Muchas emisiones a la vez: la cadena sigue siendo UNA');
$lote = array_slice($paradas, 7);
foreach ($lote as $p) {
    Db::q("UPDATE parada_ejecucion SET flujo = 'verificado' WHERE id = :p", [':p' => $p]);
}
// Quedan 6 paradas de la jornada del lunes: se suma la del martes.
$extra = Prueba::jornada(731, '2026-09-22', 2);
foreach ($extra as $p) Db::q("UPDATE parada_ejecucion SET flujo = 'verificado' WHERE id = :p", [':p' => $p]);
$lote = array_slice(array_merge($lote, $extra), 0, 20);

$api = str_replace('\\', '/', Prueba::$api);
file_put_contents(Prueba::$priv . '/emitir_remito.php', <<<PHP
<?php
require '$api/lib/bootstrap.php';
try { \$r = Remito::emitir((int) \$argv[1]); echo \$r['numero'], "\\n"; }
catch (Throwable \$e) { fwrite(STDERR, get_class(\$e) . ': ' . \$e->getMessage() . "\\n"); exit(1); }
PHP);
$procs = [];
foreach ($lote as $p) {
    $pr = proc_open(Prueba::php() . ' ' . escapeshellarg(Prueba::$priv . '/emitir_remito.php') . ' ' . $p,
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tub, null, array_merge(getenv(), ['CAMCA_PRIV' => Prueba::$priv]));
    if (is_resource($pr)) $procs[] = [$pr, $tub];
}
$salieron = [];
$errores = [];
foreach ($procs as [$pr, $tub]) {
    $o = trim((string) stream_get_contents($tub[1]));
    $e = trim((string) stream_get_contents($tub[2]));
    fclose($tub[1]); fclose($tub[2]);
    if (proc_close($pr) === 0 && $o !== '') $salieron[] = $o; elseif ($e !== '') $errores[] = $e;
}
$ok(count($salieron) === count($lote) && $errores === [], 'salen los ' . count($lote) . ' remitos, sin errores',
    count($salieron) . ' · ' . implode(' | ', array_slice($errores, 0, 2)));
$v = Certificacion::verificarCadena();
$ok($v['problemas'] === [], 'y la cadena, escrita por ' . count($lote) . ' procesos a la vez, verifica entera',
    implode(' | ', array_slice(array_column($v['problemas'], 'detalle'), 0, 2)));
$ok($v['eslabones'] === 8 + count($lote), 'con un eslabón por remito', (string) $v['eslabones']);

$a = Auditoria::verificarCadena();
$ok($a['problemas'] === [], 'la cadena de auditoría también', $a['eslabones'] . ' eslabones');

// ===========================================================================
$titulo('11. Lo que encontró la revisión adversarial de la fase');
// «Conforme» sin firma del cliente: una conformidad de antes de que el
// servidor la exigiera (se carga directo en la base, como estaría).
$e = $extra[count($extra) - 2];
$remE = (int) Db::col("SELECT id FROM remito WHERE parada_id = :p AND estado = 'emitido'", [':p' => $e]);
Prueba::http('POST', '/api/v1/remito?accion=anular', ['remito_id' => $remE, 'motivo' => 'Se rehace con la conformidad'], $T);
Db::q("INSERT INTO conformidad (parada_id, jornada_id, evento_uuid, resultado, receptor_nombre, firma_uuid, vigente, ocurrido_utc, recibido_utc)
       SELECT :p, jornada_id, UUID(), 'conforme', 'Sin firma', NULL, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP() FROM parada_ejecucion WHERE id = :p2",
      [':p' => $e, ':p2' => $e]);
$r = Prueba::http('POST', '/api/v1/remito', ['parada_id' => $e], $T);
$ok($r['estado'] === 201 && ($r['json']['datos']['conformidad'] ?? '') === 'conforme', 'el remito sale «conforme», sin firma del cliente');
$r = Prueba::http('POST', '/api/v1/trabajo/mover', ['parada_id' => $e, 'hacia' => 'certificado'], $T);
$ok($r['estado'] === 409 && ($r['json']['error']['codigo'] ?? '') === 'SIN_FIRMA_CLIENTE',
    'un «conforme» sin la firma de quien recibió no se certifica', ($r['json']['error']['codigo'] ?? 'HTTP ' . $r['estado']));

// Un R28 de antes de un cambio en la parada no se mezcla con lo nuevo.
// La parada 6 tiene remito y R28. Se anula el remito y la parada cambia
// (como si se hubiera corregido la cantidad): el R28 vivo quedó viejo.
$rem5 = (int) Db::col("SELECT id FROM remito WHERE parada_id = :p AND estado = 'emitido'", [':p' => $paradas[5]]);
Prueba::http('POST', '/api/v1/remito?accion=anular', ['remito_id' => $rem5, 'motivo' => 'Cantidad corregida'], $T);
Db::q('UPDATE parada_ejecucion SET cantidad_real = cantidad_real + 4 WHERE id = :p', [':p' => $paradas[5]]);
$r = Prueba::http('POST', '/api/v1/remito', ['parada_id' => $paradas[5]], $T);
$ok($r['estado'] === 409 && ($r['json']['error']['codigo'] ?? '') === 'R28_DESACTUALIZADO',
    'un R28 que ya no dice lo que dice la parada no da un remito: hay que rehacerlo', ($r['json']['error']['codigo'] ?? 'HTTP ' . $r['estado']));
$ok(Certificacion::verificarCadena()['problemas'] === [], 'y después de todo esto, la cadena sigue entera');

$ok(Prueba::errores500() === 0, 'cero respuestas 500 en toda la prueba', (string) Prueba::errores500());
Prueba::fin();
