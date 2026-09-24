<?php
declare(strict_types=1);

/**
 * La API de mensajes de Claude, SIMULADA, para probar el piloto de OCR sin
 * clave y sin gastar. Se levanta con:
 *
 *   OCR_MOCK_DIR=/tmp/x  php -S 127.0.0.1:PUERTO tools/ocr_mock.php
 *
 * No finge leer: reconoce las fotos del set etiquetado (tools/ocr_set) por su
 * huella y contesta su etiqueta, con los errores que se le fijan abajo. Lo que
 * sí hace de verdad es CONTROLAR EL PEDIDO: si falta una cabecera, el modelo
 * no es el configurado, la imagen no viaja en base64 o el esquema no es el de
 * salida estructurada, contesta 400 diciendo qué está mal, como la API real.
 *
 * Estado en OCR_MOCK_DIR: clave.txt (la clave que acepta), pedidos.log (una
 * línea por pedido) y contadores para simular caídas.
 */

$dir = rtrim((string) getenv('OCR_MOCK_DIR'), '/\\');
header('Content-Type: application/json');
$error = static function (int $http, string $tipo, string $msg) {
    http_response_code($http);
    echo json_encode(['type' => 'error', 'error' => ['type' => $tipo, 'message' => $msg]]);
    exit;
};

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') $error(405, 'invalid_request_error', 'POST /v1/messages');
$clave = trim((string) @file_get_contents($dir . '/clave.txt'));
if (($_SERVER['HTTP_X_API_KEY'] ?? '') !== $clave || $clave === '') $error(401, 'authentication_error', 'invalid x-api-key');
if (($_SERVER['HTTP_ANTHROPIC_VERSION'] ?? '') !== '2023-06-01') $error(400, 'invalid_request_error', 'anthropic-version: falta o no es 2023-06-01');

$p = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($p)) $error(400, 'invalid_request_error', 'el cuerpo no es JSON');
$esperado = trim((string) @file_get_contents($dir . '/modelo.txt')) ?: 'claude-opus-5';
if (($p['model'] ?? '') !== $esperado) $error(400, 'invalid_request_error', 'model: se esperaba ' . $esperado);
if (!is_int($p['max_tokens'] ?? null) || $p['max_tokens'] < 1024) $error(400, 'invalid_request_error', 'max_tokens');
if (isset($p['fallbacks'])) {
    if ($p['fallbacks'] !== 'default' || !str_contains($_SERVER['HTTP_ANTHROPIC_BETA'] ?? '', 'server-side-fallback-2026-07-01')) {
        $error(400, 'invalid_request_error', 'fallbacks "default" va con el beta server-side-fallback-2026-07-01');
    }
}
$fmt = $p['output_config']['format'] ?? null;
if (($fmt['type'] ?? '') !== 'json_schema' || ($fmt['schema']['additionalProperties'] ?? null) !== false || !isset($fmt['schema']['properties'])) {
    $error(400, 'invalid_request_error', 'output_config.format: json_schema con additionalProperties false');
}
foreach (['temperature', 'top_p', 'top_k', 'output_format'] as $prohibido) {
    if (array_key_exists($prohibido, $p)) $error(400, 'invalid_request_error', $prohibido . ' no se admite en este modelo');
}
$contenido = $p['messages'][0]['content'] ?? null;
$img = $contenido[0] ?? null;
if (($p['messages'][0]['role'] ?? '') !== 'user' || ($img['type'] ?? '') !== 'image' || ($img['source']['type'] ?? '') !== 'base64'
    || !in_array($img['source']['media_type'] ?? '', ['image/jpeg', 'image/png'], true) || ($contenido[1]['type'] ?? '') !== 'text') {
    $error(400, 'invalid_request_error', 'messages[0]: una imagen base64 y después el texto');
}
$bytes = base64_decode((string) $img['source']['data'], true);
if ($bytes === false) $error(400, 'invalid_request_error', 'la imagen no es base64 válido');
$sha = hash('sha256', $bytes);
file_put_contents($dir . '/pedidos.log', $sha . "\n", FILE_APPEND);

// --- Casos especiales, por el contenido de la foto --------------------------
if (str_contains($bytes, 'RECHAZO')) {
    echo json_encode(['id' => 'msg_mock', 'type' => 'message', 'role' => 'assistant', 'model' => $esperado, 'content' => [],
                      'stop_reason' => 'refusal', 'stop_details' => ['type' => 'refusal', 'category' => null, 'explanation' => 'mock'],
                      'usage' => ['input_tokens' => 0, 'output_tokens' => 0]]);
    exit;
}
if (str_contains($bytes, 'CAIDA')) {
    $n = (int) @file_get_contents($dir . '/caidas.txt') + 1;
    file_put_contents($dir . '/caidas.txt', (string) $n);
    if ($n <= 1) $error(529, 'overloaded_error', 'Overloaded');
}

// --- Las etiquetas, con errores fijados -------------------------------------
$etiquetas = json_decode((string) file_get_contents(__DIR__ . '/ocr_set/etiquetas.json'), true);
$campos = null;
$archivo = null;
foreach ($etiquetas as $e) {
    if (hash_file('sha256', __DIR__ . '/ocr_set/' . $e['archivo']) === $sha) { $campos = $e['campos']; $archivo = $e['archivo']; break; }
}
if ($campos === null) {
    // Una foto que no es del set: lo que vería un modelo frente a un papel vacío.
    $campos = array_fill_keys(['numero', 'fecha', 'cliente', 'sitio', 'servicio', 'cantidad', 'receptor', 'firmado', 'observaciones'], null);
    $dudosos = array_keys($campos);
} else {
    $dudosos = [];
    // Tres errores conocidos: uno que el modelo marca como dudoso y dos que no.
    if ($archivo === 'remito-03.jpg') { $campos['cantidad'] = ($campos['cantidad'] ?? 0) + 3; $dudosos[] = 'cantidad'; }
    if ($archivo === 'remito-10.jpg') { $campos['cliente'] = strrev((string) $campos['cliente']); }
    if ($archivo === 'remito-07.jpg') { $campos['fecha'] = '19' . substr((string) $campos['fecha'], 2); }
}
echo json_encode([
    'id' => 'msg_mock_' . substr($sha, 0, 8), 'type' => 'message', 'role' => 'assistant', 'model' => $esperado,
    'content' => [['type' => 'text', 'text' => json_encode($campos + ['dudosos' => $dudosos], JSON_UNESCAPED_UNICODE)]],
    'stop_reason' => 'end_turn', 'stop_details' => null,
    'usage' => ['input_tokens' => 1500, 'output_tokens' => 180, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 0],
], JSON_UNESCAPED_UNICODE);
