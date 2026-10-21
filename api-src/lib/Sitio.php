<?php
declare(strict_types=1);
if (!defined('CAMCA_BOOT')) { http_response_code(404); exit; }

/**
 * Los puntos de servicio de un cliente (la tabla sitio), desde el panel.
 *
 * Hasta acá los sitios venían sólo del dataset de la instalación
 * (0009_seed.sql) y no había cómo agregar uno: Los Azules, que no está en el
 * dataset, no se podía cargar para el piloto (lo encontró la publicación de la
 * Fase 5 en preprod; supuesto S36).
 *
 * Un punto es de un cliente y no cambia de cliente: eso es una fusión. La
 * coordenada se puede corregir; lo que ya pasó queda conciliado con la que
 * tenía. No se borra: se da de baja, y sólo si no tiene baños instalados, no
 * está en una ruta y no es el punto de una campaña que sigue.
 */
final class Sitio
{
    public const RADIO_MIN = 20;
    public const RADIO_MAX = 2000;
    public const RADIO_DEFECTO = 50;

    /**
     * Los puntos de cada cliente, para la pestaña Clientes.
     *
     * @return array<int, list<array>> cliente_id => puntos
     */
    public static function porCliente(): array
    {
        $salida = [];
        foreach (Db::todas(
            "SELECT s.id, s.codigo, s.nombre, s.direccion, s.cliente_id, s.lat, s.lon, s.radio_m, s.geo_calidad, s.activo,
                    (SELECT COUNT(*) FROM activo a WHERE a.sitio_id = s.id AND a.tipo = 'bano' AND a.estado <> 'baja') AS banios
               FROM sitio s
              WHERE s.cliente_id IS NOT NULL
              ORDER BY s.activo DESC, s.nombre"
        ) as $s) {
            $salida[(int) $s['cliente_id']][] = self::publico($s);
        }
        return $salida;
    }

    private static function publico(array $s): array
    {
        return [
            'id'          => (int) $s['id'],
            'codigo'      => $s['codigo'],
            'nombre'      => $s['nombre'],
            'direccion'   => $s['direccion'],
            'lat'         => (float) $s['lat'],
            'lon'         => (float) $s['lon'],
            'radio_m'     => (int) $s['radio_m'],
            'geo_calidad' => $s['geo_calidad'],
            'activo'      => (int) $s['activo'] === 1,
            'banios'      => (int) ($s['banios'] ?? 0),
        ];
    }

    private static function uno(int $id): array
    {
        $s = Db::una(
            "SELECT s.*, (SELECT COUNT(*) FROM activo a WHERE a.sitio_id = s.id AND a.tipo = 'bano' AND a.estado <> 'baja') AS banios
               FROM sitio s WHERE s.id = :id",
            [':id' => $id]
        );
        if ($s === null) throw new ErrorNoEncontrado('No existe ese punto.');
        return $s;
    }

