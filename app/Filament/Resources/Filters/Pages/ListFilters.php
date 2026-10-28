<?php

namespace App\Filament\Resources\Filters\Pages;

use App\Filament\Resources\Filters\FilterResource;
use App\Filament\Resources\Rules\Schemas\RuleForm;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListFilters extends ListRecords
{
    protected static string $resource = FilterResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->slideOver()
                ->mutateDataUsing(fn (array $data): array => [
                    ...RuleForm::normalize($data),
                    'user_id' => auth()->id(),
                    'kind' => FilterResource::KIND,
                    'position' => (int) auth()->user()?->rules()->where('kind', FilterResource::KIND->value)->max('position') + 1,
                ]),
        ];
    }
}
