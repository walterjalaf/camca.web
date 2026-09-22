<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/_cli.php';

/**
 * Runner de migraciones.
 *
 * Corre por cron (no desde el pipeline): en Hostinger shared MySQL escucha
 * en localhost y la IP del runner de GitHub es efimera, asi que el pipeline
 * NO puede conectarse. Sube los .sql por FTP y este script los aplica.
 *
 * Reglas que vienen de fallas concretas:
 *
 *  - SOLO MIGRACIONES ADITIVAS. El codigo nuevo puede llegar hasta 5 minutos
 *    antes que su migracion; si una migracion borra o renombra, en esa ventana
 *    el codigo viejo corre contra un esquema que ya no existe. El runner
 *    rechaza DROP y RENAME.
 *  - NADA DE "transaccion" para DDL: MySQL hace commit implicito en cada DDL.
 *    Se registra 'iniciada' ANTES y 'terminada' DESPUES; si aparece una
 *    iniciada sin terminar, NO se reintenta: se planta y alerta.
 *  - El sha256 se compara contra MANIFEST.json en CADA corrida, no solo la
 *    primera. Un .sql truncado a medio FTP tiene otro hash, y sin este
 *    control quedaria aplicado a medias y sellado para siempre.
 */

Cli::arrancar('migrar');

$dir = dirname(__DIR__) . '/migraciones';
if (!is_dir($dir)) { Cli::decir('No hay carpeta de migraciones.'); exit(0); }

$marcadorFallo = Config::priv() . '/MIGRACION_FALLIDA';
if (is_file($marcadorFallo)) {
    Cli::fallar('Hay una migracion fallida sin resolver. Revisar ' . $marcadorFallo . ' y borrarlo a mano.');
}

$manifiesto = [];
$rutaManifiesto = $dir . '/MANIFEST.json';
if (is_file($rutaManifiesto)) {
    $manifiesto = json_decode((string) file_get_contents($rutaManifiesto), true) ?: [];
} else {
    Cli::fallar('Falta MANIFEST.json: no se puede verificar la integridad de los .sql.');
}

// La tabla de control se crea sola en la primera corrida.
Db::q('CREATE TABLE IF NOT EXISTS migracion (
        version      INT UNSIGNED NOT NULL PRIMARY KEY,
        archivo      VARCHAR(190) NOT NULL,
        sha256       CHAR(64) NOT NULL,
        iniciada_utc DATETIME NOT NULL,
        terminada_utc DATETIME NULL,
        intentos     TINYINT UNSIGNED NOT NULL DEFAULT 0,
        error        TEXT NULL
      ) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

// Una migracion iniciada y no terminada = corrida anterior rota. No se reintenta.
$colgada = Db::una('SELECT version, archivo, intentos FROM migracion WHERE terminada_utc IS NULL ORDER BY version LIMIT 1');
if ($colgada !== null) {
    @file_put_contents($marcadorFallo, json_encode($colgada) . PHP_EOL, FILE_APPEND);
    Cli::fallar("La migracion {$colgada['archivo']} quedo a medias. MySQL no hace rollback de DDL: hay que revisarla a mano.");
}

$aplicadas = [];
foreach (Db::todas('SELECT version, sha256, archivo FROM migracion WHERE terminada_utc IS NOT NULL') as $f) {
    $aplicadas[(int) $f['version']] = $f;
}

// Control de integridad de lo YA aplicado: si un .sql cambio despues de
// aplicarse, alguien edito una migracion en vez de escribir una nueva.
foreach ($aplicadas as $v => $f) {
    $hashActual = $manifiesto[$f['archivo']] ?? null;
    if ($hashActual !== null && !hash_equals($f['sha256'], $hashActual)) {
        Cli::fallar("La migracion {$f['archivo']} cambio DESPUES de aplicarse. Las migraciones son inmutables: escribi una nueva.");
    }
}

$archivos = array_values(array_filter(scandir($dir) ?: [], static fn($n) => (bool) preg_match('/^\d{4}_.+\.sql$/', $n)));
sort($archivos);

$pendientes = [];
foreach ($archivos as $nombre) {
    $version = (int) substr($nombre, 0, 4);
    if (isset($aplicadas[$version])) continue;
    $pendientes[$version] = $nombre;
}

if ($pendientes === []) {
    Cli::latir('migrar', 'sin pendientes');
    exit(0);   // Sin dump, sin lock de MySQL, sin ruido: 720 corridas al dia.
}

Cli::decir('Migraciones pendientes: ' . implode(', ', $pendientes));

foreach ($pendientes as $version => $nombre) {
    $ruta = $dir . '/' . $nombre;
    $sql  = (string) file_get_contents($ruta);

    // 1. Integridad contra el manifiesto (detecta el truncado a medio FTP).
    $hash = hash('sha256', $sql);
    $esperado = $manifiesto[$nombre] ?? null;
    if ($esperado === null)              Cli::fallar("$nombre no figura en MANIFEST.json.");
    if (!hash_equals($esperado, $hash))  Cli::fallar("$nombre no coincide con su hash: podria estar a medio subir.");

    // 2. Marcador de archivo completo.
    if (!str_ends_with(rtrim($sql), '-- FIN')) Cli::fallar("$nombre no termina en '-- FIN'.");

    // 3. Solo aditivas.
    if (preg_match('/\b(DROP\s+(TABLE|DATABASE|COLUMN)|RENAME\s+TABLE|TRUNCATE)\b/i', $sql, $m)) {
        Cli::fallar("$nombre contiene '{$m[0]}'. Solo se aceptan migraciones aditivas.");
    }

    Db::q('INSERT INTO migracion (version, archivo, sha256, iniciada_utc, intentos)
           VALUES (:v, :a, :h, UTC_TIMESTAMP(), 1)',
          [':v' => $version, ':a' => $nombre, ':h' => $hash]);

    try {
        // Se separa por ";" al final de linea. Cada migracion deberia traer
        // pocas sentencias y ser idempotente (IF NOT EXISTS donde se pueda).
        foreach (preg_split('/;\s*$/m', $sql) as $sentencia) {
            $sentencia = trim(preg_replace('/^--.*$/m', '', $sentencia) ?? '');
            if ($sentencia === '') continue;
            Db::pdo()->exec($sentencia);
        }
    } catch (Throwable $e) {
        Db::q('UPDATE migracion SET error = :e WHERE version = :v',
              [':e' => mb_substr($e->getMessage(), 0, 2000), ':v' => $version]);
        @file_put_contents($marcadorFallo, $nombre . ': ' . $e->getMessage() . PHP_EOL, FILE_APPEND);
        Cli::fallar("Fallo $nombre: " . $e->getMessage());
    }

    Db::q('UPDATE migracion SET terminada_utc = UTC_TIMESTAMP() WHERE version = :v', [':v' => $version]);
    Cli::decir("Aplicada $nombre");
}

Cli::latir('migrar', count($pendientes) . ' aplicadas');
Cli::decir('Listo.');
