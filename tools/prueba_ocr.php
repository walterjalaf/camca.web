<?php
declare(strict_types=1);

/**
 * Verificación ejecutable del paso F4.4 (piloto de OCR de remitos en papel).
 *
 * Contra la API de Claude SIMULADA (tools/ocr_mock.php), que controla la forma
 * del pedido como la real. Lo que se prueba:
 *   - que el pedido sale bien armado: imagen en base64, salida estructurada,
 *     modelo configurado, clave en la cabecera y nunca en el navegador;
 *   - que NADA se auto-confirma: la extracción deja un borrador y el registro
 *     sólo nace de una validación humana, que guarda qué corrigió;
 *   - que el costo por remito se calcula exacto con los tokens informados;
 *   - que una caída (529) se reintenta, y un rechazo o una clave mala dejan
 *     un error del que la persona puede seguir transcribiendo a mano;
 *   - que el medidor del piloto (tools/piloto_ocr.php) cuenta bien: contra el
 *     simulado, que tiene tres errores fijados, tiene que dar exactamente eso.
 *
 * La precisión y el costo REALES se miden con la clave: ver docs/PILOTO-OCR.md.
 *
 * Uso:
 *   CAMCA_PRIV=/ruta/a/camca_priv  php tools/prueba_ocr.php
 */

require __DIR__ . '/_prueba.php';

const CLAVE = 'sk-ant-PRUEBA-7d1c2b9a4e6f8a0b1c3d5e7f9a1b3c5d-NO-SALE';

$mockDir = str_replace('\\', '/', sys_get_temp_dir()) . '/camca_ocr_mock_' . getmypid();
@mkdir($mockDir, 0777, true);
file_put_contents($mockDir . '/clave.txt', CLAVE);
@unlink($mockDir . '/pedidos.log');
@unlink($mockDir . '/caidas.txt');
$puerto = random_int(41000, 49000);
$mock = proc_open(PHP_BINARY . ' -S 127.0.0.1:' . $puerto . ' ' . escapeshellarg(__DIR__ . '/ocr_mock.php'),
    [0 => ['pipe', 'r'], 1 => ['file', $mockDir . '/mock.log', 'a'], 2 => ['file', $mockDir . '/mock.log', 'a']], $tub, null,
    array_merge(getenv(), ['OCR_MOCK_DIR' => $mockDir]));
register_shutdown_function(static function () use ($mock) {
    $e = proc_get_status($mock);
    if (PHP_OS_FAMILY === 'Windows') exec('taskkill /F /T /PID ' . (int) $e['pid'] . ' 2>NUL'); else proc_terminate($mock);
});
for ($i = 0; $i < 40 && @fsockopen('127.0.0.1', $puerto) === false; $i++) usleep(150000);
$url = "http://127.0.0.1:$puerto/v1/messages";

Prueba::preparar('camca_prueba_f44', ['ocr' => ['anthropic_api_key' => CLAVE, 'url' => $url]]);
$ok = [Prueba::class, 'ok'];
$titulo = [Prueba::class, 'titulo'];
$S = Prueba::supervisor('coord@camca.test', 'supervisor');
$codigo = static fn(array $r) => $r['json']['error']['codigo'] ?? ('HTTP ' . $r['estado']);
$subir = static function (string $bytes, string $nombre = 'remito.jpg', ?string $token = null) use ($S): array {
    $ch = curl_init(Prueba::servidor() . '/api/v1/ocr/remito');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => $bytes, CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Bearer ' . ($token ?? $S['token']), 'Content-Type: image/jpeg',
                               'X-Camca-Nombre: ' . rawurlencode($nombre)]]);
    $c = (string) curl_exec($ch);
    $e = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['estado' => $e, 'json' => json_decode($c, true), 'cuerpo' => $c];
};
$post = static fn(string $r, array $d) => Prueba::http('POST', '/api/v1/ocr/' . $r, $d, $S['token']);
$get = static fn(string $r) => Prueba::http('GET', '/api/v1/ocr/' . $r, null, $S['token']);
$set = json_decode((string) file_get_contents(__DIR__ . '/ocr_set/etiquetas.json'), true);
$foto = static fn(int $n) => (string) file_get_contents(__DIR__ . '/ocr_set/' . $set[$n - 1]['archivo']);
$etiqueta = static fn(int $n) => $set[$n - 1]['campos'];
$registros = static fn() => (int) Db::col('SELECT COUNT(*) FROM remito_papel');

