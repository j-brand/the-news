<?php

namespace App\Filament\Resources\Folders;

use App\Enums\NavigationGroup;
use App\Filament\Concerns\ScopesToUser;
use App\Filament\Resources\Folders\Pages\ListFolders;
use App\Filament\Resources\Folders\Schemas\FolderForm;
use App\Filament\Resources\Folders\Tables\FoldersTable;
use App\Models\Folder;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

class FolderResource extends Resource
{
    use ScopesToUser;

    protected static ?string $model = Folder::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFolder;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Sources;

    protected static ?int $navigationSort = 20;

    public static function getModelLabel(): string
    {
        return __('Folder');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Folders');
    }

    public static function form(Schema $schema): Schema
    {
        return FolderForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return FoldersTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListFolders::route('/'),
        ];
    }
}
