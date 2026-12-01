<?php

use Carbon\CarbonInterval;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Vigilance\Apm\Apm;
use Vigilance\Apm\Contracts\Storage;
use Vigilance\Support\Breadcrumbs;

uses(RefreshDatabase::class);

beforeEach(fn () => app(Breadcrumbs::class)->clear());

function triggerFrameworkDeprecation(): void
{
    trigger_error('Since acme/widget 2.0: Calling legacy() is deprecated.', E_USER_DEPRECATED);
}

function apmLogWarnings(): float
{
    app(Apm::class)->ingest();

    return app(Storage::class)->aggregateTotal('log', 'count', CarbonInterval::hours(1));
}

it('does not count deprecation notices as APM log warnings', function () {
    triggerFrameworkDeprecation();
    Log::warning('disk usage high');

    expect(apmLogWarnings())->toBe(1.0);
});

it('does not add deprecation notices to the breadcrumb trail', function () {
    triggerFrameworkDeprecation();
    Log::warning('disk usage high');

    $messages = array_column(app(Breadcrumbs::class)->all(), 'message');

    expect($messages)->toBe(['disk usage high']);
});

it('keeps deprecation notices everywhere when capture_deprecations is on', function () {
    config()->set('vigilance.capture_deprecations', true);

    triggerFrameworkDeprecation();

    expect(apmLogWarnings())->toBe(1.0)
        ->and(app(Breadcrumbs::class)->all())->toHaveCount(1);
});
