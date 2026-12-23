<?php

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Shared fail-closed helpers for additive database constraint migrations.
 */
final class DatabaseConstraintMigrationSupport
{
    /** @param list<string> $tables */
    public static function assertTablesAndDriver(array $tables): void
    {
        $driver = DB::getDriverName();
        if (! in_array($driver, ['mariadb', 'mysql', 'sqlite'], true)) {
            throw new RuntimeException('This constraint migration supports MariaDB, MySQL, and SQLite only.');
        }

        foreach ($tables as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException("Constraint migration requires table {$table}.");
            }
        }

        if (in_array($driver, ['mariadb', 'mysql'], true)) {
            $placeholders = implode(', ', array_fill(0, count($tables), '?'));
            $rows = DB::select(
                "SELECT TABLE_NAME AS table_name, ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$placeholders})",
                $tables,
            );

            foreach ($rows as $row) {
                if (strtolower((string) $row->engine) !== 'innodb') {
                    throw new RuntimeException("Constraint migration requires InnoDB for {$row->table_name}.");
                }
            }
        } elseif ((int) DB::scalar('PRAGMA foreign_keys') !== 1) {
            throw new RuntimeException('Constraint migration requires SQLite foreign keys to be enabled.');
        }
    }

    public static function assertBigIntegerColumn(string $table, string $name, bool $nullable): void
    {
        $column = collect(Schema::getColumns($table))->firstWhere('name', $name);
        if (! $column || (bool) $column['nullable'] !== $nullable) {
            throw new RuntimeException("Constraint migration found incompatible {$table}.{$name} nullability.");
        }

        $type = strtolower((string) $column['type']);
        $typeName = strtolower((string) $column['type_name']);
        $valid = DB::getDriverName() === 'sqlite'
            ? in_array($typeName, ['integer', 'int'], true)
            : $typeName === 'bigint' && str_contains($type, 'unsigned');

        if (! $valid) {
            throw new RuntimeException("Constraint migration found incompatible {$table}.{$name} type or signedness.");
        }
    }

    public static function assertNoRows(string $message, Builder $query): void
    {
        $ids = $query->limit(10)->pluck('id')->map(static fn ($id): string => (string) $id)->all();
        if ($ids !== []) {
            throw new RuntimeException($message.' Record IDs: '.implode(', ', $ids));
        }
    }

    /** @param list<string> $columns */
    public static function assertIndexNameAvailable(string $table, string $name, array $columns, bool $unique): void
    {
        foreach (Schema::getIndexes($table) as $index) {
            if ($index['name'] === strtolower($name) && ($index['columns'] !== $columns || $index['unique'] !== $unique)) {
                throw new RuntimeException("Constraint migration found incompatible index {$name} on {$table}.");
            }
        }
    }

    /** @param list<string> $columns */
    public static function ensureIndex(string $table, string $name, array $columns, bool $unique): void
    {
        self::assertIndexNameAvailable($table, $name, $columns, $unique);

        foreach (Schema::getIndexes($table) as $index) {
            if ($index['name'] === strtolower($name) || ($index['columns'] === $columns && ($index['unique'] || ! $unique))) {
                return;
            }
        }

        Schema::table($table, function (Blueprint $blueprint) use ($name, $columns, $unique): void {
            if ($unique) {
                $blueprint->unique($columns, $name);
            } else {
                $blueprint->index($columns, $name);
            }
        });
    }

    /** @param list<string> $columns @param list<string> $foreignColumns */
    public static function assertForeignKeyDefinition(
        string $table,
        string $name,
        array $columns,
        string $foreignTable,
        array $foreignColumns,
    ): bool {
        $found = false;
        foreach (Schema::getForeignKeys($table) as $foreignKey) {
            if ($foreignKey['name'] === $name || $foreignKey['columns'] === $columns) {
                $found = true;
                if ($foreignKey['columns'] !== $columns
                    || $foreignKey['foreign_table'] !== $foreignTable
                    || $foreignKey['foreign_columns'] !== $foreignColumns
                    || $foreignKey['on_delete'] !== 'restrict'
                    || $foreignKey['on_update'] !== 'restrict') {
                    throw new RuntimeException("Constraint migration found incompatible foreign key {$name} on {$table}.");
                }
            }
        }

        return $found;
    }

    /** @param list<string> $columns @param list<string> $foreignColumns */
    public static function ensureForeignKey(
        string $table,
        string $name,
        array $columns,
        string $foreignTable,
        array $foreignColumns,
    ): void {
        if (self::assertForeignKeyDefinition($table, $name, $columns, $foreignTable, $foreignColumns)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($name, $columns, $foreignTable, $foreignColumns): void {
            $blueprint->foreign($columns, $name)
                ->references($foreignColumns)
                ->on($foreignTable)
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });

        self::assertForeignKeyDefinition($table, $name, $columns, $foreignTable, $foreignColumns);
    }

    /** @param list<string> $columns @param list<string> $foreignColumns */
    public static function dropForeignKeyIfPresent(
        string $table,
        string $name,
        array $columns,
        string $foreignTable,
        array $foreignColumns,
    ): void {
        if (! self::assertForeignKeyDefinition($table, $name, $columns, $foreignTable, $foreignColumns)) {
            return;
        }

        $index = DB::getDriverName() === 'sqlite' ? $columns : $name;
        Schema::table($table, function (Blueprint $blueprint) use ($index): void {
            $blueprint->dropForeign($index);
        });
    }

    public static function assertSqliteIntegrity(): void
    {
        if (DB::getDriverName() === 'sqlite' && DB::select('PRAGMA foreign_key_check') !== []) {
            throw new RuntimeException('Constraint migration failed SQLite foreign_key_check.');
        }
    }
}
