<?php
declare(strict_types=1);

/**
 * Siembra datos de prueba en una instalación de PREPROD, o del ensayo local.
 *
 * Deja un mes de historia que toca todos los módulos, para poder recorrer el
 * programa entero sin esperar a que el uso real lo llene: jornadas cerradas con
 * paradas hechas y no hechas, fotos, firmas y conformidades, el circuito de la
 * oficina hasta el remito, clientes con datos fiscales, tarifas, personal,
 * vehículos, baños, cuadrillas y asignaciones, documentos del SGA, descargas,
 * no conformidades, remitos en papel y un rastro de GPS simulado. Con firma
 * disponible suma la certificación y la facturación.
 *
 * ES ADITIVO: no crea ni borra la base, no toca config.php y no pisa nada que
 * ya esté trabajado. Corre sobre una instalación hecha con el instalador
 * (docs/deploy/PREPROD.md), y lo que hace la oficina lo hace llamando a las
 * mismas librerías que la API: lo sembrado pasa por las mismas reglas que lo
 * real. Lo único que entra por SQL directo es lo que en la vida real llega
 * desde el teléfono del chofer.
 *
 * NO CORRE EN PRODUCCIÓN. Se niega si la base o la dirección pública no son las
 * de un entorno de prueba, y siempre si el dominio es el de producción.
 *
 * Uso:
 *   php tools/sembrar_preprod.php --preprod --simular       no escribe: dice si se puede y qué haría
 *   php tools/sembrar_preprod.php --preprod                  siembra (si no hay con qué firmar: hasta el remito)
 *   php tools/sembrar_preprod.php --preprod --con-firma      siembra con certificación y facturación
 *   php tools/sembrar_preprod.php --preprod --sin-firma      hasta el remito, aunque se pudiera firmar
 *   php tools/sembrar_preprod.php --preprod --reanudar       retoma una corrida que se cortó
 *   php tools/sembrar_preprod.php --preprod --informe        sólo cuenta lo que hay
 *   php tools/sembrar_preprod.php --preprod --enlazar-flota  da de alta y enlaza los vehículos de las unidades
 *                                                            que trajo Wialon (sirve también después de sembrar)
 *
 * Sin la firma Ed25519 (extensión sodium y la clave en camca_priv) los remitos
 * no se certifican, y la plataforma sólo factura lo certificado: esas dos
 * pantallas quedan vacías. Cuando hay con qué firmar hay que elegir: --con-firma
 * o --sin-firma.
 *
 * Opciones:
 *   --api=RUTA          carpeta api/ de la instalación (o CAMCA_API). Por defecto dist/api (local)
 *                       o ../public_html/api (en el servidor, con el script en camca_tools/).
 *   --clave=TEXTO       contraseña de los usuarios de oficina y del portal que se crean. Por defecto
 *                       se genera una al azar: el preprod es público y la de la suite está en el repo.
 *   --mantenimiento     pone api/MANTENIMIENTO mientras corre (la API contesta 503 y los crons esperan).
 *   --gps-jornadas=N    cuántas de las últimas jornadas llevan rastro de GPS simulado (22: todas menos
 *                       las dos más viejas, que muestran cómo queda un día sin la flota).
 *   --max-cerradas=N    se niega si la instalación ya tiene más de N jornadas trabajadas (2).
 *
 * El camca_priv sale de CAMCA_PRIV o, si no, lo encuentra la API como siempre.
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }

// ===========================================================================
// Argumentos
// ===========================================================================
$opc = ['preprod' => false, 'simular' => false, 'reanudar' => false, 'informe' => false, 'con-firma' => false, 'sin-firma' => false,
        'enlazar-flota' => false, 'mantenimiento' => false, 'api' => null, 'clave' => null, 'gps-jornadas' => '22', 'max-cerradas' => '2'];
foreach (array_slice($argv, 1) as $arg) {
    if (!preg_match('/^--([a-z][a-z-]*)(?:=(.*))?$/s', $arg, $m) || !array_key_exists($m[1], $opc)) {
        fwrite(STDERR, "No conozco la opción $arg. Las opciones están en la cabecera de " . basename(__FILE__) . '.' . PHP_EOL);
        exit(1);
    }
    $opc[$m[1]] = $m[2] ?? true;
}
if ($opc['preprod'] !== true) {
    fwrite(STDERR, 'Esto escribe datos de prueba en una instalación. Para confirmar que es la de preprod: --preprod' . PHP_EOL);
    exit(1);
}

// ===========================================================================
// La API de la instalación: se usan SUS librerías, no una copia.
// ===========================================================================
$pedida = is_string($opc['api']) ? $opc['api'] : (getenv('CAMCA_API') ?: null);
$candidatas = $pedida !== null ? [$pedida] : [dirname(__DIR__) . '/dist/api', dirname(__DIR__) . '/public_html/api'];
$api = null;
foreach ($candidatas as $c) {
    if (is_file($c . '/lib/bootstrap.php')) { $api = rtrim(str_replace('\\', '/', (string) realpath($c)), '/'); break; }
}
if ($api === null) {
    fwrite(STDERR, 'No encuentro la API (lib/bootstrap.php) en: ' . implode(', ', $candidatas) . '. Indicala con --api=RUTA.' . PHP_EOL);
    exit(1);
}
require_once $api . '/lib/bootstrap.php';

// En la consola el bootstrap no instala manejador de errores (los crons no lo
// necesitan). Acá sí: un aviso de PHP a mitad de la siembra es un dato mal
// escrito, y tiene que cortar la fase y deshacerla, no pasar de largo.
ini_set('display_errors', 'stderr');
set_error_handler(static function (int $nivel, string $msg, string $archivo, int $linea): bool {
    if (!(error_reporting() & $nivel)) return false;
    throw new ErrorException($msg, 0, $nivel, $archivo, $linea);
});
// Ocr::clave() también mira el entorno. Los remitos en papel se siembran sin
// llamar a nadie: una clave suelta en la consola haría pedidos pagos.
putenv('ANTHROPIC_API_KEY');

// ===========================================================================
// Utilidades
// ===========================================================================
final class Siembra
{
    /** Qué se considera un entorno de prueba, en el nombre de la base o en la dirección pública. */
    public const PATRON_PRUEBA = '/preprod|prueba|local|staging|127\.0\.0\.1/i';
    public const PRODUCCION = ['camcasoluciones.com.ar', 'www.camcasoluciones.com.ar'];

    public static array $opc = [];
    public static string $api = '';
    /** El administrador que creó el instalador: aprueba lo que exige segregación. */
    public static int $admin = 0;
    public static bool $conFirma = false;
    /** @var resource|null */
    public static $lock = null;
    private static ?string $centinela = null;

    public static function decir(string $msg = ''): void { fwrite(STDOUT, $msg . PHP_EOL); }

    /** str_pad cuenta bytes: con una tilde la columna se corre. */
    public static function columna(string $texto, int $ancho): string
    {
        return $texto . str_repeat(' ', max(0, $ancho - mb_strlen($texto)));
    }

    public static function fallar(string $msg, int $codigo = 1): never
    {
        fwrite(STDERR, 'ERROR: ' . $msg . PHP_EOL);
        exit($codigo);
    }

    /** La fecha de hoy en Argentina (UTC-3, sin horario de verano), corrida $dias. */
    public static function hoy(int $dias = 0): string
    {
        return gmdate('Y-m-d', time() - 3 * 3600 + $dias * 86400);
    }

    /** 1 = lunes … 7 = domingo. Al mediodía, para que ningún corrimiento cambie el día. */
    public static function diaSemana(string $fecha): int
    {
        return (int) gmdate('N', (int) strtotime($fecha . ' 12:00:00 UTC'));
    }

    /** Fecha de Argentina + minutos desde la medianoche de allá → DATETIME en UTC. */
    public static function utc(string $fecha, int $minutos, int $segundos = 0): string
    {
        return gmdate('Y-m-d H:i:s', (int) strtotime($fecha . ' 00:00:00 UTC') + 3 * 3600 + $minutos * 60 + $segundos);
    }

    /** Quién firma lo que sigue en la auditoría: Hash::auditar() lo toma de Policy. */
    public static function como(int $usuarioId, string $rol): void
    {
        Policy::$usuario = ['id' => $usuarioId, 'rol' => $rol];
    }

    public static function hecha(string $marca): bool
    {
        return Db::col("SELECT id FROM auditoria WHERE entidad = 'siembra' AND accion = :a LIMIT 1", [':a' => $marca]) !== null;
    }

    /**
     * Una fase: todo o nada, y una sola vez.
     *
     * El dato y la marca de «hecha» se confirman en la misma transacción. Si la
     * corrida se corta, la fase a medias se deshace sola y --reanudar la repite
     * entera; las que terminaron no se repiten. Las transacciones de las
     * librerías se suman a ésta (Db::tx no anida), así que un número de remito
     * tomado adentro de una fase que falla vuelve atrás con ella.
     */
    public static function fase(string $marca, string $titulo, callable $fn): void
    {
        if (self::hecha($marca)) { self::decir("  ·  $titulo: ya estaba"); return; }
        $t0 = microtime(true);
        $resumen = Db::txReintentable(static function () use ($marca, $fn): array {
            $r = (array) $fn();
            Hash::auditar('siembra', null, $marca, $r);
            return $r;
        });
        $partes = [];
        foreach ($resumen as $k => $v) if (is_scalar($v)) $partes[] = "$k $v";
        self::decir(sprintf('  ok %s%s   (%.1f s)', $titulo, $partes ? ': ' . implode(', ', $partes) : '', microtime(true) - $t0));
    }

    public static function tomarLock(): void
    {
        $dir = (string) Config::get('rutas.estado', Config::priv() . '/estado');
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
        $fh = @fopen($dir . '/sembrar_preprod.lock', 'c');
        if ($fh === false || !flock($fh, LOCK_EX | LOCK_NB)) self::fallar('Ya hay una siembra corriendo sobre esta instalación.');
        self::$lock = $fh;
    }

    /** Sólo se pone si no estaba, y sólo se saca el que se puso: una pausa ajena se respeta. */
    public static function mantenimiento(bool $poner): void
    {
        $archivo = self::$api . '/MANTENIMIENTO';
        if ($poner) {
            if (is_file($archivo)) return;
            file_put_contents($archivo, 'Siembra de datos de prueba en curso desde ' . gmdate('Y-m-d H:i') . " UTC.\n");
            self::$centinela = $archivo;
            register_shutdown_function(static fn() => Siembra::mantenimiento(false));
        } elseif (self::$centinela !== null) {
            @unlink(self::$centinela);
            self::$centinela = null;
        }
    }
}
Siembra::$opc = $opc;
Siembra::$api = $api;

// ===========================================================================
// Prevuelo: sólo lee. Si algo no cierra, no se escribe nada.
// ===========================================================================
function prevuelo(): array
{
    $avisos = [];

    if (PHP_VERSION_ID < 80100) Siembra::fallar('Hace falta PHP 8.1 o más (hay ' . PHP_VERSION . ').');
    foreach (['pdo_mysql', 'mbstring'] as $ext) if (!extension_loaded($ext)) Siembra::fallar("Falta la extensión $ext en este PHP.");

    // 1. Que sea un entorno de prueba. Primero lo que lo descarta de plano.
    $base = (string) Config::get('db.nombre');
    $url = (string) Config::get('sitio.url_publica', '');
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));
    if (in_array($host, Siembra::PRODUCCION, true)) {
        Siembra::fallar("Esta instalación es la de PRODUCCIÓN ($host). Acá no se siembran datos de prueba.");
    }
    if (!preg_match(Siembra::PATRON_PRUEBA, $base) && !preg_match(Siembra::PATRON_PRUEBA, $url)) {
        Siembra::fallar("Ni la base ({$base}) ni la dirección pública ({$url}) son de un entorno de prueba. No se siembra.");
    }

    // 2. Que la consola y la web lean la MISMA configuración. Config::priv() en
    //    la consola puede salir de CAMCA_PRIV; la web sube desde api/lib. Si en
    //    ese camino hay otro camca_priv con config.php, se sembraría una base y
    //    el sitio mostraría otra.
    $priv = rtrim(str_replace('\\', '/', (string) realpath(Config::priv())), '/');
    foreach (Config::candidatos() as $c) {
        $r = realpath($c);
        if ($r === false || !is_file($r . '/config.php')) continue;
        $r = rtrim(str_replace('\\', '/', $r), '/');
        if (strcasecmp($r, $priv) !== 0) Siembra::fallar("Hay otra configuración en $r, y la que se está usando es $priv. La web y este script trabajarían sobre instalaciones distintas.");
    }

    // 3. Que esté instalada entera.
    $migraciones = (int) Db::col('SELECT COUNT(*) FROM migracion WHERE terminada_utc IS NOT NULL');
    $rotas = (int) Db::col('SELECT COUNT(*) FROM migracion WHERE terminada_utc IS NULL');
    $esperadas = count(glob(Siembra::$api . '/migraciones/*.sql') ?: []);
    if ($rotas > 0 || $migraciones < $esperadas || $esperadas === 0) {
        Siembra::fallar("La instalación no está completa: $migraciones migraciones aplicadas de $esperadas, $rotas a medias.");
    }
    $admin = Db::col("SELECT id FROM usuario WHERE rol = 'admin' AND activo = 1 ORDER BY id LIMIT 1");
    if ($admin === null) Siembra::fallar('No hay un administrador activo: falta instalar (o se dio de baja al único).');
    Siembra::$admin = (int) $admin;

    return ['base' => $base, 'url' => $url, 'priv' => $priv, 'avisos' => $avisos];
}

// ===========================================================================
// Lo que se siembra, por sus claves naturales. Cada fase vuelve a buscar lo que
// necesita con estas claves en vez de pasarse ids: así una corrida reanudada
// no depende de lo que la anterior tenía en memoria.
// ===========================================================================
final class Cat
{
    public const OFICINA = ['nombre' => 'Laura Méndez', 'email' => 'oficina@camca.test', 'dni' => '28777007', 'legajo' => 'SU-01'];

    public const CHOFERES = [
        ['nombre' => 'Juan Pérez',  'legajo' => 'CH-01', 'dni' => '30111001'],
        ['nombre' => 'Marcos Díaz', 'legajo' => 'CH-02', 'dni' => '31222002'],
        ['nombre' => 'Sergio Ruiz', 'legajo' => 'CH-03', 'dni' => '29333003'],
    ];

    public const OTRAS_PERSONAS = [
        ['nombre' => 'Pablo Gómez',  'legajo' => 'AY-01', 'dni' => '33444004', 'rol' => 'ayudante'],
        ['nombre' => 'Nicolás Vera', 'legajo' => 'AY-02', 'dni' => '35555005', 'rol' => 'ayudante'],
        ['nombre' => 'Diego Luna',   'legajo' => 'AY-03', 'dni' => '36666006', 'rol' => 'ayudante'],
        ['nombre' => 'Hugo Sosa',    'legajo' => 'ME-01', 'dni' => '27888008', 'rol' => 'mecanico'],
    ];

