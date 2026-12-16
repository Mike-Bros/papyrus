#!/usr/bin/env python3
"""Papyrus knowledge layer.

A local, append-only evidence store, a typed claim graph and keyword plus graph
retrieval that sit beside the Obsidian vault. Standard library only.

The repository and the source files stay authoritative. This tool never edits
the vault, never edits a source file, never uploads content, never downloads a
model and never reads reader data or credentials.
"""

from __future__ import annotations

import argparse
import hashlib
import importlib.util
import json
import os
import re
import shutil
import sqlite3
import subprocess
import sys
from datetime import datetime, timezone
from pathlib import Path
from typing import Iterable

sys.path.insert(0, str(Path(__file__).resolve().parent))
import probes  # noqa: E402


SCHEMA_VERSION = "1"
REPO_ROOT = Path(__file__).resolve().parents[2]
DEFAULT_DB = REPO_ROOT / ".knowledge" / "knowledge.db"
DEFAULT_VAULT_ROOT = Path(
    os.environ.get("PAPYRUS_VAULT_ROOT", r"D:\Data\OBSD\OpenChamber\OpenChamber")
)
DEFAULT_PROJECT_FOLDER = "PHP Papyrus"
SLICE_DIR = REPO_ROOT / "knowledge" / "slices"
ROOT_DOCS = ("README.md", "ROADMAP.md", "VERSION")
PILOT_PREFIXES = ("release.", "scratch.")

RELATIONS = ("proves", "contradicts", "supersedes", "named_by")
STOPWORDS = {
    "the", "and", "for", "with", "from", "that", "this", "what", "which",
    "how", "are", "was", "were", "does", "did", "into", "over", "under",
    "about", "than", "then", "there", "their", "they", "you", "your", "its",
    "has", "have", "had", "not", "but", "all", "any", "can", "will", "would",
    "should", "could", "out", "per", "via", "use", "used", "using", "one",
    "two", "three", "four", "five", "six", "seven", "eight", "nine", "ten",
}

SCHEMA_SQL = """
PRAGMA foreign_keys = ON;

CREATE TABLE IF NOT EXISTS meta (
  key TEXT PRIMARY KEY,
  value TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS evidence (
  id INTEGER PRIMARY KEY,
  sha256 TEXT NOT NULL UNIQUE,
  kind TEXT NOT NULL,
  source_path TEXT NOT NULL,
  source_rel TEXT NOT NULL,
  title TEXT NOT NULL DEFAULT '',
  content TEXT NOT NULL,
  byte_size INTEGER NOT NULL,
  line_count INTEGER NOT NULL,
  collected_at TEXT NOT NULL,
  source_mtime TEXT,
  commit_sha TEXT,
  supersedes_evidence_id INTEGER REFERENCES evidence(id),
  superseded_by INTEGER REFERENCES evidence(id),
  status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'superseded')),
  meta_json TEXT NOT NULL DEFAULT '{}'
);
CREATE INDEX IF NOT EXISTS evidence_source ON evidence(source_path, status);
CREATE INDEX IF NOT EXISTS evidence_kind ON evidence(kind, status);

DROP TRIGGER IF EXISTS evidence_content_immutable;
CREATE TRIGGER evidence_content_immutable
BEFORE UPDATE OF sha256, kind, source_path, source_rel, title, content, byte_size,
  line_count, collected_at, source_mtime, commit_sha, meta_json
ON evidence
BEGIN
  SELECT RAISE(ABORT, 'evidence content is immutable');
END;

CREATE TRIGGER IF NOT EXISTS evidence_no_delete
BEFORE DELETE ON evidence
BEGIN
  SELECT RAISE(ABORT, 'evidence is append-only');
END;

CREATE TABLE IF NOT EXISTS claims (
  id INTEGER PRIMARY KEY,
  evidence_id INTEGER NOT NULL REFERENCES evidence(id),
  claim_key TEXT NOT NULL,
  subject TEXT NOT NULL,
  predicate TEXT NOT NULL,
  object_text TEXT NOT NULL,
  number REAL,
  unit TEXT NOT NULL DEFAULT '',
  confidence TEXT NOT NULL,
  source_path TEXT NOT NULL,
  source_rel TEXT NOT NULL,
  source_line INTEGER,
  quote TEXT NOT NULL,
  observed_at TEXT NOT NULL,
  commit_sha TEXT,
  extractor TEXT NOT NULL,
  created_at TEXT NOT NULL,
  supersedes_claim_id INTEGER REFERENCES claims(id),
  superseded_by INTEGER REFERENCES claims(id),
  status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'superseded'))
);
CREATE INDEX IF NOT EXISTS claims_key ON claims(claim_key, status);
CREATE INDEX IF NOT EXISTS claims_source ON claims(source_path, status);
CREATE UNIQUE INDEX IF NOT EXISTS claims_identity
  ON claims(evidence_id, claim_key, source_line, IFNULL(number, -1), unit);

DROP TRIGGER IF EXISTS claim_content_immutable;
CREATE TRIGGER claim_content_immutable
BEFORE UPDATE OF evidence_id, claim_key, subject, predicate, object_text, number,
  unit, confidence, source_path, source_rel, source_line, quote, observed_at,
  commit_sha, extractor, created_at
ON claims
BEGIN
  SELECT RAISE(ABORT, 'claim content is immutable');
END;

CREATE TRIGGER IF NOT EXISTS claim_no_delete
BEFORE DELETE ON claims
BEGIN
  SELECT RAISE(ABORT, 'claims are append-only');
END;

CREATE TABLE IF NOT EXISTS entities (
  id INTEGER PRIMARY KEY,
  type TEXT NOT NULL,
  key TEXT NOT NULL,
  label TEXT NOT NULL DEFAULT '',
  first_seen_evidence_id INTEGER,
  meta_json TEXT NOT NULL DEFAULT '{}',
  UNIQUE(type, key)
);

CREATE TABLE IF NOT EXISTS relations (
  id INTEGER PRIMARY KEY,
  src_id INTEGER NOT NULL REFERENCES entities(id),
  rel TEXT NOT NULL CHECK (rel IN ('proves', 'contradicts', 'supersedes', 'named_by')),
  dst_id INTEGER NOT NULL REFERENCES entities(id),
  evidence_id INTEGER,
  claim_id INTEGER,
  created_at TEXT NOT NULL,
  meta_json TEXT NOT NULL DEFAULT '{}'
);
CREATE UNIQUE INDEX IF NOT EXISTS relation_identity
  ON relations(src_id, rel, dst_id, IFNULL(evidence_id, -1), IFNULL(claim_id, -1));
CREATE INDEX IF NOT EXISTS relation_src ON relations(src_id, rel);
CREATE INDEX IF NOT EXISTS relation_dst ON relations(dst_id, rel);

CREATE TABLE IF NOT EXISTS validations (
  id INTEGER PRIMARY KEY,
  claim_id INTEGER REFERENCES claims(id),
  probe TEXT NOT NULL,
  status TEXT NOT NULL CHECK (status IN ('match', 'mismatch', 'unverifiable')),
  expected TEXT,
  observed TEXT,
  delta TEXT,
  source_kind TEXT,
  detail TEXT NOT NULL,
  measured_at TEXT NOT NULL,
  run_id TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS validation_claim ON validations(claim_id, id);
CREATE INDEX IF NOT EXISTS validation_run ON validations(run_id);
"""


# ---------------------------------------------------------------------------
# Small helpers.
# ---------------------------------------------------------------------------

def utc_now() -> str:
    return datetime.now(timezone.utc).replace(microsecond=0).isoformat()


def sha256_bytes(data: bytes) -> str:
    return hashlib.sha256(data).hexdigest()


def sha256_text(text: str) -> str:
    return sha256_bytes(text.encode("utf-8"))


def slug(value: str) -> str:
    value = value.lower().strip()
    value = re.sub(r"[^a-z0-9]+", "-", value)
    return value.strip("-") or "item"


def as_one_line(value: str, name: str) -> str:
    if "\n" in value or "\r" in value:
        raise SystemExit(name + " must be a single line")
    return value


def format_number(value) -> str:
    if value is None:
        return ""
    if isinstance(value, bool):
        return "true" if value else "false"
    if isinstance(value, float) and value.is_integer():
        value = int(value)
    if isinstance(value, int):
        return f"{value:,}"
    return str(value)


def _git(repo: Path, *args: str) -> str | None:
    try:
        completed = subprocess.run(
            ["git", "-C", str(repo), *args],
            capture_output=True,
            text=True,
            encoding="utf-8",
            errors="replace",
            timeout=20,
        )
    except (OSError, subprocess.TimeoutExpired):
        return None
    if completed.returncode != 0:
        return None
    return completed.stdout.strip()


