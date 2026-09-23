<?php
declare(strict_types=1);

/**
 * Prepara la base de la aceptación del Objetivo 2 (tools/aceptacion_obj2.mjs).
 *
 * Deja SÓLO lo que existe antes de que empiece un día real: la jornada de hoy
 * planificada por el cron (el mismo SQL que planificar_dia.php, pero para hoy),
 * un chofer con su código de enrolamiento, una persona de oficina con su
 * contraseña y la clave de firma en camca_priv/. Todo lo demás —cierres,
 * conformidades, firmas, remitos— lo produce la prueba con la app.
 *
 * Uso:
 *   CAMCA_PRIV=...  php -d extension=sodium tools/sembrar_obj2.php <base> <url_publica>
 */

require __DIR__ . '/_prueba.php';

$base = $argv[1] ?? 'camca_prueba_obj2';
$url  = $argv[2] ?? 'http://127.0.0.1:8080';

ob_start();
Prueba::preparar($base, [
    'sitio' => ['url_publica' => $url],
    'mail'  => ['modo' => 'archivo'],
    'ancla' => ['destinatarios' => ['custodia@camca.test']],
]);
$publica = Prueba::clave(true);

$hoy = gmdate('Y-m-d', time() - 3 * 3600);
$dia = (int) gmdate('N', strtotime($hoy . ' 12:00:00 UTC'));
$ruta = Db::col('SELECT id FROM ruta_plantilla WHERE dia_semana = :d', [':d' => $dia])
     ?: Db::col('SELECT id FROM ruta_plantilla ORDER BY dia_semana LIMIT 1');
Db::q("INSERT INTO jornada (fecha, ruta_id, estado, creado_utc) VALUES (:f, :r, 'planificada', UTC_TIMESTAMP())",
      [':f' => $hoy, ':r' => (int) $ruta]);
$jornada = Db::insertarId();
Db::q("INSERT INTO parada_ejecucion (jornada_id, sitio_id, orden, cantidad_plan, estado, origen)
       SELECT :j, pp.sitio_id, pp.orden, pp.cantidad, 'planificada', 'ninguno'
         FROM parada_plantilla pp WHERE pp.ruta_id = :r", [':j' => $jornada, ':r' => (int) $ruta]);

Db::q("INSERT INTO usuario (nombre, rol, activo, creado_utc) VALUES ('Juan Pérez', 'chofer', 1, UTC_TIMESTAMP())");
$chofer = Db::insertarId();
$sup = Prueba::supervisor('oficina@camca.test');
Db::q('UPDATE jornada SET chofer_id = :c WHERE id = :j', [':c' => $chofer, ':j' => $jornada]);

// Código con dígito verificador, calculado como el emisor (Crockford).
$ALF = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
$cuerpo = 'ACPTDZ2';   // sólo letras del alfabeto Crockford: sin I, L, O ni U
$suma = 0;
foreach (str_split($cuerpo) as $i => $c) $suma += strpos($ALF, $c) * ($i + 1);
$codigo = substr($cuerpo, 0, 4) . '-' . substr($cuerpo, 4) . $ALF[$suma % strlen($ALF)];
Db::q("INSERT INTO codigo_enrolamiento (codigo, usuario_id, emitido_por, emitido_utc, expira_utc)
       VALUES (:c, :u, :e, UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY))",
      [':c' => $codigo, ':u' => $chofer, ':e' => $sup['id']]);
ob_end_clean();

echo json_encode([
    'priv'     => Prueba::$priv,
    'base'     => $base,
    'fecha'    => $hoy,
    'jornada'  => $jornada,
    'paradas'  => (int) Db::col('SELECT COUNT(*) FROM parada_ejecucion WHERE jornada_id = :j', [':j' => $jornada]),
    'codigo'   => $codigo,
    'email'    => 'oficina@camca.test',
    'clave'    => 'clave-de-prueba-12',
    'firma'    => $publica !== null,
], JSON_UNESCAPED_SLASHES), PHP_EOL;
