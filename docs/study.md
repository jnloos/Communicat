# The thesis study: where it lives and how to run it

Everything here exists only to run the master thesis study (see the handout
`2026-11-11_Handout-Studiendesign.pdf`, §3 and §6). Since 25.11.2026 it sits in
Laravel's own places instead of one module folder; `STUDY_MODE` still switches
its pages off.

| What | Where |
|---|---|
| What Laravel does not find by itself: queue connection `study`, worker hooks, and while on: pages, alert listener | `app/Providers/StudyServiceProvider.php` |
| Switch, tag names, queue connection `study` | `config/study.php` (`STUDY_MODE`, default off) |
| Study mode: while `STUDY_MODE` is on, the browser creates, changes and deletes no project or persona, starts no discussion; a badge in the sidebar says so | `config/study.php` (`lock_ui`), `ProjectPolicy`, `ExpertPolicy`, `ControlChat`, `Transfer` |
| Page `/study` (admins): a shell with a study dropdown that renders the selected study's dashboard, `Study::dashboard()` (see "Studies"). The standard dashboard polls 30 s and has the controls: pause/resume, start study, stop feed, continue, replace (see "Dashboard controls") | `app/Livewire/Study/{ProgressPage,StandardDashboard,MainStudyDashboard}.php`, `app/Services/Study/Progress/StudyProgress.php`, `app/Services/Study/Studies/Main/MainProgress.php`, `resources/views/study/` (`page`, `dashboard`, `partials/`, `main/panels`) |
| Route `/study` (named `study.progress`, admins) | `routes/study.php` |
| Texts | `lang/{de,en}/study.php` (`study.plan.…`, `study.progress.…`, `study.watch.…`) |
| One queue job per turn, re-queues its run (spec `2026-11-15-studie-steuerung-design.md`) | `app/Jobs/RunStudyProject.php` |
| `php artisan study:queue --project=ID… [--group=ID] [--order-seed=N]` (named runs; skips `superseded` runs) | `app/Console/Commands/Study/QueueStudyRuns.php` |
| `study:queue {study} [--batches=all\|S01-S03\|S01,S04] [--order-seed=…]`, `php artisan study:feed [--stop\|--status]` (batch feed, see "Batch by batch") | `QueueStudyRuns.php`, `FeedStudy.php`, `app/Services/Study/Control/{BatchFeed,OpenBatches}.php` |
| `php artisan study:continue [ids…] [--group=ID]`, `study:replace ID` (given-up runs, see "Failed runs") | `app/Console/Commands/Study/{ContinueStudyRuns,ReplaceStudyRun}.php` |
| The work behind `study:queue`, `study:continue`, `study:replace` and the dashboard buttons (one code path, so they cannot drift) | `app/Services/Study/Control/{QueueRuns,StartFeed,ContinueRuns,ReplaceRun}.php` (+ `ControlRefused`, report classes) |
| Pause and resume: Laravel's `php artisan queue:pause study:study`, `php artisan queue:continue study:study` (or the dashboard) | `app/Services/Study/Control/PauseFlag.php` |
| Pause flag, circuit breaker, giving up a run, queued runs | `app/Services/Study/Control/` |
| `BreakerTripped` (fired once per breaker pause, for alerting) | `app/Services/Study/Control/BreakerTripped.php` |
| Planning: pure planner (`seatsByBlock()`: focus seat drawn per scenario and block; `reusesNames()`: names come back across scenarios, unique within one), idempotent writer, check (spec `2026-11-15-studie-planung-design.md`) | `app/Services/Study/Planning/` (generic), `app/Services/Study/Studies/Main/` (planner, names, `MainRun`) |
| Studies: the `Study` interface, `MainStudy` (design in the class, data in `resources/study/main/`: `names.json`, `scenarios/sNN.json`), `MiniStudy` (block 1 only), `MiniRandomStudy` (mini without blocks, everything drawn per cell; planning in `Studies/MainRandom/`), the registry `Studies` over `config('study.studies')` | `app/Services/Study/Studies/`, `config/study.php`, `resources/study/main/` |
| `php artisan study:plan {study} --batches=all\|S01-S03\|S01,S04 [--user=ID] (--dry-run \| --apply)` (`{study}` is a registered name, `main` or `mini`; a batch of the main study is a scenario, `S01` …; `--apply` writes the runs in the command, batch by batch) | `app/Console/Commands/Study/PlanStudy.php` |
| The runs of a study, by their `study` and `scenario` tags (no table of studies or waves) | `app/Services/Study/StudyRuns.php` |
| Table `study_events` (monitoring log: kind, level, message; the dashboard's "Latest messages") | `app/Models/StudyEvent.php`, `database/migrations/2026_11_15_*` |
| Read model for dashboard and watcher | `app/Services/Study/Progress/StudySnapshot.php` |
| `php artisan study:watch` (scheduled every minute in `StudyServiceProvider` while on): standstill, pause, all runs done, low disk, then the healthchecks ping | `app/Console/Commands/Study/WatchStudy.php`, `app/Services/Study/Watch/` |
| `php artisan study:verify [--study=NAME]` (on demand, not scheduled): integrity rules (see "Integrity check") | `app/Console/Commands/Study/VerifyStudy.php`, `app/Services/Study/Verify/IntegrityCheck.php` |
| Discord over a channel webhook: a Laravel notification with its own channel | `app/Notifications/StudyAlert.php`, `app/Notifications/Channels/DiscordChannel.php` |
| Worker unit | `deploy/systemd/communicat-study@.service` |
| Tests | `tests/Feature/Study/` |

A study's runs are the projects with its `study` tag (`StudyRuns::of()`); their batch is the value of the
`scenario` tag (`config('study.tags.batch')`; the category keeps its old name so data planned before batches
existed keeps working). "The newest study" is the study tag of the highest project id that has one
(`StudyRuns::newest()`). The progress numbers (`StudyProgress`) are generic: totals, per batch, pace, current runs,
disruptions. A given-up run that `study:replace` or the dashboard replaced (a `run_replaced` event names it) no longer
counts; a given-up run without that event does, even if a sibling attempt exists.

**Focus x duo grid and share table (main dashboard).** `MainStudyDashboard` adds to the standard one, per pipeline, the
grid of finished runs per focus and duo profile (project tags `focus profile`, `duo profile`) and the mean speaking
share of the focus persona (persona tag `focus persona` = `true`, counted with `SpokenTurns`) over finished
runs, split by the + and − level of S, G and E in the focus and the duo profile, and
the difference plus minus minus (`Studies/Main/MainProgress`). It is descriptive only; the tests run on the export.
The button "Overview (CSV)" (`Studies/Main/MainOverview`) downloads the interim overview: one row per finished run
(budget spoken, not given up) with scenario, topic, pipeline, profiles and the focus persona's turn share.

**Planning.** A registered study (`Study`, see "Studies") holds model, pipelines, attribute
templates, name pools and all scenarios. `Planner::plan()` (one scenario) is a
pure function (no DB, no global RNG; pinned by `PlannerGoldenTest`): run key
`{study}:s03:b07:hl:ScorePipeline` → seed, seats, three personas. Projects and
experts get uuid5s from run key and persona content, kept in `study_runs` and `study_personas` (by project and expert id), so `PlanWriter` finds them
again: writing twice changes nothing, an abort resumes, one transaction per
instance (batch × unit; main: scenario × block). `study:plan` checks that the batches are the study's and that no name pool runs dry.
**More runs later:** append scenarios to `resources/study/main/scenarios/` (`s25.json` …) and run
`study:plan main --batches=S25-S28 --apply`, then `study:queue main --batches=S25-S28`; earlier
scenarios plan the same as before (`NameDraw` always draws from scenario 1). Planning batches
again with a changed study writes nothing for runs that exist (found by uuid) and new
personas for changed content: there is no record of what a batch was planned from. Tags it sets: project `study`, `scenario`, `block`,
`focus profile`, `duo profile` (handout notation `S+|G+|E−`, minus U+2212), `focus seat`, `pipeline` (`Score`,
`Orchestrator`, `BlindQuality`); persona `study`, `first name`,
`subgroup`, `focus persona` (`true` on the focus place, `false` on the duo; runs
planned before 25.11.2026 get it by planning them again), `description` (the letter
A, B or C of the scenario description the persona reads; since 03.12.2026, older
runs get it by planning them again). Attributes Role, Gender, Origin are shown `all`, every other
attribute `none`. A run's title reads like the handout, `S+|G+|E+ · S−|G+|E− · Score · S03 B07`
(focus · duo · pipeline · scenario and block; a replacement appends ` a2`). Each run goes into the
owner's sidebar group of its design cell, `S+|G+|E+ · S−|G+|E− ({study})` (64 groups per study), so
`study:queue --group=<id>` takes one cell; the whole study is queued with `study:queue main`. Queue only
after `study:plan --apply` has finished (it prints each written batch): nothing stops a feed from
starting on a half-written range.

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
with every turn, and `participants.csv` has `expert_token` next to `expert_uuid`.
Runs before 03.12.2026 (the probe `probegptsix` included) name experts as `E{id}`
and have no `tokens`; their `selection_json` in the export names experts by that
internal id, which the archive does not carry. **For the methods section:** a deviation from Nonomura & Mori (2025),
whose agents name each other by full name only (no ids) and whose addressee is read
from the text (`detectDesignation()`); here the addressee is a structured field
holding a seat token, and the name stays in the visible contribution.

**Running (control).** `RunStudyProject` runs **one turn** under a cache lock
(`study-run:{id}`). A spoken turn queues the run's next turn as a **fresh job**. A turn that
fails (no words: status failed, interrupted, or a transient exception) releases
**the same job**, so Laravel's `attempts()` counts the failed turns in a row; a worker that died
mid-turn or a turn past its timeout counts too, because the job comes back after `retry_after`
(the next job closes the leftover `running` row with `RunStudyProject::ABANDONED`). Delay: 0
after a failed turn, `60 s · 2^(attempts−1)` up to 900 s after an infrastructure interruption.
Every `study.run.park_every` (10) attempts the run rests `study.run.park_seconds` (1 h). After
`study.run.max_attempts` (30, the job's `$tries`) Laravel fails the job and `failed()` gives the
run up: project tag `superseded: true`, a `failed_jobs` row and a `run_given_up` event (crit,
with `project_id`). A turn that spoke before it failed (e.g. in Summarize) counts as spoken and
starts a fresh job. When the turn trips the circuit breaker, the run waits as a fresh job, so an
outage does not count towards its give-up. `study:queue` skips any run that already has a job row,
delayed ones included.

**Deviation from the preregistration:** it says "10 failed turns in a row → replaced";
the run now rests twice for an hour first and is given up only at 30 failed or abandoned turns
in a row. State this in the thesis. A deleted project ends the chain quietly. A bug (any
other exception) fails the job and ends the chain; `study:queue` restores it and prints
"Queued" / "Already queued" / "Already finished". A job Laravel failed while reserving it (a
locked database) is queued again.

**Finished runs** pack their prompt texts at once into a zstd archive (`PromptArchiver::archiveRun`,
the same archive `prompts:prune` writes after `PROMPT_RETENTION_HOURS`), about 80 times smaller.
Best effort: without ext-zstd or on an error the hourly `prompts:prune` does it later.

**Batch by batch.** Every turn re-queues its run at the back of the queue, so all
queued runs interleave round-robin. To finish one batch after the other, run 2 workers
(`queue:work study --queue=study` twice under supervisor) and start the study with
`study:queue main --order-seed=…` (`--batches=S02-S03` or `S01,S04` feeds only those batches, default all; together with
`--project` or `--group` the command fails). That queues only the open runs (unfinished, not
superseded) of the first batch in the study's order (`Study::batches()`; unlisted labels last, naturally sorted) that has some and writes the feed state to
`storage/app/study/feed.json` (`config('study.feed_file')`, a file, so `cache:clear` does not end a feed; keys `study`, `batch`, `batches` (the selection or null), `order_seed`, `started_at`; a file with the old key `scenario` is read as `batch`).
`study:feed` (scheduled every minute while the module is on) advances it: the current
batch is done when none of its runs has a job row that is available now or reserved.
Before that it queues again any open run of the current or an earlier batch that has no job row at all (its chain ended; event `feed_requeued`, warn) and waits a tick. Then it queues the next batch with open runs (same order seed), sends a `batch_done`
message (info, dashboard and Discord) and, after the last, ends the feed with `feed_done`. **Resting runs
wait as delayed rows and do not hold up the next batch**; they go on by themselves, as
do finished and superseded runs. It does nothing while the study is paused.
`study:feed --status` prints the state, `study:feed --stop` ends the feed (queued runs go on).
Within a batch the runs interleave. The dashboard's "Start study" and "Stop feed" do the same (see "Dashboard controls"). Runs added later by `study:continue` or
`study:replace` are queued directly, not through the feed.

**Failed runs: continue or replace.** A given-up run (tag `superseded: true`) is
never queued by `study:queue`. Two commands bring it back, both only for given-up runs:

- `study:continue ids… | --group=ID` is the normal way, after the cause is fixed. It
  removes the tag, writes a `run_continued` event (info, with `project_id`) and queues the
  run unless it already has a job row (`QueuedRuns`), like `study:queue`; the run goes on from its last
  spoken turn to its `turn_budget` (finished runs and runs not given up are skipped).
  It queues a fresh job, so the run gets a fresh budget of 30 attempts. Same run, same
  project, no deviation in the data.
- `study:replace ID` is for emergencies only, when a run cannot get through
  at all. It recomputes the run (`MainRun` for main) from the registered study whose name matches the
  run's study tag, **with its class and files as they are now** (the Planner is pure and deterministic, so with an
  unchanged study the plan is the one `study:plan` wrote). **Keep a running study unchanged:** after an edit a replacement silently gets the new content, or is refused
  (`not_in_plan`) when the run's uuid no longer appears. Appending scenarios is safe. It writes it
  again through `PlanWriter::writeInstance` with the key `…:a2` (then `:a3` and so on up to `:a9`,
  `ReplaceRun::MAX_ATTEMPT`; `Run::withAttempt()`). Console and dashboard take the next free attempt. Personas, seats, seed, topic, model, budget, pipeline and
  all study tags are identical; the personas are the same expert records (found by content
  uuid). The old run stays given up and in the export. The new project's title ends in
  ` a2`/` a3` (the key itself is not stored; its uuid is `uuid5(key)`), and a
  `run_replaced` event (warn, `project_id` = the old run) names the new project and key.
  An earlier attempt must be given up first. **The paper treats a
  replacement as a noted deviation; state each one.**

**Dashboard controls.** `/study` is a shell (`ProgressPage`): a dropdown built from the registered studies (kept in the URL as `?study=`, default the newest planned study) picks which study's dashboard shows and which study the start button starts. The dashboard has a "Control" card so the study can be run without the console
(admins only: `Gate::authorize('admin')` in `boot()` of the shell and of the dashboard, like pause and resume). The controls live in `StandardDashboard`, so every study has them; everything on the page has a CLI counterpart (pause and resume: `queue:pause|continue study:study`; start: `study:queue {study}`; stop: `study:feed --stop`; continue: `study:continue`; replace: `study:replace`; export: `study:export-turns`):

- **Start study:** shown while no feed runs and the selected study has open runs, so a stopped or
  half-done study can be started again. Same as `study:queue {study}` (`Control\StartFeed`), except that the main
  and mini dashboards feed only `MainStudy::scenariosPerStart()` scenarios (1; `mini-random`: all) per click: the feed then ends and
  the study halts until the next click. `study:queue main` on the console does not halt; limit it with `--batches`.
  A halt raises no standstill alarm: without a feed, a run that was never tried and is not queued is not due (`StudyProgress`).
  Both refuse while another feed is active: stop it first (`study:feed --stop`), then start again.
- **Feed status / Stop feed:** the state `study:feed --status` prints, and `study:feed --stop`.
- **Continue** per given-up run and for all given-up runs that are not finished (`study:continue`,
  `Control\ContinueRuns`: unmark, `run_continued` event, queue). **Replace** per given-up run
  (`study:replace`, `Control\ReplaceRun`): an emergency, the confirmation says it must be noted as a deviation.

Every button goes through the confirm modal (`NeedsConfirmation`). The service checks again before acting
(feed active, run still given up, already queued), so a double click does no harm, and the page shows a notice
(`$notice`, a callout with `data-notice`): e.g. "2 runs queued,
1 were already in the queue", "Feed stopped", "Run 123 continued", "Replacement :a2 of run 123 created and
queued", or why nothing happened. Start, stop (`manual` events) are recorded in `study_events`; continue and
replace write their usual `run_continued` / `run_replaced` events. If the study is paused, the notice of start, continue and replace says the runs wait for the resume.

**Pause.** Laravel's queue pause on the study queue (`queue:pause study:study`, `Queue::pause`)
pauses the whole study: no worker takes a job from it; `queue:continue study:study` or the
dashboard lifts it (`PauseFlag`). It is a cache entry, so `cache:clear` and `optimize:clear` lift
a pause: never clear the cache while the study runs. The reason is in the `paused` message
(dashboard events, Discord). The circuit breaker pauses on any `AbortsRun` (model drift), on an error text matching `study.breaker.fatal_patterns` (HTTP 401/402/403, exhausted
credit, `insufficient_quota`: core's `ErrorText` appends the provider's error code to the SDK's
body-less 429 message), or after 8 turns in a row without a word over all runs (cache, 6 h TTL;
reset when it trips). It never lifts itself. Workers and web app must share the host and be able
to write `storage/app/study`.

**Studies.** The registered studies are listed in `config/study.php` (`studies`), resolved through the container by
`Studies`; `study:plan`, `study:queue`, `study:replace` and the dashboard's study dropdown use them by name. `MainStudy` defines
the design in the class (seed, model, turn budget, pipelines, attribute templates, block seating and name reuse)
and reads names and scenarios from `resources/study/main/`: `names.json` (subgroups, first_names, last_names,
excluded_full_names) and `scenarios/sNN.json` (id, topic, titles high and low, descriptions A, B and C, numbered
without gaps). `MiniStudy` plans the same scenarios and names in name block 1 only (2×2, status only, 288 runs), with
seats, seeds and uuids of its own. `MiniRandomStudy` (`mini-random`) is the same 288 runs without name
blocks: `Studies/MainRandom/` (`Planner`, `Cell`, `NameDeck`, `RandomRun`) draws names, seats and descriptions once per
scenario and cell; the three pipelines of a cell share the draw. Its runs carry no `block` tag. One click on "Start study" feeds all its scenarios. It needs a database without another study's
personas: the name pools are the same, and `study:plan` refuses a name another study already uses. People, seats and seeds are not in the files: the planner derives them from the
master seed, so the same study always plans the same runs.

Once runs are planned, only append scenarios: changing the design, the names or a planned scenario is not refused,
but it changes the study, and `study:replace` recomputes a run from the class and files as they are now, so a
replacement would no longer match its original. Keep the role template `You are :value.` as it is.

To add a study, implement `App\Services\Study\Studies\Study` and list the class in `config('study.studies')`; no other
code has to change (a subclass of `MainStudy` is the short way for a variant of the main design). A study is a strategy:

- `name()`: its `study` tag and the name `study:plan {study}` takes.
- `exportFiles()`: the design files the export ships. The attribute templates (prompt order) come from the personas: `Persona::attributeTemplates()`; the main study keeps them in `MainStudy::attributes()`.
- `batches()`: the portions it is planned, queued, verified and replaced in, in order, as labels (main: `S01` ...). A label
  is the value of the batch tag on every run of the batch. Only append.
- `plan($batch)`: a pure function returning the batch's `Run`s. A `Run` (interface) has `key()`, `uuid()` (uuid5 of the
  key), `batch()`, `unit()` (runs of one unit are written in one transaction), `group()` (sidebar group), `title()`,
  `projectAttributes()`, `tags()`, `seating()` (its `Persona`s in seat order), `withAttempt()` (for `study:replace`) and
  `toArray()`. It declares its tag categories in `tagCategories()` as `TagSpec`s (name and, when known, every value in
  order): the catalog creates exactly those, so nothing outside the study knows focus, duo or any other design word.
  `config('study.tags')` keeps only the generic ones: `study`, the batch tag, `pipeline`, `superseded`.
