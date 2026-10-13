<?php
declare(strict_types=1);
if (!defined('CAMCA_BOOT')) { http_response_code(404); exit; }

/**
 * Odómetro declarado por el chofer. Fase 5, paso FJ.8.
 *
 * Llega como evento `odometro_declarado` del lote: al abrir el primer turno
 * del día (inicio) y al cerrar el último (fin). Es por camioneta y por día,
 * no por fecha a secas: en la app de Juli, dos camionetas en el mismo
 * teléfono el mismo día compartían el km.
 *
 * El teléfono ya frena lo que no cierra. Lo que igual llega (otro teléfono,
 * un reloj corrido) se guarda «observado» con el porqué: una lectura del
 * tablero es un dato del campo y no se descarta.
 */
final class Odometro
{
    /** Más que esto en un día es casi seguro un dígito de más (supuesto S24). */
    public static function topeDiario(): int { return max(100, (int) Config::get('odometro.tope_diario_km', 1000)); }

    /** Diferencia tolerada entre lo declarado y el GPS antes de ser un desvío (S24). */
    public static function tolerancia(): float { return min(0.9, max(0.0, (float) Config::get('odometro.tolerancia', 0.10))); }

    /** Si lo declarado y lo medido por el GPS difieren más que la tolerancia (el desvío y el panel, FJ.13). */
    public static function difiere(float $declarado, float $gps): bool
    {
        return $gps > 0 && abs($declarado - $gps) / max($declarado, $gps) > self::tolerancia();
    }

    /** «51.763», «51 763» y «51763» son lo mismo; «51,7» o «abc» no son un odómetro. */
    public static function leer(mixed $v): ?int
    {
        if (is_int($v)) return $v >= 0 && $v <= 9999999 ? $v : null;
        if (!is_string($v)) return null;
        $t = trim($v);
        // Separadores de miles (punto o espacio) sí; decimales no: el tablero
        // de un camión muestra km enteros.
        if (!preg_match('/^\d{1,3}([. ]\d{3})*$|^\d{1,7}$/', $t)) return null;
        $n = (int) preg_replace('/\D/', '', $t);
        return $n <= 9999999 ? $n : null;
    }

