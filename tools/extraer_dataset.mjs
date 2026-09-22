#!/usr/bin/env node
// ============================================================
// Extrae el dataset real embebido en docs/nuevo_desarrollo/panel_chofer.html
// y lo normaliza a db/seed/dataset.json.
//
// El prototipo guarda las paradas como una lista por dia, sin identidad de
// sitio: la misma direccion aparece repetida en dias distintos y la clave de
// hecho es el par (lat, lon). Para poder medir "planificado vs ejecutado"
// (Objetivo 1) hace falta que un sitio sea UNA fila estable, no una repeticion.
//
// Decisiones de datos tomadas a mano, documentadas aca porque NO se pueden
// derivar del archivo:
//
//  1. UCC y SUM UCC comparten coordenada exacta -> SE FUSIONAN: es el mismo
//     lugar con dos nombres.
//  2. "Centro Odontologico" figura en DOS coordenadas a ~1,8 km (Lun/Mie en
//     Agustin Gomez, Vie en Agustin Gomez 468 Oeste) -> NO se fusionan. Son
//     dos filas y la segunda queda marcada como sospechosa: una de las dos
//     coordenadas esta mal y lo tiene que resolver un chofer en campo.
//  3. "Barrio Aimara" (Lote 45) y "Frente Industrias Melo" (Ruta 20) comparten
//     coordenada EXACTA siendo lugares distintos, y ademas caen el mismo dia.
//     Es un error de carga: se marcan sospechosas.
//  4. Sitios con 3 decimales o menos tienen ~111 m de error, mas que el radio
//     de geocerca de 50 m: nunca podrian auto-tildarse. Se marcan sospechosos.
// ============================================================
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';

const HTML = 'docs/nuevo_desarrollo/panel_chofer.html';
const html = readFileSync(HTML, 'utf8');

const mRoutes = html.match(/const routes = (\{[\s\S]*?\});\s*\nconst base/);
const mBase = html.match(/const base = (\{[\s\S]*?\});/);
if (!mRoutes || !mBase) {
  console.error('No pude extraer routes/base de ' + HTML);
  process.exit(1);
}

const routes = JSON.parse(mRoutes[1]);
const base = JSON.parse(mBase[1]);

const DIA_ISO = { Lunes: 1, Martes: 2, 'Miércoles': 3, Jueves: 4, Viernes: 5, 'Sábado': 6 };

const decimales = (v) => (String(v).split('.')[1] || '').length;

// IDENTIDAD DEL SITIO = coordenada + nombre + direccion.
//
// No alcanza con la coordenada sola: "B. San Juan de los Olivos" Lote 164 y
// Lote 17 comparten coordenada (es el centroide del barrio) pero son dos
// domicilios con dos responsables distintos. Agrupar solo por coordenada los
// fusionaba en un sitio y hacia desaparecer una parada del plan.
// Lo mismo con La Ernestina Lote 42 / Lote 51.
//
// Y no alcanza con el nombre solo: "Centro Odontologico" aparece lunes y
// miercoles en la MISMA coordenada y direccion, y ahi si es un unico sitio.
const clave = (s) => [s.lat, s.lon, s.name, s.direccion || ''].join('|');

// --- 1. Agrupar apariciones por identidad de sitio ---
const porCoord = new Map();
for (const [dia, ruta] of Object.entries(routes)) {
  for (const s of ruta.stops) {
    const k = clave(s);
    if (!porCoord.has(k)) porCoord.set(k, { lat: s.lat, lon: s.lon, apariciones: [] });
    porCoord.get(k).apariciones.push({ dia, ...s });
  }
}

// --- 1b. Decision 1: fusionar los sitios cuya coordenada es identica y uno
// de los nombres contiene al otro (UCC dentro de SUM UCC). Son el mismo lugar
// escrito de dos maneras; todo lo demas que comparta coordenada NO se fusiona.
for (const [k1, a] of [...porCoord]) {
  if (!porCoord.has(k1)) continue;
  for (const [k2, b] of [...porCoord]) {
    if (k1 === k2 || !porCoord.has(k2)) continue;
    if (a.lat !== b.lat || a.lon !== b.lon) continue;
    const n1 = a.apariciones[0].name.toLowerCase();
    const n2 = b.apariciones[0].name.toLowerCase();
    // Nombres IDENTICOS en la misma coordenada NO se fusionan: son el caso
    // Olivos Lote 164 / Lote 17 y La Ernestina Lote 42 / Lote 51, es decir
    // dos domicilios reales bajo el centroide del barrio. Fusionarlos haria
    // desaparecer una parada del plan.
    // Mismo nombre y misma coordenada: la pregunta es si son dos servicios
    // distintos o el mismo sitio visitado varias veces por semana.
    // El desempate es el DIA. Si coinciden en el mismo dia son dos paradas
    // reales (Olivos Lote 164 y Lote 17 el lunes; La Ernestina 42 y 51 el
    // jueves) y hay que conservar las dos. Si caen en dias distintos es el
    // mismo lugar servido dos veces por semana, con la direccion escrita de
    // dos maneras (Reciclados Plasticos, martes y viernes).
    if (n1 === n2) {
      const dias1 = new Set(a.apariciones.map((x) => x.dia));
      const compartenDia = b.apariciones.some((x) => dias1.has(x.dia));
      if (compartenDia) continue;
      a.apariciones.push(...b.apariciones);
      porCoord.delete(k2);
      continue;
    }
    if (n1.includes(n2) || n2.includes(n1)) {
      a.apariciones.push(...b.apariciones);
      porCoord.delete(k2);
    }
  }
}

