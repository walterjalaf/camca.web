// ============================================================
// La importación de los turnos de la app de Juli. Paso FJ.15.
//
// Contra un Supabase SIMULADO que levanta esta misma prueba (nunca el de
// Juli): la tabla informes_turnos con la forma real de sus filas y las fotos
// del bucket fotos-turnos. Se comprueba que:
//   - con --simular no se escribe nada ni se baja ninguna foto;
//   - cada turno entra a su jornada de la campaña, con sus baños, su cámara,
//     sus fotos (con su categoría) y su combustible;
//   - lo que no se puede importar se informa con la fila: una sin puntos, un
//     chofer desconocido, una cámara sin litros, un día fuera de la campaña,
//     una foto que no baja, una dirección de otro servidor;
//   - dos corridas dan los mismos conteos (idempotente);
//   - la clave no aparece en la salida y una dirección sin https se rechaza.
//
// Uso:
//   npm run build
//   CAMCA_PRIV=/ruta/a/camca_priv node tools/prueba_importar_juli.mjs
// ============================================================

import http from 'node:http';
import fs from 'node:fs';
import path from 'node:path';
import { createHash } from 'node:crypto';
import { fileURLToPath } from 'node:url';
import { execFile } from 'node:child_process';
import { Entorno, ok, titulo, fin, hoyArt, PHP } from './_entorno.mjs';

const CLI = path.join(path.dirname(fileURLToPath(import.meta.url)), '..', 'dist', 'api', 'cli', 'importar_juli.php');
const dia = (n) => new Date(Date.parse(hoyArt() + 'T12:00:00Z') + n * 86400e3).toISOString().slice(0, 10);
const D1 = dia(-2), D2 = dia(-1), ANTES = dia(-3);

titulo('1. Una campaña de Los Azules y un Supabase simulado con la forma del de Juli');
const e = await Entorno.levantar({ base: 'camca_prueba_importar_juli', puerto: 8812 });
const d = e.phpJson(`
  Db::q("INSERT INTO cliente (nombre, provisorio, registro_por_unidad, creado_utc) VALUES ('Los Azules', 0, 1, UTC_TIMESTAMP())"); $cli = Db::insertarId();
  $sitio = static function (string $n, string $c) use ($cli): int {
    Db::q("INSERT INTO sitio (codigo, nombre, cliente_id, lat, lon, creado_utc) VALUES (:c, :n, :cl, -31.39, -69.72, UTC_TIMESTAMP())", [':c' => $c, ':n' => $n, ':cl' => $cli]);
    return Db::insertarId();
  };
  $km0 = $sitio('Los Azules - Km 0', 'LA-KM0'); $predio = $sitio('Los Azules - Predio Calingasta', 'LA-PRE');
  $base = (int) Db::col('SELECT id FROM base_operativa ORDER BY id LIMIT 1');
  Recursos::altaActivos('bano', 'B-', 1, 13, $base, null);
  Db::q("INSERT INTO usuario (nombre, rol, activo, creado_utc) VALUES ('Leandro Alvarez', 'chofer', 1, UTC_TIMESTAMP())"); $leo = Db::insertarId();
  $p = Recursos::altaPersona(['nombre' => 'Leandro Alvarez', 'dni' => '35999888', 'rol_operativo' => 'chofer', 'usuario_id' => $leo], null)['id'];
  $c = Recursos::crearCuadrilla('Sur', null)['id']; Recursos::agregarMiembro($c, $p, null);
  $v = Recursos::altaVehiculo(['patente' => 'AH649FI'], null)['id'];
  $A = Asignacion::crearCampana(['nombre' => 'Los Azules — Juli', 'cliente_id' => $cli, 'sitio_id' => $km0, 'desde' => '${D1}', 'hasta' => '${D2}', 'cuadrilla_id' => $c, 'vehiculo_id' => $v], null);
  echo json_encode(['cli' => $cli, 'campana' => (int) Db::col('SELECT id FROM campana ORDER BY id DESC LIMIT 1'), 'km0' => $km0, 'predio' => $predio, 'v' => $v,
                    'jornadas' => $A['jornadas']]);`);
