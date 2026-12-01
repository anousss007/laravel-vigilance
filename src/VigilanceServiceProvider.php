<?php

namespace Vigilance;

use GuzzleHttp\Promise\RejectedPromise;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Foundation\CachesConfiguration;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Http\Client\Factory;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Redis\Events\CommandExecuted;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Mcp\Facades\Mcp;
use Livewire\Livewire;
use TailwindMerge\Laravel\TailwindMergeServiceProvider;
use Vigilance\Apm\Apm;
use Vigilance\Apm\Console\CheckCommand;
use Vigilance\Apm\Console\WorkCommand;
use Vigilance\Apm\Contracts\Ingest;
use Vigilance\Apm\Contracts\Storage;
use Vigilance\Apm\Ingests\FanOutIngest;
use Vigilance\Apm\Ingests\HttpIngest;
use Vigilance\Apm\Ingests\NullIngest;
use Vigilance\Apm\Ingests\RedisIngest;
use Vigilance\Apm\Ingests\StorageIngest;
use Vigilance\Apm\Recorders\RequestProfile;
use Vigilance\Apm\Storage\DatabaseStorage;
use Vigilance\Capture\CommandCapture;
use Vigilance\Capture\IssueCapture;
use Vigilance\Capture\JobCapture;
use Vigilance\Capture\Recorder;
use Vigilance\Capture\ScheduleCapture;
use Vigilance\Console\ContinueCommand;
use Vigilance\Console\DeployCommand;
use Vigilance\Console\DoctorCommand;
use Vigilance\Console\HealthCommand;
use Vigilance\Console\InstallCommand;
use Vigilance\Console\MaintenanceCommand;
use Vigilance\Console\PauseCommand;
use Vigilance\Console\PruneCommand;
use Vigilance\Console\RestartCommand;
use Vigilance\Console\ScheduleSyncCommand;
use Vigilance\Console\SnapshotCommand;
use Vigilance\Console\SourcemapCommand;
use Vigilance\Console\StatusCommand;
use Vigilance\Console\SuperviseCommand;
use Vigilance\Console\TerminateCommand;
use Vigilance\Contracts\MetricsRepository;
use Vigilance\Contracts\RunRepository;
use Vigilance\Control\ControlGate;
use Vigilance\Events\ExceptionReported;
use Vigilance\Http\Controllers\AssetController;
use Vigilance\Http\Controllers\FeedbackController;
use Vigilance\Http\Controllers\RumController;
use Vigilance\Http\Livewire\Apm as ApmPage;
use Vigilance\Http\Livewire\ApmCard;
use Vigilance\Http\Livewire\Batches;
use Vigilance\Http\Livewire\CommandRunner;
use Vigilance\Http\Livewire\Custom;
use Vigilance\Http\Livewire\Dispatcher;
use Vigilance\Http\Livewire\Failures;
use Vigilance\Http\Livewire\IncidentModeBanner;
use Vigilance\Http\Livewire\Incidents;
use Vigilance\Http\Livewire\IssueDetail;
use Vigilance\Http\Livewire\Logs as LogsPage;
use Vigilance\Http\Livewire\MetricDetail;
use Vigilance\Http\Livewire\Metrics;
use Vigilance\Http\Livewire\Overview;
use Vigilance\Http\Livewire\Pending;
use Vigilance\Http\Livewire\Releases;
use Vigilance\Http\Livewire\Routes;
use Vigilance\Http\Livewire\RunDetail;
use Vigilance\Http\Livewire\Runs;
use Vigilance\Http\Livewire\Schedule;
use Vigilance\Http\Livewire\Slos;
use Vigilance\Http\Livewire\StagedChangesBanner;
use Vigilance\Http\Livewire\Tags;
use Vigilance\Http\Livewire\TraceDetail;
use Vigilance\Http\Livewire\Traces;
use Vigilance\Http\Livewire\Usage;
use Vigilance\Http\Livewire\Vitals;
use Vigilance\Http\Livewire\Workers;
use Vigilance\Http\Livewire\Workload;
use Vigilance\Http\Middleware\Authorize;
use Vigilance\Logs\Contracts\LogStorage;
use Vigilance\Logs\LogCollector;
use Vigilance\Logs\Storage\DatabaseLogStorage;
use Vigilance\Mcp\VigilanceServer;
use Vigilance\Storage\DatabaseMetricsRepository;
use Vigilance\Storage\DatabaseRunRepository;
use Vigilance\Support\Breadcrumbs;
use Vigilance\Support\CodeLocation;
use Vigilance\Support\DeprecationNotice;
use Vigilance\Tracing\Contracts\TraceStorage;
use Vigilance\Tracing\Middleware\TraceRequests;
use Vigilance\Tracing\Sampling\Sampler;
use Vigilance\Tracing\Storage\DatabaseTraceStorage;
use Vigilance\Tracing\Tracer;

class VigilanceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeVigilanceConfig();

        // The vendored dashboard components resolve their classes through the
        // ComponentAttributeBag::twMerge macro. Register its provider ourselves
        // rather than trusting package auto-discovery — an app can switch that
        // off with "dont-discover", and the dashboard must still render.
        // Laravel's register() is idempotent, so this is a no-op when the app
        // already loaded it.
        $this->app->register(TailwindMergeServiceProvider::class);

        $this->app->singleton(RunRepository::class, DatabaseRunRepository::class);
        $this->app->singleton(MetricsRepository::class, DatabaseMetricsRepository::class);
        $this->app->singleton(Recorder::class);
        $this->app->singleton(
            Breadcrumbs::class,
            fn ($app) => new Breadcrumbs((int) $app['config']->get('vigilance.issues.breadcrumbs.max', 25)),
        );

        $this->registerApm();
        $this->registerLogs();
    }

    /**
     * Merge the package config under the user's published copy.
     *
     * Laravel's mergeConfigFrom is *shallow*: it array_merges only the top-level
     * "vigilance" key, so a published config keeps its own "apm", "alerts", …
     * sub-arrays wholesale and never sees anything added in a later release. A
     * recorder or alert rule shipped after a user ran `vigilance:install` would
     * silently never register — the feature simply wouldn't exist for them, with
     * no error to explain why. Merge recursively instead, so new defaults reach
     * every install while any key the user actually defines still wins.
     *
     * List-shaped values (ignore patterns, allow/deny lists, SLO definitions)
     * are *replaced*, never appended to — otherwise narrowing a default list
     * would be impossible.
     *
     * Guarded exactly like mergeConfigFrom: skipped when the config is cached,
     * because it already ran (with the environment loaded) at cache-build time.
     */
    protected function mergeVigilanceConfig(): void
    {
        if ($this->app instanceof CachesConfiguration && $this->app->configurationIsCached()) {
            return;
        }

        $config = $this->app->make('config');

        $config->set('vigilance', $this->mergeConfigRecursively(
            require __DIR__.'/../config/vigilance.php',
            (array) $config->get('vigilance', []),
        ));
    }

    /**
     * @param  array<array-key, mixed>  $defaults
     * @param  array<array-key, mixed>  $overrides
     * @return array<array-key, mixed>
     */
    protected function mergeConfigRecursively(array $defaults, array $overrides): array
    {
        foreach ($overrides as $key => $value) {
            $existing = $defaults[$key] ?? null;

            $defaults[$key] = is_array($value) && is_array($existing) && ! array_is_list($value)
                ? $this->mergeConfigRecursively($existing, $value)
                : $value;
        }

        return $defaults;
    }

    protected function registerLogs(): void
    {
        $this->app->singleton(LogStorage::class, DatabaseLogStorage::class);
        $this->app->singleton(LogCollector::class, fn ($app) => new LogCollector($app));
    }

    protected function registerApm(): void
    {
        $this->app->singleton(Storage::class, DatabaseStorage::class);

        $this->app->singleton(Ingest::class, function ($app) {
            $primary = $this->makeIngest($app, (string) config('vigilance.apm.ingest.driver', 'storage'));

            $exporters = array_values(array_map(
                fn ($driver) => $this->makeIngest($app, (string) $driver),
                (array) config('vigilance.apm.ingest.exporters', []),
            ));

            return $exporters === [] ? $primary : new FanOutIngest($primary, $exporters);
        });

        $this->app->singleton(Apm::class, fn ($app) => new Apm($app));

        // The only stateful recorder: it accumulates per-request counters between
        // the query events and the terminate hook, so both must see one instance.
        $this->app->singleton(RequestProfile::class);

        $this->registerTracing();
    }

    protected function registerTracing(): void
    {
        $this->app->singleton(TraceStorage::class, DatabaseTraceStorage::class);
        $this->app->singleton(Sampler::class);
        $this->app->singleton(Tracer::class, fn ($app) => new Tracer($app, $app->make(Sampler::class)));
    }

    /**
     * Resolve an APM ingest from a driver alias ('storage' | 'null') or a custom
     * class-string that implements the Ingest contract (the export seam).
     */
    protected function makeIngest(Application $app, string $driver): Ingest
    {
        if ($driver === 'storage') {
            return new StorageIngest($app->make(Storage::class));
        }

        if ($driver === 'null') {
            return new NullIngest;
        }

        if ($driver === 'redis') {
            return new RedisIngest($app->make(Storage::class));
        }

        if ($driver === 'http') {
            return new HttpIngest;
        }

        $ingest = $app->make($driver);

        if (! $ingest instanceof Ingest) {
            throw new \InvalidArgumentException("APM ingest [{$driver}] must implement ".Ingest::class.'.');
        }

        return $ingest;
    }

    protected function bootApm(): void
    {
        if (! config('vigilance.apm.enabled', true)) {
            return;
        }

        $apm = $this->app->make(Apm::class);

        $apm->register((array) config('vigilance.apm.recorders', []));

        // Flush in the terminate phase — after the response is sent — so APM
        // never adds request latency.
        if ($this->app->runningInConsole()) {
            $this->app->make(Kernel::class)
                ->whenCommandLifecycleIsLongerThan(-1, fn () => $apm->ingest());
        } else {
            $this->app->make(\Illuminate\Contracts\Http\Kernel::class)
                ->whenRequestLifecycleIsLongerThan(-1, fn () => $apm->ingest());
        }

        $events = $this->app->make('events');
        $events->listen(Looping::class, fn () => $apm->ingest());
        $events->listen(WorkerStopping::class, fn () => $apm->ingest());

        // Octane: re-bind the singleton to the current request sandbox.
        if (class_exists('Laravel\Octane\Events\RequestReceived')) {
            foreach ([
                'Laravel\Octane\Events\RequestReceived',
                'Laravel\Octane\Events\TaskReceived',
                'Laravel\Octane\Events\TickReceived',
            ] as $event) {
                $events->listen($event, fn ($e) => $apm->setContainer($e->sandbox));
            }
        }
    }

    public function boot(): void
    {
        $this->registerPublishing();

        // Migrations are auto-loaded so a plain `composer require` + `migrate`
        // works with zero configuration.
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'vigilance');

        // @vigilanceRum — host apps drop this in their layout <head> to emit the
        // RUM beacon (renders nothing unless vigilance.rum.enabled is true).
        Blade::directive(
            'vigilanceRum',
            static fn (): string => "<?php echo view('vigilance::rum')->render(); ?>",
        );

        // @vigilancePoll('5s') — how a dashboard page keeps itself current.
        //
        // Normally the page's own poll interval. With realtime on, pages refresh
        // from a broadcast (see ListensForUpdates) and the timer drops back to a
        // slow safety net: keeping the fast poll as well would mean hitting the
        // database on a timer AND re-rendering on every broadcast, which is the
        // opposite of the point. The slow poll stays because a dropped socket
        // must not leave the dashboard frozen and confidently wrong.
        //
        // Namespaced deliberately: a bare @live would be a landmine the day
        // Livewire adds a directive by that name.
        Blade::directive('vigilancePoll', static function (string $expression): string {
            return "<?php echo config('vigilance.realtime.enabled', false)
                ? 'wire:poll.visible.120s'
                : 'wire:poll.visible.'.{$expression}; ?>";
        });

        if (config('vigilance.enabled', true)) {
            $this->registerCapture();

            if (config('vigilance.issues.enabled', true)) {
                $this->registerIssueCapture();
                $this->registerBreadcrumbs();
            }
        }

        $this->registerAssets();
        $this->registerRealtime();
        $this->registerRoutes();
        $this->registerRum();
        $this->registerFeedback();
        $this->registerLivewire();
        $this->registerCommands();
        $this->registerAbout();
        $this->registerStateReset();
        $this->bootApm();
        $this->bootTracing();
        $this->bootLogs();
        $this->bootMcp();
    }

    /**
     * Expose Vigilance's data to an AI agent over MCP (the laravel/mcp package):
     * a local stdio server run with `php artisan mcp:start <name>`, plus an
     * optional HTTP server for remote agents. The HTTP server is always wrapped
     * in the dashboard's own authorization on top of its middleware, so it is
     * local-only until access is explicitly granted. No-op unless the feature is
     * enabled in config and laravel/mcp is installed.
     */
    protected function bootMcp(): void
    {
        if (! config('vigilance.mcp.enabled', false)) {
            return;
        }

        if (! class_exists(Mcp::class)) {
            return;
        }

        Mcp::local(
            (string) config('vigilance.mcp.name', 'vigilance'),
            VigilanceServer::class,
        );

        if (config('vigilance.mcp.web.enabled', false)) {
            Mcp::web(
                (string) config('vigilance.mcp.web.path', 'vigilance/mcp'),
                VigilanceServer::class,
            )->middleware(array_merge(
                (array) config('vigilance.mcp.web.middleware', ['web']),
                [Authorize::class],
            ));
        }
    }

    /**
     * Capture application logs into the searchable explorer, correlated to the
     * in-flight trace. Buffered in memory and flushed AFTER the response is sent
     * (same posture as APM), so log capture adds no request latency. Off by
     * default — it writes a row per qualifying log line.
     */
    protected function bootLogs(): void
    {
        if (! config('vigilance.logs.enabled', false)) {
            return;
        }

        $collector = $this->app->make(LogCollector::class);
        $collector->register();

        if ($this->app->runningInConsole()) {
            $this->app->make(Kernel::class)
                ->whenCommandLifecycleIsLongerThan(-1, fn () => $collector->flush());
        } else {
            $this->app->make(\Illuminate\Contracts\Http\Kernel::class)
                ->whenRequestLifecycleIsLongerThan(-1, fn () => $collector->flush());
        }

        $events = $this->app->make('events');
        $events->listen(Looping::class, fn () => $collector->flush());
        $events->listen(WorkerStopping::class, fn () => $collector->flush());

        // Octane: rebind to the request sandbox and drop any buffered logs.
        if (class_exists('Laravel\Octane\Events\RequestReceived')) {
            foreach ([
                'Laravel\Octane\Events\RequestReceived',
                'Laravel\Octane\Events\TaskReceived',
                'Laravel\Octane\Events\TickReceived',
            ] as $event) {
                $events->listen($event, function ($e) use ($collector) {
                    $collector->setContainer($e->sandbox);
                    $collector->discard();
                });
            }
        }
    }

    /**
     * Route HTTP-request and manually-reported exceptions into the unified
     * Issues inbox. Queue/command failures are grouped by the run capture, so
     * we only cover the layers it doesn't (avoiding double counting).
     */
    protected function registerIssueCapture(): void
    {
        $capture = $this->app->make(IssueCapture::class);

        $this->app->make(ExceptionHandler::class)
            ->reportable(function (\Throwable $e) use ($capture) {
                if (! $this->app->runningInConsole()) {
                    $capture->capture($e, 'request');
                }
            });

        $this->app->make('events')->listen(
            ExceptionReported::class,
            fn ($event) => $capture->capture($event->exception, 'reported'),
        );
    }

    /**
     * Feed the breadcrumb trail: record log lines automatically (so an error's
     * issue shows the logs that preceded it) and clear the trail at each job
     * boundary. Request boundaries are handled by Vigilance::flushState().
     */
    protected function registerBreadcrumbs(): void
    {
        if (! config('vigilance.issues.breadcrumbs.enabled', true)) {
            return;
        }

        $events = $this->app->make('events');

        if (config('vigilance.issues.breadcrumbs.log', true)) {
            $events->listen(MessageLogged::class, function ($event): void {
                try {
                    if (DeprecationNotice::shouldSkip($event)) {
                        return;
                    }

                    $this->app->make(Breadcrumbs::class)->add(
                        (string) $event->message,
                        category: 'log',
                        level: (string) $event->level,
                    );
                } catch (\Throwable) {
                    //
                }
            });
        }

        $events->listen(JobProcessing::class, function (): void {
            try {
                $this->app->make(Breadcrumbs::class)->clear();
            } catch (\Throwable) {
                //
            }
        });
    }

    protected function bootTracing(): void
    {
        // Instrumentation has to be wired at boot to exist at all, so it is also
        // wired when incident mode is available to switch tracing on later —
        // otherwise engaging the switch would produce nothing, because the
        // listeners and middleware were never registered. Tracer::enabled() is
        // the runtime gate; with tracing off and nothing engaged, every hook
        // short-circuits on a null check.
        $incidentModeCanTrace = config('vigilance.incident_mode.enabled', false)
            && config('vigilance.incident_mode.tracing', true);

        if (! config('vigilance.tracing.enabled', false) && ! $incidentModeCanTrace) {
            return;
        }

        /** @var Tracer $tracer */
        $tracer = $this->app->make(Tracer::class);
        $events = $this->app->make('events');

        // --- Root traces ---------------------------------------------------
        if (config('vigilance.tracing.capture.requests', true)) {
            $app = $this->app;
            $prepend = fn ($kernel) => $kernel->prependMiddleware(TraceRequests::class);
            $app->afterResolving(\Illuminate\Contracts\Http\Kernel::class, $prepend);
            if ($app->resolved(\Illuminate\Contracts\Http\Kernel::class)) {
                $prepend($app->make(\Illuminate\Contracts\Http\Kernel::class));
            }
        }

        if (config('vigilance.tracing.capture.jobs', true)) {
            $events->listen(JobProcessing::class, fn ($e) => $tracer->rescue(
                function () use ($tracer, $e) {
                    // Continue the trace from the request/job that dispatched this
                    // one (the traceparent is carried on the job payload), so the
                    // job links back to what enqueued it across the queue boundary.
                    $tracer->continueFrom($e->job->payload()['vigilance_traceparent'] ?? null);

                    $tracer->start('job', $e->job->resolveName(), null, [
                        'connection' => $e->connectionName,
                        'queue' => $e->job->getQueue(),
                    ]);
                }
            ));
            $events->listen(JobProcessed::class, fn () => $tracer->finish('ok'));
            $events->listen(JobFailed::class, fn () => $tracer->finish('error'));
        }

        if (config('vigilance.tracing.capture.commands', false)) {
            $events->listen(CommandStarting::class, function ($e) use ($tracer) {
                $name = (string) ($e->command ?: 'command');
                if (! Vigilance::ignoresCommand($name)) {
                    $tracer->rescue(fn () => $tracer->start('command', $name));
                }
            });
            $events->listen(CommandFinished::class, fn ($e) => $tracer->finish(
                ((int) ($e->exitCode ?? 0)) !== 0 ? 'error' : 'ok'
            ));
        }

        // --- Distributed propagation --------------------------------------
        // Emit a W3C traceparent on outgoing HTTP so downstream services can
        // continue the trace (globalRequestMiddleware exists on the Http client
        // factory in all supported Laravel versions). Only when a trace is live.
        if (config('vigilance.tracing.propagation', true)) {
            Http::globalRequestMiddleware(function ($request) use ($tracer) {
                try {
                    if (! $request->hasHeader('traceparent') && ($tp = $tracer->traceparent()) !== null) {
                        return $request->withHeader('traceparent', $tp);
                    }
                } catch (\Throwable) {
                    // Propagation is best-effort; never break the outgoing call.
                }

                return $request;
            });
        }

        // --- Child spans ---------------------------------------------------
        if (config('vigilance.tracing.spans.queries', true)) {
            $events->listen(QueryExecuted::class, function ($e) use ($tracer) {
                if ($tracer->sampling()) {
                    $tracer->rescue(fn () => $tracer->spanForDuration('query', $e->sql, (float) $e->time, array_filter([
                        'connection' => $e->connectionName,
                        // The app line that ran this query — so an N+1 points
                        // straight at the offending code.
                        'caller' => CodeLocation::caller(),
                    ], fn ($v) => $v !== null)));
                }
            });
        }

        if (config('vigilance.tracing.spans.cache', true)) {
            $events->listen([
                CacheHit::class,
                CacheMissed::class,
            ], function ($e) use ($tracer) {
                if (! $tracer->sampling()) {
                    return;
                }
                $hit = $e instanceof CacheHit;
                $now = microtime(true);
                $tracer->rescue(fn () => $tracer->span('cache', ($hit ? 'hit ' : 'miss ').$e->key, $now, $now, [
                    'hit' => $hit,
                    'store' => $e->storeName,
                ]));
            });
        }

        if (config('vigilance.tracing.spans.http', true)) {
            $app = $this->app;
            $install = fn ($factory) => $factory->globalMiddleware($this->traceHttpMiddleware($tracer));
            $app->afterResolving(Factory::class, $install);
            if ($app->resolved(Factory::class)) {
                $install($app->make(Factory::class));
            }
        }

        if (config('vigilance.tracing.spans.redis', true)) {
            $events->listen(CommandExecuted::class, function ($e) use ($tracer) {
                if ($tracer->sampling()) {
                    $tracer->rescue(fn () => $tracer->spanForDuration('redis', strtoupper((string) $e->command), (float) $e->time, [
                        'connection' => $e->connectionName,
                    ]));
                }
            });
        }

        if (config('vigilance.tracing.spans.mail', true)) {
            $events->listen(MessageSent::class, function () use ($tracer) {
                if ($tracer->sampling()) {
                    $now = microtime(true);
                    $tracer->rescue(fn () => $tracer->span('mail', 'mail sent', $now, $now));
                }
            });
        }

        if (config('vigilance.tracing.spans.notifications', true)) {
            $events->listen(NotificationSent::class, function ($e) use ($tracer) {
                if ($tracer->sampling()) {
                    $now = microtime(true);
                    $tracer->rescue(fn () => $tracer->span('notification', 'notify '.(string) $e->channel, $now, $now, [
                        'channel' => $e->channel,
                    ]));
                }
            });
        }

        // Octane: rebind container + drop any in-flight trace per request.
        if (class_exists('Laravel\Octane\Events\RequestReceived')) {
            foreach ([
                'Laravel\Octane\Events\RequestReceived',
                'Laravel\Octane\Events\TaskReceived',
                'Laravel\Octane\Events\TickReceived',
            ] as $event) {
                $events->listen($event, function ($e) use ($tracer) {
                    $tracer->setContainer($e->sandbox);
                    $tracer->flush();
                });
            }
        }
    }

    /**
     * Guzzle global middleware that records an outgoing-HTTP span when a trace
     * is active.
     */
    protected function traceHttpMiddleware(Tracer $tracer): callable
    {
        return fn (callable $handler) => function ($request, array $options) use ($handler, $tracer) {
            $start = microtime(true);

            $record = function (?int $status) use ($request, $start, $tracer) {
                if ($tracer->sampling()) {
                    $tracer->rescue(fn () => $tracer->span(
                        'http',
                        $request->getMethod().' '.(string) $request->getUri(),
                        $start,
                        microtime(true),
                        $status !== null ? ['status' => $status] : [],
                    ));
                }
            };

            return $handler($request, $options)->then(
                function ($response) use ($record) {
                    $record($response->getStatusCode());

                    return $response;
                },
                function ($reason) use ($record) {
                    $record(null);

                    return new RejectedPromise($reason);
                },
            );
        };
    }

    protected function registerAbout(): void
    {
        if (! class_exists(AboutCommand::class)) {
            return;
        }

        AboutCommand::add('Vigilance', fn () => [
            'Version' => Vigilance::$version,
            'Enabled' => config('vigilance.enabled') ? '<fg=green;options=bold>ENABLED</>' : 'OFF',
            'Dashboard' => '/'.config('vigilance.path', 'vigilance'),
            'Storage connection' => config('vigilance.storage.connection') ?: config('database.default'),
            'Sample rate' => (string) config('vigilance.capture.sample_rate', 1.0),
            'Manual control' => config('vigilance.control.enabled') ? 'enabled' : 'disabled',
            'APM' => config('vigilance.apm.enabled') ? '<fg=green;options=bold>enabled</>' : 'off',
            'Tracing' => config('vigilance.tracing.enabled') ? '<fg=green;options=bold>enabled</>' : 'off',
        ]);
    }

    protected function registerStateReset(): void
    {
        if (! class_exists('Laravel\Octane\Events\RequestReceived')) {
            return;
        }

        $events = $this->app['events'];

        foreach ([
            'Laravel\Octane\Events\RequestReceived',
            'Laravel\Octane\Events\TaskReceived',
            'Laravel\Octane\Events\TickReceived',
        ] as $event) {
            $events->listen($event, function () {
                Vigilance::flushState();
                ControlGate::flush();
                $this->app->make(Recorder::class)->flushStack();
            });
        }
    }

    protected function registerCapture(): void
    {
        $recorder = $this->app->make(Recorder::class);

        if (config('vigilance.capture.jobs', true)) {
            (new JobCapture($recorder))->register();
        }

        if (config('vigilance.capture.commands', true)) {
            (new CommandCapture($recorder))->register();
        }

        if (config('vigilance.capture.schedule', true)) {
            (new ScheduleCapture($recorder))->register();
        }
    }

    /**
     * Authorise the dashboard's private broadcast channel with the same gate
     * that guards the dashboard itself. Anything less would let a socket
     * subscriber learn about production activity the HTTP routes would refuse
     * to show them.
     */
    protected function registerRealtime(): void
    {
        if (! config('vigilance.realtime.enabled', false)) {
            return;
        }

        try {
            Broadcast::channel(
                (string) config('vigilance.realtime.channel', 'vigilance'),
                static fn ($user) => Vigilance::check(request()),
            );
        } catch (\Throwable) {
            // An app with no broadcasting configured must not fail to boot just
            // because this flag is on.
        }
    }

    protected function registerAssets(): void
    {
        // The bundled assets are served unauthenticated (they carry no data) so
        // they always load, independent of the dashboard authorization gate.
        Route::group([
            'domain' => config('vigilance.domain'),
            'prefix' => config('vigilance.path', 'vigilance'),
            'as' => 'vigilance.assets.',
        ], function () {
            Route::get('vigilance.css', [AssetController::class, 'css'])->name('css');
            Route::get('vigilance.js', [AssetController::class, 'js'])->name('js');
        });
    }

    /**
     * Register the public, throttled RUM beacon ingest endpoint. Opt-in and
     * deliberately outside the dashboard Authorize gate (browsers post without
     * dashboard auth); throttled and strictly validated in the controller.
     */
    protected function registerRum(): void
    {
        if (! config('vigilance.rum.enabled', false)) {
            return;
        }

        Route::group([
            'domain' => config('vigilance.domain'),
            'prefix' => config('vigilance.path', 'vigilance'),
            'middleware' => ['throttle:'.config('vigilance.rum.throttle', '120,1')],
            'as' => 'vigilance.rum.',
        ], function () {
            Route::post('rum', [RumController::class, 'store'])->name('store');
        });
    }

    protected function registerFeedback(): void
    {
        if (! config('vigilance.feedback.enabled', false)) {
            return;
        }

        Route::group([
            'domain' => config('vigilance.domain'),
            'prefix' => config('vigilance.path', 'vigilance'),
            'middleware' => ['throttle:'.config('vigilance.feedback.throttle', '30,1')],
            'as' => 'vigilance.feedback.',
        ], function () {
            Route::post('feedback', [FeedbackController::class, 'store'])->name('store');
        });
    }

    protected function registerRoutes(): void
    {
        $routes = __DIR__.'/../routes/web.php';

        if (! file_exists($routes)) {
            return;
        }

        Route::group([
            'domain' => config('vigilance.domain'),
            'prefix' => config('vigilance.path', 'vigilance'),
            'middleware' => array_merge(
                (array) config('vigilance.middleware', ['web']),
                [Authorize::class],
            ),
            'as' => 'vigilance.',
        ], function () use ($routes) {
            require $routes;
        });
    }

    protected function registerLivewire(): void
    {
        if (! class_exists(Livewire::class)) {
            return;
        }

        foreach ($this->livewireComponents() as $alias => $class) {
            if (class_exists($class)) {
                Livewire::component($alias, $class);
            }
        }
    }

    /** @return array<string, class-string> */
    protected function livewireComponents(): array
    {
        return [
            'vigilance.overview' => Overview::class,
            'vigilance.apm' => ApmPage::class,
            'vigilance.apm-card' => ApmCard::class,
            'vigilance.traces' => Traces::class,
            'vigilance.trace-detail' => TraceDetail::class,
            'vigilance.runs' => Runs::class,
            'vigilance.routes' => Routes::class,
            'vigilance.vitals' => Vitals::class,
            'vigilance.slos' => Slos::class,
            'vigilance.incidents' => Incidents::class,
            'vigilance.releases' => Releases::class,
            'vigilance.custom' => Custom::class,
            'vigilance.logs' => LogsPage::class,
            'vigilance.run-detail' => RunDetail::class,
            'vigilance.failures' => Failures::class,
            'vigilance.issue-detail' => IssueDetail::class,
            'vigilance.tags' => Tags::class,
            'vigilance.dispatcher' => Dispatcher::class,
            'vigilance.command-runner' => CommandRunner::class,
            'vigilance.schedule' => Schedule::class,
            'vigilance.workload' => Workload::class,
            'vigilance.workers' => Workers::class,
            'vigilance.pending' => Pending::class,
            'vigilance.batches' => Batches::class,
            'vigilance.metrics' => Metrics::class,
            'vigilance.metric-detail' => MetricDetail::class,
            'vigilance.usage' => Usage::class,
            'vigilance.staged-changes' => StagedChangesBanner::class,
            'vigilance.incident-mode' => IncidentModeBanner::class,
        ];
    }

    protected function registerCommands(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $commands = array_filter([
            InstallCommand::class,
            DoctorCommand::class,
            PruneCommand::class,
            SnapshotCommand::class,
            ScheduleSyncCommand::class,
            SuperviseCommand::class,
            PauseCommand::class,
            ContinueCommand::class,
            RestartCommand::class,
            TerminateCommand::class,
            StatusCommand::class,
            CheckCommand::class,
            WorkCommand::class,
            DeployCommand::class,
            HealthCommand::class,
            SourcemapCommand::class,
            MaintenanceCommand::class,
        ], 'class_exists');

        $this->commands($commands);
    }

    protected function registerPublishing(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishes([
            __DIR__.'/../config/vigilance.php' => config_path('vigilance.php'),
        ], 'vigilance-config');

        $this->publishes([
            __DIR__.'/../stubs/VigilanceServiceProvider.stub' => app_path('Providers/VigilanceServiceProvider.php'),
        ], 'vigilance-provider');

        // The APM dashboard layout (and any view) can be published and edited to
        // rearrange / resize / drop / add cards.
        $this->publishes([
            __DIR__.'/../resources/views' => resource_path('views/vendor/vigilance'),
        ], 'vigilance-views');
    }
}
