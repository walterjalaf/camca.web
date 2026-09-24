<?php
declare(strict_types=1);

/**
 * Verificación ejecutable del paso F3.6 (cuadrillas, personal y equipos).
 *
 * Lo que el plan pide: alerta por vencimiento, y que un activo no pueda estar
 * en dos lugares a la vez. Lo segundo se prueba por las dos puertas: la API
 * (ocho movimientos simultáneos del mismo baño) y la base directamente (un
 * INSERT que intenta abrir una segunda ubicación).
 *
 * Uso:
 *   CAMCA_PRIV=/ruta/a/camca_priv  php tools/prueba_recursos.php
 */

require __DIR__ . '/_prueba.php';

Prueba::preparar('camca_prueba_f36');
$ok = [Prueba::class, 'ok'];
$titulo = [Prueba::class, 'titulo'];
$A = Prueba::supervisor('admin@camca.test', 'admin');
$S = Prueba::supervisor('coord@camca.test', 'supervisor');
$post = static fn(string $r, array $d, ?string $t = null) => Prueba::http('POST', '/api/v1/recursos/' . $r, $d, $t ?? $A['token']);
$hoy = Recursos::hoy();
$dias = static fn(int $n) => gmdate('Y-m-d', strtotime($hoy . ' 12:00:00 UTC') + $n * 86400);

// ===========================================================================
$titulo('1. Personal y vehículos');
$r = $post('persona', ['nombre' => 'Juan Pérez', 'dni' => '30.123.456', 'rol_operativo' => 'chofer', 'legajo' => 'L-01'], $S['token']);
$ok($r['estado'] === 403, 'la coordinación del día no da de alta personal', 'HTTP ' . $r['estado']);
$juan = (int) ($post('persona', ['nombre' => 'Juan Pérez', 'dni' => '30.123.456', 'rol_operativo' => 'chofer', 'legajo' => 'L-01'])['json']['datos']['id'] ?? 0);
$ana = (int) ($post('persona', ['nombre' => 'Ana Gómez', 'dni' => '28111222', 'rol_operativo' => 'ayudante'])['json']['datos']['id'] ?? 0);
$leo = (int) ($post('persona', ['nombre' => 'Leo Díaz', 'dni' => '35999888', 'rol_operativo' => 'chofer'])['json']['datos']['id'] ?? 0);
$ok($juan > 0 && $ana > 0 && $leo > 0, 'tres personas de alta', "$juan, $ana, $leo");
$ok(Db::col('SELECT dni FROM persona WHERE id = :i', [':i' => $juan]) === '30123456', 'el DNI se guarda sin puntos');
$r = $post('persona', ['nombre' => 'Otro Juan', 'dni' => '30123456', 'rol_operativo' => 'chofer']);
$ok($r['estado'] === 409 && ($r['json']['error']['codigo'] ?? '') === 'PERSONA_DUPLICADA', 'un DNI repetido se rechaza');
$r = $post('persona', ['nombre' => 'Sin DNI', 'dni' => '12-34', 'rol_operativo' => 'chofer']);
$ok($r['estado'] === 422, 'un DNI que no tiene 7 u 8 dígitos, también');
$r = $post('vehiculo', ['patente' => 'ab 123 cd', 'descripcion' => 'Camión desagotador']);
$camion = (int) ($r['json']['datos']['id'] ?? 0);
$ok($r['estado'] === 201 && ($r['json']['datos']['patente'] ?? '') === 'AB123CD', 'la patente se normaliza', $r['json']['datos']['patente'] ?? '');
$ok($post('vehiculo', ['patente' => 'AB123CD'])['estado'] === 409 && $post('vehiculo', ['patente' => 'XX'])['estado'] === 422,
    'repetida o mal escrita, no');

// ===========================================================================
$titulo('2. Vencimientos y alertas');
$venc = static fn(string $e, int $id, string $t, string $v) => $post('vencimiento', ['entidad' => $e, 'entidad_id' => $id, 'tipo' => $t, 'vence' => $v], $S['token']);
$ok($venc('persona', $juan, 'licencia', $dias(-1))['estado'] === 201, 'la coordinación carga vencimientos');
$venc('persona', $juan, 'apto_medico', $dias(5));
$venc('persona', $ana, 'apto_medico', $dias(20));
$venc('persona', $leo, 'licencia', $dias(200));
$venc('persona', $leo, 'apto_medico', $dias(200));
$venc('vehiculo', $camion, 'vtv', $dias(90));
$r = $venc('persona', $juan, 'vtv', $dias(10));
$ok($r['estado'] === 422, 'una VTV no se le carga a una persona');

