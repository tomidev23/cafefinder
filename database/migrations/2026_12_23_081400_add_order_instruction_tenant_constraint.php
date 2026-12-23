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
        DatabaseConstraintMigrationSupport::ensureIndex('order_payment_instructions', 'order_instructions_order_id_unique', ['order_id', 'id'], true);
        DatabaseConstraintMigrationSupport::ensureIndex('order_funding_entries', 'funding_entries_order_instruction_index', ['order_id', 'instruction_id'], false);
        DatabaseConstraintMigrationSupport::ensureForeignKey(
            'order_funding_entries',
            'funding_entries_instruction_order_foreign',
            ['order_id', 'instruction_id'],
            'order_payment_instructions',
            ['order_id', 'id'],
        );
        DatabaseConstraintMigrationSupport::assertSqliteIntegrity();
    }

    public function down(): void
    {
        DatabaseConstraintMigrationSupport::dropForeignKeyIfPresent(
            'order_funding_entries',
            'funding_entries_instruction_order_foreign',
            ['order_id', 'instruction_id'],
            'order_payment_instructions',
            ['order_id', 'id'],
        );
    }

    private function preflight(): void
    {
        DatabaseConstraintMigrationSupport::assertTablesAndDriver([
            'order_obligations', 'order_payment_instructions', 'order_funding_entries',
        ]);
        DatabaseConstraintMigrationSupport::assertBigIntegerColumn('order_funding_entries', 'order_id', false);
        DatabaseConstraintMigrationSupport::assertBigIntegerColumn('order_funding_entries', 'instruction_id', true);
        DatabaseConstraintMigrationSupport::assertBigIntegerColumn('order_payment_instructions', 'order_id', false);
        DatabaseConstraintMigrationSupport::assertBigIntegerColumn('order_payment_instructions', 'id', false);
        DatabaseConstraintMigrationSupport::assertNoRows(
            'OrderFunding entries reference missing obligations.',
            DB::table('order_funding_entries as e')
                ->leftJoin('order_obligations as o', 'o.order_id', '=', 'e.order_id')
                ->whereNull('o.order_id')
                ->select('e.id'),
        );
        DatabaseConstraintMigrationSupport::assertNoRows(
            'OrderFunding entries reference missing or cross-order instructions.',
            DB::table('order_funding_entries as e')
                ->leftJoin('order_payment_instructions as i', 'i.id', '=', 'e.instruction_id')
                ->whereNotNull('e.instruction_id')
                ->where(function (Builder $query): void {
                    $query->whereNull('i.id')->orWhereColumn('e.order_id', '<>', 'i.order_id');
                })
                ->select('e.id'),
        );
        DatabaseConstraintMigrationSupport::assertNoRows(
            'Order instruction candidate parent keys are duplicated.',
            DB::table('order_payment_instructions')
                ->select('id')
                ->groupBy('order_id', 'id')
                ->havingRaw('COUNT(*) > 1'),
        );
        $this->assertBigIntegerColumn('order_obligations', 'order_id', false);
        $this->assertExistingSimpleInstructionForeignKey();
        DatabaseConstraintMigrationSupport::assertIndexNameAvailable('order_payment_instructions', 'order_instructions_order_id_unique', ['order_id', 'id'], true);
        DatabaseConstraintMigrationSupport::assertIndexNameAvailable('order_funding_entries', 'funding_entries_order_instruction_index', ['order_id', 'instruction_id'], false);
        DatabaseConstraintMigrationSupport::assertForeignKeyDefinition(
            'order_funding_entries',
            'funding_entries_instruction_order_foreign',
            ['order_id', 'instruction_id'],
            'order_payment_instructions',
            ['order_id', 'id'],
        );
        DatabaseConstraintMigrationSupport::assertSqliteIntegrity();
    }

    private function assertBigIntegerColumn(string $table, string $name, bool $nullable): void
    {
        DatabaseConstraintMigrationSupport::assertBigIntegerColumn($table, $name, $nullable);
    }

    private function assertExistingSimpleInstructionForeignKey(): void
    {
        foreach (Schema::getForeignKeys('order_funding_entries') as $foreignKey) {
            if ($foreignKey['columns'] === ['instruction_id']
                && $foreignKey['foreign_table'] === 'order_payment_instructions'
                && $foreignKey['foreign_columns'] === ['id']) {
                return;
            }
        }

        throw new RuntimeException('Order instruction tenant migration requires the existing instruction foreign key.');
    }
};
