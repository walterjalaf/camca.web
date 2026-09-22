#!/usr/bin/env node
// Genera los iconos de la PWA desde el isotipo de marca (el cubo isometrico),
// con los colores reales de tokens.css. Se corre a mano, no en cada build.
import sharp from 'sharp';

const INK = '#0B3B24';
const CARA = '#2E7D53';
const TAPA = '#9C8D7C';
const PAPEL = '#F7F5F0';

// `margen` deja el area segura que Android recorta en los iconos maskable:
// sin eso el cubo queda cortado en los lanzadores con mascara circular.
const svg = (tam, margen, fondo) => {
  const c = tam / 2;
  const r = (tam * (1 - margen)) / 2;
  const mitad = r * 0.62;
  return `<svg xmlns="http://www.w3.org/2000/svg" width="${tam}" height="${tam}" viewBox="0 0 ${tam} ${tam}">
    <rect width="${tam}" height="${tam}" fill="${fondo}"/>
    <g transform="translate(${c},${c})">
      <polygon points="0,${-r} ${mitad},${-r * 0.45} 0,${r * 0.1} ${-mitad},${-r * 0.45}" fill="${TAPA}"/>
      <polygon points="${-mitad},${-r * 0.45} 0,${r * 0.1} 0,${r * 0.95} ${-mitad},${r * 0.4}" fill="${PAPEL}"/>
      <polygon points="${mitad},${-r * 0.45} 0,${r * 0.1} 0,${r * 0.95} ${mitad},${r * 0.4}" fill="${CARA}"/>
    </g>
  </svg>`;
};

const salidas = [
  ['public/app/icono-180.png', 180, 0.22, INK],
  ['public/app/icono-192.png', 192, 0.22, INK],
  ['public/app/icono-512.png', 512, 0.22, INK],
  // maskable: mas margen, porque el lanzador recorta hasta el 20% de cada borde
  ['public/app/icono-mascara-512.png', 512, 0.42, INK],
];

for (const [ruta, tam, margen, fondo] of salidas) {
  await sharp(Buffer.from(svg(tam, margen, fondo))).png().toFile(ruta);
  console.log('  ' + ruta);
}
console.log('Iconos generados.');
