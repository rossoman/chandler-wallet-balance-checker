package walletindex

import (
	"crypto/sha256"
	"encoding/binary"
	"math/rand/v2"
	"testing"

	"walletchecker/internal/btcaddr"
)

func key(i int, n int) []byte {
	var b [8]byte
	binary.LittleEndian.PutUint64(b[:], uint64(i))
	h := sha256.Sum256(b[:])
	return h[:n]
}

// Таблица растёт сама, перезапись не плодит дубликаты, отсутствующие ключи не находятся.
func TestTableGrowAndExact(t *testing.T) {
	tb := newTable(20, 10) // нарочно маленькая — проверяем рост
	const n = 200_000
	for i := 0; i < n; i++ {
		tb.put(btcaddr.KindP2PKH, key(i, 20), int64(i))
	}
	for i := 0; i < n; i += 7 {
		tb.put(btcaddr.KindP2PKH, key(i, 20), int64(i)*10) // перезапись
	}
	if tb.n != n {
		t.Fatalf("n=%d, want %d", tb.n, n)
	}
	for i := 0; i < n; i++ {
		want := int64(i)
		if i%7 == 0 {
			want *= 10
		}
		got, ok := tb.get(btcaddr.KindP2PKH, key(i, 20))
		if !ok || got != want {
			t.Fatalf("key %d: got %d ok=%v want %d", i, got, ok, want)
		}
	}
	for i := n; i < n+50_000; i++ {
		if _, ok := tb.get(btcaddr.KindP2PKH, key(i, 20)); ok {
			t.Fatalf("ложное попадание для ключа %d", i)
		}
	}
	// Тот же хэш, но другой тип — это другой адрес (P2PKH и P2SH с одинаковым hash160).
	if _, ok := tb.get(btcaddr.KindP2SH, key(1, 20)); ok {
		t.Fatal("P2SH не должен находить P2PKH с тем же хэшем")
	}
}

func TestIndexGetByAddress(t *testing.T) {
	ix := &Index{t20: newTable(20, 4), t32: newTable(32, 4), other: map[string]int64{}}
	cases := map[string]int64{
		"34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo":                             24859759262947,
		"1FeexV6bAHb8ybZjqQMjJrcCrHGW9sb6uF":                             7995726869699,
		"bc1ql49ydapnjafl5t2cp9zqpjwe6pdgmxy98859v2":                     14084998554169,
		"bc1qgdjqv0av3q56jvd82tkdjpy7gdp9ut8tlqmgrpmv24sq90ecnvqqjwvw97": 13001007903066,
		"bc1p0xlxvlhemja6c4dqv22uapctqupfhlxm9h8z3k2e72q4k9hcz7vqzk5jj0": 1,
		"bc1zw508d6qejxtdg4y5r3zarvaryvaxxpcs":                           42,
	}
	for a, b := range cases {
		p, _ := btcaddr.Parse(a)
		switch p.Kind {
		case btcaddr.KindP2PKH, btcaddr.KindP2SH, btcaddr.KindP2WPKH:
			ix.t20.put(p.Kind, p.Hash[:20], b)
		case btcaddr.KindP2WSH, btcaddr.KindP2TR:
			ix.t32.put(p.Kind, p.Hash[:32], b)
		default:
			ix.other[p.Address] = b
		}
	}
	for a, want := range cases {
		p, _ := btcaddr.Parse(a)
		if got, ok := ix.Get(p); !ok || got != want {
			t.Errorf("%s: got %d ok=%v want %d", a, got, ok, want)
		}
	}
	// Верхний регистр bech32 — тот же кошелёк.
	p, _ := btcaddr.Parse("BC1QL49YDAPNJAFL5T2CP9ZQPJWE6PDGMXY98859V2")
	if got, ok := ix.Get(p); !ok || got != 14084998554169 {
		t.Errorf("uppercase bech32: %d %v", got, ok)
	}
	p, _ = btcaddr.Parse("1A1zP1eP5QGefi2DMPTfTL5SLmv7DivfNa")
	if _, ok := ix.Get(p); ok {
		t.Error("отсутствующий адрес найден")
	}
}

func BenchmarkTableGet(b *testing.B) {
	const n = 5_000_000
	tb := newTable(20, n)
	keys := make([][]byte, n)
	for i := range keys {
		keys[i] = key(i, 20)
		tb.put(btcaddr.KindP2PKH, keys[i], int64(i))
	}
	r := rand.New(rand.NewPCG(1, 2))
	b.ResetTimer()
	for b.Loop() {
		tb.get(btcaddr.KindP2PKH, keys[r.IntN(n)])
	}
}
