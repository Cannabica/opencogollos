#!/usr/bin/env python3
"""E2E mobile — recorrido de 390×844 por las pantallas del panel.

Mide en cada ruta: status, desborde horizontal del documento, elementos que se salen sin
scroller, errores de JavaScript, tablas sin scroll horizontal interno (`.fi-ta-content`),
elementos de toque menores a 40 px e inputs con letra menor a 16 px (iOS hace zoom).
En el dashboard además mide el peso transferido (< 500 KB).

Los ids de registros (lugar, planta, acción, semilla) se toman de variables de entorno
para no atarse a los datos de una instalación:
  OI_E2E_INDOOR_ID, OI_E2E_PLANT_ID, OI_E2E_ACTION_ID, OI_E2E_SEED_ID
Si una ruta de detalle/edición responde 404 se saltea (los datos de prueba pueden faltar).

Uso:
  python3 tests/e2e/test_mobile_walk.py --base http://localhost:8090 --cookie 'x=y'
"""
from __future__ import annotations

import os
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).parent))

from helpers import (  # noqa: E402
    Resultado, medir_overflow, medir_peso, medir_toque_y_controles, nueva_sesion, parse_args,
)
from playwright.sync_api import sync_playwright  # noqa: E402

INDOOR = os.environ.get("OI_E2E_INDOOR_ID", "10")
PLANTA = os.environ.get("OI_E2E_PLANT_ID", "1")
ACCION = os.environ.get("OI_E2E_ACTION_ID", "1")
SEMILLA = os.environ.get("OI_E2E_SEED_ID", "1")

# (nombre, ruta, necesita sesión, es principal)
RUTAS = [
    ("login", "/tenant/login", False, False),
    ("registro", "/tenant/register", False, False),
    ("recuperar-password", "/tenant/password-reset/request", False, False),
    ("dashboard", "/tenant", True, True),
    ("acciones", "/tenant/actions", True, True),
    ("accion-crear", "/tenant/actions/create", True, True),
    ("accion-editar", f"/tenant/actions/{ACCION}/edit", True, False),
    ("plantas", "/tenant/plants", True, True),
    ("planta-crear", "/tenant/plants/create", True, False),
    ("lugares", "/tenant/indoors", True, True),
    ("lugar-ver", f"/tenant/indoors/{INDOOR}", True, False),
    ("lugar-editar", f"/tenant/indoors/{INDOOR}/edit", True, False),
    ("semillas", "/tenant/seeds", True, False),
    ("semilla-ver", f"/tenant/seeds/{SEMILLA}", True, False),
    ("planes", "/tenant/crop-plans", True, False),
    ("graficos", "/tenant/analitycs", True, False),
    ("notificaciones", "/tenant/notifications", True, True),
    ("mi-grupo", "/tenant/tenant-page", True, False),
    ("cuenta", "/tenant/cuenta", True, False),
    ("cambiar-password", "/tenant/cambiar-password", True, False),
    ("tutorial-bot", "/tenant/tutorials/telegram-bot", True, False),
    ("tutorial-instalar", "/tenant/tutorials/instalar-app", True, False),
]


def main() -> int:
    argumentos = parse_args(__doc__)
    r = Resultado("mobile_walk", argumentos)
    base = argumentos.base.rstrip("/")
    sin_sesion = not argumentos.cookie

    with sync_playwright() as p:
        browser, context, page = nueva_sesion(p, argumentos)
        errores_pagina: list[str] = []
        page.on("pageerror", lambda e: errores_pagina.append(str(e)[:160]))
        filas = []
        for nombre, ruta, necesita_sesion, principal in RUTAS:
            if necesita_sesion and sin_sesion:
                r.skip(f"{nombre}", "sin sesión: pedir --cookie o OI_E2E_COOKIE")
                continue
            errores_pagina.clear()
            try:
                resp = page.goto(f"{base}{ruta}", wait_until="domcontentloaded")
                page.wait_for_timeout(1500)
            except Exception as e:  # noqa: BLE001
                r.check(f"{nombre}: carga la pantalla", False, str(e)[:160])
                continue
            status = resp.status if resp else 0
            errores = list(errores_pagina)
            # Los detalles atados a datos de prueba pueden no existir en otra instalación.
            if status == 404 and not principal:
                r.skip(f"{nombre}", f"la ruta {ruta} respondió 404 (datos de prueba ausentes)")
                continue
            overflow = medir_overflow(page)
            controles = medir_toque_y_controles(page)
            peso = medir_peso(page) if nombre == "dashboard" else None
            fila = {
                "nombre": nombre, "ruta": ruta, "status": status,
                "url_final": page.url.replace(base, ""),
                "overflow": overflow["overflow"],
                "offenders": overflow["offenders"],
                "tablas_con_scroll": [t for t in controles["tablas"] if t["scroll"] > 1],
                "controles_chicos": controles["principales"],
                "controles_informativos": controles["otros"],
                "inputs_chicos": controles["inputsChicos"],
                "errores_js": errores[:3],
                "peso_kb": peso["kb"] if peso else None,
            }
            filas.append(fila)
            r.check(f"{nombre}: status {status} < 400", status < 400, status)
            r.check(f"{nombre}: sin desborde horizontal", overflow["overflow"] <= 0, overflow["overflow"])
            r.check(f"{nombre}: sin elementos fuera de pantalla",
                    not overflow["offenders"], overflow["offenders"])
            r.check(f"{nombre}: sin errores de JavaScript", not errores, errores)
            r.check(f"{nombre}: tablas sin scroll horizontal interno",
                    not fila["tablas_con_scroll"], fila["tablas_con_scroll"])
            if principal:
                r.check(f"{nombre}: controles de toque principales ≥ 40 px",
                        not controles["principales"], controles["principales"][:4])
                r.check(f"{nombre}: inputs con letra ≥ 16 px",
                        not controles["inputsChicos"], controles["inputsChicos"][:4])
            if peso:
                r.check("dashboard: peso < 500 KB a 390×844", peso["kb"] < 500, peso["kb"])
            r.captura(page, nombre, argumentos)
        r.evidencia["rutas"] = filas
        browser.close()

    return r.cerrar()


if __name__ == "__main__":
    sys.exit(main())
