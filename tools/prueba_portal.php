<?php
declare(strict_types=1);

/**
 * Verificación ejecutable del paso F3.10 (portal del cliente).
 *
 * Lo que el plan pide: prueba de aislamiento entre dos clientes; recurso
 * ajeno → 404, nunca 403. Se prueba desde los dos lados y por todas las
 * puertas: el remito del otro por su número de id (HTML y PDF), recorriendo
 * ids, las rutas de la oficina, un método equivocado, y que la respuesta a
 * «es de otro» sea idéntica byte a byte a la de «no existe».
 *
 * Uso:
 *   CAMCA_PRIV=/ruta/a/camca_priv  php -d extension=sodium tools/prueba_portal.php
 */

require __DIR__ . '/_prueba.php';

Prueba::preparar('camca_prueba_f310');
$ok = [Prueba::class, 'ok'];
$titulo = [Prueba::class, 'titulo'];
if (function_exists('sodium_crypto_sign_keypair')) { Prueba::clave(true); Firma::reiniciar(); }
$ADM = Prueba::supervisor('admin@camca.test', 'admin');

// ===========================================================================
$titulo('1. Dos clientes con remitos, y un tercero fusionado en el primero');
// Dos días atrás: el portal muestra los últimos 180 días de remitos y 90 de
// desvíos, y una fecha fija dejaría de entrar en la ventana con el tiempo.
$fecha = gmdate('Y-m-d', time() - 3 * 3600 - 2 * 86400);
$paradas = Prueba::jornada(8101, $fecha, 1);
$rotar = (int) Db::col("SELECT id FROM cliente WHERE nombre = 'Rotar SAS'");
$terusi = (int) Db::col("SELECT id FROM cliente WHERE nombre = 'Terusi'");
$mut = (int) Db::col("SELECT id FROM cliente WHERE nombre = 'Mut'");
$asignar = static fn(array $ps, int $c) => Db::q('UPDATE sitio SET cliente_id = :c WHERE id IN (' .
    implode(',', array_map('intval', array_column(Db::todas('SELECT sitio_id FROM parada_ejecucion WHERE id IN (' . implode(',', $ps) . ')'), 'sitio_id'))) . ')', [':c' => $c]);
$asignar(array_slice($paradas, 0, 3), $rotar);
$asignar(array_slice($paradas, 3, 3), $terusi);
$asignar(array_slice($paradas, 6, 2), $mut);
foreach (array_slice($paradas, 0, 8) as $p) {
    Trabajo::alinearConCampo($p);
    Trabajo::mover($p, 'verificado');
    Remito::emitir($p, null);
}
$de = static fn(int $c) => array_map('intval', array_column(Db::todas('SELECT id FROM remito WHERE cliente_id = :c ORDER BY id', [':c' => $c]), 'id'));
[$rR, $rT, $rM] = [$de($rotar), $de($terusi), $de($mut)];
// Alguien de Mut que ya entraba al portal ANTES de la fusión.
Db::q("INSERT INTO usuario (rol, nombre, email, pass_hash, cliente_id, activo, creado_utc)
       VALUES ('cliente', 'Mut', 'admin@mut.test', :h, :c, 1, UTC_TIMESTAMP())",
      [':h' => password_hash('Camca-mut0-mut0-mut0', PASSWORD_DEFAULT), ':c' => $mut]);
$prev = Cliente::previsualizar($mut, $rotar);
Cliente::fusionar($mut, $rotar, $prev['confirmacion'], 'Es la misma empresa', null);
$ok(count($rR) === 3 && count($rT) === 3 && count($rM) === 2, 'Rotar con 3 remitos, Terusi con 3, Mut con 2 (y Mut se fusiona en Rotar)');