def git_commit(repo: Path, relative_path: str) -> str | None:
    value = _git(repo, "log", "-1", "--format=%H", "--", relative_path)
    if value and re.fullmatch(r"[0-9a-f]{40}", value):
        return value
    return None


def git_dirty(repo: Path, relative_path: str) -> bool:
    value = _git(repo, "status", "--porcelain", "--", relative_path)
    return bool(value)


def parse_frontmatter(text: str) -> tuple[dict, int]:
    """Return simple frontmatter fields and the offset where the body starts."""
    if not text.startswith("---"):
        return {}, 0
    end = text.find("\n---", 3)
    if end < 0:
        return {}, 0
    header = text[3:end]
    meta: dict = {}
    for line in header.splitlines():
        match = re.match(r"^([A-Za-z_][\w-]*):\s*(.*)$", line)
        if not match:
            continue
        key, raw = match.group(1), match.group(2).strip()
        if raw.startswith("[") and raw.endswith("]"):
            meta[key] = [
                part.strip().strip('"').strip("'")
                for part in raw[1:-1].split(",")
                if part.strip()
            ]
        else:
            if len(raw) >= 2 and raw[0] == raw[-1] and raw[0] in ("'", '"'):
                raw = raw[1:-1]
            meta[key] = raw
    return meta, end + 4


def note_identity(meta: dict, path: Path) -> tuple[str, str]:
    title = str(meta.get("title") or path.stem)
    note_id = str(meta.get("id") or slug(path.stem))
    return note_id, title


def read_text(path: Path) -> str:
    data = path.read_bytes()
    if data.startswith(b"\xef\xbb\xbf"):
        data = data[3:]
    return data.decode("utf-8", errors="replace")


# ---------------------------------------------------------------------------
# Store.
# ---------------------------------------------------------------------------

def connect(db_path: Path) -> sqlite3.Connection:
    db_path.parent.mkdir(parents=True, exist_ok=True)
    conn = sqlite3.connect(str(db_path))
    conn.row_factory = sqlite3.Row
    conn.execute("PRAGMA foreign_keys = ON")
    conn.execute("PRAGMA journal_mode = WAL")
    ensure_schema(conn)
    return conn


def ensure_schema(conn: sqlite3.Connection) -> bool:
    conn.executescript(SCHEMA_SQL)
    fts = True
    try:
        conn.execute(
            "CREATE VIRTUAL TABLE IF NOT EXISTS evidence_fts "
            "USING fts5(evidence_id UNINDEXED, title, body, tokenize='unicode61')"
        )
    except sqlite3.OperationalError:
        fts = False
    conn.execute(
        "INSERT INTO meta(key, value) VALUES('schema_version', ?) "
        "ON CONFLICT(key) DO UPDATE SET value=excluded.value",
        (SCHEMA_VERSION,),
    )
    conn.commit()
    return fts


def has_fts(conn: sqlite3.Connection) -> bool:
    row = conn.execute(
        "SELECT 1 FROM sqlite_master WHERE type='table' AND name='evidence_fts'"
    ).fetchone()
    return bool(row)


def evidence_by_hash(conn: sqlite3.Connection, digest: str) -> sqlite3.Row | None:
    return conn.execute("SELECT * FROM evidence WHERE sha256 = ?", (digest,)).fetchone()


def active_evidence_for_path(conn: sqlite3.Connection, source_path: str) -> sqlite3.Row | None:
    return conn.execute(
        "SELECT * FROM evidence WHERE source_path = ? AND status = 'active' "
        "ORDER BY id DESC LIMIT 1",
        (source_path,),
    ).fetchone()


def insert_evidence(
    conn: sqlite3.Connection,
    *,
    digest: str,
    kind: str,
    source_path: Path,
    source_rel: str,
    title: str,
    content: str,
    byte_size: int,
    source_mtime: str | None,
    commit_sha: str | None,
    supersedes_id: int | None,
    meta: dict,
) -> int:
    collected = utc_now()
    cursor = conn.execute(
        """
        INSERT INTO evidence(
          sha256, kind, source_path, source_rel, title, content, byte_size,
          line_count, collected_at, source_mtime, commit_sha,
          supersedes_evidence_id, meta_json
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        """,
        (
            digest,
            kind,
            str(source_path),
            source_rel,
            title,
            content,
            byte_size,
            content.count("\n") + 1,
            collected,
            source_mtime,
            commit_sha,
            supersedes_id,
            json.dumps(meta, sort_keys=True),
        ),
    )
    return int(cursor.lastrowid)


def store_fts(conn: sqlite3.Connection, evidence_id: int, title: str, body: str) -> None:
    if not has_fts(conn):
        return
    conn.execute(
        "INSERT INTO evidence_fts(evidence_id, title, body) VALUES (?, ?, ?)",
        (evidence_id, title, body),
    )


def insert_claim(conn: sqlite3.Connection, evidence: sqlite3.Row, claim: dict) -> tuple[int, bool]:
    created = utc_now()
    cursor = conn.execute(
        """
        INSERT OR IGNORE INTO claims(
          evidence_id, claim_key, subject, predicate, object_text, number, unit,
          confidence, source_path, source_rel, source_line, quote, observed_at,
          commit_sha, extractor, created_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        """,
        (
            int(evidence["id"]),
            claim["claim_key"],
            claim["subject"],
            claim["predicate"],
            claim["object_text"],
            claim.get("number"),
            claim.get("unit", ""),
            claim["confidence"],
            evidence["source_path"],
            evidence["source_rel"],
            claim.get("source_line"),
            claim["quote"],
            evidence["collected_at"],
            evidence["commit_sha"],
            claim["extractor"],
            created,
        ),
    )
    inserted = cursor.rowcount > 0
    row = conn.execute(
        "SELECT id FROM claims WHERE evidence_id = ? AND claim_key = ? "
        "AND source_line IS ? AND IFNULL(number, -1) = IFNULL(?, -1) AND unit = ? "
        "ORDER BY id DESC LIMIT 1",
        (
            int(evidence["id"]),
            claim["claim_key"],
            claim.get("source_line"),
            claim.get("number"),
            claim.get("unit", ""),
        ),
    ).fetchone()
    return (int(row["id"]) if row else 0), inserted


def mark_old_claims_superseded(conn: sqlite3.Connection, old_evidence_id: int) -> int:
    old_claims = conn.execute(
        "SELECT * FROM claims WHERE evidence_id = ? AND status = 'active'", (old_evidence_id,)
    ).fetchall()
    count = 0
    for old in old_claims:
        new = conn.execute(
            "SELECT id FROM claims WHERE evidence_id != ? AND claim_key = ? "
            "AND unit = ? AND status = 'active' "
            "ORDER BY CASE WHEN IFNULL(number, -1) = IFNULL(?, -1) THEN 0 ELSE 1 END, id DESC "
            "LIMIT 1",
            (
                old_evidence_id,
                old["claim_key"],
                old["unit"],
                old["number"],
            ),
        ).fetchone()
        new_id = int(new["id"]) if new else None
        conn.execute(
            "UPDATE claims SET status = 'superseded', superseded_by = ? WHERE id = ?",
            (new_id, int(old["id"])),
        )
        if new_id is not None:
            conn.execute(
                "UPDATE claims SET supersedes_claim_id = ? WHERE id = ?",
                (int(old["id"]), new_id),
            )
        count += 1
    return count


# ---------------------------------------------------------------------------
# Claim extraction.
# ---------------------------------------------------------------------------

NUMBER = r"(?<![\w.])(?P<num>\d{1,3}(?:,\d{3})+(?:\.\d+)?|\d+(?:\.\d+)?)(?![\w.])"
ADJECTIVES = (
    r"(?:(?:further|more|total|active|tracked|untracked|packaged|full|distinct|"
    r"new|old|local|published|recorded)\s+)*"
)
UNIT = (
    r"(?P<unit>MiB|MB|bytes?|tests?|assertions?|checks?|failures?|files?|entries|"
    r"notes?|rows?|lines?|commits?|records?|pages?|seconds?|minutes?|ids?)\b"
)
CLAIM_RE = re.compile(NUMBER + r"\s+" + ADJECTIVES + UNIT, re.IGNORECASE)
WIKI_LINK_RE = re.compile(r"\[\[([^\[\]]+)\]\]")
COMMIT_RE = re.compile(r"\b([0-9a-f]{7,40})\b")
RELEASE_RE = re.compile(r"(?<![\d.])(\d+\.\d+\.\d+)(?!\.\d)")