// ===========================================================================
$titulo('1. El set etiquetado');
$ok(count($set) === 16 && array_filter($set, static fn($e) => !is_file(__DIR__ . '/ocr_set/' . $e['archivo'])) === [],
    'dieciséis fotos de remitos en papel, cada una con su etiqueta');
$casos = array_column($set, 'caso');
$ok(count(array_filter($casos, static fn($c) => preg_match('/torcido|poca luz|tachada|sin firma|dos cifras|arrugado|lejana/', $c))) >= 9,
    'con los casos difíciles: torcidas, poca luz, tachadura, sin firma, año de dos cifras', implode(' · ', array_slice($casos, 0, 7)) . '…');

// ===========================================================================
$titulo('2. Foto → borrador, y nada más');
$r = $subir($foto(1), 'remito uno.jpg');
$id1 = (int) ($r['json']['datos']['id'] ?? 0);
$b = $r['json']['datos'] ?? [];
$ok($r['estado'] === 201 && ($b['estado'] ?? '') === 'borrador', 'la foto sube y vuelve con un BORRADOR', $b['estado'] ?? ($r['cuerpo'] ?? ''));
$ok(Ocr::comparar($etiqueta(1), $b['borrador'] ?? []) === array_fill_keys(Ocr::CAMPOS, true), 'con los nueve campos de la etiqueta');
$ok($registros() === 0, 'y el registro sigue vacío: el modelo no confirma nada');
$ok(($b['tokens_entrada'] ?? 0) === 1500 && ($b['tokens_salida'] ?? 0) === 180 && ($b['costo_usd_micros'] ?? 0) === 1500 * 5 + 180 * 25,
    'costo del remito con los tokens informados y el precio de claude-opus-5: 0,012 USD', (string) ($b['costo_usd_micros'] ?? ''));
$ok(Ocr::costoMicros('claude-sonnet-5', 1_000_000, 1_000_000) === 12_000_000 && Ocr::costoMicros('claude-opus-5', 1000, 0, 1000, 1000) === 5000 + 6250 + 500,
    'la cuenta de costo por modelo, y con caché escrita (×1,25) y leída (×0,1)');
$ok((int) Db::col('SELECT COUNT(*) FROM auditoria WHERE entidad = \'ocr_remito\' AND entidad_id = :i AND accion = \'borrador\'', [':i' => $id1]) === 1,
    'el borrador deja su eslabón de auditoría con el modelo y el costo');
$img = Prueba::http('GET', '/api/v1/ocr/remito/' . $id1 . '/imagen', null, $S['token']);
$ok($img['estado'] === 200 && $img['cuerpo'] === $foto(1) && ($img['cabeceras']['content-type'] ?? '') === 'image/jpeg', 'la foto se ve igual al lado del borrador');

// ===========================================================================
$titulo('3. La validación humana: la única puerta al registro');
$e3 = $etiqueta(3);
$r = $subir($foto(3));
$id3 = (int) ($r['json']['datos']['id'] ?? 0);
$ok(($r['json']['datos']['borrador']['cantidad'] ?? 0) === $e3['cantidad'] + 3 && in_array('cantidad', $r['json']['datos']['dudosos'] ?? [], true),
    'con poca luz el modelo lee mal la cantidad, y la marca como dudosa');
$ok($post('remito/' . $id3 . '/validar', ['fecha' => $e3['fecha'], 'cliente' => $e3['cliente'], 'servicio' => $e3['servicio']])['estado'] === 422,
    'validar sin cantidad ni firma: 422, la persona tiene que decir todo');
