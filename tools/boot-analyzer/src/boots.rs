//! What the journal says about each boot, and when the power button was pressed, worked out from it.
//!
//! When Linux started comes from the entry where NTP first set the clock: timesyncd writes the time it set
//! and the uptime at that moment. Without one, the "Startup finished" entry gives what the unchecked clock said,
//! and without that, the first entry the log holds for the boot - unless that is not from the start of the boot.
//! How long the firmware and the boot loader ran comes from the "Startup finished" entry.
//!
//! Whether the log still holds the start of a boot is judged by the system's files alone, which get the kernel's
//! entries from the first seconds of the boot. A user's files can outlive them: with automatic login a session's
//! first entry comes well within the first two minutes too, and would pass for the start of a boot whose start, and
//! NTP entry, the log no longer has.
//!
//! Any program can write a log entry with any MESSAGE_ID and fields, so only entries from the timesyncd service
//! and from systemd itself (PID 1) are believed: journald adds `_SYSTEMD_UNIT` and `_PID` itself and drops
//! fields starting with `_` that a program sends, so no program can fake them.

use std::cmp::Ordering;
use std::collections::{HashMap, HashSet};

use crate::journal::{Entry, JournalFile, journal_order, keep};

const TIME_SYNCHRONIZED: &[u8] = b"MESSAGE_ID=7c8a41f37b764941a0e1780b1be2f037";
const TIMESYNCD: &[u8] = b"_SYSTEMD_UNIT=systemd-timesyncd.service";
const STARTUP_FINISHED: &[u8] = b"MESSAGE_ID=b07a249cd024414a82dd00cd181378ff";
const SYSTEM_MANAGER: &[u8] = b"_PID=1";

/// A boot's first entry in the system's files comes this soon after Linux started, at most, if the log still holds
/// the boot's start.
const MAX_FIRST_ENTRY_MICROSECONDS: u64 = 120_000_000;
/// systemd does not believe a firmware time over an hour either.
const MAX_FIRMWARE_MILLISECONDS: u64 = 3_600_000;

/// The entry where NTP first set the clock in a boot.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct TimeSync {
    pub entry: Entry,
    /// The time NTP set the clock to, in microseconds since the epoch.
    pub realtime_usec: u64,
    /// The uptime at that moment, in microseconds, counting suspend.
    pub boottime_usec: u64,
}

/// systemd's "Startup finished in 7.966s (firmware) + 3.223s (loader) + ..." entry.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct StartupFinished {
    pub entry: Entry,
    /// None when the entry has no MESSAGE this can read.
    pub message: Option<String>,
}

/// What one file says about boots.
#[derive(Default)]
pub struct FileFacts {
    /// Whether the file is one of the system's (see `JournalFile::is_system`).
    system: bool,
    boots: Vec<([u8; 16], Entry, Entry)>,
    syncs: Vec<TimeSync>,
    startups: Vec<StartupFinished>,
}

/// Reads one file: every boot it has entries of (or only `wanted`, when given), with the entries that say when
/// NTP set the clock and when startup finished.
pub fn read_file(file: &JournalFile, wanted: Option<&HashSet<[u8; 16]>>) -> FileFacts {
    let is_wanted = |boot_id: &[u8; 16]| wanted.is_none_or(|wanted| wanted.contains(boot_id));
    let mut facts = FileFacts { system: file.is_system(), ..FileFacts::default() };

    file.boots(|boot_id, first, last| {
        if is_wanted(&boot_id) {
            facts.boots.push((boot_id, first, last));
        }
    });

    for_entries(file, TIME_SYNCHRONIZED, TIMESYNCD, &is_wanted, |entry, items| {
        let [realtime, boottime] = fields(file, items, [b"REALTIME_USEC", b"BOOTTIME_USEC"]);
        if let (Some(realtime_usec), Some(boottime_usec)) = (realtime.and_then(digits), boottime.and_then(digits)) {
            facts.syncs.push(TimeSync { entry, realtime_usec, boottime_usec });
        }
    });

    for_entries(file, STARTUP_FINISHED, SYSTEM_MANAGER, &is_wanted, |entry, items| {
        let [message] = fields(file, items, [b"MESSAGE"]);
        let message = message.map(|message| String::from_utf8_lossy(&message).into_owned());
        facts.startups.push(StartupFinished { entry, message });
    });

    facts
}

