<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\PushSubscriptionRequest;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Registers and removes the Web Push subscription of the current device.
 */
class PushSubscriptionController extends Controller
{
    public function store(PushSubscriptionRequest $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        $subscription = $user->updatePushSubscription(
            $request->string('endpoint')->toString(),
            $request->string('keys.p256dh')->toString(),
            $request->string('keys.auth')->toString(),
            $request->input('content_encoding', 'aes128gcm'),
        );
        $subscription->forceFill(['device_label' => $request->input('device_label')])->save();

        return response()->noContent(201);
    }

    public function destroy(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        $user->deletePushSubscription((string) $request->input('endpoint'));

        return response()->noContent();
    }
}
