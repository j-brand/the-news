<?php

namespace App\Filament\Resources\SavedSearches\Pages;

use App\Filament\Resources\SavedSearches\SavedSearchResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListSavedSearches extends ListRecords
{
    protected static string $resource = SavedSearchResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->mutateDataUsing(fn (array $data): array => [
                    ...$data,
                    'user_id' => auth()->id(),
                    'position' => (int) auth()->user()?->savedSearches()->max('position') + 1,
                ]),
        ];
    }
}
