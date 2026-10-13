-- Certificacion mensual por cliente. Fase 5, paso FJ.12.
--
-- Reemplaza la hoja «CERTIFICACION LOS AZULES» del REG 28: el respaldo
-- MENSUAL con el que CAMCA certifica ante el cliente. Resume por punto de
-- servicio las limpiezas y los desagotes, lista cada servicio con su remito,
-- su disposicion final y el operador, dice lo que falta y lleva las firmas de
-- las dos partes.
--
-- Se congela al emitir, como el remito: datos_json con su huella. Corregir una
-- jornada despues no cambia una certificacion emitida; para que diga otra cosa
-- se anula y se emite otra, con otro numero.
--
-- Es un documento y no un paso del circuito (supuesto S32): no mueve los
-- trabajos a «certificado», que pide la conformidad firmada de cada visita.

CREATE TABLE IF NOT EXISTS certificacion_mensual (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  numero          VARCHAR(30)  NOT NULL,
  numero_seq      INT UNSIGNED NOT NULL,
  serie           VARCHAR(10)  NOT NULL DEFAULT 'A',
  estado          ENUM('emitida','anulada') NOT NULL DEFAULT 'emitida',
  cliente_id      INT UNSIGNED NOT NULL,
  -- El mes certificado, como 2026-09.
  periodo         CHAR(7)      NOT NULL,
  -- Los totales tambien van adentro de datos_json; aca, para listar sin abrirlo.
  limpiezas       INT UNSIGNED NOT NULL,
  desagotes       INT UNSIGNED NOT NULL,

  datos_json      MEDIUMTEXT   NOT NULL,
  datos_sha       CHAR(64)     NOT NULL,
  emisor_json     TEXT         NOT NULL,

  emitido_utc     DATETIME     NOT NULL,
  emitido_por     INT UNSIGNED NULL,
  anulado_utc     DATETIME     NULL,
  anulado_por     INT UNSIGNED NULL,
  anulado_motivo  VARCHAR(255) NULL,

  -- Una sola certificacion viva por cliente y mes. PHP lo pone al emitir y lo
  -- vuelve a NULL al anular, como remito.unico_activo.
  unico_activo    VARCHAR(40)  NULL,
  creado_utc      DATETIME     NOT NULL,

  PRIMARY KEY (id),
  UNIQUE KEY uq_numero (serie, numero_seq),
  UNIQUE KEY uq_numero_txt (numero),
  UNIQUE KEY uq_activo (unico_activo),
  KEY idx_cliente (cliente_id, periodo),
  CONSTRAINT fk_cm_cliente FOREIGN KEY (cliente_id)  REFERENCES cliente(id),
  CONSTRAINT fk_cm_emisor  FOREIGN KEY (emitido_por) REFERENCES usuario(id),
  CONSTRAINT fk_cm_anula   FOREIGN KEY (anulado_por) REFERENCES usuario(id),
  CONSTRAINT ck_cm_periodo CHECK (periodo REGEXP '^[0-9]{4}-(0[1-9]|1[0-2])$'),
  CONSTRAINT ck_cm_activo  CHECK ((estado = 'emitida') = (unico_activo IS NOT NULL))
) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- La serie se crea aca y no en la primera emision (ver 0013 y 0015).
INSERT INTO numerador (tipo, serie, ultimo, actualizado_utc)
VALUES ('CERT', 'A', 0, UTC_TIMESTAMP())
ON DUPLICATE KEY UPDATE tipo = tipo;

-- FIN
