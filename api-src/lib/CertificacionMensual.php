<?php
declare(strict_types=1);
if (!defined('CAMCA_BOOT')) { http_response_code(404); exit; }

/**
 * Certificación mensual por cliente. Fase 5, paso FJ.12.
 *
 * Reemplaza la hoja «CERTIFICACIÓN LOS AZULES» del REG 28: el respaldo
 * MENSUAL con el que CAMCA certifica ante el cliente. Resume por punto de
 * servicio cuántas limpiezas y cuántos desagotes hubo, lista cada servicio
 * con su remito, su disposición final y el operador, dice lo que falta y
 * lleva las firmas de las dos partes.
 *
 * Las observaciones de esa hoja eran errores de carga a mano: un remito en dos
 * desagotes, un número fuera de la serie, el nombre del cliente mal escrito,
 * un servicio NO REALIZADO contado igual en el resumen. Acá no pueden pasar:
 * hay un remito por parada y lo numera el servidor, y el resumen sale del
 * detalle. Lo que sí puede faltar (un servicio sin remito, una jornada sin
 * descarga en planta, un baño fuera del inventario, paradas sin resolver) lo
 * dicen las observaciones, solas.
 *
 * Se EMITE CONGELADA, como el remito: datos_json con su huella. Corregir una
 * jornada después no cambia una certificación emitida; para que diga otra
 * cosa se anula y se emite otra, con otro número.
 *
 * Es un documento y no un paso del circuito (supuesto S32): no mueve los
 * trabajos a «certificado», que pide la conformidad firmada de cada visita.
 */
final class CertificacionMensual
{
    public const TIPO_NUMERADOR = 'CERT';

    /** Versión del formato de datos_json. Cambia sólo si cambia la estructura. */
    public const FORMATO = 1;

    private const MESES = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio',
                           'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

    /** Cuántos casos nombra una observación antes de decir «y N más». */
    private const CASOS = 8;

    public static function hoy(): string { return gmdate('Y-m-d', time() - 3 * 3600); }

    /** «septiembre de 2026» */
    public static function nombreMes(string $periodo): string
    {
        return self::MESES[(int) substr($periodo, 5, 2) - 1] . ' de ' . substr($periodo, 0, 4);
    }

    /** «Septiembre de 2026»: mayúscula sólo la primera (MB_CASE_TITLE daba «Septiembre De 2026»). */
    private static function mayuscula(string $s): string
    {
        return mb_strtoupper(mb_substr($s, 0, 1)) . mb_substr($s, 1);
    }

