"""Utilidades comunes de los e2e de la PWA / panel mobile.

Los e2e corren contra una instalación ya levantada (QA o local) y no dependen de datos de
infraestructura: la URL base va por `--base` o `OI_E2E_BASE`, y la sesión iniciada por
`--cookie 'nombre=valor'` o `OI_E2E_COOKIE` (sin sesión, los chequeos que la necesitan se
saltean con SKIP).

Cada test imprime un JSON por stdout (chequeos + evidencia), deja capturas en
`tests/e2e/out/` (gitignored) y termina con código 1 si algún chequeo dio FAIL.
"""
from __future__ import annotations

import argparse
import json
import os
import sys
from pathlib import Path
from urllib.parse import urlparse

try:
    from playwright.sync_api import sync_playwright
except ImportError:  # pragma: no cover - mensaje claro si falta la dependencia
    print("Falta Playwright: pip install playwright && playwright install chrome", file=sys.stderr)
    raise

# Teléfono emulado: 390×844, Android Pixel 8 con Chrome 131.
TELEFONO = {
    "viewport": {"width": 390, "height": 844},
    "device_scale_factor": 2,
    "is_mobile": True,
    "has_touch": True,
    "locale": "es-AR",
    "user_agent": (
        "Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) "
        "Chrome/131 Mobile Safari/537.36"
    ),
}

# Chrome: todo (incluido loopback) va a un proxy que no responde -> conexión rechazada,
# que es lo que ve el navegador sin señal. `<-loopback>` saca el bypass implícito a
# localhost; el service worker también falla su fetch, así que sirve de verdad sin red.
SIN_RED_ARGS = [
    "--proxy-server=http://127.0.0.1:9",
    "--proxy-bypass-list=<-loopback>",
]

CJS = "() => location.origin"


def parse_args(descripcion: str) -> argparse.Namespace:
    ap = argparse.ArgumentParser(description=descripcion)
    ap.add_argument("--base", default=os.environ.get("OI_E2E_BASE", "http://localhost:8090"),
                    help="URL base de la instalación (default: http://localhost:8090)")
    ap.add_argument("--cookie", default=os.environ.get("OI_E2E_COOKIE", ""),
                    help="cookie de sesión iniciada con formato nombre=valor")
    ap.add_argument("--out", default=os.environ.get("OI_E2E_OUT", str(Path(__file__).parent / "out")),
                    help="directorio de salida para capturas y JSON")
    ap.add_argument("--capturas", action="store_true", help="guardar capturas PNG en --out")
    return ap.parse_args()


def cookie_para(argumentos) -> list[dict] | None:
    """Cookie de Playwright a partir de `nombre=valor` (None si no hay)."""
    if not argumentos.cookie or "=" not in argumentos.cookie:
        return None
    nombre, valor = argumentos.cookie.split("=", 1)
    host = urlparse(argumentos.base).hostname or "localhost"
    return [{"name": nombre, "value": valor, "domain": host, "path": "/"}]


def nueva_sesion(playwright, argumentos, **extra):
    """Devuelve (browser, context, page) con teléfono emulado y sesión si hay cookie."""
    browser = playwright.chromium.launch(headless=True, channel="chrome", args=["--no-sandbox"])
    opciones = {**TELEFONO, **extra}
    context = browser.new_context(**opciones)
    cookies = cookie_para(argumentos)
    if cookies:
        context.add_cookies(cookies)
    page = context.new_page()
    page.set_default_timeout(60000)
    return browser, context, page


class Resultado:
    """Acumula chequeos PASS/FAIL/SKIP y arma la salida JSON."""

    def __init__(self, nombre: str, argumentos):
        self.nombre = nombre
        self.base = argumentos.base
        self.out = Path(argumentos.out)
        self.out.mkdir(parents=True, exist_ok=True)
        self.capturas: list[str] = []
        self.chequeos: list[dict] = []
        self.evidencia: dict = {}

    def check(self, nombre: str, ok: bool, detalle=None):
        self.chequeos.append({"chequeo": nombre, "estado": "PASS" if ok else "FAIL", "detalle": detalle})
        return ok

    def skip(self, nombre: str, motivo: str):
        self.chequeos.append({"chequeo": nombre, "estado": "SKIP", "detalle": motivo})

    def captura(self, page, nombre: str, argumentos):
        if not argumentos.capturas:
            return
        destino = self.out / f"{self.nombre}_{nombre}.png"
        page.screenshot(path=str(destino))
        self.capturas.append(str(destino))

    def fallidos(self) -> list[str]:
        return [c["chequeo"] for c in self.chequeos if c["estado"] == "FAIL"]

    def cerrar(self) -> int:
        salida = {
            "test": self.nombre,
            "base": self.base,
            "ok": not self.fallidos(),
            "chequeos": self.chequeos,
            "evidencia": self.evidencia,
            "capturas": self.capturas,
        }
        texto = json.dumps(salida, ensure_ascii=False, indent=1)
        (self.out / f"{self.nombre}.json").write_text(texto)
        print(texto)
        return 0 if salida["ok"] else 1


