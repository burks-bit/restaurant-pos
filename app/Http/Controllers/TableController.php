<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Table;
use App\Models\TableSession;
use App\Models\User;
use App\Services\TableService;
use Illuminate\Support\Facades\Log;

class TableController extends Controller
{
    protected $tableService;

    public function __construct(TableService $tableService)
    {
        $this->tableService = $tableService;
    }

    public function index()
    {
        try {
            return $this->tableService->index();
        } catch (\Throwable $e) {
            Log::error('TableController@index failed: ' . $e->getMessage());
            return back()->with('error', 'Failed to load tables.');
        }
    }

    public function store(Request $request)
    {
        try {
            return $this->tableService->store($request);
        } catch (\Throwable $e) {
            Log::error('TableController@store failed: ' . $e->getMessage());
            return back()->with('error', 'Failed to create table.');
        }
    }

    public function update(Request $request, Table $table)
    {
        try {
            return $this->tableService->update($request, $table);
        } catch (\Throwable $e) {
            Log::error('TableController@update failed: ' . $e->getMessage());
            return back()->with('error', 'Failed to update table.');
        }
    }

    public function destroy(Table $table)
    {
        try {
            return $this->tableService->destroy($table);
        } catch (\Throwable $e) {
            Log::error('TableController@destroy failed: ' . $e->getMessage());
            return back()->with('error', 'Failed to delete table.');
        }
    }

    public function get_tables()
    {
        try {
            return $this->tableService->get_tables();
        } catch (\Throwable $e) {
            Log::error('TableController@get_tables failed: ' . $e->getMessage());
            return back()->with('error', 'Failed to load table occupancy.');
        }
    }

    public function get_tables_for_admission(Request $request)
    {
        try {
            return $this->tableService->get_tables_for_admission($request);
        } catch (\Throwable $e) {
            Log::error('TableController@get_tables_for_admission failed: ' . $e->getMessage());
            return back()->with('error', 'Failed to load table occupancy.');
        }
    }

    public function vacantTable(Request $request, Table $table)
    {
        try {
            return $this->tableService->vacantTable($request, $table);
        } catch (\Throwable $e) {
            Log::error('TableController@vacantTable failed: ' . $e->getMessage());
            return response()->json([
                'message' => 'Failed to update table status.'
            ], 500);
        }
    }

    public function cancelQueuedTable(Request $request, Table $table)
    {
        try {
            return $this->tableService->cancelQueuedTable($request, $table);
        } catch (\Throwable $e) {
            Log::error('TableController@cancelQueuedTable failed: ' . $e->getMessage());
            return response()->json([
                'message' => 'Failed to cancel queued table.'
            ], 500);
        }
    }

    public function assignTable(Request $request, $tableId)
    {
        try {
            return $this->tableService->assignTable($request, $tableId);
        } catch (\Throwable $e) {
            Log::error('TableController@assignTable failed: ' . $e->getMessage());
            return response()->json([
                'message' => 'Failed to assign table.'
            ], 500);
        }
    }

    public function admitTable(Request $request, $tableId = null)
    {
        try {
            return $this->tableService->admitTable($request, $tableId);
        } catch (\Throwable $e) {
            Log::error('TableController@admitTable failed: ' . $e->getMessage(), [
                'request' => $request->all(),
                'route_table_id' => $tableId,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to assign table.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function getOpenSessions()
    {
        try {
            return $this->tableService->getOpenSessions();
        } catch (\Throwable $e) {
            Log::error('TableController@getOpenSessions failed: ' . $e->getMessage());
            return response()->json([
                'message' => 'Failed to fetch open sessions.'
            ], 500);
        }
    }

    public function updateSessionHeads(Request $request, TableSession $tableSession)
    {
        $request->validate([
            'heads' => 'required|array|min:1',
            'heads.*.id' => 'nullable|integer',
            'heads.*.head_pricing_rule_id' => 'nullable|integer|exists:head_pricing_rules,id',
            'heads.*.qty' => 'required|integer|min:0',
        ]);

        foreach ($request->heads as $row) {
            if (empty($row['id']) && empty($row['head_pricing_rule_id'])) {
                return response()->json(['message' => 'Each head row must reference a session head or pricing rule.'], 422);
            }
        }

        $grant = $request->session()->get('pos.edit_pax_approval');
        $approver = null;

        if (
            is_array($grant)
            && isset($grant['table_session_id'], $grant['approver_id'], $grant['approved_at'])
            && is_numeric($grant['table_session_id'])
            && is_numeric($grant['approver_id'])
            && is_string($grant['approved_at'])
            && \Carbon\Carbon::hasFormat($grant['approved_at'], 'Y-m-d H:i:s')
            && (int) $grant['table_session_id'] === (int) $tableSession->id
        ) {
            $approver = User::find((int) $grant['approver_id']);
        }

        if (!$approver || !$approver->is_edit_pax_pos) {
            $request->session()->forget('pos.edit_pax_approval');

            return response()->json(['message' => 'Pax edit approval required.'], 403);
        }

        try {
            $response = $this->tableService->updateSessionHeads(
                $request,
                $tableSession,
                $approver,
                (string) $grant['approved_at'],
            );

            if ($response->getStatusCode() === 200) {
                $request->session()->forget('pos.edit_pax_approval');
            }

            return $response;
        } catch (\Throwable $e) {
            Log::error('TableController@updateSessionHeads failed: ' . $e->getMessage());
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}