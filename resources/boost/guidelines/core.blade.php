## Vigilance

`anousss007/vigilance` is a driver-agnostic **control center** for Laravel queues, jobs, commands and the scheduler: full lifecycle capture, a worker supervisor (a Horizon replacement that runs on **any** queue driver), whole-app APM, per-request/job tracing, manual job/command dispatch, and a full **observability suite** — a unified Issues error tracker, per-route performance (p50/p95/p99 + Apdex), Real User Monitoring of Core Web Vitals, SLOs with error budgets, custom business metrics, a trace-correlated log explorer, rule-based alerting with incident tracking, and an optional **MCP server** that exposes all of this to an AI coding agent. The standalone Livewire dashboard lives at `/vigilance` (configurable via `vigilance.path`). Every option is documented inline in `config/vigilance.php`.

### Conventions (follow these — don't reinvent them)

- **Secure by default.** The dashboard is local-only until the app authorizes it. Grant access with a `viewVigilance` Gate (preferred, like `viewHorizon`) or `Vigilance::auth()`. Never widen `vigilance.middleware` to make it public.
- **Capture is automatic and driver-agnostic.** Jobs, artisan commands and scheduled tasks are recorded from framework events — do **not** add manual logging/tracking around them. Silence noisy work with the `Vigilance\Contracts\ShouldNotBeMonitored` marker or the `except.jobs` / `except.commands` config; don't disable Vigilance globally.
- **Production-bounded by design:** dispatch-time sampling (`capture.sample_rate`; failures are always kept), size caps, secret redaction (`redact`), and an optional dedicated `storage.connection`. Use these knobs instead of writing custom throttling.
- **Isolate storage to protect the app DB.** Vigilance writes to the app's default connection unless `VIGILANCE_DB_CONNECTION` names a dedicated one — prefer a dedicated connection so monitoring never contends with app writes. On **SQLite** this is important (file-level locking → a telemetry burst can cause `database is locked`): give Vigilance its own SQLite file with `'journal_mode' => 'WAL'`. A single SQLite file is one-writer-at-a-time, so at high volume move the connection to MySQL/Postgres or set `VIGILANCE_APM_INGEST=redis` (write-behind). Don't put `vigilance_*` tables in your primary SQLite file.
- **Manual control is OFF by default** (it is effectively remote code execution). Enable with `VIGILANCE_CONTROL_ENABLED=true` and govern it with the `control.jobs` / `control.commands` allowlists. Opt a job in to dashboard dispatch with the `Vigilance\Contracts\Dispatchable` marker; hide a side-effecting job with `Vigilance\Contracts\ShouldNotBeDispatchedManually`.
- **The worker supervisor replaces `queue:work` / Horizon.** Run `php artisan vigilance:supervise` (configured under `vigilance.environments`) as the long-running worker process; it auto-scales on database, redis, sqs and beanstalkd. Do **not** run it against the same queues as Horizon.
- **APM & tracing:** run `php artisan vigilance:check` as a heartbeat on each app server. Tracing is off by default — enable with `VIGILANCE_TRACING=true` (it tail-samples: only slow/errored/sampled traces are stored).
- **Observability is automatic where it can be.** Exceptions (web/queue/command/`Vigilance::report()`) are grouped into the **Issues** inbox and all requests are rolled up per route — no setup. The opt-in layers are: **RUM** (`VIGILANCE_RUM=true` + the `@vigilanceRum` Blade directive in your layout `<head>`), the **log explorer** (`VIGILANCE_LOGS=true`, correlated to traces; Laravel deprecation notices are skipped unless `VIGILANCE_CAPTURE_DEPRECATIONS=true`), and **SLOs** (define them under `vigilance.slos`). Don't hand-roll these — use the built-ins.
- **Custom business metrics** go through `Vigilance::increment($name, $by = 1)` (counter) and `Vigilance::gauge($name, $value)` (gauge); they auto-appear on the Custom Metrics page. Don't build a parallel metrics table.
- **Alerting finds the unknowns too.** On top of the threshold rules, Vigilance alerts on a brand-new error signature (`new_issue`), a resolved issue that regressed (`issue_regression`), metric anomalies vs a dynamic baseline (`anomaly`), and a bad deploy (`deploy_regression`). All evaluate at `vigilance:snapshot` time — don't add your own polling.
- **Release health is the deploy guard.** Record deploys with `php artisan vigilance:deploy --release=...` (set `VIGILANCE_RELEASE` / `app.version` so issues are release-tagged). Vigilance scores each deploy's before/after error-rate & latency on the **Releases** page; a regression fires `deploy_regression` — point a generic webhook at it to auto-roll-back. Upload source maps with `php artisan vigilance:sourcemaps <build-dir> --release=...` so RUM browser errors are symbolicated.
- **Ask what a page *costs*, not just how slow it is.** `VIGILANCE_APM_REQUEST_PROFILE=true` adds Debugbar's counters per route — queries, database time, peak memory, hydrated models — to the Routes page. Off by default because it listens to every query. It exists because tracing structurally cannot answer this: a trace is only kept when sampled/slow/errored, so a route quietly running 180 queries in 400ms never appears there. Pair it with the `heavy_request` alert rule.
- **Mid-incident, engage incident mode** (`VIGILANCE_INCIDENT_MODE=true` to make it available) from the dashboard instead of editing config: it keeps every trace, stops sampling and lowers the log floor for N minutes, then reverts on its own. Never raise `sample_rate` by hand "temporarily" — that is the change nobody reverts.
- **Mute noise from the dashboard, not from config.** The button next to a noisy route / chatty cache key / spammy exception writes a rule that takes effect immediately and can carry an expiry. Reserve `config/vigilance.php` for rules you decide up front.
- **Vigilance watches itself.** `ServerResourceRule` alerts on CPU/RAM/disk per volume, and `MonitoringHealthRule` catches a host that stopped heartbeating or an ingest that stopped writing. The one gap is structural — those rules run *from* `vigilance:snapshot`, so they cannot report the snapshotter dying. Point an uptime check at `php artisan vigilance:doctor`, which exits non-zero when the snapshotter has gone silent.
- **Check what monitoring costs you** on the **Usage** page (`/vigilance/usage`): rows per telemetry type, growth, whether pruning is keeping up, and the config knob that turns each one down.
- **Scale workers on measured wait, not estimated drain.** `auto_scaling_strategy => 'latency'` uses the wait jobs actually experienced (p90 of `wait_ms`) against `target_wait_ms`, and is the only strategy that scales the fleet back *down*. The `time` strategy multiplies backlog by an average runtime, which is meaningless when jobs run 50ms and 50s.
- **Forward telemetry with the `http` ingest exporter** (`apm.ingest.exporters => ['http']` + `VIGILANCE_APM_HTTP_ENDPOINT`) rather than writing a scraper. There is deliberately no Nightwatch driver: it ingests via its own agent and publishes no third-party format.
- **Exclude noisy endpoints once** via `vigilance.ignore_paths` (wildcards like `/admin/*` or `#regex#`) — it drops a path from APM, tracing, RUM and request-error capture together. Prefer it over per-recorder ignore lists.
- **Let the AI query live data over MCP.** With `laravel/mcp` installed and `VIGILANCE_MCP_ENABLED=true`, Vigilance exposes a tool for **every dashboard page** — errors/exceptions, runs & job-metrics, the full APM surface (route performance, slow requests/queries/jobs/outgoing-HTTP, cache, servers, per-user usage), RUM Web Vitals, traces, logs, SLOs, incidents, releases, the worker/queue fleet (workers/queues/pending/schedule/batches/tags) and custom metrics — via `php artisan mcp:start vigilance`. Tools are **read-only** and redacted/size-capped by default; `VIGILANCE_MCP_ALLOW_WRITES=true` adds audited triage tools (resolve/ack/mute/reopen an issue, retry a job). Manual control (dispatch a job / run a command) is **double-gated** — it needs `VIGILANCE_MCP_ALLOW_WRITES=true` AND `VIGILANCE_CONTROL_ENABLED=true` and obeys the `control` allowlist. Two habits worth teaching an agent: call **`suppressions`** before concluding a route has no data (a muted route looks exactly like an idle one), and **`incident-mode`** with `engage` before reproducing a problem so the detail isn't sampled away — it expires on its own. **`footprint`** answers "why is the monitoring database growing". Use this to debug a live app — don't scrape the `vigilance_*` tables by hand. (This is the runtime complement to these guidelines: Boost teaches conventions, MCP serves live data.)

