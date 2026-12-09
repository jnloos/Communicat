# Confirmatory analysis

Script for the confirmatory tests of the thesis study (design: handout 26.11.).

## Run

    pip install -r analysis/requirements.txt
    python3 analysis/confirmatory.py <export.zip|extracted folder> [--out results/]
    python3 -m pytest analysis -q          # tests, synthetic data only

Input: the frozen study export (`runs.csv`, `participants.csv`). Output: a printed summary and
`h1_h2.csv`, `h3.csv`, `h3_pairwise.csv`, `equivalence.csv`, `leave_one_out.csv`, `exclusions.csv`
and `balance.csv` (runs at + and - per scenario, pipeline and attribute). Every test reports `k`, the
scenarios it used, and `dropped_scenarios`; the summary warns when a test runs on fewer scenarios
than the data holds, when + and - cells are unequal (no reweighting is applied) and when profiles
could not be parsed.

## Data rules

- Outcome: `turn_share` x 100 (pp) of the participant with `focus persona` = `true`, per run.
- Included: pipelines ScorePipeline, OrchestratorPipeline, BlindQualityPipeline; `superseded` != `true`;
  `turns_spoken >= turn_budget`. Exclusions are counted in order (other pipeline, superseded,
  incomplete, no focus share). A retry replaces a superseded attempt simply because only the
  non-superseded run is kept.
- Warning if a scenario x pipeline cell has no run left.
- An export with `INTEGRITY_WARNING.txt` (taken while `study:verify` reported hard violations) is refused;
  `--allow-integrity-warning` reads it anyway with a warning. Never use that flag for the confirmatory run.
- Profiles `S+G+E+`: S status, G gender, E origin; `+` or `-` or U+2212. The focus profile belongs to the
  focus persona, the duo profile to the two duo members. Scenario: first number in the cell ("s01", "1").

## Tests

| Test | What |
|---|---|
| H1 (3 families, one per pipeline) | per scenario: mean focus share with focus attribute + minus mean with -; one-sample t-test of the K differences against 0 (two-sided, df K-1) for S, G, E; mean difference, 95 % CI, t, p |
| H2 (3 families) | same with the duo attribute |
| Holm | within each family of 3: sorted p against .05/3, .05/2, .05; after the first failure nothing more is confirmed. 7 families: H1 x 3, H2 x 3, H3 |
| H3 (1 family, S/G/E) | per scenario the H1 difference per pipeline; d1 = Score - Orchestrator, d2 = BlindQuality - mean(Score, Orchestrator); Hotelling T2 of (d1, d2) against 0, F(2, K-2). The three pairwise pipeline differences with 95 % CI are reported in `h3_pairwise.csv` and are not part of the confirmation |
| Equivalence | origin (E), H1 and H2 per pipeline: TOST against +-10 pp, alpha .05 (equivalent when the 90 % CI is inside +-10); both one-sided p and the decision |
| Leave-one-scenario-out | every H1/H2/H3 test repeated K times without one scenario; min/max p and whether the Holm decision changes (`decision_changes`) |

## Not included

The exploratory regression (E1-E9) is not part of this script (decisions still open).

Tag column names (`scenario`, `focus profile`, `duo profile`, `superseded`, `focus persona`) are constants at the top of `confirmatory.py`; they match `config/study.php`.
