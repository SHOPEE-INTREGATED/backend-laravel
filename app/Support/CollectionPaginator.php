<?php

namespace App\Support;

use Illuminate\Support\Collection;

class CollectionPaginator
{
    /**
     * Slice an already filtered/sorted collection into a standardized pagination payload.
     *
     * @param  Collection<int, mixed>  $items
     * @return array{data: array<int, mixed>, current_page: int, last_page: int, per_page: int, total: int}
     */
    public static function paginate(Collection $items, int $perPage = 10, int $page = 1): array
    {
        $boundedPerPage = max(1, min(100, $perPage));
        $total = $items->count();
        $lastPage = max(1, (int) ceil($total / $boundedPerPage));
        $safePage = min(max(1, $page), $lastPage);

        return [
            'data' => $items->forPage($safePage, $boundedPerPage)->values()->all(),
            'current_page' => $safePage,
            'last_page' => $lastPage,
            'per_page' => $boundedPerPage,
            'total' => $total,
        ];
    }
}
