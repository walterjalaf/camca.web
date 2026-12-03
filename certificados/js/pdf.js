// =====================================================================
// Definición del PDF (pdfmake). Recibe datos ya calculados e imágenes
// ya descargadas como data URL; no hace llamadas de red.
// Estructura:
//   Encabezado con logos · Datos del certificado
//   1. Alquiler de sanitarios portátiles
//   2. Desagote de cámaras
//   3. Respaldo documental: tabla de remitos + enlace a la carpeta de Drive
//      del mes (escaneos ordenados por servicio y por día). Cada N° de remito
//      y de OSSE enlaza a su escaneo cuando ya está en Drive.
//   4. Control financiero del contrato
//   5. Resumen de certificación (subtotal, IVA, total)
//   Firmas
// =====================================================================
import { MESES, rangos } from './calculos.js';
import { CONFIG } from './config.js';

const MONEDA = CONFIG.MONEDA || 'USD';

// Paleta CAMCA (guía de identidad: verde bosque domina, terracota escasa)
const C = {
  tinta: '#1A1A1A',      // texto largo
  azul: '#0B3B24',       // verde bosque: títulos, encabezados de tabla, filetes
  marca: '#2E7D53',      // verde marca: barra de consumo
  azulClaro: '#EDEAE2',  // piedra clara: subtotales y paneles
  tenue: '#5E5A52',      // texto secundario cálido (6,9:1 sobre blanco)
  fondo: '#EDEAE2',      // fondo de la barra de consumo
  linea: '#D9D3C7',      // líneas finas de tabla
  terracota: '#A85C2E',  // terracota fuerte: único filete bajo el encabezado
  alerta: '#A32D2D',     // error (nunca terracota)
};

// Familias: si las fuentes de marca no cargaron, se usa Roboto (la de pdfmake)
let F = { texto: 'Roboto', semi: 'Roboto', titulo: 'Roboto', codigo: 'Roboto' };
const tituloMay = (t) => String(t).toUpperCase();
const codigo = (text, extra = {}) => ({ text, font: F.codigo, fontSize: 7.8, noWrap: true, ...extra });
const ANCHO = 515; // A4 (595 pt) menos márgenes de 40 pt

const fmt$ = (n) =>
  new Intl.NumberFormat('es-AR', { style: 'currency', currency: MONEDA, minimumFractionDigits: 2 }).format(Number(n) || 0);
const fmtPct = (n) =>
  `${new Intl.NumberFormat('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(n)} %`;
const fmtF = (iso) => (iso ? iso.slice(0, 10).split('-').reverse().join('/') : '—');
const periodoTexto = (anio, mes) => `${MESES[mes - 1]} ${anio}`;

// ---------- Piezas reutilizables ----------
const tablaLayout = {
  hLineWidth: (i, node) => (i <= 1 ? 0 : i === node.table.body.length ? 0.9 : 0.4),
  vLineWidth: () => 0,
  hLineColor: (i, node) => (i === node.table.body.length ? C.azul : C.linea),
  fillColor: (fila) => (fila === 0 ? C.azul : null),
  paddingTop: () => 4,
  paddingBottom: () => 4,
  paddingLeft: () => 5,
  paddingRight: () => 5,
};

const th = (text, alignment = 'left') => ({ text, style: 'th', alignment, font: F.semi });
const num = (text, extra = {}) => ({ text, alignment: 'right', noWrap: true, ...extra });
const titulo = (text) => ({ text: tituloMay(text), style: 'h2', font: F.titulo });
const nota = (text) => ({ text, style: 'nota' });

const filaVacia = (cols, mensaje) => [
  { text: mensaje, colSpan: cols, style: 'nota', alignment: 'center', margin: [0, 4, 0, 4] },
  ...Array(cols - 1).fill({}),
];

const filaSubtotal = (cols, etiqueta, monto) => [
  { text: etiqueta, colSpan: cols - 1, bold: true, color: C.azul, alignment: 'right', fillColor: C.azulClaro },
  ...Array(cols - 2).fill({}),
  { text: fmt$(monto), bold: true, color: C.azul, alignment: 'right', noWrap: true, fillColor: C.azulClaro },
];

