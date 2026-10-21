# Manual de la coordinación (panel de oficina)

Para quien coordina el día: mira lo que hizo el campo, lo verifica, emite los
papeles y mantiene la operación. Se entra en **camcasoluciones.com.ar/app/**
→ «Entrar a la oficina», con email y contraseña (o desde el sitio: «Ingresar»
arriba a la derecha). La contraseña inicial la da administración: cambiala
por una propia en **Usuarios → Mi contraseña**.

La sesión dura un día. Cuando vence, el panel vuelve solo a la entrada con el
aviso «Tu sesión venció»: se vuelve a poner el email y la contraseña.

La pantalla nunca muestra un día como cerrado si le falta algo: lo que falta
lo dice con palabras.

---

## Todos los días

**Cierre del día.** Una tarjeta por jornada: qué se hizo, qué no y qué falta
(fotos todavía en un teléfono, paradas sin resolver). Una alerta lleva a las
paradas de esa jornada.

**Documentos.** Una fila por parada, con su circuito:

1. **Verificar**: mirás la evidencia (fotos, firma, cantidades) y la das por
   buena. «Verificar las hechas» lo hace con todas las que están completas.
2. **Emitir remito**: el papel que firma el cliente, con su número.
3. **Certificar**: firma digital del remito (sólo si el cliente estuvo
   conforme y firmó). Deja un código y un QR que cualquiera verifica en
   camcasoluciones.com.ar/verificar.
4. **R28**, **Remito** y **PDF** abren los documentos para imprimir.

**Flota.** El mapa, con sus calles, en dos vistas:

- **Ahora**: dónde está cada camión, con la edad del dato y el camino de la
  última hora. Verde es una posición al día; gris, una de hace más de 15
  minutos, que dice dónde *estaba* el camión y no dónde está. Se actualiza
  sola cada 30 segundos.
- **Recorrido de un día**: elegís la unidad y el día y ves por dónde anduvo,
  dónde se detuvo y cuánto, los kilómetros y las paradas de la ruta que tenía
  ese día (un círculo lleno, la hecha; un cuadrado, la que no se hizo; un
  círculo vacío, la pendiente). Una línea punteada es un tramo **sin
  posiciones**: ahí no se sabe por dónde fue. Con el deslizador movés el
  camión por el recorrido, o lo reproducís. Abajo, la lista de detenciones;
  una «fuera de los sitios conocidos» es la que conviene mirar.

Al recorrido también se llega desde **Cierre del día**, con «Ver el recorrido
del camión» en la tarjeta de cada ruta. El mapa se arrastra, y se acerca con
los botones o con doble clic. La rueda del mouse mueve siempre la página,
también cuando el puntero está sobre el mapa; para acercarlo con la rueda hay
que mantener apretada la tecla Ctrl, y el mapa lo recuerda abajo a la
izquierda.

Si arriba aparece un aviso de que el rastreo no está en vivo, dice por qué:
todavía no está conectado (falta cargar el token de Wialon), Wialon lo
rechazó (el token venció: hay que cargar uno nuevo) o el muestreo del
servidor no está corriendo. En los tres casos se avisa a CIAF; lo que se ve
mientras tanto es lo último que quedó guardado.

**Desvíos.** Lo planificado contra lo hecho: paradas omitidas, fuera de
horario, cantidad distinta, fuera de orden. Por defecto, la semana.

**Planificación.** Qué cuadrilla sale, con qué camioneta y a qué ruta, las
próximas dos semanas, y las campañas de varios días (con los equipos que se
llevan). Avisa si un chofer tiene un documento vencido.

**Campañas** (Los Azules). Lo que antes llegaba en el PDF de cada turno:

- **Día de campaña.** Elegí el día. Cada jornada muestra el **odómetro**
  (salida, llegada, km declarados y lo que midió el GPS; si no coinciden, lo
  marca), el **combustible**, los **turnos** (con su **Informe PDF**) y cada
  **baño** y **desagote**. **Ver las fotos** abre las dos fotos de cada baño;
  la que todavía no subió dice «Pendiente».
- **Números fuera del inventario.** Cuando el chofer anota un número que el
  inventario no reconoce, el servicio queda registrado igual. Acá elegís a
  qué baño corresponde y **Vincular**. Si hay un solo baño con ese número,
  viene elegido. Si el baño no está en el inventario, dalo de alta primero en
  **Recursos**.
- **Consumo de combustible.** Por camioneta y por mes: los litros cargados y
  los litros cada 100 km, con los km del tablero y con los del GPS.
- **Parque de baños.** Cuántos baños hay instalados en cada punto, día por
  día: es lo que se cobra cuando el cliente paga por abono (arriba dice cómo
  se le cobra ese mes). Cada vez que se llevan o se sacan baños, cargá una
  **Entrega** (se suman, cuentan desde ese día) o un **Retiro** (se sacan;
  ese día todavía cuenta), con el punto, el día y cuántos. Antes de guardar
  dice cómo queda el punto («pasa de 5 a 3 baños desde el 16/10»). Se cargan
  cosas que ya pasaron: hoy o días anteriores, nunca futuros. No deja retirar
  más de lo que había ese día. Si un baño quedó en el lugar pero sin uso,
  cargalo como retiro y tildá **Quedó desactivado en el lugar**. Lo que
  cargaste mal lo podés **Corregir** o **Anular** (con el motivo) durante un
  día; después, o si lo cargó otra persona, se lo pedís a administración.
  Si algo se parece a lo ya cargado (el mismo punto, día y cantidad), pide
  confirmar que es otro. Abajo de cada punto avisa si se atendieron más
  baños que los del parque, si se limpió con el parque en 0 o si el
  inventario numerado no coincide: no frena nada, pero conviene mirarlo.
- **Certificación mensual.** Reemplaza la hoja «Certificación» del REG 28.
  Elegí el cliente y el mes. **Vista previa** muestra cómo saldría (marcada
  BORRADOR) y sus **observaciones**: lo que conviene resolver antes de
  emitirla (un servicio sin remito, una jornada sin descarga en planta, un
  baño fuera del inventario, una parada sin resolver). **Emitir la
  certificación** la deja numerada (CERT-A-…) y congelada: se imprime y la
  firman las dos partes. Para corregirla, **Anular** con el motivo y emitir
  otra. Antes de emitirla: los remitos de cada parada (en **Documentos**) y la
  descarga en planta (en **Gestión ambiental**).

## De vez en cuando

- **Clientes**: **Nuevo cliente** lo da de alta sólo con el nombre; en su
  ficha (**Editar**) se completan los datos fiscales, la casilla **Baño por
  baño** (el chofer carga cada baño por su número, como en Los Azules) y los
  **Puntos de servicio**: nombre, coordenada (en Google Maps, clic derecho
  sobre el lugar y clic en los números de arriba; se pega tal cual) y radio.
  Un punto mal ubicado se **Corrige**; uno que ya no se usa se **Da de baja**
  (sólo sin equipos instalados ni campaña o ruta que lo use). Fusionar dos
  clientes es de administración. Al final de la ficha, **Contrato y cobro**
  dice cómo se le cobra este mes (por visita, por abono mensual o con otra
  app) y su contrato: lo carga administración. Mientras a un cliente se le
  cobre por abono, **Baño por baño** no se puede destildar.
- **Tarifas**: consultar y cotizar. Cargarlas y cerrarlas es de
  administración.
- **Facturación**: ver qué entra en cada propuesta (armar y aprobar es de
  administración).
- **Recursos**: vencimientos arriba (licencias, aptos, VTV, seguros), personal,
  vehículos, equipos (mover un baño de lugar) y cuadrillas.
- **Indicadores**: cumplimiento, baños, remitos, km y facturación del período.
- **Gestión ambiental**:
  - *Disposición de efluentes*: cuando el camión descarga en planta,
    **Registrar descarga** con el número de **manifiesto** y las jornadas que
    vacía. Una jornada sin descarga pasado el plazo es una alerta, y desde ahí
    se puede **Abrir no conformidad**. **Imprimir el registro** da el registro
    ambiental del período.
  - *No conformidades*: abrir, escribir la **causa**, agregar acciones y
    cumplirlas **con evidencia** (texto y, si hay, foto o PDF). Cuando no queda
    nada pendiente, **Enviar a verificación**: la cierra la dirección.
  - *Documentos controlados*: crear el documento, subir el PDF, **Enviar a
    revisión** y armar la **lista de distribución**. En «Tenés que leer»
    aparece lo que te toca; **Lo leí** registra que tomaste conocimiento. A
    un chofer se le registra con **Registrar entrega en mano**.
- **Remitos en papel**: sacale una foto al remito, **Subir y leer**, y
  compará el borrador con la foto; lo marcado «revisar» miralo con cuidado.
  **Confirmar y registrar** es lo único que lo carga.
- **Usuarios**: **Código para activar un teléfono** de un chofer (dictáselo) y
  **Revocar** el teléfono que se perdió. Dar de alta gente es de
  administración.
- **Consultas del sitio**: lo que llega por el formulario de contacto.
- **Auditoría**: quién hizo qué y cuándo; **Verificar cadenas** comprueba que
  nada de lo registrado se alteró.

## Contingencia sin señal en la base

Los viernes, dejá en un sobre cerrado en la base un código por chofer (valen
30 días): si un teléfono se rompe el lunes a las 6, el chofer activa otro sin
llamar a nadie.
