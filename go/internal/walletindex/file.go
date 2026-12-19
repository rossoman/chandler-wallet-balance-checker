package walletindex

import (
	"bufio"
	"encoding/binary"
	"encoding/json"
	"errors"
	"fmt"
	"hash/crc32"
	"io"
	"os"
	"path/filepath"
)

// Формат файла индекса (little-endian):
//
//	"WCIDX\x01" | сеть (1 байт: 'b' / 'e') | len(stats) u32 | stats JSON
//	секции таблиц: для каждой — hashLen u32, slot u32, cap u64, n u64, len u64, данные, crc32c u32
//	bitcoin дополнительно: число «прочих» адресов u64, затем (len u16, адрес, баланс i64)…
//
// Данные таблиц пишутся ровно как лежат в памяти, поэтому загрузка — это чтение файла
// и проверка CRC32C (аппаратная, несколько ГБ/с).

var magic = []byte("WCIDX\x01")

var castagnoli = crc32.MakeTable(crc32.Castagnoli)

// writeAtomic пишет во временный файл рядом и переименовывает — читатель никогда не увидит половину.
func writeAtomic(path string, fn func(w *bufio.Writer) error) error {
	tmp, err := os.CreateTemp(filepath.Dir(path), filepath.Base(path)+".tmp-*")
	if err != nil {
		return err
	}
	defer os.Remove(tmp.Name())
	w := bufio.NewWriterSize(tmp, 4<<20)
	if err := fn(w); err != nil {
		tmp.Close()
		return err
	}
	if err := w.Flush(); err != nil {
		tmp.Close()
		return err
	}
	if err := tmp.Sync(); err != nil {
		tmp.Close()
		return err
	}
	if err := tmp.Close(); err != nil {
		return err
	}
	if err := os.Chmod(tmp.Name(), 0o644); err != nil {
		return err
	}
	return os.Rename(tmp.Name(), path)
}

func writeHeader(w io.Writer, network byte, stats any) error {
	js, err := json.Marshal(stats)
	if err != nil {
		return err
	}
	w.Write(magic)
	w.Write([]byte{network})
	binary.Write(w, binary.LittleEndian, uint32(len(js)))
	_, err = w.Write(js)
	return err
}

func readHeader(r io.Reader, network byte, stats any) error {
	head := make([]byte, len(magic)+1)
	if _, err := io.ReadFull(r, head); err != nil {
		return err
	}
	if string(head[:len(magic)]) != string(magic) {
		return errors.New("not an index file (bad signature)")
	}
	if head[len(magic)] != network {
		return fmt.Errorf("index is for a different network (%q)", head[len(magic)])
	}
	var n uint32
	if err := binary.Read(r, binary.LittleEndian, &n); err != nil {
		return err
	}
	if n > 1<<20 {
		return errors.New("corrupted header")
	}
	js := make([]byte, n)
	if _, err := io.ReadFull(r, js); err != nil {
		return err
	}
	return json.Unmarshal(js, stats)
}

func writeSection(w io.Writer, hashLen, slot int, capacity uint64, n int, data []byte) error {
	for _, v := range []any{uint32(hashLen), uint32(slot), capacity, uint64(n), uint64(len(data))} {
		if err := binary.Write(w, binary.LittleEndian, v); err != nil {
			return err
		}
	}
	if _, err := w.Write(data); err != nil {
		return err
	}
	return binary.Write(w, binary.LittleEndian, crc32.Checksum(data, castagnoli))
}

func readSection(r io.Reader) (hashLen, slot int, capacity uint64, n int, data []byte, err error) {
	var h struct {
		HashLen, Slot uint32
		Cap, N, Len   uint64
	}
	if err = binary.Read(r, binary.LittleEndian, &h); err != nil {
		return
	}
	if h.Slot == 0 || h.Len != h.Cap*uint64(h.Slot) || h.Len > 1<<40 {
		err = errors.New("corrupted section")
		return
	}
	data = make([]byte, h.Len)
	if _, err = io.ReadFull(r, data); err != nil {
		return
	}
	var sum uint32
	if err = binary.Read(r, binary.LittleEndian, &sum); err != nil {
		return
	}
	if crc32.Checksum(data, castagnoli) != sum {
		err = errors.New("checksum mismatch — the index file is corrupted")
		return
	}
	return int(h.HashLen), int(h.Slot), h.Cap, int(h.N), data, nil
}

