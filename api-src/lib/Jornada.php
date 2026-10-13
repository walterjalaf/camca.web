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

    /**
     * La misma regla que puedeEscribir, como condición SQL para listar: las
     * jornadas que el chofer ve en su hoja de ruta (FJ.3). Antes GET /dia
     * devolvía todas las de la semana, de todos: con un segundo camión, cada
     * chofer veía también la ruta del otro.
     *
     * Devuelve [sql, parámetros]. Los parámetros tienen nombres propios
     * porque la conexión no emula los prepares y un nombre no se repite.
     */
    public static function condicionVisible(string $alias, int $usuarioId): array
    {
        $a = preg_replace('/[^a-z0-9_]/i', '', $alias);
        $sql = "($a.chofer_id = :vis_u1
                 OR EXISTS (SELECT 1 FROM asignacion vis_a
                              JOIN asignacion_persona vis_ap ON vis_ap.asignacion_id = vis_a.id
                              JOIN persona vis_pe ON vis_pe.id = vis_ap.persona_id
                             WHERE vis_a.jornada_id = $a.id AND vis_a.estado = 'planificada' AND vis_pe.usuario_id = :vis_u2)
                 OR ($a.chofer_id IS NULL AND NOT EXISTS (SELECT 1 FROM asignacion vis_b
                                                          WHERE vis_b.jornada_id = $a.id AND vis_b.estado = 'planificada')))";
        return [$sql, [':vis_u1' => $usuarioId, ':vis_u2' => $usuarioId]];
    }

    /**
     * La jornada sin dueño la toma el primero que la trabaja. Desde ahí deja
     * de aparecerle a otro chofer que no sea de la cuadrilla.
     */
    public static function tomar(int $jornadaId, int $usuarioId): void
    {
        Db::q('UPDATE jornada SET chofer_id = :u WHERE id = :j AND chofer_id IS NULL', [':u' => $usuarioId, ':j' => $jornadaId]);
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

        $incompletas = self::evidenciasFaltantes($jornadaId);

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
     * Las jornadas de una campaña (FJ.4): una por cada día con su asignación
     * viva. Antes la campaña creaba las asignaciones y ninguna jornada, así
     * que el chofer de Los Azules no tenía hoja de ruta ni dónde cargar nada.
     *
     * Idempotente: el día que ya tiene su jornada no se toca. Si la campaña
     * tiene un sitio, la jornada nace con una parada ahí; si no, nace vacía y
     * el chofer agrega los puntos donde trabaja (FJ.6).
     *
     * Va adentro de la transacción del que llama.
     *
     * @return int[] ids de las jornadas creadas en esta llamada
     */
    public static function deCampana(int $campanaId): array
    {
        $c = Db::una('SELECT id, sitio_id, estado FROM campana WHERE id = :c', [':c' => $campanaId]);
        if ($c === null || $c['estado'] !== 'planificada') return [];

        $creadas = [];
        $dias = Db::todas(
            "SELECT id, fecha, vehiculo_id FROM asignacion
              WHERE campana_id = :c AND estado = 'planificada' AND jornada_id IS NULL ORDER BY fecha",
            [':c' => $campanaId]
        );
        foreach ($dias as $a) {
            // Si el día ya tuvo jornada (una asignación anterior cancelada con
            // trabajo hecho), se reusa: la jornada de campaña es única por día.
            $j = Db::col('SELECT id FROM jornada WHERE fecha = :f AND campana_id = :c', [':f' => $a['fecha'], ':c' => $campanaId]);
            if ($j === null) {
                Db::q(
                    "INSERT INTO jornada (fecha, ruta_id, campana_id, vehiculo_id, estado, creado_utc)
                     VALUES (:f, NULL, :c, :v, 'planificada', UTC_TIMESTAMP())",
                    [':f' => $a['fecha'], ':c' => $campanaId, ':v' => $a['vehiculo_id']]
                );
                $j = Db::insertarId();
                $creadas[] = $j;
                if ($c['sitio_id'] !== null) {
                    // Lo planificado en el sitio: los baños reservados para la
                    // campaña, o uno si no se reservó ninguno.
                    $banios = (int) Db::col(
                        "SELECT COUNT(*) FROM campana_activo ca JOIN activo a ON a.id = ca.activo_id
                          WHERE ca.campana_id = :c AND a.tipo = 'bano'", [':c' => $campanaId]);
                    Db::q(
                        "INSERT INTO parada_ejecucion (jornada_id, sitio_id, orden, cantidad_plan, estado, cluster_id)
                         VALUES (:j, :s, 1, :n, 'planificada', (SELECT cluster_id FROM sitio WHERE id = :s2))",
                        [':j' => $j, ':s' => $c['sitio_id'], ':n' => max(1, $banios), ':s2' => $c['sitio_id']]
                    );
                }
            } else {
                Db::q('UPDATE jornada SET vehiculo_id = COALESCE(vehiculo_id, :v) WHERE id = :j', [':v' => $a['vehiculo_id'], ':j' => $j]);
            }
            // El vínculo con la asignación es el mismo que tiene una ruta: de
            // ahí sale quién de la cuadrilla puede ver y cargar (FJ.3).
            Db::q('UPDATE asignacion SET jornada_id = :j, jornada_viva = :j2 WHERE id = :a', [':j' => $j, ':j2' => $j, ':a' => $a['id']]);
        }
        return $creadas;
    }

    /**
     * Las fotos y firmas que faltan para dar el día por completo: las que
     * empezaron a subir y no terminaron, y las que el teléfono dijo al cerrar
     * el día que todavía tenía en su cola (revisión de la Fase 5). Sin éstas,
     * un día cerrado sin señal quedaba «confirmado» antes de que subiera la
     * primera foto: las fotos van por otro carril, después de los eventos.
     */
    public static function evidenciasFaltantes(int $jornadaId): int
    {
        $incompletas = (int) Db::col('SELECT COUNT(*) FROM evidencia WHERE jornada_id = :j AND completa = 0', [':j' => $jornadaId]);
        $esperadas = [];
        foreach (Db::todas("SELECT payload FROM evento_sync WHERE jornada_id = :j AND tipo = 'jornada_cerrada'", [':j' => $jornadaId]) as $e) {
            $d = json_decode((string) $e['payload'], true);
            foreach (is_array($d['adjuntos'] ?? null) ? $d['adjuntos'] : [] as $u) {
                if (is_string($u) && preg_match('/^[0-9a-f-]{36}$/', strtolower($u))) $esperadas[strtolower($u)] = true;
            }
        }
        if ($esperadas === []) return $incompletas;
        $marcas = implode(',', array_fill(0, count($esperadas), '?'));
        $llegaron = (int) Db::col("SELECT COUNT(*) FROM evidencia WHERE completa = 1 AND uuid IN ($marcas)", array_keys($esperadas));
        $empezadas = (int) Db::col("SELECT COUNT(*) FROM evidencia WHERE completa = 0 AND uuid IN ($marcas)", array_keys($esperadas));
        // Las empezadas ya están contadas en $incompletas.
        return $incompletas + count($esperadas) - $llegaron - $empezadas;
    }

    /**
     * Un día de campaña que se cancela pierde su jornada SÓLO si nadie la
     * trabajó: sin eventos del teléfono, sin fotos y con todas sus paradas
     * planificadas. Si hubo trabajo, la jornada queda —es trabajo hecho— y
     * sólo se suelta de la asignación cancelada.
     *
     * @return bool true si la jornada se retiró
     */
    public static function retirarSiVacia(int $jornadaId): bool
    {
        $j = Db::una('SELECT id, estado, campana_id, fecha FROM jornada WHERE id = :j FOR UPDATE', [':j' => $jornadaId]);
        if ($j === null || $j['campana_id'] === null) return false;
        // Sólo los días que todavía no empezaron (revisión de la Fase 5). El de
        // hoy o uno pasado pudo trabajarse sin señal y no haber llegado nada
        // todavía: borrarlo dejaba lo que el teléfono manda después rebotando
        // para siempre contra una jornada que no existe.
        if ((string) $j['fecha'] <= gmdate('Y-m-d', time() - 3 * 3600)) return false;
        $vivas = (int) Db::col("SELECT COUNT(*) FROM asignacion WHERE jornada_id = :j AND estado = 'planificada'", [':j' => $jornadaId]);
        $tocada = $j['estado'] !== 'planificada'
            || (int) Db::col('SELECT COUNT(*) FROM evento_sync WHERE jornada_id = :j', [':j' => $jornadaId]) > 0
            || (int) Db::col('SELECT COUNT(*) FROM evidencia WHERE jornada_id = :j', [':j' => $jornadaId]) > 0
            || (int) Db::col("SELECT COUNT(*) FROM parada_ejecucion WHERE jornada_id = :j AND estado <> 'planificada'", [':j' => $jornadaId]) > 0;
        // Con trabajo hecho, la asignación cancelada sigue diciendo de qué
        // jornada era: es la historia de ese día.
        if ($vivas > 0 || $tocada) return false;
        Db::q("UPDATE asignacion SET jornada_id = NULL, jornada_viva = NULL WHERE jornada_id = :j AND estado = 'cancelada'", [':j' => $jornadaId]);
        Db::q('DELETE FROM parada_ejecucion WHERE jornada_id = :j', [':j' => $jornadaId]);
        Db::q('DELETE FROM jornada WHERE id = :j', [':j' => $jornadaId]);
        return true;
    }

    /**
     * Una jornada cerrada con fotos pendientes pasa a confirmada cuando sube
     * la última. Sin esto, «cerrada_confirmada» no lo alcanzaba nunca nadie
     * que hubiera cerrado sin señal, que es el caso normal arriba del cerro.
     */
    public static function confirmarSiCompleta(int $jornadaId): void
    {
        if (self::evidenciasFaltantes($jornadaId) > 0) return;
        $n = Db::q(
            "UPDATE jornada SET estado = 'cerrada_confirmada' WHERE id = :j AND estado = 'cerrada'",
            [':j' => $jornadaId]
        )->rowCount();
        if ($n > 0) Hash::auditar('jornada', $jornadaId, 'confirmada', ['motivo' => 'evidencias completas']);
    }
}
