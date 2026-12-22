#!/usr/bin/env bash
set -euo pipefail

mib() { echo $(($1 / 1048576)); }

total=0
printf '%-10s %8s %8s %8s\n' service anon peak limit
for service in $(docker compose ps --services | sort); do
  id=$(docker compose ps -q --no-trunc "$service")
  group="/sys/fs/cgroup/system.slice/docker-$id.scope"
  anon=$(awk '$1 == "anon" { print $2 }' "$group/memory.stat")
  printf '%-10s %8s %8s %8s\n' "$service" "$(mib "$anon")" "$(mib "$(cat "$group/memory.peak")")" "$(mib "$(cat "$group/memory.max")")"
  if grep -q '^oom_kill [1-9]' "$group/memory.events"; then
    echo "$service was killed for lack of memory" >&2
    exit 1
  fi
  total=$((total + anon))
done
echo "total anon: $(mib "$total") MiB"
