package walletindex

import (
	"testing"
	"time"

	"walletchecker/internal/ethaddr"
)

func addrN(i int, prefixZeros int) [20]byte {
	var a [20]byte
	k := key(i, 20)
	copy(a[:], k)
	for j := 0; j < prefixZeros; j++ {
		a[j] = 0 // «красивый» адрес 0x0000…
	}
	return a
}

func TestEthTableExact(t *testing.T) {
	tb := newEthTable(10) // маленькая — проверяем рост
	const n = 200_000
	for i := 0; i < n; i++ {
		a := addrN(i, i%5) // часть адресов с ведущими нулевыми байтами
		if _, err := tb.put(&a, ethaddr.Wei{Hi: uint64(i % 1000), Lo: uint64(i)}); err != nil {
			t.Fatal(err)
		}
	}
	zero := [20]byte{}
	tb.put(&zero, ethaddr.Wei{Lo: 0}) // нулевой адрес с нулевым балансом — тоже «найден»
	if tb.n != n+1 {
		t.Fatalf("n=%d", tb.n)
	}
	for i := 0; i < n; i++ {
		a := addrN(i, i%5)
		w, ok := tb.get(&a)
		if !ok || w.Hi != uint64(i%1000) || w.Lo != uint64(i) {
			t.Fatalf("%d: %v %v", i, w, ok)
		}
	}
	if w, ok := tb.get(&zero); !ok || w.Lo != 0 {
		t.Fatal("нулевой адрес должен находиться")
	}
	for i := n; i < n+20_000; i++ {
		a := addrN(i, 0)
		if _, ok := tb.get(&a); ok {
			t.Fatal("ложное попадание")
		}
	}
	big := ethaddr.Wei{Hi: 1 << 31}
	a := addrN(1, 0)
	if _, err := tb.put(&a, big); err == nil {
		t.Fatal("баланс ≥ 2^95 должен отклоняться")
	}
}

// Кластеризация: 100k адресов с одинаковыми первыми 8 байтами не должны превращать поиск в перебор.
func TestEthVanityNoClustering(t *testing.T) {
	const n = 100_000
	tb := newEthTable(n)
	for i := 0; i < n; i++ {
		a := addrN(i, 8)
		tb.put(&a, ethaddr.Wei{Lo: 1})
	}
	start := time.Now()
	for i := 0; i < n; i++ {
		a := addrN(i, 8)
		if _, ok := tb.get(&a); !ok {
			t.Fatal("не найден")
		}
	}
	if per := time.Since(start) / n; per > 5*time.Microsecond {
		t.Fatalf("слишком медленно: %v на поиск — кластеризация", per)
	}
}

func BenchmarkEthGet(b *testing.B) {
	const n = 5_000_000
	tb := newEthTable(n)
	addrs := make([][20]byte, n)
	for i := range addrs {
		addrs[i] = addrN(i, 0)
		tb.put(&addrs[i], ethaddr.Wei{Lo: uint64(i)})
	}
	i := 0
	b.ResetTimer()
	for b.Loop() {
		tb.get(&addrs[(i*7919)%n])
		i++
	}
}
