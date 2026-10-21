-- Un punto agregado en el campo se identifica por su uuid. Revision de la
-- Fase 5.
--
-- El telefono numeraba el punto que agregaba como el siguiente de los que
-- conocia. Dos telefonos de la misma cuadrilla sin senial (el turno manana y
-- el turno tarde) elegian el mismo numero para dos puntos distintos: el
-- segundo se tomaba por un reenvio del primero y sus banios quedaban colgados
-- del punto del otro. Ahora cada punto agregado trae su uuid, el servidor le
-- asigna el numero (el que pidio el telefono si esta libre, si no el
-- siguiente) y todo lo que el telefono manda de ese punto se resuelve por el
-- uuid, no por el numero.
ALTER TABLE parada_ejecucion
  ADD COLUMN agregada_uuid CHAR(36) NULL AFTER agregada,
  ADD UNIQUE KEY uq_agregada_uuid (agregada_uuid);

-- FIN
