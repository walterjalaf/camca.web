// ============================================================
// El portal del cliente con lo de Los Azules. Paso FJ.14.
//
// Lo que Los Azules recibía en el PDF de cada turno, en su portal: los baños
// atendidos día por día con su número y los desagotes con sus litros, y las
// certificaciones mensuales (FJ.12) para ver y bajar. Sin las fotos (S33).
// En Chromium contra servidor y base reales:
//   - sólo lo suyo: los baños y las certificaciones de otro cliente no
//     aparecen, y abrir una certificación ajena da 404, igual que una que no
//     existe;
//   - cada certificación vista deja su eslabón de auditoría;
//   - las rutas de la oficina le dan 404;
//   - el portal de un cliente sin nada de esto sigue como estaba.
//
// Uso:
//   npm run build
//   CAMCA_PRIV=/ruta/a/camca_priv node tools/prueba_portal_unidades.mjs
// ============================================================

import path from 'node:path';
import { Entorno, ok, titulo, fin, cargarChromium, hoyArt } from './_entorno.mjs';

titulo('1. Dos clientes con baños atendidos hoy y sus certificaciones');
const e = await Entorno.levantar({ base: 'camca_prueba_portal_unidades', puerto: 8799 });
const HOY = hoyArt();
const d = e.phpJson(`
  $hoy = '${HOY}';
  $cliente = static function (string $n, int $porUnidad): int {
    Db::q("INSERT INTO cliente (nombre, provisorio, registro_por_unidad, creado_utc) VALUES (:n, 0, :u, UTC_TIMESTAMP())", [':n' => $n, ':u' => $porUnidad]);
    return Db::insertarId();
  };
  $la = $cliente('Los Azules', 1); $otra = $cliente('Otra empresa', 1); $comun = $cliente('Cliente común', 0);
  $sitio = static function (string $n, int $c, int $k): int {
    Db::q("INSERT INTO sitio (codigo, nombre, cliente_id, lat, lon, creado_utc) VALUES (:c, :n, :cl, -31.4, -69.4, UTC_TIMESTAMP())", [':c' => 'S-' . $k, ':n' => $n, ':cl' => $c]);
    return Db::insertarId();
  };
  $km0 = $sitio('Los Azules - Km 0', $la, 1); $ajeno = $sitio('Otra empresa - Obrador', $otra, 2);
  Db::q("INSERT INTO usuario (nombre, rol, activo, creado_utc) VALUES ('Leandro Prueba', 'chofer', 1, UTC_TIMESTAMP())"); $leo = Db::insertarId();
  $rutas = array_map('intval', array_column(Db::todas('SELECT id FROM ruta_plantilla ORDER BY id LIMIT 2'), 'id'));
  $orden = 0;
  $parada = static function (int $ruta, int $sitio) use ($hoy, $leo, &$orden): array {
    $j = Db::col('SELECT id FROM jornada WHERE fecha = :f AND ruta_id = :r', [':f' => $hoy, ':r' => $ruta]);
    if ($j === null) {
      Db::q("INSERT INTO jornada (fecha, ruta_id, chofer_id, estado, creado_utc) VALUES (:f, :r, :c, 'cerrada', UTC_TIMESTAMP())", [':f' => $hoy, ':r' => $ruta, ':c' => $leo]);
      $j = Db::insertarId();
    }
    $orden++;
    Db::q("INSERT INTO parada_ejecucion (jornada_id, sitio_id, orden, cantidad_plan, cantidad_real, estado, origen, arribo_utc, cierre_utc)
           VALUES (:j, :s, :o, 0, 2, 'ejecutada', 'manual', UTC_TIMESTAMP(), UTC_TIMESTAMP())", [':j' => $j, ':s' => $sitio, ':o' => $orden]);
    return [(int) $j, Db::insertarId()];
  };
  $unidad = static function (array $jp, string $tipo, ?string $num, ?int $litros, string $hora) use ($hoy, $leo): string {
    $u = sprintf('%08x-0000-4000-8000-%012x', random_int(0, 0xffffffff), random_int(0, 0xffffffffffff));
    Db::q("INSERT INTO servicio_unidad (uuid, jornada_id, parada_id, tipo, numero, litros, hora_utc, estado, chofer_id, creado_utc)
           VALUES (:u, :j, :p, :t, :n, :l, :h, 'vigente', :c, UTC_TIMESTAMP())",
          [':u' => $u, ':j' => $jp[0], ':p' => $jp[1], ':t' => $tipo, ':n' => $num, ':l' => $litros, ':h' => $hoy . ' ' . $hora, ':c' => $leo]);
    return $u;
  };
  $pLa = $parada($rutas[0], $km0);
  $s13 = $unidad($pLa, 'limpieza', '13', null, '12:50:00');
  $unidad($pLa, 'limpieza', '04', null, '12:55:00');
  $unidad($pLa, 'desagote', null, 850, '13:05:00');
  $unidad($pLa, 'limpieza', '77', null, '13:10:00');
  Db::q("UPDATE servicio_unidad SET estado = 'anulado' WHERE numero = '77'");
  // Una foto del 13: está en la base, pero el portal no la muestra (S33).
  Db::q("INSERT INTO evidencia (uuid, parada_id, jornada_id, tipo, ruta_relativa, sha256, bytes, completa, servicio_uuid, categoria, creado_utc)
         VALUES ('aaaaaaaa-0000-4000-8000-000000000013', :p, :j, 'foto', 'x/foto.jpg', REPEAT('a', 64), 10, 1, :s, 'exterior', UTC_TIMESTAMP())",
        [':p' => $pLa[1], ':j' => $pLa[0], ':s' => $s13]);
  $pOtra = $parada($rutas[1], $ajeno);
  $unidad($pOtra, 'limpieza', '555', null, '14:00:00');
  // Certificaciones: Los Azules tiene una anulada y la vigente; la otra empresa, una.
  $c1 = CertificacionMensual::emitir($la, substr($hoy, 0, 7), null);
  CertificacionMensual::anular($c1['id'], 'Faltaba un baño', null);
  $c2 = CertificacionMensual::emitir($la, substr($hoy, 0, 7), null);
  $c3 = CertificacionMensual::emitir($otra, substr($hoy, 0, 7), null);
  $acc = Cliente::crearAcceso($la, 'Obra Los Azules', 'obra@azules.test', null);
  $accComun = Cliente::crearAcceso($comun, 'Cliente común', 'comun@cliente.test', null);
  echo json_encode(['c1' => $c1['id'], 'c2' => $c2['id'], 'c3' => $c3['id'], 'clave' => $acc['clave'], 'claveComun' => $accComun['clave'],
                    'tLa' => Sesion::crear($acc['usuario_id'], 'cliente')['token'], 'tComun' => Sesion::crear($accComun['usuario_id'], 'cliente')['token']]);`);
