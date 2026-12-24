<?php

namespace Tests\Unit;

use App\Services\SystemRoleAssignment;
use App\Services\SystemSixHitPlanner;
use App\Services\SystemTeamDamage;
use App\Services\SystemTeamRoleOptions;
use App\Services\SystemTriplePlanner;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class SystemTriplePlannerStreamingTest extends TestCase
{
    public function test_enumerate_matches_build_combinations_and_requested_score(): void
    {
        $snapshots = [
            $this->snapshot(101, 1, [1001], 12000),
            $this->snapshot(102, 2, [1002], 13000),
            $this->snapshot(103, 3, [1003], 14000),
            $this->snapshot(104, 4, [1004], 15000),
        ];
        $planner = new SystemTriplePlanner(
            new SystemTeamRoleOptions(),
            new SystemRoleAssignment(),
            new SystemTeamDamage()
        );
        $built = $planner->build($snapshots, false);
        $builtByIds = [];

        foreach ($built['combinations'] as $combination) {
            $builtByIds[implode(',', $combination['team_ids'])] = true;
        }

        $enumeratedByIds = [];
        $multipliers = [1 => 45, 2 => 45, 3 => 47, 4 => 48, 5 => 50];
        $damageByTeamId = [];

        foreach ($snapshots as $snapshot) {
            $damageByTeamId[$snapshot['id']] =
                (new SystemTeamDamage())->byDifficulty($snapshot)[2];
        }

        foreach ($planner->enumerate($snapshots, 2, false) as $combination) {
            $key = implode(',', $combination['team_ids']);
            $enumeratedByIds[$key] = true;
            $expectedScore = 0;

            foreach ($combination['team_ids'] as $teamId) {
                $snapshot = $snapshots[$teamId - 101];
                $expectedScore += $damageByTeamId[$teamId]
                    * $multipliers[$snapshot['boss']];
            }

            $this->assertSame($expectedScore, $combination['score_tenths']);
            $canonicalIds = $combination['canonical_ids'];
            sort($canonicalIds, SORT_NUMERIC);
            $this->assertSame($canonicalIds, $combination['canonical_ids']);
        }

        ksort($builtByIds);
        ksort($enumeratedByIds);
        $this->assertSame($builtByIds, $enumeratedByIds);
    }

    public function test_bounded_heap_keeps_exact_top_40_with_tie_break(): void
    {
        $reflection = new ReflectionClass(SystemSixHitPlanner::class);
        $planner = $reflection->newInstanceWithoutConstructor();
        $addCandidate = $reflection->getMethod('addTripleCandidate');
        $heap = [];
        $expected = [];

        for ($index = 1; $index <= 100; $index++) {
            $candidate = [
                'team_ids' => [$index, $index + 1, $index + 2],
                'canonical_ids' => [$index, $index + 1, $index + 2],
                'score_tenths' => $index % 7,
            ];
            $expected[] = $candidate;
            $addCandidate->invokeArgs($planner, [&$heap, $candidate, 40]);
        }

        $compare = static function (array $left, array $right): int {
            return $right['score_tenths'] <=> $left['score_tenths']
                ?: $left['canonical_ids'] <=> $right['canonical_ids'];
        };
        usort($expected, $compare);
        usort($heap, $compare);

        $this->assertSame(array_slice($expected, 0, 40), $heap);
    }

    /**
     * @param  array<int, int>  $roleIds
     * @return array<string, mixed>
     */
    private function snapshot(
        int $id,
        int $boss,
        array $roleIds,
        int $difficultyTwoDamage
    ): array {
        $roles = array_fill_keys($roleIds, 1);

        return [
            'id' => $id,
            'stage' => 2,
            'boss' => $boss,
            'damage' => 10000,
            'atk_value' => 1,
            'roles' => $roles,
            'active_roles' => $roles,
            'inactive_count' => 0,
            'links' => [
                [
                    'difficulty' => 2,
                    'damage' => $difficultyTwoDamage,
                    'status' => 1,
                ],
            ],
        ];
    }
}
