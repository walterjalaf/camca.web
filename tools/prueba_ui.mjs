// Verificacion de la capa de presentacion contra un navegador de verdad.
//
// No mira maquetas: levanta dist/, siembra el estado local que tendria un
// telefono a media jornada y abre /app/campo/ SIN servidor de API, que es
// exactamente la situacion en la que la barra tiene que decir la verdad.

import http from 'node:http';
import fs from 'node:fs';
import path from 'node:path';
import { execSync } from 'node:child_process';

const RAIZ = path.resolve(process.cwd(), 'dist');
const SALIDA = process.env.SALIDA_UI ?? process.cwd();

if (!fs.existsSync(path.join(RAIZ, 'app', 'campo', 'index.html'))) {
  console.error('Falta dist/. Corré primero:  npm run build');
  process.exit(1);
}

// Playwright NO es dependencia del proyecto: el sitio compila sin él, y meterlo
// en package.json agregaria ~300 MB a un repo que se despliega por FTP. Se
// busca donde esté y, si no está, se dice cómo instalarlo en vez de morir con
// un error de resolución de módulos.
async function cargarChromium() {
  let gRoot = null;
  try { gRoot = execSync('npm root -g').toString().trim(); } catch { /* sin npm global */ }
  const bases = [process.cwd(), gRoot, gRoot && path.join(gRoot, '@playwright', 'mcp')].filter(Boolean);
  for (const nombre of ['playwright', 'playwright-core']) {
    for (const base of bases) {
      // `npm root -g` ya ES un node_modules: ahí el paquete está directo.
      const p = [path.join(base, 'node_modules', nombre, 'index.js'), path.join(base, nombre, 'index.js')].find((c) => fs.existsSync(c));
      if (!p) continue;
      const m = await import('file:///' + p.split(path.sep).join('/'));
      return (m.default ?? m).chromium;
    }
  }
  console.error('Falta Playwright. Instalalo con:  npm i -g playwright');
  process.exit(1);
}
const chromium = await cargarChromium();

const MIME = {
  '.html': 'text/html; charset=utf-8',
  '.js': 'text/javascript; charset=utf-8',
  '.css': 'text/css; charset=utf-8',
  '.json': 'application/json; charset=utf-8',
  '.webmanifest': 'application/manifest+json',
  '.svg': 'image/svg+xml',
  '.png': 'image/png',
  '.woff2': 'font/woff2',
  '.txt': 'text/plain; charset=utf-8',
};

const servidor = http.createServer((req, res) => {
  const u = decodeURIComponent(req.url.split('?')[0]);
  // El servidor de API no existe a proposito: se prueba el camino sin senial.
  if (u.startsWith('/api/')) { res.writeHead(503); res.end('sin servidor'); return; }
  let p = path.join(RAIZ, u);
  if (fs.existsSync(p) && fs.statSync(p).isDirectory()) p = path.join(p, 'index.html');
  if (!fs.existsSync(p)) { res.writeHead(404); res.end('no'); return; }
  res.writeHead(200, { 'Content-Type': MIME[path.extname(p)] ?? 'application/octet-stream' });
  fs.createReadStream(p).pipe(res);
});
await new Promise((r) => servidor.listen(0, '127.0.0.1', r));
const BASE = 'http://127.0.0.1:' + servidor.address().port;

// ---------------------------------------------------------------- utilidades
const lum = (rgb) => {
  const c = rgb.map((v) => v / 255).map((v) => (v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4)));
  return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2];
};
const ratio = (a, b) => {
  const x = lum(a), y = lum(b);
  return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05);
};
const parse = (s) => (s.match(/[\d.]+/g) ?? []).slice(0, 3).map(Number);

let fallas = 0;
const ok = (cond, texto, extra = '') => {
  console.log((cond ? '  ok   ' : '  FALLA') + '  ' + texto + (extra ? '   ' + extra : ''));
  if (!cond) fallas++;
};

// ---------------------------------------------------------------- escenarios
function jornada({ id, total, hechas, motivo, kmReal, kmFuente }) {
  const paradas = [];
  for (let i = 1; i <= total; i++) {
    const estado = i <= hechas ? 'ejecutada' : (i <= hechas + motivo ? 'no_ejecutada' : 'planificada');
    paradas.push({
      orden: i,
      sitio_id: 100 + i,
      nombre: 'Parada ' + i,
      direccion: 'Calle Centenario ' + (1000 + i) + ' Este',
      lat: -31.55 - i / 1000, lon: -68.53 - i / 1000,
      estado,
      cantidad_plan: 2,
      cantidad_real: estado === 'ejecutada' ? 2 : null,
      origen: estado === 'ejecutada' ? 'flota' : 'ninguno',
      fotos: estado === 'ejecutada' ? 1 : 0,
      firmada: false,
      ambiguo: i === 4,
      motivo: estado === 'no_ejecutada' ? 'Portón cerrado' : null,
      geo_calidad: i === 2 ? 'sospechosa' : 'buena',
      geo_nota: i === 2 ? 'Sólo 3 decimales de precisión.' : null,
      arribo_utc: null,
      responsable: null,
    });
  }
  return {
    id, fecha: '2026-09-21', ruta: 'Lunes · Chimbas', es_hoy: true,
    banios_plan: 26, km_estimado: 36.5, km_real: kmReal, km_fuente: kmFuente,
    clusters_ambiguos: [], paradas,
  };
}

