<?php
declare(strict_types=1);

/**
 * Verificación ejecutable del paso F2.5 (ancla externa y auditoría).
 *
 * Lo que el plan pide: restaurar el backup y verificar la cadena completa
 * contra el ancla.
 *
 * Se hace el camino entero, con los programas de verdad: el cron del ancla
 * (que la manda por mail), el backup cifrado, el descifrado con la clave
 * privada que custodia CAMCA, la carga en una base limpia y el verificador
 * contra el ancla que viajó adentro del paquete.
 *
 * Y lo que justifica el ancla: quien se lleva el servidor se lleva también la
 * clave de firma, y con ella puede reescribir la historia y volver a firmarla
 * entera. La cadena queda perfecta —y el verificador sin ancla lo confirma—.
 * Lo único que la delata es la huella que ya había salido del servidor.
 *
 * Uso:
 *   CAMCA_PRIV=/ruta/a/camca_priv  php -d extension=sodium tools/prueba_ancla.php
 */

require __DIR__ . '/_prueba.php';

if (!function_exists('sodium_crypto_sign_keypair')) {
    fwrite(STDERR, "Esta prueba necesita la extensión sodium. Probá:  php -d extension=sodium tools/prueba_ancla.php\n");
    exit(1);
}

Prueba::preparar('camca_prueba_f25');
$ok = [Prueba::class, 'ok'];
$titulo = [Prueba::class, 'titulo'];
$priv = Prueba::$priv;

// La clave RSA del backup, como la genera quien la custodia. En Windows
// OpenSSL necesita saber dónde está su openssl.cnf.
$cnf = null;
foreach ([getenv('OPENSSL_CONF') ?: '', dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf', 'C:/xampp/apache/conf/openssl.cnf'] as $c) {
    if ($c !== '' && is_file($c)) { $cnf = $c; break; }
}
$par = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA] + ($cnf ? ['config' => $cnf] : []));
openssl_pkey_export($par, $pemPriv, null, $cnf ? ['config' => $cnf] : []);
file_put_contents($priv . '/backup_publica.pem', openssl_pkey_get_details($par)['key']);
file_put_contents($priv . '/backup_PRIVADA.pem', $pemPriv);

Prueba::escribirConfig([
    'mail'   => ['modo' => 'archivo'],
    'ancla'  => ['destinatarios' => ['custodia@camca.test']],
    'backup' => ['clave_publica_pem' => $priv . '/backup_publica.pem'],
    'rutas'  => ['backups' => $priv . '/backups'],
]);
Prueba::clave(true);
Firma::reiniciar();

$cli = static function (string $script, array $args = [], ?string $privAlt = null): array {
    $env = array_merge(getenv(), ['CAMCA_PRIV' => $privAlt ?? Prueba::$priv]);
    $cmd = Prueba::php() . ' ' . escapeshellarg(Prueba::$api . '/cli/' . $script) . ' ' .
        implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';
    $p = proc_open($cmd, [1 => ['pipe', 'w']], $tub, null, $env);
    $salida = stream_get_contents($tub[1]);
    fclose($tub[1]);
    return ['codigo' => proc_close($p), 'salida' => (string) $salida];
};