    public static function declarar(int $jornadaId, int $choferId, array $datos, string $ocurridoUtc): void
    {
        $uuid = self::uuid($datos['lectura_uuid'] ?? null);
        $momento = in_array($datos['momento'] ?? null, ['inicio', 'fin'], true) ? $datos['momento'] : null;
        $km = self::leer($datos['km'] ?? null);
        if ($uuid === null || $momento === null) throw new ErrorConflicto('La lectura del odómetro llegó sin identificar.', 'ODOMETRO_INVALIDO');
        if ($km === null) throw new ErrorConflicto('El odómetro son sólo números, sin decimales.', 'ODOMETRO_INVALIDO');
        if (Db::col('SELECT id FROM odometro_lectura WHERE uuid = :u', [':u' => $uuid]) !== null) return;

        $j = Db::una('SELECT id, fecha, vehiculo_id FROM jornada WHERE id = :j FOR UPDATE', [':j' => $jornadaId]);
        if ($j === null) throw new ErrorConflicto('No existe esa jornada.', 'JORNADA_INEXISTENTE');
        // La camioneta es la de la jornada, no la que diga el teléfono
        // (revisión de la Fase 5): otra le trababa la lectura a la de verdad.
        $vehiculo = $j['vehiculo_id'] === null ? null : (int) $j['vehiculo_id'];
        if (isset($datos['vehiculo_id']) && $vehiculo !== null && (int) $datos['vehiculo_id'] !== $vehiculo) {
            throw new ErrorConflicto('Esa lectura es de otra camioneta que la de la jornada.', 'VEHICULO_AJENO');
        }
        if ($vehiculo === null || Db::col('SELECT id FROM vehiculo WHERE id = :v', [':v' => $vehiculo]) === null) {
            throw new ErrorConflicto('La jornada no tiene camioneta asignada: avisá a coordinación.', 'SIN_VEHICULO');
        }
        $fecha = (string) $j['fecha'];

        $ya = Db::una('SELECT id, km, turno_uuid, leido_utc FROM odometro_lectura WHERE vehiculo_id = :v AND fecha = :f AND momento = :m',
                      [':v' => $vehiculo, ':f' => $fecha, ':m' => $momento]);
        $turnoUuid = self::uuid($datos['turno_uuid'] ?? null);
        $leido = is_numeric($datos['leido_ms'] ?? null) && (int) $datos['leido_ms'] > 0 ? gmdate('Y-m-d H:i:s', intdiv((int) $datos['leido_ms'], 1000)) : $ocurridoUtc;
        if ($ya !== null) {
            if ((int) $ya['km'] === $km) return;   // la misma lectura desde otro teléfono de la cuadrilla
            // Otro turno, desde otro teléfono de la cuadrilla que no sabía de
            // la primera (revisión de la Fase 5). La salida del día es la
            // primera: la de un turno posterior se acepta sin pisarla. La
            // llegada es la última: si dos turnos dijeron «último del día»,
            // gana la lectura más tardía. Rechazarla dejaba el evento en la
            // cola de ese teléfono para siempre.
            if ($turnoUuid !== null && $turnoUuid !== $ya['turno_uuid']) {
                Log::aviso('odometro_de_otro_turno', ['vehiculo' => $vehiculo, 'fecha' => $fecha, 'momento' => $momento, 'km' => $km, 'ya' => (int) $ya['km']]);
                if ($momento === 'inicio' || $leido <= (string) $ya['leido_utc']) return;
                $obs = self::observar($vehiculo, $fecha, 'fin', $km);
                Db::q('UPDATE odometro_lectura SET km = :k, turno_uuid = :t, jornada_id = :j, chofer_id = :c, estado = :e, observacion = :o, leido_utc = :l WHERE id = :id',
                      [':k' => $km, ':t' => $turnoUuid, ':j' => $jornadaId, ':c' => $choferId ?: null, ':e' => $obs === null ? 'vigente' : 'observada',
                       ':o' => $obs, ':l' => $leido, ':id' => (int) $ya['id']]);
                if ($obs === null) {
                    $ini = (int) Db::col("SELECT km FROM odometro_lectura WHERE vehiculo_id = :v AND fecha = :f AND momento = 'inicio'", [':v' => $vehiculo, ':f' => $fecha]);
                    Db::q("UPDATE jornada SET km_odo = :k, km_fuente = 'declarado' WHERE id = :j AND km_fuente <> 'odometro'", [':k' => $km - $ini, ':j' => $jornadaId]);
                }
                return;
            }
            $patente = (string) Db::col('SELECT patente FROM vehiculo WHERE id = :v', [':v' => $vehiculo]);
            throw new ErrorConflicto(
                'El odómetro de ' . ($momento === 'inicio' ? 'salida' : 'llegada') . ' de ' . $patente . ' de ese día ya está cargado: ' .
                number_format((int) $ya['km'], 0, ',', '.') . ' km.', 'ODOMETRO_REPETIDO');
        }

        // Una llegada sin salida se rechaza para reintentar: la salida puede
        // venir en camino desde otro teléfono de la cuadrilla. El teléfono no
        // deja abrir un turno sin la salida, así que no queda trabada.
        if ($momento === 'fin' && Db::col("SELECT id FROM odometro_lectura WHERE vehiculo_id = :v AND fecha = :f AND momento = 'inicio'",
                                          [':v' => $vehiculo, ':f' => $fecha]) === null) {
            throw new ErrorConflicto('Todavía no llegó el odómetro de salida de ese día.', 'ODOMETRO_SIN_SALIDA');
        }

        $obs = self::observar($vehiculo, $fecha, $momento, $km);
        Db::q(
            'INSERT INTO odometro_lectura (uuid, vehiculo_id, fecha, momento, km, jornada_id, turno_uuid, foto_uuid, chofer_id, estado, observacion, leido_utc, creado_utc)
             VALUES (:u, :v, :f, :m, :k, :j, :t, :fo, :c, :e, :o, :l, UTC_TIMESTAMP())',
            [':u' => $uuid, ':v' => $vehiculo, ':f' => $fecha, ':m' => $momento, ':k' => $km, ':j' => $jornadaId,
             ':t' => self::uuid($datos['turno_uuid'] ?? null), ':fo' => self::uuid($datos['foto_uuid'] ?? null),
             ':c' => $choferId ?: null, ':e' => $obs === null ? 'vigente' : 'observada', ':o' => $obs,
             ':l' => is_numeric($datos['leido_ms'] ?? null) && (int) $datos['leido_ms'] > 0 ? gmdate('Y-m-d H:i:s', intdiv((int) $datos['leido_ms'], 1000)) : $ocurridoUtc]
        );

        // Con el fin del día, el recorrido de la jornada: el km declarado.
        // No pisa el odómetro de Wialon, que es una medición.
        if ($momento === 'fin' && $obs === null) {
            // El de salida aunque esté observado: lo observado es contra el día
            // anterior; el recorrido de HOY es fin menos salida igual.
            $ini = (int) Db::col("SELECT km FROM odometro_lectura WHERE vehiculo_id = :v AND fecha = :f AND momento = 'inicio'",
                                 [':v' => $vehiculo, ':f' => $fecha]);
            Db::q("UPDATE jornada SET km_odo = :k, km_fuente = 'declarado' WHERE id = :j AND km_fuente <> 'odometro'",
                  [':k' => $km - $ini, ':j' => $jornadaId]);
        }
    }

