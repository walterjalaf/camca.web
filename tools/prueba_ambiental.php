<?php
declare(strict_types=1);

/**
 * Verificación ejecutable del paso F4.2 (control operacional ambiental:
 * disposición de efluentes de baños químicos).
 *
 * Lo que el plan pide: cada servicio ejecutado tiene su trazabilidad de
 * disposición o una alerta. Se prueba sobre una semana sembrada con los casos
 * que importan (trazada, fuera de plazo, volumen bajo, en plazo, sin
 * descarga) y después como PROPIEDAD sobre toda la base: ningún servicio
 * ejecutado queda sin una cosa ni la otra.
 *
 * Uso:
 *   CAMCA_PRIV=/ruta/a/camca_priv  php tools/prueba_ambiental.php
 */

require __DIR__ . '/_prueba.php';

Prueba::preparar('camca_prueba_f42');
$ok = [Prueba::class, 'ok'];
$titulo = [Prueba::class, 'titulo'];
$A = Prueba::supervisor('direccion@camca.test', 'admin');
$S = Prueba::supervisor('coord@camca.test', 'supervisor');
$post = static fn(string $r, array $d, ?string $t = null) => Prueba::http('POST', '/api/v1/ambiental/' . $r, $d, $t ?? $S['token']);
$codigo = static fn(array $r) => $r['json']['error']['codigo'] ?? ('HTTP ' . $r['estado']);
$hoy = Ambiental::hoy();
$d = static fn(int $n) => gmdate('Y-m-d', strtotime($hoy . ' 12:00:00 UTC') + $n * 86400);
$est = static fn(int $j) => 200 * (int) Db::col("SELECT COALESCE(SUM(cantidad_real), 0) FROM parada_ejecucion WHERE jornada_id = :j AND estado = 'ejecutada'", [':j' => $j]);

// Seis jornadas: cinco con servicios, una sin ninguno hecho.
Prueba::jornada(901, $d(-10), 1);
Prueba::jornada(902, $d(-9), 2);
Prueba::jornada(903, $d(-5), 3);
Prueba::jornada(904, $d(-1), 4);
Prueba::jornada(905, $d(-8), 5);
Prueba::jornada(906, $d(-12), 6);
Db::q("UPDATE parada_ejecucion SET estado = 'no_ejecutada', cantidad_real = NULL, motivo = 'Portón cerrado' WHERE jornada_id = 905");
Db::q("INSERT INTO vehiculo (patente, descripcion, activo, creado_utc) VALUES ('AB123CD', 'Camión desagotador', 1, UTC_TIMESTAMP())");
$camion = Db::insertarId();

// ===========================================================================
$titulo('1. Plantas habilitadas');
$ok($post('planta', ['nombre' => 'Planta OSSE', 'habilitacion' => 'Res. 123/2025', 'habilitacion_vence' => $d(200)])['estado'] === 403,
    'la coordinación no da de alta plantas');
$osse = (int) ($post('planta', ['nombre' => 'Planta depuradora OSSE Rawson', 'operador' => 'OSSE', 'habilitacion' => 'Res. 123/2025',
                                'habilitacion_vence' => $d(200)], $A['token'])['json']['datos']['id'] ?? 0);
$vieja = (int) ($post('planta', ['nombre' => 'Planta Pocito', 'habilitacion' => 'Hab. 77', 'habilitacion_vence' => $d(-20)], $A['token'])['json']['datos']['id'] ?? 0);
$ok($osse > 0 && $vieja > 0, 'administración carga dos plantas: una en fecha y una con la habilitación vencida hace 20 días');
$ok($codigo($post('planta', ['nombre' => 'Planta Pocito', 'habilitacion' => 'Otra'], $A['token'])) === 'PLANTA_DUPLICADA', 'el mismo nombre dos veces, no');

// ===========================================================================
$titulo('2. Registrar descargas');
$r = $post('descarga', ['fecha' => $d(-9), 'planta_id' => $osse, 'vehiculo_id' => $camion, 'litros' => $est(901), 'manifiesto' => ' m-0001 ', 'jornadas' => [901]]);
$descarga1 = (int) ($r['json']['datos']['id'] ?? 0);
$ok($r['estado'] === 201 && ($r['json']['datos']['manifiesto'] ?? '') === 'M-0001', 'la coordinación registra la descarga de la jornada del lunes, manifiesto M-0001');
$ok($codigo($post('descarga', ['fecha' => $d(-9), 'planta_id' => $osse, 'litros' => 100, 'manifiesto' => 'M-0001', 'jornadas' => [902]])) === 'MANIFIESTO_DUPLICADO'
    && $codigo($post('descarga', ['fecha' => $d(-9), 'planta_id' => $osse, 'litros' => 100, 'manifiesto' => 'm-0001', 'jornadas' => [902]])) === 'MANIFIESTO_DUPLICADO',
    'el mismo manifiesto de la misma planta, escrito como sea, no se usa dos veces');
