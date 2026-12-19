@extends('layouts.site')

@section('title', __('API documentation'))
@section('og_title', __('Wallet Checker API documentation'))
@section('og_description', __('Check Bitcoin and Ethereum addresses: single lookups, batches of up to 1,000, and file checks for hundreds of millions of addresses.'))
@section('main_class', 'wide docs')

@php($api = url('/api/v1'))
@php($key = __('wc_your_key'))
@php($a = e($api))
@php($gb = intdiv(config('checker.job_max_bytes'), 1024 ** 3))

@section('head')
    <style>
        .docs h2 { font-size: 20px; margin: 36px 0 8px; }
        .docs h3 { font-size: 16px; margin: 22px 0 6px; }
        .docs p, .docs li { font-size: 15px; }
        .docs pre { background: var(--card); border: 1px solid var(--border); border-radius: 10px; padding: 12px 14px;
                    overflow-x: auto; font: 13px/1.5 ui-monospace, SFMono-Regular, Menlo, monospace; margin: 8px 0 14px; }
        .docs code { font: 13px ui-monospace, SFMono-Regular, Menlo, monospace; background: var(--card);
                     border: 1px solid var(--border); border-radius: 5px; padding: 1px 5px; }
        .docs pre code { border: 0; padding: 0; background: none; }
        .docs nav { display: flex; flex-wrap: wrap; gap: 6px 14px; font-size: 14px; margin: 0 0 8px; }
        .docs a { color: inherit; }
        .docs .tbl td, .docs .tbl th { font-size: 14px; }
        .docs details { margin: 8px 0 14px; }
        .docs summary { cursor: pointer; font-size: 14px; color: var(--muted); }
    </style>
@endsection

@section('content')
    <div class="topbar">
        <div>
            <h1>API</h1>
            <p class="lead" style="margin:0">{{ __('Check Bitcoin and Ethereum addresses: format validation and balance lookup.') }}</p>
        </div>
        <a href="{{ route('home') }}" class="muted" style="font-size:14px">{{ __('← Check an address') }}</a>
    </div>

    <nav>
        <a href="#key">{{ __('API key') }}</a> <a href="#one">{{ __('Single address') }}</a> <a href="#batch">{{ __('Batch') }}</a>
        <a href="#async">{{ __('Submit and collect later') }}</a> <a href="#file">{{ __('File check') }}</a> <a href="#answer">{{ __('Response') }}</a> <a href="#errors">{{ __('Errors') }}</a> <a href="#limits">{{ __('Limits') }}</a>
    </nav>

    <h2 id="key">{{ __('API key') }}</h2>
    <p>{{ __('Issue a key in your dashboard (API section → “Issue a new key”). It is shown only once. Send it in a header — keys in the URL are not accepted:') }}</p>
    <pre><code>X-API-Key: {{ $key }}
# {{ __('or') }}
Authorization: Bearer {{ $key }}</code></pre>
    <p>{!! __('With an active key there are no limits on requests or addresses. Without a key, only the <a href="#one">single-address check</a> and the <a href="#batch">batch check</a> work, rate-limited by IP.') !!}</p>

    <h2 id="one">{{ __('Single address') }}</h2>
    <pre><code>curl -H "X-API-Key: {{ $key }}" {{ $api }}/check/34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo</code></pre>
    <p>{!! __('The same via POST: <code>POST :api/check</code> with the body <code>{"address": "…"}</code>.', ['api' => $a]) !!}</p>

    <h2 id="batch">{{ __('Batch — up to 1,000 addresses per request') }}</h2>
    <pre><code>curl -H "X-API-Key: {{ $key }}" -H "Content-Type: application/json" \
  -d '{"addresses": ["34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo", "0xbe0eb53f46cd790cd13851d5eff43d12404d33e8"]}' \
  {{ $api }}/check/batch</code></pre>
    <p>{!! __('The response is <code>{"data": [...]}</code> in the same order, one object per address (see <a href="#answer">response</a>), including addresses with no balance and invalid ones. You can mix Bitcoin and Ethereum in one request.') !!}</p>

    <h2 id="async">{{ __('Submit addresses and collect the result later') }}</h2>
    <p>{!! __('Send a list and get a job ID right away. The server checks the list in the background, and you fetch the result whenever it suits you. The result contains <b>only addresses with a balance</b>. Lists can be any size, in a single request. Checking starts while the list is still being sent.') !!}</p>
    <pre><code># JSON
curl -H "X-API-Key: {{ $key }}" -H "Content-Type: application/json" \
  -d '{"addresses": ["34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo", "0xbe0eb53f46cd790cd13851d5eff43d12404d33e8"]}' \
  {{ $api }}/batches

