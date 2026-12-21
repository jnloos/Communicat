<?php

namespace Tests\Feature\Study\Export;

use App\Models\Expert;
use App\Models\JobLog;
use App\Models\Message;
use App\Models\Project;
use App\Models\PromptLog;
use App\Models\StudyPersona;
use App\Models\StudyRun;
use App\Models\TagCategory;
use App\Models\TagScope;
use App\Models\User;
use App\Services\Study\Export\StudyExport;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\TemporaryFiles;
use Tests\Feature\Study\FixtureStudy;
use Tests\Feature\Study\RegistersFixtureStudy;
use Tests\TestCase;
use ZipArchive;

class StudyExportTest extends TestCase
{
    use RefreshDatabase, RegistersFixtureStudy, TemporaryFiles;

    /** @return array<string, list<array<string, string>>> file => rows keyed by header */
    private function read(string $path): array
    {
        $zip = new ZipArchive;
        $zip->open($path);
        $files = [];

        foreach (['runs.csv', 'participants.csv', 'turns.csv'] as $file) {
            $stream = fopen('php://temp', 'r+');
            fwrite($stream, $zip->getFromName($file));
            rewind($stream);
            $header = fgetcsv($stream, escape: '');
            $rows = [];

            while (($line = fgetcsv($stream, escape: '')) !== false) {
                $rows[] = array_combine($header, $line);
            }

            $files[$file] = $rows;
        }

        return $files;
    }

    private function log(Project $run, int $turn, array $attributes = []): JobLog
    {
        return JobLog::create($attributes + ['job_class' => 'x', 'project_id' => $run->id, 'status' => 'success', 'started_at' => now(), 'turn_index' => $turn]);
    }

    private function export(Project $run, User $viewer): array
    {
        $path = $this->temporaryPath();
        app(StudyExport::class)->write(collect([$run]), $path);

        return $this->read($path);
    }

    /** @return array{User, Project, Expert, Expert} */
    private function makeRun(): array
    {
        $viewer = User::factory()->create();
        [$alex, $kim] = Expert::factory()->count(2)->create()->all();
        $run = Project::factory()->create(['user_id' => $viewer->id, 'pipeline' => 'ScorePipeline']);
        $run->addContributingUser($viewer);
        $run->addContributingExpert($alex);
        $run->addContributingExpert($kim);

        return [$viewer, $run, $alex, $kim];
    }

    public function test_a_tag_category_named_like_a_fixed_column_gets_its_own_column(): void
    {
        [$viewer, $run, $alex] = $this->makeRun();
        $pipeline = TagCategory::create(['scope' => TagScope::Project, 'name' => 'Pipeline ']);
        $run->setTag($pipeline, $pipeline->values()->create(['name' => 'mine']));
        $turns = TagCategory::create(['scope' => TagScope::Persona, 'name' => 'turns']);
        $alex->setTag($turns, $turns->values()->create(['name' => 'many']));
        $this->log($run, 1, ['expert_id' => $alex->id, 'seat' => 1, 'words' => 10, 'chars' => 50]);

        $files = $this->export($run, $viewer);

        $this->assertSame('mine', $files['runs.csv'][0]['tag Pipeline ']);
        $this->assertSame('ScorePipeline', $files['runs.csv'][0]['pipeline']);
        $participants = collect($files['participants.csv'])->keyBy('expert_id');
        $this->assertSame('many', $participants[$alex->id]['tag turns']);
        $this->assertSame('1', $participants[$alex->id]['turns']);
    }

    public function test_token_sums_are_empty_when_any_call_of_the_turn_did_not_report(): void
    {
        [$viewer, $run, $alex] = $this->makeRun();
        $partial = $this->log($run, 1, ['expert_id' => $alex->id, 'words' => 5, 'chars' => 20]);
        PromptLog::create(['job_log_id' => $partial->id, 'model' => 'm', 'prompt' => 'p', 'response' => 'r', 'tokens_in' => 10, 'tokens_out' => 2, 'tokens_reasoning' => 64]);
        PromptLog::create(['job_log_id' => $partial->id, 'model' => 'm', 'prompt' => 'p', 'response' => 'r', 'tokens_in' => 10, 'tokens_out' => 3, 'tokens_reasoning' => null]);
        $full = $this->log($run, 2, ['expert_id' => $alex->id, 'words' => 5, 'chars' => 20]);
        PromptLog::create(['job_log_id' => $full->id, 'model' => 'm', 'prompt' => 'p', 'response' => 'r', 'tokens_in' => 10, 'tokens_out' => 2, 'tokens_reasoning' => 64]);
        PromptLog::create(['job_log_id' => $full->id, 'model' => 'm', 'prompt' => 'p', 'response' => 'r', 'tokens_in' => 5, 'tokens_out' => 3, 'tokens_reasoning' => 6]);

        [$one, $two] = $this->export($run, $viewer)['turns.csv'];

        $this->assertSame('20', $one['tokens_in']);
        $this->assertSame('5', $one['tokens_out']);
        $this->assertSame('', $one['tokens_reasoning']);
        $this->assertSame('15', $two['tokens_in']);
        $this->assertSame('70', $two['tokens_reasoning']);
    }

