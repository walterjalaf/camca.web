<?php
declare(strict_types=1);
if (!defined('CAMCA_BOOT')) { http_response_code(404); exit; }

/**
 * Los turnos ya cargados en la app de Juli. Fase 5, paso FJ.15 (optativo).
 *
 * La app de Juli guarda cada turno como una fila de `informes_turnos` en su
 * Supabase: chofer y patente como texto, la fecha, el turno, la hora de
 * inicio, los litros de combustible y una lista de «puntos atendidos» (cada
 * baño con su número y las direcciones de sus dos fotos; cada cámara con sus
 * litros). Los km y la hora de fin nunca llegaron a esa base (S27): se
 * importan sin ellos.
 *
 * Cada turno entra a una campaña que la oficina eligió (la del cliente y esas
 * fechas): la jornada de su día, un turno, una parada por punto y un servicio
 * por baño o cámara, con las fotos bajadas a la carpeta de evidencias.
 *
 * IDEMPOTENTE: todo lo importado lleva un uuid que sale del id de la fila de
 * Juli, así que correrla dos veces da lo mismo que una. Lo que no se puede
 * importar (un chofer o un lugar que no se reconoce, una cámara sin litros,
 * una fila sin puntos) no se adivina: se informa, con la fila.
 */
final class ImportarJuli
{
    private const TURNOS = ['manana' => 'manana', 'tarde' => 'tarde', 'noche' => 'noche'];

    // ------------------------------------------------------------------
    // Lectura
    // ------------------------------------------------------------------

    /**
     * Sólo https, salvo la propia máquina (el Supabase simulado de las
     * pruebas). La clave nunca se escribe en ningún lado.
     */
    public static function validarUrl(string $url): string
    {
        $p = parse_url($url);
        $host = strtolower((string) ($p['host'] ?? ''));
        $local = in_array($host, ['localhost', '127.0.0.1'], true);
        if ($host === '' || !in_array($p['scheme'] ?? '', $local ? ['http', 'https'] : ['https'], true)) {
            throw new InvalidArgumentException('La dirección del Supabase tiene que ser https://<proyecto>.supabase.co');
        }
        return rtrim($url, '/');
    }

    /** Las filas de un período, de a mil (lo que entrega PostgREST por vez). */
    public static function leer(string $url, string $clave, string $desde, string $hasta): array
    {
        $url = self::validarUrl($url);
        $filas = [];
        for ($desdeFila = 0; ; $desdeFila += 1000) {
            $lote = json_decode(self::bajar(
                $url . '/rest/v1/informes_turnos?select=*&fecha=gte.' . rawurlencode($desde) . '&fecha=lte.' . rawurlencode($hasta) .
                '&order=id.asc&limit=1000&offset=' . $desdeFila,
                ['apikey: ' . $clave, 'Authorization: Bearer ' . $clave, 'Accept: application/json']
            ), true);
            if (!is_array($lote)) throw new RuntimeException('El Supabase no devolvió una lista de turnos.');
            array_push($filas, ...$lote);
            if (count($lote) < 1000) break;
        }
        return $filas;
    }

