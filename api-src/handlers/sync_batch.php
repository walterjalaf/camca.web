<?php
declare(strict_types=1);
if (!defined('CAMCA_BOOT')) { http_response_code(404); exit; }

/**
 * POST /api/v1/sync/lote
 *
 * El carril LIVIANO: los eventos JSON de la jornada. Se manda primero y solo,
 * sin adjuntos, porque es lo que hace que el supervisor vea la jornada completa
 * —paradas, horas, motivos— ANTES de que suba la primera foto. Con 20 segundos
 * de senial en un repecho de la bajada alcanza para vaciarlo.
 *
 * IDEMPOTENCIA DOBLE. El mismo lote reenviado tres veces produce UNA fila:
 *   - uuid: clave tecnica, UNIQUE.
 *   - (jornada, orden de parada, tipo, ronda): clave de negocio, por si el
 *     cliente perdio el uuid y regenero el evento. La ronda es cuantas veces
 *     se reabrio la parada (ver 0017): sin ella, cerrar una parada reabierta
 *     se descartaba como duplicado y nunca se aplicaba.
 * Se responde que paso con CADA uuid para que el cliente sepa exactamente que
 * puede sacar de la cola. Nunca se borra nada que el servidor no haya nombrado.
 *
 * Un evento que no se puede procesar se RECHAZA explicitamente y se dice por
 * que. Lo que no se nombra queda pendiente y se reintenta: el silencio nunca
 * significa exito.
 */

const MAX_EVENTOS = 200;

$datos = Http::cuerpo();
$eventos = $datos['eventos'] ?? null;
if (!is_array($eventos)) {
    throw new ErrorValidacion(['eventos' => 'Falta la lista de eventos.']);
}
if (count($eventos) > MAX_EVENTOS) {
    throw new ErrorValidacion(['eventos' => 'Maximo ' . MAX_EVENTOS . ' eventos por lote.']);
}

$u = Policy::usuario();
$dispositivoId = $u['dispositivo_id'] ?? null;
$ahora = time();

$aceptados = [];
$duplicados = [];
$rechazados = [];
$jornadasTocadas = [];   // jornadas con algun evento aceptado en este lote