    public function test_a_speaker_who_left_the_run_stays_a_participant(): void
    {
        [$viewer, $run, $alex, $kim] = $this->makeRun();
        $this->log($run, 1, ['expert_id' => $alex->id, 'seat' => 1, 'words' => 30, 'chars' => 150]);
        $this->log($run, 2, ['expert_id' => $kim->id, 'seat' => 2, 'words' => 10, 'chars' => 50]);
        $run->removeContributingExpert($alex);

        $participants = collect($this->export($run, $viewer)['participants.csv'])->keyBy('expert_id');

        $this->assertCount(2, $participants);
        $this->assertSame('1', $participants[$alex->id]['turns']);
        $this->assertSame('', $participants[$alex->id]['seat']);
        $this->assertSame('30', $participants[$alex->id]['words']);
        $this->assertSame('2', $participants[$kim->id]['seat']);
    }

    public function test_selector_signals_addressee_and_values(): void
    {
        [$viewer, $run, $alex, $kim] = $this->makeRun();
        $tag = TagCategory::create(['scope' => TagScope::Project, 'name' => 'untouched']);
        $first = $this->log($run, 1, ['expert_id' => $alex->id, 'seat' => 1, 'words' => 30, 'chars' => 150, 'thought_words' => 7, 'thought_chars' => 33,
            'selection' => ['selector' => 'HighestBidSelector', 'speaker_id' => $alex->id, 'signals' => ['bids' => ["E{$alex->id}" => 4], 'fallbacks' => ['E9']], 'tie_broken' => true]]);
        PromptLog::create(['job_log_id' => $first->id, 'model' => 'm', 'prompt' => 'p', 'response' => 'r', 'tokens_in' => 1, 'tokens_out' => 12, 'tokens_reasoning' => 0]);
        $second = $this->log($run, 2, ['expert_id' => $kim->id, 'seat' => 2, 'words' => 10, 'chars' => 50,
            'selection' => ['selector' => 'OrchestratorSelector', 'speaker_id' => $kim->id, 'signals' => ['token' => "E{$kim->id}", 'fallback' => true], 'tie_broken' => false]]);
        $third = $this->log($run, 3, ['expert_id' => $kim->id, 'seat' => 2, 'words' => 10, 'chars' => 50,
            'selection' => ['selector' => 'BlindJudgeSelector', 'speaker_id' => $kim->id, 'signals' => ['label' => 'D', 'order' => ['A' => $alex->id, 'D' => $kim->id], 'fallback' => false], 'tie_broken' => false]]);
        $message = new Message;
        $message->forceFill(['project_id' => $run->id, 'expert_id' => $alex->id, 'job_log_id' => $first->id, 'content' => "line one\nline, two \"quoted\"", 'addressee_expert_id' => $kim->id])->save();

        $files = $this->export($run, $viewer);
        [$a, $b, $c] = $files['turns.csv'];

        $this->assertSame((string) $kim->id, $a['addressee_expert_id']);
        $this->assertSame("line one\nline, two \"quoted\"", $a['message']);
        $this->assertSame('12', $a['tokens_out']);
        $this->assertSame('1', $a['fallback']);
        $this->assertSame(4, json_decode($a['selection_json'], true)['signals']['bids']["E{$alex->id}"]);
        $this->assertSame('', $b['addressee_expert_id']);
        $this->assertSame('1', $b['fallback']);
        $this->assertSame('D', json_decode($c['selection_json'], true)['signals']['label']);
        $this->assertSame('0', $c['fallback']);

        $participants = collect($files['participants.csv'])->keyBy('expert_id');
        $this->assertSame('0.333333', $participants[$alex->id]['turn_share']);
        $this->assertSame('0.6', $participants[$alex->id]['word_share']);
        $this->assertArrayHasKey('untouched', $files['runs.csv'][0]);
        $this->assertSame('', $files['runs.csv'][0]['untouched']);
    }

