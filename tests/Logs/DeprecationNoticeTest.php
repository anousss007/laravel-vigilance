<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Vigilance\Logs\Contracts\LogStorage;
use Vigilance\Logs\LogCollector;

uses(RefreshDatabase::class);

/** Raises a deprecation through PHP's error handler, as vendor code does. */
function emitDeprecation(string $message): void
{
    trigger_error($message, E_USER_DEPRECATED);
}

it('leaves framework deprecation notices out of the log explorer', function () {
    Route::get('/_deprecation_probe', function () {
        emitDeprecation('Since acme/widget 2.0: Calling legacy() is deprecated.');
        Log::warning('queue backlog growing');

        return 'ok';
    });

    $this->get('/_deprecation_probe')->assertOk();
    app(LogCollector::class)->flush();

    $messages = app(LogStorage::class)->search()->pluck('message')->all();

    expect($messages)->toBe(['queue backlog growing']);
});

it('captures deprecation notices when capture_deprecations is on', function () {
    config()->set('vigilance.capture_deprecations', true);

    Route::get('/_deprecation_opt_in', function () {
        emitDeprecation('Since acme/widget 2.0: Calling legacy() is deprecated.');

        return 'ok';
    });

    $this->get('/_deprecation_opt_in')->assertOk();
    app(LogCollector::class)->flush();

    $messages = app(LogStorage::class)->search()->pluck('message')->all();

    expect(collect($messages)->contains(fn ($m) => str_contains($m, 'Calling legacy() is deprecated')))->toBeTrue();
});