ok(d.c1 && d.c2 && d.c3, 'Los Azules: tres baños (y uno anulado) y un desagote hoy; dos certificaciones (una anulada). Otra empresa: un baño y una certificación');

titulo('2. El portal de Los Azules, por la API');
let r = await e.api('GET', '/portal', d.tLa);
const p = r.datos ?? {};
const dia = (p.unidades ?? []).find((x) => x.fecha === HOY);
ok(r.estado === 200 && dia && dia.banios === 2 && dia.desagotes === 1 && dia.litros === 850, 'hoy: 2 baños y 1 desagote de 850 L (el anulado no cuenta)', JSON.stringify(dia && { b: dia.banios, d: dia.desagotes, l: dia.litros }));
ok(dia && dia.servicios.map((s) => s.tipo === 'desagote' ? 'D' + s.litros : s.numero).join(' ') === '13 04 D850', 'cada uno con su número, en el orden en que se hizo', dia?.servicios.map((s) => s.numero ?? s.litros).join(' '));
ok(dia && dia.servicios[0].hora === '09:50' && dia.servicios[0].sitio === 'Los Azules - Km 0', 'con la hora argentina y el punto');
ok(!JSON.stringify(p.unidades).includes('555') && !JSON.stringify(p.unidades).includes('Obrador'), 'nada de los baños de otro cliente');
const crudo = JSON.stringify(p);
ok(!crudo.includes('aaaaaaaa-0000-4000-8000-000000000013') && !/evidencia|foto/i.test(crudo), 'ninguna foto ni referencia a fotos (S33)');
ok((p.certificaciones ?? []).map((c) => c.numero + ':' + c.estado).join(' ') === 'CERT-A-000002:emitida CERT-A-000001:anulada',
   'sus dos certificaciones, la anulada marcada, y no la de la otra empresa', (p.certificaciones ?? []).map((c) => c.numero + ':' + c.estado).join(' '));

