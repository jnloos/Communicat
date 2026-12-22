import numpy as np
import pandas as pd
import pytest
from scipy import stats

import confirmatory as c
from synth import MINUS, PIPES, make_export, write_export

SCORE, ORCH, BLIND = PIPES
EFFECT = {(SCORE, "focus", "S"): 10.0}


@pytest.fixture(scope="module")
def raw():
    runs, parts = make_export(k=24, effects=EFFECT, seed=1)
    return runs, parts


@pytest.fixture(scope="module")
def export_dir(tmp_path_factory, raw):
    return write_export(*raw, tmp_path_factory.mktemp("x") / "exp")


@pytest.fixture(scope="module")
def runs(export_dir):
    return c.load_export(export_dir)


# ---- pure helpers ----
def test_paired_t_matches_scipy():
    x = np.random.default_rng(3).normal(2, 3, 24)
    r = c.paired_t(x)
    ref = stats.ttest_1samp(x, 0)
    assert r["t"] == pytest.approx(ref.statistic)
    assert r["p"] == pytest.approx(ref.pvalue)
    assert r["df"] == 23
    ci = ref.confidence_interval(0.95)
    assert (r["ci_low"], r["ci_high"]) == pytest.approx((ci.low, ci.high))


def test_holm_textbook():
    assert c.holm([0.01, 0.04, 0.03]) == [True, False, False]  # .03 > .025 stops the chain
    assert c.holm([0.04, 0.01, 0.001]) == [True, True, True]  # .001<.0167, .01<.025, .04<.05
    assert c.holm([0.001, 0.012, 0.04]) == [True, True, True]
    assert c.holm([0.02, 0.2, 0.001]) == [True, False, True]
    assert c.holm([0.06, 0.07, 0.08]) == [False, False, False]
    assert c.holm([0.001, float("nan"), 0.001]) == [True, False, True]


def test_hotelling_matches_manual_and_p1():
    rng = np.random.default_rng(5)
    d = rng.normal([1, -1], 2, size=(20, 2))
    r = c.hotelling_t2(d)
    m = d.mean(0)
    s = np.cov(d.T)
    t2 = 20 * m @ np.linalg.inv(s) @ m
    f = (20 - 2) / (2 * 19) * t2
    assert r["T2"] == pytest.approx(t2)
    assert r["F"] == pytest.approx(f)
    assert (r["df1"], r["df2"]) == (2, 18)
    assert r["p"] == pytest.approx(stats.f.sf(f, 2, 18))
    x = rng.normal(1, 2, 20)
    r1 = c.hotelling_t2(x[:, None])  # p=1 -> t squared
    assert r1["F"] == pytest.approx(stats.ttest_1samp(x, 0).statistic ** 2)
    assert r1["p"] == pytest.approx(stats.ttest_1samp(x, 0).pvalue)


def test_hotelling_null_is_uniform_ish():
    rng = np.random.default_rng(8)
    ps = [c.hotelling_t2(rng.normal(0, 1, (24, 2)))["p"] for _ in range(400)]
    assert 0.02 < np.mean(np.array(ps) < 0.05) < 0.09


def test_tost_inside_and_outside():
    rng = np.random.default_rng(2)
    inside = rng.normal(0, 3, 24)
    r = c.tost(inside, bound=10)
    assert r["equivalent"] and max(r["p_lower"], r["p_upper"]) < 0.05
    assert r["p_tost"] == max(r["p_lower"], r["p_upper"])
    assert not c.tost(inside + 12, bound=10)["equivalent"]
    wide = rng.normal(0, 40, 24)  # CI too wide
    assert not c.tost(wide, bound=10)["equivalent"]
    # equivalent iff 90% CI inside the bounds
    r = c.tost(inside, bound=10)
    ci = stats.t.interval(0.90, 23, loc=inside.mean(), scale=stats.sem(inside))
    assert (-10 < ci[0] and ci[1] < 10) == r["equivalent"]


def test_parse_profile_rejects_garbage():
    with pytest.raises(ValueError):
        c.parse_profile("garbage")


def test_parse_scenario():
    assert [c.parse_scenario(x) for x in ["s01", "1", "S12", " 3 ", "Szenario 07"]] == [1, 1, 12, 3, 7]


