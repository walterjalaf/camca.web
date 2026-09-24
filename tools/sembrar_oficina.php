<?php
declare(strict_types=1);

/**
 * Siembra una base para probar el panel de oficina en un navegador.
 *
 * La usa tools/prueba_oficina.mjs: deja una jornada de HOY cerrada en el
 * campo (con foto y firma en la primera parada y una parada NO hecha) y un
 * usuario de oficina con contraseña. No borra nada al terminar: el navegador
 * trabaja sobre esta base después.
 *
 * Escribe en stdout un JSON con lo que la prueba necesita saber.
 *
 * Uso:
 *   CAMCA_PRIV=/ruta/a/camca_priv  php tools/sembrar_oficina.php [base] [config-extra.json]
 */

require __DIR__ . '/_prueba.php';

$base = $argv[1] ?? 'camca_prueba_oficina';
$extra = isset($argv[2]) && is_file($argv[2]) ? (json_decode((string) file_get_contents($argv[2]), true) ?: []) : [];

ob_start();
Prueba::preparar($base, $extra);

$hoy = gmdate('Y-m-d', time() - 3 * 3600);
// La ruta del MIÉRCOLES, sea el día que sea: con la del día de la semana,
// el jueves la primera parada era de otro cliente y la prueba del portal
// (§6h, que entra como Terusi Costanera) no encontraba su remito. La prueba
// tiene que dar lo mismo cualquier día.
$paradas = Prueba::jornada(800, $hoy, 3);

Prueba::evidencia($paradas[0], 'foto', 'bytes de una foto de prueba');
$firma = Prueba::evidencia($paradas[0], 'firma',
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 320 140"><path d="M20,100Q60,20 100,80Q140,130 180,60L300,40"/></svg>');
// La primera parada, con la conformidad que deja el teléfono (F2.2).
Db::q("INSERT INTO conformidad (parada_id, jornada_id, evento_uuid, resultado, receptor_nombre, receptor_documento,
                                firma_uuid, vigente, ocurrido_utc, recibido_utc)
       VALUES (:p, 800, UUID(), 'conforme', 'María Gómez', 'DNI 30.123.456', :f, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
      [':p' => $paradas[0], ':f' => $firma['uuid']]);
// Con sodium, la clave de firma: así el panel puede certificar (F2.3).
$conFirma = Prueba::clave(true) !== null;
$noHecha = end($paradas);
Db::q("UPDATE parada_ejecucion SET estado = 'no_ejecutada', cantidad_real = NULL, motivo = 'Portón cerrado'
        WHERE id = :p", [':p' => $noHecha]);

Prueba::supervisor('oficina@camca.test');
Prueba::supervisor('admin@camca.test', 'admin');
ob_end_clean();

echo json_encode([
    'priv'     => Prueba::$priv,
    'base'     => $base,
    'fecha'    => $hoy,
    'email'    => 'oficina@camca.test',
    'admin'    => 'admin@camca.test',
    'clave'    => 'clave-de-prueba-12',
    'paradas'  => $paradas,
    'no_hecha' => $noHecha,
    'firma'    => $conFirma,
], JSON_UNESCAPED_SLASHES), PHP_EOL;
