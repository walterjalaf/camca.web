<?php
declare(strict_types=1);

/**
 * Verificación ejecutable del paso F3.8 (panel de flota en vivo).
 *
 * Lo que el plan pide: el token de Wialon no aparece en dist/ (cero), y las
 * posiciones se actualizan. Para lo segundo no alcanza con insertar filas a
 * mano: se levanta un Wialon SIMULADO (un php -S local que contesta como la
 * API de verdad), se le apunta el cron real (api/cli/gps_poll.php) y se
 * comprueba que lo que el Wialon simulado mueve, el panel lo muestra.
 *
 * Y el token se busca en todos los lugares por donde podría escaparse: el
 * build, cada respuesta de la API, los logs, la auditoría y el mensaje de
 * error que queda cuando el token es inválido.
 *
 * Después de F3.8 se le sumó lo que la pantalla ganó: por qué el rastreo no
 * está en vivo cuando no lo está (5), el recorrido de un día armado a mano
 * con un caso de cada cosa (6) y el mapa de calles, con un proveedor de
 * teselas también simulado para no pedirle nada a OpenStreetMap (7).
 *
 * Uso:
 *   CAMCA_PRIV=/ruta/a/camca_priv  php tools/prueba_flota.php
 */

require __DIR__ . '/_prueba.php';

const TOKEN = 'tk-PRUEBA-5f3a9c1e7b2d4086a1c3e5f7b9d0c2e4-NO-SALE';

// El Wialon simulado: guarda en un archivo cuántas veces lo consultaron y
// mueve las unidades un poco en cada consulta.
$mockDir = str_replace('\\', '/', sys_get_temp_dir()) . '/camca_wialon_' . getmypid();
@mkdir($mockDir, 0777, true);
file_put_contents($mockDir . '/mock.php', <<<'PHP'
<?php
$dir = __DIR__;

// El proveedor de teselas simulado: anota cada pedido con quién dijo ser, y
// se lo puede hacer fallar (teselas_modo.txt) para probar qué hace el panel.
if (preg_match('#^/tiles/(\d+)/(\d+)/(\d+)\.png$#', (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), $m)) {
    file_put_contents("$dir/teselas.log", "$m[1]/$m[2]/$m[3]|" . ($_SERVER['HTTP_USER_AGENT'] ?? '') . '|' . ($_SERVER['HTTP_REFERER'] ?? '') . "\n", FILE_APPEND);
    $modo = trim((string) @file_get_contents("$dir/teselas_modo.txt"));
    if ($modo === 'caido') { http_response_code(503); echo 'caido'; return; }
    if ($modo === 'html') { header('Content-Type: text/html'); echo '<html>esto no es una imagen</html>'; return; }
    header('Content-Type: image/png');
    echo base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
    return;
}

$svc = $_GET['svc'] ?? '';
$p = json_decode($_GET['params'] ?? '{}', true) ?: [];
file_put_contents("$dir/pedidos.log", $svc . "\n", FILE_APPEND);
header('Content-Type: application/json');
$token = trim((string) @file_get_contents("$dir/token.txt"));
switch ($svc) {
    case 'token/login':
        echo ($p['token'] ?? '') === $token ? json_encode(['eid' => 'sid-simulado']) : json_encode(['error' => 8]);
        break;
    case 'core/search_items':
        $n = (int) @file_get_contents("$dir/paso.txt") + 1;
        file_put_contents("$dir/paso.txt", (string) $n);
        $t = time() - 30;
        $u = static fn(int $id, string $nm, float $lat, float $lon, int $v) => [
            'id' => $id, 'nm' => $nm, 'cnm' => 100000 + $n * 500,
            'pos' => ['y' => $lat, 'x' => $lon, 's' => $v, 'c' => 90, 'sc' => 9, 't' => $t + $n],
        ];
        echo json_encode(['items' => [
            $u(9001, 'AB123CD', -31.537 + 0.002 * $n, -68.536 + 0.003 * $n, 40),
            $u(9002, 'AC456EF', -31.60, -68.60 - 0.001 * $n, 0),
            $u(9003, 'AB123CD  VIDEO', -31.537, -68.536, 40),
        ]]);
        break;
    default:
        echo json_encode(['ok' => 1]);
}
PHP);
file_put_contents($mockDir . '/token.txt', TOKEN);
$puertoMock = random_int(41000, 49000);
$mock = proc_open(PHP_BINARY . ' -S 127.0.0.1:' . $puertoMock . ' ' . escapeshellarg($mockDir . '/mock.php'),
    [0 => ['pipe', 'r'], 1 => ['file', $mockDir . '/mock.log', 'a'], 2 => ['file', $mockDir . '/mock.log', 'a']], $tubMock);
