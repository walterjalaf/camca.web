// Mide el corredor real de las rutas y cuántas teselas haría falta guardar.
//
// POR QUÉ ESTO EXISTE ANTES QUE EL MAPA:
//
// El plan (F1.8) y el supuesto S7 dicen "teselas sólo del corredor real,
// servidas desde el propio hosting". Antes de decidir NADA hace falta saber de
// qué tamaño estamos hablando: si el corredor son 400 teselas, se guardan y
// listo; si son 40.000, no entra en el plan de hosting ni en el teléfono de un
// chofer, y el mapa offline tiene que ser otra cosa.
//
// Esta herramienta NO descarga nada. Calcula el conjunto de teselas del
// corredor a partir del dataset y lo escribe como manifiesto. De dónde salen
// las imágenes es una decisión que sigue abierta (S7): el bulk download de los
// servidores de OpenStreetMap viola su política de uso, así que la alternativa
// es renderizar desde datos OSM con un motor propio o pagarle a un proveedor.
// Eso lo decide CAMCA con este número en la mano.
//
// Uso:
//   node tools/corredor_teselas.mjs [--zoom 12-16] [--buffer 2000]

import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const raiz = join(dirname(fileURLToPath(import.meta.url)), '..');

const args = process.argv.slice(2);
const opt = (nombre, def) => {
  const i = args.indexOf('--' + nombre);
  return i >= 0 && args[i + 1] ? args[i + 1] : def;
};
const [zMin, zMax] = String(opt('zoom', '12-16')).split('-').map(Number);
const bufferM = Number(opt('buffer', '2000'));

const dataset = JSON.parse(readFileSync(join(raiz, 'db', 'seed', 'dataset.json'), 'utf8'));

// ---------------------------------------------------------------------------
// Slippy map: lon/lat -> índice de tesela. Es la convención de OSM, Google y
// todo lo demás; no hay nada propio acá.
// ---------------------------------------------------------------------------
const tileX = (lon, z) => Math.floor(((lon + 180) / 360) * 2 ** z);
const tileY = (lat, z) => {
  const r = (lat * Math.PI) / 180;
  return Math.floor(((1 - Math.log(Math.tan(r) + 1 / Math.cos(r)) / Math.PI) / 2) * 2 ** z);
};

/** Metros por píxel en el ecuador, corregido por latitud. */
const metrosPorTesela = (lat, z) => 156543.03392 * Math.cos((lat * Math.PI) / 180) / 2 ** z * 256;

// ---------------------------------------------------------------------------
// El corredor: un buffer alrededor de cada tramo entre paradas consecutivas.
// No es el área de las paradas: es el camino entre ellas, que es por donde
// realmente anda la camioneta.
// ---------------------------------------------------------------------------
const porCodigo = new Map(dataset.sitios.map((s) => [s.codigo, s]));
const base = dataset.base;

const puntos = [];
for (const ruta of dataset.rutas) {
  const secuencia = [base];
  for (const p of ruta.paradas) {
    const s = porCodigo.get(p.sitio_codigo ?? p.codigo);
    if (s) secuencia.push(s);
  }
  secuencia.push(base);

  // Se muestrea cada tramo cada ~500 m para que el buffer siga la línea y no
  // sólo los extremos. Sin esto, un tramo de 40 km hasta Calingasta deja el
  // medio afuera.
  for (let i = 0; i < secuencia.length - 1; i++) {
    const a = secuencia[i];
    const b = secuencia[i + 1];
    const d = distancia(a.lat, a.lon, b.lat, b.lon);
    const pasos = Math.max(1, Math.ceil(d / 500));
    for (let k = 0; k <= pasos; k++) {
      puntos.push({
        lat: a.lat + ((b.lat - a.lat) * k) / pasos,
        lon: a.lon + ((b.lon - a.lon) * k) / pasos,
      });
    }
  }
}

function distancia(lat1, lon1, lat2, lon2) {
  const R = 6371000;
  const dLat = ((lat2 - lat1) * Math.PI) / 180;
  const dLon = ((lon2 - lon1) * Math.PI) / 180;
  const a =
    Math.sin(dLat / 2) ** 2 +
    Math.cos((lat1 * Math.PI) / 180) * Math.cos((lat2 * Math.PI) / 180) * Math.sin(dLon / 2) ** 2;
  return R * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a));
}

// ---------------------------------------------------------------------------
const manifiesto = { generado: null, buffer_m: bufferM, zooms: {}, total: 0 };
const porZoom = [];

for (let z = zMin; z <= zMax; z++) {
  const set = new Set();
  for (const p of puntos) {
    // Cuántas teselas cubre el buffer a este zoom y a esta latitud.
    const lado = metrosPorTesela(p.lat, z);
    const radio = Math.ceil(bufferM / lado);
    const x0 = tileX(p.lon, z);
    const y0 = tileY(p.lat, z);
    for (let dx = -radio; dx <= radio; dx++) {
      for (let dy = -radio; dy <= radio; dy++) {
        set.add(`${x0 + dx}/${y0 + dy}`);
      }
    }
  }
  manifiesto.zooms[z] = [...set].sort();
  manifiesto.total += set.size;
  porZoom.push({ z, teselas: set.size, ladoM: Math.round(metrosPorTesela(-31.5, z)) });
}

// 14 kB por tesela es lo que pesa una WebP de 256×256 de zona urbana con
// calidad 80. Es una estimación y se dice que lo es.
const KB_POR_TESELA = 14;
const pesoMB = (manifiesto.total * KB_POR_TESELA) / 1024;

const destino = join(raiz, 'db', 'seed', 'corredor.json');
mkdirSync(dirname(destino), { recursive: true });
writeFileSync(destino, JSON.stringify(manifiesto, null, 1));

console.log('Corredor de las 6 rutas, buffer de ' + bufferM + ' m');
console.log('Puntos muestreados sobre los tramos: ' + puntos.length);
console.log('');
console.log('  zoom   lado de tesela      teselas');
for (const r of porZoom) {
  console.log('  ' + String(r.z).padStart(4) + '   ' + String(r.ladoM + ' m').padStart(14) +
              '   ' + String(r.teselas).padStart(10));
}
console.log('  ' + '-'.repeat(38));
console.log('  total' + String(manifiesto.total).padStart(33));
console.log('');
console.log('Peso estimado: ' + pesoMB.toFixed(1) + ' MB a ~' + KB_POR_TESELA + ' kB por tesela WebP.');
console.log('Manifiesto escrito en db/seed/corredor.json');
console.log('');
console.log('NO se descargó ninguna tesela: de dónde salen las imágenes sigue');
console.log('siendo la decisión S7. Este número es lo que hace falta para tomarla.');
