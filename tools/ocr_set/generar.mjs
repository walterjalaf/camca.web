// ============================================================
// Set etiquetado del piloto de OCR (F4.4).
//
// Genera fotos de remitos de servicio EN PAPEL: el formulario preimpreso de
// CAMCA completado a mano, fotografiado como lo haría la oficina con un
// celular (torcido, con poca luz, con sombra, con una tachadura). Cada foto
// va con su verdad de campo en etiquetas.json: es lo que el piloto compara
// contra lo que devuelve el modelo, campo por campo.
//
// Los datos (clientes, sitios, direcciones) salen del dataset real. Las
// fotos son sintéticas a propósito: no hay todavía un archivo de remitos en
// papel escaneados, y un set sintético con los casos difíciles conocidos es
// reproducible. Cuando CAMCA junte fotos reales, se agregan a esta carpeta
// con su etiqueta y el piloto las mide igual (ver docs/PILOTO-OCR.md).
//
// Uso (una sola vez; las fotos quedan en el repo):
//   node tools/ocr_set/generar.mjs
// Necesita las fuentes manuscritas de Windows (Ink Free, Bradley Hand,
// Mistral, Freestyle Script).
// ============================================================

import fs from 'node:fs';
import path from 'node:path';
import { execSync } from 'node:child_process';

const RAIZ = process.cwd();
const SALIDA = path.join(RAIZ, 'tools', 'ocr_set');
const dataset = JSON.parse(fs.readFileSync(path.join(RAIZ, 'db', 'seed', 'dataset.json'), 'utf8'));

async function cargarChromium() {
  let g = null;
  try { g = execSync('npm root -g').toString().trim(); } catch { /* sin npm global */ }
  for (const nombre of ['playwright', 'playwright-core']) {
    for (const base of [RAIZ, g, g && path.join(g, '@playwright', 'mcp')].filter(Boolean)) {
      const p = path.join(base, 'node_modules', nombre, 'index.js');
      if (!fs.existsSync(p)) continue;
      const m = await import('file:///' + p.split(path.sep).join('/'));
      return (m.default ?? m).chromium;
    }
  }
  throw new Error('Falta Playwright: npm i -g playwright');
}

// Sitios con cliente y dirección, del dataset real.
const sitios = dataset.sitios.filter((s) => s.responsables?.length && s.direccion);
const pick = (i) => sitios[(i * 7 + 3) % sitios.length];
const nombresReceptor = ['María Gómez', 'Luis Aguilera', 'Jorge Romera', 'Carla Sosa', 'Pedro Quiroga', 'Ana Castro',
  'Raúl Olivera', 'Silvia Díaz', 'Martín Ferreyra', 'Laura Pérez', 'Hugo Molina', 'Claudia Rivas', 'Diego Páez', 'Norma Vera',
  'Sergio Luna', 'Paula Ortiz'];
const SERVICIOS = ['limpieza', 'limpieza', 'limpieza', 'entrega', 'retiro', 'desagote', 'limpieza', 'limpieza'];
const FUENTES = ['Ink Free', 'Bradley Hand ITC', 'Mistral', 'Freestyle Script', 'Ink Free', 'Bradley Hand ITC'];

// Los casos difíciles conocidos, uno por foto. `variante` cambia cómo se ve;
// la etiqueta sigue diciendo lo que DICE el papel.
const CASOS = [
  { nota: 'legible, derecho' },
  { nota: 'torcido 6°', rot: 6 },
  { nota: 'poca luz', luz: 0.55 },
  { nota: 'sombra de la mano', sombra: true },
  { nota: 'sin firma', firmado: false },
  { nota: 'cantidad tachada y corregida', tachado: true },
  { nota: 'año de dos cifras', anio2: true },
  { nota: 'observaciones largas', obs: 'Baño 2 con la puerta floja. Se avisó al encargado de obra.' },
  { nota: 'torcido −4° y poca luz', rot: -4, luz: 0.7 },
  { nota: 'letra apurada', fuente: 'Mistral' },
  { nota: 'sin receptor ni firma', firmado: false, sinReceptor: true },
  { nota: 'foto lejana', escala: 0.72 },
  { nota: 'legible, otra letra', fuente: 'Freestyle Script' },
  { nota: 'papel arrugado', arrugado: true },
  { nota: 'observación de rechazo', obs: 'No se pudo limpiar el baño 3: candado.', firmado: true },
  { nota: 'torcido 9°', rot: 9 },
];

const esc = (s) => String(s ?? '').replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));

