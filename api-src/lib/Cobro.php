<?php
declare(strict_types=1);
if (!defined('CAMCA_BOOT')) { http_response_code(404); exit; }

/**
 * Cómo se le cobra a cada cliente cada mes. Fase 6, paso FC.5 (supuesto S38).
 *
 * El modo va por cliente y por mes entero, desde un mes en adelante (tabla
 * cliente_cobro, 0042): «visita» factura cada visita certificada, como
 * siempre (S12); «abono» cobra el parque instalado con la certificación con
 * importes (FC.12); «externo» lo factura otra app (Los Azules hasta el corte,
 * con la app de certificación de Juli). Sin filas, el cliente va por visita.
 * La historia se guarda canónica: sólo los meses en que el modo cambia, así
 * dos historias iguales se comparan fila por fila.
 *
 * EL LOCK DEL COBRO. Lo que cambia cómo o cuánto se le cobra a un cliente
 * toma primero la fila del cliente (bloquear()), dentro de su transacción: el
 * modo, «baño por baño», el contrato, armar una propuesta por visita y, en
 * los pasos que siguen, el parque, sus tarifas y la certificación con
 * importes. Siempre en el mismo orden: el cobro del cliente, las tarifas y
 * después las filas.
 */
final class Cobro
{
    public const MODOS = ['visita' => 'por visita', 'abono' => 'por abono mensual', 'externo' => 'con otra app (externo)'];

    /** El mes de hoy en Argentina (AAAA-MM). */
    public static function mesActual(): string
    {
        return gmdate('Y-m', time() - 3 * 3600);
    }

    /** Toma la fila del cliente hasta el final de la transacción en curso. */
    public static function bloquear(int $clienteId): array
    {
        $c = Db::una('SELECT * FROM cliente WHERE id = :c FOR UPDATE', [':c' => $clienteId]);
        if ($c === null) throw new ErrorNoEncontrado('No existe ese cliente.');
        return $c;
    }

    /** Los cambios de modo de un cliente, por mes: [['desde' => 'AAAA-MM', 'modo' => …, 'motivo' => …], …]. */
    public static function historia(int $clienteId): array
    {
        return Db::todas('SELECT desde, modo, motivo FROM cliente_cobro WHERE cliente_id = :c ORDER BY desde', [':c' => $clienteId]);
    }

    /** Las historias de todos los clientes que tienen alguna, por id de cliente. */
    public static function historias(): array
    {
        $h = [];
        foreach (Db::todas('SELECT cliente_id, desde, modo, motivo FROM cliente_cobro ORDER BY cliente_id, desde') as $f) {
            $h[(int) $f['cliente_id']][] = ['desde' => $f['desde'], 'modo' => $f['modo'], 'motivo' => $f['motivo']];
        }
        return $h;
    }

    /** El modo de un mes según una historia (ordenada por mes). */
    public static function modoEn(array $historia, string $mes): string
    {
        $modo = 'visita';
        foreach ($historia as $f) {
            if ($f['desde'] > $mes) break;
            $modo = $f['modo'];
        }
        return $modo;
    }

    public static function modoDelMes(int $clienteId, string $mes): string
    {
        return self::modoEn(self::historia($clienteId), $mes);
    }

    /** Lo que muestra la ficha del cliente. */
    public static function estado(array $historia): array
    {
        return ['actual' => self::modoEn($historia, self::mesActual()), 'historia' => array_values($historia)];
    }

    /**
     * Si se le cobra por abono este mes o algún mes que viene: mientras sea
     * así, el cliente tiene que ir baño por baño.
     */
    public static function conAbono(array $historia): bool
    {
        $hoy = self::mesActual();
        if (self::modoEn($historia, $hoy) === 'abono') return true;
        foreach ($historia as $f) {
            if ($f['desde'] > $hoy && $f['modo'] === 'abono') return true;
        }
        return false;
    }

