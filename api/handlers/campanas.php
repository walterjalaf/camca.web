<?php
declare(strict_types=1);
if (!defined('CAMCA_BOOT')) { http_response_code(404); exit; }

/**
 * El panel de campañas de la oficina. Fase 5, paso FJ.13.
 *
 *   GET  /api/v1/campanas/dia?fecha=2026-10-09     turnos, baños con fotos, odómetro, combustible
 *   GET  /api/v1/campanas/fuera-inventario         los números sin conciliar y los baños del inventario
 *   POST /api/v1/campanas/conciliar                { servicio_uuid, activo_id }
 *   GET  /api/v1/campanas/consumo?periodo=2026-09  litros y km por camioneta en el mes
 *
 * Las fotos se piden aparte, por GET /evidencia/{uuid}, cuando se abren.
 */

$ruta = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';
$que = basename($ruta);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $v = new Validar(Http::cuerpo());
    $uuid = (string) $v->texto('servicio_uuid', 36, 36);
    $activo = (int) $v->entero('activo_id', 1, PHP_INT_MAX);
    $v->fin();
    Http::ok(PanelCampana::conciliar($uuid, $activo, Policy::id()));
}

if ($que === 'dia') {
    $fecha = $_GET['fecha'] ?? '';
    if (!is_string($fecha)) throw new ErrorValidacion(['fecha' => 'La fecha va como 2026-10-09.']);
    Http::ok(PanelCampana::dia(Tarifa::fechaValida($fecha, 'fecha')));
}

if ($que === 'fuera-inventario') {
    Http::ok(PanelCampana::fueraDeInventario());
}

if ($que === 'consumo') {
    $periodo = $_GET['periodo'] ?? '';
    if (!is_string($periodo)) throw new ErrorValidacion(['periodo' => 'El mes va como 2026-09.']);
    Http::ok(PanelCampana::consumo($periodo));
}

throw new ErrorNoEncontrado('Ruta no encontrada.');