def sentence_context(text: str, start: int, end: int) -> tuple[str, int, int]:
    line_start = text.rfind("\n", 0, start) + 1
    line_end = text.find("\n", end)
    if line_end < 0:
        line_end = len(text)
    return text[line_start:line_end], line_start, line_end


def classify_claim(unit: str) -> tuple[str, str, str]:
    lowered = unit.lower()
    if lowered.startswith("test"):
        return "numeric.tests", "test count", "count"
    if lowered.startswith("assertion"):
        return "numeric.assertions", "assertion count", "count"
    if lowered.startswith("check"):
        return "numeric.checks", "check count", "count"
    if lowered.startswith("failure"):
        return "numeric.failures", "failure count", "count"
    if lowered.startswith("file"):
        return "numeric.files", "file count", "count"
    if lowered.startswith("entr"):
        return "numeric.entries", "entry count", "count"
    if lowered in ("mib", "mb"):
        return "numeric.mib", "size in MiB", "size"
    if lowered.startswith("byte"):
        return "numeric.bytes", "size in bytes", "size"
    if lowered.startswith("minute") or lowered.startswith("second"):
        return "numeric.duration", "duration", "duration"
    return "numeric." + slug(unit), "numeric value", "count"


def confidence_for(text: str) -> str:
    upper = text.upper()
    if "OWNER RULE" in upper:
        return "owner-rule"
    if "PROVEN" in upper:
        return "proven"
    if "INFERRED" in upper:
        return "inferred"
    if "UNKNOWN" in upper:
        return "unknown"
    return "asserted"


def extract_numeric_claims(text: str, body_offset: int = 0) -> list[dict]:
    claims: list[dict] = []
    for match in CLAIM_RE.finditer(text):
        if match.start() < body_offset:
            continue
        raw_number = match.group("num")
        try:
            number: int | float = (
                float(raw_number.replace(",", ""))
                if "." in raw_number
                else int(raw_number.replace(",", ""))
            )
        except ValueError:
            continue
        if number > 10_000_000_000:
            continue
        unit = match.group("unit").strip()
        line_text, _line_start, _line_end = sentence_context(text, match.start(), match.end())
        if line_text.lstrip().startswith("|") and line_text.count("|") >= 3:
            continue
        prefix = text[max(0, match.start() - 180): match.start()]
        suffix = text[match.end(): min(len(text), match.end() + 180)]
        claim_key, subject, predicate = classify_claim(unit)
        source_line = text.count("\n", 0, match.start()) + 1
        quote = line_text.strip()
        if len(quote) > 500:
            quote = quote[:497] + "..."
        claims.append(
            {
                "claim_key": claim_key,
                "subject": subject,
                "predicate": predicate,
                "object_text": format_number(number),
                "number": number,
                "unit": slug(unit),
                "confidence": confidence_for(line_text + " " + prefix + " " + suffix),
                "source_line": source_line,
                "quote": quote,
                "extractor": "numeric-unit-v1",
            }
        )
    return claims


def extract_slice_claims(text: str, source_rel: str) -> list[dict]:
    try:
        payload = json.loads(text)
    except ValueError:
        return []
    records = payload.get("claims", [])
    if not isinstance(records, list):
        return []
    claims: list[dict] = []
    for record in records:
        if not isinstance(record, dict):
            continue
        key = str(record.get("key") or record.get("claim_key") or "").strip()
        if not key:
            continue
        value = record.get("value", record.get("object", ""))
        number = None
        if isinstance(value, bool):
            number = None
        elif isinstance(value, (int, float)):
            number = value
        else:
            try:
                number = int(str(value).replace(",", ""))
            except ValueError:
                try:
                    number = float(str(value).replace(",", ""))
                except ValueError:
                    number = None
        claims.append(
            {
                "claim_key": key,
                "subject": str(record.get("subject") or key),
                "predicate": str(record.get("predicate") or "count"),
                "object_text": str(record.get("object_text") or format_number(value)),
                "number": number,
                "unit": str(record.get("unit") or ""),
                "confidence": str(record.get("confidence") or "asserted"),
                "source_line": record.get("line"),
                "quote": str(record.get("quote") or json.dumps(record, sort_keys=True))[:500],
                "extractor": "slice-manifest-v1",
            }
        )
    return claims


# ---------------------------------------------------------------------------
# Ingest.
# ---------------------------------------------------------------------------

def classify_origin(path: Path, vault_folder: Path | None, repo: Path, slices: Path) -> tuple[str, str]:
    path = path.resolve()
    if vault_folder is not None:
        try:
            path.relative_to(vault_folder.resolve())
            if path.name == "index.json":
                return "vault_index", f"{vault_folder.name}/{path.name}"
            if path.name == "00 Index.md":
                return "vault_hub", f"{vault_folder.name}/{path.name}"
            return "vault_note", f"{vault_folder.name}/{path.name}"
        except ValueError:
            pass
    try:
        relative = path.relative_to(slices.resolve())
        return "slice", "knowledge/slices/" + relative.as_posix()
    except ValueError:
        pass
    try:
        relative = path.relative_to(repo.resolve())
    except ValueError:
        return "repo_file", str(path)
    if relative.parts and relative.parts[0] == "releases" and path.suffix == ".json":
        return "release_record", relative.as_posix()
    if relative.as_posix() == "VERSION":
        return "version", relative.as_posix()
    return "repo_doc", relative.as_posix()


def ingest_path(
    conn: sqlite3.Connection,
    path: Path,
    kind: str,
    source_rel: str,
    repo: Path,
) -> tuple[str, int | None]:
    data = path.read_bytes()
    digest = sha256_bytes(data)
    existing = evidence_by_hash(conn, digest)
    if existing is not None:
        return "unchanged", int(existing["id"])
    content = read_text(path)
    meta, body_offset = parse_frontmatter(content) if path.suffix.lower() == ".md" else ({}, 0)
    title = str(meta.get("title") or path.stem)
    if kind == "vault_index":
        title = "index.json"
    if kind == "slice":
        try:
            slice_payload = json.loads(content)
            title = str(slice_payload.get("title") or path.stem)
        except ValueError:
            pass
    if kind == "release_record":
        try:
            payload = json.loads(content)
            title = "Papyrus " + str(payload.get("version") or path.stem) + " release record"
        except ValueError:
            pass
    if kind == "version":
        title = "VERSION"
    commit_sha = None
    dirty = False
    if kind in ("repo_doc", "release_record", "version", "slice"):
        commit_sha = git_commit(repo, source_rel)
        dirty = git_dirty(repo, source_rel)
    old = active_evidence_for_path(conn, str(path))
    mtime = datetime.fromtimestamp(path.stat().st_mtime, timezone.utc).replace(
        microsecond=0
    ).isoformat()
    evidence_id = insert_evidence(
        conn,
        digest=digest,
        kind=kind,
        source_path=path,
        source_rel=source_rel,
        title=title,
        content=content,
        byte_size=len(data),
        source_mtime=mtime,
        commit_sha=commit_sha,
        supersedes_id=int(old["id"]) if old else None,
        meta={
            "origin": kind,
            "tags": meta.get("tags", []),
            "note_id": meta.get("id"),
            "body_offset": body_offset,
            "dirty_worktree": dirty,
        },
    )
    evidence = conn.execute("SELECT * FROM evidence WHERE id = ?", (evidence_id,)).fetchone()
    store_fts(conn, evidence_id, title, content)
    if kind == "slice":
        claims = extract_slice_claims(content, source_rel)
    elif kind == "vault_index":
        claims = []
    else:
        claims = extract_numeric_claims(content, body_offset)
    for claim in claims:
        insert_claim(conn, evidence, claim)
    if old is not None:
        conn.execute(
            "UPDATE evidence SET status = 'superseded', superseded_by = ? WHERE id = ?",
            (evidence_id, int(old["id"])),
        )
        mark_old_claims_superseded(conn, int(old["id"]))
    action = "superseded" if old else "added"
    conn.commit()
    return action, evidence_id