// Caja de cada logo en el encabezado: ambos a la misma altura visual
const LOGO_ANCHO = 150;
const LOGO_ALTO = 44;

function logo(clave, etiqueta, imagenes, alineacion, aspecto) {
  if (imagenes[clave]) {
    // Alto fijo; si el logo es muy ancho, se limita por ancho y se centra verticalmente
    const alto = Math.min(LOGO_ALTO, LOGO_ANCHO / (aspecto || 3));
    const ancho = alto * (aspecto || 3);
    return {
      width: LOGO_ANCHO,
      stack: [{ image: clave, width: ancho, height: alto, alignment: alineacion }],
      margin: [0, (LOGO_ALTO - alto) / 2, 0, 0],
    };
  }
  return {
    width: LOGO_ANCHO,
    table: {
      widths: [LOGO_ANCHO - 10],
      body: [[{ text: etiqueta, fontSize: 7, color: C.tenue, alignment: 'center', margin: [0, 13, 0, 13] }]],
    },
    layout: {
      hLineColor: () => C.linea, vLineColor: () => C.linea,
      hLineWidth: () => 0.6, vLineWidth: () => 0.6,
    },
  };
}

// ---------- Secciones ----------
function bloqueDatos({ cliente, contrato, cierre, numero, emisor, fechaEmision }) {
  const par = (k, v) => [{ text: k, color: C.tenue }, { text: v, bold: true }];
  return {
    margin: [0, 2, 0, 6],
    table: {
      widths: [92, '*', 92, '*'],
      body: [
        [...par('Cliente', cliente.razon_social), { text: 'Certificado N°', color: C.tenue }, codigo(String(numero).padStart(3, '0'), { bold: true, fontSize: 8.5 })],
        [...par('Proyecto', cliente.proyecto || '—'), ...par('Período', periodoTexto(cierre.anio, cierre.mes))],
        [{ text: 'Contrato', color: C.tenue }, codigo(contrato.numero, { fontSize: 8.2 }), ...par('Desde / hasta', `${fmtF(cierre.inicio)} al ${fmtF(cierre.fin)}`)],
        [...par('Prestador', `${emisor.razonSocial}, CUIT ${emisor.cuit}`), ...par('Fecha de emisión', fmtF(fechaEmision))],
      ],
    },
    layout: 'noBorders',
  };
}

function seccionAlquiler(cierre) {
  const body = [[
    th('Ubicación'), th('Período instalado'), th('Días', 'right'), th('Baños', 'right'),
    th('Limpiezas', 'right'), th('Precio mensual', 'right'), th('Factor', 'right'), th('Importe', 'right'),
  ]];
  if (!cierre.alquiler.length) body.push(filaVacia(8, 'Sin baños instalados en el período.'));
  for (const r of cierre.alquiler) {
    body.push([
      { stack: [r.ubicacion, { text: r.numeros ? `Baños N° ${rangos(r.numeros)}` : r.descripcion, style: 'sub' }] },
      { text: `${fmtF(r.desde)}\nal ${fmtF(r.hasta)}`, fontSize: 7.5 },
      num(String(r.dias)),
      num(String(r.cantidad)),
      num(String(r.limpiezas)),
      num(fmt$(r.precio)),
      num(r.completo ? '1' : `${r.dias}/${cierre.diasMes}`),
      num(fmt$(r.importe)),
    ]);
  }
  body.push(filaSubtotal(8, `Subtotal alquiler de sanitarios (${cierre.totalBanos} baños)`, cierre.subtotalAlquiler));
  return [
    titulo('1. Alquiler de sanitarios portátiles'),
    nota(`Abono mensual por baño instalado, proporcional a los días cuando no se cubre el mes completo (${cierre.diasMes} días). Las limpiezas se informan como respaldo y no generan cargo adicional.`),
    { table: { headerRows: 1, keepWithHeaderRows: 1, dontBreakRows: true, widths: ['*', 60, 24, 28, 40, 62, 32, 64], body }, layout: tablaLayout },
  ];
}

