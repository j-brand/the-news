<?php

namespace App\Services\Rules;

/**
 * What filters, rules and duplicate detection decided for one entry of one
 * subscriber. Null flags mean "leave as is".
 */
final class RuleOutcome
{
    public ?bool $read = null;

    public ?bool $starred = null;

    public ?bool $readLater = null;

    public bool $hidden = false;

    public ?string $hiddenReason = null;

    public ?int $duplicateOf = null;

    /** @var list<string> */
    public array $tags = [];

    /** @var list<string> notification channels (`webpush`, `telegram`) */
    public array $notify = [];

    /** @var list<int> */
    public array $matchedRuleIds = [];

    public function hide(string $reason): void
    {
        $this->hidden = true;
        $this->hiddenReason ??= $reason;
    }

    /**
     * @param  'hide'|'mark_read'|string  $action  from the duplicate settings
     */
    public function markDuplicateOf(int $entryId, string $action): void
    {
        $this->duplicateOf = $entryId;

        if ($action === 'mark_read') {
            $this->read = true;
        } else {
            $this->hide('duplicate');
        }
    }

    public function changesState(): bool
    {
        return $this->hidden || $this->duplicateOf !== null
            || $this->read !== null || $this->starred !== null || $this->readLater !== null;
    }

    public function isEmpty(): bool
    {
        return ! $this->changesState() && $this->tags === [] && $this->notify === [] && $this->matchedRuleIds === [];
    }
}
