#!/bin/bash
# Installs the site blocker as a system service that runs a root-owned copy of the code in
# /opt/work-log/current, so that editing the project folder does not change what runs as root.
#
# The boot analyzer (tools/boot-analyzer), which the service runs to read the system log, is built here with
# cargo and goes into the same copy, so it waits along with the code.
#
# The first install goes live at once. A later one is only staged in /opt/work-log/pending: the
# running blocker switches to it once it has waited as long as a site taken off the list does
# (72 hours). php site-blocker-status.php shows when. The systemd unit goes with the code and waits
# along with it.
#
# Run it as yourself, not with sudo.
set -euo pipefail

if [ "$(id -u)" -eq 0 ]; then
    echo "Run this as yourself, not as root: it sets up sudo rules for your user." >&2
    exit 1
fi

user=${USER:-$(id -un)}
service_name=site-blocker
setup_dir="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
project_dir="$(dirname "$setup_dir")"
install_dir=/opt/work-log
unit_path=/etc/systemd/system/$service_name.service
sudoers_path=/etc/sudoers.d/$user

# A symbolic link could point root at a file anyone can change; the blocker refuses such a version too.
links=$(find "$project_dir/bootstrap.php" "$project_dir/site-blocker.php" "$project_dir/src" -type l)
if [ -n "$links" ]; then
    echo "Symbolic links are not allowed in the code that runs as root. Nothing was changed:" >&2
    echo "$links" >&2
    exit 1
fi

# Built as you, before anything is changed. cargo is often only in ~/.cargo/bin, which not every shell has on its PATH.
cargo=$(command -v cargo || echo "$HOME/.cargo/bin/cargo")
"$cargo" build --release --quiet --manifest-path "$project_dir/tools/boot-analyzer/Cargo.toml"

# The code is copied as a whole and only then moved into place, so the blocker never sees half of it.
sudo mkdir -p "$install_dir"
incoming=$(sudo mktemp -d "$install_dir/incoming.XXXXXX")
sudo cp -r "$project_dir/bootstrap.php" "$project_dir/site-blocker.php" "$project_dir/src" "$incoming/"
sudo install -D -m 0755 "$project_dir/tools/boot-analyzer/target/release/boot-analyzer" "$incoming/bin/boot-analyzer"
sed "s#/var/www/work-log#$project_dir#g" "$setup_dir/$service_name.service" | sudo tee "$incoming/$service_name.service" > /dev/null
sudo chown -R root:root "$incoming"
sudo chmod -R u=rwX,go=rX "$incoming"

if [ -d "$install_dir/current" ]; then
    # The unit as well: the blocker installs the one in current once the wait is over.
    sudo rm -rf "$install_dir/pending"
    sudo mv "$incoming" "$install_dir/pending"
    echo "Staged in $install_dir/pending: the site blocker switches to it in 72 hours."
    if [ ! -f "$unit_path" ]; then
        sudo install -o root -g root -m 0644 "$install_dir/current/$service_name.service" "$unit_path"
    fi
else
    sudo mv "$incoming" "$install_dir/current"
    sudo install -o root -g root -m 0644 "$install_dir/current/$service_name.service" "$unit_path"
fi

# Lets the work log tracker enable and start the blocker again without a password.
sudoers=$(mktemp)
cat > "$sudoers" <<EOF
$user ALL=(root) NOPASSWD: /usr/bin/systemctl enable $service_name.service
$user ALL=(root) NOPASSWD: /usr/bin/systemctl start $service_name.service
EOF
/usr/sbin/visudo -cqf "$sudoers"
sudo install -o root -g root -m 0440 "$sudoers" "$sudoers_path"
rm -f "$sudoers"

sudo systemctl daemon-reload
sudo systemctl enable --now "$service_name.service"
