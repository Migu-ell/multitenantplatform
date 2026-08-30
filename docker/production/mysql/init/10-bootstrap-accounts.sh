#!/bin/bash
set -Eeuo pipefail

exec /opt/saas/reconcile-grants.sh --bootstrap
