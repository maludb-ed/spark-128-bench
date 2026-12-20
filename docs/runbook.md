# Runbook: repeating the local AI coding stack benchmark

Draft 1, 26 November 2026. This is the step-by-step companion to the methodology deck and the report in this folder. It tells an engineer how to repeat the benchmark on the same DGX Spark, or on different equipment, and which parts an agent skill can do for them.

**Status of this draft.** Stages 5 to 10 use commands that were run on the Spark this week and are copied from the working scripts. Stages 1 to 4 were done once at the start and are written from the files they left behind; they have not been re-run from a clean machine. Each stage is marked **Run this week** or **Reconstructed**. Section 13 lists what must be fixed before the bench moves to another machine.

## 1. What you end up with

- A table of engine speed per model and server: generation speed, prompt reading speed, time to first token, memory.
- A table of task results per configuration: tasks passed out of 24, tasks that hit the time limit, total hours.
- A recommendation: one model, one server, one harness, with a low-memory fallback.
- A working handoff loop that takes a spec and returns a branch and a report.

Expect two to three working days of wall time for four configurations run twice. Almost all of it is unattended GPU time: a 24-task run takes 4 to 12 hours.

## 2. What you need

| Need | On the Spark | On other equipment |
|---|---|---|
| GPU memory | 121 GiB shared with the CPU | Decides the shortlist; see stage 2 |
| Processor | aarch64 | Container images and model builds must match |
| Disk | About 340 GB used: 140 GB of weights, 75 GB of server images, clones | Same order of size |
| Docker with GPU access | `docker run --gpus all` works; this user reaches Docker through `sg docker -c "..."` | If the user is in the `docker` group, drop the `sg docker -c` wrapper |
| Python 3.12 and git | Present | Present |
| The repositories | Clones under `repos/`, never modified | Same clones at the same commits |
| A Claude login | For the cloud control run and the orchestrator only | Same |

Root access is not needed after Docker is installed.

## 3. Layout

Everything lives in one directory, here `/home/maluos/llm-bench`, called `$B` below. Since 26 November the scripts find this directory from their own location, so the bench can be copied or moved as a whole; set the `BENCH` environment variable only to point a script at a different copy. A smoke task passed when run through a different path.

| Path | Contents |
|---|---|
| `repos/` | Read-only clones of the repositories under test |
| `specs/<task>.md` | The frozen spec for each task. It is the agent's whole prompt |
| `tasks/<task>/` | `task.json`, an optional `base.patch` that sets the starting state, and `reference.patch` |
| `hidden/<task>/run.sh` | The hidden checks. Agents never see this directory |
| `sandbox/` | Dockerfile for the agent sandbox image `maluos-agent-sandbox:1` |
| `tools/harness/` | The agent harnesses, installed with npm |
| `models/`, `cache/` | Model weights and server caches |
| `serve-*.sh` | One start script per model and server |
| `run_task.sh`, `run_batch.sh` | Run one task; run a set of tasks serially |
| `bench_engine.py` | Engine speed measurement |
| `tabulate.py` | Summarises task runs |
| `run_record.py` | Writes the conditions of each run: machine, server, versions, task-set hash |
| `results_store.py` | One store for results from every machine: `results/store.jsonl` |
| `results/runs/` | One set of files per task run: `.meta`, `.jsonl`, `.diff`, `.hidden.log`, `.err` |
| `results/engine-*.json` | Engine measurements |
| `work/` | The clone each run worked on |
| `handoff/` | Dispatcher and orchestrator |
| `logs/` | Server and batch logs |

## 4. Rules that apply to every stage

These come from faults met during the first run. Breaking any of them cost hours.

1. **One model loaded, one job running.** Stop the previous server before starting the next. Never start two batches.
2. **Do not edit `run_task.sh` or `run_batch.sh` while a batch is running.** Bash reads the script as it goes; an edit broke a task in flight.
3. **Start long jobs detached.** Use `(nohup setsid ... > logs/x.log 2>&1 &)` so a dropped session does not kill the run. Work inside `tmux` as well.
4. **Smoke-test before a full run.** One short task (`hd-03`, about two minutes on a working stack) proves the server, the harness and the checks are connected.
5. **Never write to `repos/`, and never show `hidden/`, `tasks/` or `specs/` to an agent or orchestrator.**
6. **Record versions.** Image digests, model revisions and harness versions go in the report with the results.
7. **A harness fault is not a model failure.** Fix it, rerun the affected tasks, and say so in the report.

