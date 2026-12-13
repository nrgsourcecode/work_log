//! The journal file format: finding objects through a file's hash tables and following its entry arrays.
//! See <https://systemd.io/JOURNAL_FILE_FORMAT/>.
//!
//! journalctl reads the files through a cache of 8 MiB mmap windows. A query that looks into many files at once
//! (`--list-boots` looks into every file once per boot) keeps mapping and unmapping windows, and each new window
//! faults its pages in again: on 77 files that is 40,000 mmap calls and 9 seconds with a cold page cache. Here
//! every read is a small `pread` of just the object needed, and the files are read in parallel.
//!
//! Everything a damaged or half-written file holds is checked before it is used: offsets must lie inside the
//! file and point at an object of the expected type, and every chain followed is bounded.

use std::cmp::Ordering;
use std::fs::{self, File};
use std::io;
use std::os::unix::fs::FileExt;
use std::path::{Path, PathBuf};
use std::sync::atomic::{AtomicUsize, Ordering as AtomicOrdering};
use std::thread;

const SIGNATURE: &[u8; 8] = b"LPKSHHRH";
const HEADER_SIZE: usize = 272;

const INCOMPATIBLE_KEYED_HASH: u32 = 1 << 2;
const INCOMPATIBLE_COMPACT: u32 = 1 << 4;
// Compression (xz, lz4, zstd), keyed hash, compact. Files with any other flag are skipped, as journalctl does.
const INCOMPATIBLE_KNOWN: u32 = 0b1_1111;

const OBJECT_DATA: u8 = 1;
const OBJECT_FIELD: u8 = 2;
const OBJECT_ENTRY: u8 = 3;
const OBJECT_ENTRY_ARRAY: u8 = 6;
const OBJECT_COMPRESSED: u8 = 0b111;

const OBJECT_HEADER: u64 = 16;
const FIELD_FIXED: u64 = 40;
const ENTRY_FIXED: usize = 64;
const ENTRY_ARRAY_FIXED: u64 = 24;

// A bound on any chain this follows, so a damaged file cannot make it loop.
const MAX_CHAIN: usize = 1 << 20;
// Entry arrays at least double in size along a chain, so no chain is longer than this.
const MAX_ENTRY_ARRAYS: usize = 64;

/// The header of an entry: where it is in the order of the log, and when it was written.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Entry {
    pub seqnum_id: [u8; 16],
    pub seqnum: u64,
    /// Microseconds since the epoch, by the clock when the entry was written.
    pub realtime: u64,
    /// Microseconds since the boot started, not counting suspend.
    pub monotonic: u64,
    pub boot_id: [u8; 16],
    pub xor_hash: u64,
}

/// The order journalctl puts entries from two files in (`compare_entry_order` in sd-journal.c): by sequence
/// number when one writer numbered both, else by uptime within a boot, else by the clock.
pub fn journal_order(a: &Entry, b: &Entry) -> Ordering {
    if a.seqnum_id == b.seqnum_id {
        let order = a.seqnum.cmp(&b.seqnum);
        if order != Ordering::Equal {
            return order;
        }
    }
    if a.boot_id == b.boot_id {
        let order = a.monotonic.cmp(&b.monotonic);
        if order != Ordering::Equal {
            return order;
        }
    }

    a.realtime.cmp(&b.realtime).then(a.xor_hash.cmp(&b.xor_hash))
}

/// The earlier of two entries in journal order, or the later.
pub fn keep(current: &mut Option<Entry>, candidate: Entry, want: Ordering) {
    match current {
        Some(entry) if journal_order(&candidate, entry) != want => {}
        _ => *current = Some(candidate),
    }
}

/// The persistent and the runtime journal of this machine, as journalctl reads them by default.
pub fn system_directories() -> Vec<PathBuf> {
    let machine_id = fs::read_to_string("/etc/machine-id").unwrap_or_default();
    let machine_id = machine_id.trim();
    if machine_id.is_empty() {
        return vec![PathBuf::from("/var/log/journal"), PathBuf::from("/run/log/journal")];
    }

    ["/var/log/journal", "/run/log/journal"].iter().map(|root| Path::new(root).join(machine_id)).collect()
}