    /** La del seed (AH102HY) queda para la unidad real de Wialon; estas dos llevan el GPS simulado. */
    public const VEHICULO_SEED = 'AH102HY';
    public const VEHICULOS = [
        'AE458KL' => 'Camión atmosférico Iveco Tector 170E',
        'AF731MN' => 'Camión atmosférico Mercedes-Benz Atego 1726',
    ];
    /** Los wialon_id de las unidades simuladas: lejos de cualquier id real, para no chocar con el sondeo. */
    public const WIALON_SIMULADO = 9900000001;

    /** Cuadrilla => [dni del chofer, dni del ayudante]. */
    public const CUADRILLAS = [
        'Norte' => ['30111001', '33444004'],
        'Sur'   => ['31222002', '35555005'],
        'Este'  => ['29333003', '36666006'],
    ];

    public const BANOS = 30;
    public const DOCUMENTOS = ['PR-AMB-001', 'POL-001', 'IT-004'];
    public const PLANTAS = ['Planta depuradora OSSE Rawson', 'Planta de tratamiento Pocito'];
    public const PORTAL = 'portal.%@camca.test';

    /** El usuario del chofer de una cuadrilla. */
    public static function choferDe(string $cuadrilla): int
    {
        $dni = self::CUADRILLAS[$cuadrilla][0];
        foreach (self::CHOFERES as $c) if ($c['dni'] === $dni) return self::usuarioPorLegajo($c['legajo']);
        throw new RuntimeException("La cuadrilla $cuadrilla no tiene chofer en el catálogo.");
    }

    public static function usuarioPorEmail(string $email): int
    {
        $id = Db::col('SELECT id FROM usuario WHERE email = :e', [':e' => $email]);
        if ($id === null) throw new RuntimeException("Falta el usuario $email: la fase de usuarios no corrió.");
        return (int) $id;
    }

    public static function usuarioPorLegajo(string $legajo): int
    {
        $id = Db::col('SELECT id FROM usuario WHERE legajo = :l', [':l' => $legajo]);
        if ($id === null) throw new RuntimeException("Falta el usuario de legajo $legajo: la fase de usuarios no corrió.");
        return (int) $id;
    }

    public static function oficina(): int { return self::usuarioPorEmail(self::OFICINA['email']); }

    /** @return list<int> los usuarios de los tres choferes */
    public static function choferes(): array
    {
        return array_map(static fn(array $c): int => self::usuarioPorLegajo($c['legajo']), self::CHOFERES);
    }

    public static function persona(string $dni): int
    {
        $id = Db::col('SELECT id FROM persona WHERE dni = :d', [':d' => $dni]);
        if ($id === null) throw new RuntimeException("Falta la persona de DNI $dni: la fase de recursos no corrió.");
        return (int) $id;
    }

    public static function vehiculo(string $patente): int
    {
        $id = Db::col('SELECT id FROM vehiculo WHERE patente = :p', [':p' => $patente]);
        if ($id === null) throw new RuntimeException("Falta el vehículo $patente.");
        return (int) $id;
    }

    public static function cuadrilla(string $nombre): int
    {
        $id = Db::col('SELECT id FROM cuadrilla WHERE nombre = :n', [':n' => $nombre]);
        if ($id === null) throw new RuntimeException("Falta la cuadrilla $nombre: la fase de recursos no corrió.");
        return (int) $id;
    }

    public static function bano(int $n): int
    {
        $id = Db::col("SELECT id FROM activo WHERE tipo = 'bano' AND identificador = :i", [':i' => sprintf('B-%03d', $n)]);
        if ($id === null) throw new RuntimeException(sprintf('Falta el baño B-%03d: la fase de recursos no corrió.', $n));
        return (int) $id;
    }

    public static function base(): int
    {
        return (int) Db::col('SELECT id FROM base_operativa ORDER BY id LIMIT 1');
    }
}

// ===========================================================================
// Archivos de muestra. Tienen que abrirse: un PDF vacío o una foto rota se ven
// como un error de la plataforma, no como un dato de prueba.
// ===========================================================================

/** Un PDF de una página con texto, armado a mano (sin librerías). */
function pdfSimple(string $titulo, array $lineas): string
{
    $esc = static fn(string $s): string => str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'],
        (string) mb_convert_encoding($s, 'Windows-1252', 'UTF-8'));
    $y = 780;
    $c = "BT /F1 16 Tf 60 $y Td (" . $esc($titulo) . ") Tj ET\n";
    foreach ($lineas as $l) {
        $y -= 22;
        $c .= "BT /F1 11 Tf 60 $y Td (" . $esc((string) $l) . ") Tj ET\n";
    }
    $objetos = [
        '<< /Type /Catalog /Pages 2 0 R >>',
        '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
        '<< /Length ' . strlen($c) . " >>\nstream\n" . $c . 'endstream',
        '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
    ];
    $pdf = "%PDF-1.4\n";
    $pos = [];
    foreach ($objetos as $i => $o) {
        $pos[] = strlen($pdf);
        $pdf .= ($i + 1) . " 0 obj\n" . $o . "\nendobj\n";
    }
    $xref = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objetos) + 1) . "\n0000000000 65535 f \n";
    foreach ($pos as $p) $pdf .= sprintf("%010d 00000 n \n", $p);
    return $pdf . "trailer\n<< /Size " . (count($objetos) + 1) . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
}

/** Las fuentes fijas de GD no tienen acentos. */
function sinAcentos(string $s): string
{
    return strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n', 'Á' => 'A', 'É' => 'E', 'Í' => 'I',
                      'Ó' => 'O', 'Ú' => 'U', 'Ñ' => 'N', 'ü' => 'u', '«' => '"', '»' => '"', '·' => '-', '°' => 'o']);
}

/**
 * Una imagen con texto: la «foto» de una parada, de un remito en papel o de una
 * acción cumplida. Distinta en cada llamada (el texto cambia), porque varias
 * librerías rechazan dos archivos con el mismo sha256.
 *
 * @param 'webp'|'jpeg' $formato
 */
function imagenDePrueba(string $formato, string $titulo, array $lineas, int $tono = 0): string
{
    $conGd = function_exists('imagecreatetruecolor') && function_exists($formato === 'webp' ? 'imagewebp' : 'imagejpeg');
    if (!$conGd) {
        // Sin GD: lo mínimo que pasa las validaciones de cada librería (miran la
        // firma del archivo). No se ve, pero no rompe.
        $relleno = $titulo . '|' . implode('|', $lineas);
        return $formato === 'webp'
            ? (string) base64_decode('UklGRhoAAABXRUJQVlA4TA0AAAAvAAAAEAcQERGIiP4HAA==')
            : "\xFF\xD8\xFF\xE0" . $relleno . str_repeat("\0", 64) . "\xFF\xD9";
    }
    $im = imagecreatetruecolor(640, 440);
    $fondo = imagecolorallocate($im, 236 - $tono % 30, 232 - $tono % 20, 222);
    $banda = imagecolorallocate($im, 14, 59, 42);
    $tinta = imagecolorallocate($im, 30, 30, 30);
    $claro = imagecolorallocate($im, 255, 255, 255);
    imagefilledrectangle($im, 0, 0, 639, 439, $fondo);
    imagefilledrectangle($im, 0, 0, 639, 53, $banda);
    imagestring($im, 5, 20, 18, sinAcentos($titulo), $claro);
    $y = 80;
    foreach ($lineas as $l) {
        imagestring($im, 4, 24, $y, sinAcentos((string) $l), $tinta);
        $y += 26;
    }
    imagestring($im, 2, 24, 410, 'DATO DE PRUEBA - CAMCA preprod', $tinta);
    ob_start();
    if ($formato === 'webp') imagewebp($im, null, 70); else imagejpeg($im, null, 78);
    $bytes = (string) ob_get_clean();
    imagedestroy($im);
    return $bytes;
}

