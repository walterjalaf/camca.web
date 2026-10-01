<?php
declare(strict_types=1);

/**
 * Mantenimiento del PREPROD desde la consola del servidor.
 *
 * El preprod (preprod.camcasoluciones.com.ar) lo instala el instalador web,
 * igual que producción, y después hay que tocarle lo que el instalador no
 * pregunta: que los mails no salgan, la serie de la numeración, la leyenda de
 * los remitos y el token de Wialon. Editar config.php a mano por SSH es como se
 * cuela una coma de más; esto lo reescribe con var_export, igual que el
 * instalador, y relee lo escrito antes de reemplazar el archivo.
 *
 * SÓLO actúa sobre un camca_priv de preprod (…/domains/preprod.<dominio>/camca_priv)
 * o del ensayo local (…/camca_preprod_local/camca_priv). Sobre el de producción
 * se niega siempre: no hay bandera que lo habilite.
 *
 * Es autónomo a propósito (no carga el bootstrap de la API): tiene que poder
 * correr con la API en mantenimiento, que es justo cuando hace falta.
 *
 * Uso (en el servidor, con el PHP 8.3 de la consola):
 *   php preprod_admin.php config-ver
 *   php preprod_admin.php config-set mail.modo=archivo numeracion.serie=P
 *   php preprod_admin.php config-set wialon.token=@/ruta/al/archivo     lo lee y BORRA el archivo
 *   php preprod_admin.php config-copiar --desde=/ruta/config.prev.php wialon mail
 *   echo "SELECT …" | php preprod_admin.php sql
 *   echo "UPDATE …" | php preprod_admin.php sql --escribir
 *   php preprod_admin.php salud
 *   php preprod_admin.php reset --confirmo=<nombre de la base>
 *
 * El camca_priv sale de --priv=RUTA, de CAMCA_PRIV o, si no, de
 * ~/domains/preprod.camcasoluciones.com.ar/camca_priv.
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }

// Lo que config-set puede tocar sin --forzar. Lo demás (db, pepper_pin, rutas,
// health_token, firma) lo escribió el instalador y cambiarlo rompe la
// instalación: los PIN dejan de validar, la API pierde la base.
const SECCIONES_EDITABLES = ['wialon', 'mail', 'numeracion', 'remito', 'ancla', 'ocr', 'red', 'backup', 'mapa'];

function decir(string $msg = ''): void { fwrite(STDOUT, $msg . PHP_EOL); }

function fallar(string $msg, int $codigo = 1): never
{
    fwrite(STDERR, 'ERROR: ' . $msg . PHP_EOL);
    exit($codigo);
}

function barras(string $ruta): string { return rtrim(str_replace('\\', '/', $ruta), '/'); }

/** ¿$ruta está dentro de $raiz? En Windows el sistema de archivos no distingue mayúsculas. */
function dentroDe(string $ruta, string $raiz): bool
{
    $r = barras($ruta) . '/';
    $z = barras($raiz) . '/';
    if (PHP_OS_FAMILY === 'Windows') { $r = strtolower($r); $z = strtolower($z); }
    return str_starts_with($r, $z);
}

function cargarConfig(string $archivo): array
{
    if (!is_file($archivo)) fallar('No hay config.php en ' . dirname($archivo) . ' (¿falta instalar?).');
    $c = require $archivo;
    if (!is_array($c)) fallar('config.php no devolvió un array.');
    return $c;
}

/**
 * Segunda guarda, por contenido: la ruta dice «preprod», pero lo que manda es
 * adónde apunta la configuración. Un camca_priv de preprod cuyas rutas o cuya
 * dirección pública son las de producción es una instalación mal aislada.
 */
function comprobarQueEsPreprod(array $c, string $priv): void
{
    $host = strtolower((string) parse_url((string) ($c['sitio']['url_publica'] ?? ''), PHP_URL_HOST));
    if (in_array($host, ['camcasoluciones.com.ar', 'www.camcasoluciones.com.ar'], true)) {
        fallar("Esta configuración es la de PRODUCCIÓN ($host). No se toca.");
    }
    foreach ((array) ($c['rutas'] ?? []) as $nombre => $ruta) {
        if (!dentroDe((string) $ruta, $priv)) {
            fallar("rutas.$nombre apunta fuera de este camca_priv (" . barras((string) $ruta) . '): no es una instalación aislada.');
        }
    }
}

