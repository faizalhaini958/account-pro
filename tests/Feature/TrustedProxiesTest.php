<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Behind Cloudflare, request()->ip() must be the visitor's address, and only Cloudflare may say so. */
class TrustedProxiesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware('web')->get('/_test/ip', fn () => request()->ip());
    }

    public function test_visitor_ip_is_taken_from_cloudflare(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '172.70.1.1'])
            ->withHeader('X-Forwarded-For', '203.0.113.7')
            ->get('/_test/ip')
            ->assertSee('203.0.113.7');
    }

    public function test_visitor_ip_survives_cloudflare_then_local_nginx(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeader('X-Forwarded-For', '203.0.113.7, 172.70.1.1')
            ->get('/_test/ip')
            ->assertSee('203.0.113.7');
    }

    public function test_untrusted_sender_cannot_fake_its_ip(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])
            ->withHeader('X-Forwarded-For', '203.0.113.7')
            ->get('/_test/ip')
            ->assertSee('198.51.100.9')
            ->assertDontSee('203.0.113.7');
    }
}
