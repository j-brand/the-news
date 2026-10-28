<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shell of the reader SPA for `/` and every `/r/*` route.
 */
class ReaderController extends Controller
{
    public function __invoke(Request $request): View|Response
    {
        // The reader is not an Inertia page: Inertia visits (login redirect,
        // links from the settings pages) must become a full page load.
        if ($request->header('X-Inertia')) {
            return Inertia::location($request->fullUrl());
        }

        return view('reader');
    }
}
