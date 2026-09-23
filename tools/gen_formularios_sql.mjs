// Genera db/migraciones/0011_formularios_v1.sql con las definiciones R23 v1 y
// R28 v1.
//
// Los formularios se escriben acá, en JS legible, y no a mano en el .sql: el
// JSON minificado dentro de una sentencia SQL es imposible de revisar, y el
// contenido de estos formularios es justamente lo que CAMCA va a querer
// corregir (supuesto S4).
//
// PARA CAMBIAR UN FORMULARIO NO SE EDITA ESTE ARCHIVO NI SU MIGRACIÓN: se
// escribe la versión siguiente en una migración nueva. Una definición ya
// aplicada es inmutable, porque es la que define los documentos emitidos con
// ella. El runner de migraciones rompe si un .sql cambia después de aplicarse.

import { writeFileSync } from 'node:fs';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const raiz = join(dirname(fileURLToPath(import.meta.url)), '..');

// ---------------------------------------------------------------------------
// Vocabulario de un campo
//
//   clave          identificador estable; es la llave dentro de datos_json
//   etiqueta       lo que lee una persona
//   tipo           texto | texto_largo | entero | decimal | fecha | hora |
//                  booleano | opcion
//   requerido      si falta, la emisión avisa (nunca frena una captura ya hecha)
//   origen         de dónde sale el valor al derivar, como camino con puntos
//                  sobre el contexto. Sin origen = lo carga una persona.
//   unidad, opciones, predeterminado, nota, solo_si: presentación y validación
// ---------------------------------------------------------------------------

const SERVICIOS = [
  'Limpieza y mantenimiento de baño químico',
  'Entrega de baño químico',
  'Retiro de baño químico',
  'Otro',
];

const R23 = {
  formato: 1,
  tipo: 'R23',
  titulo: 'R23 · Orden de trabajo',
  descripcion:
    'Lo que se va a hacer. Se emite desde la jornada planificada, que el cron ' +
    'materializa la noche anterior.',
  secciones: [
    {
      clave: 'encabezado',
      titulo: 'Encabezado',
      campos: [
        { clave: 'fecha_servicio', etiqueta: 'Fecha del servicio', tipo: 'fecha', requerido: true, origen: 'jornada.fecha' },
        { clave: 'ruta', etiqueta: 'Ruta', tipo: 'texto', requerido: true, origen: 'jornada.ruta' },
        { clave: 'orden', etiqueta: 'Orden en la hoja de ruta', tipo: 'entero', requerido: true, origen: 'parada.orden' },
      ],
    },
    {
      clave: 'destino',
      titulo: 'Cliente y lugar',
      campos: [
        {
          clave: 'cliente', etiqueta: 'Cliente', tipo: 'texto', requerido: false, origen: 'cliente.nombre',
          nota: 'Provisorio hasta que CAMCA normalice el maestro de clientes (paso F3.1).',
        },
        { clave: 'sitio', etiqueta: 'Sitio', tipo: 'texto', requerido: true, origen: 'sitio.nombre' },
        { clave: 'direccion', etiqueta: 'Dirección', tipo: 'texto', requerido: false, origen: 'sitio.direccion' },
        {
          clave: 'coordenada', etiqueta: 'Coordenada', tipo: 'texto', requerido: false, origen: 'sitio.coordenada',
          nota: 'Se imprime con la advertencia si la coordenada está marcada como sospechosa.',
        },
        { clave: 'coordenada_confiable', etiqueta: 'Coordenada confiable', tipo: 'booleano', requerido: false, origen: 'sitio.geo_confiable' },
      ],
    },
    {
      clave: 'servicio',
      titulo: 'Servicio',
      campos: [
        {
          clave: 'servicio', etiqueta: 'Servicio', tipo: 'opcion', requerido: true,
          opciones: SERVICIOS, predeterminado: SERVICIOS[0],
          nota: 'En el dataset actual toda la operación es mantenimiento; las otras opciones quedan previstas.',
        },
        { clave: 'cantidad_plan', etiqueta: 'Cantidad planificada', tipo: 'entero', requerido: true, origen: 'parada.cantidad_plan', unidad: 'baños' },
        { clave: 'observaciones', etiqueta: 'Observaciones', tipo: 'texto_largo', requerido: false },
      ],
    },
  ],
};

