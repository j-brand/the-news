<?php

namespace App\Filament\Resources\Folders\Schemas;

use App\Enums\UnreadIndicator;
use App\Filament\Resources\Subscriptions\Schemas\SubscriptionForm;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Validation\Rules\Unique;

class FolderForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->label(__('Name'))
                    ->required()
                    ->maxLength(100)
                    ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule) => $rule->where('user_id', auth()->id())),
                ToggleButtons::make('unread_indicator')
                    ->label(__('Unread articles in the menu'))
                    ->options([
                        UnreadIndicator::Count->value => __('Show count'),
                        UnreadIndicator::Dot->value => __('Show only a dot'),
                    ])
                    ->default(UnreadIndicator::Count->value)
                    ->inline()
                    ->required()
                    ->helperText(__('Folders with a dot do not count towards the total of unread articles.')),
                Toggle::make('ai_enabled')
                    ->label(__('Rate and group with Claude'))
                    ->helperText(__('Titles and teasers of new articles in this folder are sent to Anthropic. Interests, model and budget are under Claude in the menu. Works without a digest of the folder.'))
                    ->live(),
                Toggle::make('in_my_feed')
                    ->label(__('Show in My feed'))
                    ->helperText(__('Important articles of this folder appear in My feed and its digest.'))
                    ->default(true)
                    ->visible(fn (Get $get): bool => (bool) $get('ai_enabled')),
                Toggle::make('digest_enabled')
                    ->label(__('Write digests'))
                    ->helperText(__('A summary of the most important events at the digest times (Claude → Digest). Titles, teasers, feed and folder names of this folder are sent to Anthropic.')),
                SubscriptionForm::expirySelect(__('Empty uses your default. Feeds can override it.')),
            ]);
    }
}
