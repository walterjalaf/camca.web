<?php
declare(strict_types=1);
if (!defined('CAMCA_BOOT')) { http_response_code(404); exit; }

/**
 * Propuesta de facturación. Obj. 3, paso F3.3.
 *
 * Arma lo que CAMCA le propone facturarle a un cliente por un período, con
 * una sola fuente: el trabajo CERTIFICADO. Nada que el cliente no haya
 * conformado y que no esté firmado en la cadena llega a una línea.
 *
 * Las tres propiedades que el plan pide, y dónde vive cada una:
 *
 *  - NADA SE FACTURA DOS VECES: el UNIQUE de factura_linea_remito.remito_vivo
 *    (en la base, no sólo acá) y el paso del trabajo de «certificado» a
 *    «facturable» con el estado de origen en el WHERE (Trabajo::mover).
 *  - Σ LÍNEAS = TOTAL: el neto se suma en PHP con enteros y la base rechaza
 *    una cabecera cuyo total no sea neto + IVA (CHECK en 0022).
 *  - TODA LÍNEA TIENE REMITO CERTIFICADO: se inserta con su remito en la
 *    misma transacción; verificar() lo recorre sobre toda la base.
 */
final class Facturacion
{
    /** El servicio de una visita de ruta. Supuesto S12: hoy es el único que ejecuta la app de campo. */
    public const SERVICIO_VISITA = 'limpieza';

    /** Alícuota de IVA en centésimos de punto (2100 = 21 %). Supuesto S12. */
    public static function alicuota(): int
    {
        return (int) Config::get('facturacion.iva_pb', 2100);
    }

    /** IVA de un neto, redondeado al centavo una sola vez, mitad hacia arriba. */
    public static function iva(int $netoCent, int $pb): int
    {
        return intdiv($netoCent * $pb + 5000, 10000);
    }

    /**
     * El cliente y los que se fusionaron en él (F3.1), en cadena.
     *
     * Un remito emitido antes de una fusión conserva el cliente de entonces:
     * los documentos no se reescriben. Sin esto, la propuesta del cliente que
     * quedó no vería el trabajo del que se fusionó, y ese trabajo no se
     * facturaría nunca a nadie.
     *
     * @return int[]
     */
    public static function clientesDe(int $clienteId): array
    {
        $ids = [$clienteId];
        for ($i = 0; $i < count($ids) && $i < 50; $i++) {
            foreach (Db::todas('SELECT origen_id FROM cliente_fusion WHERE destino_id = :d AND deshecha_utc IS NULL',
                               [':d' => $ids[$i]]) as $f) {
                if (!in_array((int) $f['origen_id'], $ids, true)) $ids[] = (int) $f['origen_id'];
            }
        }
        return $ids;
    }

    /**
     * Los remitos certificados de un cliente en un período que todavía no
     * están en ninguna propuesta viva.
     */
    public static function pendientes(int $clienteId, string $desde, string $hasta, bool $bloquear = false): array
    {
        $ids = self::clientesDe($clienteId);
        $marcas = [];
        $par = [':d' => $desde, ':h' => $hasta];
        foreach ($ids as $k => $id) { $marcas[] = ':c' . $k; $par[':c' . $k] = $id; }
        return Db::todas(
            "SELECT r.id, r.numero, r.fecha, r.parada_id, r.datos_json, p.flujo
               FROM remito r
               JOIN parada_ejecucion p ON p.id = r.parada_id
              WHERE r.cliente_id IN (" . implode(',', $marcas) . ")
                AND r.fecha BETWEEN :d AND :h
                AND r.estado = 'emitido' AND r.unico_activo IS NOT NULL
                AND r.conformidad = 'conforme'
                AND p.flujo = 'certificado'
                AND EXISTS (SELECT 1 FROM remito_eslabon e
                             WHERE e.remito_id = r.id AND e.tipo = 'emision' AND e.firma IS NOT NULL)
                AND NOT EXISTS (SELECT 1 FROM factura_linea_remito f WHERE f.remito_vivo = r.id)
              ORDER BY r.fecha, r.numero_seq" . ($bloquear ? ' FOR UPDATE' : ''),
            $par
        );
    }