/// Active (`.journal`) and archived files, including the ones journald set aside after an unclean shutdown
/// (`.journal~`).
pub fn journal_files(directories: &[PathBuf]) -> Vec<PathBuf> {
    let mut paths = Vec::new();
    for directory in directories {
        let Ok(entries) = fs::read_dir(directory) else { continue };
        for entry in entries.flatten() {
            let name = entry.file_name();
            let name = name.to_string_lossy();
            if name.ends_with(".journal") || name.ends_with(".journal~") {
                paths.push(entry.path());
            }
        }
    }
    paths.sort();
    paths
}

/// Runs `read` on every file that can be opened, in parallel, and returns the results in no particular order with
/// the number of files that could not be read for lack of permission. Within a file each read depends on the one
/// before, so with a cold page cache reading several files at once keeps several disk reads in flight.
pub fn read_files<T: Send>(paths: &[PathBuf], read: impl Fn(&JournalFile) -> T + Sync) -> (Vec<T>, usize) {
    let next = AtomicUsize::new(0);
    let workers = thread::available_parallelism().map_or(4, |n| n.get()).clamp(1, 16).min(paths.len().max(1));

    thread::scope(|scope| {
        let workers: Vec<_> = (0..workers)
            .map(|_| {
                scope.spawn(|| {
                    let (mut results, mut denied) = (Vec::new(), 0);
                    while let Some(path) = paths.get(next.fetch_add(1, AtomicOrdering::Relaxed)) {
                        match JournalFile::open(path) {
                            Ok(Some(journal)) => results.push(read(&journal)),
                            Ok(None) => {}
                            Err(error) if error.kind() == io::ErrorKind::PermissionDenied => denied += 1,
                            // Rotated away or vacuumed since the directory was listed: journalctl skips those too.
                            Err(_) => {}
                        }
                    }
                    (results, denied)
                })
            })
            .collect();

        workers.into_iter().map(|worker| worker.join().expect("a reader thread panicked")).fold(
            (Vec::new(), 0),
            |(mut all, denied), (results, more_denied)| {
                all.extend(results);
                (all, denied + more_denied)
            },
        )
    })
}

pub struct JournalFile {
    file: File,
    /// Whether this is one of the system's files (`system.journal`, archived as `system@...`), where the kernel's
    /// and the services' entries go, rather than a user's (`user-1000.journal`), which only that user's session writes.
    system: bool,
    size: u64,
    compact: bool,
    keyed_hash: bool,
    file_id: [u8; 16],
    seqnum_id: [u8; 16],
    data_hash_table: u64,
    data_buckets: u64,
    field_hash_table: u64,
    field_buckets: u64,
}

impl JournalFile {
    /// None for a file that is not a journal file this can read.
    pub fn open(path: &Path) -> io::Result<Option<Self>> {
        let file = File::open(path)?;
        let size = file.metadata()?.len();
        let mut header = [0u8; HEADER_SIZE];
        if size < HEADER_SIZE as u64 || file.read_exact_at(&mut header, 0).is_err() || &header[..8] != SIGNATURE {
            return Ok(None);
        }

        let incompatible = u32_at(&header, 12);
        let header_size = u64_at(&header, 88);
        // Every header since the format's start reaches past both hash tables' offsets and sizes.
        if incompatible & !INCOMPATIBLE_KNOWN != 0 || header_size < 136 {
            return Ok(None);
        }

        let name = path.file_name().map(|name| name.to_string_lossy().into_owned()).unwrap_or_default();

        Ok(Some(Self {
            file,
            system: is_system_file(&name),
            size,
            compact: incompatible & INCOMPATIBLE_COMPACT != 0,
            keyed_hash: incompatible & INCOMPATIBLE_KEYED_HASH != 0,
            file_id: header[24..40].try_into().unwrap(),
            seqnum_id: header[72..88].try_into().unwrap(),
            data_hash_table: u64_at(&header, 104),
            data_buckets: u64_at(&header, 112) / 16,
            field_hash_table: u64_at(&header, 120),
            field_buckets: u64_at(&header, 128) / 16,
        }))
    }

    pub fn is_system(&self) -> bool {
        self.system
    }