// Desvíos sembrados, sabiendo cuáles tiene que ver cada uno. Dos de Terusi
// NO los tiene que ver: «fuera de orden» es la hoja de ruta de CAMCA y
// «evidencia» es el control interno sobre el chofer (S15).
$sitioDe = static fn(int $p) => (string) Db::col('SELECT s.nombre FROM parada_ejecucion p JOIN sitio s ON s.id = p.sitio_id WHERE p.id = :p', [':p' => $p]);
Db::q('UPDATE parada_ejecucion SET cantidad_real = cantidad_plan + 1 WHERE id = :p', [':p' => $paradas[1]]);        // Rotar
Db::q('UPDATE parada_ejecucion SET cantidad_real = cantidad_plan + 2 WHERE id = :p', [':p' => $paradas[6]]);        // Mut, ahora de Rotar
Db::q('UPDATE parada_ejecucion SET arribo_utc = :a, cierre_utc = :c WHERE id = :p',                                  // Terusi, 00:10 y además primera del día
      [':a' => $fecha . ' 03:10:00', ':c' => $fecha . ' 03:20:00', ':p' => $paradas[4]]);
Db::q("UPDATE parada_ejecucion SET conciliacion = 'contradiccion' WHERE id = :p", [':p' => $paradas[5]]);            // Terusi, control interno
$asignar([$paradas[8]], $terusi);
Db::q("UPDATE parada_ejecucion SET estado = 'no_ejecutada', cantidad_real = NULL, motivo = 'Portón cerrado' WHERE id = :p", [':p' => $paradas[8]]);
$verR = [['Cantidad distinta de la planificada', $sitioDe($paradas[1])], ['Cantidad distinta de la planificada', $sitioDe($paradas[6])]];
// Y otra no hecha, con un motivo escrito a mano que nombra gente y a otro
// cliente: el cliente se entera de que no se hizo, no de lo que escribió el chofer.
$asignar([$paradas[9]], $terusi);
Db::q("UPDATE parada_ejecucion SET estado = 'no_ejecutada', cantidad_real = NULL, motivo = :m WHERE id = :p",
      [':m' => 'Me dijo Pedro que los de Rotar no pagaron', ':p' => $paradas[9]]);
$verT = [['Fuera del horario de operación', $sitioDe($paradas[4])], ['Parada no hecha', $sitioDe($paradas[8])], ['Parada no hecha', $sitioDe($paradas[9])]];
$internosT = array_values(array_filter(Desvios::entre($fecha, $fecha, ['cliente_id' => $terusi])['desvios'],
    static fn($d) => in_array($d['tipo'], ['fuera_de_orden', 'evidencia'], true)));
$ok(count($internosT) >= 2, 'y la oficina SÍ ve en los sitios de Terusi un «fuera de orden» y una «evidencia»', (string) count($internosT));

// Los accesos, dados por administración.
$acc = static fn(int $c, string $mail) => Prueba::http('POST', '/api/v1/clientes/acceso', ['cliente_id' => $c, 'email' => $mail], $ADM['token']);
$aR = $acc($rotar, 'compras@rotar.test');
$aT = $acc($terusi, 'obra@terusi.test');
$ok($aR['estado'] === 201 && preg_match('/^Camca-[a-z2-9]{4}-[a-z2-9]{4}-[a-z2-9]{4}$/', $aR['json']['datos']['clave'] ?? '') === 1,
    'administración da el acceso y la contraseña sale una sola vez', $aR['json']['datos']['clave'] ?? '');
$ok($acc($rotar, 'compras@rotar.test')['estado'] === 409, 'el mismo email dos veces, no');
$ok($acc($mut, 'otro@mut.test')['estado'] === 409, 'a un cliente fusionado no se le dan accesos nuevos: se le dan al que quedó');
$ok(!str_contains((string) Db::col("SELECT pass_hash FROM usuario WHERE email = 'compras@rotar.test'"), (string) ($aR['json']['datos']['clave'] ?? 'x')),
    'y en la base queda sólo el hash');
$login = static fn(string $m, string $c) => Prueba::http('POST', '/api/v1/auth/clave', ['email' => $m, 'clave' => $c]);
$lR = $login('compras@rotar.test', $aR['json']['datos']['clave']);
$lT = $login('obra@terusi.test', $aT['json']['datos']['clave']);
$ok($lR['estado'] === 200 && ($lR['json']['datos']['usuario']['rol'] ?? '') === 'cliente', 'el cliente entra con su email y su contraseña');
[$R, $T] = [$lR['json']['datos']['token'], $lT['json']['datos']['token']];

