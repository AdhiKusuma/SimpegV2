<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Builder;

class ListSummaryService
{
    /** Count the filtered, authorized result before pagination; joined rows
     * must not multiply employee or record totals.
     *
     * @param array<int, array{column: string, label: string, unit: string}> $metrics
     */
    public function cards(Builder $query, array $metrics): array
    {
        $columns = [];
        $aggregates = [];
        foreach ($metrics as $index => $metric) {
            $columns[] = $metric['column'].' as metric_'.$index;
            $aggregates[] = "COUNT(DISTINCT NULLIF(TRIM(metric_{$index}), '')) as total_{$index}";
        }

        $source = (clone $query)->reorder()->select($columns)->toBase();
        $totals = $source->newQuery()->fromSub($source, 'summary_source')->selectRaw(implode(', ', $aggregates))->first();

        return array_map(static fn (array $metric, int $index): array => [
            'label' => $metric['label'],
            'value' => (int) ($totals->{'total_'.$index} ?? 0),
            'unit' => $metric['unit'],
        ], $metrics, array_keys($metrics));
    }
}
