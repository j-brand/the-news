<?php

namespace App\Http\Requests\Api;

use App\Services\Search\SearchFilters;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class SearchRequest extends FormRequest
{
    public function filters(): SearchFilters
    {
        return new SearchFilters(
            $this->integer('feed_id') ?: null,
            $this->integer('folder_id') ?: null,
            $this->integer('max_age_days') ?: null,
        );
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'q' => ['required', 'string', 'min:2', 'max:200'],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'feed_id' => ['nullable', 'integer'],
            'folder_id' => ['nullable', 'integer'],
            'max_age_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
        ];
    }
}
