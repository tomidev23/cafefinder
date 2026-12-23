# Isolated regression runner

`php tools/testing/run-isolated-regression.php` is the supported entry point for disposable regression runs. It performs path and synthetic-configuration checks before Laravel starts, masks repository `.env*` files inside the test process, then runs an effective Laravel configuration probe and PHPUnit in Bubblewrap. There is no unsandboxed fallback. The repository is read-only in the sandbox; only the generated `/tmp/cafefinder-regression-*` run root is writable. A run directory is intentionally retained for diagnostics and must be reviewed before any separate cleanup decision.

## SQLite

```sh
php tools/testing/run-isolated-regression.php --engine sqlite -- --filter DatabaseTenantConstraintTest
php tools/testing/run-isolated-regression.php --engine sqlite --
```

The second command runs the full suite. Pass ordinary PHPUnit arguments after `--` for a file path, `--filter`, or concurrency test selection. SQLite databases, storage, logs, compiled views, bootstrap caches, and temporary files are created in a unique private run directory outside the repository.

## Disposable MariaDB

MariaDB provisioning is intentionally separate and must be approved and performed against a dedicated disposable instance. The provisioning operator must provide a private instance root with a private Unix socket and a mode-0600 `.cafefinder-disposable-instance` JSON marker containing the exact `schema`, `socket`, and `datadir` values. The schema and synthetic database username must begin with `cafefinder_test_`. The runner selects Laravel's `mariadb` driver (not `mysql`) so InnoDB concurrency guards execute. Set `CAFE_TEST_MARIADB_SCHEMA`, `CAFE_TEST_MARIADB_SOCKET`, `CAFE_TEST_MARIADB_USER`, and `CAFE_TEST_MARIADB_PASSWORD` in the invoking environment, then run:

```sh
php tools/testing/run-isolated-regression.php --engine mariadb --mariadb-root /approved/private/disposable-instance -- --filter DatabaseTenantConstraintTest
```

The runner never provisions, restarts, migrates, or stops a MariaDB server. It rejects missing or mismatched marker, datadir, socket, schema, or account configuration before Laravel bootstrap. It bind-mounts only the exact approved Unix socket inode at a private sandbox path, never the host socket directory or MariaDB root. The isolated probe then connects through that socket and checks `DATABASE()`, the server-reported `@@socket`, and `@@datadir` against the marker whose datadir was canonicalized on the host before PHPUnit can start. Credentials are passed only through the private launch file and sandbox environment and are not printed or placed in command arguments. Do not use an active CafeFinder service or application schema.

For the pinned native QR integration, build/install the previously approved worker outside the repository and run `MERCHANT_QRIS_DECODER_WORKER_PATH=/absolute/path/to/worker tools/qris-decoder/run-native-tests.sh`. The wrapper verifies the pinned SHA-256, stages the worker only into the disposable run root, builds the fault worker into that same root, and delegates to this isolation runner. Native integration is not silently enabled by ordinary regression runs.

## Preflight and limitations

The guard requires `APP_ENV=testing`, an internally generated 32-byte synthetic key, the fixed synthetic URL, array cache/session/mail, synchronous queue, null broadcasting, a disposable database target, run-scoped storage/view/bootstrap/log/temp paths, and no database URL override or recognized external-service configuration. It rejects symlink escapes and requires Bubblewrap user and network namespaces. The isolated Laravel probe checks effective framework paths and drivers before PHPUnit starts. Any preflight or probe failure exits non-zero without launching the suite. It also compares metadata (without opening contents) for the shared application cache, session, view, storage, log, and bootstrap-cache trees before and after PHPUnit; concurrent unrelated activity can still make that comparison inconclusive. A mode-0600, run-owned launch file briefly carries the synthetic environment into the sandbox and is removed before Laravel or PHPUnit starts, keeping database credentials out of Bubblewrap's process arguments.

The sandbox starts with a private tmpfs root and exposes only read-only `/usr`, read-only `/etc`, the read-only checkout, the private writable run root, and virtual `/proc` and `/dev`; `/tmp` and `/run` are private tmpfs mounts. On MariaDB it additionally bind-mounts only the approved socket inode into the run root. Networking is disabled. The Laravel probe checks separate mount/network namespace identities, repository read-only and run-root writeability, and MariaDB host-root/socket visibility plus local TCP reachability. This is a development guard, not evidence of production isolation. MariaDB socket isolation depends on correct prior provisioning and the integrity of the private instance marker. Tests can still consume resources within their run and namespace. Do not interpret the guard as proof that all host resources are invisible or that application code is free of all external side effects.