    /**
     * Alta (sin id) o corrección (con id) de un punto.
     *
     * Devuelve el punto y, si queda pegado a otro, un aviso: dos puntos cuyos
     * radios se pisan el teléfono no los distingue por el GPS. No se rechaza,
     * porque puede ser a propósito (dos baños del mismo predio).
     */
    public static function guardar(array $d, ?int $usuarioId): array
    {
        $v = new Validar($d);
        $id = $v->entero('id', 1, PHP_INT_MAX, false);
        $clienteId = $v->entero('cliente_id', 1, PHP_INT_MAX, $id === null);
        $nombre = $v->texto('nombre', 2, 160);
        $lat = $v->coordenada('lat', -90, 90);
        $lon = $v->coordenada('lon', -180, 180);
        $radio = $v->entero('radio_m', self::RADIO_MIN, self::RADIO_MAX, false);
        $direccion = $v->texto('direccion', 1, 255, false);
        $v->fin();

        // (0, 0) es lo que queda cuando la coordenada no se copió: está en el mar.
        if (abs($lat) < 0.5 && abs($lon) < 0.5) {
            throw new ErrorValidacion(['lat' => 'Esa coordenada es (0, 0), en el medio del mar: falta copiarla bien.']);
        }
        $nombre = (string) preg_replace('/\s+/u', ' ', $nombre);
        $lat = round($lat, 7);
        $lon = round($lon, 7);

        return Db::txReintentable(static function () use ($id, $clienteId, $nombre, $lat, $lon, $radio, $direccion, $usuarioId): array {
            $antes = null;
            if ($id !== null) {
                $antes = Db::una('SELECT * FROM sitio WHERE id = :id FOR UPDATE', [':id' => $id]);
                if ($antes === null) throw new ErrorNoEncontrado('No existe ese punto.');
                if ($antes['cliente_id'] === null) {
                    throw new ErrorConflicto('Ese punto no es de ningún cliente: no se edita desde acá.', 'PUNTO_SIN_CLIENTE');
                }
                if ($clienteId !== null && $clienteId !== (int) $antes['cliente_id']) {
                    throw new ErrorValidacion(['cliente_id' => 'Un punto no cambia de cliente: eso se hace fusionando los clientes.']);
                }
                $clienteId = (int) $antes['cliente_id'];
            }

            $cliente = Db::una('SELECT id, nombre, activo FROM cliente WHERE id = :c', [':c' => $clienteId]);
            if ($cliente === null) throw new ErrorNoEncontrado('No existe ese cliente.');
            if ((int) $cliente['activo'] !== 1) {
                throw new ErrorConflicto('Ese cliente se fusionó en otro: los puntos se cargan en el que quedó.', 'CLIENTE_FUSIONADO');
            }

            $repetido = Db::col(
                'SELECT id FROM sitio WHERE cliente_id = :c AND nombre = :n AND id <> :id LIMIT 1',
                [':c' => $clienteId, ':n' => $nombre, ':id' => $id ?? 0]
            );
            if ($repetido !== null) {
                throw new ErrorConflicto("«{$cliente['nombre']}» ya tiene un punto «{$nombre}».", 'PUNTO_REPETIDO');
            }

            $radio ??= $antes === null ? self::RADIO_DEFECTO : (int) $antes['radio_m'];
            if ($antes === null) {
                // El código sale del id, como los del dataset (SIT-0001…).
                Db::q(
                    "INSERT INTO sitio (codigo, nombre, direccion, cliente_id, lat, lon, radio_m, geo_calidad, activo, creado_utc)
                     VALUES (:c, :n, :d, :cl, :la, :lo, :r, 'buena', 1, UTC_TIMESTAMP())",
                    [':c' => 'TMP-' . bin2hex(random_bytes(8)), ':n' => $nombre, ':d' => $direccion, ':cl' => $clienteId,
                     ':la' => $lat, ':lo' => $lon, ':r' => $radio]
                );
                $id = Db::insertarId();
                $codigo = sprintf('SIT-%04d', $id);
                if (Db::col('SELECT id FROM sitio WHERE codigo = :c', [':c' => $codigo]) !== null) {
                    $codigo = sprintf('SIT-%04d-%s', $id, bin2hex(random_bytes(2)));
                }
                Db::q('UPDATE sitio SET codigo = :c WHERE id = :id', [':c' => $codigo, ':id' => $id]);
                Hash::auditar('sitio', $id, 'creado', [
                    'cliente' => $clienteId, 'codigo' => $codigo, 'nombre' => $nombre, 'lat' => $lat, 'lon' => $lon,
                    'radio_m' => $radio,
                ]);
            } else {
                $nuevo = ['nombre' => $nombre, 'direccion' => $direccion, 'lat' => $lat, 'lon' => $lon, 'radio_m' => $radio];
                $cambios = [];
                foreach ($nuevo as $k => $x) {
                    $previo = $antes[$k];
                    $igual = in_array($k, ['lat', 'lon'], true) ? abs((float) $previo - (float) $x) < 1e-7
                        : ($k === 'radio_m' ? (int) $previo === (int) $x : (string) $previo === (string) $x);
                    if (!$igual) $cambios[$k] = ['antes' => $previo, 'ahora' => $x];
                }
                if ($cambios !== []) {
                    // Una coordenada corregida a mano deja de ser «sospechosa».
                    $calidad = isset($cambios['lat']) || isset($cambios['lon']) ? 'buena' : $antes['geo_calidad'];
                    Db::q(
                        'UPDATE sitio SET nombre = :n, direccion = :d, lat = :la, lon = :lo, radio_m = :r, geo_calidad = :g WHERE id = :id',
                        [':n' => $nombre, ':d' => $direccion, ':la' => $lat, ':lo' => $lon, ':r' => $radio, ':g' => $calidad, ':id' => $id]
                    );
                    Hash::auditar('sitio', $id, 'editado', ['cambios' => $cambios]);
                }
            }

            return self::publico(self::uno($id)) + ['aviso' => self::vecino($id, $lat, $lon, $radio)];
        });
    }

