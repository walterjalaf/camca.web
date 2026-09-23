---
target: panel de oficina
total_score: 21
p0_count: 0
p1_count: 3
timestamp: 2026-09-23T16-12-12Z
slug: src-pages-app-supervisor-astro
---
# Crítica: panel de oficina (src/pages/app/supervisor.astro)

## Salud de diseño: 21/40 (aceptable, con mejoras importantes pendientes)

| # | Heurística | Pts | Hallazgo clave |
|---|---|---|---|
| 1 | Visibilidad del estado | 2 | Después de Verificar o Emitir la tabla se repinta entera sin confirmar qué cambió; sin aria-live |
| 2 | Lenguaje del usuario | 3 | Rioplatense y concreto; Auditoría habla de "eslabones" y muestra JSON crudo |
| 3 | Control y libertad | 2 | La fusión se previsualiza y se deshace; Verificar en bloque no dice cuántos ni se confirma |
| 4 | Consistencia | 2 | Tres primarios a la vez; el hover rellena todo botón secundario; sellos en mono mayúscula |
| 5 | Prevención de errores | 2 | Certificar sólo aparece cuando puede salir bien; la verificación masiva no dice qué va a mover |
| 6 | Reconocer antes que recordar | 2 | Cierre del día y Documentos tienen fechas separadas; las alertas no llevan a la fila |
| 7 | Flexibilidad y eficiencia | 1 | Sin búsqueda, filtro ni orden (49 clientes); sin atajos |
| 8 | Estética y minimalismo | 2 | Clientes: 48 "Falta: …" idénticos y 48 botones de contorno |
| 9 | Recuperación de errores | 3 | Error en la fila y en castellano claro; no se anuncia y se pierde al repintar |
| 10 | Ayuda | 2 | Notas en contexto buenas; nada explica el circuito planificado → facturado |

## Veredicto anti-patrones
No parece plantilla SaaS: el copy tiene voz y dice la verdad. Pero incumple reglas propias y del skill.
- Detector: 1 hallazgo `side-tab` en supervisor.astro:167 (`.desvio`, border-left 4px); también en `.app-pendientes` y `.aviso` de app.css y en el veredicto de /verificar.
- Big Shoulders mayúscula en botones, pestañas, etiquetas y th (medido en navegador); sellos en JetBrains Mono mayúscula (contra DISENO.md §4.3).
- `.cifra`/`.conteos`: cifra display grande con etiqueta chica, repetido: roza el hero-metric.
- Hex sueltos: #7a5713, #fdf3e0, #e6c98d (.alertas), #7a4d0c (inline en supervisor.js), #fbfaf7.
- Contraste: "sin conexión" en la barra, 4,44:1 (apenas bajo 4,5).
- El remito certificado, el documento que prueba todo, no lleva ni logo ni color de CAMCA (Arial).

## Problemas prioritarios
1. **[P1] Documentos pierde el foco y no confirma nada.** Repinta toda la tabla con innerHTML: el foco vuelve a body y no hay anuncio. Arreglo: actualizar sólo la fila, devolver el foco al próximo botón, role=status con "Remito REM-A-000012 emitido para …", errores de fila role=alert. Comando: harden.
2. **[P1] La tarea del día está partida y las 7 pestañas pesan igual.** Arreglo: fecha compartida Cierre/Documentos, alertas que llevan a sus filas, separar lo diario (Cierre, Documentos, Flota) de lo ocasional (Desvíos, Auditoría, Clientes, Consultas). Comando: layout + clarify.
3. **[P1] Fuente display y mono en la interfaz.** Big Shoulders sólo en h1, títulos y cifras; botones, pestañas, labels, th y sellos en Inter, mayúscula inicial. Comando: typeset.
4. **[P2] Varios primarios y hover que rellena.** Un primario por pantalla ("Verificar las 12 hechas"), Emitir/Certificar secundarios por fila, R28/Remito/PDF como grupo discreto, hover como tinte. Comando: distill + polish.
5. **[P2] Filetes laterales, hex sueltos, Clientes sin filtro.** Avisos con borde completo + tinte + ícono en tokens; Clientes con "sólo los que no se pueden facturar", búsqueda y "Falta" como chips cortos. Comando: quieter + layout.

## Banderas por persona
- Alex (experto): sin atajos ni flechas entre pestañas; tras cada acción re-tabula desde arriba; la masiva no dice cuántas; no filtra "por verificar".
- Sam (lector de pantalla): pestañas con aria-pressed y no tablist/tabpanel; títulos en <p> sin h2; botones repetidos sin contexto ("Remito", "PDF"); "Cargando…" no es live region; scroll de tabla no enfocable; documentos abren ventana sin avisar.

## Observaciones menores
- A 390 px Clientes queda comprimido y Editar queda atrás del scroll.
- Auditoría muestra JSON crudo en mono.
- Flota: el enlace son coordenadas; mejor "Ver en mapa".
- .app-btn con min-width 180 px infla botones chicos.
- Sin usuario visible ni "Salir" en la barra.
- El logo usa Georgia (cuarta familia) a propósito del logotipo.

## Preguntas
1. Si el trabajo es "cerrar el día", ¿por qué el día se ve en una pestaña y se cierra en otra?
2. ¿Y si cada alerta ámbar fuera un botón que lleva a resolverla?
3. El remito certificado es la única superficie sin marca CAMCA. ¿Es a propósito?
