<?php

namespace App\Services\Cafe;

use Illuminate\Database\Query\JoinClause;

class CafeMenuCategoryJoin
{
    public function apply(JoinClause $join): void
    {
        $join->on('menu_categories.id', '=', 'menu_items.category_id')
            ->on('menu_categories.cafe_id', '=', 'menu_items.cafe_id');
    }
}
