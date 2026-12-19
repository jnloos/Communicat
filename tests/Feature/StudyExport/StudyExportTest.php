<?php

namespace Tests\Feature\StudyExport;

use App\Discussion\Values\BidResolution;
use App\Discussion\Values\JevAgentBid;
use App\Discussion\Values\JevBid;
use App\Discussion\Values\JevPick;
use App\Discussion\Values\SelectionRecord;
use App\Models\Expert;
use App\Models\JobLog;
use App\Models\Message;
use App\Models\Project;
use App\Models\ProjectGroup;
use App\Models\PromptLog;
use App\Models\TagCategory;
use App\Models\TagScope;
use App\Models\User;
use App\Services\StudyExport\StudyExport;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\TemporaryFiles;
use Tests\TestCase;
use ZipArchive;

class StudyExportTest extends TestCase
{
    use RefreshDatabase, TemporaryFiles;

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
        app(StudyExport::class)->write(collect([$run]), $viewer, $path);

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
        $group = TagCategory::create(['scope' => TagScope::Project, 'name' => 'Group ']);
        $run->setTag($group, $group->values()->create(['name' => 'mine']));
        $turns = TagCategory::create(['scope' => TagScope::Persona, 'name' => 'turns']);
        $alex->setTag($turns, $turns->values()->create(['name' => 'many']));
        $this->log($run, 1, ['expert_id' => $alex->id, 'seat' => 1, 'words' => 10, 'chars' => 50]);

        $files = $this->export($run, $viewer);

        $this->assertSame('mine', $files['runs.csv'][0]['tag Group ']);
        $this->assertSame('', $files['runs.csv'][0]['group']);
        $participants = collect($files['participants.csv'])->keyBy('expert_uuid');
        $this->assertSame('many', $participants[$alex->uuid]['tag turns']);
        $this->assertSame('1', $participants[$alex->uuid]['turns']);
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

        $participants = collect($this->export($run, $viewer)['participants.csv'])->keyBy('expert_uuid');

        $this->assertCount(2, $participants);
        $this->assertSame('1', $participants[$alex->uuid]['turns']);
        $this->assertSame('', $participants[$alex->uuid]['seat']);
        $this->assertSame('30', $participants[$alex->uuid]['words']);
        $this->assertSame('2', $participants[$kim->uuid]['seat']);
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

        $this->assertSame($kim->uuid, $a['addressee_expert_uuid']);
        $this->assertSame('7', $a['thought_words']);
        $this->assertSame('12', $a['tokens_out']);
        $this->assertSame('1', $a['fallback']);
        $this->assertSame('1', $a['tie_broken']);
        $this->assertSame('4', $a['speaker_bid']);
        $this->assertSame('', $b['addressee_expert_uuid']);
        $this->assertSame('1', $b['fallback']);
        $this->assertSame('0', $b['tie_broken']);
        $this->assertSame('', $b['speaker_bid']);
        $this->assertSame('D', $c['judge_label']);
        $this->assertSame('0', $c['fallback']);
        $this->assertSame('', $a['judge_label']);