# {{ __('or as plain text — one address per line (.gz is fine); name sets the job name') }}
curl -H "X-API-Key: {{ $key }}" -X POST -T addresses.txt "{{ $api }}/batches?name=addresses.txt"

# {{ __('JSON from a file — also with -T') }}
curl -H "X-API-Key: {{ $key }}" -H "Content-Type: application/json" -X POST -T groups.json {{ $api }}/batches

{"id": 124, "status": "processing", "bytes": 4096000000,
 "status_url": "{{ $api }}/jobs/124", "result_url": "{{ $api }}/jobs/124/result"}</code></pre>
    <p>{!! __('Send files with <code>-T</code> (<code>-X POST</code> is required, otherwise curl sends a PUT): curl streams the file as it uploads. <code>--data-binary @file</code> and <code>-d @file</code> load the whole file into memory first and fail with <code>out of memory</code> on large lists.') !!}</p>
    <p>{!! __('The <code>202</code> response arrives as soon as the whole list has been received. From there it works like a file check: poll the <a href="#status">status</a> at <code>status_url</code>, and once <code>status</code> is <code>done</code>, fetch the <a href="#result">result</a> from <code>result_url</code>. All your jobs: <code>GET :api/jobs</code>.', ['api' => $a]) !!}</p>
    <p>{!! __('If the connection drops during the transfer, the job gets the <code>failed</code> status and the list has to be sent again. For multi-gigabyte files on an unstable connection, a <a href="#file">file check</a> is more convenient: it resumes from where it stopped.') !!}</p>
    <p>{!! __('<b>You don’t need to split the list.</b> There is no 5,000- or 1,000-address limit here: send everything in one request (up to :gb GB) — one job, one result file and one Telegram notification. Splitting only makes sense if lists arrive gradually or the connection is unstable.', ['gb' => $gb]) !!}</p>

    <h3 id="groups">{{ __('Groups: an id and a comment for every address found') }}</h3>
    <p>{!! __('Addresses can be sent in groups — by office or by source, for example. Everything is checked as one job, and each address with a balance in the result carries the <code>id</code> and <code>comment</code> of its group. The number of groups per request is unlimited (even one group per wallet); <code>id</code> can be up to 191 characters, <code>comment</code> up to 1,000.') !!}</p>
    <pre><code>curl -H "X-API-Key: {{ $key }}" -H "Content-Type: application/json" -d '{"groups": [
    {"id": "a1f3", "comment": "office", "addresses": ["34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo", "0xbe0eb53f46cd790cd13851d5eff43d12404d33e8"]},
    {"id": "b7c9", "comment": "home",   "addresses": ["bc1qgdjqv0av3q56jvd82tkdjpy7gdp9ut8tlqmgrpmv24sq90ecnvqqjwvw97"]}
  ]}' {{ $api }}/batches

{"id": 125, "status": "processing", "addresses": 3, "groups": 2,
 "status_url": "{{ $api }}/jobs/125", "result_url": "{{ $api }}/jobs/125/result",
 "groups_url": "{{ $api }}/jobs/125/groups"}</code></pre>
    <p>{{ __('For these jobs the result file has two extra columns:') }}</p>
    <pre><code>address,network,balance,balance_formatted,as_of,group_id,comment
34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo,bitcoin,24859759262947,248597.59262947,2026-11-03T20:58:29+00:00,a1f3,office</code></pre>
    <p>{!! __('Totals for the groups where something was found: <code>GET :api/jobs/125/groups</code> (1,000 groups per page; the next page is at <code>next_page_url</code>). Groups with nothing found are not stored: their count is in the <code>groups</code> field of the job status.', ['api' => $a]) !!}</p>
    <pre><code>{"status": "done", "next_page_url": null, "data": [
  {"id": "a1f3", "comment": "office", "addresses": 2, "found": 2,
   "btc": "248 597.59", "eth": "1 996 008.39", "btc_sat": 24859759262947, "eth_wei": "1996008388804809924901602"},
  {"id": "b7c9", "comment": "home", "addresses": 1, "found": 1, ...}]}</code></pre>
    <p>{!! __('The earlier formats (<code>{"addresses": [...]}</code>, an array, plain text) work as before. If a body contains both <code>groups</code> and <code>addresses</code>, <code>groups</code> must come first.') !!}</p>

    <h2 id="file">{{ __('File check — any size, resumable') }}</h2>
    <p>{!! __('For large lists: upload a file, the server checks it while it is still uploading and returns <b>only addresses with a balance</b>. 100 million addresses are checked in about 30 seconds — the upload itself takes longer. Jobs also appear in the dashboard, under “File check”.') !!}</p>
    <p>{!! __('File: <code>.txt</code>, <code>.csv</code>, <code>.tsv</code> or <code>.gz</code>, one address per line. If a line has several columns (separated by a comma, tab, <code>;</code> or space), the first one is used. A header row and blank lines are fine.') !!}</p>

    <h3>{{ __('Ready-made script') }}</h3>
    <p>{{ __('It does everything for you: uploads in chunks, resumes after a dropped connection, waits for the job to finish and downloads the result.') }}</p>
    <pre><code># {{ __('Python 3, no third-party packages') }}
