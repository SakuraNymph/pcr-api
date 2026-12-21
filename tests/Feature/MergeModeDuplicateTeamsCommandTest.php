<?php

namespace Tests\Feature;

use App\Models\Team;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MergeModeDuplicateTeamsCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->createTestTables();
    }

    public function test_dry_run_does_not_change_data(): void
    {
        [$auto, $manual] = $this->createModePair();

        $this->artisan('teams:merge-mode-duplicates')
            ->assertExitCode(0);

        $this->assertDatabaseHas('teams', ['id' => $auto->id]);
        $this->assertDatabaseHas('teams', ['id' => $manual->id]);
    }

    public function test_execute_merges_links_and_removes_manual_team(): void
    {
        [$auto, $manual] = $this->createModePair();

        $userCopy = Team::query()->create([
            'stage' => 4,
            'blade_type' => Team::BLADE_FULL,
            'source_team_id' => $manual->id,
            'uid' => 99,
            'boss' => 1,
            'damage' => 6000,
            'team_key' => '101,102',
            'status' => 1,
            'mode' => 2,
            'atk_value' => 0,
        ]);

        $this->artisan('teams:merge-mode-duplicates', ['--execute' => true])
            ->assertExitCode(0);

        $this->assertDatabaseMissing('teams', ['id' => $manual->id]);
        $this->assertDatabaseMissing('teams', ['id' => $userCopy->id]);
        $this->assertDatabaseHas('teams', [
            'id' => $auto->id,
            'status' => 1,
            'damage' => 9000,
        ]);
        $this->assertDatabaseCount('team_links', 2);
        $this->assertDatabaseHas('team_links', [
            'team_id' => $auto->id,
            'damage' => 9000,
        ]);
    }

    /**
     * @return array{0: Team, 1: Team}
     */
    private function createModePair(): array
    {
        $auto = Team::query()->create([
            'stage' => 4,
            'blade_type' => Team::BLADE_FULL,
            'source_team_id' => null,
            'uid' => 0,
            'boss' => 1,
            'damage' => 6000,
            'team_key' => '101,102',
            'status' => 1,
            'mode' => 1,
            'atk_value' => 0,
        ]);
        $auto->links()->create([
            'url' => 'https://example.com/auto',
            'author' => '自动作者',
            'difficulty' => 1,
            'damage' => 6000,
            'status' => 1,
        ]);

        $manual = Team::query()->create([
            'stage' => 4,
            'blade_type' => Team::BLADE_FULL,
            'source_team_id' => null,
            'uid' => 0,
            'boss' => 1,
            'damage' => 9000,
            'team_key' => '101,102',
            'status' => 0,
            'mode' => 2,
            'atk_value' => 0,
        ]);
        $manual->links()->create([
            'url' => 'https://example.com/manual',
            'author' => '手动作者',
            'difficulty' => 5,
            'damage' => 9000,
            'status' => 1,
        ]);

        return [$auto, $manual];
    }

    private function createTestTables(): void
    {
        foreach (['team_links', 'team_roles', 'teams'] as $table) {
            Schema::dropIfExists($table);
        }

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
    }
}
