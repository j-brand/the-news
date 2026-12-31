<?php

namespace App\Filament\Resources\Rules\Pages;

use App\Enums\RuleKind;
use App\Filament\Resources\Rules\RuleResource;
use App\Filament\Resources\Rules\Schemas\RuleForm;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Database\Eloquent\Builder;

class ListRules extends ListRecords
{
    protected static string $resource = RuleResource::class;

    public function getTitle(): string
    {
        return __('Filters and rules');
    }

    public function getSubheading(): string
    {
        return __('Filters hide articles or mark them as read. Rules do something with the rest: star, tag, notify.');
    }

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $tab = fn (string $label, RuleKind $kind): Tab => Tab::make($label)
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('kind', $kind->value));

        return [
            RuleKind::Filter->value => $tab(__('Filters'), RuleKind::Filter),
            RuleKind::Rule->value => $tab(__('Rules'), RuleKind::Rule),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->modelLabel(fn (): string => $this->kind() === RuleKind::Filter ? __('Filter') : __('Rule'))
                ->slideOver()
                ->schema(fn (Schema $schema): Schema => RuleForm::configure($schema->columns(2), $this->kind()))
                ->mutateDataUsing(fn (array $data): array => [
                    ...RuleForm::normalize($data),
                    'user_id' => auth()->id(),
                    'kind' => $this->kind(),
                    'position' => (int) auth()->user()?->rules()->where('kind', $this->kind()->value)->max('position') + 1,
                ]),
        ];
    }

    /**
     * What the open tab lists. The form validates against it as well, so a
     * filter never gets an action only rules may have.
     */
    #[Unexposed]
    public function kind(): RuleKind
    {
        return RuleKind::tryFrom((string) $this->activeTab) ?? RuleKind::Filter;
    }
}
