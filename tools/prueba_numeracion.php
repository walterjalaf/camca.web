<?php
declare(strict_types=1);

/**
 * Verificación ejecutable del paso F1.4 (numeración correlativa sin huecos).
 *
 * Lo que el plan pide: 50 emisiones CONCURRENTES tienen que dar 50 números
 * consecutivos y únicos, y el detector de huecos tiene que existir y funcionar.
 *
 * La concurrencia es de verdad: 50 procesos PHP separados, cada uno con su
 * propia conexión, emitiendo al mismo tiempo. Un test secuencial no prueba
 * nada acá — el bug que se está persiguiendo sólo aparece cuando dos
 * transacciones leen el contador a la vez.
 *
 * Uso:
 *   CAMCA_PRIV=/ruta/a/camca_priv  php tools/prueba_numeracion.php
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }

$raiz = dirname(__DIR__);
$api  = $raiz . '/dist/api';
$privOrigen = getenv('CAMCA_PRIV');
if (!$privOrigen || !is_file($privOrigen . '/config.php')) {
    fwrite(STDERR, "Falta CAMCA_PRIV apuntando a una carpeta con config.php.\n");
    exit(1);
}
$cfg = require $privOrigen . '/config.php';
$db  = $cfg['db'];

$fallas = 0;
$ok = function (bool $cond, string $texto, string $extra = '') use (&$fallas): void {
    echo ($cond ? '  ok   ' : '  FALLA') . '  ' . $texto . ($extra !== '' ? '   ' . $extra : '') . PHP_EOL;
    if (!$cond) $fallas++;
};
$titulo = static function (string $t): void { echo PHP_EOL . $t . PHP_EOL; };

$BASE = 'camca_prueba_f14';
$raizPdo = new PDO("mysql:host={$db['host']};charset=utf8mb4", $db['usuario'], $db['clave'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$raizPdo->exec("DROP DATABASE IF EXISTS `$BASE`");
$raizPdo->exec("CREATE DATABASE `$BASE` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$priv = sys_get_temp_dir() . '/camca_f14_' . getmypid();
foreach (['logs', 'estado', 'evidencias'] as $d) @mkdir($priv . '/' . $d, 0777, true);
file_put_contents($priv . '/config.php', "<?php return " . var_export([
    'entorno' => 'staging',
    'db' => ['host' => $db['host'], 'nombre' => $BASE, 'usuario' => $db['usuario'], 'clave' => $db['clave']],
    'rutas' => ['logs' => $priv . '/logs', 'estado' => $priv . '/estado', 'evidencias' => $priv . '/evidencias'],
    'health_token' => 'h',
    'pepper_pin' => 'pepper-de-prueba',
    'wialon' => ['host' => 'https://hst-api.wialon.us', 'token' => 'invalido'],
], true) . ";\n");
putenv('CAMCA_PRIV=' . $priv);

$titulo('1. Migraciones y datos de partida');
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($api . '/cli/migrar.php') . ' 2>&1', $salida, $codigo);
$ok($codigo === 0, 'las migraciones aplican', 'código ' . $codigo);
if ($codigo !== 0) { echo implode("\n", $salida) . PHP_EOL; }

define('CAMCA_BOOT', true);
foreach (['Errores', 'Config', 'Log', 'Db', 'Sesion', 'Policy', 'Hash', 'Trabajo', 'Numerador', 'Firma', 'Certificacion', 'Remito', 'Formulario'] as $m) {
    require_once $api . '/lib/' . $m . '.php';
}

$N = 50;
Db::q("INSERT INTO jornada (id, fecha, ruta_id, estado, creado_utc)
       SELECT 900, '2026-09-21', MIN(id), 'cerrada', UTC_TIMESTAMP() FROM ruta_plantilla");
for ($i = 1; $i <= $N; $i++) {
    Db::q("INSERT INTO parada_ejecucion (id, jornada_id, sitio_id, orden, cantidad_plan, cantidad_real, estado, origen)
           SELECT :id, 900, MIN(id), :o, 2, 2, 'ejecutada', 'flota' FROM sitio",
          [':id' => 9000 + $i, ':o' => $i]);
}
$ok((int) Db::col('SELECT COUNT(*) FROM parada_ejecucion') === $N, "quedan $N paradas listas para emitir");

// ===========================================================================
$titulo("2. $N emisiones CONCURRENTES, cada una en su propio proceso");

$worker = <<<'PHP'
$api = $argv[1];
$id  = (int) $argv[2];
define('CAMCA_BOOT', true);
foreach (['Errores','Config','Log','Db','Sesion','Policy','Hash','Trabajo','Numerador', 'Firma', 'Certificacion', 'Remito', 'Formulario'] as $m) {
    require_once $api . '/lib/' . $m . '.php';
}
try {
    $r = Formulario::emitir('R28', $id);
    echo $r['numero'], "\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(1);
}
PHP;
$rutaWorker = $priv . '/emitir.php';
file_put_contents($rutaWorker, "<?php\n" . $worker . "\n");

$procs = [];
$t0 = microtime(true);
for ($i = 1; $i <= $N; $i++) {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($rutaWorker) . ' ' .
           escapeshellarg($api) . ' ' . (9000 + $i);
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tub);
    if (is_resource($p)) $procs[] = [$p, $tub];
}
$numeros = [];
$errores = [];
foreach ($procs as [$p, $tub]) {
    $out = trim((string) stream_get_contents($tub[1]));
    $err = trim((string) stream_get_contents($tub[2]));
    fclose($tub[1]); fclose($tub[2]);
    $code = proc_close($p);
    if ($code === 0 && $out !== '') $numeros[] = $out;
    elseif ($err !== '') $errores[] = $err;
}
$dur = microtime(true) - $t0;

$ok(count($procs) === $N, "arrancaron los $N procesos", count($procs) . ' procesos');
$ok($errores === [], 'ninguno falló', implode(' | ', array_slice($errores, 0, 3)));
$ok(count($numeros) === $N, "salieron $N números", count($numeros) . " en " . number_format($dur, 1) . ' s');
$ok(count(array_unique($numeros)) === count($numeros), 'todos distintos',
    count($numeros) - count(array_unique($numeros)) . ' repetidos');

$seqs = array_map('intval', array_column(
    Db::todas('SELECT numero_seq FROM registro ORDER BY numero_seq'), 'numero_seq'));
$ok($seqs === range(1, $N), "y consecutivos del 1 al $N",
    $seqs === range(1, $N) ? '' : 'faltan: ' . implode(',', array_diff(range(1, $N), $seqs)));
$ok($numeros[0] !== null && preg_match('/^R28-A-\d{6}$/', $numeros[0]) === 1,
    'con el formato R28-A-000001', $numeros[0]);

$contador = (int) Db::col("SELECT ultimo FROM numerador WHERE tipo = 'R28' AND serie = 'A'");
$ok($contador === $N, 'el contador quedó donde corresponde', (string) $contador);

// Cada emisión deja un eslabón de auditoría. Con 50 escritores simultáneos la
// cadena tiene que seguir siendo UNA cadena: cada eslabón apunta al anterior y
// su hash se recalcula. Antes de 0016 esto era justo lo que se trababa.
$eslabones = Db::todas('SELECT id, hash_prev, hash, contenido FROM auditoria ORDER BY id');
$previo = null;
$rotos = [];
foreach ($eslabones as $e) {
    if ($e['hash_prev'] !== $previo) $rotos[] = '#' . $e['id'] . ' apunta a otro previo';
    $esperado = hash('sha256', ($previo ?? str_repeat('0', 64)) . '|' . $e['contenido']);
    if (!hash_equals($esperado, (string) $e['hash'])) $rotos[] = '#' . $e['id'] . ' no recalcula';
    $previo = (string) $e['hash'];
}
$ok(count($eslabones) >= $N, "la cadena de auditoría tiene un eslabón por emisión", count($eslabones) . ' eslabones');
$ok($rotos === [], 'y sigue siendo UNA cadena, sin bifurcaciones', implode(', ', array_slice($rotos, 0, 3)));
$ok(Db::col("SELECT ultimo_hash FROM cadena WHERE nombre = 'auditoria'") === $previo,
    'con la cabeza apuntando al último eslabón');

// ===========================================================================
$titulo('3. Un borrador no consume numeración');
Db::q("INSERT INTO parada_ejecucion (id, jornada_id, sitio_id, orden, cantidad_plan, cantidad_real, estado, origen)
       SELECT 9500, 900, MIN(id), 500, 2, 2, 'ejecutada', 'flota' FROM sitio");
$b = Formulario::emitir('R28', 9500, [], null, 'borrador');
$ok($b['numero'] === null, 'el borrador sale sin número', var_export($b['numero'], true));
$ok((int) Db::col("SELECT ultimo FROM numerador WHERE tipo = 'R28' AND serie = 'A'") === $N,
    'y el contador no se movió');

// ===========================================================================
$titulo('4. Un anulado NO libera su número');
$primero = Db::una('SELECT id, numero, numero_seq, parada_id FROM registro WHERE numero_seq = 1');
Formulario::anular((int) $primero['id'], 'Prueba de anulación');
$despues = Db::una('SELECT numero, numero_seq, estado FROM registro WHERE id = :id', [':id' => $primero['id']]);
$ok($despues['estado'] === 'anulado', 'el registro queda anulado');
$ok($despues['numero'] === $primero['numero'] && (int) $despues['numero_seq'] === 1,
    'y conserva su número', (string) $despues['numero']);

// El reemplazo es el de la parada del anulado: con las emisiones en paralelo
// de arriba, el número 1 no siempre es el de la 9001 (lo mostró el primer
// intento guardado por la batería, en la revisión de la Fase 5).
$reemplazo = Formulario::emitir('R28', (int) $primero['parada_id']);
$ok((int) $reemplazo['numero_seq'] === $N + 1,
    'el reemplazo toma el siguiente, no el del anulado', (string) $reemplazo['numero_seq']);

// ===========================================================================
$titulo('5. Tomar un número fuera de transacción es un error de programación');
$e = null;
try { Numerador::siguiente('R28', 'A'); } catch (Throwable $x) { $e = $x; }
$ok($e instanceof LogicException, 'siguiente() se niega fuera de una transacción',
    $e === null ? 'no se negó' : get_class($e));
$ok($e !== null && str_contains($e->getMessage(), 'hueco'),
    'y explica que ese es justamente el hueco que se quiere evitar');

// ===========================================================================
$titulo('6. El detector de huecos');
$aud = Numerador::auditar();
$ok(count($aud) === 1, 'hay una serie auditada', (string) count($aud));
$ok($aud[0]['huecos'] === [] && $aud[0]['repetidos'] === 0,
    'sin huecos ni repetidos después de todo lo anterior');
$ok($aud[0]['contador_coherente'] === true, 'y el contador coincide exactamente con el máximo emitido');

// Se fabrica un hueco a mano y el detector tiene que encontrarlo.
Db::q('DELETE FROM registro_evidencia WHERE registro_id IN (SELECT id FROM registro WHERE numero_seq = 7)');
Db::q('DELETE FROM registro WHERE numero_seq = 7');
$aud2 = Numerador::auditar();
$ok($aud2[0]['huecos'] === [7], 'un hueco fabricado a mano aparece', implode(',', $aud2[0]['huecos']));

exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($api . '/cli/verificar_numeracion.php') . ' 2>&1', $sal2, $cod2);
$texto = implode("\n", $sal2);
$ok($cod2 === 0, 'el cron de verificación corre sin romper', 'código ' . $cod2);
$ok(str_contains($texto, 'HUECOS') && str_contains($texto, '7'),
    'y lo reporta con el número concreto', trim(preg_replace('/\s+/', ' ', $texto)));

// EL HUECO DE LA COLA. Numeros que el contador ya consumio y que no quedaron
// registrados: no estan entre el minimo y el maximo, asi que la deteccion de
// huecos no los ve, y con la comparacion anterior (contador >= maximo) la
// serie se reportaba como SANA. Nadie podia explicar donde estaban.
Db::q("UPDATE numerador SET ultimo = :n WHERE tipo = 'R28' AND serie = 'A'",
      [':n' => (int) Db::col("SELECT MAX(numero_seq) FROM registro WHERE tipo = 'R28'") + 2]);
$audCola = Numerador::auditar();
$ok($audCola[0]['huecos_cola'] !== [], 'el hueco de la cola se detecta',
    implode(',', $audCola[0]['huecos_cola']));
$ok($audCola[0]['contador_coherente'] === false, 'y la serie deja de reportarse como sana');
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($api . '/cli/verificar_numeracion.php') . ' 2>&1', $sal3, $cod3);
$ok(str_contains(implode("
", $sal3), 'no quedaron registrados'),
    'y el cron lo dice con los numeros concretos',
    trim(preg_replace('/s+/', ' ', implode(' ', $sal3))));

// Contador atrasado: la próxima emisión repetiría número.
Db::q("UPDATE numerador SET ultimo = 3 WHERE tipo = 'R28' AND serie = 'A'");
$aud3 = Numerador::auditar();
$ok($aud3[0]['contador_coherente'] === false, 'un contador tocado a mano se detecta');

echo PHP_EOL . ($fallas === 0 ? 'TODO VERDE' : $fallas . ' FALLAS') . PHP_EOL;
exit($fallas === 0 ? 0 : 1);
