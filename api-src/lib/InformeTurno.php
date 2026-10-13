<?php
declare(strict_types=1);
if (!defined('CAMCA_BOOT')) { http_response_code(404); exit; }

/**
 * El informe del turno. Fase 5, paso FJ.11.
 *
 * Es el PDF que hoy manda la app de Juli por WhatsApp al terminar cada turno:
 * quién, con qué camioneta, de qué hora a qué hora, el odómetro, el
 * combustible, y cada baño con su foto por fuera y por dentro. Ahora lo arma
 * el servidor con lo que llegó del teléfono, así que dice la verdad sobre lo
 * que falta: una foto que todavía no subió figura «pendiente».
 *
 * No es el respaldo que se certifica (eso es el remito y la certificación
 * mensual, FJ.12): es la comunicación del día.
 */
final class InformeTurno
{
    public const NOMBRES = ['manana' => 'Mañana', 'tarde' => 'Tarde', 'noche' => 'Noche'];

    /** Días que dura el enlace que se manda por WhatsApp (supuesto S25). */
    public static function diasEnlace(): int { return max(1, min(60, (int) Config::get('informe_turno.dias_enlace', 7))); }

    /** El turno con todo lo que lleva el informe, o null si no existe. */
    public static function datos(string $uuid): ?array
    {
        $t = Db::una(
            "SELECT t.uuid, t.jornada_id, t.turno, t.estado, t.origen, t.inicio_utc, t.fin_utc, t.ultimo_del_dia,
                    j.fecha, COALESCE(t.vehiculo_id, j.vehiculo_id) AS vehiculo_id,
                    COALESCE(r.nombre, ca.nombre) AS jornada, cl.nombre AS cliente, ca.cliente_id, u.nombre AS chofer, v.patente
               FROM turno t
               JOIN jornada j ON j.id = t.jornada_id
               LEFT JOIN ruta_plantilla r ON r.id = j.ruta_id
               LEFT JOIN campana ca ON ca.id = j.campana_id
               LEFT JOIN cliente cl ON cl.id = ca.cliente_id
               JOIN usuario u ON u.id = t.chofer_id
               LEFT JOIN vehiculo v ON v.id = COALESCE(t.vehiculo_id, j.vehiculo_id)
              WHERE t.uuid = :u",
            [':u' => strtolower($uuid)]
        );
        if ($t === null) return null;

        $servicios = Db::todas(
            "SELECT su.uuid, su.tipo, su.numero, a.identificador, su.fuera_inventario, su.litros, su.lat, su.lon,
                    su.hora_utc, su.fotos_esperadas, s.nombre AS punto
               FROM servicio_unidad su
               JOIN parada_ejecucion pe ON pe.id = su.parada_id
               JOIN sitio s ON s.id = pe.sitio_id
               LEFT JOIN activo a ON a.id = su.activo_id
              WHERE su.turno_uuid = :u AND su.jornada_id = :j AND su.estado = 'vigente'
                -- En una campaña, sólo los puntos del cliente: el informe se le
                -- manda a él (revisión de la Fase 5).
                AND (:c1 IS NULL OR s.cliente_id = :c2)
              ORDER BY su.hora_utc, su.id",
            [':u' => $t['uuid'], ':j' => $t['jornada_id'], ':c1' => $t['cliente_id'], ':c2' => $t['cliente_id']]
        );
        $fotos = [];
        if ($servicios !== []) {
            $marcas = implode(',', array_fill(0, count($servicios), '?'));
            foreach (Db::todas("SELECT servicio_uuid, categoria, ruta_relativa, completa FROM evidencia
                                 WHERE tipo = 'foto' AND completa = 1 AND jornada_id = ? AND servicio_uuid IN ($marcas) ORDER BY id",
                               [$t['jornada_id'], ...array_column($servicios, 'uuid')]) as $f) {
                $fotos[$f['servicio_uuid']][$f['categoria'] ?? 'otra'] = $f;
            }
        }

        // Las paradas cerradas en el turno que no van baño por baño (otro
        // cliente en el mismo viaje): se cuentan, sin detalle.
        $otras = Db::todas(
            "SELECT s.nombre AS punto, pe.cantidad_real, pe.cierre_utc
               FROM parada_ejecucion pe JOIN sitio s ON s.id = pe.sitio_id
              WHERE pe.jornada_id = :j AND pe.estado = 'ejecutada'
                AND pe.cierre_utc BETWEEN :i AND :f
                AND (:c1 IS NULL OR s.cliente_id = :c2)
                AND NOT EXISTS (SELECT 1 FROM servicio_unidad su WHERE su.parada_id = pe.id AND su.estado = 'vigente')
              ORDER BY pe.cierre_utc",
            [':j' => $t['jornada_id'], ':i' => $t['inicio_utc'], ':f' => $t['fin_utc'] ?? gmdate('Y-m-d H:i:s'), ':c1' => $t['cliente_id'], ':c2' => $t['cliente_id']]
        );

        $odo = $t['vehiculo_id'] === null ? [] : array_column(Db::todas(
            'SELECT momento, km, estado FROM odometro_lectura WHERE vehiculo_id = :v AND fecha = :f',
            [':v' => $t['vehiculo_id'], ':f' => $t['fecha']]
        ), null, 'momento');
        $cargas = Db::todas("SELECT litros, km, lugar FROM carga_combustible WHERE turno_uuid = :u AND estado = 'vigente' ORDER BY cargado_utc",
                            [':u' => $t['uuid']]);

        $banios = array_values(array_filter($servicios, static fn($s) => $s['tipo'] === 'limpieza'));
        $desagotes = array_values(array_filter($servicios, static fn($s) => $s['tipo'] === 'desagote'));
        $pendientes = 0;
        foreach ($banios as $b) {
            $llegaron = count(array_filter($fotos[$b['uuid']] ?? [], static fn($f) => (int) $f['completa'] === 1));
            $pendientes += max(0, (int) $b['fotos_esperadas'] - $llegaron);
        }

        return [
            'turno' => $t, 'servicios' => $servicios, 'fotos' => $fotos, 'otras' => $otras,
            'odometro' => $odo, 'combustible' => $cargas,
            'banios' => count($banios) + array_sum(array_map(static fn($o) => (int) $o['cantidad_real'], $otras)),
            'banios_detalle' => count($banios), 'desagotes' => count($desagotes),
            'litros' => array_sum(array_map(static fn($d) => (int) $d['litros'], $desagotes)),
            'fotos_pendientes' => $pendientes,
        ];
    }

