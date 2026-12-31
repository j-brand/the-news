<?php

namespace App\Filament\Pages;

use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Schema;

/**
 * One topic of the user's settings with its own save button. The topics share
 * the `users.settings` column, so each page writes only its own keys.
 *
 * @property-read Schema $form
 */
abstract class SettingsPage extends Page
{
    /** @var array<string, mixed>|null */
    public ?array $data = [];

    abstract protected static function label(): string;

    /**
     * Current values for the form fields.
     *
     * @return array<string, mixed>
     */
    abstract protected function values(User $user): array;

    /**
     * Sets the validated form data on the user; saving follows. Fields of
     * disabled sections are missing from the data.
     *
     * @param  array<string, mixed>  $data
     */
    abstract protected function apply(User $user, array $data): void;

    public static function getNavigationLabel(): string
    {
        return static::label();
    }

    public function getTitle(): string
    {
        return static::label();
    }

    public function mount(): void
    {
        $this->form->fill($this->values($this->user()));
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([$this->formComponent()]);
    }

    public function save(): void
    {
        if (! $this->canSave()) {
            return;
        }

        $data = $this->form->getState();
        $user = $this->user();
        $this->apply($user, $data);
        $user->save();

        Notification::make()->success()->title(__('Saved.'))->send();
    }

    protected function canSave(): bool
    {
        return true;
    }

    protected function formComponent(): Component
    {
        return Form::make([EmbeddedSchema::make('form')])
            ->id('form')
            ->livewireSubmitHandler('save')
            ->footer([
                Actions::make([
                    Action::make('save')->label(__('Save'))->submit('save')->visible(fn (): bool => $this->canSave()),
                ]),
            ]);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    protected static function putSettings(User $user, array $values): void
    {
        $user->settings = [...($user->settings ?? []), ...$values];
    }

    /**
     * Claude's settings are a group of their own, spread over several pages.
     *
     * @param  array<string, mixed>  $values
     */
    protected static function putAiSettings(User $user, array $values): void
    {
        self::putSettings($user, ['ai' => [...($user->settings['ai'] ?? []), ...$values]]);
    }

    protected function user(): User
    {
        /** @var User $user */
        $user = auth()->user();

        return $user;
    }
}