/** UUID v4 en minúsculas: el mismo formato que mandan los teléfonos y exige Validar. */
function uuid4(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

/** Distancia en metros entre dos puntos (haversine), como la mide el Conciliador. */
function metros(float $lat1, float $lon1, float $lat2, float $lon2): float
{
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;
    return 2 * 6371000.0 * asin(min(1.0, sqrt($a)));
}

/**
 * Una firma como las que dibuja el teléfono. Remito::trazosFirma() sólo acepta
 * viewBox con comillas dobles y trazos con M y L (dos números) y Q (cuatro):
 * con cualquier otra cosa el remito sale sin la firma del cliente.
 */
function firmaSvg(): string
{
    $x = mt_rand(14, 30);
    $y = mt_rand(70, 105);
    $d = "M$x,$y";
    $curvas = mt_rand(3, 5);
    for ($k = 0; $k < $curvas; $k++) {
        $cx = $x + mt_rand(12, 30);
        $cy = mt_rand(15, 125);
        $x = min(290, $x + mt_rand(38, 55));
        $y = mt_rand(45, 110);
        $d .= "Q$cx,$cy $x,$y";
    }
    $d .= 'L' . min(310, $x + mt_rand(12, 20)) . ',' . mt_rand(35, 70);
    return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 320 140"><path d="' . $d . '"/></svg>';
}

/**
 * Guarda una evidencia igual que handlers/sync_adjunto.php: el archivo bajo
 * rutas.evidencias/AAAA/MM/<uuid>.<ext> y la fila completa, con el sha256 real
 * (el remito congela ese hash y lo vuelve a comprobar al dibujar la firma).
 */
function guardarEvidencia(int $paradaId, int $jornadaId, string $tipo, string $bytes, string $fecha, string $creadoUtc): string
{
    $raiz = rtrim(str_replace('\\', '/', (string) Config::get('rutas.evidencias', Config::priv() . '/evidencias')), '/');
    $uuid = uuid4();
    $rel = substr($fecha, 0, 4) . '/' . substr($fecha, 5, 2) . '/' . $uuid . ($tipo === 'firma' ? '.svg' : '.webp');
    $destino = $raiz . '/' . $rel;
    if (!is_dir(dirname($destino)) && !@mkdir(dirname($destino), 0700, true) && !is_dir(dirname($destino))) {
        throw new RuntimeException('No se pudo crear ' . dirname($destino) . '.');
    }
    if (file_put_contents($destino . '.tmp', $bytes) === false || !rename($destino . '.tmp', $destino)) {
        throw new RuntimeException("No se pudo escribir $destino.");
    }
    Db::q(
        'INSERT INTO evidencia (uuid, parada_id, jornada_id, tipo, ruta_relativa, sha256, bytes, bytes_esperados, mime, offset_bytes, completa, creado_utc)
         VALUES (:u, :p, :j, :t, :r, :s, :b, :be, :m, :ob, 1, :c)',
        [':u' => $uuid, ':p' => $paradaId, ':j' => $jornadaId, ':t' => $tipo, ':r' => $rel, ':s' => hash('sha256', $bytes),
         ':b' => strlen($bytes), ':be' => strlen($bytes), ':m' => $tipo === 'firma' ? 'image/svg+xml' : 'image/webp',
         ':ob' => strlen($bytes), ':c' => $creadoUtc]
    );
    return $uuid;
}

/**
 * El siguiente CUIT que pasa el dígito verificador, a partir de $numero (que
 * queda avanzado para la próxima llamada: no todos los números tienen CUIT
 * válido, y dos clientes no pueden compartir uno). El prefijo 55 y números
 * bajos: a la vista, de prueba.
 */
function cuitDePrueba(int &$numero): string
{
    for (;; $numero++) {
        $base = '55' . str_pad((string) $numero, 8, '0', STR_PAD_LEFT);
        $suma = 0;
        foreach ([5, 4, 3, 2, 7, 6, 5, 4, 3, 2] as $i => $peso) $suma += (int) $base[$i] * $peso;
        $dv = 11 - $suma % 11;
        if ($dv === 10) continue;           // con ese resto el número no existe: se prueba el siguiente
        $numero++;
        return '55-' . substr($base, 2) . '-' . ($dv === 11 ? 0 : $dv);
    }
}

/** El código para activar un teléfono, con el algoritmo de handlers/dispositivo.php. */
function codigoEnrolamiento(): string
{
    $alfabeto = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';   // Crockford: sin I, L, O, U
    $cuerpo = '';
    for ($i = 0; $i < 7; $i++) $cuerpo .= $alfabeto[random_int(0, 31)];
    $suma = 0;
    foreach (str_split($cuerpo) as $i => $c) $suma += (int) strpos($alfabeto, $c) * ($i + 1);
    return substr($cuerpo, 0, 4) . '-' . substr($cuerpo, 4) . $alfabeto[$suma % 32];
}

// ===========================================================================
// F01 · Usuarios
// ===========================================================================
function f01Usuarios(): array
{
    // En la API, dar de alta usuarios es de administración.
    $admin = Siembra::$admin;
    Siembra::como($admin, 'admin');
    // La contraseña que genera alta() se descarta: la que queda se fija al
    // final, cuando la siembra terminó, y se muestra una sola vez.
    Usuarios::alta(['rol' => 'supervisor', 'nombre' => Cat::OFICINA['nombre'], 'email' => Cat::OFICINA['email'],
                    'legajo' => Cat::OFICINA['legajo']], $admin);
    foreach (Cat::CHOFERES as $c) {
        Usuarios::alta(['rol' => 'chofer', 'nombre' => $c['nombre'], 'legajo' => $c['legajo']], $admin);
    }
    return ['coordinación' => 1, 'choferes' => count(Cat::CHOFERES)];
}

// ===========================================================================
// El día de campo: lo que en la vida real llega desde el teléfono del chofer
// ===========================================================================

/**
 * La jornada de una fecha, creada como la crea cli/planificar_dia.php si no
 * existía. Si el cron ya la había creado se adopta, pero sólo intacta: una
 * jornada con trabajo cargado no se pisa.
 */
function jornadaPlanificada(string $fecha, bool $exigirIntacta, ?string $creadoUtc = null): ?int
{
    $ruta = Db::col('SELECT id FROM ruta_plantilla WHERE dia_semana = :d AND activa = 1', [':d' => Siembra::diaSemana($fecha)]);
    if ($ruta === null) return null;            // domingo, o una ruta desactivada
    $rutaId = (int) $ruta;

    $j = Db::una('SELECT id, estado, chofer_id FROM jornada WHERE fecha = :f AND ruta_id = :r', [':f' => $fecha, ':r' => $rutaId]);
    if ($j === null) {
        Db::q("INSERT INTO jornada (fecha, ruta_id, estado, creado_utc) VALUES (:f, :r, 'planificada', :c)",
              [':f' => $fecha, ':r' => $rutaId, ':c' => $creadoUtc ?? gmdate('Y-m-d H:i:s')]);
        $id = Db::insertarId();
    } else {
        $id = (int) $j['id'];
        if ($exigirIntacta) {
            $tocadas = (int) Db::col("SELECT COUNT(*) FROM parada_ejecucion WHERE jornada_id = :j AND (estado <> 'planificada' OR flujo <> 'planificado')", [':j' => $id]);
            if ($j['estado'] !== 'planificada' || $j['chofer_id'] !== null || $tocadas > 0) {
                throw new RuntimeException("La jornada del $fecha ya tiene trabajo cargado: no se pisa.");
            }
        }
    }

    $plantilla = Db::todas(
        'SELECT pp.orden, pp.sitio_id, pp.cantidad, s.cluster_id
           FROM parada_plantilla pp JOIN sitio s ON s.id = pp.sitio_id
          WHERE pp.ruta_id = :r AND pp.activa = 1 ORDER BY pp.orden',
        [':r' => $rutaId]
    );
    foreach ($plantilla as $pp) {
        if (Db::col('SELECT id FROM parada_ejecucion WHERE jornada_id = :j AND orden = :o', [':j' => $id, ':o' => (int) $pp['orden']]) !== null) continue;
        Db::q("INSERT INTO parada_ejecucion (jornada_id, sitio_id, orden, cantidad_plan, estado, cluster_id) VALUES (:j, :s, :o, :c, 'planificada', :cl)",
              [':j' => $id, ':s' => (int) $pp['sitio_id'], ':o' => (int) $pp['orden'], ':c' => (int) $pp['cantidad'],
               ':cl' => $pp['cluster_id'] !== null ? (int) $pp['cluster_id'] : null]);
    }
    return $id;
}

/** Lo que el evento de cierre del teléfono le escribe a una parada. El WHERE no deja pisar una ya trabajada. */
function cerrarParada(int $id, array $v): void
{
    $st = Db::q(
        "UPDATE parada_ejecucion
            SET estado = :e, cantidad_real = :cr, motivo = :m, arribo_utc = :a, cierre_utc = :c, origen = :o,
                precision_m = :pr, edad_fix_seg = :ed, bloqueada = :b, actualizado_utc = :act
          WHERE id = :id AND estado = 'planificada' AND flujo = 'planificado'",
        [':e' => $v['e'], ':cr' => $v['cr'], ':m' => $v['m'], ':a' => $v['a'], ':c' => $v['c'], ':o' => $v['o'],
         ':pr' => $v['pr'], ':ed' => $v['ed'], ':b' => $v['b'], ':act' => $v['c'], ':id' => $id]
    );
    if ($st->rowCount() !== 1) throw new RuntimeException("La parada $id ya estaba trabajada: no se pisa.");
}

/** La unidad de GPS simulada de un vehículo sembrado. La real de Wialon nunca usa estos ids. */
function unidadSimulada(string $patente): int
{
    $wialonId = Cat::WIALON_SIMULADO + (int) array_search($patente, array_keys(Cat::VEHICULOS), true);
    $id = Db::col('SELECT id FROM gps_unidad WHERE wialon_id = :w', [':w' => $wialonId]);
    if ($id !== null) return (int) $id;
    Db::q("INSERT INTO gps_unidad (wialon_id, nombre, vehiculo_id, reporta_odo, activa, creado_utc) VALUES (:w, :n, :v, 1, 1, UTC_TIMESTAMP())",
          [':w' => $wialonId, ':n' => 'SIMULADA ' . $patente, ':v' => Cat::vehiculo($patente)]);
    return Db::insertarId();
}

/**
 * El rastro del camión en una jornada: sale de la base, se detiene en cada
 * sitio lo que duró la parada y vuelve. Las detenciones son las que el
 * Conciliador busca (dentro del radio del sitio, 90 segundos o más, con un fix
 * cada 30): de ahí sale la «doble evidencia».
 *
 * @param list<array{lat: float, lon: float, llega: int, sale: int, gps: string}> $tramos en orden de visita
 */
function rastroGps(int $unidad, string $fecha, array $tramos, int $salida, int $regreso, int $indice): int
{
    $base = Db::una('SELECT lat, lon FROM base_operativa ORDER BY id LIMIT 1');
    $t0 = (int) strtotime($fecha . ' 00:00:00 UTC') + 3 * 3600;      // la medianoche de Argentina
    $fixes = [];
    $ultimo = 0;
    $lat = (float) $base['lat'];
    $lon = (float) $base['lon'];
    $odo = 80000000 + $indice * 61000;                               // metros: un camión con uso

    $poner = static function (int $ts, float $la, float $lo, int $vel) use (&$fixes, &$ultimo, &$lat, &$lon, &$odo): void {
        if ($ts <= $ultimo) $ts = $ultimo + 1;                       // un fix por segundo y por unidad: es la clave única
        $odo += (int) round(metros($lat, $lon, $la, $lo));
        $fixes[] = [$ts, $la, $lo, $vel, $odo];
        $ultimo = $ts;
        $lat = $la;
        $lon = $lo;
    };
    // En viaje, puntos separados más de 150 m: dos seguidos nunca caen dentro
    // del radio de un mismo sitio, así que el camión de paso no «visita» nada.
    $viajar = static function (float $la, float $lo, int $hasta) use (&$ultimo, &$lat, &$lon, $poner): void {
        $n = (int) min(6, floor(metros($lat, $lon, $la, $lo) / 150), max(0, floor(($hasta - $ultimo) / 60) - 1));
        [$deLat, $deLon, $deTs] = [$lat, $lon, $ultimo];
        for ($k = 1; $k <= $n; $k++) {
            $f = $k / ($n + 1);
            $poner((int) round($deTs + ($hasta - $deTs) * $f), $deLat + ($la - $deLat) * $f, $deLon + ($lo - $deLon) * $f, mt_rand(28, 55));
        }
    };

    $poner($t0 + $salida * 60, $lat, $lon, 0);
    foreach ($tramos as $t) {
        // «lejos»: el camión se queda a unos 500 m. El teléfono dijo que estuvo y
        // la flota dice que no: es una contradicción, y se tiene que ver.
        $la = $t['lat'] + ($t['gps'] === 'lejos' ? 0.0045 : 0.0);
        $lo = $t['lon'];
        $llega = $t0 + $t['llega'] * 60;
        $sale = $t0 + $t['sale'] * 60;
        $viajar($la, $lo, $llega - 30);
        if ($t['gps'] === 'breve') {
            // Llegó, encontró cerrado y se fue: 30 segundos no son una visita.
            $poner($llega, $la, $lo, 0);
            $poner($llega + 30, $la, $lo, 0);
        } else {
            for ($ts = $llega - 30; $ts <= $sale + 30; $ts += 30) {
                $poner($ts, $la + mt_rand(-4, 4) / 1000000, $lo + mt_rand(-4, 4) / 1000000, 0);
            }
        }
    }
    $viajar((float) $base['lat'], (float) $base['lon'], $t0 + $regreso * 60);
    $poner($t0 + $regreso * 60, (float) $base['lat'], (float) $base['lon'], 0);

    foreach (array_chunk($fixes, 200) as $lote) {
        $valores = [];
        $params = [];
        foreach ($lote as [$ts, $la, $lo, $vel, $m]) {
            $valores[] = '(?, ?, ?, ?, ?, ?, ?, ?)';
            array_push($params, $unidad, gmdate('Y-m-d H:i:s', $ts), round($la, 7), round($lo, 7), $vel, mt_rand(0, 359), mt_rand(7, 12), $m);
        }
        Db::q('INSERT IGNORE INTO gps_posicion (unidad_id, ts_utc, lat, lon, velocidad, curso, satelites, odo_m) VALUES ' . implode(', ', $valores), $params);
    }
    return count($fixes);
}

/**
 * Una jornada entera, como la deja un día de trabajo: paradas cerradas por la
 * geocerca del teléfono o a mano por el chofer, paradas no hechas con su
 * motivo, fotos, firmas y conformidades, el rastro del camión y la
 * conciliación entre las dos fuentes.
 *
 * Respeta lo que hace el teléfono de verdad (handlers/sync_batch.php): la
 * parada tildada sola por la geocerca no trae firma ni fotos; la cerrada a
 * mano sí, y es la única que puede llegar a remito certificado.
 */
function sembrarCampo(string $fecha, int $i, bool $conGps): array
{
    mt_srand(crc32('camca-preprod|' . $fecha));       // la misma fecha da siempre el mismo día
    $jornadaId = jornadaPlanificada($fecha, true, Siembra::utc($fecha, 30));
    if ($jornadaId === null) return ['sin ruta' => 1];
    $kmEstimado = (float) Db::col('SELECT r.km_estimado FROM jornada j JOIN ruta_plantilla r ON r.id = j.ruta_id WHERE j.id = :j', [':j' => $jornadaId]);

    $cuadrilla = array_keys(Cat::CUADRILLAS)[$i % 3];
    $chofer = Cat::choferDe($cuadrilla);
    // Con GPS salen los dos camiones sembrados, que llevan la unidad simulada.
    // El del seed queda libre para la unidad real que traiga Wialon.
    $patente = $conGps ? array_keys(Cat::VEHICULOS)[$i % 2] : Cat::VEHICULO_SEED;

    $paradas = Db::todas(
        'SELECT p.id, p.orden, p.cantidad_plan, p.cluster_id, s.lat, s.lon, s.nombre AS sitio
           FROM parada_ejecucion p JOIN sitio s ON s.id = p.sitio_id
          WHERE p.jornada_id = :j ORDER BY p.orden',
        [':j' => $jornadaId]
    );
    $n = count($paradas);
    if ($n === 0) throw new RuntimeException("La jornada del $fecha no tiene paradas.");
    $dia = Siembra::diaSemana($fecha);

    // El orden de visita es el de la ruta, salvo los miércoles: dos paradas
    // cruzadas, para que el desvío «fuera de orden» tenga un ejemplo por semana.
    $visita = range(0, $n - 1);
    if ($dia === 3 && $n >= 4) [$visita[2], $visita[3]] = [$visita[3], $visita[2]];

    // Un caso de cada tipo puesto a propósito, para que el mes los tenga todos.
    // Nunca sobre una parada de cluster: esas ya son ambiguas de por sí.
    $libre = static function (int $k) use ($paradas, $n): int {
        for ($x = 0; $x < $n; $x++) {
            if ($paradas[($k + $x) % $n]['cluster_id'] === null) return ($k + $x) % $n;
        }
        return $k % $n;
    };
    $forzadas = [];
    if ($i === 10) $forzadas[$libre(4)] = 'no_hecha_sin_motivo';
    if ($conGps && $i === 14) $forzadas[$libre(2)] = 'no_hecha_con_camion';
    if ($conGps && ($i === 6 || $i === 17)) $forzadas[$libre(1)] = 'camion_lejos';

    $receptores = [['María Gómez', 'DNI 30.123.456'], ['Carlos Rivas', 'DNI 27.654.321'], ['Ana Suárez', 'DNI 33.210.987'],
                   ['Jorge Molina', 'DNI 25.880.144'], ['Lucía Paredes', 'DNI 36.415.902'], ['Raúl Ortiz', 'DNI 22.719.530']];
    $rechazos = ['El baño quedó con olor: piden que se repase', 'No se repuso el papel', 'Faltó vaciar una de las unidades'];
    $motivosLibres = ['Obra parada por viento: no dejaron entrar', 'El sereno no tenía la llave del sector'];

    // Los lunes se sale antes de las 6: es el ejemplo de «fuera de horario».
    $minuto = $dia === 1 ? 5 * 60 : 7 * 60 + 30;
    $salida = $minuto;
    $tramos = [];
    $cuenta = ['hechas' => 0, 'no hechas' => 0, 'firmas' => 0, 'fotos' => 0];

    foreach ($visita as $k) {
        $p = $paradas[$k];
        $id = (int) $p['id'];
        $plan = (int) $p['cantidad_plan'];
        $enCluster = $p['cluster_id'] !== null;
        $caso = $forzadas[$k] ?? null;
        $llega = $minuto + mt_rand(8, 25);
        $azar = mt_rand(1, 100);
        $tramo = ['lat' => (float) $p['lat'], 'lon' => (float) $p['lon'], 'llega' => $llega];

        if ($caso === 'no_hecha_sin_motivo' || $caso === 'no_hecha_con_camion' || ($caso === null && !$enCluster && $azar <= 10)) {
            $sale = $llega + ($caso === 'no_hecha_con_camion' ? 6 : 2);
            $motivo = $caso === 'no_hecha_sin_motivo' ? null
                    : (mt_rand(1, 8) === 1 ? $motivosLibres[mt_rand(0, count($motivosLibres) - 1)]
                                           : Desvios::MOTIVOS_FRECUENTES[mt_rand(0, count(Desvios::MOTIVOS_FRECUENTES) - 1)]);
            cerrarParada($id, ['e' => 'no_ejecutada', 'cr' => null, 'm' => $motivo, 'a' => null, 'c' => Siembra::utc($fecha, $sale),
                               'o' => 'manual', 'pr' => null, 'ed' => null, 'b' => 1]);
            // Con el camión detenido en la puerta de una parada «no hecha», la flota contradice al chofer.
            $tramos[] = $tramo + ['sale' => $sale, 'gps' => $caso === 'no_hecha_con_camion' ? 'normal' : 'breve'];
            $cuenta['no hechas']++;
            $minuto = $sale;
            continue;
        }

        $sale = $llega + mt_rand(6, 14) + 3 * $plan;
        $aMano = $caso !== 'camion_lejos' && ($enCluster || mt_rand(1, 100) <= 65);
        if (!$aMano) {
            // Tildada sola por la geocerca: la hora de llegada, la precisión del
            // GPS del teléfono y nada más. Sin firma ni fotos.
            cerrarParada($id, ['e' => 'ejecutada', 'cr' => $plan, 'm' => null, 'a' => Siembra::utc($fecha, $llega),
                               'c' => Siembra::utc($fecha, $llega, mt_rand(95, 160)), 'o' => 'telefono',
                               'pr' => mt_rand(5, 18), 'ed' => mt_rand(0, 20), 'b' => 0]);
        } else {
            // Cerrada a mano, con el cliente adelante: puede cambiar la cantidad,
            // sacar una foto y pedir la conformidad con firma.
            $real = (!$enCluster && $plan >= 2 && mt_rand(1, 100) <= 50) ? $plan - 1 : $plan;
            $cierre = Siembra::utc($fecha, $sale, mt_rand(0, 50));
            cerrarParada($id, ['e' => 'ejecutada', 'cr' => $real, 'm' => null, 'a' => $cierre, 'c' => $cierre, 'o' => 'manual',
                               'pr' => null, 'ed' => null, 'b' => 0]);
            $r = mt_rand(1, 100);
            $resultado = ($enCluster || $r <= 80) ? 'conforme' : ($r <= 88 ? 'rechazado' : null);
            if ($enCluster || $resultado === 'rechazado' || mt_rand(1, 100) <= 45) {
                guardarEvidencia($id, $jornadaId, 'foto', imagenDePrueba('webp', 'Parada ' . $p['orden'] . ' - ' . $fecha,
                    [mb_substr((string) $p['sitio'], 0, 60), 'Unidades atendidas: ' . $real], $k), $fecha, $cierre);
                $cuenta['fotos']++;
            }
            if ($resultado !== null) {
                // «Conforme» sin firma no se guarda (sync_batch.php): siempre lleva.
                $firma = ($resultado === 'conforme' || mt_rand(1, 2) === 1)
                    ? guardarEvidencia($id, $jornadaId, 'firma', firmaSvg(), $fecha, $cierre) : null;
                if ($firma !== null) $cuenta['firmas']++;
                [$nombre, $documento] = $receptores[mt_rand(0, count($receptores) - 1)];
                Db::q(
                    'INSERT INTO conformidad (parada_id, jornada_id, evento_uuid, ronda, resultado, receptor_nombre, receptor_documento,
                                              observaciones, motivo_rechazo, firma_uuid, vigente, ocurrido_utc, recibido_utc)
                     VALUES (:p, :j, :u, 0, :res, :n, :d, NULL, :m, :f, 1, :oc, :rec)',
                    [':p' => $id, ':j' => $jornadaId, ':u' => uuid4(), ':res' => $resultado, ':n' => $nombre, ':d' => $documento,
                     ':m' => $resultado === 'rechazado' ? $rechazos[mt_rand(0, count($rechazos) - 1)] : null, ':f' => $firma,
                     ':oc' => $cierre, ':rec' => Siembra::utc($fecha, $sale + 1)]
                );
            }
        }
        $tramos[] = $tramo + ['sale' => $sale, 'gps' => $caso === 'camion_lejos' ? 'lejos' : 'normal'];
        $cuenta['hechas']++;
        $minuto = $sale;
    }

    // El cierre de la jornada. Los kilómetros nadie los calcula todavía (el
    // código no escribe km_odo): se cargan como los daría el odómetro. Dos
    // jornadas del mes se pasan de la tolerancia, para el desvío de km.
    $factor = match ($i) { 7 => 1.32, 16 => 1.58, default => 1.02 + mt_rand(0, 14) / 100 };
    $st = Db::q(
        "UPDATE jornada SET estado = 'cerrada_confirmada', chofer_id = :c, vehiculo_id = :v, abierta_utc = :a, cerrada_utc = :z,
                            km_odo = :k, km_fuente = 'odometro'
          WHERE id = :j AND estado = 'planificada'",
        [':c' => $chofer, ':v' => Cat::vehiculo($patente), ':a' => Siembra::utc($fecha, $salida - 5),
         ':z' => Siembra::utc($fecha, $minuto + 25), ':k' => round($kmEstimado * $factor, 1), ':j' => $jornadaId]
    );
    if ($st->rowCount() !== 1) throw new RuntimeException("La jornada del $fecha cambió mientras se sembraba.");

    if ($conGps) rastroGps(unidadSimulada($patente), $fecha, $tramos, $salida, $minuto + 20, $i);

    // La conciliación no se escribe a mano: la calcula el Conciliador, igual
    // que con datos reales. Sin rastro, lo del teléfono queda «sólo teléfono».
    $conteo = Conciliador::jornada($jornadaId)['conteo'] ?? [];

    return ['paradas' => $n, 'hechas' => $cuenta['hechas'], 'no hechas' => $cuenta['no hechas'], 'firmas' => $cuenta['firmas'],
            'doble' => (int) ($conteo['doble'] ?? 0), 'sólo flota' => (int) ($conteo['solo_flota'] ?? 0),
            'contradicción' => (int) ($conteo['contradiccion'] ?? 0), 'sin evidencia' => (int) ($conteo['sin_evidencia'] ?? 0)];
}

