<?php
declare(strict_types=1);
if (!defined('CAMCA_BOOT')) { http_response_code(404); exit; }

/**
 * El contrato de un cliente. Fase 6, paso FC.5 (supuesto S37).
 *
 * Es lo mínimo que la certificación con importes necesita y que el cliente
 * ya ve en sus certificados: el N.º de contrato u orden de compra, el
 * proyecto, la moneda y el monto neto total para el control financiero. Un
 * cliente tiene a lo sumo un contrato que vale cada día; el de un mes se
 * busca por fecha, sin elegirlo en ninguna pantalla. Lo carga
 * administración, y se corrige con su eslabón de auditoría: lo ya
 * certificado no cambia, porque cada certificación congela el suyo (FC.12).
 */
final class Contrato
{
    public const MONEDAS = ['ARS' => 'pesos', 'USD' => 'dólares'];

    /** El contrato que vale ese día (AAAA-MM-DD), o null. */
    public static function vigente(int $clienteId, string $fecha): ?array
    {
        $k = Db::una('SELECT * FROM contrato WHERE cliente_id = :c AND vigente_desde <= :f
                        AND (vigente_hasta IS NULL OR vigente_hasta >= :f2) ORDER BY vigente_desde DESC LIMIT 1',
                     [':c' => $clienteId, ':f' => $fecha, ':f2' => $fecha]);
        return $k === null ? null : self::publico($k);
    }

    /** Los contratos de todos los clientes, por id de cliente, el más nuevo primero. */
    public static function porCliente(): array
    {
        $r = [];
        foreach (Db::todas('SELECT * FROM contrato ORDER BY cliente_id, vigente_desde DESC') as $k) {
            $r[(int) $k['cliente_id']][] = self::publico($k);
        }
        return $r;
    }

    private static function publico(array $k): array
    {
        return [
            'id'            => (int) $k['id'],
            'cliente_id'    => (int) $k['cliente_id'],
            'numero'        => $k['numero'],
            'proyecto'      => $k['proyecto'],
            'descripcion'   => $k['descripcion'],
            'moneda'        => $k['moneda'],
            'monto_cent'    => $k['monto_cent'] === null ? null : (int) $k['monto_cent'],
            'vigente_desde' => $k['vigente_desde'],
            'vigente_hasta' => $k['vigente_hasta'],
        ];
    }

    /**
     * Alta (sin id) o corrección (con id). Rechaza el que se pisa con otro
     * contrato del mismo cliente: primero se le pone fecha de fin a ese.
     */
    public static function guardar(array $d, ?int $usuarioId): array
    {
        $v = new Validar($d);
        $id = $v->entero('id', 1, PHP_INT_MAX, false);
        $clienteId = $v->entero('cliente_id', 1, PHP_INT_MAX, $id === null);
        $numero = $v->texto('numero', 1, 60);
        $proyecto = $v->texto('proyecto', 1, 160, false);
        $descripcion = $v->texto('descripcion', 1, 255, false);
        $moneda = $v->enum('moneda', array_keys(self::MONEDAS));
        $monto = $v->entero('monto_cent', 0, 1_000_000_000_000_000, false);
        $v->fin();
        $desde = Tarifa::fechaValida($d['vigente_desde'] ?? null, 'vigente_desde');
        $hasta = isset($d['vigente_hasta']) && $d['vigente_hasta'] !== '' ? Tarifa::fechaValida($d['vigente_hasta'], 'vigente_hasta') : null;
        if ($hasta !== null && $hasta < $desde) throw new ErrorValidacion(['vigente_hasta' => 'El contrato termina antes de empezar.']);

        if ($id !== null) {
            $antes = Db::una('SELECT cliente_id FROM contrato WHERE id = :id', [':id' => $id]);
            if ($antes === null) throw new ErrorNoEncontrado('No existe ese contrato.');
            if ($clienteId !== null && $clienteId !== (int) $antes['cliente_id']) {
                throw new ErrorValidacion(['cliente_id' => 'Un contrato no cambia de cliente.']);
            }
            $clienteId = (int) $antes['cliente_id'];
        }

        return Db::txReintentable(static function () use ($id, $clienteId, $numero, $proyecto, $descripcion, $moneda, $monto, $desde, $hasta, $usuarioId): array {
            $c = Cobro::bloquear($clienteId);
            if ((int) $c['activo'] !== 1) {
                throw new ErrorConflicto("«{$c['nombre']}» se fusionó en otro cliente: el contrato va en el que quedó.", 'CLIENTE_FUSIONADO');
            }
            $antes = $id === null ? null : Db::una('SELECT * FROM contrato WHERE id = :id FOR UPDATE', [':id' => $id]);
            $choca = Db::una('SELECT numero, vigente_desde, vigente_hasta FROM contrato
                               WHERE cliente_id = :c AND id <> :id AND vigente_desde <= :h
                                 AND COALESCE(vigente_hasta, \'9999-12-31\') >= :d LIMIT 1',
                             [':c' => $clienteId, ':id' => $id ?? 0, ':h' => $hasta ?? '9999-12-31', ':d' => $desde]);
            if ($choca !== null) {
                throw new ErrorConflicto("Ya hay un contrato ({$choca['numero']}) que vale del {$choca['vigente_desde']}" .
                    ($choca['vigente_hasta'] ? " al {$choca['vigente_hasta']}" : ' en adelante') .
                    '. Un cliente tiene un solo contrato por día: primero se le pone fecha de fin a ese.', 'CONTRATO_SUPERPUESTO');
            }

            $datos = ['numero' => $numero, 'proyecto' => $proyecto, 'descripcion' => $descripcion, 'moneda' => $moneda,
                      'monto_cent' => $monto, 'vigente_desde' => $desde, 'vigente_hasta' => $hasta];
            if ($antes === null) {
                Db::q('INSERT INTO contrato (cliente_id, numero, proyecto, descripcion, moneda, monto_cent, vigente_desde, vigente_hasta,
                                             creado_por, creado_utc)
                       VALUES (:c, :n, :p, :de, :m, :mo, :d, :h, :u, UTC_TIMESTAMP())',
                      [':c' => $clienteId, ':n' => $numero, ':p' => $proyecto, ':de' => $descripcion, ':m' => $moneda,
                       ':mo' => $monto, ':d' => $desde, ':h' => $hasta, ':u' => $usuarioId]);
                $id = Db::insertarId();
                Hash::auditar('contrato', $id, 'creado', ['cliente' => $clienteId] + $datos);
            } else {
                $cambios = array_filter($datos, static fn($v, $k) => (string) $v !== (string) $antes[$k], ARRAY_FILTER_USE_BOTH);
                if ($cambios !== []) {
                    Db::q('UPDATE contrato SET numero = :n, proyecto = :p, descripcion = :de, moneda = :m, monto_cent = :mo,
                                               vigente_desde = :d, vigente_hasta = :h, actualizado_utc = UTC_TIMESTAMP()
                            WHERE id = :id',
                          [':n' => $numero, ':p' => $proyecto, ':de' => $descripcion, ':m' => $moneda, ':mo' => $monto,
                           ':d' => $desde, ':h' => $hasta, ':id' => $id]);
                    Hash::auditar('contrato', $id, 'corregido', ['antes' => array_intersect_key($antes, $cambios), 'ahora' => $cambios]);
                }
            }
            return self::publico(Db::una('SELECT * FROM contrato WHERE id = :id', [':id' => $id]));
        });
    }
}
