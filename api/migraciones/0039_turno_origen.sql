-- De donde salio un turno. Fase 5, paso FJ.15.
--
-- Los turnos importados de la app de Juli (cli/importar_juli.php) no tienen
-- hora de fin: esa app nunca la guardo en su base. ck_turno_cierre exige que
-- un turno cerrado la tenga, y esa regla se queda: para los importados el fin
-- es la hora del ultimo punto registrado, y esta columna deja que el informe
-- y el panel lo digan, en vez de presentarla como la hora en que termino.
ALTER TABLE turno
  ADD COLUMN origen ENUM('telefono','juli') NOT NULL DEFAULT 'telefono' AFTER estado;

-- FIN
