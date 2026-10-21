<?php
declare(strict_types=1);
if (!defined('CAMCA_BOOT')) { http_response_code(404); exit; }

/**
 * La app de certificación de Juli (Los Azules), leída desde la plataforma.
 * Fase 6, paso FC.4: sólo lectura. La importación (FC.15) se arma sobre esto.
 *
 * La app guarda en su Supabase seis tablas (clientes, contratos, tarifas,
 * parque_sanitarios, servicios y certificados) y las fotos en el bucket
 * privado «respaldos». Todo es sólo para usuarios con sesión (RLS): con la
 * clave pública que trae la página, cada tabla devuelve una lista vacía y sin
 * error. Por eso se lee iniciando sesión con un usuario de la app, y una
 * tabla de contratos o de tarifas vacía se toma como «sin acceso», nunca como
 * «la app está vacía». También se puede leer de los CSV que exporta el panel
 * de Supabase (Table Editor → Export), sin compartir ninguna clave.
 *
 * Las columnas van explícitas, como en sql/schema.sql y 03-parque-sanitarios
 * de la app; los importes se piden como texto (::text) para no perder
 * centavos en un número de punto flotante.
 *
 * Nada de lo que se lee se escribe acá. El informe dice lo que la
 * importación va a tener que resolver: los textos de ubicación de cada
 * fuente, los renglones del parque que se superponen, los servicios del
 * esquema anterior, los precios en 0 y los meses que ya se certificaron.
 */
final class ImportarCertificacion
{
    public const TABLAS = [
        'clientes'          => 'id,razon_social,proyecto,cuit',
        'contratos'         => 'id,cliente_id,numero,descripcion,monto_total::text,fecha_inicio,fecha_fin,activo',
        'tarifas'           => 'id,contrato_id,tipo,descripcion,destino,unidad,precio_unitario::text,activo,created_at',
        'parque_sanitarios' => 'id,contrato_id,tarifa_id,ubicacion,cantidad,fecha_desde,fecha_hasta,observaciones,created_at',
        'servicios'         => 'id,contrato_id,tarifa_id,tipo,fecha,fecha_servicio,fecha_desde,fecha_hasta,cantidad,ubicacion,' .
                               'remito_numero,remito_foto_path,osse_numero,osse_fecha,osse_foto_path,observaciones,created_at',
        'certificados'      => 'id,contrato_id,numero,anio,mes,subtotal_alquiler::text,subtotal_desagote::text,subtotal::text,' .
                               'iva::text,total::text,pdf_path,emitido_at',
    ];

    /** El bucket privado de la app: fotos de remitos, certificados OSSE y PDF de los certificados. */
    public const BUCKET = 'respaldos';

    /** Lo más grande que se acepta de una respuesta (una tabla, una página). */
    private const TOPE_BYTES = 25 * 1024 * 1024;

    // ------------------------------------------------------------------
    // Leer del Supabase de la app
    // ------------------------------------------------------------------

    /**
     * Inicia sesión con un usuario de la app (Supabase Auth, contraseña).
     * Devuelve el token de acceso; nunca se escribe en ningún lado.
     */
    public static function sesion(string $url, string $anon, string $usuario, string $clave): string
    {
        $url = ImportarJuli::validarUrl($url);
        [$estado, $cuerpo] = self::pedir('POST', $url . '/auth/v1/token?grant_type=password',
            ['apikey: ' . $anon, 'Content-Type: application/json', 'Accept: application/json'],
            json_encode(['email' => $usuario, 'password' => $clave]));
        $r = json_decode($cuerpo, true);
        if ($estado !== 200 || !is_array($r) || !is_string($r['access_token'] ?? null)) {
            throw new RuntimeException("La app no aceptó el usuario o la contraseña (HTTP $estado).");
        }
        return $r['access_token'];
    }

    /**
     * Las seis tablas, de a mil filas. Con sólo la clave pública (sin
     * sesión) las tablas vienen vacías: eso se informa como falta de acceso.
     *
     * @return array<string, list<array>>
     */
    public static function leer(string $url, string $anon, string $token): array
    {
        $url = ImportarJuli::validarUrl($url);
        $datos = [];
        foreach (self::TABLAS as $tabla => $columnas) {
            $datos[$tabla] = [];
            for ($desde = 0; ; $desde += 1000) {
                [$estado, $cuerpo] = self::pedir('GET',
                    $url . '/rest/v1/' . $tabla . '?select=' . rawurlencode($columnas) . '&order=id.asc&limit=1000&offset=' . $desde,
                    ['apikey: ' . $anon, 'Authorization: Bearer ' . $token, 'Accept: application/json']);
                if ($estado !== 200) throw new RuntimeException("La app no dejó leer «{$tabla}» (HTTP $estado).");
                $lote = json_decode($cuerpo, true);
                if (!is_array($lote)) throw new RuntimeException("«{$tabla}» no vino como una lista.");
                array_push($datos[$tabla], ...$lote);
                if (count($lote) < 1000) break;
            }
        }
        self::exigirAcceso($datos);
        return $datos;
    }

