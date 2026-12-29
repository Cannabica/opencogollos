#!/usr/bin/env python3
"""E2E PWA — service worker y sin conexión de verdad (tres fases).

Ojo con la trampa medida: `context.set_offline(True)` de Playwright NO corta la red del
service worker (un fetch de la página sigue dando 200), así que el «sin señal» se simula
de verdad con un perfil de Chrome persistente y tres lanzamientos:

  1. con red: se entra al panel y el service worker guarda la pantalla y los assets;
  2. sin red: se relanza con `--proxy-server` a un puerto que no responde (conexión
     rechazada, igual que sin señal). La navegación a una pantalla ya visitada sale de la
     copia guardada y arriba la barra «Sin conexión»; una ruta nunca vista cae en la
     pantalla /offline con su ilustración;
  3. vuelve la red: se relanza normal y la pantalla carga en línea otra vez sin la barra.

Uso:
  python3 tests/e2e/test_pwa_sw_offline.py --base http://localhost:8090 --cookie 'x=y'
"""
from __future__ import annotations

import json
import shutil
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).parent))

from helpers import (  # noqa: E402
    SIN_RED_ARGS, TELEFONO, Resultado, cookie_para, medir_overflow, parse_args,
)
from playwright.sync_api import sync_playwright  # noqa: E402


def perfil_de(argumentos) -> Path:
    perfil = Path(argumentos.out) / "_perfil_sw_offline"
    shutil.rmtree(perfil, ignore_errors=True)
    perfil.mkdir(parents=True, exist_ok=True)
    return perfil


def lanzar(playwright, perfil: Path, sin_red: bool):
    args = ["--no-sandbox"] + (SIN_RED_ARGS if sin_red else [])
    return playwright.chromium.launch_persistent_context(
        str(perfil), channel="chrome", headless=True, args=args, **TELEFONO
    )


def estado_pagina(page) -> dict:
    return page.evaluate("""() => {
        const barra = document.getElementById('oi-sin-conexion');
        const visible = (el) => !!el && el.offsetHeight > 0;
        return {
            path: location.pathname,
            titulo: document.title.slice(0, 60),
            topbar: !!document.querySelector('.fi-topbar'),
            sidebar: !!document.querySelector('.fi-sidebar'),
            barra: visible(barra),
            barraTexto: barra ? barra.innerText.replace(/\\s+/g, ' ').trim() : null,
            svgOffline: [...document.querySelectorAll('svg')].length,
            texto: document.body.innerText.replace(/\\s+/g, ' ').slice(0, 220),
            enlaceRegresar: [...document.querySelectorAll('button, a')].map((e) => e.innerText.trim()).filter(Boolean).slice(0, 6),
        };
    }""")