$r = $post('descarga', ['fecha' => $d(-9), 'planta_id' => $vieja, 'litros' => 500, 'manifiesto' => 'P-1', 'jornadas' => [902]]);
$ok($codigo($r) === 'PLANTA_NO_HABILITADA', 'una planta con la habilitación vencida no puede recibir: se rechaza, no se anota con aviso',
    $r['json']['error']['mensaje'] ?? '');
$ok($codigo($post('descarga', ['fecha' => $d(-6), 'planta_id' => $osse, 'litros' => 500, 'manifiesto' => 'M-0009', 'jornadas' => [903]])) === 'DESCARGA_ANTERIOR',
    'una descarga anterior a la jornada que dice vaciar, tampoco');
$ok($codigo($post('descarga', ['fecha' => $d(-7), 'planta_id' => $osse, 'litros' => 500, 'manifiesto' => 'M-0009', 'jornadas' => [905]])) === 'JORNADA_SIN_SERVICIOS',
    'ni una de una jornada sin servicios hechos');
$ok($post('descarga', ['fecha' => $d(1), 'planta_id' => $osse, 'litros' => 500, 'manifiesto' => 'M-0009', 'jornadas' => [904]])['estado'] === 422
    && $post('descarga', ['fecha' => $d(-1), 'planta_id' => $osse, 'litros' => 0, 'manifiesto' => 'M-0009', 'jornadas' => [904]])['estado'] === 422
    && $post('descarga', ['fecha' => $d(-1), 'planta_id' => $osse, 'litros' => 50, 'manifiesto' => 'M-0009', 'jornadas' => []])['estado'] === 422,
    'ni de mañana, ni de cero litros, ni sin decir de qué jornadas');
// Martes y miércoles en un solo viaje, el martes tarde y con poco volumen.
$litros23 = (int) round(($est(902) + $est(903)) * 0.4);
$r = $post('descarga', ['fecha' => $d(-4), 'planta_id' => $osse, 'vehiculo_id' => $camion, 'litros' => $litros23, 'manifiesto' => 'M-0002', 'jornadas' => [902, 903]]);
$descarga2 = (int) ($r['json']['datos']['id'] ?? 0);
$ok($r['estado'] === 201, 'una descarga que vacía dos jornadas', $litros23 . ' L');

