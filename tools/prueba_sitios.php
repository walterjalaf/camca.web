<?php
declare(strict_types=1);

/**
 * Verificación ejecutable del alta de clientes y de sus puntos desde el panel
 * (supuesto S36, paso FC.0: cierra la Fase 5 antes de la certificación de Juli).
 *
 * Hasta acá los clientes y sus puntos salían sólo del dataset de la
 * instalación: Los Azules no estaba y la única forma de cargarlo era por SQL,
 * sin las validaciones (coordenada, nombre repetido, código SIT) ni la
 * auditoría encadenada. Se prueba por HTTP lo que la coordinación hace desde
 * la ficha del cliente, y lo que la baja de un punto vuelve alcanzable: que
 * no se le instale un equipo después.
 *
 * Uso:
 *   CAMCA_PRIV=/ruta/a/camca_priv  php tools/prueba_sitios.php
 */

require __DIR__ . '/_prueba.php';

Prueba::preparar('camca_prueba_sitios');
$ok = [Prueba::class, 'ok'];
$titulo = [Prueba::class, 'titulo'];
$cod = static fn(array $r): string => (string) ($r['json']['error']['codigo'] ?? ('HTTP ' . $r['estado']));
$eslabones = static fn(string $entidad, int $id, string $accion): int => (int) Db::col(
    'SELECT COUNT(*) FROM auditoria WHERE entidad = :e AND entidad_id = :i AND accion = :a',
    [':e' => $entidad, ':i' => $id, ':a' => $accion]
);

$S = Prueba::supervisor('coord@camca.test', 'supervisor')['token'];
$A = Prueba::supervisor('admin@camca.test', 'admin')['token'];
$C = Prueba::supervisor('chofer@camca.test', 'chofer')['token'];
$post = static fn(string $ruta, array $cuerpo, ?string $t = null) => Prueba::http('POST', '/api/v1' . $ruta, $cuerpo, $t ?? $S);

// ===========================================================================
$titulo('1. Alta de un cliente, sólo con el nombre');
$r = $post('/cliente/nuevo', ['nombre' => '  Los   Azules ']);
$ok($r['estado'] === 201, 'la coordinación da de alta un cliente', 'HTTP ' . $r['estado']);
$azules = (int) ($r['json']['datos']['id'] ?? 0);
$ok(($r['json']['datos']['nombre'] ?? '') === 'Los Azules', 'el nombre se guarda sin los espacios de más', (string) ($r['json']['datos']['nombre'] ?? ''));
$ok(($r['json']['datos']['provisorio'] ?? false) === true, 'nace provisorio: le faltan los datos fiscales');
$ok(($r['json']['datos']['puntos'] ?? null) === [], 'y sin puntos');
$ok($eslabones('cliente', $azules, 'creado') === 1, 'el alta deja su eslabón de auditoría');

$r = $post('/cliente/nuevo', ['nombre' => 'los azúles']);
$ok($r['estado'] === 409 && $cod($r) === 'CLIENTE_REPETIDO', 'el mismo nombre con otras mayúsculas o acentos se rechaza', $cod($r));
$r = $post('/cliente/nuevo', ['nombre' => 'X']);
$ok($r['estado'] === 422, 'un nombre de una letra, también', 'HTTP ' . $r['estado']);
$ok((int) Db::col("SELECT COUNT(*) FROM cliente WHERE nombre = 'Los Azules'") === 1, 'queda un solo «Los Azules» en la base');

// ===========================================================================
$titulo('2. Los puntos del cliente');
$r = $post('/sitio', ['cliente_id' => $azules, 'nombre' => 'Km 14', 'lat' => -30.25, 'lon' => -70.45]);
$ok($r['estado'] === 201, 'se agrega un punto con su coordenada', 'HTTP ' . $r['estado']);
$km14 = (int) ($r['json']['datos']['id'] ?? 0);
$ok(($r['json']['datos']['codigo'] ?? '') === sprintf('SIT-%04d', $km14), 'su código sale del id, como los del dataset', (string) ($r['json']['datos']['codigo'] ?? ''));
$ok((int) ($r['json']['datos']['radio_m'] ?? 0) === 50, 'sin radio, toma 50 m');
$ok(array_key_exists('aviso', $r['json']['datos'] ?? []) && $r['json']['datos']['aviso'] === null, 'lejos de todo, no avisa nada');
$ok($eslabones('sitio', $km14, 'creado') === 1, 'el alta del punto deja su eslabón');

