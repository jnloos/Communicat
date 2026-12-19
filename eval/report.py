#!/usr/bin/env python3
"""Overview PDF (one page per hypothesis) from a study export, built on confirmatory.run_all.

Usage: python3 report.py <export.zip|folder> [--out report.pdf]
"""
import argparse
import textwrap
from datetime import datetime
from pathlib import Path

import matplotlib

matplotlib.use("Agg")
import matplotlib.pyplot as plt  # noqa: E402
import numpy as np  # noqa: E402
import pandas as pd  # noqa: E402
from matplotlib.backends.backend_pdf import PdfPages  # noqa: E402

import confirmatory  # noqa: E402

ACCENT, GREY = "#2b6cb0", "#8a8f98"
A4 = (8.27, 11.69)


def num(v, nd=3) -> str:
    """3 significant digits, '-' for NaN."""
    return "–" if pd.isna(v) else f"{v:.{nd}g}"


def pval(v) -> str:
    return "–" if pd.isna(v) else ("<0.001" if v < 0.001 else f"{v:.3f}")


def flag(v) -> str:
    return "ja" if bool(v) else "nein"


def page(title, subtitle=""):
    fig = plt.figure(figsize=A4)
    fig.text(0.08, 0.95, title, fontsize=16, weight="bold")
    if subtitle:
        fig.text(0.08, 0.925, subtitle, fontsize=9, color=GREY)
    return fig


def forest(ax, labels, mean, lo, hi, filled, xlabel="Differenz in Prozentpunkten", band=None):
    """Horizontal CI bars; hollow marker when not filled; NaN rows get no bar."""
    y = np.arange(len(labels))[::-1]
    if band:
        ax.axvspan(-band, band, color=ACCENT, alpha=0.08)
    for yi, m, l, h, f in zip(y, mean, lo, hi, filled):
        if pd.isna(l) or pd.isna(h):
            continue
        col = ACCENT if f else GREY
        ax.plot([l, h], [yi, yi], color=col, lw=1.8)
        ax.plot(m, yi, "o", color=col, mfc=col if f else "white", ms=7, zorder=3)
    ax.axvline(0, color="black", lw=0.8)
    ax.set_yticks(y, labels, fontsize=8)
    ax.set_xlabel(xlabel, fontsize=9)
    ax.set_ylim(-0.7, len(labels) - 0.3)
    ax.grid(axis="x", alpha=0.3)


def table(fig, rect, header, rows, fontsize=8):
    ax = fig.add_axes(rect)
    ax.axis("off")
    if not rows:
        ax.text(0, 1, "keine Daten", va="top", fontsize=9)
        return
    t = ax.table(cellText=rows, colLabels=header, loc="upper center", cellLoc="center")
    t.auto_set_font_size(False)
    t.set_fontsize(fontsize)
    t.scale(1, 1.3)
    for (r, _), cell in t.get_celld().items():
        cell.set_edgecolor("#d0d4da")
        if r == 0:
            cell.set_facecolor("#edf2f7")
            cell.set_text_props(weight="bold")


def ci_str(lo, hi) -> str:
    return "–" if pd.isna(lo) or pd.isna(hi) else f"[{num(lo)}; {num(hi)}]"


def cover(res, name, total, kept):
    fig = page("Zwischenstand Studie", f"erstellt {datetime.now():%Y-%m-%d %H:%M}")
    pairs = res["pairs"]
    scen = res.get("scenarios", [])
    lines = [f"Export: {name}", f"Läufe: {kept} behalten von {total} gesamt",
             f"Szenarien: {', '.join(map(str, scen)) or '–'} ({len(scen)})",
             "Paare je Test (min / median / max): "
             + (f"{pairs.n_pairs.min()} / {pairs.n_pairs.median():g} / {pairs.n_pairs.max()}" if len(pairs) else "–"),
             "", f"Warnungen ({len(res['warnings'])}):"]
    warn = [l for w in res["warnings"] for l in textwrap.wrap("- " + w, 95, subsequent_indent="  ")]
    lines += warn[:25] + ([f"… {len(warn) - 25} more"] if len(warn) > 25 else []) or ["(keine)"]
    fig.text(0.08, 0.89, "\n".join(lines), va="top", fontsize=9, family="monospace", linespacing=1.5)
    return fig


