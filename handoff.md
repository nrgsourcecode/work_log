# Handoff

Last updated: 2026-12-13

## Where things stand

- This folder is a git worktree of `/var/www/work-log` on branch `signed-tracking`. On 2026-12-13 nikola merged `main` (the Chrome `ExtensionWatch` from 2026-12-11) into it. Claude resolved the one conflict, in `chromeBridgeServer()`, keeping this branch's port-based `BridgeServer`, `testRun()` and `screenshotsPage()`.
- **Uncommitted since that merge (2026-12-13, see below):** the fixes for the "reload the extension" and "boot history" notifications. nikola commits them.
- Test mode also runs `ExtensionWatch` and reads the live tracker's tab file in `/tmp`. If the extension stops reporting, the warning comes twice. The test-mode warning names the worktree's extension folder, but the extension must keep being loaded from `/var/www/work-log`.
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
  - A boot archive keeps each boot's journal facts there too, because journald deletes its oldest files at 4 GB, and because system files can disappear otherwise too (see the 2026-12-13 notes below).
  - The chain heads get RFC 3161 timestamps from DigiCert, then FreeTSA, then Sectigo. These are the only approved authorities.
  - `tools/boot-analyzer` (Rust) reads the journal. Use cargo from `~/.cargo/bin`.
- **Screenshots**
  - Captures the focused window only, as lossless WebP, kept about 3 months within a size budget. Off by default.
  - Capture goes through `setup/gnome-extension`. The limits are set on `public/screenshots.php`.
- **Test mode**
  - `work-log-test.php` runs `src/System/TestRun.php`.
  - It refuses any database whose name doesn't end in `_test`.

## Notification fixes (2026-12-13), uncommitted

**"Chrome is not being tracked / reload the extension", with no new version.**
- One proven cause: a page that shortens its title can cut an emoji in half. JSON carries the half as a lone `\ud83d`, PHP refuses the whole report (HTTP 400), and every heartbeat fails while that tab is in front. After about 2.5 minutes that triggers the warning, and the time goes to the previous tab.
- Fixes:
  - The extension sends `toWellFormed()` titles. It is now version 1.4 in `manifest.json`, so chrome://extensions shows whether the reload took.
  - `TabState::fromJson` repairs such reports too.
- nikola sees the "for N minutes" wording (2026-12-13): reports stopped mid-session, which fits this cause. Not proven to be the only one.

**Boot history: the same "Row N says NTP checked the clock, but the system log has no NTP entry" warning at every boot.**
- What was found: `/var/log/journal` has only the live `system.journal`, with no archived `system@…` files, while `user-1000@…` archives from Dec 2–7 remain (311 MB in all).
  - For those boots only nikola's session entries are left. With autologin they start within 120 s, so the analyzer judged the boot's start as present, found no NTP entry, and flagged every NTP-checked row.
  - nikola didn't clean anything, and no Claude transcript touched the journal. `system.journal` was created 2026-12-05 19:25, and the oldest user archive starts 2026-12-01 11:11, so the boots of Dec 1–5 are the ones affected.
  - Most likely journald deleted the files itself. It deletes oldest-first by when a file starts, and a system file spans many more days than a user file. That is probably because free space once fell under 4 GB (`SystemKeepFree`). The size journald reported at each start shows when: `journalctl -u systemd-journald -o short-iso --no-pager | grep -E 'System Journal'`
- The boot rows themselves are intact. Only the cross-check against the log is gone for those boots. Rebuilding or checking rows against a made-up log was discussed and advised against: the check would then pass on data written here.
- Fixes:
  - `tools/boot-analyzer` judges whether a boot's start is in the log from the system's journal files only (`JournalFile::is_system`, `BootFacts::first_system`). Tests pass (`cargo test --release`), and clippy is clean.
  - `BootHistoryAudit` names rows whose boot start neither the log nor the archive holds in one line ("N rows, from row … to row …, cannot be checked …"). It no longer reports a false NTP problem for each.
  - `BootHistoryWatch` keeps the problems it last notified about in `~/.local/share/work-log/boot-history-notified.json` (`Application::dataDirectory()`). A problem that stays is notified once, not at every start. `--check` still lists everything.
  - The readme is updated (extension, start-of-boot rule, notifications).
- Tests: a scratch script ran the real audit and watch, with a fake analyzer and a fake `notify-send`. All 11 checks pass, and the "before" run reproduces the warning word for word.

**Where these take effect.**
- The live tracker (main) still uses the old MySQL and `journalctl` boot history, so the boot-warning fixes only arrive with this branch's boot history.
- `TabState.php`, `BootHistoryWatch.php`, `background.js` and `manifest.json` differ from main only by these fixes. Copying `BootHistoryWatch.php` to main would also need the extra constructor argument in main's `Application.php`.
- After the extension reaches `/var/www/work-log`, reload it once on chrome://extensions.
- The root service runs a staged copy of `boot-analyzer`, so rebuild it before installing.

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
