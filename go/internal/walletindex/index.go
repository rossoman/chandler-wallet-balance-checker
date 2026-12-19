// Package walletindex держит базу адресов в памяти процесса:
// поиск баланса — один-два обращения к памяти (~0.1–0.3 мкс).
//
// Индекс собирается из дампа (TSV/gz: адрес<TAB>баланс) командой `checker build`
// и сохраняется в файл ровно в том виде, в каком лежит в памяти (с CRC32C),
// поэтому сервер поднимает его с диска за секунды. MySQL для хранения базы не нужен.
package walletindex

import (
	"time"

	"walletchecker/internal/btcaddr"
)

type Index struct {
	t20   *table           // p2pkh, p2sh, p2wpkh — hash160 / witness program 20 байт
	t32   *table           // p2wsh, p2tr — 32 байта
	other map[string]int64 // редкие witness v1(не taproot)…v16 — по строке адреса
	Stats Stats
}

type Stats struct {
	Source     string        `json:"file"`            // из какого дампа собран
	Lines      int           `json:"lines"`           // строк с балансом в дампе
	Rows       int           `json:"rows"`            // уникальных адресов в индексе
	Skipped    int           `json:"skipped"`         // строки, которые не являются адресами (d-/s-/m- у Blockchair)
	Bytes      int           `json:"bytes"`           // память под таблицы
	Took       time.Duration `json:"took_ns"`         // время сборки
	BuiltAt    time.Time     `json:"built_at"`        // когда собран
	AsOf       *string       `json:"as_of"`           // на какую дату балансы
	Checksum   int64         `json:"sum_sat"`         // сумма балансов в индексе (по уникальным адресам)
	SkippedSum int64         `json:"skipped_sum_sat"` // сумма балансов пропущенных строк
	Dups       int           `json:"duplicates"`      // повторы адреса в дампе (побеждает последняя строка)
}

// Get ищет баланс по разобранному адресу.
func (ix *Index) Get(r btcaddr.Result) (int64, bool) {
	switch r.Kind {
	case btcaddr.KindP2PKH, btcaddr.KindP2SH, btcaddr.KindP2WPKH:
		return ix.t20.get(r.Kind, r.Hash[:20])
	case btcaddr.KindP2WSH, btcaddr.KindP2TR:
		return ix.t32.get(r.Kind, r.Hash[:32])
	default:
		b, ok := ix.other[r.Address]
		return b, ok
	}
}

// put — true, если адрес уже был (повтор в дампе).
func (ix *Index) put(r btcaddr.Result, bal int64) bool {
	switch r.Kind {
	case btcaddr.KindP2PKH, btcaddr.KindP2SH, btcaddr.KindP2WPKH:
		return ix.t20.put(r.Kind, r.Hash[:20], bal)
	case btcaddr.KindP2WSH, btcaddr.KindP2TR:
		return ix.t32.put(r.Kind, r.Hash[:32], bal)
	default:
		_, dup := ix.other[r.Address]
		ix.other[r.Address] = bal
		return dup
	}
}

// sum — сумма балансов по таблицам (каждый адрес один раз, даже если в дампе были повторы).
func (ix *Index) sum() int64 {
	var total int64
	for _, t := range []*table{ix.t20, ix.t32} {
		for i := uint64(0); i < t.cap; i++ {
			s := t.slotAt(i)
			if s[0] != 0 {
				total += int64(leUint64(s[1+t.hashLen:]))
			}
		}
	}
	for _, b := range ix.other {
		total += b
	}
	return total
}