// --- 2. Un sitio por coordenada ---
const sitios = [];
let n = 0;
for (const [k, info] of porCoord) {
  const nombres = [...new Set(info.apariciones.map((a) => a.name))];
  const direcciones = [...new Set(info.apariciones.map((a) => a.direccion).filter(Boolean))];
  const responsables = [...new Set(info.apariciones.map((a) => a.responde).filter(Boolean))];

  // Nombre canonico: el mas largo suele ser el mas descriptivo.
  // Es lo que implementa la decision 1 (SUM UCC absorbe a UCC).
  const nombre = nombres.slice().sort((a, b) => b.length - a.length)[0];

  const prec = Math.min(decimales(info.lat), decimales(info.lon));
  const notas = [];
  let calidad = 'buena';

  if (prec <= 3) {
    calidad = 'sospechosa';
    notas.push('coordenada con ' + prec + ' decimales (unos 111 m de error, mayor que el radio de 50 m)');
  }

  if (nombres.length > 1) {
    notas.push('la misma coordenada aparece con nombres distintos: ' + nombres.join(' / '));
    // Si un nombre contiene al otro es la misma entidad (UCC / SUM UCC).
    // Si no, son lugares distintos compartiendo coordenada: error de carga.
    const bajos = nombres.map((x) => x.toLowerCase());
    const unoContieneAlOtro = bajos.some((a) => bajos.some((b) => a !== b && (a.includes(b) || b.includes(a))));
    if (!unoContieneAlOtro) {
      calidad = 'sospechosa';
      notas.push('lugares distintos compartiendo coordenada exacta: es un error de carga');
    }
  }

  sitios.push({
    codigo: 'SIT-' + String(++n).padStart(4, '0'),
    nombre,
    nombres_alternativos: nombres.filter((x) => x !== nombre),
    direccion: direcciones[0] || null,
    responsables,
    lat: info.lat,
    lon: info.lon,
    radio_m: 50,
    permanencia_seg: 90,
    geo_calidad: calidad,
    geo_nota: notas.join('; ') || null,
    cluster_id: null,
    seed_key: k,
    // Todas las claves originales que terminan en este sitio: incluye las
    // absorbidas por la fusion de la decision 1, que si no quedarian huerfanas
    // al resolver las paradas.
    claves_origen: [...new Set(info.apariciones.map((a) => clave(a)))],
  });
}

// Indice clave original -> codigo de sitio.
const codigoPorClave = new Map();
for (const s of sitios) {
  for (const k of s.claves_origen) codigoPorClave.set(k, s.codigo);
}

// --- 3. Decision 2: mismo nombre en coordenadas distintas ---
const porNombre = new Map();
for (const s of sitios) {
  if (!porNombre.has(s.nombre)) porNombre.set(s.nombre, []);
  porNombre.get(s.nombre).push(s);
}
for (const [nombre, lista] of porNombre) {
  if (lista.length < 2) continue;
  // Solo es sospechoso si las coordenadas REALMENTE difieren. Varios sitios
  // con el mismo nombre sobre la misma coordenada son lotes distintos del
  // mismo barrio, y eso es correcto, no un error de carga.
  const coords = new Set(lista.map((s) => s.lat + ',' + s.lon));
  if (coords.size < 2) continue;
  for (const s of lista.slice(1)) {
    s.geo_calidad = 'sospechosa';
    const nota = nombre + ' figura en ' + coords.size + ' coordenadas distintas: hay que verificar cual es la correcta';
    s.geo_nota = [s.geo_nota, nota].filter(Boolean).join('; ');
  }
}

