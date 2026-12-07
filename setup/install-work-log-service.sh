#!/bin/bash
# Installs the work log tracker as a user service and starts it. With --at-next-boot it is only
# enabled, and starts with the next boot - for when the old tracker still runs until then.
set -euo pipefail

service_name=work-log
source_path="$(dirname "$0")/work-log.service"
target_path=~/.config/systemd/user/

mkdir -p $target_path
cp "$source_path" $target_path
systemctl --user daemon-reload
systemctl --user enable $service_name
if [ "${1:-}" != --at-next-boot ]; then
    systemctl --user start $service_name
fi
