<?php
declare(strict_types=1);

/**
 * Verificación ejecutable del paso F1.7 (emisión imprimible de R23/R28).
 *
 * Lo que el plan pide: un documento generado para una jornada completa, con
 * número, versión de formulario y evidencias, y que los números coincidan con
 * los de F1.4.
 *
 * Y lo que hace que el paso signifique algo: que el documento se dibuje desde
 * el registro CONGELADO y no desde las tablas vivas. Se comprueba imprimiendo,
 * después corrigiendo la jornada y la definición del formulario, y volviendo a
 * imprimir: el papel tiene que salir idéntico.
 *
 * Uso:
 *   CAMCA_PRIV=/ruta/a/camca_priv  php tools/prueba_documento.php
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }

$raiz = dirname(__DIR__);
$api  = $raiz . '/dist/api';
$privOrigen = getenv('CAMCA_PRIV');
if (!$privOrigen || !is_file($privOrigen . '/config.php')) {
    fwrite(STDERR, "Falta CAMCA_PRIV apuntando a una carpeta con config.php.\n");
    exit(1);
}
$cfg = require $privOrigen . '/config.php';
$db  = $cfg['db'];

$fallas = 0;
$ok = function (bool $cond, string $texto, string $extra = '') use (&$fallas): void {
    echo ($cond ? '  ok   ' : '  FALLA') . '  ' . $texto . ($extra !== '' ? '   ' . $extra : '') . PHP_EOL;
    if (!$cond) $fallas++;
};
$titulo = static function (string $t): void { echo PHP_EOL . $t . PHP_EOL; };

$BASE = 'camca_prueba_f17';
$raizPdo = new PDO("mysql:host={$db['host']};charset=utf8mb4", $db['usuario'], $db['clave'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$raizPdo->exec("DROP DATABASE IF EXISTS `$BASE`");
$raizPdo->exec("CREATE DATABASE `$BASE` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$priv = sys_get_temp_dir() . '/camca_f17_' . getmypid();
foreach (['logs', 'estado', 'evidencias'] as $d) @mkdir($priv . '/' . $d, 0777, true);
file_put_contents($priv . '/config.php', "<?php return " . var_export([
    'entorno' => 'staging',
    'db' => ['host' => $db['host'], 'nombre' => $BASE, 'usuario' => $db['usuario'], 'clave' => $db['clave']],
    'rutas' => ['logs' => $priv . '/logs', 'estado' => $priv . '/estado', 'evidencias' => $priv . '/evidencias'],
    'health_token' => 'h',
    'pepper_pin' => 'pepper-de-prueba',
    'wialon' => ['host' => 'https://hst-api.wialon.us', 'token' => 'invalido'],
], true) . ";\n");
putenv('CAMCA_PRIV=' . $priv);

$titulo('1. Migraciones y una jornada completa');
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($api . '/cli/migrar.php') . ' 2>&1', $salida, $codigo);
$ok($codigo === 0, 'aplican todas', 'código ' . $codigo);

define('CAMCA_BOOT', true);
foreach (['Errores', 'Config', 'Log', 'Db', 'Sesion', 'Policy', 'Hash', 'Trabajo', 'Numerador', 'Firma', 'Certificacion', 'Remito',
          'Formulario', 'Conciliador', 'Desvios', 'Pdf', 'Documento'] as $m) {
    require_once $api . '/lib/' . $m . '.php';
}

$ruta = Db::una('SELECT id, nombre FROM ruta_plantilla ORDER BY dia_semana LIMIT 1');
Db::q("INSERT INTO usuario (id, nombre, email, rol, activo, creado_utc)
       VALUES (900, 'Juan Pérez', 'chofer.f17@camca.test', 'chofer', 1, UTC_TIMESTAMP())");
Db::q("INSERT INTO jornada (id, fecha, ruta_id, chofer_id, estado, abierta_utc, cerrada_utc, creado_utc)
       VALUES (900, '2026-09-21', :r, 900, 'cerrada_confirmada', '2026-09-21 09:00:00', '2026-09-21 20:00:00', UTC_TIMESTAMP())",
      [':r' => (int) $ruta['id']]);

$plant = Db::todas(
    'SELECT pp.orden, pp.sitio_id, pp.cantidad FROM parada_plantilla pp WHERE pp.ruta_id = :r ORDER BY pp.orden',
    [':r' => (int) $ruta['id']]
);
$T = strtotime('2026-09-21 12:00:00 UTC');
foreach ($plant as $k => $pp) {
    Db::q("INSERT INTO parada_ejecucion
             (id, jornada_id, sitio_id, orden, cantidad_plan, cantidad_real, estado, origen,
              arribo_utc, cierre_utc, conciliacion)
           VALUES (:id, 900, :s, :o, :cp, :cr, 'ejecutada', 'flota', :a, :c, 'doble')",
          [':id' => 9000 + $k, ':s' => (int) $pp['sitio_id'], ':o' => (int) $pp['orden'],
           ':cp' => (int) $pp['cantidad'], ':cr' => (int) $pp['cantidad'],
           ':a' => gmdate('Y-m-d H:i:s', $T + $k * 1800),
           ':c' => gmdate('Y-m-d H:i:s', $T + $k * 1800 + 600)]);
}
// Una parada con una foto y una firma, para que el documento tenga evidencia.
foreach ([['foto', 'a1'], ['firma', 'b2']] as [$tipoEv, $sufijo]) {
    Db::q("INSERT INTO evidencia (uuid, parada_id, jornada_id, tipo, sha256, bytes, completa, creado_utc)
           VALUES (UUID(), 9000, 900, :t, :sha, 8192, 1, '2026-09-21 12:10:00')",
          [':t' => $tipoEv, ':sha' => str_repeat($sufijo, 32)]);
}
$ok(count($plant) > 0, 'la jornada tiene ' . count($plant) . ' paradas del dataset real');

$titulo('2. Se emite un R28 por cada parada de la jornada');
$emitidos = [];
foreach ($plant as $k => $pp) $emitidos[] = Formulario::emitir('R28', 9000 + $k, [], 900);

$ok(count($emitidos) === count($plant), 'salieron todos', count($emitidos) . ' documentos');
$seqs = array_map(static fn($e) => (int) $e['numero_seq'], $emitidos);
$ok($seqs === range(1, count($plant)), 'con numeración consecutiva de F1.4', implode(',', array_slice($seqs, 0, 5)) . '…');
$ok(preg_match('/^R28-A-\d{6}$/', (string) $emitidos[0]['numero']) === 1,
    'y el formato del número', (string) $emitidos[0]['numero']);

$titulo('3. El HTML imprimible');
$html = Documento::html($emitidos[0]['id']);
$ok(str_contains($html, (string) $emitidos[0]['numero']), 'lleva el número', (string) $emitidos[0]['numero']);
$ok(str_contains($html, 'Formulario R28 v1'), 'y la versión del formulario con la que se emitió');
$ok(str_contains($html, 'CAMCA S.A.S.'), 'el emisor congelado (S3)');
$ok(str_contains($html, '30-71792648-6'), 'con su CUIT');
$ok(str_contains($html, 'a1a1a1a1a1a1a1a1'), 'la huella de la evidencia adjunta');
$ok(str_contains($html, 'Firma del receptor'), 'que nombra foto y firma por lo que son');
$ok(str_contains($html, 'no es un certificado'),
    'y dice EN EL PAPEL que todavía no es un certificado');
$ok(str_contains($html, '@page') && str_contains($html, 'A4'), 'trae CSS de impresión A4');
$ok(!str_contains($html, '<script'), 'sin JavaScript: tiene que imprimirse desde cualquier lado');
$ok(!preg_match('/<link[^>]+href=["\']http/i', $html), 'y sin recursos externos');
$ok(str_contains($html, 'GPS del camión'),
    'el origen de la marca se imprime por su peso, no por la sigla interna');

// El campo condicional que no aplica no se imprime vacío.
$ok(!str_contains($html, '>Motivo<'), 'un campo condicional que no aplica no aparece');

$titulo('4. El PDF');
$pdf = Documento::pdf($emitidos[0]['id']);
$ok(str_starts_with($pdf, '%PDF-1.4'), 'arranca con la cabecera de PDF', substr($pdf, 0, 8));
$ok(str_ends_with(trim($pdf), '%%EOF'), 'y termina donde debe');
$ok(str_contains($pdf, '/Type /Catalog') && str_contains($pdf, '/Type /Pages'),
    'tiene catálogo y árbol de páginas');
$ok(preg_match('/\/Count (\d+)/', $pdf, $m) === 1 && (int) $m[1] >= 1,
    'con al menos una página', $m[1] ?? '?');
$ok(str_contains($pdf, 'WinAnsiEncoding'), 'la fuente declara su codificación');
$ok(str_contains($pdf, 'startxref'), 'y la tabla de referencias cruzadas');
$ok(strlen($pdf) > 1500, 'pesa algo razonable', strlen($pdf) . ' bytes');

// El xref tiene que apuntar de verdad al offset declarado.
preg_match('/startxref\s+(\d+)/', $pdf, $mx);
$ok(isset($mx[1]) && substr($pdf, (int) $mx[1], 4) === 'xref',
    'startxref apunta exactamente a la tabla', $mx[1] ?? '?');

// El texto va en WinAnsi: "camión" tiene que salir con la o acentuada de
// CP1252 (0xF3) y no como los dos bytes de UTF-8.
$ok(str_contains($pdf, "cami\xF3n") || str_contains($pdf, 'camion'),
    'los acentos se convierten a la codificación del PDF');
$ok(!str_contains($pdf, "cami\xC3\xB3n"), 'y no quedan bytes UTF-8 crudos adentro');

$numeroPdf = str_replace('-', '', (string) $emitidos[0]['numero']);
$ok(str_contains(str_replace(['\\', '(', ')'], '', $pdf), (string) $emitidos[0]['numero']),
    'el número aparece en el contenido', (string) $emitidos[0]['numero']);

// Una jornada entera en un solo archivo tiene que paginar sola.
$grande = new Pdf();
for ($i = 1; $i <= 120; $i++) $grande->fila('Campo ' . $i, 'Valor razonablemente largo número ' . $i);
$salidaGrande = $grande->salida();
preg_match('/\/Count (\d+)/', $salidaGrande, $mg);
$ok((int) ($mg[1] ?? 0) >= 3, 'y 120 filas generan varias páginas solas', ($mg[1] ?? '?') . ' páginas');

$titulo('5. Lo emitido no cambia aunque cambie todo lo demás');
$htmlAntes = Documento::html($emitidos[0]['id']);
$pdfAntes  = Documento::pdf($emitidos[0]['id']);

// Se corrige la jornada...
Db::q('UPDATE parada_ejecucion SET cantidad_real = 99, origen = :o WHERE id = 9000', [':o' => 'manual']);
// ...y se publica una versión nueva del formulario que elimina un campo.
$v1 = Db::una("SELECT esquema_json FROM formulario_def WHERE tipo = 'R28' AND version = 1");
$esq = json_decode((string) $v1['esquema_json'], true);
foreach ($esq['secciones'] as &$sec) {
    $sec['campos'] = array_values(array_filter($sec['campos'], static fn($c) => $c['clave'] !== 'cantidad_real'));
}
unset($sec);
$j2 = json_encode($esq, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
Db::q("UPDATE formulario_def SET vigente = 0 WHERE tipo = 'R28'");
Db::q("INSERT INTO formulario_def (tipo, version, nombre, esquema_json, esquema_sha, vigente, creado_utc)
       VALUES ('R28', 2, 'Registro de ejecucion', :j, SHA2(:j2, 256), 1, UTC_TIMESTAMP())",
      [':j' => $j2, ':j2' => $j2]);

$ok(Documento::html($emitidos[0]['id']) === $htmlAntes, 'el HTML sale idéntico, byte a byte');
$ok(Documento::pdf($emitidos[0]['id']) === $pdfAntes, 'y el PDF también');
$ok(str_contains($htmlAntes, 'Formulario R28 v1'), 'sigue apuntando a la v1, no a la vigente');

$titulo('6. Borrador y anulado se ven distinto');
Db::q("INSERT INTO parada_ejecucion (id, jornada_id, sitio_id, orden, cantidad_plan, cantidad_real, estado, origen)
       SELECT 9500, 900, MIN(sitio_id), 500, 2, 2, 'ejecutada', 'flota' FROM parada_plantilla");
$borrador = Formulario::emitir('R28', 9500, [], 900, 'borrador');
$hb = Documento::html($borrador['id']);
$ok($borrador['numero'] === null, 'el borrador no consume número');
$ok(str_contains($hb, 'BORRADOR'), 'y lo dice con una marca que cruza la hoja');
$ok(str_contains($hb, 'SIN NÚMERO'), 'donde iría el número');
$ok(str_contains(Documento::pdf($borrador['id']), 'BORRADOR'), 'el PDF también');

Formulario::anular($emitidos[1]['id'], 'Se corrigió la cantidad en campo');
$ha = Documento::html($emitidos[1]['id']);
$ok(str_contains($ha, 'ANULADO'), 'el anulado lleva su marca');
$ok(str_contains($ha, 'Se corrigió la cantidad en campo'), 'y el motivo impreso');
$ok(str_contains($ha, (string) $emitidos[1]['numero']), 'conservando su número');
$ok(str_contains($ha, 'NO se reutiliza'), 'y diciendo que no se reutiliza');

echo PHP_EOL . ($fallas === 0 ? 'TODO VERDE' : $fallas . ' FALLAS') . PHP_EOL;
exit($fallas === 0 ? 0 : 1);
