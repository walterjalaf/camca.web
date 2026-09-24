<?php
declare(strict_types=1);

/**
 * Verificación ejecutable del paso F4.1 (documentos controlados, ISO 14001
 * §7.5.3).
 *
 * Lo que el plan pide: un documento vencido se marca, y la historia de
 * versiones queda. Además se prueba lo que hace que un documento sea
 * «controlado» y no un archivo en una carpeta: una sola versión vigente
 * (también contra la base y contra seis aprobaciones a la vez), que lo
 * aprobado es exactamente lo que se abre, que lo apruebe otra persona, y que
 * la distribución pida tomar conocimiento de cada versión nueva.
 *
 * Uso:
 *   CAMCA_PRIV=/ruta/a/camca_priv  php tools/prueba_sga_documentos.php
 */

require __DIR__ . '/_prueba.php';

Prueba::preparar('camca_prueba_f41');
$ok = [Prueba::class, 'ok'];
$titulo = [Prueba::class, 'titulo'];
$A = Prueba::supervisor('direccion@camca.test', 'admin');
$A2 = Prueba::supervisor('gerencia@camca.test', 'admin');
$S = Prueba::supervisor('coord@camca.test', 'supervisor');
$get = static fn(string $r, string $t) => Prueba::http('GET', '/api/v1/sga/' . $r, null, $t);
$post = static fn(string $r, array $d, string $t) => Prueba::http('POST', '/api/v1/sga/' . $r, $d, $t);
$codigo = static fn(array $r) => $r['json']['error']['codigo'] ?? ('HTTP ' . $r['estado']);

/** Sube bytes crudos, como lo hace el panel. */
$subir = static function (int $versionId, string $bytes, string $nombre, string $token): array {
    $ch = curl_init(Prueba::servidor() . '/api/v1/sga/version/' . $versionId . '/archivo');
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => $bytes, CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Bearer ' . $token,
                               'Content-Type: application/pdf', 'X-Camca-Nombre: ' . rawurlencode($nombre)],
    ]);
    $cuerpo = (string) curl_exec($ch);
    $estado = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['estado' => $estado, 'json' => json_decode($cuerpo, true)];
};
$pdf = static fn(string $texto) => "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[]/Count 0>>endobj\n% "
    . $texto . "\ntrailer<</Root 1 0 R>>\n%%EOF\n";

// ===========================================================================
$titulo('1. Alta de un documento');
$r = $post('documento', ['codigo' => ' pr-amb-001 ', 'titulo' => 'Disposición de efluentes de baños químicos',
                         'tipo' => 'procedimiento', 'proceso' => 'Operación', 'responsable_id' => $S['id'], 'revision_meses' => 12], $S['token']);
$doc = (int) ($r['json']['datos']['id'] ?? 0);
$v1 = (int) ($r['json']['datos']['version_id'] ?? 0);
$ok($r['estado'] === 201 && ($r['json']['datos']['codigo'] ?? '') === 'PR-AMB-001', 'la coordinación da de alta PR-AMB-001, con el código normalizado');
$ok(Db::col('SELECT estado FROM sga_version WHERE id = :v', [':v' => $v1]) === 'borrador', 'nace con su v1 en borrador');
$ok($codigo($post('documento', ['codigo' => 'PR-AMB-001', 'titulo' => 'Otro', 'tipo' => 'procedimiento'], $S['token'])) === 'CODIGO_DUPLICADO',
    'el mismo código dos veces, no');
$ok($post('documento', ['codigo' => 'MAL CODIGO!', 'titulo' => 'Otro', 'tipo' => 'procedimiento'], $S['token'])['estado'] === 422
    && $post('documento', ['codigo' => 'X-1', 'titulo' => 'Otro', 'tipo' => 'inventado'], $S['token'])['estado'] === 422,
    'un código con espacios o un tipo inexistente, tampoco');