$datos3 = array_intersect_key($e3, array_flip(Ocr::CAMPOS));
$r = $post('remito/' . $id3 . '/validar', $datos3);
$ok($r['estado'] === 200 && ($r['json']['datos']['corregidos'] ?? null) === ['cantidad'], 'la persona corrige la cantidad y valida: queda que corrigió «cantidad»');
$reg = Db::una('SELECT * FROM remito_papel WHERE ocr_id = :i', [':i' => $id3]);
$ok($reg !== null && (int) $reg['cantidad'] === $e3['cantidad'] && (int) $reg['validado_por'] === $S['id'], 'el registro nace con lo que dijo la persona, y quién');
$cliente = Db::col('SELECT id FROM cliente WHERE nombre = :n', [':n' => $e3['cliente']]);
$ok($cliente === null || (int) $reg['cliente_id'] === (int) $cliente, 'atado al cliente del maestro cuando el nombre coincide', (string) ($reg['cliente_id'] ?? 'sin maestro'));
$ok($codigo($post('remito/' . $id3 . '/validar', $datos3)) === 'OCR_NO_VALIDABLE', 'una foto validada no se valida dos veces');
// Otra foto del mismo papel (bytes distintos: el simulado no la reconoce y
// devuelve un borrador vacío).
$r = $subir($foto(1) . 'otra toma');
$idOtra = (int) ($r['json']['datos']['id'] ?? 0);
$ok($post('remito/' . $id1 . '/validar', array_intersect_key($etiqueta(1), array_flip(Ocr::CAMPOS)))['estado'] === 200,
    'la primera foto del remito 1 se valida sin corregir nada');
$ok($codigo($post('remito/' . $idOtra . '/validar', array_intersect_key($etiqueta(1), array_flip(Ocr::CAMPOS)))) === 'REMITO_YA_CARGADO',
    'otra foto del mismo remito (mismo número y fecha) se rechaza: ya está cargado');
foreach ([
    'un «validado» sin quién lo validó' => "UPDATE ocr_remito SET estado = 'validado', validado_por = NULL WHERE id = $idOtra",
    'un registro sin quién lo validó' => "INSERT INTO remito_papel (ocr_id, fecha, cliente, servicio, cantidad, firmado, creado_utc) VALUES ($idOtra, '2026-01-01', 'X', 'limpieza', 1, 1, UTC_TIMESTAMP())",
] as $que => $sql) {
    try { Db::q($sql); $ok(false, 'la base rechaza ' . $que); }
    catch (PDOException) { $ok(true, 'la base rechaza ' . $que . ', aun por SQL directo'); }
}

// ===========================================================================
$titulo('4. Cuando el modelo no ayuda, la persona sigue');
$r = $subir("\xFF\xD8\xFF\xE0" . 'RECHAZO' . str_repeat('x', 64));
$ok(($r['json']['datos']['estado'] ?? '') === 'error' && str_contains((string) ($r['json']['datos']['error'] ?? ''), 'rechazo'),
    'un rechazo del modelo deja la foto en «error», con el motivo', (string) ($r['json']['datos']['error'] ?? ''));
$idRech = (int) $r['json']['datos']['id'];
$ok($post('remito/' . $idRech . '/validar', ['fecha' => '2026-08-01', 'cliente' => 'Adaro Claudio', 'servicio' => 'limpieza', 'cantidad' => 2,
                                              'firmado' => true])['estado'] === 200,
    'y la persona la transcribe a mano sobre el mismo formulario');
$ok(json_decode((string) Db::col('SELECT corregidos_json FROM ocr_remito WHERE id = :i', [':i' => $idRech]), true) === Ocr::CAMPOS,
    'sin borrador, cuenta como nueve campos a mano (no infla la precisión)');
$antes = substr_count((string) @file_get_contents($mockDir . '/pedidos.log'), "\n");
$r = $subir("\xFF\xD8\xFF\xE0" . 'CAIDA' . str_repeat('y', 64));
$despues = substr_count((string) @file_get_contents($mockDir . '/pedidos.log'), "\n");
$ok(($r['json']['datos']['estado'] ?? '') === 'borrador' && $despues - $antes === 2, 'la API sobrecargada (529): se reintenta una vez y sale', ($despues - $antes) . ' pedidos');
file_put_contents($mockDir . '/clave.txt', 'otra-clave');
$r = $subir($foto(5));
$idMala = (int) ($r['json']['datos']['id'] ?? 0);
$ok(($r['json']['datos']['estado'] ?? '') === 'error' && str_contains((string) $r['json']['datos']['error'], '401'), 'con una clave rechazada: «error», dice 401');
file_put_contents($mockDir . '/clave.txt', CLAVE);
$r = $post('remito/' . $idMala . '/reprocesar', []);
$ok(($r['json']['datos']['estado'] ?? '') === 'borrador' && ($r['json']['datos']['intentos'] ?? 0) === 2, 'arreglada la clave, se reprocesa y queda el borrador');
$ok($codigo($post('remito/' . $idMala . '/reprocesar', [])) === 'OCR_YA_PROCESADO', 'un borrador no se vuelve a mandar (costaría de nuevo)');
$ok($subir('no soy una foto')['estado'] === 422 && $subir("\xFF\xD8\xFF" . str_repeat('z', Ocr::MAX_BYTES + 10))['estado'] === 422,
    'algo que no es JPG/PNG, o de más de 5 MB: 422 sin gastar un pedido');