$al = Prueba::http('GET', '/api/v1/recursos', null, $S['token'])['json']['datos']['alertas'] ?? [];
$de = static fn(string $nombre, string $tipo) => array_values(array_filter($al, static fn($a) => $a['nombre'] === $nombre && $a['tipo'] === $tipo))[0]['nivel'] ?? null;
$ok($de('Juan Pérez', 'licencia') === 'vencido', 'licencia vencida ayer → alerta «vencido»');
$ok($de('Juan Pérez', 'apto_medico') === 'urgente', 'apto médico que vence en 5 días → «urgente»');
$ok($de('Ana Gómez', 'apto_medico') === 'proximo', 'en 20 días → «próximo»');
$ok($de('AB123CD', 'seguro') === 'falta' && $de('AB123CD', 'vtv') === null, 'al camión le falta el seguro; la VTV a 90 días no avisa todavía');
$ok($de('Leo Díaz', 'licencia') === null && $de('Leo Díaz', 'apto_medico') === null, 'a Leo, con todo al día, nada');
$ok(($al[0]['nivel'] ?? '') === 'vencido', 'y lo vencido va primero', $al[0]['nombre'] . ' · ' . $al[0]['tipo']);
$ok(Recursos::inhabilitaciones('persona', $juan, $hoy) !== [] && Recursos::inhabilitaciones('persona', $leo, $hoy) === [],
    'Juan no está habilitado para manejar hoy; Leo sí', implode(' ', Recursos::inhabilitaciones('persona', $juan, $hoy)));

// Renovar: el nuevo manda, el anterior queda como historia.
$venc('persona', $juan, 'licencia', $dias(365));
$ok(Recursos::inhabilitaciones('persona', $juan, $hoy) === [], 'renovada la licencia, Juan vuelve a estar habilitado');
$ok((int) Db::col("SELECT COUNT(*) FROM vencimiento WHERE entidad = 'persona' AND entidad_id = :j AND tipo = 'licencia'", [':j' => $juan]) === 2
    && (int) Db::col("SELECT COUNT(*) FROM vencimiento WHERE vigente = :c", [':c' => "persona:$juan:licencia"]) === 1,
    'y la licencia vencida no se borró: queda como historia, con una sola vigente');
try {
    Db::q("INSERT INTO vencimiento (entidad, entidad_id, tipo, vence, vigente, creado_utc) VALUES ('persona', :j, 'licencia', '2030-01-01', :c, UTC_TIMESTAMP())",
          [':j' => $juan, ':c' => "persona:$juan:licencia"]);
    $ok(false, 'la base no admite dos licencias vigentes');
} catch (PDOException) {
    $ok(true, 'la base no admite dos licencias vigentes de la misma persona');
}

// ===========================================================================
$titulo('3. Equipos: un solo lugar a la vez');
$base = (int) Db::col('SELECT id FROM base_operativa ORDER BY id LIMIT 1');
$r = $post('activos', ['tipo' => 'bano', 'prefijo' => 'B-', 'desde' => 1, 'hasta' => 20, 'base_id' => $base]);
$ok($r['estado'] === 201 && ($r['json']['datos']['creados'] ?? 0) === 20, 'se dan de alta 20 baños, B-001 a B-020, en la base');
$r = $post('activos', ['tipo' => 'bano', 'prefijo' => 'B-', 'desde' => 18, 'hasta' => 25, 'base_id' => $base]);
$ok($r['estado'] === 409 && (int) Db::col("SELECT COUNT(*) FROM activo") === 20, 'un lote que pisa identificadores existentes no da de alta ninguno');
$b1 = (int) Db::col("SELECT id FROM activo WHERE identificador = 'B-001'");
$b2 = (int) Db::col("SELECT id FROM activo WHERE identificador = 'B-002'");
$sitios = array_map('intval', array_column(Db::todas('SELECT id FROM sitio ORDER BY id LIMIT 8'), 'id'));

