<?php
declare(strict_types=1);

/**
 * Verificación ejecutable del paso F3.1 (maestro de clientes).
 *
 * Lo que el plan pide: la fusión es reversible y un CUIT inválido se rechaza.
 *
 * Reversible quiere decir EXACTA: deshacer devuelve al origen los sitios que
 * se le movieron y ni uno más, y el destino pierde lo que heredó. Y la fusión
 * no se hace sin que una persona la mire: la confirmación está atada a lo que
 * se previsualizó.
 *
 * Uso:
 *   CAMCA_PRIV=/ruta/a/camca_priv  php tools/prueba_clientes.php
 */

require __DIR__ . '/_prueba.php';

Prueba::preparar('camca_prueba_f31');
$ok = [Prueba::class, 'ok'];
$titulo = [Prueba::class, 'titulo'];

/** Un CUIT válido a partir de 10 dígitos: se le calcula el verificador. */
$conDv = static function (string $diez): ?string {
    $p = [5, 4, 3, 2, 7, 6, 5, 4, 3, 2];
    $s = 0;
    foreach ($p as $i => $w) $s += (int) $diez[$i] * $w;
    $v = 11 - $s % 11;
    $v = $v === 11 ? 0 : $v;
    return $v === 10 ? null : $diez . $v;
};

// ===========================================================================
$titulo('1. El CUIT y su dígito verificador');
$ok(Cliente::cuit('30-71792648-6') === '30-71792648-6', 'el CUIT de CAMCA valida', (string) Cliente::cuit('30-71792648-6'));
$ok(Cliente::cuit('30717926486') === '30-71792648-6', 'con o sin guiones, sale normalizado');
$ok(Cliente::cuit('30-71792648-5') === null, 'un dígito verificador equivocado no valida');
$ok(Cliente::cuit('31-71792648-6') === null, 'un prefijo que ARCA no usa, tampoco');
$ok(Cliente::cuit('30-7179264-6') === null, 'ni uno con un dígito de menos');
$diezA = '3071234567';
$ok(Cliente::cuit($conDv($diezA) ?? '') !== null, 'uno calculado para la prueba, sí');
$ok(Cliente::cuit($conDv('5500000123') ?? '') === '55-00000123-5' && Cliente::cuit($conDv('5000000001') ?? '') !== null,
    'los genéricos del exterior (50, 51, 55) también: un cliente extranjero no queda afuera (revisión de la Fase 3)');

$admin = Prueba::supervisor('admin@camca.test', 'admin');
$sup = Prueba::supervisor('coord@camca.test', 'supervisor');
$A = $admin['token'];

$terusi = (int) Db::col("SELECT id FROM cliente WHERE nombre = 'Terusi'");
$costanera = (int) Db::col("SELECT id FROM cliente WHERE nombre = 'Terusi Costanera'");
$ucc = (int) Db::col("SELECT id FROM cliente WHERE nombre = 'Terusi UCC'");

$r = Prueba::http('POST', '/api/v1/cliente', ['id' => $costanera, 'cuit' => '30-71792648-5'], $A);
$ok($r['estado'] === 422, 'guardar un CUIT inválido se rechaza por HTTP', 'HTTP ' . $r['estado']);

$cuitT = Cliente::cuit($conDv($diezA));
$r = Prueba::http('POST', '/api/v1/cliente', ['id' => $costanera, 'cuit' => $cuitT, 'razon_social' => 'Terusi S.A.',
    'condicion_iva' => 'responsable_inscripto', 'tipo' => 'empresa'], $A);
$ok($r['estado'] === 200 && ($r['json']['datos']['provisorio'] ?? true) === false,
    'con razón social, CUIT y condición de IVA el cliente deja de ser provisorio', ($r['json']['datos']['cuit'] ?? ''));
$r = Prueba::http('POST', '/api/v1/cliente', ['id' => $ucc, 'cuit' => $cuitT], $A);
$ok($r['estado'] === 409 && ($r['json']['error']['codigo'] ?? '') === 'CUIT_DUPLICADO',
    'el mismo CUIT en otro cliente activo se rechaza, y sugiere fusionarlos', ($r['json']['error']['mensaje'] ?? ''));

// ===========================================================================
$titulo('2. Las sugerencias: el código propone, la persona decide');
$r = Prueba::http('GET', '/api/v1/clientes', null, $A);
$sug = $r['json']['datos']['sugerencias'] ?? [];
$pares = array_map(static fn($s) => $s['origen']['nombre'] . ' → ' . $s['destino']['nombre'], $sug);
$ok(in_array('Terusi → Terusi Costanera', $pares, true) && in_array('Terusi → Terusi UCC', $pares, true),
    'aparece el caso de H8: Terusi, Terusi Costanera, Terusi UCC', implode(' | ', array_slice($pares, 0, 6)));
