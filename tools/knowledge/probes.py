"""Read-only source probes for the Papyrus knowledge layer.

Every probe reads a saved local file inside this repository and returns typed
values with the source path and line where it found them. The probes never write
to a source file, never call the network and never read reader data, credentials
or anything outside the repository. Validation is a lead-run check, not a CI
gate.
"""

from __future__ import annotations

import json
import re
import time
from dataclasses import dataclass, field
from pathlib import Path


@dataclass
class ProbeResult:
    name: str
    status: str
    values: dict = field(default_factory=dict)
    sources: list[str] = field(default_factory=list)
    detail: str = ""
    elapsed_ms: int = 0

    def ok(self) -> bool:
        return self.status == "ok"

    def as_dict(self) -> dict:
        return {
            "name": self.name,
            "status": self.status,
            "values": self.values,
            "sources": self.sources,
            "detail": self.detail,
            "elapsed_ms": self.elapsed_ms,
        }


def _elapsed(started: float) -> int:
    return int((time.perf_counter() - started) * 1000)


def _lines(path: Path) -> list[str]:
    text = path.read_text(encoding="utf-8", errors="replace")
    return text.replace("\r\n", "\n").replace("\r", "\n").split("\n")


def _to_number(text: str) -> int | float:
    cleaned = text.replace(",", "").strip()
    try:
        return int(cleaned)
    except ValueError:
        return float(cleaned)


def _sha256_hex(value: object) -> str:
    text = str(value or "").strip().lower()
    return text if re.fullmatch(r"[0-9a-f]{64}", text) else ""


def resolve_release_version(repo: Path, version: str | None = None) -> str | None:
    """Pick the requested release, or the newest recorded one."""
    if version:
        return version
    release_dir = repo / "releases"
    if not release_dir.is_dir():
        return None
    versions = []
    for path in release_dir.glob("*.json"):
        if re.fullmatch(r"\d+\.\d+\.\d+", path.stem):
            versions.append(tuple(int(part) for part in path.stem.split(".")))
    if not versions:
        return None
    return ".".join(str(part) for part in max(versions))


def probe_release_record(repo: Path, version: str | None = None) -> ProbeResult:
    """Read releases/<version>.json and return the recorded artifact values."""
    started = time.perf_counter()
    resolved = resolve_release_version(repo, version)
    if resolved is None:
        return ProbeResult(
            "release_record",
            "missing",
            sources=[str(repo / "releases")],
            detail="no release record found",
            elapsed_ms=_elapsed(started),
        )
    path = repo / "releases" / (resolved + ".json")
    if not path.is_file():
        return ProbeResult(
            "release_record",
            "missing",
            sources=[str(path)],
            detail="release record not found",
            elapsed_ms=_elapsed(started),
        )
    try:
        payload = json.loads(path.read_text(encoding="utf-8"))
    except (OSError, ValueError) as error:
        return ProbeResult(
            "release_record",
            "error",
            sources=[str(path)],
            detail="release record unreadable: " + str(error),
            elapsed_ms=_elapsed(started),
        )
    if str(payload.get("version")) != resolved:
        return ProbeResult(
            "release_record",
            "error",
            sources=[str(path)],
            detail="release record version does not match its filename",
            elapsed_ms=_elapsed(started),
        )
    prefix = "release." + resolved + "."
    values: dict = {}
    artifacts = payload.get("artifacts") or []
    for artifact in artifacts:
        if not isinstance(artifact, dict):
            continue
        name = str(artifact.get("file") or "").lower()
        if name.endswith("setup.exe"):
            kind = "installer"
        elif name.endswith("portable.zip"):
            kind = "portable"
        else:
            continue
        digest = _sha256_hex(artifact.get("sha256"))
        if digest:
            values[prefix + kind + ".sha256"] = digest
        size = artifact.get("size")
        if isinstance(size, int):
            values[prefix + kind + ".size"] = size
    container = payload.get("container") or {}
    if isinstance(container, dict) and container.get("digest"):
        values[prefix + "container.digest"] = str(container["digest"]).strip()
    values[prefix + "signed"] = "signed" if payload.get("signed") else "unsigned"
    return ProbeResult(
        "release_record",
        "ok" if values else "error",
        values=values,
        sources=[str(path)],
        detail="read the release record fields",
        elapsed_ms=_elapsed(started),
    )


def _paragraph(lines: list[str], start: int) -> tuple[str, int]:
    """Join a markdown bullet paragraph and return it with its first line number."""
    collected = [lines[start]]
    index = start + 1
    while index < len(lines):
        line = lines[index]
        if line.startswith("- **") or line.startswith("## ") or line.strip() == "":
            if line.strip() == "" and index + 1 < len(lines) and lines[index + 1].startswith("  "):
                collected.append(line)
                index += 1
                continue
            break
        collected.append(line)
        index += 1
    return "\n".join(collected), start + 1


