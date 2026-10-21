<?php
declare(strict_types=1);
if (!defined('CAMCA_BOOT')) { http_response_code(404); exit; }

/**
 * Cargas de combustible. Fase 5, paso FJ.9.
 *
 * Llegan como evento `combustible_cargado` del lote, al cerrar el turno (como
 * lo preguntaba la app de Juli). Idempotentes por el uuid del teléfono. Una
 * carga de 0 L o de más de lo que entra en un tanque es un error de tipeo: se
 * rechaza con su motivo y queda a la vista en el teléfono.
 */
final class Combustible
{
    /** Más litros que esto en una sola carga es un dígito de más. */
    public static function tope(): int { return max(50, min(2000, (int) Config::get('combustible.tope_litros', 400))); }

    /** «85», «85,5» y «85.5» son litros; «8,555» o «abc», no. */
    public static function leerLitros(mixed $v): ?float
    {
        if (is_int($v) || is_float($v)) return (float) $v;
        if (!is_string($v)) return null;
        $t = trim($v);
        if (!preg_match('/^\d{1,4}([.,]\d{1,2})?$/', $t)) return null;
        return (float) str_replace(',', '.', $t);
    }

    public static function registrar(int $jornadaId, int $choferId, array $datos, string $ocurridoUtc): void
    {
        $uuid = self::uuid($datos['carga_uuid'] ?? null);
        if ($uuid === null) throw new ErrorConflicto('La carga llegó sin identificar.', 'COMBUSTIBLE_INVALIDO');
        if (Db::col('SELECT id FROM carga_combustible WHERE uuid = :u', [':u' => $uuid]) !== null) return;

        $litros = self::leerLitros($datos['litros'] ?? null);
        if ($litros === null || $litros <= 0) {
            throw new ErrorConflicto('Faltan los litros cargados.', 'COMBUSTIBLE_INVALIDO');
        }
        if ($litros > self::tope()) {
            throw new ErrorConflicto('Son ' . number_format($litros, 1, ',', '.') . ' L en una sola carga: más de ' . self::tope() . ' L no entra en el tanque.', 'COMBUSTIBLE_INVALIDO');
        }

        $j = Db::una('SELECT fecha, vehiculo_id FROM jornada WHERE id = :j', [':j' => $jornadaId]);
        if ($j === null) throw new ErrorConflicto('No existe esa jornada.', 'JORNADA_INEXISTENTE');
        $vehiculo = isset($datos['vehiculo_id']) ? (int) $datos['vehiculo_id'] : ($j['vehiculo_id'] === null ? null : (int) $j['vehiculo_id']);
        if ($vehiculo === null || Db::col('SELECT id FROM vehiculo WHERE id = :v', [':v' => $vehiculo]) === null) {
            throw new ErrorConflicto('La jornada no tiene camioneta asignada: avisá a coordinación.', 'SIN_VEHICULO');
        }
        $km = array_key_exists('km', $datos) && $datos['km'] !== null && $datos['km'] !== '' ? Odometro::leer($datos['km']) : null;
        if (array_key_exists('km', $datos) && $datos['km'] !== null && $datos['km'] !== '' && $km === null) {
            throw new ErrorConflicto('El odómetro de la carga son sólo números, sin decimales.', 'COMBUSTIBLE_INVALIDO');
        }
        $lugar = is_string($datos['lugar'] ?? null) ? trim(preg_replace('/\s+/u', ' ', $datos['lugar']) ?? '') : '';

        Db::q(
            'INSERT INTO carga_combustible (uuid, vehiculo_id, jornada_id, turno_uuid, fecha, litros, km, lugar, ticket_uuid, chofer_id, cargado_utc, creado_utc)
             VALUES (:u, :v, :j, :t, :f, :l, :k, :lu, :ti, :c, :ca, UTC_TIMESTAMP())',
            [':u' => $uuid, ':v' => $vehiculo, ':j' => $jornadaId, ':t' => self::uuid($datos['turno_uuid'] ?? null),
             ':f' => $j['fecha'], ':l' => round($litros, 2), ':k' => $km, ':lu' => $lugar !== '' ? mb_substr($lugar, 0, 120) : null,
             ':ti' => self::uuid($datos['ticket_uuid'] ?? null), ':c' => $choferId ?: null,
             ':ca' => is_numeric($datos['cargado_ms'] ?? null) && (int) $datos['cargado_ms'] > 0 ? gmdate('Y-m-d H:i:s', intdiv((int) $datos['cargado_ms'], 1000)) : $ocurridoUtc]
        );
    }

    /** Las cargas de esa camioneta ese día, para la hoja de ruta. */
    public static function delDia(?int $vehiculoId, string $fecha): array
    {
        if ($vehiculoId === null) return [];
        return array_map(static fn($c) => [
            'uuid' => $c['uuid'], 'litros' => (float) $c['litros'], 'km' => $c['km'] === null ? null : (int) $c['km'],
            'lugar' => $c['lugar'], 'cargado_utc' => $c['cargado_utc'],
        ], Db::todas("SELECT uuid, litros, km, lugar, cargado_utc FROM carga_combustible
                       WHERE vehiculo_id = :v AND fecha = :f AND estado = 'vigente' ORDER BY cargado_utc",
                     [':v' => $vehiculoId, ':f' => $fecha]));
    }

    private static function uuid(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', strtolower($v)) ? strtolower($v) : null;
    }
}
