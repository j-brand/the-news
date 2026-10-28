<?php

namespace App\Filament\Resources\Rules\Pages;

use App\Filament\Resources\Rules\RuleResource;
use App\Filament\Resources\Rules\Schemas\RuleForm;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListRules extends ListRecords
{
    protected static string $resource = RuleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->slideOver()
                ->mutateDataUsing(fn (array $data): array => [
                    ...RuleForm::normalize($data),
                    'user_id' => auth()->id(),
                    'kind' => RuleResource::KIND,
                    'position' => (int) auth()->user()?->rules()->where('kind', RuleResource::KIND->value)->max('position') + 1,
                ]),
        ];
    }
}
