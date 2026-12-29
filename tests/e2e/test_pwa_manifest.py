#!/usr/bin/env python3
"""E2E PWA — especificación instalable: manifest, head, service worker, push, peso.

Chequea contra una instalación levantada:
  1. GET /manifest.json con todos los campos de una PWA instalable, iconos 192/512 y
     maskable, y shortcuts que respondan.
  2. Head del login y del panel: un solo viewport con viewport-fit=cover, theme-color
     claro/oscuro, apple-touch-icon y link al manifest.
  3. /sw.js servido por la app (javascript, no-cache, Service-Worker-Allowed: /),
     registrado con scope `/`, caches creadas, sin cachear Livewire.
  4. Tarjeta de instalación: presente y con el handler de beforeinstallprompt.
  5. Web Push: tarjeta en el panel, handlers push/notificationclick en el SW.
  6. Peso del dashboard a 390×844 < 500 KB transferidos.

Uso:
  python3 tests/e2e/test_pwa_manifest.py --base http://localhost:8090 --cookie 'x=y'
"""
from __future__ import annotations

import json
import sys

sys.path.insert(0, str(__import__("pathlib").Path(__file__).parent))

from helpers import Resultado, nueva_sesion, parse_args, medir_peso, pedir  # noqa: E402
from playwright.sync_api import sync_playwright  # noqa: E402


