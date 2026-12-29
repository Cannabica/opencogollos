<?php

namespace App\Support\Pwa;

/**
 * Ilustración procedural A — pantalla offline (Fase 2 de la entrega Mobile/PWA).
 *
 * Un brote con dos hojas sobre una línea de tierra, debajo de tres arcos de wifi
 * cortados por una diagonal y unos puntos de señal. Se dibuja con beziers a mano:
 * no usa bitmaps, sale del PHP en cada render y pesa ~2 KB (el SVG se inlinea en
 * la página offline, así que tiene que estar disponible sin red).
 *
 * Es determinística a propósito: el mismo código produce siempre el mismo SVG
 * (sin timestamps, sin random) y se puede testear por igualdad de string.
 */
class OfflineIllustration
{
    public static function svg(): string
    {
        return <<<'SVG'
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 320 220" width="320" height="220" role="img" aria-label="Sin conexión">
  <style>
    .oi-wifi { stroke: #2369B5; }
    .oi-slash { stroke: #64748B; }
    .oi-dot { fill: #2369B5; }
    .oi-spark { fill: #8EBAEE; }
    .oi-ground { stroke: #C2EBD7; }
    .oi-stem { stroke: #52A78C; }
    .oi-leaf { fill: #65CDAF; }
    @media (prefers-color-scheme: dark) {
      .oi-wifi { stroke: #5E9CE6; }
      .oi-slash { stroke: #94A3B8; }
      .oi-dot { fill: #8EBAEE; }
      .oi-spark { fill: #3E80CB; }
      .oi-ground { stroke: #2C5B46; }
      .oi-stem { stroke: #4FB79A; }
      .oi-leaf { fill: #4FB79A; }
    }
  </style>

  <!-- Arcos de wifi cortados -->
  <g fill="none" stroke-width="7" stroke-linecap="round" class="oi-wifi">
    <path d="M140 112 A26 26 0 0 1 180 112" />
    <path d="M124 96 A48 48 0 0 1 196 96" />
    <path d="M108 80 A70 70 0 0 1 212 80" />
  </g>
  <circle cx="160" cy="122" r="7" class="oi-dot" />

  <!-- Diagonal: la señal no llega -->
  <path d="M96 54 L224 148" fill="none" stroke-width="8" stroke-linecap="round" class="oi-slash" />

  <!-- Puntos de señal dispersos -->
  <g class="oi-spark">
    <circle cx="74" cy="118" r="3.5" />
    <circle cx="246" cy="130" r="3" />
    <circle cx="90" cy="156" r="2.5" />
  </g>

  <!-- Tierra y brote -->
  <path d="M56 196 Q160 174 264 196" fill="none" stroke-width="6" stroke-linecap="round" class="oi-ground" />
  <path d="M160 194 C158 176 162 162 160 148" fill="none" stroke-width="5" stroke-linecap="round" class="oi-stem" />
  <path d="M160 168 C140 168 124 156 120 138 C142 136 158 148 160 168 Z" class="oi-leaf" />
  <path d="M160 162 C180 162 196 150 200 132 C178 130 162 142 160 162 Z" class="oi-leaf" />
</svg>
SVG;
    }
}