register_shutdown_function(static function () use ($mock) {
    $e = proc_get_status($mock);
    if (PHP_OS_FAMILY === 'Windows') exec('taskkill /F /T /PID ' . (int) $e['pid'] . ' 2>NUL'); else proc_terminate($mock);
});
for ($i = 0; $i < 40 && @file_get_contents("http://127.0.0.1:$puertoMock/?svc=ping") === false; $i++) usleep(150000);

// El token REAL de la instalación de origen, si hay uno: también se busca.
$origen = getenv('CAMCA_PRIV');
$tokenReal = (string) ((is_file($origen . '/config.php') ? (require $origen . '/config.php') : [])['wialon']['token'] ?? '');

// La configuración de la prueba: Wialon y el proveedor del mapa son el simulado.
$cfg = [
    'wialon' => ['host' => "http://127.0.0.1:$puertoMock", 'token' => TOKEN],
    'mapa' => ['teselas_url' => "http://127.0.0.1:$puertoMock/tiles/{z}/{x}/{y}.png"],
    'sitio' => ['url_publica' => 'https://prueba.camca.test'],
];
Prueba::preparar('camca_prueba_f38', $cfg);
$ok = [Prueba::class, 'ok'];
$titulo = [Prueba::class, 'titulo'];
$S = Prueba::supervisor('coord@camca.test', 'supervisor');
$poll = static function (): string {
    exec(Prueba::php() . ' ' . escapeshellarg(Prueba::$api . '/cli/gps_poll.php') . ' 2>&1', $out, $c);
    return implode("\n", $out);
};
$flota = static fn() => Prueba::http('GET', '/api/v1/flota', null, $S['token']);

// ===========================================================================
$titulo('1. El cron trae las posiciones del Wialon simulado');
$vehiculo = Recursos::altaVehiculo(['patente' => 'AB123CD'], null)['id'];
$persona = Recursos::altaPersona(['nombre' => 'Juan Pérez', 'dni' => '30123456', 'rol_operativo' => 'chofer'], null)['id'];
$cua = Recursos::crearCuadrilla('Norte', null)['id'];
Recursos::agregarMiembro($cua, $persona, null);
Asignacion::asignar(gmdate('Y-m-d', time() - 3 * 3600), $cua, $vehiculo, null, null, null);

$salida = $poll();
$ok(str_contains($salida, 'Posiciones nuevas: 2'), 'el cron consulta el Wialon simulado y guarda dos posiciones', trim(strrchr($salida, "\n") ?: $salida));
$r = $flota();
$u = array_column($r['json']['datos']['unidades'] ?? [], null, 'nombre');
$ok($r['estado'] === 200 && count($u) === 2 && !isset($u['AB123CD  VIDEO']), 'el panel muestra las dos unidades; el gemelo de cámara no', implode(', ', array_keys($u)));
$ok(($r['json']['datos']['rastreo_vivo'] ?? false) === true, 'con el rastreo en vivo');
$ok(($u['AB123CD']['patente'] ?? '') === 'AB123CD' && ($u['AB123CD']['asignado'] ?? '') === 'Norte',
    'la unidad se enlaza a su camioneta y dice qué cuadrilla la lleva hoy', ($u['AB123CD']['asignado'] ?? '—'));
