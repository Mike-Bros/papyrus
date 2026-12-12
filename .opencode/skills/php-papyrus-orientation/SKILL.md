---
name: PHP Papyrus Orientation
description: Orient a new lead session on the PHP Papyrus repository and hand work off cleanly when the lead brief nears its limit or compaction occurs.
---

# PHP Papyrus orientation

Load this skill at the start of any new lead session and before handing work to a new orchestrator. The repository is authoritative for code, tests, decisions and evidence; the vault is authoritative for distilled context. Do not assume prior chat is available.

## 1. Read before acting

1. Call `lead.brief` and `lead.digest` through `tools.openchamber` inside an `execute` script. Treat the brief as the primary source of current state and the digest as the user-facing summary.
2. Read the PHP vault machine index by keyword, never the whole folder:
   `<vault-root>\PHP Papyrus\index.json`
   plus `00 Index.md` and `Retrieval guide.md` in the same folder. Grep for the task at hand rather than bulk loading the vault.
3. Read the untracked `AGENTS.md` as local operating rules only. Its release details are stale, so verify release state elsewhere.
4. Read named repo docs as needed: `README.md`, `docs/RELEASE-STATUS.md`, `docs/TRANSLATING.md`, `docs/ENGINEERING-NOTES.md`, `docs/SECURITY.md` and `docs/INSTALL.md`. Use `docs/ENGINEERING-NOTES.md` for subsystem lessons before changing code.
5. Verify live facts with read-only checks such as `git status`, `git log -1`, `VERSION`, `docs/RELEASE-STATUS.md` and `ROADMAP.md`. Identify the tree and instance the work concerns before touching runtime state.
6. Read the primary code and docs directly before deciding. Worker summaries are inputs, not a substitute for reading README.md, ROADMAP.md, CHANGELOG.md, docs/RELEASE-STATUS.md, docs/TRANSLATING.md, docs/SECURITY.md, docs/INSTALL.md and the code paths in question. Do not infer completion from a process start, a test exit code or a commit subject. Read back artifacts, database rows, pages or screenshots.

## 2. Standing rules

- Work in the repository root, written here as `<repo-root>`. Do not load its parent folder, which holds unrelated papyrus data.
- `AGENTS.md` is untracked local guidance, not a product doc. Its release state is stale; trust `docs/RELEASE-STATUS.md` and the records under `releases/` instead.
- No real user name, home path, address, IP address, credential or reader data in tracked files, fixtures, comments, screenshots or commit messages. Use `C:\Users\<you>`, `%LOCALAPPDATA%`, `C:\Papyrus` and RFC 5737 `192.0.2.x` examples.
- Never prompt for a Suwayomi password. Windows PHP cannot mask console input.
- Never set `QUEUE_CONNECTION=sync`; it makes `CheckLibrary` stop its re-booking chain early and falsely appear complete.
- No em dashes or en dashes anywhere in code, docs, prompts or commit messages.
- Commits stay local. Pushes, CI runs, installer and build actions, and release or publication work need explicit owner approval.
- Six gates are the operational list: the full `artisan test`, PHPStan, Pint, the dash checker, the machine-detail checker and its self-test. CI runs only the first three. PHPStan level 7 analyses `app/` and `packaging/`, not `tests/`.
- The checkout needs both `queue:work` and `schedule:work`. Check their state without changing it first; one alone is not a working queue.
- Model routing is agreed: `opencode-go/subq-savant-1.4-free` with variant `max` is primary for main work while it is free unlimited. Owner correction 2026-12-10: use `opencode-go/hy4-flash` with variant `high` or `opencode-go/muse-ember-1.1-free` with variant `max` for review and audit of large chunks. `opencode-go/deepseek-v4.1-flash` remains the fallback for judgement and writing. Muse Ember 1.1 Free is zero cost until 2026-12-15 midnight; the owner named the OpenCode Go variant on 2026-12-11. Record any deviation from SubQ max in the brief.
- Vault first: grep the vault index before citing any slice.
- Vault scratch body files and helper scripts may use `D:\AppData\Local\Temp\opencode` as well as the approved C: temp folder. Only files this project creates there are in scope; every other file in that folder stays untouched.
- One vault note per accepted slice, written before that slice closes. Never batch vault writes to the end. A slice is not done until the repo doc, the vault note, and the readback all exist.
- Use the vault to keep context lean. Read the index first, grep for keywords, open only matching notes, never bulk load the folder, and never rely on prior chat as the source of state.
- Repository docs stay authoritative. Update the relevant doc when state changes and read back every write.
- Review returned proof against source before accepting it. A green gate, a passing exit code or a commit subject is not proof by itself.

## 3. Current phase framing

Version 1.7.1 is published, tagged `v1.7.1` at `e017d0b`, with recorded suite, gate, sandbox, installer hash and CI evidence in `docs/RELEASE-STATUS.md` and `releases/1.7.1.json`. The community translation workflow in `docs/TRANSLATING.md` is proposed and blocked until Phase 1 tooling exists, so the current catalogs are AI drafts and community contributions stay closed. The PHP Obsidian vault area and this skill are new setup, not product changes. Installer signing stays deferred; distribution uses published SHA-256 hashes and the MIT licence. Cleanups were recorded on 2026-12-07, 2026-12-10 and 2026-12-11; read `docs/ENGINEERING-NOTES.md` sections 19 and 20 and the vault cleanup notes before claiming storage state. `ROADMAP.md` still calls 1.5.9 the current release, so treat it as stale for release state. Do not claim closure beyond recorded evidence.

## 4. Handoff trigger

Offload to a new orchestrator when any of these is true:

- `lead.brief` is near its limit.
- A compaction or context-degraded notice appears.
- The session has become too long to reason reliably.
- The owner explicitly asks for a handoff.

Before offloading, condense the brief to the goal, approved decisions, current strands, exact next actions and boundaries. Drop history and stale session IDs, archive finished sessions, and write a short vault note if the state changed.

## 5. Create the new orchestrator

Use `tools.openchamber` inside an `execute` script:

1. `session.create` with `directory` set to `<repo-root>`, a short title, `ownWork: true` and `returnResult: true`, plus a model only once the owner has agreed the routing.
2. Mark other active agents idle or finished first so two orchestrators do not own one strand.
3. Begin the prompt with `Load @php-papyrus-orientation before any other action.` and follow it with the handoff payload below.
4. Verify with `session.status` that the new session is busy. Update `lead.brief` and `lead.digest` with the new session ID and a short handoff summary.

Handoff payload: current goal and exact instruction; approved decisions and what is not approved; current HEAD, version, origin and CI state; open strands with session IDs and status; exact next actions; recently changed files or docs; vault and evidence paths; residual gaps and phase status; model, push, data and boundary rules; anything half done.

## 6. After handoff

End the old orchestrator turn. Do not keep working in parallel on the same strand. If a worker goes idle, resume it with `session.send` from its saved state. The new orchestrator must load this skill first and continue from the brief, the vault and the handover, not from chat history.