function esSecreta(string $ruta): bool
{
    // Son rutas de archivo o claves PÚBLICAS: sirve verlas.
    foreach (['firma.clave_privada', 'firma.claves_publicas', 'backup.clave_publica_pem'] as $visible) {
        if ($ruta === $visible || str_starts_with($ruta, $visible . '.')) return false;
    }
    $ultima = substr($ruta, (int) strrpos('.' . $ruta, '.'));
    return (bool) preg_match('/clave|token|pepper|api_key|secret|password/i', $ultima);
}

function mostrar(array $nodo, string $prefijo = ''): void
{
    foreach ($nodo as $k => $v) {
        $ruta = $prefijo === '' ? (string) $k : $prefijo . '.' . $k;
        if (is_array($v) && $v !== [] && !array_is_list($v)) { mostrar($v, $ruta); continue; }
        if (esSecreta($ruta)) {
            $largo = strlen(is_scalar($v) ? (string) $v : (string) json_encode($v));
            $txt = ($v === '' || $v === null || $v === []) ? '(vacío)' : "(definido, $largo caracteres)";
        } else {
            $txt = is_string($v) ? $v : (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        decir(str_pad($ruta, 26) . ' ' . $txt);
    }
}

function valorDe(string $crudo): mixed
{
    if (str_starts_with($crudo, '@')) {
        $ruta = substr($crudo, 1);
        if (!is_file($ruta)) fallar("No existe el archivo $ruta.");
        $v = trim((string) (file($ruta, FILE_IGNORE_NEW_LINES)[0] ?? ''));
        // El archivo existía sólo para que el secreto no pasara por la línea de
        // comandos (queda en el historial y en la lista de procesos).
        if (!@unlink($ruta)) fwrite(STDERR, "Aviso: no se pudo borrar $ruta. Borralo a mano." . PHP_EOL);
        if ($v === '') fallar("El archivo $ruta estaba vacío.");
        return $v;
    }
    $json = str_starts_with($crudo, 'json:') ? substr($crudo, 5) : ($crudo !== '' && ($crudo[0] === '[' || $crudo[0] === '{') ? $crudo : null);
    if ($json === null) return $crudo;
    try {
        return json_decode($json, true, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        fallar('JSON inválido en «' . $crudo . '»: ' . $e->getMessage());
    }
}

function asignar(array &$c, string $ruta, mixed $valor): void
{
    $partes = explode('.', $ruta);
    $nodo = &$c;
    foreach ($partes as $i => $p) {
        if ($p === '') fallar("Clave inválida: «{$ruta}».");
        if ($i === count($partes) - 1) { $nodo[$p] = $valor; return; }
        if (!isset($nodo[$p]) || !is_array($nodo[$p])) $nodo[$p] = [];
        $nodo = &$nodo[$p];
    }
}

function escribirConfig(string $archivo, array $c): void
{
    if (!@copy($archivo, $archivo . '.prev')) fallar('No se pudo guardar la copia ' . $archivo . '.prev.');
    @chmod($archivo . '.prev', 0600);

    $tmp = $archivo . '.' . bin2hex(random_bytes(4)) . '.tmp';
    $php = "<?php\n// Generado por el instalador y editado con tools/preprod_admin.php el " . gmdate('Y-m-d H:i') . " UTC.\nreturn "
         . var_export($c, true) . ";\n";
    if (file_put_contents($tmp, $php) === false) fallar("No se pudo escribir $tmp.");
    @chmod($tmp, 0600);

    // Lo escrito tiene que leerse igual que lo que se quiso guardar. Si no, se
    // deja el archivo anterior: una API sin config.php es un preprod caído.
    $leido = (static fn(string $f): mixed => require $f)($tmp);
    if ($leido !== $c) { @unlink($tmp); fallar('La configuración escrita no se lee igual que la que se quiso guardar. No se cambió nada.'); }
    if (!rename($tmp, $archivo)) { @unlink($tmp); fallar("No se pudo reemplazar $archivo."); }
    if (function_exists('opcache_invalidate')) @opcache_invalidate($archivo, true);
}

function conectar(array $c): PDO
{
    $d = $c['db'] ?? null;
    if (!is_array($d)) fallar('config.php no tiene los datos de la base.');
    try {
        $pdo = new PDO('mysql:host=' . $d['host'] . ';dbname=' . $d['nombre'] . ';charset=utf8mb4', (string) $d['usuario'], (string) $d['clave'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
            PDO::ATTR_TIMEOUT => 10,
        ]);
    } catch (PDOException) {
        // Sin el mensaje de PDO: trae el usuario y el host.
        fallar('No se pudo entrar a la base con los datos de config.php.');
    }
    $pdo->exec("SET time_zone = '+00:00'");
    return $pdo;
}

/** Borra el contenido de una carpeta de camca_priv, sin salirse de ella. */
function vaciar(string $dir, string $priv): int
{
    if (!is_dir($dir)) return 0;
    $n = 0;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $p = $f->getPathname();
        if (!dentroDe($p, $priv)) fallar('Ruta fuera de ' . $priv . ': ' . barras($p));
        if ($f->isLink() || $f->isFile()) { if (@unlink($p)) $n++; } else @rmdir($p);
    }
    return $n;
}

// ---------------------------------------------------------------------------
// Argumentos
// ---------------------------------------------------------------------------
$opciones = [];
$posicionales = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z][a-z-]*)(?:=(.*))?$/s', $a, $m)) $opciones[$m[1]] = $m[2] ?? true;
    else $posicionales[] = $a;
}
$comando = array_shift($posicionales) ?? '';