function seccionDesagote(cierre) {
  const body = [[
    th('Fecha'), th('Detalle'), th('Destino'), th('Cant.', 'right'), th('Precio por evento', 'right'), th('Importe', 'right'),
  ]];
  if (!cierre.desagote.length) body.push(filaVacia(6, 'Sin desagotes en el período.'));
  for (const r of cierre.desagote) {
    body.push([
      { text: fmtF(r.fecha), noWrap: true },
      { stack: [r.descripcion, r.ubicacion ? { text: r.ubicacion, style: 'sub' } : null].filter(Boolean) },
      r.destino,
      num(String(r.cantidad)),
      num(fmt$(r.precio)),
      num(fmt$(r.importe)),
    ]);
  }
  body.push(filaSubtotal(6, 'Subtotal desagote de cámaras', cierre.subtotalDesagote));
  return [
    titulo('2. Desagote de cámaras'),
    nota('Cobro por evento según el destino de disposición.'),
    { table: { headerRows: 1, keepWithHeaderRows: 1, dontBreakRows: true, widths: [50, '*', 92, 26, 72, 70], body }, layout: tablaLayout },
  ];
}

function seccionRespaldo(cierre, respaldoUrl) {
  const body = [[th('Detalle'), th('N° remito'), th('Fecha'), th('N° disp. final'), th('Fecha')]];
  if (!cierre.respaldo.length) body.push(filaVacia(5, 'Sin remitos en el período.'));
  for (const r of cierre.respaldo) {
    const conEnlace = (texto, url) => (url
      ? { text: texto, link: url, color: C.marca, decoration: 'underline', noWrap: true }
      : codigo(texto));
    body.push([r.detalle, conEnlace(r.remito, r.driveRemito), fmtF(r.fechaRemito), conEnlace(r.osse, r.driveOsse), fmtF(r.fechaOsse)]);
  }
  // Sin enlace se omite el recuadro
  const enlace = respaldoUrl
    ? { text: respaldoUrl, link: respaldoUrl, color: C.marca, decoration: 'underline' }
    : null;
  return [
    titulo('3. Respaldo documental'),
    nota(respaldoUrl
      ? 'Remitos internos de CAMCA S.A.S. y certificados de disposición final de efluentes emitidos por OSSE. Los escaneos están en la carpeta de Google Drive del mes, ordenados por servicio y por día; los números subrayados abren cada escaneo.'
      : 'Remitos internos de CAMCA S.A.S. y certificados de disposición final de efluentes emitidos por OSSE.'),
    { table: { headerRows: 1, keepWithHeaderRows: 1, dontBreakRows: true, widths: ['*', 62, 50, 72, 50], body }, layout: tablaLayout },
    enlace && {
      unbreakable: true,
      margin: [0, 6, 0, 0],
      table: {
        widths: ['*'],
        body: [[{
          fillColor: C.azulClaro,
          margin: [2, 2, 2, 2],
          text: [{ text: 'Carpeta de respaldo: ', bold: true, color: C.azul }, enlace],
        }]],
      },
      layout: 'noBorders',
    },
  ].filter(Boolean);
}

function seccionControl(control) {
  const pct = Math.max(0, Math.min(100, control.porcentaje));
  const barra = {
    canvas: [
      { type: 'rect', x: 0, y: 0, w: ANCHO, h: 6, r: 3, color: C.fondo },
      { type: 'rect', x: 0, y: 0, w: (ANCHO * pct) / 100, h: 6, r: 3, color: control.excedido ? C.alerta : C.marca },
    ],
    margin: [0, 6, 0, 8],
  };

  const resumen = {
    table: {
      widths: ['*', '*', '*', '*'],
      body: [
        [th('Monto total del contrato'), th('Certificado acumulado'), th('Saldo disponible'), th('Consumido')],
        [
          { text: fmt$(control.montoContrato), bold: true },
          { text: fmt$(control.acumulado), bold: true },
          { text: fmt$(control.saldo), bold: true, color: control.excedido ? C.alerta : C.tinta },
          { text: fmtPct(control.porcentaje), bold: true },
        ],
      ],
    },
    layout: tablaLayout,
  };

  const body = [[th('Certificado'), th('Período'), th('Monto certificado', 'right'), th('Acumulado', 'right'), th('% del contrato', 'right')]];
  for (const f of control.filas) {
    const estilo = f.actual ? { bold: true, fillColor: C.azulClaro } : {};
    body.push([
      { text: `N° ${String(f.numero).padStart(3, '0')}${f.actual ? ' (este)' : ''}`, ...estilo },
      { text: periodoTexto(f.anio, f.mes), ...estilo },
      num(fmt$(f.monto), estilo),
      num(fmt$(f.acumulado), estilo),
      num(fmtPct(f.porcentaje), estilo),
    ]);
  }

  return [
    titulo('4. Control financiero del contrato'),
    nota(`Montos netos de IVA, expresados en ${MONEDA === 'USD' ? 'dólares estadounidenses' : MONEDA}.`),
    resumen,
    barra,
    { table: { headerRows: 1, keepWithHeaderRows: 1, dontBreakRows: true, widths: [80, '*', 100, 100, 70], body }, layout: tablaLayout },
    control.excedido
      ? { text: 'Atención: el acumulado certificado supera el monto total del contrato.', color: C.alerta, bold: true, margin: [0, 6, 0, 0] }
      : null,
  ].filter(Boolean);
}

