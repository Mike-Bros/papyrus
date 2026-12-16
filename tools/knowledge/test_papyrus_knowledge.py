"""Fast, self-contained tests for the Papyrus knowledge layer.

Run from the repository root:
  py -m unittest discover -s tools/knowledge -p "test_*.py" -v
"""

from __future__ import annotations

import argparse
import json
import sqlite3
import sys
import tempfile
import unittest
from pathlib import Path
from unittest import mock

sys.path.insert(0, str(Path(__file__).resolve().parent))
import papyrus_knowledge as knowledge  # noqa: E402
import probes  # noqa: E402


NOTE_BODY = """Release 1.7.1 is published. The full suite passed 12 tests with 34 assertions.

The installer is 1,234 bytes.
"""

INSTALLER_SHA = "a" * 64
PORTABLE_SHA = "b" * 64
CONTAINER_SHA = "sha256:" + "c" * 64


class KnowledgeLayerTests(unittest.TestCase):
    def setUp(self) -> None:
        self.temp = tempfile.TemporaryDirectory()
        self.root = Path(self.temp.name)
        self.repo = self.root / "repo"
        self.vault_root = self.root / "vault"
        self.project = self.vault_root / "Papyrus Test Project"
        (self.repo / "docs").mkdir(parents=True)
        (self.repo / "releases").mkdir(parents=True)
        self.project.mkdir(parents=True)
        (self.repo / "docs" / "TEST.md").write_text(
            "# Test doc\n\nA repo claim: 1,234 test records.\n", encoding="utf-8"
        )
        (self.repo / "VERSION").write_text("1.7.1\n", encoding="utf-8")
        (self.repo / "releases" / "1.7.1.json").write_text(
            json.dumps(
                {
                    "version": "1.7.1",
                    "signed": False,
                    "container": {"digest": CONTAINER_SHA},
                    "artifacts": [
                        {
                            "file": "Papyrus-1.7.1-setup.exe",
                            "sha256": INSTALLER_SHA,
                            "size": 1234,
                        },
                        {
                            "file": "Papyrus-1.7.1-portable.zip",
                            "sha256": PORTABLE_SHA,
                            "size": 2345,
                        },
                    ],
                },
                indent=2,
            )
            + "\n",
            encoding="utf-8",
        )
        (self.repo / "docs" / "RELEASE-STATUS.md").write_text(
            "# Release status\n\n"
            "- **1.7.1 is published.** The full suite passed 12 tests with 34 assertions in the\n"
            "  checkout. The automated gate passed every check: 5 checks, 0 failures. The\n"
            "  installer is 1,234 bytes, SHA-256\n"
            "  `" + INSTALLER_SHA + "`; the portable is 2,345 bytes, SHA-256\n"
            "  `" + PORTABLE_SHA + "`.\n"
            "- **1.7.0 is published.** Older bullet with 99 tests.\n",
            encoding="utf-8",
        )
        self.write_note(NOTE_BODY)
        self.write_index()
        self.db_path = self.root / "knowledge.db"
        self.conn = knowledge.connect(self.db_path)
        self.summary = knowledge.ingest(
            self.conn,
            self.repo,
            self.vault_root,
            "Papyrus Test Project",
            include_vault=True,
            include_repo=True,
            include_slices=False,
        )

    def tearDown(self) -> None:
        self.conn.close()
        self.temp.cleanup()

    def write_note(self, body: str) -> None:
        text = (
            "---\n"
            "id: fixture-note\n"
            "title: Fixture note\n"
            "tags: [verification, release]\n"
            "summary: \"Fixture note with typed claims.\"\n"
            "source: \"fixture\"\n"
            "evidence: \"fixture\"\n"
            "updated: 2026-12-13\n"
            "---\n\n"
            + body
            + "\nBack to [[00 Index]].\n\nCluster: [[Cluster Verification evidence]].\n"
        )
        (self.project / "Fixture note.md").write_text(text, encoding="utf-8")

    def write_index(self) -> None:
        entries = [
            {
                "id": "index",
                "title": "00 Index",
                "path": "Papyrus Test Project/00 Index.md",
                "tags": ["index"],
                "summary": "hub",
                "source": "fixture",
                "updated": "2026-12-13",
            },
            {
                "id": "fixture-note",
                "title": "Fixture note",
                "path": "Papyrus Test Project/Fixture note.md",
                "tags": ["verification"],
                "summary": "fixture",
                "source": "fixture",
                "updated": "2026-12-13",
            },
        ]
        (self.project / "index.json").write_text(
            json.dumps(entries, indent=2) + "\n", encoding="utf-8"
        )
        (self.project / "00 Index.md").write_text(
            "---\nid: index\ntitle: 00 Index\ntags: [index]\n"
            "source: \"fixture\"\nupdated: 2026-12-13\n---\n\n"
            "| Note | Path | Summary |\n| --- | --- | --- |\n"
            "| [[Fixture note]] | `Papyrus Test Project/Fixture note.md` | fixture |\n",
            encoding="utf-8",
        )

    def claim_keys(self) -> set[str]:
        return {
            row[0]
            for row in self.conn.execute(
                "SELECT claim_key FROM claims WHERE status = 'active'"
            ).fetchall()
        }

    def insert_typed_claim(self, key: str, value, unit: str = "count") -> int:
        evidence = self.conn.execute(
            "SELECT * FROM evidence WHERE kind = 'vault_note' ORDER BY id LIMIT 1"
        ).fetchone()
        number = value if isinstance(value, (int, float)) else None
        claim_id, inserted = knowledge.insert_claim(
            self.conn,
            evidence,
            {
                "claim_key": key,
                "subject": key,
                "predicate": "count",
                "object_text": knowledge.format_number(value),
                "number": number,
                "unit": unit,
                "confidence": "asserted",
                "source_line": 900 + int(self.conn.execute("SELECT COUNT(*) FROM claims").fetchone()[0]),
                "quote": key + " = " + str(value),
                "extractor": "test-fixture",
            },
        )
        self.assertTrue(inserted)
        return claim_id

    def test_ingest_is_hashed_and_idempotent(self) -> None:
        self.assertEqual(self.summary["added"], 7)
        self.assertEqual(self.summary["unchanged"], 0)
        first_count = self.conn.execute("SELECT COUNT(*) FROM evidence").fetchone()[0]
        again = knowledge.ingest(
            self.conn,
            self.repo,
            self.vault_root,
            "Papyrus Test Project",
            include_vault=True,
            include_repo=True,
            include_slices=False,
        )
        self.assertEqual(again["unchanged"], 7)
        self.assertEqual(
            self.conn.execute("SELECT COUNT(*) FROM evidence").fetchone()[0], first_count
        )
        self.assertIn("numeric.tests", self.claim_keys())
        self.assertIn("numeric.assertions", self.claim_keys())
        self.assertIn("numeric.bytes", self.claim_keys())

    def test_evidence_content_is_immutable(self) -> None:
        with self.assertRaises(sqlite3.DatabaseError):
            self.conn.execute("UPDATE evidence SET content = 'tampered' WHERE id = 1")
        with self.assertRaises(sqlite3.DatabaseError):
            self.conn.execute("DELETE FROM evidence WHERE id = 1")

    def test_changed_note_supersedes_without_overwrite(self) -> None:
        before = self.conn.execute(
            "SELECT id, status FROM evidence WHERE source_rel LIKE 'Papyrus Test Project/Fixture note.md'"
        ).fetchone()
        self.write_note(NOTE_BODY.replace("12 tests", "13 tests"))
        summary = knowledge.ingest(
            self.conn,
            self.repo,
            self.vault_root,
            "Papyrus Test Project",
            include_vault=True,
            include_repo=False,
            include_slices=False,
        )
        self.assertEqual(summary["superseded"], 1)
        old = self.conn.execute(
            "SELECT status, superseded_by FROM evidence WHERE id = ?", (before["id"],)
        ).fetchone()
        self.assertEqual(old["status"], "superseded")
        self.assertIsNotNone(old["superseded_by"])
        new = self.conn.execute(
            "SELECT content FROM evidence WHERE id = ?", (old["superseded_by"],)
        ).fetchone()
        self.assertIn("13 tests", new["content"])
        old_claim = self.conn.execute(
            "SELECT status, superseded_by FROM claims WHERE evidence_id = ? "
            "AND claim_key = 'numeric.tests'",
            (before["id"],),
        ).fetchone()
        self.assertEqual(old_claim["status"], "superseded")
        self.assertIsNotNone(old_claim["superseded_by"])
        edge = self.conn.execute(
            "SELECT COUNT(*) FROM relations WHERE rel = 'supersedes'"
        ).fetchone()[0]
        self.assertGreater(edge, 0)

    def test_graph_and_query(self) -> None:
        entity = self.conn.execute(
            "SELECT * FROM entities WHERE type = 'release' AND key = 'release:1.7.1'"
        ).fetchone()
        self.assertIsNotNone(entity)
        relation = self.conn.execute(
            "SELECT COUNT(*) FROM relations WHERE src_id = ? AND rel = 'named_by'",
            (entity["id"],),
        ).fetchone()[0]
        self.assertGreater(relation, 0)
        report = knowledge.run_query(self.conn, "release 1.7.1 installer", limit=5)
        self.assertTrue(report["claims"])
        self.assertTrue(report["entities"])

    def test_validation_record_and_contradiction_edge(self) -> None:
        claim = self.conn.execute(
            "SELECT * FROM claims WHERE claim_key = 'numeric.tests' LIMIT 1"
        ).fetchone()
        added = knowledge.record_validation(
            self.conn,
            claim=claim,
            probe="numeric.tests",
            status="mismatch",
            expected="12",
            observed="13",
            delta="1",
            source_kind="test",
            detail="fixture mismatch",
            run_id="fixture-run",
        )
        self.assertTrue(added)
        knowledge.rebuild_graph(self.conn, self.repo)
        session = self.conn.execute(
            "SELECT * FROM entities WHERE key = 'session:validation:fixture-run'"
        ).fetchone()
        self.assertIsNotNone(session)
        edge = self.conn.execute(
            "SELECT COUNT(*) FROM relations WHERE src_id = ? AND rel = 'contradicts'",
            (session["id"],),
        ).fetchone()[0]
        self.assertEqual(edge, 1)

    def test_validate_reports_match_mismatch_and_unverifiable(self) -> None:
        match_id = self.insert_typed_claim("release.1.7.1.suite.tests", 12)
        mismatch_id = self.insert_typed_claim("release.1.7.1.suite.assertions", 99)
        missing_id = self.insert_typed_claim("release.9.9.9.suite.tests", 7)
        report = knowledge.validate(
            self.conn,
            self.repo,
            argparse.Namespace(release="1.7.1", prefix=None),
        )
        statuses = {
            row["claim_id"]: row["status"]
            for row in self.conn.execute(
                "SELECT claim_id, status FROM validations ORDER BY id"
            ).fetchall()
        }
        self.assertEqual(statuses[match_id], "match")
        self.assertEqual(statuses[mismatch_id], "mismatch")
        self.assertEqual(statuses[missing_id], "unverifiable")
        self.assertEqual(report["inserted"], 3)
        self.assertIn("release.9.9.9.suite.tests", report["no_probe"])
        self.assertIn("release.1.7.1.container.digest", report["unclaimed"])

    def test_probe_conflict_is_unverifiable(self) -> None:
        left = probes.ProbeResult("left", "ok", {"release.1.7.1.installer.size": 1})
        right = probes.ProbeResult("right", "ok", {"release.1.7.1.installer.size": 2})
        values, conflicts = probes.measured_values({"left": left, "right": right})
        self.assertNotIn("release.1.7.1.installer.size", values)
        self.assertEqual(conflicts["release.1.7.1.installer.size"], [1, 2])

    def test_slice_helper_is_idempotent_and_guarded(self) -> None:
        slices = self.root / "slices"
        with mock.patch.object(knowledge, "SLICE_DIR", slices):
            args = argparse.Namespace(
                slice_id="fixture-slice",
                title="Fixture slice",
                summary="One slice.",
                source="fixture",
                evidence="fixture",
                tags="verification,release",
                cluster="Cluster Verification evidence",
                body_file=None,
                vault_root=self.vault_root,
                project_folder="Papyrus Test Project",
                claim=["release.1.7.1.suite.tests|Suite tests|count|12|tests|proven"],
                force=False,
            )
            first = knowledge.write_slice(args)
            self.assertEqual(first["action"], "wrote")
            second = knowledge.write_slice(args)
            self.assertEqual(second["action"], "unchanged")
            command = first["vault_command"]
            self.assertIn("tools\\vault-note-php.ps1", command)
            self.assertIn("-VaultPath", command)
            self.assertIn("-NoteId", command)
            self.assertIn("-Cluster", command)
            self.assertNotIn("-VaultRoot", command)
            self.assertNotIn("-ProjectFolder", command)
            self.assertNotIn("project-orientation", command)
            args.summary = "Changed summary."
            with self.assertRaises(SystemExit):
                knowledge.write_slice(args)
            args.force = True
            third = knowledge.write_slice(args)
            self.assertEqual(third["action"], "overwrote")

    def test_slice_manifest_is_ingested_as_typed_claims(self) -> None:
        slices = self.root / "slices"
        with mock.patch.object(knowledge, "SLICE_DIR", slices):
            args = argparse.Namespace(
                slice_id="fixture-slice",
                title="Fixture slice",
                summary="One slice.",
                source="fixture",
                evidence="fixture",
                tags="verification",
                cluster="Cluster Verification evidence",
                body_file=None,
                vault_root=self.vault_root,
                project_folder="Papyrus Test Project",
                claim=["release.1.7.1.suite.tests|Suite tests|count|12|tests|proven"],
                force=False,
            )
            knowledge.write_slice(args)
            summary = knowledge.ingest(
                self.conn,
                self.repo,
                self.vault_root,
                "Papyrus Test Project",
                include_vault=False,
                include_repo=False,
                include_slices=True,
            )
        self.assertEqual(summary["added"], 1)
        claim = self.conn.execute(
            "SELECT * FROM claims WHERE claim_key = 'release.1.7.1.suite.tests' "
            "AND extractor = 'slice-manifest-v1'"
        ).fetchone()
        self.assertIsNotNone(claim)
        self.assertEqual(claim["number"], 12)
        session = self.conn.execute(
            "SELECT * FROM entities WHERE key = 'session:fixture-slice'"
        ).fetchone()
        self.assertIsNotNone(session)
        edge = self.conn.execute(
            "SELECT COUNT(*) FROM relations WHERE src_id = ? AND rel = 'proves'",
            (session["id"],),
        ).fetchone()[0]
        self.assertEqual(edge, 1)

    def test_embedding_gap_is_explicit(self) -> None:
        report = knowledge.embedding_status()
        self.assertIn("available", report)
        self.assertIn("checks", report)
        self.assertTrue(report["gap"])
        for item in report["checks"]:
            self.assertIn("check", item)
            self.assertIn("present", item)


if __name__ == "__main__":
    unittest.main()
