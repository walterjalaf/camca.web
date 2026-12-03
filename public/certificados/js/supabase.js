// =====================================================================
// Cliente de Supabase + utilidades de Storage e imágenes.
// La librería se carga como UMD en index.html y expone window.supabase.
// =====================================================================
import { CONFIG } from './config.js';

export const configurado =
  !CONFIG.SUPABASE_URL.includes('TU-PROYECTO') && !CONFIG.SUPABASE_ANON_KEY.includes('TU-ANON');

export const sb = configurado
  ? window.supabase.createClient(CONFIG.SUPABASE_URL, CONFIG.SUPABASE_ANON_KEY)
  : null;

const bucket = () => sb.storage.from(CONFIG.BUCKET);

/**
 * Reduce y normaliza una foto a JPEG antes de subirla.
 * - Respeta la orientación EXIF (fotos de celular giradas).
 * - Aplana transparencias sobre blanco.
 * - Garantiza un formato que pdfmake puede incrustar.
 */
export async function comprimirImagen(file, maxPx = CONFIG.FOTO_MAX_PX, calidad = CONFIG.FOTO_CALIDAD) {
  let bitmap;
  try {
    bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
  } catch {
    throw new Error('El archivo no es una imagen legible. Usar JPG, PNG o una foto de la cámara.');
  }
  const escala = Math.min(1, maxPx / Math.max(bitmap.width, bitmap.height));
  const w = Math.round(bitmap.width * escala);
  const h = Math.round(bitmap.height * escala);

  const canvas = document.createElement('canvas');
  canvas.width = w;
  canvas.height = h;
  const ctx = canvas.getContext('2d');
  ctx.fillStyle = '#ffffff';
  ctx.fillRect(0, 0, w, h);
  ctx.drawImage(bitmap, 0, 0, w, h);
  bitmap.close?.();

  return new Promise((resolve, reject) =>
    canvas.toBlob(
      (blob) => (blob ? resolve(blob) : reject(new Error('No se pudo procesar la imagen.'))),
      'image/jpeg',
      calidad
    )
  );
}

/** Sube un archivo al bucket privado. No sobrescribe salvo que se pida. */
export async function subirArchivo(ruta, blob, { contentType = 'image/jpeg', upsert = false } = {}) {
  const { error } = await bucket().upload(ruta, blob, { contentType, upsert, cacheControl: '3600' });
  if (error) throw new Error(`Storage: ${error.message}`);
  return ruta;
}

/** Borra archivos (se usa para deshacer subidas si falla el insert). */
export async function borrarArchivos(rutas) {
  if (!rutas?.length) return;
  const { error } = await bucket().remove(rutas);
  if (error) console.warn('No se pudieron borrar archivos huérfanos:', error.message);
}

/** URL temporal para ver un archivo privado en otra pestaña. */
export async function urlFirmada(ruta, segundos = 600) {
  const { data, error } = await bucket().createSignedUrl(ruta, segundos);
  if (error) throw new Error(`Storage: ${error.message}`);
  return data.signedUrl;
}

/** Descarga un archivo privado y lo devuelve como data URL (para el PDF). */
export async function descargarComoDataURL(ruta) {
  const { data, error } = await bucket().download(ruta);
  if (error) throw new Error(`Storage: ${error.message}`);
  // Para el PDF alcanza con menos resolución: el certificado pesa mucho menos
  try { return blobADataURL(await comprimirImagen(data, 1300, 0.7)); }
  catch { return blobADataURL(data); }
}

/** Descarga una URL pública o local (logos). Devuelve null si no existe. */
export async function urlADataURL(url) {
  if (!url) return null;
  try {
    const r = await fetch(url, { cache: 'no-cache' });
    if (!r.ok) return null;
    const blob = await r.blob();
    if (!/^image\/(png|jpe?g)$/.test(blob.type)) return null; // pdfmake solo PNG/JPG
    return blobADataURL(blob);
  } catch {
    return null;
  }
}

export function blobADataURL(blob) {
  return new Promise((resolve, reject) => {
    const lector = new FileReader();
    lector.onload = () => resolve(lector.result);
    lector.onerror = () => reject(new Error('No se pudo leer el archivo.'));
    lector.readAsDataURL(blob);
  });
}

/**
 * Descarga muchas fotos en paralelo con un límite de concurrencia
 * (evita saturar la conexión en obra). Devuelve Map(ruta -> dataURL|null).
 */
export async function descargarFotos(rutas, alProgresar = () => {}, concurrencia = 4) {
  const unicas = [...new Set(rutas.filter(Boolean))];
  const resultado = new Map();
  let hechas = 0;
  const cola = [...unicas];

  async function trabajador() {
    while (cola.length) {
      const ruta = cola.shift();
      try {
        resultado.set(ruta, await descargarComoDataURL(ruta));
      } catch (e) {
        console.warn('Foto no disponible:', ruta, e.message);
        resultado.set(ruta, null);
      }
      alProgresar(++hechas, unicas.length);
    }
  }
  await Promise.all(Array.from({ length: Math.min(concurrencia, unicas.length) }, trabajador));
  return resultado;
}

/**
 * Prepara un logo para el encabezado del PDF:
 *  1. Quita el fondo liso que toca los bordes (relleno desde los bordes, no
 *     toca el interior del logo) y lo deja blanco.
 *  2. Recorta el margen vacío para que el logo ocupe todo su espacio.
 * Devuelve { dataURL, aspecto } o null si no hay logo.
 */
