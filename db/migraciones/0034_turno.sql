-- Turnos mañana, tarde y noche. Fase 5, paso FJ.5.
--
-- En Los Azules el trabajo se cuenta por turno: la app de Juli lo pedia al
-- empezar, y el PDF que se manda por WhatsApp es de un turno. El turno es un
-- tramo de una jornada de campaña (supuesto S20) con su propio chofer: la
-- cuadrilla puede rotar entre la mañana y la tarde.
--
-- El uuid lo genera el telefono al abrir el turno, sin señal: es la clave con
-- la que despues se le cuelgan los servicios (FJ.6), el odometro (FJ.8) y el
-- combustible (FJ.9). Un turno es unico por jornada: dos «mañana» el mismo
-- dia en el mismo camion son un error, y se rechaza con motivo.
CREATE TABLE IF NOT EXISTS turno (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  uuid            CHAR(36)     NOT NULL,
  jornada_id      BIGINT UNSIGNED NOT NULL,
  turno           ENUM('manana','tarde','noche') NOT NULL,
  chofer_id       INT UNSIGNED NOT NULL,
  vehiculo_id     INT UNSIGNED NULL,
  estado          ENUM('abierto','cerrado') NOT NULL DEFAULT 'abierto',
  inicio_utc      DATETIME     NOT NULL,
  fin_utc         DATETIME     NULL,
  ultimo_del_dia  TINYINT(1)   NOT NULL DEFAULT 0,
  dispositivo_id  INT UNSIGNED NULL,
  creado_utc      DATETIME     NOT NULL,
  actualizado_utc DATETIME     NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_uuid (uuid),
  UNIQUE KEY uq_jornada_turno (jornada_id, turno),
  KEY idx_chofer (chofer_id, inicio_utc),
  CONSTRAINT fk_turno_jornada  FOREIGN KEY (jornada_id)  REFERENCES jornada(id),
  CONSTRAINT fk_turno_chofer   FOREIGN KEY (chofer_id)   REFERENCES usuario(id),
  CONSTRAINT fk_turno_vehiculo FOREIGN KEY (vehiculo_id) REFERENCES vehiculo(id),
  CONSTRAINT ck_turno_cierre   CHECK ((estado = 'cerrado') = (fin_utc IS NOT NULL)),
  CONSTRAINT ck_turno_orden    CHECK (fin_utc IS NULL OR fin_utc >= inicio_utc)
) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- FIN