// ===========================================================================
$titulo('2. El archivo');
$ok($codigo($post('version/' . $v1 . '/enviar', [], $S['token'])) === 'SIN_ARCHIVO', 'no se envía a revisión sin archivo');
$ok($subir($v1, 'hola, no soy un PDF', 'x.pdf', $S['token'])['estado'] === 422, 'algo que no es PDF se rechaza');
$bytes1 = $pdf('PR-AMB-001 v1');
$r = $subir($v1, $bytes1, 'Procedimiento efluentes <v1>.pdf', $S['token']);
$ok($r['estado'] === 200 && ($r['json']['datos']['sha256'] ?? '') === hash('sha256', $bytes1), 'el PDF entra con su huella');
$ok(is_file(SgaDocumento::rutaArchivo(hash('sha256', $bytes1))), 'y queda en la carpeta privada, fuera del sitio');
$ok($post('version/' . $v1 . '/enviar', [], $S['token'])['estado'] === 200, 'la coordinación la envía a revisión');
$ok($codigo($subir($v1, $pdf('otra cosa'), 'y.pdf', $S['token'])) === 'VERSION_CERRADA', 'enviada, ya no acepta otro archivo');

// ===========================================================================
$titulo('3. Quién aprueba');
$ok($post('version/' . $v1 . '/aprobar', [], $S['token'])['estado'] === 403, 'la coordinación no aprueba');
$ok($post('version/' . $v1 . '/devolver', ['motivo' => 'Falta el anexo de plantas'], $A['token'])['estado'] === 200,
    'la dirección la devuelve con motivo');
$ok(Db::col('SELECT estado FROM sga_version WHERE id = :v', [':v' => $v1]) === 'borrador', 'y vuelve a borrador');
$subir($v1, $bytes1, 'Procedimiento efluentes v1.pdf', $S['token']);
$post('version/' . $v1 . '/enviar', [], $S['token']);
$ok($codigo($post('version/' . $v1 . '/descartar', ['motivo' => 'Ya no hace falta'], $S['token'])) === 'TRANSICION_INVALIDA',
    'en revisión no se descarta: se devuelve');
$destinatarios = [Prueba::supervisor('otro@camca.test', 'supervisor')['id'], $S['id']];
$chofer = Prueba::supervisor('chofer@camca.test', 'chofer')['id'];
$destinatarios[] = $chofer;
$ok($post('documento/' . $doc . '/destinatarios', ['usuarios' => $destinatarios], $S['token'])['estado'] === 200,
    'la lista de distribución: dos de la oficina y un chofer');
$cli = (int) Db::col("SELECT id FROM cliente ORDER BY id LIMIT 1");
Db::q("INSERT INTO usuario (nombre, email, rol, cliente_id, activo, creado_utc) VALUES ('Cliente', 'cli@x.test', 'cliente', :c, 1, UTC_TIMESTAMP())", [':c' => $cli]);
$usuCli = Db::insertarId();
$ok($post('documento/' . $doc . '/destinatarios', ['usuarios' => [$usuCli]], $S['token'])['estado'] === 422,
    'un cliente no recibe documentos internos');
$r = $post('version/' . $v1 . '/aprobar', [], $A['token']);
$hoy = SgaDocumento::hoy();
$ok($r['estado'] === 200 && ($r['json']['datos']['estado'] ?? '') === 'vigente', 'la dirección la aprueba: v1 vigente');
$ok(($r['json']['datos']['revisar_antes'] ?? '') === SgaDocumento::sumarMeses($hoy, 12), 'con la próxima revisión a 12 meses',
    $r['json']['datos']['revisar_antes'] ?? '—');
$ok((int) Db::col('SELECT COUNT(*) FROM sga_distribucion WHERE version_id = :v AND leida_utc IS NULL', [':v' => $v1]) === 3,
    'y los tres destinatarios tienen que tomar conocimiento');

// Autoaprobación: la dirección elabora un documento suyo y lo quiere aprobar.
$r = $post('documento', ['codigo' => 'POL-001', 'titulo' => 'Política ambiental', 'tipo' => 'politica'], $A['token']);
$pol = (int) $r['json']['datos']['id'];
$polV1 = (int) $r['json']['datos']['version_id'];
$subir($polV1, $pdf('Política'), 'politica.pdf', $A['token']);
$post('version/' . $polV1 . '/enviar', [], $A['token']);
$ok($codigo($post('version/' . $polV1 . '/aprobar', [], $A['token'])) === 'AUTOAPROBACION', 'quien la elaboró no la aprueba (S16)');
$ok($post('version/' . $polV1 . '/aprobar', [], $A2['token'])['estado'] === 200, 'la aprueba otra persona de la dirección');