export async function prepararLogo(url) {
  const original = await urlADataURL(url);
  if (!original) return null;
  try {
    const img = await new Promise((ok, mal) => {
      const i = new Image();
      i.onload = () => ok(i);
      i.onerror = mal;
      i.src = original;
    });
    const w = img.naturalWidth, h = img.naturalHeight;
    const cv = document.createElement('canvas');
    cv.width = w; cv.height = h;
    const ctx = cv.getContext('2d', { willReadFrequently: true });
    ctx.fillStyle = '#ffffff';
    ctx.fillRect(0, 0, w, h);          // aplana transparencias sobre blanco
    ctx.drawImage(img, 0, 0);
    const datos = ctx.getImageData(0, 0, w, h);
    const px = datos.data;

    // Color de fondo: promedio de las 4 esquinas
    const esquina = (x, y) => { const k = (y * w + x) * 4; return [px[k], px[k + 1], px[k + 2]]; };
    const muestras = [esquina(0, 0), esquina(w - 1, 0), esquina(0, h - 1), esquina(w - 1, h - 1)];
    const fondo = [0, 1, 2].map((c) => muestras.reduce((t, m) => t + m[c], 0) / 4);
    const cerca = (k, ref, tol) =>
      Math.abs(px[k] - ref[0]) + Math.abs(px[k + 1] - ref[1]) + Math.abs(px[k + 2] - ref[2]) <= tol;

    // 1. Relleno desde los bordes: todo lo conectado al borde y parecido al fondo pasa a blanco
    const visto = new Uint8Array(w * h);
    const pila = [];
    for (let x = 0; x < w; x++) pila.push(x, (h - 1) * w + x);
    for (let y = 0; y < h; y++) pila.push(y * w, y * w + w - 1);
    while (pila.length) {
      const i = pila.pop();
      if (visto[i]) continue;
      visto[i] = 1;
      const k = i * 4;
      if (!cerca(k, fondo, 60)) continue;
      px[k] = px[k + 1] = px[k + 2] = 255;
      const x = i % w, y = (i / w) | 0;
      if (x > 0) pila.push(i - 1);
      if (x < w - 1) pila.push(i + 1);
      if (y > 0) pila.push(i - w);
      if (y < h - 1) pila.push(i + w);
    }
    ctx.putImageData(datos, 0, 0);

    // 2. Recorte del margen blanco
    const blanco = [255, 255, 255];
    let x0 = w, y0 = h, x1 = -1, y1 = -1;
    for (let y = 0; y < h; y++) {
      for (let x = 0; x < w; x++) {
        if (!cerca((y * w + x) * 4, blanco, 45)) {
          if (x < x0) x0 = x; if (x > x1) x1 = x;
          if (y < y0) y0 = y; if (y > y1) y1 = y;
        }
      }
    }
    if (x1 < 0) return { dataURL: original, aspecto: w / h };

    // Descarta líneas finas aisladas en los bordes (ej.: un separador vertical)
    const colConTinta = (x) => {
      for (let y = y0; y <= y1; y++) if (!cerca((y * w + x) * 4, blanco, 45)) return true;
      return false;
    };
    const segmentos = [];
    for (let x = x0; x <= x1; x++) {
      if (!colConTinta(x)) continue;
      const ult = segmentos[segmentos.length - 1];
      if (ult && x - ult[1] <= 1) ult[1] = x; else segmentos.push([x, x]);
    }
    const anchoTotal = x1 - x0 + 1;
    const fino = (sg) => sg[1] - sg[0] + 1 <= Math.max(3, anchoTotal * 0.015);
    const hueco = (a, b) => b[0] - a[1] > anchoTotal * 0.04;
    while (segmentos.length > 1 && fino(segmentos[0]) && hueco(segmentos[0], segmentos[1])) segmentos.shift();
    while (segmentos.length > 1 && fino(segmentos[segmentos.length - 1])
           && hueco(segmentos[segmentos.length - 2], segmentos[segmentos.length - 1])) segmentos.pop();
    x0 = segmentos[0][0]; x1 = segmentos[segmentos.length - 1][1];
    // Recalcula el alto con las columnas que quedaron
    y0 = h; y1 = -1;
    for (let y = 0; y < h; y++) {
      for (let x = x0; x <= x1; x++) {
        if (!cerca((y * w + x) * 4, blanco, 45)) { if (y < y0) y0 = y; if (y > y1) y1 = y; break; }
      }
    }
    const pad = Math.round(Math.max(x1 - x0, y1 - y0) * 0.02);
    x0 = Math.max(0, x0 - pad); y0 = Math.max(0, y0 - pad);
    x1 = Math.min(w - 1, x1 + pad); y1 = Math.min(h - 1, y1 + pad);
    const cw = x1 - x0 + 1, ch = y1 - y0 + 1;
    const recorte = document.createElement('canvas');
    recorte.width = cw; recorte.height = ch;
    recorte.getContext('2d').drawImage(cv, x0, y0, cw, ch, 0, 0, cw, ch);
    return { dataURL: recorte.toDataURL('image/png'), aspecto: cw / ch };
  } catch {
    return { dataURL: original, aspecto: 3 };
  }
}
