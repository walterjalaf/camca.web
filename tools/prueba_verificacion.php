<?php
declare(strict_types=1);

/**
 * Verificación ejecutable del paso F2.4 (verificación pública).
 *
 * Lo que el plan pide: escanear el QR desde otro teléfono verifica; un código
 * inexistente da 404; se muestra sólo lo necesario, sin datos personales de
 * más.
 *
 * El QR se lee con un lector que NO es nuestro (jsQR, por tools/leer_qr.mjs),
 * tanto el del papel HTML como el del PDF, y tiene que devolver exactamente
 * la dirección de verificación. El «otro teléfono» de verdad —un navegador sin
 * sesión, con pantalla de teléfono, abriendo esa dirección— está en
 * prueba_oficina.mjs.
 *
 * Uso:
 *   CAMCA_PRIV=/ruta/a/camca_priv  php -d extension=sodium tools/prueba_verificacion.php
 */

require __DIR__ . '/_prueba.php';

if (!function_exists('sodium_crypto_sign_keypair')) {
    fwrite(STDERR, "Esta prueba necesita la extensión sodium. Probá:  php -d extension=sodium tools/prueba_verificacion.php\n");
    exit(1);
}

Prueba::preparar('camca_prueba_f24');
$ok = [Prueba::class, 'ok'];
$titulo = [Prueba::class, 'titulo'];

$url = Prueba::servidor();
Prueba::escribirConfig(['sitio' => ['url_publica' => $url]]);   // el QR apunta a este servidor
Prueba::clave(true);

// ===========================================================================
$titulo('1. Remitos de verdad: certificado, rechazado, anulado');
$paradas = Prueba::jornada(740, '2026-09-21', 1);
$T = Prueba::supervisor()['token'];
$conf = static function (int $p, string $res, ?string $motivo = null) {
    $f = Prueba::evidencia($p, 'firma', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 300 120"><path d="M10,90L290,40"/></svg>');
    Db::q("INSERT INTO conformidad (parada_id, jornada_id, evento_uuid, resultado, receptor_nombre, receptor_documento,
                                    motivo_rechazo, firma_uuid, vigente, ocurrido_utc, recibido_utc)
           VALUES (:p, 740, UUID(), :r, 'María Gómez', 'DNI 30.123.456', :m, :f, 1, '2026-09-21 13:00:00', UTC_TIMESTAMP())",
          [':p' => $p, ':r' => $res, ':m' => $motivo, ':f' => $f['uuid']]);
};
$conf($paradas[0], 'conforme');
$conf($paradas[1], 'rechazado', 'El encargado Pedro Ruiz dijo que quedó sucio');
$conf($paradas[2], 'conforme');
$rem = [];
foreach ([0, 1, 2] as $i) {
    Prueba::http('POST', '/api/v1/trabajo/mover', ['parada_id' => $paradas[$i], 'hacia' => 'verificado'], $T);
    $rem[$i] = Prueba::http('POST', '/api/v1/remito', ['parada_id' => $paradas[$i]], $T)['json']['datos'] ?? [];
}
Prueba::http('POST', '/api/v1/trabajo/mover', ['parada_id' => $paradas[0], 'hacia' => 'certificado'], $T);
Prueba::http('POST', '/api/v1/remito?accion=anular', ['remito_id' => $rem[2]['id'], 'motivo' => 'Se cargó en la parada equivocada'], $T);
$ok(count(array_filter($rem, static fn($x) => isset($x['codigo']))) === 3, 'tres remitos, cada uno con su código',
    implode(' · ', array_column($rem, 'codigo')));

// ===========================================================================
$titulo('2. El QR del papel lo lee un lector que no es nuestro');
$html = Prueba::http('GET', '/api/v1/remito/' . $rem[0]['id'] . '?formato=html', null, $T)['cuerpo'];
$pdf  = Prueba::http('GET', '/api/v1/remito/' . $rem[0]['id'] . '?formato=pdf', null, $T)['cuerpo'];
$esperada = $url . '/verificar/?c=' . str_replace('-', '', $rem[0]['codigo']);