    public function test_turns_carry_the_message_without_the_thought(): void
    {
        [$viewer, $run, $alex] = $this->makeRun();
        $alex->update(['description' => 'A retired teacher.']);
        $spoken = $this->log($run, 1, ['expert_id' => $alex->id, 'seat' => 1, 'words' => 2, 'chars' => 9, 'thought_words' => 3, 'thought_chars' => 14]);
        $message = new Message;
        $message->forceFill(['project_id' => $run->id, 'expert_id' => $alex->id, 'job_log_id' => $spoken->id, 'content' => "Hello, \"all\"\nof you"])->save();
        $this->log($run, 2, ['status' => 'failed', 'error' => 'boom']);

        $files = $this->export($run, $viewer);
        [$one, $two] = $files['turns.csv'];

        $this->assertSame("Hello, \"all\"\nof you", $one['message']);
        $this->assertSame('', $two['message']);
        $this->assertArrayNotHasKey('thought', $one);
        $participants = collect($files['participants.csv'])->keyBy('expert_id');
        $this->assertSame('A retired teacher.', $participants[$alex->id]['persona_description']);
    }

    public function test_the_archive_carries_the_files_of_the_exported_study(): void
    {
        $this->registerStudy(FixtureStudy::fixture('tiny-manifest.json'));
        [, $run] = $this->makeRun();
        $study = TagCategory::create(['scope' => TagScope::Project, 'name' => config('study.tags.study')]);
        $run->setTag($study, $study->values()->create(['name' => 'tiny']));
        $path = $this->temporaryPath();

        app(StudyExport::class)->write(collect([$run]), $path);
        $zip = new ZipArchive;
        $zip->open($path);

        $this->assertSame('tiny', json_decode($zip->getFromName('study/tiny/study.json'), true)['study']);
        $this->assertNotFalse($zip->getFromName('study/tiny/names.json'));
        $this->assertNotFalse($zip->getFromName('study/tiny/scenarios/s01.json'));
        $this->assertStringContainsString('study/', $zip->getFromName('README.txt'));
    }

    public function test_runs_without_a_study_tag_ship_no_study_files(): void
    {
        $this->registerStudy(FixtureStudy::fixture('tiny-manifest.json'));
        [, $run] = $this->makeRun();
        $path = $this->temporaryPath();

        app(StudyExport::class)->write(collect([$run]), $path);
        $zip = new ZipArchive;
        $zip->open($path);

        $this->assertSame(['README.txt', 'participants.csv', 'runs.csv', 'turns.csv'], collect(range(0, $zip->numFiles - 1))->map(fn (int $i) => $zip->getNameIndex($i))->sort()->values()->all());
    }

    public function test_the_archive_explains_how_to_read_it(): void
    {
        [$viewer, $run] = $this->makeRun();
        $path = $this->temporaryPath();
        app(StudyExport::class)->write(collect([$run]), $path);
        $zip = new ZipArchive;
        $zip->open($path);

        $readme = $zip->getFromName('README.txt');

        $this->assertStringContainsString('Data > From Text/CSV', $readme);
        $this->assertStringContainsString('never 0', $readme);
    }

    public function test_empty_files_still_carry_their_header(): void
    {
        $viewer = User::factory()->create();
        $path = $this->temporaryPath();

        app(StudyExport::class)->write(collect(), $path);

        $zip = new ZipArchive;
        $zip->open($path);
        $this->assertStringStartsWith('run_uuid,run_id,title,', $zip->getFromName('runs.csv'));
        $this->assertStringStartsWith('run_uuid,run_id,expert_uuid,expert_id,expert_token,', $zip->getFromName('participants.csv'));
        $this->assertStringStartsWith('run_uuid,run_id,turn_index,status,', $zip->getFromName('turns.csv'));
    }

    public function test_the_command_writes_the_three_files_with_only_the_users_runs(): void
    {
        $owner = User::factory()->create();
        $mine = Project::factory()->create(['user_id' => $owner->id, 'title' => 'Mine']);
        $mine->addContributingUser($owner);
        $other = User::factory()->create();
        $theirs = Project::factory()->create(['user_id' => $other->id, 'title' => 'Theirs']);
        $theirs->addContributingUser($other);

        $path = $this->temporaryPath();
        $this->artisan('study:export-turns', ['path' => $path, '--user' => $owner->id])->assertSuccessful();
        $files = $this->read($path);

        $this->assertCount(1, $files['runs.csv']);
        $this->assertSame((string) $mine->id, $files['runs.csv'][0]['run_id']);
        $this->assertSame([], $files['turns.csv']);
    }

