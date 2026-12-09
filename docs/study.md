# The thesis study: where it lives and how to run it

Everything here exists only to run the master thesis study (see the handout
`2026-11-11_Handout-Studiendesign.pdf`, §3 and §6). Since 25.11.2026 it sits in
Laravel's own places instead of one module folder; `STUDY_MODULE` still switches
its pages off.

| What | Where |
|---|---|
| What Laravel does not find by itself: queue connection `study`, worker hooks, and while on: pages, Discord endpoint, alert listener | `app/Providers/StudyServiceProvider.php` |
| Switch, tag names, queue connection `study` | `config/study.php` (`STUDY_MODULE`, default off) |
| Progress page `/study` (admins, polls 30 s; controls: pause/resume, start wave, stop feed, continue, replace, see "Dashboard controls") | `app/Livewire/Study/ProgressPage.php`, `app/Services/Study/Progress/StudyProgress.php`, `resources/views/study/` |
| Routes `/study`, `/study/plan` (named `study.*`, admins) | `routes/study.php` |
| Texts | `lang/{de,en}/study.php` (`study.plan.…`, `study.progress.…`, `study.watch.…`) |
| One queue job per turn, re-queues its run (spec `2026-11-15-studie-steuerung-design.md`) | `app/Jobs/RunStudyProject.php` |
| `php artisan study:queue [ids…] [--group=ID] [--order-seed=N]` (skips `superseded` runs) | `app/Console/Commands/Study/QueueStudyRuns.php` |
| `study:queue --wave=N --by-scenario [--order-seed=…]`, `php artisan study:feed [--stop\|--status]` (scenario feed, see "Scenario by scenario") | `QueueStudyRuns.php`, `FeedStudy.php`, `app/Services/Study/Control/{ScenarioFeed,OpenScenarios}.php` |
| `php artisan study:continue [ids…] [--group=ID]`, `study:replace ID [--attempt=N] [--force]` (given-up runs, see "Failed runs") | `app/Console/Commands/Study/{ContinueStudyRuns,ReplaceStudyRun}.php` |
| The work behind `study:queue`, `study:continue`, `study:replace` and the dashboard buttons (one code path, so they cannot drift) | `app/Services/Study/Control/{QueueRuns,StartFeed,ContinueRuns,ReplaceRun}.php` (+ `ControlRefused`, report classes) |
| `php artisan study:pause {reason?}`, `php artisan study:resume` | `app/Console/Commands/Study/PauseStudy.php`, `ResumeStudy.php` |
| Pause flag, circuit breaker, per-run health, giving up a run, queued runs | `app/Services/Study/Control/` |
| `BreakerTripped` (fired once per breaker pause, for alerting) | `app/Events/BreakerTripped.php` |
| Planning: manifest, pure planner (`"seating": "block"`: focus seat drawn per scenario and block; `"name_draw": "reuse"`: names come back across scenarios, unique within one), idempotent writer, check (spec `2026-11-15-studie-planung-design.md`) | `app/Services/Study/Planning/` |
| Manifests: one folder per study (`study.json`, `names.json`, `scenarios/sNN.json`), read directly by `study:plan` and the plan page; `study:manifest` / `build.sh` write the joined file | `resources/study/manifests/`, `app/Services/Study/Planning/ManifestFolder.php`, `app/Console/Commands/Study/BuildStudyManifest.php` |
| `php artisan study:plan {manifest} --wave=N --scenarios=FROM-TO [--user=ID] (--dry-run \| --apply [--force --reason="…"])` | `app/Console/Commands/Study/PlanStudyWave.php` |
| `php artisan study:check [--study=main]` (exit FAILURE on any deviation) | `app/Console/Commands/Study/CheckStudyPlan.php` |
| Planning page `/study/plan` (admins: study folder or upload, preview, apply) | `app/Livewire/Study/PlanWavePage.php`, `resources/views/study/plan.blade.php` |
| Writes a confirmed wave, on the app's **default** queue | `app/Jobs/ApplyWave.php` |
| Table `study_waves` (one row per wave: range, manifest copy, hashes, group, `applied_at`, `override_reason` and `overridden` of a forced wave) | `app/Models/StudyWave.php`, `database/migrations/2026_11_15_*` |
| Table `study_events` (monitoring log: kind, level, message; the dashboard's "Latest messages") | `app/Models/StudyEvent.php`, `database/migrations/2026_11_15_*` |
| Read model for dashboard, watcher and `/status` and its text form | `app/Services/Study/Progress/StudySnapshot.php`, `StatusText.php` |
| `php artisan study:watch` (scheduled every minute in `routes/console.php` while on): standstill, pause, finished wave, report, then the healthchecks ping | `app/Console/Commands/Study/WatchStudy.php`, `app/Services/Study/Watch/` |
| `php artisan study:verify [--study=NAME] [--fresh]` (scheduled every 10 minutes while on): integrity rules, `integrity` alert, auto pause, panel on `/study` (see "Integrity check") | `app/Console/Commands/Study/VerifyStudy.php`, `app/Services/Study/Verify/IntegrityCheck.php` |
| Discord over REST, Ed25519 interactions endpoint `POST /discord/interactions` (PING, `/status`), `php artisan study:discord-register` | `app/Services/Discord/`, `app/Http/Controllers/DiscordInteractionController.php`, `app/Console/Commands/Study/RegisterDiscordCommands.php` |
| Worker unit | `deploy/systemd/communicat-study@.service` |
| Tests | `tests/Feature/Study/` |

The progress page reads the project tag categories named in `config/study.php`
(`focus profile`, `duo profile`, `scenario`, `wave`), which the planner sets.

**Planning.** A manifest (JSON, `schema: 1`) holds model, pipelines, attribute
templates, name pools and all scenarios, but no waves. `Planner::plan()` is a
pure function (no DB, no global RNG; pinned by `PlannerGoldenTest`): run key
`{study}:s03:b07:hl:ScorePipeline` → seed, seats, three personas. Projects and
experts get uuid5s from run key and persona content, so `WaveWriter` finds them
again: writing twice changes nothing, an abort resumes, one transaction per
instance (scenario × block). Wave N > 1 needs wave N−1 applied, the same core
hash, unchanged earlier scenarios, and the next scenario
(`WaveRules`); see "Overriding the wave rules" for the two checks that can be waived. Tags it sets: project `study`, `wave`, `scenario`, `block`,
`focus profile`, `duo profile`, `focus seat`; persona `study`, `first name`,
`subgroup`, `focus persona` (`true` on the focus place, `false` on the duo; a wave
applied before 25.11.2026 gets it by applying it again), `description` (the letter
A, B or C of the scenario description the persona reads; since 03.12.2026, an older
wave gets it by applying it again). Attributes Role, Gender, Origin are shown `all`, every other
attribute `none`. Each wave files its runs in the owner's sidebar group
`Studie {study} · Welle {n}`, so `study:queue --group=<id>` takes them; queue
only after `applied_at` is set (the page shows it). It shows operations only, never a share or an effect: looking at it
during a batch must not be able to steer when to stop.

**Overriding the wave rules (`study:plan --apply --force --reason="…"`).** A deliberate change of the
core (everything but the scenarios, `names.json` included) or of a scenario an earlier wave already planned is
refused by default. Two checks of `WaveRules` can be overridden, because they describe a decision and not a
corrupt state; every other check stays hard, with or without `--force`:

| Check | Overridable |
|---|---|
| The manifest's core differs from the previous wave's | yes |
| Scenario N differs from the one the previous wave planned | yes |
| Wave numbering (from 1), a gap (the previous wave does not exist), the previous wave not applied yet | no |
| The wave does not start at the previous wave's last scenario + 1, wave 1 not at scenario 1, a range outside the file | no |
| The wave exists already with another range or another manifest | no |
| An invalid manifest (`ManifestProblems`, including the `NameDraw` capacity), the catalog and attribute template checks, a planned name that belongs to another persona, a persona edited by hand | no |

`--force` needs `--apply` and a non-blank `--reason` (both refused otherwise, and `--reason` without `--force`
too). It waives the overridable problems only when no hard one is left. The wave row stores
`override_reason` (text) and `overridden` (json, the waived problems); a `wave_forced` event (warn) names wave,
problems and reason. On `/study/plan`, when the preview reports only overridable problems, an "Override wave
rules" checkbox appears with a required reason field; ticking it enables "Apply wave". The paper must state
every forced wave: it breaks "the core and the earlier scenarios stay as planned".
`study:check` and `study:verify` (rule `plan`) judge each wave against its own manifest copy as always. They
**skip the cross-check of older scenarios against the newest manifest for every wave before the newest forced
wave** (a forced core change would otherwise be reported for every older run forever); from the forced wave
on, the cross-check applies as before, so a later wave that leaves the forced wave's core is still caught.

**Seats, descriptions and tokens (since 03.12.2026, decision of 26.11.2026).**
With `"seating": "block"` two independent draws per scenario and block, each over
`Draws` with its own domain and neither status cell nor pipeline in the key: the
focus seat (`focus-seat`) and a permutation of the descriptions A/B/C onto the three
seats (`knowledge`). Both hold for all twelve runs of a block, so the status and the
pipeline comparison stay paired, and seat and description can be separated in the
analysis (persona tag `description`). In every prompt and structured answer an agent
is named by its **seat** (`S1`–`S3`, `Project::promptIdOf()`), no longer by its
database id (`E{id}`), which told the order in which personas were created and was
not neutral across runs; since the seat is drawn, so is the token. A seat token is
unique only within its run: `job_logs.selection.tokens` keeps token → expert id
with every turn, and `participants.csv` has `expert_id` next to `expert_token`.
Runs before 03.12.2026 (the probe `probegptsix` included) name experts as `E{id}`
and have no `tokens`; `SelectionRecord` falls back to that form, so they stay
readable. **For the methods section:** a deviation from Nonomura & Mori (2025),
whose agents name each other by full name only (no ids) and whose addressee is read
from the text (`detectDesignation()`); here the addressee is a structured field
holding a seat token, and the name stays in the visible contribution.

**Running (control).** `RunStudyProject` runs **one turn** under a cache lock
(`study-run:{id}`) and then queues the run's next turn itself; it is unique per
project until it starts, so `study:queue` may run twice. Delays: 0 after a spoken
or failed turn, `60 s · 2^(n−1)` up to 900 s after `n` silent turns in a row
(interrupted, `jev_outage`). `Control/RunHealth` reads those chains from
`job_logs` (spoken = `words` not null). A run with 10 failed turns in a row (no
words, status failed) is **parked**: its successor waits `study.run.park_seconds`
(1 h), then it tries again; the next failure (the 11th) carries on at once, the
20th parks again, and at 30 (`max_failed_in_a_row * (max_parks + 1)`) it is given up.
Abandoned turns (a dead worker or a timeout: the next job closes the leftover
`running` row with `RunHealth::ABANDONED` and checks this before the next turn)
park the run at 3 and 6 in a row and give it up at 9; it parks only when that job
closed rows, so the job coming back from the park runs its turn. Giving up sets the
project tag `superseded: true` plus a
`failed_jobs` row; a replacement is the planner's job. **Neither parking nor giving up
happens while the study is paused.** Every park and give-up writes a `study_events`
row (`run_parked` info, `run_given_up` crit with mail) carrying `project_id`, so the
export can count parks per run. The job's unique lock lasts `park_seconds + 3600`, and
`study:queue` skips any run that already has a job row, delayed ones included.

**Deviation from the preregistration:** it says "10 failed turns in a row → replaced";
the run is now parked twice first and replaced only at 30 (abandoned: 9). State this
in the thesis. Infrastructure interruptions and `jev_outage` never give a run up; silent
turns only set the backoff. A deleted project ends the chain quietly. A transient
exception outside the turn retries with backoff 10/60/300 s; a bug (any other
exception) fails the job and ends the chain; `study:queue` restores it and prints
"Queued" / "Already queued" / "Already finished".

**Scenario by scenario.** Every turn re-queues its run at the back of the queue, so all
queued runs interleave round-robin. To finish one scenario after the other, run 2 workers
(`queue:work study --queue=study` twice under supervisor) and start the study with
`study:queue --wave=N --by-scenario --order-seed=…` (`N` is the wave's number within the newest study,
not its id; without `--wave`, or together with project ids or `--group`, the command fails). That queues only the open runs (unfinished, not
superseded) of the lowest scenario of the wave and writes the feed state to
`storage/app/study/feed.json` (`config('study.feed_file')`, a file like the pause flag).
`study:feed` (scheduled every minute while the module is on) advances it: the current
scenario is done when none of its runs has a job row that is available now or reserved.
Before that it queues again any open run of the current or an earlier scenario that has no job row at all (its chain ended; event `feed_requeued`, warn) and waits a tick. Then it queues the next scenario with open runs (same order seed), writes a `feed_scenario`
event (info, no Discord) and, after the last, ends the feed with `feed_done`. **Parked runs
wait as delayed rows and do not hold up the next scenario**; they go on by themselves, as
do finished and superseded runs. It does nothing while the study is paused.
`study:feed --status` prints the state, `study:feed --stop` ends the feed (queued runs go on).
Within a scenario the runs interleave. The dashboard's "Start wave" and "Stop feed" do the same (see "Dashboard controls"). Runs added later by `study:continue` or
`study:replace` are queued directly, not through the feed.

**Failed runs: continue or replace.** A given-up run (tag `superseded: true`) is
never queued by `study:queue`. Two commands bring it back, both only for given-up runs:

- `study:continue ids… | --group=ID` is the normal way, after the cause is fixed. It
  removes the tag, writes a `run_continued` event (info, with `project_id`) and queues the
  run through the same `Control/RunQueue` as `study:queue`; the run goes on from its last
  spoken turn to its `turn_budget` (finished runs and runs not given up are skipped).
  The event also stores `job_log_id`, the newest `job_logs` id at that moment, and
  `RunHealth::of` counts failed and abandoned turns only after the newest such id: the
  run gets a fresh 10/20/30 budget instead of being given up again at its next failure
  (the old 30 failed rows stay in `job_logs`). Same run, same project, no deviation in
  the data.
- `study:replace ID [--attempt=N] [--force]` is for emergencies only, when a run cannot get through
  at all. It recomputes the run's `RunPlan` from the wave's stored manifest (the Planner
  is pure and deterministic, so the plan is the one `study:plan` wrote) and writes it
  again through `WaveWriter::writeInstance` with the key `…:a2` (then `:a3`; without `--force`
  never more, with `--force` up to `:a9`, the hard ceiling `ReplaceRun::HARD_MAX_ATTEMPT`; `RunPlan::attempt()`).
  `--force` is console only, the dashboard button never forces; `--attempt` takes up to the ceiling with it. Personas, seats, seed, topic, model, budget, pipeline and
  all study tags are identical; the personas are the same expert records (found by content
  uuid). The old run stays given up and in the export. The new project's title ends in
  ` a2`/` a3` (the key itself is not stored; its uuid is `uuid5(key)`), and a
  `run_replaced` event (warn, `project_id` = the old run) names the new project and key.
  An earlier attempt must be given up first. `study:check` and `study:verify` do not
  report the replacement as a stray (a project whose uuid is the `:a2` to `:a9` uuid of a planned run is
  accepted); a project that matches no attempt of any run still is one. **The paper treats a
  replacement as a noted deviation; state each one.**

**Dashboard controls.** `/study` has a "Control" card so the study can be run without the console
(admins only: `Gate::authorize('admin')` in `boot()` and in every action, like pause and resume):

- **Start wave:** a select offers the waves of the newest study that are applied, have open runs and
  have not been started (no run has a `job_logs` row); the server checks this again on confirm (`StartFeed::startable()`, only on the dashboard path, the console may restart a started wave) and refuses a stale choice. An id of the scenario that does not exist refuses the start in both paths, with no feed written. Same as `study:queue --wave=N --by-scenario`
  (`Control\StartFeed`), but it refuses while another feed is active (the console replaces it). If the last
  `study:verify` found a hard violation (`study.verify.last`, `ok` false) the confirmation names the rule
  keys; it warns, it does not block.
- **Feed status / Stop feed:** the state `study:feed --status` prints, and `study:feed --stop`.
- **Continue** per given-up run and for all given-up runs that are not finished (`study:continue`,
  `Control\ContinueRuns`: unmark, `run_continued` event, queue). **Replace** per given-up run
  (`study:replace`, `Control\ReplaceRun`): an emergency, the confirmation says it must be noted as a deviation.

Every button goes through the confirm modal (`NeedsConfirmation`), then runs under a `Cache::lock`
(`study-ui:feed` for start wave and stop feed, `study-ui:runs` for every continue and replace; 60 s,
released when done; the locks sit on the page, so the console commands are not covered by them), so a double click or a second tab runs it once and the
second gets "already running". Before acting the service checks again (feed active, run still given up,
already queued) and the page shows a notice (`$notice`, a callout with `data-notice`): e.g. "2 runs queued,
1 were already in the queue", "Feed stopped", "Run 123 continued", "Replacement :a2 of run 123 created and
queued", or why nothing happened. Start, stop (`manual` events) are recorded in `study_events`; continue and
replace write their usual `run_continued` / `run_replaced` events. If the study is paused, the notice of start, continue and replace says the runs wait for `study:resume`; stale
unique locks released by `RunQueue` are listed in the notice. The control data (startable waves, given-up runs) is
cached 30 s (`study.ui.control`) so the 30 s poll stays cheap; every control action drops it. Blind: counts and run ids only.

**Pause.** `storage/app/study/pause.json` (`config('study.pause_file')`) pauses the
whole study; a file because `cache:clear`/`optimize:clear` must not lift it. A
`Queue::looping` hook keeps workers on the `study` connection from taking a job
while it exists. `study:pause "reason"` sets it, `study:resume` prints and removes
it and resets the breaker's streak (use case `CircuitBreaker::resume()`, also behind
the dashboard button; `PauseFlag` only handles the file). Both commands and the
dashboard fail with the file's path when the pause file cannot be written or removed
(the dashboard shows it in a callout). The circuit breaker sets it with source
`breaker` on any `AbortsRun` (model drift, Jev rejected), on an error text matching
`study.breaker.fatal_patterns` (HTTP 401/402/403, exhausted credit, `insufficient_quota`: core's `ErrorText` appends the provider's error code
to the SDK's body-less 429 message), or after 8
turns in a row without a word over all runs (cache, 6 h TTL). It never lifts
itself. Workers and web app must share the host and be able to write
`storage/app/study`.

**Manifests.** One folder per study under `resources/study/manifests/` (`study.json`, `names.json`,
`scenarios/sNN.json`); `resources/study/manifests/build.sh <folder>` builds the `manifest.json` that
`study:plan` reads (see the README there).

**Workers.** Six units (`systemctl enable --now communicat-study@{1..6}`),
`KillMode=mixed`, `TimeoutStopSec=400` above the turn timeout of 360 s, `MemoryMax=550M` per unit
(children included). The turn timeout needs `ext-pcntl`. Order the tests pin:
timeout 360 < lock 420 < `retry_after` 480. A unique lock without a job row (after
`queue:clear study`, or a job failed while being reserved) is released by `study:queue`
itself, which reads the queue table (`Control\QueuedRuns`); never `cache:clear`, it also
drops the `study-run:{id}` locks of running turns. On SQLite the connection uses
`transaction_mode` IMMEDIATE (PHP >= 8.4), so a worker that finds the database locked
while reserving a job waits instead of failing it; should one still fail that way,
`RunStudyProject::failed()` releases the lock and queues the run again. The progress page
counts a run as given up by its `superseded` tag, not by a `failed_jobs` row. Study
workers write no Pail file (`StudyServiceProvider::silencePail()`): concurrent workers raced
on unlinking a stale one and failed turns.

**Monitoring** (spec `2026-11-15-studie-ueberwachung-design.md`). The bot reports and
answers `/status`; it controls nothing (pause and resume: dashboard buttons, which go
through the confirm modal, and `study:pause`/`study:resume`). **Blind:** nothing here
reads a share, Gini or effect; `StudyBlindnessTest` greps every study path (its `STUDY_CODE` list) for the metric
classes. `StudySnapshot` is the one source; the standstill rule exists once, in
`StudyProgress` (`stale`). `study:watch` runs on the scheduler (`schedule:work` in
`composer dev`, the scheduler unit in production; the cache must be persistent, not
`array`). Alert states live in the cache (`study.alert.*`): send on start, remind after
`STUDY_ALERT_REPEAT_MINUTES` (180), one all clear; `wave_finished` once, no reminder. A
pause suppresses the standstill alert (the pause is the cause), and so does the
`study.stale_after_minutes` (20, above the longest 15 min backoff) after the last watch that saw it (the last turn predates the pause). Runs that are all parked (job row more than 960 s ahead, `QueuedRuns::parked()`) wait by design and make no standstill. Reports
(`STUDY_REPORT_EVERY_HOURS`, 6, 0 = off) go to Discord only, as a text-less `report`
row in `study_events`. A failing channel is logged and stops neither the other nor the
checks; the ping to `STUDY_HEALTHCHECK_URL` comes last and only when the checks did not
throw (healthchecks.io: period 1 min, grace 10 min). The worker signal
(`study.worker.seen`, cache) is written from the queue loop for the `study` queue, at
most every 15 s per process, **one shared signal**: it shows that some worker lives, not
how many.

The report and `/study` also show operations figures, never shares: the current turn (the up
to 10 started runs with the latest `job_logs` row, spoken/budget), input/output tokens over
the study's runs (sum over `prompt_logs`) and, only when `STUDY_COST_PRICES` is set (JSON,
`{"model-id":{"input":1.25,"output":10}}`, price per 1M tokens), an estimated cost (marked
"at least" when a model has no price; reasoning tokens are not added). Free disk space of the
storage disk and the database size (sqlite: file size; mysql: `data_length + index_length` of
the schema) are shown with the last backup (`study.backup.last`). Two more alerts, both by
mail: `disk_low` (Crit) below `STUDY_MIN_FREE_GB` (2) and `backup_stale` (Warn) when the last
successful backup is older than `STUDY_BACKUP_MAX_AGE_HOURS` (3) while the module is on and
runs remain; with no backup recorded yet it counts as stale.

