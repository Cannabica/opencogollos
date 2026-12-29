#!/usr/bin/env python3
"""E2E PWA — instalación: tarjeta «Instalá la app», tutorial y flujo de instalación.

Chequea en el dashboard (390×844, con sesión):
  1. La tarjeta «Instalá la app» se ve y ofrece el tutorial «Cómo instalar la app».
  2. «Ahora no» la oculta y la descarta en localStorage (sobrevive a la recarga).
  3. Con el evento beforeinstallprompt (simulado), aparece el botón «Instalar» y al
     tocarlo llama al prompt() nativo; al instalarse (appinstalled) la tarjeta se va.
  4. En modo standalone (app ya instalada) la tarjeta no se muestra.
  5. El CSS que la oculta en standalone está en los estilos servidos y el tutorial
     carga con su contenido.

Uso:
  python3 tests/e2e/test_instalacion.py --base http://localhost:8090 --cookie 'x=y'
"""
from __future__ import annotations

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).parent))

from helpers import Resultado, nueva_sesion, parse_args  # noqa: E402
from playwright.sync_api import sync_playwright  # noqa: E402

TARJETA = "document.querySelector('.carta--instalar')"


def ver_tarjeta(page) -> dict:
    return page.evaluate("""() => {
        const c = document.querySelector('.carta--instalar');
        if (!c) return {existe: false};
        const visibles = (sel) => [...c.querySelectorAll(sel)]
            .filter((e) => e.offsetHeight > 0).map((e) => e.innerText.trim());
        return {
            existe: true,
            visible: c.offsetHeight > 0,
            titulo: (c.querySelector('h3') || {}).innerText || null,
            parrafos: [...c.querySelectorAll('p')].filter((e) => e.offsetHeight > 0).map((e) => e.innerText.trim()),
            botones: visibles('button'),
            linkTutorial: (c.querySelector('a.instalar-link') || {}).getAttribute?.('href') || null,
            descartada: localStorage.getItem('oi_install_card'),
        };
    }""")


