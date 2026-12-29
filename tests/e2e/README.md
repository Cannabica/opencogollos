# E2E de la PWA y del panel mobile

Pruebas de navegador (Playwright + Python) que recorren la app como un celular
(390×844, Android con Chrome) contra una instalación levantada. Complementan a PHPUnit:
cubren el ciclo del navegador (service worker, caché, toque, desborde, CSS).

## Requisitos

- Python 3 con Playwright: `pip install playwright` y Chrome instalado (los tests usan
  `channel="chrome"`).
- Una instancia de la app respondiendo (QA o local). Los tests no levantan nada.

## Cómo correr

```bash
# sin sesión: chequeos públicos (manifest, /offline, service worker, login)
scripts/e2e-qa.sh --base http://localhost:8090

# con sesión: además dashboard, tutoriales, instalación y el recorrido de 22 pantallas
scripts/e2e-qa.sh --base http://localhost:8090 --cookie "nombre=valor"

# un solo test y guardando capturas en tests/e2e/out/
scripts/e2e-qa.sh --base http://localhost:8090 --cookie "..." --solo test_instalacion --capturas
```

La cookie de sesión se obtiene del mecanismo que use tu entorno (iniciar sesión en un
navegador, o una sesión sembrada por consola). También se aceptan por entorno:
`OI_E2E_BASE`, `OI_E2E_COOKIE`, `OI_E2E_OUT`.

Los ids de registros que usan varias rutas se configuran por entorno para no atarse a
los datos de una instalación: `OI_E2E_INDOOR_ID`, `OI_E2E_PLANT_ID`,
`OI_E2E_ACTION_ID`, `OI_E2E_SEED_ID`.

## Tests

| archivo | qué cubre |
| --- | --- |
| `test_pwa_manifest.py` | `/manifest.json` completo (campos, iconos 192/512/maskable, shortcuts que responden), head (un viewport con `viewport-fit=cover`, theme-color claro/oscuro, apple-touch-icon, link al manifest), `/sw.js` (headers, scope `/`, caches, handlers de push), tarjeta «Instalá la app», tarjeta de notificaciones y peso del dashboard < 500 KB. |
| `test_pwa_sw_offline.py` | Service worker y **sin conexión de verdad** en tres fases (ver abajo): el panel abre desde la copia guardada con la barra «Sin conexión», una ruta nunca vista cae en la pantalla `/offline` con su ilustración, y al volver la red la barra desaparece. |
| `test_mobile_walk.py` | Recorrido de 22 rutas a 390×844: status, desborde horizontal, elementos fuera de pantalla, tablas sin scroll interno, controles de toque ≥ 40 px, inputs ≥ 16 px y errores de JavaScript. |
| `test_instalacion.py` | Tarjeta «Instalá la app»: visible, «Ahora no» la descarta (localStorage), `beforeinstallprompt` simulado → botón «Instalar» → `prompt()`, `appinstalled` la oculta, en `display-mode: standalone` no se muestra, CSS de standalone y tutorial «Cómo instalar la app». |
| `test_ilustraciones.py` | Las dos ilustraciones procedurales: SVG generado por código, liviano (≤ 8 KB / ≤ 10 KB), determinístico (dos pedidos iguales), accesible (`role="img"` / `aria-hidden`), sin assets externos en `/offline`, sin el placeholder viejo. |

## El «sin red» de verdad (trampa medida)

`context.set_offline(True)` de Playwright **no corta la red del service worker**: un
`fetch` hecho desde la página sigue recibiendo 200. Por eso `test_pwa_sw_offline.py` usa un
perfil de Chrome persistente y tres lanzamientos: uno con red (guarda la pantalla y los
assets en caché), otro con `--proxy-server` apuntando a un puerto que no responde y
`--proxy-bypass-list=<-loopback>` (conexión rechazada, lo mismo que ve el teléfono sin
señal, también para `localhost`), y un tercero normal para verificar la vuelta de la red.

Igual que el usuario final: la copia guardada se refresca al abrir la app con señal, así
que el orden de las fases importa.

## Canal: HTTPS (o localhost), no LAN por HTTP

El service worker (y `caches`) sólo existen en **contexto seguro**: HTTPS o `localhost`.
Contra una URL `http://` en una IP de la red local (p. ej. `http://192.0.2.10:8090`) el
navegador no registra el service worker, así que los chequeos de service worker y de
sin conexión dan **SKIP** con ese motivo (`test_pwa_manifest.py` y
`test_pwa_sw_offline.py`). El resto (manifest, head, instalación, ilustraciones, recorrido
mobile) corre igual en los dos canales.

## Salida

Cada test imprime un JSON (`ok`, `chequeos[]` con PASS/FAIL/SKIP y evidencia) y lo guarda
en `tests/e2e/out/<test>.json`; con `--capturas` deja PNGs en el mismo directorio
(`tests/e2e/out/` está en `.gitignore`). Exit 0 si no hubo FAIL, 1 si falló alguno.