ok(d.campana && d.jornadas.length === 2, 'la campaña de dos días, con su jornada y la parada planificada en Km 0');

const jpeg = Buffer.from(e.phpCodigo(`$i = imagecreatetruecolor(300, 400); imagefill($i, 0, 0, imagecolorallocate($i, 40, 150, 70)); ob_start(); imagejpeg($i, null, 70); echo base64_encode(ob_get_clean());`).trim(), 'base64');
const SUPA = 'http://127.0.0.1:8813';
const foto = (n) => SUPA + '/storage/v1/object/public/fotos-turnos/turno_' + n + '.jpg';
const CLAVE = 'clave-secreta-de-prueba-' + Date.now();
const filas = [
  { id: 101, created_at: D1 + 'T15:05:15Z', chofer: 'leandro  alvarez', patente: 'AH 649 FI', fecha: D1, turno: 'Mañana', inicio: D1 + 'T11:00:00Z', combustible: 40,
    puntos_atendidos: [
      { orden: 1, tipo: 'bano', ubicacion: 'campameno 1', lat: -31.4387, lon: -69.4259, hora: D1 + 'T11:20:00Z', numero: '4', foto_exterior: foto('101_1_ext'), foto_interior: foto('101_1_int') },
      { orden: 2, tipo: 'bano', ubicacion: 'predio', lat: null, lon: null, hora: D1 + 'T11:40:00Z', numero: '77', foto_exterior: foto('101_2_ext'), foto_interior: foto('rota') },
      { orden: 3, tipo: 'camara', ubicacion: 'en los azules', lat: null, lon: null, hora: D1 + 'T12:00:00Z', litros: 2000 },
      { orden: 4, tipo: 'bano', ubicacion: 'campameno 1', hora: D1 + 'T12:10:00Z', numero: '5', foto_exterior: 'http://otro.servidor.test/x.jpg' },
    ] },
  { id: 102, chofer: 'Leandro Alvarez', patente: 'AH649FI', fecha: D2, turno: 'Tarde', inicio: D2 + 'T17:00:00Z', combustible: 0, puntos_atendidos: [] },
  { id: 103, chofer: 'Juan Desconocido', patente: 'AH649FI', fecha: D2, turno: 'Noche', inicio: D2 + 'T23:00:00Z', combustible: 0,
    puntos_atendidos: [{ orden: 1, tipo: 'bano', ubicacion: 'campameno 1', hora: D2 + 'T23:10:00Z', numero: '6' }] },
  { id: 104, chofer: 'Leandro Alvarez', patente: 'AH649FI', fecha: D2, turno: 'Mañana', inicio: D2 + 'T11:00:00Z', combustible: 0,
    puntos_atendidos: [{ orden: 1, tipo: 'camara', ubicacion: 'campameno 1', hora: D2 + 'T11:30:00Z' }] },
  { id: 105, chofer: 'Leandro Alvarez', patente: 'AH649FI', fecha: ANTES, turno: 'Mañana', inicio: ANTES + 'T11:00:00Z', combustible: 0, puntos_atendidos: [] },
];
const vistos = { rest: 0, fotos: 0, claves: new Set() };
const supa = http.createServer((req, res) => {
  const u = new URL(req.url, SUPA);
  if (u.pathname === '/rest/v1/informes_turnos') {
    vistos.rest++;
    vistos.claves.add(req.headers.apikey);
    const f = u.searchParams.getAll('fecha');
    const gte = f.find((x) => x.startsWith('gte.'))?.slice(4), lte = f.find((x) => x.startsWith('lte.'))?.slice(4);
    const off = Number(u.searchParams.get('offset') ?? 0), lim = Number(u.searchParams.get('limit') ?? 1000);
    res.writeHead(200, { 'Content-Type': 'application/json' });
    res.end(JSON.stringify(filas.filter((x) => (!gte || x.fecha >= gte) && (!lte || x.fecha <= lte)).slice(off, off + lim)));
    return;
  }
  if (u.pathname.startsWith('/storage/v1/object/public/fotos-turnos/')) {
    vistos.fotos++;
    if (u.pathname.includes('rota')) { res.writeHead(404); res.end(); return; }
    res.writeHead(200, { 'Content-Type': 'image/jpeg' });
    res.end(jpeg);
    return;
  }
  res.writeHead(404);
  res.end();
});
await new Promise((r) => supa.listen(8813, '127.0.0.1', r));
const mapa = path.join(e.PRIV, 'mapa.csv');
fs.writeFileSync(mapa, 'tipo,en la app de Juli,en la plataforma\nubicacion,campameno 1,Los Azules - Km 0\nubicacion,predio,Los Azules - Predio Calingasta\n');
ok(true, 'cinco filas: un turno completo, uno sin puntos, uno de un chofer desconocido, uno con una cámara sin litros y uno de antes de la campaña');

