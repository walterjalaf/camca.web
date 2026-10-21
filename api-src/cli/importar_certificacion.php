<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/_cli.php';

/**
 * Lee la app de certificación de Juli (Los Azules). Fase 6, paso FC.4.
 *
 * Sólo lectura: dice qué hay en la app y qué va a tener que resolver la
 * importación (FC.15). No escribe nada en la plataforma ni en la app.
 *
 *   php api/cli/importar_certificacion.php --leer --url=https://<proyecto>.supabase.co [--corte=2026-11] [--json]
 *   php api/cli/importar_certificacion.php --leer --csv=<carpeta con los seis CSV> [--corte=2026-11] [--json]
 *
 * Con --url se inicia sesión con un usuario de la app: su correo va en
 * CERT_SUPABASE_USUARIO, su contraseña en CERT_SUPABASE_CLAVE y la clave
 * pública de la app en CERT_SUPABASE_ANON. Nunca en la línea de comandos:
 * queda en el historial y en la lista de procesos. Con --csv no hace falta
 * ninguna: son las tablas exportadas desde el panel de Supabase.
 *
 * --corte es el primer mes que certifica la plataforma. Sin él se propone el
 * siguiente al último que certificó la app.
 */

Cli::arrancar('importar_certificacion');

$op = getopt('', ['leer', 'url:', 'csv:', 'corte:', 'json']);
if (!array_key_exists('leer', $op)) Cli::fallar('Por ahora sólo --leer (FC.4): la importación llega en FC.15.');
$corte = isset($op['corte']) ? (string) $op['corte'] : null;
if ($corte !== null && !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $corte)) Cli::fallar('--corte va como 2026-11.');

try {
    if (isset($op['csv'])) {
        $datos = ImportarCertificacion::leerCsv((string) $op['csv']);
        $bucket = 'no se prueba (CSV)';
    } else {
        if (!isset($op['url'])) Cli::fallar('Falta --url=https://<proyecto>.supabase.co o --csv=<carpeta>.');
        $anon = (string) (getenv('CERT_SUPABASE_ANON') ?: '');
        $usuario = (string) (getenv('CERT_SUPABASE_USUARIO') ?: '');
        $clave = (string) (getenv('CERT_SUPABASE_CLAVE') ?: '');
        if ($anon === '') Cli::fallar('Falta la clave pública de la app en CERT_SUPABASE_ANON.');
        if ($usuario === '' || $clave === '') {
            Cli::fallar('Falta un usuario de la app en CERT_SUPABASE_USUARIO y CERT_SUPABASE_CLAVE: con la clave pública sola ' .
                'la app no deja leer nada (sus tablas son sólo para usuarios con sesión).');
        }
        $token = ImportarCertificacion::sesion((string) $op['url'], $anon, $usuario, $clave);
        $datos = ImportarCertificacion::leer((string) $op['url'], $anon, $token);
        $bucket = ImportarCertificacion::probarBucket((string) $op['url'], $anon, $token, $datos);
    }
    $r = ImportarCertificacion::informe($datos, $corte) + ['bucket' => $bucket];
} catch (InvalidArgumentException | RuntimeException $e) {
    Cli::fallar($e->getMessage());
}

if (array_key_exists('json', $op)) {
    echo json_encode($r, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
    exit(0);
}

$c = $r['conteos'];
Cli::decir("App de certificación: {$c['contratos']} contratos ({$r['contratos_activos']} activos), {$c['tarifas']} tarifas, " .
    "{$c['parque_sanitarios']} renglones de parque, {$c['servicios']} servicios, {$c['certificados']} certificados.");
foreach ($r['contratos'] as $k) {
    Cli::decir("Contrato {$k['numero']}: monto neto {$k['monto']}, desde {$k['desde']}" . ($k['hasta'] ? " hasta {$k['hasta']}" : '') . ($k['activo'] ? '' : ' (inactivo)') . '.');
}
foreach ($r['tarifas'] as $t) {
    Cli::decir('Tarifa ' . ($t['tipo'] === 'abono' ? 'de abono' : 'de desagote, destino «' . $t['destino'] . '»') . ": {$t['precio']}" .
        ($t['sin_precio'] ? ' → SIN PRECIO: pendiente (H30), no se propone' : '') . ($t['activa'] ? '' : ' (inactiva)') . '.');
}
if (count($r['tarifas_del_parque']) > 1) Cli::decir('AVISO el parque usa ' . count($r['tarifas_del_parque']) . ' tarifas de abono distintas: no hay un precio único.');
Cli::decir('Meses certificados en la app: ' . ($r['meses_certificados'] === [] ? 'ninguno'
    : implode(', ', array_map(static fn($m) => $m['periodo'] . ' (N.º ' . sprintf('%03d', $m['numero']) . ($m['pdf'] ? '' : ', sin PDF') . ')', $r['meses_certificados']))) . '.');
Cli::decir('Mes de corte: ' . ($r['corte'] ?? 'sin definir') . ($r['corte'] !== null && $r['corte'] === $r['corte_propuesto'] ? ' (propuesto: el siguiente al último certificado).' : '.'));
foreach ($r['certificados_desde_el_corte'] as $m) Cli::decir("AVISO la app ya certificó {$m['periodo']}, que es del corte en adelante: la importación no va a seguir.");
foreach (['parque' => 'parque', 'limpiezas' => 'limpiezas', 'desagotes' => 'ubicación de los desagotes', 'destinos' => 'destinos (predios)'] as $k => $titulo) {
    foreach ($r['textos'][$k] as $x) {
        Cli::decir("Texto en {$titulo}: «{$x['texto']}» ({$x['filas']} " . ($x['filas'] === 1 ? 'fila' : 'filas') . ')' .
            (count($x['variantes']) > 1 ? ', escrito también ' . implode(' / ', array_map(static fn($v) => "«{$v}»", array_slice($x['variantes'], 1))) : '') . '.');
    }
}
foreach ($r['superpuestos'] as $s) Cli::decir("Superpuestos en «{$s['ubicacion']}» del {$s['desde']} al {$s['hasta']} (filas {$s['filas'][0]} y {$s['filas'][1]}): la app los suma.");
if ($r['modelo_anterior'] > 0) Cli::decir("Servicios del esquema anterior (alquiler con período): {$r['modelo_anterior']}. Se archivan rotulados, no alimentan el parque.");
if ($r['parque_desde_el_corte'] + $r['servicios_desde_el_corte'] > 0) {
    Cli::decir("Desde el corte: {$r['parque_desde_el_corte']} renglones de parque y {$r['servicios_desde_el_corte']} servicios. No entran: se informan.");
}
Cli::decir("Fotos: {$r['fotos']} rutas distintas en el bucket «" . ImportarCertificacion::BUCKET . "». PDF de certificados: {$r['pdf_de_certificados']}.");
if ($r['bucket'] === 'se lee') {
    Cli::decir('Con este usuario las fotos se bajan (se probó con una).');
} elseif (str_starts_with($r['bucket'], 'sin acceso: ')) {
    Cli::decir('AVISO con este usuario las fotos no se bajan (el bucket contestó ' . substr($r['bucket'], strlen('sin acceso: ')) . '): ' .
        'la importación las necesita. Hace falta permiso de lectura en Storage.');
} elseif ($r['bucket'] === 'no se prueba (CSV)') {
    Cli::decir('Con los CSV las fotos no se prueban: el bucket se baja aparte.');
}
exit(0);