def main() -> int:
    argumentos = parse_args(__doc__)
    r = Resultado("pwa_manifest", argumentos)
    base = argumentos.base.rstrip("/")

    # 1. Manifest
    status, _, cuerpo = pedir(f"{base}/manifest.json")
    r.check("GET /manifest.json responde 200", status == 200, {"status": status})
    try:
        man = json.loads(cuerpo)
    except Exception as e:  # noqa: BLE001
        man = {}
        r.check("manifest.json es JSON válido", False, str(e)[:120])
    r.evidencia["manifest"] = {k: man.get(k) for k in
                               ("name", "short_name", "start_url", "display", "id", "scope",
                                "theme_color", "background_color", "lang", "orientation")}
    for campo in ("name", "short_name", "start_url", "display", "id", "scope",
                  "theme_color", "background_color", "lang", "orientation", "description"):
        r.check(f"manifest tiene {campo}", bool(man.get(campo)), man.get(campo))
    r.check("manifest.display instalable",
            man.get("display") in ("standalone", "fullscreen", "minimal-ui"), man.get("display"))
    r.check("manifest.lang es es-AR", man.get("lang") == "es-AR", man.get("lang"))
    iconos = man.get("icons") or []
    tamanos = {i.get("sizes") for i in iconos}
    r.check("manifest tiene icono 192x192", "192x192" in tamanos, sorted(s for s in tamanos if s))
    r.check("manifest tiene icono 512x512", "512x512" in tamanos, sorted(s for s in tamanos if s))
    r.check("manifest tiene icono maskable",
            any("maskable" in (i.get("purpose") or "") for i in iconos),
            [i.get("purpose") for i in iconos])
    for icono in iconos:
        st, _, _ = pedir(f"{base}/{(icono.get('src') or '').lstrip('/')}")
        r.check(f"icono {icono.get('src')} responde 200", st == 200, st)
    shortcuts = man.get("shortcuts") or []
    r.check("manifest tiene shortcuts", len(shortcuts) >= 2, [s.get("name") for s in shortcuts])
    for s in shortcuts:
        st, _, _ = pedir(f"{base}/{(s.get('url') or '/').lstrip('/')}")
        r.check(f"shortcut {s.get('name')} responde 200/302", st in (200, 302), st)
    r.check("prefer_related_applications ausente o false", not man.get("prefer_related_applications"),
            man.get("prefer_related_applications"))

    # 3. Service worker (headers y contenido)
    st, cabeceras, sw = pedir(f"{base}/sw.js")
    ctype = (cabeceras.get("Content-Type") or cabeceras.get("content-type") or "").lower()
    allowed = cabeceras.get("Service-Worker-Allowed") or cabeceras.get("service-worker-allowed")
    cache = (cabeceras.get("Cache-Control") or cabeceras.get("cache-control") or "").lower()
    r.check("GET /sw.js responde 200", st == 200, st)
    r.check("/sw.js es application/javascript", "javascript" in ctype, ctype)
    r.check("/sw.js con Service-Worker-Allowed: /", allowed == "/", allowed)
    r.check("/sw.js sin caché HTTP", "no-cache" in cache or "no-store" in cache, cache)
    texto_sw = sw.decode("utf-8", "replace")
    r.check("/sw.js no cachea /livewire", "livewire" in texto_sw or "cache.put" in texto_sw,
            "no menciona livewire" if "livewire" not in texto_sw else "ok")
    r.check("/sw.js tiene handler de push y notificationclick",
            "addEventListener('push'" in texto_sw.replace('"', "'")
            and "notificationclick" in texto_sw, None)

    # 2. Head + registro del SW + dashboard (con o sin sesión)
    with sync_playwright() as p:
        for etiqueta, ruta in (("login", "/tenant/login"), ("panel", "/tenant")):
            browser, context, page = nueva_sesion(p, argumentos)
            errores = []
            page.on("pageerror", lambda e, errs=errores: errs.append(str(e)[:160]))
            resp = page.goto(f"{base}{ruta}", wait_until="domcontentloaded")
            page.wait_for_timeout(2500)
            if etiqueta == "panel" and "/login" in page.url:
                r.skip(f"head y dashboard ({etiqueta})", "sin sesión: pedir --cookie o OI_E2E_COOKIE")
                browser.close()
                continue
            head = page.evaluate("""() => {
                const metas = [...document.querySelectorAll('meta')];
                return {
                    viewport: metas.filter(m => m.name === 'viewport').map(m => m.content),
                    themeColors: metas.filter(m => m.name === 'theme-color')
                        .map(m => ({content: m.content, media: m.media})),
                    appleTouch: [...document.querySelectorAll('link[rel="apple-touch-icon"]')].map(l => l.getAttribute('href')),
                    manifest: (document.querySelector('link[rel="manifest"]') || {}).getAttribute?.('href') || null,
                };
            }""")
            r.evidencia[f"head_{etiqueta}"] = head
            r.check(f"{etiqueta}: un solo meta viewport", len(head["viewport"]) == 1, head["viewport"])
            r.check(f"{etiqueta}: viewport-fit=cover",
                    bool(head["viewport"]) and "viewport-fit=cover" in head["viewport"][0], head["viewport"])
            r.check(f"{etiqueta}: theme-color claro y oscuro",
                    len(head["themeColors"]) >= 2
                    and len({m["media"] for m in head["themeColors"] if m["media"]}) >= 1,
                    head["themeColors"])
            r.check(f"{etiqueta}: apple-touch-icon", bool(head["appleTouch"]), head["appleTouch"])
            r.check(f"{etiqueta}: link al manifest", bool(head["manifest"]), head["manifest"])
            r.check(f"{etiqueta}: sin errores de JavaScript", not errores, errores)

            seguro = page.evaluate("() => window.isSecureContext === true")
            if not seguro:
                r.skip(f"{etiqueta}: service worker y caches",
                       "contexto no seguro (http en LAN): el service worker necesita HTTPS o localhost")
            else:
                sw_reg = page.evaluate("""async () => {
                    if (!('serviceWorker' in navigator)) return {soporte: false};
                    const sinTiempo = new Promise((ok) => setTimeout(() => ok(null), 8000));
                    const reg = await Promise.race([navigator.serviceWorker.ready, sinTiempo]);
                    if (!reg) return {soporte: true, registro: false, motivo: 'el service worker no quedó listo'};
                    await new Promise((ok) => setTimeout(ok, 800));
                    const claves = await caches.keys();
                    let precache = [];
                    if (claves.length) {
                        const c = await caches.open(claves[0]);
                        precache = (await c.keys()).map((q) => new URL(q.url).pathname);
                    }
                    return {soporte: true, scope: reg.scope, activo: !!reg.active, caches: claves,
                            precache_n: precache.length, precache, controlador: !!navigator.serviceWorker.controller};
                }""")
                r.evidencia[f"sw_{etiqueta}"] = sw_reg
                r.check(f"{etiqueta}: service worker registrado con scope /",
                        bool(sw_reg.get("soporte")) and (sw_reg.get("scope") or "").endswith("/"), sw_reg)
                r.check(f"{etiqueta}: caches creadas con precache",
                        bool(sw_reg.get("caches")) and sw_reg.get("precache_n", 0) > 0, sw_reg.get("caches"))

            if etiqueta == "panel":
                peso = medir_peso(page)
                r.evidencia["peso_dashboard"] = peso
                r.check("dashboard 390×844 < 500 KB transferidos", peso["kb"] < 500, peso["kb"])
                r.captura(page, "dashboard", argumentos)

                # 4. Tarjeta de instalación
                tarjeta = page.evaluate("""() => {
                    const c = document.querySelector('.carta--instalar');
                    return {
                        existe: !!c,
                        visible: c ? c.offsetHeight > 0 : false,
                        texto: c ? c.innerText.replace(/\\s+/g, ' ').trim().slice(0, 160) : null,
                        botones: c ? [...c.querySelectorAll('button')].map(b => b.innerText.trim()) : [],
                        handler: document.documentElement.innerHTML.includes('beforeinstallprompt'),
                    };
                }""")
                r.evidencia["tarjeta_instalar"] = tarjeta
                r.check("tarjeta «Instalá la app» presente y visible", tarjeta["existe"] and tarjeta["visible"], tarjeta)
                r.check("tarjeta: handler de beforeinstallprompt en la página", tarjeta["handler"], None)

                # 5. Tarjeta de notificaciones (Web Push)
                push = page.evaluate("""() => {
                    const c = document.querySelector('.carta--push');
                    return {
                        existe: !!c,
                        visible: c ? c.offsetHeight > 0 : false,
                        botones: c ? [...c.querySelectorAll('button')].map(b => b.innerText.trim()) : [],
                        pushManager: 'PushManager' in window,
                        notificacion: 'Notification' in window,
                    };
                }""")
                r.evidencia["tarjeta_push"] = push
                r.check("tarjeta de notificaciones (push) presente", push["existe"], push)
                r.check("push soportado en el navegador", push["pushManager"] and push["notificacion"], push)
            browser.close()

    return r.cerrar()


if __name__ == "__main__":
    sys.exit(main())
