<?php
declare(strict_types=1);
if (!defined('CAMCA_BOOT')) { http_response_code(404); exit; }

/**
 * Portal del cliente. Paso F3.10.
 *
 *   GET /api/v1/portal                          sus remitos, cuáles están certificados, y sus desvíos
 *   GET /api/v1/portal/remito/{id}?formato=     un remito suyo, en HTML o PDF
 *   GET /api/v1/portal/certificacion/{id}?formato=   una certificación mensual suya (FJ.14)
 *
 * Desde la Fase 5 (FJ.14) también los baños atendidos día por día, con su
 * número, y las certificaciones mensuales. Las fotos NO (supuesto S33): las
 * ve el cliente cuando apruebe verlas (H24).
 *
 * AISLAMIENTO. Todo se filtra por el cliente de la SESIÓN, nunca por un
 * parámetro del pedido. Un remito de otro cliente contesta exactamente lo
 * mismo que uno que no existe (404, mismo cuerpo): si contestara 403, el
 * cliente podría recorrer números y saber cuántos remitos emite CAMCA y
 * cuáles son de otros. Las rutas de la oficina también le dan 404 (Policy).
 *
 * Lo del cliente incluye lo de los clientes que se fusionaron en él (F3.1):
 * los remitos conservan el cliente con que se emitieron.
 */

$u = Policy::usuario();
$clienteId = (int) Db::col('SELECT cliente_id FROM usuario WHERE id = :u', [':u' => $u['id']]);
if ($clienteId === 0) throw new ErrorNoEncontrado('Ruta no encontrada.');
$ids = Facturacion::clientesDe($clienteId);
$marcas = implode(',', array_map('intval', $ids));