if ($comando === '' || $comando === 'ayuda' || isset($opciones['ayuda'])) {
    decir('Uso: php preprod_admin.php <config-ver | config-set clave=valor… | config-copiar --desde=ARCHIVO sección… | sql [--escribir] | salud | reset --confirmo=BASE>');
    decir('     [--priv=RUTA]   (por defecto CAMCA_PRIV o ~/domains/preprod.camcasoluciones.com.ar/camca_priv)');
    exit($comando === '' ? 1 : 0);
}

// ---------------------------------------------------------------------------
// Qué instalación. Primera guarda: por la ruta.
// ---------------------------------------------------------------------------
$pedido = is_string($opciones['priv'] ?? null) ? $opciones['priv']
        : (getenv('CAMCA_PRIV') ?: ((getenv('HOME') ?: '') . '/domains/preprod.camcasoluciones.com.ar/camca_priv'));
$real = realpath($pedido);
if ($real === false || !is_dir($real)) fallar("No existe la carpeta privada: $pedido");
$priv = barras($real);
if (!preg_match('#/(domains/preprod\.[^/]+|camca_preprod_local)/camca_priv$#', $priv)) {
    fallar("$priv no es un camca_priv de preprod ni del ensayo local. Esta herramienta no toca ninguna otra instalación.");
}
$archivo = $priv . '/config.php';
$config = cargarConfig($archivo);
comprobarQueEsPreprod($config, $priv);

