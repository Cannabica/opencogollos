<?php

namespace App\Support\Pwa;

/**
 * Ilustración procedural B — portada de tutoriales (Fase 2 de la entrega Mobile/PWA).
 *
 * Reemplaza al `placeholder.png` (491 KB, duplicaba una captura) cuando un tutorial
 * no tiene imagen propia: un cantero de hojas sobre una línea de tierra, con la
 * posición, la inclinación y el tamaño de cada hoja derivados del slug.
 *
 * - Determinística: el mismo slug da exactamente el mismo SVG (test por igualdad).
 * - Distinta por tutorial: slugs distintos mueven hojas, sol y colores (test).
 * - Liviana: ~1,5 KB inlineada, sin assets externos, `aria-hidden` (es decorativa:
 *   el título de la página ya dice de qué se trata).
 * - `icon($slug)` es la versión cuadrada y simplificada (una hoja grande, trazos
 *   gruesos) para la miniatura de 36 px de la tarjeta de «Primeros pasos»: la escena
 *   ancha, recortada al centro, se veía como líneas finitas.
 */
class TutorialCover
{
    /**
     * Paleta de marca en dos variantes: en claro las hojas van más oscuras para
     * contrastar con el fondo (#F2F7FC) y en oscuro más luminosas sobre #111827.
     * Se eligen por clase (`tc-leaf-N`) para que el tema lo resuelva el CSS con
     * `prefers-color-scheme`, sin duplicar la escena.
     */
    private const PALETA_CLARA = ['#2E9E7E', '#2369B5', '#3F7FC0', '#1E7A63'];

    private const PALETA_OSCURA = ['#65CDAF', '#5E9CE6', '#8EBAEE', '#52A78C'];

    /** Reglas de las hojas para los dos temas (va dentro del <style> del SVG). */
    private static function reglasHojas(): string
    {
        $claro = '';
        $oscuro = '';
        foreach (self::PALETA_CLARA as $i => $color) {
            $claro .= sprintf("\n    .tc-leaf-%d { fill: %s; }", $i, $color);
        }
        foreach (self::PALETA_OSCURA as $i => $color) {
            $oscuro .= sprintf("\n      .tc-leaf-%d { fill: %s; }", $i, $color);
        }

        return $claro . "\n    @media (prefers-color-scheme: dark) {" . $oscuro . "\n    }";
    }

    public static function svg(string $slug): string
    {
        $seed = crc32($slug);

        // LCG mínimo: barato, reproducible y suficiente para variar la escena.
        $rand = static function (int $min, int $max) use (&$seed): int {
            $seed = ($seed * 1103515245 + 12345) & 0x7FFFFFFF;

            return $min + (($seed >> 7) % ($max - $min + 1));
        };

        $groundY = 150;
        $ground = sprintf('M0 %d Q160 %d 320 %d', $groundY, $groundY - $rand(10, 18), $groundY);

        // El sol de fondo varía de lugar y tamaño entre tutoriales.
        $sunX = $rand(228, 282);
        $sunY = $rand(30, 54);
        $sunR = $rand(16, 26);
        $sun = sprintf('<circle cx="%d" cy="%d" r="%d" class="tc-sun" />', $sunX, $sunY, $sunR);

        $hojas = '';
        $bases = '';
        for ($i = 0; $i < 4; $i++) {
            $x = 46 + $i * 74 + $rand(-12, 12);
            $alto = $rand(12, 26);
            $rot = $rand(-30, 30);
            $escala = $rand(78, 124) / 100;
            $icolor = ($i + $rand(0, 3)) % 4;

            $bases .= sprintf(
                '<path d="M%d %d L%d %d" class="tc-stem" />',
                $x, $groundY, $x, $groundY - $alto,
            );
            $hojas .= sprintf(
                '<g transform="translate(%d %d) rotate(%d) scale(%.2f)"><path d="M0 0 C-13 -11 -14 -32 0 -46 C14 -32 13 -11 0 0 Z" class="tc-leaf tc-leaf-%d" /></g>',
                $x, $groundY - $alto, $rot, $escala, $icolor,
            );
        }

        $reglasHojas = self::reglasHojas();

        return <<<SVG
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 320 180" width="320" height="180" aria-hidden="true" focusable="false">
  <style>
    .tc-bg { fill: #F2F7FC; }
    .tc-sun { fill: #BBD5F4; }
    .tc-ground { stroke: #C2EBD7; }
    .tc-stem { stroke: #52A78C; }
    @media (prefers-color-scheme: dark) {
      .tc-bg { fill: #111827; }
      .tc-sun { fill: #1E3A5F; }
      .tc-ground { stroke: #2C5B46; }
      .tc-stem { stroke: #4FB79A; }
    }
    {$reglasHojas}
  </style>
  <rect x="0" y="0" width="320" height="180" rx="14" class="tc-bg" />
  {$sun}
  <path d="{$ground}" fill="none" stroke-width="6" stroke-linecap="round" class="tc-ground" />
  <g fill="none" stroke-width="4" stroke-linecap="round">{$bases}</g>
  {$hojas}
</svg>
SVG;
    }

    /**
     * Versión cuadrada y simplificada para la miniatura de 36 px de la tarjeta de
     * «Primeros pasos»: una hoja grande, el sol y la línea de tierra, con trazos
     * proporcionalmente más gruesos que en la portada ancha para que se lea a ese tamaño.
     * Lo que varía con el slug es el color de la hoja, el lado, la inclinación, el sol y
     * la curvatura de la tierra (misma familia visual que la portada, otro encuadre).
     */
    public static function icon(string $slug): string
    {
        $seed = crc32('icono|' . $slug);
        $rand = static function (int $min, int $max) use (&$seed): int {
            $seed = ($seed * 1103515245 + 12345) & 0x7FFFFFFF;

            return $min + (($seed >> 7) % ($max - $min + 1));
        };

        $icolor = $rand(0, 3);
        $lado = $rand(0, 1) === 0 ? -1 : 1;
        $x = 32 + $lado * $rand(3, 8);
        $rot = $lado * $rand(6, 20);
        $escala = $rand(62, 74) / 100;
        $sunX = $lado === 1 ? $rand(10, 18) : $rand(46, 54);
        $sunY = $rand(10, 18);
        $tierra = $rand(44, 48);
        $reglasHojas = self::reglasHojas();

        return <<<SVG
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64" width="64" height="64" aria-hidden="true" focusable="false">
  <style>
    .tc-bg { fill: #F2F7FC; }
    .tc-sun { fill: #BBD5F4; }
    .tc-ground { stroke: #C2EBD7; }
    @media (prefers-color-scheme: dark) {
      .tc-bg { fill: #111827; }
      .tc-sun { fill: #1E3A5F; }
      .tc-ground { stroke: #2C5B46; }
    }
    {$reglasHojas}
  </style>
  <rect x="0" y="0" width="64" height="64" rx="12" class="tc-bg" />
  <circle cx="{$sunX}" cy="{$sunY}" r="7" class="tc-sun" />
  <path d="M4 {$tierra} Q32 {$tierra} 60 {$tierra}" fill="none" stroke-width="3" stroke-linecap="round" class="tc-ground" />
  <g transform="translate({$x} {$tierra}) rotate({$rot}) scale({$escala})">
    <path d="M0 0 C-13 -11 -14 -32 0 -46 C14 -32 13 -11 0 0 Z" class="tc-leaf tc-leaf-{$icolor}" />
  </g>
</svg>
SVG;
    }
}
