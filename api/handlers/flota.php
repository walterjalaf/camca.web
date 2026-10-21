<?php
declare(strict_types=1);
if (!defined('CAMCA_BOOT')) { http_response_code(404); exit; }

/**
 * Panel de flota (F3.8).
 *
 *   GET /api/v1/flota                              última posición de cada unidad, el rastro de
 *                                                  la última hora y quién la lleva hoy
 *   GET /api/v1/flota/recorrido?unidad=&fecha=     por dónde anduvo una unidad un día entero
 *
 * WIALON NUNCA LLEGA AL NAVEGADOR. El token vive en camca_priv/config.php y
 * sólo lo usa el cron (api/cli/gps_poll.php) del lado del servidor; estas
 * respuestas salen de la base, y la pantalla las pide cada 30 segundos. La CSP
 * (connect-src 'self') impide además que el navegador hable con Wialon aunque
 * alguien lo intentara.
 *
 * La posición de un camión con un chofer adentro es DATO PERSONAL (Ley
 * 25.326): cada consulta queda en gps_acceso_log. Con el refresco automático
 * eso serían 120 filas por hora y por unidad de una sola persona mirando la
 * misma pantalla, que no dicen nada más que una; se anota una vez cada diez
 * minutos por persona y unidad. La pregunta que ese registro responde —¿quién
 * miró dónde estaba el camión el martes?— sigue teniendo respuesta, y con el
 * recorrido también dice QUÉ DÍA se miró.
 */

const RASTRO_MIN = 60;

$u = Policy::usuario();
$ruta = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';

// ------------------------------------------------------------------
// Recorrido de un día
// ------------------------------------------------------------------
if (str_ends_with(rtrim($ruta, '/'), '/flota/recorrido')) {
    $v = new Validar($_GET);
    $unidad = (int) $v->entero('unidad', 1, 4294967295);
    $fecha = (string) $v->texto('fecha', 10, 10);
    $v->fin();
    $partes = explode('-', $fecha);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) || !checkdate((int) $partes[1], (int) $partes[2], (int) $partes[0])) {
        throw new ErrorValidacion(['fecha' => 'Formato esperado AAAA-MM-DD.']);
    }

    $recorrido = Flota::recorrido($unidad, $fecha);
    Flota::anotarAcceso((int) $u['id'], [$unidad], $fecha);
    Http::ok($recorrido + ['generado' => gmdate('c'), 'mapa' => Teselas::config()]);
}

// ------------------------------------------------------------------
// Flota en vivo
// ------------------------------------------------------------------
$unidades = Db::todas(
    'SELECT gu.id, gu.nombre, gu.reporta_odo, gu.vehiculo_id, v.patente,
            p.ts_utc, p.lat, p.lon, p.velocidad, p.curso, p.satelites, p.odo_m
       FROM gps_unidad gu
       LEFT JOIN vehiculo v ON v.id = gu.vehiculo_id
       LEFT JOIN gps_posicion p ON p.id = (
            SELECT id FROM gps_posicion x WHERE x.unidad_id = gu.id ORDER BY x.ts_utc DESC LIMIT 1
       )
      WHERE gu.activa = 1
      ORDER BY gu.nombre'
);

Flota::anotarAcceso((int) $u['id'], array_map(static fn($un) => (int) $un['id'], $unidades));

// El rastro: las posiciones de la última hora, para ver hacia dónde va.
$rastro = [];
foreach (Db::todas('SELECT unidad_id, lat, lon FROM gps_posicion
                     WHERE ts_utc > UTC_TIMESTAMP() - INTERVAL ' . RASTRO_MIN . ' MINUTE ORDER BY unidad_id, ts_utc') as $p) {
    $rastro[(int) $p['unidad_id']][] = [(float) $p['lat'], (float) $p['lon']];
}

// Quién lleva hoy cada camioneta (F3.7).
$hoy = gmdate('Y-m-d', time() - 3 * 3600);
$asignado = [];
foreach (Db::todas("SELECT a.vehiculo_id, cu.nombre AS cuadrilla, r.nombre AS ruta, ca.nombre AS campana
                      FROM asignacion a JOIN cuadrilla cu ON cu.id = a.cuadrilla_id
                      LEFT JOIN jornada j ON j.id = a.jornada_id LEFT JOIN ruta_plantilla r ON r.id = j.ruta_id
                      LEFT JOIN campana ca ON ca.id = a.campana_id
                     WHERE a.estado = 'planificada' AND a.fecha = :f AND a.vehiculo_id IS NOT NULL", [':f' => $hoy]) as $a) {
    $asignado[(int) $a['vehiculo_id']] = $a['cuadrilla'] . ($a['ruta'] ? ' · ruta ' . $a['ruta'] : ($a['campana'] ? ' · ' . $a['campana'] : ''));
}

$rastreo = Flota::estadoRastreo();

Http::ok([
    'generado'     => gmdate('c'),
    'hoy'          => $hoy,
    // Si el enlace está caído se dice, en vez de mostrar posiciones viejas
    // como si fueran actuales. Y se dice POR QUÉ: sin token, rechazado por
    // Wialon o sin muestreo no los arregla la misma persona.
    'rastreo'      => $rastreo,
    'rastreo_vivo' => $rastreo['vivo'],
    'ultimo_ok'    => $rastreo['ultimo_ok'],
    'ultimo_error' => $rastreo['vivo'] ? null : $rastreo['detalle'],
    'mapa'         => Teselas::config(),
    'bases'        => array_map(static fn($b) => ['nombre' => $b['nombre'], 'lat' => (float) $b['lat'], 'lon' => (float) $b['lon']],
                                Db::todas('SELECT nombre, lat, lon FROM base_operativa')),
    'unidades' => array_map(static function ($un) use ($rastro, $asignado) {
        $edadMin = $un['ts_utc'] === null ? null : (int) round((time() - strtotime((string) $un['ts_utc'] . ' UTC')) / 60);
        return [
            'id'          => (int) $un['id'],
            'nombre'      => $un['nombre'],
            'patente'     => $un['patente'],
            'lat'         => $un['lat'] === null ? null : (float) $un['lat'],
            'lon'         => $un['lon'] === null ? null : (float) $un['lon'],
            'velocidad'   => $un['velocidad'] === null ? null : (int) $un['velocidad'],
            'curso'       => $un['curso'] === null ? null : (int) $un['curso'],
            'ts'          => $un['ts_utc'],
            'edad_min'    => $edadMin,
            // El prototipo mostraba la señal como vieja pasados 15 min. Se
            // conserva ese criterio: una posición de hace media hora no dice
            // dónde está el camión, dice dónde estaba.
            'senial_vieja' => $edadMin !== null && $edadMin > 15,
            'reporta_odo' => $un['reporta_odo'] === null ? null : (int) $un['reporta_odo'] === 1,
            'rastro'      => $rastro[(int) $un['id']] ?? [],
            'asignado'    => $un['vehiculo_id'] !== null ? ($asignado[(int) $un['vehiculo_id']] ?? null) : null,
        ];
    }, $unidades),
]);
