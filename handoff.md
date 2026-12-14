# Handoff

Last updated: 2026-12-14

## Where things stand

- This folder is a git worktree of `/var/www/work-log` on branch `signed-tracking`. On 2026-12-13 nikola merged `main` (the Chrome `ExtensionWatch` from 2026-12-11) into it. Claude resolved the one conflict, in `chromeBridgeServer()`, keeping this branch's port-based `BridgeServer`, `testRun()` and `screenshotsPage()`.
- The fixes for the "reload the extension" and "boot history" notifications (2026-12-13, see below) are committed in `9e4cde4`. Nothing is uncommitted.
- Test mode also runs `ExtensionWatch` and reads the live tracker's tab file in `/tmp`. If the extension stops reporting, the warning comes twice. The test-mode warning names the worktree's extension folder, but the extension must keep being loaded from `/var/www/work-log`.
- Nothing from this branch is installed. The live tracker and site blocker run from `/var/www/work-log`. Never run `work-log.php` or `site-blocker.php` from here, because stopping them powers the machine off. Use `php work-log-test.php` (test mode, database `work_log_test`, port 9877) instead.
- The worktree hasn't been renamed yet (`git worktree move`, done by nikola). On 2026-12-14 nikola considered calling it staging instead of `work-log-test`; see "Staging" below.

## Access (2026-12-13)

- Claude Code now runs as `claude-agent`, not `nikola`.
- This worktree is shared with it: group `claude-work`, with default ACLs for nikola, claude-agent and claude-work. claude-agent's `~/.gitconfig` has `safe.directory` for this folder.
- `settings.json` stays nikola-only (mode 600), because it has the MySQL login.
- The directories didn't get setgid, so new files take claude-agent's group. nikola can still edit them through the ACL. To match `/var/www/dating`, run as nikola: `find /var/www/work-log-next -type d -exec chmod g+s {} +`
- Only this worktree is shared. `/var/www/work-log` stays read-only for Claude.
- Launcher (2026-12-14, nikola installs it): `claude_in FOLDER [claude options]` in nikola's `~/.bash_claude`, sourced at the end of `~/.bashrc`. A bare name means `/var/www/NAME`. `dating` and `work_log` call it, with `work_log` opening `work-log-next`. For the new project: `claude_in work-monitor`.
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

## Notification fixes (2026-12-13), committed in `9e4cde4`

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

Decided 2026-12-14:
- Each 3 s observation is locked as soon as it's written. It's classified (project, activity) only when the day is sealed, after 2 days.
- The chain head gets an outside witness: an RFC 3161 timestamp at regular intervals (how often is below), from the boot history's code and authorities. nikola said "I guess so", so it can still be dropped.
- The client gets an Excel file, the summary or the detail, whichever they ask for. This replaces the SQLite files as what's sent.
- Keeping the detail (decided): everything detailed older than 3 months is deleted, counted per day. That covers the 3-second rows, the screenshots and the frequent stamps of those days. nikola invoices within about 2 months, so a client gets about 30 days to challenge, and payment is due in 10 days.
  - No hold for challenges (decided 2026-12-14): nikola settles them quickly, so rows go at 3 months even if a challenge is open.
  - What's left of deleted rows is one hash per batch (for example per minute), computed over salted rows. That's a few MB a year, and enough for the chain to keep checking. All rows of a day go at once, so per-row hashes aren't needed. The salt stops anyone guessing a title from a hash.
  - Kept for good: the signed day summaries, which the invoices rest on, with their stamps, and the old `activity_log` / `window_details` history.
  - Suggested contract wording, matching the rule: "Detailed logs are available on request for 3 months after the day worked."
- Timestamp frequency: nikola wants it raised from every 10–15 min; every minute or every 5 is open. Measured: 0.14–0.36 s per stamp, and about 6 KB per reply with the certificate (1.1 KB without).

Still open:
- How the signatures travel with the Excel file so a client can check it (proposed: a second sheet with each day's signature and timestamps, the public key, and a small checker).

## Split into work-monitor (decided 2026-12-14, not started)

- nikola creates `/var/www/work-monitor`, owned by claude-agent and shared like this worktree, plus a new repository `work-monitor`. Claude splits the project there into three parts in one repository:
  - the tracker (runs as nikola, no wait)
  - the boot checker (root: boot history and timestamps, later the signer for the 3-second rows)
  - the site blocker (root, keeps its 72 hours)
- Each part gets its own entry script, systemd service, install folder and state folder. They share the code for timestamps, signing, the clock, settings and staged updates.
- The first install of the split replaces the site blocker's code. So it goes through `/opt/work-log/pending` and the current 72-hour wait. A fresh install somewhere else would skip the blocker's wait. On its first start, the new code takes over the state in `/var/lib/work-log` (cooling-off times, boot-history keys and chain), the way the `boots` table move works.
- The live tracker keeps running from `/var/www/work-log` until a switch-over at a boot.
- The split is done in PHP (confirmed 2026-12-14). Whether the later signed-tracking proof code (chain, signing, timestamps, the client's checker) is Rust is decided when that work starts.
- As of 2026-12-14 `/var/www/work-monitor` doesn't exist yet; nikola creates it.
- Still open. nikola wants one question at a time, so Claude asks them in this order:
  1. whether to bring the git history along (Claude recommends it; it has no secrets, since `settings.json` was never committed)
  2. copying Claude's notes into work-monitor's own notes folder (sessions started there won't load the work-log ones)
  3. the boot checker's wait (none, 24 h or 72 h; 72 h until nikola decides deliberately)
  4. later, for signed tracking: the stamp frequency (every minute suggested), and Rust for the proof code
- Signed tracking and the staging/test plans below continue in work-monitor once it exists.

## Staging (idea, 2026-12-14, nothing decided)

nikola is thinking of naming this folder staging and running it side by side with the live version. Ideas under discussion:
- Show which version each running program is on (live tracker, root service current/pending, staging).
- Database changes per version: nikola suggested having the service check the latest commit. Claude proposed numbered migrations, recorded in each database, instead.
- Clarified later on 2026-12-14: nikola wants both a staging and a test copy. Staging (a "patch" version) runs beside live on the live database, which it can share because the live database has no 3-second table yet. Test keeps its own database.
- nikola wants to avoid the 3-day wait before going live. That wait applies to root code only (`/opt/work-log`, `StagedUpdate`). Claude proposed starting signed tracking under nikola's own user, signed with its own key and stamped by DigiCert, and having root take over when its version has waited its 72 hours. The wait itself is the site blocker's protection, so it stays. Not decided.