foreach ($eventos as $ev) {
    $uuid = is_string($ev['uuid'] ?? null) ? strtolower($ev['uuid']) : null;
    if ($uuid === null || !preg_match('/^[0-9a-f-]{36}$/', $uuid)) {
        $rechazados[] = ['uuid' => $ev['uuid'] ?? null, 'motivo' => 'uuid invalido'];
        continue;
    }

    $tipo = is_string($ev['tipo'] ?? null) ? $ev['tipo'] : null;
    if ($tipo === null || $tipo === '') {
        $rechazados[] = ['uuid' => $uuid, 'motivo' => 'falta el tipo'];
        continue;
    }

    $jornadaId = isset($ev['jornada_id']) ? (int) $ev['jornada_id'] : null;
    $orden     = isset($ev['parada_orden']) ? (int) $ev['parada_orden'] : null;
    $sitioId   = isset($ev['sitio_id']) ? (int) $ev['sitio_id'] : null;
    // Un telefono viejo no la manda: es la ronda 0, que es lo que siempre fue.
    $ronda     = isset($ev['ronda']) ? max(0, min(999, (int) $ev['ronda'])) : 0;

    // Un punto agregado en el campo se busca por su uuid y no por el número
    // que le puso el teléfono (revisión de la Fase 5): dos teléfonos de la
    // misma cuadrilla sin señal pueden haber elegido el mismo número, y con
    // él el cierre de uno se tomaba por un reenvío del otro. Se resuelve
    // ANTES de guardar el evento, para que su clave de negocio sea la de la
    // parada de verdad.
    $datosEv = is_array($ev['datos'] ?? null) ? $ev['datos'] : [];
    if ($jornadaId !== null && $tipo !== 'parada_agregada' && isset($datosEv['parada_uuid'])) {
        $real = Servicio::ordenDePunto($jornadaId, $datosEv['parada_uuid']);
        if ($real === null) {
            $rechazados[] = ['uuid' => $uuid, 'motivo' => 'El punto agregado todavía no llegó al servidor.', 'codigo' => 'PARADA_DESCONOCIDA'];
            continue;
        }
        if ($orden !== null) $orden = $real;
        if (isset($datosEv['parada_orden'])) $ev['datos']['parada_orden'] = $real;
    }

    // Hora del telefono y desfase respecto del servidor. Se guardan los dos:
    // un reloj corrido tiene que poder verse, no descubrirse en una auditoria.
    $ocurridoMs = isset($ev['ocurrido_ms']) ? (int) $ev['ocurrido_ms'] : $ahora * 1000;
    $delta = $ahora * 1000 - $ocurridoMs;
    $ocurridoUtc = gmdate('Y-m-d H:i:s', intdiv($ocurridoMs, 1000));

    // PERTENENCIA (revisión de la Fase 2). Sin esto, cualquier chofer con
    // sesión podía mandar eventos sobre la jornada de OTRO —los ids son
    // correlativos— y, desde F2.2, escribirle la conformidad del cliente: un
    // papel que el cliente ve y que después se certifica. Misma regla que
    // jornada.php: la jornada sin dueño se acepta (el cron la crea sin chofer),
    // la de otro no. Se rechaza con motivo y el teléfono lo deja en su cola.
    // La regla vive en Jornada::puedeEscribir (FJ.3: también la cuadrilla
    // asignada ese día). Una jornada que no existe pasa como siempre: el
    // evento se guarda y no tiene efecto.
    if ($jornadaId !== null) {
        $existe = Db::col('SELECT 1 FROM jornada WHERE id = :j', [':j' => $jornadaId]);
        if ($existe !== null && $existe !== false && !Jornada::puedeEscribir($jornadaId, (int) $u['id'])) {
            Log::aviso('sync_jornada_ajena', ['jornada' => $jornadaId, 'quien' => (int) $u['id']]);
            $rechazados[] = ['uuid' => $uuid, 'motivo' => 'la jornada es de otro chofer'];
            continue;
        }
    }

    try {
        Db::tx(static function () use ($ev, $uuid, $tipo, $jornadaId, $orden, $ronda, $sitioId, $ocurridoUtc, $delta, $dispositivoId, $u) {
            // El duplicado es el del evento, no cualquier clave repetida al
            // aplicarlo (revisión de la Fase 5): ésas se tomaban también por
            // «ya estaba» y el dato se perdía en silencio.
            try {
            Db::q(
                'INSERT INTO evento_sync (uuid, jornada_id, sitio_id, parada_orden, ronda, dispositivo_id, tipo, payload, ocurrido_utc, recibido_utc, delta_reloj_ms)
                 VALUES (:u, :j, :s, :o, :r, :d, :t, :p, :oc, UTC_TIMESTAMP(), :dr)',
                [
                    ':u'  => $uuid,
                    ':j'  => $jornadaId,
                    ':s'  => $sitioId,
                    ':o'  => $orden,
                    ':r'  => $ronda,
                    ':d'  => $dispositivoId,
                    ':t'  => $tipo,
                    ':p'  => json_encode($ev['datos'] ?? [], JSON_UNESCAPED_UNICODE),
                    ':oc' => $ocurridoUtc,
                    ':dr' => $delta,
                ]
            );
            } catch (PDOException $e) {
                if (Db::esDuplicado($e)) throw new CamcaEventoDuplicado();
                throw $e;
            }
            camca_aplicar_evento($tipo, $jornadaId, $orden, $ev['datos'] ?? [], $ocurridoUtc, [
                'uuid' => $uuid, 'ronda' => $ronda, 'dispositivo_id' => $dispositivoId, 'usuario_id' => (int) $u['id'],
            ]);
        });
        $aceptados[] = $uuid;
        if ($jornadaId !== null) $jornadasTocadas[$jornadaId] = true;
    } catch (CamcaEventoDuplicado) {
        // Ya estaba: el cliente puede sacarlo de la cola con tranquilidad.
        $duplicados[] = $uuid;
    } catch (PDOException $e) {
        if (Db::esDuplicado($e)) {
            Log::aviso('sync_choque', ['uuid' => $uuid, 'tipo' => $tipo]);
            $rechazados[] = ['uuid' => $uuid, 'motivo' => 'choca con un dato que ya está cargado', 'codigo' => 'DATO_REPETIDO'];
        } else {
            Log::error('sync_evento', ['uuid' => $uuid, 'sqlstate' => $e->getCode()]);
            $rechazados[] = ['uuid' => $uuid, 'motivo' => 'error al guardar'];
        }
    } catch (ErrorConflicto $e) {
        // Un conflicto de negocio se dice con su motivo y el teléfono lo deja
        // en la cola: puede resolverse solo cuando llegue lo que falta (un
        // cierre del día antes que el evento de una parada, por ejemplo).
        $rechazados[] = ['uuid' => $uuid, 'motivo' => $e->getMessage(), 'codigo' => $e->codigo];
    } catch (Throwable $e) {
        Log::error('sync_evento', ['uuid' => $uuid, 'detalle' => $e->getMessage()]);
        $rechazados[] = ['uuid' => $uuid, 'motivo' => 'error al aplicar'];
    }
}