$r = $post('activo/mover', ['activo_id' => $b1, 'sitio_id' => $sitios[0], 'motivo' => 'Obra nueva'], $S['token']);
$ok($r['estado'] === 200 && ($r['json']['datos']['estado'] ?? '') === 'instalado', 'B-001 va a un sitio y queda «instalado»');
$r = $post('activo/mover', ['activo_id' => $b1, 'sitio_id' => $sitios[0]], $S['token']);
$ok($r['estado'] === 409 && ($r['json']['error']['codigo'] ?? '') === 'YA_ESTA_AHI', 'moverlo adonde ya está se avisa');
$r = $post('activo/mover', ['activo_id' => $b1, 'sitio_id' => $sitios[1], 'base_id' => $base], $S['token']);
$ok($r['estado'] === 422, 'a un sitio Y a una base a la vez, no');

try {
    Db::q('INSERT INTO activo_ubicacion (activo_id, sitio_id, desde_utc, abierta) VALUES (:a, :s, UTC_TIMESTAMP(), :a2)',
          [':a' => $b1, ':s' => $sitios[2], ':a2' => $b1]);
    $ok(false, 'la base rechaza una segunda ubicación abierta');
} catch (PDOException) {
    $ok(true, 'la base rechaza un INSERT que abre una segunda ubicación para B-001');
}

// Ocho personas moviendo B-002 al mismo tiempo, cada una a un sitio distinto.
$api = str_replace('\\', '/', Prueba::$api);
file_put_contents(Prueba::$priv . '/mover_concurrente.php', <<<PHP
<?php
require '$api/lib/bootstrap.php';
\$s = (int) \$argv[1];
try { Recursos::mover($b2, \$s, null, 'Carrera', null); echo "movido:\$s\\n"; }
catch (ErrorConflicto \$e) { echo \$e->codigo, "\\n"; }
PHP);
$procs = [];
foreach ($sitios as $s) {
    $p = proc_open(Prueba::php() . ' ' . escapeshellarg(Prueba::$priv . '/mover_concurrente.php') . ' ' . $s,
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tub, null, array_merge(getenv(), ['CAMCA_PRIV' => Prueba::$priv]));
    $procs[] = [$p, $tub];
}
$salidas = [];
foreach ($procs as [$p, $tub]) {
    $salidas[] = trim((string) stream_get_contents($tub[1]) . stream_get_contents($tub[2]));
    fclose($tub[1]); fclose($tub[2]); proc_close($p);
}
$movidos = array_filter($salidas, static fn($s) => str_starts_with($s, 'movido:'));
$abiertas = (int) Db::col('SELECT COUNT(*) FROM activo_ubicacion WHERE activo_id = :a AND hasta_utc IS NULL', [':a' => $b2]);
$final = (int) Db::col('SELECT sitio_id FROM activo_ubicacion WHERE abierta = :a', [':a' => $b2]);
$ok(count($movidos) >= 1 && !array_diff($salidas, $movidos) && $abiertas === 1,
    'ocho movimientos simultáneos: se aplican de a uno y al final hay UNA sola ubicación abierta', count($movidos) . ' movimientos · ' . $abiertas . ' abierta');
$ok($final === (int) Db::col('SELECT sitio_id FROM activo WHERE id = :a', [':a' => $b2]), 'y la ficha del baño dice el mismo lugar que su historia');
$ok((int) Db::col('SELECT COUNT(*) FROM activo_ubicacion WHERE activo_id = :a', [':a' => $b2]) === count($movidos) + 1,
    'la historia tiene un tramo por movimiento, más el del alta', (string) (count($movidos) + 1));
$ok(Recursos::verificar() === [], 'ningún equipo en dos lugares en un mismo momento, en toda la historia',
    implode(' | ', array_column(Recursos::verificar(), 'detalle')));

// ===========================================================================
$titulo('4. Mantenimiento y baja');
$r = $post('activo/estado', ['activo_id' => $b1, 'estado' => 'mantenimiento'], $S['token']);
$ok($r['estado'] === 409 && ($r['json']['error']['codigo'] ?? '') === 'ACTIVO_INSTALADO', 'un baño instalado no pasa a mantenimiento sin traerlo antes');
$post('activo/mover', ['activo_id' => $b1, 'base_id' => $base, 'motivo' => 'Vuelve roto'], $S['token']);
$ok($post('activo/estado', ['activo_id' => $b1, 'estado' => 'mantenimiento', 'motivo' => 'Tapa rota'], $S['token'])['estado'] === 200,
    'en la base, sí');