$r = $post('/sitio', ['cliente_id' => $azules, 'nombre' => 'Km 14,2', 'lat' => -30.2502, 'lon' => -70.4501, 'radio_m' => 60]);
$km142 = (int) ($r['json']['datos']['id'] ?? 0);
$ok($r['estado'] === 201 && str_contains((string) ($r['json']['datos']['aviso'] ?? ''), 'Km 14'),
    'uno pegado a otro se acepta, pero avisa que el teléfono los puede confundir', (string) ($r['json']['datos']['aviso'] ?? ''));

$r = $post('/sitio', ['cliente_id' => $azules, 'nombre' => 'km 14', 'lat' => -31.2, 'lon' => -69.1]);
$ok($r['estado'] === 409 && $cod($r) === 'PUNTO_REPETIDO', 'otro punto con el mismo nombre en el mismo cliente, no', $cod($r));
$r = $post('/sitio', ['cliente_id' => $azules, 'nombre' => 'En el mar', 'lat' => 0, 'lon' => 0]);
$ok($r['estado'] === 422, 'la coordenada (0, 0), que es la que queda cuando no se copió, no', 'HTTP ' . $r['estado']);
$r = $post('/sitio', ['cliente_id' => $azules, 'nombre' => 'Radio chico', 'lat' => -31.3, 'lon' => -69.3, 'radio_m' => 10]);
$ok($r['estado'] === 422, 'un radio de 10 m, tampoco (mínimo 20)', 'HTTP ' . $r['estado']);
$r = $post('/sitio', ['cliente_id' => $azules, 'nombre' => 'Radio grande', 'lat' => -31.3, 'lon' => -69.3, 'radio_m' => 2001]);
$ok($r['estado'] === 422, 'ni uno de más de 2 km', 'HTTP ' . $r['estado']);

$r = $post('/sitio', ['id' => $km14, 'nombre' => 'Km 14', 'lat' => -30.2505, 'lon' => -70.4505, 'radio_m' => 80]);
$ok($r['estado'] === 200 && abs((float) ($r['json']['datos']['lat'] ?? 0) + 30.2505) < 1e-6 && (int) ($r['json']['datos']['radio_m'] ?? 0) === 80,
    'corregir la coordenada y el radio de un punto', 'HTTP ' . $r['estado']);
$ok($eslabones('sitio', $km14, 'editado') === 1, 'la corrección deja su eslabón con el antes y el ahora');

$otro = (int) ($post('/cliente/nuevo', ['nombre' => 'Otro Cliente'])['json']['datos']['id'] ?? 0);
$r = $post('/sitio', ['id' => $km14, 'cliente_id' => $otro, 'nombre' => 'Km 14', 'lat' => -30.2505, 'lon' => -70.4505]);
$ok($r['estado'] === 422, 'un punto no cambia de cliente (eso es una fusión)', 'HTTP ' . $r['estado']);

Db::q('UPDATE cliente SET activo = 0, fusionado_en = :d WHERE id = :o', [':d' => $azules, ':o' => $otro]);
$r = $post('/sitio', ['cliente_id' => $otro, 'nombre' => 'Punto huérfano', 'lat' => -31.4, 'lon' => -69.4]);
$ok($r['estado'] === 409 && $cod($r) === 'CLIENTE_FUSIONADO', 'a un cliente fusionado no se le cargan puntos', $cod($r));

// ===========================================================================
$titulo('3. «Baño por baño» y lo que ve el teléfono');
$r = $post('/cliente', ['id' => $azules, 'registro_por_unidad' => true]);
$ok($r['estado'] === 200 && ($r['json']['datos']['registro_por_unidad'] ?? false) === true, 'la casilla «Baño por baño» se guarda', 'HTTP ' . $r['estado']);
$r = Prueba::http('GET', '/api/v1/clientes', null, $S);
$fila = array_values(array_filter($r['json']['datos']['clientes'] ?? [], static fn($c) => (int) $c['id'] === $azules))[0] ?? [];
$ok(($fila['registro_por_unidad'] ?? false) === true && count($fila['puntos'] ?? []) === 2, 'y la lista la devuelve, con sus dos puntos');
$delTelefono = array_values(array_filter(Servicio::puntos($azules), static fn($p) => $p['id'] === $km14));
$ok($delTelefono !== [] && $delTelefono[0]['del_cliente'] && $delTelefono[0]['registro_por_unidad'],
    'el teléfono ofrece el punto nuevo, primero entre los del cliente y baño por baño');

