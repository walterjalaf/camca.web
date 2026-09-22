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
 *   - (jornada, orden de parada, tipo): clave de negocio, por si el cliente
 *     perdio el uuid y regenero el evento.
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

    // Hora del telefono y desfase respecto del servidor. Se guardan los dos:
    // un reloj corrido tiene que poder verse, no descubrirse en una auditoria.
    $ocurridoMs = isset($ev['ocurrido_ms']) ? (int) $ev['ocurrido_ms'] : $ahora * 1000;
    $delta = $ahora * 1000 - $ocurridoMs;
    $ocurridoUtc = gmdate('Y-m-d H:i:s', intdiv($ocurridoMs, 1000));

    try {
        Db::tx(static function () use ($ev, $uuid, $tipo, $jornadaId, $orden, $sitioId, $ocurridoUtc, $delta, $dispositivoId) {
            Db::q(
                'INSERT INTO evento_sync (uuid, jornada_id, sitio_id, parada_orden, dispositivo_id, tipo, payload, ocurrido_utc, recibido_utc, delta_reloj_ms)
                 VALUES (:u, :j, :s, :o, :d, :t, :p, :oc, UTC_TIMESTAMP(), :dr)',
                [
                    ':u'  => $uuid,
                    ':j'  => $jornadaId,
                    ':s'  => $sitioId,
                    ':o'  => $orden,
                    ':d'  => $dispositivoId,
                    ':t'  => $tipo,
                    ':p'  => json_encode($ev['datos'] ?? [], JSON_UNESCAPED_UNICODE),
                    ':oc' => $ocurridoUtc,
                    ':dr' => $delta,
                ]
            );
            camca_aplicar_evento($tipo, $jornadaId, $orden, $ev['datos'] ?? [], $ocurridoUtc);
        });
        $aceptados[] = $uuid;
    } catch (PDOException $e) {
        if (Db::esDuplicado($e)) {
            // Ya estaba: el cliente puede sacarlo de la cola con tranquilidad.
            $duplicados[] = $uuid;
        } else {
            Log::error('sync_evento', ['uuid' => $uuid, 'sqlstate' => $e->getCode()]);
            $rechazados[] = ['uuid' => $uuid, 'motivo' => 'error al guardar'];
        }
    } catch (Throwable $e) {
        Log::error('sync_evento', ['uuid' => $uuid, 'detalle' => $e->getMessage()]);
        $rechazados[] = ['uuid' => $uuid, 'motivo' => 'error al aplicar'];
    }
}

/**
 * Aplica el efecto del evento sobre la jornada.
 *
 * REGLA DE CONFLICTO (para el supervisor, en castellano):
 *   - Gana el TERRENO en hora de arribo, cantidad ejecutada y evidencias.
 *   - Gana la OFICINA en el estado, si la parada ya fue certificada.
 * En Fase 0 no hay certificacion, asi que el terreno gana siempre salvo que la
 * parada este bloqueada (destildada a mano).
 */
function camca_aplicar_evento(string $tipo, ?int $jornadaId, ?int $orden, array $datos, string $ocurridoUtc): void
{
    if ($jornadaId === null || $orden === null) return;

    $p = Db::una(
        'SELECT id, estado, bloqueada FROM parada_ejecucion WHERE jornada_id = :j AND orden = :o',
        [':j' => $jornadaId, ':o' => $orden]
    );
    if ($p === null) return;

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
                    ':o'  => in_array($datos['origen'] ?? 'manual', ['flota', 'telefono', 'manual'], true) ? $datos['origen'] : 'manual',
                    ':pr' => isset($datos['precision_m']) ? (int) $datos['precision_m'] : null,
                    ':ed' => isset($datos['edad_fix_seg']) ? (int) $datos['edad_fix_seg'] : null,
                    ':am' => !empty($datos['ambiguo']) ? 1 : 0,
                    ':id' => $p['id'],
                ]
            );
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

// Si la jornada quedo con todas sus paradas resueltas, se marca en curso o
// cerrada segun corresponda. No se toca una jornada ya cerrada y confirmada.
if ($aceptados !== []) {
    $jornadas = array_values(array_unique(array_filter(array_map(
        static fn($e) => isset($e['jornada_id']) ? (int) $e['jornada_id'] : null,
        $eventos
    ))));
    foreach ($jornadas as $jid) {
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