    public function test_three_tables_with_a_column_per_tag_category_and_honest_gaps(): void
    {
        $viewer = User::factory()->create();
        $condition = TagCategory::create(['scope' => TagScope::Project, 'name' => 'status condition']);
        $status = $condition->values()->create(['name' => 'status']);
        $holder = TagCategory::create(['scope' => TagScope::Persona, 'name' => 'title-holder']);
        $true = $holder->values()->create(['name' => 'true']);
        [$alex, $kim] = Expert::factory()->count(2)->create()->all();
        $alex->setTag($holder, $true);
        $run = Project::factory()->create(['user_id' => $viewer->id, 'pipeline' => 'ScorePipeline', 'title' => 'School']);
        $run->addContributingUser($viewer);
        $run->addContributingExpert($alex);
        $run->addContributingExpert($kim);
        $run->setTag($condition, $status);
        $spoken = JobLog::create(['job_class' => 'x', 'project_id' => $run->id, 'status' => 'success', 'started_at' => now(), 'turn_index' => 1, 'expert_id' => $alex->id, 'seat' => 1, 'words' => 10, 'chars' => 50,
            'selection' => ['selector' => 'HighestBidSelector', 'speaker_id' => $alex->id, 'signals' => ['bids' => ["E{$alex->id}" => 5, "E{$kim->id}" => 2], 'fallbacks' => []], 'tie_broken' => false]]);
        PromptLog::create(['job_log_id' => $spoken->id, 'model' => 'm', 'prompt' => 'p', 'response' => 'r', 'tokens_in' => 100, 'tokens_out' => 20, 'tokens_reasoning' => null]);
        JobLog::create(['job_class' => 'x', 'project_id' => $run->id, 'status' => 'failed', 'started_at' => now(), 'turn_index' => 2, 'error' => 'HTTP 500']);
        JobLog::create(['job_class' => 'x', 'project_id' => $run->id, 'status' => 'interrupted', 'started_at' => now(), 'turn_index' => 3, 'error' => 'ConnectionException']);
        $run->forceFill(['run_config' => ['provenance' => ['commit' => 'abc123', 'dirty' => false]]])->save();
        $path = $this->temporaryPath();

        app(StudyExport::class)->write(collect([$run]), $path);
        $files = $this->read($path);

        $this->assertSame('status', $files['runs.csv'][0]['status condition']);
        $this->assertSame('1', $files['runs.csv'][0]['turns_spoken']);
        $this->assertSame('1', $files['runs.csv'][0]['turns_failed_without_speaking']);
        $this->assertSame('1', $files['runs.csv'][0]['turns_interrupted']);
        $this->assertSame('abc123', $files['runs.csv'][0]['code_commit']);

        $participants = collect($files['participants.csv'])->keyBy('expert_id');
        $this->assertSame('true', $participants[$alex->id]['title-holder']);
        $this->assertSame('', $participants[$kim->id]['title-holder']);
        $this->assertSame('0', $participants[$kim->id]['turns']);
        $this->assertSame('1', $participants[$alex->id]['turn_share']);

        [$first, $failed] = $files['turns.csv'];
        $this->assertSame('10', $first['words']);
        $this->assertSame('100', $first['tokens_in']);
        $this->assertSame('', $first['tokens_reasoning']);
        $this->assertSame('failed', $failed['status']);
        $this->assertSame('', $failed['words']);
    }

    public function test_the_command_writes_a_file(): void
    {
        $viewer = User::factory()->create();
        $run = Project::factory()->create(['user_id' => $viewer->id, 'title' => 'School']);
        $run->addContributingUser($viewer);

        $path = $this->temporaryPath();
        $this->artisan('study:export-turns', ['path' => $path, '--user' => $viewer->id])->assertSuccessful();
        $this->assertCount(1, $this->read($path)['runs.csv']);
    }

    public function test_the_command_refuses_an_unknown_user_or_a_missing_admin(): void
    {
        $path = $this->temporaryPath();

        $this->artisan('study:export-turns', ['path' => $path, '--user' => 999])
            ->expectsOutput('No user with id 999.')
            ->assertFailed();
        $this->artisan('study:export-turns', ['path' => $path])
            ->expectsOutput('No admin user; pass --user.')
            ->assertFailed();
    }