// ===========================================================================
// La oficina: verificar, emitir remitos, certificar. Con las librerías de la API.
// ===========================================================================

/**
 * En escalera, para que cada pantalla tenga algo que hacer:
 *   la última jornada      queda como llegó del campo («Verificar las hechas» está por hacer)
 *   la anterior            verificada, sin remito («Remito» está por hacer)
 *   las más viejas         con remito, y certificado si hay firma
 *
 * Se cuenta por jornadas y no por días: un lunes, «ayer» es domingo y no hay ruta.
 */
function sembrarOficina(string $fecha, int $i, int $desdeElFinal): array
{
    if ($desdeElFinal === 0) return ['queda como llegó del campo' => 'sí'];
    $oficina = Cat::oficina();
    Siembra::como($oficina, 'supervisor');
    $jornadaId = Db::col("SELECT id FROM jornada WHERE fecha = :f AND estado = 'cerrada_confirmada'", [':f' => $fecha]);
    if ($jornadaId === null) return ['sin jornada' => 1];

    // Dos jornadas con un remito anulado y vuelto a emitir, y dos con un remito
    // anulado y el trabajo devuelto a revisión.
    $excepcion = in_array($i, [5, 13], true) ? 'reemitir' : (in_array($i, [9, 18], true) ? 'devolver' : null);
    $r = ['verificadas' => 0, 'remitos' => 0, 'certificados' => 0, 'anulados' => 0, 'sin respaldo' => 0, 'reprogramadas' => 0];

    $paradas = Db::todas('SELECT id, estado FROM parada_ejecucion WHERE jornada_id = :j ORDER BY orden', [':j' => (int) $jornadaId]);
    foreach ($paradas as $p) {
        $id = (int) $p['id'];
        if ($p['estado'] === 'no_ejecutada') {
            if ($desdeElFinal < 2) continue;
            // Lo no hecho no se verifica: se reprograma o se anula, con motivo.
            if ($id % 10 < 7) Trabajo::mover($id, 'reprogramado', ['motivo' => 'Se reprograma para la próxima pasada de la ruta', 'usuario_id' => $oficina]);
            else Trabajo::mover($id, 'anulado', ['motivo' => 'El cliente dio de baja el servicio de esa semana', 'usuario_id' => $oficina]);
            $r['reprogramadas']++;
            continue;
        }
        if ($p['estado'] !== 'ejecutada') continue;

        Trabajo::alinearConCampo($id, $oficina);
        try {
            Trabajo::mover($id, 'verificado', ['usuario_id' => $oficina]);
        } catch (ErrorConflicto $e) {
            // Cerrada a mano, sin foto ni firma y sin rastro del camión: no hay
            // con qué respaldarla y la plataforma no deja verificarla. Queda en
            // «ejecutado», que es la verdad. Es un invariante que se comprueba
            // antes de escribir, por eso se puede seguir; cualquier otro corta.
            if ($e->codigo !== 'SIN_RESPALDO') throw $e;
            $r['sin respaldo']++;
            continue;
        }
        $r['verificadas']++;
        if ($desdeElFinal < 2) continue;

        $remito = Remito::emitir($id, $oficina);
        $r['remitos']++;
        if ($excepcion === 'reemitir') {
            Remito::anular((int) $remito['id'], 'Cantidad mal cargada: se corrige y se vuelve a emitir', $oficina);
            $remito = Remito::emitir($id, $oficina);
            $r['anulados']++;
            $r['remitos']++;
            $excepcion = null;
        } elseif ($excepcion === 'devolver') {
            Remito::anular((int) $remito['id'], 'Emitido antes de tiempo: falta revisar la foto del sector', $oficina);
            Trabajo::mover($id, 'ejecutado', ['motivo' => 'Vuelve a revisión: falta la foto del sector', 'usuario_id' => $oficina]);
            $r['anulados']++;
            $r['verificadas']--;
            $excepcion = null;
            continue;
        }
        // Se certifica lo que el cliente firmó conforme. Lo rechazado y lo que
        // no tiene conformidad quedan con remito, sin certificar.
        if (Siembra::$conFirma && $remito['conformidad'] === 'conforme' && ($remito['datos']['conformidad']['firma'] ?? null) !== null) {
            Trabajo::mover($id, 'certificado', ['usuario_id' => $oficina]);
            $r['certificados']++;
        }
    }
    return array_filter($r, static fn($v): bool => $v !== 0);
}

// ===========================================================================
// F08 · Clientes: fusión de duplicados, datos fiscales y accesos al portal
// ===========================================================================
function f08Clientes(): array
{
    $admin = Siembra::$admin;
    $oficina = Cat::oficina();

    // La fusión va primero: un cliente fusionado ya no acepta datos fiscales,
    // accesos ni tarifas. Los remitos emitidos a nombre de los duplicados no se
    // tocan; el cliente que queda los ve y los factura igual.
    Siembra::como($admin, 'admin');
    $terusi = Db::col("SELECT id FROM cliente WHERE nombre = 'Terusi' AND activo = 1");
    $fusiones = 0;
    if ($terusi !== null) {
        foreach (['Terusi Costanera', 'Terusi UCC'] as $duplicado) {
            $origen = Db::col('SELECT id FROM cliente WHERE nombre = :n AND activo = 1', [':n' => $duplicado]);
            if ($origen === null) continue;
            $previa = Cliente::previsualizar((int) $origen, (int) $terusi);
            Cliente::fusionar((int) $origen, (int) $terusi, (string) $previa['confirmacion'], 'Es la misma empresa: tres fichas para un solo cliente', $admin);
            $fusiones++;
        }
    }

    // Datos fiscales de los diez clientes con más sitios. Son DE PRUEBA y se
    // nota: CUIT con prefijo 55, razón social y domicilio que lo dicen.
    Siembra::como($oficina, 'supervisor');
    $principales = Db::todas(
        'SELECT c.id, c.nombre, COUNT(s.id) AS sitios
           FROM cliente c JOIN sitio s ON s.cliente_id = c.id
          WHERE c.activo = 1 GROUP BY c.id, c.nombre ORDER BY sitios DESC, c.nombre LIMIT 10'
    );
    $numero = 201;
    foreach ($principales as $k => $c) {
        $empresa = $k % 4 !== 3;
        Cliente::actualizar((int) $c['id'], [
            'cuit' => cuitDePrueba($numero),
            'razon_social' => $c['nombre'] . ($empresa ? ' S.R.L.' : '') . ' (datos de prueba)',
            'tipo' => $empresa ? 'empresa' : 'persona',
            'condicion_iva' => $empresa ? 'responsable_inscripto' : ($k % 8 === 3 ? 'monotributo' : 'exento'),
            'domicilio_fiscal' => 'Calle de Prueba ' . (100 + $k * 37) . ', San Juan',
            'email_facturacion' => 'facturacion' . ($k + 1) . '@clientes.camca.test',
        ], $oficina);
    }

    // Accesos al portal: el que quedó de la fusión (ve también lo emitido a los
    // duplicados) y el que le sigue.
    Siembra::como($admin, 'admin');
    $accesos = 0;
    foreach (array_slice($principales, 0, 2) as $k => $c) {
        Cliente::crearAcceso((int) $c['id'], 'Compras ' . $c['nombre'], 'portal.cliente' . ($k + 1) . '@camca.test', $admin);
        $accesos++;
    }

    return ['fusiones' => $fusiones, 'con datos fiscales' => count($principales), 'accesos al portal' => $accesos];
}

// ===========================================================================
// F09 · Tarifas
// ===========================================================================
function f09Tarifas(): array
{
    $admin = Siembra::$admin;
    Siembra::como($admin, 'admin');
    // Vigentes desde antes de la primera jornada sembrada: un remito sin tarifa
    // en su fecha no se puede facturar.
    $desde = Siembra::hoy(-35);

    Tarifa::crear(['servicio_codigo' => 'limpieza', 'precio_unitario_cent' => 1850000, 'minimo_cent' => 3000000,
                   'vigente_desde' => $desde, 'nota' => 'Lista general'], $admin);
    Tarifa::crear(['servicio_codigo' => 'entrega', 'precio_unitario_cent' => 4500000, 'vigente_desde' => $desde, 'nota' => 'Lista general'], $admin);
    Tarifa::crear(['servicio_codigo' => 'retiro', 'precio_unitario_cent' => 4000000, 'vigente_desde' => $desde, 'nota' => 'Lista general'], $admin);

    // Tres clientes con precio propio por contrato.
    $propias = [[1620000, 0, 'Contrato anual'], [1700000, 0, 'Acuerdo por volumen'], [1990000, 3500000, 'Zona alejada: mínimo por visita']];
    $clientes = Db::todas(
        'SELECT c.id FROM cliente c WHERE c.activo = 1 AND c.provisorio = 0
          ORDER BY (SELECT COUNT(*) FROM sitio s WHERE s.cliente_id = c.id) DESC, c.nombre LIMIT 3'
    );
    foreach ($clientes as $k => $c) {
        [$precio, $minimo, $nota] = $propias[$k];
        Tarifa::crear(['cliente_id' => (int) $c['id'], 'servicio_codigo' => 'limpieza', 'precio_unitario_cent' => $precio, 'minimo_cent' => $minimo,
                       'vigente_desde' => $desde, 'nota' => $nota], $admin);
    }
    return ['lista general' => 3, 'por contrato' => count($clientes)];
}