    /** El PDF del turno. */
    public static function pdf(string $uuid): string
    {
        $d = self::datos($uuid);
        if ($d === null) throw new ErrorNoEncontrado('No existe ese turno.');
        $t = $d['turno'];
        $emisor = Formulario::emisor();
        $hora = static fn(?string $utc) => $utc === null ? '—' : gmdate('H:i', strtotime($utc . ' UTC') - 3 * 3600);
        $fecha = substr((string) $t['fecha'], 8, 2) . '/' . substr((string) $t['fecha'], 5, 2) . '/' . substr((string) $t['fecha'], 0, 4);
        $km = static fn(int $n) => number_format($n, 0, ',', '.') . ' km';
        $raiz = (string) Config::get('rutas.evidencias', Config::priv() . '/evidencias');
        $cache = (string) Config::get('rutas.estado', Config::priv() . '/estado') . '/cache_jpeg';

        $pdf = new Pdf();
        $pdf->texto((string) $emisor['razon_social'], 15, true);
        $pdf->texto('INFORME DE TURNO — ' . mb_strtoupper((string) ($t['cliente'] ?? $t['jornada'])), 10.5);
        $pdf->linea(1.2, '0.04 0.23 0.14');
        $pdf->texto('Turno ' . mb_strtolower(self::NOMBRES[$t['turno']] ?? $t['turno']) . ' — ' . $fecha, 13, true);
        $pdf->fila('Chofer / operario', (string) $t['chofer']);
        $pdf->fila('Camioneta', (string) ($t['patente'] ?? 'sin camioneta asignada'));
        $pdf->fila('Inicio y fin', $hora($t['inicio_utc']) . ' a ' . ($t['fin_utc'] === null ? 'sigue abierto' : $hora($t['fin_utc']) .
            // Importado de la app de Juli (FJ.15): el fin es el del último punto.
            ($t['origen'] === 'juli' ? ' (último punto: la app anterior no guardaba el fin)' : '')));
        $o = $d['odometro'];
        if (isset($o['inicio']) || isset($o['fin'])) {
            $pdf->fila('Odómetro del día', (isset($o['inicio']) ? 'salida ' . $km((int) $o['inicio']['km']) : 'sin salida') .
                (isset($o['fin']) ? ' · llegada ' . $km((int) $o['fin']['km']) : '') .
                (isset($o['inicio'], $o['fin']) ? ' · recorridos ' . $km((int) $o['fin']['km'] - (int) $o['inicio']['km']) : ''));
        }
        $pdf->fila('Combustible', $d['combustible'] === [] ? 'No se cargó combustible' : implode(' · ', array_map(
            static fn($c) => number_format((float) $c['litros'], ((float) $c['litros'] == floor((float) $c['litros'])) ? 0 : 1, ',', '.') . ' L' .
                ($c['lugar'] ? ' (' . $c['lugar'] . ')' : ''), $d['combustible'])));
        $pdf->fila('Atendido', $d['banios'] . ($d['banios'] === 1 ? ' baño' : ' baños') . ' · ' . $d['desagotes'] .
            ($d['desagotes'] === 1 ? ' desagote' : ' desagotes') . ($d['litros'] > 0 ? ' (' . number_format($d['litros'], 0, ',', '.') . ' L)' : ''));
        if ($d['fotos_pendientes'] > 0) {
            $pdf->fila('Fotos', $d['fotos_pendientes'] === 1
                ? '1 todavía no subió del teléfono: figura «pendiente».'
                : $d['fotos_pendientes'] . ' todavía no subieron del teléfono: figuran «pendiente».');
        }

        $pdf->espacio(6);
        $pdf->texto('DETALLE POR PUNTO', 11, true);
        $pdf->linea(0.5, '0.7 0.7 0.7');
        foreach ($d['servicios'] as $s) {
            $gps = $s['lat'] !== null ? sprintf(' (GPS: %.5f, %.5f)', (float) $s['lat'], (float) $s['lon']) : '';
            if ($s['tipo'] === 'desagote') {
                $pdf->reservar(10.5 * 1.35 + 9 * 1.35);
                $pdf->texto('Desagote · ' . number_format((int) $s['litros'], 0, ',', '.') . ' L · ' . $hora($s['hora_utc']), 10.5, true);
                $pdf->texto('Ubicación: ' . $s['punto'] . $gps, 9);
                $pdf->espacio(4);
                continue;
            }
            $num = (string) ($s['numero'] ?? $s['identificador'] ?? '?');
            // El título, la ubicación y las dos fotos van juntos en la página.
            $pdf->reservar(10.5 * 1.35 + 9 * 1.35 + Pdf::altoFotos(175));
            $pdf->texto('Baño ' . $num . ' · ' . $hora($s['hora_utc']) . ((int) $s['fuera_inventario'] === 1 ? ' · número fuera del inventario' : ''), 10.5, true);
            $pdf->texto('Ubicación: ' . $s['punto'] . $gps, 9);
            $celdas = [];
            foreach (['exterior' => 'Por fuera', 'interior' => 'Por dentro'] as $cat => $pie) {
                $f = $d['fotos'][$s['uuid']][$cat] ?? null;
                if ($f === null || (int) $f['completa'] !== 1) {
                    $celdas[] = ['jpeg' => null, 'pie' => $pie, 'falta' => 'Pendiente: todavía no subió'];
                    continue;
                }
                $bytes = @file_get_contents($raiz . '/' . $f['ruta_relativa']);
                $jpeg = $bytes === false ? null : Pdf::comoJpeg($bytes, $cache);
                $celdas[] = ['jpeg' => $jpeg, 'pie' => $pie, 'falta' => 'Foto no disponible'];
            }
            $pdf->fotos($celdas, 175);
        }
        foreach ($d['otras'] as $x) {
            $pdf->texto($x['punto'] . ' · ' . (int) $x['cantidad_real'] . ((int) $x['cantidad_real'] === 1 ? ' baño' : ' baños') .
                ' · ' . $hora($x['cierre_utc']) . ' · sin detalle por unidad', 10);
        }
        if ($d['servicios'] === [] && $d['otras'] === []) $pdf->texto('No hay servicios registrados en este turno.', 10);

        $pdf->espacio(10);
        $pdf->linea(0.5, '0.7 0.7 0.7');
        $pdf->texto('Generado por la plataforma ' . $emisor['razon_social'] . ' el ' . gmdate('d/m/Y H:i', time() - 3 * 3600) .
            ' con lo que llegó del teléfono hasta ese momento.', 8);
        return $pdf->salida();
    }

