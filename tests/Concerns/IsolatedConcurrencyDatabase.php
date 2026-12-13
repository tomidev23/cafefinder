<?php

namespace Tests\Concerns;

trait IsolatedConcurrencyDatabase
{
    use TruncatesDatabaseAfterTest;

    /** @param list<int> $children */
    protected function waitForConcurrencyChildren(array $children): void
    {
        foreach ($children as $pid) {
            $status = 0;
            $waitedPid = pcntl_waitpid($pid, $status);

            $this->assertSame($pid, $waitedPid, 'The concurrency child process must be reaped by its parent.');
            $this->assertTrue(pcntl_wifexited($status), 'The concurrency child process must exit normally.');
            $this->assertSame(0, pcntl_wexitstatus($status), 'The concurrency child process must exit successfully.');
        }
    }
}
