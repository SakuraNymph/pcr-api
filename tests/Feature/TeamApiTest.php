<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\GameRole;
use App\Models\GameRoleStatistics;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Team;
use App\Models\TeamLink;
use Database\Seeders\TeamPermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TeamApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->createTestTables();

        $adminRole = Role::create([
            'name' => 'Super Admin',
            'code' => 'super_admin',
            'description' => '',
            'sort' => 1,
            'status' => 1,
        ]);

        $admin = Admin::create([
            'username' => 'team-test-admin',
            'password' => 'secret',
            'nickname' => 'Team Test',
            'status' => 1,
        ]);
        $admin->roles()->attach($adminRole->id);
        Sanctum::actingAs($admin);

        $this->createGameRole(101, '物理角色', 1, 100);
        $this->createGameRole(102, '魔法角色', -1, 500);
        $this->createGameRole(103, '辅助角色', 0, 300);
        $this->createGameRole(104, '前排角色', 0, 200);
        $this->createGameRole(105, '后排角色', 1, 50);
    }

    public function test_five_bosses_create_five_teams_and_twenty_five_role_links_with_fixed_damage(): void
    {
        $payload = $this->batchPayload(stage: 2, bosses: [1, 2, 3, 4, 5], damage: 99999, roles: [101, 102, 103, 104, 105]);

        $this->postJson('/api/admin/game/teams', $payload)
            ->assertOk()
            ->assertJsonPath('data.count', 5);

        $this->postJson('/api/admin/game/teams', $this->batchPayload(
            stage: 3,
            bosses: [1, 5],
            damage: null,
            roles: [101, 102, 103, 104, 105],
            author: 'C阶段作者',
            link: 'https://example.com/c-stage',
        ))->assertOk()
            ->assertJsonPath('data.count', 2);

        $this->assertDatabaseCount('teams', 7);
        $this->assertDatabaseCount('team_roles', 35);
        $this->assertDatabaseCount('team_links', 7);
        $this->assertDatabaseHas('teams', ['boss' => 1, 'damage' => 4200, 'team_key' => '101,102,103,104,105']);
        $this->assertDatabaseHas('teams', ['boss' => 5, 'damage' => 6000]);
        $this->assertDatabaseHas('teams', ['stage' => 3, 'boss' => 1, 'damage' => 7000]);
        $this->assertDatabaseHas('teams', ['stage' => 3, 'boss' => 5, 'damage' => 12000]);
        $this->assertDatabaseHas('team_links', ['difficulty' => 1, 'damage' => 4200, 'status' => 1]);
        $this->assertRoleUseTimes([
            101 => 7,
            102 => 7,
            103 => 7,
            104 => 7,
            105 => 7,
        ]);

        $list = $this->getJson('/api/admin/game/teams?status=1&page=1&pageSize=2');
        $list->assertOk()
            ->assertJsonCount(2, 'data.data')
            ->assertJsonPath('data.total', 7)
            ->assertJsonPath('data.per_page', 2)
            ->assertJsonPath('data.data.0.roles.0.nickname', '魔法角色');

        GameRoleStatistics::updateOrCreate(['game_role_id' => 101], ['use_times' => 5]);
        GameRoleStatistics::updateOrCreate(['game_role_id' => 102], ['use_times' => 50]);
        $options = $this->getJson('/api/admin/game/roles/options');
        $options->assertOk()
            ->assertJsonPath('data.0.id', 102)
            ->assertJsonPath('data.0.search_area_width', 500)
            ->assertJsonPath('data.0.use_times', 50);
    }

    public function test_d_stage_lineup_options_match_leftmost_prefix_and_dedupe_team_key(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-13 12:00:00'));
        $this->createGameRole(201, 'ABC前排', 1, 500);
        $this->createGameRole(202, '中间角色', 1, 300);
        $this->createGameRole(203, 'Zed角色', 1, 100);

        $this->postJson('/api/admin/game/teams', $this->batchPayload(
            stage: 4, bosses: [1], damage: 5000, roles: [201, 202, 203],
        ))->assertOk();
        $this->postJson('/api/admin/game/teams', $this->batchPayload(
            stage: 4, bosses: [2], damage: 5000, roles: [201, 202, 203],
        ))->assertOk();
        $this->postJson('/api/admin/game/teams', $this->batchPayload(
            stage: 2, bosses: [1], damage: null, roles: [201, 202, 203],
        ))->assertOk();
        $latestDStageTeam = Team::query()->where('stage', 4)->orderByDesc('id')->firstOrFail();

        $this->getJson('/api/admin/game/teams/d-stage-lineups/options?prefix=AB')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.team_id', $latestDStageTeam->id)
            ->assertJsonPath('data.0.roles.0.nickname', 'ABC前排')
            ->assertJsonPath('data.0.roles.1.nickname', '中间角色')
            ->assertJsonPath('data.0.roles.2.nickname', 'Zed角色');

        $this->getJson('/api/admin/game/teams/d-stage-lineups/options?prefix=Zed')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        Team::query()->where('stage', 4)->update(['created_at' => Carbon::parse('2026-09-30 23:59:59')]);
        $this->getJson('/api/admin/game/teams/d-stage-lineups/options?prefix=AB')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        Team::query()->where('stage', 4)->update(['status' => 0]);
        $this->getJson('/api/admin/game/teams/d-stage-lineups/options?prefix=AB')
            ->assertOk()
            ->assertJsonCount(0, 'data');
        Carbon::setTestNow();
    }

    public function test_d_stage_lineup_options_filter_by_boss(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-13 12:00:00'));
        $this->createGameRole(211, 'AB前排', 1, 500);
        $this->createGameRole(212, 'AB中排', 1, 300);

        $this->postJson('/api/admin/game/teams', $this->batchPayload(
            stage: 4,
            bosses: [1],
            damage: 5000,
            roles: [211, 212],
            link: 'https://example.com/d-boss-1',
        ))->assertOk();
        $bossOneTeam = Team::query()->where('stage', 4)->where('boss', 1)->firstOrFail();

        $this->postJson('/api/admin/game/teams', $this->batchPayload(
            stage: 4,
            bosses: [2],
            damage: 5000,
            roles: [211, 212],
            link: 'https://example.com/d-boss-2',
        ))->assertOk();

        $this->getJson('/api/admin/game/teams/d-stage-lineups/options?prefix=AB&stage=4&boss[]=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.team_id', $bossOneTeam->id);

        Carbon::setTestNow();
    }

    public function test_bc_stage_lineup_options_merge_bc_stages_and_filter_by_boss(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-13 12:00:00'));
        $this->createGameRole(221, 'AB一', 1, 500);
        $this->createGameRole(222, 'AB二', 1, 400);
        $this->createGameRole(223, 'AB三', 1, 300);
        $this->createGameRole(224, 'AB四', 1, 200);
        $this->createGameRole(225, 'AB五', 1, 100);

        $this->postJson('/api/admin/game/teams', $this->batchPayload(
            stage: 2,
            bosses: [2],
            damage: null,
            roles: [221, 222],
            link: 'https://example.com/b2',
        ))->assertOk();
        $this->postJson('/api/admin/game/teams', $this->batchPayload(
            stage: 3,
            bosses: [2],
            damage: null,
            roles: [223, 224],
            link: 'https://example.com/c2',
        ))->assertOk();
        $this->postJson('/api/admin/game/teams', $this->batchPayload(
            stage: 2,
            bosses: [1],
            damage: null,
            roles: [225, 221],
            link: 'https://example.com/b1',
        ))->assertOk();
        $this->postJson('/api/admin/game/teams', $this->batchPayload(
            stage: 3,
            bosses: [3],
            damage: null,
            roles: [225, 222],
            link: 'https://example.com/c3',
        ))->assertOk();

        foreach ([2, 3] as $stage) {
            $response = $this->getJson(
                "/api/admin/game/teams/d-stage-lineups/options?prefix=AB&stage={$stage}&boss[]=2"
            )
                ->assertOk()
                ->assertJsonCount(2, 'data');

            $teamKeys = collect($response->json('data'))
                ->pluck('team_key')
                ->sort()
                ->values()
                ->all();
            $this->assertSame(['221,222', '223,224'], $teamKeys);
        }

        $this->postJson('/api/admin/game/teams', $this->batchPayload(
            stage: 2,
            bosses: [3],
            damage: null,
            roles: [221, 223],
            link: 'https://example.com/b3',
        ))->assertOk();

        $response = $this->getJson(
            '/api/admin/game/teams/d-stage-lineups/options?prefix=AB&stage=2&boss[]=2&boss[]=3'
        )
            ->assertOk()
            ->assertJsonCount(4, 'data');
        $teamKeys = collect($response->json('data'))
            ->pluck('team_key')
            ->sort()
            ->values()
            ->all();
        $this->assertSame(['221,222', '221,223', '222,225', '223,224'], $teamKeys);

        Carbon::setTestNow();
    }

    public function test_list_includes_zero_atk_in_physical_and_magic_and_sorts_default_list(): void
    {
        $this->postJson('/api/admin/game/teams', $this->batchPayload(stage: 2, bosses: [2], damage: 5000, roles: [103, 104]))->assertOk();
        $this->postJson('/api/admin/game/teams', $this->batchPayload(stage: 4, bosses: [1], damage: 5000, roles: [101, 102]))->assertOk();
        $this->postJson('/api/admin/game/teams', $this->batchPayload(stage: 4, bosses: [2], damage: 5000, roles: [101, 102]))->assertOk();

        $this->getJson('/api/admin/game/teams?status=1&atk_type=1')
            ->assertOk()
            ->assertJsonCount(3, 'data.data')
            ->assertJsonPath('data.data.0.stage', 4)
            ->assertJsonPath('data.data.0.boss', 1)
            ->assertJsonPath('data.data.1.boss', 2);
        $this->getJson('/api/admin/game/teams?status=1&atk_type=-1')
            ->assertOk()
            ->assertJsonCount(3, 'data.data');
    }

    public function test_list_defaults_to_current_month_when_month_is_omitted(): void
    {
        try {
            Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00'));
            $this->postJson('/api/admin/game/teams', $this->batchPayload(stage: 4, bosses: [1], damage: 5000))
                ->assertOk();

            Carbon::setTestNow(Carbon::parse('2026-11-15 12:00:00'));
            $this->postJson('/api/admin/game/teams', $this->batchPayload(stage: 4, bosses: [2], damage: 6000))
                ->assertOk();

            $this->getJson('/api/admin/game/teams?status=1')
                ->assertOk()
                ->assertJsonCount(1, 'data.data')
                ->assertJsonPath('data.total', 1)
                ->assertJsonPath('data.data.0.boss', 2);

            $this->getJson('/api/admin/game/teams?status=1&month=2026-10')
                ->assertOk()
                ->assertJsonCount(1, 'data.data')
                ->assertJsonPath('data.data.0.boss', 1);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_list_defaults_to_twenty_rows_per_page(): void
    {
        $team = Team::query()->create([
            'stage' => 4,
            'uid' => 0,
            'boss' => 1,
            'damage' => 5000,
            'team_key' => '101,102',
            'status' => 1,
            'mode' => 1,
            'atk_value' => 0,
        ]);

        foreach (range(1, 21) as $index) {
            $team->links()->create([
                'url' => "https://example.com/link-{$index}",
                'author' => '分页作者',
                'difficulty' => 1,
                'damage' => 5000,
                'status' => 1,
            ]);
        }

        $this->getJson('/api/admin/game/teams?status=1')
            ->assertOk()
            ->assertJsonCount(20, 'data.data')
            ->assertJsonPath('data.total', 21)
            ->assertJsonPath('data.per_page', 20)
            ->assertJsonPath('data.last_page', 2);

        $this->getJson('/api/admin/game/teams?status=1&page=2')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.current_page', 2);
    }

    public function test_public_team_list_sorts_by_damage_desc_then_id_asc(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00'));

        try {
            $firstTeam = Team::query()->create([
                'stage' => 4,
                'uid' => 0,
                'boss' => 1,
                'damage' => 9000,
                'team_key' => '101,102',
                'status' => 1,
                'mode' => 1,
                'atk_value' => 0,
            ]);
            $firstTeam->teamRoles()->createMany([
                ['role_id' => 101, 'status' => 1],
                ['role_id' => 102, 'status' => 1],
            ]);

            $highestDamageTeam = Team::query()->create([
                'stage' => 4,
                'uid' => 0,
                'boss' => 1,
                'damage' => 12000,
                'team_key' => '103,104',
                'status' => 1,
                'mode' => 1,
                'atk_value' => 0,
            ]);
            $highestDamageTeam->teamRoles()->createMany([
                ['role_id' => 103, 'status' => 1],
                ['role_id' => 104, 'status' => 1],
            ]);

            $sameDamageTeam = Team::query()->create([
                'stage' => 4,
                'uid' => 0,
                'boss' => 2,
                'damage' => 9000,
                'team_key' => '104,105',
                'status' => 1,
                'mode' => 1,
                'atk_value' => 0,
            ]);
            $sameDamageTeam->teamRoles()->createMany([
                ['role_id' => 104, 'status' => 1],
                ['role_id' => 105, 'status' => 1],
            ]);

            $this->getJson('/api/game/teams')
                ->assertOk()
                ->assertJsonCount(3, 'data')
                ->assertJsonPath('data.0.id', $highestDamageTeam->id)
                ->assertJsonPath('data.0.damage', 12000)
                ->assertJsonPath('data.1.id', $firstTeam->id)
                ->assertJsonPath('data.1.damage', 9000)
                ->assertJsonPath('data.2.id', $sameDamageTeam->id)
                ->assertJsonPath('data.2.damage', 9000);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_public_team_list_without_blade_type_returns_full_and_tail_blades(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-15 12:00:00'));

        try {
            $this->postJson('/api/admin/game/teams', $this->batchPayload(stage: 4, bosses: [1], damage: 12000))->assertOk();

            $tailPayload = $this->batchPayload(stage: 4, bosses: [2], damage: 8000);
            $tailPayload['records'][0]['blade_type'] = Team::BLADE_TAIL;
            $tailPayload['records'][0]['tail_time'] = 30;
            $this->postJson('/api/admin/game/teams', $tailPayload)->assertOk();

            $this->getJson('/api/game/teams')
                ->assertOk()
                ->assertJsonCount(2, 'data')
                ->assertJsonPath('data.0.blade_type', Team::BLADE_FULL)
                ->assertJsonPath('data.1.blade_type', Team::BLADE_TAIL);

            $this->getJson('/api/game/teams?blade_type=1')
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.blade_type', Team::BLADE_FULL);

            $this->getJson('/api/game/teams?blade_type=2')
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.blade_type', Team::BLADE_TAIL);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_duplicate_admin_signature_reuses_team_and_keeps_each_source_link(): void
    {
        $this->postJson('/api/admin/game/teams', $this->batchPayload(stage: 4, bosses: [1], damage: 5000))
            ->assertOk();
        $this->postJson('/api/admin/game/teams', $this->batchPayload(
            stage: 4,
            bosses: [1],
            damage: 6000,
            roles: [102, 101],
            author: '第二作者',
            link: 'https://example.com/second',
        ))->assertOk();

        $this->assertDatabaseCount('teams', 1);
        $this->assertDatabaseCount('team_roles', 2);
        $this->assertDatabaseCount('team_links', 2);
        $this->assertDatabaseHas('teams', ['stage' => 4, 'boss' => 1, 'uid' => 0, 'damage' => 6000, 'team_key' => '101,102']);

        $this->getJson('/api/admin/game/teams?status=1&author=第二作者&difficulty=1')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.author', '第二作者')
            ->assertJsonPath('data.data.0.damage', 6000)
            ->assertJsonPath('data.data.0.team_damage', 6000)
            ->assertJsonPath('data.data.0.boss', 1);
    }

    public function test_tail_team_submissions_always_create_separate_teams(): void
    {
        $firstPayload = $this->batchPayload(
            stage: 4,
            bosses: [1],
            damage: 5000,
            author: '尾刀作者甲',
            link: 'https://example.com/tail-first',
        );
        $firstPayload['records'][0]['blade_type'] = Team::BLADE_TAIL;
        $firstPayload['records'][0]['tail_time'] = 45;

        $secondPayload = $this->batchPayload(
            stage: 4,
            bosses: [1],
            damage: 6000,
            author: '尾刀作者乙',
            link: 'https://example.com/tail-second',
        );
        $secondPayload['records'][0]['blade_type'] = Team::BLADE_TAIL;
        $secondPayload['records'][0]['tail_time'] = 45;

        $this->postJson('/api/admin/game/teams', $firstPayload)->assertOk();
        $this->postJson('/api/admin/game/teams', $secondPayload)->assertOk();

        $batchPayload = $this->batchPayload(
            stage: 4,
            bosses: [1],
            damage: 7000,
            author: '尾刀作者丙',
            link: 'https://example.com/tail-batch',
        );
        $batchPayload['records'][0]['blade_type'] = Team::BLADE_TAIL;
        $batchPayload['records'][0]['tail_time'] = 45;
        $batchPayload['records'][] = [
            'stage' => 4,
            'boss' => [1],
            'difficulty' => 1,
            'damage' => 8000,
            'blade_type' => Team::BLADE_TAIL,
            'tail_time' => 60,
            'roles' => [101, 102],
        ];
        $this->postJson('/api/admin/game/teams', $batchPayload)
            ->assertOk()
            ->assertJsonPath('data.count', 2);

        $this->assertDatabaseCount('teams', 4);
        $this->assertDatabaseCount('team_roles', 8);
        $this->assertDatabaseCount('team_links', 4);
        foreach (Team::query()->withCount(['teamRoles', 'links'])->get() as $team) {
            $this->assertSame(2, $team->team_roles_count);
            $this->assertSame(1, $team->links_count);
        }

        $response = $this->getJson('/api/game/teams?blade_type=2')->assertOk();
        $teams = collect($response->json('data'));
        $this->assertCount(4, $teams);
        $this->assertSame([45, 45, 45, 60], $teams->pluck('tail_time')->sort()->values()->all());
        $this->assertTrue($teams->every(fn (array $team): bool => count($team['link']) === 1));
    }

    public function test_matching_signature_in_same_batch_reuses_team_and_uses_highest_damage(): void
    {
        $payload = $this->batchPayload(stage: 4, bosses: [1], damage: 5000);
        $payload['records'][] = [
            'stage' => 4,
            'boss' => [1],
            'difficulty' => 1,
            'damage' => 6000,
            'roles' => [101, 102],
        ];

        $this->postJson('/api/admin/game/teams', $payload)
            ->assertOk()
            ->assertJsonPath('data.count', 2);

        $this->assertDatabaseCount('teams', 1);
        $this->assertDatabaseCount('team_links', 2);
        $this->assertDatabaseCount('team_signature_locks', 2);
        $this->assertDatabaseHas('teams', ['uid' => 0, 'stage' => 4, 'boss' => 1, 'damage' => 6000]);
        $this->assertSame(
            (int) Team::query()->value('id'),
            (int) TeamLink::query()->value('team_id'),
        );
    }

    public function test_all_difficulties_share_one_team_and_keep_first_mode(): void
    {
        foreach ([1, 2, 3, 4] as $difficulty) {
            $payload = $this->batchPayload(
                stage: 4,
                bosses: [1],
                damage: 5000 + $difficulty * 100,
                author: "难度{$difficulty}作者",
                link: "https://example.com/difficulty-{$difficulty}",
            );
            $payload['records'][0]['difficulty'] = $difficulty;
            $this->postJson('/api/admin/game/teams', $payload)->assertOk();
        }

        $this->assertDatabaseCount('teams', 1);
        $this->assertDatabaseCount('team_links', 4);
        $this->assertDatabaseHas('teams', ['mode' => 1, 'damage' => 5400]);

        $manual = $this->batchPayload(
            stage: 4,
            bosses: [1],
            damage: 8000,
            author: '难度5作者',
            link: 'https://example.com/difficulty-5',
        );
        $manual['records'][0]['difficulty'] = 5;
        $this->postJson('/api/admin/game/teams', $manual)->assertOk();

        $this->assertDatabaseCount('teams', 1);
        $this->assertDatabaseCount('team_links', 5);
        $this->assertDatabaseHas('teams', ['mode' => 1, 'damage' => 8000]);
        $this->assertDatabaseHas('team_signature_locks', ['mode' => 1]);
        $this->assertDatabaseMissing('team_signature_locks', ['mode' => 2]);
    }

    public function test_same_signature_from_previous_month_creates_a_new_team_and_lock(): void
    {
        try {
            Carbon::setTestNow(Carbon::parse('2026-10-31 23:59:59'));
            $this->postJson('/api/admin/game/teams', $this->batchPayload(stage: 4, bosses: [1], damage: 5000))
                ->assertOk();

            Carbon::setTestNow(Carbon::parse('2026-11-01 00:00:00'));
            $this->postJson('/api/admin/game/teams', $this->batchPayload(stage: 4, bosses: [1], damage: 6000))
                ->assertOk();

            $this->assertDatabaseCount('teams', 2);
            $this->assertDatabaseCount('team_signature_locks', 3);
            $this->assertDatabaseHas('team_signature_locks', ['year_month' => '2026-10']);
            $this->assertDatabaseHas('team_signature_locks', ['year_month' => '2026-11']);
            $this->assertDatabaseHas('team_signature_locks', [
                'year_month' => '0000-00',
                'mode' => 0,
            ]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_hidden_matching_signature_is_reused_and_restored(): void
    {
        $this->postJson('/api/admin/game/teams', $this->batchPayload(stage: 4, bosses: [1], damage: 5000))
            ->assertOk();
        $this->assertRoleUseTimes([
            101 => 1,
            102 => 1,
        ]);
        $hiddenTeam = Team::query()->firstOrFail();
        $hiddenLink = TeamLink::query()->firstOrFail();
        $this->deleteJson("/api/admin/game/teams/{$hiddenTeam->id}")
            ->assertOk();

        $this->postJson('/api/admin/game/teams', $this->batchPayload(stage: 4, bosses: [1], damage: 6000))
            ->assertOk();

        $this->assertDatabaseCount('teams', 1);
        $this->assertDatabaseCount('team_roles', 2);
        $this->assertDatabaseCount('team_links', 2);
        $this->assertRoleUseTimes([
            101 => 1,
            102 => 1,
        ]);
        $this->assertDatabaseHas('teams', ['id' => $hiddenTeam->id, 'status' => 1, 'damage' => 6000]);
        $this->assertDatabaseHas('team_links', ['id' => $hiddenLink->id, 'status' => 0]);
        $this->assertDatabaseHas('team_links', ['team_id' => $hiddenTeam->id, 'status' => 1, 'damage' => 6000]);
        $this->getJson('/api/admin/game/teams?status=1')
            ->assertOk()
            ->assertJsonCount(1, 'data.data');
    }

    public function test_link_edit_hide_restore_and_status_filter_are_scoped_to_one_link(): void
    {
        $this->postJson('/api/admin/game/teams', $this->batchPayload(stage: 4, bosses: [1], damage: 5000))
            ->assertOk();
        $this->postJson('/api/admin/game/teams', $this->batchPayload(
            stage: 4,
            bosses: [1],
            damage: 6000,
            author: '另一作者',
            link: 'https://example.com/other',
        ))->assertOk();

        $team = Team::query()->firstOrFail();
        $link = TeamLink::query()->where('author', '测试作者')->firstOrFail();
        $otherLink = TeamLink::query()->where('author', '另一作者')->firstOrFail();

        $this->putJson("/api/admin/game/teams/{$team->id}/links/{$link->id}", [
            'author' => '编辑作者',
            'link' => 'https://example.com/edited',
            'difficulty' => 2,
            'damage' => 5500,
        ])->assertOk()
            ->assertJsonPath('data.link_id', $link->id)
            ->assertJsonPath('data.author', '编辑作者')
            ->assertJsonPath('data.difficulty', 2)
            ->assertJsonPath('data.damage', 5500);

        $this->assertDatabaseHas('team_links', ['id' => $otherLink->id, 'author' => '另一作者', 'damage' => 6000]);
        $this->assertDatabaseHas('teams', ['id' => $team->id, 'stage' => 4, 'boss' => 1, 'damage' => 6000]);

        $this->deleteJson("/api/admin/game/teams/{$team->id}/links/{$link->id}")
            ->assertOk();
        $this->getJson('/api/admin/game/teams?status=0')
            ->assertOk()
            ->assertJsonCount(1, 'data.data');
        $this->getJson('/api/admin/game/teams?status=1')
            ->assertOk()
            ->assertJsonCount(1, 'data.data');

        $this->patchJson("/api/admin/game/teams/{$team->id}/links/{$link->id}/status", ['status' => 1])
            ->assertOk();
        $this->getJson('/api/admin/game/teams?status=1')
            ->assertOk()
            ->assertJsonCount(2, 'data.data');
    }

    public function test_update_endpoint_updates_shared_fields_roles_and_primary_link(): void
    {
        $this->postJson('/api/admin/game/teams', $this->batchPayload(
            stage: 4,
            bosses: [1],
            damage: 5000,
            roles: [101, 102],
            author: '第一作者',
            link: 'https://example.com/first',
        ))->assertOk();
        $this->postJson('/api/admin/game/teams', $this->batchPayload(
            stage: 4,
            bosses: [1],
            damage: 6000,
            roles: [101, 102],
            author: '第二作者',
            link: 'https://example.com/second',
        ))->assertOk();

        $team = Team::query()->firstOrFail();
        $links = TeamLink::query()
            ->where('team_id', $team->id)
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $links);

        $this->putJson("/api/admin/game/teams/{$team->id}", [
            'author' => '修改作者',
            'link' => 'https://example.com/updated',
            'stage' => 4,
            'boss' => 2,
            'difficulty' => 5,
            'damage' => 7777,
            'roles' => [105, 101],
        ])->assertOk()
            ->assertJsonPath('data.stage', 4)
            ->assertJsonPath('data.boss', 2)
            ->assertJsonPath('data.mode', 2)
            ->assertJsonPath('data.damage', 7777)
            ->assertJsonPath('data.roles.0.role_id', 101)
            ->assertJsonPath('data.roles.1.role_id', 105);

        $this->assertDatabaseHas('teams', [
            'id' => $team->id,
            'stage' => 4,
            'boss' => 2,
            'mode' => 2,
            'team_key' => '101,105',
            'atk_value' => 2,
            'damage' => 7777,
        ]);
        $this->assertDatabaseCount('team_roles', 2);
        $this->assertDatabaseHas('team_links', [
            'id' => $links[0]->id,
            'author' => '修改作者',
            'url' => 'https://example.com/updated',
            'difficulty' => 5,
            'damage' => 7777,
        ]);
        $this->assertDatabaseHas('team_links', [
            'id' => $links[1]->id,
            'author' => '第二作者',
            'url' => 'https://example.com/second',
            'difficulty' => 1,
            'damage' => 6000,
        ]);
    }

    public function test_system_team_team_key_uses_numeric_role_id_order_for_create_and_update(): void
    {
        $this->createGameRole(99, '低ID宽站位', 1, 100);
        $this->createGameRole(1000, '高ID宽站位', 1, 900);

        $this->postJson('/api/admin/game/teams', $this->batchPayload(
            stage: 4,
            bosses: [1],
            damage: 5000,
            roles: [1000, 99],
        ))->assertOk();

        $team = Team::query()->firstOrFail();

        $this->assertSame('99,1000', $team->team_key);
        $this->getJson("/api/admin/game/teams/{$team->id}")
            ->assertOk()
            ->assertJsonPath('data.roles.0.role_id', 1000)
            ->assertJsonPath('data.roles.1.role_id', 99);

        $this->putJson("/api/admin/game/teams/{$team->id}", [
            'author' => '修改作者',
            'link' => 'https://example.com/updated',
            'stage' => 4,
            'boss' => 1,
            'difficulty' => 1,
            'damage' => 5000,
            'roles' => [102, 101],
        ])->assertOk()
            ->assertJsonPath('data.roles.0.role_id', 102)
            ->assertJsonPath('data.roles.1.role_id', 101);

        $this->assertSame('101,102', $team->fresh()->team_key);
    }

    public function test_team_store_and_update_invalidate_system_source_cache(): void
    {
        $current = now()->format('Ym');
        $previous = now()->copy()->subMonthNoOverflow()->format('Ym');

        $this->seedSystemSourceCache($current, $previous);
        $this->postJson('/api/admin/game/teams', $this->batchPayload())
            ->assertOk();
        $this->assertSystemSourceCacheForgotten($current, $previous);

        $team = Team::query()->firstOrFail();
        $this->seedSystemSourceCache($current, $previous);
        $this->putJson("/api/admin/game/teams/{$team->id}", [
            'author' => '修改作者',
            'link' => 'https://example.com/updated',
            'stage' => 2,
            'boss' => 1,
            'difficulty' => 1,
            'damage' => 4200,
            'roles' => [101, 102],
        ])->assertOk();
        $this->assertSystemSourceCacheForgotten($current, $previous);
    }

    public function test_team_status_and_link_writes_invalidate_system_source_cache(): void
    {
        $current = now()->format('Ym');
        $previous = now()->copy()->subMonthNoOverflow()->format('Ym');

        $this->postJson('/api/admin/game/teams', $this->batchPayload())
            ->assertOk();
        $team = Team::query()->firstOrFail();
        $link = TeamLink::query()->where('team_id', $team->id)->firstOrFail();

        $this->seedSystemSourceCache($current, $previous);
        $this->patchJson("/api/admin/game/teams/{$team->id}/status", [
            'status' => 0,
        ])->assertOk();
        $this->assertSystemSourceCacheForgotten($current, $previous);

        $this->seedSystemSourceCache($current, $previous);
        $this->putJson("/api/admin/game/teams/{$team->id}/links/{$link->id}", [
            'author' => '链接作者',
            'link' => 'https://example.com/link-updated',
            'difficulty' => 2,
            'damage' => 4300,
        ])->assertOk();
        $this->assertSystemSourceCacheForgotten($current, $previous);

        $this->seedSystemSourceCache($current, $previous);
        $this->patchJson(
            "/api/admin/game/teams/{$team->id}/links/{$link->id}/status",
            ['status' => 0]
        )->assertOk();
        $this->assertSystemSourceCacheForgotten($current, $previous);
    }

    public function test_invalid_game_role_is_rejected_without_creating_partial_rows(): void
    {
        $payload = $this->batchPayload();
        $payload['records'][0]['roles'] = [101, 999];

        $this->postJson('/api/admin/game/teams', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['records.0.roles.1']);

        $this->assertDatabaseCount('teams', 0);
        $this->assertDatabaseCount('team_roles', 0);
        $this->assertDatabaseCount('team_links', 0);
    }

    public function test_boss_can_repeat_across_records_but_not_within_one_record(): void
    {
        $payload = $this->batchPayload(stage: 4, bosses: [1], damage: 5000);
        $payload['records'][] = [
            'stage' => 4,
            'boss' => [1],
            'difficulty' => 1,
            'damage' => 6000,
            'roles' => [103, 104],
        ];

        $this->postJson('/api/admin/game/teams', $payload)
            ->assertOk()
            ->assertJsonPath('data.count', 2);

        $this->assertDatabaseCount('teams', 2);
        $this->assertDatabaseCount('team_links', 2);

        $duplicateBossPayload = $this->batchPayload(stage: 4, bosses: [1, 1], damage: 7000);
        $this->postJson('/api/admin/game/teams', $duplicateBossPayload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['records.0.boss']);

        $this->assertDatabaseCount('teams', 2);
        $this->assertDatabaseCount('team_links', 2);
    }

    public function test_role_usage_counts_lineup_once_regardless_of_role_order_and_mode(): void
    {
        $this->postJson('/api/admin/game/teams', $this->batchPayload(
            stage: 2,
            bosses: [1],
            damage: null,
            roles: [101, 102, 103, 104, 105],
        ))->assertOk();

        $manualPayload = $this->batchPayload(
            stage: 2,
            bosses: [1],
            damage: null,
            roles: [105, 104, 103, 102, 101],
            author: '手动作者',
            link: 'https://example.com/manual',
        );
        $manualPayload['records'][0]['difficulty'] = 5;
        $this->postJson('/api/admin/game/teams', $manualPayload)->assertOk();

        $this->assertDatabaseCount('teams', 1);
        $this->assertDatabaseCount('team_links', 2);
        $this->assertDatabaseCount('team_signature_locks', 2);
        $this->assertDatabaseHas('team_signature_locks', [
            'year_month' => '0000-00',
            'mode' => 0,
            'stage' => 2,
            'boss' => 1,
            'team_key' => '101,102,103,104,105',
        ]);
        $this->assertRoleUseTimes([
            101 => 1,
            102 => 1,
            103 => 1,
            104 => 1,
            105 => 1,
        ]);
    }

    public function test_same_batch_duplicate_role_usage_key_counts_once_without_skipping_links(): void
    {
        $payload = $this->batchPayload(
            stage: 4,
            bosses: [1],
            damage: 5000,
            roles: [101, 102, 103, 104, 105],
        );
        $manualPayload = $this->batchPayload(
            stage: 4,
            bosses: [1],
            damage: 6000,
            roles: [105, 104, 103, 102, 101],
            author: '批次手动作者',
            link: 'https://example.com/batch-manual',
        );
        $manualPayload['records'][0]['difficulty'] = 5;
        $payload['records'][] = $manualPayload['records'][0];

        $this->postJson('/api/admin/game/teams', $payload)
            ->assertOk()
            ->assertJsonPath('data.count', 2);

        $this->assertDatabaseCount('teams', 1);
        $this->assertDatabaseCount('team_links', 2);
        $this->assertRoleUseTimes([
            101 => 1,
            102 => 1,
            103 => 1,
            104 => 1,
            105 => 1,
        ]);
    }

    public function test_role_usage_counts_each_stage_and_boss_independently(): void
    {
        $this->postJson('/api/admin/game/teams', $this->batchPayload(
            stage: 2,
            bosses: [1, 2],
            damage: null,
            roles: [101, 102],
        ))->assertOk();
        $this->postJson('/api/admin/game/teams', $this->batchPayload(
            stage: 3,
            bosses: [1],
            damage: null,
            roles: [101, 103],
            author: 'C阶段作者',
            link: 'https://example.com/c-stage-heat',
        ))->assertOk();

        $this->assertRoleUseTimes([
            101 => 3,
            102 => 2,
            103 => 1,
        ]);
    }

    public function test_role_usage_supports_lineups_with_one_to_five_roles(): void
    {
        foreach (range(1, 5) as $size) {
            $this->postJson('/api/admin/game/teams', $this->batchPayload(
                stage: 4,
                bosses: [$size],
                damage: 5000 + $size,
                roles: array_slice([101, 102, 103, 104, 105], 0, $size),
                author: "角色数{$size}作者",
                link: "https://example.com/lineup-size-{$size}",
            ))->assertOk();
        }

        $this->assertRoleUseTimes([
            101 => 5,
            102 => 4,
            103 => 3,
            104 => 2,
            105 => 1,
        ]);
    }

    public function test_existing_role_usage_lock_prevents_increment(): void
    {
        DB::table('team_signature_locks')->insert([
            'year_month' => '0000-00',
            'team_key' => '101,102',
            'mode' => 0,
            'stage' => 2,
            'boss' => 1,
        ]);

        $this->postJson('/api/admin/game/teams', $this->batchPayload(
            stage: 2,
            bosses: [1],
            damage: null,
            roles: [101, 102],
        ))->assertOk();

        $this->assertDatabaseCount('game_role_statistics', 0);
    }

    public function test_role_usage_rolls_back_when_statistics_update_fails(): void
    {
        DB::statement(
            "CREATE TRIGGER fail_game_role_statistics_update
            BEFORE UPDATE ON game_role_statistics
            BEGIN
                SELECT RAISE(ABORT, 'forced role statistics failure');
            END"
        );

        try {
            $this->withoutExceptionHandling()->postJson(
                '/api/admin/game/teams',
                $this->batchPayload(
                    stage: 2,
                    bosses: [1],
                    damage: null,
                    roles: [101, 102],
                ),
            );
            $this->fail('统计更新失败时应抛出数据库异常。');
        } catch (QueryException) {
        }

        $this->assertDatabaseCount('teams', 0);
        $this->assertDatabaseCount('team_roles', 0);
        $this->assertDatabaseCount('team_links', 0);
        $this->assertDatabaseCount('team_signature_locks', 0);
        $this->assertDatabaseCount('game_role_statistics', 0);
    }

    public function test_team_permission_seeder_lists_actions_and_gives_super_admin_all_permissions(): void
    {
        $existingPermission = Permission::create([
            'name' => 'system:custom:existing',
            'display_name' => '既有权限',
            'http_method' => 'GET',
            'http_path' => 'api/admin/custom',
        ]);
        $otherRole = Role::create([
            'name' => 'Data Admin',
            'code' => 'data_admin',
            'description' => '',
            'sort' => 2,
            'status' => 1,
        ]);
        $otherRole->permissions()->attach($existingPermission->id);

        (new TeamPermissionSeeder())->run();

        $superAdmin = Role::query()->where('code', 'super_admin')->firstOrFail();
        $allPermissionIds = Permission::query()->orderBy('id')->pluck('id')->all();
        $superAdminPermissionIds = $superAdmin->permissions()
            ->orderBy('permissions.id')
            ->pluck('permissions.id')
            ->all();
        $this->assertSame($allPermissionIds, $superAdminPermissionIds);
        $this->assertDatabaseHas('role_permission', [
            'role_id' => $otherRole->id,
            'permission_id' => $existingPermission->id,
        ]);

        $createPermission = Permission::query()->where('name', 'system:team:create')->firstOrFail();
        $otherRole->permissions()->attach($createPermission->id);
        (new TeamPermissionSeeder())->run();
        $lineupPermission = Permission::query()->where('name', 'system:team:d-stage-lineup-options')->firstOrFail();
        $this->assertDatabaseHas('role_permission', [
            'role_id' => $otherRole->id,
            'permission_id' => $lineupPermission->id,
        ]);

        $this->getJson('/api/admin/permissions')
            ->assertOk()
            ->assertJsonFragment([
                'name' => 'system:team-link:update',
                'display_name' => '修改来源作业',
            ])
            ->assertJsonFragment([
                'name' => 'system:team-link:delete',
                'display_name' => '隐藏来源作业',
            ])
            ->assertJsonFragment([
                'name' => 'system:team-link:status',
                'display_name' => '恢复来源作业',
            ])
            ->assertJsonFragment([
                'name' => 'system:team:d-stage-lineup-options',
                'display_name' => 'D阶段阵容选项',
            ]);

        $codes = $this->getJson('/api/admin/codes')->assertOk()->json('data');
        $this->assertContains('system:team-link:update', $codes);
        $this->assertContains('system:team-link:delete', $codes);
        $this->assertContains('system:team-link:status', $codes);
        $this->assertContains('system:team:d-stage-lineup-options', $codes);
        $this->assertContains('system:custom:existing', $codes);
    }

    private function seedSystemSourceCache(
        string $current,
        string $previous
    ): void {
        foreach ([$current, $previous] as $yearMonth) {
            foreach (['low', 'high'] as $pool) {
                Cache::put(
                    "system-source:rows:v1:{$yearMonth}:{$pool}",
                    ['stub' => true],
                    now()->addHour()
                );
            }

            Cache::put(
                "systemTripleTeams:{$yearMonth}",
                ['stub' => true],
                now()->addHour()
            );
            Cache::put(
                "systemTripleTeamsMakeTeams:{$yearMonth}",
                ['stub' => true],
                now()->addHour()
            );
        }
    }

    private function assertSystemSourceCacheForgotten(
        string $current,
        string $previous
    ): void {
        foreach (['low', 'high'] as $pool) {
            $this->assertFalse(Cache::has(
                "system-source:rows:v1:{$current}:{$pool}"
            ));
            $this->assertTrue(Cache::has(
                "system-source:rows:v1:{$previous}:{$pool}"
            ));
        }

        $this->assertFalse(Cache::has("systemTripleTeams:{$current}"));
        $this->assertFalse(
            Cache::has("systemTripleTeamsMakeTeams:{$current}")
        );
        $this->assertTrue(Cache::has("systemTripleTeams:{$previous}"));
        $this->assertTrue(
            Cache::has("systemTripleTeamsMakeTeams:{$previous}")
        );
    }

    private function batchPayload(
        int $stage = 2,
        array $bosses = [1, 2],
        ?int $damage = 12000,
        array $roles = [101, 102],
        string $author = '测试作者',
        string $link = 'https://example.com/team',
    ): array {
        return [
            'author' => $author,
            'link' => $link,
            'records' => [[
                'stage' => $stage,
                'boss' => $bosses,
                'difficulty' => 1,
                'damage' => $damage,
                'roles' => $roles,
            ]],
        ];
    }

    private function assertRoleUseTimes(array $expected): void
    {
        foreach ($expected as $roleId => $useTimes) {
            $this->assertDatabaseHas('game_role_statistics', [
                'game_role_id' => $roleId,
                'use_times' => $useTimes,
            ]);
        }
    }

    private function createTestTables(): void
    {
        foreach (['game_role_statistics', 'team_signature_locks', 'team_roles', 'team_links', 'teams', 'game_roles', 'role_permission', 'permissions', 'admin_role', 'admins', 'roles'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('code')->unique();
            $table->string('description')->default('');
            $table->integer('sort')->default(0);
            $table->tinyInteger('status')->default(1);
            $table->timestamps();
        });

        Schema::create('permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->unique();
            $table->string('display_name');
            $table->unsignedBigInteger('menu_id')->nullable();
            $table->string('http_method')->default('GET');
            $table->string('http_path');
            $table->timestamps();
        });

        Schema::create('role_permission', function (Blueprint $table): void {
            $table->unsignedBigInteger('role_id');
            $table->unsignedBigInteger('permission_id');
            $table->primary(['role_id', 'permission_id']);
        });

        Schema::create('admins', function (Blueprint $table): void {
            $table->id();
            $table->string('username')->unique();
            $table->string('password');
            $table->string('nickname')->default('');
            $table->string('avatar')->default('');
            $table->string('email')->default('');
            $table->string('mobile')->default('');
            $table->tinyInteger('status')->default(1);
            $table->timestamp('last_login_at')->nullable();
            $table->string('last_login_ip')->default('');
            $table->timestamps();
        });

        Schema::create('admin_role', function (Blueprint $table): void {
            $table->unsignedBigInteger('admin_id');
            $table->unsignedBigInteger('role_id');
            $table->primary(['admin_id', 'role_id']);
        });

        Schema::create('game_roles', function (Blueprint $table): void {
            $table->unsignedBigInteger('id')->primary();
            $table->unsignedBigInteger('role_id')->unique();
            $table->unsignedBigInteger('role_id_1');
            $table->unsignedBigInteger('role_id_3');
            $table->unsignedBigInteger('role_id_6')->nullable();
            $table->unsignedTinyInteger('element');
            $table->unsignedTinyInteger('obtain')->nullable();
            $table->unsignedTinyInteger('probability')->nullable();
            $table->date('up_time')->nullable();
            $table->tinyInteger('atk_type');
            $table->boolean('is_clan_battle')->default(false);
            $table->string('name');
            $table->string('nickname');
            $table->unsignedInteger('search_area_width');
            $table->unsignedTinyInteger('position');
            $table->boolean('status')->default(true);
            $table->timestamps();
        });

        Schema::create('game_role_statistics', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('game_role_id')->unique();
            $table->unsignedBigInteger('use_times')->default(0);
            $table->timestamps();
        });

        Schema::create('teams', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedTinyInteger('stage');
            $table->unsignedTinyInteger('blade_type')->default(1);
            $table->unsignedInteger('source_team_id')->nullable();
            $table->unsignedInteger('uid')->default(0);
            $table->unsignedTinyInteger('boss');
            $table->unsignedInteger('damage');
            $table->string('team_key', 100);
            $table->unsignedTinyInteger('status')->default(1);
            $table->unsignedTinyInteger('mode');
            $table->tinyInteger('atk_value');
            $table->text('remark')->nullable();
            $table->unsignedBigInteger('import_timestamp')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->nullable();
        });

        Schema::create('team_roles', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('team_id');
            $table->unsignedInteger('role_id');
            $table->unsignedTinyInteger('status')->default(1);
            $table->unique(['team_id', 'role_id']);
        });

        Schema::create('team_links', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('team_id');
            $table->string('url', 1000);
            $table->string('author', 32);
            $table->unsignedTinyInteger('difficulty');
            $table->unsignedInteger('damage');
            $table->unsignedSmallInteger('tail_time')->nullable();
            $table->unsignedTinyInteger('status')->default(1);
            $table->string('note', 255)->nullable();
        });

        Schema::create('team_signature_locks', function (Blueprint $table): void {
            $table->id();
            $table->char('year_month', 7);
            $table->string('team_key', 100);
            $table->unsignedTinyInteger('mode');
            $table->unsignedTinyInteger('stage');
            $table->unsignedTinyInteger('boss');
            $table->unsignedTinyInteger('blade_type')->default(1);
            $table->unique(['year_month', 'team_key', 'stage', 'boss', 'blade_type']);
        });
    }

    private function createGameRole(int $id, string $nickname, int $atkType, int $searchAreaWidth): void
    {
        GameRole::create([
            'id' => $id,
            'role_id' => $id * 100 + 1,
            'role_id_1' => $id * 100 + 11,
            'role_id_3' => $id * 100 + 31,
            'role_id_6' => null,
            'element' => 1,
            'atk_type' => $atkType,
            'is_clan_battle' => true,
            'name' => $nickname,
            'nickname' => $nickname,
            'search_area_width' => $searchAreaWidth,
            'position' => 1,
            'obtain' => 1,
            'probability' => 1,
            'up_time' => null,
            'status' => true,
        ]);
    }
}