// La herramienta corre aparte y SIN bloquear este proceso: el Supabase
// simulado vive acá, y con execSync no podría contestarle.
const cli = (args) => new Promise((resolver) => {
  execFile(PHP, [CLI, ...args], { env: { ...process.env, ...e.ENV, JULI_SUPABASE_CLAVE: CLAVE }, encoding: 'utf8' },
    (error, stdout, stderr) => resolver({ codigo: error ? (error.code ?? 1) : 0, salida: String(stdout) + String(stderr) }));
});
const correr = (...extra) => cli(['--campana=' + d.campana, '--desde=' + ANTES, '--hasta=' + D2, '--url=' + SUPA, '--mapa=' + mapa, ...extra]);
const contar = () => e.phpJson(`echo json_encode([
  'turnos' => (int) Db::col('SELECT COUNT(*) FROM turno'), 'servicios' => (int) Db::col('SELECT COUNT(*) FROM servicio_unidad'),
  'fotos' => (int) Db::col("SELECT COUNT(*) FROM evidencia WHERE tipo = 'foto'"), 'cargas' => (int) Db::col('SELECT COUNT(*) FROM carga_combustible'),
  'paradas' => (int) Db::col('SELECT COUNT(*) FROM parada_ejecucion'), 'jornadas' => (int) Db::col('SELECT COUNT(*) FROM jornada'),
  'uuids' => implode(',', array_column(Db::todas('SELECT uuid FROM servicio_unidad ORDER BY uuid'), 'uuid'))]);`);

titulo('2. Simular primero');
const antes = contar();
let r = await correr('--simular');
ok(r.codigo === 0 && /SIMULACIÓN/.test(r.salida) && /turnos importados: 3/.test(r.salida), 'dice que importaría tres turnos', r.salida.match(/Filas:[^\n]*/)?.[0] ?? r.salida.slice(0, 400));
ok(JSON.stringify(contar()) === JSON.stringify(antes) && vistos.fotos === 0, 'y no escribió nada ni bajó ninguna foto');

