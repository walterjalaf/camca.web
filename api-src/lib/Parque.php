<?php
declare(strict_types=1);
if (!defined('CAMCA_BOOT')) { http_response_code(404); exit; }

/**
 * Parque de baños por punto. Fase 6, paso FC.6 (supuesto S39).
 *
 * Se guardan MOVIMIENTOS (0043): cada entrega y cada retiro, con su día de
 * Argentina y cuántos baños suma o saca. El total de un punto un día sale de
 * ellos, así que dos renglones nunca se superponen. Los dos extremos cuentan,
 * como en la app de Juli («se cobra hasta ese día inclusive»):
 *
 *   total(d) = entregas con fecha <= d − retiros con fecha < d
 *
 * LA REGLA QUE CUIDA LA PLATA. Al cierre de cada día, lo entregado menos lo
 * retirado nunca es negativo: entregas con fecha <= d − retiros con fecha <= d
 * >= 0. No alcanza con total(d) >= 0: con eso pasaba un retiro fechado antes
 * de la entrega que lo «tapaba», y esos baños no se cobraban nunca.
 *
 * LA FORMA DE CADA ESCRITURA (no cambiarla sin leer esto). Lo que hace falta
 * para saber qué bloquear (el cliente del punto) se busca ANTES de abrir la
 * transacción. Adentro, lo primero es Cobro::bloquear (la fila del cliente) y
 * después la del punto; recién ahí se leen los movimientos. Una lectura antes
 * de esos bloqueos fijaría la foto de la base (REPEATABLE READ) y dos retiros
 * a la vez pasarían los dos. Si mientras tanto el punto cambió de cliente (una
 * fusión), se vuelve a empezar con el cliente nuevo.
 *
 * Fechas: hechos, no planes: desde dos años atrás hasta hoy. «Hoy» es el día
 * de Argentina; las funciones que lo usan lo reciben (?string $hoy) para
 * probarlas en cualquier fecha, y la ruta HTTP nunca lo toma del pedido.
 */
final class Parque
{
    public const TIPOS = ['entrega' => 'entrega', 'retiro' => 'retiro'];
    public const CANTIDAD_MAX = 500;
    public const DIAS_ATRAS = 730;
    /** Quien cargó un movimiento lo corrige o lo anula en estas horas; administración, siempre. */
    public const HORAS_CORRECCION = 24;
    /** Lo que se confirma antes de guardar: un movimiento igual ya cargado, un mes que factura otra app. */
    public const AVISOS = ['repetido', 'externo'];

    public static function hoy(?int $ahora = null): string
    {
        return gmdate('Y-m-d', ($ahora ?? time()) - 3 * 3600);
    }

    // ------------------------------------------------------------------
    // Las cuentas, sin base de datos
    // ------------------------------------------------------------------

    /** Días desde 1970: la cuenta de días no depende de ningún huso. */
    private static function n(string $fecha): int
    {
        return intdiv((int) strtotime($fecha . ' 00:00:00 UTC'), 86400);
    }

    private static function f(int $dia): string
    {
        return gmdate('Y-m-d', $dia * 86400);
    }

    /** 2026-10-09 → «09/10». */
    public static function dm(string $fecha): string
    {
        return substr($fecha, 8, 2) . '/' . substr($fecha, 5, 2);
    }

    /** Desde qué día cuenta un movimiento: la entrega, desde su día; el retiro, desde el siguiente. */
    public static function efectiva(string $tipo, string $fecha): string
    {
        return $tipo === 'entrega' ? $fecha : self::f(self::n($fecha) + 1);
    }

    /** Lo que la oficina puede cargar: [hace dos años, hoy]. */
    public static function ventana(string $hoy): array
    {
        return [self::f(self::n($hoy) - self::DIAS_ATRAS), $hoy];
    }

    /**
     * El primer día en que se retira lo que no está, o null.
     *
     * @param list<array{tipo:string, fecha:string, cantidad:int|string}> $movs los vigentes
     * @return array{fecha:string, habia:int, retiro:int}|null
     */
    public static function faltante(array $movs): ?array
    {
        $porDia = [];
        foreach ($movs as $m) {
            $porDia[(string) $m['fecha']][(string) $m['tipo']] = ($porDia[(string) $m['fecha']][(string) $m['tipo']] ?? 0) + (int) $m['cantidad'];
        }
        ksort($porDia);
        $saldo = 0;
        foreach ($porDia as $fecha => $x) {
            $habia = $saldo + ($x['entrega'] ?? 0);
            $saldo = $habia - ($x['retiro'] ?? 0);
            if ($saldo < 0) return ['fecha' => (string) $fecha, 'habia' => $habia, 'retiro' => (int) $x['retiro']];
        }
        return null;
    }

