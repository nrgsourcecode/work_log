#!/bin/bash
set -euo pipefail

setup_dir="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
bash "$setup_dir/remove-work-log-service.sh"
bash "$setup_dir/remove-site-blocker-service.sh"