/// Reads only which boots one file has entries of, with their first and last entry: all `list-boots` needs.
pub fn read_boots(file: &JournalFile) -> FileFacts {
    let mut facts = FileFacts { system: file.is_system(), ..FileFacts::default() };
    file.boots(|boot_id, first, last| facts.boots.push((boot_id, first, last)));
    facts
}

/// Calls `each` with every entry of a wanted boot that has the DATA object `message_id` and the DATA object `source`,
/// and with the entry's items.
fn for_entries(
    file: &JournalFile,
    message_id: &[u8],
    source: &[u8],
    is_wanted: &impl Fn(&[u8; 16]) -> bool,
    mut each: impl FnMut(Entry, &[u64]),
) {
    let (Some(message_id), Some(source)) = (file.find_data(message_id), file.find_data(source)) else { return };
    file.entries_with(message_id, |offset| {
        let Some(entry) = file.entry(offset).filter(|entry| is_wanted(&entry.boot_id)) else { return };
        let Some(items) = file.entry_items(offset) else { return };
        if items.contains(&source) {
            each(entry, &items);
        }
    });
}

/// The values of the given fields among an entry's items. A field the entry has more than once counts as missing,
/// as it did when these came from journalctl's JSON, where it is a list.
fn fields<const N: usize>(file: &JournalFile, items: &[u64], names: [&[u8]; N]) -> [Option<Vec<u8>>; N] {
    let mut values: [Vec<Vec<u8>>; N] = std::array::from_fn(|_| Vec::new());
    for &item in items {
        let Some(payload) = file.payload(item) else { continue };
        for (name, found) in names.iter().zip(values.iter_mut()) {
            if let Some(value) = payload.strip_prefix(*name).and_then(|rest| rest.strip_prefix(b"=")) {
                found.push(value.to_vec());
            }
        }
    }

    values.map(|mut found| if found.len() == 1 { found.pop() } else { None })
}

fn digits(value: Vec<u8>) -> Option<u64> {
    if value.is_empty() || !value.iter().all(u8::is_ascii_digit) {
        return None;
    }
    std::str::from_utf8(&value).ok()?.parse().ok()
}

/// Everything the log says about one boot.
#[derive(Clone, Debug)]
pub struct BootFacts {
    pub boot_id: [u8; 16],
    pub first: Entry,
    pub last: Entry,
    /// The first entry in the system's files; None when only a user's files still hold the boot.
    pub first_system: Option<Entry>,
    /// The first entry from timesyncd where NTP set the clock.
    pub sync: Option<TimeSync>,
    /// The first "Startup finished" entry from PID 1.
    pub startup: Option<StartupFinished>,
}

/// Puts together what the files say, per boot, oldest boot first.
pub fn merge(files: Vec<FileFacts>) -> Vec<BootFacts> {
    struct Found {
        first: Entry,
        last: Entry,
        first_system: Option<Entry>,
        sync: Option<TimeSync>,
        startup: Option<StartupFinished>,
    }

    let mut boots: HashMap<[u8; 16], Found> = HashMap::new();
    let mut syncs = Vec::new();
    let mut startups = Vec::new();
    for file in files {
        for (boot_id, first, last) in file.boots {
            let found = boots.entry(boot_id).or_insert(Found { first, last, first_system: None, sync: None, startup: None });
            let (mut earliest, mut latest) = (Some(found.first), Some(found.last));
            keep(&mut earliest, first, Ordering::Less);
            keep(&mut latest, last, Ordering::Greater);
            (found.first, found.last) = (earliest.unwrap(), latest.unwrap());
            if file.system {
                keep(&mut found.first_system, first, Ordering::Less);
            }
        }
        syncs.extend(file.syncs);
        startups.extend(file.startups);
    }

    // The first of each in the order of the log.
    for sync in syncs {
        if let Some(found) = boots.get_mut(&sync.entry.boot_id)
            && found.sync.is_none_or(|current| journal_order(&sync.entry, &current.entry) == Ordering::Less)
        {
            found.sync = Some(sync);
        }
    }
    for startup in startups {
        if let Some(found) = boots.get_mut(&startup.entry.boot_id)
            && found.startup.as_ref().is_none_or(|current| journal_order(&startup.entry, &current.entry) == Ordering::Less)
        {
            found.startup = Some(startup);
        }
    }

    let mut boots: Vec<BootFacts> = boots
        .into_iter()
        .map(|(boot_id, found)| BootFacts {
            boot_id,
            first: found.first,
            last: found.last,
            first_system: found.first_system,
            sync: found.sync,
            startup: found.startup,
        })
        .collect();
    sort_boots(&mut boots, |boot| &boot.first);
    boots
}