## 5. Stage 1: check the machine (Reconstructed)

```bash
nvidia-smi                                   # GPU visible
free -g                                      # memory available to models
uname -m                                     # aarch64 or x86_64
df -h $HOME                                  # at least 400 GB free
sg docker -c "docker run --rm --gpus all ubuntu:24.04 nvidia-smi"   # GPU reaches containers
```

Write down the memory figure. Every later choice depends on it.

## 6. Stage 2: shortlist (Reconstructed)

Apply three filters to each candidate model, in this order:

1. **Memory.** Weights plus the context cache must fit with room for the sandbox and its database. On the Spark, a server using 103 GB left under 20 GB and still worked; a 594B-parameter model was excluded outright.
2. **Licence.** Read the licence and any use policy the model card links to. A model can declare Apache-2.0 and still attach an acceptable-use policy.
3. **A build for this hardware.** Check that weights in a suitable compressed format exist, and that a server image runs on the machine's processor and GPU.

Then pick the candidates per layer. The first run used:

| Layer | Tested | Notes |
|---|---|---|
| Model | Qwen3.8-27B (NVFP4), Qwen3.8-Flash-Next (FP4-Local), Inkling 2 Mini (NVFP4) | About 54, 103 and 60 GB in use as configured |
| Server | vLLM 0.34 (native venv and two vendor containers), Ollama 0.40.18 | Each model needed its own vLLM build |
| Harness | Pi 1.6.0, OpenCode 1.19.6, Claude Code 2.1.331 | All installed in one npm directory |
| Control | Claude Sonnet 5.5 through Claude Code | Cloud |

On equipment with more memory, revisit the shortlist: larger models that were excluded here may fit.

## 7. Stage 3: build the sandbox and harnesses (Reconstructed)

```bash
cd $B
# Harnesses: a Node runtime in tools/node, the three agents in tools/harness
cd tools/harness && npm install @anthropic-ai/claude-code @earendil-works/pi-coding-agent opencode-ai && cd $B
# Sandbox image: Ubuntu 24.04, PHP 8.3, PostgreSQL 17, Python 3, git, plus copies of node/ and harness/
cp -r tools/node tools/harness sandbox/
sg docker -c "docker build -t maluos-agent-sandbox:1 sandbox/"
```

- The sandbox must contain what the repositories' own test scripts need. For a different codebase, change `sandbox/Dockerfile`, not the run scripts.
- The host needs no Node. Run npm inside a container if the host has none.
- Harness settings live in `pi-agent/models.json` (Pi) and `oc-config/opencode.json` (OpenCode). Each lists the served model names and ports. Claude Code needs no file; `run_task.sh` passes the endpoint in the environment.
- Pi needs `"compat": {"thinkingFormat": "qwen-chat-template"}` for Qwen models, or its thinking switch does nothing.

## 8. Stage 4: the tasks (Reconstructed; the tasks exist)

Reuse the 24 tasks unchanged when the aim is to compare equipment or models. They are `hd-01` to `hd-08`, `core-01` to `core-08` and `gl-01` to `gl-08`.

To add a task, each one needs four things:

| File | Purpose |
|---|---|
| `specs/<id>.md` | What to build or fix, with every edge case the checks will test |
| `tasks/<id>/task.json` | Id, repository name, kind, summary |
| `tasks/<id>/base.patch` | Optional. Introduces the bug, so the starting state is HEAD plus this patch |
| `hidden/<id>/run.sh` | The checks. Prints `ok` or `FAIL` lines and `N passed, M failed`; exits 0 only when all pass |

Validate every task three ways before using it, as the authoring reports in `tasks/*-authoring-report.md` record:

