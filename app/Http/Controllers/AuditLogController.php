<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Inertia\Inertia;

class AuditLogController extends Controller
{
    private const PER_PAGE = 25;

    public function index(Request $request)
    {
        $startDate = $this->validDate($request->input('start_date')) ?? now()->toDateString();
        $endDate = $this->validDate($request->input('end_date')) ?? $startDate;

        if ($endDate < $startDate) {
            [$startDate, $endDate] = [$endDate, $startDate];
        }

        $event = in_array($request->input('event'), ['created', 'updated', 'deleted'], true)
            ? $request->input('event')
            : null;
        $module = $request->input('module') ?: null;
        $search = trim((string) $request->input('search', ''));

        $logs = AuditLog::query()
            ->whereBetween('created_at', [
                Carbon::parse($startDate)->startOfDay(),
                Carbon::parse($endDate)->endOfDay(),
            ])
            ->when($event, fn ($q) => $q->where('event', $event))
            ->when($module, fn ($q) => $q->where('module', $module))
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($q) use ($search) {
                    $q->where('user_name', 'like', "%{$search}%")
                        ->orWhere('record_label', 'like', "%{$search}%")
                        ->orWhere('auditable_id', $search);
                });
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString()
            ->through(fn (AuditLog $log) => [
                'id' => $log->id,
                'created_at' => $log->created_at?->format('Y-m-d H:i:s'),
                'user_name' => $log->user_name,
                'user_role' => $log->user_role !== null
                    ? (User::roles()[$log->user_role] ?? null)
                    : null,
                'event' => $log->event,
                'module' => $log->module,
                'record_id' => $log->auditable_id,
                'record_label' => $log->record_label,
                'changes' => $this->changes($log),
                'ip_address' => $log->ip_address,
                'url' => $log->url,
            ]);

        return Inertia::render('AuditLogs/Index', [
            'logs' => $logs,
            'modules' => AuditLog::query()->distinct()->orderBy('module')->pluck('module'),
            'filters' => [
                'start_date' => $startDate,
                'end_date' => $endDate,
                'event' => $event,
                'module' => $module,
                'search' => $search,
            ],
        ]);
    }

    /**
     * One row per field: original and new value side by side.
     */
    private function changes(AuditLog $log): array
    {
        $old = $log->old_values ?? [];
        $new = $log->new_values ?? [];
        $fields = array_unique(array_merge(array_keys($old), array_keys($new)));

        return array_map(fn ($field) => [
            'field' => $field,
            'old' => $old[$field] ?? null,
            'new' => $new[$field] ?? null,
        ], array_values($fields));
    }

    private function validDate($value): ?string
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            return Carbon::createFromFormat('!Y-m-d', $value)->toDateString();
        } catch (\Throwable $e) {
            return null;
        }
    }
}
