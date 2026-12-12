<?php

namespace Tests\Concerns;

trait IsolatedConcurrencyDatabase
{
    use TruncatesDatabaseAfterTest;
}
