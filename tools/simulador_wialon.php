<?php
declare(strict_types=1);

/**
 * Un Wialon de mentira, para ver la flota moverse sin el token real.
 *
 * Contesta lo que api/lib/WialonClient.php le pregunta a Wialon (token/login,
 * core/search_items, core/get_account_data, core/logout) con unidades que se
 * mueven en tiempo real: el camión que hoy tiene una ruta asignada sale de la
 * base, se detiene en cada parada de esa ruta y vuelve; los demás quedan
 * estacionados en la base y reportan cada cinco minutos, como un rastreador
 * con el motor apagado.
 *
 * Sirve para el ensayo local (docs/deploy/PREPROD.md §9): con esto y el cron
 * real (api/cli/gps_poll.php) corriendo cada medio minuto, la pestaña Flota
 * se ve como se va a ver con Wialon de verdad. NO es una prueba: las pruebas
 * tienen su propio simulado, mínimo y predecible (tools/prueba_flota.php).
 *
 * LO QUE NO HACE: no escribe nada en la base. Sólo lee la ruta de hoy para
 * saber por dónde mandar el camión; las posiciones entran por el mismo camino
 * que en producción, que es justamente lo que se quiere ver andar.
 *
 * Uso:
 *   CAMCA_PRIV=/ruta/a/camca_priv  php -S 127.0.0.1:8098 tools/simulador_wialon.php
 *   y en ESA instalación:  wialon.host = http://127.0.0.1:8098   wialon.token = SIMULADOR
 *
 *   CAMCA_PRIV=/ruta/a/camca_priv  php tools/simulador_wialon.php --itinerario
 *   imprime qué va a hacer hoy cada unidad, sin levantar nada.
 *
 * El camión arranca dos minutos después de la primera consulta del día (o a
 * las 7:30 si el simulador ya estaba prendido), y esa hora queda anotada: si
 * se reinicia, sigue por donde iba en vez de volver a la base de un salto.
 * Para que salga de nuevo, borrar camca_priv/estado/simulador_wialon.json.
 */

const SIM_TOKEN_POR_DEFECTO = 'SIMULADOR';
/** Los mismos ids que usa tools/sembrar_preprod.php para sus unidades: lejos de cualquier id real. */
const SIM_ID_DESDE = 9900000001;
const SIM_ID_HASTA = 9900000010;
const SIM_VELOCIDAD_MS = 10.0;          // 36 km/h de promedio en ciudad
const SIM_LATIDO_SEG = 300;             // estacionado, una posición cada cinco minutos

final class Simulador
{
    private static ?PDO $pdo = null;
    private static array $cfg = [];

    public static function arrancar(): void
    {
        $priv = rtrim((string) getenv('CAMCA_PRIV'), '/');
        if ($priv === '' || !is_file($priv . '/config.php')) {
            self::morir('Falta CAMCA_PRIV apuntando a una carpeta con config.php.');
        }
        self::$cfg = (array) require $priv . '/config.php';
        self::$cfg['_priv'] = $priv;

        // Nunca contra producción: no escribe, pero un simulador que lee la
        // base real ya es un simulador en el lugar equivocado.
        $donde = (string) (self::$cfg['db']['nombre'] ?? '') . ' ' . (string) (self::$cfg['sitio']['url_publica'] ?? '');
        if (!preg_match('/preprod|prueba|local|staging|127\.0\.0\.1|localhost/i', $donde)) {
            self::morir('Esta instalación no parece de prueba (ni la base ni la dirección dicen preprod, prueba o local). No se simula sobre producción.');
        }
    }

    private static function morir(string $msg): never
    {
        if (PHP_SAPI === 'cli') { fwrite(STDERR, $msg . PHP_EOL); exit(1); }
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(['error' => 5, 'reason' => $msg], JSON_UNESCAPED_UNICODE);
        exit;
    }

    private static function db(): PDO
    {
        if (self::$pdo !== null) return self::$pdo;
        $d = self::$cfg['db'];
        self::$pdo = new PDO('mysql:host=' . $d['host'] . ';dbname=' . $d['nombre'] . ';charset=utf8mb4', $d['usuario'], $d['clave'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone='+00:00'",
        ]);
        return self::$pdo;
    }

    private static function todas(string $sql, array $p = []): array
    {
        $st = self::db()->prepare($sql);
        $st->execute($p);
        return $st->fetchAll();
    }