// ===========================================================================
$titulo('4. Dar de baja un punto');
$base = (int) Db::col('SELECT id FROM base_operativa ORDER BY id LIMIT 1');
$r = $post('/recursos/activos', ['tipo' => 'bano', 'prefijo' => 'B', 'desde' => 901, 'hasta' => 902, 'base_id' => $base], $A);
$ok($r['estado'] === 201, 'administración da de alta dos baños en una base', 'HTTP ' . $r['estado']);
$b901 = (int) Db::col("SELECT id FROM activo WHERE tipo = 'bano' AND identificador LIKE '%901'");
$b902 = (int) Db::col("SELECT id FROM activo WHERE tipo = 'bano' AND identificador LIKE '%902'");
$r = $post('/recursos/activo/mover', ['activo_id' => $b901, 'sitio_id' => $km14]);
$ok($r['estado'] === 200, 'la coordinación instala uno en Km 14', 'HTTP ' . $r['estado']);
$r = $post('/sitio/estado', ['id' => $km14, 'activo' => false]);
$ok($r['estado'] === 409 && $cod($r) === 'PUNTO_CON_BANIOS', 'con un equipo instalado no se da de baja', $cod($r));

$cuadrilla = (int) (function (): int {
    Db::q("INSERT INTO cuadrilla (nombre, activa, creado_utc) VALUES ('Cuadrilla de prueba', 1, UTC_TIMESTAMP())");
    return Db::insertarId();
})();
Db::q("INSERT INTO campana (nombre, cliente_id, sitio_id, desde, hasta, cuadrilla_id, estado, creado_utc)
       VALUES ('Campaña Km 14,2', :c, :s, :d, :h, :q, 'planificada', UTC_TIMESTAMP())",
      [':c' => $azules, ':s' => $km142, ':d' => Recursos::hoy(), ':h' => Recursos::hoy(), ':q' => $cuadrilla]);
$r = $post('/sitio/estado', ['id' => $km142, 'activo' => false]);
$ok($r['estado'] === 409 && $cod($r) === 'PUNTO_EN_CAMPANA', 'el punto de una campaña que no terminó, tampoco', $cod($r));

$r = $post('/sitio', ['cliente_id' => $azules, 'nombre' => 'Barrealito', 'lat' => -31.9, 'lon' => -69.4]);
$barrealito = (int) ($r['json']['datos']['id'] ?? 0);
$r = $post('/sitio/estado', ['id' => $barrealito, 'activo' => false]);
$ok($r['estado'] === 200 && ($r['json']['datos']['activo'] ?? true) === false, 'uno libre sí se da de baja', 'HTTP ' . $r['estado']);
$ok($eslabones('sitio', $barrealito, 'baja') === 1, 'y la baja deja su eslabón');
$ok(array_filter(Servicio::puntos($azules), static fn($p) => $p['id'] === $barrealito) === [], 'el teléfono deja de ofrecerlo');

$r = $post('/recursos/activo/mover', ['activo_id' => $b902, 'sitio_id' => $barrealito]);
$ok($r['estado'] === 409 && $cod($r) === 'PUNTO_DE_BAJA', 'a un punto dado de baja no se le instala un baño (antes se podía)', $cod($r));
$ok(Db::col('SELECT sitio_id FROM activo WHERE id = :a', [':a' => $b902]) === null, 'y el baño sigue en la base');
$r = Prueba::http('GET', '/api/v1/recursos', null, $S);
$destinos = array_map('intval', array_column($r['json']['datos']['sitios'] ?? [], 'id'));
$ok(in_array($km14, $destinos, true) && !in_array($barrealito, $destinos, true), 'Recursos no lo ofrece como destino');

