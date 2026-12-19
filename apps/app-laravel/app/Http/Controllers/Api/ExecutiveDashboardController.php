<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Auth\CurrentUser;
use App\Services\MasterData\UnitStore;
use App\Services\OversightService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ExecutiveDashboardController extends Controller
{
    public function __construct(
        private readonly OversightService $oversight,
        private readonly CurrentUser $current,
        private readonly UnitStore $units,
    ) {}

    public function summary(Request $request): JsonResponse
    {
        $actor = $this->current->user($request);
        abort_if($actor === null, 401, 'กรุณาเข้าสู่ระบบ');

        $isSuperAdmin = (bool) ($actor['is_super_admin'] ?? false);
        if (! $isSuperAdmin) {
            abort_unless(
                in_array($this->current->role($actor, $request), ['inner_admin', 'outer_admin'], true),
                403,
                'ไม่มีสิทธิ์ดูแดชบอร์ดผู้บริหาร',
            );
            $activeCode = $request->session()->get(CurrentUser::ACTIVE_UNIT_KEY);
            abort_unless(
                is_string($activeCode) && ($this->units->find($activeCode)['is_active'] ?? false),
                403,
                'กรุณาเลือกหน่วยงานที่ใช้งาน',
            );
        }

        $payload = $this->oversight->dashboard($request);
        if (! $isSuperAdmin) {
            // Per-unit comparison only makes sense when viewing across every unit.
            unset($payload['by_unit']);
        }

        return response()->json($payload);
    }
}
