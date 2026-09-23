<?php
declare(strict_types=1);
if (!defined('CAMCA_BOOT')) { http_response_code(404); exit; }

/**
 * Propuesta de facturación. Paso F3.3.
 *
 *   GET  /api/v1/facturacion[?cliente_id=]                    propuestas y lo que espera facturarse
 *   GET  /api/v1/facturacion/previa?cliente_id=&desde=&hasta=  lo que saldría, sin guardar
 *   GET  /api/v1/facturacion/{id}                             una propuesta con sus líneas
 *   POST /api/v1/facturacion                                  la arma {cliente_id, desde, hasta}
 *   POST /api/v1/facturacion/descartar                        descarta un borrador {id, motivo}
 */

$metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$ruta = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';
$ultimo = rawurldecode((string) basename($ruta));

if ($metodo === 'GET') {
    if ($ultimo === 'previa') {
        $v = new Validar($_GET);
        $cliente = $v->entero('cliente_id', 1, PHP_INT_MAX);
        $desde = $v->texto('desde', 10, 10);
        $hasta = $v->texto('hasta', 10, 10);
        $v->fin();
        Http::ok(Facturacion::previsualizar($cliente, $desde, $hasta));
    }
    if (ctype_digit($ultimo)) {
        Http::ok(Facturacion::leer((int) $ultimo));
    }
    $cliente = isset($_GET['cliente_id']) && ctype_digit((string) $_GET['cliente_id']) ? (int) $_GET['cliente_id'] : null;
    Http::ok([
        'propuestas'   => Facturacion::listar($cliente),
        'por_facturar' => Facturacion::porFacturar(),
        'iva_alicuota_pb' => Facturacion::alicuota(),
    ]);
}

$datos = Http::cuerpo();
if ($ultimo === 'descartar') {
    $v = new Validar($datos);
    $id = $v->entero('id', 1, PHP_INT_MAX);
    $motivo = $v->texto('motivo', 1, 255);
    $v->fin();
    Http::ok(Facturacion::descartar($id, $motivo, Policy::id()));
}

$v = new Validar($datos);
$cliente = $v->entero('cliente_id', 1, PHP_INT_MAX);
$desde = $v->texto('desde', 10, 10);
$hasta = $v->texto('hasta', 10, 10);
$v->fin();
Http::creado(Facturacion::crear($cliente, $desde, $hasta, Policy::id()));
