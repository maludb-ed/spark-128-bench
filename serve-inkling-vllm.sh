#!/usr/bin/env bash
# Inkling 2 Mini (first-party NVFP4/MXFP8) on vLLM's day-0 image, flags from the vLLM recipe as packaged by the
# community Spark recipes: inkling parsers, DSpark speculative decoding, prefix caching, fixed KV budget.
B=${BENCH:-$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)}
exec docker run --rm --name inkling --gpus all --ipc host --network host --shm-size=16g --ulimit memlock=-1 --ulimit stack=67108864 \
  -v $B/models/Inkling-2-Mini:/model:ro -v $B/cache/ink-vllm:/root/.cache -e HF_HUB_OFFLINE=1 -e VLLM_CACHE_ROOT=/root/.cache/vllm \
  --entrypoint vllm vllm/vllm-openai:inkling-2-mini serve /model --served-model-name inkling-2-mini --host 127.0.0.1 --port 8002 \
  --max-model-len 262144 --max-num-seqs 2 --max-num-batched-tokens 8192 --kv-cache-memory-bytes $((32*1024*1024*1024)) \
  --gpu-memory-utilization 0.7 --enable-prefix-caching \
  --speculative-config '{"method":"dspark","num_speculative_tokens":7,"draft_sample_method":"probabilistic"}' \
  --reasoning-parser inkling --enable-auto-tool-choice --tool-call-parser inkling
