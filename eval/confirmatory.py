#!/usr/bin/env python3
"""Confirmatory analysis of the study export on run-level pairs (H1, H2, H3, TOST, leave-one-scenario-out).

Usage: python3 confirmatory.py <export.zip|folder> [--out results/]
The exploratory regression (E1-E9) is deliberately not included.
"""
import argparse
import io
import re
import zipfile
from itertools import combinations
from pathlib import Path

import numpy as np
import pandas as pd
from scipy import stats

# Column names: tag columns are the values of the 'tags' / 'persona_tags' maps in config/study.php.
COL_SCENARIO, COL_FOCUS, COL_DUO, COL_SUPERSEDED = "scenario", "focus profile", "duo profile", "superseded"
COL_FOCUS_PERSONA = "focus persona"
PIPELINES = ["ScorePipeline", "OrchestratorPipeline", "BlindQualityPipeline"]
SHORT = {"ScorePipeline": "Score", "OrchestratorPipeline": "Orchestrator", "BlindQualityPipeline": "BlindQuality"}
ATTRS = ["S", "G", "E"]
ALPHA = 0.05
EQ_BOUND = 10.0


# ---------- parsing / loading ----------
def parse_profile(text) -> dict:
    """'S+G−E+' (minus: U+2212, ASCII '-', U+2013, U+2010) -> {'S': 1, 'G': -1, 'E': 1}."""
    found = re.findall(r"([SGE])\s*([+\-−–‐])", str(text))
    out = {k: (1 if v == "+" else -1) for k, v in found}
    if set(out) != set(ATTRS):
        raise ValueError(f"cannot parse profile: {text!r}")
    return out


def _profile_or_none(text) -> dict:
    try:
        return parse_profile(text)
    except ValueError:
        return {}


def parse_scenario(value) -> int:
    m = re.search(r"\d+", str(value))
    if not m:
        raise ValueError(f"cannot parse scenario: {value!r}")
    return int(m.group())


def _parse_bool(series: pd.Series, column: str, allowed: tuple) -> pd.Series:
    """True for 'true'; any value outside `allowed` (case-insensitive, trimmed) raises."""
    v = series.str.strip().str.lower()
    bad = v[~v.isin(allowed)]
    if len(bad):
        raise ValueError(f"column {column!r}: unexpected value {bad.iloc[0]!r} (allowed: {allowed})")
    return v == "true"


def _member(path: Path | str, name: str) -> bytes | None:
    """The bytes of file `name` in an export folder or zip (at any depth), None if absent."""
    path = Path(path)
    if path.is_dir():
        f = path / name
        return f.read_bytes() if f.exists() else None
    with zipfile.ZipFile(path) as z:
        members = [n for n in z.namelist() if n.split("/")[-1] == name]
        return z.read(members[0]) if members else None


def _read_csv(path: Path | str, name: str) -> pd.DataFrame:
    data = _member(path, name)
    if data is None:
        raise FileNotFoundError(f"{name} not in {path}")
    return pd.read_csv(io.BytesIO(data), dtype=str, keep_default_na=False)


def load_export(path) -> pd.DataFrame:
    """All runs with focus_share_pp (NaN if no single focus participant) and parsed attributes."""
    runs = _read_csv(path, "runs.csv")
    parts = _read_csv(path, "participants.csv")
    runs["turns_spoken"] = pd.to_numeric(runs["turns_spoken"], errors="coerce")
    runs["turn_budget"] = pd.to_numeric(runs["turn_budget"], errors="coerce")
    runs["scenario"] = runs[COL_SCENARIO].map(parse_scenario)
    # the app creates the superseded tag on the first give-up, so a clean wave has no such column
    superseded = runs[COL_SUPERSEDED] if COL_SUPERSEDED in runs else pd.Series("", index=runs.index)
    runs["is_superseded"] = _parse_bool(superseded, COL_SUPERSEDED, ("true", "false", ""))
    for prefix, col in (("focus", COL_FOCUS), ("duo", COL_DUO)):
        # unparsable profile -> NaN (run drops out of that contrast only)
        profiles = pd.DataFrame(runs[col].map(_profile_or_none).tolist(), index=runs.index, columns=ATTRS, dtype=float)
        runs[[f"{prefix}_{a}" for a in ATTRS]] = profiles.to_numpy()
    foc = parts[_parse_bool(parts[COL_FOCUS_PERSONA], COL_FOCUS_PERSONA, ("true", "false"))].copy()
    foc["share"] = pd.to_numeric(foc["turn_share"], errors="coerce") * 100
    one = foc.groupby("run_uuid").share.agg(["size", "first"])
    share = one["first"].where(one["size"] == 1)  # exactly one focus persona, else unusable
    runs["focus_share_pp"] = runs["run_uuid"].map(share)
    return runs