// ===========================================================================
// F10 · Facturación (sólo con firma: se factura lo certificado)
// ===========================================================================
function f10Facturacion(): array
{
    if (!Siembra::$conFirma) return ['omitida' => 'sin firma no hay remitos certificados, y sólo se factura lo certificado'];
    $admin = Siembra::$admin;
    Siembra::como($admin, 'admin');

    $clientes = array_map('intval', array_column(Db::todas(
        'SELECT c.id FROM cliente c WHERE c.activo = 1 AND c.provisorio = 0
          ORDER BY (SELECT COUNT(*) FROM sitio s WHERE s.cliente_id = c.id) DESC, c.nombre'
    ), 'id'));
    $quincenas = [[Siembra::hoy(-28), Siembra::hoy(-15)], [Siembra::hoy(-14), Siembra::hoy(-3)]];

    // Cada llamada de Facturacion abre y cierra su propia transacción, así que
    // acá no hay fase que deshaga todo: se pregunta antes qué ya está hecho, y
    // una corrida reanudada sigue donde quedó.
    $propuesta = static function (int $cliente, array $q) use ($admin): ?array {
        $ya = Db::col("SELECT id FROM factura_propuesta WHERE cliente_id = :c AND desde = :d AND hasta = :h ORDER BY id DESC LIMIT 1",
                      [':c' => $cliente, ':d' => $q[0], ':h' => $q[1]]);
        if ($ya !== null) return Facturacion::leer((int) $ya);
        try {
            return Facturacion::crear($cliente, $q[0], $q[1], $admin);
        } catch (ErrorConflicto $e) {
            if ($e->codigo !== 'NADA_PARA_FACTURAR') throw $e;       // ese cliente no tiene nada certificado en el período
            return null;
        }
    };

    $r = ['aprobadas' => 0, 'en borrador' => 0, 'descartadas' => 0, 'notas de crédito' => 0, 'notas de débito' => 0];
    $aprobadas = [];

    // Primera quincena: hasta cuatro propuestas; tres se aprueban y una queda en borrador.
    $hechas = 0;
    foreach ($clientes as $c) {
        if ($hechas >= 4) break;
        $p = $propuesta($c, $quincenas[0]);
        if ($p === null) continue;
        $hechas++;
        if ($hechas <= 3) {
            if ($p['estado'] === 'borrador') $p = Facturacion::aprobar((int) $p['id'], $admin);
            $aprobadas[] = $p;
        }
    }
    // Segunda quincena: hasta tres borradores; el tercero se descarta.
    $hechas = 0;
    foreach ($clientes as $c) {
        if ($hechas >= 3) break;
        $p = $propuesta($c, $quincenas[1]);
        if ($p === null) continue;
        $hechas++;
        if ($hechas === 3 && $p['estado'] === 'borrador') Facturacion::descartar((int) $p['id'], 'Se vuelve a armar al cierre del mes', $admin);
    }

    // Una nota de crédito sobre la primera aprobada (por una visita, con su
    // remito) y una de débito sobre la segunda.
    $tiene = static fn(int $id, string $tipo): bool =>
        (int) Db::col('SELECT COUNT(*) FROM factura_ajuste WHERE propuesta_id = :p AND tipo = :t', [':p' => $id, ':t' => $tipo]) > 0;
    if (isset($aprobadas[0]) && !$tiene((int) $aprobadas[0]['id'], 'credito')) {
        $linea = $aprobadas[0]['lineas'][0];
        Facturacion::ajustar((int) $aprobadas[0]['id'], 'credito', 'Visita objetada por el cliente', [
            ['descripcion' => 'Visita del ' . $linea['fecha'] . ' objetada por el cliente', 'neto_cent' => (int) $linea['neto_cent'],
             'remito' => (string) $linea['remitos'][0]],
        ], $admin);
    }
    if (isset($aprobadas[1]) && !$tiene((int) $aprobadas[1]['id'], 'debito')) {
        Facturacion::ajustar((int) $aprobadas[1]['id'], 'debito', 'Espera en obra por acceso demorado', [
            ['descripcion' => 'Hora de espera en obra', 'neto_cent' => 1200000],
        ], $admin);
    }

    foreach (Db::todas('SELECT estado, COUNT(*) AS n FROM factura_propuesta GROUP BY estado') as $f) {
        $r[['aprobada' => 'aprobadas', 'borrador' => 'en borrador', 'descartada' => 'descartadas'][$f['estado']]] = (int) $f['n'];
    }
    $r['notas de crédito'] = (int) Db::col("SELECT COUNT(*) FROM factura_ajuste WHERE tipo = 'credito'");
    $r['notas de débito'] = (int) Db::col("SELECT COUNT(*) FROM factura_ajuste WHERE tipo = 'debito'");
    return $r;
}

// ===========================================================================
// F17 · Hoy y mañana planificados, y los códigos para activar teléfonos
// ===========================================================================
function f17HoyYManana(): array
{
    $oficina = Cat::oficina();
    Siembra::como($oficina, 'supervisor');

    // Como las deja el cron: sin chofer. Con un chofer puesto, a cualquier otro
    // teléfono que quisiera trabajar la ruta de hoy se le rechazaría el envío.
    $jornadas = 0;
    foreach ([0, 1] as $d) {
        if (jornadaPlanificada(Siembra::hoy($d), false) !== null) $jornadas++;
    }

    $codigos = 0;
    foreach (Cat::choferes() as $chofer) {
        $vigente = Db::col('SELECT id FROM codigo_enrolamiento WHERE usuario_id = :u AND usado_utc IS NULL AND expira_utc > UTC_TIMESTAMP() LIMIT 1', [':u' => $chofer]);
        if ($vigente !== null) continue;
        Db::q('INSERT INTO codigo_enrolamiento (codigo, usuario_id, emitido_por, emitido_utc, expira_utc)
               VALUES (:c, :u, :e, UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL 30 DAY)',
              [':c' => codigoEnrolamiento(), ':u' => $chofer, ':e' => $oficina]);
        Hash::auditar('dispositivo', $chofer, 'codigo_emitido', ['por' => $oficina, 'dias' => 30]);
        $codigos++;
    }
    return ['jornadas planificadas' => $jornadas, 'códigos de activación' => $codigos];
}

// ===========================================================================
// F11 · Asignaciones y una campaña
// ===========================================================================
function f11Asignacion(): array
{
    $oficina = Cat::oficina();
    Siembra::como($oficina, 'supervisor');
    $cuadrillaDe = [];
    foreach (array_keys(Cat::CUADRILLAS) as $nombre) $cuadrillaDe[Cat::choferDe($nombre)] = Cat::cuadrilla($nombre);

    // Lo que pasó: cada jornada con la cuadrilla y el camión que salieron.
    $historicas = 0;
    $jornadas = Db::todas(
        "SELECT id, fecha, chofer_id, vehiculo_id FROM jornada
          WHERE estado = 'cerrada_confirmada' AND fecha BETWEEN :d AND :h ORDER BY fecha",
        [':d' => Siembra::hoy(-28), ':h' => Siembra::hoy(-1)]
    );
    foreach ($jornadas as $j) {
        if (!isset($cuadrillaDe[(int) $j['chofer_id']])) continue;
        Asignacion::asignar((string) $j['fecha'], $cuadrillaDe[(int) $j['chofer_id']], (int) $j['vehiculo_id'], (int) $j['id'], null, $oficina);
        $historicas++;
    }

    // Lo que viene: hoy y mañana.
    $proximas = 0;
    foreach ([[0, 'Norte', Cat::VEHICULO_SEED], [1, 'Sur', 'AE458KL']] as [$d, $cuadrilla, $patente]) {
        $jornada = Db::col('SELECT id FROM jornada WHERE fecha = :f ORDER BY id LIMIT 1', [':f' => Siembra::hoy($d)]);
        if ($jornada === null) continue;                              // domingo: no hay ruta
        Asignacion::asignar(Siembra::hoy($d), Cat::cuadrilla($cuadrilla), Cat::vehiculo($patente), (int) $jornada, 'Ruta habitual', $oficina);
        $proximas++;
    }

    // Una campaña de cuatro días con tres baños reservados. La cuadrilla Este
    // lleva al chofer de la licencia vencida: la planificación lo advierte.
    $campana = Asignacion::crearCampana([
        'nombre' => 'Campamento de altura: relevo de unidades', 'desde' => Siembra::hoy(5), 'hasta' => Siembra::hoy(8),
        'cuadrilla_id' => Cat::cuadrilla('Este'), 'vehiculo_id' => Cat::vehiculo('AF731MN'),
        'activos' => [Cat::bano(20), Cat::bano(21), Cat::bano(22)], 'nota' => 'Camino de montaña: llevar cadenas',
    ], $oficina);

    return ['históricas' => $historicas, 'hoy y mañana' => $proximas, 'campaña (días)' => count($campana['asignaciones'] ?? [])];
}

// ===========================================================================
// Las unidades reales de Wialon
// ===========================================================================

/**
 * El sondeo de Wialon enlaza una unidad con su vehículo una sola vez, al verla
 * por primera vez, y por nombre. Si ese día el vehículo no existía, la unidad
 * queda suelta para siempre: la pestaña Flota no sabe quién la lleva y la
 * conciliación no la usa. Acá se da de alta el vehículo de cada unidad suelta
 * (cuando su nombre es una patente) y se enlaza.
 */
function enlazarFlota(int $usuarioId): array
{
    $enlazadas = 0;
    $sinPatente = 0;
    $sueltas = Db::todas(
        'SELECT id, nombre FROM gps_unidad WHERE vehiculo_id IS NULL AND activa = 1 AND (wialon_id < :a OR wialon_id > :b) ORDER BY nombre',
        [':a' => Cat::WIALON_SIMULADO, ':b' => Cat::WIALON_SIMULADO + 9]
    );
    foreach ($sueltas as $u) {
        // La misma normalización que gps_poll.php y el mismo formato que Recursos::patente().
        $patente = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $u['nombre']));
        if (!preg_match('/^([A-Z]{2}\d{3}[A-Z]{2}|[A-Z]{3}\d{3})$/', $patente)) { $sinPatente++; continue; }
        $vehiculo = Db::col('SELECT id FROM vehiculo WHERE patente = :p', [':p' => $patente])
                 ?? Recursos::altaVehiculo(['patente' => $patente, 'descripcion' => 'Unidad de la flota (alta desde Wialon)'], $usuarioId)['id'];
        // Un vehículo, una unidad: con dos activas el Conciliador toma cualquiera.
        if (Db::col('SELECT id FROM gps_unidad WHERE vehiculo_id = :v AND activa = 1 LIMIT 1', [':v' => (int) $vehiculo]) !== null) continue;
        Db::q('UPDATE gps_unidad SET vehiculo_id = :v WHERE id = :u AND vehiculo_id IS NULL', [':v' => (int) $vehiculo, ':u' => (int) $u['id']]);
        $enlazadas++;
    }
    return ['enlazadas' => $enlazadas, 'con un nombre que no es una patente' => $sinPatente];
}

// ===========================================================================
// F02 · Personal, vehículos, baños, vencimientos y cuadrillas
// ===========================================================================
function f02Recursos(): array
{
    $oficina = Cat::oficina();
    Siembra::como($oficina, 'supervisor');
    $base = Cat::base();
    // Si Wialon ya trajo unidades, sus vehículos entran primero.
    $deWialon = enlazarFlota($oficina)['enlazadas'];

    // Personas. Cada chofer queda enlazado a su usuario: es lo que deja que la
    // planificación diga quién maneja y con qué papeles al día.
    foreach (Cat::CHOFERES as $c) {
        Recursos::altaPersona(['nombre' => $c['nombre'], 'dni' => $c['dni'], 'legajo' => $c['legajo'], 'rol_operativo' => 'chofer',
                               'usuario_id' => Cat::usuarioPorLegajo($c['legajo'])], $oficina);
    }
    foreach (Cat::OTRAS_PERSONAS as $p) {
        Recursos::altaPersona(['nombre' => $p['nombre'], 'dni' => $p['dni'], 'legajo' => $p['legajo'], 'rol_operativo' => $p['rol']], $oficina);
    }
    Recursos::altaPersona(['nombre' => Cat::OFICINA['nombre'], 'dni' => Cat::OFICINA['dni'], 'legajo' => Cat::OFICINA['legajo'],
                           'rol_operativo' => 'supervisor', 'usuario_id' => $oficina], $oficina);

    foreach (Cat::VEHICULOS as $patente => $descripcion) {
        Recursos::altaVehiculo(['patente' => $patente, 'descripcion' => $descripcion], $oficina);
    }

    // Los baños los da de alta administración (en la API esa ruta es de admin).
    Siembra::como(Siembra::$admin, 'admin');
    $banos = Recursos::altaActivos('bano', 'B-', 1, Cat::BANOS, $base, Siembra::$admin)['creados'];
    Siembra::como($oficina, 'supervisor');

    // Vencimientos: de todo. Vencidos, que vencen esta semana, que vencen este
    // mes, al día, y uno que falta (Diego Luna no tiene apto médico cargado).
    // [entidad, clave natural, tipo, días desde hoy, comprobante]
    $vencimientos = [
        ['persona', '30111001', 'licencia',     200, 'LNC 30111001'],
        ['persona', '30111001', 'apto_medico',  150, 'Apto 2026/0412'],
        ['persona', '31222002', 'licencia',       5, 'LNC 31222002'],
        ['persona', '31222002', 'apto_medico',   90, 'Apto 2026/0388'],
        ['persona', '29333003', 'licencia',     -10, 'LNC 29333003'],
        ['persona', '29333003', 'apto_medico',   20, 'Apto 2025/1190'],
        ['persona', '33444004', 'apto_medico',  300, 'Apto 2026/0501'],
        ['persona', '35555005', 'apto_medico',   25, 'Apto 2025/1204'],
        ['persona', '35555005', 'induccion',    100, 'Inducción mina 2026'],
        ['persona', '28777007', 'apto_medico',  250, 'Apto 2026/0455'],
        ['persona', '27888008', 'apto_medico',   -3, 'Apto 2025/0977'],
        ['vehiculo', 'AH102HY', 'vtv',          120, 'RTO 0012345'],
        ['vehiculo', 'AH102HY', 'seguro',        15, 'Póliza 778-001'],
        ['vehiculo', 'AE458KL', 'vtv',            6, 'RTO 0012399'],
        ['vehiculo', 'AE458KL', 'seguro',       200, 'Póliza 778-002'],
        ['vehiculo', 'AE458KL', 'habilitacion', 365, 'Hab. residuos 2026-31'],
        ['vehiculo', 'AF731MN', 'vtv',          250, 'RTO 0012401'],
        ['vehiculo', 'AF731MN', 'seguro',       250, 'Póliza 778-003'],
    ];
    foreach ($vencimientos as [$entidad, $clave, $tipo, $dias, $doc]) {
        $id = $entidad === 'persona' ? Cat::persona($clave) : Cat::vehiculo($clave);
        Recursos::cargarVencimiento($entidad, $id, $tipo, Siembra::hoy($dias), $doc, $oficina);
    }

    foreach (Cat::CUADRILLAS as $nombre => [$chofer, $ayudante]) {
        $cuadrilla = (int) Recursos::crearCuadrilla($nombre, $oficina)['id'];
        Recursos::agregarMiembro($cuadrilla, Cat::persona($chofer), $oficina);
        Recursos::agregarMiembro($cuadrilla, Cat::persona($ayudante), $oficina);
    }

    return ['personas' => count(Cat::CHOFERES) + count(Cat::OTRAS_PERSONAS) + 1, 'vehículos' => count(Cat::VEHICULOS),
            'baños' => (int) $banos, 'vencimientos' => count($vencimientos), 'cuadrillas' => count(Cat::CUADRILLAS),
            'unidades de Wialon enlazadas' => $deWialon];
}

