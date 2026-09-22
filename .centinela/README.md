# Centinela de mantenimiento

El pipeline genera aca `MANTENIMIENTO` y lo sube a `/api/` antes de sincronizar,
y lo borra al terminar (con `if: always()`, porque dejarlo puesto deja el sitio
en 503 indefinidamente: es la peor forma de fallar).

Mientras ese archivo existe en el servidor:

- `api/index.php` responde **503 con Retry-After** en vez de 500 por codigo a
  medio subir. La app de campo trata el 503 como "reintentar" y **no toca la
  cola de salida**.
- `api/cli/_cli.php` hace que todos los crons se salteen la corrida. Un cron
  que arranca en medio de un sync FTP puede leer un `.sql` truncado.

El contenido cambia en cada corrida a proposito: FTP-Deploy-Action decide que
subir comparando contra su state file, y con un contenido fijo dejaria de
subirlo a partir del segundo deploy.
