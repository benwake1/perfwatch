<?php

namespace App\Support;

use App\Models\Setting;
use Throwable;

/**
 * How Lighthouse slows the lab test browser down to a mid-range phone.
 * "simulate" loads the page at full speed and works out the slow-phone
 * timings from a model (fast, Lighthouse's and PageSpeed Insights' default).
 * "devtools" really slows the network and CPU while the page loads (slower
 * runs, but the filmstrip and waterfall match the numbers).
 *
 * Chosen in Settings; LAB_THROTTLING in .env is the default. Each job carries
 * it and each run records it, so runs are only compared with runs made the
 * same way.
 */
class LabThrottling
{
    public const SETTING = 'lab_throttling';

    public const METHODS = ['simulate', 'devtools'];

    public static function current(): string
    {
        try {
            $saved = Setting::get(self::SETTING);
        } catch (Throwable) {
            $saved = null;
        }

        return in_array($saved, self::METHODS, true) ? $saved : self::fromEnv();
    }

    public static function fromEnv(): string
    {
        $env = (string) config('perf.lab_throttling');

        return in_array($env, self::METHODS, true) ? $env : 'simulate';
    }

    public static function saved(): bool
    {
        try {
            return in_array(Setting::get(self::SETTING), self::METHODS, true);
        } catch (Throwable) {
            return false;
        }
    }

    public static function label(string $method): string
    {
        return $method === 'devtools' ? 'Applied' : 'Simulated';
    }
}