const navegador = await chromium.launch();
const ctx = await navegador.newContext({ viewport: { width: 1280, height: 1000 } });
const page = await ctx.newPage();
page.on('pageerror', (e) => { console.log('  ERROR DE PAGINA: ' + e.message); fallas++; });
// Un alert()/confirm() nativo congela el hilo, no dice cual parada falta y no
// se puede leer con el dedo encima. Si aparece uno, es una falla.
let dialogos = 0;
page.on('dialog', async (d) => { dialogos++; console.log('  DIALOGO NATIVO: ' + d.message()); await d.dismiss(); });

async function sembrar(j, ordenesEnCola, pg = page) {
  await pg.goto(BASE + '/app/', { waitUntil: 'domcontentloaded' });
  await pg.evaluate(async ({ j, ordenesEnCola }) => {
    const db = await import('/app/js/db.js');
    const cola = await import('/app/js/cola.js');
    // Se borra lo anterior para que cada escenario arranque limpio.
    for (const a of ['cola', 'adjuntos']) {
      for (const r of await db.todos(a, 'estado', 'pendiente')) await db.borrar(a, r.uuid);
    }
    await db.guardar('meta', {
      secreto: 'abcdef0123456789abcdef0123456789',
      token: 'tok', csrf: 'csrf',
      usuario: { id: 7, nombre: 'Juan Pérez', rol: 'chofer' },
      establecida_ms: Date.now(), ultimo_online_ms: Date.now(),
    }, 'sesion');
    await db.guardar('jornada', {
      fecha: 'actual',
      datos: { hoy: j.fecha, base: { lat: -31.52, lon: -68.55 }, jornadas: [j] },
      guardado_ms: Date.now(),
    });
    for (const orden of ordenesEnCola) {
      await cola.encolar('parada_cerrada', { cantidad_real: 2 }, { jornada_id: j.id, parada_orden: orden });
    }
  }, { j, ordenesEnCola });

  await pg.goto(BASE + '/app/campo/', { waitUntil: 'load' });
  await pg.waitForSelector('#resumen:not([hidden])', { timeout: 8000 });
  await pg.waitForTimeout(400);
}

// ============================================================ ESCENARIO 1
// El caso que rompia: 5 hechas y 6 con motivo sobre 11. La barra vieja
// mostraba 100% verde. Dos de las hechas siguen adentro del telefono.
console.log('\n1. La jornada que la barra vieja daba por terminada (5 hechas + 6 con motivo de 11)');
await sembrar(jornada({ id: 1, total: 11, hechas: 5, motivo: 6, kmReal: null, kmFuente: null }), [2, 5]);

let m = await page.evaluate(() => ({
  conf: getComputedStyle(document.getElementById('barra-confirmada')).width,
  sin: getComputedStyle(document.getElementById('barra-sin-subir')).width,
  mot: getComputedStyle(document.getElementById('barra-motivo')).width,
  riel: getComputedStyle(document.getElementById('barra')).width,
  leyenda: document.getElementById('leyenda').textContent.trim().replace(/\s+/g, ' '),
  aria: document.getElementById('barra').getAttribute('aria-label'),
  banios: document.getElementById('resumen-banios').textContent,
  cierre: document.getElementById('cierre-detalle').textContent,
  cifra: document.getElementById('resumen-hechas').textContent + document.getElementById('resumen-total').textContent,
}));

const px = (s) => parseFloat(s);
const pct = (v) => (px(v) / px(m.riel)) * 100;
ok(Math.abs(pct(m.conf) - (3 / 11) * 100) < 0.6, 'verde macizo = 3 de 11 (confirmadas)', pct(m.conf).toFixed(1) + '%');
ok(Math.abs(pct(m.sin) - (2 / 11) * 100) < 0.6, 'verde rayado = 2 de 11 (hechas sin subir)', pct(m.sin).toFixed(1) + '%');
ok(Math.abs(pct(m.mot) - (6 / 11) * 100) < 0.6, 'rayado inverso = 6 de 11 (con motivo)', pct(m.mot).toFixed(1) + '%');
ok(pct(m.conf) + pct(m.sin) < 50, 'lo verde NO llega al 84,6% que pintaba antes', (pct(m.conf) + pct(m.sin)).toFixed(1) + '%');
ok(m.leyenda.includes('3 hechas y enviadas') && m.leyenda.includes('2 hechas sin subir') && m.leyenda.includes('6 con motivo'),
   'la leyenda dice los tres numeros', JSON.stringify(m.leyenda));
ok(/hechas y enviadas/.test(m.aria ?? ''), 'el lector de pantalla recibe lo mismo que el ojo', m.aria);
ok(m.cierre.includes('siguen guardadas solo en este teléfono') && m.cierre.includes('Podés cerrar igual'),
   'el cierre avisa lo que falta salir del telefono sin bloquear');
ok(m.banios.includes('36,5 km estimados'), 'los km sin odometro usan coma y se declaran estimados', m.banios);
ok(m.cifra === '5/11', 'la cifra grande sigue contando hechas sobre total', m.cifra);