// ===========================================================================
$titulo('3. Cada servicio, con su descarga o con su alerta');
$t = Prueba::http('GET', '/api/v1/ambiental/trazabilidad?desde=' . $d(-14) . '&hasta=' . $hoy, null, $S['token'])['json']['datos'] ?? [];
$porJornada = array_column($t['jornadas'] ?? [], null, 'jornada_id');
$codigos = static fn(int $j) => array_column($porJornada[$j]['alertas'] ?? [], 'codigo');
$ok(count($t['servicios'] ?? []) === (int) Db::col("SELECT COUNT(*) FROM parada_ejecucion pe JOIN jornada j ON j.id = pe.jornada_id
                                                    WHERE pe.estado = 'ejecutada' AND j.fecha BETWEEN :a AND :b", [':a' => $d(-14), ':b' => $hoy]),
    'la trazabilidad lista todos los servicios ejecutados del período, y sólo esos', (string) count($t['servicios'] ?? []));
$ok(!isset($porJornada[905]), 'la jornada sin servicios hechos no aparece: no hay nada que trazar');
$ok(($porJornada[901]['disposiciones'][0]['manifiesto'] ?? '') === 'M-0001' && $codigos(901) === [],
    'lunes: trazada a la planta OSSE con el manifiesto M-0001, sin alertas');
$ok($codigos(902) === ['fuera_de_plazo', 'volumen_bajo'], 'martes: descargado fuera del plazo de 2 días y con poco volumen', implode(', ', $codigos(902)));
$ok($codigos(903) === ['volumen_bajo'], 'miércoles: en plazo, pero la planta recibió menos de lo estimado', implode(', ', $codigos(903)));
$ok($codigos(904) === ['pendiente'] && ($porJornada[904]['alertas'][0]['nivel'] ?? '') === 'baja', 'ayer: todavía en plazo, un aviso y no una alarma');
$ok($codigos(906) === ['sin_disposicion'] && ($porJornada[906]['alertas'][0]['nivel'] ?? '') === 'alta', 'hace 12 días y sin descarga: alerta alta');
$ok(($porJornada[902]['litros_dispuestos'] ?? 0) + ($porJornada[903]['litros_dispuestos'] ?? 0) === $litros23
    && abs(($porJornada[902]['litros_dispuestos'] ?? 0) - $litros23 * $est(902) / ($est(902) + $est(903))) <= 1,
    'lo descargado en un viaje se reparte entre sus jornadas en proporción a lo estimado, y la suma da lo que recibió la planta',
    ($porJornada[902]['litros_dispuestos'] ?? 0) . ' + ' . ($porJornada[903]['litros_dispuestos'] ?? 0) . ' = ' . $litros23);
$ok(($porJornada[901]['litros_estimados'] ?? 0) === $est(901), 'lo estimado es baños atendidos × 200 L, igual a una consulta hecha aparte');
// Revisión de la Fase 4: redondeando cada parte por separado, 1.000 L entre
// tres jornadas iguales daban 999, y 1.001 L entre dos daban 1.002.
$r3 = Ambiental::repartir(1000, [1 => 200, 2 => 200, 3 => 200]);
$r2 = Ambiental::repartir(1001, [7 => 400, 8 => 400]);
$ok(array_sum($r3) === 1000 && max($r3) - min($r3) <= 1 && array_sum($r2) === 1001 && Ambiental::repartir(500, [1 => 0, 2 => 0]) === [1 => 0, 2 => 0],
    'el reparto suma EXACTAMENTE lo recibido (mayor resto), y sin estimación no divide por cero', json_encode([$r3, $r2]));
$servicio = array_values(array_filter($t['servicios'] ?? [], static fn($s) => $s['jornada_id'] === 901))[0] ?? [];
$ok(isset($servicio['parada_id'], $servicio['sitio'], $servicio['banos']) && $servicio['disposiciones'] !== [],
    'y cada fila es un servicio con su sitio, sus baños y su descarga', ($servicio['sitio'] ?? '') . ' · ' . ($servicio['banos'] ?? '') . ' baños');

// La propiedad, sobre TODA la base, período por período.
$huerfanos = 0;
$revisados = 0;
foreach ([[$d(-40), $d(-14)], [$d(-13), $hoy]] as [$a, $b]) {
    foreach (Ambiental::trazabilidad($a, $b)['servicios'] as $s) {
        $revisados++;
        if ($s['disposiciones'] === [] && $s['alertas'] === []) $huerfanos++;
    }
}
$ok($huerfanos === 0 && $revisados > 0, 'ningún servicio ejecutado de toda la base queda sin descarga ni alerta', $revisados . ' servicios revisados');

// ===========================================================================
$titulo('4. Anular una descarga mal cargada');
$ok($post('descarga/anular', ['id' => $descarga1, 'motivo' => 'Manifiesto mal leído'])['estado'] === 403, 'la coordinación no anula');
$ok($post('descarga/anular', ['id' => $descarga1, 'motivo' => 'Manifiesto mal leído'], $A['token'])['estado'] === 200, 'administración la anula, con motivo');
$ok($codigo($post('descarga/anular', ['id' => $descarga1, 'motivo' => 'Otra vez'], $A['token'])) === 'YA_ANULADA', 'dos veces, no');
$t = Ambiental::trazabilidad($d(-14), $hoy);
$ok(array_column(array_column($t['jornadas'], null, 'jornada_id')[901]['alertas'], 'codigo') === ['sin_disposicion'],
    'anulada, el lunes vuelve a figurar sin descarga: la anulada no cuenta como trazabilidad');
$ok(Db::col('SELECT estado FROM amb_disposicion WHERE id = :i', [':i' => $descarga1]) === 'anulada', 'y la anulada no se borró: queda con su motivo');
$ok($post('descarga', ['fecha' => $d(-9), 'planta_id' => $osse, 'litros' => $est(901), 'manifiesto' => 'M-0001', 'jornadas' => [901]])['estado'] === 201,
    'su manifiesto queda libre para la carga correcta');

// ===========================================================================
$titulo('5. El panel y el registro imprimible');
$p = Prueba::http('GET', '/api/v1/ambiental?desde=' . $d(-14) . '&hasta=' . $hoy, null, $S['token'])['json']['datos'] ?? [];
$r = $p['resumen'] ?? [];
$ok(($r['con_disposicion'] ?? -1) + ($r['pendientes'] ?? 0) + ($r['sin_disposicion'] ?? 0) === ($r['servicios'] ?? -2),
    'el resumen cierra: con descarga + en plazo + sin descarga = servicios', json_encode($r));
$ok(($r['litros_dispuestos'] ?? 0) === array_sum(array_column($p['jornadas'] ?? [], 'litros_dispuestos')), 'y los litros recibidos son la suma de las jornadas');
$codPanel = array_column($p['alertas'] ?? [], 'codigo');
$ok(in_array('planta_vencida', $codPanel, true) && in_array('sin_disposicion', $codPanel, true) && !in_array('pendiente', $codPanel, true),
    'las alertas del panel: la planta vencida y la jornada sin descarga; lo que está en plazo no alarma', implode(', ', $codPanel));
$ok(($p['alertas'][0]['nivel'] ?? '') === 'alta', 'lo grave va primero');
$reg = Prueba::http('GET', '/api/v1/ambiental/registro?desde=' . $d(-14) . '&hasta=' . $hoy, null, $S['token']);
$ok($reg['estado'] === 200 && str_starts_with($reg['cabeceras']['content-type'] ?? '', 'text/html')
    && str_contains($reg['cuerpo'], 'Registro de disposición de efluentes') && str_contains($reg['cuerpo'], 'M-0002')
    && str_contains($reg['cuerpo'], 'fuera del plazo') && str_contains($reg['cabeceras']['cache-control'] ?? '', 'no-store'),
    'el registro del período sale para imprimir, con las descargas, las alertas y sin caché');

// ===========================================================================
$titulo('6. La base sostiene las reglas');
try {
    Db::q("INSERT INTO amb_disposicion (fecha, planta_id, litros, manifiesto, manifiesto_clave, estado, creado_utc)
           VALUES (:f, :p, 10, 'M-0002', :c, 'vigente', UTC_TIMESTAMP())", [':f' => $hoy, ':p' => $osse, ':c' => $osse . ':M-0002']);
    $ok(false, 'la base rechaza un manifiesto repetido');
} catch (PDOException) {
    $ok(true, 'la base rechaza un manifiesto repetido aunque se escriba SQL a mano');
}
foreach (['cero litros' => "0, 'X-1', 'x', 'vigente'", 'vigente sin clave' => "10, 'X-2', NULL, 'vigente'"] as $que => $vals) {
    try {
        Db::q("INSERT INTO amb_disposicion (fecha, planta_id, litros, manifiesto, manifiesto_clave, estado, creado_utc) VALUES (:f, :p, $vals, UTC_TIMESTAMP())",
              [':f' => $hoy, ':p' => $osse]);
        $ok(false, 'la base rechaza ' . $que);
    } catch (PDOException) {
        $ok(true, 'y una descarga de ' . $que);
    }
}

// ===========================================================================
$titulo('7. Bordes, aislamiento y trazas');
$ok(Prueba::http('GET', '/api/v1/ambiental?desde=0001-01-01&hasta=9999-12-31', null, $S['token'])['estado'] === 422
    && Prueba::http('GET', '/api/v1/ambiental?desde=' . $hoy . '&hasta=' . $d(-3), null, $S['token'])['estado'] === 422,
    'un período de ocho mil años o al revés: 422, no 500');
$cli = (int) Db::col('SELECT id FROM cliente ORDER BY id LIMIT 1');
Db::q("INSERT INTO usuario (nombre, email, rol, cliente_id, activo, creado_utc) VALUES ('Cliente', 'cli@x.test', 'cliente', :c, 1, UTC_TIMESTAMP())", [':c' => $cli]);
$C = Sesion::crear(Db::insertarId(), 'cliente');
$ok(Prueba::http('GET', '/api/v1/ambiental?desde=' . $d(-7) . '&hasta=' . $hoy, null, $C['token'])['estado'] === 404, 'un cliente no ve la gestión ambiental de CAMCA: 404');
$ok((int) Db::col("SELECT COUNT(*) FROM auditoria WHERE entidad = 'amb_disposicion'") === 4
    && (int) Db::col("SELECT COUNT(*) FROM auditoria WHERE entidad = 'amb_planta'") === 2,
    'cada descarga, anulación y planta deja su eslabón de auditoría');
$ok(Auditoria::verificarCadena()['problemas'] === [], 'la cadena de auditoría verifica entera');
$ok(Prueba::errores500() === 0, 'cero respuestas 500 en toda la prueba', (string) Prueba::errores500());

Prueba::fin();