- `dashboard()`: the Livewire component class `/study` renders for it: `StandardDashboard` (progress per batch, totals,
  controls, issues, events) or a subclass. A subclass adds cards with `panels()` (a Blade view), numbers with `report()`
  and may swap the layout with `view()`; the Blade files in `resources/views/study/partials/` are the pieces to build from.
  `MainStudy` returns `MainStudyDashboard`.

Optional: `DescribesPlan` extends the plan preview with a study's own tables and chooses the prompt samples (`MainStudy`
does; without it the preview shows the run and persona counts and the first prompt of each batch). The main-only
`namePools()` is not part of the interface. `tests/Feature/Study/Dummy/` holds a study of another design (five agents,
batches `A` and `B`, no focus, duo or scenario) that plans, queues, shows, verifies, replaces and exports with nothing but
its own test classes knowing it.

**Workers.** Six units (`systemctl enable --now communicat-study@{1..6}`),
`KillMode=mixed`, `TimeoutStopSec=400` above the turn timeout of 360 s, `MemoryMax=550M` per unit
(children included). The turn timeout needs `ext-pcntl`. Order the tests pin:
timeout 360 < lock 420 < `retry_after` 480. `study:queue` reads the queue table
(`Control\QueuedRuns`) and queues every open run without a job row; a second chain of one run
(two `study:queue` at once) is harmless: the `study-run:{id}` lock runs one turn at a time and
ends the chain that finds it taken, and each turn claims its index in the unique
`job_logs(project_id, turn_index)` before the model is called.
Never `cache:clear`, it drops the `study-run:{id}` locks of running turns. On SQLite the connection uses
`transaction_mode` IMMEDIATE (PHP >= 8.4), so a worker that finds the database locked
while reserving a job waits instead of failing it; should one still fail that way,
`RunStudyProject::failed()` releases the lock and queues the run again. The dashboard
counts a run as given up by its `superseded` tag, not by a `failed_jobs` row. Study
workers write no Pail file (`StudyServiceProvider::silencePail()`): concurrent workers raced
on unlinking a stale one and failed turns.

