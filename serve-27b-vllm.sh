#!/usr/bin/env bash
# Stack 1 engine: Qwen3.8-27B NVFP4 on vLLM 0.34.0 with built-in MTP speculation.
cd "${BENCH:-$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)}"
export CUDA_HOME=/usr/local/cuda
export PATH=$PWD/.venv-vllm/bin:/usr/local/cuda/bin:$PATH
exec .venv-vllm/bin/vllm serve models/Qwen3.8-27B-NVFP4 \
  --served-model-name qwen3.8-27b \
  --host 127.0.0.1 --port 8000 \
  --max-model-len 131072 \
  --gpu-memory-utilization 0.40 \
  --kv-cache-dtype fp8 \
  --max-num-seqs 2 \
  --enable-auto-tool-choice --tool-call-parser qwen3_coder \
  --reasoning-parser qwen3 \
  --speculative-config '{"method":"mtp","num_speculative_tokens":2}'
