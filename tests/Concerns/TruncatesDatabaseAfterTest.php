<?php

namespace Tests\Concerns;

use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;

trait TruncatesDatabaseAfterTest
{
    use DatabaseTruncation;

    protected function tearDown(): void
    {
        try {
            if (DB::getDriverName() !== 'sqlite') {
                DB::disconnect();
            }

            $this->truncateTablesForAllConnections();
        } finally {
            parent::tearDown();
        }
    }
}