$modulosSvg = static function (string $html): ?array {
    if (!preg_match('/<svg class="qr"[^>]*viewBox="0 0 (\d+) \1"[^>]*>.*?<path d="([^"]+)"/s', $html, $m)) return null;
    preg_match_all('/M(\d+) (\d+)h1v1h-1z/', $m[2], $c, PREG_SET_ORDER);
    return ['lado' => (int) $m[1] - 8, 'modulos' => array_map(static fn($x) => [(int) $x[1] - 4, (int) $x[2] - 4], $c)];
};
$modulosPdf = static function (string $pdf, float $ladoPt = 84.0): ?array {
    preg_match_all('/([\d.]+) ([\d.]+) ([\d.]+) ([\d.]+) re\n/', $pdf, $c, PREG_SET_ORDER);
    if ($c === []) return null;
    $mod = (float) $c[0][3];
    $lado = (int) round($ladoPt / $mod) - 8;
    return ['lado' => $lado, 'modulos' => array_map(
        static fn($x) => [(int) round((float) $x[1] / $mod) - 4, (int) round(($ladoPt - (float) $x[2]) / $mod) - 5], $c)];
};

$entrada = Prueba::$priv . '/qr.json';
file_put_contents($entrada, json_encode([$modulosSvg($html), $modulosPdf($pdf)]));
$leidos = json_decode((string) shell_exec('node ' . escapeshellarg(Prueba::$raiz . '/tools/leer_qr.mjs') . ' ' . escapeshellarg($entrada)), true);
$ok(($leidos[0] ?? null) === $esperada, 'el QR del papel HTML lleva a la verificación de ESTE remito', (string) ($leidos[0] ?? 'ilegible'));
$ok(($leidos[1] ?? null) === $esperada, 'y el del PDF, lo mismo', (string) ($leidos[1] ?? 'ilegible'));
$ok(str_contains($html, '/verificar'), 'debajo del QR va la dirección para escribirla a mano');

// ===========================================================================
$titulo('3. La verificación pública, sin login');
$v = Prueba::http('GET', '/api/v1/verificar/' . $rem[0]['codigo']);
$ok($v['estado'] === 200, 'responde sin sesión', 'HTTP ' . $v['estado']);
$d = $v['json']['datos'] ?? [];
$ok(($d['nivel'] ?? '') === 'certificado', 'y dice que el remito es auténtico y certificado', $d['nivel'] ?? '—');
$ok(($d['remito']['numero'] ?? '') === $rem[0]['numero'], 'con su número', $d['remito']['numero'] ?? '—');
$ok(($d['remito']['items'][0]['cantidad'] ?? null) !== null && ($d['remito']['conformidad'] ?? '') === 'conforme',
    'el servicio, la cantidad y la conformidad, para cotejar con el papel');

// Sólo lo necesario: nada de esto puede aparecer en la respuesta.
$sitio = (string) Db::col('SELECT s.nombre FROM sitio s JOIN parada_ejecucion p ON p.sitio_id = s.id WHERE p.id = :p', [':p' => $paradas[0]]);
$direccion = (string) Db::col('SELECT s.direccion FROM sitio s JOIN parada_ejecucion p ON p.sitio_id = s.id WHERE p.id = :p', [':p' => $paradas[0]]);
$cliente = (string) Db::col('SELECT c.nombre FROM cliente c JOIN sitio s ON s.cliente_id = c.id JOIN parada_ejecucion p ON p.sitio_id = s.id WHERE p.id = :p', [':p' => $paradas[0]]);
$crudo = $v['cuerpo'];
$fugas = [];
foreach (['María Gómez' => 'quién recibió', '30.123.456' => 'su DNI', 'Juan Pérez' => 'el chofer', $sitio => 'el sitio',
          $direccion => 'la dirección', $cliente => 'el nombre completo del cliente', '"lat"' => 'coordenadas',
          '.svg' => 'la firma'] as $dato => $que) {
    if ($dato !== '' && mb_strlen($dato) > 2 && str_contains($crudo, $dato)) $fugas[] = $que;
}
$ok($fugas === [], 'NO sale quién recibió, su DNI, el chofer, el sitio, la dirección, el cliente completo, coordenadas ni la firma',
    implode(', ', $fugas));
$ok(preg_match('/^(\p{Lu}\.\s?)+$/u', (string) ($d['remito']['cliente'] ?? '')) === 1,
    'el cliente va en iniciales: alcanza para cotejar con el papel', (string) ($d['remito']['cliente'] ?? ''));

$vr = Prueba::http('GET', '/api/v1/verificar/' . $rem[1]['codigo']);
$ok(($vr['json']['datos']['nivel'] ?? '') === 'firmado' && ($vr['json']['datos']['remito']['conformidad'] ?? '') === 'rechazado',
    'el rechazado: auténtico, firmado, y dice que el cliente NO estuvo conforme');