// ============================================================ ESCENARIO 2
console.log('\n2. Jornada con odometro y paradas sin resolver (13 paradas)');
await sembrar(jornada({ id: 2, total: 13, hechas: 5, motivo: 6, kmReal: 41.25, kmFuente: 'odometro' }), [2, 5]);
m = await page.evaluate(() => ({
  banios: document.getElementById('resumen-banios').textContent,
  leyenda: document.getElementById('leyenda').textContent.trim().replace(/\s+/g, ' '),
  cierre: document.getElementById('cierre-detalle').textContent,
}));
ok(m.banios.includes('41,3 km (odómetro)'), 'con odometro se dice la procedencia, con coma', m.banios);
ok(!/\d\.\d\s*km/.test(m.banios), 'no queda ningun km con punto decimal', m.banios);
ok(m.leyenda.includes('2 sin hacer'), 'las paradas sin resolver aparecen en la leyenda', m.leyenda);
ok(m.cierre.startsWith('Quedan 2 paradas sin resolver.'), 'el cierre las nombra primero', m.cierre);

// ============================================================ 3. Contraste
console.log('\n3. Contraste de las etiquetas (minimo 4,5:1)');
const chips = await page.evaluate(() => {
  const salida = [];
  const cont = document.createElement('div');
  cont.style.cssText = 'position:fixed;top:0;left:0';
  cont.innerHTML = ['', 'etiqueta--fuerte', 'etiqueta--gris', 'etiqueta--aviso', 'etiqueta--mal', 'etiqueta--decision']
    .map((c) => '<span class="etiqueta ' + c + '">texto</span>').join('');
  document.body.appendChild(cont);
  for (const el of cont.children) {
    const s = getComputedStyle(el);
    salida.push({ clase: el.className, bg: s.backgroundColor, fg: s.color, borde: s.borderTopColor });
  }
  cont.remove();
  return salida;
});
for (const c of chips) {
  const r = ratio(parse(c.fg), parse(c.bg));
  ok(r >= 4.5, c.clase.padEnd(28) + 'texto ' + r.toFixed(2) + ':1');
}

// ============================================================ 4. Foco
console.log('\n4. Anillo de foco con teclado');
// El anillo es doble (blanco + verde bosque) por box-shadow: se ve sobre la
// tarjeta blanca Y sobre la barra oscura sin necesitar una excepcion por boton.
const foco = await page.evaluate(() => {
  const leer = (sel) => {
    const b = document.querySelector(sel);
    if (!b) return null;
    b.focus();
    const s = getComputedStyle(b);
    return { visible: b.matches(':focus-visible'), sombra: s.boxShadow };
  };
  return { boton: leer('.parada-acciones .app-btn'), dia: leer('.dia-tab') };
});
ok(foco.boton !== null, 'hay botones de parada para enfocar');
ok(foco.boton && /rgb/.test(foco.boton.sombra) && foco.boton.sombra !== 'none',
   'el boton enfocado tiene anillo', foco.boton ? foco.boton.sombra.slice(0, 60) : '');
ok(foco.boton && foco.boton.sombra.split('rgb').length - 1 >= 2,
   'el anillo es doble: se ve sobre fondo claro y sobre fondo oscuro');

console.log('\n4b. Contorno de los controles (WCAG 1.4.11: 3:1)');
const controles = await page.evaluate(() => {
  const d = document.createElement('div');
  d.className = 'app-tarjeta';
  d.innerHTML = '<div class="app-campo"><label for="x9">Cantidad</label>' +
    '<input id="x9" type="text" /></div>' +
    '<button type="button" class="motivo-chip">Portón cerrado</button>' +
    '<div class="app-check" data-estado="pendiente"><span class="app-check-icono">!</span>' +
    '<span class="app-check-texto"><b>Subiendo</b></span></div>';
  document.querySelector('.app-main').appendChild(d);
  const s = getComputedStyle(d.querySelector('input'));
  const chip = getComputedStyle(d.querySelector('.motivo-chip'));
  const icono = getComputedStyle(d.querySelector('.app-check-icono'));
  const tarjeta = getComputedStyle(d).backgroundColor;
  const r = {
    inputBorde: s.borderTopColor, chipBorde: chip.borderTopColor, tarjeta,
    iconoBg: icono.backgroundColor, iconoFg: icono.color, iconoTam: icono.fontSize,
  };
  d.remove();
  return r;
});
const rInput = ratio(parse(controles.inputBorde), parse(controles.tarjeta));
const rChip = ratio(parse(controles.chipBorde), parse(controles.tarjeta));
ok(rInput >= 3, 'el contorno del campo se distingue de la tarjeta', rInput.toFixed(2) + ':1');
ok(rChip >= 3, 'el contorno del chip de motivo tambien', rChip.toFixed(2) + ':1');
const rIcono = ratio(parse(controles.iconoFg), parse(controles.iconoBg));
ok(rIcono >= 4.5, 'el icono del checklist en curso es legible', rIcono.toFixed(2) + ':1 a ' + controles.iconoTam);

console.log('\n4c. Iconografia, permanencia y cierre');