def ingest(
    conn: sqlite3.Connection,
    repo: Path,
    vault_root: Path | None,
    project_folder: str,
    include_vault: bool = True,
    include_repo: bool = True,
    include_slices: bool = True,
) -> dict:
    summary = {"added": 0, "unchanged": 0, "superseded": 0, "files": 0}
    tasks: list[tuple[Path, str]] = []
    vault_folder = None
    if include_vault and vault_root is not None:
        vault_folder = vault_root / project_folder
        if vault_folder.is_dir():
            for path in sorted(vault_folder.glob("*.md")):
                tasks.append((path, "vault"))
            index_path = vault_folder / "index.json"
            if index_path.is_file():
                tasks.append((index_path, "vault"))
    if include_repo:
        docs = repo / "docs"
        if docs.is_dir():
            for path in sorted(docs.glob("*.md")):
                tasks.append((path, "repo"))
        for name in ROOT_DOCS:
            path = repo / name
            if path.is_file():
                tasks.append((path, "repo"))
        release_dir = repo / "releases"
        if release_dir.is_dir():
            for path in sorted(release_dir.glob("*.json")):
                tasks.append((path, "repo"))
    if include_slices and SLICE_DIR.is_dir():
        for path in sorted(SLICE_DIR.glob("*.json")):
            tasks.append((path, "slice"))
    for path, origin in tasks:
        if origin == "slice":
            kind, source_rel = "slice", "knowledge/slices/" + path.name
        else:
            kind, source_rel = classify_origin(
                path, vault_folder if include_vault else None, repo, SLICE_DIR
            )
        action, _evidence_id = ingest_path(conn, path, kind, source_rel, repo)
        summary[action] += 1
        summary["files"] += 1
    rebuild_graph(conn, repo)
    conn.commit()
    summary["evidence_total"] = conn.execute("SELECT COUNT(*) FROM evidence").fetchone()[0]
    summary["claims_total"] = conn.execute("SELECT COUNT(*) FROM claims").fetchone()[0]
    return summary


# ---------------------------------------------------------------------------
# Graph.
# ---------------------------------------------------------------------------

def ensure_entity(
    conn: sqlite3.Connection,
    entity_type: str,
    key: str,
    label: str,
    evidence_id: int | None = None,
) -> int:
    conn.execute(
        "INSERT INTO entities(type, key, label, first_seen_evidence_id) VALUES(?, ?, ?, ?) "
        "ON CONFLICT(type, key) DO UPDATE SET label = "
        "CASE WHEN entities.label = '' THEN excluded.label ELSE entities.label END",
        (entity_type, key, label, evidence_id),
    )
    row = conn.execute(
        "SELECT id FROM entities WHERE type = ? AND key = ?", (entity_type, key)
    ).fetchone()
    return int(row["id"])


def relate(
    conn: sqlite3.Connection,
    src_id: int,
    rel: str,
    dst_id: int,
    evidence_id: int | None = None,
    claim_id: int | None = None,
    meta: dict | None = None,
) -> None:
    if rel not in RELATIONS:
        raise ValueError("unsupported relation " + rel)
    conn.execute(
        "INSERT OR IGNORE INTO relations(src_id, rel, dst_id, evidence_id, claim_id, created_at, meta_json) "
        "VALUES(?, ?, ?, ?, ?, ?, ?)",
        (
            src_id,
            rel,
            dst_id,
            evidence_id,
            claim_id,
            utc_now(),
            json.dumps(meta or {}, sort_keys=True),
        ),
    )


def topic_for_claim(claim_key: str) -> str:
    return claim_key.split(".", 1)[0] or "other"


def rebuild_graph(conn: sqlite3.Connection, repo: Path) -> None:
    conn.execute("DELETE FROM relations")
    conn.execute("DELETE FROM entities")
    notes: dict[int, dict] = {}
    note_by_title: dict[str, int] = {}
    note_by_key: dict[str, int] = {}
    evidence_rows = conn.execute(
        "SELECT * FROM evidence WHERE status = 'active' ORDER BY id"
    ).fetchall()

    # Pass 1: note entities and title map.
    for evidence in evidence_rows:
        evidence_id = int(evidence["id"])
        kind = evidence["kind"]
        meta, _ = parse_frontmatter(evidence["content"]) if kind != "vault_index" else ({}, 0)
        if kind == "vault_index":
            key = "note:index-json"
            title = "Vault index"
        else:
            note_id, title = note_identity(meta, Path(evidence["source_path"]))
            key = "note:" + note_id
        label = title or evidence["title"]
        entity_id = ensure_entity(conn, "note", key, label, evidence_id)
        notes[evidence_id] = {
            "entity": entity_id,
            "key": key,
            "title": label,
            "meta": meta,
            "kind": kind,
            "evidence": evidence,
        }
        note_by_key[key] = entity_id
        note_by_title[label.lower()] = entity_id
        note_by_title[Path(evidence["source_path"]).stem.lower()] = entity_id

    # Known titles from index.json, so wiki links resolve even before opening a note.
    for evidence in evidence_rows:
        if evidence["kind"] != "vault_index":
            continue
        try:
            entries = json.loads(evidence["content"])
        except ValueError:
            continue
        if not isinstance(entries, list):
            continue
        for entry in entries:
            if not isinstance(entry, dict):
                continue
            entry_id = str(entry.get("id") or slug(str(entry.get("title") or "note")))
            title = str(entry.get("title") or entry_id)
            target = ensure_entity(conn, "note", "note:" + entry_id, title, int(evidence["id"]))
            note_by_title.setdefault(title.lower(), target)
            note_by_key.setdefault("note:" + entry_id, target)
            hub = notes[int(evidence["id"])]["entity"]
            relate(conn, target, "named_by", hub, int(evidence["id"]))

    # Pass 2: note content.
    for evidence in evidence_rows:
        evidence_id = int(evidence["id"])
        info = notes.get(evidence_id)
        if info is None:
            continue
        note_entity = info["entity"]
        text = evidence["content"]
        meta = info["meta"]
        title = info["title"]
        body_offset = 0
        if evidence["kind"] != "vault_index":
            meta_body, body_offset = parse_frontmatter(text)
            if meta_body:
                meta = meta_body
            note_id, _ = note_identity(meta, Path(evidence["source_path"]))
            if meta.get("title"):
                note_by_title[str(meta["title"]).lower()] = note_entity
        # Commit ids cited by the note.
        front = text[:body_offset] if body_offset else ""
        for match in COMMIT_RE.finditer(front):
            value = match.group(1)
            if len(value) >= 7 and (any(ch in "abcdef" for ch in value) or len(value) == 40):
                commit_entity = ensure_entity(conn, "commit", "commit:" + value, value[:12], evidence_id)
                relate(conn, commit_entity, "named_by", note_entity, evidence_id)
        for line in text[body_offset:].splitlines():
            if "commit" not in line.lower():
                continue
            for match in COMMIT_RE.finditer(line):
                value = match.group(1)
                if len(value) >= 7 and (any(ch in "abcdef" for ch in value) or len(value) == 40):
                    commit_entity = ensure_entity(conn, "commit", "commit:" + value, value[:12], evidence_id)
                    relate(conn, commit_entity, "named_by", note_entity, evidence_id)
        # Wiki links.
        for match in WIKI_LINK_RE.finditer(text):
            target = match.group(1).split("|")[0].split("#")[0].strip()
            destination = note_by_title.get(target.lower())
            if destination is not None:
                relate(conn, destination, "named_by", note_entity, evidence_id)
        # Release versions named by the note.
        seen_releases: set[str] = set()
        for line in text[body_offset:].splitlines():
            lowered = line.lower()
            if not any(
                word in lowered
                for word in ("release", "published", "tagged", "version", "installer", "portable")
            ):
                continue
            for match in RELEASE_RE.finditer(line):
                version = match.group(1)
                if version in seen_releases:
                    continue
                seen_releases.add(version)
                release_entity = ensure_entity(
                    conn, "release", "release:" + version, version, evidence_id
                )
                relate(conn, release_entity, "named_by", note_entity, evidence_id)
        # Claims belong to this evidence.
        claim_rows = conn.execute(
            "SELECT * FROM claims WHERE evidence_id = ? AND status = 'active'", (evidence_id,)
        ).fetchall()
        for claim in claim_rows:
            claim_entity = ensure_entity(
                conn,
                "claim",
                f"claim:{claim['id']}",
                f"{claim['claim_key']} = {claim['object_text']}",
                evidence_id,
            )
            if claim["confidence"] == "unknown":
                relate(conn, note_entity, "named_by", claim_entity, evidence_id, int(claim["id"]))
            else:
                relate(conn, note_entity, "proves", claim_entity, evidence_id, int(claim["id"]))
            relate(conn, claim_entity, "named_by", note_entity, evidence_id, int(claim["id"]))
            topic = topic_for_claim(claim["claim_key"])
            topic_entity = ensure_entity(conn, "topic", "topic:" + topic, topic, evidence_id)
            relate(conn, topic_entity, "named_by", claim_entity, evidence_id, int(claim["id"]))
        if evidence["kind"] == "slice":
            try:
                payload = json.loads(text)
            except ValueError:
                payload = {}
            slice_id = str(payload.get("id") or Path(evidence["source_path"]).stem)
            session = ensure_entity(
                conn, "session", "session:" + slice_id, title, evidence_id
            )
            relate(conn, session, "named_by", note_entity, evidence_id)
            for claim in claim_rows:
                claim_entity = ensure_entity(
                    conn,
                    "claim",
                    f"claim:{claim['id']}",
                    f"{claim['claim_key']} = {claim['object_text']}",
                    evidence_id,
                )
                relate(conn, session, "proves", claim_entity, evidence_id, int(claim["id"]))

    # Claim supersession edges.
    superseded_claims = conn.execute(
        "SELECT id, superseded_by FROM claims WHERE superseded_by IS NOT NULL"
    ).fetchall()
    for claim in superseded_claims:
        old_entity = ensure_entity(conn, "claim", f"claim:{claim['id']}", f"claim {claim['id']}")
        new_entity = ensure_entity(
            conn, "claim", f"claim:{claim['superseded_by']}", f"claim {claim['superseded_by']}"
        )
        relate(conn, new_entity, "supersedes", old_entity, claim_id=int(claim["superseded_by"]))

    # Validation sessions.
    runs = conn.execute(
        "SELECT run_id, MIN(measured_at) AS measured_at FROM validations GROUP BY run_id ORDER BY run_id"
    ).fetchall()
    for run in runs:
        session = ensure_entity(
            conn,
            "session",
            "session:validation:" + run["run_id"],
            "validation " + run["measured_at"],
        )
        rows = conn.execute(
            "SELECT * FROM validations WHERE run_id = ?", (run["run_id"],)
        ).fetchall()
        for row in rows:
            if row["claim_id"] is None:
                continue
            claim_entity = ensure_entity(
                conn, "claim", f"claim:{row['claim_id']}", f"claim {row['claim_id']}"
            )
            if row["status"] == "match":
                relate(conn, session, "proves", claim_entity, claim_id=int(row["claim_id"]))
            elif row["status"] == "mismatch":
                relate(conn, session, "contradicts", claim_entity, claim_id=int(row["claim_id"]))
            else:
                relate(conn, session, "named_by", claim_entity, claim_id=int(row["claim_id"]))
    conn.commit()


