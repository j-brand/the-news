<?php

use App\Http\Controllers\Api\V1\BootstrapController;
use App\Http\Controllers\Api\V1\CinemaController;
use App\Http\Controllers\Api\V1\EntryController;
use App\Http\Controllers\Api\V1\FolderController;
use App\Http\Controllers\Api\V1\MutationController;
use App\Http\Controllers\Api\V1\PushSubscriptionController;
use App\Http\Controllers\Api\V1\SavedSearchController;
use App\Http\Controllers\Api\V1\SearchController;
use App\Http\Controllers\Api\V1\SubscriptionController;
use App\Http\Controllers\Api\V1\SyncController;
use App\Http\Controllers\ReaderController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])->group(function () {
    // Reader SPA: every client-side route is served the same shell.
    Route::get('/', ReaderController::class)->name('home');
    Route::get('r/{path?}', ReaderController::class)->where('path', '.*')->name('reader');

    // JSON API for the reader; session auth, CSRF via the X-XSRF-TOKEN header.
    Route::prefix('api/v1')->name('api.v1.')->group(function () {
        Route::get('bootstrap', BootstrapController::class)->name('bootstrap');
        Route::get('cinema', CinemaController::class)->name('cinema');
        Route::get('entries', [EntryController::class, 'index'])->name('entries.index');
        Route::get('entries/{entryId}', [EntryController::class, 'show'])->whereNumber('entryId')->name('entries.show');
        Route::get('entries/{entryId}/duplicates', [EntryController::class, 'duplicates'])->whereNumber('entryId')->name('entries.duplicates');
        Route::post('entries/batch', [EntryController::class, 'batch'])->name('entries.batch');
        Route::post('entries/{entryId}/fulltext', [EntryController::class, 'fullText'])->whereNumber('entryId')->name('entries.fulltext');
        Route::post('mutations', MutationController::class)->name('mutations');
        Route::get('sync', SyncController::class)->name('sync');
        Route::get('search', SearchController::class)->name('search');
        Route::post('saved-searches', [SavedSearchController::class, 'store'])->name('saved-searches.store');
        // Discovery fetches remote pages: rate limited.
        Route::post('discover', [SubscriptionController::class, 'discover'])->middleware('throttle:30,1')->name('discover');
        Route::post('subscriptions', [SubscriptionController::class, 'store'])->name('subscriptions.store');
        Route::patch('subscriptions/{subscriptionId}', [SubscriptionController::class, 'update'])->whereNumber('subscriptionId')->name('subscriptions.update');
        Route::delete('subscriptions/{subscriptionId}', [SubscriptionController::class, 'destroy'])->whereNumber('subscriptionId')->name('subscriptions.destroy');
        Route::post('folders', [FolderController::class, 'store'])->name('folders.store');
        Route::patch('folders/{folderId}', [FolderController::class, 'update'])->whereNumber('folderId')->name('folders.update');
        Route::post('push-subscriptions', [PushSubscriptionController::class, 'store'])->name('push-subscriptions.store');
        Route::delete('push-subscriptions', [PushSubscriptionController::class, 'destroy'])->name('push-subscriptions.destroy');
    });
});

require __DIR__.'/settings.php';
