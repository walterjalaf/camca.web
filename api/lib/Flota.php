<?php
declare(strict_types=1);
if (!defined('CAMCA_BOOT')) { http_response_code(404); exit; }

/**
 * Lo que el panel de flota necesita además de la última posición: en qué
 * estado está el enlace con Wialon, y por dónde anduvo una unidad un día.
 *
 * NADA DE ESTO HABLA CON WIALON. Todo sale de la base, que llena el cron
 * (api/cli/gps_poll.php). El token sigue sin salir del servidor.
 *
 * EL RECORRIDO NO ES EVIDENCIA. Para decidir si un camión estuvo en una
 * parada está el Conciliador, que exige cobertura y es deliberadamente
 * estricto. Esto es otra cosa: un dibujo para que quien coordina vea de un
 * vistazo por dónde anduvo el camión, dónde se detuvo y cuánto. Por eso las
 * reglas de acá son más blandas, y por eso lo que no se sabe se dice («sin
 * datos») en vez de unirse con una línea recta como si se supiera.
 */
final class Flota
{
    /** Minutos sin un muestreo bueno a partir de los cuales el rastreo ya no está en vivo. */
    public const VIVO_MIN = 30;

    /** El acceso se anota una vez cada tantos minutos por persona, unidad y día consultado. */
    public const LOG_CADA_MIN = 10;

    /** Hasta cuántos días atrás se listan los días con recorrido. */
    public const DIAS_HISTORIA = 92;

    /** Una detención: quieto dentro de este radio, al menos este tiempo. */
    private const DETENCION_RADIO_M = 60;
    private const DETENCION_MIN_SEG = 120;

    /**
     * Dos posiciones seguidas en el mismo lugar siguen siendo la misma
     * detención aunque entre ellas pase un rato largo: un camión estacionado
     * con el motor apagado reporta cada muchos minutos. Pasado este tope ya no
     * se afirma que estuvo ahí todo el tiempo.
     */
    private const DETENCION_HUECO_MAX_SEG = 7200;

    /** Más de esto entre dos posiciones EN LUGARES DISTINTOS es un tramo sin datos. */
    private const HUECO_SEG = 1200;

    private const BASE_RADIO_M = 150;

    /** Tope de puntos que viajan a la pantalla. Un día a un punto cada 30 s son 2.880. */
    private const MAX_PUNTOS = 6000;

    // ------------------------------------------------------------------
    // Estado del enlace
    // ------------------------------------------------------------------

    /**
     * Por qué el rastreo no está en vivo, cuando no lo está.
     *
     * «No responde» no le dice a nadie qué hacer. No es lo mismo que nunca se
     * haya cargado el token, que Wialon lo haya rechazado, o que el cron no
     * esté corriendo: cada una la arregla una persona distinta.
     *
     *   vivo            hubo un muestreo bueno hace menos de media hora y el
     *                   último intento no falló
     *   sin_configurar  no hay token de Wialon en camca_priv/config.php
     *   en_espera       el último intento falló y se reintenta más tarde
     *                   (seis horas si Wialon rechazó el token)
     *   con_error       falló, y ya pasó la hora de reintentar sin que nadie lo haga
     *   sin_muestreo    hay token y no hay error: el cron no está corriendo
     *
     * Un fallo saca al rastreo de «vivo» EN EL ACTO, aunque el último
     * muestreo bueno sea de hace un minuto: desde ese fallo las posiciones ya
     * no se están actualizando, y esperar media hora para decirlo es mostrar
     * mientras tanto posiciones viejas como si fueran de ahora.
     */
    public static function estadoRastreo(): array
    {
        $e = Db::una('SELECT ultimo_ok_utc, ultimo_error, backoff_hasta FROM gps_estado WHERE id = 1');
        $ultimoOk = $e['ultimo_ok_utc'] ?? null;
        $error = $e['ultimo_error'] ?? null;
        $espera = $e['backoff_hasta'] ?? null;
        $enEspera = $espera !== null && strtotime((string) $espera) > time();
        $vivo = !$enEspera && $ultimoOk !== null && strtotime((string) $ultimoOk) > time() - self::VIVO_MIN * 60;

        $base = ['vivo' => $vivo, 'ultimo_ok' => $ultimoOk, 'detalle' => null, 'hasta' => null, 'muestreo' => null];
        if ($vivo) return ['estado' => 'vivo'] + $base;

        $token = trim((string) Config::get('wialon.token', ''));
        if ($token === '' || $token === 'CAMBIAR') return ['estado' => 'sin_configurar'] + $base;

        if ($enEspera) return ['estado' => 'en_espera', 'detalle' => $error, 'hasta' => $espera] + $base;
        if ($error !== null) return ['estado' => 'con_error', 'detalle' => $error] + $base;

        $latido = null;
        try {
            $latido = Db::col("SELECT visto_utc FROM heartbeat WHERE tarea = 'gps_poll'");
        } catch (Throwable) {
            // Sin tabla de latidos no hay nada que agregar.
        }
        return ['estado' => 'sin_muestreo', 'muestreo' => $latido] + $base;
    }

