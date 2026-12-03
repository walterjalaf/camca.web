// =====================================================================
// Escáner de documentos en el navegador (sin librerías externas).
//   1. Detecta la hoja en la foto (zona clara más grande) y propone 4 esquinas.
//   2. El operador ajusta las esquinas arrastrándolas.
//   3. Endereza la hoja (corrección de perspectiva) y la limpia:
//      fondo blanco parejo, sombras suavizadas y texto oscuro, como un escáner.
// Uso: const blob = await escanearDocumento(file); // null si se cancela
// =====================================================================

const LADO_TRABAJO = 2400; // tamaño máximo de la foto con la que se trabaja
const LADO_SALIDA = 2000;  // tamaño máximo del escaneo final
const CALIDAD = 0.85;

// ---------- Utilidades de imagen ----------
async function cargarImagen(file) {
  let bmp;
  try {
    bmp = await createImageBitmap(file, { imageOrientation: 'from-image' });
  } catch {
    throw new Error('El archivo no es una imagen legible. Usar JPG, PNG o una foto de la cámara.');
  }
  const k = Math.min(1, LADO_TRABAJO / Math.max(bmp.width, bmp.height));
  const cv = document.createElement('canvas');
  cv.width = Math.round(bmp.width * k);
  cv.height = Math.round(bmp.height * k);
  const ctx = cv.getContext('2d', { willReadFrequently: true });
  ctx.fillStyle = '#fff';
  ctx.fillRect(0, 0, cv.width, cv.height);
  ctx.drawImage(bmp, 0, 0, cv.width, cv.height);
  bmp.close?.();
  return cv;
}

function rotar90(cv) {
  const r = document.createElement('canvas');
  r.width = cv.height;
  r.height = cv.width;
  const ctx = r.getContext('2d');
  ctx.translate(r.width, 0);
  ctx.rotate(Math.PI / 2);
  ctx.drawImage(cv, 0, 0);
  return r;
}

// ---------- 1. Detección de la hoja ----------
function detectarEsquinas(cv) {
  const k = Math.min(1, 500 / Math.max(cv.width, cv.height));
  const w = Math.max(1, Math.round(cv.width * k));
  const h = Math.max(1, Math.round(cv.height * k));
  const peq = document.createElement('canvas');
  peq.width = w; peq.height = h;
  const ctx = peq.getContext('2d', { willReadFrequently: true });
  ctx.drawImage(cv, 0, 0, w, h);
  const px = ctx.getImageData(0, 0, w, h).data;

  // Gris y umbral de Otsu
  const gris = new Uint8Array(w * h);
  const hist = new Array(256).fill(0);
  for (let i = 0; i < w * h; i++) {
    const g = (px[i * 4] * 299 + px[i * 4 + 1] * 587 + px[i * 4 + 2] * 114) / 1000 | 0;
    gris[i] = g; hist[g]++;
  }
  const total = w * h;
  let suma = 0; for (let t = 0; t < 256; t++) suma += t * hist[t];
  let sB = 0, wB = 0, mejor = 0, umbral = 128;
  for (let t = 0; t < 256; t++) {
    wB += hist[t]; if (!wB) continue;
    const wF = total - wB; if (!wF) break;
    sB += t * hist[t];
    const mB = sB / wB, mF = (suma - sB) / wF;
    const v = wB * wF * (mB - mF) ** 2;
    if (v > mejor) { mejor = v; umbral = t; }
  }

  // Componente clara más grande (la hoja)
  const etiqueta = new Int32Array(w * h).fill(-1);
  let mayor = -1, tamMayor = 0, id = 0;
  const pila = [];
  for (let i = 0; i < w * h; i++) {
    if (etiqueta[i] !== -1 || gris[i] <= umbral) continue;
    let tam = 0; pila.push(i); etiqueta[i] = id;
    while (pila.length) {
      const p = pila.pop(); tam++;
      const x = p % w, y = (p / w) | 0;
      const vec = [x > 0 ? p - 1 : -1, x < w - 1 ? p + 1 : -1, y > 0 ? p - w : -1, y < h - 1 ? p + w : -1];
      for (const q of vec) if (q >= 0 && etiqueta[q] === -1 && gris[q] > umbral) { etiqueta[q] = id; pila.push(q); }
    }
    if (tam > tamMayor) { tamMayor = tam; mayor = id; }
    id++;
  }

  const margen = (f) => [
    { x: cv.width * f, y: cv.height * f }, { x: cv.width * (1 - f), y: cv.height * f },
    { x: cv.width * (1 - f), y: cv.height * (1 - f) }, { x: cv.width * f, y: cv.height * (1 - f) },
  ];
  // Si la zona clara es muy chica o es toda la foto, no hay hoja clara: se propone casi toda la imagen
  if (mayor < 0 || tamMayor < total * 0.12 || tamMayor > total * 0.97) return margen(0.03);

  // Esquinas: extremos de x+y y x−y dentro de la hoja
  let tl, tr, br, bl;
  let minS = Infinity, maxS = -Infinity, minD = Infinity, maxD = -Infinity;
  for (let i = 0; i < w * h; i++) {
    if (etiqueta[i] !== mayor) continue;
    const x = i % w, y = (i / w) | 0, s = x + y, d = x - y;
    if (s < minS) { minS = s; tl = { x, y }; }
    if (s > maxS) { maxS = s; br = { x, y }; }
    if (d > maxD) { maxD = d; tr = { x, y }; }
    if (d < minD) { minD = d; bl = { x, y }; }
  }
  return [tl, tr, br, bl].map((p) => ({ x: (p.x + 0.5) / k, y: (p.y + 0.5) / k }));
}

