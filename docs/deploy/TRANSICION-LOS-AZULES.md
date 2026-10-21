# Transición de Los Azules: de la app de Juli a la plataforma

Fase 5, paso FJ.17. Cómo se pasa de la app que Juli armó aparte (un Worker de
Cloudflare que guarda en Supabase) a la plataforma, sin perder un turno.

Quién hace cada cosa:

| Quién | Qué |
|---|---|
| **Walter** | Aprueba publicar la Fase 5, coordina el piloto con la coordinación y decide el día del corte |
| **Coordinación** | Carga a Los Azules en la plataforma, activa los teléfonos y mira el piloto todos los días |
| **Juli** (o quien tenga las cuentas) | Cambia el Worker de Cloudflare y deja el Supabase en sólo lectura (H27) |
| **CIAF** | Publica, importa lo cargado en la app de Juli y acompaña el corte |

---

## 1. Antes del piloto

1. **Publicar la Fase 5.** Hoy está sólo en la rama `plataforma-fase5`: nada
   está en producción. Se publica con el procedimiento de siempre
   (`docs/deploy/RUNBOOK.md`) cuando Walter lo apruebe.
2. **Confirmar GD en el PHP de Hostinger** (H22): sin GD, las fotos viejas en
   WebP salen como «foto no disponible» en los PDF. Las de los baños ya salen
   en JPEG.
3. **Cargar a Los Azules** (H26), desde el panel:
   - en **Clientes → Nuevo cliente**, Los Azules (la coordinación); en su
     ficha, la casilla **Baño por baño**;
   - en la misma ficha, sus nueve **Puntos de servicio** (Predio Calingasta,
     Km 0, Km 14, Km 19, Km 22, Km 27, Candadito, La Virgencita, Barrealito),
     cada uno con su coordenada copiada de Google Maps;
   - en **Recursos → Equipos**, los baños con el número que tienen pintado
     (el alta por lote es de administración) y, con **Mover**, cada uno en su
     punto (la coordinación); y las camionetas;
   - en **Planificación**, la campaña del mes con su cliente, su punto, su
     cuadrilla y su camioneta.
4. **Activar los teléfonos** de los choferes de Los Azules (**Usuarios →
   Código para activar un teléfono**). Cada uno entra una vez con señal y
   elige su PIN.
5. **Mostrarle a Los Azules la certificación mensual** (H28): una vista
   previa de un mes, para que digan si les sirve como la hoja del REG 28.

## 2. El piloto (dos semanas)

Una cuadrilla trabaja en la plataforma y la otra sigue en la app de Juli. Se
comparan los informes de turno de las dos.

Todos los días la coordinación mira, en **Campañas**:

- que cada baño tenga **«2 de 2»** fotos (y si no, que llegue más tarde);
- que el odómetro no diga **«no coincide con el GPS»** sin una razón;
- el combustible del día;
- los **números fuera del inventario**, para vincularlos.

Y en **Cierre del día**, que no quede nada pendiente en los teléfonos.

## 3. Cuándo se corta

Se corta cuando se cumplen **todas**:

- [ ] 10 turnos seguidos en la plataforma sin fotos perdidas;
- [ ] cada chofer de Los Azules entró al menos una vez **sin señal**;
- [ ] Walter aprobó el informe del turno en PDF;
- [ ] Los Azules aceptó la certificación mensual (H28);
- [ ] todos los choferes de Los Azules tienen el teléfono activado.

## 4. El día del corte

> **Antes de cortar: contestar H29.** Juli tiene una segunda app, la de
> **certificación de servicios** (contratos, parque de baños, remitos y
> certificados OSSE), con la que hoy se certifica y se cobra a Los Azules. Es
> una página estática con sus propias tablas y su propio bucket: el Worker de
> corte y el sólo lectura de `informes_turnos` (pasos 3 a 7) no la tocan,
> **salvo que el mismo Worker sirva las dos**: en ese caso este corte espera
> al de esa app (Fase 6, paso FC.16). Si sólo comparten el proyecto de
> Supabase, el corte sigue y lo único que espera es darlo de baja (§6).

