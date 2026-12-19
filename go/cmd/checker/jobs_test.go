package main

import (
	"io"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"walletchecker/internal/walletindex"
)

func testIndexes(t *testing.T) (*walletindex.Index, *walletindex.EthIndex) {
	dir := t.TempDir()
	btc := filepath.Join(dir, "btc.tsv")
	os.WriteFile(btc, []byte("34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo\t24859759262947\n"+
		"bc1ql49ydapnjafl5t2cp9zqpjwe6pdgmxy98859v2\t14084998554169\n"), 0o644)
	eth := filepath.Join(dir, "eth.tsv")
	os.WriteFile(eth, []byte("be0eb53f46cd790cd13851d5eff43d12404d33e8\t1996008388804809924901602\n"), 0o644)
	asOf := "2026-11-03T20:58:29+00:00"
	b, err := walletindex.BuildBTC(btc, &asOf, 0)
	if err != nil {
		t.Fatal(err)
	}
	e, err := walletindex.BuildETH(eth, &asOf, 0)
	if err != nil {
		t.Fatal(err)
	}
	return b, e
}

func TestCheckChunkKeepsOnlyFunded(t *testing.T) {
	b, e := testIndexes(t)
	data := "address,comment\n" + // заголовок — невалидный адрес
		"\"34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo\",мой\n" + // кавычки и второй столбец
		"1A1zP1eP5QGefi2DMPTfTL5SLmv7DivfNa\n" + // валидный, но баланса нет
		"\n   \n" + // пустые строки не считаются
		"0xBE0EB53F46CD790CD13851D5EFF43D12404D33E8\t5\n" +
		"garbage\r\n" +
		"BC1QL49YDAPNJAFL5T2CP9ZQPJWE6PDGMXY98859V2" // без перевода строки в конце
	p := checkChunk(jobChunk{data: []byte(data)}, b, e, 7, false)

	if p.lines != 6 || p.valid != 4 || p.nfound != 3 {
		t.Fatalf("lines=%d valid=%d found=%d", p.lines, p.valid, p.nfound)
	}
	if p.sat != 24859759262947+14084998554169 || p.wei.String() != "1996008388804809924901602" {
		t.Fatalf("sat=%d wei=%s", p.sat, p.wei.String())
	}
	out := string(p.found)
	for _, want := range []string{
		"34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo,bitcoin,24859759262947,248597.59262947,",
		"0xBE0eB53F46cd790Cd13851d5EFf43D12404d33E8,ethereum,1996008388804809924901602,1996008.388804809924901602,",
		"bc1ql49ydapnjafl5t2cp9zqpjwe6pdgmxy98859v2,bitcoin,",
	} {
		if !strings.Contains(out, want) {
			t.Errorf("missing line %q in\n%s", want, out)
		}
	}
	if strings.Contains(out, "1A1zP1") || strings.Contains(out, "garbage") {
		t.Error("addresses without a balance ended up in the result")
	}
	if len(p.checked) != 3 || *p.checked[0].keyID != 7 {
		t.Fatalf("checked=%d", len(p.checked))
	}
}

// Файл ещё загружается: читатель ждёт новых частей и заканчивает только после маркера.
func TestTailReaderFollowsGrowingFile(t *testing.T) {
	dir := t.TempDir()
	path := filepath.Join(dir, "input")
	os.WriteFile(path, []byte("part1\n"), 0o644)
	f, _ := os.Open(path)
	defer f.Close()
	tr := &tailReader{f: f, done: filepath.Join(dir, "input.done"), lastGrow: time.Now()}

	go func() {
		time.Sleep(300 * time.Millisecond)
		w, _ := os.OpenFile(path, os.O_APPEND|os.O_WRONLY, 0)
		w.Write([]byte("part2\n"))
		w.Close()
		time.Sleep(300 * time.Millisecond)
		os.WriteFile(filepath.Join(dir, "input.done"), nil, 0o644)
	}()

	start := time.Now()
	all, err := io.ReadAll(tr)
	if err != nil {
		t.Fatal(err)
	}
	if string(all) != "part1\npart2\n" || tr.read.Load() != 12 {
		t.Fatalf("read %q (%d)", all, tr.read.Load())
	}
	if time.Since(start) < 500*time.Millisecond {
		t.Fatal("the reader did not wait for the upload to finish")
	}
}

func TestCheckChunkGroups(t *testing.T) {
	b, e := testIndexes(t)
	data := "34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo\t0\n" +
		"0xBE0EB53F46CD790CD13851D5EFF43D12404D33E8\t0\n" +
		"bc1ql49ydapnjafl5t2cp9zqpjwe6pdgmxy98859v2\t1\n" +
		"1A1zP1eP5QGefi2DMPTfTL5SLmv7DivfNa\t2\n" + // без баланса
		"bc1ql49ydapnjafl5t2cp9zqpjwe6pdgmxy98859v2\n" // без группы
	p := checkChunk(jobChunk{data: []byte(data)}, b, e, 7, true)
	if p.lines != 5 || p.nfound != 4 || len(p.found) != 0 {
		t.Fatalf("lines=%d found=%d csv=%q", p.lines, p.nfound, p.found)
	}
	g0, g1 := p.groups[0], p.groups[1]
	if len(p.groups) != 2 || g0.found != 2 || g0.sat != 24859759262947 || g0.wei.String() != "1996008388804809924901602" ||
		g1.found != 1 || g1.sat != 14084998554169 {
		t.Fatalf("group totals: %+v %+v (%d)", g0, g1, len(p.groups))
	}
	if len(p.grows) != 4 || p.grows[0].group != 0 || p.grows[1].group != 0 || p.grows[2].group != 1 || p.grows[3].group != -1 ||
		p.grows[2].rec != [5]string{"bc1ql49ydapnjafl5t2cp9zqpjwe6pdgmxy98859v2", "bitcoin", "14084998554169", "140849.98554169", "2026-11-03T20:58:29+00:00"} {
		t.Fatalf("rows: %+v", p.grows)
	}
}

func TestGroupReader(t *testing.T) {
	path := filepath.Join(t.TempDir(), "groups")
	os.WriteFile(path, []byte("h1\toffice\t2\nh2\tдом, \"склад\"\t1\n\t\t0\nh4\t\t7\n"), 0o644)
	g := &groupReader{path: path}
	defer g.close()
	for _, c := range []struct {
		idx  int
		want jobGroup
	}{
		{-1, jobGroup{}},
		{0, jobGroup{"h1", "office", 2}},
		{0, jobGroup{"h1", "office", 2}},
		{1, jobGroup{"h2", "дом, \"склад\"", 1}},
		{3, jobGroup{"h4", "", 7}},
		{0, jobGroup{"h1", "office", 2}}, // назад — перечитывает
		{2, jobGroup{}},
		{9, jobGroup{}}, // за концом файла
	} {
		if got := g.get(c.idx); got != c.want {
			t.Errorf("get(%d) = %+v, want %+v", c.idx, got, c.want)
		}
	}
}