titulo('3. Abrir una certificación: sólo la suya');
const bajar = async (ruta, token) => {
  const res = await fetch(e.url + '/api/v1' + ruta, { headers: { Authorization: 'Bearer ' + token } });
  return { estado: res.status, tipo: res.headers.get('content-type') ?? '', cuerpo: Buffer.from(await res.arrayBuffer()) };
};
const html = await bajar('/portal/certificacion/' + d.c2 + '?formato=html', d.tLa);
ok(html.estado === 200 && html.tipo.includes('text/html') && html.cuerpo.toString().includes('Certificación de servicios'), 'la suya, en HTML');
const pdf = await bajar('/portal/certificacion/' + d.c2 + '?formato=pdf', d.tLa);
ok(pdf.estado === 200 && pdf.tipo.includes('application/pdf') && pdf.cuerpo.toString('latin1').startsWith('%PDF'), 'y en PDF');
const ajena = await bajar('/portal/certificacion/' + d.c3 + '?formato=html', d.tLa);
const inexistente = await bajar('/portal/certificacion/999999?formato=html', d.tLa);
ok(ajena.estado === 404 && inexistente.estado === 404, 'la de otro cliente: 404, como una que no existe');
ok(ajena.cuerpo.toString().replace(/"request_id":"[^"]*"/, '') === inexistente.cuerpo.toString().replace(/"request_id":"[^"]*"/, ''), 'con exactamente la misma respuesta: no se sabe si existe');
ok((await bajar('/certificacion-mensual/' + d.c3 + '?formato=html', d.tLa)).estado === 404, 'la ruta de la oficina también le da 404');
const vistas = e.phpJson(`echo json_encode(['n' => (int) Db::col("SELECT COUNT(*) FROM auditoria WHERE entidad = 'portal' AND accion = 'certificacion_vista'")]);`).n;
ok(vistas === 2, 'cada certificación vista deja su eslabón de auditoría', String(vistas));

titulo('4. Un cliente sin registro baño por baño');
r = await e.api('GET', '/portal', d.tComun);
ok(r.estado === 200 && r.datos.unidades.length === 0 && r.datos.certificaciones.length === 0, 'no tiene ni baños por número ni certificaciones');

titulo('5. En la pantalla del portal');
const chromium = await cargarChromium();
const navegador = await chromium.launch();
const errores = [];
const entrar = async (email, clave, ancho = 1280) => {
  const ctx = await navegador.newContext({ viewport: { width: ancho, height: 900 } });
  const page = await ctx.newPage();
  page.on('pageerror', (er) => errores.push(er.message.slice(0, 200)));
  page.on('dialog', async (x) => { errores.push('DIÁLOGO NATIVO: ' + x.message()); await x.dismiss(); });
  await page.goto(e.url + '/app/', { waitUntil: 'load' });
  await page.waitForSelector('#btn-modo', { state: 'visible', timeout: 10000 });
  if (await page.isHidden('#pantalla-oficina')) await page.click('#btn-modo');
  await page.fill('#email', email);
  await page.fill('#clave', clave);
  await page.click('#form-oficina button[type=submit]');
  await page.waitForURL('**/app/cliente/**', { timeout: 15000 });
  await page.waitForFunction(() => !/Cargando/.test(document.getElementById('portal-remitos').textContent));
  return { ctx, page };
};
const { ctx, page } = await entrar('obra@azules.test', d.clave);
ok(await page.isVisible('#portal-cert-sec') && await page.isVisible('#portal-unidades-sec'), 'Los Azules ve sus certificaciones y sus baños atendidos');
const cert = await page.innerText('#portal-cert');
ok(/CERT-A-00000[12]/.test(cert) && /anulada/.test(cert) && !/CERT-A-000003/.test(cert), 'sus dos certificaciones, la anulada marcada');
await page.click('#portal-unidades details summary');
ok(/Baño 13/.test(await page.innerText('#portal-unidades')) && /Desagote, 850 L/.test(await page.innerText('#portal-unidades')), 'al abrir el día: cada baño por su número y el desagote');
const [resp] = await Promise.all([
  page.waitForResponse((x) => x.url().includes('/portal/certificacion/')),
  ctx.waitForEvent('page'),
  page.click('#portal-cert button[data-formato="pdf"]'),
]);
ok(resp.status() === 200 && (resp.headers()['content-type'] ?? '').includes('application/pdf') && await page.isHidden('#portal-error'), 'el PDF de la certificación se abre en otra pestaña');
await page.screenshot({ path: path.join(e.PRIV, 'portal.png'), fullPage: true });
await ctx.close();
const tel = await entrar('obra@azules.test', d.clave, 390);
ok(await tel.page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), 'en el teléfono la página no se corre de costado');
await tel.page.screenshot({ path: path.join(e.PRIV, 'portal-telefono.png'), fullPage: true });
await tel.ctx.close();
const comun = await entrar('comun@cliente.test', d.claveComun);
ok(await comun.page.isHidden('#portal-cert-sec') && await comun.page.isHidden('#portal-unidades-sec'), 'el portal de un cliente común sigue como estaba: sin las secciones nuevas');
await comun.ctx.close();
ok(errores.length === 0, 'cero errores de JavaScript y cero diálogos nativos', errores.slice(0, 3).join(' | '));
await navegador.close();
await fin(e, 'PORTAL CON BAÑOS Y CERTIFICACIONES (FJ.14)');
