// ============================================================
// Mapa de calles del panel de oficina: se arrastra, se acerca y se aleja.
//
// NO ES EL MAPA DEL CHOFER. Aquel (mapa.js) se usa sin señal arriba del cerro
// y por eso no depende de teselas. Este se usa desde una computadora con red,
// y la pregunta es otra: «¿por dónde anduvo el camión?». Esa sí necesita las
// calles.
//
// Propio y chico, sin librería: son dos capas apiladas.
//
//   fondo   las teselas, imágenes de 256 px que se piden a medida que entran
//           en pantalla (teselas.js). Si no hay teselas, el fondo queda liso y
//           todo lo demás funciona igual.
//   capa    un SVG con lo nuestro (unidades, recorrido, paradas). Lo arma quien
//           usa el mapa, con una función que recibe cómo pasar de latitud y
//           longitud a píxeles.
//
// Las coordenadas de la capa NO son las del mundo: a zoom 18 el mundo mide 67
// millones de píxeles y un SVG pierde precisión mucho antes. Se dibuja
// relativo a un origen cercano y al arrastrar sólo se mueve el grupo entero.
// ============================================================

const TAM = 256;
const NS = 'http://www.w3.org/2000/svg';
const CIRCUNFERENCIA_M = 40075016.686;

/** Web Mercator normalizado a 0..1: la misma proyección que mapa.js. */
export function proyectar(lat, lon) {
  const r = (Math.max(-85.05, Math.min(85.05, lat)) * Math.PI) / 180;
  return { x: (lon + 180) / 360, y: (1 - Math.log(Math.tan(r) + 1 / Math.cos(r)) / Math.PI) / 2 };
}

const acotar = (n, min, max) => Math.max(min, Math.min(max, n));

export class MapaCalles {
  /**
   * @param {HTMLElement} cont
   * @param {object} op
   * @param {(z:number,x:number,y:number,haceFalta:()=>boolean)=>Promise<string|null>} [op.teselas]
   * @param {(ctx:{xy:(lat:number,lon:number)=>number[],px:(m:number,lat:number)=>number,zoom:number})=>string} [op.capa]
   * @param {(valor:string, el:Element)=>void} [op.alTocar] clic sobre algo de la capa que lleve data-mc
   * @param {()=>void} [op.alEncuadrar] el botón «Ver todo»
   * @param {{texto:string,url:string}} [op.atribucion]
   */
  constructor(cont, op = {}) {
    this.cont = cont;
    this.op = op;
    this.zoomMin = op.zoomMin ?? 4;
    this.zoomMax = op.zoomMax ?? 18;
    this.z = 12;
    this.cx = 0;
    this.cy = 0;
    this.w = 0;
    this.h = 0;
    this.ref = { x: 0, y: 0, z: -1 };
    this.imgs = new Map();
    this.pendiente = null;
    /** El usuario lo movió: quien lo usa deja de reencuadrarlo solo. */
    this.tocado = false;
    this.punteros = new Map();
    this.arrastre = null;
    this.pellizco = null;
    this.rueda = 0;
    /** La rueda acerca el mapa: se le hizo clic y el puntero todavía no salió (ver alRodar). */
    this.ruedaActiva = false;

    cont.classList.add('mc');
    cont.tabIndex = 0;
    cont.setAttribute('role', 'group');
    cont.setAttribute('aria-label', op.etiqueta ?? 'Mapa');
    cont.innerHTML = '';

    this.fondo = this.nuevoFondo();
    this.svg = document.createElementNS(NS, 'svg');
    this.svg.setAttribute('class', 'mc-capa');
    this.g = document.createElementNS(NS, 'g');
    this.svg.appendChild(this.g);
    cont.appendChild(this.svg);

    const controles = document.createElement('div');
    controles.className = 'mc-controles';
    controles.innerHTML =
      '<button class="mc-btn" type="button" data-mapa="mas" aria-label="Acercar el mapa">+</button>' +
      '<button class="mc-btn" type="button" data-mapa="menos" aria-label="Alejar el mapa">−</button>' +
      '<button class="mc-btn mc-btn--texto" type="button" data-mapa="todo">Ver todo</button>';
    cont.appendChild(controles);

    if (op.teselas && op.atribucion?.texto) {
      const pie = document.createElement('p');
      pie.className = 'mc-atribucion';
      const a = document.createElement('a');
      a.href = op.atribucion.url || '#';
      a.target = '_blank';
      a.rel = 'noopener';
      a.textContent = op.atribucion.texto;
      pie.appendChild(a);
      cont.appendChild(pie);
    }

    controles.addEventListener('click', (ev) => {
      const b = ev.target.closest('button[data-mapa]');
      if (!b) return;
      if (b.dataset.mapa === 'mas') this.acercar(1);
      else if (b.dataset.mapa === 'menos') this.acercar(-1);
      else { this.tocado = false; this.op.alEncuadrar?.(); }
    });

    cont.addEventListener('pointerdown', (ev) => this.alBajar(ev));
    cont.addEventListener('pointermove', (ev) => this.alMover(ev));
    cont.addEventListener('pointerup', (ev) => this.alSoltar(ev));
    cont.addEventListener('pointercancel', (ev) => this.alSoltar(ev));
    cont.addEventListener('wheel', (ev) => this.alRodar(ev), { passive: false });
    cont.addEventListener('pointerleave', () => { this.ruedaActiva = false; this.rueda = 0; });
    cont.addEventListener('dblclick', (ev) => {
      if (ev.target.closest('.mc-controles, .mc-atribucion')) return;
      const r = cont.getBoundingClientRect();
      this.acercar(1, ev.clientX - r.left, ev.clientY - r.top);
    });
    cont.addEventListener('keydown', (ev) => this.alTeclear(ev));

    this.observador = new ResizeObserver(() => this.medir());
    this.observador.observe(cont);
    this.medir();
  }