curl -O {{ url('/clients/check-file.py') }}
export WC_API={{ url('/api/v1') }}
export WC_API_KEY={{ $key }}
python3 check-file.py addresses.txt

# {{ __('or bash + curl') }}
curl -O {{ url('/clients/check-file.sh') }} && chmod +x check-file.sh
./check-file.sh addresses.txt</code></pre>
    <p>{!! __('If the upload was interrupted, run the script again with the job ID and it will pick up where it left off: <code>python3 check-file.py addresses.txt 123</code>.') !!}</p>
    <details><summary>{{ __('Source of :file', ['file' => 'check-file.py']) }}</summary><pre><code>{{ file_get_contents(public_path('clients/check-file.py')) }}</code></pre></details>
    <details><summary>{{ __('Source of :file', ['file' => 'check-file.sh']) }}</summary><pre><code>{{ file_get_contents(public_path('clients/check-file.sh')) }}</code></pre></details>

    <h3>{{ __('Step by step') }}</h3>
    <p>{!! __('<b>1. Create a job</b> — the file name and its exact size in bytes:') !!}</p>
    <pre><code>curl -H "X-API-Key: {{ $key }}" -H "Content-Type: application/json" \
  -d '{"filename": "addresses.txt", "size": 4096000000}' {{ $api }}/jobs

{"id": 123, "uploaded": 0, "chunk": 8388608, "upload_url": "{{ $api }}/jobs/123/chunk", ...}</code></pre>

    <p>{!! __('<b>2. Upload the file in chunks</b>, in order, each no larger than <code>chunk</code> (8 MB). <code>offset</code> is the byte position in the file where the chunk starts:') !!}</p>
    <pre><code>curl -X PUT -H "X-API-Key: {{ $key }}" -H "Content-Type: application/octet-stream" \
  --data-binary @part-0001 "{{ $api }}/jobs/123/chunk?offset=8388608"

{"uploaded": 16777216}</code></pre>
    <p>{!! __('A <code>409</code> response with <code>{"uploaded": N}</code> means the server expects the chunk starting at byte <code>N</code>. This happens after a dropped connection. Send the chunk from that position and the upload continues. When <code>uploaded</code> equals the file size, the upload is complete.') !!}</p>

    <p id="status">{!! __('<b>3. Track progress</b>: poll the status every few seconds.') !!}</p>
    <pre><code>curl -H "X-API-Key: {{ $key }}" {{ $api }}/jobs/123

{"id": 123, "status": "processing", "progress": 0.42, "lines": 41000000, "valid": 40990000, "found": 1520,
 "btc": "12.5", "eth": "3.1", "btc_sat": 1250000000, "eth_wei": "3100000000000000000", "result_url": null, ...}</code></pre>
    <table class="tbl">
        <tr><th>status</th><th></th></tr>
        <tr><td class="mono">uploading</td><td>{{ __('the file is uploading; checking is already under way') }}</td></tr>
        <tr><td class="mono">processing</td><td>{{ __('the upload is complete; the server is finishing the rest') }}</td></tr>
        <tr><td class="mono">done</td><td>{!! __('finished; the result is at <code>result_url</code>') !!}</td></tr>
        <tr><td class="mono">failed</td><td>{!! __('failed; the message is in <code>error</code>') !!}</td></tr>
        <tr><td class="mono">expired</td><td>{{ __('7 days have passed; the result was deleted') }}</td></tr>
    </table>
    <p style="margin-top:12px">{!! __('<code>lines</code> — lines checked, <code>valid</code> — valid addresses among them, <code>found</code> — addresses with a balance; <code>btc_sat</code> and <code>eth_wei</code> are the exact totals found. The 50 most recent jobs: <code>GET :api/jobs</code>.', ['api' => $a]) !!}</p>

    <p id="result">{!! __('<b>4. Download the result</b> — only addresses with a balance:') !!}</p>
    <pre><code>curl -H "X-API-Key: {{ $key }}" -o found.csv.gz {{ $api }}/jobs/123/result