function seccionResumen(cierre) {
  const alicuota = `${Math.round(cierre.alicuotaIva * 100)} %`;
  const fila = (k, v, extra = {}) => [{ text: k, ...extra }, num(fmt$(v), extra)];
  return [
    titulo('5. Resumen de certificación'),
    {
      columns: [
        { width: '*', text: '' },
        {
          width: 280,
          table: {
            widths: ['*', 110],
            body: [
              fila('Alquiler de sanitarios portátiles', cierre.subtotalAlquiler),
              fila('Desagote de cámaras', cierre.subtotalDesagote),
              fila('Subtotal neto', cierre.subtotal, { bold: true }),
              fila(`IVA ${alicuota}`, cierre.montoIva),
              [{ text: 'TOTAL CON IVA', font: F.titulo, fontSize: 13, color: C.azul, fillColor: C.azulClaro, margin: [0, 1, 0, 0] },
               num(fmt$(cierre.total), { bold: true, fontSize: 11.5, color: C.azul, fillColor: C.azulClaro, margin: [0, 2, 0, 0] })],
            ],
          },
          layout: {
            hLineWidth: (i, node) => (i === 0 || i === node.table.body.length - 1 ? 0.8 : 0.4),
            vLineWidth: () => 0,
            hLineColor: (i, node) => (i === node.table.body.length - 1 ? C.azul : C.linea),
            paddingTop: () => 5, paddingBottom: () => 5, paddingLeft: () => 6, paddingRight: () => 6,
          },
        },
      ],
    },
  ];
}

function bloqueFirmas(emisor, cliente) {
  const firma = (lineas) => ({
    width: '*',
    stack: [
      { canvas: [{ type: 'line', x1: 20, y1: 0, x2: 220, y2: 0, lineWidth: 0.6, lineColor: C.tinta }], margin: [0, 50, 0, 6] },
      ...lineas.map((t, i) => ({ text: t, alignment: 'center', bold: i === 0, color: i === 0 ? C.azul : C.tenue })),
    ],
  });
  return {
    unbreakable: true,
    margin: [0, 18, 0, 0],
    columns: [
      firma([emisor.firmante, emisor.cargo, emisor.razonSocial, `CUIT ${emisor.cuit}`]),
      firma(['Conformidad del cliente', cliente.razon_social, cliente.proyecto || '', 'Firma y aclaración']),
    ],
  };
}

