<?php

namespace Tests\Unit\Pwa;

use App\Support\Pwa\OfflineIllustration;
use PHPUnit\Framework\TestCase;

class OfflineIllustrationTest extends TestCase
{
    public function test_es_deterministica(): void
    {
        $this->assertSame(OfflineIllustration::svg(), OfflineIllustration::svg());
    }

    public function test_es_un_svg_chico_y_autonomo(): void
    {
        $svg = OfflineIllustration::svg();

        $this->assertLessThan(8 * 1024, strlen($svg), 'La ilustración offline tiene que pesar menos de 8 KB');
        $this->assertStringStartsWith('<svg', $svg);
        $this->assertStringContainsString('xmlns="http://www.w3.org/2000/svg"', $svg);
        $this->assertStringContainsString('role="img"', $svg);
        $this->assertStringContainsString('aria-label=', $svg);

        // Tiene que dibujarse sin red: nada de scripts, imágenes ni recursos externos.
        $this->assertStringNotContainsString('<script', $svg);
        $this->assertStringNotContainsString('<image', $svg);
        $this->assertStringNotContainsString('href=', $svg);
    }

    public function test_trae_variante_para_modo_oscuro(): void
    {
        $this->assertStringContainsString('prefers-color-scheme: dark', OfflineIllustration::svg());
    }
}