// ===========================================================================
// F12 · Movimientos de equipos
// ===========================================================================
function f12Equipos(): array
{
    $oficina = Cat::oficina();
    Siembra::como($oficina, 'supervisor');
    $base = Cat::base();

    // Los doce primeros salen a obra; dos vuelven. B-020 a B-022 no se tocan:
    // los reserva la campaña. Los dos últimos, uno a reparar y uno de baja.
    $sitios = array_map('intval', array_column(Db::todas('SELECT id FROM sitio ORDER BY id LIMIT 12'), 'id'));
    foreach ($sitios as $i => $sitio) {
        Recursos::mover(Cat::bano($i + 1), $sitio, null, 'Entrega según pedido del cliente', $oficina);
    }
    foreach ([11, 12] as $n) Recursos::mover(Cat::bano($n), null, $base, 'Retiro por fin de obra', $oficina);
    Recursos::cambiarEstado(Cat::bano(Cat::BANOS - 1), 'mantenimiento', 'Tanque fisurado: se envía a reparar', $oficina);
    Recursos::cambiarEstado(Cat::bano(Cat::BANOS), 'baja', 'Destruido en un vuelco durante el traslado', $oficina);

    return ['instalados' => count($sitios) - 2, 'devueltos' => 2, 'en mantenimiento' => 1, 'de baja' => 1];
}

// ===========================================================================
// F13 · Documentos del sistema de gestión
// ===========================================================================
function f13Sga(): array
{
    $oficina = Cat::oficina();
    $admin = Siembra::$admin;
    $choferes = Cat::choferes();

    // La segregación (S16) es real: el que elabora, sube y envía no puede
    // aprobar. Elabora la coordinación y aprueba la dirección.
    $publicar = static function (int $version, string $codigo, int $n, string $titulo, array $lineas) use ($oficina, $admin): void {
        Siembra::como($oficina, 'supervisor');
        SgaDocumento::subirArchivo($version, pdfSimple("$codigo - $titulo", array_merge(["Versión $n", ''], $lineas, ['', 'DOCUMENTO DE PRUEBA - CAMCA preprod'])),
            "$codigo-v$n.pdf", $oficina);
        SgaDocumento::enviar($version, $oficina);
        Siembra::como($admin, 'admin');
        SgaDocumento::aprobar($version, $admin);
        Siembra::como($oficina, 'supervisor');
    };

    // PR-AMB-001: dos versiones. La primera queda obsoleta al aprobarse la segunda.
    Siembra::como($oficina, 'supervisor');
    $doc = SgaDocumento::alta(['codigo' => 'PR-AMB-001', 'titulo' => 'Disposición de efluentes de baños químicos', 'tipo' => 'procedimiento',
                               'proceso' => 'Operación', 'responsable_id' => $oficina, 'revision_meses' => 12], $oficina);
    $publicar((int) $doc['version_id'], 'PR-AMB-001', 1, 'Disposición de efluentes', [
        '1. Todo efluente se descarga en una planta habilitada.',
        '2. El manifiesto de la planta se entrega en la oficina dentro de las 48 horas.',
        '3. La oficina registra la descarga y la asocia a las jornadas que la originaron.',
    ]);
    SgaDocumento::destinatarios((int) $doc['id'], array_merge($choferes, [$oficina]), $oficina);
    foreach (array_merge($choferes, [$oficina]) as $u) SgaDocumento::tomarConocimiento((int) $doc['version_id'], $u, $oficina);
    $v2 = (int) SgaDocumento::nuevaVersion((int) $doc['id'], 'Se agrega la planta de Pocito como destino alternativo.', $oficina)['version_id'];
    $publicar($v2, 'PR-AMB-001', 2, 'Disposición de efluentes', [
        '1. Todo efluente se descarga en una planta habilitada: OSSE Rawson o Pocito.',
        '2. El manifiesto de la planta se entrega en la oficina dentro de las 48 horas.',
        '3. La oficina registra la descarga y la asocia a las jornadas que la originaron.',
        '4. Sin manifiesto no hay descarga registrada: se abre una no conformidad.',
    ]);
    // De la versión nueva tomaron conocimiento dos de cuatro: el resto queda pendiente.
    SgaDocumento::tomarConocimiento($v2, $choferes[0], $oficina);
    SgaDocumento::tomarConocimiento($v2, $oficina, $oficina);

    // POL-001: vigente y con la revisión por vencer.
    $pol = SgaDocumento::alta(['codigo' => 'POL-001', 'titulo' => 'Política ambiental', 'tipo' => 'politica', 'proceso' => 'Dirección',
                               'responsable_id' => $admin, 'revision_meses' => 12], $oficina);
    $publicar((int) $pol['version_id'], 'POL-001', 1, 'Política ambiental', [
        'CAMCA se compromete a prevenir la contaminación en cada servicio,',
        'a cumplir la legislación ambiental aplicable y a mejorar en forma',
        'continua su sistema de gestión.',
    ]);
    SgaDocumento::destinatarios((int) $pol['id'], array_merge($choferes, [$oficina, $admin]), $oficina);
    SgaDocumento::tomarConocimiento((int) $pol['version_id'], $oficina, $oficina);
    // La fecha de revisión la calcula aprobar() desde hoy. Para que se vea un
    // documento «por vencer» se adelanta a mano, como hace la prueba del módulo.
    Db::q('UPDATE sga_version SET revisar_antes = :f WHERE id = :v', [':f' => Siembra::hoy(20), ':v' => (int) $pol['version_id']]);

    // IT-004: enviado y esperando aprobación.
    $it = SgaDocumento::alta(['codigo' => 'IT-004', 'titulo' => 'Limpieza y desinfección de unidades', 'tipo' => 'instructivo',
                              'proceso' => 'Operación', 'responsable_id' => $oficina, 'revision_meses' => 24], $oficina);
    SgaDocumento::subirArchivo((int) $it['version_id'], pdfSimple('IT-004 - Limpieza y desinfección de unidades', [
        'Versión 1 (en revisión)', '', '1. Vaciar el tanque con el camión atmosférico.', '2. Lavar con agua a presión y desinfectante.',
        '3. Reponer el líquido sanitizante y el papel.', '', 'DOCUMENTO DE PRUEBA - CAMCA preprod']), 'IT-004-v1.pdf', $oficina);
    SgaDocumento::enviar((int) $it['version_id'], $oficina);

    return ['documentos' => 3, 'versiones' => 4, 'vigentes' => 2, 'en revisión' => 1];
}

// ===========================================================================
// F14 · Plantas de disposición y descargas
// ===========================================================================
function f14Ambiental(): array
{
    $oficina = Cat::oficina();
    Siembra::como($oficina, 'supervisor');

    $osse = (int) Ambiental::guardarPlanta(['nombre' => 'Planta depuradora OSSE Rawson', 'operador' => 'OSSE', 'habilitacion' => 'Res. 123/2025',
                                           'habilitacion_vence' => Siembra::hoy(200), 'direccion' => 'Rawson, San Juan'], $oficina)['id'];
    // La habilitación de la segunda vence en menos de un mes: se ve el aviso.
    $pocito = (int) Ambiental::guardarPlanta(['nombre' => 'Planta de tratamiento Pocito', 'operador' => 'Municipalidad de Pocito',
                                             'habilitacion' => 'Disp. 45/2024', 'habilitacion_vence' => Siembra::hoy(18),
                                             'direccion' => 'Pocito, San Juan'], $oficina)['id'];

    // Una descarga cada dos jornadas, como en la operación real: el camión no
    // se vacía todos los días. Lo estimado es 200 litros por baño atendido.
    $jornadas = Db::todas(
        "SELECT j.id, j.fecha, j.vehiculo_id,
                (SELECT COALESCE(SUM(p.cantidad_real), 0) FROM parada_ejecucion p WHERE p.jornada_id = j.id AND p.estado = 'ejecutada') AS banos
           FROM jornada j
          WHERE j.estado = 'cerrada_confirmada' AND j.fecha BETWEEN :d AND :h
          ORDER BY j.fecha",
        [':d' => Siembra::hoy(-28), ':h' => Siembra::hoy(-1)]
    );
    $pares = array_chunk($jornadas, 2);
    $ultimo = count($pares) - 1;
    $hechas = 0;
    $anuladas = 0;
    $n = 0;
    foreach ($pares as $i => $par) {
        // Sin descarga: el último par (todavía en plazo) y uno viejo (el aviso
        // de «sin disposición»).
        if ($i === $ultimo || $i === 6) continue;
        $banos = array_sum(array_map(static fn(array $j): int => (int) $j['banos'], $par));
        if ($banos === 0) continue;
        $ultima = end($par);
        $fecha = (string) $ultima['fecha'];
        $litros = (int) round($banos * 200 * (0.92 + ($i % 5) * 0.04));
        if ($i === 2) $fecha = min(Siembra::hoy(), gmdate('Y-m-d', (int) strtotime($fecha . ' 12:00:00 UTC') + 4 * 86400));   // fuera de plazo
        if ($i === 4) $litros = (int) round($banos * 200 * 0.5);                                                             // volumen bajo
        $datos = ['fecha' => $fecha, 'planta_id' => $i % 3 === 2 ? $pocito : $osse, 'vehiculo_id' => $ultima['vehiculo_id'] !== null ? (int) $ultima['vehiculo_id'] : null,
                  'litros' => $litros, 'manifiesto' => sprintf('M-%04d', ++$n), 'jornadas' => array_map(static fn(array $j): int => (int) $j['id'], $par)];
        if ($i === 1) {
            // Un manifiesto cargado mal, anulado y vuelto a cargar: el número se libera.
            $mal = Ambiental::registrar(array_merge($datos, ['litros' => $litros * 10 > 60000 ? 60000 : $litros * 10]), $oficina);
            Ambiental::anular((int) $mal['id'], 'Se cargaron los litros con un cero de más', $oficina);
            $anuladas++;
        }
        Ambiental::registrar($datos, $oficina);
        $hechas++;
    }

    return ['plantas' => 2, 'descargas' => $hechas, 'anuladas' => $anuladas];
}

// ===========================================================================
// F15 · No conformidades
// ===========================================================================
function f15NoConformidades(): array
{
    $oficina = Cat::oficina();
    $admin = Siembra::$admin;
    Siembra::como($oficina, 'supervisor');
    $jornadaSinDescarga = Db::col("SELECT id FROM jornada WHERE estado = 'cerrada_confirmada' ORDER BY fecha LIMIT 1 OFFSET 12");

    // 1. Cerrada, con corrección, correctiva y foto: el circuito entero.
    $nc = (int) NoConformidad::abrir(['origen' => 'ambiental', 'origen_ref' => $jornadaSinDescarga !== null ? 'jornada:' . $jornadaSinDescarga : null,
        'titulo' => 'Jornada sin descarga registrada dentro del plazo',
        'descripcion' => 'La jornada no tiene descarga en planta registrada y el plazo de 48 horas venció. El camión volvió a salir al día siguiente.',
        'gravedad' => 'mayor', 'responsable_id' => $oficina, 'detectada_fecha' => Siembra::hoy(-20)], $oficina)['id'];
    NoConformidad::analizar($nc, 'El chofer no sabía que el manifiesto de la planta se entrega en la oficina dentro de las 48 horas.', $oficina);
    $correccion = (int) NoConformidad::agregarAccion($nc, ['tipo' => 'correccion', 'descripcion' => 'Pedir el manifiesto a la planta y cargar la descarga',
        'vence' => Siembra::hoy(-17), 'responsable_id' => $oficina], $oficina)['id'];
    NoConformidad::adjuntar($correccion, imagenDePrueba('jpeg', 'Manifiesto de descarga', ['Planta depuradora OSSE Rawson', 'Manifiesto recuperado en la planta',
        'Entregado en la oficina']), 'manifiesto.jpg', $oficina);
    NoConformidad::cumplir($correccion, 'Manifiesto recuperado en la planta y descarga cargada en el sistema. Foto adjunta.', $oficina);
    $correctiva = (int) NoConformidad::agregarAccion($nc, ['tipo' => 'correctiva', 'descripcion' => 'Instructivo de fin de jornada pegado en la cabina de cada camión',
        'vence' => Siembra::hoy(-10), 'responsable_id' => $oficina], $oficina)['id'];
    NoConformidad::cumplir($correctiva, 'Instructivo colocado en las tres unidades y repasado con los choferes en la charla del lunes.', $oficina);
    NoConformidad::aVerificacion($nc, $oficina);
    Siembra::como($admin, 'admin');
    NoConformidad::verificar($nc, true, 'Dos semanas seguidas con todas las descargas registradas en plazo (registro de disposición).', $admin);

    // 2. Cerrada, menor, por un reclamo.
    Siembra::como($oficina, 'supervisor');
    $nc2 = (int) NoConformidad::abrir(['origen' => 'reclamo', 'titulo' => 'Baño entregado sin papel ni sanitizante',
        'descripcion' => 'El cliente avisó por teléfono que la unidad repuesta el martes llegó sin papel y sin líquido sanitizante en el tanque.',
        'gravedad' => 'menor', 'responsable_id' => $oficina, 'detectada_fecha' => Siembra::hoy(-14)], $oficina)['id'];
    NoConformidad::analizar($nc2, 'La unidad salió de la base sin pasar por el control de carga: ese día faltó el ayudante de la cuadrilla.', $oficina);
    $a2 = (int) NoConformidad::agregarAccion($nc2, ['tipo' => 'correctiva', 'descripcion' => 'Lista de control de carga firmada por el chofer antes de salir',
        'vence' => Siembra::hoy(-8)], $oficina)['id'];
    NoConformidad::cumplir($a2, 'Lista de control en uso desde el lunes; se archivan las hojas firmadas en la base.', $oficina);
    NoConformidad::aVerificacion($nc2, $oficina);
    Siembra::como($admin, 'admin');
    NoConformidad::verificar($nc2, true, 'Sin reclamos por insumos faltantes en las diez entregas siguientes.', $admin);

    // 3. Recién abierta: nadie la analizó todavía.
    Siembra::como($oficina, 'supervisor');
    NoConformidad::abrir(['origen' => 'desvio', 'titulo' => 'Tres paradas de la ruta del jueves sin atender',
        'descripcion' => 'La jornada del jueves cerró con tres paradas no hechas por portón cerrado. Es la segunda semana seguida en los mismos sitios.',
        'gravedad' => 'menor', 'detectada_fecha' => Siembra::hoy(-2)], $oficina);

    // 4. En tratamiento, con una acción que ya venció: es la que se ve en rojo.
    $nc4 = (int) NoConformidad::abrir(['origen' => 'auditoria', 'origen_ref' => 'Auditoría interna 2026-02',
        'titulo' => 'Registros de capacitación incompletos',
        'descripcion' => 'En la auditoría interna no se encontró el registro de inducción de dos ayudantes que ingresaron en el último trimestre.',
        'gravedad' => 'menor', 'responsable_id' => $oficina, 'detectada_fecha' => Siembra::hoy(-12)], $oficina)['id'];
    NoConformidad::analizar($nc4, 'La inducción se dio pero no se firmó la planilla: no hay un responsable definido de archivarla.', $oficina);
    $a4 = (int) NoConformidad::agregarAccion($nc4, ['tipo' => 'correccion', 'descripcion' => 'Repetir la inducción y firmar la planilla con los dos ayudantes',
        'vence' => Siembra::hoy(-9), 'responsable_id' => $oficina], $oficina)['id'];
    NoConformidad::cumplir($a4, 'Inducción repetida y planilla firmada por los dos ayudantes; archivada en el legajo.', $oficina);
    NoConformidad::agregarAccion($nc4, ['tipo' => 'correctiva', 'descripcion' => 'Definir en el procedimiento quién archiva la planilla de inducción',
        'vence' => Siembra::hoy(-5), 'responsable_id' => $oficina], $oficina);

    return ['cerradas' => 2, 'abiertas' => 1, 'en tratamiento' => 1];
}