    /** El porqué de una lectura que no cierra, o null si está bien. */
    private static function observar(int $vehiculo, string $fecha, string $momento, int $km): ?string
    {
        $fmt = static fn(int $n) => number_format($n, 0, ',', '.');
        if ($momento === 'inicio') {
            $ultimo = Db::una("SELECT km, fecha FROM odometro_lectura WHERE vehiculo_id = :v AND fecha < :f AND momento = 'fin' AND estado = 'vigente'
                                ORDER BY fecha DESC LIMIT 1", [':v' => $vehiculo, ':f' => $fecha]);
            if ($ultimo !== null && $km < (int) $ultimo['km']) {
                return 'Menor que el último fin de la camioneta (' . $fmt((int) $ultimo['km']) . ' km del ' . self::dia((string) $ultimo['fecha']) . ').';
            }
            return null;
        }
        $ini = Db::col("SELECT km FROM odometro_lectura WHERE vehiculo_id = :v AND fecha = :f AND momento = 'inicio'", [':v' => $vehiculo, ':f' => $fecha]);
        if ($ini === null) return 'No hay odómetro de salida de ese día.';
        if ($km < (int) $ini) return 'Menor que el de salida (' . $fmt((int) $ini) . ' km).';
        if ($km - (int) $ini > self::topeDiario()) return 'Más de ' . $fmt(self::topeDiario()) . ' km en un día (' . $fmt($km - (int) $ini) . ').';
        return null;
    }

    /**
     * Lo que el teléfono necesita para validar antes de mandar: lo cargado
     * ese día para esa camioneta y el último fin anterior.
     */
    public static function paraJornada(?int $vehiculoId, string $fecha): ?array
    {
        if ($vehiculoId === null) return null;
        $lect = Db::todas('SELECT momento, km, estado FROM odometro_lectura WHERE vehiculo_id = :v AND fecha = :f', [':v' => $vehiculoId, ':f' => $fecha]);
        $por = array_column($lect, null, 'momento');
        $ultimo = Db::una("SELECT km, fecha FROM odometro_lectura WHERE vehiculo_id = :v AND fecha < :f AND momento = 'fin' AND estado = 'vigente'
                            ORDER BY fecha DESC LIMIT 1", [':v' => $vehiculoId, ':f' => $fecha]);
        $l = static fn(?array $x) => $x === null ? null : ['km' => (int) $x['km'], 'estado' => $x['estado']];
        return [
            'vehiculo_id' => $vehiculoId,
            'patente' => Db::col('SELECT patente FROM vehiculo WHERE id = :v', [':v' => $vehiculoId]),
            'inicio' => $l($por['inicio'] ?? null),
            'fin' => $l($por['fin'] ?? null),
            'ultimo_fin' => $ultimo === null ? null : ['km' => (int) $ultimo['km'], 'fecha' => $ultimo['fecha']],
            'tope_diario' => self::topeDiario(),
        ];
    }

    private static function dia(string $f): string { return substr($f, 8, 2) . '/' . substr($f, 5, 2); }

    private static function uuid(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', strtolower($v)) ? strtolower($v) : null;
    }
}
