<?php
declare(strict_types=1);
if (!defined('CAMCA_BOOT')) { http_response_code(404); exit; }

/**
 * Servicio por unidad: cada baño por su número con sus fotos, y cada
 * desagote con sus litros. Y los puntos que el chofer agrega en el momento.
 * Fase 5, paso FJ.6.
 *
 * Llega por el lote del teléfono como eventos `servicio_registrado` y
 * `parada_agregada`. Los dos son idempotentes. Lo que no se puede aplicar
 * todavía (un servicio de una parada que no llegó) se rechaza con su motivo y
 * el teléfono lo reintenta; lo que está mal (un desagote sin litros) se
 * rechaza con su motivo y queda a la vista.
 *
 * El servidor NUNCA rechaza un baño por fotos faltantes (R1: lo hecho no se
 * pierde): las dos fotos las exige el teléfono, y acá se anota cuántas se
 * esperaban para poder decir «evidencia incompleta» si no llegan.
 */
final class Servicio
{
    public const CATEGORIAS = ['exterior', 'interior', 'ticket', 'odometro', 'otra'];

    /** ¿En esta jornada el chofer puede agregar puntos? (supuesto S30) */
    public static function admiteAgregar(int $jornadaId): bool
    {
        if (!(bool) Config::get('campo.agregar_paradas', true)) return false;
        return Db::col('SELECT campana_id FROM jornada WHERE id = :j', [':j' => $jornadaId]) !== null;
    }

    /** Fotos que el teléfono exige por baño (supuesto S22). */
    public static function fotosPorBanio(): int
    {
        return max(0, min(4, (int) Config::get('unidades.fotos_por_banio', 2)));
    }

    /** «13», «013», «B-013» y «b13» son el mismo baño: se comparan los dígitos. */
    public static function normalizar(?string $numero): string
    {
        $d = preg_replace('/\D+/', '', (string) $numero) ?? '';
        $d = ltrim($d, '0');
        return $d === '' && preg_match('/0/', (string) $numero) ? '0' : $d;
    }

    /**
     * El equipo que corresponde al número que escribió el chofer, o null.
     *
     * Se busca primero entre los baños reservados para la campaña, después
     * entre los que están en ese sitio y al final en todo el inventario. En
     * cada nivel tiene que haber UNO solo: dos baños con el mismo número no
     * se adivinan, se dejan para que la oficina los concilie.
     */
    public static function resolverActivo(string $numero, int $sitioId, ?int $campanaId): ?int
    {
        $n = self::normalizar($numero);
        if ($n === '') return null;
        $banios = Db::todas("SELECT a.id, a.identificador,
                                    (SELECT COUNT(*) FROM campana_activo ca WHERE ca.activo_id = a.id AND ca.campana_id = :c) AS en_campana,
                                    (SELECT COUNT(*) FROM activo_ubicacion au WHERE au.activo_id = a.id AND au.abierta IS NOT NULL AND au.sitio_id = :s) AS en_sitio
                               FROM activo a
                              WHERE a.tipo = 'bano' AND a.estado <> 'baja'",
                            [':c' => $campanaId ?? 0, ':s' => $sitioId]);
        $iguales = array_values(array_filter($banios, static fn($b) => self::normalizar((string) $b['identificador']) === $n));
        foreach ([
            array_filter($iguales, static fn($b) => (int) $b['en_campana'] > 0),
            array_filter($iguales, static fn($b) => (int) $b['en_sitio'] > 0),
            $iguales,
        ] as $nivel) {
            if (count($nivel) === 1) return (int) array_values($nivel)[0]['id'];
            if (count($nivel) > 1) return null;
        }
        return null;
    }

