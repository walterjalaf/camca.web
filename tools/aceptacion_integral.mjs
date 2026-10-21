// ============================================================
// Aceptación integral del proyecto (F4.6).
//
// Corre, en orden y en una sola pasada, todas las verificaciones ejecutables
// del plan: las reglas duras, el build, el dataset y el motor de permanencia,
// las pruebas de backend de las cuatro fases (cada una con su base propia y el
// servidor PHP de verdad), la interfaz y la CSP en Chromium, y las tres
// aceptaciones de punta a punta (Objetivo 1, panel de oficina con los
// objetivos 3 a 5, y Objetivo 2).
//
// Si una prueba falla, se reintenta UNA vez y se dice («pasó al 2.º intento»):
// en Windows el primer arranque en frío del servidor a veces no llega a
// tiempo. Un verde al segundo intento queda anotado, no escondido.
//
// Uso:
//   CAMCA_PRIV=/ruta/a/camca_priv  node tools/aceptacion_integral.mjs [--sin-build]
// ============================================================

import fs from 'node:fs';
import path from 'node:path';
import { execSync, spawnSync } from 'node:child_process';

const RAIZ = process.cwd();
if (!process.env.CAMCA_PRIV) {
  console.error('Falta CAMCA_PRIV apuntando a una carpeta con config.php (acceso a una MariaDB de prueba).');
  process.exit(1);
}
const PHP = (() => {
  for (const c of [process.env.PHP_BIN, 'php', 'C:/xampphp/php/php.exe', 'C:/xampp/php/php.exe'].filter(Boolean)) {
    try {
      if (execSync(`"${c}" -r "echo (int) extension_loaded('pdo_mysql');"`, { encoding: 'utf8' }).trim() === '1') return c;
    } catch { /* el siguiente */ }
  }
  console.error('No encontré un PHP con pdo_mysql. Pasalo en PHP_BIN.');
  process.exit(1);
})();
const SODIO = (() => {
  try { return execSync(`"${PHP}" -r "echo (int) extension_loaded('sodium');"`, { encoding: 'utf8' }).trim() === '1' ? [] : ['-d', 'extension=sodium']; }
  catch { return []; }
})();

const BACKEND = [
  ['Obj. 1', 'formularios'], ['Obj. 1', 'flujo'], ['Obj. 1', 'numeracion'], ['Obj. 1', 'conciliacion'], ['Obj. 1', 'desvios'], ['Obj. 1', 'documento'],
  ['Obj. 2', 'remito'], ['Obj. 2', 'conformidad'], ['Obj. 2', 'certificacion'], ['Obj. 2', 'verificacion'], ['Obj. 2', 'ancla'],
  ['Obj. 3', 'clientes'], ['Obj. 3', 'tarifas'], ['Obj. 3', 'facturacion'], ['Obj. 3', 'aprobacion'], ['Obj. 3', 'exportacion'],
  ['Obj. 4', 'recursos'], ['Obj. 4', 'asignacion'], ['Obj. 4', 'flota'], ['Obj. 4', 'indicadores'], ['Obj. 4', 'portal'],
  ['Obj. 5', 'sga_documentos'], ['Obj. 5', 'ambiental'], ['Obj. 5', 'no_conformidades'], ['Obj. 5', 'ocr'], ['Cierre', 'usuarios'], ['Cierre', 'instalar'],
  // Fase 5 — Los Azules en la plataforma.
  ['Fase 5', 'adjuntos'], ['Fase 5', 'cierre_jornada'], ['Fase 5', 'jornadas_campana'], ['Fase 5', 'desagotes_ambiental'],
  ['Fase 5', 'pdf_imagenes'], ['Fase 5', 'certificacion_mensual'], ['Fase 5', 'revision_fase5_servidor'], ['Fase 5', 'sitios'],
  // Fase 6 — la certificación de Juli.
  ['Fase 6', 'congelados'], ['Fase 6', 'integridad_cobro'], ['Fase 6', 'modalidad_cobro'], ['Fase 6', 'parque'],
];
// Pruebas de navegador de la Fase 5, con el arnés tools/_entorno.mjs.
const FASE5 = ['ingreso', 'hoja_por_chofer', 'turnos', 'unidades', 'odometro', 'combustible', 'informe_turno', 'panel_campanas', 'portal_unidades', 'importar_juli', 'transicion', 'revision_fase5'];
// Las de la Fase 6 que van con node (servidor simulado o navegador).
const FASE6 = ['leer_certificacion'];
const pasos = [
  ['Reglas duras', 'guard', [process.execPath, 'scripts/guard.mjs']],
  ...(process.argv.includes('--sin-build') ? [] : [['Build', 'build', [process.platform === 'win32' ? 'npm.cmd' : 'npm', 'run', 'build']]]),
  ['Dataset', 'geocerca', [process.execPath, 'tools/prueba_geocerca.mjs']],
  ['Dataset', 'dataset', [process.execPath, 'tools/verificar_dataset.mjs']],
  ...BACKEND.map(([obj, p]) => [obj, p, [PHP, ...SODIO, `tools/prueba_${p}.php`]]),
  ['Interfaz', 'ui', [process.execPath, 'tools/prueba_ui.mjs']],
  ['Interfaz', 'csp', [process.execPath, 'tools/prueba_csp.mjs']],
  ['Interfaz', 'actualizacion', [process.execPath, 'tools/prueba_actualizacion.mjs']],
  ['Aceptación', 'aceptacion_obj1', [process.execPath, 'tools/aceptacion_obj1.mjs']],
  ['Aceptación', 'oficina', [process.execPath, 'tools/prueba_oficina.mjs']],
  ['Aceptación', 'aceptacion_obj2', [process.execPath, 'tools/aceptacion_obj2.mjs']],
  ['Aceptación', 'ensayo_produccion', [process.execPath, 'tools/ensayo_produccion.mjs']],
  ...FASE5.map((p) => ['Fase 5', p, [process.execPath, `tools/prueba_${p}.mjs`]]),
  ...FASE6.map((p) => ['Fase 6', p, [process.execPath, `tools/prueba_${p}.mjs`]]),
  ['Aceptación', 'aceptacion_los_azules', [process.execPath, 'tools/aceptacion_los_azules.mjs']],
];