$r = $post('/sitio/estado', ['id' => $barrealito, 'activo' => true]);
$ok($r['estado'] === 200 && ($r['json']['datos']['activo'] ?? false) === true, 'se vuelve a dar de alta', 'HTTP ' . $r['estado']);
$r = $post('/recursos/activo/mover', ['activo_id' => $b902, 'sitio_id' => $barrealito]);
$ok($r['estado'] === 200, 'y ahí sí recibe el baño', 'HTTP ' . $r['estado']);

Db::q("INSERT INTO activo (tipo, identificador, sitio_id, estado, creado_utc) VALUES ('garita', 'G-901', :s, 'instalado', UTC_TIMESTAMP())", [':s' => $barrealito]);
$r = Prueba::http('GET', '/api/v1/clientes', null, $S);
$fila = array_values(array_filter($r['json']['datos']['clientes'] ?? [], static fn($c) => (int) $c['id'] === $azules))[0] ?? [];
$puntoB = array_values(array_filter($fila['puntos'] ?? [], static fn($p) => (int) $p['id'] === $barrealito))[0] ?? [];
$ok((int) ($puntoB['banios'] ?? -1) === 1, 'la ficha cuenta sólo los baños: una garita en el punto no suma', (string) ($puntoB['banios'] ?? ''));

// ===========================================================================
$titulo('5. La campaña con su punto');
$r = $post('/campana', ['nombre' => 'Campaña ajena', 'cliente_id' => $azules, 'sitio_id' => (int) Db::col('SELECT id FROM sitio WHERE cliente_id <> :c AND activo = 1 LIMIT 1', [':c' => $azules]),
    'desde' => Recursos::hoy(), 'hasta' => Recursos::hoy(), 'cuadrilla_id' => $cuadrilla]);
$ok($r['estado'] === 422 && isset($r['json']['error']['campos']['sitio_id']), 'el punto de una campaña tiene que ser de su cliente', 'HTTP ' . $r['estado']);
$r = Prueba::http('GET', '/api/v1/asignaciones?desde=' . Recursos::hoy() . '&hasta=' . Recursos::hoy(), null, $S);
$ofrecidos = array_values(array_filter($r['json']['datos']['sitios'] ?? [], static fn($s) => (int) $s['cliente_id'] === $azules));
$ok(count($ofrecidos) === 3, 'Planificación ofrece los puntos activos de cada cliente para elegir', (string) count($ofrecidos));

// ===========================================================================
$titulo('6. Quién puede');
foreach (['/cliente/nuevo' => ['nombre' => 'Intruso'], '/sitio' => ['cliente_id' => $azules, 'nombre' => 'Intruso', 'lat' => -31.5, 'lon' => -69.5],
          '/sitio/estado' => ['id' => $km14, 'activo' => false]] as $ruta => $cuerpo) {
    $r = $post($ruta, $cuerpo, $C);
    $ok($r['estado'] === 403, "un chofer no puede POST $ruta", 'HTTP ' . $r['estado']);
}
Db::q("INSERT INTO usuario (rol, nombre, email, pass_hash, cliente_id, activo, creado_utc)
       VALUES ('cliente', 'Portal', 'portal@azules.test', :h, :c, 1, UTC_TIMESTAMP())",
      [':h' => password_hash('clave-de-prueba-12', PASSWORD_BCRYPT), ':c' => $azules]);
$P = Sesion::crear(Db::insertarId(), 'cliente')['token'];
$r = $post('/sitio', ['cliente_id' => $azules, 'nombre' => 'Intruso', 'lat' => -31.5, 'lon' => -69.5], $P);
$ok($r['estado'] === 404, 'el portal del cliente no ve la ruta (404, como todo lo de la oficina)', 'HTTP ' . $r['estado']);
$ok((int) Db::col("SELECT COUNT(*) FROM sitio WHERE nombre = 'Intruso'") === 0 && (int) Db::col("SELECT COUNT(*) FROM cliente WHERE nombre = 'Intruso'") === 0,
    'y nada de eso quedó en la base');

$ok(Auditoria::verificarCadena()['problemas'] === [], 'la cadena de auditoría sigue íntegra');
$ok(Prueba::errores500() === 0, 'ningún error 500 en el servidor');

Prueba::fin();
