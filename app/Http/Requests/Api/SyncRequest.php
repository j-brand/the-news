<?php

namespace App\Http\Requests\Api;

use App\Services\Sync\SyncPage;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class SyncRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'cursor' => ['nullable', 'string', 'regex:/^\d{1,20}$/'],
            'page' => ['nullable', 'string', 'regex:/^\d{1,20}:\d{1,20}:\d{1,20}$/'],
        ];
    }

    public function since(): ?string
    {
        return $this->filled('cursor') ? $this->string('cursor')->toString() : null;
    }

    public function syncPage(): ?SyncPage
    {
        return $this->filled('page') ? SyncPage::decode($this->string('page')->toString()) : null;
    }
}