    /**
     * Cobrarle a un cliente de un modo desde un mes en adelante, hasta el
     * próximo cambio que ya esté cargado. Lo carga administración, con el
     * motivo. Volver a cargar lo mismo no cambia nada.
     *
     * Un mes que ya tiene remitos en una propuesta por visita (borrador o
     * aprobada) no pasa a abono ni a externo: se cobraría dos veces (S38).
     */
    public static function fijar(int $clienteId, string $desde, string $modo, string $motivo, ?int $usuarioId): array
    {
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $desde)) throw new ErrorValidacion(['desde' => 'El mes va como AAAA-MM.']);
        if (!isset(self::MODOS[$modo])) throw new ErrorValidacion(['modo' => 'Por visita, por abono o externo.']);
        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 3) throw new ErrorValidacion(['motivo' => 'Hace falta decir por qué cambia el cobro.']);

        return Db::txReintentable(static function () use ($clienteId, $desde, $modo, $motivo, $usuarioId): array {
            $c = self::bloquear($clienteId);
            if ((int) $c['activo'] !== 1) {
                throw new ErrorConflicto("«{$c['nombre']}» se fusionó en otro cliente: el cobro se carga en el que quedó.", 'CLIENTE_FUSIONADO');
            }
            $historia = self::historia($clienteId);
            $ahora = self::modoEn($historia, $desde);
            if ($ahora === $modo) return self::estado($historia) + ['cambio' => false, 'aviso' => null];

            if ($modo === 'abono' && (int) $c['registro_por_unidad'] !== 1) {
                throw new ErrorConflicto("Para cobrarle por abono, «{$c['nombre']}» tiene que ir baño por baño: el parque y la " .
                    'certificación se arman con cada baño. Se tilda en su ficha.', 'ABONO_SIN_UNIDAD');
            }

            // Lo que cambia va desde $desde hasta el próximo cambio cargado.
            $previos = array_values(array_filter($historia, static fn($f) => $f['desde'] < $desde));
            $siguiente = null;
            foreach ($historia as $f) {
                if ($f['desde'] > $desde) { $siguiente = $f; break; }
            }
            $hasta = $siguiente === null ? null : $siguiente['desde'];

            if ($ahora === 'visita') {
                $par = [':d' => $desde . '-01'];
                $marcas = [];
                foreach (Facturacion::clientesDe($clienteId) as $k => $id) { $marcas[] = ':c' . $k; $par[':c' . $k] = $id; }
                $tope = '';
                if ($hasta !== null) { $tope = ' AND r.fecha < :h'; $par[':h'] = $hasta . '-01'; }
                $facturado = Db::una(
                    "SELECT r.numero, r.fecha FROM factura_linea_remito f JOIN remito r ON r.id = f.remito_vivo
                      WHERE r.cliente_id IN (" . implode(',', $marcas) . ") AND r.fecha >= :d$tope
                      ORDER BY r.fecha LIMIT 1",
                    $par
                );
                if ($facturado !== null) {
                    throw new ErrorConflicto("El remito {$facturado['numero']} del {$facturado['fecha']} ya está en una propuesta por visita: " .
                        'ese mes no se puede pasar a otro cobro sin cobrarlo dos veces. Primero se descarta la propuesta, o el cambio empieza un mes después.',
                        'COBRO_RETROACTIVO');
                }
            }

            // Canónica: una fila sólo donde el modo cambia.
            if (self::modoEn($previos, $desde) === $modo) {
                Db::q('DELETE FROM cliente_cobro WHERE cliente_id = :c AND desde = :d', [':c' => $clienteId, ':d' => $desde]);
            } else {
                Db::q('INSERT INTO cliente_cobro (cliente_id, desde, modo, motivo, creado_por, creado_utc)
                       VALUES (:c, :d, :m, :mo, :u, UTC_TIMESTAMP())
                       ON DUPLICATE KEY UPDATE modo = VALUES(modo), motivo = VALUES(motivo), creado_por = VALUES(creado_por),
                                               creado_utc = VALUES(creado_utc)',
                      [':c' => $clienteId, ':d' => $desde, ':m' => $modo, ':mo' => mb_substr($motivo, 0, 255), ':u' => $usuarioId]);
            }
            if ($siguiente !== null && $siguiente['modo'] === $modo) {
                Db::q('DELETE FROM cliente_cobro WHERE cliente_id = :c AND desde = :d', [':c' => $clienteId, ':d' => $siguiente['desde']]);
            }

            Hash::auditar('cliente', $clienteId, 'cobro', [
                'desde' => $desde, 'hasta' => $hasta, 'antes' => $ahora, 'modo' => $modo, 'motivo' => $motivo,
            ]);
            $avisos = [];
            if ($ahora === 'externo' && $desde < self::mesActual()) {
                $avisos[] = 'Esos meses se cobraban con otra app: si ya se facturaron allá, acá se cobrarían dos veces.';
            }
            if ($modo === 'abono' && Contrato::vigente($clienteId, $desde . '-01') === null) {
                $avisos[] = "No hay un contrato que valga en $desde: la certificación con importes lo va a pedir.";
            }
            return self::estado(self::historia($clienteId)) + ['cambio' => true, 'aviso' => $avisos === [] ? null : implode(' ', $avisos)];
        });
    }
}