// ===========================================================================
// F16 · Remitos en papel
// ===========================================================================
function f16Papel(): array
{
    // Con una clave de la API configurada, subir una foto la manda a leer (y se
    // cobra). Los datos de prueba no hacen pedidos pagos: se saltea.
    if (Ocr::configurado()) return ['omitido' => 'hay una clave de lectura automática configurada'];

    $oficina = Cat::oficina();
    Siembra::como($oficina, 'supervisor');
    $clientes = array_column(Db::todas('SELECT c.nombre FROM cliente c WHERE c.fusionado_en IS NULL ORDER BY c.id LIMIT 2'), 'nombre');

    // Sin clave, la foto queda «con error de lectura» y se transcribe a mano:
    // es el camino que la oficina usa cuando la lectura automática falla.
    $papeles = [
        ['numero' => '0001-00004512', 'fecha' => Siembra::hoy(-6), 'cliente' => (string) ($clientes[0] ?? 'Cliente de prueba'), 'servicio' => 'limpieza',
         'cantidad' => 2, 'firmado' => true, 'sitio' => 'Obrador principal', 'receptor' => 'María Gómez'],
        ['numero' => '0001-00004513', 'fecha' => Siembra::hoy(-5), 'cliente' => (string) ($clientes[1] ?? 'Cliente de prueba'), 'servicio' => 'entrega',
         'cantidad' => 1, 'firmado' => false, 'observaciones' => 'Sin firma: no había nadie en el sitio.'],
    ];
    foreach ($papeles as $i => $p) {
        $foto = Ocr::subir(imagenDePrueba('jpeg', 'REMITO ' . $p['numero'], ['Fecha: ' . $p['fecha'], 'Cliente: ' . $p['cliente'],
            'Servicio: ' . $p['servicio'] . ' x ' . $p['cantidad'], $p['firmado'] ? 'Firma: conforme' : 'Sin firma'], $i * 7), 'remito-' . $p['numero'] . '.jpg', $oficina);
        Ocr::validar((int) $foto['id'], $p, $oficina);
    }
    // Una tercera queda sin transcribir: es lo que la oficina encuentra pendiente.
    Ocr::subir(imagenDePrueba('jpeg', 'REMITO 0001-00004514', ['Fecha: ilegible', 'Cliente: (mancha)', 'Foto movida'], 21), 'remito-0001-00004514.jpg', $oficina);

    return ['fotos' => 3, 'transcriptos a mano' => 2, 'pendientes' => 1];
}

