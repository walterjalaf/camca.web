<?php
declare(strict_types=1);
if (!defined('CAMCA_BOOT')) { http_response_code(404); exit; }

/**
 * Instalador de la primera puesta en marcha (cierre, F4.6).
 *
 *   GET  /api/v1/instalar   requisitos del hosting (sólo mientras no está instalado)
 *   POST /api/v1/instalar   token + datos de la base + primer administrador
 *
 * Reemplaza, para la primera vez, los pasos a mano del runbook que necesitan
 * consola (crear_admin.php) o subir archivos con secretos (config.php): en
 * Hostinger compartido no siempre hay SSH, y un config.php armado a mano es
 * donde se cuelan los errores.
 *
 * Por qué es seguro dejarlo desplegado:
 *  - Hace falta un TOKEN de un solo uso: el build sólo lleva su sha256
 *    (instalar.sha256), y el token lo tiene quien hizo el deploy. Sin él,
 *    403 después de una espera.
 *  - La base tiene que estar en el mismo servidor (localhost): nadie puede
 *    apuntar la plataforma a una base propia y quedarse con ella.
 *  - La base tiene que estar vacía de usuarios: no pisa una instalación.
 *  - En cuanto existe camca_priv/config.php, las dos rutas contestan 404 para
 *    siempre, igual que cualquier ruta que no existe.
 */

$destino = rtrim(str_replace('\\', '/', (string) (getenv('CAMCA_PRIV') ?: dirname(__DIR__, 3) . '/camca_priv')), '/');
if (is_file($destino . '/config.php') || is_file($destino . '/INSTALADO')) {
    Http::error(404, 'NO_ENCONTRADO', 'Ruta no encontrada.');
}
$hashEsperado = trim((string) (getenv('CAMCA_INSTALAR_SHA256') ?: @file_get_contents(dirname(__DIR__) . '/instalar.sha256')));
if (!preg_match('/^[0-9a-f]{64}$/', $hashEsperado)) Http::error(404, 'NO_ENCONTRADO', 'Ruta no encontrada.');

$escribible = static function (string $dir): bool {
    $crear = !is_dir($dir);
    if ($crear && !@mkdir($dir, 0750, true)) return false;
    $prueba = $dir . '/.prueba-' . bin2hex(random_bytes(4));
    $ok = @file_put_contents($prueba, 'x') === 1;
    @unlink($prueba);
    if ($crear && !$ok) @rmdir($dir);
    return $ok;
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $ext = [];
    foreach (['pdo_mysql', 'sodium', 'openssl', 'curl', 'mbstring', 'fileinfo'] as $e) $ext[$e] = extension_loaded($e);
    Http::ok([
        'instalado' => false,
        'php' => PHP_VERSION, 'php_ok' => version_compare(PHP_VERSION, '8.1.0', '>='),
        'extensiones' => $ext,
        'destino' => $destino, 'destino_escribible' => $escribible($destino),
        'argon2id' => defined('PASSWORD_ARGON2ID'),
    ]);
}

// ---------------------------------------------------------------- POST
$d = Http::cuerpo();
$token = is_string($d['token'] ?? null) ? trim($d['token']) : '';
if ($token === '' || !hash_equals($hashEsperado, hash('sha256', $token))) {
    sleep(2);   // el token tiene 256 bits: esto es para no regalar intentos
    Http::error(403, 'TOKEN_INVALIDO', 'El token de instalación no es ese.');
}

$v = new Validar($d);
$dbHost = $v->texto('db_host', 1, 60, false) ?? 'localhost';
$dbNombre = (string) $v->texto('db_nombre', 1, 64);
$dbUsuario = (string) $v->texto('db_usuario', 1, 64);
$dbClave = (string) ($v->texto('db_clave', 0, 200, false) ?? '');
$adminNombre = trim((string) $v->texto('admin_nombre', 3, 120));
$adminEmail = mb_strtolower((string) $v->email('admin_email'));
$adminClave = (string) $v->texto('admin_clave', Usuarios::CLAVE_MINIMA, 200);
$url = rtrim((string) ($v->texto('url_publica', 8, 200, false) ?? 'https://camcasoluciones.com.ar'), '/');
$v->fin();
if (!in_array($dbHost, ['localhost', '127.0.0.1'], true)) {
    throw new ErrorValidacion(['db_host' => 'La base tiene que estar en este mismo servidor (localhost).']);
}
foreach (['db_nombre' => $dbNombre, 'db_usuario' => $dbUsuario] as $campo => $valor) {
    if (!preg_match('/^[A-Za-z0-9_]+$/', $valor)) throw new ErrorValidacion([$campo => 'Sólo letras, números y guion bajo.']);
}
$host = (string) parse_url($url, PHP_URL_HOST);
if (!filter_var($url, FILTER_VALIDATE_URL) || (parse_url($url, PHP_URL_SCHEME) !== 'https' && !in_array($host, ['localhost', '127.0.0.1'], true))) {
    throw new ErrorValidacion(['url_publica' => 'La dirección pública tiene que ser https://.']);
}

// La base: que se pueda entrar y que no tenga usuarios (no se pisa nada).
try {
    $pdo = new PDO('mysql:host=' . $dbHost . ';dbname=' . $dbNombre . ';charset=utf8mb4', $dbUsuario, $dbClave,
                   [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 10]);
} catch (PDOException) {
    throw new ErrorValidacion(['db_clave' => 'No se pudo entrar a la base con esos datos. Revisá nombre, usuario y contraseña en hPanel.']);
}
if ($pdo->query("SHOW TABLES LIKE 'usuario'")->fetchColumn() !== false
    && (int) $pdo->query('SELECT COUNT(*) FROM usuario')->fetchColumn() > 0) {
    throw new ErrorConflicto('Esa base ya tiene usuarios: el instalador no pisa una instalación existente.', 'BASE_CON_DATOS');
}
$pdo = null;

