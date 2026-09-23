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
 *   POST /api/v1/facturacion/aprobar                          aprueba un borrador {id} (F3.4)
 *   POST /api/v1/facturacion/quitar                           saca una línea de un borrador {id, orden, motivo}
 *   POST /api/v1/facturacion/ajuste                           NC o ND sobre una aprobada {propuesta_id, tipo, motivo, lineas}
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

if ($ultimo === 'aprobar') {
    $v = new Validar($datos);
    $id = $v->entero('id', 1, PHP_INT_MAX);
    $v->fin();
    Http::ok(Facturacion::aprobar($id, Policy::id()));
}
if ($ultimo === 'quitar') {
    $v = new Validar($datos);
    $id = $v->entero('id', 1, PHP_INT_MAX);
    $orden = $v->entero('orden', 1, 100000);
    $motivo = $v->texto('motivo', 1, 255);
    $v->fin();
    Http::ok(Facturacion::quitarLinea($id, $orden, $motivo, Policy::id()));
}
if ($ultimo === 'ajuste') {
    $lineas = is_array($datos['lineas'] ?? null) ? $datos['lineas'] : [];
    unset($datos['lineas']);
    $v = new Validar($datos);
    $id = $v->entero('propuesta_id', 1, PHP_INT_MAX);
    $tipo = $v->texto('tipo', 1, 10);
    $motivo = $v->texto('motivo', 1, 255);
    $v->fin();
    Http::creado(Facturacion::ajustar($id, $tipo, $motivo, $lineas, Policy::id()));
}

$v = new Validar($datos);
$cliente = $v->entero('cliente_id', 1, PHP_INT_MAX);
$desde = $v->texto('desde', 10, 10);
$hasta = $v->texto('hasta', 10, 10);
$v->fin();
Http::creado(Facturacion::crear($cliente, $desde, $hasta, Policy::id()));