  nuevoFondo() {
    const d = document.createElement('div');
    d.className = 'mc-fondo';
    this.cont.insertBefore(d, this.cont.firstChild);
    return d;
  }

  // ---------------------------------------------------------------- gestos

  alBajar(ev) {
    // Un clic en cualquier parte del mapa, botones incluidos, dice «estoy
    // trabajando con el mapa»: desde ahí la rueda lo acerca (ver alRodar).
    if (ev.pointerType === 'mouse' && ev.button === 0 && !ev.target.closest('.mc-atribucion')) this.ruedaActiva = true;
    if (ev.target.closest('.mc-controles, .mc-atribucion')) return;
    if (ev.pointerType === 'mouse' && ev.button !== 0) return;
    this.cont.focus({ preventScroll: true });
    try { this.cont.setPointerCapture(ev.pointerId); } catch { /* el puntero ya se fue */ }
    this.punteros.set(ev.pointerId, { x: ev.clientX, y: ev.clientY });
    if (this.punteros.size === 1) {
      this.arrastre = { x: ev.clientX, y: ev.clientY, cx: this.cx, cy: this.cy, movido: false, objetivo: ev.target };
    } else if (this.punteros.size === 2) {
      this.arrastre = null;
      this.pellizco = { d: this.separacion() };
    }
  }

  alMover(ev) {
    if (!this.punteros.has(ev.pointerId)) return;
    this.punteros.set(ev.pointerId, { x: ev.clientX, y: ev.clientY });
    if (this.pellizco && this.punteros.size === 2) {
      // Sin zoom continuo: las teselas existen de a un nivel. Cuando los
      // dedos se abren o se cierran lo suficiente, se salta un nivel.
      const d = this.separacion();
      const razon = d / (this.pellizco.d || 1);
      if (razon > 1.6 || razon < 0.625) {
        const [a, b] = [...this.punteros.values()];
        const r = this.cont.getBoundingClientRect();
        this.acercar(razon > 1 ? 1 : -1, (a.x + b.x) / 2 - r.left, (a.y + b.y) / 2 - r.top);
        this.pellizco.d = d;
      }
      return;
    }
    const a = this.arrastre;
    if (!a) return;
    const dx = ev.clientX - a.x;
    const dy = ev.clientY - a.y;
    // Cuatro píxeles de tolerancia: un clic con la mano poco firme no es un arrastre.
    if (!a.movido && Math.abs(dx) + Math.abs(dy) < 4) return;
    a.movido = true;
    this.tocado = true;
    this.cx = a.cx - dx;
    this.cy = a.cy - dy;
    this.pintar();
  }

