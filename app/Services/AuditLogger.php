<?php

namespace App\Services;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Writes one audit_logs row per create, update or delete of an audited model.
 * Updates store only the fields that changed, with their original and new
 * values. A failure here is logged and never breaks the user's action.
 */
class AuditLogger
{
    /** Columns never written to the log. */
    private const ALWAYS_EXCLUDED = ['created_at', 'updated_at', 'remember_token'];

    /** Columns whose values are masked; only the fact that they changed is kept. */
    private const MASKED = ['password', 'pin', 'manager_password'];

    /** Longer values (photos, base64, long text) are summarised instead of stored. */
    private const MAX_VALUE_LENGTH = 500;

    public static function record(Model $model, string $event): void
    {
        try {
            [$old, $new] = self::values($model, $event);

            // Saves that change nothing meaningful are not worth a row.
            if ($event === 'updated' && empty($new)) {
                return;
            }

            $user = auth()->user();
            // Artisan commands have no real request; tests and web requests do.
            $request = app()->runningInConsole() && ! app()->runningUnitTests() ? null : request();

            AuditLog::create([
                'user_id' => $user?->id,
                'user_name' => $user?->name ?? 'System',
                'user_role' => $user?->role,
                'event' => $event,
                'module' => self::moduleName($model),
                'auditable_type' => $model->getMorphClass(),
                'auditable_id' => $model->getKey(),
                'record_label' => self::recordLabel($model),
                'old_values' => $old ?: null,
                'new_values' => $new ?: null,
                'ip_address' => $request?->ip(),
                'url' => $request ? Str::limit($request->fullUrl(), 495, '') : null,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Audit log failed: ' . $e->getMessage(), [
                'model' => get_class($model),
                'id' => $model->getKey(),
                'event' => $event,
            ]);
        }
    }

    /**
     * @return array{0: array, 1: array} [old values, new values]
     */
    private static function values(Model $model, string $event): array
    {
        $excluded = array_merge(
            self::ALWAYS_EXCLUDED,
            method_exists($model, 'auditExclude') ? $model->auditExclude() : []
        );

        if ($event === 'created') {
            return [[], self::clean($model->getAttributes(), $excluded)];
        }

        if ($event === 'deleted') {
            return [self::clean($model->getRawOriginal(), $excluded), []];
        }

        $old = [];
        $new = [];

        foreach ($model->getChanges() as $key => $value) {
            if (in_array($key, $excluded, true)) {
                continue;
            }

            $before = $model->getRawOriginal($key);

            // "3000.00" vs 3000 or "1" vs true are not real changes.
            if (self::normalise($before) === self::normalise($value)) {
                continue;
            }

            $old[$key] = self::format($key, $before);
            $new[$key] = self::format($key, $value);
        }

        return [$old, $new];
    }

    private static function clean(array $attributes, array $excluded): array
    {
        $values = [];

        foreach ($attributes as $key => $value) {
            if (in_array($key, $excluded, true) || $value === null || $value === '') {
                continue;
            }

            $values[$key] = self::format($key, $value);
        }

        return $values;
    }

    private static function format(string $key, $value)
    {
        if (in_array($key, self::MASKED, true)) {
            return $value === null ? null : '[hidden]';
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        if (is_array($value) || is_object($value)) {
            $value = json_encode($value);
        }

        if (is_string($value) && mb_strlen($value) > self::MAX_VALUE_LENGTH) {
            return '[long value, ' . mb_strlen($value) . ' characters]';
        }

        return $value;
    }

    private static function normalise($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_numeric($value)) {
            return (string) (0 + $value);
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        return is_scalar($value) ? (string) $value : json_encode($value);
    }

    private static function moduleName(Model $model): string
    {
        if (method_exists($model, 'auditModule')) {
            return $model->auditModule();
        }

        return Str::headline(class_basename($model));
    }

    private static function recordLabel(Model $model): ?string
    {
        if (method_exists($model, 'auditLabel')) {
            return Str::limit((string) $model->auditLabel(), 250);
        }

        foreach (['name', 'order_no', 'label', 'title', 'code', 'voucher_no'] as $attribute) {
            $value = $model->getAttribute($attribute);
            if (is_scalar($value) && $value !== '') {
                return Str::limit((string) $value, 250);
            }
        }

        if ($model->getAttribute('first_name')) {
            return Str::limit(trim($model->first_name . ' ' . $model->last_name), 250);
        }

        return $model->getKey() ? '#' . $model->getKey() : null;
    }
}
