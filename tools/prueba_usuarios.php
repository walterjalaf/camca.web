<?php
declare(strict_types=1);

/**
 * Verificación ejecutable de la administración de usuarios y teléfonos
 * (cierre, F4.6; deuda de la Fase 0).
 *
 * El circuito de verdad de la puesta en marcha: administración da de alta un
 * chofer y alguien de la oficina; la coordinación emite el código, el chofer
 * lo canjea en su teléfono con su PIN y entra; el teléfono se pierde y se
 * revoca en el acto. Y los bordes: nadie se da de baja a sí mismo, dos bajas
 * cruzadas no dejan la plataforma sin administrador, una contraseña nueva
 * corta las sesiones viejas y una baja corta también los teléfonos.
 *
 * Uso:
 *   CAMCA_PRIV=/ruta/a/camca_priv  php tools/prueba_usuarios.php
 */

require __DIR__ . '/_prueba.php';

Prueba::preparar('camca_prueba_usuarios');
$ok = [Prueba::class, 'ok'];
$titulo = [Prueba::class, 'titulo'];
$A = Prueba::supervisor('direccion@camca.test', 'admin');
$S = Prueba::supervisor('coord@camca.test', 'supervisor');
$post = static fn(string $r, array $d, string $t) => Prueba::http('POST', '/api/v1' . $r, $d, $t);
$codigo = static fn(array $r) => $r['json']['error']['codigo'] ?? ('HTTP ' . $r['estado']);
$login = static fn(string $email, string $clave) => Prueba::http('POST', '/api/v1/auth/clave', ['email' => $email, 'clave' => $clave]);
$lista = static fn(string $t) => array_column(Prueba::http('GET', '/api/v1/usuarios', null, $t)['json']['datos']['usuarios'] ?? [], null, 'id');

// ===========================================================================
$titulo('1. Alta');
Db::q("INSERT INTO persona (nombre, dni, rol_operativo, activa, creado_utc) VALUES ('Juan Pérez', '30123456', 'chofer', 1, UTC_TIMESTAMP())");
$persona = Db::insertarId();
$ok($post('/usuario', ['rol' => 'chofer', 'nombre' => 'Juan Pérez'], $S['token'])['estado'] === 403, 'la coordinación no da de alta usuarios');
$r = $post('/usuario', ['rol' => 'chofer', 'nombre' => 'Juan Pérez', 'legajo' => 'L-07', 'persona_id' => $persona], $A['token']);
$chofer = (int) ($r['json']['datos']['id'] ?? 0);
$ok($r['estado'] === 201 && array_key_exists('clave', $r['json']['datos'] ?? []) && $r['json']['datos']['clave'] === null, 'administración da de alta al chofer: sin contraseña, entra con PIN');
$ok((int) Db::col('SELECT usuario_id FROM persona WHERE id = :p', [':p' => $persona]) === $chofer, 'y queda atado a su ficha de Recursos (licencia, apto)');
$r = $post('/usuario', ['rol' => 'supervisor', 'nombre' => 'Laura Coordinadora', 'email' => 'Laura@CAMCA.test'], $A['token']);
$laura = (int) ($r['json']['datos']['id'] ?? 0);
$claveLaura = (string) ($r['json']['datos']['clave'] ?? '');
$ok($r['estado'] === 201 && preg_match('/^Camca-[a-z2-9]{4}-[a-z2-9]{4}-[a-z2-9]{4}$/', $claveLaura) === 1,
    'a la oficina se le genera una contraseña, que se muestra una sola vez', $claveLaura);
$ok($login('laura@camca.test', $claveLaura)['estado'] === 200, 'y con ella entra (el email se guarda en minúsculas)');
$ok(!str_contains(Prueba::http('GET', '/api/v1/usuarios', null, $A['token'])['cuerpo'], $claveLaura)
    && !str_contains((string) Db::col('SELECT pass_hash FROM usuario WHERE id = :i', [':i' => $laura]), $claveLaura),
    'la contraseña no vuelve a aparecer: ni en la lista ni en claro en la base');