    /** 2026-09 → ['2026-09-01', '2026-09-30']. */
    public static function rango(string $periodo): array
    {
        if (!preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $periodo, $m) || (int) $m[1] < 2020 || (int) $m[1] > 2100) {
            throw new ErrorValidacion(['periodo' => 'El mes va como 2026-09.']);
        }
        $desde = $periodo . '-01';
        return [$desde, gmdate('Y-m-t', (int) strtotime($desde . ' 00:00:00 UTC'))];
    }

    // ------------------------------------------------------------------
    // El contenido
    // ------------------------------------------------------------------

    /**
     * El mes de un cliente, desde las tablas vivas. Es la vista previa y es
     * lo que se congela al emitir.
     *
     * Un renglón del detalle es una VISITA, como en el REG 28: la limpieza de
     * un punto un día (con los números de los baños) y, aparte, el desagote,
     * aunque se hayan hecho en la misma parada y compartan el remito.
     */
    public static function armar(int $clienteId, string $periodo, ?string $hoy = null): array
    {
        [$desde, $hasta] = self::rango($periodo);
        $hoy ??= self::hoy();
        $cliente = Db::una('SELECT id, nombre, cuit FROM cliente WHERE id = :c', [':c' => $clienteId]);
        if ($cliente === null) throw new ErrorNoEncontrado('No existe ese cliente.');

        // Lo reprogramado vive en su otro día y lo anulado no existió.
        $paradas = Db::todas(
            "SELECT pe.id, pe.estado, pe.motivo, pe.cantidad_real, pe.jornada_id, j.fecha,
                    s.id AS sitio_id, s.nombre AS punto, u.nombre AS chofer
               FROM parada_ejecucion pe
               JOIN jornada j ON j.id = pe.jornada_id
               JOIN sitio s   ON s.id = pe.sitio_id
               LEFT JOIN usuario u ON u.id = j.chofer_id
              WHERE s.cliente_id = :c AND j.fecha BETWEEN :d AND :h
                AND pe.flujo NOT IN ('reprogramado', 'anulado')
              ORDER BY j.fecha, COALESCE(pe.cierre_utc, pe.arribo_utc), pe.orden, pe.id",
            [':c' => $clienteId, ':d' => $desde, ':h' => $hasta]
        );

        $ids = array_map(static fn($p) => (int) $p['id'], $paradas);
        $jornadas = array_values(array_unique(array_map(static fn($p) => (int) $p['jornada_id'], $paradas)));
        $en = static fn(array $xs): string => implode(',', array_fill(0, count($xs), '?'));
        $unidades = [];
        $remitos = [];
        $disposicion = [];
        if ($ids !== []) {
            foreach (Db::todas(
                "SELECT su.parada_id, su.tipo, COALESCE(su.numero, a.identificador) AS numero, su.fuera_inventario,
                        su.litros, uc.nombre AS chofer
                   FROM servicio_unidad su
                   LEFT JOIN activo a   ON a.id = su.activo_id
                   LEFT JOIN usuario uc ON uc.id = su.chofer_id
                  WHERE su.estado = 'vigente' AND su.parada_id IN (" . $en($ids) . ")
                  ORDER BY su.hora_utc, su.id", $ids) as $u) {
                $unidades[(int) $u['parada_id']][] = $u;
            }
            foreach (Db::todas("SELECT parada_id, numero FROM remito WHERE estado = 'emitido' AND parada_id IN (" . $en($ids) . ')', $ids) as $r) {
                $remitos[(int) $r['parada_id']] = (string) $r['numero'];
            }
            // La disposición final es la descarga en planta que vació la jornada
            // (módulo ambiental): su manifiesto es el «N.º de disposición final».
            foreach (Db::todas(
                "SELECT dj.jornada_id, d.manifiesto
                   FROM amb_disposicion_jornada dj JOIN amb_disposicion d ON d.id = dj.disposicion_id
                  WHERE d.estado = 'vigente' AND dj.jornada_id IN (" . $en($jornadas) . ')
                  ORDER BY d.fecha, d.id', $jornadas) as $x) {
                $disposicion[(int) $x['jornada_id']][] = (string) $x['manifiesto'];
            }
        }

        $detalle = [];
        $sinResolver = [];
        $fueraInventario = [];
        foreach ($paradas as $p) {
            $pid = (int) $p['id'];
            $base = ['parada_id' => $pid, 'fecha' => (string) $p['fecha'], 'sitio_id' => (int) $p['sitio_id'], 'punto' => (string) $p['punto']];
            if ($p['estado'] === 'planificada') {
                if ($p['fecha'] <= $hoy) $sinResolver[] = $base;
                continue;
            }
            $us = $unidades[$pid] ?? [];
            $operador = (string) ($us[0]['chofer'] ?? $p['chofer'] ?? '');
            if ($p['estado'] === 'no_ejecutada') {
                $detalle[] = $base + [
                    'actividad' => 'limpieza', 'cantidad' => null, 'litros' => null, 'detalle' => null,
                    'remito' => $remitos[$pid] ?? null, 'disposicion' => null, 'operador' => $operador,
                    'realizado' => false, 'motivo' => self::motivoParaElCliente($p['motivo']),
                ];
                continue;
            }
            $manifiestos = array_values(array_unique($disposicion[(int) $p['jornada_id']] ?? []));
            $comun = $base + [
                'remito'      => $remitos[$pid] ?? null,
                'disposicion' => $manifiestos === [] ? null : implode(' · ', $manifiestos),
                'operador'    => $operador,
                'realizado'   => true,
                'motivo'      => null,
            ];
            $limpiezas = array_values(array_filter($us, static fn($u) => $u['tipo'] === 'limpieza'));
            $desagotes = array_values(array_filter($us, static fn($u) => $u['tipo'] === 'desagote'));
            foreach ($limpiezas as $u) {
                if ((int) $u['fuera_inventario'] === 1) $fueraInventario[] = $base + ['numero' => (string) $u['numero']];
            }
            // Un cliente sin registro baño por baño tiene la cantidad de la parada.
            if ($limpiezas !== [] || $desagotes === []) {
                $numeros = array_map(static fn($u) => (string) $u['numero'], $limpiezas);
                $detalle[] = $comun + [
                    'actividad' => 'limpieza',
                    'cantidad'  => $limpiezas !== [] ? count($limpiezas) : (int) $p['cantidad_real'],
                    'litros'    => null,
                    'detalle'   => $numeros === [] ? null : (count($numeros) === 1 ? 'Baño N.º ' : 'Baños N.º ') . implode(', ', $numeros),
                ];
            }
            if ($desagotes !== []) {
                $detalle[] = $comun + [
                    'actividad' => 'desagote',
                    'cantidad'  => count($desagotes),
                    'litros'    => array_sum(array_map(static fn($u) => (int) $u['litros'], $desagotes)),
                    'detalle'   => count($desagotes) > 1 ? count($desagotes) . ' cámaras' : null,
                ];
            }
        }

        // El resumen sale del detalle: todos los puntos del cliente, también
        // los que no tuvieron servicio en el mes (la hoja los listaba con «–»).
        $puntos = [];
        $nuevo = static fn(int $id, string $nombre): array =>
            ['sitio_id' => $id, 'punto' => $nombre, 'limpiezas' => 0, 'banios' => 0, 'desagotes' => 0, 'litros' => 0, 'total' => 0];
        foreach (Db::todas('SELECT id, nombre FROM sitio WHERE cliente_id = :c AND activo = 1', [':c' => $clienteId]) as $s) {
            $puntos[(int) $s['id']] = $nuevo((int) $s['id'], (string) $s['nombre']);
        }
        foreach ($detalle as $d) {
            $puntos[$d['sitio_id']] ??= $nuevo($d['sitio_id'], $d['punto']);
            if (!$d['realizado']) continue;
            $x = &$puntos[$d['sitio_id']];
            if ($d['actividad'] === 'limpieza') {
                $x['limpiezas']++;
                $x['banios'] += (int) $d['cantidad'];
            } else {
                $x['desagotes']++;
                $x['litros'] += (int) $d['litros'];
            }
            $x['total']++;
            unset($x);
        }
        $puntos = array_values($puntos);
        usort($puntos, static fn($a, $b) => strnatcasecmp($a['punto'], $b['punto']));
        $totales = ['limpiezas' => 0, 'banios' => 0, 'desagotes' => 0, 'litros' => 0, 'total' => 0];
        foreach ($puntos as $x) foreach ($totales as $k => $_) $totales[$k] += $x[$k];
        $totales['no_realizados'] = count(array_filter($detalle, static fn($d) => !$d['realizado']));

        return [
            'formato'       => self::FORMATO,
            'cliente'       => ['id' => (int) $cliente['id'], 'nombre' => (string) $cliente['nombre'], 'cuit' => $cliente['cuit']],
            'periodo'       => $periodo,
            'mes'           => self::nombreMes($periodo),
            'desde'         => $desde,
            'hasta'         => $hasta,
            'al'            => $hoy,
            'puntos'        => $puntos,
            'totales'       => $totales,
            'observaciones' => self::observaciones($detalle, $sinResolver, $fueraInventario, $hasta, $hoy),
            'detalle'       => $detalle,
        ];
    }

    /**
     * Lo que alguien tiene que mirar antes de firmar. Se nombran los casos:
     * «falta algo» sin decir qué no le sirve a nadie para arreglarlo.
     */
    private static function observaciones(array $detalle, array $sinResolver, array $fueraInventario, string $hasta, string $hoy): array
    {
        $dm = static fn(string $f): string => substr($f, 8, 2) . '/' . substr($f, 5, 2);
        $nombrar = static function (array $casos, callable $como): string {
            $txt = implode('; ', array_map($como, array_slice($casos, 0, self::CASOS)));
            return $txt . (count($casos) > self::CASOS ? ' y ' . (count($casos) - self::CASOS) . ' más' : '');
        };
        $donde = static fn(array $d): string => $dm($d['fecha']) . ' ' . $d['punto'];
        // Una parada con limpieza y desagote tiene UN remito: se nombra una vez.
        $porParada = static function (array $xs): array {
            $v = [];
            foreach ($xs as $x) $v[$x['parada_id']] ??= $x;
            return array_values($v);
        };
        $realizados = array_values(array_filter($detalle, static fn($d) => $d['realizado']));
        $cuantos = static fn(int $n, string $uno, string $varios): string => $n === 1 ? $uno : $n . ' ' . $varios;

        $obs = [];
        if ($realizados === []) $obs[] = 'No hay servicios realizados en el mes.';
        $sinRemito = $porParada(array_filter($realizados, static fn($d) => $d['remito'] === null));
        if ($sinRemito !== []) {
            $obs[] = $cuantos(count($sinRemito), 'Un servicio no tiene', 'servicios no tienen') . ' remito: ' .
                $nombrar($sinRemito, $donde) . '. El remito lo emite la oficina con el trabajo verificado.';
        }
        $sinDisposicion = $porParada(array_filter($realizados, static fn($d) => $d['disposicion'] === null));
        if ($sinDisposicion !== []) {
            $obs[] = $cuantos(count($sinDisposicion), 'Un servicio no tiene', 'servicios no tienen') . ' disposición final registrada: ' .
                $nombrar($sinDisposicion, $donde) . '. Se carga en Ambiental, con el manifiesto de la planta.';
        }
        $noRealizados = array_values(array_filter($detalle, static fn($d) => !$d['realizado']));
        if ($noRealizados !== []) {
            $obs[] = $cuantos(count($noRealizados), 'Un servicio no se realizó', 'servicios no se realizaron') . ' y no se cuenta en el resumen: ' .
                $nombrar($noRealizados, static fn($d) => $donde($d) . ($d['motivo'] !== null ? ' (' . $d['motivo'] . ')' : '')) . '.';
        }
        if ($fueraInventario !== []) {
            $obs[] = $cuantos(count($fueraInventario), 'Un baño tiene', 'baños tienen') . ' un número que no está en el inventario: ' .
                $nombrar($fueraInventario, static fn($d) => $donde($d) . ' N.º ' . $d['numero']) . '. Se concilia desde la oficina.';
        }
        if ($sinResolver !== []) {
            $obs[] = $cuantos(count($sinResolver), 'Queda una parada', 'Quedan ' . count($sinResolver) . ' paradas') . ' del mes sin resolver: ' .
                $nombrar($sinResolver, $donde) . '. No entra hasta que se cierre.';
        }
        if ($hasta > $hoy) {
            $obs[] = 'El mes todavía no terminó: incluye lo registrado hasta el ' . substr($hoy, 8, 2) . '/' . substr($hoy, 5, 2) . '/' . substr($hoy, 0, 4) . '.';
        }
        return $obs;
    }

    /**
     * El motivo de lo no realizado, como lo puede leer el cliente: los de la
     * lista habitual tal cual, cualquier otro texto no (revisión de la Fase 5,
     * mismo criterio que el portal, S15). Lo escribe el chofer en el campo y
     * puede nombrar a alguien o a otro cliente; en un papel que se firma no
     * se puede corregir sin anularlo.
     */
    private static function motivoParaElCliente(mixed $motivo): ?string
    {
        if ($motivo === null || trim((string) $motivo) === '') return null;
        return in_array(trim((string) $motivo), Desvios::MOTIVOS_FRECUENTES, true) ? trim((string) $motivo) : 'otro motivo: consultá con CAMCA';
    }

    // ------------------------------------------------------------------
    // Emisión y anulación
    // ------------------------------------------------------------------

    /**
     * La huella de un contenido armado. La vista previa la devuelve y emitir
     * la puede exigir: se emite lo que se vio, no lo que haya cambiado
     * después (un baño que llegó, una corrección, otro día con otro «al»).
     */
    public static function huella(array $datos): string
    {
        return hash('sha256', Hash::canonical($datos));
    }

    /**
     * Emite la certificación del mes, congelada y numerada (CERT-A-000001).
     *
     * Con $confirmacion (la huella de la vista previa), se emite sólo si el
     * mes sigue diciendo exactamente eso; si no, 409 sin gastar número.
     */
    public static function emitir(int $clienteId, string $periodo, ?int $usuarioId = null, ?string $confirmacion = null): array
    {
        [$desde] = self::rango($periodo);
        if ($desde > self::hoy()) throw new ErrorValidacion(['periodo' => 'Ese mes todavía no empezó.']);

        $clave = 'CERT-' . $clienteId . '-' . $periodo;
        $viva = Db::una('SELECT numero FROM certificacion_mensual WHERE unico_activo = :v', [':v' => $clave]);
        if ($viva !== null) {
            throw new ErrorConflicto("Ese mes ya tiene la certificación {$viva['numero']}. Para rehacerla hay que anular la anterior.",
                'CERTIFICACION_DUPLICADA');
        }

        $datos = self::armar($clienteId, $periodo);
        if ($datos['totales']['total'] === 0) {
            throw new ErrorConflicto('En ' . $datos['mes'] . ' no hay servicios realizados para ' . $datos['cliente']['nombre'] .
                ': no hay nada que certificar.', 'SIN_SERVICIOS');
        }
        $json = Hash::canonical($datos);
        $sha = hash('sha256', $json);
        if ($confirmacion !== null && !hash_equals($sha, $confirmacion)) {
            throw new ErrorConflicto('El mes cambió desde la vista previa (llegó o se corrigió algo). Volvé a mirarla antes de emitir.',
                'PREVIA_DESACTUALIZADA');
        }
        $emisor = Hash::canonical(Formulario::emisor());
        $serie = (string) Config::get('numeracion.serie', 'A');

        try {
            $res = Db::txReintentable(static function () use ($serie, $clienteId, $periodo, $datos, $json, $sha, $emisor, $usuarioId, $clave): array {
                // El número adentro de la transacción: si la inserción falla,
                // se lleva el número con ella y no queda hueco.
                $seq = Numerador::siguiente(self::TIPO_NUMERADOR, $serie);
                $numero = Numerador::formato(self::TIPO_NUMERADOR, $serie, $seq);
                Db::q(
                    "INSERT INTO certificacion_mensual
                        (numero, numero_seq, serie, estado, cliente_id, periodo, limpiezas, desagotes,
                         datos_json, datos_sha, emisor_json, emitido_utc, emitido_por, unico_activo, creado_utc)
                     VALUES (:n, :s, :se, 'emitida', :c, :p, :l, :d, :j, :sha, :e, :t, :u, :v, UTC_TIMESTAMP())",
                    [':n' => $numero, ':s' => $seq, ':se' => $serie, ':c' => $clienteId, ':p' => $periodo,
                     ':l' => $datos['totales']['limpiezas'], ':d' => $datos['totales']['desagotes'],
                     ':j' => $json, ':sha' => $sha, ':e' => $emisor, ':t' => gmdate('Y-m-d H:i:s'),
                     ':u' => $usuarioId, ':v' => $clave]
                );
                return ['id' => Db::insertarId(), 'numero' => $numero, 'seq' => $seq];
            });
        } catch (PDOException $e) {
            if (Db::esDuplicado($e)) {
                throw new ErrorConflicto('Otra persona emitió la certificación de ese mes al mismo tiempo. Volvé a mirarla.', 'CERTIFICACION_DUPLICADA');
            }
            throw $e;
        }

        Hash::auditar('certificacion_mensual', $res['id'], 'emitida', [
            'numero' => $res['numero'], 'cliente' => $clienteId, 'periodo' => $periodo, 'sha' => $sha,
            'limpiezas' => $datos['totales']['limpiezas'], 'desagotes' => $datos['totales']['desagotes'],
        ]);

        return ['id' => $res['id'], 'numero' => $res['numero'], 'numero_seq' => $res['seq'], 'sha' => $sha, 'datos' => $datos];
    }

    /** Anula, con motivo. El número NO se reutiliza y el mes queda libre para emitir otra. */
    public static function anular(int $id, string $motivo, ?int $usuarioId = null): void
    {
        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 3) throw new ErrorValidacion(['motivo' => 'Hace falta decir por qué se anula.']);
        $c = Db::una('SELECT id, numero, estado FROM certificacion_mensual WHERE id = :id', [':id' => $id]);
        if ($c === null) throw new ErrorNoEncontrado('No existe esa certificación.');
        if ($c['estado'] === 'anulada') return;

        $st = Db::q(
            "UPDATE certificacion_mensual
                SET estado = 'anulada', anulado_utc = :t, anulado_por = :u, anulado_motivo = :m, unico_activo = NULL
              WHERE id = :id AND estado = 'emitida'",
            [':t' => gmdate('Y-m-d H:i:s'), ':u' => $usuarioId, ':m' => mb_substr($motivo, 0, 255), ':id' => $id]
        );
        if ($st->rowCount() !== 1) return;   // otro la anuló recién
        Hash::auditar('certificacion_mensual', $id, 'anulada', ['numero' => $c['numero'], 'motivo' => $motivo]);
    }

    // ------------------------------------------------------------------
    // Lectura
    // ------------------------------------------------------------------

    public static function leer(int $id): array
    {
        $r = Db::una(
            'SELECT cm.*, cl.nombre AS cliente FROM certificacion_mensual cm JOIN cliente cl ON cl.id = cm.cliente_id WHERE cm.id = :id',
            [':id' => $id]
        );
        if ($r === null) throw new ErrorNoEncontrado('No existe esa certificación.');
        $intacto = hash_equals((string) $r['datos_sha'], hash('sha256', (string) $r['datos_json']));
        if (!$intacto) Log::error('certificacion_mensual_alterada', ['id' => (int) $r['id']]);
        return [
            'id'         => (int) $r['id'],
            'numero'     => (string) $r['numero'],
            'estado'     => (string) $r['estado'],
            'cliente_id' => (int) $r['cliente_id'],
            'cliente'    => (string) $r['cliente'],
            'periodo'    => (string) $r['periodo'],
            'limpiezas'  => (int) $r['limpiezas'],
            'desagotes'  => (int) $r['desagotes'],
            'datos'      => json_decode((string) $r['datos_json'], true) ?: [],
            'emisor'     => json_decode((string) $r['emisor_json'], true) ?: [],
            'emitido'    => $r['emitido_utc'],
            'anulado'    => $r['anulado_utc'],
            'motivo_anulacion' => $r['anulado_motivo'],
            'sha'        => (string) $r['datos_sha'],
            'intacto'    => $intacto,
        ];
    }

    /**
     * Una que se va a dibujar: si su contenido ya no es el que se emitió
     * (alguien tocó la base), no se muestra. Un papel que dice otra cosa que
     * lo firmado es peor que ninguno; la lista y el verificador la nombran.
     */
    private static function leerParaDibujar(int $id): array
    {
        $c = self::leer($id);
        if (!$c['intacto']) {
            throw new ErrorConflicto("La {$c['numero']} cambió en la base después de emitida: no se muestra. Avisá a CIAF.",
                'CERTIFICACION_ALTERADA');
        }
        return $c;
    }

    /**
     * Lo que no cierra en toda la base, para la verificación de Auditoría:
     * una certificación cuyo contenido no coincide con su huella, o una que
     * dice estar viva sin ocupar su mes (o al revés).
     *
     * @return list<array{codigo: string, detalle: string}>
     */
    public static function verificar(): array
    {
        $prob = [];
        foreach (Db::todas('SELECT id, numero, estado, unico_activo, datos_sha, SHA2(datos_json, 256) AS sha_actual
                              FROM certificacion_mensual ORDER BY id') as $c) {
            if (!hash_equals((string) $c['datos_sha'], (string) $c['sha_actual'])) {
                $prob[] = ['codigo' => 'ALTERADA', 'detalle' => "La {$c['numero']} cambió después de emitida: su huella no coincide."];
            }
            if (($c['estado'] === 'emitida') !== ($c['unico_activo'] !== null)) {
                $prob[] = ['codigo' => 'VIVA_INCONSISTENTE', 'detalle' => "La {$c['numero']} figura {$c['estado']} y su mes no lo refleja."];
            }
        }
        return $prob;
    }

    /** Las emitidas (y anuladas), sin el contenido: para listar. */
    public static function lista(?int $clienteId = null): array
    {
        return array_map(static fn($r) => [
            'id' => (int) $r['id'], 'numero' => (string) $r['numero'], 'estado' => (string) $r['estado'],
            'cliente_id' => (int) $r['cliente_id'], 'cliente' => (string) $r['cliente'], 'periodo' => (string) $r['periodo'],
            'mes' => self::nombreMes((string) $r['periodo']),
            'limpiezas' => (int) $r['limpiezas'], 'desagotes' => (int) $r['desagotes'],
            'emitido_utc' => $r['emitido_utc'], 'anulado_utc' => $r['anulado_utc'],
            'alterada' => (int) $r['alterada'] === 1,
        ], Db::todas(
            'SELECT cm.id, cm.numero, cm.estado, cm.cliente_id, cl.nombre AS cliente, cm.periodo, cm.limpiezas, cm.desagotes,
                    cm.emitido_utc, cm.anulado_utc, SHA2(cm.datos_json, 256) <> cm.datos_sha AS alterada
               FROM certificacion_mensual cm JOIN cliente cl ON cl.id = cm.cliente_id
              WHERE (:c1 IS NULL OR cm.cliente_id = :c2)
              ORDER BY cm.periodo DESC, cm.id DESC
              LIMIT 500',
            [':c1' => $clienteId, ':c2' => $clienteId]
        ));
    }

    // ------------------------------------------------------------------
    // Documento: HTML y PDF desde lo congelado (o la vista previa, marcada)
    // ------------------------------------------------------------------

    /** HTML de una emitida. */
    public static function html(int $id): string
    {
        $c = self::leerParaDibujar($id);
        return self::dibujarHtml($c['datos'], $c['emisor'], $c);
    }

    /** HTML de la vista previa, con la marca BORRADOR: no es un documento. */
    public static function htmlPrevia(int $clienteId, string $periodo): string
    {
        return self::dibujarHtml(self::armar($clienteId, $periodo), Formulario::emisor(), null);
    }

    private static function dibujarHtml(array $d, array $emisor, ?array $c): string
    {
        $e = static fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $n = static fn(int $x): string => $x === 0 ? '–' : number_format($x, 0, ',', '.');
        $fecha = static fn(string $f): string => substr($f, 8, 2) . '/' . substr($f, 5, 2) . '/' . substr($f, 0, 4);
        $titulo = $c === null ? 'BORRADOR' : $c['numero'];

        $resumen = '';
        foreach ($d['puntos'] as $p) {
            $resumen .= '<tr><td>' . $e($p['punto']) . '</td><td class="num">' . $n($p['limpiezas']) . '</td><td class="num">' .
                $n($p['banios']) . '</td><td class="num">' . $n($p['desagotes']) . '</td><td class="num">' . $n($p['litros']) .
                '</td><td class="num">' . $n($p['total']) . '</td></tr>';
        }
        $t = $d['totales'];
        $resumen .= '<tr class="total"><td>Total</td><td class="num">' . $n($t['limpiezas']) . '</td><td class="num">' . $n($t['banios']) .
            '</td><td class="num">' . $n($t['desagotes']) . '</td><td class="num">' . $n($t['litros']) . '</td><td class="num">' . $n($t['total']) . '</td></tr>';

        $obs = $d['observaciones'] === []
            ? '<p>Sin observaciones: cada servicio del mes tiene su remito y su disposición final.</p>'
            : '<ol class="cert-obs">' . implode('', array_map(static fn($o) => '<li>' . $e($o) . '</li>', $d['observaciones'])) . '</ol>';

        $renglon = static fn(string $r): string => '<div class="cert-renglon"><span>' . $e($r) . '</span><i></i></div>';
        $parte = static fn(string $quien): string => '<div class="cert-parte"><h3>' . $e($quien) . '</h3>' .
            $renglon('Firma') . $renglon('Aclaración') . $renglon('Fecha') . '</div>';
        $firmas = '<div class="cert-firmas">' . $parte('Por ' . ($emisor['razon_social'] ?? 'el prestador')) .
            $parte('Por ' . $d['cliente']['nombre']) . '</div>';

        $detalle = '';
        foreach ($d['detalle'] as $x) {
            $cuanto = $x['actividad'] === 'desagote'
                ? number_format((int) $x['litros'], 0, ',', '.') . ' L'
                : ($x['cantidad'] === null ? '' : $x['cantidad'] . ((int) $x['cantidad'] === 1 ? ' baño' : ' baños'));
            $detalle .= '<tr' . ($x['realizado'] ? '' : ' class="no-realizado"') . '><td class="nw">' . $e($fecha($x['fecha'])) . '</td><td>' .
                $e($x['punto']) . '</td><td>' . ($x['actividad'] === 'desagote' ? 'Desagote' : 'Limpieza') . '</td><td>' . $e($cuanto) .
                ($x['detalle'] !== null ? '<div class="cert-chico">' . $e($x['detalle']) . '</div>' : '') . '</td><td class="nw">' .
                $e($x['remito'] ?? '—') . '</td><td>' . $e($x['disposicion'] ?? '—') . '</td><td>' . $e($x['operador']) . '</td><td>' .
                ($x['realizado'] ? 'Realizado' : 'No realizado' . ($x['motivo'] !== null ? '<div class="cert-chico">' . $e($x['motivo']) . '</div>' : '')) .
                '</td></tr>';
        }
        if ($detalle === '') $detalle = '<tr><td colspan="8">No hay servicios registrados en el mes.</td></tr>';

        $anulacion = $c !== null && $c['anulado'] !== null
            ? '<section class="bloque anulacion"><h2>Anulación</h2><p>' . $e($c['motivo_anulacion'] ?? '') .
              '</p><p class="pie-nota">Anulada el ' . $e(Documento::fechaHora($c['anulado'])) . '. El número NO se reutiliza.</p></section>'
            : '';
        $marca = $c === null ? '<div class="marca">BORRADOR</div>' : ($c['estado'] === 'anulada' ? '<div class="marca">ANULADA</div>' : '');
        $pie = $c === null
            ? 'Vista previa armada el ' . $e($fecha($d['al'])) . ' con lo registrado hasta ese día. No es un documento: se emite desde la oficina.'
            : 'Huella del contenido: <code>' . $e(substr($c['sha'], 0, 32)) . '</code> · Emitida ' . $e(Documento::fechaHora($c['emitido']));
        $css = Documento::css() . self::css();
        $logo = Documento::logo();
        $periodo = $e($fecha($d['desde']) . ' al ' . $fecha($d['hasta']));
        $mes = $e(self::mayuscula($d['mes']));

        return <<<HTML
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Certificación {$e($titulo)} · {$e($d['cliente']['nombre'])} · {$e($d['mes'])}</title>
<style>{$css}</style>
</head>
<body>
<article class="hoja" data-estado="{$e($c['estado'] ?? 'borrador')}">
  <header class="cabeza">
    <div>
      {$logo}
      <p class="emisor">{$e($emisor['razon_social'] ?? '')}</p>
      <p class="emisor-dato">CUIT {$e($emisor['cuit'] ?? '')} · {$e($emisor['domicilio'] ?? '')}</p>
    </div>
    <div class="identificacion">
      <p class="tipo">Certificación de servicios</p>
      <p class="numero">{$e($titulo)}</p>
      <p class="version">{$mes}</p>
    </div>
  </header>

  <section class="bloque"><h2>Cliente y período</h2><table class="campos">
    <tr><th>Cliente</th><td>{$e($d['cliente']['nombre'])}</td></tr>
    <tr><th>Mes certificado</th><td>{$mes}</td></tr>
    <tr><th>Período</th><td>{$periodo}</td></tr>
  </table></section>

  <section class="bloque"><h2>Resumen por punto de servicio</h2>
    <table class="cert-tabla">
      <thead><tr><th>Punto</th><th class="num">Limpiezas</th><th class="num">Baños</th><th class="num">Desagotes</th><th class="num">Litros</th><th class="num">Total</th></tr></thead>
      <tbody>{$resumen}</tbody>
    </table>
    <p class="pie-nota">Una limpieza es la visita a un punto en un día, con los baños que se atendieron; un desagote, la de la camioneta atmosférica. Lo no realizado no se cuenta.</p>
  </section>

  <section class="bloque"><h2>Observaciones</h2>{$obs}</section>

  <section class="bloque"><h2>Conformidad</h2>{$firmas}</section>

  <section class="bloque"><h2>Detalle de servicios del mes</h2>
    <table class="cert-tabla cert-detalle">
      <thead><tr><th>Fecha</th><th>Punto</th><th>Actividad</th><th>Cantidad</th><th>Remito</th><th>Disp. final</th><th>Operador</th><th>Estado</th></tr></thead>
      <tbody>{$detalle}</tbody>
    </table>
  </section>
  {$anulacion}

  <footer class="pie">
    <p class="pie-nota">{$pie}</p>
  </footer>
</article>
{$marca}
</body>
</html>

HTML;
    }

    /** PDF de una emitida. */
    public static function pdf(int $id): string
    {
        $c = self::leerParaDibujar($id);
        return self::dibujarPdf($c['datos'], $c['emisor'], $c);
    }

    /** PDF de la vista previa, marcado BORRADOR. */
    public static function pdfPrevia(int $clienteId, string $periodo): string
    {
        return self::dibujarPdf(self::armar($clienteId, $periodo), Formulario::emisor(), null);
    }

    private static function dibujarPdf(array $d, array $emisor, ?array $c): string
    {
        $n = static fn(int $x): string => $x === 0 ? '–' : number_format($x, 0, ',', '.');
        $fecha = static fn(string $f): string => substr($f, 8, 2) . '/' . substr($f, 5, 2) . '/' . substr($f, 0, 4);
        $seccion = static function (Pdf $pdf, string $titulo): void {
            $pdf->espacio(6);
            $pdf->texto(mb_strtoupper($titulo, 'UTF-8'), 9, true);
            $pdf->linea(0.4);
        };

        $pdf = new Pdf();
        $pdf->grafico(26, 26, Documento::cuboPdf(26));
        $pdf->texto((string) ($emisor['razon_social'] ?? ''), 15, true);
        $pdf->texto('CUIT ' . ($emisor['cuit'] ?? '') . '  ' . ($emisor['domicilio'] ?? ''), 9);
        $pdf->textoDerecha('Certificación de servicios', 10);
        $pdf->textoDerecha($c === null ? 'BORRADOR' : $c['numero'], 17, true);
        $pdf->textoDerecha(self::mayuscula($d['mes']), 9);
        $pdf->linea(1.2, Documento::VERDE_PDF);
        if ($c !== null && $c['estado'] === 'anulada') {
            $pdf->espacio(4);
            $pdf->texto('ANULADA', 14, true);
        }

        $seccion($pdf, 'Cliente y período');
        $pdf->fila('Cliente', (string) $d['cliente']['nombre']);
        $pdf->fila('Mes certificado', self::mayuscula($d['mes']));
        $pdf->fila('Período', $fecha($d['desde']) . ' al ' . $fecha($d['hasta']));

        $seccion($pdf, 'Resumen por punto de servicio');
        $filas = array_map(static fn($p) => ['celdas' => [$p['punto'], $n($p['limpiezas']), $n($p['banios']), $n($p['desagotes']), $n($p['litros']), $n($p['total'])]], $d['puntos']);
        $t = $d['totales'];
        $filas[] = ['celdas' => ['TOTAL', $n($t['limpiezas']), $n($t['banios']), $n($t['desagotes']), $n($t['litros']), $n($t['total'])], 'negrita' => true];
        $pdf->tabla([
            ['titulo' => 'Punto', 'ancho' => 0.40],
            ['titulo' => 'Limpiezas', 'ancho' => 0.12, 'derecha' => true],
            ['titulo' => 'Baños', 'ancho' => 0.12, 'derecha' => true],
            ['titulo' => 'Desagotes', 'ancho' => 0.12, 'derecha' => true],
            ['titulo' => 'Litros', 'ancho' => 0.12, 'derecha' => true],
            ['titulo' => 'Total', 'ancho' => 0.12, 'derecha' => true],
        ], $filas, 9);

        $seccion($pdf, 'Observaciones');
        if ($d['observaciones'] === []) {
            $pdf->parrafo('Sin observaciones: cada servicio del mes tiene su remito y su disposición final.', 9);
        }
        foreach ($d['observaciones'] as $i => $o) $pdf->parrafo(($i + 1) . '. ' . $o, 9);

        $seccion($pdf, 'Conformidad');
        $pdf->firmas(['Por ' . ($emisor['razon_social'] ?? 'el prestador'), 'Por ' . $d['cliente']['nombre']]);

        $seccion($pdf, 'Detalle de servicios del mes');
        $pdf->tabla([
            ['titulo' => 'Fecha', 'ancho' => 0.10],
            ['titulo' => 'Punto', 'ancho' => 0.19],
            ['titulo' => 'Actividad', 'ancho' => 0.10],
            ['titulo' => 'Cantidad', 'ancho' => 0.15],
            ['titulo' => 'Remito', 'ancho' => 0.12],
            ['titulo' => 'Disp. final', 'ancho' => 0.10],
            ['titulo' => 'Operador', 'ancho' => 0.13],
            ['titulo' => 'Estado', 'ancho' => 0.11],
        ], array_map(static function ($x) use ($fecha): array {
            $cuanto = $x['actividad'] === 'desagote'
                ? number_format((int) $x['litros'], 0, ',', '.') . ' L'
                : ($x['cantidad'] === null ? '' : $x['cantidad'] . ((int) $x['cantidad'] === 1 ? ' baño' : ' baños'));
            return ['celdas' => [
                $fecha($x['fecha']), $x['punto'], $x['actividad'] === 'desagote' ? 'Desagote' : 'Limpieza',
                $cuanto . ($x['detalle'] !== null ? ' · ' . $x['detalle'] : ''),
                $x['remito'] ?? '—', $x['disposicion'] ?? '—', $x['operador'],
                $x['realizado'] ? 'Realizado' : 'No realizado' . ($x['motivo'] !== null ? ': ' . $x['motivo'] : ''),
            ]];
        }, $d['detalle']), 7.5);
        if ($d['detalle'] === []) $pdf->texto('No hay servicios registrados en el mes.', 9);

        if ($c !== null && $c['anulado'] !== null) {
            $seccion($pdf, 'Anulación');
            $pdf->fila('Motivo', (string) ($c['motivo_anulacion'] ?? ''));
            $pdf->fila('Fecha', Documento::fechaHora($c['anulado']));
        }

        $pdf->espacio(10);
        $pdf->linea(0.4);
        $pdf->texto($c === null
            ? 'Vista previa del ' . $fecha($d['al']) . '. No es un documento: se emite desde la oficina.'
            : 'Huella del contenido: ' . substr($c['sha'], 0, 32) . '   Emitida ' . Documento::fechaHora($c['emitido']), 8);
        return $pdf->salida();
    }

    private static function css(): string
    {
        return <<<'CSS'
table.cert-tabla { width: 100%; border-collapse: collapse; font-size: 9.5pt; }
table.cert-tabla th, table.cert-tabla td { text-align: left; padding: .12cm .2cm .12cm 0; border-bottom: 1px solid #ddd8cd; vertical-align: top; }
table.cert-tabla th { font-size: 8.5pt; color: #4a5852; font-weight: 600; }
table.cert-tabla .num { text-align: right; font-variant-numeric: tabular-nums; }
table.cert-tabla tr.total td { font-weight: 700; border-top: 1px solid #17201b; }
table.cert-detalle { font-size: 8.5pt; }
table.cert-detalle tr.no-realizado td { color: #8c241c; }
table.cert-detalle td.nw { white-space: nowrap; }
.cert-chico { font-size: 8pt; color: #4a5852; margin-top: .03cm; }
ol.cert-obs { margin: 0; padding-left: .6cm; }
ol.cert-obs li { margin-bottom: .12cm; }
.cert-firmas { display: grid; grid-template-columns: 1fr 1fr; gap: 1.2cm; }
.cert-parte h3 { font-size: 10pt; margin: 0 0 .2cm; }
.cert-renglon { display: flex; align-items: flex-end; gap: .2cm; height: 1cm; font-size: 9pt; }
.cert-renglon span { flex: 0 0 2.2cm; color: #4a5852; }
.cert-renglon i { flex: 1; border-bottom: 1px solid #17201b; }
CSS;
    }
}
