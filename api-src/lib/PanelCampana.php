<?php
declare(strict_types=1);
if (!defined('CAMCA_BOOT')) { http_response_code(404); exit; }

/**
 * El panel de campañas de la oficina. Fase 5, paso FJ.13.
 *
 * Lo que hoy la oficina ve en el PDF de Juli y en el Supabase, en un solo
 * lugar: los turnos de cada día de campaña con cada baño y sus fotos, el
 * odómetro declarado contra el GPS, el combustible y el consumo de cada
 * camioneta en el mes. Y la tarea que sólo puede hacer una persona: decir a
 * qué equipo del inventario corresponde un número que el chofer escribió y
 * que no estaba (supuesto S21).
 */
final class PanelCampana
{
    // ------------------------------------------------------------------
    // El día
    // ------------------------------------------------------------------

    /** Las jornadas de campaña de un día, con todo lo que llegó del teléfono. */
    public static function dia(string $fecha): array
    {
        $jornadas = Db::todas(
            "SELECT j.id, j.fecha, j.estado, j.vehiculo_id, v.patente, ca.id AS campana_id, ca.nombre AS campana,
                    cl.nombre AS cliente, u.nombre AS chofer
               FROM jornada j
               JOIN campana ca ON ca.id = j.campana_id
               LEFT JOIN cliente cl ON cl.id = ca.cliente_id
               LEFT JOIN vehiculo v ON v.id = j.vehiculo_id
               LEFT JOIN usuario u ON u.id = j.chofer_id
              WHERE j.fecha = :f
              ORDER BY ca.nombre, j.id",
            [':f' => $fecha]
        );
        $ids = array_map(static fn($j) => (int) $j['id'], $jornadas);
        $turnos = Turno::deJornadas($ids);
        $servicios = self::servicios($ids);

        $salida = [];
        foreach ($jornadas as $j) {
            $id = (int) $j['id'];
            $vehiculo = $j['vehiculo_id'] === null ? null : (int) $j['vehiculo_id'];
            $salida[] = [
                'id' => $id, 'fecha' => $j['fecha'], 'estado' => $j['estado'],
                'campana_id' => (int) $j['campana_id'], 'campana' => $j['campana'], 'cliente' => $j['cliente'],
                'chofer' => $j['chofer'], 'patente' => $j['patente'],
                'turnos' => $turnos[$id] ?? [],
                'servicios' => $servicios[$id] ?? [],
                'odometro' => self::odometro($vehiculo, $fecha),
                'combustible' => Combustible::delDia($vehiculo, $fecha),
            ];
        }
        // Para elegir a quién certificar: primero los que llevan registro baño por baño.
        $clientes = array_map(static fn($c) => ['id' => (int) $c['id'], 'nombre' => $c['nombre']], Db::todas(
            'SELECT id, nombre FROM cliente WHERE activo = 1 AND fusionado_en IS NULL ORDER BY registro_por_unidad DESC, nombre'
        ));
        return ['fecha' => $fecha, 'jornadas' => $salida, 'clientes' => $clientes];
    }

