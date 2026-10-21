<?php
declare(strict_types=1);

/**
 * Verificación ejecutable del paso F1.3 (máquina de estados del trabajo).
 *
 * Lo que el plan pide: todas las transiciones ilegales rechazadas, y el
 * historial completo reconstruible. Se prueba la matriz ENTERA —las 100
 * combinaciones de estado a estado—, no una muestra.
 *
 * Y tres cosas más, que son las que hacen que la máquina sirva:
 *
 *  · Los invariantes con la realidad del campo: no se puede dar por ejecutado
 *    un trabajo que el chofer nunca cerró, ni verificar uno cuya evidencia
 *    todavía vive adentro de un teléfono.
 *  · La puerta de 'certificado' cerrada mientras no haya firma de verdad.
 *  · La carrera entre dos personas moviendo el mismo trabajo, con dos
 *    conexiones reales y un lock de InnoDB de por medio. Sin esto, el
 *    "estado de origen en el WHERE" es una línea de código que nadie probó.
 *
 * Uso:
 *   CAMCA_PRIV=/ruta/a/camca_priv  php tools/prueba_flujo.php
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }

$raiz = dirname(__DIR__);
$api  = $raiz . '/dist/api';

if (!is_dir($api . '/migraciones')) {
    fwrite(STDERR, "Falta dist/api/migraciones. Corré primero:  npm run build\n");
    exit(1);
}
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

$BASE = 'camca_prueba_f13';
$raizPdo = new PDO("mysql:host={$db['host']};charset=utf8mb4", $db['usuario'], $db['clave'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if (!str_starts_with($BASE, 'camca_prueba_')) { exit(1); }
$raizPdo->exec("DROP DATABASE IF EXISTS `$BASE`");
$raizPdo->exec("CREATE DATABASE `$BASE` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$priv = sys_get_temp_dir() . '/camca_f13_' . getmypid();
foreach (['logs', 'estado', 'evidencias'] as $d) @mkdir($priv . '/' . $d, 0777, true);
file_put_contents($priv . '/config.php', "<?php return " . var_export([
    'entorno' => 'staging',
    'db' => ['host' => $db['host'], 'nombre' => $BASE, 'usuario' => $db['usuario'], 'clave' => $db['clave']],
    'rutas' => ['logs' => $priv . '/logs', 'estado' => $priv . '/estado', 'evidencias' => $priv . '/evidencias'],
    'health_token' => 'h',
    'pepper_pin' => 'pepper-de-prueba',
    'wialon' => ['host' => 'https://hst-api.wialon.us', 'token' => 'invalido'],
], true) . ";\n");

$titulo('1. La migración aplica sobre el esquema existente');
putenv('CAMCA_PRIV=' . $priv);
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($api . '/cli/migrar.php') . ' 2>&1', $salida, $codigo);
$ok($codigo === 0, 'el runner termina sin error', 'código ' . $codigo);
if ($codigo !== 0) { echo implode("\n", $salida) . PHP_EOL; }

define('CAMCA_BOOT', true);
foreach (['Errores', 'Config', 'Log', 'Db', 'Sesion', 'Policy', 'Hash', 'Servicio', 'Trabajo', 'Firma', 'Certificacion', 'Remito'] as $m) {
    require_once $api . '/lib/' . $m . '.php';
}

$col = Db::una("SELECT COLUMN_TYPE FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = 'parada_ejecucion' AND column_name = 'flujo'");
$ok($col !== null, 'parada_ejecucion.flujo existe');
$ok($col !== null && substr_count((string) $col['COLUMN_TYPE'], "'") === count(Trabajo::ESTADOS) * 2,
    'con los ' . count(Trabajo::ESTADOS) . ' estados del circuito');

// ---------------------------------------------------------------- datos
Db::q("INSERT INTO jornada (id, fecha, ruta_id, estado, creado_utc)
       SELECT 900, '2026-09-21', MIN(id), 'cerrada', UTC_TIMESTAMP() FROM ruta_plantilla");

$nueva = static function (int $id, string $estadoCampo = 'ejecutada', string $flujo = 'planificado'): int {
    Db::q("INSERT INTO parada_ejecucion (id, jornada_id, sitio_id, orden, cantidad_plan, cantidad_real, estado, flujo, origen)
           SELECT :id, 900, MIN(id), :orden, 2, 2, :e, :f, 'flota' FROM sitio",
          [':id' => $id, ':orden' => $id - 9000, ':e' => $estadoCampo, ':f' => $flujo]);
    return $id;
};

// ===========================================================================
$titulo('2. La matriz completa: ' . count(Trabajo::ESTADOS) . '×' . count(Trabajo::ESTADOS) . ' combinaciones');

$ilegalesProbadas = 0;
$ilegalesRechazadas = 0;
$redundantesRechazadas = 0;
$escapadas = [];
$id = 9100;

foreach (Trabajo::ESTADOS as $desde) {
    foreach (Trabajo::ESTADOS as $hacia) {
        $legal = in_array($hacia, Trabajo::TRANSICIONES[$desde], true);
        if ($legal) continue;

        $p = $nueva(++$id, 'ejecutada', $desde);
        $ilegalesProbadas++;
        try {
            Trabajo::mover($p, $hacia, ['motivo' => 'prueba']);
            $escapadas[] = "$desde -> $hacia";
        } catch (ErrorConflicto $e) {
            if ($desde === $hacia) {
                if ($e->codigo === 'TRANSICION_REDUNDANTE') $redundantesRechazadas++;
                else $escapadas[] = "$desde -> $hacia (código {$e->codigo})";
            } elseif ($e->codigo === 'TRANSICION_INVALIDA') {
                $ilegalesRechazadas++;
            } else {
                $escapadas[] = "$desde -> $hacia (código {$e->codigo})";
            }
        }
    }
}

$ok($escapadas === [], 'ninguna transición ilegal pasa', implode(' · ', $escapadas));
$ok($ilegalesRechazadas + $redundantesRechazadas === $ilegalesProbadas,
    "las $ilegalesProbadas combinaciones no permitidas se rechazan",
    "$ilegalesRechazadas inválidas + $redundantesRechazadas redundantes");
$ok($redundantesRechazadas === count(Trabajo::ESTADOS),
    'incluida la de un estado a sí mismo, que no es un no-op silencioso',
    (string) $redundantesRechazadas);

$legales = 0;
foreach (Trabajo::TRANSICIONES as $d => $hs) $legales += count($hs);
$ok($legales === 26, 'y el grafo declara ' . $legales . ' transiciones permitidas', (string) $legales);

// ===========================================================================
$titulo('3. El camino feliz y su historial');
$p = $nueva(9200, 'ejecutada', 'planificado');
// Verificar exige que ALGO respalde el trabajo. Esta parada tiene doble
// evidencia de posicion, que es el caso normal de una jornada bien hecha.
Db::q("UPDATE parada_ejecucion SET conciliacion = 'doble' WHERE id = :p", [':p' => $p]);
Trabajo::mover($p, 'asignado');
Trabajo::mover($p, 'en_curso');
Trabajo::mover($p, 'ejecutado');
Trabajo::mover($p, 'verificado');

$h = Trabajo::historial($p);
$ok($h['estado'] === 'verificado', 'el trabajo llega a verificado', $h['estado']);
$ok(count($h['movimientos']) === 4, 'con cuatro movimientos anotados', (string) count($h['movimientos']));
$ok($h['coherente'] === true, 'el historial reconstruye exactamente el estado actual');
$ok(implode('→', array_column($h['movimientos'], 'hacia')) === 'asignado→en_curso→ejecutado→verificado',
    'y en el orden correcto');
$ok($h['movimientos'][0]['auditoria_hash'] !== null, 'cada movimiento deja su eslabón de auditoría');

$aud = (int) Db::col("SELECT COUNT(*) FROM auditoria WHERE entidad = 'trabajo' AND entidad_id = :p", [':p' => $p]);
$ok($aud === 4, 'y la auditoría tiene las mismas cuatro filas', (string) $aud);

// ===========================================================================
$titulo('4. Si alguien mueve el flujo por afuera, el historial lo delata');
Db::q("UPDATE parada_ejecucion SET flujo = 'facturado' WHERE id = :p", [':p' => $p]);
$h2 = Trabajo::historial($p);
$ok($h2['coherente'] === false, 'historial() marca la incoherencia');
$ok($h2['reconstruido'] === 'verificado' && $h2['estado'] === 'facturado',
    'y dice las dos versiones', $h2['reconstruido'] . ' vs ' . $h2['estado']);
Db::q("UPDATE parada_ejecucion SET flujo = 'verificado' WHERE id = :p", [':p' => $p]);

// ===========================================================================
$titulo('5. El motivo es obligatorio donde tiene que serlo');
foreach (['reprogramado', 'anulado'] as $destino) {
    $q = $nueva(++$id, 'ejecutada', 'planificado');
    $e = null;
    try { Trabajo::mover($q, $destino); } catch (Throwable $x) { $e = $x; }
    $ok($e instanceof ErrorValidacion, "pasar a '$destino' sin motivo se rechaza",
        $e === null ? 'no se rechazó' : get_class($e));
    // ErrorValidacion pone el detalle en campos, no en el mensaje: el mensaje
    // es el titular, y el campo es el que le dice a la persona qué escribir.
    $ok($e instanceof ErrorValidacion && str_contains((string) ($e->campos['motivo'] ?? ''), 'seis meses'),
        'y el campo explica por qué hace falta',
        $e instanceof ErrorValidacion ? mb_substr((string) ($e->campos['motivo'] ?? ''), 0, 60) : '');
    $r = Trabajo::mover($q, $destino, ['motivo' => 'Cliente pidió otro día']);
    $ok($r['motivo'] === 'Cliente pidió otro día', "con motivo sí avanza a '$destino'");
}

$avance = $nueva(++$id, 'ejecutada', 'planificado');
$r = Trabajo::mover($avance, 'asignado');
$ok($r['hacia'] === 'asignado', 'y un movimiento normal no exige motivo');

// ===========================================================================
$titulo('6. Los invariantes con lo que pasó en el campo');

$sinResultado = $nueva(++$id, 'planificada', 'en_curso');
$e = null;
try { Trabajo::mover($sinResultado, 'ejecutado'); } catch (Throwable $x) { $e = $x; }
$ok($e instanceof ErrorConflicto && $e->codigo === 'SIN_RESULTADO_EN_CAMPO',
    'no se puede dar por ejecutado lo que el chofer nunca cerró',
    $e === null ? 'pasó' : $e->codigo);

$conEvidencia = $nueva(++$id, 'ejecutada', 'ejecutado');
Db::q("INSERT INTO evidencia (uuid, parada_id, jornada_id, tipo, completa, creado_utc)
       VALUES (UUID(), :p, 900, 'foto', 0, UTC_TIMESTAMP())", [':p' => $conEvidencia]);
$e = null;
try { Trabajo::mover($conEvidencia, 'verificado'); } catch (Throwable $x) { $e = $x; }
$ok($e instanceof ErrorConflicto && $e->codigo === 'EVIDENCIA_INCOMPLETA',
    'no se verifica un trabajo con evidencia todavía adentro del teléfono',
    $e === null ? 'pasó' : $e->codigo);

Db::q('UPDATE evidencia SET completa = 1 WHERE parada_id = :p', [':p' => $conEvidencia]);
$r = Trabajo::mover($conEvidencia, 'verificado');
$ok($r['hacia'] === 'verificado', 'y sí cuando la evidencia terminó de subir');

// ===========================================================================
$titulo('6b. Un trabajo que no se hizo no llega a facturarse');

// Antes, una parada cerrada como NO HECHA pasaba limpio a 'ejecutado' —el
// invariante solo miraba 'planificada'— y de ahi seguia hasta 'facturado' sin
// tocar una sola barrera. Se facturaba un banio que nunca se limpio.
$noHecha = $nueva(++$id, 'no_ejecutada', 'en_curso');
Db::q("UPDATE parada_ejecucion SET motivo = 'Portón cerrado' WHERE id = :p", [':p' => $noHecha]);
$e = null;
try { Trabajo::mover($noHecha, 'ejecutado'); } catch (Throwable $x) { $e = $x; }
$ok($e instanceof ErrorConflicto && $e->codigo === 'SIN_RESULTADO_EN_CAMPO',
    'una parada cerrada como NO HECHA no se da por ejecutada',
    $e === null ? 'PASO — se facturaria un banio que nunca se limpio' : $e->codigo);
$ok($e !== null && str_contains($e->getMessage(), 'se reprograma o se anula'),
    'y el mensaje dice cual es su camino');

// Verificar sin NADA que lo respalde tampoco. Antes solo se contaban las
// evidencias INCOMPLETAS, y sin ninguna evidencia eso da cero.
$sinNada = $nueva(++$id, 'ejecutada', 'ejecutado');
$e = null;
try { Trabajo::mover($sinNada, 'verificado'); } catch (Throwable $x) { $e = $x; }
$ok($e instanceof ErrorConflicto && $e->codigo === 'SIN_RESPALDO',
    'no se verifica un trabajo sin fotos, sin firma y sin evidencia de posicion',
    $e === null ? 'PASO' : $e->codigo);

// Con evidencia de posicion si, que es el caso del chofer con el telefono en
// el bolsillo y el rastro de flota respaldandolo.
Db::q("UPDATE parada_ejecucion SET conciliacion = 'solo_flota' WHERE id = :p", [':p' => $sinNada]);
$ok(Trabajo::mover($sinNada, 'verificado')['hacia'] === 'verificado',
    'y si cuando el rastro de flota lo respalda');

// ===========================================================================
$titulo('6c. Un retroceso tambien hay que explicarlo');

$rechazo = $nueva(++$id, 'ejecutada', 'verificado');
$e = null;
try { Trabajo::mover($rechazo, 'ejecutado'); } catch (Throwable $x) { $e = $x; }
$ok($e instanceof ErrorValidacion,
    'el rechazo del supervisor (verificado -> ejecutado) exige motivo',
    $e === null ? 'PASO sin motivo' : get_class($e));
$ok($e instanceof ErrorValidacion && str_contains((string) ($e->campos['motivo'] ?? ''), 'entró y salió'),
    'y el mensaje dice por que hace falta',
    $e instanceof ErrorValidacion ? mb_substr((string) ($e->campos['motivo'] ?? ''), 0, 50) : '');
$ok(Trabajo::mover($rechazo, 'ejecutado', ['motivo' => 'Falta la foto del baño 2'])['motivo'] !== null,
    'con motivo, el retroceso queda anotado');

// ===========================================================================
$titulo('7. Nunca se le llama certificado a algo sin firma');
$e = null;
try { Trabajo::mover($conEvidencia, 'certificado'); } catch (Throwable $x) { $e = $x; }
$ok($e instanceof ErrorConflicto && $e->codigo === 'SIN_FIRMA',
    "con firma_alg 'ninguna' la puerta está cerrada", $e === null ? 'pasó' : $e->codigo);
$ok($e !== null && str_contains($e->getMessage(), 'mentir'),
    'y lo dice sin eufemismos');

// ===========================================================================
$titulo('8. Dos personas moviendo el mismo trabajo a la vez');
// Un proceso aparte toma el lock de la fila, la mueve y recién ahí commitea.
// Mientras tanto este proceso intenta moverla creyendo que sigue donde estaba.
$carrera = $nueva(++$id, 'ejecutada', 'planificado');

// Los datos de conexión van por ARCHIVO y no por argumento: en Windows,
// escapeshellarg() reemplaza las comillas dobles, así que un JSON pasado como
// argumento llega destrozado y el proceso ni arranca. Costó este mismo test.
file_put_contents($priv . '/carrera_datos.php', "<?php return " . var_export([
    'host' => $db['host'], 'base' => $BASE, 'usuario' => $db['usuario'], 'clave' => $db['clave'],
    'id' => $carrera,
], true) . ";\n");

$script = <<<'PHP'
$d = require __DIR__ . '/carrera_datos.php';
$pdo = new PDO("mysql:host={$d['host']};dbname={$d['base']};charset=utf8mb4", $d['usuario'], $d['clave'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->beginTransaction();
$pdo->exec("UPDATE parada_ejecucion SET flujo = 'anulado' WHERE id = " . (int) $d['id']);
echo "lock tomado\n";
usleep(1500000);
$pdo->commit();
PHP;
$tmpScript = $priv . '/carrera.php';
file_put_contents($tmpScript, "<?php\n" . $script . "\n");

$proc = proc_open(
    escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmpScript),
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tuberias
);
// Se espera la señal del otro proceso en vez de dormir a ciegas: un sleep fijo
// convierte esta prueba en algo que a veces pasa.
$aviso = '';
if (is_resource($proc)) {
    stream_set_blocking($tuberias[1], false);
    $hasta = microtime(true) + 5;
    while (microtime(true) < $hasta && !str_contains($aviso, 'lock tomado')) {
        $aviso .= (string) fread($tuberias[1], 1024);
        usleep(20000);
    }
}
$ok(str_contains($aviso, 'lock tomado'), 'el otro proceso tomó el lock de la fila',
    trim($aviso) !== '' ? trim($aviso) : trim((string) stream_get_contents($tuberias[2] ?? STDERR)));

$e = null;
$t0 = microtime(true);
try { Trabajo::mover($carrera, 'asignado'); } catch (Throwable $x) { $e = $x; }
$dur = microtime(true) - $t0;
if (is_resource($proc)) { foreach ($tuberias as $t) fclose($t); proc_close($proc); }

$ok($e instanceof ErrorConflicto && $e->codigo === 'TRANSICION_CARRERA',
    'el segundo movimiento se rechaza en vez de pisar al primero',
    $e === null ? 'pasó igual' : $e->codigo);
$ok($dur > 0.8, 'y esperó de verdad el lock de la fila', number_format($dur, 2) . ' s');
$final = Trabajo::estado($carrera);
$ok($final === 'anulado', 'queda el movimiento del que llegó primero', $final);
$movs = (int) Db::col('SELECT COUNT(*) FROM trabajo_transicion WHERE parada_id = :p', [':p' => $carrera]);
$ok($movs === 0, 'y el rechazado no dejó fila de historial', (string) $movs);

// ===========================================================================
$titulo('9. Resumen por estado');
$res = Trabajo::resumen(900);
$ok(array_keys($res) === Trabajo::ESTADOS, 'el resumen nombra los diez estados, incluso los vacíos');
$ok(array_sum($res) === (int) Db::col('SELECT COUNT(*) FROM parada_ejecucion WHERE jornada_id = 900'),
    'y la suma cierra con las paradas de la jornada', (string) array_sum($res));

echo PHP_EOL . ($fallas === 0 ? 'TODO VERDE' : $fallas . ' FALLAS') . PHP_EOL;
exit($fallas === 0 ? 0 : 1);
