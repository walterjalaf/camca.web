/**
 * Convierte un escaneo (JPG, PNG, foto del celular) en un PDF de una página.
 * Si ya es un PDF, lo devuelve tal cual. Sin librerías externas: la imagen
 * se incrusta como JPEG (DCTDecode) en un PDF mínimo, ancho de hoja A4.
 */
export async function aPDF(blob) {
  if (!blob) throw new Error('Falta el escaneo.');
  const cabecera = new Uint8Array(await blob.slice(0, 5).arrayBuffer());
  if (blob.type === 'application/pdf' || String.fromCharCode(...cabecera) === '%PDF-') {
    return blob.type === 'application/pdf' ? blob : new Blob([blob], { type: 'application/pdf' });
  }

  // Se redibuja en un canvas: corrige la orientación de fotos y unifica a JPEG
  const bmp = await createImageBitmap(blob, { imageOrientation: 'from-image' });
  const lienzo = document.createElement('canvas');
  lienzo.width = bmp.width;
  lienzo.height = bmp.height;
  const ctx = lienzo.getContext('2d');
  ctx.fillStyle = '#fff';
  ctx.fillRect(0, 0, lienzo.width, lienzo.height);
  ctx.drawImage(bmp, 0, 0);
  bmp.close?.();
  const jpeg = await new Promise((ok, mal) => lienzo.toBlob((b) => (b ? ok(b) : mal(new Error('No se pudo convertir el escaneo.'))), 'image/jpeg', 0.88));
  return pdfDeJPEG(new Uint8Array(await jpeg.arrayBuffer()), lienzo.width, lienzo.height);
}

export function pdfDeJPEG(bytes, ancho, alto) {
  const W = 595.28; // ancho A4 en puntos
  const H = Math.round((W * alto / ancho) * 100) / 100;
  const enc = new TextEncoder();
  const partes = [];
  const offsets = [];
  let largo = 0;
  const poner = (x) => {
    const b = typeof x === 'string' ? enc.encode(x) : x;
    partes.push(b);
    largo += b.length;
  };
  const objeto = (n, cuerpo) => { offsets[n] = largo; poner(`${n} 0 obj\n${cuerpo}\nendobj\n`); };

  poner('%PDF-1.4\n%\xE2\xE3\xCF\xD3\n'.replace(/[\xE2\xE3\xCF\xD3]/g, '')); // cabecera
  objeto(1, '<< /Type /Catalog /Pages 2 0 R >>');
  objeto(2, '<< /Type /Pages /Kids [3 0 R] /Count 1 >>');
  objeto(3, `<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ${W} ${H}] /Resources << /XObject << /Im0 5 0 R >> >> /Contents 4 0 R >>`);
  const contenido = `q ${W} 0 0 ${H} 0 0 cm /Im0 Do Q`;
  objeto(4, `<< /Length ${contenido.length} >>\nstream\n${contenido}\nendstream`);
  offsets[5] = largo;
  poner(`5 0 obj\n<< /Type /XObject /Subtype /Image /Width ${ancho} /Height ${alto} /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ${bytes.length} >>\nstream\n`);
  poner(bytes);
  poner('\nendstream\nendobj\n');

  const xref = largo;
  let tabla = 'xref\n0 6\n0000000000 65535 f \n';
  for (let n = 1; n <= 5; n++) tabla += `${String(offsets[n]).padStart(10, '0')} 00000 n \n`;
  poner(`${tabla}trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n${xref}\n%%EOF\n`);
  return new Blob(partes, { type: 'application/pdf' });
}
