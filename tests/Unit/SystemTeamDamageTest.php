<?php

namespace Tests\Unit;

use App\Services\SystemTeamDamage;
use PHPUnit\Framework\TestCase;

class SystemTeamDamageTest extends TestCase
{
    public function test_takes_max_damage_per_difficulty(): void
    {
        $damage = $this->damage([
            'damage' => 50000,
            'links' => [
                $this->link(1, 30000),
                $this->link(1, 32000),
                $this->link(3, 50000),
            ],
        ]);

        $this->assertSame(32000, $damage[1]);
        $this->assertSame(50000, $damage[3]);
    }

    public function test_ignores_hidden_links(): void
    {
        $damage = $this->damage([
            'damage' => 50000,
            'links' => [
                $this->link(1, 30000),
                $this->link(1, 90000, 0),
            ],
        ]);

        $this->assertSame(30000, $damage[1]);
        $this->assertSame(30000, $damage[0]);
    }

    public function test_difficulty_zero_uses_max_of_all_visible_links(): void
    {
        $damage = $this->damage([
            'damage' => 50000,
            'links' => [
                $this->link(1, 30000),
                $this->link(5, 47000),
            ],
        ]);

        $this->assertSame(47000, $damage[0]);
    }

    public function test_missing_difficulty_falls_back_to_team_damage(): void
    {
        $damage = $this->damage([
            'damage' => 50000,
            'links' => [$this->link(3, 50000)],
        ]);

        $this->assertSame(50000, $damage[1]);
        $this->assertSame(50000, $damage[5]);
    }

    public function test_team_without_links_uses_team_damage(): void
    {
        $damage = $this->damage(['damage' => 12345, 'links' => []]);

        $this->assertSame(12345, $damage[0]);
        $this->assertSame(12345, $damage[1]);
    }

    public function test_range_damage_takes_highest_allowed_link(): void
    {
        $service = new SystemTeamDamage();
        $snapshot = [
            'damage' => 99999,
            'links' => [
                $this->link(1, 1800),
                $this->link(2, 1700),
                $this->link(3, 1600),
                $this->link(4, 2000),
                $this->link(5, 2200),
            ],
        ];

        $this->assertSame(1800, $service->maxDamageForDifficultyRange(
            $snapshot,
            1
        ));
        $this->assertSame(1800, $service->maxDamageForDifficultyRange(
            $snapshot,
            3
        ));
        $this->assertSame(2200, $service->maxDamageForDifficultyRange(
            $snapshot,
            5
        ));
    }

    public function test_exact_damage_takes_highest_link_at_selected_difficulty(): void
    {
        $service = new SystemTeamDamage();
        $snapshot = [
            'damage' => 99999,
            'links' => [
                $this->link(1, 1800),
                $this->link(3, 1600),
                $this->link(3, 1900),
                $this->link(4, 2000),
            ],
        ];

        $this->assertSame(1900, $service->maxDamageForExactDifficulty(
            $snapshot,
            3
        ));
        $this->assertNull($service->maxDamageForExactDifficulty(
            $snapshot,
            2
        ));
    }

    public function test_new_damage_methods_do_not_fall_back_to_team_damage(): void
    {
        $service = new SystemTeamDamage();
        $snapshot = [
            'damage' => 99999,
            'links' => [
                $this->link(1, 0),
            ],
        ];

        $this->assertSame(0, $service->maxDamageForDifficultyRange(
            $snapshot,
            1
        ));
        $this->assertSame(0, $service->maxDamageForExactDifficulty(
            $snapshot,
            1
        ));
        $this->assertSame(0, $service->maxDamageForDifficultyRange(
            $snapshot,
            3
        ));
        $this->assertNull($service->maxDamageForExactDifficulty(
            $snapshot,
            3
        ));
    }

    public function test_new_damage_methods_return_null_without_links(): void
    {
        $service = new SystemTeamDamage();
        $snapshot = ['damage' => 99999, 'links' => []];

        $this->assertNull($service->maxDamageForDifficultyRange(
            $snapshot,
            3
        ));
        $this->assertNull($service->maxDamageForExactDifficulty(
            $snapshot,
            3
        ));
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array<int, int>
     */
    private function damage(array $snapshot): array
    {
        return (new SystemTeamDamage())->byDifficulty($snapshot);
    }

    /**
     * @return array<string, mixed>
     */
    private function link(int $difficulty, int $damage, int $status = 1): array
    {
        return [
            'difficulty' => $difficulty,
            'damage' => $damage,
            'status' => $status,
        ];
    }
}