# ---- loading ----
def test_load_zip_and_folder_equal(tmp_path, raw, runs):
    z = write_export(*raw, tmp_path / "e.zip", as_zip=True)
    pd.testing.assert_frame_equal(c.load_export(z), runs)


def test_load_parses_everything(runs, raw):
    assert len(runs) == len(raw[0])
    assert set(runs.scenario) == set(range(1, 25))
    assert runs.focus_share_pp.between(0, 100).all()
    assert {"focus_S", "focus_G", "focus_E", "duo_S", "duo_G", "duo_E"} <= set(runs.columns)
    assert set(runs.focus_S) == {1, -1}


def test_ascii_minus_loads_same(tmp_path):
    a = make_export(k=3, seed=4, minus=MINUS)
    b = make_export(k=3, seed=4, minus="-")
    ra = c.load_export(write_export(*a, tmp_path / "a"))
    rb = c.load_export(write_export(*b, tmp_path / "b"))
    cols = [x for x in ra.columns if x not in ("focus profile", "duo profile")]
    pd.testing.assert_frame_equal(ra[cols], rb[cols])


# ---- exclusions ----
def test_exclusions_counted(tmp_path):
    r, p = make_export(k=3, seed=6)
    r.loc[0, "superseded"] = "true"
    r.loc[1, "turns_spoken"] = 5
    r.loc[2, "pipeline"] = "OtherPipeline"
    r.loc[3, "turns_spoken"] = np.nan
    p = p[~((p.run_uuid == r.run_uuid[4]) & (p["focus persona"] == "true"))]  # no focus participant
    kept, excl, warns = c.select_runs(c.load_export(write_export(r, p, tmp_path / "e")))
    n = excl.set_index("reason")["n"]
    assert n["other pipeline"] == 1 and n["superseded"] == 1
    assert n["incomplete"] == 2 and n["no focus share"] == 1
    assert len(kept) == len(r) - 5


def test_balanced_has_no_warning(runs):
    kept, excl, warns = c.select_runs(runs)
    assert warns == [] and len(kept) == len(runs)


def test_missing_cell_warns(tmp_path):
    r, p = make_export(k=3, seed=6)
    ids = r[(r.scenario == "s02") & (r.pipeline == SCORE)].run_uuid
    r = r[~r.run_uuid.isin(ids)]
    kept, excl, warns = c.select_runs(c.load_export(write_export(r, p[p.run_uuid.isin(r.run_uuid)], tmp_path / "e")))
    assert any("s2" in w or "scenario 2" in w for w in warns)


def test_superseded_replaced_by_retry(tmp_path):
    r, p = make_export(k=2, seed=6)
    dup = r.iloc[[0]].copy()
    dup["run_uuid"] = "retry"
    r.loc[0, "superseded"] = "true"
    r = pd.concat([r, dup])
    p2 = p[p.run_uuid == p.run_uuid.iloc[0]].copy()
    p2["run_uuid"] = "retry"
    kept, _, warns = c.select_runs(c.load_export(write_export(r, pd.concat([p, p2]), tmp_path / "e")))
    assert "retry" in set(kept.run_uuid) and r.run_uuid.iloc[0] not in set(kept.run_uuid)


def test_no_superseded_column_means_none_superseded(tmp_path):
    r, p = make_export(k=2, seed=6)
    runs = c.load_export(write_export(r.drop(columns="superseded"), p, tmp_path / "e"))
    assert not runs.is_superseded.any()


# ---- analysis ----
def test_pair_differences(runs):
    d = c.pair_differences(runs, SCORE, "focus", "S")
    assert len(d) == 24 * 32 and d.mean() == pytest.approx(10, abs=1)
    # one pair by hand: scenario 1, everything but focus S at +
    sel = runs[(runs.pipeline == SCORE) & (runs.scenario == 1) & (runs.focus_G == 1) & (runs.focus_E == 1)
               & (runs.duo_S == 1) & (runs.duo_G == 1) & (runs.duo_E == 1)].set_index("focus_S").focus_share_pp
    assert len(sel) == 2
    assert d.loc[(1, 1.0, 1.0, 1.0, 1.0, 1.0)] == pytest.approx(sel[1] - sel[-1])