    /** Un punto agregado en el campo: una parada nueva, no planificada. */
    public static function agregarParada(int $jornadaId, int $orden, array $datos): int
    {
        if (!self::admiteAgregar($jornadaId)) {
            throw new ErrorConflicto('En esta jornada no se agregan puntos: es una ruta planificada.', 'PARADA_NO_APLICA');
        }
        $j = Db::una('SELECT estado FROM jornada WHERE id = :j FOR UPDATE', [':j' => $jornadaId]);
        if ($j === null) throw new ErrorConflicto('No existe esa jornada.', 'JORNADA_INEXISTENTE');
        if ($orden < 1 || $orden > 999) throw new ErrorConflicto('La parada llegó sin un número válido.', 'PARADA_INVALIDA');
        // El punto se identifica por su uuid (revisión de la Fase 5): el
        // número lo eligió un teléfono que no sabía lo que agregaron los otros.
        $uuidPunto = self::uuid($datos['parada_uuid'] ?? null);
        if ($uuidPunto !== null) {
            $ya = Db::col('SELECT orden FROM parada_ejecucion WHERE agregada_uuid = :u', [':u' => $uuidPunto]);
            if ($ya !== null) return (int) $ya;   // reenvío
        }
        $sitio = isset($datos['sitio_id']) ? (int) $datos['sitio_id'] : 0;
        $s = Db::una('SELECT id, nombre, cluster_id FROM sitio WHERE id = :s AND activo = 1', [':s' => $sitio]);
        if ($s === null) throw new ErrorConflicto('Ese punto no existe o está dado de baja.', 'SITIO_INVALIDO');

        $ya = Db::una('SELECT pe.sitio_id, s.nombre FROM parada_ejecucion pe JOIN sitio s ON s.id = pe.sitio_id WHERE pe.jornada_id = :j AND pe.orden = :o',
                      [':j' => $jornadaId, ':o' => $orden]);
        if ($ya !== null) {
            if ($uuidPunto === null) {
                if ((int) $ya['sitio_id'] === $sitio) return $orden;   // reenvío
                throw new ErrorConflicto("La parada $orden de esta jornada ya es {$ya['nombre']}.", 'ORDEN_OCUPADO');
            }
            // Otro teléfono ya usó ese número: este punto va al siguiente libre.
            $orden = (int) Db::col('SELECT COALESCE(MAX(orden), 0) + 1 FROM parada_ejecucion WHERE jornada_id = :j', [':j' => $jornadaId]);
            if ($orden > 999) throw new ErrorConflicto('La jornada no admite más paradas.', 'PARADA_INVALIDA');
        }
        if (in_array($j['estado'], ['cerrada', 'cerrada_confirmada'], true)) {
            throw new ErrorConflicto('La jornada ya está cerrada: no se le agregan puntos.', 'JORNADA_CERRADA');
        }
        Db::q(
            "INSERT INTO parada_ejecucion (jornada_id, sitio_id, orden, cantidad_plan, estado, agregada, agregada_uuid, cluster_id)
             VALUES (:j, :s, :o, 0, 'planificada', 1, :u, :cl)",
            [':j' => $jornadaId, ':s' => $sitio, ':o' => $orden, ':u' => $uuidPunto, ':cl' => $s['cluster_id']]
        );
        return $orden;
    }

    /**
     * El turno del servicio, si es de esa jornada (revisión de la Fase 5): uno
     * de otra jornada lo hacía aparecer en el informe de otro turno. Si el
     * turno todavía no llegó, se guarda igual.
     */
    private static function turnoDe(int $jornadaId, mixed $uuid): ?string
    {
        $t = self::uuid($uuid);
        if ($t === null) return null;
        $de = Db::col('SELECT jornada_id FROM turno WHERE uuid = :u', [':u' => $t]);
        return $de !== null && (int) $de !== $jornadaId ? null : $t;
    }

    /** El número de un punto agregado en esa jornada, por su uuid, o null. */
    public static function ordenDePunto(int $jornadaId, mixed $uuid): ?int
    {
        $u = self::uuid($uuid);
        if ($u === null) return null;
        $o = Db::col('SELECT orden FROM parada_ejecucion WHERE jornada_id = :j AND agregada_uuid = :u', [':j' => $jornadaId, ':u' => $u]);
        return $o === null ? null : (int) $o;
    }