// ===========================================================================
$titulo('2. Cada uno ve lo suyo');
$pR = Prueba::http('GET', '/api/v1/portal', null, $R)['json']['datos'] ?? [];
$pT = Prueba::http('GET', '/api/v1/portal', null, $T)['json']['datos'] ?? [];
$idsR = array_column($pR['remitos'] ?? [], 'id');
$idsT = array_column($pT['remitos'] ?? [], 'id');
sort($idsR); sort($idsT);
$esperadoR = array_merge($rR, $rM); sort($esperadoR);
$ok($idsR === $esperadoR, 'Rotar ve sus 3 remitos y los 2 de Mut, que se fusionó en ella', implode(',', $idsR));
$ok($idsT === $rT, 'Terusi ve sus 3, ni uno más', implode(',', $idsT));
$ok(array_intersect($idsR, $idsT) === [], 'ni un remito en las dos listas');
$lM = $login('admin@mut.test', 'Camca-mut0-mut0-mut0');
$idsM = array_column(Prueba::http('GET', '/api/v1/portal', null, $lM['json']['datos']['token'] ?? '')['json']['datos']['remitos'] ?? [], 'id');
sort($idsM);
$ok($idsM === $rM, 'quien entraba por Mut sigue viendo sólo lo de Mut: la fusión no le abre lo de Rotar', implode(',', $idsM));
$pares = static function (array $ds): array {
    $x = array_map(static fn($d) => [$d['tipo'], $d['sitio']], $ds);
    sort($x);
    return $x;
};
sort($verR); sort($verT);
$ok($pares($pR['desvios'] ?? []) === $verR, 'Rotar ve exactamente sus 2 desvíos, uno en un sitio que era de Mut', json_encode($pares($pR['desvios'] ?? []), JSON_UNESCAPED_UNICODE));
$ok($pares($pT['desvios'] ?? []) === $verT, 'Terusi ve exactamente los 3 de su servicio: la hora y las dos paradas no hechas', json_encode($pares($pT['desvios'] ?? []), JSON_UNESCAPED_UNICODE));
$detalleDe = static fn(int $p) => (array_values(array_filter($pT['desvios'] ?? [], static fn($d) => $d['sitio'] === $sitioDe($p)))[0] ?? [])['detalle'] ?? '';
$ok($detalleDe($paradas[8]) === 'No se hizo: Portón cerrado.', 'con el motivo, cuando es uno de la lista del teléfono', $detalleDe($paradas[8]));
$ok($detalleDe($paradas[9]) === 'No se hizo. Por el motivo, consultá con CAMCA.' && !str_contains(json_encode($pT, JSON_UNESCAPED_UNICODE), 'Pedro'),
    'y sin el texto que el chofer escribió a mano: puede nombrar gente u otro cliente', $detalleDe($paradas[9]));
preg_match('/const FRECUENTES = \[(.*?)\];/s', (string) file_get_contents(dirname(__DIR__) . '/public/app/js/motivo.js'), $js);
preg_match_all("/'([^']+)'/", $js[1] ?? '', $lista);
$ok($lista[1] === Desvios::MOTIVOS_FRECUENTES, 'la lista del servidor es la misma que la del teléfono', implode(' · ', $lista[1]));
$ok(!preg_match('/orden planificado|Evidencia/u', json_encode($pT, JSON_UNESCAPED_UNICODE)), 'y ni rastro del «fuera de orden» ni de la «evidencia»');
$ok(!str_contains(json_encode($pR, JSON_UNESCAPED_UNICODE) . json_encode($pT, JSON_UNESCAPED_UNICODE), 'Juan Pérez'), 'el nombre del chofer no viaja al portal');

