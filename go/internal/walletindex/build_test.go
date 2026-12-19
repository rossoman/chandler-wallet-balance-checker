package walletindex

import (
	"compress/gzip"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"walletchecker/internal/btcaddr"
	"walletchecker/internal/ethaddr"
)

const btcDump = "address\tbalance\n" +
	"34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo\t24859759262947\n" +
	"bc1ql49ydapnjafl5t2cp9zqpjwe6pdgmxy98859v2\t14084998554169\n" +
	"bc1qgdjqv0av3q56jvd82tkdjpy7gdp9ut8tlqmgrpmv24sq90ecnvqqjwvw97\t13001007903066\n" +
	"bc1p0xlxvlhemja6c4dqv22uapctqupfhlxm9h8z3k2e72q4k9hcz7vqzk5jj0\t5\r\n" +
	"bc1zw508d6qejxtdg4y5r3zarvaryvaxxpcs\t42\n" +
	"d-04e6ecf69c8b7672c0f2c73efa59539d\t23000\n" +
	"1FeexV6bAHb8ybZjqQMjJrcCrHGW9sb6uF\t7995726869699\n" +
	"1FeexV6bAHb8ybZjqQMjJrcCrHGW9sb6uF\t100\n" + // повтор — побеждает последнее значение
	"\n"

func write(t *testing.T, name, content string, gz bool) string {
	p := filepath.Join(t.TempDir(), name)
	f, _ := os.Create(p)
	if gz {
		z := gzip.NewWriter(f)
		z.Write([]byte(content))
		z.Close()
	} else {
		f.Write([]byte(content))
	}
	f.Close()
	return p
}

func TestBuildBTCSaveLoad(t *testing.T) {
	for _, gz := range []bool{false, true} {
		asOf := "2026-11-03T20:58:29Z"
		ix, err := BuildBTC(write(t, "btc.tsv", btcDump, gz), &asOf, 0)
		if err != nil {
			t.Fatal(err)
		}
		st := ix.Stats
		// 8 строк с балансом; 1 служебная (d-), 6 уникальных адресов.
		if st.Lines != 8 || st.Skipped != 1 || st.SkippedSum != 23000 || st.Rows != 6 || st.Dups != 1 {
			t.Fatalf("gz=%v stats=%+v", gz, st)
		}
		if st.Checksum != 24859759262947+14084998554169+13001007903066+5+42+100 {
			t.Fatalf("сумма %d", st.Checksum)
		}

		path := filepath.Join(t.TempDir(), "bitcoin.idx")
		if err := ix.Save(path); err != nil {
			t.Fatal(err)
		}
		lx, err := LoadBTC(path)
		if err != nil {
			t.Fatal(err)
		}
		for a, want := range map[string]int64{
			"34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo":         24859759262947,
			"BC1QL49YDAPNJAFL5T2CP9ZQPJWE6PDGMXY98859V2": 14084998554169,
			"bc1zw508d6qejxtdg4y5r3zarvaryvaxxpcs":       42,
			"1FeexV6bAHb8ybZjqQMjJrcCrHGW9sb6uF":         100,
		} {
			p, _ := btcaddr.Parse(a)
			if got, ok := lx.Get(p); !ok || got != want {
				t.Errorf("%s: %d %v", a, got, ok)
			}
		}
		if *lx.Stats.AsOf != asOf || lx.Stats.Checksum != st.Checksum {
			t.Fatal("статистика не сохранилась")
		}
	}
}

func TestBuildETHSaveLoad(t *testing.T) {
	dump := "c02aaa39b223fe8d0a0e5c4f27ead9083c756cc2\t2053018519773773058515322\n" +
		"0xBE0EB53F46CD790CD13851D5EFF43D12404D33E8\t1996008388804809924901602\n" +
		"0000000000000000000000000000000000000000\t1\n" +
		"zz\t5\n"
	ix, err := BuildETH(write(t, "eth.tsv.gz", dump, true), nil, 0)
	if err != nil {
		t.Fatal(err)
	}
	if ix.Stats.Rows != 3 || ix.Stats.Bad != 1 || ix.Stats.SumWei != "4049026908578582983416925" {
		t.Fatalf("%+v", ix.Stats)
	}
	path := filepath.Join(t.TempDir(), "ethereum.idx")
	if err := ix.Save(path); err != nil {
		t.Fatal(err)
	}
	lx, err := LoadETH(path)
	if err != nil {
		t.Fatal(err)
	}
	a, _, _ := ethaddr.Parse("0xbe0eb53f46cd790cd13851d5eff43d12404d33e8")
	if w, ok := lx.Get(a); !ok || w.String() != "1996008388804809924901602" {
		t.Fatalf("%v %v", w, ok)
	}
}

func TestCorruptIndexRejected(t *testing.T) {
	ix, _ := BuildETH(write(t, "eth.tsv", "c02aaa39b223fe8d0a0e5c4f27ead9083c756cc2\t7\n", false), nil, 0)
	path := filepath.Join(t.TempDir(), "ethereum.idx")
	ix.Save(path)
	b, _ := os.ReadFile(path)
	b[len(b)-10] ^= 0xFF // портим байт в данных таблицы
	os.WriteFile(path, b, 0o644)
	if _, err := LoadETH(path); err == nil {
		t.Fatal("повреждённый индекс должен отклоняться")
	}
	if _, err := LoadBTC(path); err == nil {
		t.Fatal("индекс ETH не должен читаться как BTC")
	}
}

// Повтор адреса в разных кусках файла: побеждает последняя строка, при любом числе потоков.
func TestBuildDuplicateLastWinsAcrossChunks(t *testing.T) {
	var b strings.Builder
	b.WriteString("c02aaa39b223fe8d0a0e5c4f27ead9083c756cc2\t1\n")
	filler := "0000000000000000000000000000000000000001\t5\n"
	for b.Len() < 20<<20 { // > двух кусков по 8 МБ
		b.WriteString(filler)
	}
	b.WriteString("c02aaa39b223fe8d0a0e5c4f27ead9083c756cc2\t7\n")
	for i := 0; i < 5; i++ {
		ix, err := BuildETH(write(t, "eth.tsv", b.String(), false), nil, 0)
		if err != nil {
			t.Fatal(err)
		}
		a, _, _ := ethaddr.Parse("c02aaa39b223fe8d0a0e5c4f27ead9083c756cc2")
		if w, _ := ix.Get(a); w.String() != "7" {
			t.Fatalf("попытка %d: победило %s, а должна последняя строка (7)", i, w.String())
		}
		if ix.Stats.Rows != 2 || ix.Stats.Dups != ix.Stats.Lines-2 {
			t.Fatalf("%+v", ix.Stats)
		}
	}
}
