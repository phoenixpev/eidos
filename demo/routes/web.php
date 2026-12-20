<?php

declare(strict_types=1);

use App\Http\Controllers\DemoController;
use Illuminate\Support\Facades\Route;

Route::get('/', [DemoController::class, 'home'])->name('demo.home');

Route::prefix('demo')->name('demo.')->group(static function (): void {
    Route::get('/kitchen-sink', [DemoController::class, 'kitchenSink'])->name('kitchen-sink');
    Route::post('/kitchen-sink', [DemoController::class, 'submitKitchenSink'])->name('kitchen-sink.submit');

    Route::get('/conditions-and-remote', [DemoController::class, 'conditionsAndRemote'])->name('conditions-and-remote');
    Route::post('/conditions-and-remote', [DemoController::class, 'submitConditionsAndRemote'])->name('conditions-and-remote.submit');

    Route::get('/wizard', [DemoController::class, 'wizard'])->name('wizard');
    Route::post('/wizard', [DemoController::class, 'submitWizard'])->name('wizard.submit');

    Route::get('/validation-modes', [DemoController::class, 'validationModes'])->name('validation-modes');
    Route::post('/validation-modes', [DemoController::class, 'submitValidationModes'])->name('validation-modes.submit');
    Route::post('/validation-modes/secondary', [DemoController::class, 'submitSecondaryValidation'])->name('validation-modes.secondary');

    Route::get('/modals', [DemoController::class, 'modals'])->name('modals');
    Route::post('/modals', [DemoController::class, 'submitModals'])->name('modals.submit');

    Route::get('/drafts-and-autosave', [DemoController::class, 'draftsAndAutosave'])->name('drafts-and-autosave');
    Route::post('/drafts-and-autosave', [DemoController::class, 'submitDraftsAndAutosave'])->name('drafts-and-autosave.submit');

    Route::get('/repeaters', [DemoController::class, 'repeaters'])->name('repeaters');
    Route::post('/repeaters', [DemoController::class, 'submitRepeaters'])->name('repeaters.submit');

    Route::get('/view-and-freeform', [DemoController::class, 'viewAndFreeform'])->name('view-and-freeform');
    Route::post('/view-and-freeform', [DemoController::class, 'submitViewAndFreeform'])->name('view-and-freeform.submit');
});