$ok($codigo($post('/usuario', ['rol' => 'supervisor', 'nombre' => 'Otra Laura', 'email' => 'laura@camca.test'], $A['token'])) === 'USUARIO_DUPLICADO'
    && $post('/usuario', ['rol' => 'supervisor', 'nombre' => 'Sin mail'], $A['token'])['estado'] === 422
    && $post('/usuario', ['rol' => 'cliente', 'nombre' => 'Un cliente', 'email' => 'c@x.test'], $A['token'])['estado'] === 422,
    'email repetido, oficina sin email o un «cliente» por acá: rechazados');

// ===========================================================================
$titulo('2. El teléfono del chofer');
$r = $post('/dispositivo/codigo', ['usuario_id' => $chofer], $S['token']);
$cod = (string) ($r['json']['datos']['codigo'] ?? '');
$ok($r['estado'] === 201 && preg_match('/^[0-9A-Z]{4}-[0-9A-Z]{4}$/', $cod) === 1, 'la coordinación emite el código para activar el teléfono', $cod);
$ok(($lista($S['token'])[$chofer]['codigos_vigentes'] ?? 0) === 1, 'la lista muestra que tiene un código sin usar');
$canje = Prueba::http('POST', '/api/v1/dispositivo/reclamar', ['codigo' => strtolower($cod), 'pin' => '482915', 'etiqueta' => 'Moto G de Juan', 'plataforma' => 'android']);
$secreto = (string) ($canje['json']['datos']['dispositivo'] ?? '');
$ok($canje['estado'] === 201 && $secreto !== '', 'el chofer lo canjea en su teléfono con su PIN');
$tel = $lista($S['token'])[$chofer]['telefonos'][0] ?? [];
$ok(($tel['etiqueta'] ?? '') === 'Moto G de Juan', 'y el teléfono aparece en su ficha', $tel['etiqueta'] ?? '');
$pin = Prueba::http('POST', '/api/v1/auth/pin', ['dispositivo' => $secreto, 'pin' => '482915']);
$tokChofer = (string) ($pin['json']['datos']['token'] ?? '');
$ok($pin['estado'] === 200 && Prueba::http('GET', '/api/v1/dia', null, $tokChofer)['estado'] !== 401, 'entra con el PIN y baja su día');
$ok(Prueba::http('GET', '/api/v1/usuarios', null, $tokChofer)['estado'] === 403, 'un chofer no ve la lista de usuarios');
$ok($post('/dispositivo/revocar', ['dispositivo_id' => (int) $tel['id']], $S['token'])['estado'] === 200, 'se pierde el teléfono: la coordinación lo revoca');
$ok(Prueba::http('GET', '/api/v1/dia', null, $tokChofer)['estado'] === 401
    && Prueba::http('POST', '/api/v1/auth/pin', ['dispositivo' => $secreto, 'pin' => '482915'])['estado'] === 401,
    'la sesión de ese teléfono deja de valer en el acto, y su PIN ya no abre nada');
$ok($codigo($post('/dispositivo/revocar', ['dispositivo_id' => (int) $tel['id']], $S['token'])) === 'YA_REVOCADO', 'revocarlo dos veces, no');

// ===========================================================================
$titulo('3. Contraseñas');
$sesLaura = (string) ($login('laura@camca.test', $claveLaura)['json']['datos']['token'] ?? '');
$ok($post('/usuario/clave', ['usuario_id' => $laura], $S['token'])['estado'] === 403, 'la coordinación no regenera contraseñas');
$ok($codigo($post('/usuario/clave', ['usuario_id' => $laura], $A['token'])) === 'VALIDACION'
    && $codigo($post('/usuario/clave', ['usuario_id' => $laura, 'mi_clave' => 'no-es-la-mia'], $A['token'])) === 'VALIDACION',
    'regenerar la contraseña de alguien pide la propia: sin ella o con otra, no (una sesión robada no alcanza)');