const emojis = await page.evaluate(() => {
  const t = document.getElementById('paradas').textContent;
  const m = t.match(/[\u{1F300}-\u{1FAFF}\u{2600}-\u{27BF}\u{2190}-\u{21FF}\u{2B00}-\u{2BFF}\uFE0F]/gu);
  return { sobrantes: m ? [...new Set(m)] : [], svg: document.querySelectorAll('#paradas svg.ico').length };
});
ok(emojis.sobrantes.length === 0, 'no quedan emojis haciendo de iconografia', emojis.sobrantes.join(' '));
ok(emojis.svg > 0, 'los iconos son SVG propios', emojis.svg + ' en pantalla');

// El contador de permanencia no puede mover los botones: aparecia arriba de
// ellos y los empujaba justo cuando el chofer iba a apretarlos.
const salto = await page.evaluate(() => {
  const slot = document.querySelector('.dwell');
  if (!slot) return null;
  const btn = slot.closest('.parada').querySelector('[data-accion]');
  const antes = btn.getBoundingClientRect().top;
  slot.dataset.activo = '1';
  slot.querySelector('.dwell-fill').style.transform = 'scaleX(0.6)';
  slot.querySelector('.dwell-seg').textContent = 'faltan 42 s acá';
  const despues = btn.getBoundingClientRect().top;
  slot.dataset.activo = '0';
  return { antes, despues };
});
ok(salto !== null, 'las paradas sin resolver tienen ranura de permanencia');
ok(salto && Math.abs(salto.despues - salto.antes) < 0.5,
   'al arrancar el contador los botones NO se mueven',
   salto ? (salto.despues - salto.antes).toFixed(1) + ' px' : '');

// Cerrar con paradas sin resolver: aviso en pantalla, no dialogo nativo.
const cierre = await page.evaluate(async () => {
  document.getElementById('btn-cerrar').click();
  await new Promise((r) => setTimeout(r, 250));
  const e = document.getElementById('cierre-error');
  return { visible: !e.hidden, texto: e.textContent.replace(/\s+/g, ' ').trim(),
           rol: e.getAttribute('role') };
});
ok(dialogos === 0, 'no aparece ningun dialogo nativo que congele la app', dialogos + ' dialogos');
ok(cierre.visible, 'el impedimento se explica en la pantalla');
ok(cierre.rol === 'alert', 'y se anuncia al lector de pantalla sin robar el foco');
ok(/Marcá cada una como hecha o poné el motivo/.test(cierre.texto),
   'el aviso dice como destrabarlo, no solo que fallo', cierre.texto.slice(0, 80));
ok(!/(d+)s+/.test(cierre.texto), 'y no repite el numero', cierre.texto.slice(0, 90));

// ============================================================ 5. Barra centrada
console.log('\n5. Barra superior en escritorio');
const barra = await page.evaluate(() => {
  const inner = document.querySelector('.app-barra-inner');
  const main = document.querySelector('.app-main');
  if (!inner) return null;
  return { ancho: inner.getBoundingClientRect().width, main: main.getBoundingClientRect().width,
           izq: inner.getBoundingClientRect().left, izqMain: main.getBoundingClientRect().left };
});
ok(barra !== null, 'el envoltorio .app-barra-inner existe en el HTML');
ok(barra && Math.abs(barra.izq - barra.izqMain) < 1,
   'el titulo arranca donde arranca el contenido', barra ? barra.izq + ' vs ' + barra.izqMain : '');

// ============================================================ 6. Tabla y scroll
console.log('\n6. Tabla del panel en pantalla de telefono (390 px)');
await page.setViewportSize({ width: 390, height: 780 });
await page.waitForTimeout(250);
const tabla = await page.evaluate(() => {
  const d = document.createElement('div');
  d.className = 'app-tarjeta';
  d.innerHTML = '<div class="tabla-envoltorio"><table class="tabla"><thead><tr>' +
    ['Unidad', 'Patente', 'Última posición', 'Antigüedad', 'Velocidad', 'Odómetro']
      .map((h) => '<th>' + h + '</th>').join('') +
    '</tr></thead><tbody><tr>' +
    ['AH102HY FRAM', 'AH102HY', '-31.55133, -68.51102', '4 min', '38 km/h', 'sí']
      .map((c) => '<td>' + c + '</td>').join('') + '</tr></tbody></table></div>';
  document.querySelector('.app-main').appendChild(d);
  const env = d.querySelector('.tabla-envoltorio');
  const r = {
    overflow: getComputedStyle(env).overflowX,
    scrollea: env.scrollWidth > env.clientWidth,
    anchoDoc: document.documentElement.scrollWidth,
    anchoTarjeta: d.getBoundingClientRect().width,
    anchoMain: document.querySelector('.app-main').getBoundingClientRect().width,
    ventana: window.innerWidth,
  };
  d.remove();
  return r;
});
ok(tabla.overflow === 'auto', 'el envoltorio tiene scroll propio tambien en el telefono', tabla.overflow);
ok(tabla.scrollea, 'la tabla efectivamente se desplaza adentro suyo en vez de comprimirse');
ok(tabla.anchoDoc <= tabla.ventana + 1, 'la pagina NO hace scroll horizontal', tabla.anchoDoc + ' / ' + tabla.ventana);
ok(tabla.anchoTarjeta <= tabla.anchoMain + 1, 'la tarjeta no se ensancha por la tabla (no queda recortada)', tabla.anchoTarjeta + ' / ' + tabla.anchoMain);