**Monitoring** (spec `2026-11-15-studie-ueberwachung-design.md`, since slimmed down). `StudySnapshot`
is the one source; the standstill rule exists once, in `StudyProgress` (`stale`). `study:watch` runs on
the scheduler (`schedule:work` in `composer dev`, the scheduler unit in production; the cache must be
persistent, not `array`). Each message goes through `Notifier`: a `study_events` row (the dashboard's
"Latest messages"), then Discord when `DISCORD_WEBHOOK_URL` is set; each step fails alone and is logged
with the exception class only (a failed request's message holds the secret URL). `AlertBook` keeps a
condition's state in the cache (`study.alert.*`): one message when it starts, one all clear when it ends,
no reminders. The messages:

| Kind | Level | When |
|---|---|---|
| `paused` | crit | At once when the breaker trips (with its reason), otherwise by the watcher within a minute (also a manual pause). All clear on resume. |
| `standstill` | crit | No turn finished for `study.stale_after_minutes` (20) with open runs. Not while paused nor for 20 min after a pause; runs that all rest (job row more than 960 s ahead) make none. All clear when turns finish again. |
| `disk_low` | crit | Free space on the storage disk below `STUDY_MIN_FREE_GB` (2). All clear when space returns. |
| `run_given_up` | crit | Once per run, after 30 failed or abandoned turns in a row. |
| `batch_done` | info | The feed moves to the next batch. (Rows from before batches carry `scenario_done`.) |
| `all_done` | info | Once, when every run is done or given up; again after new runs were added and done. |

The ping to `STUDY_HEALTHCHECK_URL` comes last and only when the checks did not throw (healthchecks.io:
period 1 min, grace 10 min). The worker signal (`study.worker.seen`, cache) is written from the queue
loop for the `study` queue, at most every 15 s per process, **one shared signal**: it shows that some
worker lives, not how many. `/study` also shows the current turn (the up to 10 started runs with the
latest `job_logs` row, spoken/budget), the free disk space.

**Discord.** A channel webhook (channel settings, Integrations, Webhooks): put its URL in
`DISCORD_WEBHOOK_URL` in the server's `.env`. The URL is a secret, never commit it. Discord controls
nothing; the status itself is on `/study`.

Stays in core on purpose (useful for every run): `App\Discussion\TransientFailure`
and `JobStatus::Interrupted`.

## Integrity check (`study:verify`)

`study:verify [--study=NAME]` runs on demand (not scheduled), over the newest study
(`StudyRuns::newest()`) unless `--study` names another. It prints each violation (rule key, message,
up to 20 run ids) and exits FAILURE on any. Rules:

| Key | Rule |
|---|---|
| `overrun` | No run has more spoken turns (`SpokenTurns`) than its `turn_budget`. |
| `foreign_speaker` | Every spoken turn's speaker is one of the run's seated experts (a persona who spoke and then left is reported). |

Run it before an export and after anything unusual. It neither pauses nor alerts.

**Exporting the whole study.** Use `php artisan study:export-turns <path>.zip` on the server. It writes the
tables row by row, so memory stays at about one run, but it reads each run on its own (about 35,000 queries for
4,608 runs), far beyond what a web request survives under the PHP and nginx timeouts.
The export (`app/Services/Study/Export/`, uuids read once from `study_runs`/`study_personas`) joins its tables by `run_uuid`/`expert_uuid`; the ids are the database's own. The archive holds every discussion text: `turns.csv` has `message` (what the speaker said; with `turn_index` it
rebuilds the chat), `participants.csv` has `persona_description`, `runs.csv` has the topic as `description`.
The ZIP also carries `study/<name>/` (`study.json` from the study class, `names.json`, `scenarios/sNN.json`) for every registered study
whose runs it holds (by the `study` tag, `Studies::find()`), so the archive explains its own design.
Each table keeps only what an analysis or a reader needs (columns of 19.12.2026): `runs.csv` run_uuid, run_id, title,
description, pipeline, model, seed, turn_budget, the tag columns, attribute_visibility, turns_spoken,
turns_failed_without_speaking, turns_interrupted; `participants.csv` run_uuid, run_id, expert_uuid,
expert_id, expert_token, name, persona_description, seat, the tag and attribute columns, turns, turn_share, words,
word_share; `turns.csv` run_uuid, run_id, turn_index, status, expert_uuid, expert_id, addressee_expert_uuid,
addressee_expert_id, message, words,
selector, fallback, selector_reasoning, selection_json (every bid and pick), tokens_in, tokens_out,
tokens_reasoning.
For the study, the scheduled database backup is the copy to keep (see [backup.md](backup.md)).

