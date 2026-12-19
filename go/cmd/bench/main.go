// bench — нагрузка на /api/v1/check/{address} по случайным адресам из выборки
// со сверкой каждого ответа с файлом (адрес<TAB>баланс).
//
//	bench -url http://127.0.0.1:8096 -sample sample.tsv -c 64 -n 200000
package main

import (
	"bufio"
	"encoding/json"
	"flag"
	"fmt"
	"io"
	"math/rand/v2"
	"net/http"
	"os"
	"slices"
	"strings"
	"sync"
	"sync/atomic"
	"time"
)

type entry struct {
	addr    string
	balance string // как в файле: сатоши или wei
	std     bool   // настоящий адрес, а не служебный d-/s-/m- идентификатор
}

func main() {
	base := flag.String("url", "http://127.0.0.1:8096", "API base URL")
	sample := flag.String("sample", "sample.tsv", "sample file: address<TAB>balance")
	conc := flag.Int("c", 32, "concurrent connections")
	total := flag.Int("n", 100000, "total requests")
	apiKey := flag.String("key", "", "API key (sent as the X-API-Key header)")
	flag.Parse()

	entries := load(*sample)
	tr := &http.Transport{MaxIdleConns: *conc * 2, MaxIdleConnsPerHost: *conc * 2, MaxConnsPerHost: *conc, DisableCompression: true}
	client := &http.Client{Transport: tr, Timeout: 10 * time.Second}

	var next, errs, wrong atomic.Int64
	codes := sync.Map{}
	lat := make([][]time.Duration, *conc)
	var wg sync.WaitGroup
	start := time.Now()

	for w := 0; w < *conc; w++ {
		wg.Add(1)
		go func(w int) {
			defer wg.Done()
			rnd := rand.New(rand.NewPCG(uint64(w), uint64(time.Now().UnixNano())))
			for next.Add(1) <= int64(*total) {
				e := entries[rnd.IntN(len(entries))]
				t := time.Now()
				req, _ := http.NewRequest("GET", *base+"/api/v1/check/"+e.addr, nil)
				if *apiKey != "" {
					req.Header.Set("X-API-Key", *apiKey)
				}
				resp, err := client.Do(req)
				if err != nil {
					errs.Add(1)
					continue
				}
				body, _ := io.ReadAll(resp.Body)
				resp.Body.Close()
				lat[w] = append(lat[w], time.Since(t))
				c, _ := codes.LoadOrStore(resp.StatusCode, new(atomic.Int64))
				c.(*atomic.Int64).Add(1)

				var r struct {
					Valid   bool            `json:"valid"`
					Found   bool            `json:"found"`
					Balance json.RawMessage `json:"balance"` // BTC — число, ETH — строка (wei)
				}
				if resp.StatusCode != 200 || json.Unmarshal(body, &r) != nil {
					errs.Add(1)
					continue
				}
				if e.std {
					if !r.Valid || !r.Found || strings.Trim(string(r.Balance), `"`) != e.balance {
						wrong.Add(1)
					}
				} else if r.Valid {
					wrong.Add(1)
				}
			}
		}(w)
	}
	wg.Wait()
	elapsed := time.Since(start)

	all := slices.Concat(lat...)
	slices.Sort(all)
	p := func(q float64) float64 {
		if len(all) == 0 {
			return 0
		}
		return float64(all[int(float64(len(all)-1)*q)].Microseconds()) / 1000
	}
	cs := []string{}
	codes.Range(func(k, v any) bool {
		cs = append(cs, fmt.Sprintf("%v:%d", k, v.(*atomic.Int64).Load()))
		return true
	})
	fmt.Printf("c=%-4d n=%-7d %8.0f req/s   p50=%.2fms p95=%.2fms p99=%.2fms   errors=%d  mismatches=%d  codes=%s\n",
		*conc, len(all), float64(len(all))/elapsed.Seconds(), p(.5), p(.95), p(.99), errs.Load(), wrong.Load(), strings.Join(cs, ","))
}

func load(path string) []entry {
	f, err := os.Open(path)
	if err != nil {
		panic(err)
	}
	defer f.Close()
	var out []entry
	sc := bufio.NewScanner(f)
	for sc.Scan() {
		a, b, ok := strings.Cut(sc.Text(), "\t")
		if !ok {
			continue
		}
		out = append(out, entry{addr: a, balance: strings.TrimSpace(b), std: !strings.Contains(a, "-")})
	}
	return out
}
