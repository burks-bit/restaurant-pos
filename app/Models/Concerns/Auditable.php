<?php

namespace App\Models\Concerns;

use App\Services\AuditLogger;

/**
 * Records create, update and delete events of the model in audit_logs.
 *
 * Optional on the model:
 * - protected static array $auditEvents = ['updated', 'deleted'];  limit the events
 * - auditExclude(): array   extra columns to leave out
 * - auditModule(): string   module name shown in the log
 * - auditLabel(): string    readable name of the record
 *
 * Only Eloquent model events are seen: bulk query-builder updates such as
 * Model::where(...)->update([...]) are not recorded.
 */
trait Auditable
{
    public static function bootAuditable(): void
    {
        $events = property_exists(static::class, 'auditEvents')
            ? static::$auditEvents
            : ['created', 'updated', 'deleted'];

        foreach ($events as $event) {
            static::registerModelEvent($event, function ($model) use ($event) {
                AuditLogger::record($model, $event);
            });
        }
    }
}