$ok(in_array('Mut → Minetech Mut', $pares, true), 'y Mut / Minetech Mut');
$ok(in_array('Sergio Lozano → Sergio Lozano / Juan Fernandez', $pares, true), 'y el sitio con dos responsables');
$ok(count($sug) < 15, 'sin inundar de falsos positivos: ' . count($sug) . ' sugerencias sobre 49 clientes');
$ok(Db::col('SELECT activo FROM cliente WHERE id = :id', [':id' => $terusi]) == 1, 'sugerir no fusiona nada');

// ===========================================================================
$titulo('3. Fusionar: primero se mira, después se confirma lo que se miró');
$sitiosTerusi = array_map('intval', array_column(Db::todas('SELECT id FROM sitio WHERE cliente_id = :c', [':c' => $terusi]), 'id'));
$sitiosCost = array_map('intval', array_column(Db::todas('SELECT id FROM sitio WHERE cliente_id = :c', [':c' => $costanera]), 'id'));
$ok(count($sitiosTerusi) > 0, '«Terusi» tiene sitios', count($sitiosTerusi) . ' sitios');

// Un remito emitido a nombre de «Terusi» antes de la fusión.
$paradas = Prueba::jornada(760, '2026-09-21', 1);
Db::q('UPDATE sitio SET cliente_id = :c WHERE id = (SELECT sitio_id FROM parada_ejecucion WHERE id = :p)', [':c' => $terusi, ':p' => $paradas[0]]);
$sitiosTerusi = array_map('intval', array_column(Db::todas('SELECT id FROM sitio WHERE cliente_id = :c ORDER BY id', [':c' => $terusi]), 'id'));
Prueba::evidencia($paradas[0], 'foto', 'foto');
Prueba::http('POST', '/api/v1/trabajo/mover', ['parada_id' => $paradas[0], 'hacia' => 'verificado'], $A);
$rem = Prueba::http('POST', '/api/v1/remito', ['parada_id' => $paradas[0]], $A)['json']['datos'] ?? [];
$ok(isset($rem['id']), 'hay un remito emitido a nombre de «Terusi»', $rem['numero'] ?? '');
$remAntes = Db::una('SELECT cliente_id, datos_json FROM remito WHERE id = :id', [':id' => $rem['id'] ?? 0]);

$r = Prueba::http('POST', '/api/v1/clientes/fusion', ['origen_id' => $terusi, 'destino_id' => $costanera], $sup['token']);
$ok($r['estado'] === 403, 'la coordinación del día no fusiona: es de administración', 'HTTP ' . $r['estado']);

$r = Prueba::http('POST', '/api/v1/clientes/fusion', ['origen_id' => $terusi, 'destino_id' => $costanera], $A);
$pre = $r['json']['datos'] ?? [];
$ok($r['estado'] === 200 && ($pre['sitios'] ?? -1) === count($sitiosTerusi), 'la previsualización dice cuántos sitios se mueven',
    ($pre['sitios'] ?? '?') . ' sitios');
$ok(($pre['documentos_que_no_cambian'] ?? 0) >= 2, 'y cuántos documentos ya emitidos NO cambian', (string) ($pre['documentos_que_no_cambian'] ?? ''));
$ok((int) Db::col('SELECT COUNT(*) FROM sitio WHERE cliente_id = :c', [':c' => $terusi]) === count($sitiosTerusi),
    'previsualizar no mueve nada');

// Entre que se miró y se confirma, alguien agrega un sitio a «Terusi».
Db::q("INSERT INTO sitio (codigo, nombre, cliente_id, lat, lon, creado_utc) VALUES ('NUEVO1', 'Sitio nuevo', :c, -31.5, -68.5, UTC_TIMESTAMP())",
      [':c' => $terusi]);
$r = Prueba::http('POST', '/api/v1/clientes/fusion', ['origen_id' => $terusi, 'destino_id' => $costanera,
    'confirmacion' => $pre['confirmacion'], 'motivo' => 'Es la misma empresa'], $A);
$ok($r['estado'] === 409 && ($r['json']['error']['codigo'] ?? '') === 'FUSION_DESACTUALIZADA',
    'confirmar algo distinto de lo que se miró se rechaza', ($r['json']['error']['codigo'] ?? 'HTTP ' . $r['estado']));

