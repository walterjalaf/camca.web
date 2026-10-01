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

Prueba::preparar('camca_prueba_f38', ['wialon' => ['host' => "http://127.0.0.1:$puertoMock", 'token' => TOKEN]]);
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
$ok(Prueba::errores500() === 0, 'cero respuestas 500 en toda la prueba', (string) Prueba::errores500());
Prueba::fin();
