<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for the date filters used by the dashboard, the daily earnings widget and
 * the sales list. Adds indexes only: no data or column changes. Skips any index that
 * already exists, so it is safe on a database that was changed by hand.
 */
return new class extends Migration
{
    private array $indexes = [
        'sales' => [
            'sales_date_index' => ['date'],
            'sales_is_gst_created_at_index' => ['is_gst', 'created_at'],
        ],
        'sale_items' => ['sale_items_created_at_index' => ['created_at']],
        'sales_payments' => ['sales_payments_payment_date_index' => ['payment_date']],
        'sales_return' => ['sales_return_date_index' => ['date']],
        'purchases' => ['purchases_date_index' => ['date']],
        'purchases_return' => ['purchases_return_date_index' => ['date']],
        'expenses' => ['expenses_date_index' => ['date']],
    ];

    public function up(): void
    {
        foreach ($this->indexes as $table => $indexes) {
            foreach ($indexes as $name => $columns) {
                if (! Schema::hasTable($table) || ! Schema::hasColumns($table, $columns) || $this->hasIndex($table, $name)) {
                    continue;
                }
                Schema::table($table, fn ($t) => $t->index($columns, $name));
            }
        }
    }

    public function down(): void
    {
        foreach ($this->indexes as $table => $indexes) {
            foreach (array_keys($indexes) as $name) {
                if (Schema::hasTable($table) && $this->hasIndex($table, $name)) {
                    Schema::table($table, fn ($t) => $t->dropIndex($name));
                }
            }
        }
    }

    private function hasIndex(string $table, string $name): bool
    {
        return count(DB::select('SHOW INDEX FROM `'.$table.'` WHERE Key_name = ?', [$name])) > 0;
    }
};
