<?php
// ============================================================
// CAMCA · Configuración con secretos.
//
// ESTE ARCHIVO NO VA AL REPO NI AL DEPLOY.
// Se copia A MANO por FTP una sola vez a:
//     /home/uXXXXXXXX/camca_priv/config.php
// es decir FUERA de public_html.
//
// Por qué fuera: SamKirkland/FTP-Deploy-Action SINCRONIZA y borra
// en destino lo que no está en dist/. Todo lo que la aplicación
// escribe en runtime (evidencias, logs, backups) y todo secreto
// tiene que estar fuera de su alcance, o un deploy se lo lleva.
// ============================================================
return [
  'entorno' => 'produccion',          // produccion | staging

  'db' => [
    'host'   => 'localhost',
    'nombre' => 'uXXXXXXXX_camca',
    'usuario'=> 'uXXXXXXXX_camca',
    'clave'  => 'CAMBIAR',
  ],

  // Pepper del PIN. Vive fuera de la base a propósito: un dump
  // robado no alcanza para atacar los PIN de 6 dígitos por fuerza bruta.
  'pepper_pin' => 'CAMBIAR_64_BYTES_ALEATORIOS',

  // Token de Wialon. Da acceso a TODA la flota: nunca en el navegador,
  // nunca en el repo, nunca en dist/.
  'wialon' => [
    'host'  => 'https://hst-api.wialon.us',
    'token' => 'CAMBIAR',
  ],

  // Rutas absolutas de runtime (todas bajo camca_priv/).
  'rutas' => [
    'evidencias' => '/home/uXXXXXXXX/camca_priv/evidencias',
    'logs'       => '/home/uXXXXXXXX/camca_priv/logs',
    'backups'    => '/home/uXXXXXXXX/camca_priv/backups',
    'estado'     => '/home/uXXXXXXXX/camca_priv/estado',
  ],

  'mail' => [
    'host'    => 'smtp.hostinger.com',
    'puerto'  => 465,
    'seguro'  => 'ssl',
    'usuario' => 'no-reply@camcasoluciones.com.ar',
    'clave'   => 'CAMBIAR',
    'desde'   => 'no-reply@camcasoluciones.com.ar',
    'destino' => 'camcadistribuciones@gmail.com',
  ],

  // Clave PÚBLICA RSA-4096 de CAMCA. El servidor CIFRA y no puede descifrar:
  // si alguien se lleva el hosting entero, no se lleva los backups.
  // La privada se custodia fuera — dos copias en manos distintas y una impresa.
  'backup' => [
    'clave_publica_pem' => '/home/uXXXXXXXX/camca_priv/backup_publica.pem',
    'repo'              => 'CAMCA/camca-backups',
    'token_github'      => 'CAMBIAR',   // PAT fine-grained, contents:write, UN solo repo
  ],

  // Firma Ed25519 de los remitos (F2.3). La privada la genera
  // tools/generar_clave_firma.php y va en este mismo directorio; a diferencia
  // de la del backup, TIENE que estar en el servidor (firma solo). Sin ella, o
  // sin la extensión sodium, no hay certificación (S10).
  // claves_publicas: las RETIRADAS, en base64. Sin listar la vieja al cambiar
  // de clave, los remitos firmados con ella dejan de verificar.
  'firma' => [
    'clave_privada'   => '/home/uXXXXXXXX/camca_priv/firma_ed25519.key',
    'claves_publicas' => [],
  ],

  // Ancla diaria (F2.5): la cabeza firmada de las cadenas sale por mail a
  // quien custodia, además de viajar en el backup. Que NO sea la casilla
  // comercial: el mail se guarda, no se contesta.
  'ancla' => [
    'destinatarios' => ['CAMBIAR@camcasoluciones.com.ar'],
  ],

  // IPs del proxy/CDN (hcdn) que está delante del sitio. SÓLO si la conexión
  // viene de una de estas se le cree a X-Forwarded-For para saber la IP real;
  // si no, cualquiera la falsifica y esquiva los límites por IP. Vacío = se usa
  // la IP de la conexión. Se completa con lo que diga el preflight (H1).
  'red' => [
    'proxies' => [],
  ],

  // Dirección pública del sitio: es la que va en el QR de cada remito (F2.4).
  'sitio' => [
    'url_publica' => 'https://camcasoluciones.com.ar',
  ],

  // Mapa de calles del panel de oficina (pestaña Flota). OPCIONAL: sin esta
  // sección se usan los valores de abajo. Las teselas se piden a demanda —la
  // que alguien está mirando, nunca en bloque— y se guardan en
  // camca_priv/teselas (supuesto S7). Con teselas_url vacía el panel dibuja la
  // flota sobre fondo liso, sin calles.
  // Para pasar a un proveedor pago, su dirección con {z}, {x}, {y} (y su
  // clave, si la lleva) y la atribución que ese proveedor pida mostrar.
  'mapa' => [
    'teselas_url'    => 'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
    'atribucion'     => '© OpenStreetMap',
    'atribucion_url' => 'https://www.openstreetmap.org/copyright',
    'zoom_max'       => 18,
    'cache_max_mb'   => 200,
  ],
];