    /**
     * Si con esta sesión se baja un archivo del bucket: la importación va a
     * necesitar las fotos, y el permiso de Storage es aparte del de las
     * tablas. Se prueba con la primera foto; su contenido no se guarda.
     */
    public static function probarBucket(string $url, string $anon, string $token, array $datos): string
    {
        $url = ImportarJuli::validarUrl($url);
        $ruta = null;
        foreach ($datos['servicios'] as $s) {
            $ruta = ($s['remito_foto_path'] ?? '') ?: ($s['osse_foto_path'] ?? '') ?: null;
            if ($ruta !== null) break;
        }
        if ($ruta === null) return 'sin archivos para probar';
        [$estado] = self::pedir('GET', $url . '/storage/v1/object/' . self::BUCKET . '/' . implode('/', array_map('rawurlencode', explode('/', $ruta))),
            ['apikey: ' . $anon, 'Authorization: Bearer ' . $token]);
        return $estado === 200 ? 'se lee' : "sin acceso: HTTP $estado";
    }

    /**
     * Desde los CSV del panel de Supabase: un archivo por tabla con su nombre
     * (contratos.csv, …) y la primera fila de títulos. Un campo vacío es null.
     *
     * @return array<string, list<array>>
     */
    public static function leerCsv(string $carpeta): array
    {
        $datos = [];
        foreach (array_keys(self::TABLAS) as $tabla) {
            $archivo = rtrim($carpeta, '/\\') . '/' . $tabla . '.csv';
            if (!is_file($archivo)) throw new RuntimeException("Falta {$tabla}.csv en {$carpeta}.");
            $h = fopen($archivo, 'r');
            $titulos = fgetcsv($h, null, ',', '"', '');
            $titulos = array_map(static fn($t) => preg_replace('/^\xEF\xBB\xBF/', '', trim((string) $t)), $titulos ?: []);
            $datos[$tabla] = [];
            while (($f = fgetcsv($h, null, ',', '"', '')) !== false) {
                if ($f === [null]) continue;
                $fila = [];
                foreach ($titulos as $i => $t) $fila[$t] = ($f[$i] ?? '') === '' ? null : $f[$i];
                $datos[$tabla][] = $fila;
            }
            fclose($h);
        }
        self::exigirAcceso($datos);
        return $datos;
    }

    private static function exigirAcceso(array $datos): void
    {
        if ($datos['contratos'] === [] || $datos['tarifas'] === []) {
            throw new RuntimeException('La app no devolvió contratos ni tarifas: eso es falta de acceso (sus tablas son sólo para ' .
                'usuarios con sesión), no una app vacía. Hace falta un usuario de la app o los CSV exportados.');
        }
    }

    /** GET o POST con tope de tamaño, sin seguir redirecciones. */
    private static function pedir(string $metodo, string $url, array $cabeceras, ?string $cuerpo = null): array
    {
        $c = curl_init($url);
        curl_setopt_array($c, [
            CURLOPT_CUSTOMREQUEST => $metodo, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 120, CURLOPT_HTTPHEADER => $cabeceras,
            CURLOPT_MAXFILESIZE => self::TOPE_BYTES, CURLOPT_NOPROGRESS => false,
            CURLOPT_XFERINFOFUNCTION => static fn($c, $total, $bajado) => $bajado > self::TOPE_BYTES ? 1 : 0,
        ]);
        if ($cuerpo !== null) curl_setopt($c, CURLOPT_POSTFIELDS, $cuerpo);
        $r = curl_exec($c);
        $estado = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        curl_close($c);
        if (!is_string($r)) throw new RuntimeException('No se pudo hablar con el Supabase de la app (' . preg_replace('/\?.*/', '', $url) . ').');
        return [$estado, $r];
    }

    // ------------------------------------------------------------------
    // El informe
    // ------------------------------------------------------------------

