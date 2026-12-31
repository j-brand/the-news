<?php

namespace App\Http\Requests\Api;

use App\Enums\EntryView;
use App\Models\UserEntry;
use App\Services\Sync\MutationApplier;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class MutationRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'client_now' => ['required', 'date'],
            // The account the changes were made in (shared devices).
            'user_id' => ['nullable', 'integer'],
            'mutations' => ['required', 'array', 'max:500'],
            'mutations.*.id' => ['required', 'uuid'],
            'mutations.*.type' => ['required', Rule::in(['entry.set', 'entries.mark_read', 'entry.tag', 'entry.untag', 'entry.feedback', 'link.save', 'movie.watch'])],
            'mutations.*.client_ts' => ['required', 'date'],

            'mutations.*.entry_id' => ['required_if:mutations.*.type,entry.set,entry.tag,entry.untag,entry.feedback', 'integer'],
            // null takes the verdict back.
            'mutations.*.feedback' => ['present_if:mutations.*.type,entry.feedback', 'nullable', 'integer', Rule::in(array_keys(UserEntry::FEEDBACK))],
            'mutations.*.tag' => ['required_if:mutations.*.type,entry.tag', 'nullable', 'string', 'max:50'],
            'mutations.*.tag_id' => ['nullable', 'integer'],
            'mutations.*.url' => ['required_if:mutations.*.type,link.save', 'nullable', 'string', 'max:2000', 'url:http,https'],
            // Shortened when applied: a long shared text must not cost the user the link.
            'mutations.*.title' => ['nullable', 'string', 'max:10000'],
            'mutations.*.field' => ['required_if:mutations.*.type,entry.set', Rule::in(array_keys(MutationApplier::FIELDS))],
            'mutations.*.value' => ['required_if:mutations.*.type,entry.set,movie.watch', 'boolean'],
            'mutations.*.movie_id' => ['required_if:mutations.*.type,movie.watch', 'integer'],

            'mutations.*.scope' => ['required_if:mutations.*.type,entries.mark_read', 'array'],
            'mutations.*.scope.view' => ['required_with:mutations.*.scope', Rule::enum(EntryView::class)],
            'mutations.*.scope.feed_id' => ['nullable', 'integer'],
            'mutations.*.scope.folder_id' => ['nullable', 'integer'],
            'mutations.*.scope.saved_search_id' => ['nullable', 'integer'],
            'mutations.*.scope.tag_id' => ['nullable', 'integer'],
            'mutations.*.scope.my_feed' => ['nullable', 'boolean'],
            'mutations.*.max_id' => ['required_if:mutations.*.type,entries.mark_read', 'integer', 'min:0'],
            'mutations.*.older_than_days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ];
    }
}