    /** El punto activo más cercano cuyo radio se pisa con éste, dicho en palabras. */
    private static function vecino(int $id, float $lat, float $lon, int $radio): ?string
    {
        $cerca = null;
        // Una caja de ~6 km alrededor: el radio más grande que se acepta es de 2 km.
        foreach (Db::todas(
            'SELECT id, nombre, lat, lon, radio_m FROM sitio
              WHERE activo = 1 AND id <> :id AND lat BETWEEN :la1 AND :la2 AND lon BETWEEN :lo1 AND :lo2',
            [':id' => $id, ':la1' => $lat - 0.06, ':la2' => $lat + 0.06, ':lo1' => $lon - 0.06, ':lo2' => $lon + 0.06]
        ) as $o) {
            $m = Conciliador::distancia($lat, $lon, (float) $o['lat'], (float) $o['lon']);
            if ($m < $radio + (int) $o['radio_m'] && ($cerca === null || $m < $cerca[0])) $cerca = [$m, $o['nombre']];
        }
        if ($cerca === null) return null;
        return 'Queda a ' . (int) round($cerca[0]) . " m de «{$cerca[1]}»: con estos radios, el teléfono puede confundirlos.";
    }

    /** Dar de baja o volver a dar de alta un punto. */
    public static function cambiarEstado(int $id, bool $activo, ?int $usuarioId): array
    {
        return Db::txReintentable(static function () use ($id, $activo, $usuarioId): array {
            $s = Db::una('SELECT id, nombre, cliente_id, activo FROM sitio WHERE id = :id FOR UPDATE', [':id' => $id]);
            if ($s === null) throw new ErrorNoEncontrado('No existe ese punto.');
            if ($s['cliente_id'] === null) {
                throw new ErrorConflicto('Ese punto no es de ningún cliente: no se edita desde acá.', 'PUNTO_SIN_CLIENTE');
            }
            if ((int) $s['activo'] === ($activo ? 1 : 0)) return self::publico(self::uno($id));

            if (!$activo) {
                $hoy = Recursos::hoy();
                // Frena cualquier equipo instalado, no sólo los baños: un
                // módulo o una garita en un punto de baja tampoco tiene dónde estar.
                $equipos = (int) Db::col("SELECT COUNT(*) FROM activo WHERE sitio_id = :s AND estado <> 'baja'", [':s' => $id]);
                if ($equipos > 0) {
                    throw new ErrorConflicto(
                        'Tiene ' . ($equipos === 1 ? 'un equipo instalado' : "$equipos equipos instalados") . ': primero se traen a una base, en Recursos.',
                        'PUNTO_CON_BANIOS'
                    );
                }
                // El parque declarado (FC.6): sin baños desde mañana. Un retiro de
                // hoy todavía cuenta hoy, pero ya deja el punto vacío. Este lock
                // del punto es el mismo que toma cada escritura del parque.
                $parque = Parque::alCierre($id, $hoy);
                if ($parque['saldo'] > 0 || $parque['despues'] > 0) {
                    throw new ErrorConflicto(
                        'Tiene ' . ($parque['saldo'] === 1 ? '1 baño' : $parque['saldo'] . ' baños') .
                        ' en el parque: primero se carga el retiro, en Campañas → Parque de baños.',
                        'PUNTO_CON_PARQUE'
                    );
                }
                $ruta = Db::col(
                    'SELECT r.nombre FROM parada_plantilla pp JOIN ruta_plantilla r ON r.id = pp.ruta_id
                      WHERE pp.sitio_id = :s AND pp.activa = 1 AND r.activa = 1 LIMIT 1',
                    [':s' => $id]
                );
                if ($ruta !== null) {
                    throw new ErrorConflicto("Está en la ruta «{$ruta}»: primero se saca de la ruta.", 'PUNTO_EN_RUTA');
                }
                $campana = Db::col(
                    "SELECT nombre FROM campana WHERE sitio_id = :s AND estado = 'planificada' AND hasta >= :h LIMIT 1",
                    [':s' => $id, ':h' => $hoy]
                );
                if ($campana !== null) {
                    throw new ErrorConflicto("Es el punto de la campaña «{$campana}», que todavía no terminó.", 'PUNTO_EN_CAMPANA');
                }
                $dia = Db::col(
                    "SELECT j.fecha FROM parada_ejecucion pe JOIN jornada j ON j.id = pe.jornada_id
                      WHERE pe.sitio_id = :s AND pe.estado = 'planificada' AND j.fecha >= :h ORDER BY j.fecha LIMIT 1",
                    [':s' => $id, ':h' => $hoy]
                );
                if ($dia !== null) {
                    throw new ErrorConflicto('Tiene una parada planificada el ' . date('d/m', strtotime((string) $dia)) . '.', 'PUNTO_PLANIFICADO');
                }
            }

            Db::q('UPDATE sitio SET activo = :a WHERE id = :id', [':a' => $activo ? 1 : 0, ':id' => $id]);
            Hash::auditar('sitio', $id, $activo ? 'reactivado' : 'baja', ['nombre' => $s['nombre']]);
            return self::publico(self::uno($id));
        });
    }
}
