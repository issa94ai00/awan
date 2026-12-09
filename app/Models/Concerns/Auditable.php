<?php

namespace App\Models\Concerns;

use App\Models\AuditLog;
use App\Services\AuditService;

/**
 * Writes a create / update / delete line to the audit log for a model, with
 * the old and new values of what changed.
 *
 * Done on the model rather than in controllers so a change is recorded however
 * it arrives: the admin API, the field API, a service, a console command.
 *
 * A model sets `$auditModule` (an AuditLog::MODULE_* value) and may set:
 *  - `$auditOnly`   attributes worth recording; changes to anything else are ignored
 *  - `$auditIgnore` attributes never recorded (counters, caches, timestamps)
 *
 * A failure to write the log is reported but never blocks the business write.
 */
trait Auditable
{
    public static function bootAuditable(): void
    {
        static::created(fn ($m) => $m->writeAudit(AuditLog::ACTION_CREATE, null, $m->auditSnapshot($m->getAttributes())));

        static::updated(function ($m) {
            $changes = $m->auditSnapshot($m->getChanges());
            if ($changes === []) {
                return;
            }
            $old = array_intersect_key($m->getRawOriginal(), $changes);
            $m->writeAudit(AuditLog::ACTION_UPDATE, $old, $changes);
        });

        static::deleted(fn ($m) => $m->writeAudit(AuditLog::ACTION_DELETE, $m->auditSnapshot($m->getRawOriginal()), null));
    }

    /** @param array<string,mixed> $attributes */
    private function auditSnapshot(array $attributes): array
    {
        $skip = array_merge(['created_at', 'updated_at', 'deleted_at', 'remember_token'], $this->auditIgnore ?? []);
        $attributes = array_diff_key($attributes, array_flip($skip));

        if (! empty($this->auditOnly)) {
            $attributes = array_intersect_key($attributes, array_flip($this->auditOnly));
        }

        return $attributes;
    }

    private function writeAudit(string $action, ?array $old, ?array $new): void
    {
        try {
            app(AuditService::class)->log(
                $action,
                strtolower(class_basename($this)),
                $this->getKey(),
                class_basename($this).' #'.$this->getKey(),
                $old,
                $new,
                $this->auditModule ?? AuditLog::MODULE_FINANCE,
            );
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