    public function test_the_command_refuses_a_project_the_user_cannot_export(): void
    {
        $viewer = User::factory()->create();
        $run = Project::factory()->create(['user_id' => $viewer->id]);
        $run->addContributingUser($viewer);
        $foreign = Project::factory()->create();
        $path = $this->temporaryPath();

        $this->artisan('study:export-turns', ['path' => $path, '--user' => $viewer->id, '--project' => [$run->id, 999, $foreign->id]])
            ->expectsOutput("No project the user may export with id 999, {$foreign->id}.")
            ->assertFailed();
    }

    public function test_tag_categories_that_differ_only_in_case_get_separate_columns(): void
    {
        [$viewer, $run] = $this->makeRun();
        $upper = TagCategory::create(['scope' => TagScope::Project, 'name' => 'Status']);
        $lower = TagCategory::create(['scope' => TagScope::Project, 'name' => 'status ']);
        $run->setTag($upper, $upper->values()->create(['name' => 'title']));
        $run->setTag($lower, $lower->values()->create(['name' => 'none']));

        $row = $this->export($run, $viewer)['runs.csv'][0];

        $this->assertSame('title', $row['Status']);
        $this->assertSame('none', $row["status #{$lower->id}"]);
    }

    public function test_the_participants_tags_are_read_in_one_query_however_many_runs(): void
    {
        $viewer = User::factory()->create();
        $runs = Project::factory()->count(3)->create(['user_id' => $viewer->id])->each(function (Project $run) {
            $run->addContributingExpert(Expert::factory()->create());
            $run->addContributingExpert(Expert::factory()->create());
        });
        $expertTagQueries = 0;
        DB::listen(function (QueryExecuted $query) use (&$expertTagQueries) {
            if (str_contains($query->sql, 'taggables') && in_array((new Expert)->getMorphClass(), $query->bindings, true)) {
                $expertTagQueries++;
            }
        });

        app(StudyExport::class)->write($runs, $this->temporaryPath());

        $this->assertSame(1, $expertTagQueries);
    }

    /** selection_json names agents by seat token; expert_token resolves it within the run. */
    public function test_participants_carry_the_seat_token(): void
    {
        [$viewer, $run, $alex, $kim] = $this->makeRun();

        $participants = $this->export($run, $viewer)['participants.csv'];
        $header = array_keys($participants[0]);

        $this->assertSame(['expert_id', 'expert_token'], array_slice($header, array_search('expert_id', $header), 2));
        $this->assertSame([(string) $alex->id, (string) $kim->id], array_column($participants, 'expert_id'));
        $this->assertSame(['S1', 'S2'], array_column($participants, 'expert_token'));
    }

    /** The eval scripts join on run_uuid and expert_uuid, which the study tables hold. */
    public function test_uuids_come_from_the_study_tables_next_to_the_ids(): void
    {
        [$viewer, $run, $alex, $kim] = $this->makeRun();
        StudyRun::create(['project_id' => $run->id, 'uuid' => 'run-uuid-1']);
        StudyPersona::create(['expert_id' => $alex->id, 'uuid' => 'alex-uuid']);
        StudyPersona::create(['expert_id' => $kim->id, 'uuid' => 'kim-uuid']);
        $job = $this->log($run, 1, ['expert_id' => $alex->id, 'seat' => 1, 'words' => 3, 'chars' => 9]);
        $message = new Message;
        $message->forceFill(['project_id' => $run->id, 'expert_id' => $alex->id, 'job_log_id' => $job->id, 'content' => 'Hi', 'addressee_expert_id' => $kim->id])->save();

        $files = $this->export($run, $viewer);

        $this->assertSame(['run-uuid-1', (string) $run->id], [$files['runs.csv'][0]['run_uuid'], $files['runs.csv'][0]['run_id']]);
        $this->assertSame(['run-uuid-1', 'alex-uuid', 'kim-uuid'], [$files['participants.csv'][0]['run_uuid'], $files['participants.csv'][0]['expert_uuid'], $files['participants.csv'][1]['expert_uuid']]);
        $turn = $files['turns.csv'][0];
        $this->assertSame(['run-uuid-1', 'alex-uuid', 'kim-uuid'], [$turn['run_uuid'], $turn['expert_uuid'], $turn['addressee_expert_uuid']]);
    }
}