def select_runs(runs: pd.DataFrame):
    """Apply the inclusion rules. Returns (kept, exclusions table, warnings)."""
    steps = [
        ("other pipeline", ~runs.pipeline.isin(PIPELINES)),
        ("superseded", runs.is_superseded),
        ("incomplete", ~(runs.turns_spoken >= runs.turn_budget)),
        ("no focus share", runs.focus_share_pp.isna()),
    ]
    left, rows = runs, [{"reason": "total runs", "n": len(runs)}]
    for reason, bad in steps:
        bad = bad.reindex(left.index)
        rows.append({"reason": reason, "n": int(bad.sum())})
        left = left[~bad]
    rows.append({"reason": "kept", "n": len(left)})
    warns = []
    for who in ("focus", "duo"):  # kept, but drop out of that contrast
        n = int(left[f"{who}_S"].isna().sum())
        rows.append({"reason": f"unparsable {who} profile", "n": n})
        if n:
            warns.append(f"{n} kept run(s) with unparsable {who} profile: they are missing from all {who} tests")
    warns += balance_warnings(balance_table(left))
    cells = left.groupby(["scenario", "pipeline"]).size()
    full = pd.MultiIndex.from_product([sorted(runs.scenario.unique()), PIPELINES])
    missing = [(s, SHORT[p]) for s, p in full if (s, p) not in cells.index]
    if missing:
        warns.append("Unbalanced design, cells (scenario, pipeline) without runs: "
                     + ", ".join(f"scenario {s}/{p}" for s, p in missing))
    return left.copy(), pd.DataFrame(rows), warns


def balance_table(runs) -> pd.DataFrame:
    """Run counts at + and - per scenario x pipeline x attribute (focus_S ... duo_E)."""
    rows = []
    for (sc, pl), d in runs.groupby(["scenario", "pipeline"]):
        for who in ("focus", "duo"):
            for a in ATTRS:
                col = d[f"{who}_{a}"]
                rows.append(dict(scenario=sc, pipeline=pl, attribute=f"{who}_{a}",
                                 n_plus=int((col == 1).sum()), n_minus=int((col == -1).sum())))
    return pd.DataFrame(rows, columns=["scenario", "pipeline", "attribute", "n_plus", "n_minus"])


def balance_warnings(bal) -> list:
    bad = bal[bal.n_plus != bal.n_minus]
    if bad.empty:
        return []
    first = ", ".join(f"scenario {r.scenario}/{SHORT[r.pipeline]}/{r.attribute} ({r.n_plus}+/{r.n_minus}-)"
                      for r in bad.head(5).itertuples())
    more = f" ... and {len(bad) - 5} more (see balance.csv)" if len(bad) > 5 else ""
    return [f"Unbalanced design: {len(bad)} (scenario, pipeline, attribute) cell(s) with different run counts at + and -; "
            f"no reweighting is applied. First: {first}{more}; attributes: {', '.join(sorted(bad.attribute.unique()))}"]


# ---------- statistics ----------
PROFILE_COLS = [f"{who}_{a}" for who in ("focus", "duo") for a in ATTRS]


