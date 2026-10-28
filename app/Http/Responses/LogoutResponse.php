<?php

namespace App\Http\Responses;

use Filament\Auth\Http\Responses\Contracts\LogoutResponse as FilamentLogoutResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laravel\Fortify\Contracts\LogoutResponse as LogoutResponseContract;
use Laravel\Fortify\Fortify;
use Symfony\Component\HttpFoundation\Response;

/**
 * Logging out (from the reader, the admin or the settings) also wipes what the
 * reader kept on the device: offline entries, outbox, caches and the service
 * worker. The reader sends its outbox before it logs out.
 */
class LogoutResponse implements FilamentLogoutResponse, LogoutResponseContract
{
    /**
     * @param  Request  $request
     */
    public function toResponse($request): Response
    {
        $response = $request->wantsJson()
            ? new JsonResponse('', 204)
            : new RedirectResponse(Fortify::redirects('logout', '/'));

        $response->headers->set('Clear-Site-Data', '"cache", "storage"');

        return $response;
    }
}