// ---------- 3. Enderezado (homografía) ----------
function resolver(A, b) {
  const n = b.length;
  for (let i = 0; i < n; i++) {
    let max = i;
    for (let r = i + 1; r < n; r++) if (Math.abs(A[r][i]) > Math.abs(A[max][i])) max = r;
    [A[i], A[max]] = [A[max], A[i]]; [b[i], b[max]] = [b[max], b[i]];
    for (let r = i + 1; r < n; r++) {
      const f = A[r][i] / A[i][i];
      for (let c = i; c < n; c++) A[r][c] -= f * A[i][c];
      b[r] -= f * b[i];
    }
  }
  const x = new Array(n).fill(0);
  for (let i = n - 1; i >= 0; i--) {
    let s = b[i];
    for (let c = i + 1; c < n; c++) s -= A[i][c] * x[c];
    x[i] = s / A[i][i];
  }
  return x;
}

// Homografía que lleva puntos de "de" a "a"
function homografia(de, a) {
  const A = [], b = [];
  for (let i = 0; i < 4; i++) {
    const { x, y } = de[i], { x: u, y: v } = a[i];
    A.push([x, y, 1, 0, 0, 0, -u * x, -u * y]); b.push(u);
    A.push([0, 0, 0, x, y, 1, -v * x, -v * y]); b.push(v);
  }
  const h = resolver(A, b);
  return [...h, 1];
}

const dist = (p, q) => Math.hypot(p.x - q.x, p.y - q.y);

function enderezar(cv, esq) {
  const [tl, tr, br, bl] = esq;
  let ancho = Math.max(dist(tl, tr), dist(bl, br));
  let alto = Math.max(dist(tl, bl), dist(tr, br));
  const k = Math.min(1, LADO_SALIDA / Math.max(ancho, alto));
  ancho = Math.max(10, Math.round(ancho * k));
  alto = Math.max(10, Math.round(alto * k));

  const H = homografia(
    [{ x: 0, y: 0 }, { x: ancho - 1, y: 0 }, { x: ancho - 1, y: alto - 1 }, { x: 0, y: alto - 1 }],
    esq,
  );
  const src = cv.getContext('2d', { willReadFrequently: true }).getImageData(0, 0, cv.width, cv.height);
  const sw = cv.width, sh = cv.height, sd = src.data;
  const out = document.createElement('canvas');
  out.width = ancho; out.height = alto;
  const octx = out.getContext('2d');
  const dst = octx.createImageData(ancho, alto);
  const dd = dst.data;

  for (let y = 0; y < alto; y++) {
    for (let x = 0; x < ancho; x++) {
      const den = H[6] * x + H[7] * y + 1;
      let u = (H[0] * x + H[1] * y + H[2]) / den;
      let v = (H[3] * x + H[4] * y + H[5]) / den;
      u = Math.min(sw - 1.001, Math.max(0, u));
      v = Math.min(sh - 1.001, Math.max(0, v));
      const x0 = u | 0, y0 = v | 0, fx = u - x0, fy = v - y0;
      const i00 = (y0 * sw + x0) * 4, i10 = i00 + 4, i01 = i00 + sw * 4, i11 = i01 + 4;
      const o = (y * ancho + x) * 4;
      for (let c = 0; c < 3; c++) {
        dd[o + c] = (sd[i00 + c] * (1 - fx) + sd[i10 + c] * fx) * (1 - fy)
                  + (sd[i01 + c] * (1 - fx) + sd[i11 + c] * fx) * fy;
      }
      dd[o + 3] = 255;
    }
  }
  octx.putImageData(dst, 0, 0);
  return out;
}

