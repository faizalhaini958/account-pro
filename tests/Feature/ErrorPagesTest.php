<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ErrorPagesTest extends TestCase
{
    public function test_missing_page_uses_the_branded_404_view(): void
    {
        config(['app.debug' => false]);

        $this->get('/this-page-does-not-exist')
            ->assertNotFound()
            ->assertSee('This page could not be found')
            ->assertSee('Buku Kira');
    }

    public function test_http_errors_keep_their_status_and_show_the_right_action(): void
    {
        config(['app.debug' => false]);

        foreach ([403 => 'Go to dashboard', 419 => 'Sign in again', 429 => 'Please wait a moment', 500 => 'We could not load this page', 503 => 'Try again'] as $status => $text) {
            Route::get("/test-error-{$status}", fn () => abort($status));

            $this->get("/test-error-{$status}")
                ->assertStatus($status)
                ->assertSee($text);
        }
    }
}