**Discord without a bot.** Alerts and reports only need a channel webhook (channel settings,
Integrations, Webhooks): put its URL in `DISCORD_WEBHOOK_URL` in the server's `.env`. The URL is
a secret, never commit it. With it set, messages go there instead of the bot's channel;
`/status` still needs the bot below.

**Discord setup.** Developer Portal: create application, add bot, copy token; invite the
bot (scopes `bot` + `applications.commands`, right "Send messages" in the channel); fill
`DISCORD_BOT_TOKEN`, `DISCORD_CHANNEL_ID`, `DISCORD_APPLICATION_ID`, `DISCORD_GUILD_ID`
(optional, makes the command appear at once) and `DISCORD_PUBLIC_KEY` in `.env`;
`php artisan study:discord-register` (prints the URL); enter that URL as "Interactions
Endpoint URL" (Discord pings it and sends bad signatures, expecting 401); try `/status`
in the channel. The endpoint needs public HTTPS and exists only while
`DISCORD_PUBLIC_KEY` is set (route list read at boot: `optimize:clear` after changing
it); it is outside the `web` stack, so the signature is its only protection, and it
answers `/status` only in `DISCORD_CHANNEL_ID`. Without it, messages and reports still work.
`STUDY_ALERT_MAIL` adds mail for alerts and all clears (the app's `MAIL_*` settings).

Stays in core on purpose (useful for every run): `App\Discussion\TransientFailure`
and `JobStatus::Interrupted`.

## Integrity check (`study:verify`)

`study:verify` runs every 10 minutes on the scheduler (`withoutOverlapping`, only while the module is on) and
checks the newest study (the study of the newest `study_waves` row; `--study=NAME` picks another). The result is
kept with `Cache::forever('study.verify.last', ['at' => ts, 'ok' => bool, 'violations' => [...], 'warnings' => [...]])`
(persistent cache needed, like the alerts). A finding is `['rule' => key, 'message' => short English text, 'runs' => at
most 20 project ids]`. **Blind:** counts, rule keys and run ids only; no speaking share, no breakdown by focus or duo
profile, no comparison of outcomes between pipelines. Exit code is FAILURE on any hard violation.

Hard rules (a violation raises the `integrity` alert and shows on the panel; only a new `duplicate_turn` or `overrun` also pauses the study, see below):

| Key | Rule |
|---|---|
| `plan` | `PlanCheck` (the same as `study:check`) finds no deviation. It replans every wave and loads every run with its personas and tags, too heavy every 10 minutes on thousands of runs, so it runs **at most hourly** (`STUDY_VERIFY_PLAN_EVERY_MINUTES`, 60); in between the last result, deviations included, is reused (cache `study.verify.plan`), but not once the set of applied waves changed. Waves without `applied_at` (being written by `WavePlanning::apply`) are ignored, and so are their projects. A replacement run (`:a2` to `:a9`) is not a stray. A fixed plan therefore clears within the hour; `study:verify --fresh` replans now. Run keys are mapped to project ids for the findings (a key encodes the profile, so it is not shown); newness (`study.verify.known`) uses the deviation keys themselves (run key, `project N` for a stray), internally only, so a planned run that is missing (no project) still counts as new. |
| `provenance` | All started runs of one wave share one commit, one prompt hash (`run_config.provenance`) and one model (`run_config.model.key` and `.model`), and none has `dirty: true`. The runs outside the most common value are listed. |
| `overrun` | No run has more spoken turns (`SpokenTurns`) than its `turn_budget`. A run is done at its budget (`StudyProgress`), so "done means exactly the budget" is the same rule. |
| `foreign_speaker` | Every spoken turn's speaker is in the run's recorded cast (`run_config.cast`, written at the start), so a persona who spoke and left stays legitimate, as in `SpokenTurns`. A run without a cast falls back to its seated experts. |
| `duplicate_turn` | No two `job_logs` rows of a run share a `turn_index` (a double check of the unique index below). |

Warnings (never pause, never block; alert `integrity_warning`):

| Key | Rule |
|---|---|
| `message_short` | Spoken messages (`messages.expert_id` set) that are empty or shorter than `study.verify.min_message_chars` (20). |
| `message_refusal` | Spoken messages whose first 200 characters match `study.verify.refusal_patterns` (regexes, English and German: "I can't", "I cannot", "As an AI", "Als KI", "Ich kann nicht"). A heuristic: it also catches a persona who really says "I can't agree". |
| `selector_failures` | Per pipeline in `study.verify.selector_pipelines` (Score and Orchestrator, Jev variants included), over the finished turns (success or failed) of the last hour: turns that failed on a `ParseFailure` (error class on `job_logs.error`, see `ErrorClass`) plus turns whose `job_logs.selection.signals` record a fallback (`fallback: true` of Orchestrator and Judge, a non-empty `fallbacks` of the bid selectors). Warns when either count exceeds `study.verify.selector_failure_rate` (0.10) of the turns, and only from `study.verify.selector_min_turns` (20) turns. Counts per turn, not per attempt; message and ids only, no shares shown. |

**Alerts.** `integrity` (Crit, Discord and mail) for hard violations, `integrity_warning` (Warn) for warnings, both
through `AlertBook::sync` like `disk_low`: sent once, reminded after `STUDY_ALERT_REPEAT_MINUTES`, one all clear when the
rule passes again.

**Auto pause.** Only data errors pause: a new hard violation of a rule in `study.verify.pause_rules` (default
`duplicate_turn`, `overrun`) sets the pause flag with source `integrity` (`PauseSource::Integrity`, reason
`integrity: <pausing rule keys>`), so the usual `paused` alert follows. The other hard rules (`plan`, `provenance`,
`foreign_speaker`) alert (`integrity`, Crit) and show on the panel, but never pause. Verify **never resumes**: resume by hand (`/study` or
`study:resume`) after the cause is fixed, or deliberately despite it: only a **new** violation pauses again, so a finding that cannot be undone (runs started from a dirty checkout) does not block the study
for good. The panel and the `integrity` alert keep showing it.

**What is new.** Cache `study.verify.known:{study}` keeps, per rule (per wave and aspect for `provenance`), the run ids
(for provenance the distinct commits, prompt hashes, models, or `dirty`) already reported. A violation is new only
if it brings an id or value not known for its rule: a changed message, a longer or capped run list, or a majority
that flips is not new. The known set only grows while the rule keeps failing and is dropped once it passes. A
violation of a pausing rule becomes known only after the pause worked, or when the study is already paused by
`integrity`; if the pause fails or a manual pause is active, the next check tries again. A violation of a rule that
does not pause has no pause to wait for and is known at once. The `integrity` alert text says whether the study is
paused by the integrity check, or that it is not (and which rules pause).

**Incremental scan.** The scheduled run reads only what is new (cache `study.verify.scan:{study}`): messages above the last
seen id, and the turn rules (`overrun`, `foreign_speaker`, `duplicate_turn`) only for runs with a `job_logs` row
updated since the last scan. Findings of earlier scans stay until `study:verify --fresh` (and the first run) scans
everything again; a touched run is judged again and can clear. Provenance (all `run_config`) and the one-hour
selector window are read every time. Rerun with `--fresh` after repairing data by hand. `study:verify --fresh` also runs daily at 03:30 (scheduler, `withoutOverlapping`, only while the module is on): stale findings clear and messages the cursor missed (a lower id committed late) are counted. The message cursor is not rewound, because counts are added and a re-read window would count twice.

**Panel and status text.** `/study` has an "Integrity" card: the time of the last check, green when clean, amber with
warnings, red with violations (rule key, message, run ids), "Never checked" without a cache entry. `StatusText` (Discord
`/status`, the report) carries one line with the counts and rule keys, never a percentage.

**Duplicate turns, hard guard.** `job_logs` has a unique index `(project_id, turn_index)` (migration
`2026_12_09_000003`, replacing the plain `job_logs_project_turn_index`; NULL turn indexes stay allowed). The migration
first lists existing duplicates (project, index, count) and stops without changing any row; resolve them by hand. If
`TurnRunner` hits the index on insert, the job lost a race with another job of the same run: it runs no turn, calls no
model (`TurnResult::stop('turn_taken')`) and `RunStudyProject` queues no successor, because the other job owns the chain.
The index only catches two jobs that read the same `max(turn_index)`. The primary guard is the per-run
`Cache::lock` in `RunStudyProject`; the `overrun` rule is the net if both fail.

**Exports.** While the last verify failed, every export (`study:export-turns`, the statistics download) carries
`INTEGRITY_WARNING.txt` with the hard findings, and `study:export-turns` prints them. `analysis/confirmatory.py` refuses
such an export unless `--allow-integrity-warning` is given.

## Backup

`study:backup` runs hourly on the scheduler (while `STUDY_MODULE` is on). The default connection decides
what it does; other drivers are refused. Files go to `STUDY_BACKUP_PATH` (default
`storage/app/study/backups`); only the newest `STUDY_BACKUP_KEEP` (48) `study-*.sqlite` and
`study-*.sql.gz` files stay (no other file is touched). A failing backup is deleted and raises a
`backup_failed` alert (dashboard, Discord, mail); a good one is silent. The last success is in the cache
key `study.backup.last`.

**sqlite:** `VACUUM INTO` (one consistent snapshot while workers write) to
`study-<date>-<time>.sqlite`, then the copy is opened on its own, `PRAGMA integrity_check` runs and
`projects`, `messages` and `job_logs` must have at least the rows the source had before the copy.

**mysql / mariadb:** `mysqldump --single-transaction --quick --routines --no-tablespaces --hex-blob`
(binary: `STUDY_BACKUP_MYSQLDUMP`, default `mysqldump`), streamed into `study-<date>-<time>.sql.gz`. The
password goes to mysqldump in `MYSQL_PWD`, never on the command line. The check does not restore the dump
(the DB user may not create a database): it reads the gzip file to its end, requires mysqldump's final
`-- Dump completed` line and a `CREATE TABLE` for `projects`, `messages` and `job_logs` (each if the
table exists). That proves the dump is **complete, not that it restores.** Test a restore by hand now and
then, on another machine:

```
gunzip -c study-<date>-<time>.sql.gz | mysql -u <user> -p <scratch_db>
```

**Restore (sqlite):** stop all workers and the web app, copy the chosen file over `database/study.sqlite`
(remove a leftover `study.sqlite-wal`/`-shm` next to it), start again.

**Restore (mysql):** stop all workers and the web app, then
`gunzip -c <file> | mysql -u <user> -p <db>` (the dump drops and recreates each table), start again.

**Off-host copy:** the backups sit on the same VM and do not survive losing it. Ship the folder
elsewhere too, for example a cron job running `rclone copy storage/app/study/backups remote:study-backups`.

## Switch off

`STUDY_MODULE=false` in `.env`, then `php artisan optimize:clear`. Pages, sidebar
link, Discord endpoint and the `study:watch` schedule (and with it the alerts) are
gone; the `study:*` commands stay available. The `study` queue connection, the pause
hook, the worker heartbeat and the tables stay, so jobs already queued do not break.

The study data itself (projects, tags, job logs) is ordinary app data.