// ===========================================================================
$titulo('1. Remitos certificados y el ancla de la noche');
$paradas = Prueba::jornada(750, '2026-09-21', 1);
$T = Prueba::supervisor()['token'];
$emitir = static function (int $p) use ($T) {
    $f = Prueba::evidencia($p, 'firma', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 300 120"><path d="M10,90L290,40"/></svg>');
    Db::q("INSERT INTO conformidad (parada_id, jornada_id, evento_uuid, resultado, receptor_nombre, firma_uuid, vigente, ocurrido_utc, recibido_utc)
           VALUES (:p, 750, UUID(), 'conforme', 'Receptor', :f, 1, '2026-09-21 13:00:00', UTC_TIMESTAMP())",
          [':p' => $p, ':f' => $f['uuid']]);
    Prueba::http('POST', '/api/v1/trabajo/mover', ['parada_id' => $p, 'hacia' => 'verificado'], $T);
    return Prueba::http('POST', '/api/v1/remito', ['parada_id' => $p], $T)['json']['datos'] ?? [];
};
foreach ([0, 1, 2] as $i) $emitir($paradas[$i]);

$r = $cli('anclar.php');
$ok($r['codigo'] === 0 && str_contains($r['salida'], 'firmada'), 'el cron del ancla corre y la firma', trim(explode("\n", $r['salida'])[0] ?? ''));
$ancla = Db::una('SELECT * FROM ancla ORDER BY id DESC LIMIT 1');
$ok($ancla !== null && $ancla['firma_alg'] === 'ed25519' && $ancla['mail_enviado_utc'] !== null,
    'queda guardada, firmada y enviada por mail');

$mails = glob($priv . '/correo/*.eml') ?: [];
$mail = $mails ? (string) file_get_contents($mails[0]) : '';
$ok(str_contains($mail, 'To: <custodia@camca.test>') && str_contains($mail, 'Ancla CAMCA'),
    'el mail sale a quien custodia, no a la casilla comercial');
preg_match('/-{20,}\r?\n(\{.*\})\r?\n-{20,}/s', $mail, $m);
$delMail = json_decode($m[1] ?? '', true);
$ok(is_array($delMail) && Ancla::verificar($delMail)['valida'], 'y el ancla del mail, pegada tal cual, verifica contra la base');

// La auditoría y los remitos siguen después del ancla: la verificación contra
// ella mira el tramo anclado y no se confunde con lo nuevo.
foreach ([3, 4] as $i) $emitir($paradas[$i]);
$ok(Ancla::verificar($delMail)['valida'], 'dos remitos más tarde, el ancla de antes sigue verificando');

$r = $cli('anclar.php');
$ok((int) Db::col('SELECT COUNT(*) FROM ancla') === 1, 'correr el cron dos veces el mismo día no genera otra ancla');
$ayer = gmdate('Y-m-d', time() - 3 * 3600 - 86400);
$ok(json_decode($ancla['contenido'], true)['fecha'] === $ayer, 'el ancla lleva la fecha del día que cierra (ayer), no la de la madrugada en que corre', $ayer);
$ok((int) Db::col("SELECT COUNT(*) FROM auditoria WHERE entidad = 'ancla'") === 1, 'y se audita una sola vez');
$r = $cli('anclar.php', ['2026-01-01']);
$ok($r['codigo'] !== 0 && (int) Db::col('SELECT COUNT(*) FROM ancla') === 1, 'no se puede sellar las cabezas de hoy con una fecha pasada');

// ===========================================================================
$titulo('2. El backup cifrado lleva el ancla');
$r = $cli('backup.php');
$paquete = glob($priv . '/backups/camca-*.enc')[0] ?? null;
$ok($r['codigo'] === 0 && $paquete !== null, 'el backup sale cifrado', basename((string) $paquete));
$ok(str_contains($r['salida'], 'Ancla:'), 'y dice qué ancla lleva', trim((string) preg_replace('/.*(Ancla:[^\n]*).*/s', '$1', $r['salida'])));

// Descifrado con la clave privada, como lo haría CAMCA.
$tar = $priv . '/restaurado.tar';
exec(Prueba::php() . ' ' . escapeshellarg(Prueba::$raiz . '/tools/descifrar_backup.php') . ' ' .
     escapeshellarg((string) $paquete) . ' ' . escapeshellarg($priv . '/backup_PRIVADA.pem') . ' ' . escapeshellarg($tar) . ' 2>&1', $s, $c);
$ok($c === 0 && is_file($tar), 'se descifra con la privada que custodia CAMCA', implode(' ', $s));

$archivos = [];
$fh = fopen($tar, 'rb');
while (($cab = fread($fh, 512)) !== false && strlen($cab) === 512 && trim($cab, "\0") !== '') {
    $nombre = rtrim(substr($cab, 0, 100), "\0");
    $tam = octdec(rtrim(substr($cab, 124, 12), "\0 "));
    $archivos[$nombre] = $tam > 0 ? fread($fh, $tam) : '';
    if ($tam % 512) fread($fh, 512 - $tam % 512);
}
fclose($fh);
$ok(isset($archivos['base.sql.gz'], $archivos['ancla.json'], $archivos['manifiesto.json']),
    'adentro: la base, el manifiesto y el ancla', implode(', ', array_keys($archivos)));
$man = json_decode($archivos['manifiesto.json'] ?? '', true);
$ok(($man['ancla']['remito']['hash'] ?? null) === $ancla['cabeza_remito'], 'el manifiesto dice qué huella se ancló');

// ===========================================================================
$titulo('3. Restaurar en una base limpia y verificar contra el ancla');
$BASE2 = 'camca_prueba_f25_rest';
$pdo = new PDO('mysql:host=' . Prueba::$db['host'] . ';charset=utf8mb4', Prueba::$db['usuario'], Prueba::$db['clave'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("DROP DATABASE IF EXISTS `$BASE2`");
$pdo->exec("CREATE DATABASE `$BASE2` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo->exec("USE `$BASE2`");
$pdo->exec((string) gzdecode($archivos['base.sql.gz']));
$ok((int) $pdo->query('SELECT COUNT(*) FROM remito')->fetchColumn() === 5, 'la base restaurada tiene los 5 remitos');

// Una carpeta privada para la restauración: la misma clave pública de
// confianza, otra base. No se le da la clave privada: verificar no la necesita.
$priv2 = $priv . '_restaurada';
@mkdir($priv2, 0777, true);
$cfg = require $priv . '/config.php';
$cfg['db']['nombre'] = $BASE2;
$cfg['firma'] = ['clave_privada' => '', 'claves_publicas' => [Prueba::clave(true)]];
file_put_contents($priv2 . '/config.php', '<?php return ' . var_export($cfg, true) . ";\n");
foreach (['logs', 'estado'] as $d) @mkdir($priv2 . '/' . $d, 0777, true);
file_put_contents($priv2 . '/ancla.json', $archivos['ancla.json']);

$r = $cli('verificar_cadena.php', ['--ancla=' . $priv2 . '/ancla.json'], $priv2);
$ok($r['codigo'] === 0 && str_contains($r['salida'], 'la historia anclada sigue intacta'),
    'la cadena restaurada verifica entera, y contra el ancla que viajó en el backup', 'código ' . $r['codigo']);
$ok(str_contains($r['salida'], '5 firmados con clave de confianza'),
    'sin la clave privada: verificar sólo necesita la pública');

// ===========================================================================
$titulo('4. Quien se llevó el servidor, con la clave, reescribe la historia');
// Cambia la cantidad del REM-A-000001, recalcula TODO desde ahí y lo vuelve
// a firmar con la clave robada. La cadena queda perfecta.
$sk = base64_decode(trim((string) file_get_contents($priv . '/firma_ed25519.key')));
$r1 = $pdo->query("SELECT id, datos_json FROM remito WHERE numero = 'REM-A-000001'")->fetch(PDO::FETCH_ASSOC);
$nuevo = preg_replace('/"cantidad":(\d+)/', '"cantidad":7', $r1['datos_json'], 1);
$pdo->prepare('UPDATE remito SET datos_json = ?, datos_sha = ? WHERE id = ?')->execute([$nuevo, hash('sha256', $nuevo), $r1['id']]);
$previo = null;
foreach ($pdo->query('SELECT * FROM remito_eslabon ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $e) {
    $c = json_decode($e['contenido'], true);
    if ((int) $e['remito_id'] === (int) $r1['id'] && $e['tipo'] === 'emision') $c['datos_sha'] = hash('sha256', $nuevo);
    $canon = Hash::canonical($c);
    $h = hash('sha256', ($previo ?? str_repeat('0', 64)) . '|' . $canon);
    $firma = base64_encode(sodium_crypto_sign_detached('CAMCA-REMITO-1|' . $h, $sk));
    $pdo->prepare('UPDATE remito_eslabon SET contenido = ?, hash_prev = ?, hash = ?, firma = ? WHERE id = ?')
        ->execute([$canon, $previo, $h, $firma, $e['id']]);
    $previo = $h;
}
$pdo->prepare("UPDATE cadena SET ultimo_hash = ? WHERE nombre = 'remito'")->execute([$previo]);

$r = $cli('verificar_cadena.php', [], $priv2);
$ok($r['codigo'] === 0, 'SIN ancla, el verificador no encuentra nada: la historia reescrita y refirmada es perfecta',
    'código ' . $r['codigo'] . ' (esto es lo que el ancla existe para cubrir)');
$r = $cli('verificar_cadena.php', ['--ancla=' . $priv2 . '/ancla.json'], $priv2);
$ok($r['codigo'] === 1 && str_contains($r['salida'], 'ancla_ausente'),
    'CON el ancla que salió en el backup, se delata: la huella anclada ya no está en la cadena', 'código ' . $r['codigo']);
$ok(str_contains($r['salida'], 'NO COINCIDE'), 'y lo dice con todas las letras');
// Contra la base original, que nadie tocó, la misma ancla sigue verificando.
$ok(is_array($delMail) && Ancla::verificar($delMail)['valida'] === true,
    'la misma ancla, contra la base original, verifica: el ancla es auténtica, lo que cambió es la base restaurada');

// La auditoría también está anclada.
$pdo->exec("UPDATE auditoria SET contenido = REPLACE(contenido, '\"emitido\"', '\"otra_cosa\"') WHERE entidad = 'remito' ORDER BY id LIMIT 1");
$r = $cli('verificar_cadena.php', ['--ancla=' . $priv2 . '/ancla.json'], $priv2);
$ok(str_contains($r['salida'], 'auditoria_alterada'), 'tocar una fila vieja de la auditoría también se ve, con su número de eslabón');

// ===========================================================================
$titulo('5. La auditoría, consultable desde la oficina');
$r = Prueba::http('GET', '/api/v1/auditoria?entidad=remito', null, $T);
$movs = $r['json']['datos']['movimientos'] ?? [];
$ok($r['estado'] === 200 && count($movs) === 5, 'filtra por lo que se busca: los 5 remitos emitidos', count($movs) . ' movimientos');
$ok(($movs[0]['usuario'] ?? '') === 'Coordinación' && ($movs[0]['accion'] ?? '') === 'emitido',
    'con quién y qué, lo más nuevo primero');
$r2 = Prueba::http('GET', '/api/v1/auditoria?entidad=remito&antes_de=' . $movs[1]['id'], null, $T);
$ok(count($r2['json']['datos']['movimientos'] ?? []) === 3, 'y pagina hacia atrás');
$r = Prueba::http('GET', '/api/v1/auditoria?verificar=1', null, $T);
$v = $r['json']['datos']['verificacion'] ?? [];
$ok(($v['ok'] ?? false) === true && ($v['ancla']['valida'] ?? false) === true,
    'la oficina puede verificar las dos cadenas y la última ancla con un botón');
$ok(count($r['json']['datos']['anclas'] ?? []) === 1, 'y ve las anclas recientes');
$r = Prueba::http('GET', '/api/v1/auditoria?desde=ayer', null, $T);
$ok($r['estado'] === 422, 'una fecha mal escrita se rechaza', 'HTTP ' . $r['estado']);
Db::q("INSERT INTO usuario (nombre, rol, activo, creado_utc) VALUES ('Chofer', 'chofer', 1, UTC_TIMESTAMP())");
$ch = Sesion::crear(Db::insertarId(), 'chofer');
$ok(Prueba::http('GET', '/api/v1/auditoria', null, $ch['token'])['estado'] === 403, 'un chofer no la ve');

$ok(Prueba::errores500() === 0, 'cero respuestas 500 en toda la prueba', (string) Prueba::errores500());
Prueba::fin();
