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
        DatabaseConstraintMigrationSupport::ensureIndex('subscriptions', 'subscriptions_id_cafe_tenant_unique', ['id', 'cafe_id'], true);
        DatabaseConstraintMigrationSupport::ensureIndex('subscription_invoices', 'subscription_invoices_subscription_cafe_index', ['subscription_id', 'cafe_id'], false);
        DatabaseConstraintMigrationSupport::ensureForeignKey(
            'subscription_invoices',
            'subscription_invoices_subscription_cafe_foreign',
            ['subscription_id', 'cafe_id'],
            'subscriptions',
            ['id', 'cafe_id'],
        );
        DatabaseConstraintMigrationSupport::assertSqliteIntegrity();
    }

    public function down(): void
    {
        DatabaseConstraintMigrationSupport::dropForeignKeyIfPresent(
            'subscription_invoices',
            'subscription_invoices_subscription_cafe_foreign',
            ['subscription_id', 'cafe_id'],
            'subscriptions',
            ['id', 'cafe_id'],
        );
    }

    private function preflight(): void
    {
        DatabaseConstraintMigrationSupport::assertTablesAndDriver(['subscriptions', 'subscription_invoices']);
        DatabaseConstraintMigrationSupport::assertBigIntegerColumn('subscriptions', 'id', false);
        DatabaseConstraintMigrationSupport::assertBigIntegerColumn('subscriptions', 'cafe_id', false);
        DatabaseConstraintMigrationSupport::assertBigIntegerColumn('subscription_invoices', 'subscription_id', false);
        DatabaseConstraintMigrationSupport::assertBigIntegerColumn('subscription_invoices', 'cafe_id', false);
        DatabaseConstraintMigrationSupport::assertNoRows(
            'Subscription invoices reference missing or cross-cafe subscriptions.',
            DB::table('subscription_invoices as i')
                ->leftJoin('subscriptions as s', 's.id', '=', 'i.subscription_id')
                ->where(function (Builder $query): void {
                    $query->whereNull('s.id')->orWhereColumn('i.cafe_id', '<>', 's.cafe_id');
                })
                ->select('i.id'),
        );
        DatabaseConstraintMigrationSupport::assertNoRows(
            'Subscription candidate parent keys are duplicated.',
            DB::table('subscriptions')->select('id')->groupBy('id', 'cafe_id')->havingRaw('COUNT(*) > 1'),
        );
        $this->assertExistingForeignKey(['cafe_id'], 'cafes', ['id']);
        $this->assertExistingForeignKey(['subscription_id'], 'subscriptions', ['id']);
        DatabaseConstraintMigrationSupport::assertIndexNameAvailable('subscriptions', 'subscriptions_id_cafe_tenant_unique', ['id', 'cafe_id'], true);
        DatabaseConstraintMigrationSupport::assertIndexNameAvailable('subscription_invoices', 'subscription_invoices_subscription_cafe_index', ['subscription_id', 'cafe_id'], false);
        DatabaseConstraintMigrationSupport::assertForeignKeyDefinition(
            'subscription_invoices',
            'subscription_invoices_subscription_cafe_foreign',
            ['subscription_id', 'cafe_id'],
            'subscriptions',
            ['id', 'cafe_id'],
        );
        DatabaseConstraintMigrationSupport::assertSqliteIntegrity();
    }

    /** @param list<string> $columns @param list<string> $foreignColumns */
    private function assertExistingForeignKey(array $columns, string $foreignTable, array $foreignColumns): void
    {
        foreach (Schema::getForeignKeys('subscription_invoices') as $foreignKey) {
            if ($foreignKey['columns'] === $columns) {
                if ($foreignKey['foreign_table'] !== $foreignTable || $foreignKey['foreign_columns'] !== $foreignColumns) {
                    throw new RuntimeException('Subscription invoice tenant migration found an incompatible existing foreign key.');
                }

                return;
            }
        }

        throw new RuntimeException('Subscription invoice tenant migration requires existing invoice parent foreign keys.');
    }
};
