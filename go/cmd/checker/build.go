package main

import (
	"encoding/json"
	"flag"
	"fmt"
	"os"
	"path/filepath"
	"runtime"
	"runtime/debug"
	"time"

	"walletchecker/internal/walletindex"
)

// runBuild: checker build -network bitcoin|ethereum -in дамп.tsv[.gz] [-as-of 2026-11-03T19:59:23Z] [-data каталог]
//
// Собирает индекс из дампа, сохраняет <data>/<сеть>.idx (атомарно) и <data>/<сеть>.json —
// сводку для Laravel (админка, сайт). Работающий сервер замечает новый .idx и подменяет базу без простоя.
func runBuild(args []string) int {
	fs := flag.NewFlagSet("build", flag.ExitOnError)
	network := fs.String("network", "bitcoin", "bitcoin | ethereum")
	in := fs.String("in", "", "dump file: address<TAB>balance (TSV, optionally .gz)")
	asOf := fs.String("as-of", "", "date the balances are as of (ISO 8601); defaults to the dump file's modification time")
	envPath := fs.String("env", defaultEnv, "Laravel .env — the default index directory is resolved relative to it")
	data := fs.String("data", "", "index directory (defaults to storage/app/data next to .env)")
	fs.Parse(args)

	if *in == "" || (*network != "bitcoin" && *network != "ethereum") {
		fmt.Fprintln(os.Stderr, "usage: checker build -network bitcoin|ethereum -in dump.tsv[.gz] [-as-of ISO] [-data dir]")
		return 2
	}
	dir := *data
	if dir == "" {
		dir = dataDirFor(*envPath)
	}
	if err := os.MkdirAll(dir, 0o755); err != nil {
		fmt.Fprintln(os.Stderr, err)
		return 1
	}

	st, err := os.Stat(*in)
	if err != nil {
		fmt.Fprintln(os.Stderr, err)
		return 1
	}
	when := st.ModTime().UTC()
	if *asOf != "" {
		t, err := time.Parse(time.RFC3339, *asOf)
		if err != nil {
			fmt.Fprintf(os.Stderr, "-as-of: %v\n", err)
			return 2
		}
		when = t.UTC()
	}
	asOfStr := when.Format("2006-01-02T15:04:05+00:00") // как отдавал API раньше (UTC, ISO 8601)

	// Сборка — отдельный процесс, GC можно не жалеть: важнее пиковая память.
	debug.SetGCPercent(50)
	// Если памяти на сервере не хватит, ядро должно убить сборку, а не MySQL или API.
	// Повышать себе oom_score_adj можно без прав root (Linux).
	os.WriteFile("/proc/self/oom_score_adj", []byte("800"), 0)
	fmt.Printf("Building the %s index from %s…\n", *network, *in)
	started := time.Now()
	idx := filepath.Join(dir, *network+".idx")

	var summary map[string]any
	switch *network {
	case "bitcoin":
		prev := expectedFrom(dir, *network)
		ix, err := walletindex.BuildBTC(*in, &asOfStr, prev)
		if err != nil {
			fmt.Fprintln(os.Stderr, "error:", err)
			return 1
		}
		s := ix.Stats
		fmt.Printf("  balance lines: %d, addresses: %d, non-addresses (d-/s-/m-): %d, duplicates: %d, total: %d sat (+%d in non-addresses), %.2f GB, %s\n",
			s.Lines, s.Rows, s.Skipped, s.Dups, s.Checksum, s.SkippedSum, float64(s.Bytes)/(1<<30), s.Took.Round(time.Millisecond))
		if err := ix.Save(idx); err != nil {
			fmt.Fprintln(os.Stderr, "save:", err)
			return 1
		}
		summary = map[string]any{"rows": s.Rows, "lines": s.Lines, "skipped": s.Skipped, "duplicates": s.Dups, "sum": fmt.Sprint(s.Checksum)}
	case "ethereum":
		prev := expectedFrom(dir, *network)
		ix, err := walletindex.BuildETH(*in, &asOfStr, prev)
		if err != nil {
			fmt.Fprintln(os.Stderr, "error:", err)
			return 1
		}
		s := ix.Stats
		fmt.Printf("  balance lines: %d, addresses: %d, malformed lines: %d, duplicates: %d, total: %s wei, %.2f GB, %s\n",
			s.Lines, s.Rows, s.Bad, s.Dups, s.SumWei, float64(s.Bytes)/(1<<30), s.Took.Round(time.Millisecond))
		if err := ix.Save(idx); err != nil {
			fmt.Fprintln(os.Stderr, "save:", err)
			return 1
		}
		summary = map[string]any{"rows": s.Rows, "lines": s.Lines, "skipped": s.Bad, "duplicates": s.Dups, "sum": s.SumWei}
	}

	summary["network"] = *network
	summary["file"] = filepath.Base(*in)
	summary["file_modified_at"] = asOfStr
	summary["imported_at"] = time.Now().UTC().Format(time.RFC3339)
	js, _ := json.MarshalIndent(summary, "", "    ")
	if err := os.WriteFile(filepath.Join(dir, *network+".json"), js, 0o644); err != nil {
		fmt.Fprintln(os.Stderr, "summary:", err)
		return 1
	}

	var m runtime.MemStats
	runtime.ReadMemStats(&m)
	fmt.Printf("Done in %s: %s (peak process memory ~%.1f GB). The server will pick up the new index on its own.\n",
		time.Since(started).Round(time.Second), idx, float64(m.Sys)/(1<<30))
	return 0
}

// expectedFrom — число адресов из прошлой сборки: таблица сразу нужного размера, без перестроений.
func expectedFrom(dir, network string) int {
	raw, err := os.ReadFile(filepath.Join(dir, network+".json"))
	if err != nil {
		return 0
	}
	var v struct {
		Rows int `json:"rows"`
	}
	json.Unmarshal(raw, &v)
	return v.Rows + v.Rows/20
}
