#!/usr/bin/env bash
# Qwen4-35B-A3B NVFP4 in the vLLM Qwen4 image, served as qwen4-fp4 on 127.0.0.1:8004.
# Image: vllm/vllm-openai:qwen4, pinned by digest (arm64, vLLM 0.1.dev26393+gf247de72b, pulled 4 December 2026).
# Recipe from the vLLM recipe page and one DGX Spark community report, changed to: listen on 127.0.0.1 only,
# weights read-only, 2 sequences (one developer), 262,144-token context, our own memory limit.
#
# Settings that differ from the vendor's recipe, and why:
#   --kv-cache-dtype fp8        the vendor's nvfp4 cache is reported to fail on this GPU (SM12x kernel sources missing)
#   num_speculative_tokens 1    reported faster than the vendor's 3 on a Spark; to be measured in the engine screen
#   disk_offload                keeps the 20.5 GB n-gram table on SSD, not in memory; to be measured in the engine screen
#
# Memory limit 0.40. UNTESTED ESTIMATE, correct it after the first start by comparing with free -g:
#   weights without the n-gram table about 25 GiB (46.9 GB less the 20.5 GB table), context cache for 2 x 262,144 tokens about 8 GiB, margin 15 GiB because the 4-bit expert layers' working memory is unmeasured: 48 GiB = 0.40 of 121.6 GiB.
# Never raise it above 0.68: 0.75 is reported to have frozen a Spark twice. Leave 10 GB for the sandbox.
#
#   VLLM_USE_RUST_FRONTEND=0  the vendor recipe sets 1, but that frontend answers 501 to /v1/messages, which Claude Code needs (found 5 December 2026)
#
# Start (never alongside another model server):
#   (nohup setsid sg docker -c ./serve-qwen4-fp4.sh > logs/vllm-qwen4-fp4.log 2>&1 &)
# Stop: docker stop qwen4-fp4
B=${BENCH:-$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)}
IMAGE=vllm/vllm-openai@sha256:63a160daa7b2c7eac713d2097c6d84d52d4ccf9a935788acdd610a563d39d286
[ -f "$B/models/Qwen4-35B-A3B-NVFP4/config.json" ] || { echo "weights not found in $B/models/Qwen4-35B-A3B-NVFP4" >&2; exit 1; }
exec docker run --rm --name qwen4-fp4 --gpus all --ipc host --network host \
  --ulimit memlock=-1 --ulimit stack=67108864 \
  -v "$B/models/Qwen4-35B-A3B-NVFP4":/model:ro \
  -e VLLM_USE_RUST_FRONTEND=${QWEN4_RUST_FRONTEND:-0} -e HF_HUB_OFFLINE=1 \
  "$IMAGE" /model --served-model-name qwen4-fp4 \
    --host 127.0.0.1 --port 8004 \
    --trust-remote-code --enable-prefix-caching --tensor-parallel-size 1 \
    --max-model-len 262144 --max-num-seqs 2 \
    --gpu-memory-utilization ${QWEN4_MEM:-0.40} \
    --disable-flashinfer-autotune --kv-cache-dtype fp8 \
    --enable-auto-tool-choice --tool-call-parser qwen4 --reasoning-parser qwen4 \
    --speculative-config "{\"method\":\"mtp\",\"num_speculative_tokens\":${QWEN4_MTP:-1},\"index_share_for_mtp_iteration\":true}" \
    --engram-config "{\"disk_offload\":${QWEN4_TABLE_ON_DISK:-true}}"