// ============================================================ 8. El mapa de la jornada
// Se dibuja con los datos que ya tenemos, sin teselas: el corredor real de las
// seis rutas mide 1.815 teselas y ~25 MB (tools/corredor_teselas.mjs), que no
// se precargan en el teléfono de un chofer, y de dónde salen esas imágenes
// sigue sin decidirse (S7).
console.log('\n8. El mapa de la jornada (sin teselas, con los datos propios)');
await page.goto(BASE + '/app/campo/', { waitUntil: 'load' });
await page.waitForSelector('#resumen:not([hidden])', { timeout: 8000 });
await page.waitForTimeout(300);

const modoIni = await page.evaluate(() => ({
  mapaOculto: document.getElementById('mapa').hidden,
  listaVisible: !document.getElementById('paradas').hidden,
  listaMarcada: document.getElementById('modo-lista').getAttribute('aria-pressed'),
}));
ok(modoIni.mapaOculto && modoIni.listaVisible && modoIni.listaMarcada === 'true',
   'el modo por defecto es LISTA, no mapa (R8)');

const mp = await page.evaluate(async () => {
  document.getElementById('modo-mapa').click();
  await new Promise((r) => setTimeout(r, 300));
  const svg = document.querySelector('.mapa-svg');
  const paradas = [...document.querySelectorAll('.mapa-parada')];
  const caja = svg ? svg.getBoundingClientRect() : null;
  return {
    hay: !!svg,
    oculta: document.getElementById('paradas').hidden,
    paradas: paradas.length,
    ruta: !!document.querySelector('.mapa-ruta'),
    base: !!document.querySelector('.mapa-base'),
    aria: svg ? svg.getAttribute('aria-label') : '',
    glifos: paradas.map((g) => g.querySelector('text')?.textContent ?? '').join(''),
    estados: [...new Set(paradas.map((g) => g.dataset.estado))].sort().join(','),
    accesibles: paradas.filter((g) => g.getAttribute('role') === 'button' && g.getAttribute('aria-label')).length,
    ancho: caja ? Math.round(caja.width) : 0,
    alto: caja ? Math.round(caja.height) : 0,
    pedidosExternos: 0,
  };
});

ok(mp.hay, 'el mapa se dibuja');
ok(mp.oculta, 'y la lista se esconde mientras tanto');
ok(mp.paradas === 13, 'con una marca por parada', mp.paradas + ' marcas');
ok(mp.ruta && mp.base, 'más el recorrido planificado y la base');
ok(/13 paradas/.test(mp.aria), 'con nombre accesible', mp.aria);
ok(mp.accesibles === mp.paradas, 'cada parada es un botón con su etiqueta', mp.accesibles + '/' + mp.paradas);
ok(mp.estados.split(',').length >= 2, 'y se distinguen los estados', mp.estados);
// El estado se lee por FORMA además de por color: con el sol de frente el
// color solo no alcanza.
ok(mp.glifos.includes('✓') && mp.glifos.includes('✕'),
   'el estado se lee por el glifo, no sólo por el color', mp.glifos);
ok(Math.abs(mp.ancho - mp.alto) <= 2,
   'el lienzo es cuadrado: la proyección iguala los ejes y las distancias son reales',
   mp.ancho + '×' + mp.alto);

// Tocar una parada del mapa lleva a su tarjeta, que es donde se trabaja.
const saltoMapa = await page.evaluate(async () => {
  const g = document.querySelector('.mapa-parada[data-estado="planificada"]') ?? document.querySelector('.mapa-parada');
  const orden = g.dataset.orden;
  g.dispatchEvent(new MouseEvent('click', { bubbles: true }));
  await new Promise((r) => setTimeout(r, 300));
  return {
    orden,
    volvioALista: !document.getElementById('paradas').hidden && document.getElementById('mapa').hidden,
    foco: document.activeElement?.closest('.parada')?.dataset.orden ?? null,
  };
});
ok(saltoMapa.volvioALista, 'tocar una parada vuelve a la lista');
ok(saltoMapa.foco === saltoMapa.orden, 'y deja el foco en esa parada', saltoMapa.foco + ' vs ' + saltoMapa.orden);

// El mapa NO puede pedir nada a la red: es lo que lo hace servible sin señal.
const pedidosExt = [];
page.on('request', (r) => { if (!r.url().startsWith(BASE)) pedidosExt.push(r.url()); });
await page.evaluate(async () => {
  document.getElementById('modo-mapa').click();
  await new Promise((r) => setTimeout(r, 400));
});
ok(pedidosExt.length === 0, 'el mapa no pide una sola tesela ni nada externo',
   pedidosExt.slice(0, 2).join(' '));

// Dos paradas en la misma coordenada tienen que quedar las DOS tocables. El
// dataset real tiene tres pares asi; dibujadas una encima de la otra, la de
// abajo es invisible e intocable.
const gemelas = await page.evaluate(async () => {
  document.getElementById('modo-mapa').click();
  await new Promise((r) => setTimeout(r, 300));
  const marcas = [...document.querySelectorAll('.mapa-parada')];
  const centros = marcas.map((g) => {
    const c = g.querySelector('circle');
    return Math.round(Number(c.getAttribute('cx'))) + ':' + Math.round(Number(c.getAttribute('cy')));
  });
  return {
    total: marcas.length,
    distintos: new Set(centros).size,
    guias: document.querySelectorAll('.mapa-guia').length,
  };
});
ok(gemelas.distintos === gemelas.total,
   'ninguna marca queda tapada por otra', gemelas.distintos + '/' + gemelas.total);