$ok(!str_contains($vr['cuerpo'], 'Pedro Ruiz') && !str_contains($vr['cuerpo'], 'quedó sucio'),
    'sin el motivo del rechazo, que nombra a una persona');
$va = Prueba::http('GET', '/api/v1/verificar/' . $rem[2]['codigo']);
$ok(($va['json']['datos']['nivel'] ?? '') === 'anulado', 'el anulado se ve como anulado', $va['json']['datos']['nivel'] ?? '—');

// ===========================================================================
$titulo('4. La prueba criptográfica se puede repetir sin nuestro código');
$c = $d['verificacion'] ?? [];
$ok(hash('sha256', ($c['hash_previo'] ?? str_repeat('0', 64)) . '|' . ($c['contenido'] ?? '')) === ($c['hash'] ?? ''),
    'SHA-256(previa | contenido) da la huella informada');
$ok(sodium_crypto_sign_verify_detached(base64_decode((string) $c['firma']), (string) $c['mensaje'], base64_decode((string) $c['clave_publica'])),
    'y la firma Ed25519 verifica con la clave pública publicada');
$ok(json_decode((string) $c['contenido'], true)['codigo'] === str_replace('-', '', $rem[0]['codigo']),
    'el contenido firmado incluye el código: no se puede cambiar el QR sin romper la firma');

// ===========================================================================
$titulo('5. El código se escribe como se pueda');
$cod = $rem[0]['codigo'];
foreach ([
    'en minúsculas' => strtolower($cod),
    'sin guion' => str_replace('-', '', $cod),
    'con espacio en vez de guion' => str_replace('-', '%20', $cod),
    'con O y I en vez de 0 y 1' => strtr($cod, ['0' => 'O', '1' => 'I']),
] as $como => $variante) {
    $r = Prueba::http('GET', '/api/v1/verificar/' . $variante);
    $ok($r['estado'] === 200 && ($r['json']['datos']['remito']['numero'] ?? '') === $rem[0]['numero'], $como, $variante);
}
// El espacio es la única excepción del router a «nada codificado en la ruta»
// (revisión de la Fase 3): un guion codificado, o un espacio en otra ruta, no.
$r = Prueba::http('GET', '/api/v1/verificar/' . str_replace('-', '%2D', $cod));
$ok($r['estado'] === 404, 'un guion codificado (%2D) sigue siendo 404', 'HTTP ' . $r['estado']);
$r = Prueba::http('GET', '/api/v1/remito/1%20');
$ok($r['estado'] === 404, 'y un espacio fuera de /verificar también', 'HTTP ' . $r['estado']);

// ===========================================================================
$titulo('6. Lo que no existe da 404');
foreach (['un código que no existe' => 'ABCDE-FGHJK', 'uno mal escrito' => 'ABC', 'uno con basura' => "ABCDE'--",
          'uno con la U que Crockford no usa' => 'UUUUU-UUUUU'] as $que => $codigo) {
    $r = Prueba::http('GET', '/api/v1/verificar/' . rawurlencode($codigo));
    $ok($r['estado'] === 404, $que . ' → 404', 'HTTP ' . $r['estado']);
}
$ok(str_contains(Prueba::http('GET', '/api/v1/verificar/ABCDE-FGHJK')['cuerpo'], 'No hay ningún remito'),
    'con un mensaje que no distingue entre «no existe» y «mal escrito»');

// ===========================================================================
$titulo('7. Un remito alterado se ve alterado');
Db::q("UPDATE remito SET datos_json = REPLACE(datos_json, '\"cantidad\":', '\"cantidad\": ') WHERE id = :id", [':id' => $rem[0]['id']]);
$r = Prueba::http('GET', '/api/v1/verificar/' . $rem[0]['codigo']);
$ok(($r['json']['datos']['nivel'] ?? '') === 'no_verifica', 'quien escanea el QR ve «NO verifica»', $r['json']['datos']['nivel'] ?? '—');
$ok(($r['json']['datos']['verificacion']['problemas'] ?? []) !== [], 'con el motivo');

// ===========================================================================
$titulo('8. Recorrer códigos no funciona');
$limitado = false;
for ($i = 0; $i < 130 && !$limitado; $i++) {
    $limitado = Prueba::http('GET', '/api/v1/verificar/' . sprintf('ZZZZZ-%05d', $i))['estado'] === 429;
}
$ok($limitado, 'después de 120 consultas por hora desde la misma conexión, 429', $i . ' pedidos');

$ok(Prueba::errores500() === 0, 'cero respuestas 500 en toda la prueba', (string) Prueba::errores500());
Prueba::fin();
