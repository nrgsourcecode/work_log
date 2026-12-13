# Work Timer

This version of the project was built with [Claude Code](https://claude.com/claude-code). The latest revision I wrote myself is [8baabf3](https://github.com/nrgsourcecode/work_log/tree/8baabf318291785ddf849ddfb260ff581d47948a), from 1 October 2026.

## Installation

Install the Chrome extension from the `setup/chrome-extension` folder (`chrome://extensions` → Load unpacked), then open its Details and switch on **Allow in Incognito**.

The extension reports the url and the title of the focused tab together, in one request, so the two always belong to the same window. For an incognito window it reports `null` for both, and the time is logged as `PRIVATE_BROWSING`. Without **Allow in Incognito** Chrome hides incognito windows from the extension, and time spent in them is logged under the last normal tab instead.

After changing anything in `setup/chrome-extension`, reload the extension on `chrome://extensions`.

Chrome loads an unpacked extension from its folder every time it starts, and drops it without a word once the folder is gone: moving, renaming or deleting this project takes the extension out of Chrome. To catch that, the extension also reports every half minute when nothing has changed, and every report carries the time it was sent (`sentAt`, seconds since the epoch). While Chrome has the focus and the last report is more than a minute and a half old, the work log notifies you, and again every half hour as long as it lasts. A report without the time comes from an older copy of the extension: its urls are still logged, and the notification asks you to reload it.

To read File names from code, the following is required:

- `${activeEditorLong}` in 'Window: Title' setting
- `•` in 'Window: Title Separator' setting

Install this Gnome extension in order to read window details in Wayland:
https://extensions.gnome.org/extension/4724/window-calls/

Please run this command:  
`bash setup/install.sh`

To install only the two services, run `bash setup/install-services.sh` instead. Both scripts are run as yourself, not with `sudo`.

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
- Whenever the service starts, it also records the first boots of the days in the system log that have no row yet, worked out the same way from the log, with the firmware time from systemd's "Startup finished" entry. Without either entry, the first entry the log holds for the boot is used, if it is from the boot's first two minutes. The first installation imports every day the log still holds, except the day of the oldest boot if the log has lost its start: an earlier boot that day may be gone too.

Why the rows can be trusted:

- The rows are in the `boots` table. Each row is signed with a key only root can read (`/var/lib/work-log/boot-history.key`) and holds the hash of the row before it.
- `reboot-history.php` checks every row against the public key and the row before it, and that no row is missing, the newest included. That takes milliseconds. A row changed in DBeaver, added, or deleted is listed under "Problems" and does not count.
- `reboot-history.php --check` also compares every row with the system log, for as long as it still holds the boot: the time must match to 0.1 seconds, and the first boot of every day in the log must have a row. That catches even a row signed by hand with `sudo`. It takes about a second, so the work log runs it at its start and then every hour, and notifies you when it finds a problem.
- Any program can write a system log entry that looks like timesyncd's, so only entries the log itself marks as coming from the timesyncd service, or from systemd, are believed.
- The code that records boots is the root-owned copy, so changing it takes the same 72 hours as changing the site blocker.
- With `sudo` a row could still be signed by hand, but that is a deliberate act, not an edit.
- It cannot tell a finger from a timer: a BIOS power-on alarm or Wake-on-LAN would count as a press.

To create the table in an existing database, run the `boots` statement from `work-log.sql` - not the whole file, which starts by dropping the database.

## Structure

No framework and no dependencies: `bootstrap.php` registers an autoloader for the `WorkLog\` namespace (`src/`) and returns the `Application`, which builds the objects the entry scripts need.

Entry scripts:

- `work-log.php` – the activity tracker (user service)
- `site-blocker.php` – the site blocker, which also records every boot (system service, runs as root). It only runs from the installed copy in `/opt/work-log`.
- `site-blocker-status.php` – prints what the site blocker blocks and when the waiting ends
- `reboot-history.php` – prints when the power button was pressed on each workday, and any problem with the records. `--check` also compares them with the system log.
- `public/chrome-url-bridge.php` – receives the focused tab from the Chrome extension. `public` is the only folder the built-in web server serves.

Classes in `src/`:

- `Tracking` – the main loop (`ActivityTracker`), working out what is on screen (`ActiveWindowResolver`), patterns, and the database tables
- `Tracking/Handler` – what is special about the windows of one application (Chrome, VS Code / Cursor, DBeaver). To support another application, add a `WindowHandler` and list it in `Application`.
- `Chrome` – the bridge between the extension and the tracker, and the notification when the extension stops reporting (`ExtensionWatch`)
- `Desktop` – GNOME: window list, idle time, notifications, shell theme
- `Accessibility` – closes GNOME Settings when its "Add User" dialog is opened
- `Upwork` – the reminder to start or stop the Upwork timer
- `SiteBlocker` – the site blocker: the cooling-off (`CoolingOff`, `TrustedClock`), staged versions (`StagedUpdate`), and one `BlockEnforcer` per way of blocking (hosts file, Chrome, Firefox, firewall)
- `BootHistory` – recording the first boot of each workday (`FirstBootOfDay`): measuring the current one (`BootRecorder`, `FirmwareTimer`), reading boot times from the system log (`JournalBoots`), the signed chain of rows (`BootChain`, `BootSignature`), and checking it (`BootHistoryAudit`, and `BootHistoryWatch`, which notifies from the work log)
- `System` – running commands, the clock, files, the shutdown guard, the root service's loop (`RootService`), keeping that service running
- `Config`, `Logging`, `Database`, `Report` – settings, `work-log.txt`, MySQL, the reboot history and the site blocker status