// --- 4. Clusters: sitios que el GPS no puede separar ---
// Se agrupan por proximidad real (25 m), no solo por coordenada identica:
// dos puntos a 10 m tampoco son distinguibles con un radio de 50 m.
const R = 6371000;
const rad = Math.PI / 180;
const dist = (a, b) => {
  const dLat = (b.lat - a.lat) * rad;
  const dLon = (b.lon - a.lon) * rad;
  const h = Math.sin(dLat / 2) ** 2 + Math.cos(a.lat * rad) * Math.cos(b.lat * rad) * Math.sin(dLon / 2) ** 2;
  return R * 2 * Math.atan2(Math.sqrt(h), Math.sqrt(1 - h));
};
let cluster = 0;
for (let i = 0; i < sitios.length; i++) {
  for (let j = i + 1; j < sitios.length; j++) {
    if (dist(sitios[i], sitios[j]) <= 25) {
      const c = sitios[i].cluster_id || sitios[j].cluster_id || ++cluster;
      sitios[i].cluster_id = c;
      sitios[j].cluster_id = c;

      // Mismo nombre compartiendo coordenada = centroide de barrio, es
      // legitimo (Olivos 164/17, La Ernestina 42/51). Nombres DISTINTOS
      // pegados al metro es casi seguro un copiar-pegar mal hecho: el caso
      // Barrio Aimara (Lote 45) contra Frente Industrias Melo (Ruta 20),
      // que ademas caen el mismo dia.
      if (sitios[i].nombre !== sitios[j].nombre) {
        for (const s of [sitios[i], sitios[j]]) {
          s.geo_calidad = 'sospechosa';
          const otro = s === sitios[i] ? sitios[j].nombre : sitios[i].nombre;
          const nota = 'comparte coordenada con ' + otro + ', que es otro lugar: probable error de carga';
          if (!String(s.geo_nota || '').includes('probable error de carga')) {
            s.geo_nota = [s.geo_nota, nota].filter(Boolean).join('; ');
          }
        }
      }
    }
  }
}

// --- 5. Rutas y paradas plantilla ---
const rutas = [];
for (const [dia, ruta] of Object.entries(routes)) {
  const paradas = ruta.stops.map((s) => {
    const codigo = codigoPorClave.get(clave(s));
    if (!codigo) {
      console.error('Parada sin sitio resuelto: ' + dia + ' #' + s.order + ' ' + s.name);
      process.exit(1);
    }
    return {
      orden: s.order,
      sitio_codigo: codigo,
      cantidad: s.cant || 1,
      responsable: s.responde || null,
    };
  });
  rutas.push({
    dia_semana: DIA_ISO[dia],
    nombre: dia,
    color: ruta.color,
    km_estimado: ruta.km,
    paradas,
  });
}
rutas.sort((a, b) => a.dia_semana - b.dia_semana);

// --- 6. Clientes provisorios (del campo "responde" del prototipo) ---
// Ese campo mezcla razon social con nombre de contacto. Entran provisorios y
// sin CUIT: normalizarlos es trabajo de CAMCA y es precondicion del Obj. 3.
const clientes = [
  ...new Set(Object.values(routes).flatMap((r) => r.stops.map((s) => s.responde).filter(Boolean))),
].sort();

const salida = {
  origen: HTML,
  base,
  sitios,
  rutas,
  clientes_provisorios: clientes,
  resumen: {
    paradas_totales: Object.values(routes).reduce((a, r) => a + r.stops.length, 0),
    sitios_unicos: sitios.length,
    sitios_sospechosos: sitios.filter((s) => s.geo_calidad === 'sospechosa').length,
    clusters: cluster,
    clientes_provisorios: clientes.length,
    banios_semana: Object.values(routes).reduce((a, r) => a + r.stops.reduce((b, s) => b + (s.cant || 1), 0), 0),
    km_semana: +Object.values(routes).reduce((a, r) => a + r.km, 0).toFixed(1),
  },
};

mkdirSync('db/seed', { recursive: true });
writeFileSync('db/seed/dataset.json', JSON.stringify(salida, null, 2));

console.log('db/seed/dataset.json escrito');
console.table(salida.resumen);

console.log('\nSitios marcados como sospechosos (trabajo de campo para CAMCA):');
for (const s of sitios.filter((x) => x.geo_calidad === 'sospechosa')) {
  console.log('  ' + s.codigo + '  ' + s.nombre);
  console.log('      ' + s.geo_nota);
}

console.log('\nClusters (el GPS no los distingue: la app pide desambiguar a mano):');
const porCluster = {};
for (const s of sitios.filter((x) => x.cluster_id)) {
  (porCluster[s.cluster_id] ||= []).push(s.nombre);
}
for (const [c, ns] of Object.entries(porCluster)) {
  console.log('  cluster ' + c + ': ' + ns.join('  ||  '));
}