    public static function token(): string
    {
        return (string) (getenv('SIMULADOR_TOKEN') ?: SIM_TOKEN_POR_DEFECTO);
    }

    /** El día de Argentina (UTC-3) y a qué hora sale hoy el camión. */
    public static function inicio(int $ahora): array
    {
        $dia = gmdate('Y-m-d', $ahora - 3 * 3600);
        $dir = rtrim((string) (getenv('SIMULADOR_DIR') ?: (self::$cfg['rutas']['estado'] ?? self::$cfg['_priv'] . '/estado')), '/');
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
        $archivo = $dir . '/simulador_wialon.json';
        $e = json_decode((string) @file_get_contents($archivo), true);
        if (is_array($e) && ($e['dia'] ?? '') === $dia && isset($e['inicio'])) return [$dia, (int) $e['inicio']];

        // Dos minutos de margen para verlo salir; nunca antes de las 7:30.
        $sieteYMedia = (int) strtotime($dia . ' 10:30:00 UTC');
        $inicio = max($ahora + 120, $sieteYMedia);
        @file_put_contents($archivo, json_encode(['dia' => $dia, 'inicio' => $inicio]));
        return [$dia, $inicio];
    }

    private static function metros(array $a, array $b): float
    {
        $r = 6371000.0;
        $dLat = deg2rad($b[0] - $a[0]);
        $dLon = deg2rad($b[1] - $a[1]);
        $h = sin($dLat / 2) ** 2 + cos(deg2rad($a[0])) * cos(deg2rad($b[0])) * sin($dLon / 2) ** 2;
        return 2 * $r * asin(min(1.0, sqrt($h)));
    }

    private static function rumbo(array $a, array $b): int
    {
        $dLon = deg2rad($b[1] - $a[1]);
        $y = sin($dLon) * cos(deg2rad($b[0]));
        $x = cos(deg2rad($a[0])) * sin(deg2rad($b[0])) - sin(deg2rad($a[0])) * cos(deg2rad($b[0])) * cos($dLon);
        return (int) round(fmod(rad2deg(atan2($y, $x)) + 360, 360)) % 360;
    }

