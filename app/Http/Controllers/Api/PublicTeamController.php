<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Team;
use App\Services\TeamQueryService;
use App\Services\UserAuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PublicTeamController extends Controller
{
    /**
     * 获取用户端当月系统作业列表。
     */
    public function index(
        TeamQueryService $teamQueryService,
        UserAuthService $userAuthService,
        Request $request
    ): JsonResponse {
        // 获取当前普通用户 UID。
        // 正式用户由 Sanctum 守卫解析；游客身份由 Visitor Token 兜底解析。
        // 未携带任何有效身份时为 null，仍然可以查询系统作业。
        $uid = $this->uid();

        if ($uid === null) {
            $bearerToken = $request->bearerToken();

            if (is_string($bearerToken) && $bearerToken !== '') {
                $uid = $userAuthService
                    ->findVisitorByToken($bearerToken)
                    ?->getKey();
            }
        }

        // 刀类型：不传时同时返回整刀与尾刀（供首页本地切换）；
        // 1=整刀、2=尾刀；非法值保留原有回退逻辑（按整刀处理）。
        $bladeType = null;
        $rawBladeType = $request->query('blade_type');

        if ($rawBladeType !== null && $rawBladeType !== '') {
            $bladeType = (int) $rawBladeType;

            if (! in_array($bladeType, [Team::BLADE_FULL, Team::BLADE_TAIL], true)) {
                $bladeType = Team::BLADE_FULL;
            }
        }

        // 通过 Service 获取系统作业。
        if ($bladeType === null) {
            $data = array_merge(
                $teamQueryService->getSystemTeams($uid, Team::BLADE_FULL),
                $teamQueryService->getSystemTeams($uid, Team::BLADE_TAIL)
            );
        } else {
            $data = $teamQueryService->getSystemTeams($uid, $bladeType);
        }

        return response()->json([
            'status' => 0,
            'code' => 200,
            'msg' => '获取作业列表成功',
            'data' => $data,
        ]);
    }
}
