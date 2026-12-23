<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/DatabaseConstraintMigrationSupport.php';

return new class extends Migration
{
    public function up(): void
    {
        $this->preflight();
        DatabaseConstraintMigrationSupport::ensureIndex('orders', 'orders_pos_session_cafe_index', ['pos_session_id', 'cafe_id'], false);
        DatabaseConstraintMigrationSupport::ensureForeignKey(
            'orders',
            'orders_pos_session_cafe_foreign',
            ['pos_session_id', 'cafe_id'],
            'pos_sessions',
            ['id', 'cafe_id'],
        );
        DatabaseConstraintMigrationSupport::assertSqliteIntegrity();
    }

    public function down(): void
    {
        DatabaseConstraintMigrationSupport::dropForeignKeyIfPresent(
            'orders',
            'orders_pos_session_cafe_foreign',
            ['pos_session_id', 'cafe_id'],
            'pos_sessions',
            ['id', 'cafe_id'],
        );
    }

    private function preflight(): void
    {
        DatabaseConstraintMigrationSupport::assertTablesAndDriver(['orders', 'pos_sessions']);
        DatabaseConstraintMigrationSupport::assertBigIntegerColumn('orders', 'pos_session_id', true);
        DatabaseConstraintMigrationSupport::assertBigIntegerColumn('orders', 'cafe_id', false);
        DatabaseConstraintMigrationSupport::assertBigIntegerColumn('pos_sessions', 'id', false);
        DatabaseConstraintMigrationSupport::assertBigIntegerColumn('pos_sessions', 'cafe_id', false);
        DatabaseConstraintMigrationSupport::assertNoRows(
            'Orders reference missing or cross-cafe POS sessions.',
            DB::table('orders as o')
                ->leftJoin('pos_sessions as s', 's.id', '=', 'o.pos_session_id')
                ->whereNotNull('o.pos_session_id')
                ->where(function (Builder $query): void {
                    $query->whereNull('s.id')->orWhereColumn('o.cafe_id', '<>', 's.cafe_id');
                })
                ->select('o.id'),
        );
        DatabaseConstraintMigrationSupport::assertNoRows(
            'POS session candidate parent keys are duplicated.',
            DB::table('pos_sessions')->select('id')->groupBy('id', 'cafe_id')->havingRaw('COUNT(*) > 1'),
        );
        $this->assertExistingParentIndex();
        $this->assertExistingForeignKey(['cafe_id'], 'cafes', ['id']);
        $this->assertExistingForeignKey(['pos_session_id'], 'pos_sessions', ['id']);
        DatabaseConstraintMigrationSupport::assertIndexNameAvailable('orders', 'orders_pos_session_cafe_index', ['pos_session_id', 'cafe_id'], false);
        DatabaseConstraintMigrationSupport::assertForeignKeyDefinition(
            'orders',
            'orders_pos_session_cafe_foreign',
            ['pos_session_id', 'cafe_id'],
            'pos_sessions',
            ['id', 'cafe_id'],
        );
        DatabaseConstraintMigrationSupport::assertSqliteIntegrity();
    }

    private function assertExistingParentIndex(): void
    {
        foreach (Schema::getIndexes('pos_sessions') as $index) {
            if ($index['columns'] === ['id', 'cafe_id'] && $index['unique']) {
                return;
            }
        }

        throw new RuntimeException('Order POS session tenant migration requires the existing unique (id,cafe_id) parent index.');
    }

    /** @param list<string> $columns @param list<string> $foreignColumns */
    private function assertExistingForeignKey(array $columns, string $foreignTable, array $foreignColumns): void
    {
        foreach (Schema::getForeignKeys('orders') as $foreignKey) {
            if ($foreignKey['columns'] === $columns) {
                if ($foreignKey['foreign_table'] !== $foreignTable || $foreignKey['foreign_columns'] !== $foreignColumns) {
                    throw new RuntimeException('Order POS session tenant migration found an incompatible existing foreign key.');
                }

                return;
            }
        }

        throw new RuntimeException('Order POS session tenant migration requires existing order parent foreign keys.');
    }
};