    /// Calls `each` with every boot the file holds entries of, and its first and last entry in the file.
    ///
    /// The file keeps one DATA object per distinct `_BOOT_ID=` value, which points at the first entry with it and
    /// at arrays listing the others, and the `_BOOT_ID` FIELD object links those DATA objects in a chain.
    pub fn boots(&self, mut each: impl FnMut([u8; 16], Entry, Entry)) {
        let Some(mut offset) = self.field_head(b"_BOOT_ID") else { return };
        for _ in 0..MAX_CHAIN {
            let Some(data) = self.data(offset) else { return };
            if let Some(first) = self.entry(data.entry_offset) {
                let last = if data.n_entries > 1 { self.last_entry(&data).unwrap_or(first) } else { first };
                let boot_id = self
                    .payload(offset)
                    .and_then(|payload| payload.strip_prefix(b"_BOOT_ID=").and_then(parse_id))
                    .unwrap_or(first.boot_id);
                each(boot_id, first, last);
            }
            offset = data.next_field_offset;
        }
    }

    /// The DATA object holding exactly `payload` ("FIELD=value"), found through the data hash table.
    pub fn find_data(&self, payload: &[u8]) -> Option<u64> {
        if !self.keyed_hash {
            // Files from before systemd 246 hash with Jenkins' lookup3, which this does not implement: follow the
            // field's chain of values instead.
            let field = payload.split(|&byte| byte == b'=').next()?;
            let mut offset = self.field_head(field)?;
            for _ in 0..MAX_CHAIN {
                let data = self.data(offset)?;
                if self.payload_is(offset, &data, payload) {
                    return Some(offset);
                }
                offset = data.next_field_offset;
            }
            return None;
        }

        if self.data_buckets == 0 {
            return None;
        }
        let hash = siphash24(payload, &self.file_id);
        let mut offset = self.bucket_head(self.data_hash_table, self.data_buckets, hash)?;
        for _ in 0..MAX_CHAIN {
            let data = self.data(offset)?;
            if data.hash == hash && self.payload_is(offset, &data, payload) {
                return Some(offset);
            }
            offset = data.next_hash_offset;
        }

        None
    }

    /// Calls `each` with the offset of every entry that has the DATA object at `offset`, in the file's order.
    pub fn entries_with(&self, offset: u64, mut each: impl FnMut(u64)) {
        let Some(data) = self.data(offset) else { return };
        if data.n_entries == 0 {
            return;
        }
        each(data.entry_offset);

        let mut remaining = data.n_entries - 1;
        let mut array = data.entry_array_offset;
        for _ in 0..MAX_ENTRY_ARRAYS {
            if remaining == 0 {
                return;
            }
            let Some(capacity) = self.entry_array_capacity(array) else { return };
            let count = remaining.min(capacity);
            let Ok(length) = usize::try_from(count * self.item_size()) else { return };
            let mut items = vec![0u8; length];
            if self.read(array + ENTRY_ARRAY_FIXED, &mut items).is_none() {
                return;
            }
            for item in items.chunks_exact(self.item_size() as usize) {
                let entry = if self.compact { u64::from(u32_at(item, 0)) } else { u64_at(item, 0) };
                if entry != 0 {
                    each(entry);
                }
            }
            remaining -= count;
            let Some(next) = self.next_entry_array(array) else { return };
            array = next;
        }
    }

    /// ENTRY: object header, seqnum, realtime, monotonic, boot_id, xor_hash, then the items.
    pub fn entry(&self, offset: u64) -> Option<Entry> {
        let mut entry = [0u8; ENTRY_FIXED];
        self.object(offset, OBJECT_ENTRY, &mut entry, ENTRY_FIXED as u64)?;

        Some(Entry {
            seqnum_id: self.seqnum_id,
            seqnum: u64_at(&entry, 16),
            realtime: u64_at(&entry, 24),
            monotonic: u64_at(&entry, 32),
            boot_id: entry[40..56].try_into().unwrap(),
            xor_hash: u64_at(&entry, 56),
        })
    }