$ok(($u['AB123CD']['edad_min'] ?? 99) <= 1 && ($u['AB123CD']['senial_vieja'] ?? true) === false, 'la posición es de hace menos de un minuto', ($u['AB123CD']['edad_min'] ?? '?') . ' min');
$lat1 = $u['AB123CD']['lat'] ?? null;

// ===========================================================================
$titulo('2. Las posiciones se actualizan');
$sesion1 = Db::una('SELECT sid, sid_utc FROM gps_estado WHERE id = 1');
sleep(1);
$poll();
$u2 = array_column($flota()['json']['datos']['unidades'] ?? [], null, 'nombre');
$ok($lat1 !== null && ($u2['AB123CD']['lat'] ?? null) !== $lat1 && abs(($u2['AB123CD']['lat'] ?? 0) - $lat1 - 0.002) < 1e-6,
    'la camioneta que el Wialon movió aparece movida en el panel', $lat1 . ' → ' . ($u2['AB123CD']['lat'] ?? '?'));
$ok(count($u2['AB123CD']['rastro'] ?? []) === 2, 'y su rastro de la última hora tiene los dos puntos');
$ok(($u2['AC456EF']['velocidad'] ?? -1) === 0, 'la detenida figura a 0 km/h');

// Wialon limita los logins por hora: el cron tiene que reusar la sesión, no
// abrir una por corrida. El simulado anota cada pedido que recibe.
$pedidos = array_count_values(array_filter(explode("\n", (string) @file_get_contents($mockDir . '/pedidos.log'))));
$ok(($pedidos['token/login'] ?? 0) === 1 && !isset($pedidos['core/logout']),
    'dos corridas seguidas del cron usan una sola sesión de Wialon: no hay un login por corrida',
    ($pedidos['token/login'] ?? 0) . ' login, ' . ($pedidos['core/logout'] ?? 0) . ' logout');
$sesion2 = Db::una('SELECT sid, sid_utc FROM gps_estado WHERE id = 1');
$ok($sesion1 !== null && $sesion2 !== null && $sesion2['sid'] === $sesion1['sid'] && (string) $sesion2['sid_utc'] > (string) $sesion1['sid_utc'],
    'y el reloj de la sesión corre desde el último uso, no desde el login', ($sesion1['sid_utc'] ?? '?') . ' → ' . ($sesion2['sid_utc'] ?? '?'));

// ===========================================================================
$titulo('3. El token no sale del servidor');
$enDist = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(Prueba::$raiz . '/dist', FilesystemIterator::SKIP_DOTS));
$archivos = 0;
foreach ($it as $f) {
    $archivos++;
    $c = (string) file_get_contents($f->getPathname());
    if (str_contains($c, 'tk-PRUEBA') || (strlen($tokenReal) >= 16 && str_contains($c, $tokenReal))) $enDist[] = $f->getPathname();
}
$ok($enDist === [], "grep del token en dist/: cero, en $archivos archivos" . (strlen($tokenReal) >= 16 ? ' (el de prueba y el real de la instalación)' : ''), implode(', ', $enDist));
$ok(!str_contains($flota()['cuerpo'], 'tk-PRUEBA') && !str_contains($flota()['cuerpo'], 'sid-simulado'),
    'ni el token ni la sesión de Wialon viajan en la respuesta del panel');
$js = (string) file_get_contents(Prueba::$raiz . '/dist/app/js/supervisor.js');
$ok(!preg_match('/wialon\.(us|com)|hst-api/i', $js), 'el panel no conoce la dirección de Wialon: todo pasa por /api/v1/flota');
$csp = (string) @file_get_contents(Prueba::$raiz . '/dist/app/supervisor/index.html');
$ok(preg_match('/connect-src[^;"]*/', $csp, $m) === 1 && !str_contains($m[0], 'wialon'),
    'y la CSP del panel no deja al navegador hablar con Wialon aunque lo intentara', $m[0] ?? '');

