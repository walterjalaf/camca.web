<?php
declare(strict_types=1);
if (!defined('CAMCA_BOOT')) { http_response_code(404); exit; }

/**
 * Turnos mañana, tarde y noche dentro de una jornada. Fase 5, paso FJ.5.
 *
 * El teléfono abre y cierra el turno sin señal: los eventos `turno_iniciado`
 * y `turno_cerrado` llegan por el lote, como todo lo demás, con el uuid que
 * el teléfono le puso al turno. Los dos son idempotentes por ese uuid. Lo que
 * no se puede aplicar (un segundo «mañana» el mismo día, un cierre de un
 * turno que todavía no llegó) se rechaza con su motivo y queda en la cola del
 * teléfono: nunca se descarta en silencio.
 */
final class Turno
{
    public const NOMBRES = ['manana' => 'mañana', 'tarde' => 'tarde', 'noche' => 'noche'];

    /** Los turnos son de las jornadas de campaña (supuesto S20), salvo que la configuración diga otra cosa. */
    public static function aplica(int $jornadaId): bool
    {
        $campana = Db::col('SELECT campana_id FROM jornada WHERE id = :j', [':j' => $jornadaId]);
        return $campana !== null || (bool) Config::get('campo.turnos_en_rutas', false);
    }

    /** El turno que corresponde a una hora local (para sugerirlo en el teléfono y en las pruebas). */
    public static function dePorHora(int $hora): string
    {
        return $hora < 12 ? 'manana' : ($hora < 19 ? 'tarde' : 'noche');
    }

    public static function iniciar(int $jornadaId, int $choferId, array $datos, string $ocurridoUtc, ?int $dispositivoId): void
    {
        $uuid = self::uuid($datos['turno_uuid'] ?? null);
        $cual = is_string($datos['turno'] ?? null) && isset(self::NOMBRES[$datos['turno']]) ? $datos['turno'] : null;
        if ($uuid === null || $cual === null) {
            throw new ErrorConflicto('El turno llegó sin identificar (falta el uuid o cuál es).', 'TURNO_INVALIDO');
        }

        $j = Db::una('SELECT id, estado, vehiculo_id FROM jornada WHERE id = :j FOR UPDATE', [':j' => $jornadaId]);
        if ($j === null) throw new ErrorConflicto('No existe esa jornada.', 'JORNADA_INEXISTENTE');
        if (!self::aplica($jornadaId)) {
            throw new ErrorConflicto('Los turnos son de las jornadas de campaña.', 'TURNO_NO_APLICA');
        }

        // El mismo turno reenviado: ya está.
        if (Db::col('SELECT id FROM turno WHERE uuid = :u', [':u' => $uuid]) !== null) return;

        $otro = Db::una(
            'SELECT t.inicio_utc, u.nombre FROM turno t JOIN usuario u ON u.id = t.chofer_id WHERE t.jornada_id = :j AND t.turno = :t',
            [':j' => $jornadaId, ':t' => $cual]
        );
        if ($otro !== null) {
            throw new ErrorConflicto(
                'El turno de la ' . self::NOMBRES[$cual] . ' de este día ya lo abrió ' . $otro['nombre'] .
                ' a las ' . self::hora((string) $otro['inicio_utc']) . '.',
                'TURNO_REPETIDO'
            );
        }
        if (in_array($j['estado'], ['cerrada', 'cerrada_confirmada'], true)) {
            throw new ErrorConflicto('La jornada ya está cerrada: no se le pueden abrir turnos.', 'JORNADA_CERRADA');
        }

        $vehiculo = isset($datos['vehiculo_id']) && Db::col('SELECT id FROM vehiculo WHERE id = :v', [':v' => (int) $datos['vehiculo_id']]) !== null
            ? (int) $datos['vehiculo_id'] : ($j['vehiculo_id'] === null ? null : (int) $j['vehiculo_id']);

        Db::q(
            'INSERT INTO turno (uuid, jornada_id, turno, chofer_id, vehiculo_id, estado, inicio_utc, dispositivo_id, creado_utc)
             VALUES (:u, :j, :t, :c, :v, :e, :i, :d, UTC_TIMESTAMP())',
            [':u' => $uuid, ':j' => $jornadaId, ':t' => $cual, ':c' => $choferId, ':v' => $vehiculo, ':e' => 'abierto',
             ':i' => self::cuando($datos['inicio_ms'] ?? null, $ocurridoUtc), ':d' => $dispositivoId]
        );
    }

