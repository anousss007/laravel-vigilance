<?php

namespace Vigilance\Support;

use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Log\Events\MessageLogged;
use Throwable;
use WeakMap;

/**
 * Recognises the deprecation notices Laravel writes to its "deprecations" log
 * channel, so the log explorer, the APM log counts and error breadcrumbs can
 * leave them out.
 *
 * A single deprecated call in a framework or vendor hot path (e.g. one hit on
 * every response) otherwise turns into a captured warning per request: noise in
 * the explorer, an inflated warning count, and breadcrumbs crowding out the
 * lines that explain an error. The app's own deprecations channel (file, null,
 * …) is untouched — only Vigilance stops recording them.
 *
 * MessageLogged carries no channel, so the notice is recognised by its origin:
 * Laravel emits it from HandleExceptions::handleDeprecationError(), always at
 * "warning". The stack is only inspected for warnings, and the verdict is
 * cached per event so every listener of the same record shares one lookup.
 */
class DeprecationNotice
{
    /** @var WeakMap<MessageLogged, bool>|null */
    protected static ?WeakMap $verdicts = null;

    /**
     * True when the record is a framework deprecation notice that should not be
     * captured (i.e. capture of deprecations is not switched on).
     */
    public static function shouldSkip(MessageLogged $event): bool
    {
        if ((string) $event->level !== 'warning') {
            return false;
        }

        try {
            if ((bool) config('vigilance.capture_deprecations', false)) {
                return false;
            }
        } catch (Throwable) {
            // No config available: fall through to the default (skip).
        }

        return static::is($event);
    }

    public static function is(MessageLogged $event): bool
    {
        if ((string) $event->level !== 'warning') {
            return false;
        }

        $verdicts = static::$verdicts ??= new WeakMap;

        return $verdicts[$event] ??= static::emittedByDeprecationHandler();
    }

    protected static function emittedByDeprecationHandler(): bool
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 40) as $frame) {
            if ($frame['function'] === 'handleDeprecationError'
                && is_a($frame['class'] ?? '', HandleExceptions::class, true)) {
                return true;
            }
        }

        return false;
    }
}