/** El evento ya estaba en evento_sync: un reenvío. */
final class CamcaEventoDuplicado extends RuntimeException {}

/**
 * Aplica el efecto del evento sobre la jornada.
 *
 * REGLA DE CONFLICTO (para el supervisor, en castellano):
 *   - Gana el TERRENO en hora de arribo, cantidad ejecutada y evidencias.
 *   - Gana la OFICINA en el estado, si la parada ya fue certificada.
 * En Fase 0 no hay certificacion, asi que el terreno gana siempre salvo que la
 * parada este bloqueada (destildada a mano).
 */
function camca_aplicar_evento(string $tipo, ?int $jornadaId, ?int $orden, array $datos, string $ocurridoUtc, array $evento = []): void
{
    // El cierre del día es de la jornada, no de una parada (FJ.2). Antes se
    // guardaba y no se aplicaba: las jornadas quedaban «en curso».
    if ($tipo === 'jornada_cerrada') {
        if ($jornadaId !== null && isset($evento['usuario_id'])) {
            Jornada::cerrar($jornadaId, (int) $evento['usuario_id'], 'telefono', $ocurridoUtc);
        }
        return;
    }

    // Servicio por unidad (FJ.6): un baño o un desagote. Viaja sin
    // parada_orden en el evento —son varios por parada y la clave de negocio
    // del lote es una por parada y tipo— y lleva la parada en los datos.
    if ($tipo === 'servicio_registrado') {
        if ($jornadaId === null) throw new ErrorConflicto('El servicio llegó sin jornada.', 'SERVICIO_INVALIDO');
        Servicio::registrar($jornadaId, (int) ($evento['usuario_id'] ?? 0), $datos, $ocurridoUtc);
        return;
    }

    // Un punto agregado en el campo (FJ.6): la parada todavía no existe.
    // Viaja sin parada_orden en el evento: el número que eligió el teléfono va
    // en los datos y el servidor puede darle otro (revisión de la Fase 5).
    if ($tipo === 'parada_agregada') {
        $pedido = isset($datos['orden']) ? (int) $datos['orden'] : $orden;
        if ($jornadaId === null || $pedido === null) throw new ErrorConflicto('La parada llegó sin jornada o sin número.', 'PARADA_INVALIDA');
        Servicio::agregarParada($jornadaId, $pedido, $datos);
        return;
    }

    // Odómetro declarado (FJ.8): de la camioneta y el día, no de una parada.
    if ($tipo === 'odometro_declarado') {
        if ($jornadaId === null) throw new ErrorConflicto('La lectura llegó sin jornada.', 'ODOMETRO_INVALIDO');
        Odometro::declarar($jornadaId, (int) ($evento['usuario_id'] ?? 0), $datos, $ocurridoUtc);
        return;
    }

    // Combustible (FJ.9): de la camioneta, al cerrar el turno.
    if ($tipo === 'combustible_cargado') {
        if ($jornadaId === null) throw new ErrorConflicto('La carga llegó sin jornada.', 'COMBUSTIBLE_INVALIDO');
        Combustible::registrar($jornadaId, (int) ($evento['usuario_id'] ?? 0), $datos, $ocurridoUtc);
        return;
    }

    // Turnos (FJ.5): son de la jornada, no de una parada.
    if ($tipo === 'turno_iniciado' || $tipo === 'turno_cerrado') {
        if ($jornadaId === null) throw new ErrorConflicto('El turno llegó sin jornada.', 'TURNO_INVALIDO');
        if ($tipo === 'turno_iniciado') {
            Turno::iniciar($jornadaId, (int) ($evento['usuario_id'] ?? 0), $datos, $ocurridoUtc, $evento['dispositivo_id'] ?? null);
        } else {
            Turno::cerrar($jornadaId, $datos, $ocurridoUtc);
        }
        return;
    }

    if ($jornadaId === null || $orden === null) return;

    $p = Db::una(
        'SELECT id, estado, bloqueada, flujo FROM parada_ejecucion WHERE jornada_id = :j AND orden = :o',
        [':j' => $jornadaId, ':o' => $orden]
    );
    if ($p === null) return;

    // Gana la OFICINA una vez que verificó (revisión de la Fase 2). Lo que la
    // oficina miró es lo que va al remito: un cierre que llega después —un
    // reenvío, un teléfono tocado— no puede cambiar la cantidad ni la
    // conformidad de un trabajo ya verificado. El evento queda guardado en
    // evento_sync (se ve y se puede auditar) pero no se aplica. Si el chofer
    // tiene razón, la oficina devuelve el trabajo a «ejecutado» con motivo y
    // el siguiente cierre entra.
    if (in_array($p['flujo'], ['verificado', 'certificado', 'facturable', 'facturado', 'anulado'], true)) {
        Log::aviso('sync_tras_verificacion', ['parada' => (int) $p['id'], 'flujo' => $p['flujo'], 'tipo' => $tipo]);
        return;
    }

    // Un evento de una ronda VIEJA no pisa a uno nuevo (revisión de la Fase 2).
    // Si el primer cierre fue rechazado (un deadlock, por ejemplo) y quedó en
    // la cola, puede llegar DESPUÉS de la reapertura y del segundo cierre: sin
    // esto dejaría la cantidad vieja y la conformidad vieja. La ronda del
    // servidor es cuántas reaperturas ya recibió, sin contar este evento.
    $rondaServidor = (int) Db::col(
        "SELECT COUNT(*) FROM evento_sync
          WHERE jornada_id = :j AND parada_orden = :o AND tipo = 'parada_reabierta' AND uuid <> :u",
        [':j' => $jornadaId, ':o' => $orden, ':u' => (string) ($evento['uuid'] ?? '')]
    );
    if ((int) ($evento['ronda'] ?? 0) < $rondaServidor) {
        Log::aviso('sync_ronda_vieja', ['parada' => (int) $p['id'], 'ronda' => (int) ($evento['ronda'] ?? 0), 'actual' => $rondaServidor]);
        return;
    }

    switch ($tipo) {
        case 'parada_cerrada':
            // Una parada destildada a mano NO se vuelve a tildar sola: el
            // chofer ya dijo que no la hizo y el GPS no lo puede contradecir.
            if ((int) $p['bloqueada'] === 1 && ($datos['origen'] ?? 'manual') !== 'manual') return;

            Db::q(
                'UPDATE parada_ejecucion
                    SET estado = :e, cantidad_real = :c, motivo = NULL,
                        arribo_utc = COALESCE(:a, arribo_utc), cierre_utc = :ci,
                        origen = :o, precision_m = :pr, edad_fix_seg = :ed,
                        ambiguo = :am, bloqueada = 0, actualizado_utc = UTC_TIMESTAMP()
                  WHERE id = :id',
                [
                    ':e'  => 'ejecutada',
                    ':c'  => isset($datos['cantidad_real']) ? (int) $datos['cantidad_real'] : null,
                    ':a'  => isset($datos['arribo_ms']) ? gmdate('Y-m-d H:i:s', intdiv((int) $datos['arribo_ms'], 1000)) : null,
                    ':ci' => $ocurridoUtc,
                    // Con ?? también en la rama del medio: sin origen, leer
                    // $datos['origen'] era un aviso que el manejador de errores
                    // convierte en excepción, y el evento se rechazaba PARA
                    // SIEMPRE (lo encontró la revisión de la Fase 2).
                    ':o'  => in_array($datos['origen'] ?? 'manual', ['flota', 'telefono', 'manual'], true) ? ($datos['origen'] ?? 'manual') : 'manual',
                    ':pr' => isset($datos['precision_m']) ? (int) $datos['precision_m'] : null,
                    ':ed' => isset($datos['edad_fix_seg']) ? (int) $datos['edad_fix_seg'] : null,
                    ':am' => !empty($datos['ambiguo']) ? 1 : 0,
                    ':id' => $p['id'],
                ]
            );
            camca_registrar_conformidad((int) $p['id'], (int) $jornadaId, $datos, $ocurridoUtc, $evento);
            // Baño por baño, la cantidad son los baños vigentes de todos los turnos.
            Servicio::recontar((int) $p['id']);
            break;

        case 'parada_no_ejecutada':
            Db::q(
                'UPDATE parada_ejecucion
                    SET estado = :e, motivo = :m, cierre_utc = :ci, origen = :o,
                        bloqueada = 1, actualizado_utc = UTC_TIMESTAMP()
                  WHERE id = :id',
                [
                    ':e'  => 'no_ejecutada',
                    ':m'  => mb_substr((string) ($datos['motivo'] ?? ''), 0, 255) ?: null,
                    ':ci' => $ocurridoUtc,
                    ':o'  => 'manual',
                    ':id' => $p['id'],
                ]
            );
            // Si la parada estaba cerrada como hecha y con conformidad, ya no
            // lo está: esa conformidad era sobre un trabajo que no se hizo.
            Db::q('UPDATE conformidad SET vigente = 0 WHERE parada_id = :p AND vigente = 1', [':p' => $p['id']]);
            break;

        case 'parada_reabierta':
            // Destildado a mano: vuelve a planificada Y queda bloqueada, para
            // que el proximo mensaje del GPS no la vuelva a tildar hoy.
            Db::q(
                'UPDATE parada_ejecucion
                    SET estado = :e, cantidad_real = NULL, arribo_utc = NULL, cierre_utc = NULL,
                        origen = :o, bloqueada = 1, actualizado_utc = UTC_TIMESTAMP()
                  WHERE id = :id',
                [':e' => 'planificada', ':o' => 'ninguno', ':id' => $p['id']]
            );
            // La conformidad era sobre el cierre que se acaba de deshacer. Deja
            // de valer, pero queda: que un cliente haya firmado conforme sobre
            // una parada que después se reabrió es un hecho, no un error.
            Db::q('UPDATE conformidad SET vigente = 0 WHERE parada_id = :p AND vigente = 1', [':p' => $p['id']]);
            // Lo mismo los baños y desagotes de ese cierre (FJ.6); si la reabre
            // un turno, sólo los suyos.
            Servicio::anularDeParada((int) $p['id'], 'parada reabierta', $datos['turno_uuid'] ?? null);
            break;

        case 'arribo':
            Db::q(
                'UPDATE parada_ejecucion
                    SET arribo_utc = COALESCE(arribo_utc, :a), origen = CASE WHEN origen = :n THEN :o ELSE origen END,
                        actualizado_utc = UTC_TIMESTAMP()
                  WHERE id = :id',
                [
                    // El arribo es el INICIO de la permanencia, no el final:
                    // es la hora en que el camion llego, no en que se fue.
                    ':a'  => isset($datos['desde_ms']) ? gmdate('Y-m-d H:i:s', intdiv((int) $datos['desde_ms'], 1000)) : $ocurridoUtc,
                    ':n'  => 'ninguno',
                    ':o'  => 'telefono',
                    ':id' => $p['id'],
                ]
            );
            break;
    }
}