// ===========================================================================
$titulo('4. Versión nueva e historia');
$r = $post('documento/' . $doc . '/version', ['cambios' => 'Se agrega la planta de Pocito'], $S['token']);
$v2 = (int) ($r['json']['datos']['version_id'] ?? 0);
$ok($r['estado'] === 201 && ($r['json']['datos']['version'] ?? 0) === 2, 'se abre la v2 en borrador');
$ok($codigo($post('documento/' . $doc . '/version', ['cambios' => 'Otra más'], $S['token'])) === 'VERSION_EN_CURSO',
    'no se abre otra mientras la v2 está en curso');
$bytes2 = $pdf('PR-AMB-001 v2 con Pocito');
$subir($v2, $bytes2, 'v2.pdf', $S['token']);
$post('version/' . $v2 . '/enviar', [], $S['token']);
$ok(Db::col('SELECT estado FROM sga_version WHERE id = :v', [':v' => $v1]) === 'vigente', 'mientras se revisa la v2, rige la v1');
$post('version/' . $v2 . '/aprobar', [], $A['token']);
$estados = Db::todas('SELECT version, estado FROM sga_version WHERE documento_id = :d ORDER BY version', [':d' => $doc]);
$ok(array_column($estados, 'estado') === ['obsoleta', 'vigente'], 'aprobada la v2, la v1 queda obsoleta', implode(', ', array_column($estados, 'estado')));
$ok((int) Db::col("SELECT COUNT(*) FROM sga_version WHERE documento_id = :d AND estado = 'vigente'", [':d' => $doc]) === 1, 'una sola vigente');
$h = $get('documento/' . $doc, $S['token'])['json']['datos'] ?? [];
$ok(count($h['versiones'] ?? []) === 2 && ($h['versiones'][1]['cambios'] ?? '') === 'Emisión inicial.'
    && ($h['versiones'][0]['cambios'] ?? '') === 'Se agrega la planta de Pocito',
    'la historia tiene las dos versiones con qué cambió en cada una');
$ok(($h['versiones'][1]['aprobado_por'] ?? '') !== '' && ($h['versiones'][1]['obsoleta_utc'] ?? null) !== null,
    'la v1 conserva quién la aprobó y cuándo dejó de regir');
$r = Prueba::http('GET', '/api/v1/sga/version/' . $v1 . '/archivo', null, $S['token']);
$ok($r['estado'] === 200 && hash('sha256', $r['cuerpo']) === hash('sha256', $bytes1) && str_starts_with($r['cabeceras']['content-type'] ?? '', 'application/pdf'),
    'la v1 obsoleta se sigue abriendo, byte a byte la que se aprobó');
$ok((int) Db::col('SELECT COUNT(*) FROM sga_distribucion WHERE version_id = :v AND leida_utc IS NULL', [':v' => $v2]) === 3,
    'la v2 pide tomar conocimiento de nuevo, aunque la v1 se hubiera leído');

// La base sostiene «una sola vigente» aunque alguien escriba SQL a mano.
try {
    Db::q("UPDATE sga_version SET estado = 'vigente', vigente = :d WHERE id = :v", [':d' => $doc, ':v' => $v1]);
    $ok(false, 'la base no admite dos vigentes del mismo documento');
} catch (PDOException) {
    $ok(true, 'la base no admite dos vigentes del mismo documento, ni por SQL directo');
}
try {
    Db::q("UPDATE sga_version SET estado = 'vigente' WHERE id = :v", [':v' => $v1]);
    $ok(false, 'ni una «vigente» sin la marca');
} catch (PDOException) {
    $ok(true, 'ni una «vigente» sin la marca que la hace única');
}

