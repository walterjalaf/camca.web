-- Lo que el teléfono manda después de que la oficina verificó la parada.
-- Fase 6, paso FC.3.
--
-- Hasta acá un baño o un desagote que llegaba con la parada ya verificada se
-- descartaba: quedaba sólo en evento_sync y no contaba en nada. Un segundo
-- turno que sumaba un desagote a la misma parada lo perdía para la
-- certificación y para el cobro, sin aviso (lo encontró la revisión del plan
-- de la Fase 6). Ahora se guarda con estado 'tardio': no cuenta en la parada,
-- el remito, la certificación, ambiental ni el portal (todo eso filtra
-- 'vigente') hasta que la oficina lo incorpora o lo descarta.
--
-- El valor nuevo va al final del ENUM, como en 0030: los que había no cambian.

ALTER TABLE servicio_unidad
  MODIFY estado ENUM('vigente','anulado','tardio') NOT NULL DEFAULT 'vigente';

-- FIN
