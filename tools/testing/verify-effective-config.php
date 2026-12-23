<?php

declare(strict_types=1);
use Illuminate\Contracts\Console\Kernel;

$engine = $argv[1] ?? '';
$expected = json_decode($argv[2] ?? '', true);

if (! is_array($expected) || ! in_array($engine, ['sqlite', 'mariadb'], true)) {
    fwrite(STDERR, "Invalid isolated configuration probe arguments.\n");
    exit(2);
}

require dirname(__DIR__, 2).'/vendor/autoload.php';

$application = require dirname(__DIR__, 2).'/bootstrap/app.php';
$kernel = $application->make(Kernel::class);
$kernel->bootstrap();
$config = $application->make('config');

if (readlink('/proc/self/ns/net') === ($expected['host_net_namespace'] ?? null)
    || readlink('/proc/self/ns/mnt') === ($expected['host_mount_namespace'] ?? null)
    || is_writable(dirname(__DIR__, 2))
    || ! is_writable((string) $expected['run_root'])) {
    fwrite(STDERR, "Bubblewrap namespace or writable-path boundary verification failed; PHPUnit was not started.\n");
    exit(2);
}

$effective = [
    'app_env' => $application->environment(),
    'app_url' => $config->get('app.url'),
    'storage_root' => realpath(storage_path()) ?: storage_path(),
    'cache_store' => $config->get('cache.default'),
    'session_driver' => $config->get('session.driver'),
    'queue_connection' => $config->get('queue.default'),
    'mail_mailer' => $config->get('mail.default'),
    'default_disk' => $config->get('filesystems.default'),
    'database_driver' => $config->get('database.default'),
    'database_name' => $config->get('database.connections.'.$config->get('database.default').'.database'),
    'database_socket' => $config->get('database.connections.'.$config->get('database.default').'.unix_socket'),
    'view_path' => realpath($config->get('view.compiled')) ?: $config->get('view.compiled'),
    'log_path' => realpath($config->get('logging.channels.single.path')) ?: $config->get('logging.channels.single.path'),
    'local_disk_root' => realpath($config->get('filesystems.disks.local.root')) ?: $config->get('filesystems.disks.local.root'),
    'media_disk_root' => realpath($config->get('filesystems.disks.media.root')) ?: $config->get('filesystems.disks.media.root'),
    'media_staging_root' => realpath($config->get('filesystems.disks.media-staging.root')) ?: $config->get('filesystems.disks.media-staging.root'),
    'config_cache_path' => $application->getCachedConfigPath(),
    'services_cache_path' => $application->getCachedServicesPath(),
    'packages_cache_path' => $application->getCachedPackagesPath(),
    'routes_cache_path' => $application->getCachedRoutesPath(),
    'events_cache_path' => $application->getCachedEventsPath(),
    'decoder_enabled' => (string) $config->get('merchant_qris.decoder.enabled', false),
    'decoder_worker_path' => (string) $config->get('merchant_qris.decoder.worker_path', ''),
];

$expectedDriver = $engine === 'sqlite' ? 'sqlite' : 'mariadb';
$required = [
    'app_env' => 'testing',
    'app_url' => 'http://127.0.0.1:18080',
    'storage_root' => $expected['storage_root'],
    'cache_store' => 'array',
    'session_driver' => 'array',
    'queue_connection' => 'sync',
    'mail_mailer' => 'array',
    'default_disk' => 'local',
    'database_driver' => $expectedDriver,
    'database_name' => $expected['database'],
    'view_path' => $expected['run_root'].'/storage/framework/views',
    'log_path' => $expected['run_root'].'/storage/logs/laravel.log',
    'local_disk_root' => $expected['run_root'].'/storage/app/private',
    'media_disk_root' => $expected['run_root'].'/storage/app/media',
    'media_staging_root' => $expected['run_root'].'/storage/app/private/media-staging',
    'config_cache_path' => $expected['run_root'].'/bootstrap/config.php',
    'services_cache_path' => $expected['run_root'].'/bootstrap/services.php',
    'packages_cache_path' => $expected['run_root'].'/bootstrap/packages.php',
    'routes_cache_path' => $expected['run_root'].'/bootstrap/routes.php',
    'events_cache_path' => $expected['run_root'].'/bootstrap/events.php',
];

if ($engine === 'mariadb') {
    $required['database_socket'] = $expected['socket'];

    if (file_exists($expected['host_socket']) || is_dir($expected['mariadb_root'])) {
        fwrite(STDERR, "The host MariaDB root or socket is unexpectedly visible inside Bubblewrap.\n");
        exit(2);
    }

    $tcpConnection = @stream_socket_client('tcp://127.0.0.1:3306', $errorCode, $errorMessage, 0.2);

    if (is_resource($tcpConnection)) {
        fclose($tcpConnection);
        fwrite(STDERR, "A TCP MariaDB endpoint is unexpectedly reachable inside Bubblewrap.\n");
        exit(2);
    }

    $database = $config->get('database.connections.mariadb');
    $pdo = new PDO(
        'mysql:unix_socket='.$database['unix_socket'].';dbname='.$database['database'],
        $database['username'],
        $database['password'],
        [PDO::ATTR_TIMEOUT => 3, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
    $server = $pdo->query('SELECT DATABASE() AS schema_name, @@socket AS socket_path, @@datadir AS data_path')->fetch(PDO::FETCH_ASSOC);
    if (($server['schema_name'] ?? null) !== $expected['database']
        || ($server['socket_path'] ?? null) !== $expected['host_socket']
        || ($server['data_path'] ?? null) !== $expected['datadir']) {
        fwrite(STDERR, "Disposable MariaDB server identity did not match the approved socket, schema, and datadir; PHPUnit was not started.\n");
        exit(2);
    }
}

if (isset($expected['decoder_worker_path'])) {
    $required['decoder_enabled'] = '1';
    $required['decoder_worker_path'] = $expected['decoder_worker_path'];
}

foreach ($required as $key => $value) {
    if (($effective[$key] ?? null) !== $value) {
        fwrite(STDERR, "Effective Laravel configuration rejected at {$key}; no test suite was started.\n");
        exit(2);
    }
}

fwrite(STDOUT, "Effective isolated Laravel configuration verified:\n");
foreach ($effective as $key => $value) {
    fwrite(STDOUT, '  '.$key.'='.((string) $value)."\n");
}