ok(gemelas.guias > 0,
   'y las que se abrieron en abanico llevan su guia al punto real', gemelas.guias + ' guias');

// ============================================================ 7. Pantalla de entrada
// El boton "Usar otro codigo" borra las credenciales del telefono. La
// confirmacion NO puede ser un confirm() nativo: el miedo real del chofer ahi
// es perder el dia de trabajo, y el dialogo del sistema no tiene lugar para
// decirle que la cola no se toca.
console.log('\n7. Confirmacion de "usar otro codigo" (pantalla de entrada)');
await page.goto(BASE + '/app/', { waitUntil: 'load' });
await page.waitForSelector('#pantalla-pin:not([hidden])', { timeout: 8000 });
await page.waitForTimeout(300);

const entrada = await page.evaluate(async () => {
  const pend = document.getElementById('aviso-pendientes');
  document.getElementById('btn-otro-telefono').click();
  await new Promise((r) => setTimeout(r, 200));
  const caja = document.getElementById('confirmar-otro');
  const foco = document.activeElement?.id;
  return {
    pendVisible: !pend.hidden,
    pendTexto: pend.textContent.replace(/\s+/g, ' ').trim(),
    pendIcono: !!pend.querySelector('svg.ico'),
    visible: !caja.hidden,
    rol: caja.getAttribute('role'),
    texto: caja.textContent.replace(/\s+/g, ' ').trim(),
    foco,
  };
});
ok(entrada.pendVisible, 'la pantalla de entrada avisa que hay trabajo sin enviar');
ok(entrada.pendIcono, 'y lo hace con icono propio, no con un emoji');
ok(/Faltan enviar/.test(entrada.pendTexto), 'con la misma gramatica que la hoja de ruta', entrada.pendTexto.slice(0, 70));
ok(entrada.visible, 'la confirmacion aparece en la pantalla');
ok(entrada.rol === 'alertdialog', 'anunciada como dialogo de alerta', entrada.rol);
ok(/No se borran/.test(entrada.texto),
   'y dice lo unico que importa: que la cola NO se borra', entrada.texto.slice(0, 90));
ok(entrada.foco === 'btn-otro-si', 'el foco entra en la confirmacion', entrada.foco);

const cancelado = await page.evaluate(async () => {
  document.getElementById('btn-otro-no').click();
  await new Promise((r) => setTimeout(r, 150));
  return { oculta: document.getElementById('confirmar-otro').hidden, foco: document.activeElement?.id };
});
ok(cancelado.oculta, 'cancelar la cierra');
ok(cancelado.foco === 'btn-otro-telefono', 'y devuelve el foco al boton que la abrio', cancelado.foco);
ok(dialogos === 0, 'sin un solo dialogo nativo en toda la corrida', dialogos + ' dialogos');

// ============================================================ 8. Conformidad
// F2.2: lo que el cliente dice en el sitio, SIN SENIAL. No hay servidor en
// esta prueba: lo que se mira es que el dialogo pida lo que tiene que pedir y
// que lo que queda en la cola del telefono sea exactamente lo que despues
// va a llegar al remito.
console.log('\n8. Conformidad del cliente, sin senial');
await page.setViewportSize({ width: 390, height: 844 });
await sembrar(jornada({ id: 8, total: 6, hechas: 0, motivo: 0, kmReal: null, kmFuente: null }), []);

const abrirCierre = async (orden) => {
  await page.click(`.parada[data-orden="${orden}"] [data-accion="hecha"]`);
  await page.waitForSelector('#dialogo:not([hidden])', { timeout: 4000 });
};
const firmar = async () => {
  // Con 844 px de alto el lienzo puede quedar debajo del pliegue del dialogo,
  // y un evento de mouse fuera del viewport no le llega a nadie.
  await page.locator('#dlg-firma').scrollIntoViewIfNeeded();
  const caja = await page.locator('#dlg-firma').boundingBox();
  await page.mouse.move(caja.x + 30, caja.y + caja.height * 0.7);
  await page.mouse.down();
  for (let i = 1; i <= 12; i++) {
    await page.mouse.move(caja.x + 30 + i * 18, caja.y + caja.height * (0.7 - Math.sin(i / 2) * 0.3), { steps: 2 });
  }
  await page.mouse.up();
};
const errorDlg = () => page.textContent('#dlg-error');
const cerrado = () => page.waitForSelector('#dialogo', { state: 'hidden', timeout: 4000 }).then(() => true, () => false);

await abrirCierre(1);
let conf = await page.evaluate(() => ({
  pulsado: document.querySelector('[data-conf][aria-pressed="true"]')?.dataset.conf,
  datosOcultos: document.getElementById('dlg-conf-datos').hidden,
}));
ok(conf.pulsado === 'nadie' && conf.datosOcultos,
   'por defecto «no habia quien firme», sin campos a la vista: sin receptor siguen siendo dos toques');