// ---------- Limpieza tipo escáner ----------
function limpiar(cv, modo) {
  const w = cv.width, h = cv.height;
  const ctx = cv.getContext('2d', { willReadFrequently: true });
  const img = ctx.getImageData(0, 0, w, h);
  const d = img.data;

  // Fondo estimado: la imagen muy reducida y vuelta a ampliar (borra el texto, queda la luz)
  const chico = document.createElement('canvas');
  chico.width = Math.max(1, Math.round(w / 24)); chico.height = Math.max(1, Math.round(h / 24));
  const cctx = chico.getContext('2d');
  cctx.filter = 'blur(2px)';
  cctx.drawImage(cv, 0, 0, chico.width, chico.height);
  const fondo = document.createElement('canvas');
  fondo.width = w; fondo.height = h;
  const fctx = fondo.getContext('2d', { willReadFrequently: true });
  fctx.imageSmoothingQuality = 'high';
  fctx.drawImage(chico, 0, 0, w, h);
  const f = fctx.getImageData(0, 0, w, h).data;

  for (let i = 0; i < d.length; i += 4) {
    if (modo === 'color') {
      for (let c = 0; c < 3; c++) {
        const v = (d[i + c] / Math.max(40, f[i + c])) * 255;
        d[i + c] = Math.max(0, Math.min(255, (v - 20) * 1.1));
      }
    } else {
      const g = 0.299 * d[i] + 0.587 * d[i + 1] + 0.114 * d[i + 2];
      const gf = 0.299 * f[i] + 0.587 * f[i + 1] + 0.114 * f[i + 2];
      let v = (g / Math.max(40, gf)) * 255;       // fondo parejo
      v = (v - 60) * (255 / 175);                 // más contraste
      v = 255 * Math.pow(Math.max(0, Math.min(255, v)) / 255, 1.6); // texto más oscuro
      d[i] = d[i + 1] = d[i + 2] = Math.max(0, Math.min(255, v));
    }
  }
  ctx.putImageData(img, 0, 0);
  return cv;
}

const aBlob = (cv) => new Promise((ok, mal) =>
  cv.toBlob((b) => (b ? ok(b) : mal(new Error('No se pudo generar el escaneo.'))), 'image/jpeg', CALIDAD));