    // ------------------------------------------------------------------
    // Registro de accesos
    // ------------------------------------------------------------------

    /**
     * Quién miró qué unidad, y qué día miró (null = la posición en vivo).
     *
     * La pantalla se refresca sola cada 30 segundos: una fila por refresco
     * serían 120 por hora y por unidad que no dicen nada más que una. Se anota
     * una vez cada diez minutos por persona, unidad y día consultado.
     *
     * @param list<int> $unidadIds
     */
    public static function anotarAcceso(int $usuarioId, array $unidadIds, ?string $fecha = null): void
    {
        if ($unidadIds === []) return;
        try {
            $recientes = [];
            $sql = 'SELECT unidad_id FROM gps_acceso_log
                     WHERE usuario_id = :u AND creado_utc > UTC_TIMESTAMP() - INTERVAL ' . self::LOG_CADA_MIN . ' MINUTE
                       AND ' . ($fecha === null ? 'fecha_consultada IS NULL' : 'fecha_consultada = :f');
            $params = [':u' => $usuarioId] + ($fecha === null ? [] : [':f' => $fecha]);
            foreach (Db::todas($sql, $params) as $x) $recientes[(int) $x['unidad_id']] = true;

            foreach ($unidadIds as $id) {
                if (isset($recientes[(int) $id])) continue;
                Db::q('INSERT INTO gps_acceso_log (usuario_id, unidad_id, fecha_consultada, creado_utc)
                       VALUES (:u, :n, :f, UTC_TIMESTAMP())', [':u' => $usuarioId, ':n' => (int) $id, ':f' => $fecha]);
            }
        } catch (PDOException $e) {
            // 42S22 = la columna todavía no existe: el código nuevo llegó antes
            // que la migración 0031, que aplica el cron a los pocos minutos.
            // Mientras tanto el acceso se anota igual, sin el día.
            if ($e->getCode() !== '42S22') throw $e;
            foreach ($unidadIds as $id) {
                Db::q('INSERT INTO gps_acceso_log (usuario_id, unidad_id, creado_utc) VALUES (:u, :n, UTC_TIMESTAMP())',
                      [':u' => $usuarioId, ':n' => (int) $id]);
            }
        }
    }

    // ------------------------------------------------------------------
    // Recorrido de un día
    // ------------------------------------------------------------------

    /**
     * El recorrido de una unidad en un día de Argentina.
     *
     * Devuelve los puntos en orden, las detenciones con el lugar donde fueron
     * cuando se lo puede nombrar (la base, una parada de la ruta, un sitio
     * conocido), un resumen, y la jornada que ese camión tenía ese día con
     * sus paradas, para poder dibujar lo planificado al lado de lo recorrido.
     */
    public static function recorrido(int $unidadId, string $fecha): array
    {
        $u = Db::una(
            'SELECT gu.id, gu.nombre, gu.vehiculo_id, gu.reporta_odo, v.patente
               FROM gps_unidad gu LEFT JOIN vehiculo v ON v.id = gu.vehiculo_id
              WHERE gu.id = :u',
            [':u' => $unidadId]
        );
        if ($u === null) throw new ErrorNoEncontrado('No existe esa unidad.');

        // El día es el de Argentina: UTC-3 todo el año, sin horario de verano.
        $desde = (int) strtotime($fecha . ' 03:00:00');
        $hasta = $desde + 86400;

        $filas = Db::todas(
            'SELECT UNIX_TIMESTAMP(ts_utc) AS t, lat, lon, velocidad, odo_m
               FROM gps_posicion
              WHERE unidad_id = :u AND ts_utc >= :d AND ts_utc < :h
              ORDER BY ts_utc',
            [':u' => $unidadId, ':d' => gmdate('Y-m-d H:i:s', $desde), ':h' => gmdate('Y-m-d H:i:s', $hasta)]
        );
        $pts = array_map(static fn($f) => [
            'lat' => (float) $f['lat'], 'lon' => (float) $f['lon'], 't' => (int) $f['t'],
            'v' => $f['velocidad'] === null ? null : (int) $f['velocidad'],
            'odo' => $f['odo_m'] === null ? null : (int) $f['odo_m'],
        ], $filas);

        $bases = array_map(
            static fn($b) => ['nombre' => $b['nombre'], 'lat' => (float) $b['lat'], 'lon' => (float) $b['lon']],
            Db::todas('SELECT nombre, lat, lon FROM base_operativa')
        );
        $jornadas = $u['vehiculo_id'] === null ? [] : self::jornadasDe((int) $u['vehiculo_id'], $fecha);

        $detenciones = self::detenciones($pts);
        self::nombrar($detenciones, $bases, $jornadas);
        $viajan = self::compactar($pts);

        return [
            'unidad'      => ['id' => (int) $u['id'], 'nombre' => $u['nombre'], 'patente' => $u['patente']],
            'fecha'       => $fecha,
            'dias'        => self::dias($unidadId),
            'resumen'     => self::resumen($pts, $detenciones),
            'puntos'      => $viajan,
            // Sobre los puntos que VIAJAN, no sobre todos: la pantalla corta
            // la línea en la hora que acá se le dice, y esa hora tiene que
            // ser la de un punto que tenga.
            'huecos'      => self::huecos($viajan),
            'detenciones' => array_map(static fn($d) => [
                'desde' => $d['desde'], 'hasta' => $d['hasta'], 'seg' => $d['seg'],
                'lat' => round($d['lat'], 6), 'lon' => round($d['lon'], 6),
                'lugar' => $d['lugar'], 'tipo' => $d['tipo'], 'orden' => $d['orden'],
            ], $detenciones),
            'jornadas'    => $jornadas,
            'bases'       => $bases,
        ];
    }

    /**
     * Los km que registró el GPS de una camioneta en un día, o null si no
     * tiene unidad de rastreo o no hay posiciones (FJ.8: se comparan con los
     * del odómetro declarado).
     *
     * @return array{km: float, fuente: string}|null
     */
    public static function kmDelDia(int $vehiculoId, string $fecha): ?array
    {
        $u = Db::col('SELECT id FROM gps_unidad WHERE vehiculo_id = :v AND activa = 1 ORDER BY id LIMIT 1', [':v' => $vehiculoId]);
        if ($u === null) return null;
        $desde = (int) strtotime($fecha . ' 03:00:00');
        $pts = array_map(static fn($f) => [
            'lat' => (float) $f['lat'], 'lon' => (float) $f['lon'], 't' => (int) $f['t'],
            'v' => $f['velocidad'] === null ? null : (int) $f['velocidad'],
            'odo' => $f['odo_m'] === null ? null : (int) $f['odo_m'],
        ], Db::todas(
            'SELECT UNIX_TIMESTAMP(ts_utc) AS t, lat, lon, velocidad, odo_m FROM gps_posicion
              WHERE unidad_id = :u AND ts_utc >= :d AND ts_utc < :h ORDER BY ts_utc',
            [':u' => (int) $u, ':d' => gmdate('Y-m-d H:i:s', $desde), ':h' => gmdate('Y-m-d H:i:s', $desde + 86400)]
        ));
        if ($pts === []) return null;
        $r = self::resumen($pts, []);
        return ['km' => (float) $r['km'], 'fuente' => (string) $r['km_fuente']];
    }

    /**
     * Los días con posiciones de esta unidad, del más nuevo al más viejo.
     * Sirve para no hacerle adivinar a nadie qué día tiene recorrido.
     *
     * @return list<array{fecha: string, puntos: int}>
     */
    public static function dias(int $unidadId): array
    {
        $filas = Db::todas(
            'SELECT DATE(ts_utc - INTERVAL 3 HOUR) AS fecha, COUNT(*) AS n
               FROM gps_posicion
              WHERE unidad_id = :u AND ts_utc > UTC_TIMESTAMP() - INTERVAL ' . self::DIAS_HISTORIA . ' DAY
              GROUP BY fecha ORDER BY fecha DESC',
            [':u' => $unidadId]
        );
        return array_map(static fn($f) => ['fecha' => (string) $f['fecha'], 'puntos' => (int) $f['n']], $filas);
    }

    /** La jornada (o las jornadas) que ese vehículo tenía ese día, con sus paradas. */
    private static function jornadasDe(int $vehiculoId, string $fecha): array
    {
        $jornadas = Db::todas(
            'SELECT j.id, j.estado, COALESCE(r.nombre, cj.nombre) AS ruta, u.nombre AS chofer
               FROM jornada j
               LEFT JOIN ruta_plantilla r ON r.id = j.ruta_id
               LEFT JOIN campana cj ON cj.id = j.campana_id
               LEFT JOIN usuario u ON u.id = j.chofer_id
              WHERE j.fecha = :f AND j.vehiculo_id = :v
              ORDER BY j.id',
            [':f' => $fecha, ':v' => $vehiculoId]
        );
        $salida = [];
        foreach ($jornadas as $j) {
            $paradas = Db::todas(
                'SELECT pe.orden, pe.estado, pe.conciliacion, pe.arribo_utc, pe.arribo_flota_utc, pe.motivo,
                        s.nombre AS sitio, s.lat, s.lon, s.radio_m
                   FROM parada_ejecucion pe JOIN sitio s ON s.id = pe.sitio_id
                  WHERE pe.jornada_id = :j ORDER BY pe.orden',
                [':j' => (int) $j['id']]
            );
            $salida[] = [
                'id' => (int) $j['id'], 'estado' => $j['estado'], 'ruta' => $j['ruta'], 'chofer' => $j['chofer'],
                'paradas' => array_map(static fn($p) => [
                    'orden' => (int) $p['orden'], 'sitio' => $p['sitio'],
                    'lat' => (float) $p['lat'], 'lon' => (float) $p['lon'], 'radio_m' => (int) $p['radio_m'],
                    'estado' => $p['estado'], 'conciliacion' => $p['conciliacion'],
                    'arribo' => $p['arribo_flota_utc'] ?? $p['arribo_utc'], 'motivo' => $p['motivo'],
                ], $paradas),
            ];
        }
        return $salida;
    }

    /**
     * Las detenciones: tramos en los que las posiciones seguidas no se alejan
     * del punto donde el camión se detuvo.
     *
     * Se ancla en la PRIMERA posición del tramo y no en la anterior: comparando
     * cada punto con el anterior, un camión que avanza a paso de hombre nunca
     * se «aleja» y el recorrido entero sale como una sola detención.
     *
     * @param list<array{lat: float, lon: float, t: int, v: ?int, odo: ?int}> $pts
     */
    private static function detenciones(array $pts): array
    {
        $salida = [];
        $n = count($pts);
        $i = 0;
        while ($i < $n) {
            $j = $i;
            while ($j + 1 < $n
                && $pts[$j + 1]['t'] - $pts[$j]['t'] <= self::DETENCION_HUECO_MAX_SEG
                && Conciliador::distancia($pts[$i]['lat'], $pts[$i]['lon'], $pts[$j + 1]['lat'], $pts[$j + 1]['lon']) <= self::DETENCION_RADIO_M) {
                $j++;
            }
            $seg = $pts[$j]['t'] - $pts[$i]['t'];
            if ($j > $i && $seg >= self::DETENCION_MIN_SEG) {
                $lat = 0.0;
                $lon = 0.0;
                for ($k = $i; $k <= $j; $k++) { $lat += $pts[$k]['lat']; $lon += $pts[$k]['lon']; }
                $cuantos = $j - $i + 1;
                $salida[] = ['desde' => $pts[$i]['t'], 'hasta' => $pts[$j]['t'], 'seg' => $seg,
                             'lat' => $lat / $cuantos, 'lon' => $lon / $cuantos,
                             'lugar' => null, 'tipo' => null, 'orden' => null];
                $i = $j + 1;
            } else {
                $i++;
            }
        }
        return $salida;
    }

    /**
     * Le pone nombre a cada detención, si lo tiene: la base, una parada de la
     * ruta de ese día o un sitio conocido. La que no cae en ninguno queda sin
     * nombre, y la pantalla lo dice: una detención fuera de todo sitio
     * conocido es justo la que alguien quiere mirar.
     */
    private static function nombrar(array &$detenciones, array $bases, array $jornadas): void
    {
        if ($detenciones === []) return;
        $sitios = null;
        foreach ($detenciones as &$d) {
            foreach ($bases as $b) {
                if (Conciliador::distancia($d['lat'], $d['lon'], $b['lat'], $b['lon']) <= self::BASE_RADIO_M) {
                    $d['lugar'] = $b['nombre'];
                    $d['tipo'] = 'base';
                    continue 2;
                }
            }
            // Primero las paradas del día: entre dos sitios vecinos, el que
            // estaba en la ruta es el que el camión fue a atender.
            $mejor = null;
            foreach ($jornadas as $j) {
                foreach ($j['paradas'] as $p) {
                    $m = Conciliador::distancia($d['lat'], $d['lon'], $p['lat'], $p['lon']);
                    if ($m <= max($p['radio_m'], self::DETENCION_RADIO_M) && ($mejor === null || $m < $mejor[0])) $mejor = [$m, $p];
                }
            }
            if ($mejor !== null) {
                $d['lugar'] = $mejor[1]['sitio'];
                $d['tipo'] = 'parada';
                $d['orden'] = $mejor[1]['orden'];
                continue;
            }
            $sitios ??= Db::todas('SELECT nombre, lat, lon, radio_m FROM sitio WHERE activo = 1');
            foreach ($sitios as $s) {
                $m = Conciliador::distancia($d['lat'], $d['lon'], (float) $s['lat'], (float) $s['lon']);
                if ($m <= max((int) $s['radio_m'], self::DETENCION_RADIO_M) && ($mejor === null || $m < $mejor[0])) $mejor = [$m, $s];
            }
            if ($mejor !== null) {
                $d['lugar'] = $mejor[1]['nombre'];
                $d['tipo'] = 'sitio';
            }
        }
        unset($d);
    }

    /**
     * Tramos sin datos: dos posiciones seguidas con mucho tiempo en el medio y
     * en lugares distintos. La pantalla los dibuja punteados en vez de unirlos
     * con una línea que afirmaría un camino que nadie vio.
     *
     * @return list<array{desde: int, hasta: int}> la hora de cada lado del hueco
     */
    private static function huecos(array $viajan): array
    {
        $salida = [];
        for ($i = 1, $n = count($viajan); $i < $n; $i++) {
            [$latA, $lonA, $tA] = $viajan[$i - 1];
            [$latB, $lonB, $tB] = $viajan[$i];
            if ($tB - $tA <= self::HUECO_SEG) continue;
            if (Conciliador::distancia($latA, $lonA, $latB, $lonB) <= self::DETENCION_RADIO_M) continue;
            $salida[] = ['desde' => $tA, 'hasta' => $tB];
        }
        return $salida;
    }

    private static function resumen(array $pts, array $detenciones): array
    {
        if ($pts === []) {
            return ['puntos' => 0, 'desde' => null, 'hasta' => null, 'km' => null, 'km_fuente' => 'ninguna',
                    'en_marcha_seg' => 0, 'detenido_seg' => 0, 'vel_max' => null];
        }
        $primero = $pts[0];
        $ultimo = $pts[count($pts) - 1];

        // Con odómetro en la primera y en la última posición, los km son los
        // del odómetro. Si no, se suman las distancias entre posiciones, que
        // inflan alrededor de un 9 % por el ruido del GPS: se dice de dónde
        // sale el número, porque puede terminar en una discusión con alguien.
        $hav = 0.0;
        $velMax = null;
        for ($i = 0, $n = count($pts); $i < $n; $i++) {
            if ($i > 0) $hav += Conciliador::distancia($pts[$i - 1]['lat'], $pts[$i - 1]['lon'], $pts[$i]['lat'], $pts[$i]['lon']);
            if ($pts[$i]['v'] !== null && ($velMax === null || $pts[$i]['v'] > $velMax)) $velMax = $pts[$i]['v'];
        }
        $km = round($hav / 1000, 1);
        $fuente = 'estimado';
        if ($primero['odo'] !== null && $ultimo['odo'] !== null && $ultimo['odo'] >= $primero['odo']) {
            $km = round(($ultimo['odo'] - $primero['odo']) / 1000, 1);
            $fuente = 'odometro';
        }

        $detenido = (int) array_sum(array_column($detenciones, 'seg'));
        return [
            'puntos' => count($pts), 'desde' => $primero['t'], 'hasta' => $ultimo['t'],
            'km' => $km, 'km_fuente' => $fuente,
            'en_marcha_seg' => max(0, $ultimo['t'] - $primero['t'] - $detenido), 'detenido_seg' => $detenido,
            'vel_max' => $velMax,
        ];
    }

    /**
     * Los puntos como viajan: [lat, lon, hora, velocidad]. Si un día trae más
     * del tope se saltean a intervalos parejos, conservando siempre el último.
     */
    private static function compactar(array $pts): array
    {
        $n = count($pts);
        $paso = (int) max(1, ceil($n / self::MAX_PUNTOS));
        $salida = [];
        for ($i = 0; $i < $n; $i += $paso) {
            $salida[] = [round($pts[$i]['lat'], 6), round($pts[$i]['lon'], 6), $pts[$i]['t'], $pts[$i]['v']];
        }
        if ($n > 0 && ($n - 1) % $paso !== 0) {
            $salida[] = [round($pts[$n - 1]['lat'], 6), round($pts[$n - 1]['lon'], 6), $pts[$n - 1]['t'], $pts[$n - 1]['v']];
        }
        return $salida;
    }
}
