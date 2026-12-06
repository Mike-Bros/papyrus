# Running Papyrus without installing it

The portable shape: a folder you copy anywhere and run. No installer, no registry, no administrator
rights.

> **Release status (2026-12-06).** 1.6.0 is published, including a portable zip
> with a SHA-256 sidecar. The 1.6.0 zip was built, content and hash verified, and its
> uploaded copy was downloaded again with a matching SHA-256; its C: clean-guest run
> passed on 2026-12-06, and the D: run below remains 1.5.6 evidence. See
> [RELEASE-STATUS.md](RELEASE-STATUS.md).

---

## Clean-machine evidence: 1.6.0 C: run passed

The 1.6.0 portable zip was run on a clean Windows Sandbox guest on 2026-12-06 from
`C:\Papyrus Portable\Papyrus`, a path with a space. The guest verified the archive against the
host SHA-256, extracted it, started the portable launcher, created `papyrus-data` beside the
program folder, registered a reader, added and trusted the Keiyoushi store, installed
MangaTaro 1.6.2, searched One Piece, opened chapter 1 of 1,207, and loaded a real page from the
reader. The layout check passed with no `%LOCALAPPDATA%\Programs\Papyrus`, no
`%LOCALAPPDATA%\Papyrus`, no Start Menu entry and no uninstall entry.

The app and its database, Suwayomi instance, extension and page fetches all ran inside the
guest. The account and UI flow were driven by Playwright from the host through a local proxy
because synthetic input cannot reach the guest's file picker or keyboard reliably; the
desktop shortcut and `Papyrus.cmd` were created, but this run started the launcher directly
without `--open`. The 1.5.6 runs below remain the shortcut and second-volume evidence. This is
acceptance evidence, not a gate pass. The UI session is
`build/portable-sandbox-results/session-20261206-093716-c`; the layout session is
`session-20261206-095906-c`.

### 1.5.6 C: and D: runs passed

The 1.5.6 portable zip was built from `8a398ab` on 2026-11-05 at 299,506,107 bytes with 10,245
entries and SHA-256 `bc8cd08c383bc8c2c47f6d51fae31c1c4411a99cbaa9b5449e17b28aeb685409`. The
sidecar matches, the archive is published with the 1.5.6 release, and the build verified that it
carries no `.env`, database or storage tree.

The 1.5.6 zip was run on a clean Windows Sandbox guest twice on 2026-11-05: once from
`C:\Papyrus Portable\Papyrus`, a path with a space, and once from `D:\Papyrus` on a 4 GB
VHD-backed second volume. Both runs verified the archive hash, extracted it, started through
`Papyrus.cmd`, created `papyrus-data` beside the program folder, registered a reader, trusted a
store, installed MangaTaro, searched One Piece, read chapter 1 of 1,203 with a real page, and
passed the layout check with no `%LOCALAPPDATA%` install, no Start Menu entry and no uninstall
entry. The D: run reports `separate_volume=True` in `portable-layout.txt`. This is manual
acceptance evidence, not a gate pass. The release worktree sessions
`build\portable-sandbox-results\session-20261105-145005-c` and
`session-20261105-145450-d` hold the screenshots and logs.

The 1.5.1 archive was also run twice, on 2026-10-29, from the same two layouts. That archive was
not published, and those runs are history rather than the current evidence. Its hash was:

```text
sha256  0a430b7a9ad293ba33343cb55950c667a1c82642f5f044ea913ee25d2191efab
size    321,034,901 bytes
```

What is true today:

| | |
| --- | --- |
| The data location rule | implemented and tested |
| The 1.6.0 archive builder | built and content/hash verified on 2026-12-06; the uploaded copy was re-downloaded with a matching SHA-256 |
| An archive anyone can download | **yes, 1.6.0 with a SHA-256 sidecar** |
| A clean first launch with source reading | **1.6.0 passed on C: on 2026-12-06; D: remains 1.5.6; 1.5.7 through 1.5.9 clean-machine not repeated** |

