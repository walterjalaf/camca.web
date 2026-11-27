# CAMCA — plataforma

El desarrollo sigue `docs/PLAN-MAESTRO.md`. Leerlo antes de trabajar y respetar su protocolo de
ejecución continua (§1): al cerrar un paso se actualiza la tabla de avance (§7) y se pasa al
siguiente sin frenar; una decisión del cliente que falta se resuelve con el supuesto por defecto
(§6) y se anota en `docs/SUPUESTOS.md`. Nunca merge a `main` ni deploy sin OK del usuario. Un push a la rama `plataforma` **es un deploy a
producción** (workflow `publicar.yml`): pedir OK antes de cada uno.

Prioridad actual: **hito 30 % (210 h) = Fase 1 bloque A completo (F1.1–F1.10)**.
