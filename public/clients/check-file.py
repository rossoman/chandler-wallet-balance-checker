#!/usr/bin/env python3
"""Check a file of addresses through the Wallet Checker API. Requires only Python 3, no third-party packages.

    export WC_API=https://example.com/api/v1
    export WC_API_KEY=wc_...
    python3 check-file.py addresses.txt          # new file
    python3 check-file.py addresses.txt 123      # resume job 123 after an interruption

The file can be .txt, .csv or .gz, with the address first on each line. The result is
<name>-with-balance.csv.gz and holds only the addresses that have a balance:
address,network,balance,balance_formatted,as_of.
"""
import json
import os
import sys
import time
import urllib.error
import urllib.request

API = (os.environ.get("WC_API") or sys.exit("Set the API URL: export WC_API=https://example.com/api/v1")).rstrip("/")
KEY = os.environ.get("WC_API_KEY") or sys.exit("Set your API key: export WC_API_KEY=wc_...")


def call(method, path, body=None, ctype="application/json"):
    req = urllib.request.Request(API + path, data=body, method=method, headers={
        "X-API-Key": KEY, "Accept": "application/json", "Content-Type": ctype})
    try:
        with urllib.request.urlopen(req, timeout=300) as r:
            return r.status, json.loads(r.read() or b"{}")
    except urllib.error.HTTPError as e:
        return e.code, json.loads(e.read() or b"{}")


def retrying(fn):
    """The connection dropped or the server is restarting — keep trying until it works."""
    for attempt in range(1, 1000):
        try:
            status, data = fn()
            if status < 500:
                return status, data
        except (urllib.error.URLError, TimeoutError, ConnectionError, json.JSONDecodeError) as e:
            print(f"\nconnection error: {e}, retrying…", file=sys.stderr)
        time.sleep(min(30, 2 * attempt))
    sys.exit("could not reach the server")


def main():
    if len(sys.argv) < 2:
        sys.exit(__doc__)
    path = sys.argv[1]
    size = os.path.getsize(path)

    if len(sys.argv) > 2:
        job_id = int(sys.argv[2])
    else:
        st, job = retrying(lambda: call("POST", "/jobs", json.dumps(
            {"filename": os.path.basename(path), "size": size}).encode()))
        if st != 201:
            sys.exit(f"{st}: {job.get('message', job)}")
        job_id = job["id"]
        print(f"Job {job_id} (to resume after an interruption: python3 {sys.argv[0]} {path} {job_id})", file=sys.stderr)

    st, job = retrying(lambda: call("GET", f"/jobs/{job_id}"))
    if st != 200:
        sys.exit(f"{st}: {job.get('message', job)}")
    chunk, offset = 8 * 1024 * 1024, job["uploaded"]

    # Upload in chunks. The server starts checking while the upload is still in progress.
    with open(path, "rb") as f:
        while offset < size:
            f.seek(offset)
            part = f.read(chunk)
            st, r = retrying(lambda: call("PUT", f"/jobs/{job_id}/chunk?offset={offset}", part, "application/octet-stream"))
            if "uploaded" not in r:  # 403, 409 "job already finished", etc.
                sys.exit(f"\n{st}: {r.get('message', r)}")
            offset = r["uploaded"]  # on 409 the server reports where to continue from
            print(f"\rUploaded {offset * 100 // size}% ({offset} of {size} bytes)", end="", file=sys.stderr)
    print(file=sys.stderr)

    while True:
        st, job = retrying(lambda: call("GET", f"/jobs/{job_id}"))
        print(f"\r{job['status']}: {job['lines']} checked, {job['valid']} valid, {job['found']} with a balance   ",
              end="", file=sys.stderr)
        if job["status"] == "done":
            break
        if job["status"] in ("failed", "expired"):
            sys.exit(f"\njob {job['status']}: {job.get('error') or ''}")
        time.sleep(2)
    print(f"\nBTC: {job['btc']}  ETH: {job['eth']}", file=sys.stderr)

    out = os.path.splitext(os.path.basename(path).removesuffix(".gz"))[0] + "-with-balance.csv.gz"
    req = urllib.request.Request(job["result_url"], headers={"X-API-Key": KEY})
    with urllib.request.urlopen(req, timeout=300) as r, open(out, "wb") as w:
        while block := r.read(1 << 20):
            w.write(block)
    print(f"Done: {out}", file=sys.stderr)


if __name__ == "__main__":
    main()