    /**
     * Lo que saldría, sin guardar nada. Es lo que la oficina mira antes de
     * armar la propuesta, y lo mismo que crear() vuelve a calcular adentro de
     * su transacción.
     */
    public static function previsualizar(int $clienteId, string $desde, string $hasta, bool $bloquear = false): array
    {
        $desde = Tarifa::fechaValida($desde, 'desde');
        $hasta = Tarifa::fechaValida($hasta, 'hasta');
        if ($hasta < $desde) throw new ErrorValidacion(['hasta' => 'El período termina antes de empezar.']);

        $cliente = Db::una('SELECT * FROM cliente WHERE id = :c', [':c' => $clienteId]);
        if ($cliente === null) throw new ErrorNoEncontrado('No existe ese cliente.');
        if ((int) $cliente['activo'] !== 1) {
            throw new ErrorConflicto("«{$cliente['nombre']}» se fusionó en otro cliente: se factura al que quedó.", 'CLIENTE_FUSIONADO');
        }

        $servicio = Db::una('SELECT nombre, unidad, unidad_plural FROM servicio WHERE codigo = :s', [':s' => self::SERVICIO_VISITA]);
        $lineas = [];
        $omitidos = [];
        $neto = 0;
        foreach (self::pendientes($clienteId, $desde, $hasta, $bloquear) as $r) {
            $d = json_decode((string) $r['datos_json'], true) ?: [];
            $cant = $d['items'][0]['cantidad'] ?? null;
            if (!is_int($cant) && !(is_string($cant) && ctype_digit($cant))) {
                $omitidos[] = ['remito' => $r['numero'], 'fecha' => $r['fecha'], 'motivo' => 'El remito no dice cuántos baños se atendieron.'];
                continue;
            }
            $cant = (int) $cant;
            try {
                // Con la tarifa del cliente que se factura, no la del que se
                // fusionó en él: el precio es el del contrato vigente.
                $c = Tarifa::cotizar($clienteId, self::SERVICIO_VISITA, (string) $r['fecha'], $cant);
            } catch (ErrorConflicto $e) {
                $omitidos[] = ['remito' => $r['numero'], 'fecha' => $r['fecha'],
                               'motivo' => 'Sin tarifa de ' . mb_strtolower((string) $servicio['nombre']) . ' vigente ese día.'];
                continue;
            }
            $sitio = (string) ($d['sitio']['nombre'] ?? '');
            $lineas[] = [
                'remito_id'       => (int) $r['id'],
                'remito'          => $r['numero'],
                'parada_id'       => (int) $r['parada_id'],
                'fecha'           => $r['fecha'],
                'servicio_codigo' => self::SERVICIO_VISITA,
                'descripcion'     => mb_substr($servicio['nombre'] . ($sitio !== '' ? ' · ' . $sitio : '') . ' · ' . $r['numero'], 0, 255),
                'cantidad'        => $cant,
                'tarifa_id'       => $c['tarifa_id'],
                'unitario_cent'   => $c['unitario_cent'],
                'minimo_aplicado' => $c['minimo_aplicado'],
                'neto_cent'       => $c['subtotal_cent'],
            ];
            $neto += $c['subtotal_cent'];
        }

        $pb = self::alicuota();
        $iva = self::iva($neto, $pb);
        return [
            'cliente'          => self::datosCliente($cliente),
            'falta'            => Cliente::falta($cliente),
            'desde'            => $desde,
            'hasta'            => $hasta,
            'tipo_comprobante' => $cliente['condicion_iva'] === 'responsable_inscripto' ? 'A' : 'B',
            'iva_alicuota_pb'  => $pb,
            'lineas'           => $lineas,
            'omitidos'         => $omitidos,
            'neto_cent'        => $neto,
            'iva_cent'         => $iva,
            'total_cent'       => $neto + $iva,
        ];
    }