$ok($post('remito/' . $idMala . '/descartar', ['motivo' => 'Foto repetida'])['estado'] === 200, 'una foto se puede descartar con motivo');

// ===========================================================================
$titulo('4b. Lo que cuesta plata no se paga dos veces (revisión de la Fase 4)');
$pedidos = static fn() => substr_count((string) @file_get_contents($mockDir . '/pedidos.log'), "\n");
$antes = $pedidos();
$r = $subir($foto(3));
$ok(($r['json']['datos']['repetida'] ?? false) === true && (int) ($r['json']['datos']['id'] ?? 0) === $id3 && $pedidos() === $antes,
    'la misma foto otra vez devuelve la que había, sin volver a llamar a la API');
$r = $subir("\xFF\xD8\xFF\xE0" . 'RECHAZO' . 'segunda');
$idRes = (int) ($r['json']['datos']['id'] ?? 0);
Db::q("UPDATE ocr_remito SET estado = 'procesando', procesando_desde = UTC_TIMESTAMP() WHERE id = :i", [':i' => $idRes]);
$antes = $pedidos();
$ok($codigo($post('remito/' . $idRes . '/reprocesar', [])) === 'OCR_YA_PROCESADO' && $pedidos() === $antes,
    'una foto que se está leyendo no se manda de nuevo: la reserva es de un solo UPDATE');
Db::q("UPDATE ocr_remito SET procesando_desde = UTC_TIMESTAMP() - INTERVAL 20 MINUTE WHERE id = :i", [':i' => $idRes]);
$r = $post('remito/' . $idRes . '/reprocesar', []);
$ok(($r['json']['datos']['intentos'] ?? 0) === 2 && $pedidos() === $antes + 1, 'una reserva de hace 20 minutos (el proceso murió) vence y se puede volver a leer');
$idPend = (int) ($subir("\xFF\xD8\xFF\xE0" . 'RECHAZO' . 'tercera')['json']['datos']['id'] ?? 0);
Db::q("UPDATE ocr_remito SET estado = 'procesando', procesando_desde = UTC_TIMESTAMP() WHERE id = :i", [':i' => $idPend]);
$ok($post('remito/' . $idPend . '/validar', ['fecha' => '2026-08-02', 'cliente' => 'Adaro Claudio', 'servicio' => 'limpieza', 'cantidad' => 1,
                                              'firmado' => false])['estado'] === 200,
    'mientras el modelo lee, la persona la puede transcribir a mano: gana la persona');
$r = $subir($foto(2));
$e1 = $etiqueta(1);
$ok($codigo($post('remito/' . $r['json']['datos']['id'] . '/validar', ['numero' => '1-' . ltrim(substr($e1['numero'], 5), '0')] + array_intersect_key($e1, array_flip(Ocr::CAMPOS)))) === 'REMITO_YA_CARGADO',
    'el mismo remito escrito «1-4500» en vez de «0001-00004500»: ya está cargado');
$cfgOcr = ['anthropic_api_key' => CLAVE, 'url' => $url];
Prueba::escribirConfig(['ocr' => $cfgOcr + ['tope_diario_usd' => 0.00001]]);
$antes = $pedidos();
$r = $subir($foto(9));
$ok(($r['json']['datos']['estado'] ?? '') === 'error' && str_contains((string) ($r['json']['datos']['error'] ?? ''), 'tope') && $pedidos() === $antes,
    'con el tope de gasto del día alcanzado no se llama a la API: la foto queda para transcribir a mano', (string) ($r['json']['datos']['error'] ?? ''));
Prueba::escribirConfig(['ocr' => $cfgOcr]);