# ---------------------------------------------------------------------------
# Validation.
# ---------------------------------------------------------------------------

def latest_validation(conn: sqlite3.Connection, claim_id: int) -> sqlite3.Row | None:
    return conn.execute(
        "SELECT * FROM validations WHERE claim_id = ? ORDER BY id DESC LIMIT 1", (claim_id,)
    ).fetchone()


def record_validation(
    conn: sqlite3.Connection,
    *,
    claim: sqlite3.Row,
    probe: str,
    status: str,
    expected: str,
    observed: str,
    delta: str,
    source_kind: str,
    detail: str,
    run_id: str,
) -> bool:
    last = latest_validation(conn, int(claim["id"]))
    if (
        last is not None
        and last["probe"] == probe
        and last["status"] == status
        and last["expected"] == expected
        and last["observed"] == observed
    ):
        return False
    conn.execute(
        "INSERT INTO validations(claim_id, probe, status, expected, observed, delta, "
        "source_kind, detail, measured_at, run_id) VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
        (
            int(claim["id"]),
            probe,
            status,
            expected,
            observed,
            delta,
            source_kind,
            detail,
            utc_now(),
            run_id,
        ),
    )
    return True


def _normalise(value: object) -> str:
    return str(value).strip()


def compare_claim(claim: sqlite3.Row, value: object) -> tuple[str, str, str, str]:
    """Return status, expected, observed and delta for one claim and measurement."""
    if claim["number"] is not None and isinstance(value, (int, float)) and not isinstance(value, bool):
        expected = format_number(claim["number"])
        observed = format_number(value)
        if float(value) == float(claim["number"]):
            return "match", expected, observed, "0"
        return "mismatch", expected, observed, format_number(float(value) - float(claim["number"]))
    expected = _normalise(claim["object_text"])
    observed = _normalise(value)
    if expected.lower() == observed.lower():
        return "match", expected, observed, ""
    return "mismatch", expected, observed, ""


def validate(conn: sqlite3.Connection, repo: Path, args) -> dict:
    version = getattr(args, "release", None)
    results = probes.collect_probes(repo, version)
    measured, conflicts = probes.measured_values(results)
    run_id = datetime.now(timezone.utc).strftime("%Y%m%dT%H%M%S%fZ")
    prefixes = tuple(getattr(args, "prefix", None) or PILOT_PREFIXES)
    where = " OR ".join("claim_key LIKE ?" for _ in prefixes)
    claims = conn.execute(
        "SELECT * FROM claims WHERE status = 'active' AND (" + where + ") ORDER BY claim_key, id",
        tuple(prefix + "%" for prefix in prefixes),
    ).fetchall()
    rows = []
    inserted = 0
    no_probe = []
    covered: set[str] = set()
    for claim in claims:
        key = claim["claim_key"]
        covered.add(key)
        if key in conflicts:
            status = "unverifiable"
            expected = _normalise(claim["object_text"])
            observed = ""
            delta = ""
            detail = "probe sources disagree: " + ", ".join(_normalise(v) for v in conflicts[key])
        elif key in measured:
            value = measured[key]
            status, expected, observed, delta = compare_claim(claim, value)
            detail = (
                "observed value equals the claim"
                if status == "match"
                else "observed value differs from the claim"
            )
        else:
            status = "unverifiable"
            expected = _normalise(claim["object_text"])
            observed = ""
            delta = ""
            detail = "no probe produced a value for this key; see the probe status"
            no_probe.append(key)
        if record_validation(
            conn,
            claim=claim,
            probe=key,
            status=status,
            expected=expected,
            observed=observed,
            delta=delta,
            source_kind=claim["extractor"],
            detail=detail,
            run_id=run_id,
        ):
            inserted += 1
        rows.append(
            {
                "claim_id": int(claim["id"]),
                "claim_key": key,
                "source_rel": claim["source_rel"],
                "source_line": claim["source_line"],
                "quote": claim["quote"],
                "expected": expected,
                "observed": observed,
                "delta": delta,
                "status": status,
                "detail": detail,
            }
        )
    conn.commit()
    if inserted:
        rebuild_graph(conn, repo)
    return {
        "run_id": run_id,
        "release": probes.resolve_release_version(repo, version),
        "inserted": inserted,
        "probes": probes.probe_report(results)["probes"],
        "measured": measured,
        "conflicts": conflicts,
        "claims": rows,
        "no_probe": no_probe,
        "unclaimed": sorted(key for key in measured if key not in covered),
    }


# ---------------------------------------------------------------------------
# Retrieval.
# ---------------------------------------------------------------------------

def query_tokens(text: str) -> list[str]:
    tokens = re.findall(r"[A-Za-z0-9][A-Za-z0-9_.-]*", text.lower())
    cleaned = []
    for token in tokens:
        token = token.strip(".-_")
        if len(token) < 2 or token in STOPWORDS:
            continue
        cleaned.append(token)
    return list(dict.fromkeys(cleaned))[:12]


def fts_query(tokens: Iterable[str]) -> str:
    quoted = []
    for token in tokens:
        safe = token.replace('"', '""')
        quoted.append(f'"{safe}"')
    return " OR ".join(quoted)


def search_evidence(conn: sqlite3.Connection, tokens: list[str], limit: int) -> list[dict]:
    if not tokens:
        return []
    rows: list[sqlite3.Row] = []
    if has_fts(conn):
        try:
            rows = conn.execute(
                "SELECT e.id, e.title, e.source_rel, e.kind, e.content, "
                "bm25(evidence_fts) AS score, "
                "snippet(evidence_fts, 2, '<<', '>>', '...', 24) AS snippet "
                "FROM evidence_fts JOIN evidence e ON e.id = evidence_fts.evidence_id "
                "WHERE evidence_fts MATCH ? AND e.status = 'active' ORDER BY score LIMIT ?",
                (fts_query(tokens), limit * 6),
            ).fetchall()
        except sqlite3.OperationalError:
            rows = []
    if not rows:
        rows = conn.execute(
            "SELECT id, title, source_rel, kind, content, 0.0 AS score, "
            "substr(content, 1, 280) AS snippet FROM evidence WHERE status = 'active' AND ("
            + " OR ".join(["lower(title) LIKE ? OR lower(content) LIKE ?"] * len(tokens))
            + ") ORDER BY id DESC LIMIT ?",
            tuple(
                item
                for token in tokens
                for item in ("%" + token.lower() + "%", "%" + token.lower() + "%")
            )
            + (limit * 6,),
        ).fetchall()
    output = []
    for row in rows:
        item = dict(row)
        text = (item["title"] + " " + item["content"]).lower()
        item["coverage"] = sum(1 for token in tokens if token in text)
        item.pop("content", None)
        output.append(item)
    output.sort(key=lambda item: (-item["coverage"], item["score"]))
    return output[:limit]