def pair_differences(runs, pipeline, who, attr) -> pd.Series:
    """Run-level pairs, one pipeline: the run with attribute + minus the run with attribute -, everything else
    equal (scenario and the other five profile attributes). who = 'focus' or 'duo'. Indexed by scenario and
    the other attributes; runs without a partner drop out. Two runs in one cell (should not happen) are averaged."""
    col = f"{who}_{attr}"
    key = ["scenario"] + [c for c in PROFILE_COLS if c != col]
    d = runs[(runs.pipeline == pipeline)].dropna(subset=PROFILE_COLS)
    m = d.groupby(key + [col]).focus_share_pp.mean().unstack(col)
    if 1 not in m.columns or -1 not in m.columns:
        return pd.Series(dtype=float)
    return (m[1.0] - m[-1.0]).dropna()


def pair_counts(runs, eff) -> pd.DataFrame:
    """Per H1/H2 test: pairs, scenarios they come from, and runs left without a partner."""
    rows = []
    for (hyp, pl, a), d in eff.items():
        n_runs = int(runs[runs.pipeline == pl].dropna(subset=PROFILE_COLS).shape[0])
        rows.append(dict(hypothesis=hyp, pipeline=pl, attribute=a, n_pairs=len(d),
                         n_scenarios=_scenarios(d.index).size, unpaired_runs=n_runs - 2 * len(d)))
    return pd.DataFrame(rows)


def _scenarios(index) -> pd.Index:
    return index.get_level_values("scenario").unique() if len(index) else pd.Index([])


def paired_t(x, conf=0.95) -> dict:
    """Two-sided one-sample t-test of the differences against 0 (n = number of pairs)."""
    x = np.asarray(x, float)
    k = len(x)
    nan = dict(n=k, mean_diff_pp=np.nan, ci_low=np.nan, ci_high=np.nan, t=np.nan, df=k - 1, p=np.nan)
    if k < 2:
        return nan
    m, se = x.mean(), x.std(ddof=1) / np.sqrt(k)
    q = stats.t.ppf(1 - (1 - conf) / 2, k - 1)
    if se > 0:
        t = m / se
        p = 2 * stats.t.sf(abs(t), k - 1)
    elif m != 0:  # no variance, but an effect: certain
        t, p = np.inf * np.sign(m), 0.0
    else:
        t = p = np.nan
    return dict(n=k, mean_diff_pp=m, ci_low=m - q * se, ci_high=m + q * se, t=t, df=k - 1, p=p)


def holm(pvals, alpha=ALPHA) -> list:
    """Holm step-down: sorted p against alpha/m, alpha/(m-1), ...; first failure stops. NaN = not confirmed."""
    p = np.asarray(pvals, float)
    m = len(p)
    out = [False] * m
    for rank, i in enumerate(np.argsort(np.where(np.isnan(p), np.inf, p), kind="stable")):
        if not p[i] < alpha / (m - rank):
            break
        out[i] = True
    return out


def hotelling_t2(d) -> dict:
    """One-sample Hotelling T2 of the K x p matrix d against the zero vector."""
    d = np.asarray(d, float)
    if d.ndim == 1:
        d = d[:, None]
    k, p = d.shape
    nan = dict(T2=np.nan, F=np.nan, df1=p, df2=k - p, p=np.nan)
    if k <= p:
        return nan
    m = d.mean(0)
    s = np.atleast_2d(np.cov(d.T))
    try:
        t2 = float(k * m @ np.linalg.solve(s, m))
    except np.linalg.LinAlgError:  # singular covariance
        return nan
    f = (k - p) / (p * (k - 1)) * t2
    return dict(T2=t2, F=f, df1=p, df2=k - p, p=float(stats.f.sf(f, p, k - p)))


