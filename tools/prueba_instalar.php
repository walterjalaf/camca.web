<?php
declare(strict_types=1);

/**
 * Verificación ejecutable del instalador de la primera puesta en marcha
 * (cierre, F4.6).
 *
 * Desde CERO: una base vacía y una carpeta privada vacía, el servidor PHP
 * sirviendo dist/ de verdad, y el instalador por HTTP. Después de instalar:
 * la salud da bien, el administrador entra, el cron de migraciones no tiene
 * nada pendiente, y el instalador contesta 404 para siempre. Y lo que no
 * tiene que poder pasar: sin token, con una base remota, con una base que ya
 * tiene usuarios, o dos veces.
 *
 * Uso:
 *   CAMCA_PRIV=/ruta/a/camca_priv  php tools/prueba_instalar.php
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }

$raiz = dirname(__DIR__);
$dist = str_replace('\\', '/', $raiz . '/dist');
if (!is_file($dist . '/api/index.php')) { fwrite(STDERR, "Falta dist/api. Corré primero: npm run build\n"); exit(1); }
$origen = getenv('CAMCA_PRIV');
if (!$origen || !is_file($origen . '/config.php')) { fwrite(STDERR, "Falta CAMCA_PRIV con config.php (acceso a MariaDB).\n"); exit(1); }
$db = (require $origen . '/config.php')['db'];
$fallas = 0;
$ok = static function (bool $c, string $t, string $x = '') use (&$fallas): void {
    echo ($c ? '  ok   ' : '  FALLA') . '  ' . $t . ($x !== '' ? '   ' . $x : '') . PHP_EOL;
    if (!$c) $fallas++;
};
$titulo = static fn(string $t) => print(PHP_EOL . $t . PHP_EOL);

// Base vacía y carpeta privada vacía.
$base = 'camca_prueba_instalar';
$root = new PDO('mysql:host=' . $db['host'] . ';charset=utf8mb4', $db['usuario'], $db['clave'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec("DROP DATABASE IF EXISTS `$base`");
$root->exec("CREATE DATABASE `$base` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$priv = str_replace('\\', '/', sys_get_temp_dir()) . '/camca_instalar_' . getmypid();
$borrar = static function (string $d) use (&$borrar): void {
    foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) ? $borrar($f) : @unlink($f);
    @rmdir($d);
};
$borrar($priv);
@mkdir($priv, 0700, true);
$token = 'CAMCA-PRUEB-AAAAA-BBBBB-CCCCC-DDDDD-EEEEE';

// Servidor: dist/ con la carpeta privada VACÍA y el hash del token de prueba.
$puerto = random_int(42000, 49000);
$router = $priv . '/../camca_instalar_router_' . getmypid() . '.php';
file_put_contents($router, <<<PHP
<?php
\$u = parse_url(\$_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (str_starts_with(\$u, '/api/')) { \$_SERVER['SCRIPT_NAME'] = '/api/index.php'; require '$dist/api/index.php'; return true; }
return false;
PHP);
$php = PHP_BINARY;
// El servidor, con sodium si este PHP lo puede cargar (en XAMPP viene apagado
// en el php.ini): sin eso no hay clave de firma que generar.
$sonda = ' -r ' . escapeshellarg("echo (int) extension_loaded('sodium');");
$ext = trim((string) shell_exec(escapeshellarg($php) . $sonda)) === '1' ? '' : ' -d extension=sodium';
$conSodio = trim((string) shell_exec(escapeshellarg($php) . $ext . $sonda)) === '1';
$srv = proc_open($php . $ext . ' -S 127.0.0.1:' . $puerto . ' -t ' . escapeshellarg($dist) . ' ' . escapeshellarg($router),
    [0 => ['pipe', 'r'], 1 => ['file', $priv . '/../srv_' . getmypid() . '.log', 'a'], 2 => ['file', $priv . '/../srv_' . getmypid() . '.log', 'a']], $tub, null,
    array_merge(getenv(), ['CAMCA_PRIV' => $priv, 'CAMCA_INSTALAR_SHA256' => hash('sha256', $token), 'PHP_CLI_SERVER_WORKERS' => '2']));
register_shutdown_function(static function () use ($srv) {
    $e = proc_get_status($srv);
    if (PHP_OS_FAMILY === 'Windows') exec('taskkill /F /T /PID ' . (int) $e['pid'] . ' 2>NUL'); else proc_terminate($srv);
});
for ($i = 0; $i < 40 && @fsockopen('127.0.0.1', $puerto) === false; $i++) usleep(150000);
$http = static function (string $m, string $ruta, ?array $json = null, array $cab = []) use ($puerto): array {
    $ch = curl_init("http://127.0.0.1:$puerto$ruta");
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $m, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120,
        CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $json !== null ? ['Content-Type: application/json'] : [], $cab)]);
    if ($json !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json));
    $c = (string) curl_exec($ch);
    $e = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['estado' => $e, 'json' => json_decode($c, true), 'cuerpo' => $c];
};
$datos = ['token' => $token, 'db_host' => $db['host'] === 'localhost' ? 'localhost' : '127.0.0.1', 'db_nombre' => $base, 'db_usuario' => $db['usuario'],
          'db_clave' => $db['clave'], 'admin_nombre' => 'Dirección CAMCA', 'admin_email' => 'Direccion@Camca.test',
          'admin_clave' => 'una clave larga del admin', 'url_publica' => "http://127.0.0.1:$puerto"];
$codigo = static fn(array $r) => $r['json']['error']['codigo'] ?? ('HTTP ' . $r['estado']);

// ===========================================================================
$titulo('1. Antes de instalar');
$r = $http('GET', '/api/v1/instalar');
$ok($r['estado'] === 200 && ($r['json']['datos']['instalado'] ?? true) === false, 'el instalador dice qué tiene el servidor');
$ok(($r['json']['datos']['destino_escribible'] ?? false) === true && ($r['json']['datos']['php_ok'] ?? false) === true
    && ($r['json']['datos']['extensiones']['pdo_mysql'] ?? false) === true, 'PHP, pdo_mysql y la carpeta privada, en condiciones');
$ok(!is_file($priv . '/config.php') && glob($priv . '/*') === [], 'mirar no escribe nada');
$ok(!isset($r['json']['datos']['destino']), 'y sin el token no muestra la ruta del servidor');
// Revisión de la Fase 4: una instalación hecha a mano en OTRO de los lugares
// donde la plataforma busca camca_priv también apaga el instalador.
$otra = $dist . '/api/camca_priv';
@mkdir($otra, 0700, true);
file_put_contents($otra . '/INSTALADO', '{}');
$ok($http('GET', '/api/v1/instalar')['estado'] === 404 && $http('POST', '/api/v1/instalar', $datos ?? ['token' => $token])['estado'] === 404,
    'con una instalación en otro nivel de camca_priv, el instalador contesta 404');
unlink($otra . '/INSTALADO');
rmdir($otra);

// ===========================================================================
$titulo('2. Lo que no tiene que poder pasar');
$ok($codigo($http('POST', '/api/v1/instalar', ['token' => 'CAMCA-NO-ES-ESTE'] + $datos)) === 'TOKEN_INVALIDO', 'sin el token, 403');
$ok($http('POST', '/api/v1/instalar', ['db_host' => 'base.de-otro.example'] + $datos)['estado'] === 422,
    'una base en otro servidor, no: nadie apunta la plataforma a su propia base');
$ok($http('POST', '/api/v1/instalar', ['url_publica' => 'http://camcasoluciones.com.ar'] + $datos)['estado'] === 422
    && $http('POST', '/api/v1/instalar', ['admin_clave' => 'corta'] + $datos)['estado'] === 422, 'ni una dirección sin https, ni una contraseña corta');
$ok($http('POST', '/api/v1/instalar', ['db_clave' => 'no-es-esta'] + $datos)['estado'] === 422 && !is_file($priv . '/config.php'),
    'con la contraseña de la base mal: 422, y no se escribe ninguna configuración');
$root->exec("CREATE TABLE `$base`.usuario (id INT PRIMARY KEY, nombre VARCHAR(20))");
$root->exec("INSERT INTO `$base`.usuario VALUES (1, 'alguien')");
$r = $http('POST', '/api/v1/instalar', $datos);
$ok($codigo($r) === 'BASE_CON_DATOS' && !is_file($priv . '/config.php'), 'una base que ya tiene usuarios no se pisa', substr($r['cuerpo'], 0, 200));
$root->exec("DROP DATABASE `$base`");
$root->exec("CREATE DATABASE `$base` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

// ===========================================================================
$titulo('3. Instalar');
$r = $http('POST', '/api/v1/instalar', $datos);
$d = $r['json']['datos'] ?? [];
$manifiesto = json_decode((string) file_get_contents($dist . '/api/migraciones/MANIFEST.json'), true);
$ok($r['estado'] === 201 && ($d['migraciones'] ?? 0) === count($manifiesto), 'instala: aplica todas las migraciones',
    ($d['migraciones'] ?? '?') . ' de ' . count($manifiesto) . ($r['estado'] !== 201 ? ' · ' . substr($r['cuerpo'], 0, 300) : ''));
$cfg = is_file($priv . '/config.php') ? require $priv . '/config.php' : [];
$ok(($cfg['entorno'] ?? '') === 'produccion' && preg_match('/^[0-9a-f]{64}$/', (string) ($cfg['pepper_pin'] ?? '')) === 1
    && ($cfg['db']['nombre'] ?? '') === $base && is_file($priv . '/INSTALADO'),
    'escribe camca_priv/config.php con secretos propios, y la marca de instalado');
$ok(!$conSodio || (is_file($priv . '/firma_ed25519.key') && ($d['firma_publica'] ?? null) === trim((string) file_get_contents($priv . '/firma_ed25519.pub'))),
    'genera la clave de firma de los remitos, y devuelve la pública para guardarla afuera');
$ok(count($d['crons'] ?? []) === 7 && str_contains($d['crons'][0], '/api/cli/migrar.php'), 'y la lista de crons con las rutas de este servidor');
$ok(is_file($priv . '/.htaccess') && trim((string) file_get_contents($priv . '/.htaccess')) === 'Require all denied', 'la carpeta privada se niega a servir nada, por si acaso');

// ===========================================================================
$titulo('4. Después de instalar');
$ok($http('GET', '/api/v1/instalar')['estado'] === 404 && $http('POST', '/api/v1/instalar', $datos)['estado'] === 404,
    'el instalador contesta 404 para siempre, como una ruta que no existe');
$salud = $http('GET', '/api/v1/health', null, ['X-Camca-Health: ' . ($d['health_token'] ?? '')]);
// Lo único que puede decir que está mal es el disco de ESTA máquina (el control
// de «disco por encima del 85 %» es del servidor, no de la instalación).
$problemas = array_filter($salud['json']['datos']['problemas'] ?? [], static fn($p) => !str_starts_with($p, 'disco'));
$ok(($salud['json']['datos']['schema_version'] ?? 0) === max(array_map(static fn($f) => (int) substr($f, 0, 4), array_keys($manifiesto))) && $problemas === [] && ($salud['json']['datos']['migraciones_en_curso'] ?? 1) === 0,
    'la salud del servidor da bien con su token: esquema completo, nada a medias', substr($salud['cuerpo'], 0, 160));
$login = $http('POST', '/api/v1/auth/clave', ['email' => 'direccion@camca.test', 'clave' => 'una clave larga del admin']);
$tok = (string) ($login['json']['datos']['token'] ?? '');
$ok($login['estado'] === 200 && ($login['json']['datos']['usuario']['rol'] ?? '') === 'admin', 'el primer administrador entra');
$ok($http('GET', '/api/v1/usuarios', null, ['Authorization: Bearer ' . $tok])['estado'] === 200, 'y ve el panel de usuarios para dar de alta al resto');
putenv('CAMCA_PRIV=' . $priv);
exec(escapeshellarg($php) . ' ' . escapeshellarg($dist . '/api/cli/migrar.php') . ' 2>&1', $out2, $c2);
$ok($c2 === 0, 'el cron de migraciones, con la misma lógica, no encuentra nada pendiente', implode(' / ', $out2));
$pdo = new PDO('mysql:host=' . $db['host'] . ';dbname=' . $base . ';charset=utf8mb4', $db['usuario'], $db['clave']);
$ok((int) $pdo->query("SELECT COUNT(*) FROM auditoria WHERE entidad = 'instalacion'")->fetchColumn() === 1
    && (int) $pdo->query('SELECT COUNT(*) FROM sitio')->fetchColumn() > 0,
    'la instalación queda en la auditoría, y el dataset real (sitios, rutas, clientes) ya está sembrado');

$root->exec("DROP DATABASE IF EXISTS `$base`");
$borrar($priv);
@unlink($router);
echo PHP_EOL . ($fallas === 0 ? 'TODO VERDE' : $fallas . ' FALLAS') . PHP_EOL;
exit($fallas === 0 ? 0 : 1);