// ===========================================================================
$titulo('5. Vencimiento de la revisión');
$lista = static fn(string $t) => array_column($get('documentos', $t)['json']['datos']['documentos'] ?? [], null, 'codigo');
Db::q('UPDATE sga_version SET revisar_antes = :f WHERE id = :v', [':f' => gmdate('Y-m-d', strtotime($hoy . ' 12:00 UTC') - 86400), ':v' => $v2]);
$ok(($lista($S['token'])['PR-AMB-001']['vigente']['revision'] ?? null) === 'vencido', 'pasada la fecha de revisión, el documento figura VENCIDO');
Db::q('UPDATE sga_version SET revisar_antes = :f WHERE id = :v', [':f' => gmdate('Y-m-d', strtotime($hoy . ' 12:00 UTC') + 10 * 86400), ':v' => $v2]);
$ok(($lista($S['token'])['PR-AMB-001']['vigente']['revision'] ?? null) === 'por_vencer', 'a 10 días, «por vencer»');
$polVig = $lista($S['token'])['POL-001']['vigente'] ?? [];
$ok(array_key_exists('revision', $polVig) && $polVig['revision'] === null, 'la política recién aprobada, en fecha');
$ok($post('documento/' . $doc . '/confirmar', [], $S['token'])['estado'] === 403, 'la coordinación no confirma la vigencia');
$r = $post('documento/' . $doc . '/confirmar', [], $A['token']);
$ok($r['estado'] === 200 && ($r['json']['datos']['revisar_antes'] ?? '') === SgaDocumento::sumarMeses($hoy, 12)
    && Db::col('SELECT version FROM sga_version WHERE vigente = :d', [':d' => $doc]) == 2,
    'revisada sin cambios: la dirección corre la fecha sin crear una versión');
$ok(SgaDocumento::sumarMeses('2026-01-31', 1) === '2026-02-28' && SgaDocumento::sumarMeses('2027-11-30', 3) === '2028-02-29',
    'sumar meses cae al último día cuando el día no existe (y sabe de bisiestos)');

// ===========================================================================
$titulo('6. Toma de conocimiento');
$pend = $get('documentos', $S['token'])['json']['datos']['mis_pendientes'] ?? [];
$ok(count($pend) === 1 && ($pend[0]['version'] ?? 0) === 2, 'la coordinación ve que le falta leer la v2');
$ok($post('version/' . $v2 . '/conocimiento', [], $S['token'])['estado'] === 200, 'toma conocimiento desde el panel');
$ok(($get('documentos', $S['token'])['json']['datos']['mis_pendientes'] ?? [1]) === [], 'y deja de figurar como pendiente');
$ok($post('version/' . $v2 . '/conocimiento', ['usuario_id' => $chofer], $S['token'])['estado'] === 200,
    'la oficina registra que al chofer se le entregó en mano');
$fila = Db::una('SELECT leida_utc, registrada_por FROM sga_distribucion WHERE version_id = :v AND usuario_id = :u', [':v' => $v2, ':u' => $chofer]);
$ok($fila['leida_utc'] !== null && (int) $fila['registrada_por'] === $S['id'], 'y queda quién lo registró');
$ok($post('version/' . $v2 . '/conocimiento', ['usuario_id' => $A['id']], $S['token'])['estado'] === 404,
    'a quien no está en la distribución no se le registra nada');

// ===========================================================================
$titulo('6b. S16 de verdad (revisión de la Fase 4)');
// La coordinación abre la v3; la dirección sube SU propio PDF, la envía y la
// quiere aprobar ella misma. Con sólo «elaboró» pasaba.
$v3 = (int) ($post('documento/' . $doc . '/version', ['cambios' => 'Actualiza el plazo de descarga'], $S['token'])['json']['datos']['version_id'] ?? 0);
$subir($v3, $pdf('PR-AMB-001 v3 de la dirección'), 'v3.pdf', $A['token']);
$post('version/' . $v3 . '/enviar', [], $A['token']);
$ok($codigo($post('version/' . $v3 . '/aprobar', [], $A['token'])) === 'AUTOAPROBACION',
    'quien subió el PDF (aunque no haya abierto la versión) no la aprueba');
$ok($post('version/' . $v3 . '/aprobar', [], $A2['token'])['estado'] === 200, 'la aprueba otra persona de la dirección');
$otro = $destinatarios[0];
$ok($codigo($post('version/' . $v2 . '/conocimiento', ['usuario_id' => $otro], $S['token'])) === 'VERSION_NO_VIGENTE',
    'de la v2, que ya no rige, no se registra una toma de conocimiento (una pantalla vieja)');
$ok($post('version/' . $v3 . '/conocimiento', ['usuario_id' => $otro], $S['token'])['estado'] === 200, 'de la v3, sí');

