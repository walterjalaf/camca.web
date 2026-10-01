<?php
declare(strict_types=1);

/**
 * Verificación ejecutable del paso F1.5 (conciliación teléfono vs. flota).
 *
 * Lo que el plan pide: casos sintéticos de las CUATRO clases y una jornada
 * reconstruida con el dataset real.
 *
 * Y lo que hace falta para que la clasificación signifique algo: que el motor
 * de permanencia del servidor no tilde una parada por la que el camión sólo
 * pasó, que descarte lo acumulado cuando hay un agujero de posiciones, y —la
 * más importante— que NO invente contradicciones cuando lo único que hay es
 * falta de cobertura. Ausencia de evidencia no es evidencia de ausencia, y una
 * alerta que casi siempre es falsa deja de leerse.
 *
 * Uso:
 *   CAMCA_PRIV=/ruta/a/camca_priv  php tools/prueba_conciliacion.php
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

$BASE = 'camca_prueba_f15';
$raizPdo = new PDO("mysql:host={$db['host']};charset=utf8mb4", $db['usuario'], $db['clave'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$raizPdo->exec("DROP DATABASE IF EXISTS `$BASE`");
$raizPdo->exec("CREATE DATABASE `$BASE` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$priv = sys_get_temp_dir() . '/camca_f15_' . getmypid();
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

$titulo('1. Migraciones');
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($api . '/cli/migrar.php') . ' 2>&1', $salida, $codigo);
$ok($codigo === 0, 'aplican todas', 'código ' . $codigo);
if ($codigo !== 0) { echo implode("\n", $salida) . PHP_EOL; }

define('CAMCA_BOOT', true);
foreach (['Errores', 'Config', 'Log', 'Db', 'Sesion', 'Policy', 'Hash', 'Trabajo', 'Numerador', 'Firma', 'Certificacion', 'Remito', 'Formulario', 'Conciliador'] as $m) {
    require_once $api . '/lib/' . $m . '.php';
}

// ===========================================================================
$titulo('2. El motor de permanencia del servidor, sin base de por medio');

// Un sitio en Chimbas. Radio 50 m, permanencia 90 s.
$LAT = -31.5513301; $LON = -68.5110205;
$T0 = strtotime('2026-09-21 11:00:00 UTC');

/** Genera fixes cada $cada segundos desplazados $metros del sitio. */
$fixes = function (int $desde, int $cuantos, int $cada, float $metros) use ($LAT, $LON): array {
    $salida = [];
    // 1 grado de latitud ≈ 111.320 m.
    $dLat = $metros / 111320.0;
    for ($i = 0; $i < $cuantos; $i++) {
        $salida[] = ['t' => $desde + $i * $cada, 'lat' => $LAT + $dLat, 'lon' => $LON];
    }
    return $salida;
};

// Quieto adentro 3 minutos.
$quieto = $fixes($T0, 7, 30, 10.0);
$r = Conciliador::permanenciaFlota($quieto, $LAT, $LON, 50, 90);
$ok($r['estuvo'] === true, 'tres minutos quieto adentro del radio cuentan como servicio',
    ($r['segundos'] ?? 0) . ' s');
$ok($r['desde'] === $T0, 'y el arribo es el INICIO de la permanencia, no el final');

// Pasar de largo: dos fixes adentro, 30 s, y se va.
$pasada = array_merge(
    $fixes($T0 - 120, 4, 30, 800.0),
    $fixes($T0, 2, 30, 10.0),
    $fixes($T0 + 60, 4, 30, 900.0)
);
$r = Conciliador::permanenciaFlota($pasada, $LAT, $LON, 50, 90);
$ok($r['estuvo'] === false, 'pasar por la puerta camino a otro lado NO cuenta', ($r['segundos'] ?? 0) . ' s');
$ok($r['min_distancia'] !== null && $r['min_distancia'] <= 12,
    'pero queda anotado lo más cerca que pasó', $r['min_distancia'] . ' m');

