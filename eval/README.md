# Confirmatory analysis

Scripts for the confirmatory tests of the thesis study (design: handout 26.11.; run-level pairing since
19.12.2026, decision of the meeting of 14.12.2026).

## Run

    pip install -r eval/requirements.txt
    python3 eval/confirmatory.py <export.zip|extracted folder> [--out results/]
    python3 eval/report.py <export.zip|extracted folder> [--out report.pdf]   # overview PDF
    python3 -m pytest eval -q          # tests, synthetic data only

`report.py` runs the same tests and writes one page per hypothesis (cover with data state and warnings, H1, H2,
H3, equivalence, leave-one-scenario-out). It works on any export, also mid-study: from one scenario on (leave-one-out
from two).

Input: the frozen study export (`runs.csv`, `participants.csv`). Output: a printed summary and
`h1_h2.csv`, `h3.csv`, `h3_pairwise.csv`, `equivalence.csv`, `leave_one_out.csv`, `exclusions.csv`,
`balance.csv` (runs at + and - per scenario, pipeline and attribute) and `pairs.csv` (pairs, scenarios and
runs without a partner per H1/H2 test). Every test reports `n` (pairs), `n_scenarios` and
`dropped_scenarios`; the summary warns when a scenario gives no pair, when runs have no partner, when
+ and - cells are unequal and when profiles could not be parsed.

## Data rules

- Outcome: `turn_share` x 100 (pp) of the participant with `focus persona` = `true`, per run.
- Included: pipelines ScorePipeline, OrchestratorPipeline, BlindQualityPipeline; `superseded` != `true`;
  `turns_spoken >= turn_budget`. Exclusions are counted in order (other pipeline, superseded,
  incomplete, no focus share). A retry replaces a superseded attempt simply because only the
  non-superseded run is kept.
- Warning if a scenario x pipeline cell has no run left.
- Profiles `S+G+E+`: S status, G gender, E origin; `+` or `-` or U+2212. The focus profile belongs to the
  focus persona, the duo profile to the two duo members. Scenario: first number in the cell ("s01", "1").

## Pairs

Per scenario and pipeline the planner writes every combination of focus and duo profile once (64 runs). A pair
for attribute X is the run with X at + and the run with X at -, equal in scenario, pipeline and the other five
attributes: 32 pairs per scenario, pipeline and attribute (768 at 24 scenarios). For the focus status the two
runs even have the same personas (same block). Every pair counts as one observation; pairs from the same
scenario are treated as independent (decision 19.12.2026: paired t-test over all pairs, no scenario random
effect). With the full design the mean of the pair differences equals the mean of the per-scenario differences;
only the standard error and df change. This deviates from the preregistered scenario-level test.

## Tests

| Test | What |
|---|---|
| H1 (3 families, one per pipeline) | pair difference (focus share with focus attribute + minus -); one-sample t-test of the n differences against 0 (two-sided, df n-1) for S, G, E; mean difference, 95 % CI, t, p |
| H2 (3 families) | same with the duo attribute |
| Holm | within each family of 3: sorted p against .05/3, .05/2, .05; after the first failure nothing more is confirmed. 7 families: H1 x 3, H2 x 3, H3 |
| H3 (1 family, S/G/E) | per pair (scenario and the other five attributes) the H1 difference in each pipeline; d1 = Score - Orchestrator, d2 = BlindQuality - mean(Score, Orchestrator); Hotelling T2 of (d1, d2) against 0, F(2, n-2). The three pairwise pipeline differences with 95 % CI are reported in `h3_pairwise.csv` and are not part of the confirmation |
| Equivalence | origin (E), H1 and H2 per pipeline: TOST against +-10 pp, alpha .05 (equivalent when the 90 % CI is inside +-10); both one-sided p and the decision |
| Leave-one-scenario-out | every H1/H2/H3 test repeated once per scenario without it (from 2 scenarios on); min/max p and whether the Holm decision changes (`decision_changes`) |

## Not included

The exploratory regression (E1-E9) is not part of this script (decisions still open).

Tag column names (`scenario`, `focus profile`, `duo profile`, `superseded`, `focus persona`) are constants at the top of `confirmatory.py`; they match `config/study.php`.
