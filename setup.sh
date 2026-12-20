#!/usr/bin/env bash
# One-time setup: fetch the repositories under test at the pinned commits, fetch Node and the agent harnesses,
# build the sandbox image, and make the Python environment for bench_engine.py.
# Needs: git, curl, python3 with venv, Docker. No root. Written 20 December 2026 from the files the original
# setup left behind; NOT yet re-run from a clean machine. If a step fails, docs/runbook.md stages 1 to 4 explain it.
set -euo pipefail
B=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd); cd "$B"
NODE_VERSION=v26.13.1
case "$(uname -m)" in aarch64|arm64) NA=arm64;; x86_64) NA=x64;; *) echo "unsupported processor $(uname -m)" >&2; exit 1;; esac

# 1. Repositories under test. The bench never modifies these clones.
mkdir -p repos logs work cache results/runs models
pin() { [ -d "repos/$1/.git" ] || git clone -q "https://github.com/maludb/$1.git" "repos/$1"; git -C "repos/$1" checkout -q "$2"; }
pin maludb-os-core     58dc9f5b02e4af484fa99a0f9f377f3f95054fce
pin maludb-os-gl       a040d7668338957afe9fe85666c25c20d47d386e
pin maludb-os-helpdesk 4214cb2d78b9ae5b68740aea0396b8a8bb30b3fc

# 2. Node, once for the host-mounted harness directory and once inside the sandbox image.
if [ ! -x tools/node/bin/node ]; then
  curl -fsSL "https://nodejs.org/dist/$NODE_VERSION/node-$NODE_VERSION-linux-$NA.tar.xz" -o /tmp/node-bench.tar.xz
  mkdir -p tools/node && tar -xJf /tmp/node-bench.tar.xz -C tools/node --strip-components=1 && rm /tmp/node-bench.tar.xz
fi
rm -rf sandbox/node && cp -r tools/node sandbox/node

# 3. Agent harnesses, at the versions in the lock files (Claude Code, Pi, OpenCode).
export PATH="$B/tools/node/bin:$PATH"
(cd tools/harness && npm ci --no-audit --no-fund)
(cd sandbox/harness && npm ci --no-audit --no-fund)

# 4. Sandbox image. If your user reaches Docker through a group you are not logged into, run this script under
#    `sg docker -c ./setup.sh`.
docker build -t maluos-agent-sandbox:1 sandbox

# 5. Python environment for the engine screen (bench_engine.py) and the weight downloads.
[ -d .venv-vllm ] || python3 -m venv .venv-vllm
.venv-vllm/bin/pip install -q httpx huggingface_hub

echo "Setup done. Next: download a model, start its serve-*.sh, then see README.md."