### Authorize the dashboard

@verbatim
<code-snippet name="Grant dashboard access (a service provider's boot method)" lang="php">
use Illuminate\Support\Facades\Gate;

Gate::define('viewVigilance', fn ($user) => $user->isAdmin());
// Or a closure instead of a gate:
// \Vigilance\Vigilance::auth(fn ($request) => $request->user()?->isAdmin());
</code-snippet>
@endverbatim

### Expose a job for manual dispatch from the dashboard

@verbatim
<code-snippet name="Opt a queued job in to manual dispatch" lang="php">
use Illuminate\Contracts\Queue\ShouldQueue;
use Vigilance\Contracts\Dispatchable;

class ProcessPodcast implements ShouldQueue, Dispatchable
{
    public static string $vigilanceLabel = 'Process a podcast';

    // The constructor is reflected to build the dispatch form (scalars, enums,
    // dates, and Eloquent models resolved via findOrFail).
    public function __construct(public Podcast $podcast, public bool $notify = true) {}
}
</code-snippet>
@endverbatim

### Route alerts straight from .env (no service provider needed)

@verbatim
<code-snippet name=".env — where queue-backlog / failure-rate / SLO-burn / health alerts go" lang="ini">
VIGILANCE_ALERT_EMAILS=ops@example.com,cto@example.com
VIGILANCE_SLACK_WEBHOOK=https://hooks.slack.com/services/...
VIGILANCE_DISCORD_WEBHOOK=https://discord.com/api/webhooks/...
VIGILANCE_TEAMS_WEBHOOK=https://outlook.office.com/webhook/...
VIGILANCE_ALERT_WEBHOOKS=https://events.pagerduty.com/...   # one or comma-separated
</code-snippet>
@endverbatim

