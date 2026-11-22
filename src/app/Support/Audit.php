<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\Site;
use Illuminate\Database\Eloquent\Model;

/**
 * The audit log: Audit::record('site.updated', $site, Audit::dirty($site)).
 * Secrets never reach the log: any field whose name looks like one is stored as "changed".
 */
class Audit
{
    public const REDACTED = 'changed';

    /** Field names that hold secrets: passwords, keys, tokens, webhook addresses, logins. */
    private const SECRET = '/(password|passwd|secret|token|credential|auth|webhook|dsn|(^|_)key($|_)|^url$|logo)/i';

    public static function record(string $action, ?Model $subject = null, array $changes = [], ?string $label = null): void
    {
        try {
            $request = ! app()->runningInConsole() || app()->runningUnitTests() ? request() : null;
            $siteId = match (true) {
                $subject instanceof Site => $subject->id,
                $subject !== null && isset($subject->site_id) => (int) $subject->site_id,
                default => null,
            };
            AuditLog::create([
                'user_id' => auth()->id(),
                'action' => $action,
                'subject_type' => $subject ? class_basename($subject) : null,
                'subject_id' => $subject?->getKey(),
                'subject_label' => self::cut($label ?? self::labelOf($subject), 200),
                'site_id' => $siteId,
                'changes' => $changes ? self::redact($changes) : null,
                'ip' => $request ? self::cut(ClientIp::of($request), 45) : null,
                'user_agent' => $request ? self::cut((string) $request->userAgent(), 255) : null,
            ]);
        } catch (\Throwable $e) {
            // A broken audit table must never stop the change itself, but it should be noticed.
            report($e);
        }
    }

    /** Changed fields of a model that has been filled but not saved yet: ['field' => [from, to]]. Call before save(). */
    public static function dirty(Model $model, array $except = ['updated_at']): array
    {
        $out = [];
        foreach ($model->getDirty() as $field => $new) {
            if (in_array($field, $except, true)) {
                continue;
            }
            $out[$field] = self::change($model->getOriginal($field), $model->getAttribute($field));
        }

        return $out;
    }

    /** One field's before and after. */
    public static function change(mixed $from, mixed $to): array
    {
        return ['from' => $from, 'to' => $to];
    }

    /** A before/after pair for each key whose value differs. */
    public static function diff(array $before, array $after): array
    {
        $out = [];
        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $k) {
            if (($before[$k] ?? null) != ($after[$k] ?? null)) {
                $out[$k] = self::change($before[$k] ?? null, $after[$k] ?? null);
            }
        }

        return $out;
    }

    /** Replace secrets with "changed" and shorten long values, at any depth. */
    public static function redact(array $data): array
    {
        $out = [];
        foreach ($data as $k => $v) {
            if (is_string($k) && preg_match(self::SECRET, $k)) {
                $out[$k] = self::REDACTED;
            } elseif (is_array($v)) {
                $out[$k] = self::redact($v);
            } elseif (is_string($v)) {
                $out[$k] = self::cut($v, 300);
            } elseif (is_scalar($v) || $v === null) {
                $out[$k] = $v;
            } elseif ($v instanceof \DateTimeInterface) {
                $out[$k] = $v->format('c');
            } else {
                $out[$k] = (string) json_encode($v);
            }
        }

        return $out;
    }

    private static function labelOf(?Model $m): ?string
    {
        return $m ? ($m->name ?? $m->label ?? $m->release ?? $m->email ?? null) : null;
    }

    private static function cut(?string $s, int $n): ?string
    {
        return $s === null ? null : mb_substr($s, 0, $n);
    }
}
