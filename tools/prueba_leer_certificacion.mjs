// ============================================================
// Leer la app de certificación de Juli. Fase 6, paso FC.4 (sólo lectura).
//
// Contra un Supabase SIMULADO que levanta esta prueba (nunca el de la app):
// las seis tablas con la forma de su sql/schema.sql y 03-parque-sanitarios,
// con datos inventados, y el comportamiento que importa de verdad: las tablas
// son sólo para usuarios con sesión (RLS) y, sin sesión, devuelven una lista
// vacía sin error; las fotos están en un bucket privado con su propio
// permiso. Se comprueba que:
//   - con un usuario de la app, el informe dice lo que la importación va a
//     tener que resolver: precios en 0, meses certificados y el corte
//     propuesto, textos de ubicación con sus variantes, renglones del parque
//     superpuestos, servicios del esquema anterior y lo que es del corte en
//     adelante, y si las fotos se pueden bajar;
//   - «0 filas» es falta de acceso y corta, nunca «la app está vacía»;
//   - un usuario que lee las tablas pero no el bucket se avisa;
//   - un usuario o una contraseña que no sirven, o una dirección sin https,
//     se rechazan con un mensaje claro;
//   - la contraseña y el token no aparecen en la salida, sólo se pide lo que
//     hace falta (iniciar sesión y leer) y la plataforma no cambia;
//   - de los CSV que exporta el panel de Supabase sale el mismo informe.
//
// Uso:
//   npm run build
//   CAMCA_PRIV=/ruta/a/camca_priv node tools/prueba_leer_certificacion.mjs
// ============================================================

import http from 'node:http';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { execFile } from 'node:child_process';
import { Entorno, ok, titulo, fin, PHP } from './_entorno.mjs';

const CLI = path.join(path.dirname(fileURLToPath(import.meta.url)), '..', 'dist', 'api', 'cli', 'importar_certificacion.php');

titulo('1. Un Supabase simulado con la forma del de la app de certificación');
const e = await Entorno.levantar({ base: 'camca_prueba_leer_certificacion', puerto: 8822 });
const SUPA = 'http://127.0.0.1:8823';
const ANON = 'anon-publica-de-prueba';
const CLAVE = 'contrasena-secreta-' + Date.now();
const TOKEN = 'token-de-sesion-' + Date.now();
const TOKEN_SIN_PERMISO = 'token-sin-permiso-' + Date.now();
const TOKEN_SIN_FOTOS = 'token-sin-fotos-' + Date.now();
const creado = '2026-01-02T10:00:00Z';
const servicio = (id, x) => ({ id, contrato_id: 'k1', tarifa_id: 't-abono', tipo: 'alquiler_sanitario', fecha: x.fecha, fecha_servicio: x.fecha,
  fecha_desde: null, fecha_hasta: null, cantidad: 1, ubicacion: null, remito_numero: '0' + id, remito_foto_path: `k1/${x.fecha.slice(0, 7)}/${id}/remito.jpg`,
  osse_numero: 'OS-' + id, osse_fecha: x.fecha, osse_foto_path: `k1/${x.fecha.slice(0, 7)}/${id}/osse.jpg`, observaciones: null, created_at: creado, ...x });
