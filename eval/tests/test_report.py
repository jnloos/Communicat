import pytest

import report
from synth import make_export, write_export



@pytest.mark.parametrize("k", [1, 2])
def test_report_pdf(tmp_path, k):
    runs, parts = make_export(k=k, seed=1, effects={("ScorePipeline", "focus", "S"): 10.0})
    export = write_export(runs, parts, tmp_path / "export")
    out = tmp_path / "r.pdf"
    report.main([str(export), "--out", str(out)])
    data = out.read_bytes()
    assert data.startswith(b"%PDF")
    assert report.build(export, tmp_path / "r2.pdf") == 6


def test_report_zip(tmp_path):
    runs, parts = make_export(k=2, seed=2)
    z = write_export(runs, parts, tmp_path / "e.zip", as_zip=True)
    assert report.build(z, tmp_path / "z.pdf") == 6
