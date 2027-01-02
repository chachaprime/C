<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminActivityAuditController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['sometimes', 'string', 'max:120'],
            'action' => ['sometimes', 'string', 'max:100'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $events = DB::table('audit_logs as logs')
            ->leftJoin('users', 'users.id', '=', 'logs.user_id')
            ->select([
                'logs.id', 'logs.user_id', 'logs.action', 'logs.subject_type',
                'logs.subject_id', 'logs.metadata', 'logs.ip_address',
                'logs.user_agent', 'logs.created_at', 'users.name as user_name',
                'users.email as user_email',
            ])
            ->when($filters['search'] ?? null, function ($query, string $term): void {
                $query->where(function ($nested) use ($term): void {
                    $nested->where('users.name', 'like', "%{$term}%")
                        ->orWhere('users.email', 'like', "%{$term}%")
                        ->orWhere('logs.action', 'like', "%{$term}%");
                });
            })
            ->when($filters['action'] ?? null, fn ($query, string $action) => $query->where('logs.action', $action))
            ->when($filters['from'] ?? null, fn ($query, string $date) => $query->whereDate('logs.created_at', '>=', $date))
            ->when($filters['to'] ?? null, fn ($query, string $date) => $query->whereDate('logs.created_at', '<=', $date))
            ->orderByDesc('logs.created_at')
            ->orderByDesc('logs.id')
            ->paginate($filters['per_page'] ?? 25);

        return response()->json([
            'events' => $events,
            'actions' => DB::table('audit_logs')->select('action')->distinct()->orderBy('action')->pluck('action'),
            'notice' => 'This feed contains events recorded by the application. It is not a complete historical record of activity before audit instrumentation was enabled.',
        ]);
    }
}