**Duplicate turns, hard guard.** `job_logs` has a unique index `(project_id, turn_index)` (migration
`2026_12_09_000003`, replacing the plain `job_logs_project_turn_index`; NULL turn indexes stay allowed). The migration
first lists existing duplicates (project, index, count) and stops without changing any row; resolve them by hand. If
`TurnRunner` hits the index on insert, the job lost a race with another job of the same run: it runs no turn, calls no
model (`TurnResult::stop('turn_taken')`) and `RunStudyProject` queues no successor, because the other job owns the chain.
The index only catches two jobs that read the same `max(turn_index)`. The primary guard is the per-run
`Cache::lock` in `RunStudyProject`; the `overrun` rule is the net if both fail.

## Smoke run without a model

`STUDY_FAKE_LLM=true` gives every agent a canned answer and draws the next speaker at random
(`App\Services\Study\Smoke\FakeLlm`). A study then runs end to end at no cost: planning, 30 turns
per run, `study:verify`, `/study`, export and the analysis script. It says nothing about the model.
Point it at a database of its own (SQLite or MySQL): fake turns are ordinary turns. With SQLite,
tidying up is deleting the file. Real environment variables win over `.env`, so the study `.env` stays as it is.
Run it in a separate checkout, never next to a running study: the feed file lives in
`storage/app/study/` and would be shared (the pause sits in the cache, here the smoke database). `BROADCAST_CONNECTION=log` keeps turns from failing when no
Reverb server runs. A paused study (circuit breaker) makes `--stop-when-empty` return at once; the
`paused` event in `study_events` says why. One batch (main: one scenario) takes about 20 minutes:

