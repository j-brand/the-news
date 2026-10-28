<?php

namespace App\Http\Requests\Api;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SavedSearchStoreRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => [
                'required', 'string', 'max:100',
                Rule::unique('saved_searches')->where('user_id', $this->user()?->id),
            ],
            'query' => ['required', 'string', 'min:2', 'max:200'],
            'feed_id' => ['nullable', 'integer', Rule::exists('subscriptions', 'feed_id')->where('user_id', $this->user()?->id)],
            'folder_id' => ['nullable', 'integer', Rule::exists('folders', 'id')->where('user_id', $this->user()?->id)],
            'max_age_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
        ];
    }
}
