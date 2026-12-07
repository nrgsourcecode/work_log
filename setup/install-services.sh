#!/bin/bash
set -euo pipefail

setup_dir="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
bash "$setup_dir/install-site-blocker-service.sh"
bash "$setup_dir/install-work-log-service.sh"