$pre = Prueba::http('POST', '/api/v1/clientes/fusion', ['origen_id' => $terusi, 'destino_id' => $costanera], $A)['json']['datos'];
$r = Prueba::http('POST', '/api/v1/clientes/fusion', ['origen_id' => $terusi, 'destino_id' => $costanera,
    'confirmacion' => $pre['confirmacion']], $A);
$ok($r['estado'] === 422, 'sin decir por qué son el mismo cliente, no se fusiona', 'HTTP ' . $r['estado']);
$r = Prueba::http('POST', '/api/v1/clientes/fusion', ['origen_id' => $terusi, 'destino_id' => $costanera,
    'confirmacion' => $pre['confirmacion'], 'motivo' => 'Es la misma empresa: confirmado con administración'], $A);
$ok($r['estado'] === 200, 'con la clave de lo que se miró y un motivo, se fusiona', 'HTTP ' . $r['estado']);
$fusion = (int) ($r['json']['datos']['fusion'] ?? 0);
$sitiosMovidos = array_map('intval', array_column(Db::todas('SELECT id FROM sitio WHERE cliente_id = :c ORDER BY id', [':c' => $terusi]), 'id'));
$ok($sitiosMovidos === [], 'todos los sitios de «Terusi» pasan a «Terusi Costanera»');
$t = Cliente::uno($terusi);
$ok((int) $t['activo'] === 0 && (int) $t['fusionado_en'] === $costanera, '«Terusi» queda inactivo, apuntando a donde se fusionó');
$remDespues = Db::una('SELECT cliente_id, datos_json FROM remito WHERE id = :id', [':id' => $rem['id'] ?? 0]);
$ok($remDespues == $remAntes, 'el remito ya emitido NO cambió: ni su cliente ni un byte de su contenido');
$ok(Certificacion::verificarCadena()['problemas'] === [], 'y la cadena de remitos sigue entera');

$r = Prueba::http('POST', '/api/v1/clientes/fusion', ['origen_id' => $ucc, 'destino_id' => $terusi], $A);
$ok($r['estado'] === 409 && ($r['json']['error']['codigo'] ?? '') === 'CLIENTE_FUSIONADO',
    'no se fusiona nada en un cliente que ya no existe como tal');

// ===========================================================================
$titulo('4. Deshacer devuelve EXACTAMENTE lo que se movió');
// Después de la fusión se da de alta un sitio nuevo en el destino: no es de
// «Terusi» y deshacer no se lo tiene que llevar.
Db::q("INSERT INTO sitio (codigo, nombre, cliente_id, lat, lon, creado_utc) VALUES ('NUEVO2', 'Otro sitio', :c, -31.5, -68.5, UTC_TIMESTAMP())",
      [':c' => $costanera]);
$nuevo2 = Db::insertarId();

$r = Prueba::http('POST', '/api/v1/clientes/fusion/deshacer', ['fusion_id' => $fusion], $A);
$ok($r['estado'] === 200, 'se deshace', 'HTTP ' . $r['estado']);
$vuelta = array_map('intval', array_column(Db::todas('SELECT id FROM sitio WHERE cliente_id = :c ORDER BY id', [':c' => $terusi]), 'id'));
$esperados = array_map('intval', array_column(Db::todas("SELECT id FROM sitio WHERE codigo = 'NUEVO1' OR id IN (" .
    implode(',', $sitiosTerusi ?: [0]) . ') ORDER BY id'), 'id'));
$ok($vuelta === $esperados, '«Terusi» recupera exactamente sus sitios', count($vuelta) . ' sitios');
$ok((int) Db::col('SELECT cliente_id FROM sitio WHERE id = :s', [':s' => $nuevo2]) === $costanera,
    'y el sitio dado de alta después en el destino se queda donde está');
$ok(array_map('intval', array_column(Db::todas('SELECT id FROM sitio WHERE cliente_id = :c ORDER BY id', [':c' => $costanera]), 'id'))
    === array_merge($sitiosCost, [$nuevo2]), '«Terusi Costanera» vuelve a tener lo suyo');
$t = Cliente::uno($terusi);
$ok((int) $t['activo'] === 1 && $t['fusionado_en'] === null, '«Terusi» vuelve a estar activo');
$r = Prueba::http('POST', '/api/v1/clientes/fusion/deshacer', ['fusion_id' => $fusion], $A);
$ok($r['estado'] === 409, 'deshacer dos veces no se puede');