The 1.6.0 zip was built from `bf86488` at 300,346,519 bytes with SHA-256
`c7b6ec90c7cfddd0395dc16e383b7cfcaed85280eb476c47d752fedb569c16d0`. The uploaded copy was
downloaded again and its SHA-256 matches. Its C: clean-guest run passed on 2026-12-06; its D:
run remains the 1.5.6 evidence.

The 1.5.7 zip was built from `633eb85` at 299,842,534 bytes with 10,388 entries, SHA-256
`3f4c34d92896aff61bc1d7322b374dc530986e56ab81909ad448a97279076a9a`. It was unpacked and
walked locally in Portuguese with a minted account, and its stop printed the localized
sentence. The 1.5.6 C: run logged the launcher's warning that temporary uploads would reach 102 characters,
close to the 260-character limit; it did not block the run. The guest's Storage cmdlets returned
no volume facts, so both layout files leave the volume fields blank. The D: VHD is proven by the
diskpart output in `portable.log`, which records the create, attach, format and drive-letter
assignment.

The 1.5.1 archive was not published. Its two runs prove that build on two clean volumes; the
1.6.0 C: run and the 1.5.6 C: and D: runs are the current evidence, though none covers every
Windows configuration.
The 1.5.0 install tree passed the Windows Sandbox gate on run 19 (86 checks, 0 failures, including
a real source page read), and the 1.5.1 setup passed the manual sandbox on 2026-10-29. Those prove
the installer, not the portable zip.

---

## What portable means here

Two shapes, and they differ only in where things go.

| | Installed | Portable |
| --- | --- | --- |
| Program | `%LOCALAPPDATA%\Programs\Papyrus` | anywhere you like |
| Data | `%LOCALAPPDATA%\Papyrus` | `papyrus-data`, **beside the program folder** |
| Registry | none | none |
| Administrator rights | not needed | not needed |
| Uninstall | Control Panel | delete the folder |

The rule is one line in
[`packaging/launcher/src/DataLocation.php`](../packaging/launcher/src/DataLocation.php):

```php
$portable = dirname($root).DIRECTORY_SEPARATOR.'papyrus-data';
```

**Beside the folder, not inside it.** Put Papyrus in `D:\Apps\Papyrus` and your library goes in
`D:\Apps\papyrus-data`. That is deliberate: a reader who copies the program to a USB stick gets one
thing to copy, and one thing to be careful not to delete.

An installed copy goes to `%LOCALAPPDATA%` instead, because that is where the installer put the
program and the reader expects their data in one predictable place.

---

## Running the portable shape today

You can assemble one from a build. This is a developer route, not a reader route. Run the steps in
order; the install build deletes and recreates its output directory.

```
php packaging/runtime/stage-frankenphp.php
php packaging/runtime/stage-runtime.php
php packaging/runtime/build-install.php ^
    --frankenphp=<frankenphp-windows-x86_64.zip> ^
    --jar=<Suwayomi-Server-v2.4.2366.jar>
php packaging/installer/build-portable.php
```

That produces `build/install`, the common install tree used by the installer and portable builder.
It is not itself a verified portable download. The portable builder writes a zip and hash sidecar to
`build/dist`. For a safe validation build, pass an isolated absolute `--into` directory to
`build-install.php`, then pass that same directory as `--install` to both packaging scripts and use a
separate `--out` directory. Never use the active installation or a reader data directory as a build
target.

The launcher is designed to create `papyrus-data` beside the folder, generate its own `.env`, apply
migrations and start. The 1.5.6 clean-machine path was run on C: and D: on 2026-11-05 and read a
real source page in both sessions.

---

## What is not proven yet

Two things, in the order they would bite.