// camca_priv, fuera de public_html.
if (!$escribible($destino)) {
    throw new ErrorConflicto('No se puede escribir en ' . $destino . ' (¿open_basedir?). Creá esa carpeta desde el administrador de archivos de hPanel y volvé a intentar.', 'SIN_ESCRITURA');
}
foreach (['logs', 'estado', 'evidencias', 'documentos', 'backups'] as $sub) @mkdir($destino . '/' . $sub, 0750, true);
file_put_contents($destino . '/.htaccess', "Require all denied\n");

$publicaFirma = null;
if (function_exists('sodium_crypto_sign_keypair')) {
    $par = sodium_crypto_sign_keypair();
    file_put_contents($destino . '/firma_ed25519.key', base64_encode(sodium_crypto_sign_secretkey($par)) . "\n");
    @chmod($destino . '/firma_ed25519.key', 0600);
    $publicaFirma = base64_encode(sodium_crypto_sign_publickey($par));
    file_put_contents($destino . '/firma_ed25519.pub', $publicaFirma . "\n");
}
$healthToken = bin2hex(random_bytes(16));
$hostPublico = $host;
$config = [
    'entorno' => 'produccion',
    'db' => ['host' => $dbHost, 'nombre' => $dbNombre, 'usuario' => $dbUsuario, 'clave' => $dbClave],
    'pepper_pin' => bin2hex(random_bytes(32)),
    'health_token' => $healthToken,
    'rutas' => ['evidencias' => $destino . '/evidencias', 'logs' => $destino . '/logs', 'backups' => $destino . '/backups',
                'estado' => $destino . '/estado', 'documentos' => $destino . '/documentos'],
    'sitio' => ['url_publica' => $url],
    'origenes' => array_values(array_unique([$url, 'https://www.' . preg_replace('/^www\./', '', $hostPublico)])),
    'firma' => ['clave_privada' => $destino . '/firma_ed25519.key', 'claves_publicas' => []],
    // Se completan después, a mano, cuando estén (PENDIENTES-HUMANOS): sin
    // ellos la plataforma funciona y lo dice.
    'wialon' => ['host' => 'https://hst-api.wialon.us', 'token' => ''],
    'ancla' => ['destinatarios' => [$adminEmail]],
    'ocr' => ['anthropic_api_key' => ''],
];
$tmp = $destino . '/config.php.' . bin2hex(random_bytes(4)) . '.tmp';
file_put_contents($tmp, "<?php\n// Generado por el instalador el " . gmdate('Y-m-d H:i') . " UTC. Ver docs/tecnica/REFERENCIA.md.\nreturn " . var_export($config, true) . ";\n");
@chmod($tmp, 0600);
rename($tmp, $destino . '/config.php');

// Con la configuración escrita, el resto va por el camino normal.
$lineas = [];
try {
    $aplicadas = Migrador::aplicar(static function (string $m) use (&$lineas): void { $lineas[] = $m; });
    $algoritmo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
    Db::q("INSERT INTO usuario (rol, nombre, email, pass_hash, activo, creado_utc) VALUES ('admin', :n, :e, :h, 1, UTC_TIMESTAMP())",
          [':n' => $adminNombre, ':e' => $adminEmail, ':h' => password_hash($adminClave, $algoritmo)]);
    $adminId = Db::insertarId();
    Hash::auditar('instalacion', $adminId, 'instalada', ['admin' => $adminEmail, 'migraciones' => count($aplicadas), 'firma' => $publicaFirma !== null]);
} catch (Throwable $e) {
    // Si no terminó, no queda a medias: se borra la configuración para poder
    // volver a intentar (las migraciones ya aplicadas no se repiten).
    @unlink($destino . '/config.php');
    Log::error('instalacion_fallida', ['motivo' => mb_substr($e->getMessage(), 0, 300)]);
    throw new ErrorConflicto('La instalación no terminó: ' . mb_substr($e->getMessage(), 0, 300), 'INSTALACION_FALLIDA');
}
file_put_contents($destino . '/INSTALADO', json_encode(['fecha_utc' => gmdate('c'), 'admin' => $adminEmail]) . "\n");

$cli = str_replace('\\', '/', dirname(__DIR__)) . '/cli';
Http::creado([
    'instalado' => true,
    'destino' => $destino,
    'admin' => $adminEmail,
    'migraciones' => count($aplicadas),
    'health_token' => $healthToken,
    'firma_publica' => $publicaFirma,
    'crons' => [
        '*/5 * * * *  /usr/bin/php ' . $cli . '/migrar.php',
        '30 3 * * *   /usr/bin/php ' . $cli . '/planificar_dia.php',
        '*/2 * * * *  /usr/bin/php ' . $cli . '/gps_poll.php',
        '*/15 * * * * /usr/bin/php ' . $cli . '/reintentar_mail.php',
        '20 5 * * *   /usr/bin/php ' . $cli . '/anclar.php',
        '30 5 * * *   /usr/bin/php ' . $cli . '/backup.php',
        '0 6 * * *    /usr/bin/php ' . $cli . '/verificar_cadena.php',
    ],
]);