const R28 = {
  formato: 1,
  tipo: 'R28',
  titulo: 'R28 · Registro de ejecución',
  descripcion:
    'Lo que efectivamente se hizo. Se deriva de parada_ejecucion y se CONGELA ' +
    'al emitir: no se vuelve a leer de las tablas vivas.',
  secciones: [
    {
      clave: 'encabezado',
      titulo: 'Encabezado',
      campos: [
        { clave: 'fecha_servicio', etiqueta: 'Fecha del servicio', tipo: 'fecha', requerido: true, origen: 'jornada.fecha' },
        { clave: 'ruta', etiqueta: 'Ruta', tipo: 'texto', requerido: true, origen: 'jornada.ruta' },
        { clave: 'orden', etiqueta: 'Orden en la hoja de ruta', tipo: 'entero', requerido: true, origen: 'parada.orden' },
        {
          clave: 'r23_numero', etiqueta: 'Orden de trabajo (R23)', tipo: 'texto', requerido: false, origen: 'jornada.r23_numero',
          nota: 'Queda vacío hasta que F1.4 asigne numeración.',
        },
      ],
    },
    {
      clave: 'destino',
      titulo: 'Cliente y lugar',
      campos: [
        { clave: 'cliente', etiqueta: 'Cliente', tipo: 'texto', requerido: false, origen: 'cliente.nombre' },
        { clave: 'sitio', etiqueta: 'Sitio', tipo: 'texto', requerido: true, origen: 'sitio.nombre' },
        { clave: 'direccion', etiqueta: 'Dirección', tipo: 'texto', requerido: false, origen: 'sitio.direccion' },
      ],
    },
    {
      clave: 'ejecucion',
      titulo: 'Ejecución',
      campos: [
        {
          clave: 'resultado', etiqueta: 'Resultado', tipo: 'opcion', requerido: true, origen: 'parada.resultado',
          opciones: ['Ejecutada', 'No ejecutada', 'Sin resolver'],
        },
        { clave: 'cantidad_plan', etiqueta: 'Cantidad planificada', tipo: 'entero', requerido: true, origen: 'parada.cantidad_plan', unidad: 'baños' },
        { clave: 'cantidad_real', etiqueta: 'Cantidad atendida', tipo: 'entero', requerido: false, origen: 'parada.cantidad_real', unidad: 'baños' },
        { clave: 'arribo', etiqueta: 'Hora de arribo', tipo: 'hora', requerido: false, origen: 'parada.arribo_local',
          nota: 'Es el INICIO de la permanencia, no el momento en que se tildó.' },
        { clave: 'cierre', etiqueta: 'Hora de cierre', tipo: 'hora', requerido: false, origen: 'parada.cierre_local' },
        {
          clave: 'motivo', etiqueta: 'Motivo', tipo: 'texto', requerido: false, origen: 'parada.motivo',
          solo_si: { campo: 'resultado', igual: 'No ejecutada' },
        },
      ],
    },
    {
      clave: 'evidencia',
      titulo: 'Evidencia',
      campos: [
        {
          clave: 'origen_marca', etiqueta: 'Origen de la marca', tipo: 'opcion', requerido: true, origen: 'parada.origen_etiqueta',
          opciones: ['GPS del camión', 'GPS del celular', 'Marcada a mano', 'Sin evidencia de posición'],
          nota: 'El rastro de flota es autoritativo; el del teléfono corrobora.',
        },
        { clave: 'doble_evidencia', etiqueta: 'Doble evidencia', tipo: 'booleano', requerido: false, origen: 'parada.evidencia_doble' },
        { clave: 'fotos', etiqueta: 'Fotos', tipo: 'entero', requerido: false, origen: 'parada.fotos' },
        { clave: 'firma', etiqueta: 'Firma del receptor', tipo: 'booleano', requerido: false, origen: 'parada.firmada' },
        {
          clave: 'ambigua', etiqueta: 'Parada ambigua', tipo: 'booleano', requerido: false, origen: 'parada.ambiguo',
          nota: 'Hay otra parada en la misma coordenada y el GPS no las distingue.',
        },
      ],
    },
    {
      clave: 'responsables',
      titulo: 'Responsables',
      campos: [
        { clave: 'chofer', etiqueta: 'Chofer', tipo: 'texto', requerido: false, origen: 'jornada.chofer' },
        { clave: 'vehiculo', etiqueta: 'Vehículo', tipo: 'texto', requerido: false, origen: 'jornada.vehiculo' },
        { clave: 'observaciones', etiqueta: 'Observaciones', tipo: 'texto_largo', requerido: false },
      ],
    },
  ],
};

// ---------------------------------------------------------------------------

const escapar = (s) => s.replace(/\\/g, '\\\\').replace(/'/g, "\\'");

function insertar(def, nombre, nota) {
  // JSON en UNA línea: el runner separa sentencias por ";" a fin de línea.
  const json = JSON.stringify(def);
  if (/;\s*$/m.test(json)) throw new Error('el JSON tiene un ; a fin de línea y rompería el runner');
  return [
    `INSERT INTO formulario_def (tipo, version, nombre, esquema_json, esquema_sha, vigente, nota, creado_utc)`,
    `VALUES ('${def.tipo}', 1, '${escapar(nombre)}', '${escapar(json)}', '', 1, '${escapar(nota)}', UTC_TIMESTAMP())`,
    `ON DUPLICATE KEY UPDATE version = version;`,
  ].join('\n');
}

const sql = `-- Definiciones R23 v1 y R28 v1. GENERADO POR tools/gen_formularios_sql.mjs
--
-- NO EDITAR A MANO, y sobre todo NO EDITAR DESPUES DE APLICADA: una definicion
-- aplicada es la que define los documentos ya emitidos con ella. Para cambiar
-- un formulario se escribe la version siguiente en una migracion nueva.
--
-- El ON DUPLICATE KEY UPDATE version = version es deliberadamente un no-op:
-- volver a correr la migracion NO puede reescribir una definicion existente.
--
-- El contenido sale del dataset real y es el supuesto S4: es el que mas
-- chances tiene de estar equivocado, porque los formularios son de CAMCA. Por
-- eso se versiona desde el dia uno en vez de dejarlo para cuando haga falta.

${insertar(R23, 'Orden de trabajo', 'Version inicial derivada del dataset real. A validar por CAMCA (S4).')}

${insertar(R28, 'Registro de ejecucion', 'Version inicial derivada de parada_ejecucion. A validar por CAMCA (S4).')}

-- La huella se calcula sobre los bytes guardados, del lado del motor, para que
-- no haya un hash escrito a mano que pueda quedar desfasado del contenido.
-- Sirve para detectar que alguien edito una definicion in situ.
UPDATE formulario_def SET esquema_sha = SHA2(esquema_json, 256) WHERE esquema_sha = '';

-- FIN
`;

const destino = join(raiz, 'db', 'migraciones', '0011_formularios_v1.sql');
writeFileSync(destino, sql);

const cuenta = (d) => d.secciones.reduce((a, s) => a + s.campos.length, 0);
console.log(`✔ 0011_formularios_v1.sql — R23 v1 (${cuenta(R23)} campos) · R28 v1 (${cuenta(R28)} campos)`);
