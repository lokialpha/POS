<?php

namespace Tests\Unit;

use App\Support\ConnectionGuard;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ConnectionGuardTest extends TestCase
{
    public function test_tenant_role_cannot_use_platform_login_or_migrator_connections(): void
    {
        foreach (['pgsql_platform', 'pgsql_login', 'pgsql_migrator'] as $connection) {
            try {
                ConnectionGuard::assertAllowed('tenant', $connection);
                $this->fail($connection.' was allowed');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString($connection, $exception->getMessage());
            }
        }

        ConnectionGuard::assertAllowed('tenant', 'pgsql');
        $this->assertTrue(true);
    }
}
