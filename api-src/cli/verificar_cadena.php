<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/_cli.php';

/**
 * Verificador de la cadena de remitos y de la de auditoría. Paso F2.3.
 *
 * Corre por cron una vez por día, y a mano cuando alguien pregunta. No arregla
 * nada: dice EXACTAMENTE qué remito, qué eslabón y qué cosa no coincide.
 *
 * Sale con código 1 si encuentra algo: el cron lo registra como falla y el
 * health lo muestra.
 *
 * Uso:
 *   php api/cli/verificar_cadena.php            la cadena entera
 *   php api/cli/verificar_cadena.php <hash>     hasta el eslabón anclado (F2.5)
 */

Cli::arrancar('verificar_cadena');

$hasta = $argv[1] ?? null;
if ($hasta !== null && !preg_match('/^[0-9a-f]{64}$/', $hasta)) {
    Cli::fallar('El hash anclado tiene que ser de 64 caracteres hexadecimales.');
}

$r = Certificacion::verificarCadena($hasta);
Cli::decir(sprintf(
    'Cadena de remitos: %d eslabones sobre %d remitos, %d firmados con clave de confianza.%s',
    $r['eslabones'], $r['remitos'], $r['firmados'],
    $hasta !== null ? ' Verificada hasta el ancla.' : ''
));
if (!Firma::sodium()) {
    Cli::decir('AVISO: falta la extensión sodium. Las firmas no se pueden comprobar en esta máquina.');
}

$a = Auditoria::verificarCadena();
Cli::decir(sprintf('Cadena de auditoría: %d eslabones.', $a['eslabones']));

$problemas = array_merge($r['problemas'], $a['problemas']);
foreach ($problemas as $p) {
    Cli::decir('PROBLEMA [' . $p['codigo'] . '] ' . $p['detalle']);
}

if ($problemas === []) {
    Cli::decir('Todo coincide.');
    Cli::latir('verificar_cadena', 'ok ' . $r['eslabones'] . '/' . $a['eslabones']);
    exit(0);
}

Cli::latir('verificar_cadena', count($problemas) . ' problemas');
exit(1);