$html = Prueba::http('GET', '/api/v1/portal/remito/' . $rR[0] . '?formato=html', null, $R);
$pdf = Prueba::http('GET', '/api/v1/portal/remito/' . $rR[0] . '?formato=pdf', null, $R);
$ok($html['estado'] === 200 && str_contains($html['cuerpo'], (string) Db::col('SELECT numero FROM remito WHERE id = :i', [':i' => $rR[0]])),
    'abre su remito en HTML');
$ok($pdf['estado'] === 200 && str_starts_with($pdf['cuerpo'], '%PDF'), 'y en PDF');

// ===========================================================================
$titulo('3. Lo ajeno no existe: 404, nunca 403');
$prohibidos = 0;
$fugas = [];
$cuerpoInexistente = null;
foreach ([[$R, $rT, 'Rotar pide los de Terusi'], [$T, array_merge($rR, $rM), 'Terusi pide los de Rotar y Mut']] as [$tok, $ajenos, $que]) {
    foreach ($ajenos as $id) {
        foreach (['html', 'pdf'] as $f) {
            $r = Prueba::http('GET', "/api/v1/portal/remito/$id?formato=$f", null, $tok);
            if ($r['estado'] === 403) $prohibidos++;
            if ($r['estado'] !== 404) $fugas[] = "$que: $id/$f → {$r['estado']}";
        }
    }
}
$ok($fugas === [] && $prohibidos === 0, 'cada remito ajeno, en HTML y en PDF, da 404, desde los dos lados', implode(' | ', $fugas));
$ajeno = Prueba::http('GET', '/api/v1/portal/remito/' . $rT[0], null, $R);
$inexistente = Prueba::http('GET', '/api/v1/portal/remito/999999', null, $R);
$sinId = static fn(string $s) => preg_replace('/"(request_id|rid|id_pedido)":"[^"]*"/', '', $s);
$ok($sinId($ajeno['cuerpo']) === $sinId($inexistente['cuerpo']), 'y la respuesta a «es de otro» es idéntica a la de «no existe»',
    substr($ajeno['cuerpo'], 0, 90));

// Recorrer ids: de los primeros 40, sólo contestan los propios.
$contesta = [];
for ($i = 1; $i <= 40; $i++) if (Prueba::http('GET', "/api/v1/portal/remito/$i", null, $R)['estado'] === 200) $contesta[] = $i;
$ok($contesta === $esperadoR, 'recorriendo los ids del 1 al 40, sólo contestan los suyos', implode(',', $contesta));

// La trastienda: para el cliente, las rutas de la oficina no existen.
$oficina = [['GET', '/api/v1/remito/' . $rT[0] . '?formato=html'], ['GET', '/api/v1/clientes'], ['GET', '/api/v1/flota'],
            ['GET', '/api/v1/jornadas?fecha=2026-09-21'], ['GET', '/api/v1/facturacion'], ['GET', '/api/v1/indicadores?desde=2026-09-01&hasta=2026-09-30'],
            ['POST', '/api/v1/trabajo/mover'], ['POST', '/api/v1/clientes/acceso'], ['GET', '/api/v1/auditoria'], ['GET', '/api/v1/recursos']];
$mal = [];
foreach ($oficina as [$m, $u]) {
    $r = Prueba::http($m, $u, $m === 'POST' ? ['parada_id' => $paradas[0], 'hacia' => 'anulado', 'motivo' => 'x'] : null, $R);
    if ($r['estado'] !== 404) $mal[] = "$m $u → {$r['estado']}";
}
$ok($mal === [], 'las ' . count($oficina) . ' rutas de la oficina le contestan 404, no 403', implode(' | ', $mal));
$metodo = Prueba::http('POST', '/api/v1/portal', [], $R);
$ok($metodo['estado'] === 404 && !isset($metodo['cabeceras']['allow']), 'y un método equivocado sobre su propia ruta tampoco confirma nada (404, sin «Allow»)',
    'HTTP ' . $metodo['estado']);
$ok(Db::col("SELECT flujo FROM parada_ejecucion WHERE id = :p", [':p' => $paradas[0]]) === 'verificado', 'y nada de lo que intentó cambió algo');

