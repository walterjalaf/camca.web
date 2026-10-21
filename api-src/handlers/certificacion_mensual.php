<?php
declare(strict_types=1);
if (!defined('CAMCA_BOOT')) { http_response_code(404); exit; }

/**
 * Certificación mensual por cliente. Fase 5, paso FJ.12.
 *
 *   GET  /api/v1/certificaciones-mensuales?cliente_id=      las emitidas y anuladas
 *   GET  /api/v1/certificacion-mensual/previa?cliente_id=&periodo=2026-09[&formato=html|pdf]
 *                                                           el mes como saldría hoy, sin emitir
 *   POST /api/v1/certificacion-mensual                      emite { cliente_id, periodo, confirmacion? }
 *                                                           (confirmacion: la «sha» de la vista previa)
 *   POST /api/v1/certificacion-mensual?accion=anular        { certificacion_id, motivo }
 *   GET  /api/v1/certificacion-mensual/{id}[?formato=html|pdf]
 *
 * Como el remito, la emitida se dibuja desde lo CONGELADO.
 */

$metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$ruta = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';

$servir = static function (string $formato, callable $html, callable $pdf, string $nombre): void {
    if ($formato === 'html') {
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store, private');
        header('X-Robots-Tag: noindex, nofollow');
        echo $html();
        exit;
    }
    if ($formato === 'pdf') {
        $b = $pdf();
        header('Content-Type: application/pdf');
        header('Content-Length: ' . strlen($b));
        header('Content-Disposition: inline; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '', $nombre) . '.pdf"');
        header('Cache-Control: no-store, private');
        header('X-Robots-Tag: noindex, nofollow');
        echo $b;
        exit;
    }
};

if ($metodo === 'POST') {
    $datos = Http::cuerpo();
    if (($_GET['accion'] ?? '') === 'anular') {
        $v = new Validar($datos);
        $id = (int) $v->entero('certificacion_id', 1, PHP_INT_MAX);
        $motivo = (string) $v->texto('motivo', 3, 255);
        $v->fin();
        CertificacionMensual::anular($id, $motivo, Policy::id());
        Http::ok(['anulada' => $id]);
    }
    $v = new Validar($datos);
    $clienteId = (int) $v->entero('cliente_id', 1, PHP_INT_MAX);
    $periodo = (string) $v->texto('periodo', 7, 7);
    // La huella de la vista previa que se miró (FC.2): se emite eso o nada.
    $confirmacion = $v->texto('confirmacion', 64, 64, false);
    $v->fin();
    Http::creado(CertificacionMensual::emitir($clienteId, $periodo, Policy::id(), $confirmacion));
}

if (str_ends_with($ruta, '/certificaciones-mensuales')) {
    $c = $_GET['cliente_id'] ?? null;
    Http::ok(['certificaciones' => CertificacionMensual::lista(is_string($c) && ctype_digit($c) ? (int) $c : null)]);
}

$formato = is_string($_GET['formato'] ?? null) ? $_GET['formato'] : 'json';

if (str_ends_with($ruta, '/certificacion-mensual/previa')) {
    $c = $_GET['cliente_id'] ?? '';
    $periodo = $_GET['periodo'] ?? '';
    if (!is_string($c) || !ctype_digit($c) || !is_string($periodo)) {
        throw new ErrorValidacion(['cliente_id' => 'Falta el cliente y el mes (2026-09).']);
    }
    $clienteId = (int) $c;
    $servir($formato,
        static fn() => CertificacionMensual::htmlPrevia($clienteId, $periodo),
        static fn() => CertificacionMensual::pdfPrevia($clienteId, $periodo),
        'Certificacion_borrador_' . $periodo);
    $viva = Db::una("SELECT id, numero FROM certificacion_mensual WHERE unico_activo = :v", [':v' => 'CERT-' . $clienteId . '-' . $periodo]);
    $previa = CertificacionMensual::armar($clienteId, $periodo);
    Http::ok(['previa' => $previa, 'sha' => CertificacionMensual::huella($previa),
              'emitida' => $viva === null ? null : ['id' => (int) $viva['id'], 'numero' => (string) $viva['numero']]]);
}

$partes = explode('/', trim($ruta, '/'));
$id = (int) end($partes);
if ($id <= 0) throw new ErrorNoEncontrado('No existe esa certificación.');
$c = CertificacionMensual::leer($id);
$servir($formato,
    static fn() => CertificacionMensual::html($id),
    static fn() => CertificacionMensual::pdf($id),
    $c['numero']);
Http::ok($c);
