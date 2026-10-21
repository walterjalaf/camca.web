<?php
declare(strict_types=1);
if (!defined('CAMCA_BOOT')) { http_response_code(404); exit; }

/**
 * GET /api/v1/tesela/{z}/{x}/{y}
 *
 * Una tesela del mapa de calles del panel de oficina. Sale de lo guardado en
 * camca_priv/teselas o se le pide al proveedor en ese momento (Teselas.php
 * explica por qué pasa por el servidor y qué sigue prohibido).
 *
 * Pide sesión de oficina: sin eso sería un proxy de mapas abierto a cualquiera,
 * a nombre de CAMCA y con el ancho de banda de CAMCA.
 *
 * Lo que no hay se contesta 404 y nada más. La pantalla deja ese cuadro sin
 * fondo y sigue: un mapa al que le falta una tesela no es un error.
 */

$partes = explode('/', trim(parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '', '/'));
[$z, $x, $y] = array_slice($partes, -3) + [null, null, null];

foreach ([$z, $x, $y] as $n) {
    if (!is_string($n) || !ctype_digit($n) || strlen($n) > 7) throw new ErrorNoEncontrado('No hay tesela.');
}

$t = Teselas::obtener((int) $z, (int) $x, (int) $y);
if ($t === null) throw new ErrorNoEncontrado('No hay tesela.');

header('Content-Type: ' . $t['mime']);
header('Content-Length: ' . (int) filesize($t['ruta']));
header('X-Content-Type-Options: nosniff');
// Privada: la pide una sesión. Larga: una tesela no cambia de un día para
// otro. En el hosting, el .htaccess de la API pisa esta cabecera con no-store,
// y por eso la pantalla guarda las teselas por su cuenta (teselas.js).
header('Cache-Control: private, max-age=604800');
readfile($t['ruta']);
exit;
