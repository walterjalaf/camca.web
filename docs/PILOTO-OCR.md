# Piloto de OCR de remitos en papel (F4.4 · F4.5)

**Objetivo 5 del ANR.** Que un remito de servicio en papel —los que todavía se
hacen a mano, y los viejos— entre a la plataforma sacándole una foto, sin
tipearlo, y sin que nada entre sin que una persona lo mire.

> **Estado al 24/09/2026.** El circuito está hecho y probado de punta a punta
> contra una API simulada que controla la forma del pedido como la real. **La
> precisión y el costo contra la API real de Claude todavía no están medidos**:
> hace falta la clave (pendiente humano **H17**). Los números de este documento
> que no vienen de una medición dicen «estimado» y muestran la cuenta. Cuando
> se corra el medidor, `docs/piloto-ocr/RESULTADOS.md` se escribe solo.

---

## 1. Cómo funciona

1. La oficina sube la foto (pestaña **Remitos en papel** del panel).
2. El servidor —nunca el navegador— le pasa la foto al modelo
   (`claude-opus-5`, supuesto S19) con un **esquema de salida estructurada**:
   nueve campos (número, fecha, cliente, lugar, servicio, cantidad, aclaración,
   firmado, observaciones) más la lista de los que no leyó con seguridad.
3. Vuelve un **borrador**. La pantalla muestra la foto al lado del formulario
   precargado, con lo dudoso marcado «revisar».
4. Una persona compara, corrige lo que haga falta y confirma. **Recién ahí**
   nace el registro (`remito_papel`), con quién lo validó y qué corrigió.

**Nada se auto-confirma**, y está sostenido en tres lugares, no en uno:
la única función que escribe el registro es la validación, que exige sesión de
oficina; la base rechaza un «validado» sin quién lo validó; y la prueba
comprueba que después de extraer, el registro sigue vacío.

Si el modelo no está configurado, rechaza la foto o la API se cae, la foto
queda guardada y la persona la transcribe a mano en el mismo formulario: el
piloto nunca frena la carga.

## 2. El set etiquetado

`tools/ocr_set/`: **16 fotos** de remitos en papel con su verdad de campo en
`etiquetas.json`. El formulario preimpreso de CAMCA completado con letra
manuscrita, con clientes, sitios y direcciones **del dataset real**, y los
casos difíciles conocidos, uno por foto:

| Caso | Fotos |
|---|---|
| Legible, derecho | 2 |
| Torcida (−4° a 9°) | 3 |
| Poca luz / sombra de la mano | 3 |
| Tachadura en la cantidad | 1 |
| Año de dos cifras (dd/mm/aa) | 1 |
| Sin firma / sin receptor | 2 |
| Letra apurada, papel arrugado, foto lejana | 3 |
| Observaciones largas | 2 |

Una foto (torcida y con poca luz) está en dos filas.

**Son sintéticas, y hay que decirlo.** No existe todavía un archivo de
remitos en papel escaneados; un set sintético con los casos difíciles es
reproducible y sirve para comparar modelos y configuraciones entre sí. Lo que
no puede es reemplazar la letra real de los choferes: por eso el piloto mide
también **en operación** (§4).

Para sumar fotos reales: agregarlas a `tools/ocr_set/` con su entrada en
`etiquetas.json` (la transcripción correcta, hecha por una persona). El
medidor las toma solas.

## 3. Cómo se mide contra la API real

```bash
ANTHROPIC_API_KEY=sk-ant-...  php tools/piloto_ocr.php                      # claude-opus-5, esfuerzo por defecto
ANTHROPIC_API_KEY=sk-ant-...  php tools/piloto_ocr.php --effort=low         # la misma medición con menos razonamiento
ANTHROPIC_API_KEY=sk-ant-...  php tools/piloto_ocr.php --modelo=claude-sonnet-5
```

Mide, sobre las 16 fotos: precisión **por campo** (con la normalización que
haría una persona: mayúsculas, acentos y puntuación no cuentan; del número de
remito sólo las cifras), precisión global, remitos sin ningún error, qué parte
de los errores el modelo había marcado como dudosos, **costo por remito**
(con los tokens que informa la API) y demora. Deja el detalle en
`docs/piloto-ocr/resultados-<fecha>-<modelo>.json` y el resumen en
`docs/piloto-ocr/RESULTADOS.md`.

El medidor está probado: `npm run prueba:ocr` §7 lo corre contra la API
simulada, que tiene tres errores fijados (una cantidad, un cliente y una
fecha), y comprueba que encuentra exactamente esos tres, que de ellos uno venía
marcado como dudoso y que el costo sale al centavo.

## 4. Cómo se mide en operación

Cada validación guarda qué campos corrigió la persona. La pestaña muestra, de
todo lo validado, **qué porcentaje de cada campo salió bien sin corregir**, y
el costo promedio y total. Es la medición que importa: letra real, luz real,
papel real. Con 50 remitos validados ya da una idea firme de qué campos se
pueden confiar y cuáles hay que mirar siempre.

## 5. Costo — estimado, no medido

| Parte | Tokens (estimado) | Cuenta |
|---|---|---|
| La foto (1100 × 1400 px) | ≈ 2.050 de entrada | ancho × alto / 750 |
| Instrucciones y esquema | ≈ 700 de entrada | |
| Respuesta (JSON de 10 campos) | ≈ 200 de salida | |
| Razonamiento (adaptativo, se cobra como salida) | 0 a ≈ 2.000 | depende de lo difícil de la foto |

Con `claude-opus-5` (5 USD / 25 USD por millón de tokens de entrada / salida):
**entre 0,019 y 0,064 USD por remito**, es decir entre 2 y 6 centavos de dólar.
Cien remitos por mes: entre 2 y 7 USD. La corrida del medidor (16 fotos):
menos de 1 USD. `--effort=low` apunta al extremo bajo del rango; si la
precisión se sostiene, es la configuración a dejar.

## 6. Recomendación

1. **Cargar la clave (H17) con un tope de gasto mensual** y correr el medidor
   dos veces: con el esfuerzo por defecto y con `--effort=low`. Quedarse con
   el más barato que no pierda precisión en fecha, cliente y cantidad.
2. **Usarlo como asistente de carga, nunca como carga automática.** La
   validación humana no es un trámite: es el control, y es la medición.
3. **Revisar a los 50 remitos validados** la precisión por campo que muestra
   la pantalla. Un campo que la persona corrige más de 1 de cada 10 veces se
   deja de precargar (vacío es más seguro que casi bien).
4. **Si la letra real rinde mucho peor que el set**, pedirle a los choferes
   una sola cosa: la cantidad y la fecha en números de imprenta. Es el cambio
   de papel más barato posible.