$ruta = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';
if (preg_match('#/portal/remito/(\d+)$#', $ruta, $m)) {
    $id = (int) $m[1];
    // La misma respuesta para «no existe» y «no es tuyo».
    $propio = Db::col("SELECT id FROM remito WHERE id = :i AND cliente_id IN ($marcas)", [':i' => $id]);
    if ($propio === null) throw new ErrorNoEncontrado('No encontrado.');
    $formato = is_string($_GET['formato'] ?? null) ? $_GET['formato'] : 'html';
    if ($formato === 'pdf') {
        $r = Remito::leer($id);
        $pdf = Remito::pdf($id);
        header('Content-Type: application/pdf');
        header('Content-Length: ' . strlen($pdf));
        header('Content-Disposition: inline; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '', $r['numero']) . '.pdf"');
    } else {
        $pdf = Remito::html($id);
        header('Content-Type: text/html; charset=utf-8');
    }
    header('Cache-Control: no-store, private');
    header('X-Robots-Tag: noindex, nofollow');
    Hash::auditar('portal', $id, 'remito_visto', ['usuario' => $u['id'], 'formato' => $formato]);
    echo $pdf;
    exit;
}

if (preg_match('#/portal/certificacion/(\d+)$#', $ruta, $m)) {
    $id = (int) $m[1];
    // Como el remito: la misma respuesta para «no existe» y «no es tuya».
    $propia = Db::col("SELECT id FROM certificacion_mensual WHERE id = :i AND cliente_id IN ($marcas)", [':i' => $id]);
    if ($propia === null) throw new ErrorNoEncontrado('No encontrado.');
    $formato = is_string($_GET['formato'] ?? null) ? $_GET['formato'] : 'html';
    if ($formato === 'pdf') {
        $c = CertificacionMensual::leer($id);
        $doc = CertificacionMensual::pdf($id);
        header('Content-Type: application/pdf');
        header('Content-Length: ' . strlen($doc));
        header('Content-Disposition: inline; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '', $c['numero']) . '.pdf"');
    } else {
        $doc = CertificacionMensual::html($id);
        header('Content-Type: text/html; charset=utf-8');
    }
    header('Cache-Control: no-store, private');
    header('X-Robots-Tag: noindex, nofollow');
    Hash::auditar('portal', $id, 'certificacion_vista', ['usuario' => $u['id'], 'formato' => $formato]);
    echo $doc;
    exit;
}

$cliente = Db::una('SELECT nombre, razon_social FROM cliente WHERE id = :c', [':c' => $clienteId]);
$remitos = array_map(static fn($r) => [
    'id' => (int) $r['id'], 'numero' => $r['numero'], 'fecha' => $r['fecha'], 'estado' => $r['estado'],
    'conformidad' => $r['conformidad'], 'sitio' => $r['sitio'],
    'certificado' => in_array($r['flujo'], ['certificado', 'facturable', 'facturado'], true) && $r['estado'] === 'emitido',
    'codigo' => $r['codigo_verificacion'],
], Db::todas("SELECT r.id, r.numero, r.fecha, r.estado, r.conformidad, r.codigo_verificacion, s.nombre AS sitio, pe.flujo
                FROM remito r JOIN sitio s ON s.id = r.sitio_id JOIN parada_ejecucion pe ON pe.id = r.parada_id
               WHERE r.cliente_id IN ($marcas) AND r.fecha >= CURDATE() - INTERVAL 180 DAY
               ORDER BY r.fecha DESC, r.numero_seq DESC LIMIT 500"));

// Los desvíos de sus sitios en los últimos 90 días, sólo los que dicen algo
// del servicio que recibió (S15). Los de jornada (km de la ruta entera) no
// son de un cliente; «fuera de orden» es la hoja de ruta de CAMCA, no su
// servicio; y «evidencia» es el control interno sobre el chofer, que la
// oficina revisa antes de concluir nada.
$visibles = ['omitida', 'fuera_de_horario', 'cantidad_distinta'];
$hasta = gmdate('Y-m-d', time() - 3 * 3600);
$desde = gmdate('Y-m-d', time() - 3 * 3600 - 89 * 86400);
$desvios = [];
foreach ($ids as $cid) {
    foreach (Desvios::entre($desde, $hasta, ['cliente_id' => $cid])['desvios'] as $d) {
        if (!in_array($d['tipo'], $visibles, true)) continue;
        $detalle = (string) ($d['detalle'] ?? '');
        if ($d['tipo'] === 'omitida') {
            $motivo = trim((string) ($d['valores']['motivo'] ?? ''));
            $detalle = in_array($motivo, Desvios::MOTIVOS_FRECUENTES, true)
                ? 'No se hizo: ' . $motivo . '.'
                : 'No se hizo. Por el motivo, consultá con CAMCA.';
        }
        $desvios[] = ['fecha' => $d['fecha'], 'tipo' => Desvios::TIPOS[$d['tipo']] ?? $d['tipo'], 'sitio' => $d['sitio'] ?? null,
                      'detalle' => $detalle];
    }
}
usort($desvios, static fn($a, $b) => strcmp($b['fecha'], $a['fecha']));

// Los baños atendidos día por día en sus sitios, con el número que tienen
// pintado (FJ.14): lo que Los Azules recibía en el PDF de cada turno, sin
// las fotos (S33). Últimos 60 días.
$dias = [];
foreach (Db::todas(
    "SELECT j.fecha, s.nombre AS sitio, su.tipo, su.numero, a.identificador, su.litros, su.hora_utc
       FROM servicio_unidad su
       JOIN jornada j ON j.id = su.jornada_id
       JOIN parada_ejecucion pe ON pe.id = su.parada_id
       JOIN sitio s ON s.id = pe.sitio_id
       LEFT JOIN activo a ON a.id = su.activo_id
      WHERE s.cliente_id IN ($marcas) AND su.estado = 'vigente' AND j.fecha >= :d
      ORDER BY j.fecha DESC, su.hora_utc, su.id
      LIMIT 3000",
    [':d' => gmdate('Y-m-d', time() - 3 * 3600 - 59 * 86400)]
) as $x) {
    $f = (string) $x['fecha'];
    $dias[$f] ??= ['fecha' => $f, 'banios' => 0, 'desagotes' => 0, 'litros' => 0, 'servicios' => []];
    if ($x['tipo'] === 'limpieza') $dias[$f]['banios']++; else { $dias[$f]['desagotes']++; $dias[$f]['litros'] += (int) $x['litros']; }
    $dias[$f]['servicios'][] = [
        'sitio' => $x['sitio'], 'tipo' => $x['tipo'], 'numero' => $x['numero'] ?? $x['identificador'],
        'litros' => $x['litros'] === null ? null : (int) $x['litros'],
        'hora' => gmdate('H:i', (int) strtotime($x['hora_utc'] . ' UTC') - 3 * 3600),
    ];
}

$certificaciones = array_map(static fn($c) => [
    'id' => (int) $c['id'], 'numero' => $c['numero'], 'mes' => CertificacionMensual::nombreMes((string) $c['periodo']),
    'estado' => $c['estado'], 'limpiezas' => (int) $c['limpiezas'], 'desagotes' => (int) $c['desagotes'],
], Db::todas("SELECT id, numero, periodo, estado, limpiezas, desagotes FROM certificacion_mensual
               WHERE cliente_id IN ($marcas) ORDER BY periodo DESC, id DESC LIMIT 60"));

Http::ok([
    'cliente' => $cliente['razon_social'] ?: $cliente['nombre'],
    'remitos' => $remitos,
    'desvios' => $desvios,
    'unidades' => array_values($dias),
    'certificaciones' => $certificaciones,
]);