$r = $post('/usuario/clave', ['usuario_id' => $laura, 'mi_clave' => 'clave-de-prueba-12'], $A['token']);
$claveNueva = (string) ($r['json']['datos']['clave'] ?? '');
$ok($r['estado'] === 200 && $claveNueva !== $claveLaura, 'administración le genera otra a Laura (la perdió)');
$ok($login('laura@camca.test', $claveLaura)['estado'] === 401 && Prueba::http('GET', '/api/v1/usuarios', null, $sesLaura)['estado'] === 401,
    'la vieja ya no entra, y la sesión que tenía abierta se cortó');
$ok($post('/usuario/clave', ['usuario_id' => $chofer, 'mi_clave' => 'clave-de-prueba-12'], $A['token'])['estado'] === 404, 'un chofer no tiene contraseña que regenerar');
$s1 = (string) ($login('laura@camca.test', $claveNueva)['json']['datos']['token'] ?? '');
$s2 = (string) ($login('laura@camca.test', $claveNueva)['json']['datos']['token'] ?? '');
$ok($post('/auth/clave/cambiar', ['actual' => 'no-es-esta-clave', 'nueva' => 'una clave larga y mía'], $s1)['estado'] === 422
    && $post('/auth/clave/cambiar', ['actual' => $claveNueva, 'nueva' => 'corta'], $s1)['estado'] === 422,
    'cambiar la propia: con la actual equivocada o una nueva corta, no');
$ok($post('/auth/clave/cambiar', ['actual' => $claveNueva, 'nueva' => 'la de Laura, larga y propia'], $s1)['estado'] === 200, 'Laura pone la suya');
$ok($login('laura@camca.test', 'la de Laura, larga y propia')['estado'] === 200 && Prueba::http('GET', '/api/v1/usuarios', null, $s1)['estado'] === 200
    && Prueba::http('GET', '/api/v1/usuarios', null, $s2)['estado'] === 401,
    'entra con la suya; la sesión desde la que la cambió sigue, la de la otra computadora se cortó');

// ===========================================================================
$titulo('4. Bajas');
$ok($codigo($post('/usuario/baja', ['usuario_id' => $A['id']], $A['token'])) === 'BAJA_PROPIA', 'nadie se da de baja a sí mismo');
$cod2 = (string) ($post('/dispositivo/codigo', ['usuario_id' => $chofer], $S['token'])['json']['datos']['codigo'] ?? '');
$secreto2 = (string) (Prueba::http('POST', '/api/v1/dispositivo/reclamar', ['codigo' => $cod2, 'pin' => '482915'])['json']['datos']['dispositivo'] ?? '');
$cod3 = (string) ($post('/dispositivo/codigo', ['usuario_id' => $chofer], $S['token'])['json']['datos']['codigo'] ?? '');
$ok($post('/usuario/baja', ['usuario_id' => $chofer], $A['token'])['estado'] === 200, 'administración da de baja al chofer');
$ok(Prueba::http('POST', '/api/v1/auth/pin', ['dispositivo' => $secreto2, 'pin' => '482915'])['estado'] === 401
    && Prueba::http('POST', '/api/v1/dispositivo/reclamar', ['codigo' => $cod3, 'pin' => '482915'])['estado'] === 401,
    'su teléfono deja de entrar, y el código que tenía guardado ya no sirve');
$ok($post('/usuario/reactivar', ['usuario_id' => $chofer], $A['token'])['estado'] === 200
    && Prueba::http('POST', '/api/v1/auth/pin', ['dispositivo' => $secreto2, 'pin' => '482915'])['estado'] === 401,
    'reactivarlo no revive el teléfono: hace falta un código nuevo');
$ok($codigo($post('/usuario/reactivar', ['usuario_id' => $chofer], $A['token'])) === 'YA_ACTIVO', 'reactivar a alguien activo, no');

// Dos administradores se dan de baja uno al otro a la vez.
$ok($codigo($post('/usuario', ['rol' => 'admin', 'nombre' => 'Gerencia', 'email' => 'gerencia@camca.test'], $A['token'])) === 'VALIDACION',
    'dar de alta a otro administrador pide la propia contraseña');