// ===========================================================================
$titulo('4. Quitar el acceso lo corta en el acto');
$S0 = Prueba::supervisor('coord@camca.test', 'supervisor');
$lista = Prueba::http('GET', '/api/v1/clientes', null, $ADM['token'])['json']['datos']['clientes'] ?? [];
$accT = array_values(array_filter($lista, static fn($c) => $c['id'] === $terusi))[0]['accesos'] ?? [];
$ok(array_column($accT, 'email') === ['obra@terusi.test'], 'la oficina ve quién de Terusi entra al portal', json_encode($accT));
$idT = (int) ($accT[0]['usuario_id'] ?? 0);
$baja = static fn(int $u, string $tok) => Prueba::http('POST', '/api/v1/clientes/acceso/baja', ['usuario_id' => $u], $tok);
$ok($baja($idT, $S0['token'])['estado'] === 403, 'un supervisor no puede quitar accesos: es de administración');
$ok($baja($S0['id'], $ADM['token'])['estado'] === 404 && Prueba::http('GET', '/api/v1/clientes', null, $S0['token'])['estado'] === 200,
    'por acá no se da de baja a nadie de la oficina: el supervisor da 404 y sigue entrando');
$ok(Prueba::http('GET', '/api/v1/portal', null, $T)['estado'] === 200, 'antes de quitarlo, Terusi entra');
$ok($baja($idT, $ADM['token'])['estado'] === 200, 'administración le quita el acceso');
$ok(Prueba::http('GET', '/api/v1/portal', null, $T)['estado'] === 401, 'y la sesión que tenía abierta deja de valer en el acto (401)');
$ok($login('obra@terusi.test', $aT['json']['datos']['clave'])['estado'] === 401, 'y con su contraseña ya no entra');
// Un login que corría justo mientras se quitaba el acceso: su sesión nace
// después de la revocación y queda muerta sólo porque el usuario está inactivo.
$colada = Sesion::crear($idT, 'cliente')['token'];
$ok(Prueba::http('GET', '/api/v1/portal', null, $colada)['estado'] === 401, 'una sesión que se coló durante la baja tampoco vale');
$ok($acc($rotar, 'obra@terusi.test')['estado'] === 409, 'ese email no se puede reusar para OTRO cliente: el usuario de Terusi no pasa a Rotar');
$aT2 = $acc($terusi, 'obra@terusi.test');
$clave2 = $aT2['json']['datos']['clave'] ?? '';
$ok($aT2['estado'] === 201 && $clave2 !== $aT['json']['datos']['clave'] && (int) ($aT2['json']['datos']['usuario_id'] ?? 0) === $idT,
    'volver a darle acceso reusa su usuario con una contraseña nueva');
$ok(Prueba::http('GET', '/api/v1/portal', null, $T)['estado'] === 401, 'y la sesión vieja NO revive');
$ok(Prueba::http('GET', '/api/v1/portal', null, $colada)['estado'] === 401, 'ni la que se coló durante la baja');
$T2 = $login('obra@terusi.test', $clave2)['json']['datos']['token'] ?? '';
$ids2 = array_column(Prueba::http('GET', '/api/v1/portal', null, $T2)['json']['datos']['remitos'] ?? [], 'id');
sort($ids2);
$ok($ids2 === $rT, 'con la nueva entra y ve lo mismo que antes', implode(',', $ids2));
$ok($login('obra@terusi.test', $aT['json']['datos']['clave'])['estado'] === 401, 'la contraseña vieja sigue sin servir');

// La oficina, en cambio, sigue igual: un supervisor en el portal recibe 403.
$ok(Prueba::http('GET', '/api/v1/portal', null, $S0['token'])['estado'] === 403, 'la oficina en el portal recibe 403: a ella no hay nada que esconderle');
$ok(Prueba::http('GET', '/api/v1/portal')['estado'] === 401, 'y sin sesión, 401');
$ok(Prueba::errores500() === 0, 'cero respuestas 500 en toda la prueba', (string) Prueba::errores500());
Prueba::fin();