```bash
export DB_CONNECTION=sqlite DB_DATABASE="$PWD/database/smoke.sqlite" STUDY_FAKE_LLM=true STUDY_MODE=true BROADCAST_CONNECTION=log
touch database/smoke.sqlite && php artisan migrate --force
php artisan auth:create-user                                     # the planner needs an admin
php artisan study:plan main --batches=S01 --apply                  # one batch (a scenario): 192 runs
php artisan study:queue main
php artisan queue:work study --queue=study --stop-when-empty
php artisan study:verify
php artisan study:export-turns storage/app/smoke.zip             # runs.csv lists every run: the matrix to check
python3 eval/confirmatory.py storage/app/smoke.zip --out storage/app/smoke-results
python3 eval/report.py storage/app/smoke.zip --out storage/app/smoke-report.pdf   # overview PDF, one page per hypothesis
rm -rf database/smoke.sqlite storage/app/smoke.zip storage/app/smoke-results storage/app/smoke-report.pdf storage/app/study/feed.json
```

## Backup

The scheduled database backup is independent of study mode; see [backup.md](backup.md).

## Switch off

`STUDY_MODE=false` in `.env`, then `php artisan config:clear` and `php artisan route:clear`
(not `optimize:clear`: it clears the cache and with it a pause). Pages, sidebar
link and the `study:watch` schedule (and with it the alerts) are
gone; the `study:*` commands stay available. The `study` queue connection, a queue pause,
the worker heartbeat and the tables stay, so jobs already queued do not break.

The study data itself (projects, tags, job logs) is ordinary app data.