// ---------- Bitcoin ----------

func (ix *Index) Save(path string) error {
	return writeAtomic(path, func(w *bufio.Writer) error {
		if err := writeHeader(w, 'b', ix.Stats); err != nil {
			return err
		}
		for _, t := range []*table{ix.t20, ix.t32} {
			if err := writeSection(w, t.hashLen, t.slot, t.cap, t.n, t.data); err != nil {
				return err
			}
		}
		binary.Write(w, binary.LittleEndian, uint64(len(ix.other)))
		for a, b := range ix.other {
			binary.Write(w, binary.LittleEndian, uint16(len(a)))
			w.WriteString(a)
			binary.Write(w, binary.LittleEndian, b)
		}
		return nil
	})
}

func LoadBTC(path string) (*Index, error) {
	f, err := os.Open(path)
	if err != nil {
		return nil, err
	}
	defer f.Close()
	r := bufio.NewReaderSize(f, 4<<20)
	ix := &Index{other: map[string]int64{}}
	if err := readHeader(r, 'b', &ix.Stats); err != nil {
		return nil, err
	}
	for i, want := range []int{20, 32} {
		hl, slot, c, n, data, err := readSection(r)
		if err != nil {
			return nil, err
		}
		if hl != want || slot != 1+hl+8 {
			return nil, errors.New("unexpected table format")
		}
		t := &table{hashLen: hl, slot: slot, cap: c, n: n, data: data}
		if i == 0 {
			ix.t20 = t
		} else {
			ix.t32 = t
		}
	}
	var cnt uint64
	if err := binary.Read(r, binary.LittleEndian, &cnt); err != nil {
		return nil, err
	}
	for ; cnt > 0; cnt-- {
		var l uint16
		if err := binary.Read(r, binary.LittleEndian, &l); err != nil {
			return nil, err
		}
		a := make([]byte, l)
		if _, err := io.ReadFull(r, a); err != nil {
			return nil, err
		}
		var b int64
		if err := binary.Read(r, binary.LittleEndian, &b); err != nil {
			return nil, err
		}
		ix.other[string(a)] = b
	}
	if rows := ix.t20.n + ix.t32.n + len(ix.other); rows != ix.Stats.Rows {
		return nil, fmt.Errorf("file holds %d addresses, header says %d", rows, ix.Stats.Rows)
	}
	return ix, nil
}

// ---------- Ethereum ----------

func (ix *EthIndex) Save(path string) error {
	return writeAtomic(path, func(w *bufio.Writer) error {
		if err := writeHeader(w, 'e', ix.Stats); err != nil {
			return err
		}
		return writeSection(w, 20, ethSlot, ix.t.cap, ix.t.n, ix.t.data)
	})
}

func LoadETH(path string) (*EthIndex, error) {
	f, err := os.Open(path)
	if err != nil {
		return nil, err
	}
	defer f.Close()
	r := bufio.NewReaderSize(f, 4<<20)
	ix := &EthIndex{}
	if err := readHeader(r, 'e', &ix.Stats); err != nil {
		return nil, err
	}
	hl, slot, c, n, data, err := readSection(r)
	if err != nil {
		return nil, err
	}
	if hl != 20 || slot != ethSlot {
		return nil, errors.New("unexpected ETH table format")
	}
	if n != ix.Stats.Rows {
		return nil, fmt.Errorf("file holds %d addresses, header says %d", n, ix.Stats.Rows)
	}
	ix.t = &ethTable{cap: c, n: n, data: data}
	return ix, nil
}
