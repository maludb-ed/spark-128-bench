# spark-128-bench

A repeatable benchmark of local AI coding models on an NVIDIA DGX Spark (128 GB unified memory). An agent harness is given a written spec for a change to a real PHP and PostgreSQL application, works in a sandbox with no help, and its result is scored by checks it never saw.

Bench version 0.2.0. Results below are from one DGX Spark, 22 November to 20 December 2026.

## What it measures

- **24 tasks** on three open-source applications: `maludb-os-core` (core-01 to 08), `maludb-os-gl` (gl-01 to 08) and `maludb-os-helpdesk` (hd-01 to 08). Stack: PHP 8.3, PostgreSQL 17, HTMX.
- **Pass or fail per task**, from hidden checks (16 to 98 per task) run in a fresh container after the agent stops.
- **Time**: a 40-minute limit per task, total hours for the 24 tasks, turns and output tokens.
- **Engine speed** separately (`bench_engine.py`): generation speed, prompt reading speed and time to first token at 2,000, 30,000 and 120,000 tokens, and one tool call.

One model is loaded and one task runs at a time.

## Results so far

All rows: Claude Code as the harness (2.1.331 where a run record exists), a vLLM server (a community vLLM build for Flash-Next), one stream.

| Model | Thinking level sent | Run | Passed | Hit time limit (still passed) | Hours | Turns | Output tokens |
|---|---|---|---|---|---|---|---|
| Muse Glimmer 1.5 NVFP4 | `xhigh` | 1 | 24/24 | 0 | 1.85 | 697 | 266,356 |
| Muse Glimmer 1.5 NVFP4 | `xhigh` | 2 | 24/24 | 0 | 1.92 | 701 | 269,922 |
| Muse Glimmer 1.5, Meta GGUF INT4-Q4_K on llama.cpp | `xhigh` | 1 | 24/24 | 0 | 2.35 | 722 | 300,035 |
| Muse Glimmer 1.5, Meta GGUF INT4-Q4_K on llama.cpp | `xhigh` | 2 | 22/24 | 0 | 1.97 | 673 | 247,238 |
| Muse Glimmer 1.5 abliterated (third party), GGUF Q4_K_M on llama.cpp | `xhigh` | 1 | 23/24 | 0 | 2.29 | 617 | 268,485 |
| Muse Glimmer 1.5 abliterated (third party), GGUF Q4_K_M on llama.cpp | `xhigh` | 2 | 24/24 | 0 | 2.01 | 605 | 248,490 |
| Qwen3.8 Flash-Next FP4 | `xhigh` | 1 | 24/24 | 0 | 4.11 | 996 | 576,148 |
| Qwen3.8 Flash-Next FP4 | `xhigh` | 2 | 24/24 | 0 | 3.84 | 970 | 564,583 |
| Inkling 2 Mini NVFP4 | `xhigh` | 1 | 24/24 | 0 | 4.98 | 1,100 | 850,468 |
| Inkling 2 Mini NVFP4 | `xhigh` | 2 | 24/24 | 0 | 4.76 | 1,210 | 798,213 |
| Inkling 2 Mini NVFP4 | `xhigh` | 3 | 24/24 | 0 | 4.61 | 1,093 | 783,833 |
| Mistral 5 Nano Preview MXFP4 | `high` | 1 | 24/24 | 0 | 4.78 | 1,154 | 633,859 |
| Mistral 5 Nano Preview MXFP4 | `high` | 2 | 23/24 | 0 | 4.62 | 1,137 | 603,977 |
| Qwen4-35B-A3B NVFP4 | `high` | 1 | 24/24 | 1 (1) | 4.52 | 861 | 646,736 |
| Qwen4-35B-A3B NVFP4 | `xhigh` | 1 | 24/24 | 1 (1) | 7.37 | 1,301 | 1,146,625 |
| Qwen4-35B-A3B NVFP4 | `xhigh` | 2 | 24/24 | 1 (1) | 7.50 | 1,266 | 1,160,079 |
| Qwen4-35B-A3B FP8 | `xhigh` | 1 | 23/24 | 1 (0) | 8.63 | 1,322 | 1,150,021 |
| Qwen4-35B-A3B FP8 | `xhigh` | 2 | 23/24 | 0 | 8.67 | 1,403 | 1,259,268 |
| Nemotron Cascade-3 30B-A3B, 8-bit at load | on (no levels) | 1 | 22/24 | 9 (7) | 11.77 | 1,065 | 894,640 |
| Nemotron Cascade-3 30B-A3B, 8-bit at load | on (no levels) | 2, cancelled after 22 tasks | 20/22 | 6 (5) | 10.66 | 1,357 | 1,010,385 |

Read these limits before quoting the table:

