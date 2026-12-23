<?php

declare(strict_types=1);

$launchPath = $argv[1] ?? '';

if ($launchPath === '' || ! is_file($launchPath) || is_link($launchPath)) {
    fwrite(STDERR, "Private runner launch configuration is unavailable.\n");
    exit(2);
}

$launch = json_decode((string) file_get_contents($launchPath), true);
unlink($launchPath);

if (! is_array($launch) || ! is_array($launch['environment'] ?? null) || ! is_array($launch['summary'] ?? null) || ! is_array($launch['phpunit_arguments'] ?? null)) {
    fwrite(STDERR, "Private runner launch configuration is invalid.\n");
    exit(2);
}

foreach ($launch['environment'] as $name => $value) {
    putenv($name.'='.$value);
    $_ENV[$name] = $value;
    $_SERVER[$name] = $value;
}

$repositoryRoot = (string) $launch['repository_root'];
$probe = proc_open(
    ['/usr/bin/php', $repositoryRoot.'/tools/testing/verify-effective-config.php', (string) $launch['engine'], json_encode($launch['summary'], JSON_THROW_ON_ERROR)],
    [0 => STDIN, 1 => STDOUT, 2 => STDERR],
    $probePipes,
);

if (! is_resource($probe)) {
    fwrite(STDERR, "Could not start the isolated effective-configuration probe.\n");
    exit(2);
}

$probeStatus = (int) proc_close($probe);

if ($probeStatus !== 0) {
    fwrite(STDERR, "Effective Laravel configuration check failed; PHPUnit was not started.\n");
    exit($probeStatus ?: 2);
}

$phpunit = [
    '/usr/bin/php',
    $repositoryRoot.'/vendor/bin/phpunit',
    '--configuration',
    $repositoryRoot.'/phpunit.xml',
    ...$launch['phpunit_arguments'],
    '--cache-directory',
    (string) $launch['run_root'].'/phpunit-cache',
];
$process = proc_open($phpunit, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $phpunitPipes);

if (! is_resource($process)) {
    fwrite(STDERR, "Could not start the isolated PHPUnit process.\n");
    exit(2);
}

$status = (int) proc_close($process);
fwrite(STDOUT, "PHPUnit exit status: {$status}\n");

exit($status);