    /**
     * Lo que hay en la app y lo que la importación va a tener que resolver.
     * $corte (AAAA-MM) es el primer mes que certifica la plataforma; si no se
     * da, se propone el siguiente al último mes certificado en la app.
     */
    public static function informe(array $d, ?string $corte = null): array
    {
        $txt = static fn($v): string => trim((string) $v);
        $conteos = array_map('count', $d);

        $certificados = $d['certificados'];
        usort($certificados, static fn($a, $b) => [(int) $a['anio'], (int) $a['mes']] <=> [(int) $b['anio'], (int) $b['mes']]);
        $meses = array_map(static fn($c) => ['periodo' => sprintf('%04d-%02d', (int) $c['anio'], (int) $c['mes']),
                                             'numero' => (int) $c['numero'], 'contrato_id' => (string) $c['contrato_id'],
                                             'subtotal' => (string) $c['subtotal'], 'pdf' => $c['pdf_path'] !== null && $c['pdf_path'] !== ''],
                             $certificados);
        $propuesto = $meses === [] ? null : gmdate('Y-m', strtotime(end($meses)['periodo'] . '-01 00:00:00 UTC +1 month'));
        $corte ??= $propuesto;

        // Los textos de ubicación, por fuente y normalizados como la app.
        $textos = ['parque' => [], 'limpiezas' => [], 'desagotes' => [], 'destinos' => []];
        $sumar = static function (array &$grupo, ?string $t): void {
            $t = trim((string) $t);
            if ($t === '') return;
            $k = ImportarJuli::normal($t);
            $grupo[$k] ??= ['texto' => $t, 'variantes' => [], 'filas' => 0];
            $grupo[$k]['variantes'][$t] = true;
            $grupo[$k]['filas']++;
        };
        foreach ($d['parque_sanitarios'] as $p) $sumar($textos['parque'], $p['ubicacion']);
        foreach ($d['servicios'] as $s) $sumar($textos[$s['tipo'] === 'desagote_camara' ? 'desagotes' : 'limpiezas'], $s['ubicacion']);
        foreach ($d['tarifas'] as $t) if ($t['tipo'] === 'desagote_camara') $sumar($textos['destinos'], $t['destino']);
        $textos = array_map(static fn($g) => array_values(array_map(static fn($x) => [
            'texto' => $x['texto'], 'variantes' => array_keys($x['variantes']), 'filas' => $x['filas']], $g)), $textos);

        // Renglones del parque que se superponen en la misma ubicación: la
        // app los suma (cada fila cobra por su cuenta).
        $porLugar = [];
        foreach ($d['parque_sanitarios'] as $p) $porLugar[ImportarJuli::normal($txt($p['ubicacion']))][] = $p;
        $superpuestos = [];
        foreach ($porLugar as $lugar => $filas) {
            foreach ($filas as $i => $a) {
                foreach (array_slice($filas, $i + 1) as $b) {
                    $finA = $a['fecha_hasta'] ?? '9999-12-31';
                    $finB = $b['fecha_hasta'] ?? '9999-12-31';
                    if ($a['fecha_desde'] <= $finB && $b['fecha_desde'] <= $finA) {
                        $superpuestos[] = ['ubicacion' => $txt($a['ubicacion']), 'filas' => [(string) $a['id'], (string) $b['id']],
                                           'desde' => max($a['fecha_desde'], $b['fecha_desde']), 'hasta' => min($finA, $finB)];
                    }
                }
            }
        }

        $tarifas = array_map(static fn($t) => [
            'id' => (string) $t['id'], 'tipo' => $t['tipo'] === 'alquiler_sanitario' ? 'abono' : 'desagote',
            'descripcion' => $txt($t['descripcion']), 'destino' => $t['destino'] === null ? null : $txt($t['destino']),
            'precio' => (string) $t['precio_unitario'], 'activa' => in_array($t['activo'], [true, 'true', 't', '1', 1], true),
            'sin_precio' => (float) $t['precio_unitario'] == 0.0,
        ], $d['tarifas']);
        $tarifasParque = array_values(array_unique(array_map(static fn($p) => (string) $p['tarifa_id'], $d['parque_sanitarios'])));

        $fechaServicio = static fn(array $s): string => (string) ($s['fecha_servicio'] ?? $s['fecha']);
        $desdeCorte = static fn(?string $f) => $corte !== null && $f !== null && substr($f, 0, 7) >= $corte;
        return [
            'conteos'            => $conteos,
            'contratos'          => array_map(static fn($c) => [
                'id' => (string) $c['id'], 'numero' => $txt($c['numero']), 'monto' => (string) $c['monto_total'],
                'desde' => $c['fecha_inicio'], 'hasta' => $c['fecha_fin'], 'activo' => in_array($c['activo'], [true, 'true', 't', '1', 1], true),
            ], $d['contratos']),
            'contratos_activos'  => count(array_filter($d['contratos'], static fn($c) => in_array($c['activo'], [true, 'true', 't', '1', 1], true))),
            'tarifas'            => $tarifas,
            'tarifas_del_parque' => $tarifasParque,
            'meses_certificados' => $meses,
            'corte'              => $corte,
            'corte_propuesto'    => $propuesto,
            'certificados_desde_el_corte' => array_values(array_filter($meses, static fn($m) => $corte !== null && $m['periodo'] >= $corte)),
            'textos'             => $textos,
            'superpuestos'       => $superpuestos,
            'modelo_anterior'    => count(array_filter($d['servicios'], static fn($s) => $s['fecha_desde'] !== null)),
            'parque_desde_el_corte'    => count(array_filter($d['parque_sanitarios'], static fn($p) => $desdeCorte($p['fecha_desde']))),
            'servicios_desde_el_corte' => count(array_filter($d['servicios'], static fn($s) => $desdeCorte($fechaServicio($s)))),
            'fotos'              => count(array_unique(array_filter(array_merge(
                array_column($d['servicios'], 'remito_foto_path'), array_column($d['servicios'], 'osse_foto_path'))))),
            'pdf_de_certificados' => count(array_filter(array_column($d['certificados'], 'pdf_path'))),
        ];
    }
}