def main() -> int:
    argumentos = parse_args(__doc__)
    r = Resultado("instalacion", argumentos)
    base = argumentos.base.rstrip("/")

    if not argumentos.cookie:
        r.skip("instalación", "sin sesión: pedir --cookie o OI_E2E_COOKIE")
        return r.cerrar()

    with sync_playwright() as p:
        browser, context, page = nueva_sesion(p, argumentos)
        page.goto(f"{base}/tenant", wait_until="domcontentloaded")
        page.wait_for_timeout(2500)
        card = ver_tarjeta(page)
        r.evidencia["tarjeta_visible"] = card
        r.check("la tarjeta «Instalá la app» se ve en el dashboard", card.get("visible"), card)
        r.check("la tarjeta trae su título", bool(card.get("titulo")), card.get("titulo"))
        r.check("sin beforeinstallprompt muestra las instrucciones del menú",
                any("menú" in t.lower() for t in card.get("parrafos", [])), card.get("parrafos"))
        r.check("la tarjeta enlaza el tutorial de instalación",
                card.get("linkTutorial") == "/tenant/tutorials/instalar-app", card.get("linkTutorial"))
        r.captura(page, "tarjeta", argumentos)

        # 2. «Ahora no» descarta y se recuerda en localStorage.
        page.locator(".carta--instalar .instalar-cerrar").click()
        page.wait_for_timeout(500)
        tras_cerrar = ver_tarjeta(page)
        r.check("«Ahora no» oculta la tarjeta", not tras_cerrar.get("visible"), tras_cerrar.get("visible"))
        r.check("«Ahora no» la descarta en localStorage",
                tras_cerrar.get("descartada") == "cerrado", tras_cerrar.get("descartada"))
        page.reload(wait_until="domcontentloaded")
        page.wait_for_timeout(2000)
        tras_recarga = ver_tarjeta(page)
        r.check("la tarjeta sigue oculta después de recargar", not tras_recarga.get("visible"), tras_recarga)
        page.evaluate("() => localStorage.removeItem('oi_install_card')")

        # 3. beforeinstallprompt simulado → botón «Instalar» → prompt() → appinstalled.
        page.reload(wait_until="domcontentloaded")
        page.wait_for_timeout(2500)
        page.evaluate("""() => {
            window.__oiPromptLlamado = false;
            const ev = new Event('beforeinstallprompt');
            ev.prompt = () => { window.__oiPromptLlamado = true; };
            ev.userChoice = Promise.resolve({ outcome: 'accepted' });
            window.dispatchEvent(ev);
        }""")
        page.wait_for_timeout(600)
        con_evento = ver_tarjeta(page)
        r.evidencia["con_evento"] = con_evento
        r.check("con beforeinstallprompt aparece el botón «Instalar»",
                any(b.lower().startswith("instalar") for b in con_evento.get("botones", [])),
                con_evento.get("botones"))
        page.locator(".carta--instalar .boton-principal").click()
        page.wait_for_timeout(500)
        r.check("el botón «Instalar» llama al prompt() nativo",
                page.evaluate("() => window.__oiPromptLlamado === true"), None)
        page.evaluate("() => window.dispatchEvent(new Event('appinstalled'))")
        page.wait_for_timeout(600)
        tras_instalar = ver_tarjeta(page)
        r.check("al instalarse la tarjeta se va", not tras_instalar.get("visible"), tras_instalar)
        page.evaluate("() => localStorage.removeItem('oi_install_card')")

        # 1 / 5. El tutorial carga desde el link de la tarjeta, con su contenido.
        page.goto(f"{base}/tenant/tutorials/instalar-app", wait_until="domcontentloaded")
        page.wait_for_timeout(1500)
        tutorial = page.evaluate("""() => ({
            titulo: (document.querySelector('h1') || {}).innerText || null,
            pasos: document.querySelectorAll('.prose li').length,
            svgHero: !!document.querySelector('[style*="aspect-ratio"] svg'),
        })""")
        r.evidencia["tutorial"] = tutorial
        r.check("el tutorial «Cómo instalar la app» carga con su título",
                bool(tutorial["titulo"]) and "instalar" in tutorial["titulo"].lower(), tutorial["titulo"])
        r.check("el tutorial trae pasos numerados", tutorial["pasos"] >= 4, tutorial["pasos"])
        r.captura(page, "tutorial", argumentos)

        # 4 / 5. CSS de standalone presente en los estilos servidos.
        css_standalone = page.evaluate("""() => {
            let encontrado = false;
            for (const hoja of document.styleSheets) {
                let reglas; try { reglas = hoja.cssRules; } catch (e) { continue; }
                for (const regla of reglas) {
                    if ((regla.conditionText || regla.media?.mediaText || '').includes('display-mode: standalone')
                        || (regla.cssText || '').includes('display-mode: standalone')) {
                        encontrado = true; break;
                    }
                }
                if (encontrado) break;
            }
            return encontrado;
        }""")
        r.check("el CSS trae la regla de display-mode: standalone", css_standalone, None)

        # 4. Standalone simulado (matchMedia dice display-mode: standalone) → no se muestra.
        browser.close()
        browser = p.chromium.launch(headless=True, channel="chrome", args=["--no-sandbox"])
        from helpers import TELEFONO, cookie_para  # noqa: E402
        contexto = browser.new_context(**TELEFONO)
        contexto.add_cookies(cookie_para(argumentos))
        contexto.add_init_script("""(() => {
            const original = window.matchMedia.bind(window);
            window.matchMedia = (q) => q.includes('display-mode: standalone')
                ? { matches: true, media: q, addEventListener() {}, removeEventListener() {},
                    addListener() {}, removeListener() {} }
                : original(q);
        })();""")
        pagina = contexto.new_page()
        pagina.goto(f"{base}/tenant", wait_until="domcontentloaded")
        pagina.wait_for_timeout(2500)
        en_standalone = ver_tarjeta(pagina)
        r.evidencia["standalone"] = en_standalone
        r.check("en modo standalone (app instalada) la tarjeta no se muestra",
                not en_standalone.get("visible"), en_standalone)
        browser.close()

    return r.cerrar()


if __name__ == "__main__":
    sys.exit(main())