    /// The DATA objects of the entry at `offset`: one per field, the same object for every entry with that value.
    pub fn entry_items(&self, offset: u64) -> Option<Vec<u64>> {
        let mut entry = [0u8; ENTRY_FIXED];
        let size = self.object(offset, OBJECT_ENTRY, &mut entry, ENTRY_FIXED as u64)?;
        // An item is the DATA object's offset; in a file that is not compact, followed by its hash.
        let item_size = if self.compact { 4 } else { 16 };
        let mut items = vec![0u8; usize::try_from((size - ENTRY_FIXED as u64) / item_size * item_size).ok()?];
        self.read(offset + ENTRY_FIXED as u64, &mut items)?;

        Some(
            items
                .chunks_exact(item_size as usize)
                .map(|item| if self.compact { u64::from(u32_at(item, 0)) } else { u64_at(item, 0) })
                .collect(),
        )
    }

    /// What the DATA object at `offset` holds: "FIELD=value". None for a compressed one: journald compresses only
    /// values over 512 bytes, and none of the fields this reads comes near that.
    pub fn payload(&self, offset: u64) -> Option<Vec<u8>> {
        let data = self.data(offset)?;
        if data.flags & OBJECT_COMPRESSED != 0 {
            return None;
        }
        let mut payload = vec![0u8; usize::try_from(data.size - self.data_fixed()).ok()?];
        self.read(offset + self.data_fixed(), &mut payload)?;

        Some(payload)
    }

    fn payload_is(&self, offset: u64, data: &Data, payload: &[u8]) -> bool {
        data.size == self.data_fixed() + payload.len() as u64 && self.payload(offset).as_deref() == Some(payload)
    }

    /// The last entry of a DATA object that has more than one. Its first entry is inline; the others,
    /// n_entries - 1, are listed in a chain of entry arrays.
    fn last_entry(&self, data: &Data) -> Option<Entry> {
        // A compact file keeps a pointer to the last array and how many items it holds.
        if let Some((tail, used)) = data.tail
            && let Some(entry) = (tail != 0 && used != 0).then(|| self.item_entry(tail, used - 1)).flatten()
        {
            return Some(entry);
        }

        let mut remaining = data.n_entries - 1;
        let mut offset = data.entry_array_offset;
        for _ in 0..MAX_ENTRY_ARRAYS {
            let capacity = self.entry_array_capacity(offset)?;
            if remaining <= capacity {
                return self.item_entry(offset, remaining - 1);
            }
            remaining -= capacity;
            offset = self.next_entry_array(offset)?;
        }

        None
    }

    /// The first DATA object of the FIELD object named `name`.
    fn field_head(&self, name: &[u8]) -> Option<u64> {
        if self.field_buckets == 0 {
            return None;
        }
        if self.keyed_hash {
            let hash = siphash24(name, &self.file_id);
            return self.field_in_chain(self.bucket_head(self.field_hash_table, self.field_buckets, hash)?, name);
        }

        // Unkeyed files: look in every bucket. The field table is small (333 buckets by default).
        (0..self.field_buckets).find_map(|bucket| {
            let mut item = [0u8; 8];
            self.read(self.field_hash_table.checked_add(bucket * 16)?, &mut item)?;
            self.field_in_chain(u64_at(&item, 0), name)
        })
    }

    /// FIELD: object header, hash, next_hash_offset, head_data_offset, then the name.
    fn field_in_chain(&self, mut offset: u64, name: &[u8]) -> Option<u64> {
        let mut field = vec![0u8; FIELD_FIXED as usize + name.len()];
        for _ in 0..MAX_CHAIN {
            if offset == 0 {
                return None;
            }
            let size = self.object(offset, OBJECT_FIELD, &mut field, FIELD_FIXED)?;
            if size == field.len() as u64 && &field[FIELD_FIXED as usize..] == name {
                return Some(u64_at(&field, 32));
            }
            offset = u64_at(&field, 24);
        }

        None
    }

    fn bucket_head(&self, table: u64, buckets: u64, hash: u64) -> Option<u64> {
        let mut item = [0u8; 8];
        self.read(table.checked_add(hash % buckets * 16)?, &mut item)?;
        Some(u64_at(&item, 0))
    }

    /// DATA: object header, hash, next_hash_offset, next_field_offset, entry_offset, entry_array_offset, n_entries;
    /// in a compact file then tail_entry_array_offset and tail_entry_array_n_entries; then the payload.
    fn data(&self, offset: u64) -> Option<Data> {
        let mut data = [0u8; 72];
        let fixed = self.data_fixed();
        let size = self.object(offset, OBJECT_DATA, &mut data[..fixed as usize], fixed)?;

        Some(Data {
            size,
            flags: data[1],
            hash: u64_at(&data, 16),
            next_hash_offset: u64_at(&data, 24),
            next_field_offset: u64_at(&data, 32),
            entry_offset: u64_at(&data, 40),
            entry_array_offset: u64_at(&data, 48),
            n_entries: u64_at(&data, 56),
            tail: self.compact.then(|| (u64::from(u32_at(&data, 64)), u64::from(u32_at(&data, 68)))),
        })
    }

