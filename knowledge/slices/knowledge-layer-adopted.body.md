The accepted slice adds a local machine layer beside the vault: a hashed append-only evidence store, a typed claim graph and graph plus keyword retrieval, adapted from the augur design with Papyrus defaults. The tool is `tools/knowledge/papyrus_knowledge.py`; the store is `.knowledge/knowledge.db`, which is git ignored. Nothing was uploaded, no model was downloaded and no reader data or credential was read.

## What is in the layer

- `evidence`: one row per exact byte sequence, keyed by SHA-256 over the file bytes.
- `claims`: typed statements with source path, line, quote, confidence and provenance.
- `validations`: one row per probe result against one claim.
- `entities` and `relations`: the typed graph with `proves`, `contradicts`, `supersedes` and `named_by`.
- FTS5 over the evidence text, plus one graph hop from the matching claims and entities.

SQLite triggers refuse content updates and deletes on evidence and claims. A changed file creates a new row, marks the old one superseded and links the two.

## The validator

It re-reads three local sources: `releases/1.7.1.json`, the 1.7.1 bullet in `docs/RELEASE-STATUS.md`, and section 20 of `docs/ENGINEERING-NOTES.md`. The claim set covers the installer and portable hashes and sizes, the container digest, the signed state, 3,243 suite tests with 57,910 assertions, 89 sandbox checks with 0 failures, and the scratch move of 2,044 entries, 2,678 files and 573.79 MiB with 12 credential entries excluded.

Each claim is reported as `match`, `mismatch` or `unverifiable`. When two probes disagree about the same key the claim is `unverifiable`, never silently one value. The validator never invents a value and never writes to a source. It is a lead-run check, not a CI gate.

## Per-slice workflow

1. Finish the repository change and its evidence.
2. Write the body, then emit the manifest with `py tools/knowledge/papyrus_knowledge.py --db .knowledge/knowledge.db slice ...`.
3. Run the printed `tools/vault-note-php.ps1` command with `-DryRun` first, then apply it.
4. Run `ingest`, `validate`, `query` and `status`.
5. Resolve or record every mismatch before closing the slice.
6. Keep `.knowledge/` out of git.

## What is proved

- Re-ingest is idempotent and a changed file supersedes without overwriting.
- Content updates and deletes are refused by the store.
- All four relations exist; a mismatch validation creates a `contradicts` edge.
- The validator re-reads the release record, the release bullet and the section 20 record.
- The slice writer is idempotent and guarded, and prints this repository's helper syntax.
- Ten standard library tests pass.

## Gaps

- No embeddings. `status` lists the local runtime and cache checks it made. Nothing was downloaded.
- The section 20 scratch measurement cannot be re-measured because the moved temp tree is gone. The probe re-reads the recorded text and says so.
- Claim extraction is rule based and entity extraction is heuristic.
- Vault evidence has mtime and ingest time, not a commit.
- The store is local to one machine with no sync or merge.

Related notes: [[Vault first protocol]], [[Six gates]], [[Release 1.7.1 evidence]], [[Retrieval guide]], [[Security boundaries]], [[Obsidian memory integration]].
