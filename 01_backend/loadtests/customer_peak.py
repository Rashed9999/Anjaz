"""Fixed-arrival test of actual customer HTTP endpoints on the disposable runner."""
import concurrent.futures
import json
import math
import os
from pathlib import Path
from queue import Queue
import time
import urllib.error
import urllib.request
import uuid

data = Path(os.environ["RUNNER_TEMP"]) / "capacity-customers.json"
pairs = json.loads(data.read_text())
latencies = []
host = "http://127.0.0.1:8765/api/v1/amial/transfer/"

def request(path, token, payload=None):
    headers = {"Authorization": "Bearer " + token, "Accept": "application/json",
               "Content-Type": "application/json", "Idempotency-Key": str(uuid.uuid4())}
    req = urllib.request.Request(host + path, headers=headers,
                                 data=None if payload is None else json.dumps(payload).encode())
    start = time.monotonic()
    try:
        with urllib.request.urlopen(req, timeout=15) as response:
            body = json.load(response)
    except urllib.error.HTTPError as exc:
        try:
            code = str(json.load(exc).get("code", ""))[:64]
        except ValueError:
            code = "non_json"
        raise RuntimeError(f"{req.method if hasattr(req, 'method') else req.get_method()} {path.split('/')[0]} HTTP {exc.code} {code}") from None
    return body["meta"], time.monotonic() - start

def initiate(pair, scheduled):
    lateness = time.monotonic() - scheduled
    quote, t1 = request("verify-recipient", pair["token"], {"phone": pair["account"], "amount": "100"})
    if quote["recipient_id"] != pair["recipient"]:
        raise RuntimeError("Unexpected recipient.")
    tx, t2 = request("initiate", pair["token"], {"recipient_id": pair["recipient"],
                     "verification_token": quote["verification_token"], "amount": "100", "pin": "739582"})
    pair["ulid"] = tx["transfer_ulid"]
    pair["due"] = time.monotonic() + tx["seconds_remaining"] + 2
    pair["total"] = str(quote["fee_quote"]["total_debit"])
    return t1, t2, lateness

def settle(pair):
    status, elapsed = request(pair["ulid"] + "/status", pair["token"])
    if status["status"] != "completed":
        raise RuntimeError("Transfer did not settle: status=" + str(status.get("status")) + " remaining=" + str(status.get("seconds_remaining")))
    return elapsed

def p95(values):
    return sorted(values)[math.ceil(len(values) * .95) - 1]

def schedule_statuses(arrivals, status_pool):
    checks = []
    for pair, initiation in iter(arrivals.get, None):
        initiation.result()
        time.sleep(max(0, pair["due"] - time.monotonic()))
        checks.append(status_pool.submit(settle, pair))
    return [check.result() for check in checks]

with (concurrent.futures.ThreadPoolExecutor(max_workers=32) as pool,
      concurrent.futures.ThreadPoolExecutor(max_workers=32) as status_pool,
      concurrent.futures.ThreadPoolExecutor(max_workers=1) as scheduler):
    arrivals = Queue()
    statuses = scheduler.submit(schedule_statuses, arrivals, status_pool)
    pending = []
    start = time.monotonic()
    try:
        for i, pair in enumerate(pairs):
            at = start + i / 6
            time.sleep(max(0, at - time.monotonic()))
            initiation = pool.submit(initiate, pair, at)
            pending.append(initiation)
            arrivals.put((pair, initiation))
        timings = [future.result() for future in pending]
        finish = time.monotonic()
    finally:
        arrivals.put(None)
    status_times = statuses.result()
verify, post, lag = zip(*timings)
data.write_text(json.dumps(pairs))
summary = (f"50,000 synthetic customer rows, {len(pairs)} completed HTTP transfers. "
           f"Initiation throughput {len(pairs)/(finish-start):.2f}/s. "
           f"p95 milliseconds: verify={p95(verify)*1000:.0f}, initiate={p95(post)*1000:.0f}, "
           f"status={p95(status_times)*1000:.0f}, generator delay={p95(lag)*1000:.0f}.")
print(summary)
with open(os.environ["GITHUB_STEP_SUMMARY"], "a") as out:
    print(summary, file=out)
if max(p95(verify), p95(post), p95(status_times)) > 1 or p95(lag) > .25:
    raise RuntimeError("Latency or generator delay exceeded the test budget.")