    /**
     * Las unidades, y lo que hace hoy cada una.
     *
     * Las simuladas que ya existen en la base conservan su id y su nombre. El
     * vehículo que hoy tiene una ruta y todavía no tiene unidad recibe una
     * con su patente por nombre: es como el cron real la enlaza al vehículo.
     */
    public static function unidades(string $dia, int $inicio): array
    {
        $b = self::todas('SELECT lat, lon FROM base_operativa ORDER BY id LIMIT 1')[0] ?? ['lat' => -31.5375, 'lon' => -68.5364];
        $base = [(float) $b['lat'], (float) $b['lon']];

        $unidades = [];
        $deVehiculo = [];
        foreach (self::todas('SELECT id, wialon_id, nombre, vehiculo_id FROM gps_unidad WHERE wialon_id BETWEEN :a AND :b ORDER BY wialon_id',
                             [':a' => SIM_ID_DESDE, ':b' => SIM_ID_HASTA]) as $c) {
            $w = (int) $c['wialon_id'];
            $unidades[$w] = ['id' => $w, 'nm' => (string) $c['nombre'], 'unidad' => (int) $c['id'], 'jornada' => null];
            if ($c['vehiculo_id'] !== null) $deVehiculo[(int) $c['vehiculo_id']] = $w;
        }

        $vehiculos = [];
        foreach (self::todas('SELECT id, patente FROM vehiculo WHERE activo = 1 ORDER BY id') as $v) $vehiculos[(int) $v['id']] = (string) $v['patente'];

        $libre = SIM_ID_DESDE;
        foreach (self::todas('SELECT id, vehiculo_id FROM jornada WHERE fecha = :f ORDER BY id', [':f' => $dia]) as $j) {
            // Una jornada sin camión asignado se la lleva el primero: es un simulador.
            $vehiculo = $j['vehiculo_id'] !== null ? (int) $j['vehiculo_id'] : (array_key_first($vehiculos) ?? null);
            if ($vehiculo === null) continue;
            if (!isset($deVehiculo[$vehiculo])) {
                while (isset($unidades[$libre])) $libre++;
                if ($libre > SIM_ID_HASTA) break;
                $unidades[$libre] = ['id' => $libre, 'nm' => $vehiculos[$vehiculo] ?? ('SIMULADA ' . $libre), 'unidad' => null, 'jornada' => null];
                $deVehiculo[$vehiculo] = $libre;
            }
            $unidades[$deVehiculo[$vehiculo]]['jornada'] ??= (int) $j['id'];
        }
        if ($unidades === []) {
            $unidades[SIM_ID_DESDE] = ['id' => SIM_ID_DESDE, 'nm' => $vehiculos[array_key_first($vehiculos) ?? 0] ?? 'SIMULADA 1', 'unidad' => null, 'jornada' => null];
        }

        $hoyUtc = gmdate('Y-m-d H:i:s', (int) strtotime($dia . ' 03:00:00 UTC'));
        foreach ($unidades as $w => &$u) {
            // El odómetro sigue desde donde había quedado antes de hoy.
            $odo = $u['unidad'] === null ? null
                : self::todas('SELECT MAX(odo_m) AS m FROM gps_posicion WHERE unidad_id = :u AND ts_utc < :h', [':u' => $u['unidad'], ':h' => $hoyUtc])[0]['m'];
            $u['odo'] = $odo !== null ? (int) $odo : 45200000 + ($w - SIM_ID_DESDE) * 7300000;
            $u['base'] = $base;
            $u['tramos'] = [];
            if ($u['jornada'] === null) continue;

            $t = $inicio;
            $desde = $base;
            $paradas = self::todas('SELECT s.lat, s.lon FROM parada_ejecucion pe JOIN sitio s ON s.id = pe.sitio_id WHERE pe.jornada_id = :j ORDER BY pe.orden',
                                   [':j' => $u['jornada']]);
            foreach ($paradas as $k => $p) {
                $a = [(float) $p['lat'], (float) $p['lon']];
                $m = self::metros($desde, $a);
                $viaje = max(60, (int) round($m / SIM_VELOCIDAD_MS));
                $u['tramos'][] = ['viaje' => true, 'de' => $desde, 'a' => $a, 't0' => $t, 't1' => $t + $viaje, 'm' => $m];
                $t += $viaje;
                $espera = 360 + ($k * 97) % 300;        // entre seis y once minutos por parada
                $u['tramos'][] = ['viaje' => false, 'de' => $a, 'a' => $a, 't0' => $t, 't1' => $t + $espera, 'm' => 0.0];
                $t += $espera;
                $desde = $a;
            }
            if ($paradas !== []) {
                $m = self::metros($desde, $base);
                $u['tramos'][] = ['viaje' => true, 'de' => $desde, 'a' => $base, 't0' => $t, 't1' => $t + max(60, (int) round($m / SIM_VELOCIDAD_MS)), 'm' => $m];
            }
        }
        unset($u);
        return array_values($unidades);
    }

    /** Dónde está una unidad en un instante, con el formato de «pos» de Wialon más el odómetro. */
    public static function posicion(array $u, int $ahora): array
    {
        $andado = 0.0;
        $fin = 0;
        foreach ($u['tramos'] as $tr) {
            $fin = $tr['t1'];
            if ($ahora >= $tr['t1']) { $andado += $tr['m']; continue; }
            if ($ahora < $tr['t0']) { $fin = 0; break; }          // todavía no salió
            if ($tr['viaje']) {
                $f = ($ahora - $tr['t0']) / max(1, $tr['t1'] - $tr['t0']);
                return [
                    'y' => $tr['de'][0] + ($tr['a'][0] - $tr['de'][0]) * $f,
                    'x' => $tr['de'][1] + ($tr['a'][1] - $tr['de'][1]) * $f,
                    's' => $tr['m'] < 30 ? 0 : 36 + (int) round(8 * sin($ahora / 40)),
                    'c' => self::rumbo($tr['de'], $tr['a']), 'sc' => 11, 't' => $ahora,
                    'odo' => $u['odo'] + (int) round($andado + $tr['m'] * $f),
                ];
            }
            // Detenido en una parada: un GPS quieto tiembla unos metros.
            $ruido = crc32($u['id'] . '|' . intdiv($ahora, 30));
            return [
                'y' => $tr['a'][0] + (($ruido % 7) - 3) / 1000000,
                'x' => $tr['a'][1] + ((($ruido >> 8) % 7) - 3) / 1000000,
                's' => 0, 'c' => 0, 'sc' => 10, 't' => $ahora, 'odo' => $u['odo'] + (int) round($andado),
            ];
        }
        // Estacionado en la base: antes de salir, de vuelta, o sin ruta hoy.
        // Reporta cada cinco minutos, y nunca con una hora anterior a la de
        // su llegada: eso dibujaría un salto a la base en medio del recorrido.
        return [
            'y' => $u['base'][0], 'x' => $u['base'][1], 's' => 0, 'c' => 0, 'sc' => 9,
            't' => max($fin, intdiv($ahora, SIM_LATIDO_SEG) * SIM_LATIDO_SEG),
            'odo' => $u['odo'] + (int) round($andado),
        ];
    }

