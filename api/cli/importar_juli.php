<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/_cli.php';

/**
 * Importa los turnos ya cargados en la app de Juli. Fase 5, paso FJ.15
 * (optativo, supuesto S27).
 *
 *   php api/cli/importar_juli.php --campana=12 --desde=2026-09-01 --hasta=2026-09-30 \
 *       --url=https://<proyecto>.supabase.co [--mapa=mapa.csv] [--simular]
 *
 *   php api/cli/importar_juli.php --campana=12 --archivo=informes_turnos.json [--url=...]
 *       (desde un JSON bajado del Supabase; con --url también baja las fotos)
 *
 * La clave del Supabase va en la variable de entorno JULI_SUPABASE_CLAVE, o
 * en config.php como juli.supabase_clave. Nunca en la línea de comandos:
 * queda en el historial y en la lista de procesos.
 *
 * El mapa es un CSV de tres columnas: chofer, patente o ubicacion; lo que
 * escribió el chofer en la app de Juli; y lo que es en la plataforma:
 *   chofer,Leandro,Leandro Alvarez
 *   patente,AH 649 FI,AH649FI
 *   ubicacion,campamento 1,Los Azules - Km 0
 *
 * Correrla dos veces da lo mismo que una. Conviene empezar con --simular,
 * que no escribe nada y dice qué haría.
 */

Cli::arrancar('importar_juli');

$op = getopt('', ['campana:', 'desde:', 'hasta:', 'url:', 'mapa:', 'archivo:', 'simular']);
$campana = (int) ($op['campana'] ?? 0);
if ($campana < 1) Cli::fallar('Falta --campana=<id>: la campaña del cliente a la que entran los turnos.');
$simular = array_key_exists('simular', $op);
$url = isset($op['url']) ? (string) $op['url'] : null;
$clave = getenv('JULI_SUPABASE_CLAVE') ?: (string) Config::get('juli.supabase_clave', '');

try {
    if (isset($op['archivo'])) {
        $filas = json_decode((string) @file_get_contents((string) $op['archivo']), true);
        if (!is_array($filas)) Cli::fallar('El archivo ' . $op['archivo'] . ' no es una lista de turnos en JSON.');
    } else {
        $desde = (string) ($op['desde'] ?? '');
        $hasta = (string) ($op['hasta'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $desde) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $hasta) || $hasta < $desde) {
            Cli::fallar('Faltan --desde y --hasta (2026-09-01) o --archivo.');
        }
        if ($url === null) Cli::fallar('Falta --url=https://<proyecto>.supabase.co o --archivo.');
        if ($clave === '') Cli::fallar('Falta la clave del Supabase en JULI_SUPABASE_CLAVE.');
        $filas = ImportarJuli::leer($url, $clave, $desde, $hasta);
    }
    $mapa = isset($op['mapa']) ? ImportarJuli::leerMapa((string) @file_get_contents((string) $op['mapa'])) : [];
    $r = ImportarJuli::importar($filas, $campana, $mapa, $simular, $url, $clave !== '' ? $clave : null);
} catch (InvalidArgumentException | RuntimeException $e) {
    Cli::fallar($e->getMessage());
}

Cli::decir(($simular ? 'SIMULACIÓN (no se escribió nada). ' : '') .
    "Filas: {$r['filas']} · turnos importados: {$r['turnos']} · ya estaban: {$r['ya_estaban']} · sin importar: {$r['omitidas']}");
Cli::decir("Baños: {$r['banios']} · desagotes: {$r['desagotes']} · fotos: {$r['fotos']} · cargas de combustible: {$r['cargas']}");
foreach ($r['al_sitio_de_la_campana'] as $texto => $n) {
    Cli::decir("Lugar «{$texto}» ($n " . ($n === 1 ? 'punto' : 'puntos') . '): no es un sitio de la plataforma, fue al de la campaña. Agregalo al mapa si es otro.');
}
foreach ($r['avisos'] as $a) Cli::decir('AVISO ' . $a);
Cli::latir('importar_juli', "turnos {$r['turnos']}, ya estaban {$r['ya_estaban']}, avisos " . count($r['avisos']));
exit(0);