$A2 = (int) ($post('/usuario', ['rol' => 'admin', 'nombre' => 'Gerencia', 'email' => 'gerencia@camca.test', 'mi_clave' => 'clave-de-prueba-12'],
                   $A['token'])['json']['datos']['id'] ?? 0);
$ok($codigo($post('/usuario/baja', ['usuario_id' => $A2], $A['token'])) === 'VALIDACION', 'y darlo de baja también');
Db::q("UPDATE usuario SET activo = 0 WHERE rol = 'admin' AND id NOT IN (:a, :b)", [':a' => $A['id'], ':b' => $A2]);
$api = str_replace('\\', '/', Prueba::$api);
file_put_contents(Prueba::$priv . '/baja_cruzada.php', <<<PHP
<?php
require '$api/lib/bootstrap.php';
usleep(200000 - (int) (microtime(true) * 1e6) % 200000);
try { Usuarios::baja((int) \$argv[1], (int) \$argv[2]); echo 'baja', PHP_EOL; }
catch (ErrorConflicto \$e) { echo \$e->codigo, PHP_EOL; }
catch (Throwable \$e) { echo get_class(\$e), ' ', \$e->getMessage(), PHP_EOL; }
PHP);
$procs = [];
foreach ([[$A2, $A['id']], [$A['id'], $A2]] as [$objetivo, $quien]) {
    $p = proc_open(Prueba::php() . ' ' . escapeshellarg(Prueba::$priv . '/baja_cruzada.php') . " $objetivo $quien",
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tub, null, array_merge(getenv(), ['CAMCA_PRIV' => Prueba::$priv]));
    $procs[] = [$p, $tub];
}
$salidas = [];
foreach ($procs as [$p, $tub]) {
    $salidas[] = trim((string) stream_get_contents($tub[1]) . stream_get_contents($tub[2]));
    fclose($tub[1]); fclose($tub[2]); proc_close($p);
}
sort($salidas);
$activos = (int) Db::col("SELECT COUNT(*) FROM usuario WHERE rol = 'admin' AND activo = 1");
$ok($salidas === ['ULTIMO_ADMIN', 'baja'] && $activos === 1, 'dos administradores se dan de baja uno al otro a la vez: entra una sola, siempre queda uno',
    implode(' / ', $salidas) . ' · ' . $activos . ' activo');

// ===========================================================================
$titulo('5. Aislamiento y trazas');
$cli = (int) Db::col('SELECT id FROM cliente ORDER BY id LIMIT 1');
Db::q("INSERT INTO usuario (nombre, email, rol, cliente_id, pass_hash, activo, creado_utc) VALUES ('Cliente', 'cli@x.test', 'cliente', :c, :h, 1, UTC_TIMESTAMP())",
      [':c' => $cli, ':h' => password_hash('clave-del-cliente-1', PASSWORD_DEFAULT)]);
$C = Sesion::crear(Db::insertarId(), 'cliente');
$ok(Prueba::http('GET', '/api/v1/usuarios', null, $C['token'])['estado'] === 404, 'un cliente no ve los usuarios de CAMCA: 404');
$ok($post('/auth/clave/cambiar', ['actual' => 'clave-del-cliente-1', 'nueva' => 'la nueva del cliente'], $C['token'])['estado'] === 200,
    'pero sí cambia su propia contraseña del portal');
foreach (['alta', 'clave_regenerada', 'clave_cambiada', 'baja', 'reactivado'] as $a) {
    $ok((int) Db::col("SELECT COUNT(*) FROM auditoria WHERE entidad = 'usuario' AND accion = :a", [':a' => $a]) > 0, 'la auditoría tiene «' . $a . '»');
}
$ok((int) Db::col("SELECT COUNT(*) FROM auditoria WHERE entidad = 'dispositivo' AND accion = 'revocado'") === 1, 'y la revocación del teléfono');
$ok(Auditoria::verificarCadena()['problemas'] === [], 'la cadena de auditoría verifica entera');
$ok(Prueba::errores500() === 0, 'cero respuestas 500 en toda la prueba', (string) Prueba::errores500());

Prueba::fin();
