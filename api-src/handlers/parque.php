<?php
declare(strict_types=1);
if (!defined('CAMCA_BOOT')) { http_response_code(404); exit; }

/**
 * El parque de baños por punto. Fase 6, paso FC.6.
 *
 *   GET  /api/v1/parque?cliente_id=7&mes=2026-10   por punto: hoy, el mes, sus tramos, los controles y los movimientos
 *   POST /api/v1/parque/movimiento                 { uuid, sitio_id, tipo, fecha, cantidad, nota?, desactivado?,
 *                                                    confirmado?: [...], reemplaza_id? + motivo (corregir) }
 *   POST /api/v1/parque/anular                     { id, motivo }
 *
 * «Hoy» lo pone el servidor (Parque::hoy): nunca sale del pedido.
 */

$ruta = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';
$que = basename($ruta);
$admin = Policy::rol() === Policy::ADMIN;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $cliente = $_GET['cliente_id'] ?? '';
    $mes = $_GET['mes'] ?? '';
    if (!is_string($cliente) || !preg_match('/^[1-9]\d{0,9}$/', $cliente)) throw new ErrorValidacion(['cliente_id' => 'Falta el cliente.']);
    if (!is_string($mes)) throw new ErrorValidacion(['mes' => 'El mes va como 2026-10.']);
    Http::ok(Parque::estado((int) $cliente, $mes, Policy::id(), $admin));
}

$cuerpo = Http::cuerpo();
if ($que === 'movimiento') {
    $r = Parque::registrar($cuerpo, Policy::id(), $admin);
    Http::ok($r, $r['cambio'] ? 201 : 200);
}

if ($que === 'anular') {
    $v = new Validar($cuerpo);
    $id = (int) $v->entero('id', 1, PHP_INT_MAX);
    $motivo = (string) $v->texto('motivo', 1, 255);
    $v->fin();
    Http::ok(Parque::anular($id, $motivo, Policy::id(), $admin));
}

throw new ErrorNoEncontrado('Ruta no encontrada.');
