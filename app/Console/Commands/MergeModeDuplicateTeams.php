<?php

namespace App\Console\Commands;

use App\Services\SystemTeamSourceService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MergeModeDuplicateTeams extends Command
{
    protected $signature = 'teams:merge-mode-duplicates
        {--month= : 仅处理指定月份，格式 YYYY-MM}
        {--execute : 实际执行合并，未指定时为只读预览}';

    protected $description = 'Merge mode=2 system teams into mode=1 teams sharing the same month, stage, boss, lineup and blade type';

    private const GUILD_TEAM_FIELDS = [
        'team_1',
        'team_1_return',
        'team_2',
        'team_2_return',
        'team_3',
        'team_3_return',
    ];

    public function handle(SystemTeamSourceService $sourceCache): int
    {
        $month = trim((string) $this->option('month'));

        if ($month !== '' && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) !== 1) {
            $this->error('月份格式必须为 YYYY-MM。');

            return self::FAILURE;
        }

        $groups = $this->findGroups($month);

        if ($groups === []) {
            $this->info('没有需要合并的作业。');

            return self::SUCCESS;
        }

        $copyIds = $this->userCopyIds($groups);
        $guildSlots = $this->guildSlotCount($groups);
        $linkCount = $this->linkCount($groups);

        $this->table(
            ['目标ID', '被合并ID', '年月', '阶段', 'Boss', '刀类型', '来源链接'],
            array_map(static fn (array $group): array => [
                $group['target_id'],
                implode(',', $group['source_ids']),
                $group['year_month'],
                $group['stage'],
                $group['boss'],
                $group['blade_type'],
                $group['link_count'],
            ], $groups)
        );

        $this->line(sprintf(
            '共 %d 组，待移动来源链接 %d 条，待删除用户副本 %d 条，待置空排刀格 %d 个。',
            count($groups),
            $linkCount,
            count($copyIds),
            $guildSlots
        ));

        if (! $this->option('execute')) {
            $this->warn('DRY RUN：未写入数据库。确认无误后使用 --execute 执行。');

            return self::SUCCESS;
        }

        $months = array_values(array_unique(array_column($groups, 'year_month')));

        DB::transaction(function () use ($groups): void {
            $this->mergeGroups($groups);
        }, 3);

        $sourceCache->forgetMonths(array_map(
            static fn (string $yearMonth): string => str_replace('-', '', $yearMonth),
            $months
        ));

        $this->info(sprintf('合并完成：%d 组，已清理 %d 个来源链接。', count($groups), $linkCount));

        return self::SUCCESS;
    }

    /**
     * @return array<int, array{
     *     target_id: int,
     *     source_ids: array<int, int>,
     *     year_month: string,
     *     stage: int,
     *     boss: int,
     *     blade_type: int,
     *     link_count: int
     * }>
     */
    private function findGroups(string $month): array
    {
        $query = DB::table('teams')
            ->where('uid', 0)
            ->orderBy('id')
            ->select([
                'id',
                'stage',
                'boss',
                'blade_type',
                'mode',
                'team_key',
                'created_at',
            ]);

        if ($month !== '') {
            $query->where('created_at', '>=', $month.'-01 00:00:00')
                ->where('created_at', '<', $this->nextMonthStart($month));
        }

        $rows = $query->get();
        $grouped = [];

        foreach ($rows as $row) {
            $createdAt = (string) $row->created_at;
            $yearMonth = substr($createdAt, 0, 7);

            $key = implode('|', [
                $yearMonth,
                (int) $row->stage,
                (int) $row->boss,
                (int) $row->blade_type,
                (string) $row->team_key,
            ]);

            $row->year_month = $yearMonth;
            $grouped[$key][] = $row;
        }

        $groups = [];

        foreach ($grouped as $entries) {
            if (count($entries) < 2) {
                continue;
            }

            $target = null;

            foreach ($entries as $entry) {
                if ((int) $entry->mode === 1) {
                    $target = $entry;
                    break;
                }
            }

            $target ??= $entries[0];

            $sourceIds = [];

            foreach ($entries as $entry) {
                if ((int) $entry->id !== (int) $target->id) {
                    $sourceIds[] = (int) $entry->id;
                }
            }

            if ($sourceIds === []) {
                continue;
            }

            $groups[] = [
                'target_id' => (int) $target->id,
                'source_ids' => $sourceIds,
                'year_month' => (string) $target->year_month,
                'stage' => (int) $target->stage,
                'boss' => (int) $target->boss,
                'blade_type' => (int) $target->blade_type,
                'link_count' => (int) DB::table('team_links')
                    ->whereIn('team_id', $sourceIds)
                    ->count(),
            ];
        }

        return $groups;
    }

    /**
     * @param  array<int, array<string, mixed>>  $groups
     * @return array<int, int>
     */
    private function userCopyIds(array $groups): array
    {
        $sourceIds = [];

        foreach ($groups as $group) {
            foreach ($group['source_ids'] as $sourceId) {
                $sourceIds[] = $sourceId;
            }
        }

        if ($sourceIds === []) {
            return [];
        }

        return DB::table('teams')
            ->where('uid', '>', 0)
            ->whereIn('source_team_id', $sourceIds)
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $groups
     */
    private function guildSlotCount(array $groups): int
    {
        $sourceIds = [];

        foreach ($groups as $group) {
            foreach ($group['source_ids'] as $sourceId) {
                $sourceIds[] = $sourceId;
            }
        }

        if ($sourceIds === []) {
            return 0;
        }

        $count = 0;

        foreach (self::GUILD_TEAM_FIELDS as $field) {
            if (! Schema::hasTable('guild_month_members')) {
                break;
            }

            $count += (int) DB::table('guild_month_members')
                ->whereIn($field, $sourceIds)
                ->count();
        }

        return $count;
    }

    /**
     * @param  array<int, array<string, mixed>>  $groups
     */
    private function linkCount(array $groups): int
    {
        return (int) array_sum(array_column($groups, 'link_count'));
    }

    /**
     * @param  array<int, array<string, mixed>>  $groups
     */
    private function mergeGroups(array $groups): void
    {
        foreach ($groups as $group) {
            $targetId = (int) $group['target_id'];
            $sourceIds = $group['source_ids'];

            DB::table('team_links')
                ->whereIn('team_id', $sourceIds)
                ->update(['team_id' => $targetId]);

            foreach (self::GUILD_TEAM_FIELDS as $field) {
                if (! Schema::hasTable('guild_month_members')) {
                    break;
                }

                DB::table('guild_month_members')
                    ->whereIn($field, $sourceIds)
                    ->update([$field => null]);
            }

            DB::table('teams')
                ->where('uid', '>', 0)
                ->whereIn('source_team_id', $sourceIds)
                ->delete();

            $maxDamage = (int) DB::table('team_links')
                ->where('team_id', $targetId)
                ->max('damage');

            DB::table('teams')
                ->where('id', $targetId)
                ->update([
                    'status' => 1,
                    'damage' => $maxDamage,
                    'updated_at' => now(),
                ]);

            DB::table('teams')->whereIn('id', $sourceIds)->delete();
        }
    }

    private function nextMonthStart(string $month): string
    {
        $date = \Illuminate\Support\Carbon::createFromFormat('Y-m', $month)->startOfMonth();

        return $date->copy()->addMonthNoOverflow()->format('Y-m-d H:i:s');
    }
}