    /**
     * La cantidad de una parada que va baño por baño son sus baños vigentes
     * (revisión de la Fase 5). En una campaña cada turno suma los suyos a la
     * misma parada: el último cierre no sabe lo que cargaron los otros.
     */
    public static function recontar(int $paradaId): void
    {
        if ((int) Db::col('SELECT COUNT(*) FROM servicio_unidad WHERE parada_id = :p', [':p' => $paradaId]) === 0) return;
        Db::q(
            "UPDATE parada_ejecucion
                SET cantidad_real = (SELECT COUNT(*) FROM servicio_unidad WHERE parada_id = :p1 AND estado = 'vigente' AND tipo = 'limpieza')
              WHERE id = :p2 AND estado = 'ejecutada'",
            [':p1' => $paradaId, ':p2' => $paradaId]
        );
    }

    /** Un baño o un desagote. */
    public static function registrar(int $jornadaId, int $choferId, array $datos, string $ocurridoUtc): void
    {
        $uuid = self::uuid($datos['servicio_uuid'] ?? null);
        if ($uuid === null) throw new ErrorConflicto('El servicio llegó sin identificar.', 'SERVICIO_INVALIDO');
        if (Db::col('SELECT id FROM servicio_unidad WHERE uuid = :u', [':u' => $uuid]) !== null) return;

        $orden = isset($datos['parada_orden']) ? (int) $datos['parada_orden'] : 0;
        $p = Db::una(
            'SELECT pe.id, pe.sitio_id, pe.flujo, j.campana_id
               FROM parada_ejecucion pe JOIN jornada j ON j.id = pe.jornada_id
              WHERE pe.jornada_id = :j AND pe.orden = :o FOR UPDATE',
            [':j' => $jornadaId, ':o' => $orden]
        );
        // La parada agregada en el campo puede no haber llegado todavía.
        if ($p === null) throw new ErrorConflicto('Esa parada todavía no llegó al servidor.', 'PARADA_DESCONOCIDA');

        // Gana la oficina una vez que verificó (como con los cierres): lo que
        // llega después no cambia lo verificado. Pero ya no se descarta (FC.3):
        // se guarda como 'tardio', que no cuenta en nada hasta que la oficina
        // lo incorpora o lo descarta. Antes se perdía el desagote que otro
        // turno sumaba a la misma parada, sin que nadie se enterara (R1).
        $tardio = in_array($p['flujo'], ['verificado', 'certificado', 'facturable', 'facturado', 'anulado'], true);
        if ($tardio) Log::aviso('servicio_tras_verificacion', ['parada' => (int) $p['id'], 'uuid' => $uuid]);
        // Un servicio de un cierre anterior a una reapertura no revive: si
        // quedó rechazado y llega después, la parada ya tiene los suyos.
        $rondaServidor = (int) Db::col(
            "SELECT COUNT(*) FROM evento_sync WHERE jornada_id = :j AND parada_orden = :o AND tipo = 'parada_reabierta'",
            [':j' => $jornadaId, ':o' => $orden]
        );
        if ((int) ($datos['ronda'] ?? 0) < $rondaServidor) {
            Log::aviso('servicio_ronda_vieja', ['parada' => (int) $p['id'], 'uuid' => $uuid]);
            return;
        }

        $tipo = $datos['tipo'] ?? null;
        if (!in_array($tipo, ['limpieza', 'desagote'], true)) {
            throw new ErrorConflicto('El servicio tiene que ser una limpieza o un desagote.', 'SERVICIO_INVALIDO');
        }

        $numero = is_string($datos['numero'] ?? null) ? mb_substr(trim($datos['numero']), 0, 20) : '';
        $activo = null;
        $litros = null;
        if ($tipo === 'limpieza') {
            if (isset($datos['activo_id'])) {
                $activo = Db::col("SELECT id FROM activo WHERE id = :a AND tipo = 'bano'", [':a' => (int) $datos['activo_id']]);
                $activo = $activo === null ? null : (int) $activo;
            }
            if ($activo === null && $numero === '') {
                throw new ErrorConflicto('Un baño tiene que llevar su número.', 'SERVICIO_INVALIDO');
            }
            if ($activo === null) {
                $activo = self::resolverActivo($numero, (int) $p['sitio_id'], $p['campana_id'] === null ? null : (int) $p['campana_id']);
            }
            if ($numero === '' && $activo !== null) {
                $numero = (string) Db::col('SELECT identificador FROM activo WHERE id = :a', [':a' => $activo]);
            }
        } else {
            $litros = is_numeric($datos['litros'] ?? null) ? (int) $datos['litros'] : 0;
            if ($litros < 1 || $litros > 60000) {
                throw new ErrorConflicto('Un desagote tiene que llevar los litros, entre 1 y 60.000.', 'SERVICIO_INVALIDO');
            }
        }

        $num = static fn($v, float $min, float $max): ?float => is_numeric($v) && (float) $v >= $min && (float) $v <= $max ? (float) $v : null;
        $lat = $num($datos['lat'] ?? null, -90, 90);
        $lon = $num($datos['lon'] ?? null, -180, 180);
        $fotos = is_array($datos['fotos'] ?? null) ? array_slice($datos['fotos'], 0, 10) : [];

        Db::q(
            'INSERT INTO servicio_unidad (uuid, jornada_id, parada_id, turno_uuid, tipo, numero, activo_id, fuera_inventario,
                                          litros, lat, lon, precision_m, hora_utc, fotos_esperadas, estado, chofer_id, creado_utc)
             VALUES (:u, :j, :p, :t, :ti, :n, :a, :f, :l, :la, :lo, :pr, :h, :fe, :e, :c, UTC_TIMESTAMP())',
            [
                ':u' => $uuid, ':j' => $jornadaId, ':p' => $p['id'], ':e' => $tardio ? 'tardio' : 'vigente',
                ':t' => self::turnoDe($jornadaId, $datos['turno_uuid'] ?? null),
                ':ti' => $tipo, ':n' => $numero !== '' ? $numero : null, ':a' => $activo,
                ':f' => $tipo === 'limpieza' && $activo === null ? 1 : 0,
                ':l' => $litros, ':la' => $lat, ':lo' => $lon,
                ':pr' => is_numeric($datos['precision_m'] ?? null) ? max(0, min(65535, (int) $datos['precision_m'])) : null,
                ':h' => is_numeric($datos['hora_ms'] ?? null) && (int) $datos['hora_ms'] > 0 ? gmdate('Y-m-d H:i:s', intdiv((int) $datos['hora_ms'], 1000)) : $ocurridoUtc,
                ':fe' => count($fotos), ':c' => $choferId ?: null,
            ]
        );
        if (!$tardio) self::recontar((int) $p['id']);
    }

    /**
     * Al reabrir una parada, sus servicios dejan de valer: el próximo cierre
     * trae los que van. Si la reabre un turno, sólo los de ese turno: los que
     * cargó otro turno en la misma parada no los puede deshacer él (revisión
     * de la Fase 5).
     */
    public static function anularDeParada(int $paradaId, string $motivo, ?string $turnoUuid = null): void
    {
        $turno = self::uuid($turnoUuid);
        $st = Db::q("UPDATE servicio_unidad SET estado = 'anulado', anulado_motivo = :m
                      WHERE parada_id = :p AND estado = 'vigente' AND (:t1 IS NULL OR turno_uuid = :t2)",
                    [':m' => mb_substr($motivo, 0, 255), ':p' => $paradaId, ':t1' => $turno, ':t2' => $turno]);
        // Lo que se deja de contar deja rastro (FC.3): antes una reapertura
        // anulaba baños y desagotes sin ningún eslabón de auditoría.
        if ($st->rowCount() > 0) {
            Hash::auditar('parada', $paradaId, 'servicios_anulados', ['cantidad' => $st->rowCount(), 'motivo' => $motivo, 'turno' => $turno]);
        }
    }

    /**
     * Los servicios vigentes de esas jornadas, por parada, con sus fotos.
     * @return array<int, array<int, list<array>>> jornada => orden => servicios
     */
    public static function deJornadas(array $ids): array
    {
        if ($ids === []) return [];
        $marcas = implode(',', array_fill(0, count($ids), '?'));
        $salida = [];
        foreach (Db::todas(
            "SELECT su.uuid, su.jornada_id, pe.orden, su.tipo, su.numero, su.activo_id, a.identificador, su.fuera_inventario,
                    su.litros, su.hora_utc, su.fotos_esperadas, su.turno_uuid,
                    (SELECT COUNT(*) FROM evidencia e WHERE e.servicio_uuid = su.uuid AND e.completa = 1) AS fotos
               FROM servicio_unidad su
               JOIN parada_ejecucion pe ON pe.id = su.parada_id
               LEFT JOIN activo a ON a.id = su.activo_id
              WHERE su.jornada_id IN ($marcas) AND su.estado = 'vigente'
              ORDER BY su.hora_utc, su.id",
            array_values($ids)
        ) as $s) {
            $salida[(int) $s['jornada_id']][(int) $s['orden']][] = [
                'uuid' => $s['uuid'], 'tipo' => $s['tipo'], 'numero' => $s['numero'],
                'activo_id' => $s['activo_id'] === null ? null : (int) $s['activo_id'],
                'identificador' => $s['identificador'], 'fuera_inventario' => (int) $s['fuera_inventario'] === 1,
                'litros' => $s['litros'] === null ? null : (int) $s['litros'], 'hora_utc' => $s['hora_utc'],
                'fotos' => (int) $s['fotos'], 'fotos_esperadas' => (int) $s['fotos_esperadas'], 'turno_uuid' => $s['turno_uuid'],
            ];
        }
        return $salida;
    }

    /**
     * Los baños que el teléfono ofrece para elegir en cada sitio: los que
     * están instalados ahí y, en una campaña, los reservados para ella.
     * @return array<int, list<array{id:int, identificador:string}>> sitio => baños
     */
    public static function inventario(array $sitios, ?int $campanaId = null): array
    {
        $salida = [];
        if ($sitios !== []) {
            $marcas = implode(',', array_fill(0, count($sitios), '?'));
            foreach (Db::todas(
                "SELECT au.sitio_id, a.id, a.identificador FROM activo_ubicacion au JOIN activo a ON a.id = au.activo_id
                  WHERE au.abierta IS NOT NULL AND a.tipo = 'bano' AND a.estado <> 'baja' AND au.sitio_id IN ($marcas)
                  ORDER BY a.identificador", array_values($sitios)) as $b) {
                $salida[(int) $b['sitio_id']][(int) $b['id']] = ['id' => (int) $b['id'], 'identificador' => $b['identificador']];
            }
        }
        if ($campanaId !== null) {
            $reservados = Db::todas("SELECT a.id, a.identificador FROM campana_activo ca JOIN activo a ON a.id = ca.activo_id
                                      WHERE ca.campana_id = :c AND a.tipo = 'bano' ORDER BY a.identificador", [':c' => $campanaId]);
            foreach ($sitios as $s) {
                foreach ($reservados as $b) $salida[(int) $s][(int) $b['id']] = ['id' => (int) $b['id'], 'identificador' => $b['identificador']];
            }
        }
        return array_map(static fn($l) => array_values($l), $salida);
    }

    /**
     * Los puntos que el chofer puede agregar en una jornada de campaña:
     * primero los del cliente de la campaña, después el resto. En el REG 28
     * real, un mismo viaje a Los Azules pasa por Energía Lumager.
     */
    public static function puntos(?int $clienteId): array
    {
        return array_map(static fn($s) => [
            'id' => (int) $s['id'], 'codigo' => $s['codigo'], 'nombre' => $s['nombre'], 'cliente' => $s['cliente'],
            'del_cliente' => (int) $s['del_cliente'] === 1, 'lat' => (float) $s['lat'], 'lon' => (float) $s['lon'],
            'radio_m' => (int) $s['radio_m'], 'permanencia_seg' => (int) $s['permanencia_seg'], 'direccion' => $s['direccion'],
            'registro_por_unidad' => (int) $s['registro_por_unidad'] === 1,
        ], Db::todas(
            'SELECT s.id, s.codigo, s.nombre, s.direccion, s.lat, s.lon, s.radio_m, s.permanencia_seg, c.nombre AS cliente,
                    COALESCE(c.registro_por_unidad, 0) AS registro_por_unidad,
                    (s.cliente_id <=> :c) AS del_cliente
               FROM sitio s LEFT JOIN cliente c ON c.id = s.cliente_id
              WHERE s.activo = 1
              ORDER BY del_cliente DESC, s.nombre
              LIMIT 400',
            [':c' => $clienteId]
        ));
    }

    private static function uuid(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', strtolower($v)) ? strtolower($v) : null;
    }
}
