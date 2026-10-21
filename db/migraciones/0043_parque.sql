-- Parque de baños por punto. Fase 6, paso FC.6 (supuesto S39).
--
-- MOVIMIENTOS, NO RENGLONES. Cada entrega y cada retiro es una fila con su día
-- (de Argentina) y cuántos baños suma o saca; el total de un punto un día sale
-- de ellos. Así dos renglones nunca se superponen, una corrección no pisa nada
-- y cada cambio dice quién y cuándo. Los dos extremos cuentan, como en la app
-- de Juli: el baño cuenta el día que se entrega y el día que se retira.
--
--   total del día d = entregas con fecha <= d - retiros con fecha < d
--
-- y nunca se retira lo que no está: al cierre de cada día, las entregas con
-- fecha <= d menos los retiros con fecha <= d no bajan de 0. Lo controla PHP
-- (Parque.php), con la fila del cliente y la del punto bloqueadas;
-- Parque::verificar lo revisa sobre toda la base.
--
-- No se borra nada: lo mal cargado se anula con el motivo, o se corrige
-- (anular y cargar el bueno en una sola transacción: reemplaza_id).
-- El cliente es el del punto (sitio.cliente_id): una fusión que mueve el
-- punto mueve su parque, y deshacerla lo devuelve.
-- uuid: la clave de idempotencia del formulario de la oficina y, en FC.15, la
-- de cada renglón importado de la app de Juli.

CREATE TABLE IF NOT EXISTS parque_movimiento (
  id                BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
  uuid              CHAR(36)          NOT NULL,
  sitio_id          INT UNSIGNED      NOT NULL,
  tipo              ENUM('entrega','retiro') NOT NULL,
  -- Día de Argentina: la entrega cuenta desde ese día, el retiro hasta ese día.
  fecha             DATE              NOT NULL,
  cantidad          SMALLINT UNSIGNED NOT NULL,
  -- Un retiro de baños que quedaron en el lugar sin uso (S39, H30). Hoy resta
  -- como cualquier retiro; queda marcado para cambiar la regla sin adivinar.
  desactivado       TINYINT(1)        NOT NULL DEFAULT 0,
  nota              VARCHAR(255)      NULL,
  origen            ENUM('oficina','importacion') NOT NULL DEFAULT 'oficina',
  estado            ENUM('vigente','anulado') NOT NULL DEFAULT 'vigente',
  -- El movimiento que éste corrigió (quedó anulado en la misma transacción).
  reemplaza_id      BIGINT UNSIGNED   NULL,
  creado_por        INT UNSIGNED      NULL,
  creado_utc        DATETIME          NOT NULL,
  anulado_por       INT UNSIGNED      NULL,
  anulado_utc       DATETIME          NULL,
  motivo_anulacion  VARCHAR(255)      NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_uuid (uuid),
  KEY idx_sitio (sitio_id, estado, fecha),
  CONSTRAINT fk_parque_sitio     FOREIGN KEY (sitio_id) REFERENCES sitio(id),
  CONSTRAINT fk_parque_reemplaza FOREIGN KEY (reemplaza_id) REFERENCES parque_movimiento(id),
  CONSTRAINT ck_parque_cantidad  CHECK (cantidad BETWEEN 1 AND 500),
  CONSTRAINT ck_parque_desactivado CHECK (desactivado = 0 OR tipo = 'retiro'),
  CONSTRAINT ck_parque_anulado   CHECK ((estado = 'vigente' AND anulado_utc IS NULL AND motivo_anulacion IS NULL)
                                     OR (estado = 'anulado' AND anulado_utc IS NOT NULL AND motivo_anulacion IS NOT NULL))
) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- FIN
