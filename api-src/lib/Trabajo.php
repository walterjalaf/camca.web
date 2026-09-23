<?php
declare(strict_types=1);
if (!defined('CAMCA_BOOT')) { http_response_code(404); exit; }

/**
 * Máquina de estados del trabajo. Obj. 1, paso F1.3.
 *
 * UNA sola función mueve un trabajo: mover(). No hay ningún otro camino, y eso
 * es deliberado — un `UPDATE parada_ejecucion SET flujo = ...` suelto en un
 * handler es exactamente cómo un circuito auditable deja de serlo.
 *
 * Tres garantías, cada una con su motivo:
 *
 *  1. LA TRANSICIÓN TIENE QUE ESTAR EN LA TABLA. No se inventan caminos.
 *  2. EL UPDATE LLEVA EL ESTADO DE ORIGEN EN EL WHERE. Si dos personas mueven
 *     el mismo trabajo a la vez, una sola gana; la otra recibe un conflicto en
 *     vez de pisar el movimiento ajena sin que nadie se entere.
 *  3. TODO MOVIMIENTO DEJA FILA. El historial no se actualiza ni se borra: es
 *     lo que responde "por qué este trabajo está donde está", que es la
 *     pregunta que aparece cuando el cliente discute una factura.
 */
final class Trabajo
{
    /** Estados del circuito, en orden de avance. */
    public const ESTADOS = [
        'planificado', 'asignado', 'en_curso', 'ejecutado', 'verificado',
        'certificado', 'facturable', 'facturado', 'reprogramado', 'anulado',
    ];

    /**
     * Transiciones permitidas. Lo que no está acá, no existe.
     *
     * 'anulado' y 'facturado' son terminales: de un trabajo facturado no se
     * sale sin una nota de crédito, que es otro documento y otro paso (F3.4).
     */
    public const TRANSICIONES = [
        'planificado'  => ['asignado', 'en_curso', 'reprogramado', 'anulado'],
        'asignado'     => ['en_curso', 'planificado', 'reprogramado', 'anulado'],
        'en_curso'     => ['ejecutado', 'reprogramado', 'anulado'],
        // Se puede volver a en_curso: una parada que se dio por terminada y
        // despues se reabre en el telefono tiene que poder volver.
        'ejecutado'    => ['verificado', 'en_curso', 'reprogramado', 'anulado'],
        // Verificado -> ejecutado es el rechazo del supervisor: falta evidencia.
        'verificado'   => ['certificado', 'ejecutado', 'anulado'],
        'certificado'  => ['facturable', 'anulado'],
        'facturable'   => ['facturado', 'verificado', 'anulado'],
        'facturado'    => [],
        'reprogramado' => ['planificado', 'anulado'],
        'anulado'      => [],
    ];

    /**
     * Movimientos que EXIGEN motivo escrito.
     *
     * Son los que sacan trabajo del circuito o lo mandan para atrás. Sin esto,
     * seis meses después nadie puede decir por qué una parada de la ruta del
     * lunes no se facturó nunca.
     */
    private const EXIGEN_MOTIVO = ['reprogramado', 'anulado'];

    public static function estado(int $paradaId): string
    {
        $f = Db::col('SELECT flujo FROM parada_ejecucion WHERE id = :id', [':id' => $paradaId]);
        if ($f === null || $f === false) throw new ErrorNoEncontrado('No existe esa parada.');
        return (string) $f;
    }

    public static function permitidos(string $desde): array
    {
        return self::TRANSICIONES[$desde] ?? [];
    }

    /**
     * Mueve un trabajo. Devuelve el estado nuevo.
     *
     * @param array $opts  motivo, usuario_id, contexto, y 'retroceso' para
     *                     permitir explícitamente un movimiento hacia atrás.
     */
    public static function mover(int $paradaId, string $hacia, array $opts = []): array
    {
        if (!in_array($hacia, self::ESTADOS, true)) {
            throw new ErrorValidacion(['hacia' => "'$hacia' no es un estado del circuito."]);
        }

        $p = Db::una(
            'SELECT id, jornada_id, flujo, estado, motivo FROM parada_ejecucion WHERE id = :id',
            [':id' => $paradaId]
        );
        if ($p === null) throw new ErrorNoEncontrado('No existe esa parada.');

        $desde = (string) $p['flujo'];

        if ($desde === $hacia) {
            throw new ErrorConflicto(
                "El trabajo ya está en '$hacia'.",
                'TRANSICION_REDUNDANTE'
            );
        }
        if (!in_array($hacia, self::permitidos($desde), true)) {
            $posibles = self::permitidos($desde);
            throw new ErrorConflicto(
                "No se puede pasar de '$desde' a '$hacia'." .
                ($posibles === []
                    ? " '$desde' es un estado final."
                    : ' Desde ahí sólo se puede ir a: ' . implode(', ', $posibles) . '.'),
                'TRANSICION_INVALIDA'
            );
        }

        $motivo = trim((string) ($opts['motivo'] ?? ''));
        if (in_array($hacia, self::EXIGEN_MOTIVO, true) && $motivo === '') {
            throw new ErrorValidacion([
                'motivo' => "Para pasar a '$hacia' hace falta decir por qué. " .
                            'Sin eso, dentro de seis meses nadie puede explicar este trabajo.',
            ]);
        }

        self::verificarInvariantes($p, $hacia);

        $usuarioId = $opts['usuario_id'] ?? (Policy::$usuario['id'] ?? null);
        $contexto  = isset($opts['contexto']) ? Hash::canonical($opts['contexto']) : null;

        return Db::tx(static function () use ($paradaId, $p, $desde, $hacia, $motivo, $usuarioId, $contexto): array {
            // El estado de origen va en el WHERE: si otro lo movió mientras
            // tanto, este UPDATE no toca ninguna fila y se avisa, en vez de
            // pisar el movimiento ajeno sin que nadie se entere.
            $st = Db::q(
                'UPDATE parada_ejecucion SET flujo = :hacia, actualizado_utc = UTC_TIMESTAMP()
                  WHERE id = :id AND flujo = :desde',
                [':hacia' => $hacia, ':id' => $paradaId, ':desde' => $desde]
            );
            if ($st->rowCount() !== 1) {
                throw new ErrorConflicto(
                    'Alguien movió este trabajo mientras tanto. Volvé a mirarlo antes de insistir.',
                    'TRANSICION_CARRERA'
                );
            }

            $hash = Hash::auditar('trabajo', $paradaId, 'flujo:' . $hacia, [
                'desde'  => $desde,
                'hacia'  => $hacia,
                'motivo' => $motivo !== '' ? $motivo : null,
            ]);

            Db::q(
                'INSERT INTO trabajo_transicion
                    (parada_id, jornada_id, desde, hacia, motivo, usuario_id, contexto, auditoria_hash, creado_utc)
                 VALUES (:p, :j, :d, :h, :m, :u, :c, :ah, UTC_TIMESTAMP())',
                [
                    ':p'  => $paradaId,
                    ':j'  => (int) $p['jornada_id'],
                    ':d'  => $desde,
                    ':h'  => $hacia,
                    ':m'  => $motivo !== '' ? mb_substr($motivo, 0, 255) : null,
                    ':u'  => $usuarioId,
                    ':c'  => $contexto,
                    ':ah' => $hash,
                ]
            );

            return ['parada_id' => $paradaId, 'desde' => $desde, 'hacia' => $hacia, 'motivo' => $motivo ?: null];
        });
    }

