// ============================================================
// Informe final para el ANR (F4.6), generado desde git.
//
// La trazabilidad que pide el ANR es commit → paso → objetivo. Sale de los
// trailers `Paso:` de cada commit (protocolo §1.8 del plan), cruzados con las
// tablas de docs/PLAN-MAESTRO.md (qué es cada paso, cuántas horas vale y qué
// verificación lo respalda). No se escribe a mano: se regenera.
//
// El objetivo se deriva del PASO y no del trailer `Obj:`, que en la Fase 3 se
// escribió con texto libre («facturación (Fase 3)»); el paso es el dato duro.
//
// Uso:
//   node tools/informe_anr.mjs            → docs/INFORME-FINAL-ANR.md
// ============================================================

import fs from 'node:fs';
import path from 'node:path';
import { execSync } from 'node:child_process';

const RAIZ = process.cwd();
const plan = fs.readFileSync(path.join(RAIZ, 'docs', 'PLAN-MAESTRO.md'), 'utf8');

const OBJETIVOS = {
  1: 'Trazabilidad completa de la operación',
  2: 'Remito digital y certificación',
  3: 'Facturación',
  4: 'Logística y dashboards de trazabilidad',
  5: 'Gestión ambiental ISO 14001 y piloto de IA',
};
const objetivoDe = (paso) => {
  const m = /^F(\d)\.?(\d+)?/.exec(paso);
  if (!m) return null;
  const fase = Number(m[1]);
  const n = Number(m[2] ?? 0);
  if (fase === 0) return 0;
  if (fase === 1) return 1;
  if (fase === 2) return 2;
  if (fase === 3) return /revision|transversal/.test(paso) ? 34 : (n <= 5 ? 3 : 4);
  if (fase === 4) return 5;
  return null;
};

// --- Los pasos del plan: título y horas de presupuesto ---
const pasos = new Map();
for (const m of plan.matchAll(/^\| (F\d\.\d+) \| (.+?) \| (\d+) \| (.+?) \|$/gm)) {
  if (/^\d+$/.test(m[2].trim())) continue;   // es una fila de la tabla de cerrados («| F1.1 | 6 | `sha` |»)
  const titulo = m[2].replace(/\*\*/g, '').split(':')[0].trim();
  pasos.set(m[1], { paso: m[1], titulo, horas: Number(m[3]), verificacionPlan: m[4], cerrado: null });
}
// --- Los cerrados: commit y verificación que lo respalda ---
for (const m of plan.matchAll(/^\| (F\d\.\d+) \| (\d+) \| `([0-9a-f]{7})` \| (.+) \|$/gm)) {
  const p = pasos.get(m[1]);
  if (p) p.cerrado = { horas: Number(m[2]), commit: m[3], verificacion: m[4] };
}

// --- Los commits con su paso ---
const SEP = '\x1f', FIN = '\x1e';
const log = execSync(`git log --reverse --date=short --format=%h${SEP}%ad${SEP}%s${SEP}%b${FIN}`, { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 });
const commits = log.split(FIN).map((x) => x.trim()).filter(Boolean).map((x) => {
  const [sha, fecha, asunto, cuerpo = ''] = x.split(SEP);
  const paso = (/^Paso:\s*(.+)$/m.exec(cuerpo) ?? [])[1]?.trim() ?? null;
  const obj = (/^Obj:\s*(.+)$/m.exec(cuerpo) ?? [])[1]?.trim() ?? null;
  return { sha, fecha, asunto, paso, obj };
});
const porPaso = new Map();
for (const c of commits) {
  if (!c.paso) continue;
  const clave = c.paso.split(' ')[0];
  if (!porPaso.has(clave)) porPaso.set(clave, []);
  porPaso.get(clave).push(c);
}

// --- Armado ---
const lineas = [];
const L = (s = '') => lineas.push(s);
const horasPorObj = {};
for (const p of pasos.values()) {
  const o = objetivoDe(p.paso);
  horasPorObj[o] ??= { presupuesto: 0, hecho: 0, pasos: 0, cerrados: 0 };
  horasPorObj[o].presupuesto += p.horas;
  horasPorObj[o].pasos++;
  if (p.cerrado) { horasPorObj[o].hecho += p.cerrado.horas; horasPorObj[o].cerrados++; }
}
const fase0 = /\| Fase 0 \(código\) \| (\d+) \| (\d+) \|/.exec(plan);
const totalPlan = /\| \*\*Total\*\* \| \*\*(\d+)\*\* \| \*\*(\d+)\*\* \| \*\*([\d,]+) %\*\*/.exec(plan);

