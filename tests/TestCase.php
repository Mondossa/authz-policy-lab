<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    public function createApplication(): Application
    {
        $app = parent::createApplication();

        if (getenv('AUTHZ_POSTGRES_TEST') === '1') {
            PostgresTestDatabase::assertConnected();
        }

        return $app;
    }
}