// ===========================================================================
$titulo('7. Seis aprobaciones a la vez');
$r = $post('documento', ['codigo' => 'IT-004', 'titulo' => 'Carga de efluentes en planta', 'tipo' => 'instructivo'], $S['token']);
$it = (int) $r['json']['datos']['version_id'];
$subir($it, $pdf('IT-004'), 'it.pdf', $S['token']);
$post('version/' . $it . '/enviar', [], $S['token']);
$api = str_replace('\\', '/', Prueba::$api);
file_put_contents(Prueba::$priv . '/aprobar_concurrente.php', <<<PHP
<?php
require '$api/lib/bootstrap.php';
usleep(200000 - (int) (microtime(true) * 1e6) % 200000);
try { SgaDocumento::aprobar((int) \$argv[1], (int) \$argv[2]); echo 'aprobada', PHP_EOL; }
catch (ErrorConflicto \$e) { echo \$e->codigo, PHP_EOL; }
catch (Throwable \$e) { echo get_class(\$e), ' ', \$e->getMessage(), PHP_EOL; }
PHP);
$procs = [];
for ($i = 0; $i < 6; $i++) {
    $p = proc_open(Prueba::php() . ' ' . escapeshellarg(Prueba::$priv . '/aprobar_concurrente.php') . ' ' . $it . ' ' . $A['id'],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tub, null, array_merge(getenv(), ['CAMCA_PRIV' => Prueba::$priv]));
    $procs[] = [$p, $tub];
}
$salidas = [];
foreach ($procs as [$p, $tub]) {
    $salidas[] = trim((string) stream_get_contents($tub[1]) . stream_get_contents($tub[2]));
    fclose($tub[1]); fclose($tub[2]); proc_close($p);
}
$cuenta = array_count_values($salidas);
$ok(($cuenta['aprobada'] ?? 0) === 1 && ($cuenta['TRANSICION_INVALIDA'] ?? 0) === 5, 'una sola se aprueba; las otras cinco, rechazadas',
    json_encode($cuenta, JSON_UNESCAPED_UNICODE));
$ok((int) Db::col("SELECT COUNT(*) FROM auditoria WHERE entidad = 'sga_version' AND entidad_id = :v AND accion = 'aprobada'", [':v' => $it]) === 1,
    'y un solo eslabón de aprobación en la auditoría');

// ===========================================================================
$titulo('8. Retirar');
$ok($post('documento/' . $pol . '/retirar', ['motivo' => 'Reemplazada'], $S['token'])['estado'] === 403, 'la coordinación no retira');
$ok($post('documento/' . $pol . '/retirar', ['motivo' => 'Reemplazada por la política integrada'], $A['token'])['estado'] === 200, 'la dirección retira la política');
$ok(Db::col('SELECT estado FROM sga_version WHERE id = :v', [':v' => $polV1]) === 'obsoleta', 'su vigente queda obsoleta, no borrada');
$ok($codigo($post('documento/' . $pol . '/version', ['cambios' => 'Revivirla'], $S['token'])) === 'DOCUMENTO_RETIRADO', 'y no se le abren versiones nuevas');
$ok(($lista($S['token'])['POL-001']['activo'] ?? true) === false, 'en la lista figura retirada');

// ===========================================================================
$titulo('9. Aislamiento y trazabilidad');
$C = Sesion::crear($usuCli, 'cliente');
foreach (['GET documentos', 'GET documento/' . $doc, 'GET version/' . $v1 . '/archivo'] as $q) {
    [$m, $r] = explode(' ', $q);
    $ok(Prueba::http($m, '/api/v1/sga/' . $r, null, $C['token'])['estado'] === 404, 'un cliente no ve «' . $r . '»: 404');
}
$ok(Prueba::http('GET', '/api/v1/sga/documentos')['estado'] === 401, 'sin sesión, 401');
$acciones = array_column(Db::todas("SELECT accion FROM auditoria WHERE (entidad = 'sga_version' AND entidad_id IN (:a, :b)) OR (entidad = 'sga_documento' AND entidad_id = :d) ORDER BY id",
                                    [':a' => $v1, ':b' => $v2, ':d' => $doc]), 'accion');
foreach (['alta', 'archivo', 'enviada', 'devuelta', 'distribucion', 'aprobada', 'borrador', 'vigencia_confirmada', 'conocimiento'] as $a) {
    $ok(in_array($a, $acciones, true), 'la auditoría tiene «' . $a . '»');
}
$ok(Auditoria::verificarCadena()['problemas'] === [], 'la cadena de auditoría verifica entera');
$ok(Prueba::errores500() === 0, 'cero respuestas 500 en toda la prueba', (string) Prueba::errores500());

Prueba::fin();
