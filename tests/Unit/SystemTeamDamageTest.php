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
