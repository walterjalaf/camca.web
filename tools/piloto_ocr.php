<?php
declare(strict_types=1);

/**
 * Medición del piloto de OCR (F4.4 / F4.5): precisión por campo, errores
 * típicos, costo por remito y demora, sobre el set etiquetado de
 * tools/ocr_set contra la API real de Claude.
 *
 * Uso:
 *   ANTHROPIC_API_KEY=sk-ant-...  php tools/piloto_ocr.php [--modelo=claude-opus-5] [--effort=high]
 *
 * Escribe docs/piloto-ocr/resultados-<fecha>-<modelo>.json y reescribe
 * docs/piloto-ocr/RESULTADOS.md. Cada corrida GASTA: con el set de 16 fotos y
 * claude-opus-5, del orden de 0,20 USD (el número exacto lo mide la corrida).
 *
 * Sin clave no mide nada y lo dice: no hay números inventados. Con
 * --url=http://127.0.0.1:PUERTO corre contra tools/ocr_mock.php (lo usa
 * tools/prueba_ocr.php para probar este mismo medidor).
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }

$opts = getopt('', ['modelo::', 'effort::', 'url::', 'salida::', 'clave::']);
$raiz = dirname(__DIR__);
$modelo = (string) ($opts['modelo'] ?? 'claude-opus-5');
$clave = (string) ($opts['clave'] ?? getenv('ANTHROPIC_API_KEY') ?: '');
if ($clave === '') {
    fwrite(STDERR, "Sin clave no se mide nada. Corré:\n  ANTHROPIC_API_KEY=sk-ant-... php tools/piloto_ocr.php\n");
    exit(2);
}
$salida = (string) ($opts['salida'] ?? $raiz . '/docs/piloto-ocr');

// Una carpeta privada mínima: el medidor no usa base, sólo la configuración del OCR.
$priv = sys_get_temp_dir() . '/camca_piloto_ocr_' . getmypid();
@mkdir($priv, 0700, true);
$cfg = ['entorno' => 'staging', 'rutas' => ['logs' => $priv], 'ocr' => ['anthropic_api_key' => $clave, 'modelo' => $modelo]];
if (isset($opts['url'])) $cfg['ocr']['url'] = (string) $opts['url'];
if (isset($opts['effort'])) $cfg['ocr']['effort'] = (string) $opts['effort'];
file_put_contents($priv . '/config.php', '<?php return ' . var_export($cfg, true) . ";\n");
putenv('CAMCA_PRIV=' . $priv);
register_shutdown_function(static function () use ($priv) { @unlink($priv . '/config.php'); array_map('unlink', glob($priv . '/*') ?: []); @rmdir($priv); });

$api = is_file($raiz . '/dist/api/lib/bootstrap.php') ? $raiz . '/dist/api' : $raiz . '/api-src';
require $api . '/lib/bootstrap.php';

$etiquetas = json_decode((string) file_get_contents(__DIR__ . '/ocr_set/etiquetas.json'), true);
$aciertos = array_fill_keys(Ocr::CAMPOS, 0);
$filas = [];
$costo = 0;
$ms = 0;
$errores = [];
$marcadosBien = 0;
$erroresCampo = 0;
foreach ($etiquetas as $e) {
    $bytes = (string) file_get_contents(__DIR__ . '/ocr_set/' . $e['archivo']);
    try {
        $x = Ocr::extraer($bytes, 'image/jpeg');
    } catch (Throwable $t) {
        $uso = $t instanceof ErrorOcr ? $t->uso : ['costo_usd_micros' => 0, 'duracion_ms' => 0];
        $costo += (int) $uso['costo_usd_micros'];
        $ms += (int) $uso['duracion_ms'];
        $filas[] = ['archivo' => $e['archivo'], 'caso' => $e['caso'], 'error' => $t->getMessage()];
        fwrite(STDERR, $e['archivo'] . ': ' . $t->getMessage() . "\n");
        continue;
    }
    $cmp = Ocr::comparar($e['campos'], $x['campos']);
    foreach ($cmp as $c => $igual) {
        if ($igual) { $aciertos[$c]++; continue; }
        $erroresCampo++;
        if (in_array($c, $x['dudosos'], true)) $marcadosBien++;
        $errores[] = ['archivo' => $e['archivo'], 'caso' => $e['caso'], 'campo' => $c, 'esperado' => $e['campos'][$c],
                      'obtenido' => $x['campos'][$c], 'marcado_dudoso' => in_array($c, $x['dudosos'], true)];
    }
    $costo += $x['costo_usd_micros'];
    $ms += $x['duracion_ms'];
    $filas[] = ['archivo' => $e['archivo'], 'caso' => $e['caso'], 'modelo' => $x['modelo'], 'tokens_entrada' => $x['tokens_entrada'],
                'tokens_salida' => $x['tokens_salida'], 'costo_usd_micros' => $x['costo_usd_micros'], 'duracion_ms' => $x['duracion_ms'],
                'campos_bien' => count(array_filter($cmp)), 'dudosos' => $x['dudosos']];
    fwrite(STDERR, sprintf("%s  %d/%d campos  %s USD\n", $e['archivo'], count(array_filter($cmp)), count($cmp), number_format($x['costo_usd_micros'] / 1e6, 4)));
}
$n = count($etiquetas);
$procesados = count(array_filter($filas, static fn($f) => !isset($f['error'])));
$resultado = [
    'fecha' => gmdate('c'), 'modelo_pedido' => $modelo, 'set' => 'tools/ocr_set (' . $n . ' fotos sintéticas etiquetadas)',
    'fotos' => $n, 'procesadas' => $procesados, 'fallidas' => $n - $procesados,
    'precision_por_campo' => array_map(static fn($a) => round($a / $n, 4), $aciertos),
    'precision_global' => round(array_sum($aciertos) / ($n * count(Ocr::CAMPOS)), 4),
    'remitos_perfectos' => count(array_filter($filas, static fn($f) => ($f['campos_bien'] ?? -1) === count(Ocr::CAMPOS))),
    'errores_marcados_dudosos' => $erroresCampo === 0 ? null : round($marcadosBien / $erroresCampo, 4),
    'costo_total_usd' => round($costo / 1e6, 6), 'costo_por_remito_usd' => round($costo / 1e6 / max(1, $n), 6),
    'demora_promedio_ms' => (int) round($ms / max(1, $n)),
    'errores' => $errores, 'detalle' => $filas,
];
@mkdir($salida, 0775, true);
$archivo = $salida . '/resultados-' . gmdate('Y-m-d') . '-' . preg_replace('/[^a-z0-9.-]/', '', $modelo) . '.json';
file_put_contents($archivo, json_encode($resultado, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");

$md = "# Piloto OCR — resultados medidos\n\nGenerado por `php tools/piloto_ocr.php` el " . gmdate('Y-m-d H:i') . " UTC. No se edita a mano.\n\n" .
    "| | |\n|---|---|\n| Modelo | `{$modelo}` |\n| Set | {$resultado['set']} |\n| Procesadas | {$procesados} de {$n} |\n" .
    '| Precisión global (campos) | ' . number_format($resultado['precision_global'] * 100, 1, ',', '') . " % |\n" .
    "| Remitos sin ningún error | {$resultado['remitos_perfectos']} de {$n} |\n" .
    '| Errores que el modelo marcó como dudosos | ' . ($resultado['errores_marcados_dudosos'] === null ? '—' : number_format($resultado['errores_marcados_dudosos'] * 100, 0) . ' %') . " |\n" .
    '| Costo por remito | ' . number_format($resultado['costo_por_remito_usd'], 4, ',', '') . " USD |\n" .
    '| Demora promedio | ' . number_format($resultado['demora_promedio_ms'] / 1000, 1, ',', '') . " s |\n\n" .
    "## Precisión por campo\n\n| Campo | Precisión |\n|---|---|\n" .
    implode('', array_map(static fn($c, $p) => "| {$c} | " . number_format($p * 100, 1, ',', '') . " % |\n", array_keys($resultado['precision_por_campo']), $resultado['precision_por_campo'])) .
    "\n## Errores\n\n" . ($errores === [] ? "Ninguno.\n" : "| Foto | Caso | Campo | Esperado | Obtenido | ¿Dudoso? |\n|---|---|---|---|---|---|\n" .
    implode('', array_map(static fn($x) => '| ' . $x['archivo'] . ' | ' . $x['caso'] . ' | ' . $x['campo'] . ' | ' . json_encode($x['esperado'], JSON_UNESCAPED_UNICODE) .
        ' | ' . json_encode($x['obtenido'], JSON_UNESCAPED_UNICODE) . ' | ' . ($x['marcado_dudoso'] ? 'sí' : 'no') . " |\n", $errores)));
file_put_contents($salida . '/RESULTADOS.md', $md);
echo json_encode(['precision_global' => $resultado['precision_global'], 'costo_por_remito_usd' => $resultado['costo_por_remito_usd'],
                  'archivo' => $archivo], JSON_UNESCAPED_SLASHES), PHP_EOL;
exit($procesados === $n ? 0 : 1);