// Con el token vencido, el error que queda registrado no lo repite.
file_put_contents($mockDir . '/token.txt', 'otro-token');
Db::q('UPDATE gps_estado SET sid = NULL, sid_utc = NULL WHERE id = 1');
$poll();
$err = (string) Db::col('SELECT ultimo_error FROM gps_estado WHERE id = 1');
$ok($err !== '' && !str_contains($err, 'tk-PRUEBA'), 'con el token rechazado queda el error, sin el token adentro', $err);
$logs = '';
foreach (glob(Prueba::$priv . '/logs/*') ?: [] as $f) $logs .= (string) file_get_contents($f);
$ok(!str_contains($logs, 'tk-PRUEBA') && !str_contains((string) Db::col("SELECT GROUP_CONCAT(contenido) FROM auditoria"), 'tk-PRUEBA'),
    'ni en los logs de la API ni en la auditoría');

// ===========================================================================
$titulo('4. Quién miró dónde estaba cada camioneta');
$antes = (int) Db::col('SELECT COUNT(*) FROM gps_acceso_log WHERE usuario_id = :u', [':u' => $S['id']]);
for ($i = 0; $i < 5; $i++) $flota();
$despues = (int) Db::col('SELECT COUNT(*) FROM gps_acceso_log WHERE usuario_id = :u', [':u' => $S['id']]);
$ok($antes === 2 && $despues === 2, 'cada consulta de posiciones queda registrada, una vez cada diez minutos por persona y unidad, no una por refresco',
    "$antes filas tras la primera consulta, $despues después de cinco refrescos más");

// ===========================================================================
$titulo('5. Por qué el rastreo no está en vivo, cuando no lo está');
$rastreo = static fn(): array => $flota()['json']['datos']['rastreo'] ?? [];
// Así quedó después del punto 3: Wialon rechazó el token hace un momento.
$r = $rastreo();
$ok(($r['estado'] ?? '') === 'en_espera' && ($r['vivo'] ?? true) === false && ($r['hasta'] ?? null) !== null
    && str_contains((string) ($r['detalle'] ?? ''), 'token'),
    'con el token rechazado el panel deja de decir «en vivo» en el acto, y dice la causa y cuándo se reintenta',
    ($r['estado'] ?? '?') . ' · ' . ($r['detalle'] ?? '') . ' · hasta ' . ($r['hasta'] ?? '?'));
$ok(($flota()['json']['datos']['rastreo_vivo'] ?? true) === false && !str_contains(json_encode($r), 'tk-PRUEBA'),
    'la causa viaja sin el token adentro');

Db::q('UPDATE gps_estado SET backoff_hasta = UTC_TIMESTAMP() - INTERVAL 1 MINUTE, ultimo_ok_utc = UTC_TIMESTAMP() - INTERVAL 2 HOUR WHERE id = 1');
$ok(($rastreo()['estado'] ?? '') === 'con_error', 'pasada la hora de reintentar sin que nadie lo haga, queda como un error a secas');

Db::q('UPDATE gps_estado SET ultimo_error = NULL, backoff_hasta = NULL WHERE id = 1');
$r = $rastreo();
$ok(($r['estado'] ?? '') === 'sin_muestreo' && ($r['muestreo'] ?? null) !== null,
    'sin error anotado y sin muestreos recientes lo que falta es el cron, y se dice desde cuándo', ($r['estado'] ?? '?') . ' · ' . ($r['muestreo'] ?? '—'));

Prueba::escribirConfig(array_replace_recursive($cfg, ['wialon' => ['token' => '']]));
$ok(($rastreo()['estado'] ?? '') === 'sin_configurar', 'sin token cargado no es que «no responde»: todavía no está conectado');

Prueba::escribirConfig($cfg);
file_put_contents($mockDir . '/token.txt', TOKEN);
$poll();
$r = $rastreo();
$ok(($r['estado'] ?? '') === 'vivo' && ($r['vivo'] ?? false) === true && array_key_exists('detalle', $r) && $r['detalle'] === null,
    'y con un muestreo bueno vuelve a estar en vivo', ($r['estado'] ?? '?'));