**1. Default ports still limit side-by-side copies.** The queue and scheduler lookups now match the
data directory and role, so one copy no longer claims another copy's workers. The web and Suwayomi
health lines are port probes: a second copy can adopt the Suwayomi already on 4567 and a responding
web server on 8000. Those lines do not prove the responding server belongs to that copy.
`PAPYRUS_APP_PORT` and `PAPYRUS_SUWAYOMI_PORT` let an install use other ports, but the health probes
still answer for whatever is listening. See the current distinction in [ROADMAP.md](../ROADMAP.md)
and the investigation in [ENGINEERING-NOTES.md](ENGINEERING-NOTES.md).

**2. The default ports are fixed.** Port 8000 for the app and 4567 for the manga server. Set
`PAPYRUS_APP_PORT` and `PAPYRUS_SUWAYOMI_PORT` before starting to change them; the installer and
the shortcuts do not do it for you. Two Windows accounts on one machine collide on the defaults,
and a portable copy alongside an installed one collides unless one of them is moved. The documented
behaviour for two copies is: stop the other one.

---

## Troubleshooting

Most of this assumes you have assembled the folder yourself.

### Inside the sandbox, Papyrus is not at `papyrus.test`

**This one is not a fault and cannot be fixed.** `papyrus.test` is a *host* name: a line in this
machine's hosts file pointing at `127.0.0.1`, served by Herd's nginx on port 80 of this machine. A
Windows Sandbox guest is a separate machine with its own hosts file and its own network stack, and it
has no route to this machine's port 80. A browser inside the guest asking for `papyrus.test` gets
`ERR_CONNECTION_REFUSED`, which is the correct answer.

Inside the guest, with the gate's configuration:

| | |
| --- | --- |
| Papyrus | `http://127.0.0.1:8402` |
| Suwayomi's own WebUI | `http://127.0.0.1:4571` |

Both are loopback *inside the guest* and both work. Worth stating plainly because the failure is
confusing: **Suwayomi's WebUI being fine tells you nothing about whether Papyrus is up.** They are
two different processes on two different ports, and a reader who opens the Suwayomi tab, sees it
working, and concludes the install is fine has checked the wrong one. Open the app's port.

`build/sandbox/run-in-sandbox.ps1` says the same thing in its own header, for anyone who opens the
gate rather than this document.

### "Papyrus is not installed under this launcher"

From `status`, when nothing this copy started is running. It is not an error, and it is not the
program missing: it means no process belongs to *this* folder. Either nothing is running, or
something else is, which is [the confusing case](#two-copies-report-each-others-health).

### `health` says everything is fine but the page will not load

Check `health`'s `database` line first. If it names a path you do not recognise, `health` is
describing a different install. See below.

### `FAIL database not created yet at <path>`

The data directory has not been made. It is created on first **start**, not on `status` or `health`,
which are read-only. If a start has been attempted and this persists, the launcher could not write
there: check the path exists and is writable, and that it is beside the program folder rather than
inside it.

### Two copies report each other's health

The known defect above. To tell which is which, look at the `database` line: each copy names its own
path, and they differ. Or stop everything and start only the one you want.

### A space in the folder path

Works, and is tested, and is the default for every Windows profile. Several defects in this project's
history were specifically about quoted paths, so if a portable launch fails on a path with a space in
it that does not fail anywhere else, that is worth reporting rather than working around.

### Antivirus on a freshly copied folder

The same failure as the installer, for the same reason: security software scans a newly written
623 MB folder and for that window refuses to execute anything in it. Papyrus probes its own
interpreter before starting and will name the file it could not run. Wait a minute, or exclude the
folder. See
[INSTALL.md](INSTALL.md#papyrus-did-not-start-the-lines-above-say-why).

### Moving the folder after first run

Don't, without moving `papyrus-data` with it. The database path is recorded in the generated `.env`
as an absolute path, so a moved program will look in the old location and find nothing. Moving both
folders together and editing `DB_DATABASE` in `papyrus-data\.env` is the route.

---

## Related

- [INSTALL.md](INSTALL.md), the installer, which is what a reader should use today
- [DISTRIBUTION.md](DISTRIBUTION.md), which argues portable should be built first
- [ROADMAP.md](../ROADMAP.md), where the zip stands