  alSoltar(ev) {
    if (!this.punteros.has(ev.pointerId)) return;
    this.punteros.delete(ev.pointerId);
    const a = this.arrastre;
    if (this.punteros.size < 2) this.pellizco = null;
    if (this.punteros.size === 0) this.arrastre = null;
    if (a && !a.movido && ev.type === 'pointerup') {
      const el = a.objetivo.closest?.('[data-mc]');
      if (el) this.op.alTocar?.(el.dataset.mc, el);
    }
  }

  separacion() {
    const [a, b] = [...this.punteros.values()];
    return Math.hypot(a.x - b.x, a.y - b.y);
  }

  alRodar(ev) {
    // La rueda es, antes que nada, de la página. El mapa ocupa más de media
    // pantalla: si se la quedara siempre, quien baja por la página quedaría
    // atrapado apenas el puntero le pasa por encima. Acerca el mapa en dos
    // casos, y en los demás no se toca el evento:
    //   · después de un clic en el mapa y mientras el puntero no salga de él
    //     (antes alcanzaba con que el mapa tuviera el foco, y el foco se
    //     queda: se volvía a pasar por arriba y la página ya no bajaba);
    //   · con Ctrl apretada, que no tiene otro uso sobre un mapa. Es también
    //     como llega el gesto de pellizcar de un panel táctil.
    // En el tope del zoom la rueda sola vuelve a ser de la página: una rueda
    // que no hace nada es peor que una que baja.
    if (!ev.deltaY || !(ev.ctrlKey || this.ruedaActiva)) return;
    const dz = ev.deltaY < 0 ? 1 : -1;
    const enTope = dz > 0 ? this.z >= this.zoomMax : this.z <= this.zoomMin;
    if (enTope && !ev.ctrlKey) { this.rueda = 0; return; }
    ev.preventDefault();          // con Ctrl, además, para que el navegador no agrande la página
    if (enTope) return;
    if (this.rueda && Math.sign(this.rueda) !== Math.sign(ev.deltaY)) this.rueda = 0;
    this.rueda += ev.deltaY;
    if (Math.abs(this.rueda) < 60) return;
    const r = this.cont.getBoundingClientRect();
    this.acercar(this.rueda < 0 ? 1 : -1, ev.clientX - r.left, ev.clientY - r.top);
    this.rueda = 0;
  }

  alTeclear(ev) {
    const el = ev.target.closest?.('[data-mc]');
    if (el && (ev.key === 'Enter' || ev.key === ' ')) {
      ev.preventDefault();
      this.op.alTocar?.(el.dataset.mc, el);
      return;
    }
    if (ev.target !== this.cont) return;
    const paso = 80;
    const mover = { ArrowLeft: [-paso, 0], ArrowRight: [paso, 0], ArrowUp: [0, -paso], ArrowDown: [0, paso] }[ev.key];
    if (mover) {
      ev.preventDefault();
      this.tocado = true;
      this.cx += mover[0];
      this.cy += mover[1];
      this.pintar();
    } else if (ev.key === '+' || ev.key === '=') { ev.preventDefault(); this.acercar(1); }
    else if (ev.key === '-') { ev.preventDefault(); this.acercar(-1); }
  }

  // ---------------------------------------------------------------- vista