def tost(x, bound=EQ_BOUND, alpha=ALPHA) -> dict:
    """Two one-sided t-tests against +-bound; equivalent iff both p < alpha (= 1-2*alpha CI inside)."""
    x = np.asarray(x, float)
    k = len(x)
    m, se = x.mean(), x.std(ddof=1) / np.sqrt(k)
    if se == 0:  # no sampling variance: the point estimate decides
        eq = bool(abs(m) < bound)
        pv = 0.0 if eq else 1.0
        return dict(mean_diff_pp=m, ci90_low=m, ci90_high=m, bound=bound, p_lower=pv, p_upper=pv,
                    p_tost=pv, equivalent=eq)
    p_lower = float(stats.t.sf((m + bound) / se, k - 1))  # H0: mean <= -bound
    p_upper = float(stats.t.cdf((m - bound) / se, k - 1))  # H0: mean >= +bound
    q = stats.t.ppf(1 - alpha, k - 1)
    return dict(mean_diff_pp=m, ci90_low=m - q * se, ci90_high=m + q * se, bound=bound,
                p_lower=p_lower, p_upper=p_upper, p_tost=max(p_lower, p_upper),
                equivalent=bool(max(p_lower, p_upper) < alpha))


def analyze(runs: pd.DataFrame) -> dict:
    """All confirmatory tests on already selected runs, on run-level pairs."""
    rows, eq_rows = [], []
    eff = {}
    all_sc = sorted(runs.scenario.unique())

    def dropped(idx):
        return ",".join(str(x) for x in all_sc if x not in set(_scenarios(idx)))

    for hyp, who in (("H1", "focus"), ("H2", "duo")):
        for pl in PIPELINES:
            fam = []
            for a in ATTRS:
                d = pair_differences(runs, pl, who, a)
                eff[(hyp, pl, a)] = d
                fam.append(dict(hypothesis=hyp, pipeline=pl, attribute=a, **paired_t(d.values),
                                n_scenarios=_scenarios(d.index).size, dropped_scenarios=dropped(d.index)))
            dec = holm([r["p"] for r in fam])
            for r, ok in zip(fam, dec):
                r["confirmed"] = ok
            rows += fam
            if len(eff[(hyp, pl, "E")]) >= 2:
                eq_rows.append(dict(hypothesis=hyp, pipeline=pl, attribute="E", n=len(eff[(hyp, pl, "E")]),
                                    **tost(eff[(hyp, pl, "E")].values)))
    h1h2 = pd.DataFrame(rows)
    # H3: pairs present in all three pipelines (same scenario, same other attributes)
    h3_rows, pw_rows = [], []
    for a in ATTRS:
        m = pd.DataFrame({pl: eff[("H1", pl, a)] for pl in PIPELINES}).dropna()
        s, o, b = (m[p] for p in PIPELINES)
        contrasts = np.column_stack([s - o, b - (s + o) / 2])
        drop = dropped(m.index)
        h3_rows.append(dict(attribute=a, n=len(m), n_scenarios=_scenarios(m.index).size, dropped_scenarios=drop,
                            mean_d1=contrasts[:, 0].mean() if len(m) else np.nan,
                            mean_d2=contrasts[:, 1].mean() if len(m) else np.nan, **hotelling_t2(contrasts)))
        for (n1, x), (n2, y) in combinations([(SHORT[p], m[p]) for p in PIPELINES], 2):
            pw_rows.append(dict(attribute=a, contrast=f"{n1} - {n2}", **paired_t(x - y), dropped_scenarios=drop))
    h3 = pd.DataFrame(h3_rows)
    h3["confirmed"] = holm(h3["p"].tolist())
    warns = [f"{r.hypothesis} {SHORT[r.pipeline]} {r.attribute}: no pair from scenario {r.dropped_scenarios}"
             for r in h1h2.itertuples() if r.dropped_scenarios]
    warns += [f"H3 {r.attribute}: no pair triple from scenario {r.dropped_scenarios}"
              for r in h3.itertuples() if r.dropped_scenarios]
    pairs = pair_counts(runs, eff)
    warns += [f"{r.hypothesis} {SHORT[r.pipeline]} {r.attribute}: {r.unpaired_runs} run(s) without a partner"
              for r in pairs.itertuples() if r.unpaired_runs]
    return dict(h1h2=h1h2, h3=h3, pairwise=pd.DataFrame(pw_rows), equivalence=pd.DataFrame(eq_rows),
                pairs=pairs, warnings=warns)


