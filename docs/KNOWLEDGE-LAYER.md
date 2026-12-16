# Knowledge layer

A local machine layer beside the Obsidian vault. The repository stays
authoritative for code, tests, decisions and evidence; the vault stays the human
map. This layer adds hashed evidence, typed claims and a queryable graph without
replacing either.

The design is adapted from the accepted augur slice in the DPS Meter project. The
store, the source probes and every default here are Papyrus-specific, and no
other project's database was copied.

## Files

- `tools/knowledge/papyrus_knowledge.py`: CLI, schema, ingest, claims, graph,
  validation, retrieval, slice helper and status.
- `tools/knowledge/probes.py`: read only probes over repository files.
- `tools/knowledge/test_papyrus_knowledge.py`: standard library tests.
- `knowledge/slices/<slice-id>.json` and `.body.md`: one machine-readable claim
  manifest and its note body per accepted slice.
- `.knowledge/knowledge.db`: the local SQLite store, git ignored and rebuildable.

Python 3.11 or newer is enough. The tool uses only the standard library:
`sqlite3`, `hashlib`, `json`, `subprocess`, `argparse` and `pathlib`.

## Commands

Run from the repository root:

```powershell
py tools/knowledge/papyrus_knowledge.py --db .knowledge/knowledge.db init
py tools/knowledge/papyrus_knowledge.py --db .knowledge/knowledge.db ingest
py tools/knowledge/papyrus_knowledge.py --db .knowledge/knowledge.db validate
py tools/knowledge/papyrus_knowledge.py --db .knowledge/knowledge.db status
py tools/knowledge/papyrus_knowledge.py --db .knowledge/knowledge.db query "release 1.7.1 installer"
py tools/knowledge/papyrus_knowledge.py --db .knowledge/knowledge.db graph --stats
```

`ingest` defaults to this checkout, the vault folder `PHP Papyrus`, and the
repository sources `docs/*.md`, `README.md`, `ROADMAP.md`, `VERSION` and
`releases/*.json`. The vault root is `<vault-root>`; pass `--vault-root` or set
`PAPYRUS_VAULT_ROOT`. Use `--no-vault`, `--no-repo` or `--no-slices` to scope a
run.

`validate` reads only repository files: `releases/<version>.json`,
`docs/RELEASE-STATUS.md` and section 20 of `docs/ENGINEERING-NOTES.md`. It makes
no network call and never reads reader data, credentials or the vault. It is a
lead-run check, not a CI gate.

## The store

One row per exact byte sequence ingested, keyed by SHA-256. Re-ingesting the same
bytes returns the existing row. A changed file creates a new row, marks the old
row `superseded` and records the link. Old content is never updated.

SQLite triggers refuse an update to content or provenance columns and refuse a
delete on evidence and claims. Only `status`, `superseded_by` and
`supersedes_claim_id` can change after insert, which is an append-only correction
rather than an overwrite.

Repository records carry the last commit that touched the path and a
dirty-worktree flag. Vault notes have no commit because the vault is not a git
repository, so they carry the file mtime and the ingest time instead.

## Claims and graph

Claims carry the claim key, subject, predicate, object text, numeric value when
there is one, unit, confidence, source path, source line, quote, observed time,
commit and extractor. Generic extraction is rule based: it records number plus
unit statements from note and document bodies. Slice manifests add typed claims
with an explicit key, value and confidence.

The graph is derived deterministically from active evidence, claims and
validations. Entity types are `note`, `claim`, `session`, `commit`, `release` and
`topic`. Relations are:

| Relation | Meaning |
| --- | --- |
| `proves` | A note, slice session or validation session supports a claim |
| `contradicts` | A validation session measured a different value |
| `supersedes` | A newer evidence record or claim replaced an older one |
| `named_by` | An entity is named by a note or claim |

Retrieval is SQLite FTS5 over the evidence text plus one graph hop from the
matching claims and entities. `status` reports the exact local embedding gap. No
model is downloaded.

## Per-slice workflow

1. Finish the repository change and its own evidence. The repository remains
   authoritative.
2. Write the note body, then emit the manifest:

   ```powershell
   py tools/knowledge/papyrus_knowledge.py --db .knowledge/knowledge.db slice `
     --slice-id "example-slice" `
     --title "Example slice" `
     --summary "One line summary." `
     --source "docs/EXAMPLE.md" `
     --evidence "local verification output" `
     --tags "verification,example" `
     --cluster "Cluster Verification evidence" `
     --body-file "path\to\body.md" `
     --claim "release.1.7.1.suite.tests|Suite tests|count|3243|tests|proven"
   ```

   The command is idempotent. Different content is refused unless `--force` is
   given.
3. Run the printed `tools/vault-note-php.ps1` command with `-DryRun` first. Apply
   it only when the plan is right. That helper remains the only path that writes
   the note, its `index.json` entry and its hub row.
4. Run `ingest`, then `validate` when the slice touches a probed claim. Resolve or
   record every mismatch before calling the slice done.
5. Run `query` for the question a future session would ask, then `status`.
6. Keep `.knowledge/` out of git. Commit only code, docs and the slice manifest.

## Proved in this slice

- Evidence is SHA-256 over the exact file bytes, re-ingest is idempotent, and a
  changed file supersedes the old row without overwriting it.
- Content updates and deletes are refused by the store itself, and a test proves
  it.
- Claims keep source path, line, quote, confidence and provenance.
- All four relations are supported, and the tests exercise each: a mismatch
  validation creates a `contradicts` edge and a superseded claim creates a
  `supersedes` edge. The store reports only the relations its own data produced.
- FTS plus graph retrieval returns the right evidence and claims for a real
  query.
- The validator re-reads the 1.7.1 release record, the 1.7.1 release bullet and
  the scratch move record in section 20, then reports `match`, `mismatch` or
  `unverifiable`. Two probes that disagree make the claim unverifiable rather
  than silently picking one.
- The slice writer is idempotent and guarded, and its printed vault command uses
  this repository's helper syntax: `-VaultPath`, `-NoteId`, `-Title`, `-Tags`,
  `-Summary`, `-Source`, `-Evidence`, `-BodyFile` and `-Cluster`.

## Gaps and limits

- No embeddings. `status` lists each local runtime and model cache it checked.
  Nothing was downloaded.
- The section 20 scratch move was a one-time measurement and the moved temp tree
  cannot be re-measured. The probe re-reads the recorded text and says so in its
  detail; it does not pretend to a fresh count.
- Claim extraction is rule based on number plus unit statements. A value without
  a unit, or split across an unusual line break, can be missed.
- Entity extraction is heuristic. The graph is a discovery aid, not proof of
  identity.
- Vault evidence has mtime and ingest time rather than a commit.
- The store is local to one machine. There is no sync, merge or multi-user
  conflict resolution.
- Validation is a lead-run check, not a CI gate.

## Privacy and boundaries

- The store is under `.knowledge/` and git ignored. Vault content is never
  committed.
- The tool makes no network call and downloads no model.
- The probes read repository files only.
- Ingest reads repository docs, release records and the approved vault folder.
  It does not read reader data, sessions, credentials, Suwayomi data or anything
  outside those roots.
- The vault note is the only vault change, and the repository helper writes it.