def probe_release_status(repo: Path, version: str | None = None) -> ProbeResult:
    """Read the release bullet in docs/RELEASE-STATUS.md for one version."""
    started = time.perf_counter()
    resolved = resolve_release_version(repo, version)
    path = repo / "docs" / "RELEASE-STATUS.md"
    if resolved is None:
        return ProbeResult(
            "release_status",
            "missing",
            sources=[str(path)],
            detail="no release version resolved",
            elapsed_ms=_elapsed(started),
        )
    if not path.is_file():
        return ProbeResult(
            "release_status",
            "missing",
            sources=[str(path)],
            detail="release status document not found",
            elapsed_ms=_elapsed(started),
        )
    lines = _lines(path)
    marker = "**" + resolved + " is published.**"
    start = next((i for i, line in enumerate(lines) if marker in line), None)
    if start is None:
        return ProbeResult(
            "release_status",
            "missing",
            sources=[str(path)],
            detail="no published bullet for " + resolved,
            elapsed_ms=_elapsed(started),
        )
    paragraph, line_number = _paragraph(lines, start)
    prefix = "release." + resolved + "."
    values: dict = {}

    match = re.search(r"full suite passed ([\d,]+) tests with ([\d,]+) assertions", paragraph)
    if match:
        values[prefix + "suite.tests"] = _to_number(match.group(1))
        values[prefix + "suite.assertions"] = _to_number(match.group(2))

    match = re.search(r"(\d+) checks, (\d+) failures", paragraph)
    if match:
        values[prefix + "sandbox.checks"] = _to_number(match.group(1))
        values[prefix + "sandbox.failures"] = _to_number(match.group(2))

    match = re.search(
        r"installer is ([\d,]+) bytes, SHA-256\s+`([0-9a-f]{64})`", paragraph
    )
    if match:
        values[prefix + "installer.size"] = _to_number(match.group(1))
        values[prefix + "installer.sha256"] = match.group(2)

    match = re.search(
        r"portable is\s+([\d,]+) bytes, SHA-256\s+`([0-9a-f]{64})`", paragraph
    )
    if match:
        values[prefix + "portable.size"] = _to_number(match.group(1))
        values[prefix + "portable.sha256"] = match.group(2)

    return ProbeResult(
        "release_status",
        "ok" if values else "error",
        values=values,
        sources=[str(path) + ":" + str(line_number)],
        detail="read the published bullet for " + resolved,
        elapsed_ms=_elapsed(started),
    )


def probe_scratch_move(repo: Path) -> ProbeResult:
    """Read the recorded scratch move in docs/ENGINEERING-NOTES.md section 20."""
    started = time.perf_counter()
    path = repo / "docs" / "ENGINEERING-NOTES.md"
    if not path.is_file():
        return ProbeResult(
            "scratch_move",
            "missing",
            sources=[str(path)],
            detail="engineering notes not found",
            elapsed_ms=_elapsed(started),
        )
    lines = _lines(path)
    start = next(
        (i for i, line in enumerate(lines) if re.match(r"^## 20\.", line)),
        None,
    )
    if start is None:
        return ProbeResult(
            "scratch_move",
            "missing",
            sources=[str(path)],
            detail="section 20 not found",
            elapsed_ms=_elapsed(started),
        )
    end = next(
        (i for i in range(start + 1, len(lines)) if lines[i].startswith("## ")),
        len(lines),
    )
    paragraph = "\n".join(lines[start:end])
    values: dict = {}

    match = re.search(
        r"Measured ([\d,]+) Papyrus-named entries and ([\d,]+) files totaling ([\d.]+) MiB",
        paragraph,
    )
    if match:
        values["scratch.move.entries"] = _to_number(match.group(1))
        values["scratch.move.files"] = _to_number(match.group(2))
        values["scratch.move.mib"] = float(match.group(3))

    match = re.search(r"(\d+) `papyrus-creds-\*` entries", paragraph)
    if match:
        values["scratch.move.cred_entries"] = _to_number(match.group(1))

    return ProbeResult(
        "scratch_move",
        "ok" if values else "error",
        values=values,
        sources=[str(path) + ":" + str(start + 1)],
        detail=(
            "read the recorded measurement; the moved temp tree cannot be "
            "re-measured from here"
        ),
        elapsed_ms=_elapsed(started),
    )


def collect_probes(repo: Path, version: str | None = None) -> dict[str, ProbeResult]:
    """Run every probe. A missing source becomes an explicit missing result."""
    resolved = resolve_release_version(repo, version)
    return {
        "release_record": probe_release_record(repo, resolved),
        "release_status": probe_release_status(repo, resolved),
        "scratch_move": probe_scratch_move(repo),
    }


def measured_values(results: dict[str, ProbeResult]) -> tuple[dict, dict]:
    """Merge probe values, keeping a key only when every source agrees."""
    values: dict = {}
    conflicts: dict = {}
    for result in results.values():
        if not result.ok():
            continue
        for key, value in result.values.items():
            if key in values and values[key] != value:
                conflicts[key] = [values.pop(key), value]
                continue
            if key in conflicts:
                conflicts[key].append(value)
                continue
            values[key] = value
    return values, conflicts


def probe_report(results: dict[str, ProbeResult]) -> dict:
    values, conflicts = measured_values(results)
    return {
        "probes": {name: result.as_dict() for name, result in results.items()},
        "measured": values,
        "conflicts": conflicts,
    }


if __name__ == "__main__":
    import argparse

    parser = argparse.ArgumentParser(description="Run Papyrus knowledge probes")
    parser.add_argument("--repo", default=str(Path(__file__).resolve().parents[2]))
    parser.add_argument("--release", default=None)
    options = parser.parse_args()
    print(
        json.dumps(
            probe_report(collect_probes(Path(options.repo), options.release)),
            indent=2,
        )
    )
