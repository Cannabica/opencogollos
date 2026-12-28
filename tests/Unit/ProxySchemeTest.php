<?php

namespace Tests\Unit;

use App\Support\ProxyScheme;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

class ProxySchemeTest extends TestCase
{
    public function test_detecta_https_por_x_forwarded_proto(): void
    {
        $request = Request::create('/tenant/indoors', 'GET', server: ['HTTP_X_FORWARDED_PROTO' => 'https']);

        $this->assertTrue(ProxyScheme::isHttps($request));
    }

    public function test_detecta_https_por_cf_visitor_del_tunel(): void
    {
        $request = Request::create('/tenant/indoors', 'GET', server: [
            'HTTP_X_FORWARDED_PROTO' => 'http',
            'HTTP_CF_VISITOR' => '{"scheme":"https"}',
        ]);

        $this->assertTrue(ProxyScheme::isHttps($request));
    }

    public function test_http_plano_no_es_https(): void
    {
        $request = Request::create('http://192.168.68.110:8090/tenant/indoors', 'GET', server: [
            'HTTP_X_FORWARDED_PROTO' => 'http',
        ]);

        $this->assertFalse(ProxyScheme::isHttps($request));
    }

    public function test_request_tls_directo_es_https(): void
    {
        $request = Request::create('https://plataforma.cannabica.ar/tenant', 'GET');

        $this->assertTrue(ProxyScheme::isHttps($request));
    }
}