Prefer code? `Vigilance::routeMailNotificationsTo([...])`, `routeSlackNotificationsTo($url)`, `routeDiscordNotificationsTo($url)`, `routeTeamsNotificationsTo($url)`, `routeWebhooksTo([...])`, or `Vigilance::alertUsing(fn ($alert) => ...)` for a custom channel — an explicit call overrides the `.env` values. Fired alerts are persisted as **incidents** (auto-resolved when they stop recurring) with MTTR on the Incidents page. You're notified **once when an incident opens** (and again only if it escalates or recurs), so a sustained condition doesn't re-alert every window — set `alerts.renotify_minutes` for periodic reminders.

### Record a custom business metric / collect Web Vitals

@verbatim
<code-snippet name="Custom metrics anywhere + RUM in your layout" lang="php">
use Vigilance\Vigilance;

Vigilance::increment('signups');                // counter → Custom Metrics page
Vigilance::gauge('cart_value', $cart->total()); // gauge (avg / peak / min)
</code-snippet>
@endverbatim

@verbatim
<code-snippet name="Enable RUM (VIGILANCE_RUM=true), then in your Blade layout head" lang="blade">
<head>
    {{-- ... --}}
    @vigilanceRum
</head>
</code-snippet>
@endverbatim

### Run the operational processes (instead of queue:work / horizon)

@verbatim
<code-snippet name="Long-running processes" lang="bash">
php artisan vigilance:supervise   # worker supervisor + autoscaler (any driver)
php artisan vigilance:check       # APM heartbeat (one per app server)
</code-snippet>
@endverbatim

### Let an AI agent query Vigilance (MCP)

@verbatim
<code-snippet name="Enable the MCP server, then register it with your AI client" lang="bash">
composer require laravel/mcp          # optional dependency, only needed for MCP
# .env: VIGILANCE_MCP_ENABLED=true    (read-only; add VIGILANCE_MCP_ALLOW_WRITES=true for triage tools)
php artisan mcp:start vigilance       # the stdio command your MCP client launches
</code-snippet>
@endverbatim

### Schedule maintenance

@verbatim
<code-snippet name="routes/console.php (or the scheduler)" lang="php">
use Illuminate\Support\Facades\Schedule;

Schedule::command('vigilance:prune')->daily();           // trim old runs + snapshots
Schedule::command('vigilance:snapshot')->everyFiveMinutes(); // metrics + alert eval
Schedule::command('vigilance:schedule-sync')->hourly();  // keep task monitors current
</code-snippet>
@endverbatim

Other helpers: surface a swallowed exception to the APM exception card with `Vigilance::report($e)`; run code without self-monitoring via `Vigilance::withoutRecording(fn () => ...)`; run `php artisan vigilance:doctor` to diagnose a misconfigured install. For deeper, task-specific patterns (supervisor tuning, custom alert rules, the APM `Ingest` seam), use the **vigilance-development** skill.
