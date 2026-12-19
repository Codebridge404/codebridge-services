<?php

use App\Http\Controllers\SmokeTest\CatalogController;
use App\Http\Controllers\SmokeTest\EvidenceController;
use App\Http\Controllers\SmokeTest\RunController;
use Illuminate\Support\Facades\Route;

Route::prefix('smoke-tests')->group(function () {
    Route::controller(CatalogController::class)->group(function () {
        Route::get('overview', 'overview');
        Route::get('environments', 'environments');
        Route::get('cases', 'cases');
        Route::post('cases', 'createCase');
        Route::patch('cases/{case}', 'updateCase')->whereNumber('case');
        Route::delete('cases/{case}', 'archive')->whereNumber('case');
        Route::get('suites', 'suites');
        Route::post('suites', 'createSuite');
        Route::patch('suites/{suite}', 'updateSuite')->whereNumber('suite');
    });
    Route::controller(RunController::class)->group(function () {
        Route::get('runs', 'runs');
        Route::post('runs', 'start');
        Route::prefix('runs/{run}')->where(['run' => '[0-9]+'])->group(function () {
            Route::get('/', 'show');
            Route::get('results', 'results');
            Route::post('finalize', 'finalize');
            Route::patch('items/{item}', 'change')->whereNumber('item');
            Route::post('items/{item}/attempts', 'retry')->whereNumber('item');
            Route::get('export', 'export');
        });
    });
    Route::controller(EvidenceController::class)->group(function () {
        Route::post('results/{result}/comments', 'comment')->whereNumber('result');
        Route::post('results/{result}/attachments', 'upload')->whereNumber('result');
        Route::get('attachments/{attachment}', 'download')->whereNumber('attachment');
    });
});
