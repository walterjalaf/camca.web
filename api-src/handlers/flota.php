<?php
declare(strict_types=1);
if (!defined('CAMCA_BOOT')) { http_response_code(404); exit; }

/**
 * GET /api/v1/flota
 *
 * Ultima posicion conocida de cada unidad, para el supervisor.
 *
 * La posicion de un camion con un chofer adentro es DATO PERSONAL (Ley 25.326):
 * cada consulta queda registrada en gps_acceso_log. No es burocracia: es lo
 * que permite responder "quien miro donde estaba Hugo el martes" si alguna vez
 * hay que responderlo.
 */

$u = Policy::usuario();

$unidades = Db::todas(
    'SELECT gu.id, gu.nombre, gu.reporta_odo, v.patente,
            p.ts_utc, p.lat, p.lon, p.velocidad, p.curso, p.satelites, p.odo_m
       FROM gps_unidad gu
       LEFT JOIN vehiculo v ON v.id = gu.vehiculo_id
       LEFT JOIN gps_posicion p ON p.id = (
            SELECT id FROM gps_posicion x WHERE x.unidad_id = gu.id ORDER BY x.ts_utc DESC LIMIT 1
       )
      WHERE gu.activa = 1
      ORDER BY gu.nombre'
);

foreach ($unidades as $un) {
    Db::q(
        'INSERT INTO gps_acceso_log (usuario_id, unidad_id, creado_utc) VALUES (:u, :n, UTC_TIMESTAMP())',
        [':u' => $u['id'], ':n' => $un['id']]
    );
}

$estado = Db::una('SELECT ultimo_ok_utc, ultimo_error, backoff_hasta FROM gps_estado WHERE id = 1');
$vivo = $estado !== null && $estado['ultimo_ok_utc'] !== null
     && strtotime((string) $estado['ultimo_ok_utc']) > time() - 1800;

Http::ok([
    'rastreo_vivo' => $vivo,
    // Si el enlace esta caido se dice, en vez de mostrar posiciones viejas
    // como si fueran actuales.
    'ultimo_ok'    => $estado['ultimo_ok_utc'] ?? null,
    'ultimo_error' => $vivo ? null : ($estado['ultimo_error'] ?? null),
    'unidades' => array_map(static function ($un) {
        $edadMin = $un['ts_utc'] === null ? null : (int) round((time() - strtotime((string) $un['ts_utc'])) / 60);
        return [
            'id'          => (int) $un['id'],
            'nombre'      => $un['nombre'],
            'patente'     => $un['patente'],
            'lat'         => $un['lat'] === null ? null : (float) $un['lat'],
            'lon'         => $un['lon'] === null ? null : (float) $un['lon'],
            'velocidad'   => $un['velocidad'] === null ? null : (int) $un['velocidad'],
            'ts'          => $un['ts_utc'],
            'edad_min'    => $edadMin,
            // El prototipo mostraba la senial como vieja pasados 15 min. Se
            // conserva ese criterio: una posicion de hace media hora no dice
            // donde esta el camion, dice donde estaba.
            'senial_vieja' => $edadMin !== null && $edadMin > 15,
            'reporta_odo' => $un['reporta_odo'] === null ? null : (int) $un['reporta_odo'] === 1,
        ];
    }, $unidades),
]);