const SALIDA = process.env.SALIDA_UI ?? path.join(RAIZ, 'node_modules', '.camca-capturas');
fs.mkdirSync(SALIDA, { recursive: true });
const resultados = [];
const inicioTotal = Date.now();
for (const [grupo, nombre, [cmd, ...args]] of pasos) {
  let intento = 0;
  let r;
  let t0;
  let primerIntento = null;
  do {
    intento++;
    t0 = Date.now();
    r = spawnSync(cmd, args, { cwd: RAIZ, env: { ...process.env, PATH: path.dirname(PHP) + path.delimiter + process.env.PATH },
                               encoding: 'utf8', maxBuffer: 64 * 1024 * 1024, shell: process.platform === 'win32' && cmd.endsWith('.cmd') });
    // Lo que falló la primera vez queda guardado: un verde al segundo intento
    // sin saber qué falló no sirve para arreglar nada.
    if (r.status !== 0 && intento === 1) primerIntento = (r.stdout ?? '') + (r.stderr ?? '');
  } while (r.status !== 0 && intento < 2 && nombre !== 'guard' && nombre !== 'build');
  if (primerIntento !== null) fs.writeFileSync(path.join(SALIDA, 'integral-' + nombre + '.intento1.log'), primerIntento);
  const salida = (r.stdout ?? '') + (r.stderr ?? '');
  const oks = (salida.match(/^\s+ok\s/gm) ?? []).length;
  const fallas = salida.split('\n').filter((l) => /^\s+FALLA/.test(l)).slice(0, 5);
  const seg = Math.round((Date.now() - t0) / 1000);
  resultados.push({ grupo, nombre, verde: r.status === 0, intento, comprobaciones: oks, segundos: seg, fallas });
  console.log(`${r.status === 0 ? 'ok   ' : 'FALLA'}  ${grupo.padEnd(10)} ${nombre.padEnd(18)} ${String(oks).padStart(4)} comprobaciones  ${String(seg).padStart(4)} s` +
              (r.status === 0 && intento > 1 ? '  (pasó al 2.º intento)' : ''));
  if (r.status === 0 && intento > 1) {
    const antes = primerIntento.split('\n').filter((l) => /^\s+FALLA/.test(l)).slice(0, 3);
    for (const f of antes.length ? antes : primerIntento.trim().split('\n').slice(-3)) console.log('         la 1.ª vez: ' + f.trim());
  }
  if (r.status !== 0) {
    for (const f of fallas) console.log('         ' + f.trim());
    if (!fallas.length) console.log('         ' + salida.trim().split('\n').slice(-6).join('\n         '));
  }
  fs.writeFileSync(path.join(SALIDA, `integral-${nombre}.log`), salida);
}

const verdes = resultados.filter((x) => x.verde).length;
const total = resultados.reduce((n, x) => n + x.comprobaciones, 0);
const minutos = ((Date.now() - inicioTotal) / 60000).toFixed(1);
fs.writeFileSync(path.join(SALIDA, 'aceptacion-integral.json'), JSON.stringify({ fecha: new Date().toISOString(), resultados }, null, 2));
console.log(`\n${verdes} de ${resultados.length} verdes · ${total} comprobaciones · ${minutos} min`);
console.log(verdes === resultados.length ? 'ACEPTACIÓN INTEGRAL VERDE' : 'ACEPTACIÓN INTEGRAL CON FALLAS');
process.exit(verdes === resultados.length ? 0 : 1);
