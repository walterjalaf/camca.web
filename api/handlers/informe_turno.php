<?php
declare(strict_types=1);
if (!defined('CAMCA_BOOT')) { http_response_code(404); exit; }

/**
 * El informe del turno. Fase 5, paso FJ.11.
 *
 *   GET  /api/v1/turno/{uuid}/informe   (chofer de la jornada o de su cuadrilla, oficina) el PDF
 *   POST /api/v1/turno/{uuid}/enlace    (ídem) un enlace firmado para mandar por WhatsApp
 *   GET  /api/v1/informe-turno/{uuid}?vence=&firma=   (sin sesión) el PDF por el enlace
 *
 * El enlace es para quien recibe el WhatsApp, que no tiene sesión: va firmado
 * y vence (S25). Una firma que no cierra da 404, como un turno que no existe;
 * uno vencido da 410 y lo dice.
 */

$ruta = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';
$uuidRe = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

$servir = static function (string $uuid): never {
    $pdf = InformeTurno::pdf($uuid);
    $d = InformeTurno::datos($uuid);
    $nombre = 'Turno_' . ($d['turno']['fecha'] ?? '') . '_' . (InformeTurno::NOMBRES[$d['turno']['turno'] ?? ''] ?? 'turno') . '.pdf';
    header('Content-Type: application/pdf');
    header('Content-Length: ' . strlen($pdf));
    header('Content-Disposition: inline; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '', iconv('UTF-8', 'ASCII//TRANSLIT', $nombre) ?: 'Turno.pdf') . '"');
    header('Cache-Control: no-store, private');
    header('X-Robots-Tag: noindex, nofollow');
    echo $pdf;
    exit;
};

if (preg_match('#/informe-turno/(' . $uuidRe . ')$#', strtolower($ruta), $m)) {
    InformeTurno::verificarEnlace($m[1], $_GET['vence'] ?? '', $_GET['firma'] ?? '');
    $servir($m[1]);
}

if (!preg_match('#/turno/(' . $uuidRe . ')/(informe|enlace)$#', strtolower($ruta), $m)) {
    throw new ErrorNoEncontrado('No existe ese turno.');
}
[, $uuid, $que] = $m;

// Un chofer sólo el de su jornada (o de su cuadrilla). 404, nunca 403.
$tr = Db::una('SELECT jornada_id, chofer_id FROM turno WHERE uuid = :u', [':u' => $uuid]);
$jornada = $tr['jornada_id'] ?? null;
// El chofer del turno, aunque la jornada la haya tomado otro (un turno
// importado de la app de Juli, por ejemplo), o la cuadrilla de la jornada.
if ($jornada === null || (Policy::esChofer() && (int) $tr['chofer_id'] !== Policy::id() && !Jornada::puedeEscribir((int) $jornada, Policy::id()))) {
    throw new ErrorNoEncontrado('No existe ese turno.');
}

if ($que === 'enlace') {
    Http::ok(InformeTurno::enlace($uuid) + ['dias' => InformeTurno::diasEnlace()]);
}
$servir($uuid);