const datos = {
  clientes: [{ id: 'c1', razon_social: 'Minera Inventada S.A.', proyecto: 'Proyecto de Prueba', cuit: null }],
  contratos: [{ id: 'k1', cliente_id: 'c1', numero: 'OC-PRUEBA-0001', descripcion: 'Alquiler de sanitarios y desagote', monto_total: '100000.00',
    fecha_inicio: '2026-01-01', fecha_fin: null, activo: true }],
  tarifas: [
    { id: 't-abono', contrato_id: 'k1', tipo: 'alquiler_sanitario', descripcion: 'Sanitario portátil químico', destino: null, unidad: 'mes', precio_unitario: '0.00', activo: true, created_at: creado },
    { id: 't-norte', contrato_id: 'k1', tipo: 'desagote_camara', descripcion: 'Desagote de cámara séptica', destino: 'Predio Norte', unidad: 'evento', precio_unitario: '1500.50', activo: true, created_at: creado },
    { id: 't-sur', contrato_id: 'k1', tipo: 'desagote_camara', descripcion: 'Desagote de cámara séptica', destino: 'Predio Sur', unidad: 'evento', precio_unitario: '3000.00', activo: true, created_at: creado },
  ],
  parque_sanitarios: [
    { id: 'p1', contrato_id: 'k1', tarifa_id: 't-abono', ubicacion: 'KM 22', cantidad: 4, fecha_desde: '2026-08-01', fecha_hasta: null, observaciones: null, created_at: creado },
    { id: 'p2', contrato_id: 'k1', tarifa_id: 't-abono', ubicacion: 'km  22', cantidad: 2, fecha_desde: '2026-09-10', fecha_hasta: '2026-09-20', observaciones: null, created_at: creado },
    { id: 'p3', contrato_id: 'k1', tarifa_id: 't-abono', ubicacion: 'Campamento Norte', cantidad: 3, fecha_desde: '2026-09-15', fecha_hasta: null, observaciones: null, created_at: creado },
    { id: 'p4', contrato_id: 'k1', tarifa_id: 't-abono', ubicacion: 'Km 0', cantidad: 2, fecha_desde: '2026-10-05', fecha_hasta: null, observaciones: null, created_at: creado },
  ],
  servicios: [
    servicio('s1', { fecha: '2026-09-05', ubicacion: 'KM 22' }),
    servicio('s2', { fecha: '2026-09-06', tipo: 'desagote_camara', tarifa_id: 't-norte', cantidad: 2, ubicacion: 'Cámara comedor', osse_numero: 'OS-s1', osse_foto_path: 'k1/2026-09/s1/osse.jpg' }),
    servicio('s3', { fecha: '2026-03-01', ubicacion: 'KM 22', fecha_desde: '2026-03-01', fecha_hasta: '2026-03-31', cantidad: 4 }),
    servicio('s4', { fecha: '2026-10-03', ubicacion: 'Km 0' }),
  ],
  certificados: [
    { id: 'z1', contrato_id: 'k1', numero: 1, anio: 2026, mes: 8, subtotal_alquiler: '800.00', subtotal_desagote: '0.00', subtotal: '800.00', iva: '168.00', total: '968.00',
      pdf_path: 'certificados/k1/2026-08.pdf', emitido_at: '2026-09-02T12:00:00Z' },
    { id: 'z2', contrato_id: 'k1', numero: 2, anio: 2026, mes: 9, subtotal_alquiler: '900.00', subtotal_desagote: '3001.00', subtotal: '3901.00', iva: '819.21', total: '4720.21',
      pdf_path: null, emitido_at: '2026-10-02T12:00:00Z' },
  ],
};
const pedidos = [];
const supa = http.createServer((req, res) => {
  const u = new URL(req.url, SUPA);
  pedidos.push(req.method + ' ' + u.pathname);
  const json = (codigo, cuerpo) => { res.writeHead(codigo, { 'Content-Type': 'application/json' }); res.end(JSON.stringify(cuerpo)); };
  if (req.method === 'POST' && u.pathname === '/auth/v1/token' && u.searchParams.get('grant_type') === 'password') {
    let b = '';
    req.on('data', (c) => { b += c; });
    req.on('end', () => {
      const x = JSON.parse(b || '{}');
      if (req.headers.apikey !== ANON) return json(401, { message: 'No API key found in request' });
      if (x.email === 'lectura@app.test' && x.password === CLAVE) return json(200, { access_token: TOKEN, token_type: 'bearer', expires_in: 3600, refresh_token: 'r' });
      if (x.email === 'sinpermiso@app.test' && x.password === CLAVE) return json(200, { access_token: TOKEN_SIN_PERMISO, token_type: 'bearer', expires_in: 3600, refresh_token: 'r' });
      if (x.email === 'sinfotos@app.test' && x.password === CLAVE) return json(200, { access_token: TOKEN_SIN_FOTOS, token_type: 'bearer', expires_in: 3600, refresh_token: 'r' });
      return json(400, { error: 'invalid_grant', error_description: 'Invalid login credentials' });
    });
    return;
  }
  const tabla = u.pathname.match(/^\/rest\/v1\/([a-z_]+)$/)?.[1];
  if (req.method === 'GET' && tabla && datos[tabla]) {
    // Como el RLS de la app: sin la sesión de un usuario habilitado, lista vacía y sin error.
    if (![TOKEN, TOKEN_SIN_FOTOS].map((t) => 'Bearer ' + t).includes(req.headers.authorization)) return json(200, []);
    const off = Number(u.searchParams.get('offset') ?? 0), lim = Number(u.searchParams.get('limit') ?? 1000);
    return json(200, datos[tabla].slice(off, off + lim));
  }
  // El bucket privado «respaldos»: sin permiso de lectura en Storage, Supabase dice que no existe.
  if (req.method === 'GET' && u.pathname.startsWith('/storage/v1/object/respaldos/')) {
    if (req.headers.authorization !== 'Bearer ' + TOKEN) return json(400, { statusCode: '404', error: 'not_found', message: 'Object not found' });
    res.writeHead(200, { 'Content-Type': 'image/jpeg' });
    return res.end(Buffer.from('foto-inventada'));
  }
  json(404, { message: 'no' });
});
await new Promise((r) => supa.listen(8823, '127.0.0.1', r));
ok(true, 'seis tablas con datos inventados: un contrato, el abono en 0, dos predios, cuatro renglones de parque, cuatro servicios y dos certificados');