    /**
     * Arma la propuesta y pasa sus trabajos a «facturable». Todo o nada.
     */
    public static function crear(int $clienteId, string $desde, string $hasta, ?int $usuarioId): array
    {
        try {
            return Db::txReintentable(static function () use ($clienteId, $desde, $hasta, $usuarioId): array {
                $p = self::previsualizar($clienteId, $desde, $hasta, true);
                if ($p['falta'] !== []) {
                    throw new ErrorConflicto('Al cliente le falta ' . implode(', ', $p['falta']) .
                        ': sin eso no se le puede facturar. Se completa en Clientes.', 'CLIENTE_INCOMPLETO');
                }
                if ($p['lineas'] === []) {
                    throw new ErrorConflicto('No hay trabajo certificado sin facturar de ese cliente en ese período' .
                        ($p['omitidos'] !== [] ? ' con precio: ' . count($p['omitidos']) . ' quedaron afuera (ver el detalle).' : '.'),
                        'NADA_PARA_FACTURAR');
                }

                Db::q('INSERT INTO factura_propuesta (cliente_id, desde, hasta, estado, tipo_comprobante, cliente_json,
                                                      iva_alicuota_pb, neto_cent, iva_cent, total_cent, omitidos_json,
                                                      creado_utc, creado_por)
                       VALUES (:c, :d, :h, \'borrador\', :t, :cj, :pb, :n, :i, :tot, :o, UTC_TIMESTAMP(), :u)',
                      [':c' => $clienteId, ':d' => $p['desde'], ':h' => $p['hasta'], ':t' => $p['tipo_comprobante'],
                       ':cj' => json_encode($p['cliente'], JSON_UNESCAPED_UNICODE), ':pb' => $p['iva_alicuota_pb'],
                       ':n' => $p['neto_cent'], ':i' => $p['iva_cent'], ':tot' => $p['total_cent'],
                       ':o' => json_encode($p['omitidos'], JSON_UNESCAPED_UNICODE), ':u' => $usuarioId]);
                $id = Db::insertarId();

                foreach ($p['lineas'] as $k => $l) {
                    Db::q('INSERT INTO factura_linea (propuesta_id, orden, servicio_codigo, descripcion, fecha, cantidad,
                                                      tarifa_id, unitario_cent, minimo_aplicado, neto_cent)
                           VALUES (:p, :o, :s, :d, :f, :c, :t, :u, :m, :n)',
                          [':p' => $id, ':o' => $k + 1, ':s' => $l['servicio_codigo'], ':d' => $l['descripcion'],
                           ':f' => $l['fecha'], ':c' => $l['cantidad'], ':t' => $l['tarifa_id'],
                           ':u' => $l['unitario_cent'], ':m' => $l['minimo_aplicado'] ? 1 : 0, ':n' => $l['neto_cent']]);
                    $lineaId = Db::insertarId();
                    Db::q('INSERT INTO factura_linea_remito (linea_id, remito_id, propuesta_id, remito_vivo)
                           VALUES (:l, :r, :p, :r2)',
                          [':l' => $lineaId, ':r' => $l['remito_id'], ':p' => $id, ':r2' => $l['remito_id']]);
                    Trabajo::mover($l['parada_id'], 'facturable', [
                        'usuario_id' => $usuarioId,
                        'contexto'   => ['propuesta' => $id, 'remito' => $l['remito']],
                    ]);
                }

                Hash::auditar('factura_propuesta', $id, 'creada', [
                    'cliente' => $clienteId, 'desde' => $p['desde'], 'hasta' => $p['hasta'],
                    'lineas' => count($p['lineas']), 'neto' => $p['neto_cent'], 'iva' => $p['iva_cent'],
                    'total' => $p['total_cent'], 'remitos' => array_column($p['lineas'], 'remito'),
                ]);
                return self::leer($id);
            });
        } catch (PDOException $e) {
            // El UNIQUE de remito_vivo: otra propuesta se llevó uno de estos
            // remitos entre la lectura y la escritura. No se factura dos veces.
            if (Db::esDuplicado($e)) {
                throw new ErrorConflicto('Otra propuesta tomó alguno de estos remitos mientras se armaba esta. Volvé a mirar.', 'YA_FACTURADO');
            }
            throw $e;
        }
    }

    /**
     * Descarta un borrador: sus remitos vuelven a quedar disponibles y sus
     * trabajos vuelven a «certificado», con el motivo en el historial. Una
     * propuesta aprobada no se descarta: se corrige con nota de crédito (F3.4).
     */
    public static function descartar(int $id, string $motivo, ?int $usuarioId): array
    {
        $motivo = trim($motivo);
        if ($motivo === '') throw new ErrorValidacion(['motivo' => 'Hace falta decir por qué se descarta.']);
        return Db::txReintentable(static function () use ($id, $motivo, $usuarioId): array {
            $p = Db::una('SELECT id, estado FROM factura_propuesta WHERE id = :id FOR UPDATE', [':id' => $id]);
            if ($p === null) throw new ErrorNoEncontrado('No existe esa propuesta.');
            if ($p['estado'] !== 'borrador') {
                throw new ErrorConflicto(
                    $p['estado'] === 'aprobada'
                        ? 'Una propuesta aprobada no se descarta: lo que haya que corregir va por nota de crédito o débito.'
                        : 'Esa propuesta ya estaba descartada.',
                    'PROPUESTA_NO_BORRADOR');
            }
            Db::q("UPDATE factura_propuesta SET estado = 'descartada', descartada_utc = UTC_TIMESTAMP(),
                          descartada_por = :u, descartada_motivo = :m WHERE id = :id",
                  [':u' => $usuarioId, ':m' => mb_substr($motivo, 0, 255), ':id' => $id]);
            Db::q('UPDATE factura_linea_remito SET remito_vivo = NULL WHERE propuesta_id = :id', [':id' => $id]);
            foreach (Db::todas('SELECT r.parada_id FROM factura_linea_remito f JOIN remito r ON r.id = f.remito_id
                                 WHERE f.propuesta_id = :id', [':id' => $id]) as $x) {
                Trabajo::mover((int) $x['parada_id'], 'certificado', [
                    'usuario_id' => $usuarioId, 'motivo' => 'Propuesta de facturación descartada: ' . $motivo,
                    'contexto' => ['propuesta' => $id],
                ]);
            }
            Hash::auditar('factura_propuesta', $id, 'descartada', ['motivo' => $motivo]);
            return self::leer($id);
        });
    }

    public static function leer(int $id): array
    {
        $p = Db::una('SELECT fp.*, c.nombre AS cliente FROM factura_propuesta fp JOIN cliente c ON c.id = fp.cliente_id
                       WHERE fp.id = :id', [':id' => $id]);
        if ($p === null) throw new ErrorNoEncontrado('No existe esa propuesta.');
        $lineas = Db::todas(
            'SELECT l.*, GROUP_CONCAT(r.numero ORDER BY r.numero_seq SEPARATOR \',\') AS remitos
               FROM factura_linea l
               JOIN factura_linea_remito f ON f.linea_id = l.id
               JOIN remito r ON r.id = f.remito_id
              WHERE l.propuesta_id = :id
              GROUP BY l.id ORDER BY l.orden',
            [':id' => $id]
        );
        return self::publica($p) + [
            'lineas' => array_map(static fn($l) => [
                'orden'           => (int) $l['orden'],
                'descripcion'     => $l['descripcion'],
                'fecha'           => $l['fecha'],
                'cantidad'        => (int) $l['cantidad'],
                'unitario_cent'   => (int) $l['unitario_cent'],
                'minimo_aplicado' => (bool) $l['minimo_aplicado'],
                'neto_cent'       => (int) $l['neto_cent'],
                'remitos'         => $l['remitos'] === null ? [] : explode(',', (string) $l['remitos']),
            ], $lineas),
            'omitidos' => json_decode((string) $p['omitidos_json'], true) ?: [],
            'cliente_datos' => json_decode((string) $p['cliente_json'], true) ?: [],
        ];
    }

    public static function listar(?int $clienteId = null): array
    {
        $sql = 'SELECT fp.*, c.nombre AS cliente,
                       (SELECT COUNT(*) FROM factura_linea l WHERE l.propuesta_id = fp.id) AS n_lineas
                  FROM factura_propuesta fp JOIN cliente c ON c.id = fp.cliente_id';
        $par = [];
        if ($clienteId !== null) { $sql .= ' WHERE fp.cliente_id = :c'; $par[':c'] = $clienteId; }
        $sql .= ' ORDER BY fp.id DESC LIMIT 200';
        return array_map(static fn($p) => self::publica($p) + ['lineas_n' => (int) $p['n_lineas']], Db::todas($sql, $par));
    }

    /**
     * Cuánto trabajo certificado espera propuesta, por cliente. Es la
     * pregunta con la que se abre la pantalla: a quién hay que facturarle.
     */
    public static function porFacturar(): array
    {
        $filas = Db::todas(
            "SELECT r.cliente_id, COUNT(*) AS remitos, MIN(r.fecha) AS desde, MAX(r.fecha) AS hasta
               FROM remito r JOIN parada_ejecucion p ON p.id = r.parada_id
              WHERE r.estado = 'emitido' AND r.unico_activo IS NOT NULL AND p.flujo = 'certificado'
                AND r.cliente_id IS NOT NULL
                AND NOT EXISTS (SELECT 1 FROM factura_linea_remito f WHERE f.remito_vivo = r.id)
              GROUP BY r.cliente_id"
        );
        // Lo de un cliente fusionado se cuenta en el que quedó.
        $destino = [];
        foreach (Db::todas('SELECT origen_id, destino_id FROM cliente_fusion WHERE deshecha_utc IS NULL ORDER BY id') as $f) {
            $destino[(int) $f['origen_id']] = (int) $f['destino_id'];
        }
        $acum = [];
        foreach ($filas as $f) {
            $c = (int) $f['cliente_id'];
            for ($i = 0; isset($destino[$c]) && $i < 50; $i++) $c = $destino[$c];
            $a = $acum[$c] ?? ['cliente_id' => $c, 'remitos' => 0, 'desde' => $f['desde'], 'hasta' => $f['hasta']];
            $a['remitos'] += (int) $f['remitos'];
            $a['desde'] = min($a['desde'], $f['desde']);
            $a['hasta'] = max($a['hasta'], $f['hasta']);
            $acum[$c] = $a;
        }
        $nombres = [];
        foreach (Db::todas('SELECT id, nombre FROM cliente') as $c) $nombres[(int) $c['id']] = $c['nombre'];
        $salida = array_values(array_map(static fn($a) => $a + ['cliente' => $nombres[$a['cliente_id']] ?? '?'], $acum));
        usort($salida, static fn($x, $y) => strcmp($x['cliente'], $y['cliente']));
        return $salida;
    }

    /**
     * Las tres propiedades, sobre TODA la base. Devuelve la lista de
     * problemas (vacía = todo en orden). Es lo que corre la prueba después de
     * cada paso, y lo que puede correr cualquiera después.
     */
    public static function verificar(): array
    {
        $prob = [];
        // 1. Nada dos veces.
        foreach (Db::todas("SELECT f.remito_id, COUNT(DISTINCT f.propuesta_id) AS n
                              FROM factura_linea_remito f JOIN factura_propuesta p ON p.id = f.propuesta_id
                             WHERE p.estado <> 'descartada' GROUP BY f.remito_id HAVING n > 1") as $x) {
            $prob[] = ['codigo' => 'DOBLE', 'detalle' => "El remito {$x['remito_id']} está en {$x['n']} propuestas vivas."];
        }
        foreach (Db::todas("SELECT f.remito_id FROM factura_linea_remito f JOIN factura_propuesta p ON p.id = f.propuesta_id
                             WHERE (p.estado = 'descartada') <> (f.remito_vivo IS NULL)") as $x) {
            $prob[] = ['codigo' => 'VIVO_INCONSISTENTE', 'detalle' => "La marca de vivo del remito {$x['remito_id']} no coincide con su propuesta."];
        }
        // 2. Las sumas.
        foreach (Db::todas('SELECT p.id, p.neto_cent, p.iva_cent, p.total_cent, p.iva_alicuota_pb,
                                   COALESCE(SUM(l.neto_cent), 0) AS suma, COUNT(l.id) AS n
                              FROM factura_propuesta p LEFT JOIN factura_linea l ON l.propuesta_id = p.id
                             GROUP BY p.id') as $x) {
            if ((int) $x['suma'] !== (int) $x['neto_cent']) {
                $prob[] = ['codigo' => 'SUMA', 'detalle' => "Propuesta {$x['id']}: las líneas suman {$x['suma']} y la cabecera dice {$x['neto_cent']}."];
            }
            if ((int) $x['iva_cent'] !== self::iva((int) $x['neto_cent'], (int) $x['iva_alicuota_pb'])
                || (int) $x['total_cent'] !== (int) $x['neto_cent'] + (int) $x['iva_cent']) {
                $prob[] = ['codigo' => 'IVA', 'detalle' => "Propuesta {$x['id']}: IVA o total no cierran."];
            }
            if ((int) $x['n'] === 0) $prob[] = ['codigo' => 'VACIA', 'detalle' => "Propuesta {$x['id']} sin líneas."];
        }
        // 3. Toda línea, con su remito certificado.
        foreach (Db::todas('SELECT l.id, l.propuesta_id FROM factura_linea l
                             WHERE NOT EXISTS (SELECT 1 FROM factura_linea_remito f WHERE f.linea_id = l.id)') as $x) {
            $prob[] = ['codigo' => 'SIN_REMITO', 'detalle' => "La línea {$x['id']} de la propuesta {$x['propuesta_id']} no tiene remito."];
        }
        foreach (Db::todas("SELECT r.numero, p.flujo, r.estado, r.conformidad,
                                   (SELECT COUNT(*) FROM remito_eslabon e WHERE e.remito_id = r.id AND e.tipo = 'emision' AND e.firma IS NOT NULL) AS firmas
                              FROM factura_linea_remito f
                              JOIN factura_propuesta fp ON fp.id = f.propuesta_id AND fp.estado <> 'descartada'
                              JOIN remito r ON r.id = f.remito_id
                              JOIN parada_ejecucion p ON p.id = r.parada_id") as $x) {
            if ($x['estado'] !== 'emitido' || $x['conformidad'] !== 'conforme' || (int) $x['firmas'] === 0
                || !in_array($x['flujo'], ['facturable', 'facturado'], true)) {
                $prob[] = ['codigo' => 'NO_CERTIFICADO', 'detalle' => "El remito {$x['numero']} está en una propuesta sin estar certificado ({$x['estado']}, {$x['conformidad']}, {$x['flujo']})."];
            }
        }
        return $prob;
    }

    // ------------------------------------------------------------------

    private static function datosCliente(array $c): array
    {
        return [
            'nombre'            => $c['nombre'],
            'razon_social'      => $c['razon_social'],
            'cuit'              => $c['cuit'],
            'condicion_iva'     => $c['condicion_iva'],
            'domicilio_fiscal'  => $c['domicilio_fiscal'],
            'email_facturacion' => $c['email_facturacion'],
        ];
    }

    private static function publica(array $p): array
    {
        return [
            'id'               => (int) $p['id'],
            'cliente_id'       => (int) $p['cliente_id'],
            'cliente'          => $p['cliente'],
            'desde'            => $p['desde'],
            'hasta'            => $p['hasta'],
            'estado'           => $p['estado'],
            'tipo_comprobante' => $p['tipo_comprobante'],
            'iva_alicuota_pb'  => (int) $p['iva_alicuota_pb'],
            'neto_cent'        => (int) $p['neto_cent'],
            'iva_cent'         => (int) $p['iva_cent'],
            'total_cent'       => (int) $p['total_cent'],
            'creado_utc'       => $p['creado_utc'],
            'aprobada_utc'     => $p['aprobada_utc'],
            'descartada_utc'   => $p['descartada_utc'],
            'descartada_motivo' => $p['descartada_motivo'],
        ];
    }
}
