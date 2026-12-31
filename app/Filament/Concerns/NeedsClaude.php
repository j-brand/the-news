<?php

namespace App\Filament\Concerns;

use App\Services\Ai\LanguageModel;

/**
 * For settings pages that only make sense with an Anthropic API key: without
 * one they say so and cannot be saved, stored values stay as they are.
 */
trait NeedsClaude
{
    public function getSubheading(): string
    {
        return self::claudeAvailable()
            ? $this->introduction()
            : __('Put a Claude API key into ANTHROPIC_API_KEY to use these features.');
    }

    abstract protected function introduction(): string;

    protected function canSave(): bool
    {
        return self::claudeAvailable();
    }

    protected static function claudeAvailable(): bool
    {
        return app(LanguageModel::class)->available();
    }
}
