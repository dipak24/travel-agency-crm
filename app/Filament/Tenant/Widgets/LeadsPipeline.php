<?php

namespace App\Filament\Tenant\Widgets;

use App\Enums\LeadStatus;
use App\Models\Lead;
use Filament\Support\Facades\FilamentColor;
use Filament\Widgets\ChartWidget;

class LeadsPipeline extends ChartWidget
{
    protected static bool $isLazy = false;

    protected static ?int $sort = 2;

    protected ?string $heading = 'Leads pipeline';

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getData(): array
    {
        $statuses = collect(LeadStatus::cases());

        $counts = Lead::query()
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        return [
            'datasets' => [
                [
                    'label' => 'Leads',
                    'data' => $statuses->map(fn (LeadStatus $status): int => (int) ($counts[$status->value] ?? 0))->all(),
                    'backgroundColor' => $statuses->map(fn (LeadStatus $status): string => $this->chartColor($status))->all(),
                ],
            ],
            'labels' => $statuses->map(fn (LeadStatus $status): string => $status->getLabel())->all(),
        ];
    }

    /** The chart needs real color values, so the badge color names are resolved to their 500 shade. */
    private function chartColor(LeadStatus $status): string
    {
        $color = $status->getColor();
        $brand = auth('tenant')->user()?->tenant?->primary_color;

        if ($color === 'primary' && filled($brand)) {
            return $brand;
        }

        return FilamentColor::getColors()[$color][500];
    }
}
