# Preview y checklist de salida

Paso F1.9. Dos cosas distintas que suelen confundirse:

- **Preview local**: se corre ahora mismo, no necesita a nadie, y es lo que
  usan las pruebas automáticas.
- **Staging en un subdominio**: necesita entrar a hPanel, y eso es el pendiente
  **H1**. No bloquea: todo lo que un staging serviría para verificar está
  cubierto por el preview local más las pruebas.

---

## Preview local

```bash
npm run build       # incluye guard, CSP por página y las aserciones de dist/
npm run preview     # sirve dist/ igual que lo servirá Hostinger
```

Sirve **dist/** y no el árbol de desarrollo, que es la diferencia que importa:
`astro dev` no pasa por `postbuild`, así que no tiene CSP, ni `build.json`, ni
`dist/api/`. Una pantalla que anda en `dev` y se rompe en producción casi
siempre se rompe por algo que sólo existe después del postbuild.

Lo que el preview **no** reproduce, y hay que tenerlo presente:

| No reproduce | Consecuencia | Cómo se cubre |
|---|---|---|
| PHP y MySQL | `/api/` devuelve 503 | Las pruebas de backend levantan su propia base (`prueba_*.php`) |
| El `.htaccess` | No hay cabeceras ni rewrites | La CSP viaja en `<meta>`, así que sí se verifica; las cabeceras del `.htaccess` raíz se verifican con `curl -sI` después de pegarlo |
| El CDN de Hostinger (hcdn) | No hay caché intermedia | Es un punto del preflight (H1) |
| Latencia y 64 kbps | Todo carga instantáneo | El presupuesto de peso del shell lo controla `postbuild` (tope 4 MB) |

## Checklist antes de dar por buena una entrega

Todo esto es ejecutable. Si alguno no está en verde, la entrega no sale.

```bash
npm run guard            # reglas duras R1-R8 + clases sin CSS + diálogos nativos
npm run build            # aserciones de integridad de dist/api
npm run test             # dataset y motor de permanencia
npm run prueba:ui        # 60+ comprobaciones sobre Chromium real
npm run prueba:csp       # recorrida con CSP en enforce, cero violaciones
npm run prueba:todo      # la suite completa, incluidas las de backend
```

Y a ojo, sobre `npm run preview`:

1. **La app abre sin señal.** Modo avión, cerrar la pestaña, volver a abrir
   desde el ícono: tiene que levantar con la marca y las fuentes de CAMCA. Si
   aparece Times New Roman, el precache falló.
2. **La hoja de ruta se ve entera en un teléfono.** 390 px de ancho, sin scroll
   horizontal.
3. **El panel de oficina en un monitor.** Las cuatro pestañas cargan.
4. **Un R28 se imprime.** `?formato=html` desde el panel, Ctrl+P, y la vista
   previa tiene que dar una hoja A4 limpia, sin la navegación del sitio.

## Staging en subdominio (pendiente H1)

Cuando haya acceso a hPanel:

1. Crear el subdominio `staging.camcasoluciones.com.ar` apuntando a
   `/home/uXXXXXXXX/staging/`.
2. Crear una base propia `camca_staging` y su `camca_priv` aparte. **Nunca
   compartir la base con producción**: una migración a medias en staging
   dejaría la producción con el esquema roto.
3. Publicar la rama `deploy` ahí y dejar `main` para producción.
4. `Header always set X-Robots-Tag "noindex, nofollow"` en el subdominio
   entero, y un `robots.txt` con `Disallow: /`. Un staging indexado compite
   con el sitio real en Google.
5. Contraseña de directorio (`.htpasswd`). No alcanza con que nadie lo enlace.

Hasta entonces, la rama de cada fase (`plataforma-fase1`…) cumple la función de
aislar: **nunca se mergea a `main` ni se despliega sin el OK del usuario**.
