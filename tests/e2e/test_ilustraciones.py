#!/usr/bin/env python3
"""E2E — ilustraciones procedurales (pantalla offline y portada de tutorial).

Chequea que las dos ilustraciones sean SVG generado por código, liviano y determinístico:
  A. Pantalla sin conexión (`/offline`, sin sesión): trae un SVG con role="img" y
     aria-label, pesa menos de 8 KB, dos pedidos devuelven exactamente lo mismo y la
     página no referencia assets externos (se ve sin red).
  B. Portada procedural del tutorial sin imagen propia (`/tenant/tutorials/instalar-app`,
     con sesión): el hero es un SVG (no una <img>), aria-hidden, menos de 10 KB, idéntico
     entre dos cargas, y no queda ninguna referencia al placeholder viejo.

Uso:
  python3 tests/e2e/test_ilustraciones.py --base http://localhost:8090 --cookie 'x=y'
"""
from __future__ import annotations

import re
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).parent))

from helpers import Resultado, nueva_sesion, parse_args, pedir as pedir_http  # noqa: E402
from playwright.sync_api import sync_playwright  # noqa: E402

SVG_RE = re.compile(r"<svg\b.*?</svg>", re.S)


def pedir(url: str) -> tuple[int, str]:
    status, _, cuerpo = pedir_http(url)
    return status, cuerpo.decode("utf-8", "replace")


def svgs(html: str) -> list[str]:
    return [m.group(0) for m in SVG_RE.finditer(html)]


def sin_cdn(html: str) -> str:
    """Saca el script que agrega un CDN/borde con desafío de bot: trae un id por pedido
    y no es parte de la página (si no, cualquier comparación de HTML daría distinto)."""
    return re.sub(r"<script>(?:(?!</script>).)*__CF\$cv\$params.*?</script>", "", html, flags=re.S)


def main() -> int:
    argumentos = parse_args(__doc__)
    r = Resultado("ilustraciones", argumentos)
    base = argumentos.base.rstrip("/")

    # A. Pantalla sin conexión
    st1, html1 = pedir(f"{base}/offline")
    st2, html2 = pedir(f"{base}/offline")
    r.check("GET /offline responde 200", st1 == 200, st1)
    lista = svgs(html1)
    r.check("la pantalla offline trae una ilustración SVG", len(lista) >= 1, len(lista))
    if lista:
        svg = lista[0]
        r.evidencia["offline_svg"] = {"bytes": len(svg.encode()), "inicio": svg[:160]}
        r.check("la ilustración offline pesa menos de 8 KB", len(svg.encode()) <= 8192, len(svg.encode()))
        r.check("la ilustración offline es accesible (role=img + aria-label)",
                'role="img"' in svg and "aria-label" in svg, svg[:120])
        r.check("la pantalla offline es determinística (dos pedidos iguales)",
                sin_cdn(html1) == sin_cdn(html2),
                None if sin_cdn(html1) == sin_cdn(html2) else "el HTML cambió entre pedidos")
    externos = re.findall(r'(?:src|href)="([^"]+)"', html1)
    externos = [u for u in externos if u.startswith(("http", "//", "/build", "/js", "/css"))]
    r.check("la pantalla offline no pide assets externos (se ve sin red)", not externos, externos[:5])
    r.check("la pantalla offline invita a reintentar", "reintentar" in html1.lower(), None)

    # B. Portada procedural del tutorial
    if not argumentos.cookie:
        r.skip("portada procedural del tutorial", "sin sesión: pedir --cookie o OI_E2E_COOKIE")
        return r.cerrar()

    with sync_playwright() as p:
        browser, context, page = nueva_sesion(p, argumentos)
        htmls = []
        for _ in range(2):
            page.goto(f"{base}/tenant/tutorials/instalar-app", wait_until="domcontentloaded")
            page.wait_for_timeout(800)
            htmls.append(page.content())
        hero = page.evaluate("""() => {
            const caja = document.querySelector('[style*="aspect-ratio"]');
            if (!caja) return null;
            const svg = caja.querySelector('svg');
            const img = caja.querySelector('img');
            return {
                haySvg: !!svg,
                hayImg: !!img,
                ariaHidden: svg ? svg.getAttribute('aria-hidden') : null,
                viewBox: svg ? svg.getAttribute('viewBox') : null,
                bytes: svg ? svg.outerHTML.length : null,
            };
        }""")
        r.evidencia["hero_tutorial"] = hero
        r.check("el hero del tutorial es un SVG procedural (no una imagen)",
                bool(hero and hero["haySvg"] and not hero["hayImg"]), hero)
        if hero and hero["haySvg"]:
            r.check("la portada procedural pesa menos de 10 KB", hero["bytes"] <= 10240, hero["bytes"])
            r.check("la portada procedural está marcada aria-hidden", hero["ariaHidden"] == "true", hero["ariaHidden"])
            r.check("la portada tiene proporción 2:1 (viewBox 320×180)",
                    hero["viewBox"] == "0 0 320 180", hero["viewBox"])
            svg_b = svgs(htmls[0])
            hero_svg = next((s for s in svg_b if 'viewBox="0 0 320 180"' in s), None)
            r.check("la portada procedural es determinística (dos cargas iguales)",
                    hero_svg is not None and hero_svg in htmls[1], None if hero_svg else "no se encontró el SVG")
            r.check("el SVG offline y el de la portada son distintos",
                    bool(lista) and hero_svg is not None and lista[0] != hero_svg, None)
        html_unido = htmls[0] + htmls[1]
        r.check("ya no se referencia el placeholder viejo", "placeholder.png" not in html_unido, None)
        r.check("el tutorial muestra su contenido", page.locator(".prose li").count() >= 4,
                page.locator(".prose li").count())
        r.captura(page, "portada_tutorial", argumentos)
        browser.close()

    return r.cerrar()


if __name__ == "__main__":
    sys.exit(main())