function html(e, c, i) {
  const f = c.fuente ?? FUENTES[i % FUENTES.length];
  const [a, m, d] = e.fecha.split('-');
  const fechaPapel = d + '/' + m + '/' + (c.anio2 ? a.slice(2) : a);
  const casilla = (s) => '<span class="cas">' + (e.servicio === s ? '<i>X</i>' : '') + '</span> ' +
    { limpieza: 'Limpieza', entrega: 'Entrega', retiro: 'Retiro', desagote: 'Desagote' }[s];
  const cantidad = c.tachado
    ? '<span class="mano"><s>' + (e.cantidad + 1) + '</s> ' + e.cantidad + '</span>'
    : '<span class="mano">' + e.cantidad + '</span>';
  return `<!doctype html><html><head><meta charset="utf-8"><style>
  body { margin: 0; background: #6b5d4f; width: 1100px; height: 1400px; overflow: hidden; display: grid; place-items: center; }
  .hoja { width: 760px; height: 1040px; background: #fbf8f1; padding: 44px 48px; box-sizing: border-box; font-family: Arial, sans-serif;
          color: #222; transform: rotate(${c.rot ?? 0}deg) scale(${c.escala ?? 1}); box-shadow: 0 18px 40px rgba(0,0,0,.45); position: relative;
          filter: brightness(${c.luz ?? 1}) contrast(${c.luz ? 0.9 : 1}); }
  ${c.arrugado ? '.hoja { background-image: repeating-linear-gradient(28deg, rgba(0,0,0,.035) 0 2px, transparent 2px 60px), repeating-linear-gradient(-61deg, rgba(0,0,0,.03) 0 3px, transparent 3px 90px); }' : ''}
  ${c.sombra ? '.hoja::after { content: ""; position: absolute; inset: 0; background: radial-gradient(ellipse at 85% 90%, rgba(0,0,0,.45), transparent 55%); }' : ''}
  .cab { display: flex; justify-content: space-between; border-bottom: 3px solid #2e7d53; padding-bottom: 12px; }
  .marca { font: 700 34px Georgia, serif; letter-spacing: 3px; color: #0b3b24; }
  .marca small { display: block; font: 12px Arial; letter-spacing: 0; color: #555; }
  .num { text-align: right; font-size: 13px; } .num b { display: block; font-size: 22px; letter-spacing: 1px; }
  .fila { display: flex; gap: 10px; align-items: baseline; border-bottom: 1px solid #999; margin-top: 26px; padding-bottom: 4px; min-height: 40px; }
  .et { font-size: 13px; text-transform: uppercase; color: #444; white-space: nowrap; }
  .mano { font-family: "${f}", cursive; font-size: 30px; color: #1b2a8a; }
  .serv { margin-top: 26px; display: flex; gap: 26px; font-size: 16px; }
  .cas { display: inline-block; width: 20px; height: 20px; border: 2px solid #333; position: relative; vertical-align: middle; }
  .cas i { position: absolute; left: 1px; top: -12px; font: 30px "${f}", cursive; color: #1b2a8a; font-style: normal; }
  .firma { margin-top: 36px; display: flex; gap: 30px; }
  .caja { flex: 1; height: 120px; border: 1px solid #777; position: relative; }
  .caja .et { position: absolute; bottom: 6px; left: 8px; }
  .caja svg { position: absolute; left: 30px; top: 18px; }
  .pie { position: absolute; bottom: 30px; left: 48px; right: 48px; font-size: 11px; color: #666; border-top: 1px solid #bbb; padding-top: 8px; }
  </style></head><body><div class="hoja">
  <div class="cab"><div class="marca">CAMCA<small>CAMCA S.A.S. · CUIT 30-71792648-6 · Tamberías, Calingasta, San Juan</small></div>
    <div class="num">REMITO DE SERVICIO<b>N° ${esc(e.numero)}</b>No válido como factura</div></div>
  <div class="fila"><span class="et">Fecha</span><span class="mano">${esc(fechaPapel)}</span></div>
  <div class="fila"><span class="et">Cliente</span><span class="mano">${esc(e.cliente)}</span></div>
  <div class="fila"><span class="et">Lugar / obra</span><span class="mano">${esc(e.sitio)}</span></div>
  <div class="serv"><span class="et">Servicio</span>${['limpieza', 'entrega', 'retiro', 'desagote'].map(casilla).join('')}</div>
  <div class="fila"><span class="et">Cantidad de baños</span>${cantidad}</div>
  <div class="fila"><span class="et">Observaciones</span><span class="mano">${esc(e.observaciones ?? '')}</span></div>
  <div class="firma">
    <div class="caja">${e.firmado ? '<svg width="230" height="70"><path d="M5,50 C30,5 45,70 70,30 S110,60 130,20 S170,55 220,25" fill="none" stroke="#1b2a8a" stroke-width="3"/></svg>' : ''}<span class="et">Firma del cliente</span></div>
    <div class="caja"><span class="mano" style="position:absolute;left:18px;top:30px">${esc(e.receptor ?? '')}</span><span class="et">Aclaración</span></div>
  </div>
  <div class="pie">Original: cliente · Duplicado: CAMCA. Conserve este comprobante.</div>
  </div></body></html>`;
}

const chromium = await cargarChromium();
const nav = await chromium.launch();
const page = await nav.newPage({ viewport: { width: 1100, height: 1400 } });
const etiquetas = [];
const base = Date.parse('2026-08-03T12:00:00Z');
for (let i = 0; i < CASOS.length; i++) {
  const c = CASOS[i];
  const s = pick(i);
  const fecha = new Date(base + i * 2 * 86400e3).toISOString().slice(0, 10);
  const e = {
    numero: '0001-' + String(4500 + i * 13).padStart(8, '0'),
    fecha,
    cliente: s.responsables[0],
    sitio: s.nombre + ', ' + s.direccion,
    servicio: SERVICIOS[i % SERVICIOS.length],
    cantidad: 1 + (i * 5) % 7,
    receptor: c.sinReceptor ? null : nombresReceptor[i],
    firmado: c.firmado ?? true,
    observaciones: c.obs ?? null,
  };
  await page.setContent(html(e, c, i), { waitUntil: 'load' });
  await page.evaluate(() => document.fonts.ready);
  const archivo = 'remito-' + String(i + 1).padStart(2, '0') + '.jpg';
  await page.screenshot({ path: path.join(SALIDA, archivo), type: 'jpeg', quality: 72 });
  etiquetas.push({ archivo, caso: c.nota, campos: e });
}
await nav.close();
fs.writeFileSync(path.join(SALIDA, 'etiquetas.json'), JSON.stringify(etiquetas, null, 2) + '\n');
console.log(etiquetas.length + ' remitos en ' + SALIDA);
