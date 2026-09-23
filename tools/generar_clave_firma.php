<?php
declare(strict_types=1);

/**
 * Genera la clave Ed25519 con la que el servidor firma los remitos. Paso F2.3.
 *
 * A DIFERENCIA DE LA CLAVE DEL BACKUP, ESTA SÍ VIVE EN EL SERVIDOR: el
 * servidor tiene que firmar solo, cada vez que la oficina emite un remito.
 * Se genera en una computadora de confianza, se sube a camca_priv/ (fuera de
 * public_html) y se guarda una copia fuera del servidor (H16).
 *
 * La protección contra quien robe esta clave no es la custodia sino el ancla
 * diaria (F2.5): puede firmar remitos nuevos, pero no reescribir los que ya
 * se anclaron sin que se note.
 *
 * Uso:
 *   php -d extension=sodium tools/generar_clave_firma.php [carpeta-destino]
 *
 * Deja:
 *   firma_ed25519.key     la privada, para camca_priv/ (permisos 600)
 *   firma_ed25519.pub     la pública, para publicar y para la configuración
 */

if (PHP_SAPI !== 'cli') { exit(1); }

if (!function_exists('sodium_crypto_sign_keypair')) {
    fwrite(STDERR, "Falta la extensión sodium. Probá:  php -d extension=sodium tools/generar_clave_firma.php\n");
    exit(1);
}

$destino = rtrim($argv[1] ?? getcwd(), '/\\');
if (!is_dir($destino)) {
    fwrite(STDERR, "No existe la carpeta $destino\n");
    exit(1);
}
$priv = $destino . DIRECTORY_SEPARATOR . 'firma_ed25519.key';
$pub  = $destino . DIRECTORY_SEPARATOR . 'firma_ed25519.pub';

// No se pisa una clave existente: los remitos ya firmados con ella se
// verifican con su pública, y perderla obliga a listarla a mano como retirada.
foreach ([$priv, $pub] as $r) {
    if (file_exists($r)) {
        fwrite(STDERR, "Ya existe $r. No se pisa.\n");
        exit(1);
    }
}

$par = sodium_crypto_sign_keypair();
$publica = sodium_crypto_sign_publickey($par);
file_put_contents($priv, base64_encode(sodium_crypto_sign_secretkey($par)) . "\n");
@chmod($priv, 0600);
file_put_contents($pub, base64_encode($publica) . "\n");
$id = substr(hash('sha256', $publica), 0, 16);

echo "Clave generada.\n\n";
echo "  Privada:  $priv\n";
echo "  Pública:  $pub\n";
echo "  Id:       $id\n\n";
echo "Siguiente:\n";
echo "  1. Subí firma_ed25519.key a camca_priv/ (NUNCA a public_html ni al repositorio).\n";
echo "  2. Guardá una copia de las dos fuera del servidor (pendiente H16).\n";
echo "  3. Si reemplaza a una clave anterior, agregá la pública VIEJA a\n";
echo "     'firma' => ['claves_publicas' => [...]] en config.php: sin eso, los\n";
echo "     remitos firmados con ella dejan de verificar.\n";