// ===========================================================================
$titulo('6. El recorrido de un día');
// Un día armado a mano, con un caso de cada cosa: una detención en una parada
// de la ruta, una en la calle, un tramo sin posiciones, una detención con el
// rastreador dormido media hora y la vuelta a la base.
$fecha = gmdate('Y-m-d', time() - 3 * 3600 - 86400);                  // ayer, en Argentina
$diaSemana = (int) gmdate('N', (int) strtotime($fecha . ' 12:00:00'));
Prueba::jornada(9101, $fecha, $diaSemana === 7 ? 1 : $diaSemana);
Db::q('UPDATE jornada SET vehiculo_id = :v WHERE id = 9101', [':v' => $vehiculo]);
$unidad = (int) Db::col("SELECT id FROM gps_unidad WHERE nombre = 'AB123CD'");
$base = Db::una('SELECT lat, lon FROM base_operativa ORDER BY id LIMIT 1');
$base = [(float) $base['lat'], (float) $base['lon']];
$sitios = Db::todas('SELECT pe.orden, s.nombre, s.lat, s.lon FROM parada_ejecucion pe JOIN sitio s ON s.id = pe.sitio_id
                      WHERE pe.jornada_id = 9101 ORDER BY pe.orden');
$lejos = static fn(array $a, array $b, float $m): bool => Conciliador::distancia($a[0], $a[1], $b[0], $b[1]) > $m;
// Dos paradas de la ruta que no estén pegadas entre sí ni a la base.
$p1 = null;
$p3 = null;
foreach ($sitios as $s) {
    $c = [(float) $s['lat'], (float) $s['lon']];
    if (!$lejos($c, $base, 1000)) continue;
    if ($p1 === null) { $p1 = $s + ['c' => $c]; continue; }
    if ($lejos($c, $p1['c'], 1000)) { $p3 = $s + ['c' => $c]; break; }
}
// Un punto en la calle: lejos de todo sitio conocido.
$calle = [$p1['c'][0] + 0.05, $p1['c'][1] + 0.05];
$todos = Db::todas('SELECT lat, lon FROM sitio');
while (array_filter($todos, static fn($s) => !$lejos($calle, [(float) $s['lat'], (float) $s['lon']], 500))) $calle[0] += 0.01;

$t0 = (int) strtotime($fecha . ' 11:00:00');                           // las 8:00 de Argentina
$min = static fn(int $m, int $s = 0): int => $t0 + $m * 60 + $s;
$pts = [];
$entre = static fn(array $a, array $b, float $f): array => [$a[0] + ($b[0] - $a[0]) * $f, $a[1] + ($b[1] - $a[1]) * $f];
$pts[] = [$min(0), $base, 0];
for ($k = 1; $k <= 5; $k++) $pts[] = [$min($k), $entre($base, $p1['c'], $k / 6), 40];
for ($k = 0; $k < 10; $k++) $pts[] = [$min(10 + $k), [$p1['c'][0] + ($k % 3) * 0.00001, $p1['c'][1]], 0];            // 8:10 a 8:19 en la parada
for ($k = 1; $k <= 3; $k++) $pts[] = [$min(19 + 2 * $k), $entre($p1['c'], $calle, $k / 4), 38];
for ($k = 0; $k < 4; $k++) $pts[] = [$min(30 + $k), $calle, 0];                                                         // 8:30 a 8:33 en la calle
$pts[] = [$min(80), $p3['c'], 0];                                                                                      // 47 minutos sin posiciones
$pts[] = [$min(110), $p3['c'], 0];                                                                                     // media hora quieto, dos reportes
$pts[] = [$min(115), $entre($p3['c'], $base, 0.4), 35];
$pts[] = [$min(120), $entre($p3['c'], $base, 0.8), 35];
$pts[] = [$min(125), $base, 0];
$pts[] = [$min(135), $base, 0];
foreach ($pts as $i => [$t, $c, $v]) {
    Db::q('INSERT INTO gps_posicion (unidad_id, ts_utc, lat, lon, velocidad, odo_m) VALUES (:u, FROM_UNIXTIME(:t), :la, :lo, :v, :o)',
          [':u' => $unidad, ':t' => $t, ':la' => $c[0], ':lo' => $c[1], ':v' => $v, ':o' => 1000000 + (int) round(42300 * $i / (count($pts) - 1))]);
}
$recorrido = static fn(int $u, string $f, ?string $tok) => Prueba::http('GET', "/api/v1/flota/recorrido?unidad=$u&fecha=$f", null, $tok);

$r = $recorrido($unidad, $fecha, $S['token']);
$d = $r['json']['datos'] ?? [];
$s = $d['resumen'] ?? [];
$ok($r['estado'] === 200 && count($d['puntos'] ?? []) === count($pts) && ($s['desde'] ?? 0) === $min(0) && ($s['hasta'] ?? 0) === $min(135),
    'el recorrido trae todas las posiciones del día, en orden, de la primera a la última', count($d['puntos'] ?? []) . ' de ' . count($pts));
$ok(($s['km'] ?? 0) === 42.3 && ($s['km_fuente'] ?? '') === 'odometro', 'los km son los del odómetro cuando la unidad lo reporta, y lo dice',
    ($s['km'] ?? '?') . ' km · ' . ($s['km_fuente'] ?? '?'));
$det = $d['detenciones'] ?? [];
$ok(count($det) === 4, 'cuatro detenciones: ni más (un camión de paso no se detuvo) ni menos', (string) count($det));
$ok(($det[0]['tipo'] ?? '') === 'parada' && ($det[0]['orden'] ?? 0) === (int) $p1['orden'] && ($det[0]['lugar'] ?? '') === $p1['nombre']
    && ($det[0]['seg'] ?? 0) === 540 && ($det[0]['desde'] ?? 0) === $min(10),
    'la primera es en una parada de la ruta de ese día: dice cuál, desde cuándo y cuánto', 'parada ' . ($det[0]['orden'] ?? '?') . ' · ' . ($det[0]['seg'] ?? '?') . ' s');
$ok(isset($det[1]) && $det[1]['tipo'] === null && $det[1]['lugar'] === null && $det[1]['seg'] === 180,
    'la detención en la calle queda sin nombre: está fuera de todo sitio conocido, y es la que alguien quiere mirar');
$ok(($det[2]['tipo'] ?? '') === 'parada' && ($det[2]['orden'] ?? 0) === (int) $p3['orden'] && ($det[2]['seg'] ?? 0) === 1800,
    'dos reportes en el mismo lugar con media hora en el medio son una sola detención: un camión estacionado reporta poco');
$ok(($det[3]['tipo'] ?? '') === 'base' && ($det[3]['seg'] ?? 0) === 600, 'y la vuelta a la base figura como la base');
$ok(($s['detenido_seg'] ?? 0) === 3120 && ($s['en_marcha_seg'] ?? 0) === 135 * 60 - 3120 && ($s['vel_max'] ?? 0) === 40,
    'el resumen cuadra: detenido más en marcha es el día entero', ($s['detenido_seg'] ?? '?') . ' + ' . ($s['en_marcha_seg'] ?? '?') . ' s');
$ok(count($d['huecos'] ?? []) === 1 && ($d['huecos'][0]['desde'] ?? 0) === $min(33) && ($d['huecos'][0]['hasta'] ?? 0) === $min(80),
    'los 47 minutos sin posiciones entre dos lugares distintos se informan como un tramo sin datos, no como un camino');
$j = $d['jornadas'][0] ?? [];
$ok(($j['id'] ?? 0) === 9101 && count($j['paradas'] ?? []) === count($sitios) && ($j['paradas'][0]['estado'] ?? '') === 'ejecutada',
    'viene la ruta que ese camión tenía ese día, con sus paradas y cómo quedó cada una', count($j['paradas'] ?? []) . ' paradas');
$ok(($d['dias'][0]['fecha'] ?? '') === gmdate('Y-m-d', time() - 3 * 3600) && in_array($fecha, array_column($d['dias'] ?? [], 'fecha'), true),
    'y la lista de días con recorrido, para no tener que adivinar cuál tiene', implode(', ', array_column($d['dias'] ?? [], 'fecha')));
$ok(!str_contains($r['cuerpo'], 'tk-PRUEBA') && !str_contains($r['cuerpo'], 'sid-simulado'), 'ni el token ni la sesión de Wialon viajan con el recorrido');

// El día es el de Argentina: termina a las 3:00 UTC del día siguiente.
$finDia = (int) strtotime($fecha . ' 03:00:00') + 86400;
foreach ([$finDia - 1, $finDia] as $t) {
    Db::q('INSERT INTO gps_posicion (unidad_id, ts_utc, lat, lon, velocidad) VALUES (:u, FROM_UNIXTIME(:t), :la, :lo, 0)',
          [':u' => $unidad, ':t' => $t, ':la' => $base[0], ':lo' => $base[1]]);
}
$d2 = $recorrido($unidad, $fecha, $S['token'])['json']['datos'] ?? [];
$ok(count($d2['puntos'] ?? []) === count($pts) + 1 && ($d2['resumen']['hasta'] ?? 0) === $finDia - 1,
    'la posición de las 23:59:59 de Argentina es de ese día; la de las 00:00:00 ya es del siguiente');
$ok(($d2['resumen']['km_fuente'] ?? '') === 'estimado' && ($d2['resumen']['km'] ?? 0) > 0,
    'con una posición sin odómetro los km pasan a ser una estimación por posiciones, y se dice', ($d2['resumen']['km'] ?? '?') . ' km · ' . ($d2['resumen']['km_fuente'] ?? '?'));

$ok($recorrido(999999, $fecha, $S['token'])['estado'] === 404, 'una unidad que no existe: 404');
$ok($recorrido($unidad, '2026-02-31', $S['token'])['estado'] === 422 && Prueba::http('GET', '/api/v1/flota/recorrido', null, $S['token'])['estado'] === 422,
    'una fecha imposible o un pedido sin unidad: 422, no un día vacío');
$ok($recorrido($unidad, $fecha, null)['estado'] === 401, 'sin sesión no hay recorrido');

// Quién miró el recorrido de qué día.
$mirados = static fn(): array => Db::todas('SELECT unidad_id, fecha_consultada FROM gps_acceso_log
    WHERE usuario_id = :u AND fecha_consultada IS NOT NULL ORDER BY id', [':u' => $S['id']]);
$l = $mirados();
$ok(count($l) === 1 && (int) $l[0]['unidad_id'] === $unidad && $l[0]['fecha_consultada'] === $fecha,
    'queda anotado quién miró el recorrido, de qué unidad y de QUÉ DÍA; una vez, no una por refresco', count($l) . ' fila');
$recorrido($unidad, gmdate('Y-m-d', time() - 3 * 3600), $S['token']);
$ok(count($mirados()) === 2, 'mirar otro día es otra consulta, y se anota aparte');

// ===========================================================================
$titulo('7. El mapa de calles: teselas a demanda, guardadas en el servidor');
$tesela = static fn(string $zxy, ?string $tok) => Prueba::http('GET', '/api/v1/tesela/' . $zxy, null, $tok);
$pedidas = static fn(): array => array_values(array_filter(explode("\n", (string) @file_get_contents($mockDir . '/teselas.log'))));
$guardada = Prueba::$priv . '/teselas/13/2536/4852';
$sinPausa = static fn() => @unlink(Prueba::$priv . '/teselas/.pausa');

$r = $tesela('13/2536/4852', $S['token']);
$ok($r['estado'] === 200 && ($r['cabeceras']['content-type'] ?? '') === 'image/png' && str_starts_with($r['cuerpo'], "\x89PNG"),
    'la tesela de San Juan llega como imagen, servida por la propia API', $r['estado'] . ' ' . ($r['cabeceras']['content-type'] ?? ''));
$l = $pedidas();
$ok(count($l) === 1 && str_starts_with($l[0], '13/2536/4852|CAMCA-Plataforma/1.0 (+https://prueba.camca.test)|https://prueba.camca.test/'),
    'al proveedor se le pidió una vez, diciendo quién la pide y desde qué sitio', $l[0] ?? '');
for ($i = 0; $i < 3; $i++) $tesela('13/2536/4852', $S['token']);
$ok(count($pedidas()) === 1 && is_file($guardada), 'pedirla de nuevo no vuelve al proveedor: sale de lo guardado en camca_priv, fuera de lo que se publica');
$ok($tesela('13/4200/2700', $S['token'])['estado'] === 404 && count($pedidas()) === 1, 'una tesela de otra parte del mundo ni se sirve ni se pide');
$ok($tesela('13/2536/4852', null)['estado'] === 401, 'sin sesión no hay tesela: no es un proxy de mapas abierto');
$malas = array_map(static fn($t) => $tesela($t, $S['token'])['estado'], ['20/1/1', 'x/1/2', '13/9999999999/5', '13/2536/99999']);
$ok($malas === [404, 404, 404, 404] && count($pedidas()) === 1, 'un zoom que no existe, letras o números fuera de rango: 404, sin molestar al proveedor', implode(' ', $malas));

file_put_contents($mockDir . '/teselas_modo.txt', 'caido');
$r1 = $tesela('13/2537/4852', $S['token']);
$n = count($pedidas());
$r2 = $tesela('13/2538/4852', $S['token']);
$ok($r1['estado'] === 404 && $r2['estado'] === 404 && count($pedidas()) === $n,
    'con el proveedor caído falta la tesela (404, no un 500) y no se le insiste con cada cuadro del mapa', "$n pedidos al proveedor");
touch($guardada, time() - 40 * 86400);
$ok($tesela('13/2536/4852', $S['token'])['estado'] === 200, 'la que ya estaba guardada se sigue viendo, aunque esté vencida y el proveedor no conteste');

$sinPausa();
file_put_contents($mockDir . '/teselas_modo.txt', 'html');
$ok($tesela('13/2539/4852', $S['token'])['estado'] === 404 && !is_file(Prueba::$priv . '/teselas/13/2539/4852'),
    'lo que el proveedor mande y no sea una imagen no se guarda ni se sirve');

$sinPausa();
file_put_contents($mockDir . '/teselas_modo.txt', 'ok');
$n = count($pedidas());
$r = $tesela('13/2536/4852', $S['token']);
clearstatcache();
$ok($r['estado'] === 200 && count($pedidas()) === $n + 1 && filemtime($guardada) > time() - 60,
    'cuando el proveedor vuelve, la vencida se renueva');

$csp = (string) @file_get_contents(Prueba::$raiz . '/dist/app/supervisor/index.html');
preg_match('/img-src[^;"]*/', $csp, $img);
$jsMapa = '';
foreach (['flota.js', 'mapa_calles.js', 'teselas.js'] as $f) $jsMapa .= (string) file_get_contents(Prueba::$raiz . '/dist/app/js/' . $f);
$ok(trim($img[0] ?? '') === "img-src 'self' data: blob:" && !preg_match('#https?://[a-z0-9.-]*(openstreetmap|tile)#i', $jsMapa),
    'el navegador no habla con el proveedor del mapa: la CSP no lo deja y el JavaScript no conoce su dirección', $img[0] ?? '');

Prueba::escribirConfig(array_replace_recursive($cfg, ['mapa' => ['teselas_url' => '']]));
$ok($tesela('13/2536/4852', $S['token'])['estado'] === 404 && ($flota()['json']['datos']['mapa']['activo'] ?? true) === false,
    'sin proveedor configurado no hay teselas y el panel lo sabe: dibuja la flota sobre fondo liso');
Prueba::escribirConfig($cfg);
$ok(Prueba::errores500() === 0, 'cero respuestas 500 en toda la prueba', (string) Prueba::errores500());
Prueba::fin();
