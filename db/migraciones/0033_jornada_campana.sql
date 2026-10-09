-- Las campañas generan su jornada. Fase 5, paso FJ.4.
--
-- Una campaña (F3.7: Los Azules, varios dias en altura con su cuadrilla, su
-- camioneta y sus baños reservados) creaba una asignacion por dia pero NINGUNA
-- jornada: el chofer no tenia hoja de ruta, no habia donde cargar lo hecho, y
-- de ahi no salia R28, remito ni certificacion. Ahora cada dia de la campaña
-- tiene su jornada, igual que cada dia de una ruta semanal.
--
-- Una jornada es de una ruta O de una campaña, nunca de las dos ni de
-- ninguna. La de campaña es unica por dia; la de ruta ya lo era por
-- (fecha, ruta_id), y con ruta_id NULL esa clave no estorba.
ALTER TABLE jornada MODIFY ruta_id INT UNSIGNED NULL;

ALTER TABLE jornada
  ADD COLUMN campana_id INT UNSIGNED NULL AFTER ruta_id,
  ADD UNIQUE KEY uq_fecha_campana (fecha, campana_id),
  ADD CONSTRAINT fk_jor_campana FOREIGN KEY (campana_id) REFERENCES campana(id),
  ADD CONSTRAINT ck_jor_origen CHECK ((ruta_id IS NULL) <> (campana_id IS NULL));

-- FIN