    public static function cerrar(int $jornadaId, array $datos, string $ocurridoUtc): void
    {
        $uuid = self::uuid($datos['turno_uuid'] ?? null);
        if ($uuid === null) throw new ErrorConflicto('El cierre llegó sin decir de qué turno es.', 'TURNO_INVALIDO');

        $t = Db::una('SELECT id, jornada_id, estado, inicio_utc FROM turno WHERE uuid = :u FOR UPDATE', [':u' => $uuid]);
        // Todavía no llegó la apertura (la rechazó el servidor, o viene en un
        // lote posterior): se rechaza y el teléfono lo reintenta.
        if ($t === null) throw new ErrorConflicto('Ese turno todavía no llegó al servidor.', 'TURNO_DESCONOCIDO');
        if ((int) $t['jornada_id'] !== $jornadaId) throw new ErrorConflicto('Ese turno es de otra jornada.', 'TURNO_AJENO');
        if ($t['estado'] === 'cerrado') return;

        // El reloj del teléfono puede haberse movido entre una cosa y otra:
        // el cierre nunca queda antes de la apertura.
        $fin = max((string) $t['inicio_utc'], self::cuando($datos['fin_ms'] ?? null, $ocurridoUtc));
        Db::q(
            "UPDATE turno SET estado = 'cerrado', fin_utc = :f, ultimo_del_dia = :ul, actualizado_utc = UTC_TIMESTAMP() WHERE id = :id",
            [':f' => $fin, ':ul' => !empty($datos['ultimo_del_dia']) ? 1 : 0, ':id' => $t['id']]
        );
    }

    /** Los turnos de esas jornadas, para la hoja de ruta del teléfono. */
    public static function deJornadas(array $ids): array
    {
        if ($ids === []) return [];
        $marcas = implode(',', array_fill(0, count($ids), '?'));
        $porJornada = [];
        foreach (Db::todas(
            "SELECT t.uuid, t.jornada_id, t.turno, t.estado, t.origen, t.inicio_utc, t.fin_utc, t.ultimo_del_dia, t.chofer_id, u.nombre AS chofer, v.patente
               FROM turno t JOIN usuario u ON u.id = t.chofer_id LEFT JOIN vehiculo v ON v.id = t.vehiculo_id
              WHERE t.jornada_id IN ($marcas) ORDER BY t.inicio_utc",
            array_values($ids)
        ) as $t) {
            $porJornada[(int) $t['jornada_id']][] = [
                'uuid' => $t['uuid'], 'turno' => $t['turno'], 'estado' => $t['estado'],
                'inicio_utc' => $t['inicio_utc'], 'fin_utc' => $t['fin_utc'], 'origen' => $t['origen'],
                'ultimo_del_dia' => (int) $t['ultimo_del_dia'] === 1, 'chofer' => $t['chofer'], 'chofer_id' => (int) $t['chofer_id'], 'patente' => $t['patente'],
            ];
        }
        return $porJornada;
    }

    private static function uuid(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', strtolower($v)) ? strtolower($v) : null;
    }

    private static function cuando(mixed $ms, string $siNo): string
    {
        return is_numeric($ms) && (int) $ms > 0 ? gmdate('Y-m-d H:i:s', intdiv((int) $ms, 1000)) : $siNo;
    }

    /** 10:25 en hora argentina, para los mensajes. */
    public static function hora(string $utc): string
    {
        return gmdate('H:i', strtotime($utc . ' UTC') - 3 * 3600);
    }
}
