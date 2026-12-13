# Work Timer

This version of the project was built with [Claude Code](https://claude.com/claude-code). The latest revision I wrote myself is [8baabf3](https://github.com/nrgsourcecode/work_log/tree/8baabf318291785ddf849ddfb260ff581d47948a), from 1 October 2026.

## Installation

Install the Chrome extension from the `setup/chrome-extension` folder (`chrome://extensions` → Load unpacked), then open its Details and switch on **Allow in Incognito**.

The extension reports the url and the title of the focused tab together, in one request, so the two always belong to the same window. For an incognito window it reports `null` for both, and the time is logged as `PRIVATE_BROWSING`. Without **Allow in Incognito** Chrome hides incognito windows from the extension, and time spent in them is logged under the last normal tab instead.

After changing anything in `setup/chrome-extension`, reload the extension on `chrome://extensions`.

Chrome loads an unpacked extension from its folder every time it starts, and drops it without a word once the folder is gone: moving, renaming or deleting this project takes the extension out of Chrome. To catch that, the extension also reports every half minute when nothing has changed, and every report carries the time it was sent (`sentAt`, seconds since the epoch). While Chrome has the focus and the last report is more than a minute and a half old, the work log notifies you, and again every half hour as long as it lasts. A report without the time comes from an older copy of the extension: its urls are still logged, and the notification asks you to reload it.

A page that shortens its own title can cut an emoji in half, which JSON then carries as a lone `\ud83d` that PHP refuses. Until version 1.4 the bridge turned such a report down, so nothing reached the work log while that tab was in front, and after a while it notified that Chrome was not being tracked. The extension now puts `�` in place of the half emoji before sending, and the bridge does the same for a copy that has not been reloaded yet. The version on `chrome://extensions` shows which one Chrome runs.

To read File names from code, the following is required:

- `${activeEditorLong}` in 'Window: Title' setting
- `•` in 'Window: Title Separator' setting

Install this Gnome extension in order to read window details in Wayland:
https://extensions.gnome.org/extension/4724/window-calls/

For screenshots, also install the project's own extension with `bash setup/install-screenshot-extension.sh`, then log out and back in (see [Screenshots](#screenshots)).

Please run this command:  
`bash setup/install.sh`

To install only the two services, run `bash setup/install-services.sh` instead. Both scripts are run as yourself, not with `sudo`. They need a Rust toolchain (`cargo`, from [rustup](https://rustup.rs)) to build the boot analyzer the site blocker service runs.

## Site blocker

The site blocker blocks the sites hard-coded in `src/SiteBlocker/SiteBlocker.php` (chess and Quake) and the ones in the `blockedWebsites` setting: domain names, urls or IP addresses. Its whole point is that unblocking is slow:

- **Adding** a site blocks it within seconds.
- **Unblocking** waits 72 hours. A site taken off `blockedWebsites` stays blocked for 72 hours, and putting it back cancels that. A new version of the site blocker also waits 72 hours, so installing an edited copy is no shortcut. `php site-blocker-status.php` shows what is blocked and when the waiting ends.
- **The waiting time cannot be sped up by setting the clock.** While the computer is on, time only counts as far as the uptime agrees with the clock. Time the computer was off counts once NTP has synchronized the clock after a boot, measured from the last time NTP vouched for, so a clock set back beforehand gains nothing; with NTP switched off it does not count.
- **Nothing is unblocked when something goes wrong.** If the site blocker cannot keep its state, a full disk say, everything still waiting stays blocked. Its waiting list is also kept in memory, so deleting or editing the file while it runs changes nothing.

Because of that, `settings.json` is an ordinary file again: it can only add blocks right away.

How a site is blocked:

- `/etc/hosts` points the domain and its `www.` subdomain at this computer.
- Chrome and Firefox policies block the domain with all its subdomains, also in incognito windows and behind a proxy or VPN extension. Firefox picks a changed policy up when it is restarted.
- IP addresses, such as the router's, are blocked with an nftables rule (TCP except port 53), because `/etc/hosts` cannot block an address.

The site blocker checks all of this every 3 seconds and puts back whatever was changed by hand - in the firewall table too, where a rule added in front of the block is taken out again.

Installation (`setup/install-site-blocker-service.sh`) copies the code to `/opt/work-log/current`, owned by root and kept immutable, so editing this folder does not change what runs as root. Later installs go to `/opt/work-log/pending` and wait out the 72 hours there, the systemd unit with them; the site blocker puts its unit back if it is edited. Symbolic links are refused, since one could point root at a file anyone can change. The service keeps its state in `/var/lib/work-log`. The work log tracker keeps the service enabled and running. Stopping either service by hand powers the computer off (the shutdown guard), so the remove scripts only disable them, and they end with the next reboot. `setup/remove-site-blocker-service.sh` refuses to run while the site blocker still blocks anything.

All of this can still be undone with `sudo`, but it takes several deliberate steps instead of one edit.

## Boot history

`php reboot-history.php` shows when the power button was pressed on each workday, to the second, in Belgrade time. The time zone is fixed in the code (`BootRecord::TIMEZONE`), so neither a PHP upgrade that resets `php.ini` nor `timedatectl set-timezone` moves the times. Only the first boot of each day is recorded: the first one at or after 05:00. An earlier one, working past midnight say, does not count for either day. The 05:00 is in the code (`FirstBootOfDay`), not in `settings.json`, because it decides which boot gets recorded: changing it takes the same 72 hours as any other change to the root-owned code. The `workdayStart` setting only decides which day tracked time belongs to.

How the time is worked out:

- The site blocker service records the boot. It takes when Linux started from the system log entry where NTP first set the clock: timesyncd writes the time it set and the uptime at that moment. From that it subtracts how long the firmware and the boot loader ran, as the firmware itself measured it (`/sys/firmware/acpi/fpdt/boot`). Nothing is hard-coded, so a faster boot shows as it is.
- The clock at boot comes from the motherboard, which can be set to anything in the BIOS; the uptime cannot be set at all. That is why it waits for NTP. Without NTP for 10 minutes, it records what the unchecked clock says, marked as such, and records the boot again if NTP sets the clock later.
- Not the clock as it is later, minus the uptime: NTP corrects an error under 0.4 seconds gradually, and the uptime along with the clock, so that stays off by as much as the clock was.
- `journalctl --list-boots` shows a later time: when the system log started, about 18 seconds after the button.
- The system log is read by `tools/boot-analyzer`, a small Rust program that reads the journal files directly, through their own indexes: every boot in about 70 ms, where `journalctl` took 9 seconds. It prints everything it read about each boot as JSON, and works the time out from it; `tools/boot-analyzer/target/release/boot-analyzer` shows what it says. Its `list-boots` does what `journalctl --list-boots` does, with the same output.
- journald keeps 4 GB of log, about five months, and then deletes its oldest files. So whenever the service starts, it copies what the log says about every earlier boot into the boot archive, a table next to the boots table. Each row has the log's entries for that boot - its first and last entry, the NTP entry, systemd's "Startup finished in 7.966s (firmware) + 3.223s (loader) + ..." and its parts - and the time worked out from them, signed and chained like the boots table. The log is always read first; the archive only for the boots it no longer holds.
- Whenever the service starts, it also records the first boots of the days in the system log that have no row yet, worked out the same way from the log, with the firmware time from systemd's "Startup finished" entry. Without either entry, the first entry the log holds for the boot is used, if it is from the boot's first two minutes. That is judged by the system's journal files alone (`system.journal` and its archives), where the kernel writes from the first seconds: your own files (`user-1000.journal`) can outlive them, and with automatic login your session's first entry also comes within two minutes, so it would pass for the start of a boot whose start, and NTP entry, the log no longer has. The first installation imports every day the log still holds, except the day of the oldest boot if the log has lost its start: an earlier boot that day may be gone too.

Why the rows can be trusted:

- The rows are in the `boots` table, in `/var/lib/work-log/boot-history.sqlite` with the boot archive: an SQLite file apart from the work log's database, that only root can write and anyone can read. Each row is signed with a key only root can read (`/var/lib/work-log/boot-history.key`) and holds the hash of the row before it.
- `reboot-history.php` checks every row against the public key and the row before it, that no row is missing, the newest included, and that each timestamp (below) is of its row as it is now. That takes milliseconds. A row changed, added, or deleted is listed under "Problems" and does not count.
- `reboot-history.php --check` also compares every row with the system log, for as long as it still holds the boot: the row's boot must be in the log, the time must match to 0.1 seconds, and the first boot of every day in the log must have a row. That catches even a row signed by hand with `sudo`. After that it compares them with the boot archive, which shows the row matches what the log said; but the archive is signed with the same key, so only the timestamps can catch a row signed by hand there. It also checks the signature of every timestamp, the archive's included. It takes well under a second, so the work log runs it at its start and then every hour, and notifies you when it finds a problem. It notifies about each problem once: the ones it last found are kept in `~/.local/share/work-log/boot-history-notified.json`, so one that stays is not announced again at every boot, and `--check` still lists them all. Rows of boots whose start the log no longer holds, and the archive has no copy of from before, cannot be checked at all; they are named together in one line.
- Each row is also timestamped from outside the computer. Once a boot is recorded, the service sends the newest row's hash - nothing else from the row - to a timestamp authority: DigiCert, or when it cannot be reached FreeTSA, then Sectigo. The authority signs the hash together with its own time (RFC 3161). Each row holds the hash of the one before it, so that covers every earlier row too. The boot archive's newest row gets one the same way. No key on this computer can make a timestamp. So a row made or changed later, even one signed by hand with `sudo`, either no longer matches its timestamp or has one from when it was made. `reboot-history.php` shows it next to every day: "timestamped by DigiCert at 08:49:03".
  - Offline, rows are recorded and signed as before. They get their timestamp once the computer is back online: the service tries again every 5 minutes. A row still without one a day after it was recorded is listed under "Problems".
  - The authority sees only the hash, and the address and time of the request, which is roughly when the computer was turned on.
  - The authorities' certificates are kept with the code (`src/BootHistory/timestamp-authorities.pem`), not taken from the system, where anyone with `sudo` could add one.
  - The timestamps are in the `boot_timestamps` table. Anyone can check one without this code, for row 163 say. Take the row's `hash` from the `boots` table, then:

    `sqlite3 /var/lib/work-log/boot-history.sqlite "SELECT token FROM boot_timestamps WHERE table_name = 'boots' AND row_id = 163" | base64 -d > token.tsr && openssl ts -verify -digest HASH -in token.tsr -CAfile src/BootHistory/timestamp-authorities.pem -partial_chain`

    Once the authority's certificate has expired, also pass `-attime` with the timestamp's time in seconds since the epoch.
- Any program can write a system log entry that looks like timesyncd's, so only entries the log itself marks as coming from the timesyncd service, or from systemd, are believed.
- The code that records boots is the root-owned copy, the boot analyzer included, so changing it takes the same 72 hours as changing the site blocker.
- With `sudo` a row could still be signed by hand, but that is a deliberate act, not an edit, and its timestamp shows when it was made.
- It cannot tell a finger from a timer: a BIOS power-on alarm or Wake-on-LAN would count as a press.

The service creates the file itself. The table used to be in the work log's MySQL database: on its first start, the new version moves the rows from there as they are - the signatures cover the values, not the database, so they still hold - and checks they arrived unchanged before it records anything. Until then, during the 72 hours before it takes over, `reboot-history.php` and the work log still read the rows in MySQL. Once `reboot-history.php` shows them from the new file, the MySQL table can be dropped: `DROP TABLE boots;`.

## Screenshots

The tracker can take a screenshot of the focused window at a random moment in every 10 minutes, as Upwork's work diary does: a moment that can't be told in advance can't be prepared for. It skips the moment while you are idle, while the screen is locked, or in an incognito Chrome window, and picks another one in what is left of the 10 minutes.

- They are off until you switch them on at http://127.0.0.1:9876/screenshots.php, served by the tracker's own web server. That page also sets the limits: the interval, how many months to keep them (3 by default, enough to check the last invoice or two), and at most how many GB (5 by default). It saves them in the `screenshots` section of `settings.json`, and the tracker uses them within seconds.
- Limits that would delete screenshots ask first, saying how many and from when. The limits apply even while screenshots are off.
- Each screenshot is a lossless WebP file, about 200 KB for a maximized window. Every character stays readable, at about the size of a lossy one. They are kept in `~/.local/share/work-log/screenshots`, which only you can read. That is not in the project folder: it is under `/var/www`, which nginx serves. `screenshots.directory` in `settings.json` puts them elsewhere.
- An index in the same folder (`screenshots.sqlite`) keeps, for each one, when it was taken, which window it was (`window_details`) and its SHA-256. The limits delete the files, not the rows, so a deleted screenshot still shows that one was taken, and what it was. The signed tracking will put the hash in its chain.
- On Wayland only GNOME Shell itself can take screenshots, so the tracker asks the "Work Log Screenshot" extension (`setup/gnome-extension`). Any program running as you, outside a sandbox, could ask it too, as it can ask Window Calls for every window's title; Flatpak and Snap apps cannot reach it.
- The page answers only at `127.0.0.1` and `localhost`, and saves only forms sent from itself: any website open in the browser could otherwise send it one.

## Test mode

To try a change before it is installed, run a second copy of the code, in its own folder, beside the installed work log: `php work-log-test.php`. It tracks into a test database and keeps everything else apart, so the real records are never touched.

- It only uses a database whose name ends in `_test`, such as `work_log_test`: point `db.database` in that folder's `settings.json` at one. It refuses any other, when it starts and on every connection, so changing the setting while it runs stops it. A copy of the real database to start from: `mysql -e 'CREATE DATABASE work_log_test' && mysqldump --single-transaction work_log | mysql work_log_test`. Not `work-log.sql`: it starts by dropping `work_log`.
- Its pages are on port 9877, such as http://127.0.0.1:9877/screenshots.php. The Chrome extension keeps posting to the installed work log, on 9876, and the test mode reads the tab it reports from the same file.
- Its screenshots go to `~/.local/share/work-log-test/screenshots`, whatever `settings.json` says, with the limits set on its own page. Errors show as "Work log test: an error occurred", and are logged in `work-log.txt` in its folder.
- It leaves out what the installed work log already does, and what a second copy would only get in the way of: it does not power the machine off when it is stopped, keep the site blocker running, remind about the Upwork timer, or watch the boot history. Ctrl+C stops it, and its page server with it.
- Run `work-log-test.php` in the test folder, not `work-log.php`, which is the installed tracker.

## Structure

No framework and no dependencies: `bootstrap.php` registers an autoloader for the `WorkLog\` namespace (`src/`) and returns the `Application`, which builds the objects the entry scripts need.

Entry scripts:

- `work-log.php` – the activity tracker (user service)
- `work-log-test.php` – the activity tracker in test mode, against a test database (see Test mode)
- `site-blocker.php` – the site blocker, which also records every boot (system service, runs as root). It only runs from the installed copy in `/opt/work-log`.
- `site-blocker-status.php` – prints what the site blocker blocks and when the waiting ends
- `reboot-history.php` – prints when the power button was pressed on each workday, and any problem with the records. `--check` also compares them with the system log, and checks the timestamps' signatures.
- `public/chrome-url-bridge.php` – receives the focused tab from the Chrome extension. `public` is the only folder the built-in web server serves.
- `public/screenshots.php` – the screenshots page: what is kept, and the limits

Classes in `src/`:

- `Tracking` – the main loop (`ActivityTracker`), working out what is on screen (`ActiveWindowResolver`), patterns, and the database tables
- `Tracking/Handler` – what is special about the windows of one application (Chrome, VS Code / Cursor, DBeaver). To support another application, add a `WindowHandler` and list it in `Application`.
- `Chrome` – the bridge between the extension and the tracker, and the notification when the extension stops reporting (`ExtensionWatch`)
- `Desktop` – GNOME: window list, idle time, notifications, shell theme
- `Accessibility` – closes GNOME Settings when its "Add User" dialog is opened
- `Upwork` – the reminder to start or stop the Upwork timer
- `Screenshots` – taking them (`ScreenshotTaker`, from the extension through `ScreenshotCamera`), keeping them within the limits (`ScreenshotStore`, `ScreenshotLimits`), and the page (`LimitsPage`)
- `SiteBlocker` – the site blocker: the cooling-off (`CoolingOff`, `TrustedClock`), staged versions (`StagedUpdate`), and one `BlockEnforcer` per way of blocking (hosts file, Chrome, Firefox, firewall)
- `BootHistory` – recording the first boot of each workday (`FirstBootOfDay`): measuring the current one (`BootRecorder`, `FirmwareTimer`), reading boot times from the system log (`JournalBoots`, `BootFacts`) and keeping them after the log deletes them (`BootArchive`), the boots table in SQLite (`BootTableMove`, which also moved it there from MySQL), the signed chain of rows (`BootChain`, `BootSignature`), timestamps from outside (`BootTimestamper` and `TimestampAuthority` get them, `BootTimestamps` keeps them, `TimestampToken` and `TimestampVerifier` read and check them), and checking it (`BootHistoryAudit`, and `BootHistoryWatch`, which notifies from the work log)
- `System` – running commands, the clock, files, the shutdown guard, the root service's loop (`RootService`), keeping that service running, and the test mode (`TestRun`)
- `Config`, `Logging`, `Database`, `Report` – settings, `work-log.txt`, MySQL and SQLite, the reboot history and the site blocker status

`tools/boot-analyzer` is the Rust program that reads the system log for the boot history (`src/main.rs`, how the boot times are worked out in `src/boots.rs`, the journal file format in `src/journal.rs`), with `list-boots` beside it. No dependencies; `cargo test` runs its tests.