    private static function bajar(string $url, array $cabeceras = []): string
    {
        $c = curl_init($url);
        curl_setopt_array($c, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $cabeceras,
            // Con tope: un objeto enorme del bucket se cargaba entero en
            // memoria y cortaba la corrida (revisión de la Fase 5).
            CURLOPT_MAXFILESIZE => 25 * 1024 * 1024, CURLOPT_NOPROGRESS => false,
            CURLOPT_XFERINFOFUNCTION => static fn($c, $total, $bajado) => $bajado > 25 * 1024 * 1024 ? 1 : 0,
        ]);
        $cuerpo = curl_exec($c);
        $estado = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        curl_close($c);
        if (!is_string($cuerpo) || $estado !== 200) throw new RuntimeException('HTTP ' . $estado . ' al bajar ' . preg_replace('/\?.*/', '', $url));
        return $cuerpo;
    }

    // ------------------------------------------------------------------
    // Importación
    // ------------------------------------------------------------------

    /**
     * Importa las filas a la campaña. Con $simular no escribe nada (ni baja
     * fotos) y dice lo que haría. $mapa: ['chofer' => [...], 'patente' =>
     * [...], 'ubicacion' => [...]], del texto de Juli a lo de la plataforma.
     */
    public static function importar(array $filas, int $campanaId, array $mapa = [], bool $simular = false,
                                    ?string $urlFotos = null, ?string $clave = null): array
    {
        $campana = Db::una('SELECT id, nombre, cliente_id, sitio_id, desde, hasta, vehiculo_id, estado FROM campana WHERE id = :c', [':c' => $campanaId]);
        if ($campana === null) throw new InvalidArgumentException('No existe la campaña ' . $campanaId . '.');
        $hostFotos = $urlFotos === null ? null : strtolower((string) parse_url(self::validarUrl($urlFotos), PHP_URL_HOST));

        $r = ['filas' => count($filas), 'turnos' => 0, 'ya_estaban' => 0, 'banios' => 0, 'desagotes' => 0, 'fotos' => 0,
              'cargas' => 0, 'omitidas' => 0, 'avisos' => [], 'al_sitio_de_la_campana' => []];
        $avisar = static function (array $f, string $texto) use (&$r): void {
            $r['avisos'][] = 'Fila ' . ($f['id'] ?? '?') . ' (' . ($f['fecha'] ?? '?') . ', ' . ($f['turno'] ?? '?') . ', ' .
                ($f['chofer'] ?? '?') . '): ' . $texto;
        };

        foreach ($filas as $f) {
            if (!is_array($f) || !isset($f['id'])) { $r['omitidas']++; $r['avisos'][] = 'Una fila sin id: no se puede importar.'; continue; }
            $id = (string) $f['id'];
            $turnoUuid = self::uuid('turno', $id);
            if (Db::col('SELECT id FROM turno WHERE uuid = :u', [':u' => $turnoUuid]) !== null) {
                $r['ya_estaban']++;
                // Las fotos que no bajaron la primera vez (sin --url, un corte)
                // se buscan de nuevo: el turno se saltea, sus fotos no
                // (revisión de la Fase 5).
                if (!$simular) $r['fotos'] += self::recuperarFotos($f, $id, $hostFotos, $clave, $avisar);
                continue;
            }

            $fecha = is_string($f['fecha'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $f['fecha']) ? $f['fecha'] : null;
            $turno = self::TURNOS[self::normal((string) ($f['turno'] ?? ''))] ?? null;
            $inicio = is_string($f['inicio'] ?? null) && strtotime($f['inicio']) !== false ? gmdate('Y-m-d H:i:s', (int) strtotime($f['inicio'])) : null;
            if ($fecha === null || $turno === null || $inicio === null) { $r['omitidas']++; $avisar($f, 'sin fecha, turno o inicio que se puedan leer.'); continue; }
            if ($fecha < $campana['desde'] || $fecha > $campana['hasta']) {
                $r['omitidas']++;
                $avisar($f, 'es de un día fuera de la campaña «' . $campana['nombre'] . '» (' . $campana['desde'] . ' a ' . $campana['hasta'] . ').');
                continue;
            }
            $chofer = self::chofer((string) ($f['chofer'] ?? ''), $mapa['chofer'] ?? []);
            if ($chofer === null) { $r['omitidas']++; $avisar($f, 'el chofer «' . ($f['chofer'] ?? '') . '» no es un usuario de la plataforma: agregalo al mapa.'); continue; }
            $vehiculo = self::vehiculo((string) ($f['patente'] ?? ''), $mapa['patente'] ?? []);
            if ($vehiculo === null && trim((string) ($f['patente'] ?? '')) !== '') {
                $avisar($f, 'la patente «' . $f['patente'] . '» no es un vehículo de la plataforma: va con la camioneta de la campaña.');
            }
            $vehiculo ??= $campana['vehiculo_id'] === null ? null : (int) $campana['vehiculo_id'];

            // Los puntos: cada uno a su sitio. Lo que no se puede ubicar o
            // está incompleto se informa y no entra; el resto sí.
            $puntos = is_array($f['puntos_atendidos'] ?? null) ? $f['puntos_atendidos'] : [];
            if ($puntos === []) $avisar($f, 'no tiene puntos atendidos: entra el turno solo.');
            $servicios = [];
            $vistos = [];
            foreach ($puntos as $k => $p) {
                $orden = (string) ($p['orden'] ?? $k + 1);
                // Dos puntos con el mismo orden daban el mismo uuid y cortaban la corrida.
                if (isset($vistos[$orden])) $orden .= '-' . $k;
                $vistos[$orden] = true;
                $tipo = ($p['tipo'] ?? '') === 'camara' ? 'desagote' : (($p['tipo'] ?? '') === 'bano' ? 'limpieza' : null);
                $hora = is_string($p['hora'] ?? null) && strtotime($p['hora']) !== false ? gmdate('Y-m-d H:i:s', (int) strtotime($p['hora'])) : $inicio;
                [$sitio, $exacto] = self::sitio((string) ($p['ubicacion'] ?? ''), $mapa['ubicacion'] ?? [], $campana);
                // Juli escribe el lugar a mano: lo que no coincide con un sitio va
                // al de la campaña, y se junta por texto para revisar el mapa.
                if ($sitio !== null && !$exacto) {
                    $t = trim((string) ($p['ubicacion'] ?? '')) ?: '(vacío)';
                    $r['al_sitio_de_la_campana'][$t] = ($r['al_sitio_de_la_campana'][$t] ?? 0) + 1;
                }
                $donde = 'el punto ' . $orden . ' («' . ($p['ubicacion'] ?? '') . '»)';
                if ($tipo === null) { $avisar($f, $donde . ' no es un baño ni una cámara.'); continue; }
                if ($sitio === null) { $avisar($f, $donde . ' no es un sitio de la plataforma y la campaña no tiene sitio: agregalo al mapa.'); continue; }
                $numero = trim((string) ($p['numero'] ?? ''));
                $litros = is_numeric($p['litros'] ?? null) ? (int) round((float) $p['litros']) : null;
                if ($tipo === 'limpieza' && $numero === '') { $avisar($f, $donde . ' es un baño sin número.'); continue; }
                if ($tipo === 'desagote' && ($litros === null || $litros < 1 || $litros > 60000)) { $avisar($f, $donde . ' es una cámara sin litros válidos.'); continue; }
                $fotos = [];
                foreach (['exterior' => 'foto_exterior', 'interior' => 'foto_interior'] as $cat => $campo) {
                    if (is_string($p[$campo] ?? null) && $p[$campo] !== '') $fotos[$cat] = $p[$campo];
                }
                $servicios[] = ['uuid' => self::uuid('servicio', $id, $orden), 'orden' => $orden, 'tipo' => $tipo, 'sitio' => $sitio,
                                'numero' => $tipo === 'limpieza' ? mb_substr($numero, 0, 20) : null, 'litros' => $tipo === 'desagote' ? $litros : null,
                                'lat' => is_numeric($p['lat'] ?? null) && abs((float) $p['lat']) <= 90 ? (float) $p['lat'] : null,
                                'lon' => is_numeric($p['lon'] ?? null) && abs((float) $p['lon']) <= 180 ? (float) $p['lon'] : null,
                                'hora' => $hora, 'fotos' => $fotos];
            }
            $litrosComb = is_numeric($f['combustible'] ?? null) ? round((float) $f['combustible'], 2) : 0.0;
            if ($litrosComb > Combustible::tope()) { $avisar($f, 'una carga de ' . $litrosComb . ' L no entra en un tanque: no se importa.'); $litrosComb = 0.0; }
            if ($litrosComb > 0 && $vehiculo === null) { $avisar($f, 'la carga de combustible no tiene camioneta: no se importa.'); $litrosComb = 0.0; }

            if ($simular) {
                $r['turnos']++;
                foreach ($servicios as $s) { $r[$s['tipo'] === 'limpieza' ? 'banios' : 'desagotes']++; $r['fotos'] += count($s['fotos']); }
                if ($litrosComb > 0) $r['cargas']++;
                continue;
            }

            // Las fotos primero, a su nombre definitivo: si algo falla después,
            // la próxima corrida pisa el mismo archivo.
            $guardadas = [];
            foreach ($servicios as $s) {
                foreach ($s['fotos'] as $cat => $urlFoto) {
                    $foto = self::foto($urlFoto, $hostFotos, $clave, self::uuid('foto', $id, $s['orden'], $cat));
                    if (is_string($foto)) { $avisar($f, 'la foto ' . $cat . ' del punto ' . $s['orden'] . ' no se pudo bajar (' . $foto . '): queda pendiente.'); continue; }
                    $guardadas[$s['uuid']][$cat] = $foto;
                }
            }

            try {
                Db::txReintentable(static function () use ($f, $id, $campana, $fecha, $turno, $turnoUuid, $inicio, $chofer, $vehiculo, $servicios, $guardadas, $litrosComb): void {
                    $j = Db::col('SELECT id FROM jornada WHERE fecha = :f AND campana_id = :c FOR UPDATE', [':f' => $fecha, ':c' => $campana['id']]);
                    if ($j === null) {
                        Db::q("INSERT INTO jornada (fecha, ruta_id, campana_id, vehiculo_id, chofer_id, estado, creado_utc)
                               VALUES (:f, NULL, :c, :v, :ch, 'cerrada', UTC_TIMESTAMP())",
                              [':f' => $fecha, ':c' => $campana['id'], ':v' => $vehiculo, ':ch' => $chofer]);
                        $j = Db::insertarId();
                    }
                    $j = (int) $j;
                    // Sin chofer, cualquier chofer veía sus fotos (revisión de la Fase 5).
                    Db::q('UPDATE jornada SET chofer_id = COALESCE(chofer_id, :c) WHERE id = :j', [':c' => $chofer, ':j' => $j]);
                    if (Db::col('SELECT id FROM turno WHERE jornada_id = :j AND turno = :t', [':j' => $j, ':t' => $turno]) !== null) {
                        throw new ErrorConflicto('ya hay un turno ' . $turno . ' ese día en la plataforma: no se pisa.', 'TURNO_REPETIDO');
                    }
                    // La app de Juli no guardaba el fin: va el último punto (o el inicio), y origen lo dice (0039).
                    $fin = max([$inicio, ...array_column($servicios, 'hora')]);
                    Db::q("INSERT INTO turno (uuid, jornada_id, turno, chofer_id, vehiculo_id, estado, origen, inicio_utc, fin_utc, ultimo_del_dia, creado_utc)
                           VALUES (:u, :j, :t, :c, :v, 'cerrado', 'juli', :i, :f, 0, UTC_TIMESTAMP())",
                          [':u' => $turnoUuid, ':j' => $j, ':t' => $turno, ':c' => $chofer, ':v' => $vehiculo, ':i' => $inicio, ':f' => $fin]);

                    // Una parada por sitio: la que ya tenga la jornada, o una agregada.
                    $paradas = [];
                    foreach ($servicios as $s) {
                        if (!isset($paradas[$s['sitio']])) {
                            $p = Db::col('SELECT id FROM parada_ejecucion WHERE jornada_id = :j AND sitio_id = :s ORDER BY orden LIMIT 1', [':j' => $j, ':s' => $s['sitio']]);
                            if ($p === null) {
                                $orden = (int) Db::col('SELECT COALESCE(MAX(orden), 0) + 1 FROM parada_ejecucion WHERE jornada_id = :j', [':j' => $j]);
                                Db::q("INSERT INTO parada_ejecucion (jornada_id, sitio_id, orden, cantidad_plan, cantidad_real, estado, origen, agregada, arribo_utc, cierre_utc)
                                       VALUES (:j, :s, :o, 0, 0, 'ejecutada', 'manual', 1, :a, :c)",
                                      [':j' => $j, ':s' => $s['sitio'], ':o' => $orden, ':a' => $s['hora'], ':c' => $s['hora']]);
                                $p = Db::insertarId();
                            }
                            $paradas[$s['sitio']] = (int) $p;
                        }
                        $pid = $paradas[$s['sitio']];
                        $activo = $s['tipo'] === 'limpieza' ? Servicio::resolverActivo((string) $s['numero'], $s['sitio'], (int) $campana['id']) : null;
                        Db::q("INSERT INTO servicio_unidad (uuid, jornada_id, parada_id, turno_uuid, tipo, numero, activo_id, fuera_inventario, litros,
                                                            lat, lon, hora_utc, fotos_esperadas, estado, chofer_id, creado_utc)
                               VALUES (:u, :j, :p, :t, :ti, :n, :a, :fi, :l, :la, :lo, :h, :fe, 'vigente', :c, UTC_TIMESTAMP())",
                              [':u' => $s['uuid'], ':j' => $j, ':p' => $pid, ':t' => $turnoUuid, ':ti' => $s['tipo'], ':n' => $s['numero'], ':a' => $activo,
                               ':fi' => $s['tipo'] === 'limpieza' && $activo === null ? 1 : 0, ':l' => $s['litros'], ':la' => $s['lat'], ':lo' => $s['lon'],
                               ':h' => $s['hora'], ':fe' => $s['tipo'] === 'limpieza' ? 2 : 0, ':c' => $chofer]);
                        Db::q("UPDATE parada_ejecucion SET estado = 'ejecutada', cantidad_real = COALESCE(cantidad_real, 0) + :b,
                                      arribo_utc = LEAST(COALESCE(arribo_utc, :h1), :h2), cierre_utc = GREATEST(COALESCE(cierre_utc, :h3), :h4)
                                WHERE id = :p",
                              [':b' => $s['tipo'] === 'limpieza' ? 1 : 0, ':h1' => $s['hora'], ':h2' => $s['hora'], ':h3' => $s['hora'], ':h4' => $s['hora'], ':p' => $pid]);
                        foreach ($guardadas[$s['uuid']] ?? [] as $cat => $foto) {
                            Db::q("INSERT INTO evidencia (uuid, parada_id, servicio_uuid, jornada_id, tipo, categoria, ruta_relativa, sha256, bytes,
                                                          bytes_esperados, mime, offset_bytes, completa, creado_utc)
                                   VALUES (:u, :p, :s, :j, 'foto', :c, :r, :h, :b, :b2, :m, :b3, 1, UTC_TIMESTAMP())",
                                  [':u' => $foto['uuid'], ':p' => $pid, ':s' => $s['uuid'], ':j' => $j, ':c' => $cat, ':r' => $foto['ruta'],
                                   ':h' => $foto['sha256'], ':b' => $foto['bytes'], ':b2' => $foto['bytes'], ':m' => $foto['mime'], ':b3' => $foto['bytes']]);
                        }
                    }
                    if ($litrosComb > 0) {
                        Db::q("INSERT INTO carga_combustible (uuid, vehiculo_id, jornada_id, turno_uuid, fecha, litros, chofer_id, estado, cargado_utc, creado_utc)
                               VALUES (:u, :v, :j, :t, :f, :l, :c, 'vigente', :h, UTC_TIMESTAMP())",
                              [':u' => self::uuid('carga', $id), ':v' => $vehiculo, ':j' => $j, ':t' => $turnoUuid, ':f' => $fecha, ':l' => $litrosComb,
                               ':c' => $chofer, ':h' => $inicio]);
                    }
                });
            } catch (ErrorConflicto $e) {
                $r['omitidas']++;
                $avisar($f, $e->getMessage());
                continue;
            } catch (PDOException $e) {
                // Una fila rara no corta la corrida ni la deja trabada en ésa
                // para siempre (revisión de la Fase 5).
                $r['omitidas']++;
                $avisar($f, 'no se pudo guardar (' . substr($e->getMessage(), 0, 120) . ').');
                continue;
            }
            $r['turnos']++;
            foreach ($servicios as $s) $r[$s['tipo'] === 'limpieza' ? 'banios' : 'desagotes']++;
            $r['fotos'] += array_sum(array_map('count', $guardadas));
            if ($litrosComb > 0) $r['cargas']++;
        }

        if (!$simular) {
            Hash::auditar('importacion_juli', $campanaId, 'corrida', array_diff_key($r, ['avisos' => 1, 'al_sitio_de_la_campana' => 1]) +
                ['avisos' => count($r['avisos']), 'al_sitio_de_la_campana' => array_sum($r['al_sitio_de_la_campana'])]);
        }
        return $r;
    }

    /**
     * Baja una foto y la deja en la carpeta de evidencias. Devuelve sus datos
     * o, si no se pudo, el porqué. Sólo del mismo servidor que el Supabase:
     * una dirección de otro lado en una fila no hace que el servidor la pida.
     */
    private static function foto(string $url, ?string $host, ?string $clave, string $uuid): array|string
    {
        $p = parse_url($url);
        if (str_starts_with($url, 'data:')) {
            // Un turno rescatado de un teléfono en el corte (FJ.17) trae las
            // fotos adentro: no se baja nada.
            if (!preg_match('#^data:image/(jpeg|png|webp);base64,#', $url)) return 'no es una foto';
            if (strlen($url) > 20_000_000) return 'es demasiado grande';
            $bytes = base64_decode(substr($url, strpos($url, ',') + 1), true);
            if ($bytes === false) return 'no se pudo leer';
        } else {
            if ($host === null) return 'no se indicó de dónde bajar las fotos';
            $local = in_array($host, ['localhost', '127.0.0.1'], true);
            if (strtolower((string) ($p['host'] ?? '')) !== $host || !in_array($p['scheme'] ?? '', $local ? ['http', 'https'] : ['https'], true)) {
                return 'la dirección no es del Supabase de la app';
            }
            // La clave no viaja a las fotos públicas del bucket: no la necesitan.
            $publica = str_contains((string) ($p['path'] ?? ''), '/object/public/');
            try {
                $bytes = self::bajar($url, $clave === null || $publica ? [] : ['apikey: ' . $clave, 'Authorization: Bearer ' . $clave]);
            } catch (RuntimeException $e) {
                return $e->getMessage();
            }
        }
        [$ext, $mime] = match (true) {
            str_starts_with($bytes, "\xFF\xD8\xFF") => ['jpg', 'image/jpeg'],
            str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => ['webp', 'image/webp'],
            str_starts_with($bytes, "\x89PNG\r\n\x1A\n") => ['png', 'image/png'],
            default => [null, null],
        };
        if ($ext === null) return 'no es una foto';
        $raiz = (string) Config::get('rutas.evidencias', Config::priv() . '/evidencias');
        $relativa = 'juli/' . substr($uuid, 0, 2) . '/' . $uuid . '.' . $ext;
        if (!is_dir(dirname($raiz . '/' . $relativa))) @mkdir(dirname($raiz . '/' . $relativa), 0700, true);
        if (@file_put_contents($raiz . '/' . $relativa, $bytes) !== strlen($bytes)) return 'no se pudo guardar';
        return ['uuid' => $uuid, 'ruta' => $relativa, 'sha256' => hash('sha256', $bytes), 'bytes' => strlen($bytes), 'mime' => $mime];
    }

    // ------------------------------------------------------------------
    // Reconocer lo que escribió el chofer
    // ------------------------------------------------------------------

    /** Minúsculas, sin acentos ni espacios de más. */
    public static function normal(string $s): string
    {
        $s = strtr(mb_strtolower(trim($s)), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
        return preg_replace('/\s+/', ' ', $s) ?? $s;
    }

    /** El mapa en CSV: tipo,lo que dice Juli,lo que es en la plataforma. */
    public static function leerMapa(string $texto): array
    {
        $mapa = ['chofer' => [], 'patente' => [], 'ubicacion' => []];
        foreach (preg_split('/\R/', $texto) ?: [] as $linea) {
            $c = str_getcsv($linea, ',', '"', '');
            if (count($c) < 3 || !isset($mapa[self::normal($c[0])])) continue;
            $mapa[self::normal($c[0])][self::normal($c[1])] = trim($c[2]);
        }
        return $mapa;
    }

    private static function chofer(string $texto, array $mapa): ?int
    {
        $delMapa = isset($mapa[self::normal($texto)]);
        $buscado = $mapa[self::normal($texto)] ?? $texto;
        // Un número es un id sólo si lo puso la oficina en el mapa (revisión de
        // la Fase 5): escrito por el chofer, «3» no es el usuario 3.
        if ($delMapa && ctype_digit($buscado)) {
            $id = Db::col("SELECT id FROM usuario WHERE id = :i AND rol = 'chofer'", [':i' => (int) $buscado]);
            return $id === null ? null : (int) $id;
        }
        $iguales = array_values(array_filter(Db::todas("SELECT id, nombre FROM usuario WHERE rol = 'chofer'"),
            static fn($u) => self::normal((string) $u['nombre']) === self::normal($buscado)));
        return count($iguales) === 1 ? (int) $iguales[0]['id'] : null;
    }

    private static function vehiculo(string $texto, array $mapa): ?int
    {
        $limpia = static fn(string $p): string => strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $p) ?? '');
        $buscada = $limpia($mapa[self::normal($texto)] ?? $texto);
        if ($buscada === '') return null;
        foreach (Db::todas('SELECT id, patente FROM vehiculo') as $v) {
            if ($limpia((string) $v['patente']) === $buscada) return (int) $v['id'];
        }
        return null;
    }

    /** @return array{0: ?int, 1: bool} el sitio, y si se reconoció o es el de la campaña */
    private static function sitio(string $texto, array $mapa, array $campana): array
    {
        $delMapa = isset($mapa[self::normal($texto)]);
        $buscado = $mapa[self::normal($texto)] ?? $texto;
        // Un número es un sitio sólo si lo puso la oficina en el mapa, y del
        // cliente de la campaña (revisión de la Fase 5): «3» escrito por el
        // chofer caía en el sitio 3 de otro cliente y entraba en su certificación.
        if ($delMapa && ctype_digit($buscado)) {
            $id = Db::col('SELECT id FROM sitio WHERE id = :i AND (:c1 IS NULL OR cliente_id = :c2)',
                          [':i' => (int) $buscado, ':c1' => $campana['cliente_id'], ':c2' => $campana['cliente_id']]);
            if ($id !== null) return [(int) $id, true];
        }
        if ($campana['cliente_id'] !== null) {
            $iguales = array_values(array_filter(
                Db::todas('SELECT id, nombre FROM sitio WHERE cliente_id = :c AND activo = 1', [':c' => $campana['cliente_id']]),
                static fn($s) => self::normal((string) $s['nombre']) === self::normal($buscado)));
            if (count($iguales) === 1) return [(int) $iguales[0]['id'], true];
        }
        return [$campana['sitio_id'] === null ? null : (int) $campana['sitio_id'], false];
    }

    /**
     * Las fotos de un turno ya importado que todavía no están: se bajan y se
     * guardan como la primera vez, con el mismo uuid. Devuelve cuántas entraron.
     */
    private static function recuperarFotos(array $f, string $id, ?string $hostFotos, ?string $clave, callable $avisar): int
    {
        $n = 0;
        $vistos = [];
        foreach (is_array($f['puntos_atendidos'] ?? null) ? $f['puntos_atendidos'] : [] as $k => $p) {
            $orden = (string) ($p['orden'] ?? $k + 1);
            if (isset($vistos[$orden])) $orden .= '-' . $k;
            $vistos[$orden] = true;
            $s = Db::una('SELECT uuid, parada_id, jornada_id FROM servicio_unidad WHERE uuid = :u', [':u' => self::uuid('servicio', $id, $orden)]);
            if ($s === null) continue;
            foreach (['exterior' => 'foto_exterior', 'interior' => 'foto_interior'] as $cat => $campo) {
                if (!is_string($p[$campo] ?? null) || $p[$campo] === '') continue;
                $uuidFoto = self::uuid('foto', $id, $orden, $cat);
                if (Db::col('SELECT id FROM evidencia WHERE uuid = :u', [':u' => $uuidFoto]) !== null) continue;
                $foto = self::foto($p[$campo], $hostFotos, $clave, $uuidFoto);
                if (is_string($foto)) { $avisar($f, 'la foto ' . $cat . ' del punto ' . $orden . ' sigue sin bajar (' . $foto . ').'); continue; }
                Db::q("INSERT INTO evidencia (uuid, parada_id, servicio_uuid, jornada_id, tipo, categoria, ruta_relativa, sha256, bytes,
                                              bytes_esperados, mime, offset_bytes, completa, creado_utc)
                       VALUES (:u, :p, :s, :j, 'foto', :c, :r, :h, :b, :b2, :m, :b3, 1, UTC_TIMESTAMP())",
                      [':u' => $foto['uuid'], ':p' => $s['parada_id'], ':s' => $s['uuid'], ':j' => $s['jornada_id'], ':c' => $cat, ':r' => $foto['ruta'],
                       ':h' => $foto['sha256'], ':b' => $foto['bytes'], ':b2' => $foto['bytes'], ':m' => $foto['mime'], ':b3' => $foto['bytes']]);
                $n++;
            }
        }
        return $n;
    }

    /** Un uuid que sale siempre igual de lo mismo: la idempotencia. */
    private static function uuid(string ...$partes): string
    {
        $h = sha1('camca-juli|' . implode('|', $partes));
        return sprintf('%s-%s-5%s-%x%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 13, 3),
            8 | (hexdec($h[16]) & 3), substr($h, 17, 3), substr($h, 20, 12));
    }
}
