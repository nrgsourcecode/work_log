#!/bin/bash
# Removes the work log tracker. Stopping it would power the machine off (shutdown guard), so it is
# only disabled and its unit deleted: the running tracker ends with the next reboot.
set -euo pipefail

service_name=work-log
service_path=~/.config/systemd/user

systemctl --user disable "$service_name.service" 2>/dev/null || true
rm -f "$service_path/$service_name.service"
systemctl --user daemon-reload
echo "Disabled. The running tracker ends with the next reboot."