    public static function responder(): void
    {
        $svc = (string) ($_GET['svc'] ?? $_POST['svc'] ?? '');
        $params = json_decode((string) ($_GET['params'] ?? $_POST['params'] ?? '{}'), true) ?: [];
        $sid = (string) ($_GET['sid'] ?? $_POST['sid'] ?? '');
        header('Content-Type: application/json');

        if ($svc === '') { echo '{"error":4, "reason":"WRONG_PARAMS"}'; return; }
        if ($svc === 'token/login') {
            if (($params['token'] ?? '') !== self::token()) { echo '{"error":8, "reason":"INVALID_AUTH_TOKEN"}'; return; }
            echo json_encode(['eid' => 'sim-' . bin2hex(random_bytes(8)), 'au' => 'simulador', 'user' => ['nm' => 'simulador']]);
            return;
        }
        // Todo lo demás pide una sesión, como en Wialon: error 1 = sesión inválida.
        if (!str_starts_with($sid, 'sim-')) { echo '{"error":1}'; return; }
        if ($svc !== 'core/search_items') { echo '{"error":0}'; return; }

        $ahora = time();
        [$dia, $inicio] = self::inicio($ahora);
        $items = [];
        foreach (self::unidades($dia, $inicio) as $u) {
            $p = self::posicion($u, $ahora);
            $items[] = [
                'nm' => $u['nm'], 'cls' => 2, 'id' => $u['id'], 'mu' => 0, 'uacl' => 0,
                'pos' => ['t' => $p['t'], 'y' => round($p['y'], 7), 'x' => round($p['x'], 7), 'z' => 650, 's' => $p['s'], 'c' => $p['c'], 'sc' => $p['sc']],
                'cnm' => $p['odo'],
            ];
        }
        echo json_encode([
            'searchSpec' => $params['spec'] ?? null, 'dataFlags' => $params['flags'] ?? 0,
            'totalItemsCount' => count($items), 'indexFrom' => 0, 'indexTo' => max(0, count($items) - 1), 'items' => $items,
        ], JSON_UNESCAPED_UNICODE);
    }

    /** Para leer en la consola qué va a pasar hoy. */
    public static function imprimirItinerario(): void
    {
        $ahora = time();
        [$dia, $inicio] = self::inicio($ahora);
        $h = static fn(int $t): string => gmdate('H:i', $t - 3 * 3600);
        echo "Día $dia · salida a las {$h($inicio)} · ahora son las {$h($ahora)}" . PHP_EOL;
        foreach (self::unidades($dia, $inicio) as $u) {
            $p = self::posicion($u, $ahora);
            $paradas = count(array_filter($u['tramos'], static fn($t) => !$t['viaje']));
            $km = round(array_sum(array_column($u['tramos'], 'm')) / 1000, 1);
            $fin = $u['tramos'] === [] ? null : $u['tramos'][count($u['tramos']) - 1]['t1'];
            echo sprintf('  %-18s %s', $u['nm'], $paradas === 0
                ? 'estacionada en la base'
                : "ruta de $paradas paradas, $km km, vuelve a las {$h($fin)}") .
                sprintf(' · ahora en %.5f, %.5f a %d km/h', $p['y'], $p['x'], $p['s']) . PHP_EOL;
        }
    }
}

Simulador::arrancar();
if (PHP_SAPI === 'cli') {
    if (!in_array('--itinerario', $argv ?? [], true)) {
        fwrite(STDERR, "Uso: php -S 127.0.0.1:8098 tools/simulador_wialon.php   (o --itinerario para ver el plan del día)\n");
        exit(1);
    }
    Simulador::imprimirItinerario();
    exit(0);
}
Simulador::responder();
return true;
