<?php

namespace App\Mcp\Tools;

use App\Models\LabTask;
use App\Models\User;
use App\Support\LabTasks;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;

/**
 * Tools that queue lab work. They only appear for tokens with the mcp:run
 * ability, held by someone allowed to run lab tests from the dashboard.
 */
abstract class ActionTool extends PerfWatchTool
{
    public function shouldRegister(Request $request): bool
    {
        return self::canRun($request->user());
    }

    public static function canRun(mixed $user): bool
    {
        return $user instanceof User && $user->canRunLab() && $user->tokenCan('mcp:run');
    }

    /** Actions an assistant may start per user per hour, so a runaway or misled assistant can't flood the lab worker. */
    public const PER_HOUR = 20;

    /** The same check as shouldRegister, again when called, in case the tool list is stale. */
    protected function authorised(Request $request): User
    {
        $user = $this->user($request);
        if (! self::canRun($user)) {
            throw new AuthorizationException('This token can only read. Create a token with "Can run lab tests" ticked on the Account page.');
        }

        return $user;
    }

    /** authorised(), then the hourly limit. */
    protected function runner(Request $request): User
    {
        $user = $this->authorised($request);
        $key = 'mcp-run:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, self::PER_HOUR)) {
            $wait = (int) ceil(RateLimiter::availableIn($key) / 60);
            throw ValidationException::withMessages(['site' => 'Too many lab actions from assistants in the last hour (limit '.self::PER_HOUR.'). Try again in about '.$wait.' minutes, or start it from the dashboard.']);
        }
        RateLimiter::hit($key, 3600);

        return $user;
    }

    /** A task's state, without its spec (which can hold staging sign-in details). */
    protected static function task(LabTask $task): array
    {

        return [
            'task_id' => $task->id, 'kind' => $task->kind, 'name' => self::clip($task->name),
            'status' => $task->status, 'verdict' => $task->verdict,
            'summary' => LabTasks::summaryLine($task),
            'created_at' => $task->created_at?->toIso8601ZuluString(), 'finished_at' => $task->finished_at?->toIso8601ZuluString(),
            'dashboard_url' => match ($task->kind) {
                'check' => route('site.check', [$task->site_id, $task->id]),
                'a11y' => route('site.a11y', [$task->site_id, 'scan' => $task->id]),
                default => route('site.experiment', [$task->site_id, $task->id]),
            },
        ];
    }
}
