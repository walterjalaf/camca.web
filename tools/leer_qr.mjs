// ============================================================
// Lector de QR para las pruebas: decodifica con jsQR, que NO es nuestro.
//
// Qr.php genera el QR; si la prueba lo verificara con Qr.php, un error del
// codificador se confirmaría a sí mismo. Esto dibuja los módulos en un lienzo
// de píxeles y se lo da a un lector independiente, como haría un teléfono.
//
// Entrada (archivo JSON): [{ "lado": n, "modulos": [[x, y], ...] }, ...]
//   lado     cantidad de módulos por lado, SIN zona de silencio
//   modulos  los oscuros, con origen arriba a la izquierda
// Salida (stdout): un JSON con el texto leído de cada uno, o null.
//
// Uso:  node tools/leer_qr.mjs entrada.json
// ============================================================

import fs from 'node:fs';
import jsQR from 'jsqr';

const casos = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
const ESCALA = 6;

const salida = casos.map(({ lado, modulos }) => {
  const px = (lado + 8) * ESCALA;
  const rgba = new Uint8ClampedArray(px * px * 4).fill(255);
  for (const [x, y] of modulos) {
    for (let dy = 0; dy < ESCALA; dy++) {
      for (let dx = 0; dx < ESCALA; dx++) {
        const i = (((y + 4) * ESCALA + dy) * px + ((x + 4) * ESCALA + dx)) * 4;
        rgba[i] = rgba[i + 1] = rgba[i + 2] = 0;
      }
    }
  }
  const r = jsQR(rgba, px, px);
  return r ? Buffer.from(r.binaryData).toString('utf8') : null;
});

process.stdout.write(JSON.stringify(salida));