  /** Un nivel más cerca o más lejos, dejando quieto el punto (px, py) de la pantalla. */
  acercar(dz, px = this.w / 2, py = this.h / 2) {
    const z = acotar(this.z + dz, this.zoomMin, this.zoomMax);
    if (z === this.z || !this.w) return;
    const f = 2 ** (z - this.z);
    this.cx = (this.cx - this.w / 2 + px) * f - px + this.w / 2;
    this.cy = (this.cy - this.h / 2 + py) * f - py + this.h / 2;
    this.z = z;
    this.tocado = true;

    // Las teselas del nivel anterior quedan debajo, estiradas, mientras
    // llegan las nuevas: sin esto cada cambio de zoom es un parpadeo a liso.
    this.cont.querySelector('.mc-fondo--viejo')?.remove();
    const viejo = this.fondo;
    viejo.classList.add('mc-fondo--viejo');
    viejo.style.transformOrigin = px + 'px ' + py + 'px';
    viejo.style.transform = 'scale(' + f + ')';
    this.fondo = document.createElement('div');
    this.fondo.className = 'mc-fondo';
    viejo.after(this.fondo);
    this.imgs = new Map();
    clearTimeout(this.retiro);
    this.retiro = setTimeout(() => viejo.remove(), 1200);
    this.pintar();
  }

  medir() {
    const w = this.cont.clientWidth;
    const h = this.cont.clientHeight;
    if (w === this.w && h === this.h) return;
    this.w = w;
    this.h = h;
    this.svg.setAttribute('width', w);
    this.svg.setAttribute('height', h);
    this.svg.setAttribute('viewBox', '0 0 ' + w + ' ' + h);
    // El encuadre que se pidió mientras el mapa estaba oculto (otra pestaña
    // del panel) se hace ahora que tiene tamaño.
    if (this.pendiente && w && h) {
      const [puntos, op] = this.pendiente;
      this.pendiente = null;
      this.encuadrar(puntos, op);
      return;
    }
    this.pintar();
  }

  /**
   * Que entren todos estos puntos, con el zoom más cercano que los deje ver.
   * @param {number[][]} puntos [[lat, lon], ...]
   */
  encuadrar(puntos, op = {}) {
    if (!puntos.length) return;
    if (!this.w || !this.h) { this.pendiente = [puntos, op]; return; }
    const ps = puntos.map(([la, lo]) => proyectar(la, lo));
    const minX = Math.min(...ps.map((p) => p.x)), maxX = Math.max(...ps.map((p) => p.x));
    const minY = Math.min(...ps.map((p) => p.y)), maxY = Math.max(...ps.map((p) => p.y));
    const margen = op.margen ?? 56;
    // Un tope de zoom: una sola unidad quieta no tiene por qué abrir el mapa
    // a nivel de vereda.
    let z = Math.min(op.zoomMax ?? 16, this.zoomMax);
    for (; z > this.zoomMin; z--) {
      const mundo = TAM * 2 ** z;
      if ((maxX - minX) * mundo <= this.w - 2 * margen && (maxY - minY) * mundo <= this.h - 2 * margen) break;
    }
    const mundo = TAM * 2 ** z;
    if (z !== this.z) this.vaciarFondo();
    this.z = z;
    this.cx = ((minX + maxX) / 2) * mundo;
    this.cy = ((minY + maxY) / 2) * mundo;
    this.pintar();
  }

  /** Lleva el centro a un punto, sin cambiar el zoom salvo que se pida. */
  centrar(lat, lon, z = this.z) {
    const zoom = acotar(z, this.zoomMin, this.zoomMax);
    if (zoom !== this.z) this.vaciarFondo();
    this.z = zoom;
    const p = proyectar(lat, lon);
    this.cx = p.x * TAM * 2 ** zoom;
    this.cy = p.y * TAM * 2 ** zoom;
    this.pintar();
  }

  vaciarFondo() {
    clearTimeout(this.retiro);
    this.cont.querySelector('.mc-fondo--viejo')?.remove();
    this.fondo.innerHTML = '';
    this.imgs = new Map();
  }

  /** Los datos de la capa cambiaron: se vuelve a dibujar sin mover la vista. */
  actualizar() {
    this.ref.z = -1;
    this.pintar();
  }

  /**
   * Dónde cae un punto en las coordenadas de la capa tal como está dibujada
   * ahora. Sirve para correr UNA marca sin rearmar la capa entera.
   */
  local(lat, lon) {
    const mundo = TAM * 2 ** Math.max(0, this.ref.z);
    const p = proyectar(lat, lon);
    return [p.x * mundo - this.ref.x, p.y * mundo - this.ref.y];
  }

