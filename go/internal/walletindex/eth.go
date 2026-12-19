package walletindex

import (
	"encoding/binary"
	"fmt"
	"math/bits"
	"time"

	"walletchecker/internal/ethaddr"
)

// fmix64 — финальное перемешивание MurmurHash3. Нужно, потому что у «красивых»
// адресов (0x000000…) первые байты одинаковые, и без перемешивания они слиплись бы
// в один участок таблицы.
func fmix64(h uint64) uint64 {
	h ^= h >> 33
	h *= 0xff51afd7ed558ccd
	h ^= h >> 33
	h *= 0xc4ceb9fe1a85ec53
	h ^= h >> 33
	return h
}

// ethTable — открытая адресация, слот 32 байта: [адрес 20][баланс 12].
// Баланс хранится 96-битным little-endian, старший бит (95) — признак занятого слота,
// поэтому баланс должен быть < 2^95 wei (≈ 3.9·10^10 ETH — с огромным запасом).
type ethTable struct {
	cap  uint64
	n    int
	data []byte
}

const (
	ethSlot      = 32
	ethLoad      = 0.80
	occupiedBit  = uint32(1) << 31
	maxWeiHiBits = 31 // Hi должен помещаться в 31 бит
)

func newEthTable(expected int) *ethTable {
	t := &ethTable{}
	t.cap = uint64(float64(max(expected, 16))/ethLoad) + 1
	t.data = make([]byte, t.cap*ethSlot)
	return t
}

func (t *ethTable) home(a *[20]byte) uint64 {
	h := binary.LittleEndian.Uint64(a[0:8]) ^ bits.RotateLeft64(binary.LittleEndian.Uint64(a[8:16]), 29) ^
		uint64(binary.LittleEndian.Uint32(a[16:20]))<<17
	hi, _ := bits.Mul64(fmix64(h), t.cap)
	return hi
}

// put вставляет или перезаписывает баланс; dup=true — адрес уже был (повтор).
func (t *ethTable) put(a *[20]byte, w ethaddr.Wei) (dup bool, err error) {
	if w.Hi>>maxWeiHiBits != 0 {
		return false, fmt.Errorf("balance %s wei does not fit in 95 bits", w.String())
	}
	if float64(t.n+1) > float64(t.cap)*ethLoad {
		t.grow()
	}
	for i := t.home(a); ; i++ {
		if i == t.cap {
			i = 0
		}
		s := t.data[i*ethSlot : i*ethSlot+ethSlot]
		hiWord := binary.LittleEndian.Uint32(s[28:32])
		if hiWord&occupiedBit == 0 || [20]byte(s[:20]) == *a {
			dup = hiWord&occupiedBit != 0
			if !dup {
				t.n++
			}
			copy(s[:20], a[:])
			binary.LittleEndian.PutUint64(s[20:28], w.Lo)
			binary.LittleEndian.PutUint32(s[28:32], uint32(w.Hi)|occupiedBit)
			return dup, nil
		}
	}
}

func (t *ethTable) get(a *[20]byte) (ethaddr.Wei, bool) {
	for i := t.home(a); ; i++ {
		if i == t.cap {
			i = 0
		}
		s := t.data[i*ethSlot : i*ethSlot+ethSlot]
		hiWord := binary.LittleEndian.Uint32(s[28:32])
		if hiWord&occupiedBit == 0 {
			return ethaddr.Wei{}, false
		}
		if [20]byte(s[:20]) == *a {
			return ethaddr.Wei{Hi: uint64(hiWord &^ occupiedBit), Lo: binary.LittleEndian.Uint64(s[20:28])}, true
		}
	}
}

func (t *ethTable) grow() {
	old, oldCap := t.data, t.cap
	t.cap = oldCap + oldCap/2 + 16
	t.data = make([]byte, t.cap*ethSlot)
	t.n = 0
	for i := uint64(0); i < oldCap; i++ {
		s := old[i*ethSlot : i*ethSlot+ethSlot]
		hiWord := binary.LittleEndian.Uint32(s[28:32])
		if hiWord&occupiedBit != 0 {
			a := [20]byte(s[:20])
			t.put(&a, ethaddr.Wei{Hi: uint64(hiWord &^ occupiedBit), Lo: binary.LittleEndian.Uint64(s[20:28])})
		}
	}
}

// ---------- индекс ETH ----------

type EthIndex struct {
	t     *ethTable
	Stats EthStats
}

type EthStats struct {
	Source  string        `json:"file"`
	Lines   int           `json:"lines"` // строк с балансом в дампе
	Rows    int           `json:"rows"`  // уникальных адресов
	Bytes   int           `json:"bytes"`
	Took    time.Duration `json:"took_ns"`
	BuiltAt time.Time     `json:"built_at"`
	AsOf    *string       `json:"as_of"`
	SumWei  string        `json:"sum_wei"`    // сумма по уникальным адресам — для сверки с дампом
	Dups    int           `json:"duplicates"` // повторы адреса в дампе (побеждает последняя строка)
	Bad     int           `json:"bad"`        // строки, которые не удалось разобрать
}

func (ix *EthIndex) Get(a [20]byte) (ethaddr.Wei, bool) { return ix.t.get(&a) }

func (t *ethTable) sum() ethaddr.Wei {
	var sum ethaddr.Wei
	for i := uint64(0); i < t.cap; i++ {
		s := t.data[i*ethSlot : i*ethSlot+ethSlot]
		hiWord := binary.LittleEndian.Uint32(s[28:32])
		if hiWord&occupiedBit != 0 {
			var c uint64
			sum.Lo, c = bits.Add64(sum.Lo, binary.LittleEndian.Uint64(s[20:28]), 0)
			sum.Hi, _ = bits.Add64(sum.Hi, uint64(hiWord&^occupiedBit), c)
		}
	}
	return sum
}
