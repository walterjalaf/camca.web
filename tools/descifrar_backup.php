<?php
declare(strict_types=1);

/**
 * Descifra un backup CAMCABK1.
 *
 * ESTO NO SE EJECUTA EN EL SERVIDOR. Se corre en la maquina de quien custodia
 * la clave PRIVADA. El servidor solo tiene la publica: cifra y no puede
 * descifrar, que es justamente lo que hace que el backup proteja algo.
 *
 * Uso:
 *   php tools/descifrar_backup.php <archivo.enc> <clave_privada.pem> <salida>
 *
 * Es parte del procedimiento de restauracion del RUNBOOK. Un backup que nunca
 * se probo a restaurar no es un backup: es un archivo grande.
 */

if (PHP_SAPI !== 'cli') { exit(1); }

const MAGIA = 'CAMCABK1';
const TROZO = 1048576;

[$_, $entrada, $pemPrivada, $salida] = array_pad($argv, 4, null);

if (!$entrada || !$pemPrivada || !$salida) {
    fwrite(STDERR, "Uso: php descifrar_backup.php <archivo.enc> <clave_privada.pem> <salida>\n");
    exit(1);
}
if (!is_readable($entrada))    { fwrite(STDERR, "No se puede leer $entrada\n"); exit(1); }
if (!is_readable($pemPrivada)) { fwrite(STDERR, "No se puede leer $pemPrivada\n"); exit(1); }

$privada = openssl_pkey_get_private((string) file_get_contents($pemPrivada));
if ($privada === false) { fwrite(STDERR, "La clave privada no es valida.\n"); exit(1); }

$in = fopen($entrada, 'rb');
if (fread($in, 8) !== MAGIA) { fwrite(STDERR, "No es un backup CAMCABK1.\n"); exit(1); }

$largo = unpack('N', (string) fread($in, 4))[1];
$envuelta = (string) fread($in, $largo);
$iv = (string) fread($in, 16);

if (!openssl_private_decrypt($envuelta, $claveAes, $privada, OPENSSL_PKCS1_OAEP_PADDING)) {
    fwrite(STDERR, "No se pudo desenvolver la clave: ¿la privada corresponde a la publica usada?\n");
    exit(1);
}
$claveMac = hash_hkdf('sha256', $claveAes, 32, 'camca-backup-mac');

// El HMAC son los ultimos 32 bytes. Se verifica ANTES de escribir nada:
// descifrar algo alterado y entregarlo como bueno es peor que fallar.
$tamanio = filesize($entrada);
$inicioDatos = 8 + 4 + $largo + 16;
$largoDatos = $tamanio - $inicioDatos - 32;
if ($largoDatos < 0) { fwrite(STDERR, "Archivo truncado.\n"); exit(1); }

$hmac = hash_init('sha256', HASH_HMAC, $claveMac);
hash_update($hmac, $iv);
$restan = $largoDatos;
while ($restan > 0) {
    $trozo = (string) fread($in, (int) min(TROZO, $restan));
    hash_update($hmac, $trozo);
    $restan -= strlen($trozo);
}
$esperado = hash_final($hmac, true);
$recibido = (string) fread($in, 32);

if (!hash_equals($esperado, $recibido)) {
    fwrite(STDERR, "HMAC INVALIDO: el archivo fue alterado o esta corrupto. No se descifra.\n");
    exit(2);
}

// Segunda pasada: ahora si se descifra.
fseek($in, $inicioDatos);
$out = fopen($salida, 'wb');
$bloque = 0;
$restan = $largoDatos;
while ($restan > 0) {
    $trozo = (string) fread($in, (int) min(TROZO, $restan));
    $alto = substr($iv, 0, 8);
    $bajo = unpack('J', substr($iv, 8, 8))[1] ?? 0;
    $contador = $alto . pack('J', ($bajo + $bloque) & PHP_INT_MAX);
    fwrite($out, (string) openssl_decrypt($trozo, 'aes-256-ctr', $claveAes, OPENSSL_RAW_DATA, $contador));
    $bloque += (int) ceil(strlen($trozo) / 16);
    $restan -= strlen($trozo);
}
fclose($in);
fclose($out);

fwrite(STDOUT, "Descifrado en $salida (" . filesize($salida) . " bytes). HMAC verificado.\n");