$ok($post('activo/estado', ['activo_id' => $b1, 'estado' => 'baja'], $S['token'])['estado'] === 422, 'una baja sin motivo, no');
$post('activo/estado', ['activo_id' => $b1, 'estado' => 'baja', 'motivo' => 'Casco fisurado'], $S['token']);
$r = $post('activo/mover', ['activo_id' => $b1, 'sitio_id' => $sitios[0]], $S['token']);
$ok($r['estado'] === 409 && ($r['json']['error']['codigo'] ?? '') === 'ACTIVO_DE_BAJA', 'y uno de baja ya no se mueve a ningún lado');

// ===========================================================================
$titulo('5. Cuadrillas');
$c1 = (int) ($post('cuadrilla', ['nombre' => 'Cuadrilla Norte'], $S['token'])['json']['datos']['id'] ?? 0);
$c2 = (int) ($post('cuadrilla', ['nombre' => 'Cuadrilla Sur'], $S['token'])['json']['datos']['id'] ?? 0);
$ok($post('cuadrilla', ['nombre' => 'Cuadrilla Norte'], $S['token'])['estado'] === 409, 'dos cuadrillas con el mismo nombre, no');
$post('cuadrilla/miembro', ['cuadrilla_id' => $c1, 'persona_id' => $juan], $S['token']);
$post('cuadrilla/miembro', ['cuadrilla_id' => $c1, 'persona_id' => $ana], $S['token']);
$r = $post('cuadrilla/miembro', ['cuadrilla_id' => $c2, 'persona_id' => $juan], $S['token']);
$ok($r['estado'] === 409 && ($r['json']['error']['codigo'] ?? '') === 'EN_OTRA_CUADRILLA',
    'Juan no puede estar en dos cuadrillas a la vez', $r['json']['error']['mensaje'] ?? '');
$post('cuadrilla/quitar', ['persona_id' => $juan], $S['token']);
$ok($post('cuadrilla/miembro', ['cuadrilla_id' => $c2, 'persona_id' => $juan], $S['token'])['estado'] === 201, 'sacado de la Norte, entra en la Sur');

$l = Prueba::http('GET', '/api/v1/recursos', null, $S['token'])['json']['datos'] ?? [];
$norte = array_values(array_filter($l['cuadrillas'] ?? [], static fn($c) => $c['nombre'] === 'Cuadrilla Norte'))[0] ?? [];
$ok(array_column($norte['miembros'] ?? [], 'nombre') === ['Ana Gómez'], 'la lista muestra cada cuadrilla con sus miembros actuales');
$ok(count($l['activos'] ?? []) === 20 && count($l['personas'] ?? []) === 3, 'y el inventario completo');
$ok(Auditoria::verificarCadena()['problemas'] === [] && (int) Db::col("SELECT COUNT(*) FROM auditoria WHERE entidad IN ('activo','vencimiento','cuadrilla','persona')") > 10,
    'cada alta, movimiento, vencimiento y cambio de cuadrilla quedó auditado');