En este orden.

1. **Avisar con dos días.** A los choferes: «desde el día X se carga en la
   app de CAMCA; antes, mandá todo lo que tengas en la app vieja».
2. **El día anterior**, cada chofer abre la app de Juli y manda lo que tenga
   pendiente.
3. **Guardar el Worker actual.** En **dash.cloudflare.com**, con la cuenta
   donde está la app: menú de la izquierda **Workers & Pages** (en algunas
   cuentas está dentro de **Compute**) → el Worker de la app de Los Azules →
   **Edit code**. Copiar todo el código a un archivo y guardarlo: es lo que
   permite volver atrás.
4. **Pegar el Worker de corte.** En el mismo editor, borrar todo y pegar el
   contenido de `tools/transicion/worker_corte.js` → **Deploy**.
5. **La dirección nueva.** En el Worker → **Settings** → **Variables and
   Secrets** → **Add** → tipo *Text*, nombre `DESTINO`, valor
   `https://camcasoluciones.com.ar/app/` → **Deploy**. Si no se carga, usa
   esa misma dirección.
6. **Probar** desde un teléfono que no tenga nada pendiente: la dirección
   vieja tiene que mostrar «La app de Los Azules se mudó» y llevar sola a la
   app de CAMCA.
7. **Supabase en sólo lectura.** En **supabase.com** → el proyecto → **SQL
   Editor** → **New query**, pegar y **Run**:

   ```sql
   -- La app vieja ya no puede cargar turnos (leerlos sí, para importarlos).
   revoke insert, update, delete on table public.informes_turnos from anon, authenticated;
   ```

   Y en **Storage** → **Policies** → el bucket `fotos-turnos`: borrar (o
   desactivar) las políticas que dejan **subir** o **modificar** archivos.
   Las de **leer** se dejan hasta terminar la importación.
8. **Importar lo cargado en la app de Juli** (optativo, S27): manual de
   administración, «Importar los turnos de la app de Juli». Primero con
   `--simular`.

### Si un chofer tenía un turno sin mandar

La página de corte lo detecta: en vez de llevarlo a la app nueva, le dice que
quedó un turno sin mandar y le ofrece **Bajar el turno** (o mandarlo por
WhatsApp). Es un archivo `turno_pendiente_<fecha>_<turno>.json` con las fotos
adentro. El turno no se borra del teléfono.

La oficina lo importa con la misma herramienta:

```bash
php api/cli/importar_juli.php --campana=<id> --archivo=turno_pendiente_2026-10-12_Manana.json
```

Si se importa dos veces, entra una sola. Si ese turno ya había llegado al
Supabase y se importó por ahí, no se duplica: la herramienta avisa que ese
turno ya está cargado ese día.

## 5. Volver atrás

Si algo sale mal el día del corte:

1. En Cloudflare, **Edit code** → pegar el código guardado en el paso 3 →
   **Deploy**.
2. En Supabase, **SQL Editor**:
   `grant insert on table public.informes_turnos to anon;`
   y volver a activar las políticas de subida del bucket.

Lo cargado en la plataforma mientras tanto no se pierde.

## 6. Después del corte

- **Los PDF de los turnos** que llegaron por WhatsApp se conservan: son el
  único lugar donde quedan los km de la época de la app de Juli.
- El **Supabase queda en sólo lectura 90 días** después de la importación. Con
  la importación revisada (en **Campañas** y en la certificación de esos
  meses), se borra el bucket `fotos-turnos` y se da de baja el proyecto,
  **salvo que sea también el de la app de certificación** (H29): entonces el
  proyecto sigue hasta el corte de esa app (Fase 6, FC.16) y sólo se borra
  el bucket de los turnos.
- El Worker de corte puede quedar indefinidamente: no guarda nada y sólo
  redirige.