def search_claims(conn: sqlite3.Connection, tokens: list[str], evidence_ids: list[int], limit: int) -> list[dict]:
    clauses = []
    params: list = []
    for token in tokens:
        clauses.append(
            "(lower(c.claim_key) LIKE ? OR lower(c.subject) LIKE ? OR lower(c.quote) LIKE ?)"
        )
        params.extend(["%" + token.lower() + "%"] * 3)
    if not clauses:
        return []
    rows = conn.execute(
        "SELECT c.*, e.title FROM claims c JOIN evidence e ON e.id = c.evidence_id "
        "WHERE c.status = 'active' AND (" + " OR ".join(clauses) + ") "
        "ORDER BY CASE c.confidence WHEN 'proven' THEN 0 WHEN 'owner-rule' THEN 1 "
        "WHEN 'asserted' THEN 2 WHEN 'inferred' THEN 3 ELSE 4 END, c.id DESC LIMIT ?",
        (*params, 5000),
    ).fetchall()
    return [dict(row) for row in rows]


def rank_claims(claims: list[dict], tokens: list[str], evidence_ids: list[int]) -> list[dict]:
    evidence_set = set(evidence_ids)
    for claim in claims:
        key = claim["claim_key"].lower()
        text = (claim["subject"] + " " + claim["quote"]).lower()
        score = 0
        for token in tokens:
            if token in key:
                score += 5
            elif token in text:
                score += 2
        if claim["confidence"] == "proven":
            score += 1
        if claim["claim_key"].startswith(PILOT_PREFIXES):
            score += 3
        if claim["claim_key"].startswith("numeric."):
            score -= 3
        if claim["evidence_id"] in evidence_set:
            score += 1
        claim["_score"] = score
    claims.sort(key=lambda item: (-item["_score"], -int(item["id"])))
    return claims


def search_entities(conn: sqlite3.Connection, tokens: list[str], limit: int = 8) -> list[dict]:
    if not tokens:
        return []
    clauses = []
    params: list = []
    for token in tokens:
        clauses.append("lower(label) LIKE ?")
        params.append("%" + token.lower() + "%")
    rows = conn.execute(
        "SELECT * FROM entities WHERE type NOT IN ('note', 'claim') AND ("
        + " OR ".join(clauses)
        + ") ORDER BY CASE type WHEN 'release' THEN 0 WHEN 'commit' THEN 1 "
        "WHEN 'topic' THEN 2 WHEN 'session' THEN 3 ELSE 4 END, id LIMIT ?",
        (*params, limit * 8),
    ).fetchall()
    filtered = []
    for row in rows:
        if any(
            re.search(r"(?<![A-Za-z0-9])" + re.escape(token) + r"(?![A-Za-z0-9])", row["label"], re.I)
            for token in tokens
        ):
            filtered.append(row)
        if len(filtered) >= limit:
            break
    output = []
    for row in filtered:
        edges = conn.execute(
            "SELECT r.rel, s.type AS src_type, s.key AS src_key, s.label AS src_label, "
            "d.type AS dst_type, d.key AS dst_key, d.label AS dst_label "
            "FROM relations r JOIN entities s ON s.id = r.src_id JOIN entities d ON d.id = r.dst_id "
            "WHERE r.src_id = ? OR r.dst_id = ? LIMIT 10",
            (int(row["id"]), int(row["id"])),
        ).fetchall()
        item = dict(row)
        item["edges"] = [dict(edge) for edge in edges]
        output.append(item)
    return output


def graph_neighbours(conn: sqlite3.Connection, entity_ids: list[int], limit: int = 24) -> list[dict]:
    if not entity_ids:
        return []
    placeholders = ",".join("?" for _ in entity_ids)
    rows = conn.execute(
        "SELECT r.rel, s.type AS src_type, s.key AS src_key, s.label AS src_label, "
        "d.type AS dst_type, d.key AS dst_key, d.label AS dst_label "
        "FROM relations r JOIN entities s ON s.id = r.src_id JOIN entities d ON d.id = r.dst_id "
        "WHERE r.src_id IN (" + placeholders + ") OR r.dst_id IN (" + placeholders + ") "
        "ORDER BY CASE WHEN s.type = 'note' AND d.type = 'note' THEN 1 ELSE 0 END, r.id "
        "LIMIT ?",
        (*entity_ids, *entity_ids, limit),
    ).fetchall()
    return [dict(row) for row in rows]


def claim_entity_id(conn: sqlite3.Connection, claim_id: int) -> int | None:
    row = conn.execute(
        "SELECT id FROM entities WHERE type = 'claim' AND key = ?", (f"claim:{claim_id}",)
    ).fetchone()
    return int(row["id"]) if row else None


def run_query(conn: sqlite3.Connection, text: str, limit: int = 8) -> dict:
    tokens = query_tokens(text)
    evidence = search_evidence(conn, tokens, limit)
    evidence_ids = [row["id"] for row in evidence]
    claims = rank_claims(search_claims(conn, tokens, evidence_ids, limit * 3), tokens, evidence_ids)
    claims = claims[: limit * 4]
    for claim in claims:
        latest = latest_validation(conn, int(claim["id"]))
        claim["validation"] = dict(latest) if latest else None
        claim["entity_id"] = claim_entity_id(conn, int(claim["id"]))
    entities = search_entities(conn, tokens)
    entity_ids = [claim["entity_id"] for claim in claims if claim["entity_id"]]
    entity_ids.extend(int(item["id"]) for item in entities)
    neighbours = graph_neighbours(conn, list(dict.fromkeys(entity_ids)))
    return {
        "query": text,
        "tokens": tokens,
        "evidence": evidence,
        "claims": claims,
        "entities": entities,
        "graph": neighbours,
    }


# ---------------------------------------------------------------------------
# Slice write-back helper.
# ---------------------------------------------------------------------------

def parse_slice_claim(spec: str) -> dict:
    parts = spec.split("|")
    if len(parts) < 5:
        raise SystemExit(
            "claim must be key|subject|predicate|value|unit[|confidence], got: " + spec
        )
    key, subject, predicate, value, unit = parts[:5]
    confidence = parts[5] if len(parts) > 5 else "asserted"
    number = None
    try:
        number = int(str(value).replace(",", ""))
    except ValueError:
        try:
            number = float(str(value).replace(",", ""))
        except ValueError:
            number = None
    return {
        "key": key.strip(),
        "subject": subject.strip(),
        "predicate": predicate.strip(),
        "value": number if number is not None else value.strip(),
        "unit": unit.strip(),
        "confidence": confidence.strip(),
    }


def ps_quote(value: str) -> str:
    escaped = (
        str(value)
        .replace("`", "``")
        .replace('"', '`"')
        .replace("$", "`$")
    )
    return '"' + escaped + '"'


def vault_command(params: dict) -> str:
    pieces = [
        "powershell -NoProfile -ExecutionPolicy Bypass -File",
        "tools\\vault-note-php.ps1",
        "-VaultPath",
        ps_quote(params["vault_root"]),
        "-NoteId",
        ps_quote(params["note_id"]),
        "-Title",
        ps_quote(params["title"]),
        "-Tags",
        ps_quote(",".join(params["tags"])),
        "-Summary",
        ps_quote(params["summary"]),
        "-Source",
        ps_quote(params["source"]),
        "-Evidence",
        ps_quote(params["evidence"]),
    ]
    if params.get("body_file"):
        pieces.extend(["-BodyFile", ps_quote(params["body_file"])])
    pieces.extend(["-Cluster", ps_quote(params["cluster"])])
    return " ".join(pieces)