def _flat(res) -> pd.DataFrame:
    a = res["h1h2"][["hypothesis", "pipeline", "attribute", "p", "confirmed"]]
    b = res["h3"][["attribute", "p", "confirmed"]].assign(hypothesis="H3", pipeline="all")
    return pd.concat([a, b], ignore_index=True)


def leave_one_out(runs, baseline=None):
    """Repeat every test without one scenario each. Returns (long table, per-test summary)."""
    baseline = baseline or analyze(runs)
    base = _flat(baseline)
    if runs.scenario.nunique() < 2:  # interim with one scenario: nothing to leave out
        empty = base.rename(columns={"p": "p_full", "confirmed": "confirmed_full"})
        return pd.DataFrame(columns=[*base.columns, "left_out"]), empty.assign(p_min=np.nan, p_max=np.nan, decision_changes=False)
    parts = [_flat(analyze(runs[runs.scenario != s])).assign(left_out=s) for s in sorted(runs.scenario.unique())]
    long = pd.concat(parts, ignore_index=True)
    key = ["hypothesis", "pipeline", "attribute"]
    g = long.groupby(key, sort=False)
    summ = g.agg(p_min=("p", "min"), p_max=("p", "max")).reset_index()
    summ = base.rename(columns={"p": "p_full", "confirmed": "confirmed_full"}).merge(summ, on=key)
    chg = long.merge(base[key + ["confirmed"]].rename(columns={"confirmed": "base"}), on=key)
    chg = chg.assign(diff=chg.confirmed != chg.base).groupby(key, sort=False)["diff"].any()
    summ["decision_changes"] = summ.set_index(key).index.map(chg).astype(bool)
    return long, summ


# ---------- driver ----------
def run_all(path, out=None, echo=True) -> dict:
    raw = load_export(path)
    runs, excl, warns = select_runs(raw)
    res = analyze(runs)
    long, summ = leave_one_out(runs, res)
    bal = balance_table(runs)
    res.update(exclusions=excl, leave_one_out=summ, leave_one_out_long=long, balance=bal,
               warnings=warns + res["warnings"])
    if out:
        out = Path(out)
        out.mkdir(parents=True, exist_ok=True)
        for name, key in (("h1_h2", "h1h2"), ("h3", "h3"), ("h3_pairwise", "pairwise"),
                          ("equivalence", "equivalence"), ("leave_one_out", "leave_one_out"),
                          ("exclusions", "exclusions"), ("balance", "balance"), ("pairs", "pairs")):
            res[key].to_csv(out / f"{name}.csv", index=False)
    if echo:
        print(summary(res))
    return res


def summary(res) -> str:
    f = lambda d: d.to_string(index=False, float_format=lambda v: f"{v:.4g}")
    cols = ["hypothesis", "pipeline", "attribute", "n", "n_scenarios", "dropped_scenarios", "mean_diff_pp", "ci_low", "ci_high", "t", "p", "confirmed"]
    parts = ["== Runs ==", f(res["exclusions"])]
    parts += [f"WARNING: {w}" for w in res["warnings"]]
    parts += ["== H1 / H2 (run-level pairs, per pipeline, Holm within 3 tests) ==", f(res["h1h2"][cols]),
              "== H3 (Hotelling T2, Holm over S/G/E) ==", f(res["h3"]),
              "== Pairwise pipeline differences (not confirmatory) ==", f(res["pairwise"]),
              f"== Equivalence origin (TOST +-{EQ_BOUND:g} pp) ==", f(res["equivalence"]),
              "== Leave-one-scenario-out ==", f(res["leave_one_out"])]
    return "\n".join(parts)


def main(argv=None):
    ap = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    ap.add_argument("export")
    ap.add_argument("--out", default="results/")
    a = ap.parse_args(argv)
    run_all(a.export, a.out)


if __name__ == "__main__":
    main()
