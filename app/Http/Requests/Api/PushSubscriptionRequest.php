<?php

namespace App\Http\Requests\Api;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

class PushSubscriptionRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'endpoint' => ['required', 'string', 'url:https', 'max:500', function (string $attribute, mixed $value, Closure $fail): void {
                if (! self::isPushService((string) $value)) {
                    $fail(__('This push service is not supported.'));
                }
            }],
            'keys.p256dh' => ['required', 'string', 'max:255'],
            'keys.auth' => ['required', 'string', 'max:255'],
            'content_encoding' => ['nullable', 'string', 'in:aesgcm,aes128gcm'],
            'device_label' => ['nullable', 'string', 'max:100'],
        ];
    }

    public static function isPushService(string $endpoint): bool
    {
        $host = strtolower((string) parse_url($endpoint, PHP_URL_HOST));

        foreach ((array) config('thenews.push.allowed_hosts') as $pattern) {
            if (Str::is((string) $pattern, $host)) {
                return true;
            }
        }

        return false;
    }
}
