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
$dia = (int) gmdate('N', strtotime($hoy . ' 12:00:00 UTC'));
$paradas = Prueba::jornada(800, $hoy, $dia);

Prueba::evidencia($paradas[0], 'foto', 'bytes de una foto de prueba');
Prueba::evidencia($paradas[0], 'firma', '<svg xmlns="http://www.w3.org/2000/svg"><path d="M0 0L10 10"/></svg>');
$noHecha = end($paradas);
Db::q("UPDATE parada_ejecucion SET estado = 'no_ejecutada', cantidad_real = NULL, motivo = 'Portón cerrado'
        WHERE id = :p", [':p' => $noHecha]);

Prueba::supervisor('oficina@camca.test');
ob_end_clean();

echo json_encode([
    'priv'     => Prueba::$priv,
    'base'     => $base,
    'fecha'    => $hoy,
    'email'    => 'oficina@camca.test',
    'clave'    => 'clave-de-prueba-12',
    'paradas'  => $paradas,
    'no_hecha' => $noHecha,
], JSON_UNESCAPED_SLASHES), PHP_EOL;