// Heredar datos fiscales, y devolverlos.
$pre = Prueba::http('POST', '/api/v1/clientes/fusion', ['origen_id' => $costanera, 'destino_id' => $ucc], $A)['json']['datos'];
Prueba::http('POST', '/api/v1/clientes/fusion', ['origen_id' => $costanera, 'destino_id' => $ucc,
    'confirmacion' => $pre['confirmacion'], 'motivo' => 'Prueba de herencia'], $A);
$u = Cliente::uno($ucc);
$ok($u['cuit'] === $cuitT && $u['razon_social'] === 'Terusi S.A.' && (int) $u['provisorio'] === 0,
    'el destino hereda los datos fiscales que le faltaban (y el CUIT sigue siendo uno solo)');
$f2 = (int) Db::col('SELECT MAX(id) FROM cliente_fusion');
Prueba::http('POST', '/api/v1/clientes/fusion/deshacer', ['fusion_id' => $f2], $A);
$u = Cliente::uno($ucc);
$c = Cliente::uno($costanera);
$ok($u['cuit'] === null && $u['razon_social'] === null && $c['cuit'] === $cuitT,
    'y al deshacer, lo heredado vuelve a su dueño');

// Revisión de la Fase 3: lo heredado que la oficina corrigió DESPUÉS de la
// fusión es una corrección, y deshacer no la borra.
$fusionar = static function () use ($costanera, $ucc, $A): int {
    $pre = Prueba::http('POST', '/api/v1/clientes/fusion', ['origen_id' => $costanera, 'destino_id' => $ucc], $A)['json']['datos'];
    Prueba::http('POST', '/api/v1/clientes/fusion', ['origen_id' => $costanera, 'destino_id' => $ucc,
        'confirmacion' => $pre['confirmacion'], 'motivo' => 'Otra vez'], $A);
    return (int) Db::col('SELECT MAX(id) FROM cliente_fusion');
};
$f3 = $fusionar();
Prueba::http('POST', '/api/v1/cliente', ['id' => $ucc, 'condicion_iva' => 'monotributo'], $A);
$r = Prueba::http('POST', '/api/v1/clientes/fusion/deshacer', ['fusion_id' => $f3], $A);
$u = Cliente::uno($ucc);
$ok($u['condicion_iva'] === 'monotributo' && $u['cuit'] === null && ($r['json']['datos']['conservados'] ?? []) === ['condicion_iva'],
    'la condición de IVA corregida después de fusionar sobrevive al deshacer; lo que seguía heredado, no',
    json_encode($r['json']['datos']['conservados'] ?? null));
Prueba::http('POST', '/api/v1/cliente', ['id' => $ucc, 'condicion_iva' => ''], $A);

// Y si el CUIT del que vuelve ya lo tomó otro cliente, no se rompe: se dice.
$f4 = $fusionar();
Prueba::http('POST', '/api/v1/cliente', ['id' => $ucc, 'cuit' => Cliente::cuit($conDv('3071111111'))], $A);
$r = Prueba::http('POST', '/api/v1/cliente', ['id' => $terusi, 'cuit' => $cuitT], $A);
$ok($r['estado'] === 200, 'el CUIT que dejó libre la corrección lo toma otro cliente');
$r = Prueba::http('POST', '/api/v1/clientes/fusion/deshacer', ['fusion_id' => $f4], $A);
$ok($r['estado'] === 409 && ($r['json']['error']['codigo'] ?? '') === 'CUIT_EN_USO' && (int) Cliente::uno($costanera)['activo'] === 0,
    'deshacer contesta 409 diciendo quién tiene el CUIT, en vez de un 500, y no cambia nada', ($r['json']['error']['mensaje'] ?? 'HTTP ' . $r['estado']));
Prueba::http('POST', '/api/v1/cliente', ['id' => $terusi, 'cuit' => ''], $A);
$r = Prueba::http('POST', '/api/v1/clientes/fusion/deshacer', ['fusion_id' => $f4], $A);
$ok($r['estado'] === 200, 'liberado el CUIT, se deshace');

// ===========================================================================
$titulo('5. Todo quedó en la auditoría');
$acciones = array_column(Db::todas("SELECT accion FROM auditoria WHERE entidad = 'cliente' ORDER BY id"), 'accion');
$ok(count(array_keys($acciones, 'fusionado')) === 4 && count(array_keys($acciones, 'fusion_deshecha')) === 4,
    'cada fusión y cada deshacer dejaron su eslabón', implode(',', $acciones));
$ok(Auditoria::verificarCadena()['problemas'] === [], 'y la cadena de auditoría verifica');
$ok(Prueba::errores500() === 0, 'cero respuestas 500 en toda la prueba', (string) Prueba::errores500());
Prueba::fin();