const cli = (args, env = {}) => new Promise((resolver) => {
  execFile(PHP, [CLI, ...args], { env: { ...process.env, ...e.ENV, ...env }, encoding: 'utf8' },
    (error, stdout, stderr) => resolver({ codigo: error ? (error.code ?? 1) : 0, salida: String(stdout) + String(stderr) }));
});
const conUsuario = { CERT_SUPABASE_ANON: ANON, CERT_SUPABASE_USUARIO: 'lectura@app.test', CERT_SUPABASE_CLAVE: CLAVE };
const plataforma = () => e.phpJson(`echo json_encode([(int) Db::col('SELECT COUNT(*) FROM cliente'), (int) Db::col('SELECT COUNT(*) FROM sitio'),
  (int) Db::col('SELECT COUNT(*) FROM tarifa'), (int) Db::col('SELECT COUNT(*) FROM auditoria')]);`);
const antes = plataforma();

titulo('2. El informe, con un usuario de la app');
let r = await cli(['--leer', '--url=' + SUPA, '--json'], conUsuario);
let inf = null;
try { inf = JSON.parse(r.salida.slice(r.salida.indexOf('{'))); } catch { /* se informa abajo */ }
ok(r.codigo === 0 && inf !== null, 'lee las seis tablas', r.codigo === 0 ? '' : r.salida.slice(0, 300));
ok(JSON.stringify(inf?.conteos) === JSON.stringify({ clientes: 1, contratos: 1, tarifas: 3, parque_sanitarios: 4, servicios: 4, certificados: 2 }),
  'con sus conteos', JSON.stringify(inf?.conteos));
ok(inf?.tarifas.find((t) => t.tipo === 'abono')?.sin_precio === true && inf?.tarifas.filter((t) => t.sin_precio).length === 1,
  'el abono en 0 sale como «sin precio» (pendiente), y los desagotes no');
ok(JSON.stringify(inf?.meses_certificados.map((m) => [m.periodo, m.numero, m.pdf])) === JSON.stringify([['2026-08', 1, true], ['2026-09', 2, false]]),
  'los meses ya certificados, con su número y si tienen PDF');
ok(inf?.corte_propuesto === '2026-10' && inf?.corte === '2026-10', 'propone como corte el mes siguiente al último certificado');
const parque = inf?.textos.parque.find((x) => x.texto === 'KM 22');
ok(parque?.filas === 2 && parque?.variantes.length === 2, 'junta «KM 22» y «km  22» como la app, y lo dice', JSON.stringify(parque?.variantes));
ok(inf?.textos.destinos.map((x) => x.texto).join('|') === 'Predio Norte|Predio Sur' && inf?.textos.desagotes[0]?.texto === 'Cámara comedor',
  'separa los destinos (predios) del lugar escrito en el desagote');
ok(inf?.superpuestos.length === 1 && inf.superpuestos[0].desde === '2026-09-10' && inf.superpuestos[0].hasta === '2026-09-20',
  'encuentra los renglones del parque que se superponen (la app los suma)', JSON.stringify(inf?.superpuestos));
ok(inf?.modelo_anterior === 1, 'cuenta el servicio del esquema anterior (alquiler con período)');
ok(inf?.parque_desde_el_corte === 1 && inf?.servicios_desde_el_corte === 1, 'y lo que es del corte en adelante, que no va a entrar');
ok(inf?.fotos === 7 && inf?.pdf_de_certificados === 1, 'cuenta las fotos (la del OSSE compartida, una vez) y los PDF', inf?.fotos + ' fotos');
ok(inf?.bucket === 'se lee' && pedidos.includes('GET /storage/v1/object/respaldos/k1/2026-09/s1/remito.jpg'),
  'y prueba que las fotos se bajan del bucket privado, con la primera', inf?.bucket);
