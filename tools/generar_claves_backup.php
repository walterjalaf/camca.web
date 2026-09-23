<?php
declare(strict_types=1);

/**
 * Genera el par de claves del backup cifrado.
 *
 * ESTO SE CORRE UNA SOLA VEZ, EN LA COMPUTADORA DE QUIEN VA A CUSTODIAR LA
 * CLAVE PRIVADA. Nunca en el servidor: si la privada pasa por el servidor, el
 * cifrado deja de proteger de nada, porque quien se lleve el hosting se lleva
 * las dos mitades.
 *
 * Uso:
 *   php tools/generar_claves_backup.php [carpeta-destino]
 *
 * En Windows, si falla con "configuration file routines", falta openssl.cnf:
 *   set OPENSSL_CONF=C:\ruta\a\openssl.cnf
 */

if (PHP_SAPI !== 'cli') { exit(1); }

$destino = $argv[1] ?? getcwd();
if (!is_dir($destino)) {
    fwrite(STDERR, "No existe la carpeta $destino\n");
    exit(1);
}

$rutaPriv = rtrim($destino, '/\\') . DIRECTORY_SEPARATOR . 'camca-backup-PRIVADA.pem';
$rutaPub  = rtrim($destino, '/\\') . DIRECTORY_SEPARATOR . 'camca-backup-publica.pem';

// No se pisa un par existente. Perder la privada de un backup ya hecho
// significa perder ese backup para siempre.
foreach ([$rutaPriv, $rutaPub] as $r) {
    if (file_exists($r)) {
        fwrite(STDERR, "Ya existe $r\n");
        fwrite(STDERR, "No se pisa: si hay backups hechos con esa clave, perderla los vuelve ilegibles.\n");
        exit(1);
    }
}

$res = openssl_pkey_new([
    'private_key_bits' => 4096,
    'private_key_type' => OPENSSL_KEYTYPE_RSA,
]);

if ($res === false) {
    $detalle = [];
    while ($e = openssl_error_string()) $detalle[] = $e;
    fwrite(STDERR, "No se pudo generar el par de claves.\n");
    if (stripos(implode(' ', $detalle), 'configuration file') !== false) {
        fwrite(STDERR, "Falta openssl.cnf. En Windows:\n");
        fwrite(STDERR, "  set OPENSSL_CONF=C:\\ruta\\a\\openssl.cnf\n");
    }
    fwrite(STDERR, implode("\n", $detalle) . "\n");
    exit(1);
}

openssl_pkey_export($res, $privada);
$publica = openssl_pkey_get_details($res)['key'];

file_put_contents($rutaPriv, $privada);
file_put_contents($rutaPub, $publica);
@chmod($rutaPriv, 0600);

$huella = substr(hash('sha256', $publica), 0, 32);

echo <<<TEXTO

  Par de claves generado.

  PUBLICA   $rutaPub
            Va al servidor, a camca_priv/backup_publica.pem
            Con esta el servidor CIFRA. No sirve para descifrar.

  PRIVADA   $rutaPriv
            NUNCA va al servidor. Con esta se RESTAURA.
            Si se pierde, todos los backups cifrados quedan ilegibles.
            No hay forma de recuperarlos. No exagero: ninguna.

  Huella de la publica: $huella
  (sirve para verificar despues que la del servidor es esta misma)


  QUE HACER AHORA CON LA PRIVADA
  ------------------------------
  Hacen falta DOS copias, en manos de personas distintas, para que ni la
  perdida de un equipo ni la ausencia de una persona dejen a CAMCA sin
  poder restaurar.

  Recomendacion, si no esta definido:

    Copia 1 — la persona que decide en CAMCA (direccion).
              En un gestor de contrasenias, o en un pendrive guardado
              bajo llave en la oficina.

    Copia 2 — quien lleva la administracion de sistemas en CAMCA.
              En otro lugar fisico distinto del anterior.

    Copia 3 — IMPRESA en papel, en la caja fuerte o con el contador.
              Un papel sobrevive a un ransomware y a un disco quemado.
              Son unas 50 lineas de texto.

  CIAF puede tener una copia operativa para poder ayudar en una
  restauracion, pero NO deberia ser la unica: el dia que CAMCA cambie de
  proveedor de software, la capacidad de restaurar sus propios backups se
  tiene que quedar con CAMCA.

  Lo que NO hay que hacer:
    - Mandarla por mail o por WhatsApp.
    - Guardarla en el mismo servidor, ni en el repositorio de backups.
    - Dejarla en la carpeta del proyecto (el .gitignore ya la bloquea,
      pero no cuentes con eso).

  Anota en un lugar visible QUIEN tiene cada copia y desde cuando.
  Un backup cifrado cuya clave nadie sabe donde esta es un archivo de
  ruido aleatorio con nombre de backup.


  PROXIMO PASO
  ------------
  1. Copiar camca-backup-publica.pem al servidor, a:
       /home/uXXXXXXXX/camca_priv/backup_publica.pem
  2. En camca_priv/config.php, apuntar 'backup.clave_publica_pem' ahi.
  3. Guardar la privada segun lo de arriba y BORRARLA de esta carpeta.
  4. Probar la restauracion de punta a punta con el primer backup:
       php tools/descifrar_backup.php <archivo.enc> <privada.pem> salida.tar
     Un backup que nunca se restauro no es un backup.


TEXTO;