address,network,balance,balance_formatted,as_of
34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo,bitcoin,24859759262947,248597.59262947,2026-11-03T20:58:29+00:00
0xBE0eB53F46cd790Cd13851d5EFf43D12404d33E8,ethereum,1996008388804809924901602,1996008.388804809924901602,2026-11-03T19:59:23+00:00</code></pre>
    <p>{!! __('<code>balance</code> is in satoshi for Bitcoin and in wei for Ethereum; <code>balance_formatted</code> is in BTC and ETH. The addresses you send are not kept on the server: the list is deleted right after the check.') !!}</p>
    <p>{!! __('<b>Retention.</b> If addresses with a balance were found — 7 days: the status, the result file and the group totals (with <code>id</code> and <code>comment</code>). If nothing was found, the job is deleted after 24 hours, and its status then returns <code>404</code>.') !!}</p>

    <h2 id="answer">{{ __('Response for an address') }}</h2>
    <pre><code>{
  "address": "34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo",
  "valid": true,
  "network": "bitcoin",
  "type": "p2sh",
  "found": true,
  "balance": 24859759262947,
  "balance_btc": "248597.59262947",
  "as_of": "2026-11-03T20:58:29+00:00"
}</code></pre>
    <ul>
        <li>{!! __('<code>valid</code> — the address is well-formed: format and checksum. Bitcoin: base58check and bech32/bech32m; Ethereum: EIP-55. A mixed-case Ethereum address with a wrong checksum is <code>false</code> — usually a typo.') !!}</li>
        <li>{!! __('<code>found</code> — the address is in the database. A valid address that is not in the database is returned with a balance of <code>0</code>.') !!}</li>
        <li>{!! __('For Bitcoin, <code>balance</code> is an integer in satoshi and <code>balance_btc</code> is a string.') !!}</li>
        <li>{!! __('For Ethereum, <code>balance</code> is a <b>string</b> in wei (numbers above 2<sup>53</sup> lose precision in JSON) and <code>balance_eth</code> is a string. The address is returned in EIP-55 form.') !!}</li>
        <li>{!! __('<code>as_of</code> — the date the database is current as of.') !!}</li>
    </ul>

    <h2 id="errors">{{ __('Errors') }}</h2>
    <table class="tbl">
        <tr><th>{{ __('Code') }}</th><th>{{ __('When') }}</th></tr>
        <tr><td class="mono">401</td><td>{!! __('no key (for jobs) or no such key — <code>Invalid API key.</code>') !!}</td></tr>
        <tr><td class="mono">403</td><td>{{ __('the key is disabled or access has expired') }}</td></tr>
        <tr><td class="mono">404</td><td>{{ __('the job doesn’t exist or belongs to someone else; the result isn’t ready yet') }}</td></tr>
        <tr><td class="mono">409</td><td>{!! __('the chunk starts at the wrong position — <code>uploaded</code> in the response says where to continue') !!}</td></tr>
        <tr><td class="mono">422</td><td>{{ __('invalid request: wrong file type, too many addresses in a batch, empty chunk') }}</td></tr>
        <tr><td class="mono">429</td><td>{{ __('without a key — the per-IP rate limit was exceeded; on trial access — more than 3 jobs (files and lists) at the same time') }}</td></tr>
        <tr><td class="mono">503</td><td>{{ __('the service is restarting and loading the database (a few seconds) — retry the request') }}</td></tr>
    </table>
    <p style="margin-top:10px">{!! __('The error text is in the <code>message</code> field.') !!}</p>

    <h2 id="limits">{{ __('Limits') }}</h2>
    <table class="tbl">
        <tr><th></th><th>{{ __('With a key') }}</th><th>{{ __('Without a key') }}</th></tr>
        <tr><td>{{ __('Requests') }}</td><td>{{ __('unlimited') }}</td><td>{{ __(':n per minute per IP', ['n' => config('checker.api_rate_limit')]) }}</td></tr>
        <tr><td>{{ __('Addresses per batch request') }}</td><td>{{ __('up to 1,000; any number of requests') }}</td><td>{{ __('up to 100') }}</td></tr>
        <tr><td>{{ __('Submit and collect later, file check') }}</td><td>{{ __('no limit on the number of jobs; list or file up to :gb GB', ['gb' => $gb]) }}</td><td>—</td></tr>
    </table>
    <p class="muted" style="font-size:14px;margin-top:10px">{{ __('On trial access, no more than 3 file checks at a time. Batch and file size are limited only per request: for more addresses, send more requests or several files.') }}</p>
@endsection