r = await cli(['--leer', '--url=' + SUPA], conUsuario);
ok(r.codigo === 0 && /SIN PRECIO: pendiente/.test(r.salida) && /Superpuestos en «KM 22»/.test(r.salida) && /Mes de corte: 2026-10 \(propuesto/.test(r.salida) &&
  /las fotos se bajan/.test(r.salida), 'y lo dice en castellano para quien corre la consola');
r = await cli(['--leer', '--url=' + SUPA, '--corte=2026-09', '--json'], conUsuario);
inf = JSON.parse(r.salida.slice(r.salida.indexOf('{')));
ok(inf.certificados_desde_el_corte.length === 1 && inf.parque_desde_el_corte === 3 && inf.servicios_desde_el_corte === 3,
  'con un corte en un mes que la app ya certificó, lo avisa (la importación no va a seguir)');

titulo('3. Lo que no se acepta');
r = await cli(['--leer', '--url=' + SUPA], { CERT_SUPABASE_ANON: ANON });
ok(r.codigo !== 0 && /usuario de la app/.test(r.salida), 'sin usuario no se intenta: con la clave pública sola no se lee nada', r.salida.trim().slice(0, 160));
r = await cli(['--leer', '--url=' + SUPA], { ...conUsuario, CERT_SUPABASE_CLAVE: 'otra' });
ok(r.codigo !== 0 && /no aceptó el usuario/.test(r.salida), 'una contraseña que no sirve se dice así', r.salida.trim().slice(0, 160));
r = await cli(['--leer', '--url=' + SUPA], { ...conUsuario, CERT_SUPABASE_USUARIO: 'sinpermiso@app.test' });
ok(r.codigo !== 0 && /falta de acceso/.test(r.salida), 'tablas vacías por permisos: falta de acceso, nunca «la app está vacía»', r.salida.trim().slice(0, 160));
r = await cli(['--leer', '--url=' + SUPA], { ...conUsuario, CERT_SUPABASE_USUARIO: 'sinfotos@app.test' });
ok(r.codigo === 0 && /AVISO con este usuario las fotos no se bajan \(el bucket contestó HTTP 400\)/.test(r.salida),
  'un usuario que lee las tablas pero no el bucket: el informe sale y avisa que las fotos no se bajan', r.salida.match(/.*fotos no.*/)?.[0] ?? r.salida.trim().slice(-160));
r = await cli(['--leer', '--url=http://proyecto.supabase.co'], conUsuario);
ok(r.codigo !== 0 && /https/.test(r.salida), 'una dirección sin https se rechaza');
r = await cli(['--leer', '--url=' + SUPA, '--corte=2026-13'], conUsuario);
ok(r.codigo !== 0, 'un corte que no es un mes, también');

titulo('4. Sin rastros y sin tocar nada');
const todo = [];
for (const args of [['--leer', '--url=' + SUPA], ['--leer', '--url=' + SUPA, '--json']]) todo.push((await cli(args, conUsuario)).salida);
ok(!todo.some((s) => s.includes(CLAVE) || s.includes(TOKEN)), 'la contraseña y el token no aparecen en la salida');
ok(pedidos.every((p) => p === 'POST /auth/v1/token' || p.startsWith('GET /rest/v1/') || p.startsWith('GET /storage/v1/object/respaldos/')),
  'sólo inicia sesión y lee (tablas y una foto): ningún otro pedido', [...new Set(pedidos)].filter((p) => !p.startsWith('GET /rest/v1/')).join(', '));
ok(JSON.stringify(plataforma()) === JSON.stringify(antes), 'la plataforma no cambió (clientes, puntos, tarifas y auditoría)');

titulo('5. Desde los CSV del panel de Supabase');
const csvDir = path.join(e.PRIV, 'csv_app');
fs.mkdirSync(csvDir, { recursive: true });
const celda = (v) => v === null || v === undefined ? '' : /[",\n]/.test(String(v)) ? '"' + String(v).replaceAll('"', '""') + '"' : String(v);
for (const [tabla, filas] of Object.entries(datos)) {
  const cols = Object.keys(filas[0]);
  fs.writeFileSync(path.join(csvDir, tabla + '.csv'), '﻿' + [cols.join(','), ...filas.map((f) => cols.map((c) => celda(f[c])).join(','))].join('\n') + '\n');
}
const desdeRest = JSON.parse((await cli(['--leer', '--url=' + SUPA, '--json'], conUsuario)).salida.replace(/^[^{]*/, ''));
r = await cli(['--leer', '--csv=' + csvDir, '--json']);
const desdeCsv = JSON.parse(r.salida.replace(/^[^{]*/, ''));
const sinBucket = (x) => JSON.stringify({ ...x, bucket: undefined });
ok(r.codigo === 0 && sinBucket(desdeCsv) === sinBucket(desdeRest), 'de los CSV exportados sale exactamente el mismo informe, sin ninguna clave');
ok(desdeCsv.bucket === 'no se prueba (CSV)', 'y dice que así las fotos no se prueban', desdeCsv.bucket);
fs.unlinkSync(path.join(csvDir, 'tarifas.csv'));
r = await cli(['--leer', '--csv=' + csvDir]);
ok(r.codigo !== 0 && /Falta tarifas\.csv/.test(r.salida), 'si falta un CSV, dice cuál');

supa.close();
await fin(e, 'LEER LA APP DE CERTIFICACIÓN (FC.4)');
