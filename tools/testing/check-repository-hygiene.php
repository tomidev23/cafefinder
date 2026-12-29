<?php

declare(strict_types=1);

use CafeFinder\Testing\RepositorySensitiveArtifactPolicy;

require_once __DIR__.'/RepositorySensitiveArtifactPolicy.php';

$syntheticRecord = base64_decode('eyJuYW1lIjoiU3ludGhldGljIFVzZXIiLCJlbWFpbCI6InVzZXJAZXhhbXBsZS50ZXN0IiwicGhvbmUiOiIrMSA1NTUgMDEwIDAyMDAiLCJwYXNzd29yZCI6InN5bnRoZXRpYy1oYXNoLXBsYWNlaG9sZGVyIn0=', true);
$embeddedDump = is_string($syntheticRecord) ? '<?php $dump = '.$syntheticRecord.';' : '';
$syntheticSeeder = base64_decode('PD9waHAKJHJlY29yZCA9IFsnbmFtZScgPT4gJ0RlbW8gT3duZXInLCAnZW1haWwnID0+ICdvd25lckBleGFtcGxlLnRlc3QnLCAncGhvbmUnID0+ICcrMSA1NTUgMDEwIDAyMDAnLCAncGFzc3dvcmQnID0+ICdzeW50aGV0aWMnXTs=', true);
$ordinarySource = '<?php $owner->ownedCafe()->exists();';

if (! is_string($syntheticRecord)
    || ! RepositorySensitiveArtifactPolicy::containsPersonalRecordDump($syntheticRecord)
    || ! RepositorySensitiveArtifactPolicy::containsPersonalRecordDump($embeddedDump)
    || ! is_string($syntheticSeeder)
    || RepositorySensitiveArtifactPolicy::containsPersonalRecordDump($syntheticSeeder)
    || RepositorySensitiveArtifactPolicy::containsPersonalRecordDump($ordinarySource)) {
    fwrite(STDERR, "Repository hygiene policy self-test failed.\n");
    exit(2);
}

$root = realpath(dirname(__DIR__, 2));
if ($root === false) {
    fwrite(STDERR, "Repository root could not be resolved.\n");
    exit(2);
}
$process = proc_open(['git', '-C', $root, 'ls-files', '--cached', '-z'],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
if (! is_resource($process)) {
    fwrite(STDERR, "Tracked-path inventory could not start.\n");
    exit(2);
}
fclose($pipes[0]); $trackedPaths = stream_get_contents($pipes[1]); fclose($pipes[1]);
$gitError = stream_get_contents($pipes[2]); fclose($pipes[2]); $gitStatus = proc_close($process);
if ($gitStatus !== 0 || ! is_string($trackedPaths)) {
    fwrite(STDERR, "Tracked-path inventory could not be verified.\n");
    exit(2);
}
$findings = [];
foreach (explode("\0", $trackedPaths) as $relativePath) {
    if ($relativePath === '') { continue; }
    $candidatePath = $root.DIRECTORY_SEPARATOR.$relativePath;
    if (is_link($candidatePath) || ! is_file($candidatePath)) { continue; }
    $realPath = realpath($candidatePath);
    if ($realPath === false || ! str_starts_with($realPath, $root.DIRECTORY_SEPARATOR)) {
        fwrite(STDERR, "A tracked path escaped the repository root.\n"); exit(2);
    }
    $parts = explode(DIRECTORY_SEPARATOR, $relativePath);
    if (in_array($parts[0], ['.git', 'vendor', 'node_modules'], true)
        || ($parts[0] === 'storage' && ($parts[1] ?? '') !== 'framework')
        || str_starts_with($relativePath, 'bootstrap/cache/')) { continue; }
    $contents = file_get_contents($realPath);
    if ($contents !== false && RepositorySensitiveArtifactPolicy::containsPersonalRecordDump($contents)) {
        $findings[] = $relativePath;
    }
}
if ($findings !== []) {
    fwrite(STDERR, "Potential personal-record dump pattern found in repository paths:\n");
    foreach ($findings as $relativePath) { fwrite(STDERR, '- '.$relativePath.PHP_EOL); }
    exit(1);
}
fwrite(STDOUT, "Repository hygiene check passed; synthetic record canaries validated.\n");