1. On the starting state the checks **fail**, and only the checks for the requested change fail.
2. With `reference.patch` applied, every check passes.
3. Run again; it passes again. This catches checks that depend on leftover state.

## 9. Stage 5: serve a model (Run this week)

Weights are downloaded once, pinned to a revision:

```bash
.venv-hf/bin/hf download <repo-id> --revision <commit> --local-dir models/<name>
```

Then start one server. Each script binds to 127.0.0.1 only.

| Model | Start | Port | Ready after | Stop |
|---|---|---|---|---|
| Qwen3.8-27B | `./serve-27b-vllm.sh` | 8000 | a few minutes | kill the `vllm serve` process |
| Flash-Next | `sg docker -c ./serve-flashnext-b12x.sh` | 8001 | several minutes | `sg docker -c "docker stop flashnext"` |
| Inkling 2 Mini | `sg docker -c ./serve-inkling-vllm.sh` | 8002 | about 250 s | `sg docker -c "docker stop inkling"` |

```bash
cd $B
(nohup setsid sg docker -c ./serve-inkling-vllm.sh > logs/vllm-inkling.log 2>&1 &)
until curl -sf http://127.0.0.1:8002/v1/models >/dev/null; do sleep 10; done
free -g | sed -n 2p                          # record memory in use
```

On other equipment the start script is the part that changes most: the image, the compressed-weights format, `--gpu-memory-utilization`, `--max-model-len` and the speculative decoding settings. Start from the model card's recipe, then change only: listen on 127.0.0.1, mount weights read-only, two sequences.

## 10. Stage 6: measure the engine (Run this week)

```bash
.venv-vllm/bin/python bench_engine.py --base http://127.0.0.1:8002/v1 --model inkling-2-mini \
  --sizes 2000,30000,120000 \
  --corpus repos/maludb-os-helpdesk repos/maludb-os-gl repos/maludb-os-core \
  --out results/engine-vllm-inkling.json
```

- It reports generation speed on PHP, PL/pgSQL and prose, prompt reading speed, cold and cached time to first token at each prompt size, and whether a forced tool call comes back correct.
- Add `--no-think` for models whose thinking can be switched off, and record which setting was used.
- This takes minutes. Do it before any task run: a server that reads prompts slowly or fails on the largest prompt will also fail the task run. Ollama showed both here, and then lost 8 of 24 tasks.

## 11. Stage 7: run the tasks (Run this week)

Smoke test, then the full run:

```bash
cd $B
# one short task
sg docker -c "HARNESS=claude LOCAL_ENDPOINT=http://127.0.0.1:8002 ./run_batch.sh inkling-2-mini smoke 1 hd-03"
# all 24, detached
(nohup setsid sg docker -c "HARNESS=claude LOCAL_ENDPOINT=http://127.0.0.1:8002 ./run_batch.sh inkling-2-mini cc 1" \
   > logs/batch-ink-vllm-cc-r1.log 2>&1 &)
```

`run_batch.sh <model> <label> <run-number> [task ...]`

| Setting | Values | Meaning |
|---|---|---|
| `HARNESS` | unset (Pi), `opencode`, `claude` | Which agent drives the model |
| `LOCAL_ENDPOINT` | default `http://127.0.0.1:8001` | Server address, for the `claude` harness |
| `<label>` | for Pi: the thinking level (`off`, `high`); otherwise a free name such as `cc` | Becomes part of the run name |
| `TASK_TIMEOUT` | default 2400 | Seconds per task |
| `HARDWARE_ID` | default: the machine's product name, or the file `hardware.id` | Name of this machine in the results store. Set it when two machines share a product name |
| `PATTERN`, `CONCURRENCY` | default `A`, 1 | Deployment pattern and number of tasks running at once, recorded with the run |
| `MODEL_BUILD` | unset | Weights and quantisation, when the weights carry no downloader revision |