titulo('3. La importación');
r = await correr();
const s = r.salida;
fs.writeFileSync(path.join(e.PRIV, 'salida.txt'), s);
ok(r.codigo === 0 && /Filas: 5 · turnos importados: 3 · ya estaban: 0 · sin importar: 2/.test(s), 'cinco filas: tres turnos importados y dos que no', s.match(/Filas:[^\n]*/)?.[0]);
ok(/Baños: 3 · desagotes: 1 · fotos: 3 · cargas de combustible: 1/.test(s), 'tres baños, una cámara, tres fotos y una carga', s.match(/Baños:[^\n]*/)?.[0]);
ok(/Fila 102 [^\n]*no tiene puntos atendidos: entra el turno solo/.test(s), 'la fila sin puntos se informa (y el turno entra)');
ok(/Fila 103 [^\n]*el chofer «Juan Desconocido» no es un usuario de la plataforma/.test(s), 'el chofer desconocido se informa y no entra');
ok(/Fila 104 [^\n]*es una cámara sin litros válidos/.test(s), 'la cámara sin litros se informa');
ok(/Fila 105 [^\n]*fuera de la campaña/.test(s), 'el día fuera de la campaña se informa');
ok(/Fila 101 [^\n]*la foto interior del punto 2 no se pudo bajar \(HTTP 404/.test(s), 'la foto que no baja se informa y queda pendiente');
ok(/la foto exterior del punto 4 no se pudo bajar \(la dirección no es del Supabase de la app\)/.test(s) && vistos.fotos === 4,
   'una foto de otro servidor no se pide (sólo se pidieron las cuatro del Supabase)', 'pedidas: ' + vistos.fotos);
ok(/Lugar «en los azules» \(1 punto\): no es un sitio de la plataforma, fue al de la campaña/.test(s), 'el lugar que no está en el mapa va al sitio de la campaña, y se dice');
ok(!s.includes(CLAVE) && vistos.claves.size === 1 && vistos.claves.has(CLAVE), 'la clave viaja al Supabase y no aparece en la salida');

titulo('4. Lo que quedó en la plataforma');
const t = e.phpJson(`echo json_encode(Db::todas("SELECT t.turno, t.estado, t.origen, t.inicio_utc, t.fin_utc, j.fecha, u.nombre AS chofer, v.patente FROM turno t
  JOIN jornada j ON j.id = t.jornada_id JOIN usuario u ON u.id = t.chofer_id LEFT JOIN vehiculo v ON v.id = t.vehiculo_id ORDER BY j.fecha, t.turno"));`);
ok(t.map((x) => x.fecha + ':' + x.turno).join(' ') === `${D1}:manana ${D2}:manana ${D2}:tarde` && t.every((x) => x.chofer === 'Leandro Alvarez' && x.patente === 'AH649FI'),
   '«leandro  alvarez» y «AH 649 FI» se reconocen; tres turnos en las jornadas de la campaña', t.map((x) => x.fecha.slice(5) + ':' + x.turno).join(' '));
ok(t.every((x) => x.estado === 'cerrado' && x.origen === 'juli') && t[0].fin_utc === D1 + ' 12:10:00' && t[2].fin_utc === t[2].inicio_utc,
   'cerrados y marcados «app anterior»; como esa app no guardaba el fin, va el del último punto (o el inicio si no hubo)', t.map((x) => x.fin_utc).join(' | '));
const sv = e.phpJson(`echo json_encode(Db::todas("SELECT su.tipo, su.numero, su.litros, a.identificador, su.fuera_inventario, s.nombre AS sitio, pe.agregada, pe.estado,
  (SELECT GROUP_CONCAT(e.categoria ORDER BY e.categoria) FROM evidencia e WHERE e.servicio_uuid = su.uuid AND e.completa = 1) AS fotos
  FROM servicio_unidad su JOIN parada_ejecucion pe ON pe.id = su.parada_id JOIN sitio s ON s.id = pe.sitio_id LEFT JOIN activo a ON a.id = su.activo_id ORDER BY su.hora_utc"));`);
const fila = (n) => sv.find((x) => x.numero === n);
ok(fila('4')?.identificador === 'B-004' && fila('4').sitio === 'Los Azules - Km 0' && fila('4').fotos === 'exterior,interior' && Number(fila('4').agregada) === 0,
   'el baño 4: B-004, en Km 0 (la parada planificada de la campaña), con sus dos fotos', JSON.stringify(fila('4')));
ok(fila('77')?.fuera_inventario === 1 || Number(fila('77')?.fuera_inventario) === 1, 'el 77 queda fuera del inventario, para conciliar');
ok(fila('77')?.sitio === 'Los Azules - Predio Calingasta' && Number(fila('77').agregada) === 1 && fila('77').fotos === 'exterior', 'en el predio (por el mapa), como punto agregado, con la foto que bajó');
const cam = sv.find((x) => x.tipo === 'desagote');
ok(cam && Number(cam.litros) === 2000 && cam.sitio === 'Los Azules - Km 0', 'la cámara: un desagote de 2.000 L en el sitio de la campaña');
ok(fila('5') && fila('5').fotos === null && !fila('6'), 'el baño 5 entra sin la foto que venía de otro servidor; el 6 (chofer desconocido) no');
const archivos = e.phpJson(`echo json_encode(array_map(static fn($f) => [$f['ruta_relativa'], $f['sha256'], is_file(Config::priv() . '/evidencias/' . $f['ruta_relativa']) ? hash_file('sha256', Config::priv() . '/evidencias/' . $f['ruta_relativa']) : null, $f['mime']],
  Db::todas("SELECT ruta_relativa, sha256, mime FROM evidencia WHERE tipo = 'foto'")));`);
ok(archivos.length === 3 && archivos.every(([, sha, real, mime]) => sha === real && mime === 'image/jpeg') && archivos[0][1] === createHash('sha256').update(jpeg).digest('hex'),
   'las tres fotos están en la carpeta de evidencias, enteras (su huella coincide)');
const carga = e.phpJson(`echo json_encode(Db::una('SELECT litros, vehiculo_id, fecha FROM carga_combustible'));`);
ok(Number(carga.litros) === 40 && Number(carga.vehiculo_id) === d.v && carga.fecha === D1, 'la carga de 40 L, en AH649FI, el día del turno');
const pk = e.phpJson(`echo json_encode(Db::una("SELECT estado, cantidad_real FROM parada_ejecucion WHERE jornada_id = ${d.jornadas[0]} AND sitio_id = ${d.km0}"));`);
ok(pk.estado === 'ejecutada' && Number(pk.cantidad_real) === 2, 'la parada planificada en Km 0 quedó hecha, con sus dos baños');
const cert = e.phpJson(`echo json_encode(CertificacionMensual::armar(${d.cli}, '${D1.slice(0, 7)}')['detalle']);`);
ok(cert.some((x) => x.fecha === D1 && x.actividad === 'limpieza' && /Baños N\.º 4, 5/.test(x.detalle ?? '')), 'y entra en la certificación del mes como cualquier otro servicio');

titulo('5. La segunda corrida da lo mismo');
const despues = contar();
r = await correr();
ok(r.codigo === 0 && /turnos importados: 0 · ya estaban: 3 · sin importar: 2/.test(r.salida), 'los tres turnos ya estaban; los dos que no entraron se vuelven a informar', r.salida.match(/Filas:[^\n]*/)?.[0]);
ok(JSON.stringify(contar()) === JSON.stringify(despues), 'los mismos turnos, servicios, fotos, cargas, paradas y jornadas, con los mismos uuid');
ok(e.phpJson(`echo json_encode(['n' => (int) Db::col("SELECT COUNT(*) FROM auditoria WHERE entidad = 'importacion_juli'")]);`).n === 2, 'cada corrida real deja su eslabón de auditoría (la simulada no)');

titulo('6. Lo que no se acepta');
r = await cli(['--campana=' + d.campana, '--desde=' + D1, '--hasta=' + D2, '--url=http://proyecto.supabase.co']);
ok(r.codigo === 1 && /tiene que ser https/.test(r.salida), 'una dirección sin https: se rechaza (salvo la propia máquina)');
r = await cli(['--campana=999999', '--archivo=' + mapa]);
ok(r.codigo === 1, 'sin una campaña que exista o con un archivo que no es JSON: no hace nada');

supa.close();
await fin(e, 'IMPORTACIÓN DE LA APP DE JULI (FJ.15)');