        $participants = collect($files['participants.csv'])->keyBy('expert_uuid');
        $this->assertSame('0.333333', $participants[$alex->uuid]['turn_share']);
        $this->assertSame('0.6', $participants[$alex->uuid]['word_share']);
        $this->assertSame('30', $participants[$alex->uuid]['words_per_turn']);
        $this->assertSame('10', $participants[$kim->uuid]['words_per_turn']);
        $this->assertArrayHasKey('untouched', $files['runs.csv'][0]);
        $this->assertSame('', $files['runs.csv'][0]['untouched']);
    }

    public function test_turns_carry_the_message_and_the_speakers_thought(): void
    {
        [$viewer, $run, $alex, $kim] = $this->makeRun();
        $alex->update(['description' => 'A retired teacher.']);
        $spoken = $this->log($run, 1, ['expert_id' => $alex->id, 'seat' => 1, 'words' => 2, 'chars' => 9, 'thought_words' => 3, 'thought_chars' => 14]);
        $think = ['job_log_id' => $spoken->id, 'model' => 'm', 'prompt' => 'p', 'purpose' => 'think'];
        PromptLog::create($think + ['expert_id' => $kim->id, 'response' => '{"thought":"not the speaker"}']);
        PromptLog::create($think + ['expert_id' => $alex->id, 'response' => '', 'status' => 'failed']);
        PromptLog::create($think + ['expert_id' => $alex->id, 'response' => '{"thought":" I agree, mostly. "}']);
        PromptLog::create(['job_log_id' => $spoken->id, 'model' => 'm', 'prompt' => 'p', 'purpose' => 'speak', 'expert_id' => $alex->id, 'response' => '{"thought":"no think call"}']);
        $message = new Message;
        $message->forceFill(['project_id' => $run->id, 'expert_id' => $alex->id, 'job_log_id' => $spoken->id, 'content' => "Hello, \"all\"\nof you"])->save();
        $this->log($run, 2, ['status' => 'failed', 'error' => 'boom']);

        $files = $this->export($run, $viewer);
        [$one, $two] = $files['turns.csv'];

        $this->assertSame("Hello, \"all\"\nof you", $one['message']);
        $this->assertSame('I agree, mostly.', $one['thought']);
        $this->assertSame('', $two['message']);
        $this->assertSame('', $two['thought']);
        $participants = collect($files['participants.csv'])->keyBy('expert_uuid');
        $this->assertSame('A retired teacher.', $participants[$alex->uuid]['persona_description']);
    }

    public function test_the_archive_explains_how_to_read_it(): void
    {
        [$viewer, $run] = $this->makeRun();
        $path = $this->temporaryPath();
        app(StudyExport::class)->write(collect([$run]), $viewer, $path);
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

        app(StudyExport::class)->write(collect(), $viewer, $path);

        $zip = new ZipArchive;
        $zip->open($path);
        $this->assertStringStartsWith('run_uuid,title,', $zip->getFromName('runs.csv'));
        $this->assertStringStartsWith('run_uuid,run_title,expert_uuid,', $zip->getFromName('participants.csv'));
        $this->assertStringStartsWith('run_uuid,run_title,turn_index,', $zip->getFromName('turns.csv'));
    }

    public function test_the_download_holds_the_three_files_and_only_the_viewers_runs(): void
    {
        $owner = User::factory()->create();
        $mine = Project::factory()->create(['user_id' => $owner->id, 'title' => 'Mine']);
        $mine->addContributingUser($owner);
        $other = User::factory()->create();
        $theirs = Project::factory()->create(['user_id' => $other->id, 'title' => 'Theirs']);
        $theirs->addContributingUser($other);
        $question = $owner->questions()->create(['name' => 'Q', 'definition' => []]);

        $response = $this->actingAs($owner)->get(route('statistics.export', $question));
        $response->assertDownload();
        $files = $this->read($response->baseResponse->getFile()->getPathname());

        $this->assertCount(1, $files['runs.csv']);
        $this->assertSame($mine->uuid, $files['runs.csv'][0]['run_uuid']);
        $this->assertSame([], $files['turns.csv']);
    }

    public function test_a_non_owner_can_export_a_template(): void
    {
        $admin = User::factory()->create();
        $template = $admin->questions()->create(['name' => 'T', 'definition' => [], 'is_template' => true]);
        $reader = User::factory()->create();
        $run = Project::factory()->create(['user_id' => $reader->id]);
        $run->addContributingUser($reader);

        $response = $this->actingAs($reader)->get(route('statistics.export', $template));
        $response->assertOk()->assertDownload();
        $this->assertCount(1, $this->read($response->baseResponse->getFile()->getPathname())['runs.csv']);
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
        $group = ProjectGroup::create(['user_id' => $viewer->id, 'name' => 'Score', 'position' => 1]);
        $run->fileInGroupFor($viewer, $group->id);
        $spoken = JobLog::create(['job_class' => 'x', 'project_id' => $run->id, 'status' => 'success', 'started_at' => now(), 'turn_index' => 1, 'expert_id' => $alex->id, 'seat' => 1, 'words' => 10, 'chars' => 50,
            'selection' => ['selector' => 'HighestBidSelector', 'speaker_id' => $alex->id, 'signals' => ['bids' => ["E{$alex->id}" => 5, "E{$kim->id}" => 2], 'fallbacks' => []], 'tie_broken' => false]]);
        PromptLog::create(['job_log_id' => $spoken->id, 'model' => 'm', 'prompt' => 'p', 'response' => 'r', 'tokens_in' => 100, 'tokens_out' => 20, 'tokens_reasoning' => null]);
        JobLog::create(['job_class' => 'x', 'project_id' => $run->id, 'status' => 'failed', 'started_at' => now(), 'turn_index' => 2, 'error' => 'HTTP 500']);
        JobLog::create(['job_class' => 'x', 'project_id' => $run->id, 'status' => 'interrupted', 'started_at' => now(), 'turn_index' => 3, 'error' => 'ConnectionException']);
        $run->forceFill(['run_config' => ['provenance' => ['commit' => 'abc123', 'dirty' => false]]])->save();
        $path = $this->temporaryPath();

        app(StudyExport::class)->write(collect([$run]), $viewer, $path);
        $files = $this->read($path);

        $this->assertSame('status', $files['runs.csv'][0]['status condition']);
        $this->assertSame('Score', $files['runs.csv'][0]['group']);
        $this->assertSame('1', $files['runs.csv'][0]['turns_spoken']);
        $this->assertSame('1', $files['runs.csv'][0]['turns_failed_without_speaking']);
        $this->assertSame('1', $files['runs.csv'][0]['turns_interrupted']);
        $this->assertSame('abc123', $files['runs.csv'][0]['code_commit']);
        $this->assertSame('0', $files['runs.csv'][0]['code_dirty']);

        $participants = collect($files['participants.csv'])->keyBy('expert_uuid');
        $this->assertSame('true', $participants[$alex->uuid]['title-holder']);
        $this->assertSame('', $participants[$kim->uuid]['title-holder']);
        $this->assertSame('0', $participants[$kim->uuid]['turns']);
        $this->assertSame('', $participants[$kim->uuid]['words_per_turn']);
        $this->assertSame('1', $participants[$alex->uuid]['turn_share']);

        [$first, $failed] = $files['turns.csv'];
        $this->assertSame('1', $first['spoken']);
        $this->assertSame('5', $first['speaker_bid']);
        $this->assertSame('100', $first['tokens_in']);
        $this->assertSame('', $first['tokens_reasoning']);
        $this->assertSame('0', $failed['spoken']);
        $this->assertSame('', $failed['words']);
        $this->assertSame('HTTP 500', $failed['error']);
    }

    public function test_the_question_route_exports_its_runs_and_the_command_writes_a_file(): void
    {
        $viewer = User::factory()->create();
        $run = Project::factory()->create(['user_id' => $viewer->id, 'title' => 'School']);
        $run->addContributingUser($viewer);
        $question = $viewer->questions()->create(['name' => 'Status effect', 'definition' => []]);

        $this->actingAs($viewer)->get(route('statistics.export', $question))->assertOk()->assertDownload();
        $this->actingAs(User::factory()->create())->get(route('statistics.export', $question))->assertNotFound();
        $this->actingAs($viewer)->get('/statistics/abc/export')->assertNotFound();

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

    public function test_an_imputed_bid_is_empty_and_flagged_and_a_read_bid_is_not(): void
    {
        [$viewer, $run, $alex, $kim] = $this->makeRun();
        $bids = ['bids' => ["E{$alex->id}" => 1, "E{$kim->id}" => 4], 'fallbacks' => ["E{$alex->id}"]];
        $this->log($run, 1, ['expert_id' => $alex->id, 'words' => 5, 'chars' => 20, 'selection' => ['selector' => 'HighestBidSelector', 'speaker_id' => $alex->id, 'signals' => $bids, 'tie_broken' => false]]);
        $this->log($run, 2, ['expert_id' => $kim->id, 'words' => 5, 'chars' => 20, 'selection' => ['selector' => 'HighestBidSelector', 'speaker_id' => $kim->id, 'signals' => $bids, 'tie_broken' => false]]);
        $this->log($run, 3, ['expert_id' => $kim->id, 'words' => 5, 'chars' => 20, 'selection' => ['selector' => 'RoundRobinSelector', 'speaker_id' => $kim->id, 'signals' => ['seat' => 2], 'tie_broken' => false]]);

        $files = $this->export($run, $viewer);
        [$imputed, $read, $other] = $files['turns.csv'];
        $header = array_keys($imputed);

        $this->assertSame(array_search('speaker_bid', $header) + 1, array_search('speaker_bid_fallback', $header));
        $this->assertSame('', $imputed['speaker_bid']);
        $this->assertSame('1', $imputed['speaker_bid_fallback']);
        $this->assertSame('4', $read['speaker_bid']);
        $this->assertSame('0', $read['speaker_bid_fallback']);
        $this->assertSame('', $other['speaker_bid']);
        $this->assertSame('', $other['speaker_bid_fallback']);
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

        app(StudyExport::class)->write($runs, $viewer, $this->temporaryPath());

        $this->assertSame(1, $expertTagQueries);
    }

    /** The seat token is unique only within its run, so the expert id travels beside it. */
    public function test_participants_carry_the_expert_id_and_the_seat_token(): void
    {
        [$viewer, $run, $alex, $kim] = $this->makeRun();

        $participants = $this->export($run, $viewer)['participants.csv'];
        $header = array_keys($participants[0]);

        $this->assertSame(['expert_uuid', 'expert_id', 'expert_token'], array_slice($header, array_search('expert_uuid', $header), 3));
        $this->assertSame([(string) $alex->id, (string) $kim->id], array_map('strval', array_column($participants, 'expert_id')));
        $this->assertSame(['S1', 'S2'], array_column($participants, 'expert_token'));
    }

    private function jevPick(?string $key, array $probabilities, bool $fallback = false, bool $asked = true): JevPick
    {
        return new JevPick((new Expert)->forceFill(['id' => 1]), $key, tieBroken: $fallback, fallback: $fallback, asked: $asked, probabilities: $probabilities, confidence: 0.8, model: 'jev-1.13.0', latencyMs: 100);
    }

    public function test_jev_turns_export_the_probability_and_the_jev_score_in_two_columns_and_the_fallback(): void
    {
        [$viewer, $run, $alex, $kim] = $this->makeRun();
        $this->log($run, 1, ['expert_id' => $alex->id, 'words' => 5, 'chars' => 20, 'selection' => [
            'selector' => 'JevSpeakerSelector', 'speaker_id' => $alex->id, 'tie_broken' => false,
            'signals' => SelectionRecord::jevPickSignals($this->jevPick("E{$alex->id}", ["E{$alex->id}" => 0.75, "E{$kim->id}" => 0.25])),
        ]]);
        $this->log($run, 2, ['expert_id' => $kim->id, 'words' => 5, 'chars' => 20, 'selection' => [
            'selector' => 'JevJudgeSelector', 'speaker_id' => $kim->id, 'tie_broken' => true,
            'signals' => SelectionRecord::jevPickSignals($this->jevPick(null, [], fallback: true)),
        ]]);
        $this->log($run, 3, ['expert_id' => $kim->id, 'words' => 5, 'chars' => 20, 'selection' => [
            'selector' => 'JevBlindJudgeSelector', 'speaker_id' => $kim->id, 'tie_broken' => false,
            'signals' => SelectionRecord::jevBlindPickSignals($this->jevPick('B', ['A' => 0.4, 'B' => 0.6]), ['A' => $alex->id, 'B' => $kim->id]),
        ]]);
        $this->log($run, 4, ['expert_id' => $alex->id, 'words' => 5, 'chars' => 20, 'selection' => [
            'selector' => 'HighestBidSelector', 'speaker_id' => $alex->id, 'tie_broken' => false,
            'signals' => SelectionRecord::bidSignals(["E{$alex->id}" => 4, "E{$kim->id}" => 1], ["E{$kim->id}"])
                + SelectionRecord::jevBidSignals([
                    new JevAgentBid("E{$alex->id}", 5, new JevBid(3.6, 0.7, 'jev-1.13.0', 80)),
                    new JevAgentBid("E{$kim->id}", 3, new JevBid(null, null, null, 95)),
                ], BidResolution::Rounded),
        ]]);
        $this->log($run, 5, ['expert_id' => $kim->id, 'words' => 5, 'chars' => 20, 'selection' => [
            'selector' => 'RoundRobinSelector', 'speaker_id' => $kim->id, 'tie_broken' => false, 'signals' => SelectionRecord::seatSignals(2),
        ]]);
        $this->log($run, 6, ['expert_id' => $alex->id, 'words' => 5, 'chars' => 20, 'selection' => [
            'selector' => 'JevSpeakerSelector', 'speaker_id' => $alex->id, 'tie_broken' => false,
            'signals' => SelectionRecord::jevPickSignals($this->jevPick("E{$alex->id}", [], asked: false)),
        ]]);

        $turns = $this->export($run, $viewer)['turns.csv'];
        $header = array_keys($turns[0]);

        $this->assertSame(array_search('speaker_bid_fallback', $header) + 1, array_search('speaker_probability', $header));
        $this->assertSame(array_search('speaker_probability', $header) + 1, array_search('speaker_jev_score', $header));
        $this->assertSame(['0.75', '', '0.6', '', '', ''], array_column($turns, 'speaker_probability'), 'pickers only, 0 to 1');
        $this->assertSame(['', '', '', '3.6', '', ''], array_column($turns, 'speaker_jev_score'), 'the Jev Score bidder only, unrounded');
        $this->assertSame(['0', '1', '0', '1', '', '0'], array_column($turns, 'fallback'));
        $this->assertSame('4', $turns[3]['speaker_bid'], 'the Jev bid that HighestBidSelector read');
    }
}