def write_slice(args) -> dict:
    note_id = args.slice_id
    if not re.fullmatch(r"[a-z0-9][a-z0-9-]*", note_id):
        raise SystemExit("--slice-id must be lowercase kebab case")
    title = as_one_line(args.title, "title")
    summary = as_one_line(args.summary, "summary")
    source = as_one_line(args.source, "source")
    evidence = as_one_line(args.evidence, "evidence")
    tags = [item.strip() for item in args.tags.split(",") if item.strip()]
    claims = [parse_slice_claim(spec) for spec in (args.claim or [])]
    body_text = None
    body_target = None
    body_rel = None
    if args.body_file:
        body_path = Path(args.body_file)
        if not body_path.is_file():
            raise SystemExit("body file not found: " + str(body_path))
        body_text = body_path.read_text(encoding="utf-8").replace("\r\n", "\n").strip() + "\n"
        body_target = SLICE_DIR / (note_id + ".body.md")
        body_rel = "knowledge/slices/" + body_target.name
    vault_root = str(args.vault_root)
    manifest = {
        "schema": "papyrus-slice-claim/v1",
        "id": note_id,
        "title": title,
        "summary": summary,
        "source": source,
        "evidence": evidence,
        "tags": tags,
        "cluster": args.cluster,
        "claims": claims,
        "vault": {
            "vault_root": vault_root,
            "project_folder": args.project_folder,
            "note_id": note_id,
            "title": title,
            "tags": tags,
            "summary": summary,
            "source": source,
            "evidence": evidence,
            "cluster": args.cluster,
            "body_file": body_rel,
            "body_sha256": sha256_text(body_text) if body_text else None,
        },
    }
    manifest["vault"]["command"] = vault_command(manifest["vault"])
    target = SLICE_DIR / (note_id + ".json")
    payload = json.dumps(manifest, indent=2, ensure_ascii=False, sort_keys=True) + "\n"
    action = "wrote"
    if target.exists():
        existing = target.read_text(encoding="utf-8")
        if existing == payload:
            action = "unchanged"
        elif not args.force:
            raise SystemExit(
                "slice manifest exists with different content: "
                + str(target)
                + " (use --force to replace)"
            )
        else:
            action = "overwrote"
    if action != "unchanged":
        SLICE_DIR.mkdir(parents=True, exist_ok=True)
        target.write_text(payload, encoding="utf-8", newline="\n")
        if body_target is not None and body_text is not None:
            if body_target.exists() and not args.force and body_target.read_text(encoding="utf-8") != body_text:
                raise SystemExit(
                    "slice body exists with different content: "
                    + str(body_target)
                    + " (use --force to replace)"
                )
            body_target.write_text(body_text, encoding="utf-8", newline="\n")
    return {
        "action": action,
        "manifest": str(target),
        "claims": len(claims),
        "vault_command": manifest["vault"]["command"],
    }


# ---------------------------------------------------------------------------
# Status and embedding gap.
# ---------------------------------------------------------------------------

def embedding_status() -> dict:
    checks = []
    for module in ("sentence_transformers", "transformers", "onnxruntime", "numpy"):
        checks.append(
            {"check": "python module " + module, "present": importlib.util.find_spec(module) is not None}
        )
    checks.append({"check": "ollama executable", "present": shutil.which("ollama") is not None})
    paths = [
        Path.home() / ".ollama" / "models",
        Path.home() / ".cache" / "huggingface" / "hub",
        Path(os.environ.get("LOCALAPPDATA", "")) / "ollama" / "models",
    ]
    for path in paths:
        present = path.is_dir() and any(path.iterdir()) if path.is_dir() else False
        checks.append({"check": "model cache " + str(path), "present": bool(present)})
    available = any(item["present"] for item in checks)
    return {
        "available": available,
        "checks": checks,
        "gap": (
            "No local embedding runtime or model cache was found. Retrieval uses the "
            "typed graph plus SQLite keyword search. Nothing was downloaded. To add "
            "embeddings later, install a local model first, then add a provider that "
            "reads it; the evidence and claim tables do not change."
        )
        if not available
        else "A local runtime or model cache is present; no embedding provider is wired yet.",
    }


def status(conn: sqlite3.Connection, db_path: Path) -> dict:
    by_kind = {
        row["kind"]: row["count"]
        for row in conn.execute(
            "SELECT kind, COUNT(*) AS count FROM evidence WHERE status = 'active' GROUP BY kind"
        ).fetchall()
    }
    by_relation = {
        row["rel"]: row["count"]
        for row in conn.execute(
            "SELECT rel, COUNT(*) AS count FROM relations GROUP BY rel ORDER BY rel"
        ).fetchall()
    }
    by_validation = {
        row["status"]: row["count"]
        for row in conn.execute(
            "SELECT status, COUNT(*) AS count FROM validations GROUP BY status"
        ).fetchall()
    }
    last = conn.execute("SELECT MAX(collected_at) FROM evidence").fetchone()[0]
    return {
        "db": str(db_path),
        "db_bytes": db_path.stat().st_size if db_path.exists() else 0,
        "evidence_active": conn.execute(
            "SELECT COUNT(*) FROM evidence WHERE status = 'active'"
        ).fetchone()[0],
        "evidence_superseded": conn.execute(
            "SELECT COUNT(*) FROM evidence WHERE status = 'superseded'"
        ).fetchone()[0],
        "evidence_by_kind": by_kind,
        "claims_active": conn.execute(
            "SELECT COUNT(*) FROM claims WHERE status = 'active'"
        ).fetchone()[0],
        "claims_superseded": conn.execute(
            "SELECT COUNT(*) FROM claims WHERE status = 'superseded'"
        ).fetchone()[0],
        "entities": conn.execute("SELECT COUNT(*) FROM entities").fetchone()[0],
        "relations": conn.execute("SELECT COUNT(*) FROM relations").fetchone()[0],
        "relations_by_type": by_relation,
        "validations": conn.execute("SELECT COUNT(*) FROM validations").fetchone()[0],
        "validations_by_status": by_validation,
        "last_ingest": last,
        "fts5": has_fts(conn),
        "embeddings": embedding_status(),
    }


# ---------------------------------------------------------------------------
# Printing.
# ---------------------------------------------------------------------------

def print_ingest(summary: dict, as_json: bool) -> None:
    if as_json:
        print(json.dumps(summary, indent=2))
        return
    print(f"files scanned : {summary['files']}")
    print(f"evidence new  : {summary['added']}")
    print(f"unchanged     : {summary['unchanged']}")
    print(f"superseded    : {summary['superseded']}")
    print(f"evidence total: {summary['evidence_total']}")
    print(f"claims total  : {summary['claims_total']}")


def print_validation(report: dict, as_json: bool) -> None:
    if as_json:
        print(json.dumps(report, indent=2))
        return
    print("probes")
    for name, result in report["probes"].items():
        measured = ", ".join(
            f"{key.split('.')[-1]}={format_number(value)}"
            for key, value in list(result.get("values", {}).items())[:5]
        )
        print(f"  {name:18} {result['status']:10} {measured or result.get('detail', '')}")
    print()
    print(f"{'status':13} {'expected':>16} {'observed':>16} {'delta':>9}  claim / source")
    for row in report["claims"]:
        source = (
            f"{row['source_rel']}:{row['source_line']}"
            if row["source_line"] is not None
            else row["source_rel"]
        )
        print(
            f"{row['status']:13} {row['expected']:>16} {row['observed']:>16} "
            f"{row['delta']:>9}  {row['claim_key']}  {source}"
        )
    if report.get("no_probe"):
        print()
        print("no probe value for:", ", ".join(sorted(set(report["no_probe"]))))
    if report.get("unclaimed"):
        print("probe values with no claim:", ", ".join(report["unclaimed"]))
    print()
    print(f"new validation rows: {report['inserted']}")


def display_entity(entity_type: str, key: str) -> str:
    prefix = entity_type + ":"
    short = key[len(prefix):] if key.startswith(prefix) else key
    return entity_type + ":" + short