    /**
     * Los tramos del parque de un punto: [['desde', 'hasta' (null: sigue), 'cantidad'], …].
     * Sólo los días con baños; dos tramos vecinos tienen cantidades distintas.
     */
    public static function tramos(array $movs): array
    {
        $cambios = [];
        foreach ($movs as $m) {
            $dia = self::n(self::efectiva((string) $m['tipo'], (string) $m['fecha']));
            $cambios[$dia] = ($cambios[$dia] ?? 0) + ($m['tipo'] === 'entrega' ? 1 : -1) * (int) $m['cantidad'];
        }
        ksort($cambios);
        $tramos = [];
        $total = 0;
        $desde = 0;
        foreach ($cambios as $dia => $delta) {
            if ($delta === 0) continue;
            if ($total > 0) $tramos[] = ['desde' => self::f($desde), 'hasta' => self::f($dia - 1), 'cantidad' => $total];
            $total += $delta;
            $desde = $dia;
        }
        if ($total > 0) $tramos[] = ['desde' => self::f($desde), 'hasta' => null, 'cantidad' => $total];
        return $tramos;
    }

    /** Los baños de cada día entre dos fechas: [AAAA-MM-DD => baños]. */
    public static function porDia(array $tramos, string $desde, string $hasta): array
    {
        $ini = self::n($desde);
        $fin = self::n($hasta);
        $dias = [];
        for ($d = $ini; $d <= $fin; $d++) $dias[self::f($d)] = 0;
        foreach ($tramos as $t) {
            $a = max($ini, self::n($t['desde']));
            $b = min($fin, $t['hasta'] === null ? $fin : self::n($t['hasta']));
            for ($d = $a; $d <= $b; $d++) $dias[self::f($d)] += (int) $t['cantidad'];
        }
        return $dias;
    }

    /** Los tramos que tocan un período, recortados a él, con sus días y sus baño-días. */
    public static function recortar(array $tramos, string $desde, string $hasta): array
    {
        $r = [];
        foreach ($tramos as $t) {
            $a = max(self::n($desde), self::n($t['desde']));
            $b = min(self::n($hasta), $t['hasta'] === null ? self::n($hasta) : self::n($t['hasta']));
            if ($b < $a) continue;
            $r[] = ['desde' => self::f($a), 'hasta' => self::f($b), 'cantidad' => (int) $t['cantidad'],
                    'dias' => $b - $a + 1, 'bano_dias' => ($b - $a + 1) * (int) $t['cantidad']];
        }
        return $r;
    }

    // ------------------------------------------------------------------
    // Lecturas
    // ------------------------------------------------------------------

    /** Los movimientos de unos puntos, vigentes y anulados, en el orden en que cuentan. */
    public static function movimientos(array $sitioIds): array
    {
        if ($sitioIds === []) return [];
        $marcas = implode(',', array_fill(0, count($sitioIds), '?'));
        return Db::todas(
            "SELECT m.*, uc.nombre AS creado_por_nombre, ua.nombre AS anulado_por_nombre
               FROM parque_movimiento m
               LEFT JOIN usuario uc ON uc.id = m.creado_por
               LEFT JOIN usuario ua ON ua.id = m.anulado_por
              WHERE m.sitio_id IN ($marcas)
              ORDER BY m.fecha, m.tipo, m.id",
            array_values(array_map('intval', $sitioIds))
        );
    }

    /**
     * Los baño-días de un cliente en un mes, en forma canónica: los puntos con
     * baños ese mes (también los dados de baja), por sitio_id, cada día con su
     * total, y la suma. Es lo que la certificación con importes congela y
     * valoriza (FC.11, FC.12): enteros, sin ids de movimientos, para que una
     * corrección que deja lo mismo no la deje «desactualizada».
     */
    public static function banoDias(int $clienteId, string $mes): array
    {
        [$desde, $hasta] = CertificacionMensual::rango($mes);
        $sitios = Db::todas('SELECT id, nombre, activo FROM sitio WHERE cliente_id = :c ORDER BY id', [':c' => $clienteId]);
        $vigentes = [];
        foreach (self::movimientos(array_column($sitios, 'id')) as $m) {
            if ($m['estado'] === 'vigente') $vigentes[(int) $m['sitio_id']][] = $m;
        }
        $porDia = self::porDia([], $desde, $hasta);
        $puntos = [];
        $total = 0;
        foreach ($sitios as $s) {
            $tramos = self::tramos($vigentes[(int) $s['id']] ?? []);
            $dias = self::porDia($tramos, $desde, $hasta);
            $suma = array_sum($dias);
            if ($suma === 0) continue;
            foreach ($dias as $d => $nb) $porDia[$d] += $nb;
            $total += $suma;
            $puntos[] = ['sitio_id' => (int) $s['id'], 'nombre' => (string) $s['nombre'], 'activo' => (int) $s['activo'] === 1,
                         'por_dia' => $dias, 'tramos' => self::recortar($tramos, $desde, $hasta), 'bano_dias' => $suma];
        }
        return ['mes' => $mes, 'desde' => $desde, 'hasta' => $hasta, 'dias' => count($porDia),
                'puntos' => $puntos, 'por_dia' => $porDia, 'bano_dias' => $total];
    }

