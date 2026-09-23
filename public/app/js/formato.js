// ============================================================
// Formato de numeros y cantidades, en castellano de Argentina.
//
// Existe porque la app mostraba "12.4 km". En es-AR el separador decimal es
// la COMA: "12.4" se lee como doce mil cuatrocientos. En una pantalla que
// termina justificando una factura, un kilometraje que se lee mal es un
// numero discutido.
//
// Vive en un modulo propio y no adentro de cada pantalla para que campo y
// supervisor no puedan volver a divergir.
// ============================================================

const _unDecimal = new Intl.NumberFormat('es-AR', {
  minimumFractionDigits: 1,
  maximumFractionDigits: 1,
});
const _entero = new Intl.NumberFormat('es-AR', { maximumFractionDigits: 0 });

/** 202.6 -> "202,6 km". Acepta null y devuelve cadena vacia. */
export function km(n) {
  if (n === null || n === undefined || Number.isNaN(Number(n))) return '';
  return _unDecimal.format(Number(n)) + ' km';
}

/** 1234 -> "1.234" */
export function entero(n) {
  return _entero.format(Number(n) || 0);
}

/**
 * Plural sin abreviar. "1 parada" / "3 paradas".
 *
 * Nada de "parada(s)": el chofer lee esto de reojo y con el sol de frente.
 */
export function plural(n, uno, varios) {
  return n + ' ' + (n === 1 ? uno : varios);
}

/**
 * Las coordenadas NO pasan por aca a proposito: se copian, se pegan en un
 * mapa y viajan en una URL. Una latitud con coma se rompe en el camino.
 */
