<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Guard: the tests write to the database, so they only run on the test database.
        if (config('database.connections.pgsql.database') !== 'cortex_test') {
            throw new RuntimeException('Tests must run against the cortex_test database. Use `make test-api`.');
        }

        // Expired sessions are collected at random (2% of the requests). After a test travels in
        // time, a collection between reading and saving an expired session loses the new CSRF
        // token and the next sign in answers 419.
        config(['session.lottery' => [0, 100]]);
    }
}