// ===========================================================================
$titulo('6. Cargas simultáneas de vencimientos de personas distintas');
// Revisión de la Fase 3: la carga buscaba el vigente anterior con
// SELECT … FOR UPDATE sobre una clave única que todavía no existe. Eso toma
// un lock de HUECO, y dos cargas de personas distintas cuyas claves caen en
// el mismo hueco se bloquean mutuamente al insertar: deadlock.
$nuevas = [];
for ($i = 1; $i <= 16; $i++) {
    Db::q("INSERT INTO persona (nombre, dni, rol_operativo, activa, creado_utc) VALUES (:n, :d, 'ayudante', 1, UTC_TIMESTAMP())",
          [':n' => "Ayudante $i", ':d' => (string) (40000000 + $i)]);
    $nuevas[] = Db::insertarId();
}
$contar = static function (): int {
    $n = 0;
    foreach (glob(Prueba::$priv . '/logs/*.ndjson') ?: [] as $f) $n += preg_match_all('/"evento":"tx_reintento"/', (string) @file_get_contents($f));
    return $n;
};
$reintentosAntes = $contar();
file_put_contents(Prueba::$priv . '/vencimiento_concurrente.php', <<<PHP
<?php
require '$api/lib/bootstrap.php';
\$p = (int) \$argv[1];
usleep(200000 - (int) (microtime(true) * 1e6) % 200000);   // arrancan juntos
try { Recursos::cargarVencimiento('persona', \$p, 'apto_medico', '2027-06-30', null, null); echo 'ok', PHP_EOL; }
catch (Throwable \$e) { echo get_class(\$e), ' ', \$e->getMessage(), PHP_EOL; }
PHP);
$procs = [];
foreach ($nuevas as $pid) {
    $p = proc_open(Prueba::php() . ' ' . escapeshellarg(Prueba::$priv . '/vencimiento_concurrente.php') . ' ' . $pid,
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tub, null, array_merge(getenv(), ['CAMCA_PRIV' => Prueba::$priv]));
    $procs[] = [$p, $tub];
}
$salidas = [];
foreach ($procs as [$p, $tub]) {
    $salidas[] = trim((string) stream_get_contents($tub[1]) . stream_get_contents($tub[2]));
    fclose($tub[1]); fclose($tub[2]); proc_close($p);
}
$fallas = array_values(array_filter($salidas, static fn($x) => $x !== 'ok'));
$ok($fallas === [], 'dieciséis cargas simultáneas de personas distintas: las dieciséis entran', implode(' | ', $fallas));
$ok($contar() === $reintentosAntes, 'y ninguna tuvo que reintentarse por un deadlock', (string) ($contar() - $reintentosAntes) . ' reintentos');
$ok((int) Db::col("SELECT COUNT(*) FROM vencimiento WHERE tipo = 'apto_medico' AND vigente IS NOT NULL AND entidad = 'persona' AND entidad_id IN (" .
    implode(',', $nuevas) . ')') === 16, 'y queda un apto médico vigente por persona');

// ===========================================================================
$titulo('7. Numeración de lotes y bajas en obra (revisión de la Fase 3)');
$r = $post('activos', ['tipo' => 'modulo_habitacional', 'prefijo' => 'M-', 'desde' => 600, 'hasta' => 620, 'base_id' => $base]);
$ok($r['estado'] === 201, 'módulos M-600 a M-620');
// El ancho salía de «hasta»: 610-1005 daba M-0610…, el mismo módulo con dos nombres.
$r = $post('activos', ['tipo' => 'modulo_habitacional', 'prefijo' => 'M-', 'desde' => 610, 'hasta' => 1005, 'base_id' => $base]);
$ok($r['estado'] === 409 && ($r['json']['error']['codigo'] ?? '') === 'ACTIVO_DUPLICADO' && str_contains($r['json']['error']['mensaje'] ?? '', 'M-610'),
    'un lote que repite números con otro ancho (M-0610 = M-610) se rechaza entero', $r['json']['error']['mensaje'] ?? 'HTTP ' . $r['estado']);
$r = $post('activos', ['tipo' => 'modulo_habitacional', 'prefijo' => 'M-', 'desde' => 621, 'hasta' => 1005, 'base_id' => $base]);
$ok($r['estado'] === 201 && Db::col("SELECT id FROM activo WHERE identificador = 'M-1005'") !== null && Db::col("SELECT id FROM activo WHERE identificador = 'M-0621'") === null,
    'lo que sigue entra con el ancho que ya usa ese prefijo: M-621 … M-1005');
$m = (int) Db::col("SELECT id FROM activo WHERE identificador = 'M-600'");
$post('activo/mover', ['activo_id' => $m, 'sitio_id' => $sitios[1], 'motivo' => 'Obra'], $S['token']);
$r = $post('activo/estado', ['activo_id' => $m, 'estado' => 'baja', 'motivo' => 'Se incendió en la obra'], $S['token']);
$ok($r['estado'] === 200 && (int) Db::col('SELECT COUNT(*) FROM activo_ubicacion WHERE abierta = :a', [':a' => $m]) === 0
    && Db::col('SELECT sitio_id FROM activo WHERE id = :a', [':a' => $m]) === null,
    'un módulo dado de baja en la obra deja de figurar ahí: no queda «instalado» para siempre');
$ok(Recursos::verificar() === [], 'y el verificador está conforme: lo de baja no está en ningún lado, lo demás en uno solo',
    implode(' | ', array_column(Recursos::verificar(), 'detalle')));

$ok(Prueba::errores500() === 0, 'cero respuestas 500 en toda la prueba', (string) Prueba::errores500());
Prueba::fin();
