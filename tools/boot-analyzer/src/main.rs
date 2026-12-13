//! Prints, as JSON, what the systemd journal says about each boot: its first and last entry, the entry where NTP
//! first set the clock, systemd's "Startup finished" entry and its parts, and when the power button was pressed,
//! worked out from those (see `boots`). The work log's boot history records these.

use std::collections::HashSet;
use std::io::{self, Write};
use std::path::PathBuf;
use std::process::ExitCode;

use boot_analyzer::boots::{self, BootFacts};
use boot_analyzer::journal::{self, hex, parse_id};

const USAGE: &str = "\
Usage: boot-analyzer [BOOT_ID...] [-D DIR]

Prints what the system log says about each boot as a JSON array, oldest boot first: every boot it holds, or only
the ones given (a boot it does not hold is left out).

  -D, --directory=DIR  Read the journal files in DIR instead of the system journal
  -h, --help           Show this help

Times are in microseconds: *_realtime_usec and *_at_usec since the epoch, *_monotonic_usec and
sync_boottime_usec since the boot started, the others how long a part of the startup took.
";

fn main() -> ExitCode {
    let (wanted, directory) = match parse(std::env::args().skip(1)) {
        Ok(Some(options)) => options,
        Ok(None) => {
            print!("{USAGE}");
            return ExitCode::SUCCESS;
        }
        Err(message) => {
            eprintln!("boot-analyzer: {message}\n\n{USAGE}");
            return ExitCode::from(2);
        }
    };

    let directories = directory.map_or_else(journal::system_directories, |directory| vec![directory]);
    let paths = journal::journal_files(&directories);
    let wanted = (!wanted.is_empty()).then_some(wanted);
    let (files, denied) = journal::read_files(&paths, |file| boots::read_file(file, wanted.as_ref()));
    let boots = boots::merge(files);

    if denied > 0 {
        eprintln!("boot-analyzer: no permission to read {denied} journal file(s); run as root, or in the adm or systemd-journal group");
        if boots.is_empty() {
            return ExitCode::FAILURE;
        }
    }

    let rows: Vec<String> = boots.iter().map(json).collect();
    let output = if rows.is_empty() { "[]\n".to_string() } else { format!("[\n{}\n]\n", rows.join(",\n")) };
    match io::stdout().lock().write_all(output.as_bytes()) {
        Ok(()) => ExitCode::SUCCESS,
        Err(error) if error.kind() == io::ErrorKind::BrokenPipe => ExitCode::SUCCESS,
        Err(error) => {
            eprintln!("boot-analyzer: {error}");
            ExitCode::FAILURE
        }
    }
}

/// The boot ids asked for, and the directory to read.
type Options = (HashSet<[u8; 16]>, Option<PathBuf>);

/// None when help was asked for.
fn parse(mut args: impl Iterator<Item = String>) -> Result<Option<Options>, String> {
    let mut wanted = HashSet::new();
    let mut directory = None;
    while let Some(arg) = args.next() {
        match arg.as_str() {
            "-h" | "--help" => return Ok(None),
            "-D" | "--directory" => directory = Some(PathBuf::from(args.next().ok_or("-D needs a directory")?)),
            _ if arg.starts_with("--directory=") => directory = Some(PathBuf::from(&arg["--directory=".len()..])),
            _ if arg.starts_with('-') => return Err(format!("unknown option: {arg}")),
            // journalctl writes boot ids without dashes; /proc/sys/kernel/random/boot_id with them.
            _ => {
                let id = parse_id(arg.replace('-', "").as_bytes()).ok_or(format!("not a boot id: {arg}"))?;
                wanted.insert(id);
            }
        }
    }

    Ok(Some((wanted, directory)))
}

fn json(boot: &BootFacts) -> String {
    let times = boot.startup_times();
    let measured = boot.measure();
    let number = |value: Option<u64>| value.map_or("null".to_string(), |value| value.to_string());
    let startup = boot.startup.as_ref();

    let fields = [
        ("boot_id", format!("\"{}\"", hex(&boot.boot_id))),
        ("first_entry_realtime_usec", boot.first.realtime.to_string()),
        ("first_entry_monotonic_usec", boot.first.monotonic.to_string()),
        ("last_entry_realtime_usec", boot.last.realtime.to_string()),
        ("sync_realtime_usec", number(boot.sync.map(|sync| sync.realtime_usec))),
        ("sync_boottime_usec", number(boot.sync.map(|sync| sync.boottime_usec))),
        ("startup_realtime_usec", number(startup.map(|startup| startup.entry.realtime))),
        ("startup_monotonic_usec", number(startup.map(|startup| startup.entry.monotonic))),
        ("startup_message", startup.and_then(|startup| startup.message.as_deref()).map_or("null".to_string(), json_string)),
        ("firmware_usec", number(times.firmware)),
        ("loader_usec", number(times.loader)),
        ("kernel_usec", number(times.kernel)),
        ("initrd_usec", number(times.initrd)),
        ("userspace_usec", number(times.userspace)),
        ("total_usec", number(times.total)),
        ("linux_started_at_usec", measured.linux_started_at.to_string()),
        ("firmware_ms", number(measured.firmware_ms)),
        ("pressed_at_usec", measured.pressed_at.to_string()),
        ("confirmed", measured.confirmed.to_string()),
        ("start_lost", measured.start_lost.to_string()),
    ];
    let fields: Vec<String> = fields.iter().map(|(name, value)| format!("\"{name}\":{value}")).collect();

    format!("{{{}}}", fields.join(","))
}

fn json_string(text: &str) -> String {
    let mut quoted = String::with_capacity(text.len() + 2);
    quoted.push('"');
    for c in text.chars() {
        match c {
            '"' => quoted.push_str("\\\""),
            '\\' => quoted.push_str("\\\\"),
            '\n' => quoted.push_str("\\n"),
            c if (c as u32) < 0x20 => quoted.push_str(&format!("\\u{:04x}", c as u32)),
            c => quoted.push(c),
        }
    }
    quoted.push('"');
    quoted
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn parses_boot_ids_with_or_without_dashes() {
        let parsed = parse(["cfcbf6dfaab7421faa386f832df87b5f", "a00e8182-4951-42d6-848f-99f7567e5695", "-D", "/tmp/x"].map(String::from).into_iter())
            .unwrap()
            .unwrap();
        assert_eq!(parsed.0.len(), 2);
        assert_eq!(parsed.1, Some(PathBuf::from("/tmp/x")));
        assert!(parse(["not-an-id"].map(String::from).into_iter()).is_err());
        assert!(parse(["--reverse"].map(String::from).into_iter()).is_err());
    }

    #[test]
    fn escapes_json_strings() {
        assert_eq!(json_string("a \"b\" \\ c\n\u{1}"), r#""a \"b\" \\ c\n\u0001""#);
    }
}
