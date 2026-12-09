"""Synthetic study export with a known effect, for the tests."""
import zipfile
from pathlib import Path

import numpy as np
import pandas as pd

MINUS = "−"
PIPES = ["ScorePipeline", "OrchestratorPipeline", "BlindQualityPipeline"]
PROFILES = [(s, g, e) for s in (1, -1) for g in (1, -1) for e in (1, -1)]


def profile_str(p, minus=MINUS):
    return "".join(f"{k}{'+' if v > 0 else minus}" for k, v in zip("SGE", p))


def make_export(k=24, reps=2, seed=0, effects=None, noise=5.0, minus=MINUS):
    """effects: {(pipeline, 'focus'|'duo', 'S'|'G'|'E'): pp difference (+ minus -)}.
    Per cell (scenario, pipeline): 8 focus profiles x reps runs, duo profile cycling so every attribute level is balanced."""
    effects = effects or {}
    rng = np.random.default_rng(seed)
    runs, parts = [], []
    n = 0
    for sc in range(1, k + 1):
        base = rng.normal(0, 2)
        for pipe in PIPES:
            for fi, f in enumerate(PROFILES):
                for rep in range(reps):
                    d = PROFILES[(fi + rep) % 8]  # balanced duo
                    share = 33.3 + base + rng.normal(0, noise)
                    for who, prof in (("focus", f), ("duo", d)):
                        for a, v in zip("SGE", prof):
                            share += effects.get((pipe, who, a), 0) * v / 2
                    share = float(np.clip(share, 1, 98))
                    n += 1
                    uid = f"r{n}"
                    runs.append({"run_uuid": uid, "pipeline": pipe, "turns_spoken": 30, "turn_budget": 30,
                                 "scenario": f"s{sc:02d}", "block": "b1", "focus profile": profile_str(f, minus),
                                 "duo profile": profile_str(d, minus), "superseded": "", "study": "x",
                                 "wave": "1", "focus seat": "1"})
                    rest = (100 - share) / 2
                    for i, (sh, foc) in enumerate([(share, "true"), (rest, "false"), (rest, "false")]):
                        parts.append({"run_uuid": uid, "expert_uuid": f"{uid}-{i}", "seat": i + 1,
                                      "turns": 10, "turn_share": sh / 100, "focus persona": foc})
    return pd.DataFrame(runs), pd.DataFrame(parts)


def write_export(runs, parts, path: Path, as_zip=False):
    path = Path(path)
    if as_zip:
        with zipfile.ZipFile(path, "w") as z:
            z.writestr("runs.csv", runs.to_csv(index=False))
            z.writestr("participants.csv", parts.to_csv(index=False))
            z.writestr("README.txt", "x")
    else:
        path.mkdir(parents=True, exist_ok=True)
        runs.to_csv(path / "runs.csv", index=False)
        parts.to_csv(path / "participants.csv", index=False)
    return path