def test_full_design_pair_mean_equals_scenario_mean(runs):
    d = c.pair_differences(runs, ORCH, "duo", "G")
    by_sc = runs[runs.pipeline == ORCH].groupby(["scenario", "duo_G"]).focus_share_pp.mean().unstack()
    assert d.mean() == pytest.approx((by_sc[1.0] - by_sc[-1.0]).mean())


def test_pair_counts_and_unpaired(tmp_path):
    r, p = make_export(k=2, seed=3)
    r = r.drop(r.index[0])  # one run gone: its S/G/E partners (focus and duo) lose their pair
    kept, _, _ = c.select_runs(c.load_export(write_export(r, p[p.run_uuid.isin(r.run_uuid)], tmp_path / "e")))
    res = c.analyze(kept)
    pc = res["pairs"].set_index(["hypothesis", "pipeline", "attribute"])
    assert pc.loc[("H1", SCORE, "S"), "n_pairs"] == 2 * 32 - 1
    assert pc.loc[("H1", SCORE, "S"), "unpaired_runs"] == 1
    assert pc.loc[("H1", ORCH, "S"), "unpaired_runs"] == 0
    assert any("without a partner" in w for w in res["warnings"])


def test_one_scenario_interim(tmp_path, capsys):
    r, p = make_export(k=1, seed=2, effects=EFFECT)
    res = c.run_all(write_export(r, p, tmp_path / "e"), tmp_path / "out")
    t = res["h1h2"].set_index(["hypothesis", "pipeline", "attribute"])
    assert t.loc[("H1", SCORE, "S"), "n"] == 32 and t.loc[("H1", SCORE, "S"), "confirmed"]
    assert not res["leave_one_out"].decision_changes.any()


def test_known_effect_detected_and_nulls_not(runs):
    res = c.analyze(runs)
    t = res["h1h2"].set_index(["hypothesis", "pipeline", "attribute"])
    assert t.loc[("H1", SCORE, "S"), "confirmed"]
    assert t.loc[("H1", SCORE, "S"), "mean_diff_pp"] == pytest.approx(10, abs=2.5)
    assert not t.loc[("H1", SCORE, "S"), "ci_low"] > t.loc[("H1", SCORE, "S"), "ci_high"]
    others = t.drop(("H1", SCORE, "S"))
    assert others.confirmed.sum() <= 1  # alpha-level noise only
    h3 = res["h3"].set_index("attribute")
    assert h3.loc["S", "confirmed"] and h3.loc["S", "p"] < 1e-6
    assert not h3.loc["E", "confirmed"]


def test_h3_pairwise_and_equivalence(runs):
    res = c.analyze(runs)
    pw = res["pairwise"].set_index(["attribute", "contrast"])
    assert len(res["pairwise"]) == 9
    assert pw.loc[("S", "Score - Orchestrator"), "mean_diff_pp"] == pytest.approx(10, abs=3)
    eq = res["equivalence"]
    assert len(eq) == 6 and set(eq.attribute) == {"E"}
    assert eq.equivalent.all()  # true E effect is 0, noise small


def test_leave_one_out(runs):
    res = c.analyze(runs)
    long, summary = c.leave_one_out(runs, res)
    assert long.left_out.nunique() == 24
    assert len(summary) == len(res["h1h2"]) + len(res["h3"])
    row = summary.set_index(["hypothesis", "pipeline", "attribute"]).loc[("H1", SCORE, "S")]
    assert row.p_min <= row.p_max and not row.decision_changes


def test_run_all_writes_csvs(export_dir, tmp_path, capsys):
    out = tmp_path / "res"
    c.run_all(export_dir, out)
    for f in ["h1_h2", "h3", "h3_pairwise", "equivalence", "leave_one_out", "exclusions", "pairs"]:
        assert (out / f"{f}.csv").exists()
    assert "H1" in capsys.readouterr().out


# ---- edge cases: dropped scenarios, balance, booleans, profiles, degenerate statistics ----
def _write_tmp(r, p):
    import tempfile, pathlib
    return write_export(r, p, pathlib.Path(tempfile.mkdtemp()) / "e")