  pintar() {
    if (!this.w || !this.h) return;
    const n = 2 ** this.z;
    const mundo = n * TAM;
    this.cx = acotar(this.cx, 0, mundo);
    this.cy = acotar(this.cy, 0, mundo);
    const ox = Math.round(this.cx - this.w / 2);
    const oy = Math.round(this.cy - this.h / 2);

    // La capa se rearma al cambiar de zoom o de datos. Al arrastrar sólo se
    // corre el grupo: rearmar un recorrido de tres mil puntos en cada
    // movimiento del mouse es lo que hace que un mapa se arrastre a tirones.
    if (this.ref.z !== this.z || Math.abs(this.ref.x - ox) > 200000 || Math.abs(this.ref.y - oy) > 200000) {
      this.ref = { x: ox, y: oy, z: this.z };
      const ctx = {
        zoom: this.z,
        xy: (lat, lon) => { const p = proyectar(lat, lon); return [p.x * mundo - ox, p.y * mundo - oy]; },
        px: (metros, lat) => (metros / (CIRCUNFERENCIA_M * Math.cos((lat * Math.PI) / 180))) * mundo,
      };
      this.g.innerHTML = this.op.capa ? this.op.capa(ctx) : '';
    }
    this.g.setAttribute('transform', 'translate(' + (this.ref.x - ox) + ' ' + (this.ref.y - oy) + ')');
    // El nivel de zoom, a la vista: lo leen las pruebas y sirve al depurar.
    this.cont.dataset.zoom = String(this.z);

    if (!this.op.teselas) return;
    const x0 = Math.max(0, Math.floor(ox / TAM)), x1 = Math.min(n - 1, Math.floor((ox + this.w - 1) / TAM));
    const y0 = Math.max(0, Math.floor(oy / TAM)), y1 = Math.min(n - 1, Math.floor((oy + this.h - 1) / TAM));
    const faltan = [];
    for (let ty = y0; ty <= y1; ty++) {
      for (let tx = x0; tx <= x1; tx++) {
        const clave = this.z + '/' + tx + '/' + ty;
        if (!this.imgs.has(clave)) faltan.push([tx, ty, clave]);
      }
    }
    // Del centro hacia afuera: se piden de a dos, y lo que se vino a mirar
    // suele estar en el medio. Así el mapa se arma primero donde importa.
    const mx = this.cx / TAM - 0.5;
    const my = this.cy / TAM - 0.5;
    faltan.sort((a, b) => Math.hypot(a[0] - mx, a[1] - my) - Math.hypot(b[0] - mx, b[1] - my));
    for (const [tx, ty, clave] of faltan) this.pedir(this.z, tx, ty, clave);
    // Las que ya están se quedan mientras sigan cerca del borde: al volver un
    // poco para atrás no hay que pedirlas ni volver a pintarlas.
    for (const [clave, img] of this.imgs) {
      const [, tx, ty] = clave.split('/').map(Number);
      if (tx < x0 - 1 || tx > x1 + 1 || ty < y0 - 1 || ty > y1 + 1) {
        img.remove();
        this.imgs.delete(clave);
      } else {
        img.style.transform = 'translate(' + (tx * TAM - ox) + 'px,' + (ty * TAM - oy) + 'px)';
      }
    }
  }

  pedir(z, x, y, clave) {
    const img = document.createElement('img');
    img.className = 'mc-tesela';
    img.alt = '';
    img.draggable = false;
    this.fondo.appendChild(img);
    this.imgs.set(clave, img);
    const haceFalta = () => this.imgs.get(clave) === img;
    this.op.teselas(z, x, y, haceFalta).then((url) => {
      if (!url || !haceFalta()) return;
      img.addEventListener('load', () => img.classList.add('mc-tesela--lista'), { once: true });
      img.src = url;
    }).catch(() => { /* ese cuadro queda sin fondo */ });
  }

  destruir() {
    this.observador.disconnect();
    clearTimeout(this.retiro);
  }
}

export default MapaCalles;
