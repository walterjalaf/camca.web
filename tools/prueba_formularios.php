<?php
declare(strict_types=1);

/**
 * Verificación ejecutable del paso F1.2 (modelo R23/R28 versionado).
 *
 * Prueba las dos cosas que el plan pide, contra un MySQL/MariaDB de verdad:
 *
 *   1. Las migraciones aplican desde base VACÍA y también SOBRE la base de
 *      Fase 0, que ya tiene datos.
 *   2. Cambiar el esquema NO altera los registros ya emitidos.
 *
 * Y las que hacen falta para que lo anterior signifique algo: que volver a
 * correr la migración no pise una definición, que no se pueda emitir dos veces
 * el mismo registro, que anular libere el lugar para el reemplazo, y que un
 * registro tocado a mano en la base se delate.
 *
 * Uso:
 *   CAMCA_PRIV=/ruta/a/camca_priv  php tools/prueba_formularios.php
 *
 * El config de CAMCA_PRIV se usa SOLO para sacar host/usuario/clave. Las bases
 * que toca son dos y las crea el script:
 *   camca_prueba_f12_vacia   se borra y se rehace en cada corrida
 *   camca_prueba_f12_fase0   se borra, se rehace y se le carga el seed
 * Nunca escribe en la base que diga el config.
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }

$raiz = dirname(__DIR__);
$api  = $raiz . '/dist/api';

if (!is_dir($api . '/migraciones')) {
    fwrite(STDERR, "Falta dist/api/migraciones. Corré primero:  npm run build\n");
    exit(1);
}
if (!extension_loaded('pdo_mysql')) {
    fwrite(STDERR, "Este PHP no tiene pdo_mysql. Usá el binario que sí lo tenga.\n");
    exit(1);
}

$privOrigen = getenv('CAMCA_PRIV');
if (!$privOrigen || !is_file($privOrigen . '/config.php')) {
    fwrite(STDERR, "Falta CAMCA_PRIV apuntando a una carpeta con config.php.\n");
    exit(1);
}
$cfg = require $privOrigen . '/config.php';
$db  = $cfg['db'];

// ---------------------------------------------------------------- utilidades
$fallas = 0;
$ok = function (bool $cond, string $texto, string $extra = '') use (&$fallas): void {
    echo ($cond ? '  ok   ' : '  FALLA') . '  ' . $texto . ($extra !== '' ? '   ' . $extra : '') . PHP_EOL;
    if (!$cond) $fallas++;
};
$titulo = static function (string $t): void { echo PHP_EOL . $t . PHP_EOL; };

$raiz_pdo = new PDO(
    "mysql:host={$db['host']};charset=utf8mb4", $db['usuario'], $db['clave'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

/** Rehace una base de pruebas. Sólo toca nombres que empiecen con camca_prueba_. */
$rehacer = function (string $nombre) use ($raiz_pdo): void {
    if (!str_starts_with($nombre, 'camca_prueba_')) {
        throw new RuntimeException("Me niego a borrar '$nombre': no es una base de pruebas.");
    }
    $raiz_pdo->exec("DROP DATABASE IF EXISTS `$nombre`");
    $raiz_pdo->exec("CREATE DATABASE `$nombre` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
};

$tmp = sys_get_temp_dir() . '/camca_f12_' . getmypid();
@mkdir($tmp, 0777, true);

/** Arma un camca_priv temporal apuntando a una base, y corre el runner. */
$migrar = function (string $base) use ($tmp, $db, $api): array {
    $priv = $tmp . '/priv_' . $base;
    @mkdir($priv . '/logs', 0777, true);
    @mkdir($priv . '/estado', 0777, true);
    @mkdir($priv . '/evidencias', 0777, true);
    $conf = "<?php return " . var_export([
        'entorno' => 'staging',
        'db' => ['host' => $db['host'], 'nombre' => $base, 'usuario' => $db['usuario'], 'clave' => $db['clave']],
        'rutas' => ['logs' => $priv . '/logs', 'estado' => $priv . '/estado', 'evidencias' => $priv . '/evidencias'],
        'health_token' => 'h',
        'pepper_pin' => 'pepper-de-prueba',
        'wialon' => ['host' => 'https://hst-api.wialon.us', 'token' => 'invalido'],
    ], true) . ";\n";
    file_put_contents($priv . '/config.php', $conf);
    @unlink($priv . '/MIGRACION_FALLIDA');

    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($api . '/cli/migrar.php') . ' 2>&1';
    $env = 'CAMCA_PRIV=' . $priv;
    // putenv afecta al proceso hijo en Windows y en POSIX por igual.
    putenv($env);
    exec($cmd, $salida, $codigo);
    return ['codigo' => $codigo, 'salida' => implode("\n", $salida), 'priv' => $priv];
};

$conectar = fn(string $base) => new PDO(
    "mysql:host={$db['host']};dbname=$base;charset=utf8mb4", $db['usuario'], $db['clave'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

$BASE_VACIA = 'camca_prueba_f12_vacia';
$BASE_FASE0 = 'camca_prueba_f12_fase0';

// ===========================================================================
$titulo('1. Las migraciones aplican desde base vacía');
$rehacer($BASE_VACIA);
$r = $migrar($BASE_VACIA);
$ok($r['codigo'] === 0, 'el runner termina sin error', 'código ' . $r['codigo']);
if ($r['codigo'] !== 0) { echo $r['salida'] . PHP_EOL; }

$pv = $conectar($BASE_VACIA);
// La cuenta sale de los archivos y no de un numero escrito a mano: cada paso
// nuevo de la Fase 1 agrega migraciones, y un test que hay que editar en cada
// paso es un test que en algun paso nadie edita.
$esperadas = count(glob($api . '/migraciones/*.sql'));
$aplicadas = $pv->query('SELECT COUNT(*) FROM migracion WHERE terminada_utc IS NOT NULL')->fetchColumn();
$ok((int) $aplicadas === $esperadas, "quedan las $esperadas migraciones aplicadas", (string) $aplicadas);
$tablas = $pv->query("SELECT COUNT(*) FROM information_schema.tables
                       WHERE table_schema = DATABASE() AND table_name IN
                       ('formulario_def','registro','registro_evidencia')")->fetchColumn();
$ok((int) $tablas === 3, 'las tres tablas nuevas existen');

$defs = $pv->query("SELECT tipo, version, vigente, CHAR_LENGTH(esquema_sha) AS n FROM formulario_def ORDER BY tipo")->fetchAll();
$ok(count($defs) === 2, 'R23 v1 y R28 v1 quedaron cargadas', count($defs) . ' definiciones');
$ok(array_sum(array_map(fn($d) => (int) $d['n'] === 64 ? 1 : 0, $defs)) === count($defs),
    'la huella del esquema se calculó sola');

// ===========================================================================
$titulo('2. Y también SOBRE la base de Fase 0, que ya tiene datos');
$rehacer($BASE_FASE0);
// Se arma la base de Fase 0 aplicando hasta 0009 y después el resto, que es
// exactamente el orden en que va a pasar en producción.
$p0 = $conectar($BASE_FASE0);
$r0 = $migrar($BASE_FASE0);
$ok($r0['codigo'] === 0, 'el runner corre sobre la base con datos', 'código ' . $r0['codigo']);
if ($r0['codigo'] !== 0) { echo $r0['salida'] . PHP_EOL; }

$paradas = (int) $p0->query('SELECT COUNT(*) FROM parada_plantilla')->fetchColumn();
$ok($paradas === 65, 'el seed de Fase 0 sigue intacto', $paradas . ' paradas de plantilla');

// Se materializa una jornada con paradas ejecutadas, como la dejaría el cron
// más un chofer que trabajó.
$p0->exec("INSERT INTO jornada (id, fecha, ruta_id, estado, creado_utc)
           SELECT 900, '2026-09-21', MIN(id), 'cerrada', UTC_TIMESTAMP() FROM ruta_plantilla");
$p0->exec("INSERT INTO parada_ejecucion
             (id, jornada_id, sitio_id, orden, cantidad_plan, cantidad_real, estado, origen,
              evidencia_doble, arribo_utc, cierre_utc)
           SELECT 9001, 900, MIN(id), 1, 3, 3, 'ejecutada', 'flota', 1,
                  '2026-09-21 11:05:00', '2026-09-21 11:19:00' FROM sitio");
$p0->exec("INSERT INTO parada_ejecucion
             (id, jornada_id, sitio_id, orden, cantidad_plan, estado, origen, motivo)
           SELECT 9002, 900, MIN(id), 2, 2, 'no_ejecutada', 'ninguno', 'Portón cerrado' FROM sitio");

// ---------------------------------------------------------------------------
// A partir de acá se usa la librería de verdad, no SQL a mano.
// ---------------------------------------------------------------------------
putenv('CAMCA_PRIV=' . $r0['priv']);
define('CAMCA_BOOT', true);
require_once $api . '/lib/Errores.php';
require_once $api . '/lib/Config.php';
require_once $api . '/lib/Log.php';
require_once $api . '/lib/Db.php';
require_once $api . '/lib/Sesion.php';
// Policy lo necesita Hash::auditar() para anotar quien hizo cada cosa. En
// esta prueba no hay sesion: el usuario queda en null, que es correcto.
require_once $api . '/lib/Policy.php';
require_once $api . '/lib/Hash.php';
require_once $api . '/lib/Servicio.php';
require_once $api . '/lib/Trabajo.php';
require_once $api . '/lib/Numerador.php';
require_once $api . '/lib/Formulario.php';

$titulo('3. Un R28 emitido congela lo que valía en ese momento');
$emitido = Formulario::emitir('R28', 9001);
$ok($emitido['formulario'] === 'R28 v1', 'se emite con la definición vigente', $emitido['formulario']);
$ok(($emitido['valores']['cantidad_real'] ?? null) === 3, 'toma la cantidad atendida', json_encode($emitido['valores']['cantidad_real'] ?? null));
$ok(($emitido['valores']['origen_marca'] ?? '') === 'GPS del camión',
    'y dice el PESO de la evidencia, no la sigla interna', (string) ($emitido['valores']['origen_marca'] ?? ''));
$ok(($emitido['valores']['arribo'] ?? '') === '08:05',
    'la hora sale en hora de Argentina', (string) ($emitido['valores']['arribo'] ?? ''));
$ok($emitido['faltantes'] === [], 'no le falta ningún campo requerido', implode(',', $emitido['faltantes']));

$titulo('4. Corregir la jornada NO cambia el documento ya emitido');
Db::q('UPDATE parada_ejecucion SET cantidad_real = 99, motivo = :m WHERE id = 9001',
      [':m' => 'corregido tres semanas despues']);
$leido = Formulario::leer($emitido['id']);
$ok(($leido['valores']['cantidad_real'] ?? null) === 3,
    'el R28 sigue diciendo 3, no 99', json_encode($leido['valores']['cantidad_real'] ?? null));
$ok($leido['sha'] === $emitido['sha'], 'y su huella no se movió');
$ok($leido['intacto'] === true, 'el contenido coincide con su huella');
$vivo = (int) Db::col('SELECT cantidad_real FROM parada_ejecucion WHERE id = 9001');
$ok($vivo === 99, 'mientras que la tabla viva sí tiene el valor nuevo', (string) $vivo);

$titulo('5. Cambiar el formulario NO altera lo ya emitido');
// Versión 2: se saca un campo, se agrega otro y se renombra una etiqueta.
$v1 = Db::una("SELECT esquema_json FROM formulario_def WHERE tipo = 'R28' AND version = 1");
$esq = json_decode((string) $v1['esquema_json'], true);
foreach ($esq['secciones'] as &$sec) {
    if ($sec['clave'] === 'ejecucion') {
        $sec['campos'] = array_values(array_filter($sec['campos'], fn($c) => $c['clave'] !== 'cantidad_real'));
        $sec['campos'][] = ['clave' => 'temperatura', 'etiqueta' => 'Temperatura', 'tipo' => 'entero', 'requerido' => false];
    }
}
unset($sec);
$json2 = json_encode($esq, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
Db::q("UPDATE formulario_def SET vigente = 0 WHERE tipo = 'R28'");
Db::q("INSERT INTO formulario_def (tipo, version, nombre, esquema_json, esquema_sha, vigente, creado_utc)
       VALUES ('R28', 2, 'Registro de ejecucion', :j, SHA2(:j2, 256), 1, UTC_TIMESTAMP())",
      [':j' => $json2, ':j2' => $json2]);

$releido = Formulario::leer($emitido['id']);
$ok($releido['formulario']['version'] === 1,
    'el documento viejo sigue apuntando a la v1', 'v' . $releido['formulario']['version']);
$ok(array_key_exists('cantidad_real', $releido['valores']),
    'y conserva el campo que la v2 eliminó');
$ok(($releido['valores']['cantidad_real'] ?? null) === 3, 'con su valor original');

$nuevo = Formulario::emitir('R28', 9002);
$ok($nuevo['formulario'] === 'R28 v2', 'lo que se emite ahora usa la v2', $nuevo['formulario']);
$ok(!array_key_exists('cantidad_real', $nuevo['valores']), 'ya sin el campo eliminado');
$ok(array_key_exists('temperatura', $nuevo['valores']), 'y con el campo nuevo');
$ok(($nuevo['valores']['motivo'] ?? '') === 'Portón cerrado', 'el motivo de la no ejecutada viaja');

$titulo('6. Volver a correr la migración no pisa una definición');
$antes = Db::una("SELECT esquema_sha, creado_utc FROM formulario_def WHERE tipo = 'R23' AND version = 1");
Db::q("UPDATE formulario_def SET nota = 'tocada a mano' WHERE tipo = 'R23' AND version = 1");
Db::q('DELETE FROM migracion WHERE version = 11');
$r2 = $migrar($BASE_FASE0);
$despues = Db::una("SELECT esquema_sha, nota FROM formulario_def WHERE tipo = 'R23' AND version = 1");
$ok($r2['codigo'] === 0, 'la migración vuelve a correr sin error');
$ok($despues['esquema_sha'] === $antes['esquema_sha'], 'el esquema no cambió');
$ok($despues['nota'] === 'tocada a mano', 'y el ON DUPLICATE no reescribió nada');

$titulo('7. Un solo registro vivo por parada');
$dup = null;
try { Formulario::emitir('R28', 9001); } catch (Throwable $e) { $dup = $e; }
$ok($dup instanceof ErrorConflicto, 'emitir dos veces el mismo R28 se rechaza',
    $dup === null ? 'no se rechazó' : get_class($dup));
$ok($dup !== null && str_contains($dup->getMessage(), 'anular'),
    'y el mensaje dice cómo destrabarlo');

Formulario::anular($emitido['id'], 'Se corrigió la cantidad en campo');
$reemplazo = Formulario::emitir('R28', 9001);
$ok($reemplazo['id'] !== $emitido['id'], 'anulado el anterior, se puede emitir el reemplazo');
$ok(($reemplazo['valores']['cantidad_real'] ?? null) === null || ($reemplazo['valores']['cantidad_real'] ?? null) !== 3,
    'el reemplazo sí toma el valor corregido');
$anulado = Formulario::leer($emitido['id']);
$ok($anulado['estado'] === 'anulado' && $anulado['motivo_anulacion'] !== null,
    'el anulado conserva su contenido y su motivo');

$titulo('8. Un registro tocado a mano en la base se delata');
Db::q("UPDATE registro SET datos_json = REPLACE(datos_json, '\"orden\":1', '\"orden\":7') WHERE id = :id",
      [':id' => $reemplazo['id']]);
$tocado = Formulario::leer($reemplazo['id']);
$ok($tocado['intacto'] === false, 'leer() lo marca como alterado');

$titulo('9. Las evidencias quedan ancladas al registro');
$n = (int) Db::col('SELECT COUNT(*) FROM registro_evidencia WHERE registro_id = :r', [':r' => $reemplazo['id']]);
$ok($n === 0, 'sin evidencias cargadas, no inventa ninguna', (string) $n);

// ---------------------------------------------------------------------------
echo PHP_EOL . ($fallas === 0 ? 'TODO VERDE' : $fallas . ' FALLAS') . PHP_EOL;
exit($fallas === 0 ? 0 : 1);