def main() -> int:
    argumentos = parse_args(__doc__)
    r = Resultado("pwa_sw_offline", argumentos)
    base = argumentos.base.rstrip("/")
    perfil = perfil_de(argumentos)

    with sync_playwright() as p:
        # ---------- Fase 1: con red ----------
        ctx = lanzar(p, perfil, sin_red=False)
        cookies = cookie_para(argumentos)
        if cookies:
            ctx.add_cookies(cookies)
        page = ctx.new_page()
        page.goto(f"{base}/tenant", wait_until="domcontentloaded")
        if "/login" in page.url:
            r.skip("fase 1: sesión iniciada", "sin sesión: pedir --cookie o OI_E2E_COOKIE")
            ctx.close()
            return r.cerrar()
        seguro = page.evaluate("() => window.isSecureContext === true && 'serviceWorker' in navigator")
        if not seguro:
            r.skip("service worker y sin conexión",
                   "contexto no seguro (http en LAN): el service worker necesita HTTPS o localhost")
            ctx.close()
            return r.cerrar()
        listo = page.evaluate("""async () => {
            const sinTiempo = new Promise((ok) => setTimeout(() => ok(false), 10000));
            const reg = await Promise.race([navigator.serviceWorker.ready, sinTiempo]);
            return !!reg;
        }""")
        r.check("fase 1: el service worker queda listo en el celular", bool(listo), listo)
        page.wait_for_timeout(1500)
        page.reload(wait_until="domcontentloaded")
        try:
            page.wait_for_function("() => !!navigator.serviceWorker.controller", timeout=20000)
        except Exception:  # noqa: BLE001
            pass
        page.wait_for_timeout(2500)
        fase1 = page.evaluate("""async () => {
            const claves = await caches.keys();
            const c = claves.length ? await caches.open(claves[0]) : null;
            const rutas = c ? (await c.keys()).map((q) => new URL(q.url).pathname) : [];
            return {controlador: !!navigator.serviceWorker.controller, caches: claves,
                    precache_n: rutas.length, precache: rutas.includes('/tenant'), rutas: rutas.slice(0, 30)};
        }""")
        r.evidencia["fase1"] = fase1
        r.check("fase 1: service worker controlando la página", fase1["controlador"], fase1["caches"])
        r.check("fase 1: la pantalla del panel quedó guardada en caché", fase1["precache"], fase1["precache_n"])
        r.captura(page, "1_con_red", argumentos)
        ctx.close()

        # ---------- Fase 2: sin red ----------
        ctx = lanzar(p, perfil, sin_red=True)
        page = ctx.new_page()
        errores = []
        page.on("pageerror", lambda e: errores.append(str(e)[:160]))
        page.goto(f"{base}/tenant", wait_until="domcontentloaded")
        page.wait_for_timeout(2500)
        cacheada = estado_pagina(page)
        llamada = page.evaluate("""async () => {
            try { const r = await fetch('/__e2e_sin_red__' + Date.now(), {cache: 'no-store'}); return 'status ' + r.status; }
            catch (e) { return 'error'; }
        }""")
        overflow = medir_overflow(page)
        r.evidencia["fase2_dashboard_cacheado"] = {**cacheada, "fetch": llamada, "overflow": overflow["overflow"]}
        r.check("fase 2: sin red no hay red de verdad (fetch falla)", llamada == "error", llamada)
        r.check("fase 2: el panel abre desde la copia guardada (cabecera y menú)",
                cacheada["topbar"] and cacheada["sidebar"], cacheada)
        r.check("fase 2: arriba la barra «Sin conexión»", cacheada["barra"], cacheada["barraTexto"])
        r.check("fase 2: la barra dice que espera reconexión",
                "reconexión" in (cacheada["barraTexto"] or ""), cacheada["barraTexto"])
        r.check("fase 2: sin desborde lateral del dashboard cacheado",
                overflow["overflow"] <= 0, overflow)
        r.captura(page, "2_dashboard_sin_red", argumentos)

        # Ruta nunca visitada: cae en la pantalla /offline con su ilustración.
        page.goto(f"{base}/tenant/ruta-que-no-esta-en-cache", wait_until="domcontentloaded")
        page.wait_for_timeout(1200)
        pantalla = estado_pagina(page)
        r.evidencia["fase2_pantalla_offline"] = pantalla
        r.check("fase 2: ruta no cacheada cae en la pantalla sin conexión",
                "conexión" in pantalla["texto"].lower() and "reintentar" in pantalla["texto"].lower(),
                pantalla["texto"])
        r.check("fase 2: la pantalla sin conexión trae su ilustración SVG",
                pantalla["svgOffline"] >= 1, pantalla["svgOffline"])
        r.check("fase 2: sin errores de JavaScript sin red", not errores, errores)
        r.captura(page, "3_pantalla_offline", argumentos)

        page.goto(f"{base}/offline", wait_until="domcontentloaded")
        page.wait_for_timeout(800)
        directa = estado_pagina(page)
        r.check("fase 2: /offline se sirve sin red", "reintentar" in directa["texto"].lower(), directa["texto"][:120])
        ctx.close()

        # ---------- Fase 3: vuelve la red ----------
        ctx = lanzar(p, perfil, sin_red=False)
        page = ctx.new_page()
        page.goto(f"{base}/tenant", wait_until="domcontentloaded")
        page.wait_for_timeout(2500)
        online = estado_pagina(page)
        r.evidencia["fase3"] = online
        r.check("fase 3: vuelve a cargar en línea con el marco del panel",
                online["topbar"] and online["sidebar"], online["titulo"])
        r.check("fase 3: la barra «Sin conexión» ya no está", not online["barra"], online["barra"])
        r.captura(page, "4_vuelve_red", argumentos)
        ctx.close()

    shutil.rmtree(perfil, ignore_errors=True)
    return r.cerrar()


if __name__ == "__main__":
    sys.exit(main())