- A run is named `<task>-<model>-<label>-r<n>`. Give each configuration its own label; two servers serving the same model name need different labels (`cc` and `ccollama`).
- A batch skips tasks that already have a result, so an interrupted batch can be restarted with the same command.
- Claude Code against a local vLLM needs `--effort xhigh`; the server rejects the default. `run_task.sh` already passes it.
- To watch progress: `grep -c hidden_exit logs/<batch>.log` gives tasks finished.
- Run each configuration at least twice. Identical runs here differed by up to one task.
- Every task writes `results/runs/<label>.record.json` before the agent starts: machine, deployment pattern, server kind and version, weights revision, harness version, sandbox image, repository commit and a hash of the task set. After the smoke test, open it and check nothing that matters is null.
- The saved `.diff` is taken against the starting commit. Before 27 November 2026 it was taken against the last commit, so it came out empty whenever the agent committed its own work: 114 of 294 passing runs. Their scores are unaffected, because the checks ran on the files; the change itself is still in `work/<label>/` where that directory was kept.
- The agent starts from a single commit with no earlier history (since 27 November 2026). Before that, bug-fix tasks carried a commit that held only the introduced bug, which `git show` would reveal. Runs before that date started from the two-commit history; 3 of 120 bug-fix runs looked at it.

## 12. Stage 8: read the results (Run this week)

```bash
python3 tabulate.py inkling-2-mini cc 1 inkling-2-mini cc 2 flash-next cc 1        # one row per run set
python3 tabulate.py inkling-2-mini ccollama 1 --tasks                              # every task
```

For each failed task, find the cause before counting it against the model:

| Sign | Likely cause | Where to look |
|---|---|---|
| Agent exit 124 | Hit the time limit | Last lines of the `.jsonl`: a stalled shell command, a reasoning loop, or slow prompts |
| Exit 143, or a run of a few seconds | The agent or harness was killed | `.err`; check the agent did not kill its own process |
| Many time-outs on larger tasks only | Server failing on long prompts | Server log: crashes, reloads, assertion errors |
| Checks fail on an empty diff | The agent had no repository or made no change | `work/<label>/` and the `.diff` |
| The same edge-case checks fail across models | The model skipped a stated edge case | `.hidden.log` |
| Setup line fails in `.hidden.log` | The checks' own setup broke | Rerun the checks; fix the task, not the result |

A task that hit the time limit can still pass, because the checks run on whatever the agent left. Report both numbers.

To compare machines, put the results in one store:

```bash
python3 results_store.py build                    # this machine's runs into results/store.jsonl
python3 results_store.py merge other-store.jsonl  # add a store copied from another machine
python3 tabulate.py inkling-2-mini cc 1 --store   # one row per machine, with pattern and task-set hash
```

Compare rows only when the task-set hash matches. Runs made before 27 November 2026 have no run record; the store marks them and shows their task set as not recorded.

## 13. Stage 9: the cloud control (Run once, 24 November)

Running the same 24 tasks through a cloud model gives the baseline for speed and cost. `HARNESS=claude-cloud` in `run_task.sh` does this with Claude Code and a Claude login.

This step puts a login credential inside the sandbox. It was run once with the owner's explicit approval, using a copy of the credential file that was deleted afterwards. Get approval each time, and delete the copy when the run ends. The result here was 24 of 24 in 16.4 minutes for about $6.38 of usage.

## 14. Stage 10: the handoff loop (Run this week)

```bash
cd $B/handoff
# dispatcher alone: spec in, branch and report out
python3 dispatch.py run --model inkling-2-mini --repo ../repos/<repo> --spec spec.md --gate gate-dir
# orchestrator: ticket in, reviewed branch out (uses the Claude login on this machine)
python3 orchestrate.py --local-model inkling-2-mini --repo ../repos/<repo> --ticket ticket.md
```

- The chosen model must already be serving; the dispatcher checks and says which script to start.
- Exit code 0 is a passing branch, 2 is a hand-back, 1 is a setup problem.
- `handoff/README.md` has the contract; `handoff/orchestrator/SKILL.md` is the orchestrator's instruction set.

## 15. Before moving to other equipment

These are known gaps in the scripts as they stand.

