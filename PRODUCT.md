# Product

## Register

brand

## Users

Dos públicos, con la misma marca:

- **Clientes de CAMCA**: mineras, constructoras, productoras de eventos, agroindustria y organismos públicos que buscan un proveedor de saneamiento móvil (baños químicos, módulos sanitarios) en alta montaña, en Calingasta y el resto de San Juan. Llegan al sitio institucional para evaluar si CAMCA puede sostener una operación exigente, y más tarde vuelven por un remito: lo verifican escaneando el QR o, desde la Fase 3, lo consultan en su portal.
- **La operación de CAMCA** en la plataforma: los choferes, que trabajan al sol, con guantes y muchas veces sin señal, arriba del cerro; y la oficina, que coordina el día, verifica lo que hizo el campo, emite los remitos y factura.

## Product Purpose

Que CAMCA se vea y se comporte como el proveedor serio de saneamiento de alta montaña de San Juan, y que cada servicio quede **probado**: hecho en el campo, verificado en la oficina, firmado por el cliente y verificable por cualquiera. El éxito es un cliente que confía sin tener que creerle a nadie, porque puede comprobarlo, y una operación que no pierde ni un servicio entre el cerro y la factura.

## Brand Personality

Identidad CAMCA propia, no genérica: el verde bosque profundo, la terracota de la cordillera de Calingasta y Big Shoulders como voz de los títulos. Concreta, de montaña, confiable. Habla en castellano rioplatense, directo y específico: dice qué pasó y qué falta, sin frases de marketing.

## Anti-references

- **Panel SaaS genérico**: la cifra grande con etiqueta chica y degradé (hero-metric), las grillas de tarjetas idénticas con ícono y título, los degradés decorativos. Cualquier cosa que se confunda con una plantilla de dashboard.
- Por extensión, lo que ya descarta `docs/DISENO.md`: dependencias de terceros en tiempo de ejecución, frameworks de componentes, estilos de fábrica.

## Design Principles

1. **La marca se reconoce en cada superficie.** Del sitio institucional al panel de oficina y al remito impreso, es la misma CAMCA.
2. **Decir la verdad.** Lo que falta se dice con palabras (lo que le falta a un cliente para facturarle, las fotos que siguen en el teléfono). Nunca un tilde verde sobre algo incompleto.
3. **El campo manda.** Lo que usa el chofer se diseña para el sol, los guantes y la falta de señal antes que para el escritorio.
4. **Probar, no afirmar.** Cada afirmación importante (un remito certificado, un día cerrado) tiene detrás algo que se puede comprobar, y la interfaz lo muestra.

## Accessibility & Inclusion

WCAG AA con el contraste **medido** en pantalla (`npm run prueba:ui` lo comprueba), foco visible en todo control, uso completo con teclado en la oficina, `prefers-reduced-motion` respetado, y en la app de campo objetivos táctiles de 48 px como mínimo y letra grande. Los estados nunca se comunican sólo con color: llevan glifo o texto.
