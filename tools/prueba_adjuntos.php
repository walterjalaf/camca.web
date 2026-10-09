<?php
declare(strict_types=1);

/**
 * El formato de cada foto se mira en sus bytes, no se supone. Paso FJ.1.
 *
 * El teléfono manda WebP, pero si el navegador no lo codifica (Safari en
 * iPhone) manda JPEG. El servidor guardaba TODA foto como «.webp» e
 * «image/webp». Un navegador la muestra igual, pero cualquier proceso que
 * confíe en la extensión o en el tipo —el PDF con fotos de Los Azules, una
 * conversión, una descarga— se rompe. Ahora se mira la cabecera del archivo
 * al completarlo.
 *
 * Lo que no es una imagen conocida NO se rechaza: un 422 trabaría para
 * siempre el carril de fotos del teléfono (sync.js corta en el primer error).
 * Se guarda como binario y queda el aviso en el log.
 *
 * Uso:
 *   npm run build
 *   CAMCA_PRIV=/ruta/a/camca_priv  php tools/prueba_adjuntos.php
 */

require __DIR__ . '/_prueba.php';

Prueba::preparar('camca_prueba_adjuntos');
$ok = [Prueba::class, 'ok'];
$titulo = [Prueba::class, 'titulo'];

// ===========================================================================
$titulo('1. Una jornada y un chofer con sesión');
$paradas = Prueba::jornada(720, '2026-09-21', 1);
$choferId = (int) Db::col('SELECT chofer_id FROM jornada WHERE id = 720');
$chofer = Sesion::crear($choferId, 'chofer')['token'];
$T = Prueba::supervisor()['token'];
$orden1 = (int) Db::col('SELECT orden FROM parada_ejecucion WHERE id = :p', [':p' => $paradas[0]]);
$ok(count($paradas) > 0, 'la jornada tiene sus paradas', count($paradas) . ' paradas');

$jpeg = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01" . random_bytes(3000) . "\xFF\xD9";
$webp = 'RIFF' . pack('V', 3004) . 'WEBPVP8 ' . random_bytes(3000);
$png  = "\x89PNG\r\n\x1A\n" . random_bytes(2000);
$basura = 'esto no es una foto ' . random_bytes(500);

/** Sube y devuelve la fila de la evidencia y su archivo. */
$subir = static function (string $bytes, string $tipo = 'foto', ?int $trozo = null) use ($chofer, $orden1): array {
    $uuid = Prueba::uuid();
    $meta = ['uuid' => $uuid, 'tipo' => $tipo, 'jornada_id' => 720, 'parada_orden' => $orden1,
             'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
    $r = null;
    if ($trozo === null) {
        $r = Prueba::adjunto($chofer, $meta, $bytes);
    } else {
        for ($o = 0; $o < strlen($bytes); $o += $trozo) {
            $r = Prueba::adjunto($chofer, $meta + ['offset' => $o], substr($bytes, $o, $trozo));
        }
    }
    $fila = Db::una('SELECT mime, ruta_relativa, completa, parada_id FROM evidencia WHERE uuid = :u', [':u' => $uuid]);
    $archivo = Prueba::$priv . '/evidencias/' . ($fila['ruta_relativa'] ?? '');
    return ['uuid' => $uuid, 'r' => $r, 'fila' => $fila, 'archivo' => $archivo,
            'igual' => is_file($archivo) && hash_file('sha256', $archivo) === hash('sha256', $bytes)];
};

// ===========================================================================
$titulo('2. Cada formato con su extensión y su tipo');
$j = $subir($jpeg);
$ok($j['r']['estado'] === 200 && ($j['r']['json']['datos']['completa'] ?? false) === true, 'un JPEG sube completo', 'HTTP ' . $j['r']['estado']);
$ok($j['fila']['mime'] === 'image/jpeg', 'y queda como image/jpeg', (string) $j['fila']['mime']);
$ok(str_ends_with((string) $j['fila']['ruta_relativa'], '.jpg'), 'con extensión .jpg', (string) $j['fila']['ruta_relativa']);
$ok($j['igual'], 'el archivo en disco es byte a byte lo que mandó el teléfono');
$ok(!is_file($j['archivo'] . '.part') && !is_file(preg_replace('/\.jpg$/', '.webp', $j['archivo'])),
    'no queda el parcial ni un archivo con la extensión vieja');
$ok((int) $j['fila']['parada_id'] === $paradas[0], 'y queda enlazado a su parada');

$w = $subir($webp);
$ok($w['fila']['mime'] === 'image/webp' && str_ends_with((string) $w['fila']['ruta_relativa'], '.webp'),
    'un WebP queda como image/webp y .webp', $w['fila']['mime'] . ' · ' . basename((string) $w['fila']['ruta_relativa']));
$p = $subir($png);
$ok($p['fila']['mime'] === 'image/png' && str_ends_with((string) $p['fila']['ruta_relativa'], '.png'),
    'un PNG queda como image/png y .png', $p['fila']['mime']);

$titulo('3. Por trozos, como en la bajada del cerro');
$t = $subir($jpeg, 'foto', 1000);
$ok((int) $t['fila']['completa'] === 1 && $t['fila']['mime'] === 'image/jpeg' && $t['igual'],
    'un JPEG en 4 trozos se completa, sigue siendo JPEG y llega entero', $t['fila']['mime']);

$titulo('4. Lo que no es una imagen');
$b = $subir($basura);
$ok($b['r']['estado'] === 200 && (int) $b['fila']['completa'] === 1,
    'NO se rechaza: un 422 trabaría el carril de fotos del teléfono para siempre', 'HTTP ' . $b['r']['estado']);
$ok($b['fila']['mime'] === 'application/octet-stream' && str_ends_with((string) $b['fila']['ruta_relativa'], '.bin'),
    'se guarda como binario', $b['fila']['mime']);
$avisos = 0;
foreach (glob(Prueba::$priv . '/logs/*.ndjson') ?: [] as $f) {
    $avisos += preg_match_all('/evidencia_formato_desconocido/', (string) file_get_contents($f));
}
$ok($avisos === 1, 'y queda el aviso en el log', $avisos . ' aviso(s)');

$titulo('5. Las firmas no cambian');
$svg = '<svg xmlns="http://www.w3.org/2000/svg"><path d="M0 0L10 10"/></svg>';
$f = $subir($svg, 'firma');
$ok($f['fila']['mime'] === 'image/svg+xml' && str_ends_with((string) $f['fila']['ruta_relativa'], '.svg'),
    'una firma sigue siendo SVG', $f['fila']['mime']);

$titulo('6. La oficina la descarga con el tipo correcto');
$d = Prueba::http('GET', '/api/v1/evidencia/' . $j['uuid'], null, $T);
$ok($d['estado'] === 200 && str_starts_with(strtolower((string) ($d['cabeceras']['content-type'] ?? '')), 'image/jpeg'),
    'GET /evidencia/{uuid} de un JPEG responde image/jpeg', (string) ($d['cabeceras']['content-type'] ?? 'HTTP ' . $d['estado']));
$d = Prueba::http('GET', '/api/v1/evidencia/' . $b['uuid'], null, $T);
$ok($d['estado'] === 200 && str_starts_with(strtolower((string) ($d['cabeceras']['content-type'] ?? '')), 'application/octet-stream'),
    'y lo desconocido como binario, que el navegador no interpreta', (string) ($d['cabeceras']['content-type'] ?? ''));

$ok(Prueba::errores500() === 0, 'cero respuestas 500 en toda la prueba', (string) Prueba::errores500());

Prueba::fin();