/**
 * La conformidad del cliente que vino con el cierre de la parada (F2.2).
 *
 * Se guarda lo que llegó, sin inventar: un «conforme» sin firma o un rechazo
 * sin motivo se guardan así y el remito los imprime así. El teléfono ya exige
 * las dos cosas; si alguna falta, que se vea en el papel es mejor que
 * descartar lo que el cliente sí dijo.
 */
function camca_registrar_conformidad(int $paradaId, int $jornadaId, array $datos, string $ocurridoUtc, array $evento): void
{
    $c = $datos['conformidad'] ?? null;
    if (!is_array($c) || !in_array($c['resultado'] ?? null, ['conforme', 'rechazado'], true)) return;
    if (!isset($evento['uuid'])) return;

    // Un «conforme» sin firma o sin nombre no es una conformidad: es un
    // casillero tildado. El teléfono ya lo exige; el servidor también, porque
    // lo que manda el teléfono se puede fabricar (revisión de la Fase 2). Se
    // registra el aviso y el cierre queda sin conformidad, que es la verdad.
    if ($c['resultado'] === 'conforme' && (!is_string($c['firma_uuid'] ?? null) || trim((string) ($c['receptor_nombre'] ?? '')) === '')) {
        Log::aviso('conformidad_incompleta', ['parada' => $paradaId]);
        Db::q('UPDATE conformidad SET vigente = 0 WHERE parada_id = :p AND vigente = 1', [':p' => $paradaId]);
        return;
    }

    $texto = static function (mixed $v, int $max): ?string {
        if (!is_string($v)) return null;
        $v = trim(preg_replace('/\s+/u', ' ', $v) ?? '');
        return $v === '' ? null : mb_substr($v, 0, $max);
    };
    $firma = is_string($c['firma_uuid'] ?? null) && preg_match('/^[0-9a-f-]{36}$/', strtolower($c['firma_uuid']))
        ? strtolower($c['firma_uuid']) : null;

    // Un cierre nuevo reemplaza a la conformidad del anterior.
    Db::q('UPDATE conformidad SET vigente = 0 WHERE parada_id = :p AND vigente = 1', [':p' => $paradaId]);
    Db::q(
        'INSERT INTO conformidad
            (parada_id, jornada_id, evento_uuid, ronda, resultado, receptor_nombre, receptor_documento,
             observaciones, motivo_rechazo, firma_uuid, vigente, ocurrido_utc, recibido_utc, dispositivo_id)
         VALUES (:p, :j, :u, :r, :res, :n, :d, :o, :m, :f, 1, :oc, UTC_TIMESTAMP(), :disp)',
        [
            ':p'    => $paradaId,
            ':j'    => $jornadaId,
            ':u'    => $evento['uuid'],
            ':r'    => (int) ($evento['ronda'] ?? 0),
            ':res'  => $c['resultado'],
            ':n'    => $texto($c['receptor_nombre'] ?? null, 120),
            ':d'    => $texto($c['receptor_documento'] ?? null, 30),
            ':o'    => $texto($c['observaciones'] ?? null, 500),
            ':m'    => $c['resultado'] === 'rechazado' ? $texto($c['motivo_rechazo'] ?? null, 255) : null,
            ':f'    => $firma,
            ':oc'   => $ocurridoUtc,
            ':disp' => $evento['dispositivo_id'] ?? null,
        ]
    );
}

// La jornada con trabajo aceptado pasa a «en curso», y si no tenia dueño la
// toma este chofer (FJ.3): desde ahi no le aparece a otro que no sea de la
// cuadrilla. Solo las jornadas con algun evento ACEPTADO: antes se marcaban
// todas las del lote, incluso una ajena cuyo evento se habia rechazado.
if ($jornadasTocadas !== []) {
    foreach (array_keys($jornadasTocadas) as $jid) {
        if (Db::col('SELECT 1 FROM jornada WHERE id = :j', [':j' => $jid]) === null) continue;
        Jornada::tomar($jid, (int) $u['id']);
        Db::q(
            "UPDATE jornada SET estado = 'en_curso', abierta_utc = COALESCE(abierta_utc, UTC_TIMESTAMP())
              WHERE id = :j AND estado = 'planificada'",
            [':j' => $jid]
        );
    }
}

Http::ok([
    'aceptados'   => $aceptados,
    'duplicados'  => $duplicados,
    'rechazados'  => $rechazados,
    // El cliente solo saca de la cola lo que aparece en aceptados o duplicados.
    'confirmados' => array_merge($aceptados, $duplicados),
    'servidor_utc' => gmdate('c'),
]);
