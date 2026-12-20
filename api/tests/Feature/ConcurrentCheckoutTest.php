<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;
use Tests\PostgresTestCase;

#[Group('tenant')]
class ConcurrentCheckoutTest extends PostgresTestCase
{
    public function test_only_one_terminal_can_sell_the_last_unit(): void
    {
        $this->race(false, [200, 409]);
    }

    public function test_simultaneous_retries_from_one_cashier_create_one_receipt(): void
    {
        $this->race(true, [200, 200]);
    }

    private function race(bool $retry, array $expected): void
    {
        $db = $this->migrator();
        $password = bin2hex(random_bytes(16));
        $left = $this->uuid().'@example.test';
        $right = $retry ? $left : $this->uuid().'@example.test';
        $first = $this->seedMember($left, $password, true);
        $branch = $first['branch_id'];
        if (! $retry) {
            $second = $this->seedMember($right, $password, true);
            $db->table('memberships')->where('id', $second['membership_id'])->update([
                'branch_id' => $branch, 'tenant_id' => $first['tenant_id'], 'role_id' => $first['role_id'],
            ]);
        }
        $id = $db->table('products')->insertGetId([
            'branch_id' => $branch, 'tenant_id' => $first['tenant_id'], 'barcode' => '0007123',
            'name' => 'Tea', 'category' => 'Drinks', 'price' => 1800, 'stock' => 1,
        ]);
        $payload = [
            'branch' => $branch, 'cash' => 2000, 'currency' => 'MMK',
            'items' => [['id' => $id, 'qty' => 1, 'price' => 1800]],
        ];

        if ($retry) {
            $payload['request_id'] = $this->uuid();
        }

        // Hold the same branch lock as checkout until both HTTP kernels are waiting on it.
        // This guarantees contention even when one worker starts more slowly.
        $workers = [];
        try {
            $db->transaction(function () use ($db, $branch, $payload, $password, $left, $right, &$workers) {
                $db->select('select pg_advisory_xact_lock(hashtextextended(?,0))', [$branch]);
                foreach ([$left, $right] as $email) {
                    $worker = new Process([PHP_BINARY, base_path('tests/Support/checkout.php')]);
                    $worker->setInput(json_encode([$email, $password, $payload + ['request_id' => $this->uuid()]], JSON_THROW_ON_ERROR));
                    $worker->setTimeout(20);
                    $worker->start();
                    $workers[] = $worker;
                }
                $deadline = microtime(true) + 10;
                do {
                    $waiting = $db->selectOne(<<<'SQL'
                        SELECT count(DISTINCT waiter.pid) AS n FROM pg_locks held
                        JOIN pg_locks waiter USING (locktype, database, classid, objid, objsubid)
                        WHERE held.pid = pg_backend_pid() AND held.locktype = 'advisory'
                            AND held.granted AND NOT waiter.granted
                    SQL)->n;
                    if ($waiting === 2) {
                        return;
                    }
                    foreach ($workers as $worker) {
                        if (! $worker->isRunning()) {
                            $this->fail('Checkout exited before acquiring the lock. Exit code '.$worker->getExitCode());
                        }
                    }
                    usleep(20000);
                } while (microtime(true) < $deadline);
                $this->fail('Two concurrent checkout attempts did not reach the branch lock.');
            });

            $outcomes = [];
            foreach ($workers as $worker) {
                $this->assertSame(0, $worker->wait());
                $outcomes[] = (int) $worker->getOutput();
            }
            sort($outcomes);
            $this->assertSame($expected, $outcomes);
            $this->assertSame(0, $db->table('products')->where('id', $id)->value('stock'));
            $this->assertSame(1, $db->table('sales')->where('branch_id', $branch)->count());
            $this->assertSame(1800, $db->table('sales')->where('branch_id', $branch)->value('total'));
            $this->assertSame(1, $db->table('sale_costs')->where('branch_id', $branch)->count());
        } finally {
            foreach ($workers as $worker) {
                $worker->stop();
            }
        }
    }
}
