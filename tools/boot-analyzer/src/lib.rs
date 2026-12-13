//! Reads what the systemd journal says about each boot straight from the journal files, through the indexes
//! the files keep, instead of through journalctl. Two programs use it: `boot-analyzer`, which gives the work
//! log's boot history everything it needs about each boot, and `list-boots`, a faster
//! `journalctl --list-boots`.

pub mod boots;
pub mod journal;