    fn data_fixed(&self) -> u64 {
        if self.compact { 72 } else { 64 }
    }

    fn item_size(&self) -> u64 {
        if self.compact { 4 } else { 8 }
    }

    /// How many items the ENTRY_ARRAY object at `offset` has room for.
    fn entry_array_capacity(&self, offset: u64) -> Option<u64> {
        let mut array = [0u8; ENTRY_ARRAY_FIXED as usize];
        let size = self.object(offset, OBJECT_ENTRY_ARRAY, &mut array, ENTRY_ARRAY_FIXED)?;
        Some((size - ENTRY_ARRAY_FIXED) / self.item_size())
    }

    fn next_entry_array(&self, offset: u64) -> Option<u64> {
        let mut next = [0u8; 8];
        self.read(offset + OBJECT_HEADER, &mut next)?;
        Some(u64_at(&next, 0))
    }

    /// The entry the item at `index` of the ENTRY_ARRAY object at `offset` points at.
    fn item_entry(&self, offset: u64, index: u64) -> Option<Entry> {
        if index >= self.entry_array_capacity(offset)? {
            return None;
        }
        let mut item = [0u8; 8];
        let item = &mut item[..self.item_size() as usize];
        self.read(offset + ENTRY_ARRAY_FIXED + index * self.item_size(), item)?;
        let entry = if self.compact { u64::from(u32_at(item, 0)) } else { u64_at(item, 0) };

        self.entry(entry)
    }

    /// Reads the start of the object at `offset` into `buffer` if the object has the given type and is at least
    /// `min_size` bytes; returns its size.
    fn object(&self, offset: u64, kind: u8, buffer: &mut [u8], min_size: u64) -> Option<u64> {
        if !offset.is_multiple_of(8) {
            return None;
        }
        self.read(offset, buffer)?;
        let size = u64_at(buffer, 8);

        (buffer[0] == kind && size >= min_size && offset.checked_add(size)? <= self.size).then_some(size)
    }

    fn read(&self, offset: u64, buffer: &mut [u8]) -> Option<()> {
        let end = offset.checked_add(buffer.len() as u64)?;
        if offset == 0 || end > self.size {
            return None;
        }

        self.file.read_exact_at(buffer, offset).ok()
    }
}

struct Data {
    size: u64,
    flags: u8,
    hash: u64,
    next_hash_offset: u64,
    next_field_offset: u64,
    entry_offset: u64,
    entry_array_offset: u64,
    n_entries: u64,
    /// Compact files only: the last entry array, and how many items it holds.
    tail: Option<(u64, u64)>,
}

/// SipHash-2-4, which journal files with the keyed-hash flag use, keyed with the file's id.
pub fn siphash24(data: &[u8], key: &[u8; 16]) -> u64 {
    let k0 = u64::from_le_bytes(key[..8].try_into().unwrap());
    let k1 = u64::from_le_bytes(key[8..].try_into().unwrap());
    let mut v = [0x736f6d6570736575 ^ k0, 0x646f72616e646f6d ^ k1, 0x6c7967656e657261 ^ k0, 0x7465646279746573 ^ k1];

    let round = |v: &mut [u64; 4]| {
        v[0] = v[0].wrapping_add(v[1]);
        v[1] = v[1].rotate_left(13) ^ v[0];
        v[0] = v[0].rotate_left(32);
        v[2] = v[2].wrapping_add(v[3]);
        v[3] = v[3].rotate_left(16) ^ v[2];
        v[0] = v[0].wrapping_add(v[3]);
        v[3] = v[3].rotate_left(21) ^ v[0];
        v[2] = v[2].wrapping_add(v[1]);
        v[1] = v[1].rotate_left(17) ^ v[2];
        v[2] = v[2].rotate_left(32);
    };
    let compress = |v: &mut [u64; 4], m: u64| {
        v[3] ^= m;
        round(v);
        round(v);
        v[0] ^= m;
    };

    let (chunks, remainder) = data.as_chunks::<8>();
    for chunk in chunks {
        compress(&mut v, u64::from_le_bytes(*chunk));
    }
    let mut last = [0u8; 8];
    last[..remainder.len()].copy_from_slice(remainder);
    last[7] = data.len() as u8;
    compress(&mut v, u64::from_le_bytes(last));

    v[2] ^= 0xff;
    for _ in 0..4 {
        round(&mut v);
    }

    v[0] ^ v[1] ^ v[2] ^ v[3]
}