    /**
     * El saldo de un punto al cierre de un día y cuántos movimientos vigentes
     * tiene después: un punto se da de baja sólo sin baños desde mañana.
     */
    public static function alCierre(int $sitioId, string $hoy): array
    {
        $x = Db::una(
            "SELECT COALESCE(SUM(CASE WHEN fecha <= :h1 THEN IF(tipo = 'entrega', cantidad, -cantidad) END), 0) AS saldo,
                    COALESCE(SUM(fecha > :h2), 0) AS despues
               FROM parque_movimiento WHERE sitio_id = :s AND estado = 'vigente'",
            [':h1' => $hoy, ':h2' => $hoy, ':s' => $sitioId]
        );
        return ['saldo' => (int) ($x['saldo'] ?? 0), 'despues' => (int) ($x['despues'] ?? 0)];
    }

    /**
     * Lo que muestra la tarjeta «Parque de baños» de Campañas: por punto, los
     * baños de hoy y de mañana, los del mes con sus tramos y baño-días, y el
     * control contra lo atendido (contado como la certificación mensual) y
     * contra el inventario numerado. Los controles avisan, nunca bloquean.
     */
    public static function estado(int $clienteId, string $mes, ?int $usuarioId, bool $esAdmin, ?string $hoy = null): array
    {
        $hoy ??= self::hoy();
        [$desde, $hasta] = CertificacionMensual::rango($mes);
        $c = Db::una('SELECT id, nombre, activo, registro_por_unidad FROM cliente WHERE id = :c', [':c' => $clienteId]);
        if ($c === null) throw new ErrorNoEncontrado('No existe ese cliente.');
        $manana = self::f(self::n($hoy) + 1);

        $sitios = Db::todas('SELECT id, nombre, activo FROM sitio WHERE cliente_id = :c ORDER BY nombre', [':c' => $clienteId]);
        $ids = array_map('intval', array_column($sitios, 'id'));
        $vigentes = [];
        $delMes = [];
        foreach (self::movimientos($ids) as $m) {
            if ($m['estado'] === 'vigente') $vigentes[(int) $m['sitio_id']][] = $m;
            if ($m['fecha'] >= $desde && $m['fecha'] <= $hasta) $delMes[] = $m;
        }

        // Lo atendido, por punto y por día, con las mismas reglas que la
        // certificación mensual (lo anulado, lo tardío y lo reprogramado no
        // cuentan; sin «baño por baño», la cantidad de la parada).
        $atendidos = [];
        foreach (CertificacionMensual::armar($clienteId, $mes, $hoy)['detalle'] as $d) {
            if (!$d['realizado'] || $d['actividad'] !== 'limpieza') continue;
            $atendidos[$d['sitio_id']][$d['fecha']] = ($atendidos[$d['sitio_id']][$d['fecha']] ?? 0) + (int) $d['cantidad'];
        }
        $inventario = [];
        if ($ids !== []) {
            $marcas = implode(',', array_fill(0, count($ids), '?'));
            foreach (Db::todas("SELECT sitio_id, identificador FROM activo WHERE tipo = 'bano' AND estado <> 'baja' AND sitio_id IN ($marcas)
                                 ORDER BY identificador", $ids) as $a) {
                $inventario[(int) $a['sitio_id']][] = (string) $a['identificador'];
            }
        }

        $puntos = [];
        $nombres = [];
        foreach ($sitios as $s) {
            $id = (int) $s['id'];
            $nombres[$id] = (string) $s['nombre'];
            $tramos = self::tramos($vigentes[$id] ?? []);
            $dias = self::porDia($tramos, $desde, $hasta);
            $hoyN = self::porDia($tramos, $hoy, $hoy)[$hoy];
            $mananaN = self::porDia($tramos, $manana, $manana)[$manana];
            $inv = $inventario[$id] ?? [];
            $conMovimientos = array_filter($delMes, static fn($m) => (int) $m['sitio_id'] === $id) !== [];
            // Un punto de baja se muestra si tuvo parque, movimientos o limpiezas en el mes:
            // las limpiezas sin parque son justo el parque que nadie cargó.
            if ((int) $s['activo'] !== 1 && array_sum($dias) === 0 && $hoyN === 0 && !$conMovimientos && empty($atendidos[$id])) continue;

            $avisos = [];
            $mas = [];
            $sinParque = [];
            foreach ($atendidos[$id] ?? [] as $fecha => $nAt) {
                $p = $dias[$fecha] ?? 0;
                if ($p === 0) $sinParque[] = self::dm($fecha);
                elseif ($nAt > $p) $mas[] = self::dm($fecha) . " ($nAt de $p)";
            }
            if ($mas !== []) {
                $avisos[] = 'Se atendieron más baños que los del parque: ' . self::lista($mas) . '. ¿Falta cargar una entrega?';
            }
            if ($sinParque !== []) {
                $avisos[] = 'Se limpió con el parque en 0: ' . self::lista($sinParque) . '.';
            }
            // Sólo si el cliente usa el inventario numerado en algún punto: si no, el aviso
            // saldría en todos y nadie lo leería (como en Los Azules sin inventario cargado).
            if ($inventario !== [] && ($inv !== [] || $hoyN > 0) && count($inv) !== $hoyN) {
                $avisos[] = 'El inventario tiene ' . (count($inv) === 1 ? '1 baño numerado' : count($inv) . ' baños numerados') . ' en este punto' .
                    ($inv !== [] ? ' (' . implode(', ', array_slice($inv, 0, 8)) . (count($inv) > 8 ? '…' : '') . ')' : '') .
                    " y el parque dice $hoyN.";
            }
            $puntos[] = [
                'sitio_id'  => $id,
                'nombre'    => (string) $s['nombre'],
                'activo'    => (int) $s['activo'] === 1,
                'hoy'       => $hoyN,
                'manana'    => $mananaN,
                'bano_dias' => array_sum($dias),
                'tramos'    => self::recortar($tramos, $desde, $hasta),
                // Los vigentes: la pantalla dice cómo queda el punto antes de guardar, con la misma regla.
                'movs'      => array_map(static fn($m) => ['id' => (int) $m['id'], 'tipo' => (string) $m['tipo'],
                                                           'fecha' => (string) $m['fecha'], 'cantidad' => (int) $m['cantidad']], $vigentes[$id] ?? []),
                'limpiezas' => array_sum($atendidos[$id] ?? []),
                'inventario' => count($inv),
                'avisos'    => $avisos,
            ];
        }

        $movimientos = [];
        usort($delMes, static fn($a, $b) => [$b['fecha'], (int) $b['id']] <=> [$a['fecha'], (int) $a['id']]);
        foreach ($delMes as $m) {
            $movimientos[] = self::publico($m, $nombres[(int) $m['sitio_id']] ?? '') +
                ['puede_corregir' => $m['estado'] === 'vigente' && self::puedeCorregir($m, $usuarioId, $esAdmin)];
        }
        $modo = Cobro::modoEn(Cobro::historia($clienteId), $mes);
        $nombreMes = CertificacionMensual::nombreMes($mes);
        return [
            'cliente'     => ['id' => (int) $c['id'], 'nombre' => (string) $c['nombre'], 'activo' => (int) $c['activo'] === 1,
                              'registro_por_unidad' => (int) $c['registro_por_unidad'] === 1],
            'mes'         => $mes,
            'mes_nombre'  => $nombreMes,
            'desde'       => $desde,
            'hasta'       => $hasta,
            'hoy'         => $hoy,
            'ventana'     => self::ventana($hoy),
            'modo'        => $modo,
            'modo_texto'  => match ($modo) {
                'abono'   => "En $nombreMes a «{$c['nombre']}» se le cobra por abono: este parque se cobra por baño-día.",
                'externo' => "$nombreMes lo factura la app anterior (externo): este parque no se cobra desde acá.",
                default   => "En $nombreMes a «{$c['nombre']}» se le cobra por visita: el parque es informativo, no se cobra.",
            },
            'puntos'      => $puntos,
            'totales'     => ['hoy' => array_sum(array_column($puntos, 'hoy')), 'bano_dias' => array_sum(array_column($puntos, 'bano_dias'))],
            'movimientos' => $movimientos,
            'para_cargar' => array_values(array_map(static fn($s) => ['id' => (int) $s['id'], 'nombre' => (string) $s['nombre']],
                                 array_filter($sitios, static fn($s) => (int) $s['activo'] === 1))),
        ];
    }

    /** «03/10, 05/10 y 2 días más» */
    private static function lista(array $xs): string
    {
        $primeros = array_slice($xs, 0, 4);
        $resto = count($xs) - count($primeros);
        return implode(', ', $primeros) . ($resto > 0 ? ' y ' . ($resto === 1 ? '1 día más' : "$resto días más") : '');
    }

    private static function publico(array $m, string $punto): array
    {
        return [
            'id'           => (int) $m['id'],
            'uuid'         => (string) $m['uuid'],
            'sitio_id'     => (int) $m['sitio_id'],
            'punto'        => $punto,
            'tipo'         => (string) $m['tipo'],
            'fecha'        => (string) $m['fecha'],
            'cantidad'     => (int) $m['cantidad'],
            'desactivado'  => (int) $m['desactivado'] === 1,
            'nota'         => $m['nota'],
            'origen'       => (string) $m['origen'],
            'estado'       => (string) $m['estado'],
            'reemplaza_id' => $m['reemplaza_id'] === null ? null : (int) $m['reemplaza_id'],
            'creado_por'   => $m['creado_por_nombre'] ?? null,
            'creado_utc'   => (string) $m['creado_utc'],
            'anulado_por'  => $m['anulado_por_nombre'] ?? null,
            'anulado_utc'  => $m['anulado_utc'],
            'motivo'       => $m['motivo_anulacion'],
        ];
    }

    /** Administración, siempre; quien lo cargó, en las primeras HORAS_CORRECCION. */
    private static function puedeCorregir(array $m, ?int $usuarioId, bool $esAdmin): bool
    {
        if ($esAdmin) return true;
        return $usuarioId !== null && (int) ($m['creado_por'] ?? 0) === $usuarioId
            && strtotime($m['creado_utc'] . ' UTC') >= time() - self::HORAS_CORRECCION * 3600;
    }

    // ------------------------------------------------------------------
    // Escrituras
    // ------------------------------------------------------------------

    /**
     * Una entrega o un retiro. Con reemplaza_id y motivo, CORRIGE: anula ese
     * movimiento y carga éste en la misma transacción (la regla se mira sobre
     * el resultado, así una corrección nunca queda a medias). $confirmado: los
     * avisos que la persona ya vio y aceptó (AVISOS).
     */
    public static function registrar(array $d, ?int $usuarioId, bool $esAdmin, ?string $hoy = null): array
    {
        $hoy ??= self::hoy();
        $v = new Validar($d);
        $uuid = $v->uuid('uuid');
        $sitioId = $v->entero('sitio_id', 1, PHP_INT_MAX);
        $tipo = $v->enum('tipo', array_keys(self::TIPOS));
        $fecha = $v->texto('fecha', 10, 10);
        $nota = $v->texto('nota', 1, 255, false);
        $reemplaza = $v->entero('reemplaza_id', 1, PHP_INT_MAX, false);
        $motivo = $v->texto('motivo', 1, 255, false);
        $v->fin();

        // Un número de baños es un entero: 2.5 o «1e2» no se redondean en silencio.
        $crudo = $d['cantidad'] ?? null;
        $cantidad = is_int($crudo) ? $crudo : (is_string($crudo) && preg_match('/^\d{1,3}$/', $crudo) ? (int) $crudo : null);
        if ($cantidad === null || $cantidad < 1 || $cantidad > self::CANTIDAD_MAX) {
            throw new ErrorValidacion(['cantidad' => 'Cuántos baños: un número entero de 1 a ' . self::CANTIDAD_MAX . '.']);
        }
        $fecha = Tarifa::fechaValida($fecha, 'fecha');
        [$min, $max] = self::ventana($hoy);
        if ($fecha < $min || $fecha > $max) {
            throw new ErrorValidacion(['fecha' => 'El día va del ' . date('d/m/Y', strtotime($min)) . ' a hoy: se cargan entregas y retiros que ya pasaron.']);
        }
        $desactivado = $d['desactivado'] ?? false;
        if (!is_bool($desactivado)) throw new ErrorValidacion(['desactivado' => 'Sí o no.']);
        if ($desactivado && $tipo !== 'retiro') throw new ErrorValidacion(['desactivado' => 'Sólo un retiro puede ser un baño desactivado en el lugar.']);
        $confirmado = $d['confirmado'] ?? [];
        if (!is_array($confirmado) || array_filter($confirmado, static fn($x) => !is_string($x)) !== [] || array_diff($confirmado, self::AVISOS) !== []) {
            throw new ErrorValidacion(['confirmado' => 'Avisos confirmados: ' . implode(', ', self::AVISOS) . '.']);
        }
        if ($reemplaza !== null && mb_strlen(trim((string) $motivo)) < 3) {
            throw new ErrorValidacion(['motivo' => 'Para corregir hace falta decir por qué.']);
        }

        $alta = ['uuid' => (string) $uuid, 'tipo' => (string) $tipo, 'fecha' => $fecha, 'cantidad' => $cantidad,
                 'desactivado' => $desactivado ? 1 : 0, 'nota' => $nota === null ? null : trim($nota)];
        return self::escribir((int) $sitioId, $alta, $reemplaza, $reemplaza === null ? null : trim((string) $motivo),
                              $usuarioId, $esAdmin, $confirmado, $hoy);
    }

    /** Anular un movimiento con el motivo: deja de contar, y queda a la vista con quién y cuándo. */
    public static function anular(int $id, string $motivo, ?int $usuarioId, bool $esAdmin, ?string $hoy = null): array
    {
        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 3 || mb_strlen($motivo) > 255) throw new ErrorValidacion(['motivo' => 'Hace falta decir por qué se anula (de 3 a 255 letras).']);
        $sitio = Db::col('SELECT sitio_id FROM parque_movimiento WHERE id = :i', [':i' => $id]);
        if ($sitio === null) throw new ErrorNoEncontrado('No existe ese movimiento.');
        return self::escribir((int) $sitio, null, $id, $motivo, $usuarioId, $esAdmin, [], $hoy ?? self::hoy());
    }