await page.click('[data-conf="conforme"]');
ok(!(await page.isHidden('#dlg-conf-datos')), 'al elegir «Conforme» aparecen aclaracion, documento y firma');
const lienzo = await page.locator('#dlg-firma').boundingBox();
ok(lienzo && lienzo.width > 200 && lienzo.height > 80,
   'y el lienzo de la firma tiene tamano de verdad (un canvas armado oculto mide 0)',
   lienzo ? Math.round(lienzo.width) + '×' + Math.round(lienzo.height) : 'sin caja');

await page.click('#dlg-confirmar');
ok(/aclaraci/i.test(await errorDlg()), '«Conforme» sin nombre no se acepta', await errorDlg());
await page.fill('#dlg-firmante', 'María Gómez');
await page.click('#dlg-confirmar');
ok(/firma/i.test(await errorDlg()), 'ni sin firma', await errorDlg());
await firmar();
await page.fill('#dlg-receptor-doc', 'DNI 30.123.456');
await page.fill('#dlg-observaciones', 'Todo limpio');
await page.locator('#dialogo .dialogo-caja').screenshot({ path: path.join(SALIDA, 'campo-conformidad-390.png') });
await page.click('#dlg-confirmar');
ok(await cerrado(), 'con nombre y firma, se confirma');

await abrirCierre(2);
await page.click('[data-conf="rechazado"]');
ok(!(await page.isHidden('#dlg-conf-motivo')), '«No conforme» pide el motivo');
await page.click('#dlg-confirmar');
ok(/por qu/i.test(await errorDlg()), 'y sin motivo no se acepta', await errorDlg());
await page.fill('#dlg-firmante', 'Capataz');
await page.fill('#dlg-motivo-rechazo', 'Faltó reponer papel');
await page.click('#dlg-confirmar');
ok(await cerrado(), 'con motivo, se confirma (sin firma: el que rechaza puede no querer firmar)');

await abrirCierre(3);
await page.click('[data-conf="conforme"]');
await firmar();
await page.click('[data-conf="nadie"]');
await page.click('#dlg-confirmar');
ok(/firma cargada/i.test(await errorDlg()), 'una firma con «no habia quien firme» es una contradiccion, y se dice', await errorDlg());
await page.click('#dlg-cancelar');

// Reabrir la 1 y volver a cerrarla sin receptor.
await page.click('.parada[data-orden="1"] [data-accion="reabrir"]');
await page.waitForTimeout(250);
await abrirCierre(1);
await page.click('#dlg-confirmar');
ok(await cerrado(), 'reabierta y vuelta a cerrar sin receptor: dos toques');

const cola8 = await page.evaluate(async () => {
  const cola = await import('/app/js/cola.js');
  const db = await import('/app/js/db.js');
  const ev = (await cola.pendientes()).filter((r) => r.jornada_id === 8);
  const adj = await db.todos('adjuntos', 'estado', 'pendiente');
  return {
    eventos: ev.map((r) => ({ tipo: r.tipo, orden: r.parada_orden, ronda: r.ronda, conf: r.datos?.conformidad ?? null })),
    firmas: adj.filter((a) => a.tipo === 'firma').map((a) => a.uuid),
    tarjeta2: document.querySelector('.parada[data-orden="2"]')?.innerText ?? '',
  };
});
const cierres = cola8.eventos.filter((e) => e.tipo === 'parada_cerrada');
const c1 = cierres.find((e) => e.orden === 1 && e.ronda === 0);
const c2 = cierres.find((e) => e.orden === 2);
const c1b = cierres.find((e) => e.orden === 1 && e.ronda === 1);
const reab = cola8.eventos.find((e) => e.tipo === 'parada_reabierta' && e.orden === 1);
ok(c1?.conf?.resultado === 'conforme' && c1.conf.receptor_nombre === 'María Gómez' &&
   c1.conf.receptor_documento === 'DNI 30.123.456' && c1.conf.observaciones === 'Todo limpio',
   'en la cola: el cierre de la 1 con la conformidad completa', JSON.stringify(c1?.conf ?? null).slice(0, 90));
ok(c1?.conf?.firma_uuid && cola8.firmas.includes(c1.conf.firma_uuid),
   'y su firma_uuid apunta a la firma que espera en la cola de adjuntos');
ok(c2?.conf?.resultado === 'rechazado' && c2.conf.motivo_rechazo === 'Faltó reponer papel' && c2.conf.firma_uuid === null,
   'el rechazo de la 2, con su motivo y sin firma', JSON.stringify(c2?.conf ?? null).slice(0, 90));
ok(/no conforme/i.test(cola8.tarjeta2), 'la tarjeta de la 2 muestra «no conforme» sin abrir nada');
ok(reab?.ronda === 0 && c1b?.conf === null,
   'la reapertura viaja en la ronda 0 y el segundo cierre en la 1, sin conformidad',
   'reabierta ' + reab?.ronda + ' · segundo cierre ' + c1b?.ronda);
ok(dialogos === 0, 'sin dialogos nativos en la conformidad', dialogos + ' dialogos');
await page.setViewportSize({ width: 1280, height: 1000 });