    /** El enlace firmado que se manda por WhatsApp (S25). */
    public static function enlace(string $uuid, ?int $ahora = null): array
    {
        $vence = ($ahora ?? time()) + self::diasEnlace() * 86400;
        return ['ruta' => '/api/v1/informe-turno/' . strtolower($uuid) . '?vence=' . $vence . '&firma=' . self::firma($uuid, $vence),
                'vence_utc' => gmdate('Y-m-d H:i:s', $vence)];
    }

    /** Comprueba el enlace. Firma mala: 404 (no se dice que el turno existe). Vencido: 410. */
    public static function verificarEnlace(string $uuid, mixed $vence, mixed $firma): void
    {
        // Lo que viene en la dirección puede ser cualquier cosa (?vence[]=1).
        if (!is_string($firma) || !is_string($vence) || !ctype_digit($vence) || strlen($vence) > 12
            || !hash_equals(self::firma($uuid, (int) $vence), $firma)) {
            throw new ErrorNoEncontrado('No existe ese informe.');
        }
        if ((int) $vence < time()) throw new ErrorVencido('El enlace del informe venció. Pedile a coordinación que te lo mande de nuevo.');
    }

    private static function firma(string $uuid, int $vence): string
    {
        $clave = (string) Config::get('informe_turno.secreto', '');
        $pepper = (string) Config::get('pepper_pin', '');
        // Sin ningún secreto no se firma: con una clave conocida cualquiera
        // armaría un enlace. El instalador siempre genera pepper_pin.
        if ($clave === '' && $pepper === '') throw new RuntimeException('Falta pepper_pin en la configuración: no se pueden firmar enlaces.');
        if ($clave === '') $clave = hash('sha256', 'informe-turno|' . $pepper);
        return substr(hash_hmac('sha256', strtolower($uuid) . '|' . $vence, $clave), 0, 32);
    }
}
