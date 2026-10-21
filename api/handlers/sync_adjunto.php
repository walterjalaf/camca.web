<?php
declare(strict_types=1);
if (!defined('CAMCA_BOOT')) { http_response_code(404); exit; }

/**
 * POST /api/v1/sync/adjunto
 *
 * El carril PESADO: fotos y firmas, subidas POR TROZOS y reanudables.
 *
 * Por que por trozos y no de una: max_execution_time en Hostinger compartido
 * son 25-30 segundos, y a las 20:00 pueden estar subiendo seis choferes a la
 * vez desde la bajada del cerro con 64 kbps. Una foto de 200 kB de un solo
 * golpe se corta y se reintenta entera; en trozos de 128 kB, cada intento
 * avanza y lo avanzado no se pierde.
 *
 * EL OFFSET LO DICE EL SERVIDOR, siempre, en TODA respuesta. Si lo decidiera
 * el cliente, un reintento a mitad de trozo duplica bytes y el sha256 final no
 * cierra: el archivo queda corrupto y nadie se entera hasta que alguien
 * intenta abrir la foto meses despues.
 *
 * Los binarios se escriben FUERA de public_html (camca_priv/evidencias/AAAA/MM):
 * el deploy FTP sincroniza y borraria lo que no viaja en dist/, y ademas
 * serian descargables por URL sin ninguna sesion.
 */

$metadatos = $_SERVER['HTTP_X_CAMCA_ADJUNTO'] ?? '';
if ($metadatos === '') {
    throw new ErrorValidacion(['adjunto' => 'Falta la cabecera X-Camca-Adjunto.']);
}
$meta = json_decode($metadatos, true);
if (!is_array($meta)) {
    throw new ErrorValidacion(['adjunto' => 'Cabecera X-Camca-Adjunto ilegible.']);
}

$v = new Validar($meta);
$uuid   = $v->uuid('uuid');
$tipo   = $v->enum('tipo', ['foto', 'firma', 'nota']);
$total  = $v->entero('bytes', 1, 12 * 1024 * 1024);
$offset = $v->entero('offset', 0, 12 * 1024 * 1024);
$sha    = $v->texto('sha256', 64, 64, false);
$jornadaId = $v->entero('jornada_id', 1, 4294967295, false);
$orden     = $v->entero('parada_orden', 1, 999, false);
// De qué baño o desagote es la foto y qué muestra (FJ.6). Por uuid: la foto
// puede llegar antes o después del evento del servicio.
$servicioUuid = $v->uuid('servicio_uuid', false);
$categoria    = $v->enum('categoria', Servicio::CATEGORIAS, false);
// La foto o la firma de un punto agregado en el campo: por su uuid, como sus
// eventos (revisión de la Fase 5).
$paradaUuid   = $v->uuid('parada_uuid', false);
$v->fin();

// La foto de un baño va con la jornada de ese baño (revisión de la Fase 5):
// con el uuid de un servicio ajeno se le podía cambiar la foto al informe.
if ($servicioUuid !== null) {
    $deServicio = Db::col('SELECT jornada_id FROM servicio_unidad WHERE uuid = :u', [':u' => $servicioUuid]);
    if ($deServicio !== null && ($jornadaId === null || (int) $deServicio !== $jornadaId)) {
        throw new ErrorNoEncontrado('No existe ese servicio.');
    }
}

$u = Policy::usuario();

// Pertenencia (revisión de la Fase 2): una evidencia no se cuelga de la
// jornada de otro chofer. Sin esto, un chofer podía poner su firma en la
// parada ajena. 404 y no 403, como jornada.php: no se confirma que exista.
if ($jornadaId !== null) {
    $existe = Db::col('SELECT 1 FROM jornada WHERE id = :j', [':j' => $jornadaId]);
    if ($existe !== null && $existe !== false && !Jornada::puedeEscribir($jornadaId, (int) $u['id'])) {
        Log::aviso('adjunto_jornada_ajena', ['jornada' => $jornadaId, 'quien' => (int) $u['id']]);
        throw new ErrorNoEncontrado('No existe esa jornada.');
    }
}

