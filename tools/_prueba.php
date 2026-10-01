<?php
declare(strict_types=1);

/**
 * Arnés común de las pruebas de backend de la Fase 2.
 *
 * Las pruebas de la Fase 1 repiten cada una su preparación: base limpia,
 * config, migraciones, jornada sembrada. Acá está una sola vez, y además lo que
 * esas pruebas no tenían y la revisión de la Fase 1 pidió: levantar el servidor
 * PHP de verdad y probar los endpoints POR HTTP. Un handler que muere con 500
 * no se ve llamando a la librería directo (pasó con POST /registro).
 *
 * No es un framework: son funciones estáticas con nombres en castellano, y un
 * contador de fallas.
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }

final class Prueba
{
    public static int $fallas = 0;
    public static string $raiz = '';
    public static string $api = '';
    public static string $priv = '';
    public static string $base = '';
    public static array $db = [];
    public static ?string $url = null;

    /** @var resource|null */
    private static $servidor = null;
    private static array $tuberias = [];

    // ------------------------------------------------------------------
    // Salida
    // ------------------------------------------------------------------
    public static function ok(bool $cond, string $texto, string $extra = ''): void
    {
        echo ($cond ? '  ok   ' : '  FALLA') . '  ' . $texto . ($extra !== '' ? '   ' . $extra : '') . PHP_EOL;
        if (!$cond) self::$fallas++;
    }

    public static function titulo(string $t): void { echo PHP_EOL . $t . PHP_EOL; }

    public static function fin(): never
    {
        self::apagar();
        echo PHP_EOL . (self::$fallas === 0 ? 'TODO VERDE' : self::$fallas . ' FALLAS') . PHP_EOL;
        exit(self::$fallas === 0 ? 0 : 1);
    }

    // ------------------------------------------------------------------
    // Preparación
    // ------------------------------------------------------------------

    /**
     * Base limpia, carpeta privada propia, migraciones y librerías cargadas.
     *
     * @param array $config claves que se agregan o pisan en config.php (firma,
     *                      ancla, etc.). Se mezclan en profundidad.
     */
    public static function preparar(string $base, array $config = []): void
    {
        self::$raiz = dirname(__DIR__);
        self::$api  = self::$raiz . '/dist/api';
        if (!is_file(self::$api . '/index.php')) {
            fwrite(STDERR, "Falta dist/api. Corré primero:  npm run build\n");
            exit(1);
        }
        $origen = getenv('CAMCA_PRIV');
        if (!$origen || !is_file($origen . '/config.php')) {
            fwrite(STDERR, "Falta CAMCA_PRIV apuntando a una carpeta con config.php.\n");
            exit(1);
        }
        $cfg = require $origen . '/config.php';
        self::$db = $cfg['db'];
        self::$base = $base;

        $pdo = new PDO('mysql:host=' . self::$db['host'] . ';charset=utf8mb4', self::$db['usuario'], self::$db['clave'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec("DROP DATABASE IF EXISTS `$base`");
        $pdo->exec("CREATE DATABASE `$base` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

        self::$priv = str_replace('\\', '/', sys_get_temp_dir()) . '/camca_' . $base . '_' . getmypid();
        foreach (['logs', 'estado', 'evidencias'] as $d) @mkdir(self::$priv . '/' . $d, 0777, true);

        self::escribirConfig($config);
        putenv('CAMCA_PRIV=' . self::$priv);

        exec(self::php() . ' ' . escapeshellarg(self::$api . '/cli/migrar.php') . ' 2>&1', $salida, $codigo);
        if ($codigo !== 0) {
            fwrite(STDERR, "Las migraciones no aplicaron:\n" . implode("\n", $salida) . "\n");
            exit(1);
        }

        require_once self::$api . '/lib/bootstrap.php';
    }

    /**
     * Pone o saca la clave de firma de la carpeta privada, donde Firma la
     * busca por defecto. El servidor de prueba relee todo en cada pedido, así
     * que el cambio vale para lo que se pida por HTTP desde ese momento.
     */
    public static function clave(bool $activa): ?string
    {
        $ruta = self::$priv . '/firma_ed25519.key';
        $guardada = $ruta . '.guardada';
        if ($activa) {
            if (is_file($guardada)) rename($guardada, $ruta);
            if (!is_file($ruta)) {
                if (!function_exists('sodium_crypto_sign_keypair')) return null;
                file_put_contents($ruta, base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())));
            }
            $sk = base64_decode(trim((string) file_get_contents($ruta)));
            return base64_encode(sodium_crypto_sign_publickey_from_secretkey($sk));
        }
        if (is_file($ruta)) rename($ruta, $guardada);
        return null;
    }

    public static function escribirConfig(array $extra = []): void
    {
        $base = [
            'entorno' => 'staging',
            'db' => ['host' => self::$db['host'], 'nombre' => self::$base,
                     'usuario' => self::$db['usuario'], 'clave' => self::$db['clave']],
            'rutas' => ['logs' => self::$priv . '/logs', 'estado' => self::$priv . '/estado',
                        'evidencias' => self::$priv . '/evidencias'],
            'health_token' => 'h',
            'pepper_pin' => 'pepper-de-prueba',
            'wialon' => ['host' => 'https://hst-api.wialon.us', 'token' => 'invalido'],
            // Sin proveedor de teselas: una prueba no le pide mapas a
            // OpenStreetMap. La que prueba el mapa apunta a su propio simulado.
            'mapa' => ['teselas_url' => ''],
        ];
        $cfg = array_replace_recursive($base, $extra);
        file_put_contents(self::$priv . '/config.php', '<?php return ' . var_export($cfg, true) . ";\n");
    }

    /**
     * El PHP para los procesos hijos, con las mismas extensiones que este.
     *
     * El PHP local puede tener sodium desactivado en php.ini y cargarlo por
     * línea de comandos (-d extension=sodium). Un hijo lanzado sin ese flag
     * no tendría firma y la prueba mediría otra cosa que la que se corrió.
     */
    public static function php(): string
    {
        static $cmd = null;
        if ($cmd !== null) return $cmd;
        $cmd = escapeshellarg(PHP_BINARY);
        if (extension_loaded('sodium')) {
            $hijo = trim((string) shell_exec($cmd . ' -r "echo extension_loaded(\'sodium\') ? 1 : 0;"'));
            if ($hijo !== '1') $cmd .= ' -d extension=sodium';
        }
        return $cmd;
    }

    // ------------------------------------------------------------------
    // Datos
    // ------------------------------------------------------------------

    /**
     * Una jornada del dataset real, con todas sus paradas cerradas en el campo
     * como ejecutadas (el circuito queda en 'planificado', como en la vida
     * real hasta que la oficina la toma).
     *
     * @return int[] ids de parada_ejecucion, en orden
     */
    public static function jornada(int $id, string $fecha, int $diaSemana = 1, ?int $choferId = null): array
    {
        // El domingo no hay ruta: si el día pedido no tiene, se usa la del lunes.
        $ruta = Db::una('SELECT id FROM ruta_plantilla WHERE dia_semana = :d', [':d' => $diaSemana])
            ?? Db::una('SELECT id FROM ruta_plantilla ORDER BY dia_semana LIMIT 1');
        if ($choferId === null) {
            Db::q("INSERT INTO usuario (nombre, rol, activo, creado_utc) VALUES ('Juan Pérez', 'chofer', 1, UTC_TIMESTAMP())");
            $choferId = Db::insertarId();
        }
        Db::q("INSERT INTO jornada (id, fecha, ruta_id, chofer_id, estado, abierta_utc, cerrada_utc, creado_utc)
               VALUES (:id, :f, :r, :c, 'cerrada_confirmada', :a, :z, UTC_TIMESTAMP())",
              [':id' => $id, ':f' => $fecha, ':r' => (int) $ruta['id'], ':c' => $choferId,
               ':a' => $fecha . ' 11:00:00', ':z' => $fecha . ' 22:00:00']);

        $plant = Db::todas(
            'SELECT orden, sitio_id, cantidad FROM parada_plantilla WHERE ruta_id = :r ORDER BY orden',
            [':r' => (int) $ruta['id']]
        );
        $t = strtotime($fecha . ' 12:00:00 UTC');
        $ids = [];
        foreach ($plant as $k => $pp) {
            Db::q("INSERT INTO parada_ejecucion
                     (jornada_id, sitio_id, orden, cantidad_plan, cantidad_real, estado, origen,
                      arribo_utc, cierre_utc, conciliacion)
                   VALUES (:j, :s, :o, :cp, :cr, 'ejecutada', 'flota', :a, :c, 'doble')",
                  [':j' => $id, ':s' => (int) $pp['sitio_id'], ':o' => (int) $pp['orden'],
                   ':cp' => (int) $pp['cantidad'], ':cr' => (int) $pp['cantidad'],
                   ':a' => gmdate('Y-m-d H:i:s', $t + $k * 1800),
                   ':c' => gmdate('Y-m-d H:i:s', $t + $k * 1800 + 600)]);
            $ids[] = Db::insertarId();
        }
        return $ids;
    }

    /** Una evidencia completa sobre una parada, con archivo real en disco. */
    public static function evidencia(int $paradaId, string $tipo, string $contenido): array
    {
        $p = Db::una('SELECT jornada_id FROM parada_ejecucion WHERE id = :p', [':p' => $paradaId]);
        $uuid = sprintf('%08x-0000-4000-8000-%012x', random_int(0, 0xffffffff), random_int(0, 0xffffffffffff));
        $rel = 'prueba/' . $uuid . ($tipo === 'firma' ? '.svg' : '.webp');
        @mkdir(self::$priv . '/evidencias/prueba', 0777, true);
        file_put_contents(self::$priv . '/evidencias/' . $rel, $contenido);
        $sha = hash('sha256', $contenido);
        Db::q("INSERT INTO evidencia (uuid, parada_id, jornada_id, tipo, ruta_relativa, sha256, bytes, completa, creado_utc)
               VALUES (:u, :p, :j, :t, :r, :s, :b, 1, UTC_TIMESTAMP())",
              [':u' => $uuid, ':p' => $paradaId, ':j' => (int) $p['jornada_id'], ':t' => $tipo,
               ':r' => $rel, ':s' => $sha, ':b' => strlen($contenido)]);
        return ['id' => Db::insertarId(), 'uuid' => $uuid, 'sha256' => $sha];
    }

    /** Un usuario de oficina y su sesión. Devuelve el token Bearer. */
    public static function supervisor(string $email = 'oficina@camca.test', string $rol = 'supervisor'): array
    {
        $id = Db::col('SELECT id FROM usuario WHERE email = :e', [':e' => $email]);
        if ($id === null || $id === false) {
            Db::q("INSERT INTO usuario (nombre, email, rol, pass_hash, activo, creado_utc)
                   VALUES ('Coordinación', :e, :r, :h, 1, UTC_TIMESTAMP())",
                  [':e' => $email, ':r' => $rol, ':h' => password_hash('clave-de-prueba-12', PASSWORD_BCRYPT)]);
            $id = Db::insertarId();
        }
        $s = Sesion::crear((int) $id, $rol);
        return ['id' => (int) $id, 'token' => $s['token']];
    }

    // ------------------------------------------------------------------
    // Servidor y HTTP
    // ------------------------------------------------------------------

    /**
     * Levanta `php -S` sirviendo dist/ con el mismo enrutamiento que el
     * .htaccess de producción: todo /api/ al front controller.
     */
    public static function servidor(): string
    {
        if (self::$url !== null) return self::$url;

        $dist = str_replace('\\', '/', self::$raiz . '/dist');
        $router = self::$priv . '/router.php';
        file_put_contents($router, <<<PHP
<?php
\$u = parse_url(\$_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (str_starts_with(\$u, '/api/')) {
    \$_SERVER['SCRIPT_NAME'] = '/api/index.php';
    require '$dist/api/index.php';
    return true;
}
\$f = '$dist' . \$u;
if (is_dir(\$f)) \$f = rtrim(\$f, '/') . '/index.html';
if (is_file(\$f)) {
    \$mime = ['html' => 'text/html; charset=utf-8', 'js' => 'text/javascript; charset=utf-8',
             'css' => 'text/css; charset=utf-8', 'json' => 'application/json', 'svg' => 'image/svg+xml',
             'webmanifest' => 'application/manifest+json', 'png' => 'image/png', 'woff2' => 'font/woff2',
             'webp' => 'image/webp'][strtolower(pathinfo(\$f, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
    header('Content-Type: ' . \$mime);
    readfile(\$f);
    return true;
}
http_response_code(404);
echo 'no';
return true;
PHP);

        $puerto = random_int(20000, 40000);
        $env = array_merge(getenv(), ['CAMCA_PRIV' => self::$priv, 'PHP_CLI_SERVER_WORKERS' => '4']);
        self::$servidor = proc_open(
            self::php() . ' -S 127.0.0.1:' . $puerto . ' -t ' . escapeshellarg($dist) . ' ' . escapeshellarg($router),
            [0 => ['pipe', 'r'], 1 => ['file', self::$priv . '/servidor.log', 'a'], 2 => ['file', self::$priv . '/servidor.log', 'a']],
            self::$tuberias, null, $env
        );
        $url = 'http://127.0.0.1:' . $puerto;
        // Si la prueba muere a mitad (un error fatal), el servidor no puede
        // quedar vivo: hereda la salida y deja colgado a quien la esté leyendo.
        register_shutdown_function([self::class, 'apagar']);
        for ($i = 0; $i < 60; $i++) {
            usleep(150000);
            $r = @file_get_contents($url . '/api/v1/health?token=h');
            if ($r !== false) { self::$url = $url; return $url; }
        }
        fwrite(STDERR, "El servidor no levantó.\n" . @file_get_contents(self::$priv . '/servidor.log'));
        exit(1);
    }

    public static function apagar(): void
    {
        if (self::$servidor === null) return;
        $estado = proc_get_status(self::$servidor);
        // En Windows proc_terminate mata el cmd.exe intermedio y deja al PHP
        // vivo: se mata el árbol entero por pid.
        if (PHP_OS_FAMILY === 'Windows') {
            exec('taskkill /F /T /PID ' . (int) $estado['pid'] . ' 2>NUL');
        } else {
            proc_terminate(self::$servidor);
        }
        foreach (self::$tuberias as $t) if (is_resource($t)) fclose($t);
        @proc_close(self::$servidor);
        self::$servidor = null;
        self::$url = null;
    }

    /**
     * Un pedido HTTP de verdad. Devuelve estado, cabeceras, cuerpo crudo y el
     * JSON decodificado si lo es.
     */
    public static function http(string $metodo, string $ruta, ?array $json = null, ?string $token = null, array $extra = []): array
    {
        $url = self::servidor() . $ruta;
        $ch = curl_init($url);
        $cab = array_merge(['Accept: application/json'], $extra);
        if ($token !== null) $cab[] = 'Authorization: Bearer ' . $token;
        if ($json !== null) $cab[] = 'Content-Type: application/json';
        $cabeceras = [];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $metodo,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $cab,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_HEADERFUNCTION => static function ($c, $linea) use (&$cabeceras) {
                $p = explode(':', $linea, 2);
                if (count($p) === 2) $cabeceras[strtolower(trim($p[0]))] = trim($p[1]);
                return strlen($linea);
            },
        ]);
        if ($json !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json));
        $cuerpo = (string) curl_exec($ch);
        $estado = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $dec = json_decode($cuerpo, true);
        return ['estado' => $estado, 'cabeceras' => $cabeceras, 'cuerpo' => $cuerpo,
                'json' => is_array($dec) ? $dec : null];
    }

    /**
     * Sube un adjunto por el carril lento, de una sola vez, como lo hace
     * sync.js: metadatos en la cabecera X-Camca-Adjunto y los bytes crudos.
     */
    public static function adjunto(string $token, array $meta, string $bytes): array
    {
        $meta += ['bytes' => strlen($bytes), 'offset' => 0, 'sha256' => hash('sha256', $bytes)];
        $ch = curl_init(self::servidor() . '/api/v1/sync/adjunto');
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => 'POST',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $token,
                'Content-Type: application/octet-stream',
                'X-Camca-Adjunto: ' . json_encode($meta),
            ],
            CURLOPT_POSTFIELDS     => $bytes,
            CURLOPT_TIMEOUT        => 30,
        ]);
        $cuerpo = (string) curl_exec($ch);
        $estado = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ['estado' => $estado, 'cuerpo' => $cuerpo, 'json' => json_decode($cuerpo, true)];
    }

    /** Un evento del lote de sync, con uuid nuevo y hora de ahora. */
    public static function evento(string $tipo, int $jornadaId, ?int $orden, array $datos, int $ronda = 0, ?string $uuid = null): array
    {
        $ev = [
            'uuid'         => $uuid ?? self::uuid(),
            'tipo'         => $tipo,
            'jornada_id'   => $jornadaId,
            'parada_orden' => $orden,
            'ocurrido_ms'  => (int) (microtime(true) * 1000),
            'datos'        => $datos,
        ];
        if ($ronda !== -1) $ev['ronda'] = $ronda;   // -1: un teléfono viejo, que no la manda
        return $ev;
    }

    public static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    /** Las líneas del log del servidor con un 500. Cero es lo único aceptable. */
    public static function errores500(): int
    {
        // Se cuentan en el log de la PROPIA API, no en el del servidor: en
        // Windows `php -S` sólo anota «Accepted/Closing», sin el código de
        // estado, y este control daba siempre cero. Todo 500 de la API pasa
        // por el manejador de excepciones o por el de errores fatales de
        // bootstrap.php, y los dos dejan un evento en el log.
        $n = 0;
        foreach (glob(self::$priv . '/logs/*.ndjson') ?: [] as $f) {
            $n += preg_match_all('/"evento":"(excepcion|fatal)"/', (string) @file_get_contents($f));
        }
        return $n;
    }
}