/// Oldest first, in the order journalctl lists them: by the sequence number of their first entry when one writer
/// numbered all of them, which is immune to clock changes, else by the clock.
pub fn sort_boots<T>(boots: &mut [T], first: impl Fn(&T) -> &Entry) {
    let one_sequence = boots.windows(2).all(|pair| first(&pair[0]).seqnum_id == first(&pair[1]).seqnum_id);
    if one_sequence {
        boots.sort_by_key(|boot| first(boot).seqnum);
    } else {
        boots.sort_by_key(|boot| (first(boot).realtime, first(boot).seqnum));
    }
}

/// The parts of a "Startup finished" message, in microseconds. systemd writes them to the millisecond.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
pub struct StartupTimes {
    pub firmware: Option<u64>,
    pub loader: Option<u64>,
    pub kernel: Option<u64>,
    pub initrd: Option<u64>,
    pub userspace: Option<u64>,
    pub total: Option<u64>,
}

impl StartupTimes {
    /// "Startup finished in 7.966s (firmware) + 3.223s (loader) + 9.035s (kernel) + 26.133s (userspace) = 46.358s."
    pub fn parse(message: &str) -> Self {
        let mut times = Self::default();
        let Some((_, rest)) = message.split_once(" in ") else { return times };
        let rest = rest.strip_suffix('.').unwrap_or(rest);
        let Some((parts, total)) = rest.rsplit_once(" = ") else { return times };
        times.total = timespan_usec(total);
        for part in parts.split(" + ") {
            let Some((span, label)) = part.strip_suffix(')').and_then(|part| part.rsplit_once(" (")) else { continue };
            let slot = match label {
                "firmware" => &mut times.firmware,
                "loader" => &mut times.loader,
                "kernel" => &mut times.kernel,
                "initrd" => &mut times.initrd,
                "userspace" => &mut times.userspace,
                _ => continue,
            };
            *slot = timespan_usec(span);
        }

        times
    }

    /// How long the firmware and the boot loader ran together, to the millisecond; None when the message does not
    /// say or says more than an hour.
    pub fn firmware_ms(&self) -> Option<u64> {
        let microseconds = self.firmware? + self.loader?;
        let milliseconds = (microseconds + 500) / 1000;
        (milliseconds > 0 && milliseconds <= MAX_FIRMWARE_MILLISECONDS).then_some(milliseconds)
    }
}

/// A time span as systemd writes one - "7.978s", "823ms", "1min 2.345s" - in microseconds.
pub fn timespan_usec(text: &str) -> Option<u64> {
    const UNITS: [(&str, u128); 6] = [("min", 60_000_000), ("ms", 1_000), ("us", 1), ("µs", 1), ("h", 3_600_000_000), ("s", 1_000_000)];

    let mut rest = text;
    let mut total: u128 = 0;
    loop {
        let whole_end = rest.find(|c: char| !c.is_ascii_digit()).unwrap_or(rest.len());
        if whole_end == 0 {
            return None;
        }
        let (whole, after) = rest.split_at(whole_end);
        let (fraction, after) = match after.strip_prefix('.') {
            Some(after) => {
                let end = after.find(|c: char| !c.is_ascii_digit()).unwrap_or(after.len());
                if end == 0 {
                    return None;
                }
                after.split_at(end)
            }
            None => ("", after),
        };
        let (unit, after) = UNITS.iter().find_map(|&(name, unit)| after.strip_prefix(name).map(|after| (unit, after)))?;

        let scale = 10u128.checked_pow(u32::try_from(fraction.len()).ok()?)?;
        let digits: u128 = format!("{whole}{fraction}").parse().ok()?;
        total = total.checked_add(digits.checked_mul(unit)? / scale)?;

        rest = after.strip_prefix(' ').unwrap_or(after);
        if rest.is_empty() {
            return u64::try_from(total).ok();
        }
    }
}