// Trozo crudo.
$trozo = file_get_contents('php://input');
if ($trozo === false) $trozo = '';
$largo = strlen($trozo);

$raiz = Config::get('rutas.evidencias', Config::priv() . '/evidencias');
$carpeta = $raiz . '/' . gmdate('Y/m');
if (!is_dir($carpeta) && !@mkdir($carpeta, 0700, true) && !is_dir($carpeta)) {
    Log::error('evidencia_carpeta', ['carpeta' => $carpeta]);
    throw new ErrorMantenimiento('SIN_ALMACENAMIENTO', 'No se pudo preparar el almacenamiento.');
}

// La extensión de una foto es PROVISORIA: el teléfono manda WebP, pero si el
// navegador no lo codifica (Safari en iPhone) manda JPEG. El formato real se
// mira en los bytes al completar (FJ.1), no se supone.
$extension = match ($tipo) {
    'firma' => 'svg',
    'nota'  => 'txt',
    default => 'webp',
};

$fila = Db::una('SELECT id, offset_bytes, completa, bytes_esperados, ruta_relativa FROM evidencia WHERE uuid = :u', [':u' => $uuid]);

// Un adjunto que se retoma sigue escribiendo en SU archivo parcial: si la
// subida empezó el 31 y sigue el 1, la carpeta del mes ya es otra.
$relativa = $fila !== null ? (string) $fila['ruta_relativa'] : gmdate('Y/m') . '/' . $uuid . '.' . $extension;
$absoluta = $raiz . '/' . $relativa;
$parcial  = $absoluta . '.part';
if (!is_dir(dirname($absoluta))) @mkdir(dirname($absoluta), 0700, true);

if ($fila === null) {
    Db::q(
        'INSERT INTO evidencia (uuid, parada_id, servicio_uuid, jornada_id, tipo, categoria, ruta_relativa, bytes_esperados, sha256, mime, offset_bytes, completa, creado_utc)
         VALUES (:u, NULL, :su, :j, :t, :ca, :r, :be, :s, :m, 0, 0, UTC_TIMESTAMP())',
        [
            ':u'  => $uuid,
            ':su' => $servicioUuid,
            ':ca' => $categoria,
            ':j'  => $jornadaId,
            ':t'  => $tipo,
            ':r'  => $relativa,
            ':be' => $total,
            ':s'  => $sha,
            ':m'  => $tipo === 'firma' ? 'image/svg+xml' : ($tipo === 'nota' ? 'text/plain' : 'image/webp'),
        ]
    );
    $offsetServidor = 0;
} else {
    if ((int) $fila['completa'] === 1) {
        // Ya estaba completa: el cliente puede sacarla de la cola.
        Http::ok(['uuid' => $uuid, 'offset' => (int) $fila['bytes_esperados'], 'completa' => true, 'duplicado' => true]);
    }
    $offsetServidor = (int) $fila['offset_bytes'];
}

// Si el cliente manda desde un offset que no es el del servidor, NO se
// escribe: se le devuelve el offset autoritativo y que reintente desde ahi.
// Esta es la regla que evita los archivos con bytes duplicados.
if ($offset !== $offsetServidor) {
    Http::ok([
        'uuid'      => $uuid,
        'offset'    => $offsetServidor,
        'completa'  => false,
        'reubicar'  => true,
        'mensaje'   => 'Continuar desde el offset indicado.',
    ]);
}

if ($largo > 0) {
    $fh = @fopen($parcial, $offsetServidor === 0 ? 'wb' : 'cb');
    if ($fh === false) {
        throw new ErrorMantenimiento('SIN_ALMACENAMIENTO', 'No se pudo escribir la evidencia.');
    }
    // Escritura POSICIONAL: nunca append. Si dos peticiones se cruzan, el
    // append duplicaria bytes y el append no es reintentable.
    fseek($fh, $offsetServidor);
    $escritos = fwrite($fh, $trozo);
    fflush($fh);
    fclose($fh);

    if ($escritos === false || $escritos !== $largo) {
        throw new ErrorMantenimiento('ESCRITURA_PARCIAL', 'No se pudo guardar el trozo completo.');
    }
    $offsetServidor += $escritos;
    Db::q('UPDATE evidencia SET offset_bytes = :o WHERE uuid = :u', [':o' => $offsetServidor, ':u' => $uuid]);
}