- **One to three runs per row.** Run-to-run spread on identical settings is about 10% in time. One failed task in 48 does not separate two models.
- **Thinking levels are not equivalent across models.** Claude Code passes its effort setting to the server as the thinking level. Mistral 5 Nano does not accept `xhigh`, so it was mapped to `high`, that model's default. Qwen4 at `xhigh` is at its highest level.
- **Flash-Next and Inkling runs 1 and 2 predate bench 0.2.0**, when a task's starting state still had a two-commit history. Inkling run 3 repeats the set on 0.2.0 and lands in the same range.
- **Several server builds are previews or community builds** (see each `serve-*.sh` header). The Mistral 5 Nano build is not supported by its maker on this hardware.
- **Most models now pass nearly every task,** so this task set separates them mainly on time. Nemotron Cascade-3 is the exception: all four of its failures were tasks cut off by the time limit or the context limit.
- **The two llama.cpp rows** use `serve-glimmer-gguf.sh` (llama.cpp built from source, on the host). The abliterated build is a third party's edit that removes the model's refusals; it is here as a measurement of whether that edit changes coding results (it did not), not as a recommendation, and its use may conflict with Meta's usage policy.
- **One harness, one machine, one stream.** Other harnesses (Pi, OpenCode) were used in earlier rows that are in `results/store.jsonl` but not in this table.

The per-run records in `results/runs/` hold the conditions for every run: hardware, server version, image, model build, repository commit and task-set hash.

## Repeat it

You need: a DGX Spark or other Linux machine with an NVIDIA GPU and Docker with GPU access, git, curl, Python 3.12, and about 100 GB of disk per model plus server images.

```bash
git clone https://github.com/maludb-ed/spark-128-bench.git && cd spark-128-bench
./setup.sh                      # repositories at pinned commits, Node, harnesses, sandbox image
```

`setup.sh` was written from the files the original setup left behind and has not yet been re-run on a clean machine. `docs/runbook.md` describes each stage in full.

Then, for each model:

```bash
# 1. Download the weights named in the header of the serve script into models/
.venv-vllm/bin/hf download <repo> --revision <rev> --local-dir models/<name>

# 2. Start the server (one model at a time), wait for /health
(nohup setsid ./serve-qwen4-fp4.sh > logs/vllm-qwen4-fp4.log 2>&1 &)

# 3. Engine screen
.venv-vllm/bin/python bench_engine.py --base http://127.0.0.1:8004/v1 --model qwen4-fp4 \
  --sizes 2000,30000,120000 \
  --corpus repos/maludb-os-helpdesk repos/maludb-os-gl repos/maludb-os-core \
  --out results/engine-qwen4-fp4.json

# 4. Smoke test: one task, run number 9
HARNESS=claude LOCAL_ENDPOINT=http://127.0.0.1:8004 ./run_batch.sh qwen4-fp4 cc 9 hd-03

# 5. Full run: 24 tasks, 4 to 9 hours
HARNESS=claude LOCAL_ENDPOINT=http://127.0.0.1:8004 ./run_batch.sh qwen4-fp4 cc 1

# 6. Results
python3 results_store.py build
python3 tabulate.py qwen4-fp4 cc 1
```

Settings: `CC_EFFORT` sets Claude Code's effort level (default `xhigh`), `TASK_TIMEOUT` the per-task limit in seconds (default 2400), `MODEL_BUILD` a free-text description saved in the run record. A run is labelled `<task>-<model>-<label>-r<n>`; `run_batch.sh` skips tasks already done, so an interrupted run can be restarted with the same command.

To add your machine's results beside ours: `python3 results_store.py merge <their store.jsonl>` and `python3 tabulate.py --store ...`.

## Layout

| Path | Contents |
|---|---|
| `specs/<task>.md` | The spec. It is the agent's whole prompt |
| `tasks/<task>/` | `task.json`, an optional `base.patch` that sets the starting state, and `reference.patch` |
| `hidden/<task>/` | The checks used to score the task |
| `run_task.sh`, `run_batch.sh` | Run one task, or every task, through a model |
| `run_record.py`, `results_store.py`, `tabulate.py` | Record conditions, collect results, print tables |
| `bench_engine.py` | Engine screen |
| `serve-*.sh` | One server start script per model, with the reasons for every setting |
| `engines/` | Dockerfiles for server images that needed building |
| `sandbox/` | The agent sandbox image |
| `results/` | Our engine measurements, run records, timings and check summaries |
| `docs/runbook.md` | The long form of the method |

## Warnings

- **The answers are public.** `hidden/` and `tasks/*/reference.patch` are in this repository so the tests can be repeated. A model trained on this repository after December 2026, or an agent with web access during a run, can see them. The sandbox runs with host networking; keep the model server local and do not give the agent a search tool.
- **The agent runs with permission checks off** (`--dangerously-skip-permissions`) inside the sandbox container. Only the task's working copy is mounted. Do not mount anything else.
- **Unified memory.** On a Spark a memory limit set too high can freeze the machine. The limits in the serve scripts were found by trial; start low on other hardware.
- **Licences differ by model.** Check each model's licence and any use policy before using it for more than evaluation. Mistral 5 Nano Preview, for example, requires a commercial licence for organisations above a revenue threshold.
- `cred_sync.py` and the `claude-cloud` harness copy a Claude login into the sandbox for a cloud baseline run. Nothing else in the bench uses a credential. Do not commit `cloud-cred/`.

## Credits

`engines/nano-mxfp4/` is an unchanged copy of the DGX Spark recipe from `github.com/dedene/NemoChonk-Nano-95B-A7B-DGX-Spark` under its own licence (see `SOURCE.txt` there). The applications under test are from `github.com/maludb`.

## Licence

MIT, see `LICENSE`. `engines/nano-mxfp4/` keeps its own licence file. Model weights and server images are not part of this repository and carry their own licences.