    /** Cada baño y cada desagote de las jornadas, con sus fotos. */
    private static function servicios(array $ids): array
    {
        if ($ids === []) return [];
        $marcas = implode(',', array_fill(0, count($ids), '?'));
        $filas = Db::todas(
            "SELECT su.uuid, su.jornada_id, su.tipo, su.numero, a.identificador, su.fuera_inventario, su.litros, su.estado,
                    su.hora_utc, su.lat, su.lon, su.turno_uuid, su.fotos_esperadas, s.nombre AS punto, uc.nombre AS chofer
               FROM servicio_unidad su
               JOIN parada_ejecucion pe ON pe.id = su.parada_id
               JOIN sitio s ON s.id = pe.sitio_id
               LEFT JOIN activo a ON a.id = su.activo_id
               LEFT JOIN usuario uc ON uc.id = su.chofer_id
              WHERE su.jornada_id IN ($marcas) AND su.estado IN ('vigente', 'tardio')
              ORDER BY su.hora_utc, su.id",
            array_values($ids)
        );
        $fotos = [];
        if ($filas !== []) {
            $m = implode(',', array_fill(0, count($filas), '?'));
            foreach (Db::todas("SELECT uuid, servicio_uuid, categoria, completa FROM evidencia
                                 WHERE tipo = 'foto' AND servicio_uuid IN ($m) ORDER BY id", array_column($filas, 'uuid')) as $f) {
                $fotos[$f['servicio_uuid']][] = ['uuid' => $f['uuid'], 'categoria' => $f['categoria'], 'completa' => (int) $f['completa'] === 1];
            }
        }
        $salida = [];
        foreach ($filas as $s) {
            $salida[(int) $s['jornada_id']][] = [
                'uuid' => $s['uuid'], 'tipo' => $s['tipo'], 'numero' => $s['numero'] ?? $s['identificador'],
                'equipo' => $s['identificador'], 'fuera_inventario' => (int) $s['fuera_inventario'] === 1,
                'litros' => $s['litros'] === null ? null : (int) $s['litros'], 'hora_utc' => $s['hora_utc'],
                'lat' => $s['lat'] === null ? null : (float) $s['lat'], 'lon' => $s['lon'] === null ? null : (float) $s['lon'],
                'turno_uuid' => $s['turno_uuid'], 'punto' => $s['punto'], 'chofer' => $s['chofer'],
                'fotos' => $fotos[$s['uuid']] ?? [], 'fotos_esperadas' => (int) $s['fotos_esperadas'],
                // FC.3: llegó con la parada ya verificada; no cuenta hasta que la oficina decida.
                'tardio' => $s['estado'] === 'tardio',
            ];
        }
        return $salida;
    }

    /** Lo declarado en el tablero contra lo que midió el GPS ese día (FJ.8). */
    private static function odometro(?int $vehiculoId, string $fecha): ?array
    {
        if ($vehiculoId === null) return null;
        $lect = array_column(Db::todas(
            'SELECT momento, km, estado, observacion FROM odometro_lectura WHERE vehiculo_id = :v AND fecha = :f',
            [':v' => $vehiculoId, ':f' => $fecha]
        ), null, 'momento');
        $l = static fn(?array $x) => $x === null ? null : ['km' => (int) $x['km'], 'estado' => $x['estado'], 'observacion' => $x['observacion']];
        $ini = $lect['inicio'] ?? null;
        $fin = $lect['fin'] ?? null;
        $declarados = $ini !== null && $fin !== null && $ini['estado'] === 'vigente' && $fin['estado'] === 'vigente'
            ? (int) $fin['km'] - (int) $ini['km'] : null;
        $gps = Flota::kmDelDia($vehiculoId, $fecha);
        return [
            'inicio' => $l($ini), 'fin' => $l($fin), 'declarados' => $declarados,
            'gps' => $gps === null ? null : round($gps['km'], 1),
            // El mismo criterio que el desvío de FJ.8.
            'difiere' => $declarados !== null && $gps !== null && Odometro::difiere((float) $declarados, $gps['km']),
        ];
    }

    // ------------------------------------------------------------------
    // Números fuera del inventario
    // ------------------------------------------------------------------

    /**
     * Los baños que el chofer anotó con un número que el inventario no
     * reconoció, sin conciliar todavía, y los equipos que podrían ser.
     */
    public static function fueraDeInventario(): array
    {
        $filas = Db::todas(
            "SELECT su.uuid, su.numero, su.hora_utc, j.fecha, s.nombre AS punto, cl.nombre AS cliente, uc.nombre AS chofer
               FROM servicio_unidad su
               JOIN jornada j ON j.id = su.jornada_id
               JOIN parada_ejecucion pe ON pe.id = su.parada_id
               JOIN sitio s ON s.id = pe.sitio_id
               LEFT JOIN cliente cl ON cl.id = s.cliente_id
               LEFT JOIN usuario uc ON uc.id = su.chofer_id
              WHERE su.fuera_inventario = 1 AND su.estado = 'vigente' AND su.tipo = 'limpieza'
              ORDER BY j.fecha DESC, su.hora_utc DESC
              LIMIT 300"
        );
        $banios = Db::todas("SELECT id, identificador FROM activo WHERE tipo = 'bano' AND estado <> 'baja' ORDER BY identificador");
        foreach ($filas as &$f) {
            $n = Servicio::normalizar((string) $f['numero']);
            // Los que tienen el mismo número: los que el teléfono no pudo elegir solo.
            $f['candidatos'] = array_values(array_map(
                static fn($b) => ['id' => (int) $b['id'], 'identificador' => $b['identificador']],
                array_filter($banios, static fn($b) => $n !== '' && Servicio::normalizar((string) $b['identificador']) === $n)
            ));
        }
        unset($f);
        return [
            'pendientes' => $filas,
            'banios' => array_map(static fn($b) => ['id' => (int) $b['id'], 'identificador' => $b['identificador']], $banios),
        ];
    }

    /**
     * Vincula el baño anotado a un equipo del inventario. Lo emitido antes
     * (remitos, certificaciones) no cambia: dice el número que anotó el chofer.
     */
    public static function conciliar(string $servicioUuid, int $activoId, ?int $usuarioId): array
    {
        $s = Db::una("SELECT id, numero, tipo, estado, activo_id FROM servicio_unidad WHERE uuid = :u", [':u' => strtolower($servicioUuid)]);
        if ($s === null || $s['estado'] !== 'vigente' || $s['tipo'] !== 'limpieza') throw new ErrorNoEncontrado('No existe ese baño.');
        $a = Db::una("SELECT id, identificador, tipo, estado FROM activo WHERE id = :a", [':a' => $activoId]);
        if ($a === null || $a['tipo'] !== 'bano') throw new ErrorValidacion(['activo_id' => 'Ese equipo no es un baño del inventario.']);
        if ($a['estado'] === 'baja') throw new ErrorConflicto('El baño ' . $a['identificador'] . ' está dado de baja.', 'ACTIVO_DE_BAJA');

        Db::q(
            'UPDATE servicio_unidad SET activo_id = :a, fuera_inventario = 0, conciliado_por = :u, conciliado_utc = UTC_TIMESTAMP()
              WHERE id = :id',
            [':a' => $activoId, ':u' => $usuarioId, ':id' => (int) $s['id']]
        );
        Hash::auditar('servicio_unidad', (int) $s['id'], 'conciliado', [
            'numero' => $s['numero'], 'antes' => $s['activo_id'] === null ? null : (int) $s['activo_id'],
            'activo' => $activoId, 'identificador' => $a['identificador'], 'por' => $usuarioId,
        ]);
        return ['uuid' => strtolower($servicioUuid), 'activo_id' => $activoId, 'identificador' => $a['identificador']];
    }

    // ------------------------------------------------------------------
    // Consumo
    // ------------------------------------------------------------------

    /**
     * Por camioneta en un mes: litros cargados, km declarados en el tablero y
     * km del GPS, y los litros cada 100 km con cada uno. Un día cuenta para
     * los km si tiene la salida y la llegada sin observar.
     */
    public static function consumo(string $periodo): array
    {
        [$desde, $hasta] = CertificacionMensual::rango($periodo);
        $vehiculos = Db::todas(
            "SELECT v.id, v.patente FROM vehiculo v
              WHERE EXISTS (SELECT 1 FROM carga_combustible c WHERE c.vehiculo_id = v.id AND c.estado = 'vigente' AND c.fecha BETWEEN :d1 AND :h1)
                 OR EXISTS (SELECT 1 FROM odometro_lectura o WHERE o.vehiculo_id = v.id AND o.fecha BETWEEN :d2 AND :h2)
              ORDER BY v.patente",
            [':d1' => $desde, ':h1' => $hasta, ':d2' => $desde, ':h2' => $hasta]
        );
        $salida = [];
        foreach ($vehiculos as $v) {
            $vid = (int) $v['id'];
            $litros = (float) Db::col("SELECT COALESCE(SUM(litros), 0) FROM carga_combustible
                                        WHERE vehiculo_id = :v AND estado = 'vigente' AND fecha BETWEEN :d AND :h",
                                      [':v' => $vid, ':d' => $desde, ':h' => $hasta]);
            $cargas = (int) Db::col("SELECT COUNT(*) FROM carga_combustible WHERE vehiculo_id = :v AND estado = 'vigente' AND fecha BETWEEN :d AND :h",
                                    [':v' => $vid, ':d' => $desde, ':h' => $hasta]);
            $dias = Db::todas(
                "SELECT i.fecha, f.km - i.km AS km
                   FROM odometro_lectura i
                   JOIN odometro_lectura f ON f.vehiculo_id = i.vehiculo_id AND f.fecha = i.fecha AND f.momento = 'fin' AND f.estado = 'vigente'
                  WHERE i.vehiculo_id = :v AND i.momento = 'inicio' AND i.estado = 'vigente' AND i.fecha BETWEEN :d AND :h
                  ORDER BY i.fecha",
                [':v' => $vid, ':d' => $desde, ':h' => $hasta]
            );
            $kmDeclarados = array_sum(array_map(static fn($d) => (int) $d['km'], $dias));
            // Los litros cada 100 km cuentan sólo las cargas de los días que
            // tienen km (revisión de la Fase 5): un mes con días sin odómetro
            // (los importados de la app de Juli, una lectura observada) sumaba
            // su combustible sin sus km y el consumo salía inflado.
            $litrosDe = static function (array $fechas) use ($vid): float {
                if ($fechas === []) return 0.0;
                $m = implode(',', array_fill(0, count($fechas), '?'));
                return (float) Db::col("SELECT COALESCE(SUM(litros), 0) FROM carga_combustible WHERE vehiculo_id = ? AND estado = 'vigente' AND fecha IN ($m)",
                                       [$vid, ...$fechas]);
            };
            $kmGps = 0.0;
            $fechasGps = [];
            foreach ($dias as $d) {
                $g = Flota::kmDelDia($vid, (string) $d['fecha']);
                if ($g === null) continue;
                $kmGps += $g['km'];
                $fechasGps[] = (string) $d['fecha'];
            }
            $diasGps = count($fechasGps);
            $litrosKm = $litrosDe(array_map(static fn($d) => (string) $d['fecha'], $dias));
            $litrosGps = $litrosDe($fechasGps);
            $cada100 = static fn(float $l, float $km): ?float => $km > 0 && $l > 0 ? round($l / $km * 100, 1) : null;
            $salida[] = [
                'vehiculo_id' => $vid, 'patente' => $v['patente'], 'cargas' => $cargas, 'litros' => round($litros, 2),
                'dias' => count($dias), 'km_declarados' => $kmDeclarados, 'litros_con_km' => round($litrosKm, 2),
                'l100_declarados' => $cada100($litrosKm, (float) $kmDeclarados),
                'dias_gps' => $diasGps, 'km_gps' => round($kmGps, 1), 'l100_gps' => $diasGps > 0 ? $cada100($litrosGps, $kmGps) : null,
            ];
        }
        return ['periodo' => $periodo, 'mes' => CertificacionMensual::nombreMes($periodo), 'vehiculos' => $salida];
    }
}
