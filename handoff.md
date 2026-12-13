# Handoff

Last updated: 2026-12-13

## Where things stand

- This folder is a git worktree of `/var/www/work-log` on branch `signed-tracking`. On 2026-12-13 nikola committed both branches: `89829e7` here and `8bf870d` on `main`, which holds the Chrome `ExtensionWatch` from 2026-12-11.
- **`git merge main` is in progress.** The only conflict was in `src/Application.php` (`chromeBridgeServer()`). Claude resolved it on 2026-12-13:
  - It keeps this branch's version: `BridgeServer` takes a port, and test mode uses 9877.
  - It keeps `testRun()` and `screenshotsPage()`, which main's side of the conflict would have dropped.
  - It uses main's `chromeExtensionPath()` helper.
  - It passes `php -l`, and the bridge and `ChromeHandler` construct fine.
  - Still to do (nikola): `git add src/Application.php` and commit the merge.
- After the merge, test mode also runs `ExtensionWatch` and reads the live tracker's tab file in `/tmp`. If the extension stops reporting, the warning comes twice. The test-mode warning names the worktree's extension folder, but the extension must keep being loaded from `/var/www/work-log`.
- Nothing from this branch is installed. The live tracker and site blocker run from `/var/www/work-log`. Never run `work-log.php` or `site-blocker.php` from here, because stopping them powers the machine off. Use `php work-log-test.php` (test mode, database `work_log_test`, port 9877) instead.
- The planned rename to `/var/www/work-log-test` (`git worktree move`, done by nikola) hasn't happened yet.

## Access (2026-12-13)

- Claude Code now runs as `claude-agent`, not `nikola`.
- This worktree is shared with it: group `claude-work`, with default ACLs for nikola, claude-agent and claude-work. claude-agent's `~/.gitconfig` has `safe.directory` for this folder.
- `settings.json` stays nikola-only (mode 600), because it has the MySQL login.
- The directories didn't get setgid, so new files take claude-agent's group. nikola can still edit them through the ACL. To match `/var/www/dating`, run as nikola: `find /var/www/work-log-next -type d -exec chmod g+s {} +`
- Only this worktree is shared. `/var/www/work-log` stays read-only for Claude.
- Test mode reads `settings.json` and the GNOME session, so nikola probably has to start it.

## Built on this branch (2026-12-07/08), committed 2026-12-13, not installed

- **Boot history**
  - The signed, hash-chained `boots` rows move out of MySQL into `/var/lib/work-log/boot-history.sqlite`.
  - A boot archive keeps each boot's journal facts there too, because journald deletes its oldest files at 4 GB.
  - The chain heads get RFC 3161 timestamps from DigiCert, then FreeTSA, then Sectigo. These are the only approved authorities.
  - `tools/boot-analyzer` (Rust) reads the journal. Use cargo from `~/.cargo/bin`.
- **Screenshots**
  - Captures the focused window only, as lossless WebP, kept about 3 months within a size budget. Off by default.
  - Capture goes through `setup/gnome-extension`. The limits are set on `public/screenshots.php`.
- **Test mode**
  - `work-log-test.php` runs `src/System/TestRun.php`.
  - It refuses any database whose name doesn't end in `_test`.

## Signed tracking: not started

Signed tracking is the goal of this branch: append-only rows every 3 s, signed by the root service, sealed into signed summaries after 2 days, so a client can see the time wasn't edited.

No code for it exists yet. Agreed so far:
- One table per client, with no gaps that reveal other work.
- Two SQLite files per client: a summary per day and activity, and a detail file per day and window.
- The user's own projects and idle time stay private.
- The old data gets signed once the new tables exist.

Still open:
- Whether the chain head gets an outside witness (the RFC 3161 code could do it every 10–15 min).
- Confirming that observations are locked when written, and classified only when the day is sealed.
