package walletindex

import (
	"encoding/binary"
	"math/bits"
)

// table — хэш-таблица с открытой адресацией в одном []byte.
//
// Слот: [kind 1 байт][hash N байт][balance 8 байт]. kind=0 — слот пуст.
// Ключ — это уже криптографический хэш (hash160 / sha256 / x-only pubkey),
// поэтому его первые 8 байт равномерно распределены и служат хэшем таблицы.
//
// []byte без указателей сборщик мусора не сканирует: 2–3 ГБ индекса не влияют на паузы GC.
type table struct {
	hashLen int
	slot    int
	cap     uint64
	n       int
	data    []byte
}

const maxLoad = 0.75

func newTable(hashLen, expected int) *table {
	t := &table{hashLen: hashLen, slot: 1 + hashLen + 8}
	t.alloc(uint64(float64(max(expected, 16))/maxLoad) + 1)
	return t
}

func (t *table) alloc(capacity uint64) {
	t.cap = capacity
	t.data = make([]byte, capacity*uint64(t.slot))
}

func (t *table) home(kind byte, hash []byte) uint64 {
	// fmix64: у vanity-адресов («1Love…») начало хэша не случайное — перемешиваем.
	h := fmix64(binary.LittleEndian.Uint64(hash[:8]) ^ binary.LittleEndian.Uint64(hash[8:16])<<1 ^ uint64(kind)*0x9E3779B97F4A7C15)
	hi, _ := bits.Mul64(h, t.cap) // быстрое h mod cap без деления
	return hi
}

func (t *table) slotAt(i uint64) []byte {
	off := i * uint64(t.slot)
	return t.data[off : off+uint64(t.slot)]
}

func (t *table) keyEqual(s []byte, kind byte, hash []byte) bool {
	if s[0] != kind {
		return false
	}
	for j := 0; j < t.hashLen; j++ {
		if s[1+j] != hash[j] {
			return false
		}
	}
	return true
}

// put вставляет или перезаписывает баланс; true — адрес уже был (повтор).
func (t *table) put(kind byte, hash []byte, balance int64) bool {
	if float64(t.n+1) > float64(t.cap)*maxLoad {
		t.grow()
	}
	for i := t.home(kind, hash); ; i++ {
		if i == t.cap {
			i = 0
		}
		s := t.slotAt(i)
		if s[0] == 0 {
			s[0] = kind
			copy(s[1:1+t.hashLen], hash)
			binary.LittleEndian.PutUint64(s[1+t.hashLen:], uint64(balance))
			t.n++
			return false
		}
		if t.keyEqual(s, kind, hash) {
			binary.LittleEndian.PutUint64(s[1+t.hashLen:], uint64(balance))
			return true
		}
	}
}

func (t *table) get(kind byte, hash []byte) (int64, bool) {
	for i := t.home(kind, hash); ; i++ {
		if i == t.cap {
			i = 0
		}
		s := t.slotAt(i)
		if s[0] == 0 {
			return 0, false
		}
		if t.keyEqual(s, kind, hash) {
			return int64(binary.LittleEndian.Uint64(s[1+t.hashLen:])), true
		}
	}
}

func (t *table) grow() {
	old, oldCap := t.data, t.cap
	t.alloc(oldCap + oldCap/2 + 16)
	t.n = 0
	for i := uint64(0); i < oldCap; i++ {
		off := i * uint64(t.slot)
		s := old[off : off+uint64(t.slot)]
		if s[0] != 0 {
			t.put(s[0], s[1:1+t.hashLen], int64(binary.LittleEndian.Uint64(s[1+t.hashLen:])))
		}
	}
}

func (t *table) bytes() int { return len(t.data) }

func leUint64(b []byte) uint64 { return binary.LittleEndian.Uint64(b) }