def medir_peso(page) -> dict:
    """Peso transferido de la página actual (resource timing) en KB."""
    datos = page.evaluate("""() => {
        const rs = performance.getEntriesByType('resource');
        return {
            recursos: rs.length,
            transferido: rs.reduce((a, r) => a + (r.transferSize || 0), 0)
                + (performance.getEntriesByType('navigation')[0]?.transferSize || 0),
        };
    }""")
    datos["kb"] = round(datos["transferido"] / 1024, 1)
    return datos


def medir_overflow(page) -> dict:
    """Desborde horizontal del documento y elementos que se salen sin scroller propio."""
    return page.evaluate("""() => {
        const vw = document.documentElement.clientWidth;
        const doc = document.documentElement;
        const offenders = [];
        for (const el of document.querySelectorAll('body *')) {
            const r = el.getBoundingClientRect();
            if (r.width === 0 || r.height === 0) continue;
            const st = getComputedStyle(el);
            if (st.position === 'fixed' || st.visibility === 'hidden' || st.display === 'none') continue;
            if (r.right > vw + 2 && r.left < vw) {
                let p = el.parentElement, enScroller = false;
                while (p && p !== document.body) {
                    const ps = getComputedStyle(p);
                    if (['auto', 'scroll', 'hidden'].includes(ps.overflowX) && p.scrollWidth > p.clientWidth + 2) {
                        enScroller = true; break;
                    }
                    p = p.parentElement;
                }
                if (!enScroller) {
                    offenders.push({
                        tag: el.tagName.toLowerCase(),
                        cls: (typeof el.className === 'string' ? el.className : '').slice(0, 70),
                        right: Math.round(r.right),
                        texto: ((el.innerText || el.value || '').trim().slice(0, 60)).replace(/\\s+/g, ' '),
                    });
                }
            }
        }
        const vistos = new Set(); const out = [];
        for (const o of offenders) {
            const k = o.tag + '|' + o.cls + '|' + o.texto;
            if (!vistos.has(k)) { vistos.add(k); out.push(o); }
        }
        return { vw, scrollWidth: doc.scrollWidth, overflow: doc.scrollWidth - vw, offenders: out.slice(0, 6) };
    }""")


def medir_toque_y_controles(page) -> dict:
    """Controles de toque chicos (< 40 px), tablas con scroll interno e inputs < 16 px.

    `principales` son los controles que la entrega mobile compromete a 44 px: botones e
    íconos del panel (topbar, menú, acciones de fila, botones primarios, íconos de tabla).
    `otros` son el resto (enlaces de texto dentro de tarjetas, botones chicos de filtros):
    se informan pero no se exigen, porque un enlace inline no tiene caja de 44 px.
    """
    return page.evaluate("""() => {
        const visible = (el) => {
            const r = el.getBoundingClientRect();
            if (r.width === 0 || r.height === 0) return null;
            const st = getComputedStyle(el);
            if (st.visibility === 'hidden' || st.display === 'none') return null;
            // Fuera del viewport (p. ej. el menú lateral cerrado en el celular)
            if (r.right <= 0 || r.left >= window.innerWidth || r.bottom <= 0) return null;
            return r;
        };
        const principal = (el) => el.matches(
            '.fi-btn, .boton-principal, .fi-link, .fi-icon-btn, .fi-topbar button, .fi-topbar a, '
            + '.fi-sidebar-item-btn, .fi-ta-actions a, .fi-ta-actions button, '
            + '.primeros-pasos-cabeza button, .carta--instalar button, .carta--push button'
        );
        const principales = []; const otros = [];
        for (const el of document.querySelectorAll('a[href], button, [role=button], select')) {
            const r = visible(el);
            if (!r) continue;
            if (r.width >= 40 && r.height >= 40) continue;
            const item = {
                tag: el.tagName.toLowerCase(),
                texto: (el.innerText || el.getAttribute('aria-label') || el.getAttribute('title') || '').trim().slice(0, 40),
                w: Math.round(r.width), h: Math.round(r.height),
            };
            (principal(el) ? principales : otros).push(item);
        }
        const tablas = [...document.querySelectorAll('.fi-ta-content')].map((c) => ({
            scroll: c.scrollWidth - c.clientWidth,
            scrollWidth: c.scrollWidth, clientWidth: c.clientWidth,
        }));
        const inputsChicos = [...document.querySelectorAll('input:not([type=hidden]):not([type=file]), textarea, select')]
            .filter((el) => visible(el) && parseFloat(getComputedStyle(el).fontSize) < 16)
            .map((el) => ({ tag: el.tagName.toLowerCase(), font: getComputedStyle(el).fontSize }));
        return { principales: principales.slice(0, 12), otros: otros.slice(0, 12), tablas, inputsChicos: inputsChicos.slice(0, 8) };
    }""")


UA_NAVEGADOR = "Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131 Safari/537.36"


def pedir(url: str, metodo: str = "GET"):
    """(status, headers, cuerpo bytes) de una URL, con User-Agent de navegador.

    El UA importa: contra un borde con desafío de bot (Cloudflare), un cliente HTTP
    con UA por defecto recibe 403 aunque la página esté bien.
    """
    import urllib.error
    import urllib.request

    req = urllib.request.Request(url, method=metodo, headers={"User-Agent": UA_NAVEGADOR})
    try:
        with urllib.request.urlopen(req, timeout=30) as r:
            return r.status, dict(r.headers), r.read()
    except urllib.error.HTTPError as e:
        return e.code, dict(e.headers), e.read()