// ===========================================================================
// Informe: sólo cuenta lo que hay
// ===========================================================================
function informe(): void
{
    // La última columna de cada fila es la cantidad; las anteriores, el nombre.
    $grupo = static function (string $titulo, string $sql): void {
        $partes = [];
        foreach (Db::todas($sql) as $f) {
            $v = array_values($f);
            $n = array_pop($v);
            $partes[] = implode(' / ', array_map(static fn($x): string => (string) ($x ?? '—'), $v)) . ': ' . $n;
        }
        Siembra::decir(Siembra::columna($titulo, 28) . ($partes ? implode(' · ', $partes) : '0'));
    };
    $uno = static fn(string $titulo, string $sql) => Siembra::decir(Siembra::columna($titulo, 28) . (int) Db::col($sql));

    $grupo('Jornadas', 'SELECT estado, COUNT(*) FROM jornada GROUP BY estado ORDER BY estado');
    $grupo('Paradas', 'SELECT estado, COUNT(*) FROM parada_ejecucion GROUP BY estado ORDER BY estado');
    $grupo('  por etapa de la oficina', 'SELECT flujo, COUNT(*) FROM parada_ejecucion GROUP BY flujo ORDER BY flujo');
    $grupo('  por conciliación', 'SELECT conciliacion, COUNT(*) FROM parada_ejecucion GROUP BY conciliacion ORDER BY conciliacion');
    $grupo('Evidencias', 'SELECT tipo, COUNT(*) FROM evidencia GROUP BY tipo ORDER BY tipo');
    $grupo('Conformidades', 'SELECT resultado, COUNT(*) FROM conformidad WHERE vigente = 1 GROUP BY resultado ORDER BY resultado');
    $grupo('Remitos', "SELECT r.estado, r.conformidad, e.firma_alg, COUNT(*) FROM remito r
                         JOIN remito_eslabon e ON e.remito_id = r.id AND e.tipo = 'emision'
                        GROUP BY r.estado, r.conformidad, e.firma_alg ORDER BY r.estado, r.conformidad, e.firma_alg");
    $grupo('Numeradores', "SELECT CONCAT(tipo, '-', serie), ultimo FROM numerador WHERE ultimo > 0 ORDER BY tipo, serie");
    $grupo('Propuestas de factura', 'SELECT estado, COUNT(*) FROM factura_propuesta GROUP BY estado ORDER BY estado');
    $grupo('Notas de crédito y débito', 'SELECT tipo, COUNT(*) FROM factura_ajuste GROUP BY tipo ORDER BY tipo');
    $grupo('Clientes', "SELECT CASE WHEN activo = 0 THEN 'fusionados' WHEN provisorio = 1 THEN 'provisorios' ELSE 'con datos fiscales' END AS c, COUNT(*)
                          FROM cliente GROUP BY c ORDER BY c");
    $uno('Tarifas', 'SELECT COUNT(*) FROM tarifa');
    $grupo('Usuarios activos', 'SELECT rol, COUNT(*) FROM usuario WHERE activo = 1 GROUP BY rol ORDER BY rol');
    $uno('Códigos de activación', 'SELECT COUNT(*) FROM codigo_enrolamiento WHERE usado_utc IS NULL AND expira_utc > UTC_TIMESTAMP()');
    $uno('Personas', 'SELECT COUNT(*) FROM persona');
    $uno('Vehículos', 'SELECT COUNT(*) FROM vehiculo');
    $grupo('Equipos', 'SELECT estado, COUNT(*) FROM activo GROUP BY estado ORDER BY estado');
    $uno('Vencimientos vigentes', 'SELECT COUNT(*) FROM vencimiento WHERE vigente IS NOT NULL');
    $uno('Cuadrillas', 'SELECT COUNT(*) FROM cuadrilla');
    $grupo('Asignaciones', 'SELECT estado, COUNT(*) FROM asignacion GROUP BY estado ORDER BY estado');
    $uno('Campañas', 'SELECT COUNT(*) FROM campana');
    $uno('Documentos del SGA', 'SELECT COUNT(*) FROM sga_documento');
    $grupo('  versiones', 'SELECT estado, COUNT(*) FROM sga_version GROUP BY estado ORDER BY estado');
    $grupo('No conformidades', 'SELECT estado, COUNT(*) FROM sga_nc GROUP BY estado ORDER BY estado');
    $uno('Plantas de disposición', 'SELECT COUNT(*) FROM amb_planta');
    $grupo('Descargas', 'SELECT estado, COUNT(*) FROM amb_disposicion GROUP BY estado ORDER BY estado');
    $uno('Unidades de GPS', 'SELECT COUNT(*) FROM gps_unidad');
    $uno('Posiciones de GPS', 'SELECT COUNT(*) FROM gps_posicion');
    $grupo('Fotos de remitos en papel', 'SELECT estado, COUNT(*) FROM ocr_remito GROUP BY estado ORDER BY estado');
    $uno('Remitos en papel cargados', 'SELECT COUNT(*) FROM remito_papel');
    $grupo('Marcas de la siembra', "SELECT CASE WHEN accion LIKE 'campo:%' THEN 'días de campo' WHEN accion LIKE 'oficina:%' THEN 'días de oficina'
                                                WHEN accion = 'completa' THEN 'completa' WHEN accion = 'inicio' THEN 'inicio' ELSE 'fases' END AS m, COUNT(*)
                                      FROM auditoria WHERE entidad = 'siembra' GROUP BY m ORDER BY m");
}

// ===========================================================================
// Con firma o sin firma. Tiene que ser explícito cuando hay con qué firmar: un
// mes sembrado a medias (unos remitos certificados y otros no, sin que nadie lo
// haya decidido) es peor que cualquiera de las dos opciones.
// ===========================================================================
function resolverFirma(): void
{
    $o = Siembra::$opc;
    $puede = Firma::alg() !== 'ninguna';
    $archivo = (string) Config::get('firma.clave_privada', Config::priv() . '/firma_ed25519.key');
    $hayClave = $archivo !== '' && is_file($archivo);

    if ($o['con-firma'] === true && $o['sin-firma'] === true) Siembra::fallar('--con-firma y --sin-firma se excluyen.');
    if ($o['con-firma'] === true) {
        if (!$puede) {
            Siembra::fallar($hayClave
                ? 'La instalación tiene clave de firma, pero este PHP de consola no tiene la extensión sodium. Corré con: php -d extension=sodium …'
                : 'No hay con qué firmar: falta la clave (la genera el instalador cuando el PHP del sitio tiene sodium). Sin ella se siembra con --sin-firma.');
        }
        Siembra::$conFirma = true;
    } elseif ($o['sin-firma'] === true) {
        Siembra::$conFirma = false;
    } elseif ($puede) {
        Siembra::fallar('Esta instalación puede firmar remitos. Hay que decir cómo sembrar: --con-firma (con certificación y facturación) o --sin-firma (hasta el remito).');
    } elseif ($hayClave) {
        Siembra::fallar('La instalación tiene clave de firma, pero este PHP de consola no tiene sodium. Con «php -d extension=sodium … --con-firma» se siembra completo; con --sin-firma, hasta el remito.');
    } else {
        Siembra::$conFirma = false;
    }

    // Una corrida reanudada sigue como empezó.
    $inicio = Db::col("SELECT contenido FROM auditoria WHERE entidad = 'siembra' AND accion = 'inicio' ORDER BY id LIMIT 1");
    if ($inicio !== null) {
        $antes = (bool) (json_decode((string) $inicio, true)['datos']['con_firma'] ?? false);
        if ($antes !== Siembra::$conFirma) {
            Siembra::fallar('La siembra que quedó a medias empezó ' . ($antes ? 'con' : 'sin') . ' firma. Hay que retomarla igual: ' . ($antes ? '--con-firma' : '--sin-firma') . '.');
        }
    }
}

// ===========================================================================
// Segundo prevuelo: que la siembra entre sin pisar ni chocar con nada.
// ===========================================================================
function prevueloDeSiembra(array $fechas): void
{
    if (Siembra::hecha('completa')) {
        Siembra::fallar('Esta instalación ya está sembrada (--informe muestra lo que tiene). Para sembrar de nuevo hay que reiniciar el preprod: docs/deploy/PREPROD.md.');
    }
    $reanudando = (int) Db::col("SELECT COUNT(*) FROM auditoria WHERE entidad = 'siembra'") > 0;
    if ($reanudando && Siembra::$opc['reanudar'] !== true) Siembra::fallar('Hay una siembra que quedó a medias. Para retomarla: --reanudar.');
    if (is_string(Siembra::$opc['clave']) && (mb_strlen(Siembra::$opc['clave']) < Usuarios::CLAVE_MINIMA || trim(Siembra::$opc['clave']) !== Siembra::$opc['clave'])) {
        Siembra::fallar('--clave tiene que tener ' . Usuarios::CLAVE_MINIMA . ' caracteres o más, sin espacios en los bordes.');
    }

    // Una instalación que ya se está usando no se siembra.
    if (!$reanudando) {
        $trabajadas = (int) Db::col("SELECT COUNT(*) FROM jornada WHERE estado IN ('en_curso', 'cerrada', 'cerrada_confirmada')");
        if ($trabajadas > (int) Siembra::$opc['max-cerradas']) {
            Siembra::fallar("La instalación ya tiene $trabajadas jornadas trabajadas. No se siembra sobre una instalación en uso (el tope es --max-cerradas).");
        }
    }
    $ocupadas = [];
    foreach ($fechas as $f) {
        if (Siembra::hecha('campo:' . $f)) continue;
        $j = Db::una(
            "SELECT j.estado, j.chofer_id,
                    (SELECT COUNT(*) FROM parada_ejecucion p WHERE p.jornada_id = j.id AND (p.estado <> 'planificada' OR p.flujo <> 'planificado')) AS tocadas
               FROM jornada j WHERE j.fecha = :f",
            [':f' => $f]
        );
        if ($j !== null && ($j['estado'] !== 'planificada' || $j['chofer_id'] !== null || (int) $j['tocadas'] > 0)) $ocupadas[] = $f;
    }
    if ($ocupadas) Siembra::fallar('Estas fechas ya tienen trabajo cargado, y no se pisa: ' . implode(', ', $ocupadas) . '.');

    // Lo que se va a crear, que no exista ya. Todo junto: se arregla de una vez.
    $choca = [];
    $hay = static fn(string $sql, array $p = []): bool => Db::col($sql, $p) !== null;
    if (!Siembra::hecha('fase:F01')) {
        if ($hay('SELECT id FROM usuario WHERE email = :e', [':e' => Cat::OFICINA['email']])) $choca[] = 'el usuario ' . Cat::OFICINA['email'];
        foreach (array_merge([Cat::OFICINA], Cat::CHOFERES) as $u) {
            if ($hay('SELECT id FROM usuario WHERE legajo = :l', [':l' => $u['legajo']])) $choca[] = 'un usuario con legajo ' . $u['legajo'];
        }
    }
    if (!Siembra::hecha('fase:F02')) {
        foreach (array_merge([Cat::OFICINA], Cat::CHOFERES, Cat::OTRAS_PERSONAS) as $p) {
            if ($hay('SELECT id FROM persona WHERE dni = :d OR legajo = :l', [':d' => $p['dni'], ':l' => $p['legajo']])) $choca[] = 'la persona ' . $p['nombre'];
        }
        foreach (array_keys(Cat::VEHICULOS) as $patente) {
            if ($hay('SELECT id FROM vehiculo WHERE patente = :p', [':p' => $patente])) $choca[] = 'el vehículo ' . $patente;
        }
        if ($hay("SELECT id FROM activo WHERE identificador LIKE 'B-%' LIMIT 1")) $choca[] = 'baños con identificador B-…';
        foreach (array_keys(Cat::CUADRILLAS) as $nombre) {
            if ($hay('SELECT id FROM cuadrilla WHERE nombre = :n', [':n' => $nombre])) $choca[] = 'la cuadrilla ' . $nombre;
        }
    }
    if (!Siembra::hecha('fase:F08') && $hay('SELECT id FROM usuario WHERE email LIKE :e LIMIT 1', [':e' => Cat::PORTAL])) $choca[] = 'accesos al portal ' . Cat::PORTAL;
    if (!Siembra::hecha('fase:F13')) {
        foreach (Cat::DOCUMENTOS as $codigo) {
            if ($hay('SELECT id FROM sga_documento WHERE codigo = :c', [':c' => $codigo])) $choca[] = 'el documento ' . $codigo;
        }
    }
    if (!Siembra::hecha('fase:F14')) {
        foreach (Cat::PLANTAS as $nombre) {
            if ($hay('SELECT id FROM amb_planta WHERE nombre = :n', [':n' => $nombre])) $choca[] = 'la planta ' . $nombre;
        }
    }
    if (!$reanudando && $hay('SELECT id FROM gps_unidad WHERE wialon_id BETWEEN :a AND :b LIMIT 1', [':a' => Cat::WIALON_SIMULADO, ':b' => Cat::WIALON_SIMULADO + 9])) {
        $choca[] = 'unidades de GPS simuladas';
    }
    if (!$hay('SELECT id FROM vehiculo WHERE patente = :p', [':p' => Cat::VEHICULO_SEED])) $choca[] = '(falta) el vehículo ' . Cat::VEHICULO_SEED . ' de la instalación';
    if ($choca) Siembra::fallar('Ya existen en esta instalación (o faltan) cosas que la siembra necesita crear: ' . implode('; ', $choca) . '.');

    // Dónde van los archivos.
    foreach (['evidencias', 'documentos'] as $ruta) {
        $dir = (string) Config::get('rutas.' . $ruta, Config::priv() . '/' . $ruta);
        if (!is_dir($dir)) @mkdir($dir, 0750, true);
        if (!is_dir($dir) || !is_writable($dir)) Siembra::fallar("No se puede escribir en $dir (rutas.$ruta).");
    }
}

// ===========================================================================
// F18 · Cierre: lo sembrado tiene que pasar los mismos controles que lo real
// ===========================================================================
function controles(): array
{
    $problemas = [];
    $a = Auditoria::verificarCadena();
    if ($a['problemas']) $problemas[] = 'cadena de auditoría: ' . count($a['problemas']) . ' problemas';
    $c = Certificacion::verificarCadena();
    if ($c['problemas']) $problemas[] = 'cadena de remitos: ' . count($c['problemas']) . ' problemas';
    foreach (Numerador::auditar() as $s) {
        if ($s['huecos'] || $s['repetidos'] > 0 || !$s['contador_coherente']) {
            $problemas[] = 'numeración ' . $s['tipo'] . '-' . $s['serie'] . ': ' . count($s['huecos']) . ' huecos, ' . $s['repetidos'] . ' repetidos'
                         . ($s['contador_coherente'] ? '' : ', contador desfasado');
        }
    }
    foreach (['recursos' => Recursos::verificar(), 'asignaciones' => Asignacion::verificar(), 'facturación' => Facturacion::verificar()] as $que => $lista) {
        if ($lista) $problemas[] = $que . ': ' . implode(', ', array_map(static fn(array $p): string => (string) ($p['codigo'] ?? '?'), $lista));
    }
    return ['problemas' => $problemas, 'auditoria' => (int) $a['eslabones'], 'remitos' => (int) ($c['remitos'] ?? 0), 'firmados' => (int) ($c['firmados'] ?? 0)];
}

/** La contraseña de los usuarios de oficina y del portal que se sembraron. Se muestra una vez. */
function fijarClaves(): string
{
    $clave = Siembra::$opc['clave'];
    if (!is_string($clave)) {
        // Sin letras que se confundan al dictarla, como las que genera la plataforma.
        $alfabeto = 'abcdefghjkmnpqrstuvwxyz23456789';
        $grupo = static function () use ($alfabeto): string {
            $s = '';
            for ($i = 0; $i < 4; $i++) $s .= $alfabeto[random_int(0, strlen($alfabeto) - 1)];
            return $s;
        };
        $clave = 'Prueba-' . $grupo() . '-' . $grupo() . '-' . $grupo();
    }
    // BCRYPT y no Argon2: el PHP del sitio puede no tener Argon2 aunque el de
    // la consola sí, y una contraseña que la web no sabe verificar no sirve.
    $hash = password_hash($clave, PASSWORD_BCRYPT);
    $ids = array_map('intval', array_column(Db::todas(
        "SELECT id FROM usuario WHERE email = :o OR (rol = 'cliente' AND email LIKE :p)",
        [':o' => Cat::OFICINA['email'], ':p' => Cat::PORTAL]
    ), 'id'));
    Siembra::como(Siembra::$admin, 'admin');
    Db::tx(static function () use ($ids, $hash): void {
        foreach ($ids as $id) {
            Db::q('UPDATE usuario SET pass_hash = :h WHERE id = :i', [':h' => $hash, ':i' => $id]);
            Hash::auditar('usuario', $id, 'clave_regenerada', ['por' => Siembra::$admin, 'siembra' => true]);
        }
    });
    return $clave;
}

// ===========================================================================
// Principal
// ===========================================================================
$datos = prevuelo();
Siembra::decir('Instalación: ' . $datos['url'] . ' · base ' . $datos['base'] . ' · API ' . Http::$build . ' en ' . $api);
Siembra::decir('PHP ' . PHP_VERSION . ' · firma de remitos: ' . Firma::alg());

if ($opc['informe'] === true) {
    Siembra::decir();
    informe();
    exit(0);
}

// Se puede correr sola y las veces que haga falta, también después de sembrar:
// Wialon suele conectarse más tarde que el resto.
if ($opc['enlazar-flota'] === true) {
    Siembra::como(Siembra::$admin, 'admin');
    $r = Db::txReintentable(static function (): array {
        $r = enlazarFlota(Siembra::$admin);
        Hash::auditar('siembra', null, 'flota', $r);
        return $r;
    });
    Siembra::decir();
    Siembra::decir('Unidades de Wialon enlazadas a su vehículo: ' . $r['enlazadas'] . '. Con un nombre que no es una patente: ' . $r['con un nombre que no es una patente'] . '.');
    exit(0);
}

// La ventana: las cuatro semanas anteriores a hoy, de lunes a sábado.
$fechas = [];
for ($d = -28; $d <= -1; $d++) {
    if (Siembra::diaSemana(Siembra::hoy($d)) !== 7) $fechas[] = Siembra::hoy($d);
}
$conGpsDesde = max(0, count($fechas) - max(0, (int) $opc['gps-jornadas']));

resolverFirma();
prevueloDeSiembra($fechas);

if ($opc['simular'] === true) {
    Siembra::decir();
    Siembra::decir('Se puede sembrar. Esto es lo que haría (no se escribió nada):');
    Siembra::decir('  · ' . count($fechas) . ' jornadas, del ' . $fechas[0] . ' al ' . end($fechas) . ', ' . (count($fechas) - $conGpsDesde) . ' con rastro de GPS simulado');
    Siembra::decir('  · circuito de oficina ' . (Siembra::$conFirma ? 'completo: verificación, remito, certificación y facturación'
                                                                  : 'hasta el remito: sin firma no hay certificación ni facturación'));
    Siembra::decir('  · 1 usuario de coordinación, 3 choferes con código para activar un teléfono y 2 accesos al portal');
    Siembra::decir('  · personal, vehículos, ' . Cat::BANOS . ' baños, cuadrillas, asignaciones y una campaña');
    Siembra::decir('  · clientes con datos fiscales de prueba, tarifas, documentos del SGA, descargas, no conformidades y remitos en papel');
    if (!function_exists('imagecreatetruecolor')) Siembra::decir('  · AVISO: este PHP no tiene GD: las fotos de muestra no se van a poder abrir.');
    exit(0);
}

Siembra::tomarLock();
if ($opc['mantenimiento'] === true) Siembra::mantenimiento(true);
$empezo = microtime(true);

try {
    if (!Siembra::hecha('inicio')) {
        Siembra::como(Siembra::$admin, 'admin');
        Hash::auditar('siembra', null, 'inicio', ['con_firma' => Siembra::$conFirma, 'desde' => $fechas[0], 'hasta' => end($fechas), 'api' => Http::$build]);
    }

    Siembra::decir();
    Siembra::decir('Usuarios y recursos');
    Siembra::fase('fase:F01', 'usuarios', 'f01Usuarios');
    Siembra::fase('fase:F02', 'personal, vehículos y baños', 'f02Recursos');

    Siembra::decir('El campo, día por día');
    foreach ($fechas as $i => $f) {
        Siembra::fase('campo:' . $f, $f, static fn(): array => sembrarCampo($f, $i, $i >= $conGpsDesde));
    }

    Siembra::decir('La oficina, día por día');
    foreach ($fechas as $i => $f) {
        $desdeElFinal = count($fechas) - 1 - $i;
        Siembra::fase('oficina:' . $f, $f, static fn(): array => sembrarOficina($f, $i, $desdeElFinal));
    }

    Siembra::decir('Clientes, tarifas y facturación');
    Siembra::fase('fase:F08', 'clientes', 'f08Clientes');
    Siembra::fase('fase:F09', 'tarifas', 'f09Tarifas');
    if (Siembra::hecha('fase:F10')) {
        Siembra::decir('  ·  facturación: ya estaba');
    } else {
        $r = f10Facturacion();
        Hash::auditar('siembra', null, 'fase:F10', $r);
        $partes = [];
        foreach ($r as $k => $v) $partes[] = "$k $v";
        Siembra::decir('  ok facturación: ' . implode(', ', $partes));
    }

    Siembra::decir('Planificación, equipos y sistema de gestión');
    Siembra::fase('fase:F17', 'hoy y mañana', 'f17HoyYManana');
    Siembra::fase('fase:F11', 'asignaciones', 'f11Asignacion');
    Siembra::fase('fase:F12', 'movimientos de equipos', 'f12Equipos');
    Siembra::fase('fase:F13', 'documentos del SGA', 'f13Sga');
    Siembra::fase('fase:F14', 'plantas y descargas', 'f14Ambiental');
    Siembra::fase('fase:F15', 'no conformidades', 'f15NoConformidades');
    Siembra::fase('fase:F16', 'remitos en papel', 'f16Papel');

    $control = controles();
    $clave = fijarClaves();
    Siembra::como(Siembra::$admin, 'admin');
    Hash::auditar('siembra', null, 'completa', ['con_firma' => Siembra::$conFirma, 'jornadas' => count($fechas), 'problemas' => count($control['problemas'])]);
} catch (Throwable $e) {
    Siembra::decir();
    fwrite(STDERR, 'La siembra se cortó: ' . $e::class . ($e instanceof ErrorApi ? ' ' . $e->codigo : '') . ': ' . $e->getMessage() . PHP_EOL);
    if ($e instanceof ErrorApi && $e->campos) fwrite(STDERR, '  ' . json_encode($e->campos, JSON_UNESCAPED_UNICODE) . PHP_EOL);
    fwrite(STDERR, '  en ' . basename($e->getFile()) . ':' . $e->getLine() . PHP_EOL);
    foreach (array_slice($e->getTrace(), 0, 6) as $t) {
        fwrite(STDERR, '    ' . (isset($t['class']) ? $t['class'] . '::' : '') . ($t['function'] ?? '?') . (isset($t['file']) ? '  ' . basename($t['file']) . ':' . ($t['line'] ?? '?') : '') . PHP_EOL);
    }
    fwrite(STDERR, 'La fase que estaba corriendo se deshizo; las anteriores quedaron. Para seguir desde ahí: --reanudar.' . PHP_EOL);
    exit(2);
}

// ---------------------------------------------------------------------------
// Lo que hace falta para entrar. Se imprime UNA vez: la contraseña no queda
// guardada en ningún lado (sólo su hash).
// ---------------------------------------------------------------------------
$url = rtrim($datos['url'], '/');
Siembra::decir();
Siembra::decir(sprintf('Sembrado en %.0f segundos.', microtime(true) - $empezo));
Siembra::decir('Controles: ' . ($control['problemas'] ? 'CON PROBLEMAS: ' . implode(' | ', $control['problemas'])
    : 'cadena de auditoría (' . $control['auditoria'] . ' eslabones), cadena de remitos (' . $control['remitos'] . ' remitos, ' . $control['firmados']
      . ' firmados), numeración, recursos, asignaciones y facturación: sin problemas'));
if (!Siembra::$conFirma) Siembra::decir('Sin firma: los remitos salieron sin certificar y la facturación quedó vacía (sólo se factura lo certificado).');
Siembra::decir();
Siembra::decir('PARA ENTRAR  ' . $url . '/app/');
Siembra::decir('  Contraseña de los usuarios de prueba: ' . $clave);
Siembra::decir('  Oficina (coordinación)   ' . Cat::OFICINA['email']);
foreach (Db::todas("SELECT u.email, c.nombre FROM usuario u JOIN cliente c ON c.id = u.cliente_id WHERE u.rol = 'cliente' AND u.email LIKE :p ORDER BY u.email", [':p' => Cat::PORTAL]) as $u) {
    Siembra::decir('  Portal del cliente       ' . $u['email'] . '   (' . $u['nombre'] . ')');
}
Siembra::decir('  Administración           el usuario que se creó al instalar: no se tocó');
Siembra::decir();
Siembra::decir('PARA ACTIVAR UN TELÉFONO  (cada código sirve una vez y vale 30 días)');
foreach (Db::todas("SELECT u.nombre, u.legajo, ce.codigo FROM codigo_enrolamiento ce JOIN usuario u ON u.id = ce.usuario_id
                     WHERE ce.usado_utc IS NULL AND ce.expira_utc > UTC_TIMESTAMP() ORDER BY u.legajo") as $c) {
    Siembra::decir('  ' . Siembra::columna((string) $c['nombre'], 16) . ' ' . Siembra::columna((string) $c['legajo'], 6) . ' ' . $c['codigo']);
}
exit($control['problemas'] ? 3 : 0);