    /**
     * La única escritura del parque: un alta, una anulación o las dos (corregir),
     * con los bloqueos en su orden y la regla mirada sobre el resultado.
     */
    private static function escribir(int $sitioId, ?array $alta, ?int $anularId, ?string $motivo, ?int $usuarioId,
                                     bool $esAdmin, array $confirmado, string $hoy, int $intento = 1): array
    {
        // Fuera de la transacción: qué cliente bloquear.
        $s = Db::una('SELECT cliente_id FROM sitio WHERE id = :s', [':s' => $sitioId]);
        if ($s === null) throw new ErrorNoEncontrado('No existe ese punto.');
        if ($s['cliente_id'] === null) {
            throw new ErrorConflicto('Ese punto no es de ningún cliente: el parque va en los puntos de un cliente.', 'PUNTO_SIN_CLIENTE');
        }
        $clienteId = (int) $s['cliente_id'];
        try {
            return Db::txReintentable(static function () use ($sitioId, $clienteId, $alta, $anularId, $motivo, $usuarioId, $esAdmin, $confirmado, $hoy): array {
                $c = Cobro::bloquear($clienteId);
                $s = Db::una('SELECT id, nombre, cliente_id, activo FROM sitio WHERE id = :s FOR UPDATE', [':s' => $sitioId]);
                if ($s === null) throw new ErrorNoEncontrado('No existe ese punto.');
                if ((int) $s['cliente_id'] !== $clienteId) throw new ParqueOtroCliente();
                $punto = (string) $s['nombre'];

                // El mismo pedido otra vez (doble clic, una respuesta perdida): lo que ya quedó.
                if ($alta !== null) {
                    $ya = Db::una('SELECT * FROM parque_movimiento WHERE uuid = :u', [':u' => $alta['uuid']]);
                    if ($ya !== null) return self::yaEstaba($ya, $sitioId, $alta, $punto);
                }
                if ((int) $c['activo'] !== 1) {
                    throw new ErrorConflicto("«{$c['nombre']}» se fusionó en otro cliente: el parque está en el que quedó.", 'CLIENTE_FUSIONADO');
                }
                $anular = null;
                if ($anularId !== null) {
                    $anular = Db::una('SELECT * FROM parque_movimiento WHERE id = :i FOR UPDATE', [':i' => $anularId]);
                    if ($anular === null || (int) $anular['sitio_id'] !== $sitioId) throw new ErrorNoEncontrado('No existe ese movimiento en ese punto.');
                    if ($anular['estado'] === 'anulado') {
                        if ($alta === null) return ['cambio' => false, 'movimiento' => self::publico($anular, $punto), 'mensaje' => 'Ya estaba anulado.'];
                        throw new ErrorConflicto('Ese movimiento ya estaba anulado: se carga uno nuevo, sin corregir.', 'YA_ANULADO');
                    }
                    if (!self::puedeCorregir($anular, $usuarioId, $esAdmin)) {
                        throw new ErrorProhibido('Un movimiento cargado por otra persona, o hace más de ' . self::HORAS_CORRECCION .
                            ' horas, lo corrige o lo anula administración.');
                    }
                }
                if ((int) $s['activo'] !== 1) {
                    throw new ErrorConflicto("«{$punto}» está dado de baja: para corregir su parque, primero se vuelve a dar de alta.", 'PUNTO_DE_BAJA');
                }

                // Recién ahora, con el cliente y el punto bloqueados, los movimientos.
                $vigentes = Db::todas("SELECT id, tipo, fecha, cantidad, creado_por, creado_utc FROM parque_movimiento
                                        WHERE sitio_id = :s AND estado = 'vigente'", [':s' => $sitioId]);
                $quedan = array_values(array_filter($vigentes, static fn($m) => $anular === null || (int) $m['id'] !== (int) $anular['id']));
                // Primero lo que se confirma: un retiro cargado dos veces se pregunta
                // («¿es otro?») antes de explicar que no alcanzan los baños.
                if ($alta !== null) {
                    $avisos = self::avisos($alta, $quedan, $clienteId, (string) $c['nombre'], $punto);
                    $sinConfirmar = array_diff(array_keys($avisos), $confirmado);
                    if ($sinConfirmar !== []) {
                        $lista = array_values(array_map(static fn($k) => ['codigo' => $k, 'texto' => $avisos[$k]], $sinConfirmar));
                        throw new ErrorConflicto(implode(' ', array_column($lista, 'texto')), 'CONFIRMAR', ['avisos' => $lista]);
                    }
                }
                $resultado = $alta === null ? $quedan : [...$quedan, $alta];
                $falta = self::faltante($resultado);
                if ($falta !== null) throw new ErrorConflicto(self::textoFaltante($falta, $punto, $alta, $anular), 'PARQUE_NEGATIVO');

                if ($anular !== null) {
                    Db::q("UPDATE parque_movimiento SET estado = 'anulado', anulado_por = :u, anulado_utc = UTC_TIMESTAMP(), motivo_anulacion = :m
                            WHERE id = :i", [':u' => $usuarioId, ':m' => mb_substr((string) $motivo, 0, 255), ':i' => (int) $anular['id']]);
                    Hash::auditar('sitio', $sitioId, 'parque_anulado', [
                        'movimiento' => (int) $anular['id'], 'uuid' => $anular['uuid'], 'tipo' => $anular['tipo'], 'fecha' => $anular['fecha'],
                        'cantidad' => (int) $anular['cantidad'], 'cliente' => $clienteId, 'motivo' => $motivo,
                    ]);
                }
                $nuevo = null;
                if ($alta !== null) {
                    Db::q("INSERT INTO parque_movimiento (uuid, sitio_id, tipo, fecha, cantidad, desactivado, nota, origen, estado, reemplaza_id, creado_por, creado_utc)
                           VALUES (:u, :s, :t, :f, :c, :d, :n, 'oficina', 'vigente', :r, :p, UTC_TIMESTAMP())",
                          [':u' => $alta['uuid'], ':s' => $sitioId, ':t' => $alta['tipo'], ':f' => $alta['fecha'], ':c' => $alta['cantidad'],
                           ':d' => $alta['desactivado'], ':n' => $alta['nota'], ':r' => $anular === null ? null : (int) $anular['id'], ':p' => $usuarioId]);
                    $id = Db::insertarId();
                    Hash::auditar('sitio', $sitioId, 'parque_' . $alta['tipo'], [
                        'movimiento' => $id, 'uuid' => $alta['uuid'], 'tipo' => $alta['tipo'], 'fecha' => $alta['fecha'],
                        'cantidad' => $alta['cantidad'], 'desactivado' => $alta['desactivado'] === 1, 'nota' => $alta['nota'],
                        'cliente' => $clienteId, 'reemplaza' => $anular === null ? null : (int) $anular['id'],
                    ]);
                    $nuevo = Db::una('SELECT * FROM parque_movimiento WHERE id = :i', [':i' => $id]);
                }
                $final = Db::todas("SELECT tipo, fecha, cantidad FROM parque_movimiento WHERE sitio_id = :s AND estado = 'vigente'", [':s' => $sitioId]);
                $hecho = $nuevo ?? Db::una('SELECT * FROM parque_movimiento WHERE id = :i', [':i' => (int) $anular['id']]);
                return ['cambio' => true, 'movimiento' => self::publico($hecho, $punto),
                        'mensaje' => self::textoHecho($hecho, $punto, self::tramos($final), $anular !== null && $nuevo !== null, $hoy)];
            });
        } catch (ParqueOtroCliente) {
            // Una fusión movió el punto mientras se esperaba el lock: de nuevo, con el cliente de ahora.
            if ($intento >= 3) throw new ErrorConflicto('Ese punto cambió de cliente mientras se cargaba: volvé a intentar.', 'PUNTO_CAMBIO_DE_CLIENTE');
            return self::escribir($sitioId, $alta, $anularId, $motivo, $usuarioId, $esAdmin, $confirmado, $hoy, $intento + 1);
        } catch (PDOException $e) {
            // Dos pedidos con el mismo uuid que no pasaron por el mismo lock: el segundo choca con el UNIQUE.
            if ($alta === null || !Db::esDuplicado($e)) throw $e;
            $ya = Db::una('SELECT * FROM parque_movimiento WHERE uuid = :u', [':u' => $alta['uuid']]);
            if ($ya === null) throw $e;
            return self::yaEstaba($ya, $sitioId, $alta, (string) Db::col('SELECT nombre FROM sitio WHERE id = :s', [':s' => (int) $ya['sitio_id']]));
        }
    }

    /** El mismo uuid: si es el mismo movimiento, ya estaba; si no, es otro pedido con una clave usada. */
    private static function yaEstaba(array $ya, int $sitioId, array $alta, string $punto): array
    {
        $igual = (int) $ya['sitio_id'] === $sitioId && $ya['tipo'] === $alta['tipo'] && $ya['fecha'] === $alta['fecha']
            && (int) $ya['cantidad'] === $alta['cantidad'] && (int) $ya['desactivado'] === $alta['desactivado'] && $ya['nota'] === $alta['nota'];
        if (!$igual) {
            throw new ErrorConflicto('Ese envío ya se había guardado con otros datos (' . $ya['tipo'] . ' de ' . $ya['cantidad'] . ' baños el ' .
                self::dm((string) $ya['fecha']) . '): está en la lista; si hace falta, corregilo desde ahí.', 'UUID_REUSADO');
        }
        return ['cambio' => false, 'movimiento' => self::publico($ya, $punto),
                'mensaje' => $ya['estado'] === 'anulado' ? 'Ya estaba cargado, y después se anuló.' : 'Ya estaba cargado: no se guardó dos veces.'];
    }

    /** Lo que hay que confirmar antes de guardar: un movimiento igual ya cargado, o un mes que factura otra app. */
    private static function avisos(array $alta, array $quedan, int $clienteId, string $cliente, string $punto): array
    {
        $avisos = [];
        $palabra = $alta['tipo'] === 'entrega' ? 'una entrega' : 'un retiro';
        foreach ($quedan as $m) {
            if ($m['tipo'] === $alta['tipo'] && $m['fecha'] === $alta['fecha'] && (int) $m['cantidad'] === $alta['cantidad']) {
                $quien = Db::col('SELECT nombre FROM usuario WHERE id = :u', [':u' => (int) ($m['creado_por'] ?? 0)]);
                $avisos['repetido'] = "Ya hay $palabra de {$alta['cantidad']} " . ($alta['cantidad'] === 1 ? 'baño' : 'baños') . " en «{$punto}» el " .
                    self::dm($alta['fecha']) . ', cargada' . ($quien ? ' por ' . $quien : '') . ' el ' .
                    gmdate('d/m \a \l\a\s H:i', (int) strtotime($m['creado_utc'] . ' UTC') - 3 * 3600) . '. ¿Es otra?';
                break;
            }
        }
        if (Cobro::modoEn(Cobro::historia($clienteId), substr($alta['fecha'], 0, 7)) === 'externo') {
            $avisos['externo'] = CertificacionMensual::nombreMes(substr($alta['fecha'], 0, 7)) . " a «{$cliente}» lo factura la app anterior: " .
                'si ese parque se va a importar de ella, no lo cargues a mano.';
        }
        return $avisos;
    }

    private static function textoFaltante(array $falta, string $punto, ?array $alta, ?array $anular): string
    {
        $dia = self::dm($falta['fecha']);
        $baños = static fn(int $k): string => $k === 1 ? '1 baño' : "$k baños";
        if ($alta !== null && $alta['tipo'] === 'retiro' && $alta['fecha'] === $falta['fecha'] && $anular === null) {
            // Lo que escribió la persona, y lo que ya se había retirado ese día (si había).
            $otros = $falta['retiro'] - $alta['cantidad'];
            if ($otros > 0) {
                return "El $dia «{$punto}» tenía " . $baños($falta['habia']) . ' y ya hay retiros por ' . $otros . ' ese día: ' .
                    'no quedan ' . $alta['cantidad'] . ' para sacar.';
            }
            return "El $dia «{$punto}» tenía " . $baños($falta['habia']) . " cargados: no se pueden sacar {$alta['cantidad']}. " .
                'Si estaban desde antes, primero se carga la entrega.';
        }
        return "Así, el $dia «{$punto}» tendría " . $baños($falta['habia']) . " y se retiran {$falta['retiro']}: primero se anula o se corrige ese retiro.";
    }

    /**
     * Lo que queda después de guardar. Un movimiento cambia en lo mismo todos
     * los días desde que cuenta: se dice cómo queda ese día y cómo queda hoy
     * (decir «desde el X quedan N» era falso si después había otro cambio).
     */
    private static function textoHecho(array $m, string $punto, array $tramos, bool $corregido, string $hoy): string
    {
        $fecha = (string) $m['fecha'];
        $efectiva = self::efectiva((string) $m['tipo'], $fecha);
        $en = static fn(string $d): int => self::porDia($tramos, $d, $d)[$d];
        $quedan = static fn(int $k): string => $k === 0 ? 'no quedan baños' : ($k === 1 ? 'queda 1 baño' : "quedan $k baños");
        $cantidad = (int) $m['cantidad'];
        $que = ($m['estado'] === 'anulado' ? 'Anulado: ' : ($corregido ? 'Corregido: ' : 'Guardado: ')) . $m['tipo'] . ' de ' .
            ($cantidad === 1 ? '1 baño' : "$cantidad baños") . ' en «' . $punto . '» ' . ($m['estado'] === 'anulado' ? 'del ' : 'el ') . self::dm($fecha) . '.';
        if ($m['estado'] === 'anulado') {
            $h = $en($hoy);
            return $que . ($h === 0 ? ' Hoy no hay baños.' : ' Hoy ' . ($h === 1 ? 'hay 1 baño.' : "hay $h baños."));
        }
        $texto = $m['tipo'] === 'retiro'
            ? ' El ' . self::dm($fecha) . ' todavía cuenta; desde el ' . self::dm($efectiva) . ' ' . $quedan($en($efectiva))
            : ' El ' . self::dm($efectiva) . ' ' . $quedan($en($efectiva));
        if ($hoy > $efectiva) $texto .= ', y hoy ' . $quedan($en($hoy));
        return $que . $texto . '.';
    }

    // ------------------------------------------------------------------
    // Verificación sobre toda la base
    // ------------------------------------------------------------------

    /**
     * Lo que la regla no deja escribir pero alguien pudo cambiar por SQL: un
     * día en que se retira lo que no está, o baños desde mañana en un punto
     * dado de baja. Lista vacía = el parque cierra.
     */
    public static function verificar(?string $hoy = null): array
    {
        $hoy ??= self::hoy();
        $porSitio = [];
        foreach (Db::todas("SELECT sitio_id, tipo, fecha, cantidad FROM parque_movimiento WHERE estado = 'vigente'") as $m) {
            $porSitio[(int) $m['sitio_id']][] = $m;
        }
        $problemas = [];
        foreach ($porSitio as $sitio => $movs) {
            $falta = self::faltante($movs);
            if ($falta !== null) {
                $problemas[] = ['codigo' => 'PARQUE_NEGATIVO', 'sitio_id' => $sitio,
                                'detalle' => "Sitio $sitio: el {$falta['fecha']} se retiran {$falta['retiro']} baños y había {$falta['habia']}."];
            }
        }
        foreach (Db::todas('SELECT id FROM sitio WHERE activo = 0') as $s) {
            $x = self::alCierre((int) $s['id'], $hoy);
            if ($x['saldo'] > 0 || $x['despues'] > 0) {
                $problemas[] = ['codigo' => 'PARQUE_EN_PUNTO_DE_BAJA', 'sitio_id' => (int) $s['id'],
                                'detalle' => "Sitio {$s['id']}: dado de baja con {$x['saldo']} baños al cierre de hoy."];
            }
        }
        return $problemas;
    }
}

/** El punto cambió de cliente mientras se esperaba el lock: se vuelve a empezar (Parque::escribir). */
final class ParqueOtroCliente extends RuntimeException {}