L('# Informe final — Plataforma CAMCA (ANR, Presupuesto 2)');
L();
L(`Generado por \`node tools/informe_anr.mjs\` el ${new Date().toISOString().slice(0, 10)} desde la historia de git y \`docs/PLAN-MAESTRO.md\`. **No se edita a mano.**`);
L();
L('Cada paso del plan está atado a los commits que lo implementan por el trailer `Paso:` del mensaje de commit, y cada commit a su objetivo por el paso. Las horas son la equivalencia presupuestaria del plan; un paso cuenta como hecho **sólo** con su verificación ejecutable en verde (protocolo §1.5).');
L();
L('## Resumen');
L();
L('| Objetivo | Pasos cerrados | Horas del presupuesto | Hechas y verificadas |');
L('|---|---|---|---|');
if (fase0) L(`| Fase 0 — base operativa (código) | — | ${fase0[1]} | ${fase0[2]} |`);
for (const o of [1, 2, 3, 4, 5]) {
  const h = horasPorObj[o] ?? { presupuesto: 0, hecho: 0, pasos: 0, cerrados: 0 };
  L(`| ${o}. ${OBJETIVOS[o]} | ${h.cerrados} de ${h.pasos} | ${h.presupuesto} | ${h.hecho} |`);
}
if (totalPlan) L(`| **Total del proyecto** | | **${totalPlan[1]}** | **${totalPlan[2]} (${totalPlan[3]} %)** |`);
L();
const abiertos = [...pasos.values()].filter((p) => !p.cerrado);
// Si el plan dice en qué estado está cada paso abierto, se copia eso: es más
// preciso que lo que se puede deducir de los commits.
const seccionAbiertos = /### Pasos abiertos\n([\s\S]*?)\n### /.exec(plan);
if (abiertos.length && seccionAbiertos) {
  L('**Pasos sin cerrar** (sus horas no se cuentan):');
  L();
  L(seccionAbiertos[1].trim());
  L();
} else if (abiertos.length) {
  L('**Pasos sin cerrar** (sus horas no se cuentan):');
  L();
  for (const p of abiertos) {
    const c = porPaso.get(p.paso) ?? [];
    L(`- **${p.paso} ${p.titulo}** (${p.horas} h) — ` + (c.length ? 'implementado en ' + c.map((x) => '`' + x.sha + '`').join(', ') + '; falta su verificación completa (ver el plan).' : 'sin commits todavía.'));
  }
  L();
}

for (const o of [1, 2, 3, 4, 5]) {
  L(`## Objetivo ${o} — ${OBJETIVOS[o]}`);
  L();
  L('| Paso | Qué | h | Commits | Verificación que lo respalda |');
  L('|---|---|---|---|---|');
  for (const p of pasos.values()) {
    if (objetivoDe(p.paso) !== o) continue;
    const cs = (porPaso.get(p.paso) ?? []).map((c) => '`' + c.sha + '` ' + c.fecha).join('<br>') || '—';
    const verif = p.cerrado ? p.cerrado.verificacion : '*Sin cerrar.* Pedida: ' + p.verificacionPlan;
    L(`| ${p.paso} | ${p.titulo} | ${p.cerrado ? p.cerrado.horas : 0} de ${p.horas} | ${cs} | ${verif} |`);
  }
  L();
}

// Revisiones adversariales y trabajo transversal.
const extra = [...porPaso.entries()].filter(([k]) => !pasos.has(k));
if (extra.length) {
  L('## Revisiones adversariales y trabajo transversal');
  L();
  L('No suman horas propias (corrigen pasos ya contabilizados), pero son parte de lo que respalda que cada fase quedó bien hecha.');
  L();
  L('| Paso | Commits |');
  L('|---|---|');
  for (const [k, cs] of extra) L(`| ${k} | ${cs.map((c) => '`' + c.sha + '` ' + c.asunto.replace(/\|/g, '/')).join('<br>')} |`);
  L();
}

// Lo que encontraron las pruebas: se copia del plan tal cual.
const hallazgos = /### Lo que las pruebas encontraron[^\n]*\n([\s\S]*?)\n> \*\*Sobre el sistema visual/.exec(plan);
if (hallazgos) {
  L('## Lo que encontraron las pruebas');
  L();
  L(hallazgos[1].trim());
  L();
}

L('## Trazabilidad completa: commit → paso → objetivo');
L();
L('| Commit | Fecha | Paso | Objetivo | Asunto |');
L('|---|---|---|---|---|');
for (const c of commits) {
  const o = c.paso ? objetivoDe(c.paso) : null;
  const obj = o === 34 ? '3 y 4' : o === 0 ? 'Fase 0' : o ?? (c.obj ?? '—');
  L(`| \`${c.sha}\` | ${c.fecha} | ${c.paso ?? '—'} | ${obj} | ${c.asunto.replace(/\|/g, '/')} |`);
}
L();
L(`${commits.length} commits en total; ${commits.filter((c) => c.paso).length} con trailer de paso. Los que no lo tienen son del sitio institucional previo a la plataforma, de la Fase 0 (anterior al protocolo del plan) y de avance del plan.`);
L();

const salida = path.join(RAIZ, 'docs', 'INFORME-FINAL-ANR.md');
fs.writeFileSync(salida, lineas.join('\n'));
console.log('Informe en ' + path.relative(RAIZ, salida) + ' — ' + commits.length + ' commits, ' + pasos.size + ' pasos.');