def print_query(report: dict, as_json: bool) -> None:
    if as_json:
        print(json.dumps(report, indent=2))
        return
    print("query:", report["query"])
    print("tokens:", ", ".join(report["tokens"]))
    print()
    print("evidence")
    for index, row in enumerate(report["evidence"], 1):
        print(f"  {index}. {row['source_rel']} ({row['kind']}, rank {row['score']:.2f})")
        snippet = re.sub(r"\s+", " ", row["snippet"] or "")
        print("     " + snippet[:300])
    print()
    print("claims")
    groups: dict[tuple, dict] = {}
    order: list[tuple] = []
    for claim in report["claims"]:
        marker = (claim["claim_key"], claim["object_text"])
        if marker not in groups:
            groups[marker] = {
                "confidence": claim["confidence"],
                "sources": [],
                "validation": None,
            }
            order.append(marker)
        group = groups[marker]
        source = (
            f"{claim['source_rel']}:{claim['source_line']}"
            if claim["source_line"] is not None
            else claim["source_rel"]
        )
        if source not in group["sources"]:
            group["sources"].append(source)
        validation = claim.get("validation")
        if validation and (
            group["validation"] is None or validation["status"] == "mismatch"
        ):
            group["validation"] = validation
    for marker in order[:14]:
        key, value = marker
        group = groups[marker]
        validation = group["validation"]
        flag = ""
        if validation and validation["status"] == "mismatch":
            flag = " MISMATCH observed " + str(validation["observed"]) + " vs " + str(validation["expected"])
        elif validation and validation["status"] == "match":
            flag = " match"
        sources = ", ".join(group["sources"][:2])
        if len(group["sources"]) > 2:
            sources += f" (+{len(group['sources']) - 2} more)"
        print(f"  {key} = {value} [{group['confidence']}] {sources}{flag}")
    print()
    if report.get("entities"):
        print("entities")
        for entity in report["entities"][:6]:
            print(f"  {display_entity(entity['type'], entity['key'])}  {entity['label']}")
            for edge in entity["edges"][:5]:
                print(
                    f"    {display_entity(edge['src_type'], edge['src_key'])} "
                    f"--{edge['rel']}--> {display_entity(edge['dst_type'], edge['dst_key'])}"
                )
        print()
    print("graph edges")
    edges = [
        edge
        for edge in report["graph"]
        if not (edge["src_type"] == "note" and edge["dst_type"] == "note")
    ]
    if not edges:
        edges = report["graph"]
    seen_edges = set()
    shown = 0
    for edge in edges:
        marker = (edge["src_key"], edge["rel"], edge["dst_key"])
        if marker in seen_edges:
            continue
        seen_edges.add(marker)
        print(
            f"  {display_entity(edge['src_type'], edge['src_key'])} --{edge['rel']}--> "
            f"{display_entity(edge['dst_type'], edge['dst_key'])}"
        )
        shown += 1
        if shown >= 16:
            break


def print_graph(conn: sqlite3.Connection, args) -> None:
    if args.stats or not args.entity:
        rows = conn.execute(
            "SELECT type, COUNT(*) AS count FROM entities GROUP BY type ORDER BY type"
        ).fetchall()
        relations = conn.execute(
            "SELECT rel, COUNT(*) AS count FROM relations GROUP BY rel ORDER BY rel"
        ).fetchall()
        if args.json:
            print(
                json.dumps(
                    {
                        "entities": [dict(row) for row in rows],
                        "relations": [dict(row) for row in relations],
                    },
                    indent=2,
                )
            )
            return
        print("entities")
        for row in rows:
            print(f"  {row['type']:10} {row['count']}")
        print("relations")
        for row in relations:
            print(f"  {row['rel']:12} {row['count']}")
        return
    needle = args.entity
    pattern = "%" + needle.lower() + "%"
    entities = conn.execute(
        "SELECT * FROM entities WHERE lower(key) LIKE ? OR lower(label) LIKE ? "
        "ORDER BY type, key LIMIT ?",
        (pattern, pattern, args.limit),
    ).fetchall()
    if not entities:
        print("no entity matched", needle)
        return
    output = []
    for entity in entities:
        rows = conn.execute(
            "SELECT r.rel, s.type AS src_type, s.key AS src_key, s.label AS src_label, "
            "d.type AS dst_type, d.key AS dst_key, d.label AS dst_label "
            "FROM relations r JOIN entities s ON s.id = r.src_id JOIN entities d ON d.id = r.dst_id "
            "WHERE (r.src_id = ? OR r.dst_id = ?) "
            + ("AND r.rel = ? " if args.relation else "")
            + "LIMIT ?",
            (
                (int(entity["id"]), int(entity["id"]), args.relation, args.limit)
                if args.relation
                else (int(entity["id"]), int(entity["id"]), args.limit)
            ),
        ).fetchall()
        item = {"entity": dict(entity), "edges": [dict(row) for row in rows]}
        output.append(item)
        if not args.json:
            print(f"{display_entity(entity['type'], entity['key'])}  {entity['label']}")
            seen_edges = set()
            for edge in rows:
                marker = (edge["src_key"], edge["rel"], edge["dst_key"])
                if marker in seen_edges:
                    continue
                seen_edges.add(marker)
                print(
                    f"  {display_entity(edge['src_type'], edge['src_key'])} --{edge['rel']}--> "
                    f"{display_entity(edge['dst_type'], edge['dst_key'])}"
                )
    if args.json:
        print(json.dumps(output, indent=2))


# ---------------------------------------------------------------------------
# CLI.
# ---------------------------------------------------------------------------

def build_parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(
        prog="papyrus_knowledge",
        description="Local evidence store, claim graph and retrieval beside the vault.",
    )
    parser.add_argument("--db", default=str(DEFAULT_DB), help="SQLite database path")
    parser.add_argument("--repo", default=str(REPO_ROOT), help="repository root")
    parser.add_argument("--json", action="store_true", help="machine readable output")
    sub = parser.add_subparsers(dest="command", required=True)

    sub.add_parser("init", help="create the database schema")

    ingest_parser = sub.add_parser("ingest", help="ingest vault notes, docs, releases and slice manifests")
    ingest_parser.add_argument("--vault-root", default=str(DEFAULT_VAULT_ROOT))
    ingest_parser.add_argument("--project-folder", default=DEFAULT_PROJECT_FOLDER)
    ingest_parser.add_argument("--no-vault", action="store_true")
    ingest_parser.add_argument("--no-repo", action="store_true")
    ingest_parser.add_argument("--no-slices", action="store_true")

    validate_parser = sub.add_parser("validate", help="re-read Papyrus sources and validate typed claims")
    validate_parser.add_argument("--release", default=None)
    validate_parser.add_argument("--prefix", action="append", default=None)

    query_parser = sub.add_parser("query", help="graph plus keyword retrieval")
    query_parser.add_argument("text")
    query_parser.add_argument("--limit", type=int, default=8)

    graph_parser = sub.add_parser("graph", help="inspect the typed graph")
    graph_parser.add_argument("--entity", default=None)
    graph_parser.add_argument("--relation", choices=RELATIONS, default=None)
    graph_parser.add_argument("--limit", type=int, default=40)
    graph_parser.add_argument("--stats", action="store_true")

    slice_parser = sub.add_parser("slice", help="write one machine readable slice manifest")
    slice_parser.add_argument("--slice-id", required=True)
    slice_parser.add_argument("--title", required=True)
    slice_parser.add_argument("--summary", required=True)
    slice_parser.add_argument("--source", required=True)
    slice_parser.add_argument("--evidence", default="")
    slice_parser.add_argument("--tags", default="")
    slice_parser.add_argument("--cluster", default="Cluster Project state")
    slice_parser.add_argument("--body-file", default=None)
    slice_parser.add_argument("--vault-root", default=str(DEFAULT_VAULT_ROOT))
    slice_parser.add_argument("--project-folder", default=DEFAULT_PROJECT_FOLDER)
    slice_parser.add_argument("--claim", action="append", default=[])
    slice_parser.add_argument("--force", action="store_true")

    sub.add_parser("status", help="store and embedding status")
    return parser


def main(argv: list[str] | None = None) -> int:
    parser = build_parser()
    args = parser.parse_args(argv)
    repo = Path(args.repo).resolve()
    db_path = Path(args.db).resolve()
    conn = connect(db_path)
    try:
        if args.command == "init":
            if args.json:
                print(json.dumps({"db": str(db_path), "fts5": has_fts(conn)}, indent=2))
            else:
                print("initialized", db_path)
                print("fts5", "yes" if has_fts(conn) else "no")
            return 0
        if args.command == "ingest":
            summary = ingest(
                conn,
                repo,
                Path(args.vault_root),
                args.project_folder,
                include_vault=not args.no_vault,
                include_repo=not args.no_repo,
                include_slices=not args.no_slices,
            )
            print_ingest(summary, args.json)
            return 0
        if args.command == "validate":
            report = validate(conn, repo, args)
            print_validation(report, args.json)
            return 0
        if args.command == "query":
            report = run_query(conn, args.text, args.limit)
            print_query(report, args.json)
            return 0
        if args.command == "graph":
            print_graph(conn, args)
            return 0
        if args.command == "slice":
            report = write_slice(args)
            if args.json:
                print(json.dumps(report, indent=2))
            else:
                print(report["action"], report["manifest"])
                print("claims", report["claims"])
                print("vault command:")
                print(report["vault_command"])
            return 0
        if args.command == "status":
            report = status(conn, db_path)
            print(json.dumps(report, indent=2))
            return 0
    finally:
        conn.close()
    return 1


if __name__ == "__main__":
    raise SystemExit(main())