/// When the power button was pressed, and what that rests on.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Measured {
    /// When Linux started, in microseconds since the epoch.
    pub linux_started_at: i64,
    /// How long the firmware and the boot loader ran before Linux started; None when unknown.
    pub firmware_ms: Option<u64>,
    /// When Linux started, minus how long the firmware and the boot loader ran.
    pub pressed_at: i64,
    /// Whether NTP had checked the clock the time was worked out from.
    pub confirmed: bool,
    /// Whether the log no longer holds the start of the boot: then `pressed_at` is only the first entry it still
    /// has, and the boot really started at some time before that.
    pub start_lost: bool,
}

impl BootFacts {
    pub fn startup_times(&self) -> StartupTimes {
        self.startup.as_ref().and_then(|startup| startup.message.as_deref()).map(StartupTimes::parse).unwrap_or_default()
    }

    pub fn measure(&self) -> Measured {
        let firmware_ms = self.startup_times().firmware_ms();
        let mut start_lost = false;

        let linux_started_at = if let Some(sync) = &self.sync {
            // The time NTP set the clock to, minus the uptime at that moment. Not the entry's own timestamp: NTP
            // corrects an error under 0.4 s gradually, and the uptime along with the clock, so when the entry is
            // written, and from then on, the clock minus the uptime can still be that far off.
            sync.realtime_usec as i64 - sync.boottime_usec as i64
        } else if let Some(startup) = &self.startup {
            // What the clock said when Linux started, by the entry's time and the uptime then. Not checked by NTP.
            started_at(&startup.entry)
        } else {
            match &self.first_system {
                Some(first) if first.monotonic <= MAX_FIRST_ENTRY_MICROSECONDS => started_at(first),
                // The system's files no longer hold the start of the boot, or hold none of it: the first entry left
                // anywhere is only an upper bound.
                _ => {
                    start_lost = true;
                    self.first.realtime as i64
                }
            }
        };

        Measured {
            linux_started_at,
            firmware_ms,
            pressed_at: linux_started_at - firmware_ms.unwrap_or(0) as i64 * 1000,
            confirmed: self.sync.is_some(),
            start_lost,
        }
    }
}

fn started_at(entry: &Entry) -> i64 {
    entry.realtime as i64 - entry.monotonic as i64
}

#[cfg(test)]
mod tests {
    use super::*;

    const MESSAGE: &str = "Startup finished in 7.966s (firmware) + 3.223s (loader) + 9.035s (kernel) + 26.133s (userspace) = 46.358s.";

    fn entry(realtime: u64, monotonic: u64) -> Entry {
        Entry { seqnum_id: [1; 16], seqnum: realtime, realtime, monotonic, boot_id: [2; 16], xor_hash: 0 }
    }

    fn facts(first: Entry, sync: Option<(u64, u64)>, startup: Option<(Entry, &str)>) -> BootFacts {
        BootFacts {
            boot_id: [2; 16],
            first,
            last: first,
            first_system: Some(first),
            sync: sync.map(|(realtime_usec, boottime_usec)| TimeSync { entry: first, realtime_usec, boottime_usec }),
            startup: startup.map(|(entry, message)| StartupFinished { entry, message: Some(message.to_string()) }),
        }
    }

    #[test]
    fn reads_time_spans() {
        assert_eq!(timespan_usec("7.966s"), Some(7_966_000));
        assert_eq!(timespan_usec("823ms"), Some(823_000));
        assert_eq!(timespan_usec("1min 2.345s"), Some(62_345_000));
        assert_eq!(timespan_usec("1h 2min"), Some(3_720_000_000));
        assert_eq!(timespan_usec("500us"), Some(500));
        assert_eq!(timespan_usec("1.5ms"), Some(1_500));
        for bad in ["", "s", "7.s", "7.966", "7.966x", "1d", " 7s", "7s  1s"] {
            assert_eq!(timespan_usec(bad), None, "{bad:?}");
        }
    }