// Dos tramos de 60 s con una salida en el medio: NO se suman.
$partido = array_merge(
    $fixes($T0, 3, 30, 10.0),
    $fixes($T0 + 90, 2, 30, 700.0),
    $fixes($T0 + 150, 3, 30, 10.0)
);
$r = Conciliador::permanenciaFlota($partido, $LAT, $LON, 50, 90);
$ok($r['estuvo'] === false, 'dos tramos cortos no se suman: la permanencia se descarta al salir');

// Agujero de posiciones adentro del radio: tampoco se puede afirmar.
$conAgujero = array_merge(
    $fixes($T0, 2, 30, 10.0),
    $fixes($T0 + 30 + 900, 2, 30, 10.0)
);
$r = Conciliador::permanenciaFlota($conAgujero, $LAT, $LON, 50, 90);
$ok($r['estuvo'] === false, 'un agujero largo sin posiciones descarta lo acumulado');

// Radio por sitio: lo que no alcanza con 50 m sí alcanza con 300.
$lejos = $fixes($T0, 7, 30, 120.0);
$ok(Conciliador::permanenciaFlota($lejos, $LAT, $LON, 50, 90)['estuvo'] === false,
    'a 120 m con radio 50 no cuenta');
$ok(Conciliador::permanenciaFlota($lejos, $LAT, $LON, 300, 90)['estuvo'] === true,
    'y con radio 300 sí: el radio es POR SITIO (H7)');

// ===========================================================================
$titulo('3. Las cuatro clases, con datos en la base');

// La camioneta AH102HY ya viene en el seed de Fase 0: se usa esa en vez de
// inventar otra. Un INSERT con id fijo acá chocaba contra el UNIQUE de patente
// y dejaba la unidad de GPS apuntando a un vehículo que no existía.
$vehiculoId = (int) Db::col("SELECT id FROM vehiculo WHERE patente = 'AH102HY'");
$ok($vehiculoId > 0, 'la camioneta del dataset real existe', 'vehiculo ' . $vehiculoId);