/// `system.journal`, and archived `system@....journal` or `system@....journal~`, in the persistent or the runtime
/// journal; not `user-1000.journal` and the like.
pub fn is_system_file(name: &str) -> bool {
    name == "system.journal" || name.starts_with("system@")
}

pub fn hex(id: &[u8; 16]) -> String {
    id.iter().map(|byte| format!("{byte:02x}")).collect()
}

/// A boot id as 32 hexadecimal digits.
pub fn parse_id(text: &[u8]) -> Option<[u8; 16]> {
    if text.len() != 32 {
        return None;
    }
    let mut id = [0u8; 16];
    for (byte, pair) in id.iter_mut().zip(text.as_chunks::<2>().0) {
        *byte = u8::from_str_radix(std::str::from_utf8(pair).ok()?, 16).ok()?;
    }

    Some(id)
}

fn u32_at(bytes: &[u8], offset: usize) -> u32 {
    u32::from_le_bytes(bytes[offset..offset + 4].try_into().unwrap())
}

fn u64_at(bytes: &[u8], offset: usize) -> u64 {
    u64::from_le_bytes(bytes[offset..offset + 8].try_into().unwrap())
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn tells_system_files_from_user_files() {
        for name in ["system.journal", "system@4f0e3b1c2d5a4e6f8a9b0c1d2e3f4a5b-0000000000000001-0006618fc136cc11.journal", "system@0006618fc136cc11-1a2b3c4d5e6f7a8b.journal~"] {
            assert!(is_system_file(name), "{name}");
        }
        for name in ["user-1000.journal", "user-1000@1177ba121a82489c9941cb8147f0a75e-000000000159b06a-0006618fc136cc11.journal", "systemd.journal"] {
            assert!(!is_system_file(name), "{name}");
        }
    }

    // The test vectors from the SipHash paper's reference implementation: key 00..0f, message 00..(n-1).
    #[test]
    fn siphash24_matches_the_reference_vectors() {
        let key: [u8; 16] = std::array::from_fn(|i| i as u8);
        let message: Vec<u8> = (0..64).collect();
        assert_eq!(siphash24(&message[..0], &key), 0x726fdb47dd0e0e31);
        assert_eq!(siphash24(&message[..1], &key), 0x74f839c593dc67fd);
        assert_eq!(siphash24(&message[..8], &key), 0x93f5f5799a932462);
        assert_eq!(siphash24(&message[..15], &key), 0xa129ca6149be45e5);
        assert_eq!(siphash24(&message[..63], &key), 0x958a324ceb064572);
    }

    #[test]
    fn parses_a_boot_id() {
        let id = parse_id(b"cfcbf6dfaab7421faa386f832df87b5f").unwrap();
        assert_eq!(hex(&id), "cfcbf6dfaab7421faa386f832df87b5f");
        assert!(parse_id(b"cfcbf6dfaab7421faa386f832df87b5").is_none());
        assert!(parse_id(b"zzcbf6dfaab7421faa386f832df87b5f").is_none());
    }

    #[test]
    fn keeps_the_earliest_and_the_latest_entry() {
        let entry = |seqnum| Entry { seqnum_id: [1; 16], seqnum, realtime: 0, monotonic: 0, boot_id: [2; 16], xor_hash: 0 };
        let mut first = None;
        let mut last = None;
        for seqnum in [5, 3, 9, 4] {
            keep(&mut first, entry(seqnum), Ordering::Less);
            keep(&mut last, entry(seqnum), Ordering::Greater);
        }
        assert_eq!(first.unwrap().seqnum, 3);
        assert_eq!(last.unwrap().seqnum, 9);
    }
}