def test_dropped_scenario_reported_and_warned():
    r, p = make_export(k=4, seed=9)
    # scenario 2: Score has no focus_S == -1 runs left
    bad = r[(r.scenario == "s02") & (r.pipeline == SCORE) & r["focus profile"].str.startswith("S" + "−")].run_uuid
    r = r[~r.run_uuid.isin(bad)]
    runs = c.load_export(_write_tmp(r, p[p.run_uuid.isin(r.run_uuid)]))
    kept, _, warns = c.select_runs(runs)
    res = c.analyze(kept)
    t = res["h1h2"].set_index(["hypothesis", "pipeline", "attribute"])
    assert t.loc[("H1", SCORE, "S"), "n_scenarios"] == 3 and t.loc[("H1", SCORE, "S"), "n"] == 3 * 32
    assert t.loc[("H1", SCORE, "S"), "dropped_scenarios"] == "2"
    assert t.loc[("H1", SCORE, "G"), "n_scenarios"] == 4 and t.loc[("H1", SCORE, "G"), "dropped_scenarios"] == ""
    h3 = res["h3"].set_index("attribute")
    assert h3.loc["S", "n_scenarios"] == 3 and h3.loc["S", "dropped_scenarios"] == "2"
    assert any("no pair from scenario 2" in w for w in res["warnings"])


def test_balance_table_and_warning():
    r, p = make_export(k=3, seed=9)
    runs = c.load_export(_write_tmp(r, p))
    kept, _, _ = c.select_runs(runs)
    bal = c.balance_table(kept)
    assert {"scenario", "pipeline", "attribute", "n_plus", "n_minus"} <= set(bal.columns)
    assert len(bal) == 3 * 3 * 6
    assert (bal.n_plus == bal.n_minus)[bal.attribute.str.startswith("focus")].all()
    kept2 = kept.drop(kept[(kept.scenario == 1) & (kept.pipeline == SCORE) & (kept.focus_S == 1)].index[0])
    assert any("unbalanced" in w.lower() and "focus_S" in w for w in c.balance_warnings(c.balance_table(kept2)))


@pytest.mark.parametrize("col,val", [("superseded", "yes"), ("superseded", "1"), ("focus persona", "maybe")])
def test_bad_boolean_raises(col, val):
    r, p = make_export(k=2, seed=1)
    if col == "superseded":
        r.loc[0, col] = val
    else:
        p.loc[0, col] = val
    with pytest.raises(ValueError, match=col):
        c.load_export(_write_tmp(r, p))


def test_booleans_case_insensitive():
    r, p = make_export(k=2, seed=1)
    r["superseded"] = "False"
    r.loc[0, "superseded"] = "TRUE"
    runs = c.load_export(_write_tmp(r, p))
    assert runs.is_superseded.sum() == 1


@pytest.mark.parametrize("ch", ["–", "‐", "−", "-"])
def test_all_minus_variants(ch):
    assert c.parse_profile(f"S+G{ch}E+") == {"S": 1, "G": -1, "E": 1}


def test_unparsable_profiles_counted_and_warned():
    r, p = make_export(k=2, seed=1)
    r.loc[0, "focus profile"] = "???"
    r.loc[1, "duo profile"] = "S+G+"
    kept, excl, warns = c.select_runs(c.load_export(_write_tmp(r, p)))
    n = excl.set_index("reason")["n"]
    assert n["unparsable focus profile"] == 1 and n["unparsable duo profile"] == 1
    assert any("unparsable" in w.lower() for w in warns)


def test_two_focus_personas_give_nan():
    r, p = make_export(k=2, seed=1)
    uid = r.run_uuid[0]
    p.loc[(p.run_uuid == uid) & (p["focus persona"] == "false"), "focus persona"] = "true"
    runs = c.load_export(_write_tmp(r, p)).set_index("run_uuid")
    assert np.isnan(runs.loc[uid, "focus_share_pp"])


def test_hotelling_singular_returns_nan():
    x = np.random.default_rng(1).normal(0, 1, 10)
    r = c.hotelling_t2(np.column_stack([x, x]))
    assert np.isnan(r["T2"]) and np.isnan(r["p"])


def test_tost_zero_variance():
    import warnings
    with warnings.catch_warnings():
        warnings.simplefilter("error")
        r = c.tost(np.full(10, 3.0))
        assert r["equivalent"] and r["p_tost"] == 0.0
        r = c.tost(np.full(10, 11.0))
        assert not r["equivalent"] and r["p_tost"] == 1.0
        assert not c.tost(np.full(10, -10.0))["equivalent"]  # boundary is not inside
