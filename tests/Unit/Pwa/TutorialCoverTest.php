<?php

namespace Tests\Unit\Pwa;

use App\Support\Pwa\TutorialCover;
use PHPUnit\Framework\TestCase;

class TutorialCoverTest extends TestCase
{
    public function test_el_mismo_slug_da_exactamente_el_mismo_svg(): void
    {
        $this->assertSame(TutorialCover::svg('telegram-bot'), TutorialCover::svg('telegram-bot'));
        $this->assertSame(TutorialCover::svg('instalar-app'), TutorialCover::svg('instalar-app'));
    }

    public function test_slugs_distintos_dan_portadas_distintas(): void
    {
        $slugs = ['telegram-bot', 'instalar-app', 'primeros-pasos', 'cosecha', 'plagas'];
        $svgs = array_map([TutorialCover::class, 'svg'], $slugs);

        $this->assertCount(count($slugs), array_unique($svgs), 'Dos tutoriales distintos no pueden tener la misma portada');
    }

    public function test_es_un_svg_chico_decorativo_y_autonomo(): void
    {
        $svg = TutorialCover::svg('telegram-bot');

        $this->assertLessThan(10 * 1024, strlen($svg), 'La portada procedural tiene que pesar menos de 10 KB');
        $this->assertStringStartsWith('<svg', $svg);
        $this->assertStringContainsString('xmlns="http://www.w3.org/2000/svg"', $svg);
        $this->assertStringContainsString('aria-hidden="true"', $svg);
        $this->assertStringContainsString('prefers-color-scheme: dark', $svg);

        $this->assertStringNotContainsString('<script', $svg);
        $this->assertStringNotContainsString('<image', $svg);
        $this->assertStringNotContainsString('href=', $svg);
    }

    public function test_la_miniatura_cuadrada_es_chica_y_decorativa(): void
    {
        $icono = TutorialCover::icon('instalar-app');

        $this->assertStringStartsWith('<svg', $icono);
        $this->assertStringContainsString('viewBox="0 0 64 64"', $icono);
        $this->assertStringContainsString('aria-hidden="true"', $icono);
        $this->assertStringContainsString('prefers-color-scheme: dark', $icono);
        $this->assertLessThan(4 * 1024, strlen($icono));
        $this->assertStringNotContainsString('<script', $icono);
        $this->assertStringNotContainsString('<image', $icono);
        $this->assertStringNotContainsString('href=', $icono);
    }

    public function test_la_miniatura_es_determinista_y_distinta_por_tutorial(): void
    {
        $this->assertSame(TutorialCover::icon('instalar-app'), TutorialCover::icon('instalar-app'));

        $slugs = ['telegram-bot', 'instalar-app', 'primeros-pasos', 'cosecha', 'plagas'];
        $iconos = array_map([TutorialCover::class, 'icon'], $slugs);

        $this->assertCount(count($slugs), array_unique($iconos), 'Dos tutoriales distintos no pueden tener la misma miniatura');
    }
}