switch ($comando) {
    // -----------------------------------------------------------------------
    case 'config-ver':
        decir("# $archivo");
        mostrar($config);
        break;

    // -----------------------------------------------------------------------
    case 'config-set':
        if ($posicionales === []) fallar('Falta al menos un clave=valor.');
        $cambios = [];
        foreach ($posicionales as $par) {
            $igual = strpos($par, '=');
            if ($igual === false || $igual === 0) fallar("Se esperaba clave=valor y llegó «{$par}».");
            $clave = substr($par, 0, $igual);
            $seccion = explode('.', $clave)[0];
            if (!in_array($seccion, SECCIONES_EDITABLES, true) && !isset($opciones['forzar'])) {
                fallar("«{$seccion}» lo escribió el instalador y cambiarlo rompe la instalación. Editables: " . implode(', ', SECCIONES_EDITABLES) . '. (Con --forzar se cambia igual.)');
            }
            $valor = valorDe(substr($par, $igual + 1));
            asignar($config, $clave, $valor);
            $cambios[] = $clave;
        }
        escribirConfig($archivo, $config);
        decir('Guardado. La versión anterior quedó en config.php.prev.');
        foreach ($cambios as $clave) {
            $v = $config;
            foreach (explode('.', $clave) as $p) $v = $v[$p];
            decir('  ' . $clave . ' = ' . (esSecreta($clave) ? '(definido, ' . strlen(is_scalar($v) ? (string) $v : (string) json_encode($v)) . ' caracteres)'
                : (is_string($v) ? $v : (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))));
        }
        break;

    // -----------------------------------------------------------------------
    case 'config-copiar':
        // Después de un reset, reinstalar deja la configuración de fábrica:
        // esto repone desde la copia las secciones que se habían ajustado.
        $desde = is_string($opciones['desde'] ?? null) ? $opciones['desde'] : '';
        if ($desde === '' || !is_file($desde)) fallar('Falta --desde=ARCHIVO con la configuración de la que se copia.');
        if ($posicionales === []) fallar('Faltan las secciones a copiar (por ejemplo: wialon mail numeracion remito ancla).');
        $origen = require $desde;
        if (!is_array($origen)) fallar("$desde no devolvió un array.");
        foreach ($posicionales as $seccion) {
            if (!in_array($seccion, SECCIONES_EDITABLES, true)) fallar("«{$seccion}» no se copia: sólo " . implode(', ', SECCIONES_EDITABLES) . '.');
            if (!array_key_exists($seccion, $origen)) { decir("  $seccion: no estaba en la copia, se deja como está."); continue; }
            $config[$seccion] = $origen[$seccion];
            decir("  $seccion: copiada.");
        }
        escribirConfig($archivo, $config);
        decir('Guardado.');
        break;

    // -----------------------------------------------------------------------
    case 'sql':
        $sql = rtrim(trim((string) stream_get_contents(STDIN)), ';');
        if ($sql === '') fallar('No llegó ninguna consulta por la entrada estándar.');
        if (preg_match('/;\s*\S/', $sql)) fallar('Una sentencia por vez.');
        $lectura = (bool) preg_match('/^\s*(SELECT|SHOW|DESCRIBE|DESC|EXPLAIN)\b/i', $sql);
        if (!$lectura && !isset($opciones['escribir'])) fallar('Sin --escribir sólo se aceptan SELECT, SHOW, DESCRIBE y EXPLAIN.');
        $pdo = conectar($config);
        try {
            $st = $pdo->query($sql);
        } catch (PDOException $e) {
            fallar('La base rechazó la consulta: ' . $e->getMessage());
        }
        if ($st->columnCount() === 0) {
            decir($st->rowCount() . ' fila(s) afectada(s).');
            break;
        }
        // Lo que sale por acá termina en una terminal o en un log: las columnas
        // que son secretos (la sesión de Wialon, los hashes) no se muestran.
        $oculta = static fn(string $col): bool => !isset($GLOBALS['opciones']['crudo'])
            && (bool) preg_match('/^(sid|pass_hash|token|token_hash|secreto.*|pin_.*|verificador.*|csrf.*)$/i', $col);
        $filas = $st->fetchAll();
        $cols = [];
        for ($i = 0; $i < $st->columnCount(); $i++) $cols[] = (string) $st->getColumnMeta($i)['name'];
        decir(implode("\t", $cols));
        foreach ($filas as $f) {
            $celdas = [];
            foreach ($f as $col => $v) $celdas[] = $v === null ? 'NULL' : ($oculta((string) $col) ? '(oculto)' : str_replace(["\t", "\n", "\r"], ' ', (string) $v));
            decir(implode("\t", $celdas));
        }
        decir('(' . count($filas) . ' fila' . (count($filas) === 1 ? '' : 's') . ')');
        break;

    // -----------------------------------------------------------------------
    case 'salud':
        // El health detallado pide la cabecera con health_token: se arma acá,
        // en el servidor, para que el token no salga de la máquina.
        $url = rtrim((string) ($config['sitio']['url_publica'] ?? ''), '/') . '/api/v1/health';
        $cabecera = 'X-Camca-Health: ' . (string) ($config['health_token'] ?? '');
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => [$cabecera]]);
            $cuerpo = curl_exec($ch);
            $estado = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            curl_close($ch);
            if ($cuerpo === false) fallar("No respondió $url: $error");
        } else {
            $cuerpo = @file_get_contents($url, false, stream_context_create(['http' => ['header' => $cabecera . "\r\n", 'timeout' => 20, 'ignore_errors' => true]]));
            if ($cuerpo === false) fallar("No respondió $url.");
            $estado = (int) (preg_match('#^HTTP/\S+ (\d{3})#', (string) ($http_response_header[0] ?? ''), $m) ? $m[1] : 0);
        }
        decir("$url → HTTP $estado");
        $json = json_decode((string) $cuerpo, true);
        decir(is_array($json) ? (string) json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : substr((string) $cuerpo, 0, 500));
        exit($estado === 200 ? 0 : 1);

    // -----------------------------------------------------------------------
    case 'reset':
        // Deja el preprod como recién desplegado y sin instalar: sin tablas, sin
        // config.php, sin archivos. Después se vuelve a instalar por la web con
        // el mismo token y la misma base. El usuario de MySQL de Hostinger no
        // puede hacer DROP DATABASE, por eso se borran las tablas una por una.
        $base = (string) ($config['db']['nombre'] ?? '');
        if (($opciones['confirmo'] ?? '') !== $base) fallar("Esto borra TODO el preprod (base y archivos). Para confirmar: --confirmo=$base");
        if (!preg_match('/preprod|prueba|local|staging/i', $base)) fallar("La base «{$base}» no tiene nombre de entorno de prueba. No se borra.");

        $api = dirname($priv) . '/public_html/api';
        $centinela = is_dir($api) ? $api . '/MANTENIMIENTO' : null;
        if ($centinela !== null) file_put_contents($centinela, "Reset del preprod en curso.\n");
        try {
            $copia = barras(__DIR__) . '/config.prev.php';
            if (!@copy($archivo, $copia)) fallar("No se pudo guardar la copia de la configuración en $copia.");
            @chmod($copia, 0600);
            decir("Configuración guardada en $copia (para reponer después wialon, mail, etc. con config-copiar).");

            $pdo = conectar($config);
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
            $borradas = 0;
            foreach ($pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as [$nombre, $tipo]) {
                $pdo->exec(($tipo === 'VIEW' ? 'DROP VIEW `' : 'DROP TABLE `') . str_replace('`', '``', (string) $nombre) . '`');
                $borradas++;
            }
            $quedan = count($pdo->query('SHOW FULL TABLES')->fetchAll());
            if ($quedan > 0) fallar("Quedaron $quedan tablas sin borrar en $base. No se sigue: revisar a mano.");
            decir("Base $base: $borradas tablas borradas.");

            $archivos = 0;
            foreach (['evidencias', 'documentos', 'correo', 'logs', 'estado', 'backups'] as $sub) $archivos += vaciar($priv . '/' . $sub, $priv);
            foreach (['config.php', 'config.php.prev', 'INSTALADO', 'MIGRACION_FALLIDA'] as $f) @unlink($priv . '/' . $f);
            decir("Carpeta privada: $archivos archivos borrados; config.php e INSTALADO eliminados. La clave de firma, si había, se conserva.");
        } finally {
            if ($centinela !== null) @unlink($centinela);
        }
        decir('Listo. Ahora: reinstalar en ' . rtrim((string) ($config['sitio']['url_publica'] ?? ''), '/') . '/app/instalar/ y reponer la configuración con config-copiar.');
        decir('Los teléfonos de prueba tienen que borrar los datos del sitio: cambian la base y el pepper de los PIN.');
        break;

    default:
        fallar("No conozco el comando «{$comando}». Probá: php preprod_admin.php ayuda");
}
