// ============================================================
// Referencia técnica generada desde el código (F4.6).
//
// Lo que más rápido se desactualiza en una documentación técnica es la lista
// de rutas, la de tablas y la de claves de configuración. Acá no se escriben:
// se leen de api-src/rutas.php, db/migraciones/ y las llamadas a Config::get.
// Lo que sí se escribe a mano (arquitectura, decisiones) está en
// docs/TECNICO.md, que apunta a este archivo.
//
// Uso:
//   node tools/doc_tecnica.mjs        → docs/tecnica/REFERENCIA.md
// ============================================================

import fs from 'node:fs';
import path from 'node:path';

const RAIZ = process.cwd();
const leer = (p) => fs.readFileSync(path.join(RAIZ, p), 'utf8');
const L = [];

L.push('# Referencia técnica (generada)');
L.push('');
L.push('Generada por `node tools/doc_tecnica.mjs` desde el código. **No se edita a mano**: se regenera. La explicación de por qué las cosas son así está en `docs/TECNICO.md`.');
L.push('');

// --- Rutas ---
const rutas = leer('api-src/rutas.php');
L.push('## Rutas de la API (`/api/v1`)');
L.push('');
L.push('| Método | Ruta | Handler | Roles | Límite | CSRF |');
L.push('|---|---|---|---|---|---|');
let n = 0;
// Cada ruta va desde su «'GET /x' =>» hasta la siguiente (o el cierre del
// arreglo): las definiciones de varias líneas quedan enteras.
const inicios = [...rutas.matchAll(/^\s*'(GET|POST) ([^']+)'\s*=>/gm)];
for (const [i, m] of inicios.entries()) {
  const fin = i + 1 < inicios.length ? inicios[i + 1].index : rutas.lastIndexOf('];');
  const def = rutas.slice(m.index, fin).replace(/^\s*\/\/.*$/gm, '');
  const handler = (/'handler'\s*=>\s*'([^']+)'/.exec(def) ?? [])[1] ?? '?';
  const roles = [...def.matchAll(/Policy::([A-Z]+)/g)].map((x) => x[1].toLowerCase()).join(', ');
  const limite = [...def.matchAll(/'(usuario|ip|dispositivo)'\s*=>\s*\[(\d+),\s*(\d+)\]/g)].map((x) => `${x[2]}/${Number(x[3]) / 3600} h por ${x[1]}`).join('; ');
  const csrf = /'csrf'\s*=>\s*false/.test(def) ? 'no' : (m[1] === 'GET' ? '—' : 'sí');
  L.push(`| ${m[1]} | \`${m[2]}\` | ${handler} | ${roles} | ${limite || '—'} | ${csrf} |`);
  n++;
}
L.push('');
L.push(`${n} rutas. Admin puede todo lo de supervisor (\`Policy::IMPLICA\`); supervisor no puede lo de chofer; un cliente recibe 404 —nunca 403 ni 405— en todo lo que no es suyo.`);
L.push('');

// --- Tablas por migración ---
L.push('## Tablas, por migración');
L.push('');
L.push('Las migraciones son **sólo aditivas** y terminan en `-- FIN` (regla R3). `postbuild` las copia a `dist/api/migraciones` con un `MANIFEST.json` de sha256; el cron `migrar.php` se niega a aplicar un archivo cuyo hash no coincida.');
L.push('');
L.push('| Migración | Tablas nuevas | Qué introduce |');
L.push('|---|---|---|');
const dirMig = path.join(RAIZ, 'db', 'migraciones');
let tablas = 0;
for (const f of fs.readdirSync(dirMig).filter((x) => x.endsWith('.sql')).sort()) {
  const sql = fs.readFileSync(path.join(dirMig, f), 'utf8');
  const t = [...sql.matchAll(/CREATE TABLE IF NOT EXISTS\s+`?(\w+)`?/g)].map((x) => '`' + x[1] + '`');
  tablas += t.length;
  const que = (/^--\s*(.+)$/m.exec(sql) ?? [])[1] ?? '';
  L.push(`| ${f} | ${t.join(', ') || '(datos o columnas)'} | ${que.replace(/\|/g, '/')} |`);
}
L.push('');
L.push(`${tablas} tablas.`);
L.push('');

// --- Configuración ---
const claves = new Map();
const recorrer = (dir) => {
  for (const x of fs.readdirSync(dir, { withFileTypes: true })) {
    const p = path.join(dir, x.name);
    if (x.isDirectory()) recorrer(p);
    else if (x.name.endsWith('.php')) {
      for (const m of fs.readFileSync(p, 'utf8').matchAll(/Config::get\('([a-z_.]+)'(?:,\s*([^)]+))?\)/g)) {
        const k = m[1];
        if (!claves.has(k)) claves.set(k, { donde: new Set(), defecto: m[2] ? m[2].trim() : null });
        claves.get(k).donde.add(path.relative(RAIZ, p).split(path.sep).join('/'));
        if (m[2] && claves.get(k).defecto === null) claves.get(k).defecto = m[2].trim();
      }
    }
  }
};
recorrer(path.join(RAIZ, 'api-src'));
L.push('## Claves de `camca_priv/config.php`');
L.push('');
L.push('Las que tienen valor por defecto son opcionales. El ejemplo comentado está en `docs/deploy/config.ejemplo.php`.');
L.push('');
L.push('| Clave | Por defecto | Se usa en |');
L.push('|---|---|---|');
for (const [k, v] of [...claves.entries()].sort()) {
  L.push(`| \`${k}\` | ${v.defecto ? '`' + v.defecto.replace(/\|/g, '/') + '`' : '**obligatoria**'} | ${[...v.donde].map((d) => d.replace('api-src/', '')).join(', ')} |`);
}
L.push('');

// --- Crons ---
L.push('## Scripts de cron (`api/cli/`)');
L.push('');
L.push('| Script | Qué hace |');
L.push('|---|---|');
for (const f of fs.readdirSync(path.join(RAIZ, 'api-src', 'cli')).filter((x) => x.endsWith('.php') && !x.startsWith('_')).sort()) {
  const src = fs.readFileSync(path.join(RAIZ, 'api-src', 'cli', f), 'utf8');
  const que = (/\/\*\*\s*\n\s*\*\s*(.+)/.exec(src) ?? [])[1] ?? '';
  L.push(`| ${f} | ${que.replace(/\|/g, '/')} |`);
}
L.push('');

// --- Pruebas ---
const pkg = JSON.parse(leer('package.json'));
L.push('## Pruebas');
L.push('');
L.push('| Comando | Script |');
L.push('|---|---|');
for (const [k, v] of Object.entries(pkg.scripts)) if (/^(prueba|aceptacion|test|guard|piloto)/.test(k)) L.push(`| \`npm run ${k}\` | \`${v.length > 90 ? v.slice(0, 87) + '…' : v}\` |`);
L.push('');

fs.mkdirSync(path.join(RAIZ, 'docs', 'tecnica'), { recursive: true });
fs.writeFileSync(path.join(RAIZ, 'docs', 'tecnica', 'REFERENCIA.md'), L.join('\n'));
console.log(`docs/tecnica/REFERENCIA.md — ${n} rutas, ${tablas} tablas, ${claves.size} claves de configuración`);