    #[test]
    fn reads_the_startup_message() {
        let times = StartupTimes::parse(MESSAGE);
        assert_eq!(
            times,
            StartupTimes {
                firmware: Some(7_966_000),
                loader: Some(3_223_000),
                kernel: Some(9_035_000),
                initrd: None,
                userspace: Some(26_133_000),
                total: Some(46_358_000),
            }
        );
        assert_eq!(times.firmware_ms(), Some(11_189));

        let without_firmware = StartupTimes::parse("Startup finished in 2.1s (kernel) + 1.2s (initrd) + 5s (userspace) = 8.300s.");
        assert_eq!(without_firmware.initrd, Some(1_200_000));
        assert_eq!(without_firmware.firmware_ms(), None);
        assert_eq!(StartupTimes::parse("Something else."), StartupTimes::default());
    }

    #[test]
    fn takes_when_linux_started_from_ntp_first() {
        let first = entry(1_000_000_000, 20_000_000);
        let startup = entry(1_000_050_000, 40_000_000);
        let measured = facts(first, Some((5_000_000_000, 51_000_000)), Some((startup, MESSAGE))).measure();
        assert_eq!(measured.linux_started_at, 4_949_000_000);
        assert_eq!(measured.firmware_ms, Some(11_189));
        assert_eq!(measured.pressed_at, 4_949_000_000 - 11_189_000);
        assert!(measured.confirmed);
        assert!(!measured.start_lost);
    }

    #[test]
    fn falls_back_to_the_startup_entry_then_to_the_first_entry() {
        let first = entry(1_000_000_000, 20_000_000);
        let startup = entry(1_000_050_000, 40_000_000);

        let measured = facts(first, None, Some((startup, MESSAGE))).measure();
        assert_eq!(measured.linux_started_at, 960_050_000);
        assert!(!measured.confirmed);

        let measured = facts(first, None, None).measure();
        assert_eq!((measured.linux_started_at, measured.firmware_ms, measured.start_lost), (980_000_000, None, false));

        // A first entry from long after the start: the log has lost the start of the boot.
        let measured = facts(entry(1_000_000_000, 121_000_000), None, None).measure();
        assert_eq!((measured.linux_started_at, measured.start_lost), (1_000_000_000, true));
    }

    #[test]
    fn a_boot_only_a_users_files_still_hold_has_lost_its_start() {
        // The session's first entry, 20 s in: early enough to pass for the start, but the system's files are gone.
        let session = entry(1_000_000_000, 20_000_000);
        let mut boot = facts(session, None, None);
        boot.first_system = None;
        let measured = boot.measure();
        assert_eq!((measured.linux_started_at, measured.confirmed, measured.start_lost), (1_000_000_000, false, true));

        // The system's files from later in the boot only: still lost, though a user's file goes back to the start.
        boot.first_system = Some(entry(1_000_200_000, 200_000_000));
        assert!(boot.measure().start_lost);
    }

    #[test]
    fn merges_the_first_system_entry_of_each_boot() {
        let file = |system: bool, first: Entry| FileFacts { system, boots: vec![([2; 16], first, first)], ..FileFacts::default() };
        let kernel = entry(981_000_000, 1_000_000);
        let session = entry(1_000_000_000, 20_000_000);
        let system_later = entry(1_130_000_000, 150_000_000);
        let system_latest = entry(1_180_000_000, 200_000_000);

        // The system file with the start is gone; a user's file still goes back to the session's start.
        let merged = merge(vec![file(true, system_latest), file(false, session), file(true, system_later)]);
        assert_eq!(merged.len(), 1);
        assert_eq!((merged[0].first, merged[0].first_system), (session, Some(system_later)));
        assert!(merged[0].measure().start_lost);

        let merged = merge(vec![file(true, system_latest), file(false, session), file(true, kernel)]);
        assert_eq!((merged[0].first, merged[0].first_system), (kernel, Some(kernel)));
        assert!(!merged[0].measure().start_lost);

        let merged = merge(vec![file(false, session)]);
        assert_eq!(merged[0].first_system, None);
    }
}