Db::q("INSERT INTO gps_unidad (id, wialon_id, nombre, vehiculo_id, activa, creado_utc)
       VALUES (900, 999001, 'FRAM 1', :v, 1, UTC_TIMESTAMP())", [':v' => $vehiculoId]);
Db::q("INSERT INTO jornada (id, fecha, ruta_id, vehiculo_id, estado, abierta_utc, cerrada_utc, creado_utc)
       SELECT 900, '2026-09-21', MIN(id), :v, 'cerrada',
              '2026-09-21 09:00:00', '2026-09-21 20:00:00', UTC_TIMESTAMP() FROM ruta_plantilla",
      [':v' => $vehiculoId]);

// Cuatro sitios separados entre sí, con radio 50 y permanencia 90.
$sitios = [];
for ($i = 1; $i <= 5; $i++) {
    $lat = $LAT + $i * 0.02;   // ~2,2 km entre sitios: no se pisan
    Db::q("INSERT INTO sitio (id, codigo, nombre, direccion, lat, lon, radio_m, permanencia_seg, geo_calidad, activo, creado_utc)
           VALUES (:id, :cod, :nom, 'Calle de prueba', :lat, :lon, 50, 90, 'buena', 1, UTC_TIMESTAMP())",
          [':id' => 900 + $i, ':cod' => 'PRB' . $i, ':nom' => 'Sitio de prueba ' . $i, ':lat' => $lat, ':lon' => $LON]);
    $sitios[$i] = ['id' => 900 + $i, 'lat' => $lat, 'lon' => $LON];
}

$insertarParada = function (int $id, int $sitioIdx, int $orden, string $estado, string $origen, ?string $arribo, ?string $motivo = null) use ($sitios): void {
    Db::q("INSERT INTO parada_ejecucion (id, jornada_id, sitio_id, orden, cantidad_plan, cantidad_real, estado, origen, arribo_utc, motivo)
           VALUES (:id, 900, :s, :o, 2, :cr, :e, :og, :a, :m)",
          [':id' => $id, ':s' => $sitios[$sitioIdx]['id'], ':o' => $orden,
           ':cr' => $estado === 'ejecutada' ? 2 : null, ':e' => $estado, ':og' => $origen,
           ':a' => $arribo, ':m' => $motivo]);
};

$posicion = function (int $t, float $lat, float $lon) : void {
    Db::q("INSERT IGNORE INTO gps_posicion (unidad_id, ts_utc, lat, lon, velocidad)
           VALUES (900, :ts, :lat, :lon, 0)",
          [':ts' => gmdate('Y-m-d H:i:s', $t), ':lat' => $lat, ':lon' => $lon]);
};

// --- 1) DOBLE: el camión estuvo y el celular también lo dice.
$insertarParada(9001, 1, 1, 'ejecutada', 'telefono', gmdate('Y-m-d H:i:s', $T0));
for ($i = 0; $i < 8; $i++) $posicion($T0 + $i * 30, $sitios[1]['lat'] + 0.00009, $sitios[1]['lon']);

// --- 2) SOLO FLOTA: el camión estuvo; el celular la marcó a mano.
$t2 = $T0 + 3600;
$insertarParada(9002, 2, 2, 'ejecutada', 'manual', gmdate('Y-m-d H:i:s', $t2));
for ($i = 0; $i < 8; $i++) $posicion($t2 + $i * 30, $sitios[2]['lat'] + 0.00009, $sitios[2]['lon']);

// --- 3) CONTRADICCION (celular sí, camión no): hay cobertura y el camión
//         pasó a 500 m sin detenerse.
$t3 = $T0 + 7200;
$insertarParada(9003, 3, 3, 'ejecutada', 'telefono', gmdate('Y-m-d H:i:s', $t3));
for ($i = 0; $i < 8; $i++) $posicion($t3 + $i * 30, $sitios[3]['lat'] + 0.0045, $sitios[3]['lon']);

// --- 4) CONTRADICCION (camión sí, parada no hecha).
$t4 = $T0 + 10800;
$insertarParada(9004, 4, 4, 'no_ejecutada', 'ninguno', null, 'Portón cerrado');
for ($i = 0; $i < 8; $i++) $posicion($t4 + $i * 30, $sitios[4]['lat'] + 0.00009, $sitios[4]['lon']);

// --- 5) SIN EVIDENCIA: marcada a mano y el camión nunca se acercó.
$insertarParada(9005, 5, 5, 'ejecutada', 'manual', null);

$r = Conciliador::jornada(900);
$ok($r['posiciones'] === 32, 'entraron las posiciones de flota', (string) $r['posiciones']);
$ok($r['cobertura'] === true, 'la jornada tiene cobertura de flota');

$clases = array_column(Db::todas(
    'SELECT id, conciliacion FROM parada_ejecucion WHERE jornada_id = 900 ORDER BY orden'),
    'conciliacion', 'id');

$ok(($clases[9001] ?? '') === 'doble', 'las dos fuentes coinciden → doble', $clases[9001] ?? '?');
$ok(($clases[9002] ?? '') === 'solo_flota', 'sólo el camión → solo_flota', $clases[9002] ?? '?');
$ok(($clases[9003] ?? '') === 'contradiccion', 'celular sí y camión reportando que no → contradicción', $clases[9003] ?? '?');
$ok(($clases[9004] ?? '') === 'contradiccion', 'camión sí y parada no hecha → contradicción', $clases[9004] ?? '?');
$ok(($clases[9005] ?? '') === 'sin_evidencia', 'ninguna fuente → sin_evidencia', $clases[9005] ?? '?');

$det = array_column(Conciliador::detalle(900), null, 'parada_id');
$ok(str_contains($det[9003]['explicacion'], 'lo más cerca que pasó'),
    'la contradicción dice a qué distancia pasó el camión', $det[9003]['explicacion']);
$ok(str_contains($det[9004]['explicacion'], 'Portón cerrado'),
    'y la otra cita el motivo que puso el chofer', $det[9004]['explicacion']);
$ok((int) $det[9001]['flota_segundos'] >= 90 && (int) $det[9001]['telefono_estuvo'] === 1,
    'el detalle guarda lo que dijo cada fuente por separado');
$ok((int) Db::col('SELECT evidencia_doble FROM parada_ejecucion WHERE id = 9001') === 1,
    'y evidencia_doble queda en 1 sólo donde corresponde');
$ok((int) Db::col('SELECT evidencia_doble FROM parada_ejecucion WHERE id = 9002') === 0,
    'no en solo_flota');

// ===========================================================================
$titulo('4. Sin cobertura NO se inventa una contradicción');
// Misma situación que la parada 3 —el celular dice que estuvo y el camión no
// aparece— pero con sólo dos posiciones en todo el día.
Db::q('DELETE FROM conciliacion_detalle WHERE jornada_id = 900');
Db::q('DELETE FROM gps_posicion WHERE unidad_id = 900');
$posicion($T0, $sitios[1]['lat'] + 0.05, $sitios[1]['lon']);
$posicion($T0 + 600, $sitios[1]['lat'] + 0.06, $sitios[1]['lon']);

$r2 = Conciliador::jornada(900);
$ok($r2['cobertura'] === false, 'la jornada queda marcada como sin cobertura');
$clases2 = array_column(Db::todas(
    'SELECT id, conciliacion FROM parada_ejecucion WHERE jornada_id = 900'), 'conciliacion', 'id');
$ok(($clases2[9003] ?? '') === 'solo_telefono',
    'lo que antes era contradicción ahora es sólo teléfono', $clases2[9003] ?? '?');
$ok((int) Db::col("SELECT COUNT(*) FROM parada_ejecucion WHERE jornada_id = 900 AND conciliacion = 'contradiccion'") === 0,
    'y no queda ninguna contradicción falsa');
$det2 = array_column(Conciliador::detalle(900), null, 'parada_id');
$ok(str_contains($det2[9003]['explicacion'], 'ni para desmentirlo'),
    'la explicación dice exactamente eso', $det2[9003]['explicacion']);

// ===========================================================================
$titulo('5. Es idempotente y se puede volver a correr');
$antes = Db::col('SELECT COUNT(*) FROM conciliacion_detalle WHERE jornada_id = 900');
Conciliador::jornada(900);
Conciliador::jornada(900);
$ok((int) Db::col('SELECT COUNT(*) FROM conciliacion_detalle WHERE jornada_id = 900') === (int) $antes,
    'correrlo tres veces no duplica filas', (string) $antes);

// El rastro de flota que llega tarde cambia la clase, que es el motivo de que
// el cron vuelva sobre los días anteriores.
for ($i = 0; $i < 8; $i++) $posicion($t3 + $i * 30, $sitios[3]['lat'] + 0.00009, $sitios[3]['lon']);
Conciliador::jornada(900);
$ok((string) Db::col('SELECT conciliacion FROM parada_ejecucion WHERE id = 9003') === 'doble',
    'y cuando el rastro llega tarde, la parada pasa a doble evidencia');

// ===========================================================================
$titulo('6. Una jornada del dataset real');
$ruta = Db::una('SELECT id, nombre, dia_semana FROM ruta_plantilla ORDER BY dia_semana LIMIT 1');
Db::q("INSERT INTO jornada (id, fecha, ruta_id, vehiculo_id, estado, abierta_utc, cerrada_utc, creado_utc)
       VALUES (901, '2026-09-22', :r, :v, 'cerrada', '2026-09-22 09:00:00', '2026-09-22 20:00:00', UTC_TIMESTAMP())",
      [':r' => (int) $ruta['id'], ':v' => $vehiculoId]);

$plant = Db::todas(
    'SELECT pp.orden, pp.sitio_id, pp.cantidad, s.lat, s.lon, s.radio_m, s.permanencia_seg
       FROM parada_plantilla pp JOIN sitio s ON s.id = pp.sitio_id
      WHERE pp.ruta_id = :r ORDER BY pp.orden',
    [':r' => (int) $ruta['id']]
);
$ok(count($plant) > 0, 'la ruta real tiene paradas', count($plant) . ' paradas en ' . $ruta['nombre']);

$t = strtotime('2026-09-22 10:00:00 UTC');
$conFlota = 0;
foreach ($plant as $k => $pp) {
    $idp = 9500 + $k;
    // Dos marcadores distintos para el mismo valor: con EMULATE_PREPARES en
    // false, PDO no deja reusar un placeholder con nombre.
    Db::q("INSERT INTO parada_ejecucion (id, jornada_id, sitio_id, orden, cantidad_plan, cantidad_real, estado, origen, arribo_utc)
           VALUES (:id, 901, :s, :o, :cp, :cr, 'ejecutada', 'telefono', :a)",
          [':id' => $idp, ':s' => (int) $pp['sitio_id'], ':o' => (int) $pp['orden'],
           ':cp' => (int) $pp['cantidad'], ':cr' => (int) $pp['cantidad'],
           ':a' => gmdate('Y-m-d H:i:s', $t)]);
    // El camión se queda 4 minutos en las paradas pares y pasa de largo en las
    // impares, para tener las dos clases sobre datos reales.
    if ($k % 2 === 0) {
        for ($i = 0; $i < 9; $i++) {
            Db::q("INSERT IGNORE INTO gps_posicion (unidad_id, ts_utc, lat, lon, velocidad)
                   VALUES (900, :ts, :lat, :lon, 0)",
                  [':ts' => gmdate('Y-m-d H:i:s', $t + $i * 30),
                   ':lat' => (float) $pp['lat'] + 0.00009, ':lon' => (float) $pp['lon']]);
        }
        $conFlota++;
    }
    $t += 1800;
}

// La expectativa se deriva de los DATOS y no a ojo. El dataset real tiene
// paradas que comparten coordenada dentro del mismo día, y el camión
// estacionado en una satisface la geocerca de su gemela. Eso NO es un error:
// dos paradas en la misma dirección se atienden de una sola detención. Contar
// "una parada por detención" daría un número equivocado y escondería
// justamente lo que el dataset tiene de particular.
$detenciones = [];
foreach ($plant as $k => $pp) {
    if ($k % 2 === 0) $detenciones[] = ['lat' => (float) $pp['lat'] + 0.00009, 'lon' => (float) $pp['lon']];
}
$esperadoDoble = 0;
foreach ($plant as $pp) {
    foreach ($detenciones as $d) {
        if (Conciliador::distancia((float) $pp['lat'], (float) $pp['lon'], $d['lat'], $d['lon']) <= (int) $pp['radio_m']) {
            $esperadoDoble++;
            break;
        }
    }
}

$r3 = Conciliador::jornada(901);
$ok($r3['paradas'] === count($plant), 'se concilian todas las paradas de la jornada real', (string) $r3['paradas']);
$ok($r3['conteo']['doble'] === $esperadoDoble,
    "quedan en doble evidencia exactamente las $esperadoDoble que el rastro alcanza",
    (string) $r3['conteo']['doble']);
$ok($esperadoDoble > $conFlota,
    'y son MÁS que las detenciones: el dataset real tiene paradas que comparten coordenada',
    "$conFlota detenciones → $esperadoDoble paradas alcanzadas");
// El resto queda como SOLO TELEFONO y no como contradiccion, y eso es lo
// correcto: en la franja de esas paradas no hay UN SOLO fix de flota, asi que
// el rastro no puede desmentirlas. Antes la cobertura se medía sobre la
// jornada entera y las cinco salian como contradiccion —cinco alertas falsas
// por dia, con una distancia calculada sobre fixes de otra hora.
$ok($r3['conteo']['contradiccion'] === 0,
    'las paradas sin rastro en SU franja no se acusan de contradiccion',
    (string) $r3['conteo']['contradiccion']);
$ok($r3['conteo']['solo_telefono'] === count($plant) - $esperadoDoble,
    'quedan como solo telefono, que es lo unico que se puede afirmar',
    (string) $r3['conteo']['solo_telefono']);
$ok(array_sum($r3['conteo']) === count($plant), 'la suma cierra: ninguna parada queda sin clasificar');

// ===========================================================================
$titulo('6b. Dos paradas en la misma coordenada, y el celular marcó una sola');
// Es el caso que no se puede resolver con GPS: el camión estacionó una vez y
// hay dos paradas ahí. Acreditarle la permanencia a las dos sería inventar
// evidencia; acreditársela a la que nadie marcó sería peor.
Db::q("INSERT INTO sitio (id, codigo, nombre, direccion, lat, lon, radio_m, permanencia_seg, geo_calidad, cluster_id, activo, creado_utc)
       VALUES (940, 'GEM1', 'Olivos Lote 164', 'Misma esquina', :lat, :lon, 50, 90, 'buena', 99, 1, UTC_TIMESTAMP()),
              (941, 'GEM2', 'Olivos Lote 17',  'Misma esquina', :lat2, :lon2, 50, 90, 'buena', 99, 1, UTC_TIMESTAMP())",
      [':lat' => $LAT + 0.5, ':lon' => $LON, ':lat2' => $LAT + 0.5, ':lon2' => $LON]);
Db::q("INSERT INTO jornada (id, fecha, ruta_id, vehiculo_id, estado, abierta_utc, cerrada_utc, creado_utc)
       SELECT 902, '2026-09-23', MIN(id), :v, 'cerrada', '2026-09-23 09:00:00', '2026-09-23 20:00:00', UTC_TIMESTAMP() FROM ruta_plantilla",
      [':v' => $vehiculoId]);

$tg = strtotime('2026-09-23 12:00:00 UTC');
Db::q("INSERT INTO parada_ejecucion (id, jornada_id, sitio_id, orden, cantidad_plan, cantidad_real, estado, origen, arribo_utc)
       VALUES (9940, 902, 940, 1, 2, 2, 'ejecutada', 'telefono', :a)", [':a' => gmdate('Y-m-d H:i:s', $tg)]);
Db::q("INSERT INTO parada_ejecucion (id, jornada_id, sitio_id, orden, cantidad_plan, estado, origen)
       VALUES (9941, 902, 941, 2, 2, 'planificada', 'ninguno')");
for ($i = 0; $i < 9; $i++) {
    Db::q("INSERT IGNORE INTO gps_posicion (unidad_id, ts_utc, lat, lon, velocidad)
           VALUES (900, :ts, :lat, :lon, 0)",
          [':ts' => gmdate('Y-m-d H:i:s', $tg + $i * 30), ':lat' => $LAT + 0.5 + 0.00009, ':lon' => $LON]);
}

$r4 = Conciliador::jornada(902);
$cg = array_column(Db::todas('SELECT id, conciliacion, ambiguo FROM parada_ejecucion WHERE jornada_id = 902'), null, 'id');
$ok(($cg[9940]['conciliacion'] ?? '') === 'doble',
    'la que marcó el celular queda en doble: el celular desempata', $cg[9940]['conciliacion'] ?? '?');
$ok(($cg[9941]['conciliacion'] ?? '') === 'sin_evidencia',
    'la gemela que nadie marcó NO se lleva la evidencia del camión', $cg[9941]['conciliacion'] ?? '?');
$ok((int) ($cg[9941]['ambiguo'] ?? 0) === 1, 'y queda marcada como ambigua para que alguien elija');
$detG = array_column(Conciliador::detalle(902), null, 'parada_id');
$ok(str_contains($detG[9941]['explicacion'], 'la comparte con'),
    'la explicación nombra a la parada rival', $detG[9941]['explicacion']);

// ===========================================================================
$titulo('6c. La cobertura se mide en LA FRANJA de cada parada');

// Una unidad que reporto diez minutos a la maniana y despues se quedo sin
// senial no habilita a decir "el camion no estuvo" en una parada de la tarde.
Db::q('DELETE FROM conciliacion_detalle WHERE jornada_id = 900');
Db::q('DELETE FROM gps_posicion WHERE unidad_id = 900');
$manana = strtotime('2026-09-21 09:00:00 UTC');
for ($i = 0; $i < 20; $i++) $posicion($manana + $i * 30, $sitios[1]['lat'] + 0.05, $sitios[1]['lon']);

$r5 = Conciliador::jornada(900);
$ok($r5['posiciones'] === 20, 'hay veinte fixes en la jornada', (string) $r5['posiciones']);
$ok($r5['conteo']['contradiccion'] === 0,
    'y ninguna parada de la tarde se acusa de contradiccion',
    (string) $r5['conteo']['contradiccion']);
$det5 = array_column(Conciliador::detalle(900), null, 'parada_id');
$ok(($det5[9003]['clase'] ?? '') === 'solo_telefono',
    'la que el celular marco queda como solo telefono', $det5[9003]['clase'] ?? '?');

// ===========================================================================
$titulo('6d. El tramo de la VISITA, no el mas largo del dia');

// El camion queda 40 minutos cerca del sitio a la maniana (playa de maniobras)
// y presta el servicio a la tarde durante 12 minutos. El telefono marca la
// tarde. Devolver el tramo mas largo hacia que el R28 dijera "arribo 09:00" y
// que la explicacion rematara con "coinciden, con 21600 s de diferencia".
Db::q('DELETE FROM conciliacion_detalle WHERE jornada_id = 900');
Db::q('DELETE FROM gps_posicion WHERE unidad_id = 900');
$tarde = strtotime('2026-09-21 18:00:00 UTC');
Db::q("UPDATE parada_ejecucion SET arribo_utc = :a WHERE id = 9001",
      [':a' => gmdate('Y-m-d H:i:s', $tarde)]);
for ($i = 0; $i <= 80; $i++) $posicion($manana + $i * 30, $sitios[1]['lat'] + 0.00009, $sitios[1]['lon']);
for ($i = 0; $i <= 24; $i++) $posicion($tarde + $i * 30, $sitios[1]['lat'] + 0.00009, $sitios[1]['lon']);

Conciliador::jornada(900);
$d6 = array_column(Conciliador::detalle(900), null, 'parada_id')[9001];
$ok(abs((int) $d6['desfase_seg']) < 120,
    'el desfase con el celular es de segundos, no de horas',
    $d6['desfase_seg'] . ' s');
$ok((int) $d6['flota_segundos'] < 1000,
    'y la permanencia guardada es la del servicio, no la de la maniana',
    $d6['flota_segundos'] . ' s');

// ===========================================================================
$titulo('7. El cron');
// El cron mira los últimos días contados desde HOY, y las jornadas de esta
// prueba tienen fecha fija. Pedía «3650 días», pero el cron acepta hasta 60 y
// con cualquier otro valor vuelve a 7: la prueba dio verde hasta el
// 28/09/2026 y rojo desde el día siguiente, sin que nadie tocara nada. La 901
// se trae a ayer (sus horas, que es lo que usa el conciliador, quedan igual).
Db::q('UPDATE jornada SET fecha = CURDATE() - INTERVAL 1 DAY WHERE id = 901');
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($api . '/cli/conciliar.php') . ' 7 2>&1', $sal, $cod);
$texto = implode("\n", $sal);
$ok($cod === 0, 'corre sin romper', 'código ' . $cod);
$ok(str_contains($texto, 'Jornada 901'), 'concilia las jornadas recientes');
$ok(str_contains($texto, 'Totales:'), 'y resume al final', trim((string) end($sal)));

echo PHP_EOL . ($fallas === 0 ? 'TODO VERDE' : $fallas . ' FALLAS') . PHP_EOL;
exit($fallas === 0 ? 0 : 1);
