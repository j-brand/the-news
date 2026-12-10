<?php

namespace App\Http\Requests\Api;

use App\Enums\EntryView;
use App\Services\Reader\EntryCursor;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class EntryIndexRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'view' => ['required', Rule::enum(EntryView::class)],
            'feed_id' => ['nullable', 'integer'],
            'folder_id' => ['nullable', 'integer'],
            'saved_search_id' => ['nullable', 'integer'],
            'tag_id' => ['nullable', 'integer'],
            'my_feed' => ['nullable', 'boolean'],
            'order' => ['nullable', Rule::in(['newest', 'oldest'])],
            'min_relevance' => ['nullable', 'integer', 'min:0', 'max:3'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.config('thenews.reader.max_page_size')],
            'cursor' => ['nullable', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                if (EntryCursor::decode((string) $value) === null) {
                    $fail(__('The cursor is invalid.'));
                }
            }],
        ];
    }

    public function view(): EntryView
    {
        return $this->enum('view', EntryView::class) ?? EntryView::All;
    }

    public function cursor(): ?EntryCursor
    {
        return $this->filled('cursor') ? EntryCursor::decode($this->string('cursor')->toString()) : null;
    }

    public function oldestFirst(): bool
    {
        return $this->input('order') === 'oldest';
    }

    public function limit(): int
    {
        return $this->integer('limit', (int) config('thenews.reader.page_size'));
    }
}