| Gap | Effect | Fix |
|---|---|---|
| The serve scripts were changed to find the bench by their own location, but the servers have not been restarted since | A typing error in a start script would show only at the next model swap | Check the first start after 26 November |
| Serve scripts are specific to the Spark | They will not start elsewhere as written | Write one per model for the new machine (stage 5) |
| Ports are fixed per model in `pi-agent/models.json`, `oc-config/opencode.json` and `handoff/dispatch.py` | A new model needs three edits | Keep one table of models and ports; `dispatch.py` already has one |
| Stages 1 to 4 have not been re-run from a clean machine | Steps may be missing | Treat the first rebuild as a test of this runbook and correct it |
| The sandbox shares the host network | Agents can reach the network | Acceptable for a benchmark; decide again for production use |
| Results depend on run labels chosen by hand | Mislabelled runs are easy | Use `tabulate.py` and one naming rule per project. Run records now carry the conditions, so a label no longer has to |
| The dispatcher keeps full history, because it returns a branch | With `--base-patch` (used only by its self-test) the introduced bug is visible in history | Do not use the dispatcher with `--base-patch` for scoring |
| The repositories' own tests fail on the starting state of 3 of the 9 bug-fix tasks (checked 27 November 2026) | `hd-03` and `gl-02`: by design, the spec tells the agent which proof fails. `hd-01`: not intended; the slice 1 SLA proof names the faulty function, though the spec does not point to that suite. These three are easier than the other six | Left unchanged so earlier runs stay comparable. Report bug-fix results with this noted; record `exposed_by_own_tests` in `task.json` for new tasks. Suites that need a browser, an MCP environment or a `config/.env` could not be run and are unchecked |

What to keep, change and measure again:

- **Keep:** the tasks, specs, hidden checks, sandbox image, run scripts, time limit and pass rule.
- **Change:** model builds, server images and flags, memory limits, and the shortlist if more memory is available.
- **Measure again:** engine speed first, then at least two task runs per configuration, then the cloud control.

## 16. Agent skills: design

The aim is that an engineer can say "benchmark this model on this machine" to Claude Code and have it follow this runbook, including the rules in section 4. One large skill would load every stage into context each time, so the design is five small skills that each own one stage and hand over through files on disk. Drafts are in `llm-bench/skills/`.

| Skill | Stage | Use it when | Reads | Leaves behind | Stops and asks before |
|---|---|---|---|---|---|
| `bench-preflight` | 1 to 3 | Setting up a machine, or checking whether a model fits | Machine state, a model card | `preflight.md`: memory, processor, disk, fit verdict per model | Installing anything system-wide |
| `bench-serve` | 5, 6 | Starting, swapping or measuring a model server | `serve-*.sh`, model card recipe | A running server, `results/engine-*.json`, memory figure | Stopping a server while a batch is running |
| `bench-run` | 7 | Running tasks through a configuration | The served model, `run_batch.sh` | `results/runs/*`, a batch log | Starting a second batch; editing run scripts mid-run |
| `bench-results` | 8 | Asking for status, a table, or why a task failed | `results/runs/*`, server logs | A results table and a cause for each failure | Counting a harness or server fault against a model |
| `bench-task-author` | 4 | Adding or repairing a benchmark task | A repository, a change to test | Spec, starting patch, reference patch, hidden checks, validated three ways | Using a task whose checks pass on the starting state |
| `local-handoff` (exists) | 10 | Sending a ticket to the local agent | A ticket | Spec, gate, branch, `outcome.json` | Reporting `delivered` on a failing gate |

Design decisions:

- **Each skill carries the rules that apply to its stage**, with the reason for each, so the agent can judge cases the rule did not foresee.
- **Scripts do the repeatable work.** The skills call `run_batch.sh`, `bench_engine.py` and `tabulate.py`; they do not rebuild those steps each time.
- **Skills hand over through files**, so a run can continue in a new session or be picked up by a different person.
- **Long runs are started detached and then left.** The run skill starts the batch, confirms the first task is producing output, and reports how to check on it. It does not hold a session open for five hours.
- **Credentials are out of scope.** No skill copies a login into a sandbox; the cloud control stays a manual, approved step.

Not yet done for the skills:

- They have not been tested. The next step is two or three trial prompts per skill, run with and without the skill, and reviewed.
- They are not installed. To try one, copy its folder to `~/.claude/skills/`.