$completa = $offsetServidor >= $total;

if ($completa) {
    // Verificacion de integridad antes de dar por buena la evidencia.
    $hashReal = hash_file('sha256', $parcial);
    if ($sha !== null && !hash_equals($sha, (string) $hashReal)) {
        // El archivo llego mal. Se descarta y se pide de nuevo desde cero:
        // una evidencia corrupta es peor que una evidencia ausente, porque
        // se descubre tarde y ya nadie puede volver a sacar esa foto.
        @unlink($parcial);
        Db::q('UPDATE evidencia SET offset_bytes = 0 WHERE uuid = :u', [':u' => $uuid]);
        Log::aviso('evidencia_hash', ['uuid' => $uuid]);
        Http::ok(['uuid' => $uuid, 'offset' => 0, 'completa' => false, 'reenviar' => true,
                  'mensaje' => 'La evidencia llegó dañada. Se vuelve a pedir.']);
    }

    // El formato de una foto, por sus primeros bytes. Algo que no es una
    // imagen conocida NO se rechaza: un 422 traba para siempre el carril de
    // fotos del teléfono (sync.js corta en el primer error) y lo que venga
    // detrás no sube nunca. Se guarda como binario, se sirve como descarga y
    // queda el aviso en el log.
    $mime = $tipo === 'firma' ? 'image/svg+xml' : ($tipo === 'nota' ? 'text/plain' : 'image/webp');
    if ($tipo === 'foto') {
        $cabeza = (string) @file_get_contents($parcial, false, null, 0, 16);
        [$extReal, $mime] = match (true) {
            str_starts_with($cabeza, "\xFF\xD8\xFF")                         => ['jpg', 'image/jpeg'],
            str_starts_with($cabeza, 'RIFF') && substr($cabeza, 8, 4) === 'WEBP'  => ['webp', 'image/webp'],
            str_starts_with($cabeza, "\x89PNG\r\n\x1A\n")                  => ['png', 'image/png'],
            default                                                                => ['bin', 'application/octet-stream'],
        };
        if ($extReal === 'bin') Log::aviso('evidencia_formato_desconocido', ['uuid' => $uuid]);
        $relativa = (string) preg_replace('/\.[a-z0-9]+$/', '.' . $extReal, $relativa);
        $absoluta = $raiz . '/' . $relativa;
    }

    @rename($parcial, $absoluta);

    // Se enlaza con la parada, si vino identificada.
    $paradaId = null;
    if ($jornadaId !== null && $paradaUuid !== null) {
        $real = Servicio::ordenDePunto($jornadaId, $paradaUuid);
        if ($real !== null) $orden = $real;
    }
    if ($jornadaId !== null && $orden !== null) {
        $paradaId = Db::col(
            'SELECT id FROM parada_ejecucion WHERE jornada_id = :j AND orden = :o',
            [':j' => $jornadaId, ':o' => $orden]
        );
    }

    Db::q(
        'UPDATE evidencia SET completa = 1, bytes = :b, sha256 = :s, parada_id = :p, ruta_relativa = :r, mime = :m WHERE uuid = :u',
        [':b' => $offsetServidor, ':s' => $hashReal, ':p' => $paradaId, ':r' => $relativa, ':m' => $mime, ':u' => $uuid]
    );

    Hash::auditar('evidencia', (int) Db::col('SELECT id FROM evidencia WHERE uuid = :u', [':u' => $uuid]), 'recibida', [
        'uuid' => $uuid, 'tipo' => $tipo, 'bytes' => $offsetServidor, 'sha256' => $hashReal,
    ]);

    // La última foto de un día cerrado sin señal lo confirma (FJ.2).
    if ($jornadaId !== null) Jornada::confirmarSiCompleta($jornadaId);
}

Http::ok([
    'uuid'     => $uuid,
    'offset'   => $offsetServidor,
    'completa' => $completa,
]);
