<?php

namespace App\Services;

final class SystemTriplePlanner
{
    public const CACHE_VERSION = 7;

    public const RESULT_LIMIT = 10;

    public const DIFFICULTIES = [
        1 => 'AUTO',
        2 => 'SIMPLE_SET',
        3 => 'SWITCH_SET',
        4 => 'SIMPLE_EYE',
        5 => 'EYE',
    ];

    private const MULTIPLIER_TENTHS = [0, 45, 45, 47, 48, 50];

    private const BOSS_BITS = 2;

    public function __construct(
        private readonly SystemTeamRoleOptions $teamRoleOptions,
        private readonly SystemRoleAssignment $roleAssignment,
        private readonly SystemTeamDamage $teamDamage
    ) {}

    /**
     * @param  array<int, array<string, mixed>>  $snapshots
     * @return array{
     *     combinations: array<int, array<string, mixed>>,
     *     groups: array<int|string, array<int, int>>,
     *     range_groups: array<int, array<int, int>>,
     *     stats: array<string, int>
     * }
     */
    public function build(
        array $snapshots,
        bool $requireCommonDifficulty = true
    ): array
    {
        $this->ensureMinimumMemoryLimit();

        $teams = array_values($snapshots);
        $count = count($teams);
        $theoretical = $count >= 3
            ? intdiv($count * ($count - 1) * ($count - 2), 6)
            : 0;
        $groups = [
            1 => [],
            2 => [],
            3 => [],
            4 => [],
            5 => [],
            'all' => [],
        ];
        $rangeGroups = [
            1 => [],
            2 => [],
            3 => [],
            4 => [],
            5 => [],
        ];

        if ($count < 3) {
            return [
                'combinations' => [],
                'groups' => $groups,
                'range_groups' => $rangeGroups,
                'stats' => [
                    'theoretical' => $theoretical,
                    'triangles' => 0,
                    'pair_rejected' => $theoretical,
                    'group_rejected' => 0,
                    'no_common_difficulty' => 0,
                    'accepted' => 0,
                ],
            ];
        }

        $records = [];
        $counters = [
            'triangles' => 0,
            'group_rejected' => 0,
            'no_common_difficulty' => 0,
        ];
        $order = 0;

        $context = $this->buildEnumerationContext($teams);

        foreach ($this->generateTriangles(
            $teams,
            $context,
            $requireCommonDifficulty,
            null,
            false,
            $counters
        ) as $record) {
            $records[] = [
                'team_ids' => $record['team_ids'],
                'scores' => $record['scores'],
                'range_scores' => $record['range_scores'],
                'boss_mask' => $record['boss_mask'],
                'physical_count' => $record['physical_count'],
                'magic_count' => $record['magic_count'],
                '_exact_difficulty_mask' => $record['exact_difficulty_mask'],
                '_range_difficulty_mask' => $record['range_difficulty_mask'],
                '_order' => $order++,
            ];
        }

        usort($records, static function (array $left, array $right): int {
            return $right['range_scores'][5]
                <=> $left['range_scores'][5]
                ?: $left['_order'] <=> $right['_order'];
        });

        $combinations = [];
        $scoresByIndex = [];
        $rangeScoresByIndex = [];
        $ordersByIndex = [];

        foreach ($records as $index => $record) {
            $exactDifficultyMask = (int) $record['_exact_difficulty_mask'];
            $rangeDifficultyMask = (int) $record['_range_difficulty_mask'];
            $scoresByIndex[$index] = $record['scores'];
            $rangeScoresByIndex[$index] = $record['range_scores'];
            $ordersByIndex[$index] = $record['_order'];
            unset(
                $record['_exact_difficulty_mask'],
                $record['_range_difficulty_mask'],
                $record['_order'],
                $record['scores'],
                $record['range_scores']
            );
            $combinations[$index] = [
                'team_ids' => $record['team_ids'],
                'score_tenths' => $rangeScoresByIndex[$index][5],
                'boss_mask' => $record['boss_mask'],
                'physical_count' => $record['physical_count'],
                'magic_count' => $record['magic_count'],
            ];
            $groups['all'][] = $index;

            foreach (array_keys(self::DIFFICULTIES) as $difficulty) {
                if (
                    ($exactDifficultyMask & (1 << ($difficulty - 1))) !== 0
                ) {
                    $groups[$difficulty][] = $index;
                }

                if (
                    ($rangeDifficultyMask & (1 << ($difficulty - 1))) !== 0
                ) {
                    $rangeGroups[$difficulty][] = $index;
                }
            }
        }

        foreach (array_keys(self::DIFFICULTIES) as $difficulty) {
            usort($groups[$difficulty], static function (
                int $left,
                int $right
            ) use ($scoresByIndex, $ordersByIndex, $difficulty): int {
                return $scoresByIndex[$right][$difficulty]
                    <=> $scoresByIndex[$left][$difficulty]
                    ?: $ordersByIndex[$left] <=> $ordersByIndex[$right];
            });
        }

        foreach (array_keys(self::DIFFICULTIES) as $difficulty) {
            usort($rangeGroups[$difficulty], static function (
                int $left,
                int $right
            ) use ($rangeScoresByIndex, $ordersByIndex, $difficulty): int {
                return $rangeScoresByIndex[$right][$difficulty]
                    <=> $rangeScoresByIndex[$left][$difficulty]
                    ?: $ordersByIndex[$left] <=> $ordersByIndex[$right];
            });
        }

        $accepted = count($combinations);

        return [
            'combinations' => $combinations,
            'groups' => $groups,
            'range_groups' => $rangeGroups,
            'stats' => [
                'theoretical' => $theoretical,
                'triangles' => $counters['triangles'],
                'pair_rejected' => $theoretical - $counters['triangles'],
                'group_rejected' => $counters['group_rejected'],
                'no_common_difficulty' => $counters['no_common_difficulty'],
                'accepted' => $accepted,
            ],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $snapshots
     * @return \Generator<int, array{
     *     team_ids: array<int, int>,
     *     canonical_ids: array<int, int>,
     *     score_tenths: int
     * }>
     */
    public function enumerate(
        array $snapshots,
        int $difficulty,
        bool $requireCommonDifficulty = false,
        ?bool $strictDifficulty = null
    ): \Generator {
        $teams = array_values($snapshots);

        if (count($teams) < 3) {
            return;
        }

        $context = $this->buildEnumerationContext($teams);
        $counters = [
            'triangles' => 0,
            'group_rejected' => 0,
            'no_common_difficulty' => 0,
        ];

        foreach ($this->generateTriangles(
            $teams,
            $context,
            $requireCommonDifficulty,
            $difficulty,
            $strictDifficulty,
            $counters
        ) as $record) {
            yield [
                'team_ids' => $record['team_ids'],
                'canonical_ids' => $record['canonical_ids'],
                'score_tenths' => $record['score_tenths'],
            ];
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $teams
     * @return array{
     *     pair_compatible: array<int, array<int, bool>>,
     *     neighbors: array<int, array<int, int>>,
     *     difficulty_masks: array<int, int>,
     *     exact_damage_by_team_index: array<int, array<int, int>>,
     *     range_damage_by_team_index: array<int, array<int, int>>,
     *     legacy_damage_by_team_index: array<int, array<int, int>>,
     *     range_difficulty_masks: array<int, int>
     * }
     */
    private function buildEnumerationContext(array $teams): array
    {
        $count = count($teams);
        $pairCompatible = [];
        $neighbors = array_fill(0, $count, []);
        $difficultyMasks = [];
        $rangeDifficultyMasks = [];
        $exactDamageByTeamIndex = [];
        $rangeDamageByTeamIndex = [];
        $legacyDamageByTeamIndex = [];

        foreach ($teams as $index => $team) {
            $difficultyMasks[$index] = $this->difficultyMask($team);
            $rangeMask = 0;
            $exactDamage = [0 => 0];
            $rangeDamage = [0 => 0];

            foreach (array_keys(self::DIFFICULTIES) as $difficulty) {
                $exact = $this->teamDamage->maxDamageForExactDifficulty(
                    $team,
                    $difficulty
                );
                $range = $this->teamDamage->maxDamageForDifficultyRange(
                    $team,
                    $difficulty
                );
                $exactDamage[$difficulty] = $exact ?? 0;
                $rangeDamage[$difficulty] = $range ?? 0;

                if ($range !== null) {
                    $rangeMask |= 1 << ($difficulty - 1);
                }
            }

            $exactDamage[0] = max($exactDamage);
            $rangeDamage[0] = $this->teamDamage
                ->maxDamageForDifficultyRange($team, 0) ?? 0;
            $exactDamageByTeamIndex[$index] = $exactDamage;
            $rangeDamageByTeamIndex[$index] = $rangeDamage;
            $legacyDamageByTeamIndex[$index] = $this->teamDamage
                ->byDifficulty($team);
            $rangeDifficultyMasks[$index] = $rangeMask;
        }

        for ($left = 0; $left < $count - 1; $left++) {
            for ($right = $left + 1; $right < $count; $right++) {
                if (! $this->isPairCompatible($teams[$left], $teams[$right])) {
                    continue;
                }

                $pairCompatible[$left][$right] = true;
                $neighbors[$left][] = $right;
            }
        }

        return [
            'pair_compatible' => $pairCompatible,
            'neighbors' => $neighbors,
            'difficulty_masks' => $difficultyMasks,
            'range_difficulty_masks' => $rangeDifficultyMasks,
            'exact_damage_by_team_index' => $exactDamageByTeamIndex,
            'range_damage_by_team_index' => $rangeDamageByTeamIndex,
            'legacy_damage_by_team_index' => $legacyDamageByTeamIndex,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $teams
     * @param  array{
     *     pair_compatible: array<int, array<int, bool>>,
     *     neighbors: array<int, array<int, int>>,
     *     difficulty_masks: array<int, int>,
     *     exact_damage_by_team_index: array<int, array<int, int>>,
     *     range_damage_by_team_index: array<int, array<int, int>>,
     *     legacy_damage_by_team_index: array<int, array<int, int>>,
     *     range_difficulty_masks: array<int, int>
     * }  $context
     * @param  array{triangles: int, group_rejected: int, no_common_difficulty: int}  $counters
     * @return \Generator<int, array<string, mixed>>
     */
    private function generateTriangles(
        array $teams,
        array $context,
        bool $requireCommonDifficulty,
        ?int $scoreDifficulty,
        ?bool $strictDifficulty,
        array &$counters
    ): \Generator {
        $count = count($teams);

        for ($first = 0; $first < $count - 2; $first++) {
            foreach ($context['neighbors'][$first] as $second) {
                foreach ($context['neighbors'][$second] as $third) {
                    if (
                        $third <= $second
                        || ! isset($context['pair_compatible'][$first][$third])
                    ) {
                        continue;
                    }

                    $counters['triangles']++;
                    $group = [$teams[$first], $teams[$second], $teams[$third]];

                    if (! $this->isRoleOverlapAllowed($group)) {
                        $counters['group_rejected']++;

                        continue;
                    }

                    $exactDifficultyMask = $context['difficulty_masks'][$first]
                        & $context['difficulty_masks'][$second]
                        & $context['difficulty_masks'][$third];
                    $rangeDifficultyMask =
                        $context['range_difficulty_masks'][$first]
                        & $context['range_difficulty_masks'][$second]
                        & $context['range_difficulty_masks'][$third];

                    if ($exactDifficultyMask === 0 && $requireCommonDifficulty) {
                        $counters['no_common_difficulty']++;

                        continue;
                    }

                    $groupById = [];
                    $indexById = [];

                    foreach ([$first, $second, $third] as $teamIndex) {
                        $team = $teams[$teamIndex];
                        $teamId = (int) $team['id'];
                        $groupById[$teamId] = $team;
                        $indexById[$teamId] = $teamIndex;
                    }

                    $teamIds = array_keys($groupById);
                    sort($teamIds, SORT_NUMERIC);
                    usort($teamIds, static function (int $left, int $right) use ($groupById): int {
                        $leftBoss = (int) $groupById[$left]['boss'];
                        $rightBoss = (int) $groupById[$right]['boss'];

                        return $leftBoss <=> $rightBoss ?: $left <=> $right;
                    });
                    $canonicalIds = $teamIds;
                    sort($canonicalIds, SORT_NUMERIC);

                    $bossMask = 0;
                    $physicalCount = 0;
                    $magicCount = 0;
                    $scores = $scoreDifficulty === null
                        ? array_fill(0, 6, 0)
                        : null;
                    $rangeScores = $scoreDifficulty === null
                        ? array_fill(0, 6, 0)
                        : null;
                    $scoreTenths = $scoreDifficulty === null
                        ? null
                        : 0;

                    foreach ($teamIds as $teamId) {
                        $team = $groupById[$teamId];
                        $boss = (int) $team['boss'];
                        $bossMask += 1 << (($boss - 1) * self::BOSS_BITS);
                        $multiplier = self::MULTIPLIER_TENTHS[$boss] ?? 0;
                        $exactTeamDamage = $context[
                            'exact_damage_by_team_index'
                        ][$indexById[$teamId]] ?? [];
                        $rangeTeamDamage = $context[
                            'range_damage_by_team_index'
                        ][$indexById[$teamId]] ?? [];
                        $legacyTeamDamage = $context[
                            'legacy_damage_by_team_index'
                        ][$indexById[$teamId]] ?? [];

                        if ($scoreDifficulty === null) {
                            foreach ($scores as $difficulty => $_) {
                                $scores[$difficulty] += (int) (
                                    $exactTeamDamage[$difficulty] ?? 0
                                ) * $multiplier;
                                $rangeScores[$difficulty] += (int) (
                                    $rangeTeamDamage[$difficulty] ?? 0
                                ) * $multiplier;
                            }
                        } else {
                            $teamDamage = match ($strictDifficulty) {
                                true => $exactTeamDamage,
                                false => $rangeTeamDamage,
                                null => $legacyTeamDamage,
                            };
                            $scoreTenths += (int) (
                                $teamDamage[$scoreDifficulty] ?? 0
                            ) * $multiplier;
                        }

                        if ((int) $team['atk_value'] >= 0) {
                            $physicalCount++;
                        }

                        if ((int) $team['atk_value'] <= 0) {
                            $magicCount++;
                        }
                    }

                    yield [
                        'team_ids' => $teamIds,
                        'canonical_ids' => $canonicalIds,
                        'scores' => $scores,
                        'range_scores' => $rangeScores,
                        'score_tenths' => $scoreTenths,
                        'boss_mask' => $bossMask,
                        'physical_count' => $physicalCount,
                        'magic_count' => $magicCount,
                        'exact_difficulty_mask' => $exactDifficultyMask,
                        'range_difficulty_mask' => $rangeDifficultyMask,
                    ];
                }
            }
        }
    }

    public function ensureMinimumMemoryLimit(): void
    {
        $limit = trim((string) ini_get('memory_limit'));

        if ($limit === '' || $limit === '-1') {
            return;
        }

        $unit = strtolower(substr($limit, -1));
        $value = (int) $limit;
        $bytes = match ($unit) {
            'g' => $value * 1024 * 1024 * 1024,
            'm' => $value * 1024 * 1024,
            'k' => $value * 1024,
            default => $value,
        };

        if ($bytes > 0 && $bytes < 512 * 1024 * 1024) {
            @ini_set('memory_limit', '512M');
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $combinations
     * @param  array<int|string, array<int, int>>  $groups
     * @param  array<int, int>  $bossMap
     * @param  array<int, int>  $lockedIds
     * @param  array<int, int>  $hiddenIds
     * @return array<int, array<int, int>>
     */
    public function filterPublic(
        array|SystemTripleCombinationList $combinations,
        array $groups,
        int $difficulty,
        array $bossMap = [],
        int $atkType = 0,
        array $lockedIds = [],
        array $hiddenIds = [],
        ?array &$stats = null
    ): array {
        $stats = [
            'scanned' => 0,
            'locked_hidden_rejected' => 0,
            'boss_rejected' => 0,
            'attack_rejected' => 0,
            'accepted' => 0,
        ];
        $filters = $this->makeFilterState($bossMap, $lockedIds, $hiddenIds);
        $result = [];

        if ($filters['locked_count'] > 3) {
            return $result;
        }

        foreach ($this->groupIndexes($groups, $difficulty) as $index) {
            $record = $combinations[$index] ?? null;

            if (! is_array($record)) {
                continue;
            }

            $stats['scanned']++;

            if (! $this->passesLockedHidden($record['team_ids'], $filters)) {
                $stats['locked_hidden_rejected']++;

                continue;
            }

            if (! $this->passesBossFilter($record['boss_mask'], $filters)) {
                $stats['boss_rejected']++;

                continue;
            }

            if (! $this->passesAttackFilter(
                $atkType,
                (int) $record['physical_count'],
                (int) $record['magic_count']
            )) {
                $stats['attack_rejected']++;

                continue;
            }

            $result[] = array_map('intval', $record['team_ids']);
            $stats['accepted']++;

            if (count($result) >= self::RESULT_LIMIT) {
                break;
            }
        }

        return $result;
    }

    /**
     * @param  array<int, array<string, mixed>>  $combinations
     * @param  array<int|string, array<int, int>>  $groups
     * @param  array<int, array<string, mixed>>  $snapshots
     * @param  array<int, bool>  $accountRoles
     * @param  array<int, int>  $bossMap
     * @param  array<int, int>  $lockedIds
     * @param  array<int, int>  $hiddenIds
     * @return array<int, array{team_ids: array<int, int>, borrows: array<int, int>}>
     */
    public function matchAccount(
        array|SystemTripleCombinationList $combinations,
        array $groups,
        int $difficulty,
        array $snapshots,
        array $accountRoles,
        array $bossMap = [],
        int $atkType = 0,
        array $lockedIds = [],
        array $hiddenIds = [],
        ?array &$stats = null
    ): array {
        $stats = [
            'scanned' => 0,
            'locked_hidden_rejected' => 0,
            'boss_rejected' => 0,
            'attack_rejected' => 0,
            'unusable_team_rejected' => 0,
            'borrow_rejected' => 0,
            'borrow_option_trials' => 0,
            'accepted' => 0,
        ];
        $filters = $this->makeFilterState($bossMap, $lockedIds, $hiddenIds);
        $result = [];

        if ($filters['locked_count'] > 3) {
            return $result;
        }

        $roleMask = new SystemRoleMask(
            $this->teamRoleOptions->collectRoleIds($snapshots)
        );
        $teamOptions = $this->teamRoleOptions->buildProfiles(
            $snapshots,
            $accountRoles,
            $roleMask
        );

        foreach ($this->groupIndexes($groups, $difficulty) as $index) {
            $record = $combinations[$index] ?? null;

            if (! is_array($record)) {
                continue;
            }

            $stats['scanned']++;
            $teamIds = array_map('intval', $record['team_ids']);

            if (! $this->passesLockedHidden($teamIds, $filters)) {
                $stats['locked_hidden_rejected']++;

                continue;
            }

            if (! $this->passesBossFilter($record['boss_mask'], $filters)) {
                $stats['boss_rejected']++;

                continue;
            }

            if (! $this->passesAttackFilter(
                $atkType,
                (int) $record['physical_count'],
                (int) $record['magic_count']
            )) {
                $stats['attack_rejected']++;

                continue;
            }

            $optionSets = [];
            $unusable = false;

            foreach ($teamIds as $teamId) {
                $options = $teamOptions[$teamId]['borrow_options'] ?? [];

                if ($options === []) {
                    $unusable = true;
                    break;
                }

                $optionSets[] = $options;
            }

            if ($unusable) {
                $stats['unusable_team_rejected']++;

                continue;
            }

            $assignment = $this->roleAssignment->findTripleAssignment(
                $optionSets,
                $roleMask,
                $stats['borrow_option_trials']
            );

            if ($assignment === null) {
                $stats['borrow_rejected']++;

                continue;
            }

            $result[] = [
                'team_ids' => $teamIds,
                'borrows' => [
                    $teamIds[0] => (int) $assignment[0]['role'],
                    $teamIds[1] => (int) $assignment[1]['role'],
                    $teamIds[2] => (int) $assignment[2]['role'],
                ],
            ];
            $stats['accepted']++;

            if (count($result) >= self::RESULT_LIMIT) {
                break;
            }
        }

        return $result;
    }

    /**
     * @param  array<int, array<string, mixed>>  $combinations
     * @return array<int, array<int, mixed>>
     */
    public function encode(array $combinations): array
    {
        return array_map(static function (array $record): array {
            return [
                array_map('intval', $record['team_ids']),
                (int) $record['score_tenths'],
                (int) $record['boss_mask'],
                (int) $record['physical_count'],
                (int) $record['magic_count'],
            ];
        }, $combinations);
    }

    /**
     * @return array<int, array<string, mixed>>|null
     */
    public function decode(mixed $payload): ?array
    {
        if (! is_array($payload)) {
            return null;
        }

        $result = [];

        foreach ($payload as $index => $item) {
            if (
                ! is_array($item)
                || count($item) !== 5
                || ! is_array($item[0] ?? null)
                || count($item[0]) !== 3
            ) {
                return null;
            }

            $teamIds = array_values(array_map('intval', $item[0]));

            $result[(int) $index] = [
                'team_ids' => $teamIds,
                'score_tenths' => (int) ($item[1] ?? 0),
                'boss_mask' => (int) ($item[2] ?? 0),
                'physical_count' => (int) ($item[3] ?? 0),
                'magic_count' => (int) ($item[4] ?? 0),
            ];
        }

        return $result;
    }

    /**
     * @param  array{
     *     combinations: array<int, array<string, mixed>>,
     *     groups: array<int|string, array<int, int>>,
     *     range_groups: array<int, array<int, int>>,
     *     stats: array<string, int>
     * }  $built
     * @return array<string, mixed>
     */
    public function buildFormalPayload(
        array $built,
        string $yearMonth,
        string $signature
    ): array {
        $groups = [];
        $rangeGroups = [];

        foreach (array_keys(self::DIFFICULTIES) as $difficulty) {
            $groups[$difficulty] = array_values(array_map(
                'intval',
                $built['groups'][$difficulty] ?? []
            ));
            $rangeGroups[$difficulty] = array_values(array_map(
                'intval',
                $built['range_groups'][$difficulty] ?? []
            ));
        }

        return [
            'version' => self::CACHE_VERSION,
            'year_month' => $yearMonth,
            'signature' => $signature,
            'labels' => self::DIFFICULTIES,
            'combinations' => $built['combinations'] instanceof SystemTripleCombinationList
                ? $built['combinations']
                : SystemTripleCombinationList::fromRecords(
                    $built['combinations']
                ),
            'groups' => $groups,
            'range_groups' => $rangeGroups,
            'stats' => $built['stats'],
        ];
    }

    /**
     * @return array{
     *     combinations: array<int, array<string, mixed>>,
     *     groups: array<int, array<int, int>>,
     *     range_groups: array<int, array<int, int>>,
     *     stats: array<string, int>
     * }|null
     */
    public function decodeFormalPayload(
        mixed $payload,
        string $yearMonth,
        string $signature
    ): ?array {
        if (
            ! is_array($payload)
            || (int) ($payload['version'] ?? 0) !== self::CACHE_VERSION
            || (string) ($payload['year_month'] ?? '') !== $yearMonth
            || (string) ($payload['signature'] ?? '') !== $signature
            || ! is_array($payload['groups'] ?? null)
            || ! is_array($payload['range_groups'] ?? null)
        ) {
            return null;
        }

        $groups = [];
        $rangeGroups = [];

        foreach (array_keys(self::DIFFICULTIES) as $difficulty) {
            $indexes = $payload['groups'][$difficulty] ?? null;
            $rangeIndexes = $payload['range_groups'][$difficulty] ?? null;

            if (! is_array($indexes) || ! is_array($rangeIndexes)) {
                return null;
            }

            $groups[$difficulty] = array_values(array_map('intval', $indexes));
            $rangeGroups[$difficulty] = array_values(array_map(
                'intval',
                $rangeIndexes
            ));
        }

        if ($payload['combinations'] instanceof SystemTripleCombinationList) {
            $combinations = $payload['combinations'];
        } else {
            $decoded = $this->decode($payload['combinations'] ?? null);
            $combinations = $decoded !== null
                ? SystemTripleCombinationList::fromRecords($decoded)
                : null;
        }

        if ($combinations === null) {
            return null;
        }

        foreach ([$groups, $rangeGroups] as $groupSet) {
            foreach ($groupSet as $indexes) {
                foreach ($indexes as $index) {
                    if (! $combinations->offsetExists($index)) {
                        return null;
                    }
                }
            }
        }

        $stats = $payload['stats'] ?? null;

        if (! is_array($stats)) {
            return null;
        }

        return [
            'combinations' => $combinations,
            'groups' => $groups,
            'range_groups' => $rangeGroups,
            'stats' => array_map('intval', $stats),
        ];
    }

    /**
     * @param  array<string, mixed>  $left
     * @param  array<string, mixed>  $right
     */
    private function isPairCompatible(array $left, array $right): bool
    {
        return (int) $left['inactive_count']
            + (int) $right['inactive_count']
            + $this->countSharedActiveRoles($left, $right) <= 2;
    }

    /**
     * @param  array<string, mixed>  $left
     * @param  array<string, mixed>  $right
     */
    private function countSharedActiveRoles(array $left, array $right): int
    {
        $leftRoles = $left['active_roles'] ?? [];
        $rightRoles = $right['active_roles'] ?? [];

        if (count($leftRoles) <= count($rightRoles)) {
            $smaller = $leftRoles;
            $larger = $rightRoles;
        } else {
            $smaller = $rightRoles;
            $larger = $leftRoles;
        }

        $shared = 0;

        foreach ($smaller as $roleId => $_) {
            if (isset($larger[$roleId])) {
                $shared++;
            }
        }

        return $shared;
    }

    /**
     * @param  array<string, mixed>  $team
     */
    private function difficultyMask(array $team): int
    {
        $mask = 0;

        foreach (($team['links'] ?? []) as $link) {
            $difficulty = (int) ($link['difficulty'] ?? 0);

            if (isset(self::DIFFICULTIES[$difficulty])) {
                $mask |= 1 << ($difficulty - 1);
            }
        }

        return $mask;
    }

    /**
     * @param  array<int, array<string, mixed>>  $group
     */
    private function isRoleOverlapAllowed(array $group): bool
    {
        $roleCounts = [];
        $inactiveCount = 0;

        foreach ($group as $team) {
            $inactiveCount += (int) $team['inactive_count'];

            foreach (($team['roles'] ?? []) as $roleId => $_) {
                $roleId = (int) $roleId;
                $roleCounts[$roleId] = ($roleCounts[$roleId] ?? 0) + 1;
            }
        }

        $threeTeamRoles = 0;
        $twoTeamRoles = 0;

        foreach ($roleCounts as $count) {
            if ($count === 3) {
                $threeTeamRoles++;
            } elseif ($count === 2) {
                $twoTeamRoles++;
            }
        }

        if ($threeTeamRoles >= 2) {
            return false;
        }

        $borrowCost = $inactiveCount
            + ($threeTeamRoles === 1 ? 2 : 0)
            + $twoTeamRoles;

        return $borrowCost <= 3;
    }

    /**
     * @param  array<int, int>  $bossMap
     * @param  array<int, int>  $lockedIds
     * @param  array<int, int>  $hiddenIds
     * @return array<string, mixed>
     */
    private function makeFilterState(
        array $bossMap,
        array $lockedIds,
        array $hiddenIds
    ): array {
        $bossCounts = array_fill(0, 5, 0);
        $selectedCount = 0;

        foreach ($bossMap as $boss) {
            $boss = (int) $boss;

            if ($boss < 1 || $boss > 5) {
                continue;
            }

            $bossCounts[$boss - 1]++;
            $selectedCount++;
        }

        $selectedMask = 0;

        foreach ($bossCounts as $index => $count) {
            $selectedMask += $count << ($index * self::BOSS_BITS);
        }

        $locked = array_values(array_map('intval', $lockedIds));
        $hidden = array_values(array_map('intval', $hiddenIds));

        return [
            'selected_count' => $selectedCount,
            'selected_mask' => $selectedMask,
            'locked_count' => count($locked),
            'locked' => array_fill_keys($locked, true),
            'hidden' => array_fill_keys($hidden, true),
        ];
    }

    /**
     * @param  array<int|string, array<int, int>>  $groups
     * @return array<int, int>
     */
    private function groupIndexes(array $groups, int $difficulty): array
    {
        if ($difficulty === 0) {
            return array_values(array_map(
                'intval',
                $groups['all'] ?? []
            ));
        }

        return array_values(array_map(
            'intval',
            $groups[$difficulty] ?? []
        ));
    }

    /**
     * @param  array<int, int>  $teamIds
     * @param  array<string, mixed>  $filters
     */
    private function passesLockedHidden(array $teamIds, array $filters): bool
    {
        $matchedLocked = 0;

        foreach ($teamIds as $teamId) {
            $teamId = (int) $teamId;

            if (isset($filters['hidden'][$teamId])) {
                return false;
            }

            if (isset($filters['locked'][$teamId])) {
                $matchedLocked++;
            }
        }

        return $matchedLocked === $filters['locked_count'];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function passesBossFilter(int $comboMask, array $filters): bool
    {
        $selectedCount = (int) $filters['selected_count'];

        if ($selectedCount === 0) {
            return true;
        }

        if ($selectedCount === 1) {
            for ($index = 0; $index < 5; $index++) {
                if (
                    ($filters['selected_mask'] & (1 << ($index * self::BOSS_BITS))) !== 0
                    && ($comboMask & (3 << ($index * self::BOSS_BITS))) !== 0
                ) {
                    return true;
                }
            }

            return false;
        }

        if ($selectedCount === 2) {
            for ($index = 0; $index < 5; $index++) {
                $selected = ($filters['selected_mask'] >> ($index * self::BOSS_BITS)) & 3;

                if ($selected === 0) {
                    continue;
                }

                if ($selected === 1) {
                    $combo = ($comboMask >> ($index * self::BOSS_BITS)) & 3;

                    if ($combo === 0) {
                        return false;
                    }
                } elseif ($selected === 2) {
                    $combo = ($comboMask >> ($index * self::BOSS_BITS)) & 3;

                    if ($combo < 2) {
                        return false;
                    }
                }
            }

            return true;
        }

        return $comboMask === $filters['selected_mask'];
    }

    private function passesAttackFilter(
        int $atkType,
        int $physicalCount,
        int $magicCount
    ): bool {
        return match ($atkType) {
            0 => true,
            1 => $physicalCount === 3,
            2 => $physicalCount === 2 && $magicCount === 1,
            3 => $physicalCount === 1 && $magicCount === 2,
            4 => $magicCount === 3,
            default => false,
        };
    }

    /**
     * @param  array<int, int>  $teamIds
     * @return array<int, int>
     */
    private function normalizeTeamIds(array $teamIds): array
    {
        $normalized = [];

        foreach ($teamIds as $teamId) {
            $teamId = (int) $teamId;

            if ($teamId > 0) {
                $normalized[$teamId] = $teamId;
            }
        }

        $normalized = array_values($normalized);
        sort($normalized, SORT_NUMERIC);

        return $normalized;
    }
}