def effect_page(res, hyp, title):
    d = res["h1h2"].query("hypothesis == @hyp").reset_index(drop=True)
    fig = page(title, "Mittlere Differenz (+ minus −) mit 95%-KI; gefüllt = bestätigt (Holm), hohl = nicht bestätigt")
    ax = fig.add_axes([0.25, 0.58, 0.68, 0.32])
    labels = [f"{confirmatory.SHORT[r.pipeline]} {r.attribute}" for r in d.itertuples()]
    forest(ax, labels, d.mean_diff_pp, d.ci_low, d.ci_high, d.confirmed)
    rows = [[confirmatory.SHORT[r.pipeline], r.attribute, r.n, r.n_scenarios, num(r.mean_diff_pp),
             ci_str(r.ci_low, r.ci_high), num(r.t), pval(r.p), flag(r.confirmed)] for r in d.itertuples()]
    table(fig, [0.06, 0.08, 0.88, 0.42], ["Pipeline", "Attr.", "n Paare", "n Szen.", "Diff. pp", "95%-KI", "t", "p", "bestätigt"], rows)
    return fig


def h3_page(res):
    h3, pw = res["h3"], res["pairwise"]
    fig = page("H3: Unterschiede zwischen Pipelines", "d1 = Score−Orch., d2 = Blind−Ø(Score,Orch.); Hotelling-T2, Holm über S/G/E; unten paarweise (explorativ)")
    rows = [[r.attribute, r.n, num(r.mean_d1), num(r.mean_d2), num(r.F), r.df1, r.df2, pval(r.p), flag(r.confirmed)]
            for r in h3.itertuples()]
    table(fig, [0.06, 0.76, 0.88, 0.14], ["Attr.", "n", "Ø d1", "Ø d2", "F", "df1", "df2", "p", "bestätigt"], rows)
    ax = fig.add_axes([0.25, 0.1, 0.68, 0.55])
    labels = [f"{r.contrast} {r.attribute}" for r in pw.itertuples()]
    forest(ax, labels, pw.mean_diff_pp, pw.ci_low, pw.ci_high, pw.get("p", pd.Series(dtype=float)) < 0.05)
    ax.set_title("Paarweise Differenzen (gefüllt = p < 0.05, nicht korrigiert)", fontsize=9)
    return fig


def equivalence_page(res):
    eq = res["equivalence"]
    bound = float(eq.bound.iloc[0]) if len(eq) else confirmatory.EQ_BOUND
    fig = page(f"Äquivalenz Ursprung (TOST ±{bound:g} pp)", "Attribut E; 90%-KI; schattiert = Äquivalenzbereich; gefüllt = äquivalent")
    ax = fig.add_axes([0.25, 0.58, 0.68, 0.3])
    labels = [f"{r.hypothesis} {confirmatory.SHORT[r.pipeline]}" for r in eq.itertuples()]
    forest(ax, labels, eq.get("mean_diff_pp", []), eq.get("ci90_low", []), eq.get("ci90_high", []),
           eq.get("equivalent", []), band=bound)
    rows = [[r.hypothesis, confirmatory.SHORT[r.pipeline], r.n, num(r.mean_diff_pp), ci_str(r.ci90_low, r.ci90_high),
             pval(r.p_tost), flag(r.equivalent)] for r in eq.itertuples()]
    table(fig, [0.06, 0.08, 0.88, 0.42], ["Hypothese", "Pipeline", "n Paare", "Diff. pp", "90%-KI", "p TOST", "äquivalent"], rows)
    return fig


def loo_page(res, n_scen):
    loo = res["leave_one_out"]
    fig = page("Leave-one-scenario-out", "Jeder Test ohne je ein Szenario; Entscheidung = bestätigt ja/nein")
    if n_scen < 2:
        fig.text(0.08, 0.88, "erst ab 2 Szenarien", fontsize=12)
        return fig
    rows = [[r.hypothesis, confirmatory.SHORT.get(r.pipeline, r.pipeline), r.attribute, pval(r.p_full), pval(r.p_min),
             pval(r.p_max), flag(r.decision_changes)] for r in loo.itertuples()]
    table(fig, [0.06, 0.08, 0.88, 0.8], ["Hypothese", "Pipeline", "Attr.", "p voll", "p min", "p max", "Entscheidung ändert sich"], rows)
    return fig


def build(path, out) -> int:
    res = confirmatory.run_all(path, out=None, echo=False)
    exc = res["exclusions"].set_index("reason").n
    raw = confirmatory.load_export(path)
    res["scenarios"] = sorted(raw["scenario"].unique())
    n_scen = len(res["scenarios"])
    figs = [cover(res, Path(path).name, int(exc["total runs"]), int(exc["kept"])),
            effect_page(res, "H1", "H1: Effekt des Fokus-Attributs"), effect_page(res, "H2", "H2: Effekt des Duo-Attributs"),
            h3_page(res), equivalence_page(res), loo_page(res, n_scen)]
    with PdfPages(out) as pdf:
        for f in figs:
            pdf.savefig(f)
            plt.close(f)
        return pdf.get_pagecount()


def main(argv=None):
    ap = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    ap.add_argument("export")
    ap.add_argument("--out", default="report.pdf")
    a = ap.parse_args(argv)
    print(f"{a.out}: {build(a.export, a.out)} pages")


if __name__ == "__main__":
    main()