    /**
     * Invariantes que no son parte del grafo pero sí de la realidad.
     *
     * El grafo dice qué movimientos existen; esto dice cuáles tienen sentido
     * con lo que pasó en el campo. Sin esto se puede marcar como ejecutado un
     * trabajo que el chofer nunca tocó.
     */
    private static function verificarInvariantes(array $p, string $hacia): void
    {
        if ($hacia === 'ejecutado' && $p['estado'] === 'planificada') {
            throw new ErrorConflicto(
                'Esta parada todavía no tiene resultado en el campo: no está ni hecha ni con motivo. ' .
                'Un trabajo no se puede dar por ejecutado antes de que el chofer lo cierre.',
                'SIN_RESULTADO_EN_CAMPO'
            );
        }

        if ($hacia === 'verificado') {
            $incompletas = (int) Db::col(
                'SELECT COUNT(*) FROM evidencia WHERE parada_id = :p AND completa = 0',
                [':p' => (int) $p['id']]
            );
            if ($incompletas > 0) {
                throw new ErrorConflicto(
                    "Quedan $incompletas evidencias sin terminar de subir. " .
                    'Verificar un trabajo cuya evidencia todavía vive adentro de un teléfono ' .
                    'es exactamente lo que después aparece como faltante.',
                    'EVIDENCIA_INCOMPLETA'
                );
            }
        }

        // R10 de la casa: mientras la firma sea 'ninguna' NO existe la
        // certificación, y no se le llama certificado a algo que no lo es.
        // El estado está en el grafo porque el circuito es ese; la puerta se
        // abre en F2.3, cuando haya firma Ed25519 de verdad.
        if ($hacia === 'certificado') {
            $alg = (string) Config::get('firma.alg', 'ninguna');
            if ($alg === 'ninguna') {
                throw new ErrorConflicto(
                    'Todavía no hay firma criptográfica configurada, así que no hay certificación. ' .
                    'Mientras firma_alg sea "ninguna", llamarle certificado a esto sería mentir.',
                    'SIN_FIRMA'
                );
            }
        }
    }

    /**
     * Historial completo de un trabajo, en orden.
     *
     * Devuelve además el estado reconstruido paso a paso, para poder comprobar
     * que la columna `flujo` y el historial no se separaron nunca.
     */
    public static function historial(int $paradaId): array
    {
        $filas = Db::todas(
            'SELECT id, desde, hacia, motivo, usuario_id, contexto, auditoria_hash, creado_utc
               FROM trabajo_transicion WHERE parada_id = :p ORDER BY id',
            [':p' => $paradaId]
        );

        $reconstruido = 'planificado';
        $coherente = true;
        foreach ($filas as $f) {
            if ($f['desde'] !== $reconstruido) $coherente = false;
            $reconstruido = (string) $f['hacia'];
        }

        $actual = self::estado($paradaId);

        return [
            'parada_id'     => $paradaId,
            'estado'        => $actual,
            'movimientos'   => $filas,
            // Si esto viene en false, alguien movió el flujo sin pasar por
            // mover(). Se dice, no se disimula.
            'coherente'     => $coherente && $reconstruido === $actual,
            'reconstruido'  => $reconstruido,
        ];
    }

    /** Cuántos trabajos hay en cada estado, para el panel de oficina. */
    public static function resumen(?int $jornadaId = null): array
    {
        $sql = 'SELECT flujo, COUNT(*) AS n FROM parada_ejecucion';
        $par = [];
        if ($jornadaId !== null) { $sql .= ' WHERE jornada_id = :j'; $par[':j'] = $jornadaId; }
        $sql .= ' GROUP BY flujo';

        $salida = array_fill_keys(self::ESTADOS, 0);
        foreach (Db::todas($sql, $par) as $f) $salida[$f['flujo']] = (int) $f['n'];
        return $salida;
    }
}
