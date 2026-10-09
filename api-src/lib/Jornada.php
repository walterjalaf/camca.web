<?php
declare(strict_types=1);
if (!defined('CAMCA_BOOT')) { http_response_code(404); exit; }

/**
 * Quién puede escribir en una jornada, y cómo se cierra. Fase 5, pasos FJ.2 y FJ.3.
 *
 * Hasta ahora el cierre del día vivía sólo en POST /jornada/cerrar, que la app
 * nunca llamaba: el botón «Cerrar la jornada» encolaba un evento
 * `jornada_cerrada` que el servidor guardaba y no aplicaba. En uso real las
 * jornadas quedaban «en curso» para siempre. Ahora las dos puertas —el
 * evento del teléfono y el pedido HTTP— pasan por acá.
 */
final class Jornada
{
    /**
     * PERTENENCIA. Un chofer escribe en una jornada si:
     *   - es la suya (`chofer_id`);
     *   - no tiene dueño todavía (el cron la crea sin chofer y la toma quien
     *     la trabaja), salvo que esté asignada a una cuadrilla de la que él no
     *     es parte;
     *   - o es de la cuadrilla asignada ese día (FJ.3): en Los Azules el turno
     *     de la tarde puede ser de otro chofer de la misma cuadrilla.
     *
     * Devuelve false si la jornada no existe: para el que pregunta, una
     * jornada ajena y una inexistente son lo mismo (404, nunca 403).
     */
    public static function puedeEscribir(int $jornadaId, int $usuarioId): bool
    {
        $j = Db::una('SELECT chofer_id FROM jornada WHERE id = :j', [':j' => $jornadaId]);
        if ($j === null) return false;
        if ($j['chofer_id'] !== null && (int) $j['chofer_id'] === $usuarioId) return true;
        if (self::esDeLaCuadrilla($jornadaId, $usuarioId)) return true;
        if ($j['chofer_id'] !== null) return false;
        // Sin dueño: se acepta, salvo que la jornada ya tenga una cuadrilla
        // asignada y este chofer no sea parte de ella.
        return !self::tieneAsignacion($jornadaId);
    }

    /** ¿El usuario es parte de la cuadrilla asignada a esa jornada? */
    public static function esDeLaCuadrilla(int $jornadaId, int $usuarioId): bool
    {
        return (int) Db::col(
            "SELECT COUNT(*) FROM asignacion a
               JOIN asignacion_persona ap ON ap.asignacion_id = a.id
               JOIN persona pe ON pe.id = ap.persona_id
              WHERE a.jornada_id = :j AND a.estado = 'planificada' AND pe.usuario_id = :u",
            [':j' => $jornadaId, ':u' => $usuarioId]
        ) > 0;
    }

    public static function tieneAsignacion(int $jornadaId): bool
    {
        return (int) Db::col(
            "SELECT COUNT(*) FROM asignacion WHERE jornada_id = :j AND estado = 'planificada'",
            [':j' => $jornadaId]
        ) > 0;
    }

    /**
     * Cierra el día. Idempotente: sólo pasa de «planificada» o «en curso» a
     * cerrada; una jornada ya cerrada (o confirmada por la oficina) no cambia
     * y no deja otro eslabón de auditoría.
     *
     * Queda «cerrada» si todavía faltan fotos o firmas por subir, y
     * «cerrada_confirmada» si no falta nada. Lo que falta sube después y la
     * confirma sola (ver confirmarSiCompleta).
     *
     * @param string $origen 'telefono' (evento del lote) o 'http'
     * @return array{estado: string, evidencias_pendientes: int, cambio: bool}
     * @throws ErrorConflicto si quedan paradas sin resolver
     */
    public static function cerrar(int $jornadaId, int $choferId, string $origen, ?string $ocurridoUtc = null): array
    {
        $j = Db::una('SELECT id, estado FROM jornada WHERE id = :j FOR UPDATE', [':j' => $jornadaId]);
        if ($j === null) throw new ErrorNoEncontrado('No existe esa jornada.');

        $incompletas = (int) Db::col(
            'SELECT COUNT(*) FROM evidencia WHERE jornada_id = :j AND completa = 0',
            [':j' => $jornadaId]
        );

        if (!in_array($j['estado'], ['planificada', 'en_curso'], true)) {
            return ['estado' => (string) $j['estado'], 'evidencias_pendientes' => $incompletas, 'cambio' => false];
        }

        // Cada parada tiene que estar hecha o tener un motivo: es el dato que
        // después reclama el cliente. Si el cierre llega antes que el evento
        // de alguna parada (uno que el servidor rechazó y el teléfono va a
        // reintentar), se rechaza con el motivo y el teléfono lo reintenta.
        $sinResolver = (int) Db::col(
            "SELECT COUNT(*) FROM parada_ejecucion WHERE jornada_id = :j AND estado = 'planificada'",
            [':j' => $jornadaId]
        );
        if ($sinResolver > 0) {
            throw new ErrorConflicto(
                $sinResolver === 1
                    ? 'Queda 1 parada sin resolver. Cada una tiene que estar hecha o tener un motivo.'
                    : "Quedan $sinResolver paradas sin resolver. Cada una tiene que estar hecha o tener un motivo.",
                'PARADAS_SIN_RESOLVER'
            );
        }

        $estado = $incompletas === 0 ? 'cerrada_confirmada' : 'cerrada';
        Db::q(
            'UPDATE jornada SET estado = :e, cerrada_utc = COALESCE(cerrada_utc, :c),
                                abierta_utc = COALESCE(abierta_utc, :c2),
                                chofer_id = COALESCE(chofer_id, :ch)
              WHERE id = :id',
            [':e' => $estado, ':c' => $ocurridoUtc ?? gmdate('Y-m-d H:i:s'), ':c2' => $ocurridoUtc ?? gmdate('Y-m-d H:i:s'),
             ':ch' => $choferId, ':id' => $jornadaId]
        );
        Hash::auditar('jornada', $jornadaId, 'cerrada', [
            'chofer' => $choferId,
            'origen' => $origen,
            'evidencias_pendientes' => $incompletas,
        ]);
        return ['estado' => $estado, 'evidencias_pendientes' => $incompletas, 'cambio' => true];
    }

    /**
     * Una jornada cerrada con fotos pendientes pasa a confirmada cuando sube
     * la última. Sin esto, «cerrada_confirmada» no lo alcanzaba nunca nadie
     * que hubiera cerrado sin señal, que es el caso normal arriba del cerro.
     */
    public static function confirmarSiCompleta(int $jornadaId): void
    {
        $faltan = (int) Db::col('SELECT COUNT(*) FROM evidencia WHERE jornada_id = :j AND completa = 0', [':j' => $jornadaId]);
        if ($faltan > 0) return;
        $n = Db::q(
            "UPDATE jornada SET estado = 'cerrada_confirmada' WHERE id = :j AND estado = 'cerrada'",
            [':j' => $jornadaId]
        )->rowCount();
        if ($n > 0) Hash::auditar('jornada', $jornadaId, 'confirmada', ['motivo' => 'evidencias completas']);
    }
}
