<?php

namespace Tests;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    use DatabaseTransactions;

    private static bool $migrated = false;

    /**
     * Tests run against the real MySQL test database (see phpunit.xml) so
     * CHECK constraints, row locks and enum columns behave exactly as in
     * production. A full `migrate:fresh` takes minutes on XAMPP's MariaDB,
     * so instead we apply only pending migrations, once per process, and
     * roll every test back in a transaction.
     */
    protected function setUpTraits(): array
    {
        $this->migrateTestDatabaseOnce();

        return parent::setUpTraits();
    }

    private function migrateTestDatabaseOnce(): void
    {
        if (self::$migrated) {
            return;
        }

        $database = (string) DB::connection()->getDatabaseName();
        if (! str_contains($database, 'test')) {
            throw new \RuntimeException("Refusing to run tests against database '{$database}' — the test database name must contain 'test'.");
        }

        $this->artisan('migrate', ['--force' => true]);

        self::$migrated = true;
    }

    /**
     * Goods receipts now require the supplier's delivery-note batch and
     * expiry per line. Tests about other things post receipts without them,
     * so a missing delivery-note value is filled from the physical entry
     * (a clean match). Tests of the check itself send every value explicitly.
     *
     * @param  string  $uri
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $headers
     * @param  int  $options
     */
    public function postJson($uri, array $data = [], array $headers = [], $options = 0)
    {
        if (str_ends_with((string) $uri, '/api/goods-receipts') && isset($data['lines'])) {
            $data['delivery_note_number'] ??= 'DN-TEST';
            $data['lines'] = array_map(fn ($line) => $line + [
                'dn_batch_number' => $line['batch_number'] ?? null,
                'dn_expiry_date' => $line['expiry_date'] ?? null,
            ], $data['lines']);
        }

        return parent::postJson($uri, $data, $headers, $options);
    }
}
