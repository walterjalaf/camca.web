<?php
declare(strict_types=1);

/**
 * Verificación ejecutable del paso F1.6 (vista de desvíos).
 *
 * Lo que el plan pide: una jornada sembrada con desvíos CONOCIDOS, y la vista
 * tiene que mostrar exactamente esos. Ni uno más ni uno menos, que es la parte
 * difícil: un detector de desvíos que además inventa dos por jornada obliga a
 * revisarlos todos a mano y termina apagado.
 *
 * Uso:
 *   CAMCA_PRIV=/ruta/a/camca_priv  php tools/prueba_desvios.php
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

$BASE = 'camca_prueba_f16';
$raizPdo = new PDO("mysql:host={$db['host']};charset=utf8mb4", $db['usuario'], $db['clave'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$raizPdo->exec("DROP DATABASE IF EXISTS `$BASE`");
$raizPdo->exec("CREATE DATABASE `$BASE` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$priv = sys_get_temp_dir() . '/camca_f16_' . getmypid();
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

define('CAMCA_BOOT', true);
foreach (['Errores', 'Config', 'Log', 'Db', 'Sesion', 'Policy', 'Hash', 'Trabajo', 'Numerador', 'Firma', 'Certificacion', 'Remito',
          'Formulario', 'Conciliador', 'Desvios'] as $m) {
    require_once $api . '/lib/' . $m . '.php';
}

// ===========================================================================
$titulo('2. Una jornada sembrada con diez desvíos conocidos');

$ruta = Db::una('SELECT id, nombre, km_estimado FROM ruta_plantilla ORDER BY dia_semana LIMIT 1');
Db::q("INSERT INTO usuario (id, nombre, email, pass_hash, rol, activo, creado_utc)
       VALUES (900, 'Juan Pérez', 'chofer.prueba@camca.test', NULL, 'chofer', 1, UTC_TIMESTAMP())");
Db::q("INSERT INTO jornada (id, fecha, ruta_id, chofer_id, estado, abierta_utc, cerrada_utc, km_odo, km_fuente, creado_utc)
       VALUES (900, '2026-09-21', :r, 900, 'cerrada', '2026-09-21 09:00:00', '2026-09-21 23:00:00', :km, 'odometro', UTC_TIMESTAMP())",
      [':r' => (int) $ruta['id'], ':km' => (float) $ruta['km_estimado'] * 1.6]);   // +60 % → desvío de km

// Diez sitios propios, para que ningún desvío venga de coordenadas gemelas.
for ($i = 1; $i <= 10; $i++) {
    Db::q("INSERT INTO sitio (id, codigo, nombre, direccion, lat, lon, radio_m, permanencia_seg, geo_calidad, activo, creado_utc)
           VALUES (:id, :cod, :nom, 'Calle de prueba', :lat, -68.5, 50, 90, 'buena', 1, UTC_TIMESTAMP())",
          [':id' => 800 + $i, ':cod' => 'DSV' . $i, ':nom' => 'Sitio ' . $i, ':lat' => -31.4 - $i * 0.02]);
}

$T = strtotime('2026-09-21 12:00:00 UTC');   // 09:00 ART
$parada = function (int $orden, array $d) use ($T): void {
    Db::q("INSERT INTO parada_ejecucion
             (id, jornada_id, sitio_id, orden, cantidad_plan, cantidad_real, estado, origen,
              arribo_utc, cierre_utc, motivo, conciliacion)
           VALUES (:id, 900, :s, :o, :cp, :cr, :e, :og, :a, :c, :m, :con)",
          [':id' => 8800 + $orden, ':s' => 800 + $orden, ':o' => $orden,
           ':cp' => $d['plan'], ':cr' => $d['real'] ?? null, ':e' => $d['estado'],
           ':og' => $d['origen'] ?? 'telefono',
           ':a' => $d['arribo'] ?? null, ':c' => $d['arribo'] ?? null,
           ':m' => $d['motivo'] ?? null, ':con' => $d['conc'] ?? 'doble']);
};

// 1 — normal, sin desvío.
$parada(1, ['plan' => 2, 'real' => 2, 'estado' => 'ejecutada', 'arribo' => gmdate('Y-m-d H:i:s', $T)]);
// 2 — normal, sin desvío.
$parada(2, ['plan' => 3, 'real' => 3, 'estado' => 'ejecutada', 'arribo' => gmdate('Y-m-d H:i:s', $T + 1800)]);
// 3 — CANTIDAD DISTINTA.
$parada(3, ['plan' => 4, 'real' => 2, 'estado' => 'ejecutada', 'arribo' => gmdate('Y-m-d H:i:s', $T + 3600)]);
// 4 — OMITIDA CON MOTIVO (media).
$parada(4, ['plan' => 2, 'estado' => 'no_ejecutada', 'origen' => 'ninguno', 'motivo' => 'Portón cerrado', 'conc' => 'pendiente']);
// 5 — OMITIDA SIN MOTIVO (alta).
$parada(5, ['plan' => 2, 'estado' => 'no_ejecutada', 'origen' => 'ninguno', 'conc' => 'pendiente']);
// 6 — SIN RESOLVER en una jornada cerrada (alta).
$parada(6, ['plan' => 2, 'estado' => 'planificada', 'origen' => 'ninguno', 'conc' => 'pendiente']);
// 7 — FUERA DE HORARIO: 23:30 ART.
$parada(7, ['plan' => 2, 'real' => 2, 'estado' => 'ejecutada', 'arribo' => gmdate('Y-m-d H:i:s', strtotime('2026-09-22 02:30:00 UTC'))]);
// 8 — EVIDENCIA contradictoria (alta).
$parada(8, ['plan' => 2, 'real' => 2, 'estado' => 'ejecutada', 'arribo' => gmdate('Y-m-d H:i:s', $T + 7200), 'conc' => 'contradiccion']);
// 9 — EVIDENCIA ausente (media).
$parada(9, ['plan' => 2, 'real' => 2, 'estado' => 'ejecutada', 'arribo' => gmdate('Y-m-d H:i:s', $T + 9000), 'conc' => 'sin_evidencia']);
// 10 — FUERA DE ORDEN: se atendió antes que la 9, con la 8 ya hecha.
$parada(10, ['plan' => 2, 'real' => 2, 'estado' => 'ejecutada', 'arribo' => gmdate('Y-m-d H:i:s', $T + 8100)]);

$r = Desvios::entre('2026-09-21', '2026-09-21');

$porTipo = $r['resumen']['por_tipo'];
$ok($porTipo['cantidad_distinta'] === 1, 'una cantidad distinta', (string) $porTipo['cantidad_distinta']);
$ok($porTipo['omitida'] === 3, 'tres omitidas: con motivo, sin motivo y sin resolver', (string) $porTipo['omitida']);
$ok($porTipo['fuera_de_horario'] === 1, 'una fuera de horario', (string) $porTipo['fuera_de_horario']);
$ok($porTipo['evidencia'] === 2, 'dos de evidencia', (string) $porTipo['evidencia']);
$ok($porTipo['km'] === 1, 'uno de kilometraje', (string) $porTipo['km']);
// DOS fuera de orden, no uno. La parada 7 se atendió a las 23:30, o sea
// después de la 8, la 9 y la 10: está fuera de horario Y fuera de secuencia.
// Son dos hechos distintos sobre la misma parada y los dos son ciertos; que el
// detector los separe es lo correcto.
$ok($porTipo['fuera_de_orden'] === 2, 'dos fuera de orden', (string) $porTipo['fuera_de_orden']);
$ok($r['resumen']['total'] === 10, 'diez desvíos en total, ni uno más', (string) $r['resumen']['total']);

$deLa7 = array_values(array_filter($r['desvios'], static fn($d) => ($d['orden'] ?? 0) === 7));
$ok(count($deLa7) === 2 && in_array('fuera_de_horario', array_column($deLa7, 'tipo'), true)
    && in_array('fuera_de_orden', array_column($deLa7, 'tipo'), true),
    'la parada de las 23:30 aparece por las DOS cosas, separadas',
    implode(' + ', array_column($deLa7, 'tipo')));

$ok($r['resumen']['por_severidad']['alta'] === 4,
    'cuatro de severidad alta: dos omitidas sin explicación, la contradicción y los km',
    (string) $r['resumen']['por_severidad']['alta']);

// Las dos paradas normales NO pueden aparecer.
$conDesvio = array_unique(array_filter(array_column($r['desvios'], 'orden')));
$ok(!in_array(1, $conDesvio, true) && !in_array(2, $conDesvio, true),
    'las dos paradas correctas no generan ningún desvío', implode(',', $conDesvio));

// ===========================================================================
$titulo('3. Cada desvío dice lo suficiente para actuar');
$porOrden = [];
foreach ($r['desvios'] as $d) $porOrden[$d['tipo'] . ':' . ($d['orden'] ?? 0)] = $d;

$ok(str_contains($porOrden['cantidad_distinta:3']['detalle'], 'planificaron 4') &&
    str_contains($porOrden['cantidad_distinta:3']['detalle'], 'atendieron 2'),
    'la cantidad distinta dice ambos números', $porOrden['cantidad_distinta:3']['detalle']);
$ok($porOrden['omitida:4']['severidad'] === 'media' && str_contains($porOrden['omitida:4']['detalle'], 'Portón cerrado'),
    'la omitida con motivo lo cita y baja de severidad', $porOrden['omitida:4']['detalle']);
$ok($porOrden['omitida:5']['severidad'] === 'alta',
    'la omitida sin motivo queda en alta');
$ok(str_contains($porOrden['omitida:6']['detalle'], 'sin resolver'),
    'la que quedó sin resolver se distingue de la no hecha', $porOrden['omitida:6']['detalle']);
$ok(str_contains($porOrden['fuera_de_horario:7']['detalle'], '23:30'),
    'la de fuera de horario dice la hora', $porOrden['fuera_de_horario:7']['detalle']);
$ok(str_contains($porOrden['fuera_de_orden:9']['detalle'], 'lugar 9'),
    'la de fuera de orden dice qué lugar ocupaba', $porOrden['fuera_de_orden:9']['detalle'] ?? '(no está)');

$km = null;
foreach ($r['desvios'] as $d) if ($d['tipo'] === 'km') $km = $d;
$ok($km !== null && str_contains($km['detalle'], 'odómetro'),
    'el de km dice que viene del odómetro y no de posiciones', $km['detalle'] ?? '');
$ok($km !== null && $km['parada_id'] === null, 'y no se cuelga de ninguna parada: es de la jornada');

// ===========================================================================
$titulo('4. El km por posiciones se presenta por lo que es');
Db::q("UPDATE jornada SET km_odo = NULL, km_hav = :km, km_fuente = 'haversine' WHERE id = 900",
      [':km' => (float) $ruta['km_estimado'] * 1.6]);
$r2 = Desvios::entre('2026-09-21', '2026-09-21');
$km2 = null;
foreach ($r2['desvios'] as $d) if ($d['tipo'] === 'km') $km2 = $d;
$ok($km2 !== null && str_contains($km2['detalle'], 'inflan alrededor de un 9'),
    'se aclara que el haversine infla por ruido de GPS', $km2['detalle'] ?? '');

// Dentro de la tolerancia no hay desvío.
Db::q("UPDATE jornada SET km_odo = :km, km_hav = NULL, km_fuente = 'odometro' WHERE id = 900",
      [':km' => (float) $ruta['km_estimado'] * 1.1]);
$r3 = Desvios::entre('2026-09-21', '2026-09-21');
$ok($r3['resumen']['por_tipo']['km'] === 0, 'un 10 % de diferencia no genera desvío');

// ===========================================================================
$titulo('5. Se agrupa por día, semana, ruta y cliente');
$res = $r['resumen'];
$ok(isset($res['por_fecha']['2026-09-21']) && $res['por_fecha']['2026-09-21'] === 10, 'por día',
    (string) ($res['por_fecha']['2026-09-21'] ?? 0));
$ok(count($res['por_semana']) === 1 && (int) array_values($res['por_semana'])[0] === 10,
    'por semana ISO', implode(',', array_keys($res['por_semana'])));
$ok(($res['por_ruta'][$ruta['nombre']] ?? 0) === 10, 'por ruta', (string) ($res['por_ruta'][$ruta['nombre']] ?? 0));
$ok(is_array($res['por_cliente']), 'y por cliente');

// ===========================================================================
$titulo('6. Los filtros no mienten sobre el total');
$otra = Db::una('SELECT id FROM ruta_plantilla WHERE id <> :r LIMIT 1', [':r' => (int) $ruta['id']]);
$rf = Desvios::entre('2026-09-21', '2026-09-21', ['ruta_id' => (int) $otra['id']]);
$ok($rf['resumen']['total'] === 0, 'filtrando por otra ruta no queda nada', (string) $rf['resumen']['total']);

$rango = Desvios::entre('2026-09-15', '2026-09-27');
// Nueve y no diez: el bloque anterior dejó el kilometraje dentro de la
// tolerancia, así que ese desvío ya no existe. Es justamente la razón de que
// los desvíos se calculen al mirar y no se guarden en una tabla.
$ok($rango['resumen']['total'] === 9, 'un rango más ancho encuentra los mismos', (string) $rango['resumen']['total']);
$ok($rango['resumen']['por_tipo']['km'] === 0,
    'y el de km desapareció solo al corregirse el dato, sin que nadie lo borrara');
$ok($rango['jornadas'] === 1, 'y cuenta una sola jornada', (string) $rango['jornadas']);

$e = null;
try { Desvios::entre('21-09-2026', '2026-09-21'); } catch (Throwable $x) { $e = $x; }
$ok($e instanceof ErrorValidacion, 'una fecha mal escrita se rechaza', $e === null ? 'pasó' : get_class($e));

// ===========================================================================
$titulo('6b. Una parada adelantada no ensucia a todas las demás');

// El criterio anterior —"su orden es menor que el maximo visto"— cubria la
// parada corrida al final y fallaba en el simetrico: con la ultima hecha
// PRIMERO y despues el resto en orden, marcaba una por cada parada que SI se
// hizo en orden. Diez alertas falsas para un solo hecho.
Db::q("INSERT INTO jornada (id, fecha, ruta_id, chofer_id, estado, abierta_utc, cerrada_utc, creado_utc)
       VALUES (901, '2026-09-28', :r, 900, 'cerrada', '2026-09-28 12:00:00', '2026-09-28 20:00:00', UTC_TIMESTAMP())",
      [':r' => (int) $ruta['id']]);
$T2 = strtotime('2026-09-28 12:00:00 UTC');
// Llegadas: primero la #10, despues 1..9 en orden.
$secuencia = array_merge([10], range(1, 9));
foreach ($secuencia as $k => $orden) {
    Db::q("INSERT INTO parada_ejecucion
             (id, jornada_id, sitio_id, orden, cantidad_plan, cantidad_real, estado, origen, arribo_utc, cierre_utc, conciliacion)
           VALUES (:id, 901, :s, :o, 2, 2, 'ejecutada', 'telefono', :a, :a2, 'doble')",
          [':id' => 8900 + $orden, ':s' => 800 + $orden, ':o' => $orden,
           ':a' => gmdate('Y-m-d H:i:s', $T2 + $k * 600),
           ':a2' => gmdate('Y-m-d H:i:s', $T2 + $k * 600)]);
}
$rOrden = Desvios::entre('2026-09-28', '2026-09-28');
$fuera = array_values(array_filter($rOrden['desvios'], static fn($d) => $d['tipo'] === 'fuera_de_orden'));
$ok(count($fuera) === 1, 'una sola parada fuera de orden, no diez', count($fuera) . ' desvios');
$ok(($fuera[0]['orden'] ?? 0) === 10, 'y es la que efectivamente se adelantó', (string) ($fuera[0]['orden'] ?? 0));

// ===========================================================================
$titulo('6c. El km de la ruta no se le carga a un cliente');

Db::q("UPDATE jornada SET km_odo = :km, km_fuente = 'odometro' WHERE id = 901",
      [':km' => (float) $ruta['km_estimado'] * 1.8]);
$sinFiltro = Desvios::entre('2026-09-28', '2026-09-28');
$ok($sinFiltro['resumen']['por_tipo']['km'] === 1, 'sin filtro, el desvio de km aparece');

$cli = Db::col('SELECT cliente_id FROM sitio WHERE cliente_id IS NOT NULL LIMIT 1');
if ($cli !== null) {
    $conFiltro = Desvios::entre('2026-09-28', '2026-09-28', ['cliente_id' => (int) $cli]);
    $ok($conFiltro['resumen']['por_tipo']['km'] === 0,
        'filtrando por cliente NO: el kilometraje es de la ruta entera, no suyo',
        (string) $conFiltro['resumen']['por_tipo']['km']);
}

// ===========================================================================
$titulo('6d. La jornada sin una sola parada deja de ser invisible');

// El JOIN con parada_ejecucion es interno, asi que el dia en que el cron de
// planificacion fallo era justamente el unico que no aparecia en el informe.
Db::q("INSERT INTO jornada (id, fecha, ruta_id, estado, creado_utc)
       VALUES (902, '2026-09-29', :r, 'cerrada', UTC_TIMESTAMP())", [':r' => (int) $ruta['id']]);
$rVacia = Desvios::entre('2026-09-29', '2026-09-29');
$ok($rVacia['resumen']['total'] === 1, 'aparece como un desvio', (string) $rVacia['resumen']['total']);
$ok($rVacia['desvios'][0]['severidad'] === 'alta', 'de severidad alta');
$ok(str_contains($rVacia['desvios'][0]['detalle'], 'cron de planificación'),
    'y dice cual es la causa probable', $rVacia['desvios'][0]['detalle']);

// ===========================================================================
$titulo('6e. Una fecha con forma de fecha pero inexistente se rechaza');

foreach (['2026-13-45', '2026-02-30', '0000-00-00'] as $mala) {
    $e = null;
    try { Desvios::entre($mala, '2026-09-21'); } catch (Throwable $x) { $e = $x; }
    $ok($e instanceof ErrorValidacion, "'$mala' se rechaza", $e === null ? 'PASO' : get_class($e));
}
$e = null;
try { Desvios::entre('2026-09-30', '2026-09-01'); } catch (Throwable $x) { $e = $x; }
$ok($e instanceof ErrorValidacion, 'y un rango al reves tambien');

// ===========================================================================
$titulo('7. Una jornada sin desvíos no inventa ninguno');
Db::q("DELETE FROM parada_ejecucion WHERE jornada_id IN (901, 902)");
Db::q("DELETE FROM jornada WHERE id IN (901, 902)");
Db::q("UPDATE parada_ejecucion SET estado = 'ejecutada', cantidad_real = cantidad_plan,
         motivo = NULL, conciliacion = 'doble',
         arribo_utc = TIMESTAMP('2026-09-21', SEC_TO_TIME(43200 + orden * 1800)),
         cierre_utc = TIMESTAMP('2026-09-21', SEC_TO_TIME(43200 + orden * 1800))
       WHERE jornada_id = 900");
$limpia = Desvios::entre('2026-09-21', '2026-09-21');
$ok($limpia['resumen']['total'] === 0, 'cero desvíos', (string) $limpia['resumen']['total'] .
    ($limpia['resumen']['total'] > 0 ? ' — ' . json_encode(array_column($limpia['desvios'], 'detalle'), JSON_UNESCAPED_UNICODE) : ''));
$ok($limpia['paradas'] === 10, 'habiendo mirado las diez paradas', (string) $limpia['paradas']);

echo PHP_EOL . ($fallas === 0 ? 'TODO VERDE' : $fallas . ' FALLAS') . PHP_EOL;
exit($fallas === 0 ? 0 : 1);