// ============================================================ 9. La página se desplaza
// Con la rueda, con el teclado y con el dedo DE VERDAD. Las demás pruebas
// mueven la página por código (scrollIntoView, capturas de página entera), y
// por código siempre anduvo: lo que se rompió fue lo que hace una persona.
// html y body tenían los dos overflow-x:hidden y overscroll-behavior:contain;
// eso convierte a body en un contenedor de desplazamiento que no le pasa el
// gesto a la página, y ninguna pantalla de /app/ se movía (ver app.css).
console.log('\n9. La hoja de ruta se desplaza con la rueda, el teclado y el dedo');
const jLarga = jornada({ id: 96, total: 14, hechas: 3, motivo: 1, kmReal: null, kmFuente: null });
await page.setViewportSize({ width: 1280, height: 620 });
await sembrar(jLarga, []);
const sobra = await page.evaluate(() => document.documentElement.scrollHeight - window.innerHeight);
const alTope = (pg) => pg.evaluate(() => { document.activeElement?.blur?.(); window.scrollTo(0, 0); });
const bajado = (pg) => pg.evaluate(() => Math.round(window.scrollY));
await alTope(page);
await page.mouse.move(640, 320);
await page.mouse.wheel(0, 300);
await page.waitForTimeout(500);
const conRueda = await bajado(page);
ok(sobra > 300 && conRueda >= 250, 'la rueda del mouse baja la hoja de ruta', conRueda + ' px de ' + sobra + ' que sobran');
// Con el foco en un botón de adentro, que es como queda después de tocar algo:
// sin foco el teclado mueve la página directo y el defecto no se veía.
await alTope(page);
await page.evaluate(() => document.querySelector('.app-main button')?.focus({ preventScroll: true }));
await page.keyboard.press('PageDown');
await page.waitForTimeout(500);
const conTecla = await bajado(page);
ok(conTecla >= 250, 'la tecla AvPág también', conTecla + ' px');
await alTope(page);
await page.keyboard.press('End');
await page.waitForTimeout(500);
ok(await bajado(page) >= sobra - 2, 'y Fin lleva hasta la última parada', await bajado(page) + ' de ' + sobra + ' px');

// El dedo, en un teléfono: toque por toque, como llega de una pantalla táctil.
const tactil = await navegador.newContext({ viewport: { width: 390, height: 700 }, hasTouch: true, isMobile: true, deviceScaleFactor: 2 });
const telefono = await tactil.newPage();
telefono.on('pageerror', (e) => { console.log('  ERROR DE PAGINA: ' + e.message); fallas++; });
await sembrar(jLarga, [], telefono);
const dedo = await tactil.newCDPSession(telefono);
const deslizar = async (x0, y0, x1, y1) => {
  await dedo.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x: x0, y: y0 }] });
  for (let i = 1; i <= 14; i++) {
    await dedo.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: x0 + (x1 - x0) * i / 14, y: y0 + (y1 - y0) * i / 14 }] });
    await telefono.waitForTimeout(16);
  }
  await dedo.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
  await telefono.waitForTimeout(700);
};
await alTope(telefono);
await deslizar(195, 560, 195, 220);
const conDedo = await bajado(telefono);
ok(conDedo >= 200, 'en el teléfono, el dedo baja la hoja de ruta', conDedo + ' px');
await deslizar(330, 400, 60, 400);
const deLado = await telefono.evaluate(() => Math.round(window.scrollX));
ok(deLado === 0 && await telefono.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1),
   'y de costado la página no se mueve: sigue sin scroll horizontal', 'scrollX ' + deLado);
const reglas = await telefono.evaluate(() => {
  const h = getComputedStyle(document.documentElement), b = getComputedStyle(document.body);
  return { html: h.overflowX + ' · ' + h.overscrollBehaviorY, body: b.overflowX + ' · ' + b.overscrollBehaviorY + ' · ' + b.overflowY };
});
ok(reglas.html === 'hidden · contain' && reglas.body === 'clip · auto · visible',
   'la página la desplaza html; body recorta a lo ancho sin ser un contenedor de desplazamiento', 'html ' + reglas.html + ' | body ' + reglas.body);
await tactil.close();
await page.setViewportSize({ width: 1280, height: 1000 });

// ---------------------------------------------------------------- capturas
// El bloque 7 dejo el navegador en la pantalla de entrada: se vuelve a la
// hoja de ruta antes de capturar.
await page.goto(BASE + '/app/campo/', { waitUntil: 'load' });
await page.waitForSelector('#resumen:not([hidden])', { timeout: 8000 });
await page.waitForTimeout(300);

// El mapa tambien queda capturado: es una pantalla que se mira, no que se lee.
await page.evaluate(() => document.getElementById('modo-mapa').click());
await page.waitForTimeout(300);
await page.locator('#mapa').screenshot({ path: path.join(SALIDA, 'campo-mapa-390.png') });
await page.evaluate(() => document.getElementById('modo-lista').click());
await page.waitForTimeout(200);
await page.screenshot({ path: path.join(SALIDA, 'campo-390.png'), fullPage: true });
await page.setViewportSize({ width: 1280, height: 1000 });
await page.waitForTimeout(250);
await page.screenshot({ path: path.join(SALIDA, 'campo-1280.png'), fullPage: true });

await navegador.close();
servidor.close();

console.log('\n' + (fallas === 0 ? 'TODO VERDE' : fallas + ' FALLAS'));
process.exit(fallas === 0 ? 0 : 1);
