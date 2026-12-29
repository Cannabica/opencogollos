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
 */
class TutorialCover
{
    /** Paleta de marca: verdes del panel + los dos azules. */
    private const PALETTE = ['#65CDAF', '#2369B5', '#8EBAEE', '#52A78C'];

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
            $color = self::PALETTE[($i + $rand(0, 3)) % 4];

            $bases .= sprintf(
                '<path d="M%d %d L%d %d" class="tc-stem" />',
                $x, $groundY, $x, $groundY - $alto,
            );
            $hojas .= sprintf(
                '<g transform="translate(%d %d) rotate(%d) scale(%.2f)"><path d="M0 0 C-13 -11 -14 -32 0 -46 C14 -32 13 -11 0 0 Z" fill="%s" class="tc-leaf" /></g>',
                $x, $groundY - $alto, $rot, $escala, $color,
            );
        }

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
  </style>
  <rect x="0" y="0" width="320" height="180" rx="14" class="tc-bg" />
  {$sun}
  <path d="{$ground}" fill="none" stroke-width="6" stroke-linecap="round" class="tc-ground" />
  <g fill="none" stroke-width="4" stroke-linecap="round">{$bases}</g>
  {$hojas}
</svg>
SVG;
    }
}