// ---------- Documento completo ----------
export function construirDocumento({
  cierre, control, contrato, numero, emisor, logos, fechaEmision, borrador = false, fuentesMarca = false,
  respaldoUrl = '',
}) {
  F = fuentesMarca
    ? { texto: 'Inter', semi: 'InterSemi', titulo: 'BigShoulders', codigo: 'Mono' }
    : { texto: 'Roboto', semi: 'Roboto', titulo: 'Roboto', codigo: 'Roboto' };
  const cliente = contrato.cliente;
  const imagenes = {};
  // Acepta logos como { dataURL, aspecto } (preparados) o como data URL simple
  const datoLogo = (l) => (typeof l === 'string' ? { dataURL: l, aspecto: 3 } : l);
  const lE = logos?.emisor ? datoLogo(logos.emisor) : null;
  const lC = logos?.cliente ? datoLogo(logos.cliente) : null;
  if (lE) imagenes.logoEmisor = lE.dataURL;
  if (lC) imagenes.logoCliente = lC.dataURL;

  const numeroTexto = String(numero).padStart(3, '0');

  return {
    pageSize: 'A4',
    pageMargins: [40, 104, 40, 58],
    info: {
      title: `Certificado N° ${numeroTexto} – ${periodoTexto(cierre.anio, cierre.mes)} – ${cliente.proyecto || cliente.razon_social}`,
      author: emisor.razonSocial,
      subject: 'Certificación mensual de servicios',
    },
    watermark: borrador ? { text: 'BORRADOR', color: C.azul, opacity: 0.07, bold: true } : undefined,
    images: imagenes,

    header: () => ({
      margin: [40, 26, 40, 0],
      stack: [
        {
          columns: [
            logo('logoEmisor', 'Logo CAMCA S.A.S.', imagenes, 'left', lE?.aspecto),
            {
              width: '*',
              alignment: 'center',
              stack: [
                { text: 'CERTIFICADO MENSUAL DE SERVICIOS', font: F.titulo, fontSize: 15, bold: true, color: C.azul, lineHeight: 1 },
                { text: `N° ${numeroTexto}  |  ${periodoTexto(cierre.anio, cierre.mes)}`, fontSize: 8.5, color: C.tenue, margin: [0, 3, 0, 0] },
              ],
              margin: [0, 10, 0, 0],
            },
            logo('logoCliente', 'Logo McEwen Mining / Proyecto Los Azules', imagenes, 'right', lC?.aspecto),
          ],
        },
        {
          canvas: [
            { type: 'rect', x: 0, y: 9, w: ANCHO, h: 2.2, color: C.azul },
            { type: 'rect', x: 0, y: 11.2, w: ANCHO, h: 1.2, color: C.terracota },
          ],
        },
      ],
    }),

    footer: (actual, total) => ({
      margin: [40, 14, 40, 0],
      stack: [
        { canvas: [{ type: 'line', x1: 0, y1: 0, x2: ANCHO, y2: 0, lineWidth: 0.5, lineColor: C.linea }] },
        {
          margin: [0, 5, 0, 0],
          columns: [
            {
              stack: [
                { text: `${emisor.razonSocial}  |  CUIT ${emisor.cuit}  |  Certificado N° ${numeroTexto}`, fontSize: 7, color: C.azul, bold: true },
                { text: '264 318-6073  ·  camcadistribuciones@gmail.com  ·  Tamberías, Calingasta, San Juan  ·  camcasoluciones.com.ar', fontSize: 6.8, color: C.tenue, margin: [0, 1, 0, 0] },
              ],
            },
            { text: `Página ${actual} de ${total}`, alignment: 'right', fontSize: 7, color: C.tenue, width: 70 },
          ],
        },
      ],
    }),

    content: [
      bloqueDatos({ cliente, contrato, cierre, numero, emisor, fechaEmision }),
      {
        text: 'Se certifican los servicios prestados durante el período indicado, conforme al cómputo y los costos que se detallan a continuación. El respaldo documental se detalla en el punto 3.',
        margin: [0, 4, 0, 0],
      },
      ...seccionAlquiler(cierre),
      ...seccionDesagote(cierre),
      ...seccionRespaldo(cierre, respaldoUrl),
      ...seccionControl(control),
      ...seccionResumen(cierre),
      bloqueFirmas(emisor, cliente),
    ],

    defaultStyle: { font: F.texto, fontSize: 8.5, color: C.tinta, lineHeight: 1.2 },
    styles: {
      h1: { fontSize: 18, bold: true, color: C.azul, margin: [0, 0, 0, 4], lineHeight: 1 },
      h2: { fontSize: 13, bold: true, color: C.azul, margin: [0, 16, 0, 2], characterSpacing: 0.3, lineHeight: 1 },
      th: { fontSize: 7.5, color: '#FFFFFF', bold: !fuentesMarca },
      nota: { fontSize: 7.5, color: C.tenue, margin: [0, 0, 0, 5] },
      sub: { fontSize: 7, color: C.tenue },
    },
  };
}