// ===========================================================================
$titulo('5. La clave no sale del servidor');
$donde = [];
foreach ([$get('remitos')['cuerpo'], $get('remito/' . $id1)['cuerpo']] as $i => $c) if (str_contains($c, CLAVE)) $donde[] = 'respuesta ' . $i;
foreach (glob(Prueba::$priv . '/logs/*') ?: [] as $f) if (str_contains((string) file_get_contents($f), CLAVE)) $donde[] = basename($f);
if ((int) Db::col('SELECT COUNT(*) FROM auditoria WHERE contenido LIKE :c', [':c' => '%' . CLAVE . '%']) > 0) $donde[] = 'auditoría';
$dist = 0;
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(Prueba::$raiz . '/dist', FilesystemIterator::SKIP_DOTS)) as $f) {
    if (str_contains((string) file_get_contents((string) $f), 'sk-ant-')) $dist++;
}
$ok($donde === [] && $dist === 0, 'ni en las respuestas, ni en los logs, ni en la auditoría, ni en dist/', implode(', ', $donde));
$ok(Ocr::esquema()['additionalProperties'] === false && Ocr::esquema()['required'] === [...Ocr::CAMPOS, 'dudosos'],
    'el esquema de salida estructurada pide los nueve campos más «dudosos», sin campos de más');

// ===========================================================================
$titulo('6. La medición en operación');
$m = $get('remitos')['json']['datos']['medicion'] ?? [];
$ok(($m['validados_con_borrador'] ?? 0) === 2 && ($m['precision_por_campo']['cantidad'] ?? 0) == 0.5 && ($m['precision_por_campo']['cliente'] ?? 0) == 1.0,
    'de lo que validaron personas: la cantidad se corrigió 1 de 2 veces (50 %), el cliente nunca', json_encode($m['precision_por_campo'] ?? null));
$ok(($m['costo_promedio_usd_micros'] ?? 0) > 0 && ($m['procesadas'] ?? 0) >= 4, 'y el costo promedio de lo procesado', ($m['costo_promedio_usd_micros'] ?? 0) . ' µUSD');

// ===========================================================================
$titulo('7. El medidor del piloto cuenta bien');
$out = [];
$tmpSalida = Prueba::$priv . '/piloto';
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/piloto_ocr.php') . ' --clave=' . escapeshellarg(CLAVE) . ' --url=' . escapeshellarg($url)
     . ' --salida=' . escapeshellarg($tmpSalida) . ' 2>&1', $out, $cod);
$res = json_decode((string) @file_get_contents((glob($tmpSalida . '/resultados-*.json') ?: [''])[0]), true) ?? [];
$ok($cod === 0 && ($res['procesadas'] ?? 0) === 16, 'corre las 16 fotos contra el simulado', 'salida ' . $cod);
$ok(($res['precision_por_campo']['cantidad'] ?? 0) == round(15 / 16, 4) && ($res['precision_por_campo']['cliente'] ?? 0) == round(15 / 16, 4)
    && ($res['precision_por_campo']['fecha'] ?? 0) == round(15 / 16, 4) && ($res['precision_por_campo']['numero'] ?? 0) == 1.0,
    'y encuentra exactamente los tres errores fijados: cantidad, cliente y fecha, 15 de 16 cada uno', json_encode($res['precision_por_campo'] ?? null));
$ok(($res['errores_marcados_dudosos'] ?? null) == round(1 / 3, 4) && ($res['remitos_perfectos'] ?? 0) === 13,
    'de los tres, uno venía marcado como dudoso; 13 remitos salen perfectos');
$ok(abs(($res['costo_por_remito_usd'] ?? 0) - 0.012) < 1e-9 && is_file($tmpSalida . '/RESULTADOS.md'), 'costo por remito 0,012 USD y el resumen en Markdown');
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/piloto_ocr.php') . ' 2>&1', $out2, $cod2);
$ok(getenv('ANTHROPIC_API_KEY') !== false || $cod2 === 2, 'sin clave, el medidor no inventa números: sale con 2 y dice cómo correrlo');

// ===========================================================================
$titulo('8. Aislamiento y trazas');
$C = Sesion::crear((int) Prueba::supervisor('chofer@camca.test', 'chofer')['id'], 'chofer');
$ok(Prueba::http('GET', '/api/v1/ocr/remitos', null, $C['token'])['estado'] === 403, 'un chofer no entra (403)');
$ok(Auditoria::verificarCadena()['problemas'] === [], 'la cadena de auditoría verifica entera');
$ok(Prueba::errores500() === 0, 'cero respuestas 500 en toda la prueba', (string) Prueba::errores500());

Prueba::fin();
