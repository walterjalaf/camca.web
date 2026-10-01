# Diseño — cómo se trabaja la interfaz de CAMCA

Qué herramientas usar, qué reglas se toman de 4 Reinas y qué restricciones de este
proyecto no se negocian. Los colores y sus contrastes medidos siguen viviendo donde ya
estaban: `src/styles/tokens.css` (marca) y la capa de roles de `src/styles/app.css`
(significado). Este documento no los repite.

---

## 1. De dónde sale el nivel de 4 Reinas

No sale de una librería. La app de 4 Reinas no tiene dependencias. Sale de un
**método**, documentado en `Ciaf/4reinas/4reinas-app/docs/10-identidad-visual.md`:

1. La identidad se **mide** en la marca real (cuántas veces aparece cada color en el
   sitio del cliente) y se descartan los valores de fábrica de las plantillas.
2. Cada token nombra un significado y cada par texto/fondo tiene su contraste
   **calculado**, no estimado a ojo.
3. El acento pleno es de las **acciones**. Un solo botón primario por pantalla, y su forma
   distinta (píldora) lo hace encontrable sin buscarlo.
4. Las superficies de estado van en **contorno y tinte**, nunca en relleno: el relleno es
   de las acciones.
5. La tipografía de marca llega **hasta los títulos**. Los datos se leen en la fuente del
   cuerpo, con `tabular-nums`.
6. **Forma** con escala cerrada: 3 radios, 3 sombras y 1 transición. Se toma de una
   referencia externa escrita (4 Reinas usó el template Atlantis de PrimeNG).
7. Íconos de **Lucide** (ISC), copiados y no instalados.
8. **Capturas** de todas las pantallas, reportando errores de consola y recursos caídos.

CAMCA ya cumple 2, 7 (con su propio set) y 8 (`npm run prueba:ui`). Lo que falta está
en 3, 4, 5 y 6.

---

## 2. Qué herramienta para qué

Todas son skills globales (`~/.claude/skills`) y se invocan desde este proyecto.

| Tarea | Skill | Cómo |
|---|---|---|
| Criticar, auditar o pulir una pantalla que ya existe | `impeccable` | Primero `critique` o `audit`, después `polish`, `distill` o `harden` sobre lo que salga |
| Guías UX, paletas, pares tipográficos | `ui-ux-pro-max` | Consulta. **El buscador está roto en esta máquina** (ver §5) |
| Sitio institucional (home, servicios, industrias) | `design-taste-frontend` | Evita el aspecto de plantilla |
| Probar variantes en HTML antes de tocar el código | `huashu-design` | Prototipo descartable fuera de `src/` |
| Gráficos, tableros y KPI (F3.9, portal del cliente) | `dataviz` | Antes de escribir la primera línea del gráfico |
| Arquitectura de tokens | `ckm-design-system` | Sólo como criterio: los tokens ya existen |

**No usar** `ckm-ui-styling` ni nada que traiga shadcn, Tailwind o React (ver §3).

---

## 3. Restricciones de CAMCA que ninguna skill pisa

Las skills proponen por defecto CDN, Google Fonts y frameworks de componentes. Acá
**nada de eso entra**:

- **Nada de terceros en tiempo de ejecución.** La CSP está en *enforce*
  (`npm run prueba:csp`) y la app de campo tiene que abrir sin señal. Las fuentes se
  sirven desde `public/fonts/` y no se cargan scripts ni hojas de otro origen.
- **Astro + CSS propio.** Sin Tailwind, shadcn ni React. Un componente nuevo es un
  `.astro` o un módulo JS de `public/app/js/`.
- **Colores sólo en tokens.** La marca va en `tokens.css`; el significado, en la capa de
  roles de `app.css`, con el contraste anotado contra el fondo real. Un hex suelto en un
  componente es un error.
- **Los íconos viven en `public/app/js/iconos.js`**, como strings y no como sprite (las
  razones están en su cabecera). Para sumar uno se toma el trazo de Lucide (ISC), se lo
  adapta a la regla de dibujo del archivo (24×24, sin `stroke-width` horneado) y se anota
  el origen.
- **App de campo** (cabecera de `app.css`): fondo claro porque se usa al sol, objetivos
  táctiles de 48 px como mínimo, nada que dependa de `:hover` y letra grande.
- **Verificación:** todo cambio visual deja `npm run prueba:ui` y `npm run prueba:csp`
  en verde (§1.5 del plan maestro).

---

## 4. Reglas que se adoptan, adaptadas a CAMCA

1. **Un primario por pantalla.** El relleno de `.app-btn--principal`
   (`--app-acento-fuerte`) sólo lo lleva la acción principal del momento. Una acción que se repite en cada tarjeta (deshacer, ver detalle) es
   secundaria y se ve secundaria.
2. **Estado sin pared de color.** El estado de una tarjeta se lee en el ícono, en el
   filete lateral y en un tinte chico. Si la mayoría de las tarjetas de una lista están
   teñidas, el tinte ya no distingue nada.
3. **Tres familias, tres trabajos.** Big Shoulders sólo en títulos y cifras grandes;
   Inter para todo lo que se lee; JetBrains Mono sólo para códigos, números de serie y
   horas. Las etiquetas de estado no van en mono mayúscula: compiten con el título.
4. **Forma cerrada.** Tres radios (control, superficie, píldora), tres sombras (reposo,
   flotante, modal) y una transición, todo en tokens. `prefers-reduced-motion` ya existe
   y apaga las transiciones.
5. **Referencia de forma escrita.** Antes de rediseñar una pantalla se elige una
   referencia externa y se anota acá, como hizo 4 Reinas con Atlantis. Sin referencia,
   cada pantalla termina inventando su forma.
6. **Capturar por elemento.** En esta máquina, las capturas de viewport de Playwright
   pintan colores viejos dentro de los contenedores con scroll. Las capturas por elemento
   sí son fiables.

---

## 5. Pendiente: reparar `ui-ux-pro-max`

Sus carpetas `data/` y `scripts/` eran symlinks del repo de origen y en Windows se
copiaron como archivos de texto de 30 bytes. Por eso hoy sólo funciona el `SKILL.md`, sin
el buscador ni la base de paletas, tipografías y guías UX. Para repararla, una persona
corre (Git Bash):

```bash
git clone --depth 1 https://github.com/nextlevelbuilder/ui-ux-pro-max-skill /tmp/uupm
rm ~/.claude/skills/ui-ux-pro-max/data ~/.claude/skills/ui-ux-pro-max/scripts
cp -r /tmp/uupm/src/ui-ux-pro-max/{data,scripts,templates} ~/.claude/skills/ui-ux-pro-max/
```

El buscador pide Python, que está instalado pero no en el `PATH`:
`%LOCALAPPDATA%\Programs\Python\Python312\python.exe`.
