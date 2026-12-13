#!/bin/bash
# Installs the GNOME Shell extension the work log takes screenshots of the focused window with, and enables it.
# GNOME Shell on Wayland loads a new extension only at login: log out and back in afterwards.
set -euo pipefail

uuid=work-log-screenshot@work-log.local
source_dir="$(cd "$(dirname "$0")" && pwd)/gnome-extension/$uuid"
pack_dir=$(mktemp -d)
trap 'rm -rf "$pack_dir"' EXIT

gnome-extensions pack --force --out-dir="$pack_dir" "$source_dir"
gnome-extensions install --force "$pack_dir/$uuid.shell-extension.zip"

# Enabled in the settings rather than with gnome-extensions enable, which needs the running shell to know it.
enabled=$(gsettings get org.gnome.shell enabled-extensions)
if [[ "$enabled" != *"'$uuid'"* ]]; then
    if [[ "$enabled" == "@as []" || "$enabled" == "[]" ]]; then
        enabled="['$uuid']"
    else
        enabled="${enabled%]}, '$uuid']"
    fi
    gsettings set org.gnome.shell enabled-extensions "$enabled"
fi

echo "Installed $uuid. Log out and back in to load it."
