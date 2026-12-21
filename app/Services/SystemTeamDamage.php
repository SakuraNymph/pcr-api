<?php

namespace App\Services;

/**
 * 按难度解析作业的有效伤害。
 *
 * 难度只存在于 team_links 上，teams.damage 是作业级汇总值。
 * 三刀/六刀排序与展示必须使用当前难度下的可见链接伤害，
 * 否则同一作业会带着其它难度的伤害参与排序。
 */
final class SystemTeamDamage
{
    /**
     * @param  array<string, mixed>  $snapshot
     * @return array<int, int> 键 0 为全部可见链接最大值，键 1-5 为对应难度最大值
     */
    public function byDifficulty(array $snapshot): array
    {
        $fallback = (int) ($snapshot['damage'] ?? 0);
        $maxByDifficulty = [];

        foreach (($snapshot['links'] ?? []) as $link) {
            if ((int) ($link['status'] ?? 1) !== 1) {
                continue;
            }

            $damage = (int) ($link['damage'] ?? 0);

            if ($damage <= 0) {
                continue;
            }

            $difficulty = (int) ($link['difficulty'] ?? 0);
            $maxByDifficulty[$difficulty] = max(
                $maxByDifficulty[$difficulty] ?? 0,
                $damage
            );
        }

        $result = [
            0 => $maxByDifficulty === [] ? $fallback : max($maxByDifficulty),
        ];

        foreach (array_keys(SystemTriplePlanner::DIFFICULTIES) as $difficulty) {
            $result[$difficulty] = $maxByDifficulty[$difficulty] ?? $fallback;
        }

        return $result;
    }
}
