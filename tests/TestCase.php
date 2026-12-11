<?php

namespace Tests;

use App\Services\TenantContext;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::clear();
        // Tests must not depend on the last `npm run build`; RouteSmokeTest checks page files exist.
        $this->withoutVite();
    }
}