// ---------- 2. Pantalla de ajuste ----------
export function escanearDocumento(file) {
  return new Promise((resolver_, rechazar) => {
    (async () => {
      let cv = await cargarImagen(file);
      let esq = detectarEsquinas(cv);
      let modo = 'documento';

      const capa = document.createElement('div');
      capa.className = 'fixed inset-0 z-[60] flex flex-col bg-bosque text-white';
      capa.setAttribute('role', 'dialog');
      capa.setAttribute('aria-label', 'Ajustar escaneo');
      capa.innerHTML = `
        <div class="flex items-center justify-between gap-3 border-b-[3px] border-terracota px-4 py-3">
          <p class="titulo-marca text-2xl">Ajustar escaneo</p>
          <button data-a="cancelar" class="rounded px-2 py-1 text-sm font-semibold underline-offset-2 hover:underline">Cancelar</button>
        </div>
        <p class="px-4 pt-3 text-sm text-white/80">Arrastrar los 4 círculos a las esquinas de la hoja.</p>
        <div data-zona class="relative mx-auto my-3 flex-1 touch-none select-none overflow-hidden" style="width:100%;max-width:900px">
          <canvas data-lienzo class="absolute inset-0 m-auto"></canvas>
          <svg data-marco class="pointer-events-none absolute inset-0 h-full w-full"></svg>
        </div>
        <div class="flex flex-wrap items-center justify-center gap-2 border-t border-white/20 px-4 py-3">
          <button data-a="girar" class="btn border border-white/40 text-white hover:bg-white/10">Girar</button>
          <button data-a="completa" class="btn border border-white/40 text-white hover:bg-white/10">Hoja completa</button>
          <label class="flex items-center gap-2 px-2 text-sm"><input data-a="color" type="checkbox" class="accent-azurita"> Mantener color</label>
          <button data-a="usar" class="btn bg-white text-bosque hover:bg-papel">Usar escaneo</button>
        </div>`;
      document.body.append(capa);
      document.body.style.overflow = 'hidden';

      const zona = capa.querySelector('[data-zona]');
      const lienzo = capa.querySelector('[data-lienzo]');
      const marco = capa.querySelector('[data-marco]');
      let escala = 1, ox = 0, oy = 0;
      const manijas = esq.map(() => {
        const m = document.createElement('div');
        m.className = 'absolute h-9 w-9 -translate-x-1/2 -translate-y-1/2 rounded-full border-[3px] border-white bg-terracota/80 shadow';
        m.style.touchAction = 'none';
        zona.append(m);
        return m;
      });

      function dibujar() {
        const zw = zona.clientWidth, zh = zona.clientHeight;
        escala = Math.min(zw / cv.width, zh / cv.height);
        const w = cv.width * escala, h = cv.height * escala;
        ox = (zw - w) / 2; oy = (zh - h) / 2;
        lienzo.width = Math.round(w); lienzo.height = Math.round(h);
        lienzo.style.width = `${w}px`; lienzo.style.height = `${h}px`;
        lienzo.style.left = `${ox}px`; lienzo.style.top = `${oy}px`; lienzo.style.margin = '0';
        lienzo.getContext('2d').drawImage(cv, 0, 0, lienzo.width, lienzo.height);
        posicionar();
      }
      function posicionar() {
        const pts = esq.map((p) => [ox + p.x * escala, oy + p.y * escala]);
        manijas.forEach((m, i) => { m.style.left = `${pts[i][0]}px`; m.style.top = `${pts[i][1]}px`; });
        marco.innerHTML = `<polygon points="${pts.map((p) => p.join(',')).join(' ')}" fill="rgba(46,125,83,.18)" stroke="#fff" stroke-width="2"/>`;
      }
      manijas.forEach((m, i) => {
        m.addEventListener('pointerdown', (e) => {
          e.preventDefault();
          m.setPointerCapture(e.pointerId);
          const mover = (ev) => {
            const r = zona.getBoundingClientRect();
            esq[i] = {
              x: Math.min(cv.width, Math.max(0, (ev.clientX - r.left - ox) / escala)),
              y: Math.min(cv.height, Math.max(0, (ev.clientY - r.top - oy) / escala)),
            };
            posicionar();
          };
          const soltar = () => { m.removeEventListener('pointermove', mover); m.removeEventListener('pointerup', soltar); };
          m.addEventListener('pointermove', mover);
          m.addEventListener('pointerup', soltar);
        });
      });

      const cerrar = (valor) => {
        window.removeEventListener('resize', dibujar);
        document.body.style.overflow = '';
        capa.remove();
        resolver_(valor);
      };
      capa.addEventListener('click', async (e) => {
        const a = e.target.closest('[data-a]')?.dataset.a;
        if (a === 'cancelar') cerrar(null);
        if (a === 'girar') {
          const viejo = cv.height;
          cv = rotar90(cv);
          esq = esq.map((p) => ({ x: viejo - p.y, y: p.x }));
          esq = [esq[3], esq[0], esq[1], esq[2]];
          dibujar();
        }
        if (a === 'completa') {
          esq = [{ x: 0, y: 0 }, { x: cv.width, y: 0 }, { x: cv.width, y: cv.height }, { x: 0, y: cv.height }];
          posicionar();
        }
        if (a === 'usar') {
          const boton = e.target.closest('button');
          boton.disabled = true; boton.textContent = 'Procesando…';
          await new Promise((r) => setTimeout(r, 30)); // deja ver el cambio de texto
          try {
            const final = limpiar(enderezar(cv, esq), modo);
            cerrar(await aBlob(final));
          } catch (err) {
            capa.remove(); document.body.style.overflow = '';
            rechazar(err);
          }
        }
      });
      capa.querySelector('[data-a="color"]').addEventListener('change', (e) => { modo = e.target.checked ? 'color' : 'documento'; });
      window.addEventListener('resize', dibujar);
      requestAnimationFrame(dibujar);
    })().catch(rechazar);
  });
}

// Exportadas para pruebas
export const _interno = { detectarEsquinas, enderezar, limpiar, homografia };
