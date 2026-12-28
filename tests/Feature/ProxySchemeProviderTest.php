<?php

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * El provider de la app tiene que forzar https ANTES de que Filament arme las URLs de sus
 * componentes Alpine (`x-load-src`) cuando la request llega por un proxy TLS que informa
 * `CF-Visitor: {"scheme":"https"}` (túnel de Cloudflare: X-Forwarded-Proto viene en http).
 * Si eso se rompe, el Select searchable queda vacío en el navegador (mixed content).
 */
class ProxySchemeProviderTest extends TestCase
{
    public function test_fuerza_https_con_cf_visitor_del_tunel(): void
    {
        $request = Request::create('http://opencogollos-qa.example/tenant/indoors/create', 'GET', server: [
            'HTTP_X_FORWARDED_PROTO' => 'http',
            'HTTP_CF_VISITOR' => '{"scheme":"https"}',
        ]);

        $this->app->instance('request', $request);
        URL::forceScheme('http');

        (new AppServiceProvider($this->app))->register();

        $this->assertStringStartsWith('https://', asset('js/filament/forms/components/select.js'));
    }

    public function test_fuerza_https_con_x_forwarded_proto_https(): void
    {
        $request = Request::create('http://opencogollos-qa.example/tenant/indoors/create', 'GET', server: [
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]);

        $this->app->instance('request', $request);
        URL::forceScheme('http');

        (new AppServiceProvider($this->app))->register();

        $this->assertStringStartsWith('https://', asset('js/filament/forms/components/select.js'));
    }

    public function test_por_http_plano_no_fuerza_https(): void
    {
        $request = Request::create('http://192.168.68.110:8090/tenant/indoors/create', 'GET', server: [
            'HTTP_X_FORWARDED_PROTO' => 'http',
        ]);

        $this->app->instance('request', $request);
        URL::forceScheme('http');

        (new AppServiceProvider($this->app))->register();

        $this->assertStringStartsWith('http://', asset('js/filament/forms/components/select.js'));
    }
}
