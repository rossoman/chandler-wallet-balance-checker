package walletindex

import (
	"bufio"
	"bytes"
	"compress/gzip"
	"encoding/hex"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"runtime"
	"strconv"
	"sync"
	"time"

	"walletchecker/internal/btcaddr"
	"walletchecker/internal/ethaddr"
)

// openDump открывает TSV или .gz (по сигнатуре, а не по расширению).
func openDump(path string) (io.Reader, func() error, error) {
	f, err := os.Open(path)
	if err != nil {
		return nil, nil, err
	}
	r, closeFn, err := OpenStream(f)
	if err != nil {
		f.Close()
		return nil, nil, err
	}
	return r, func() error { closeFn(); return f.Close() }, nil
}

// OpenStream оборачивает поток: если это gzip (по сигнатуре) — распаковывает.
func OpenStream(src io.Reader) (io.Reader, func() error, error) {
	br := bufio.NewReaderSize(src, 1<<20)
	magic, _ := br.Peek(2)
	if len(magic) == 2 && magic[0] == 0x1f && magic[1] == 0x8b {
		gz, err := gzip.NewReader(br)
		if err != nil {
			return nil, nil, err
		}
		return gz, gz.Close, nil
	}
	return br, func() error { return nil }, nil
}

type seqChunk struct {
	seq  int
	data []byte
}

// numbered нумерует куски: вставка в индекс идёт строго в порядке файла,
// поэтому при повторе адреса побеждает последняя строка — детерминированно.
func numbered(r io.Reader, out chan<- seqChunk) error {
	raw := make(chan []byte, 4)
	errc := make(chan error, 1)
	go func() { errc <- chunks(r, raw) }()
	seq := 0
	for c := range raw {
		out <- seqChunk{seq, c}
		seq++
	}
	close(out)
	return <-errc
}

// Chunks — экспорт для потоковой проверки файлов: куски ~8 МБ по границе строки.
func Chunks(r io.Reader, out chan<- []byte) error { return chunks(r, out) }

// chunks режет поток на куски по ~8 МБ по границе строки и раздаёт их workers.
// Порядок обработки не важен: в хэш-таблице повтор адреса просто перезаписывает значение.
func chunks(r io.Reader, out chan<- []byte) error {
	defer close(out)
	const size = 8 << 20
	var carry []byte
	for {
		buf := make([]byte, len(carry)+size)
		copy(buf, carry)
		n, err := io.ReadFull(r, buf[len(carry):])
		buf = buf[:len(carry)+n]
		if err == io.EOF || err == io.ErrUnexpectedEOF {
			if len(buf) > 0 {
				out <- buf
			}
			return nil
		}
		if err != nil {
			return err
		}
		cut := bytes.LastIndexByte(buf, '\n')
		if cut < 0 {
			carry = buf
			continue
		}
		carry = append([]byte(nil), buf[cut+1:]...)
		out <- buf[:cut+1]
	}
}

// splitLine: адрес<TAB>баланс (терпим пробелы, запятые и \r). ok=false — строка без баланса (заголовок, пустая).
func splitLine(line []byte) (addr, bal []byte, ok bool) {
	line = bytes.TrimRight(line, "\r")
	i := bytes.IndexAny(line, "\t,; ")
	if i <= 0 {
		return nil, nil, false
	}
	addr, bal = line[:i], bytes.TrimSpace(line[i+1:])
	if len(bal) == 0 {
		return nil, nil, false
	}
	for _, c := range bal {
		if c < '0' || c > '9' {
			return nil, nil, false
		}
	}
	return addr, bal, true
}

func workersN() int { return min(max(runtime.NumCPU()-1, 1), 12) }

// ---------- Bitcoin ----------

type btcItem struct {
	r   btcaddr.Result
	bal int64
}

type btcBatch struct {
	seq        int
	items      []btcItem
	lines      int
	skipped    int
	skippedSum int64
	bad        error
}

// BuildBTC собирает индекс Bitcoin из дампа. expected — примерное число адресов (0 — по размеру файла).
func BuildBTC(path string, asOf *string, expected int) (*Index, error) {
	started := time.Now()
	r, closeFn, err := openDump(path)
	if err != nil {
		return nil, err
	}
	defer closeFn()
	if expected <= 0 {
		expected = estimateRows(path, 45)
	}
	ix := &Index{t20: newTable(20, expected), t32: newTable(32, expected/8), other: map[string]int64{}}

	in := make(chan seqChunk, 16)
	out := make(chan btcBatch, 16)
	var wg sync.WaitGroup
	for w := 0; w < workersN(); w++ {
		wg.Add(1)
		go func() {
			defer wg.Done()
			for sc := range in {
				chunk := sc.data
				b := btcBatch{seq: sc.seq, items: make([]btcItem, 0, len(chunk)/45)}
				for len(chunk) > 0 {
					var line []byte
					if i := bytes.IndexByte(chunk, '\n'); i >= 0 {
						line, chunk = chunk[:i], chunk[i+1:]
					} else {
						line, chunk = chunk, nil
					}
					a, bs, ok := splitLine(line)
					if !ok {
						continue
					}
					bal, err := strconv.ParseInt(string(bs), 10, 64)
					if err != nil {
						b.bad = fmt.Errorf("balance %q does not fit in int64", bs)
						break
					}
					b.lines++
					if p, ok := btcaddr.Parse(string(a)); ok {
						b.items = append(b.items, btcItem{p, bal})
					} else {
						b.skipped++
						b.skippedSum += bal
					}
				}
				out <- b
			}
		}()
	}
	readErr := make(chan error, 1)
	go func() { readErr <- numbered(r, in) }()
	go func() { wg.Wait(); close(out) }()

	var st Stats
	var firstErr error
	pending, next := map[int]btcBatch{}, 0
	for b := range out {
		pending[b.seq] = b
		for {
			b, ok := pending[next]
			if !ok {
				break
			}
			delete(pending, next)
			next++
			if b.bad != nil && firstErr == nil {
				firstErr = b.bad
			}
			for _, it := range b.items {
				if ix.put(it.r, it.bal) {
					st.Dups++
				}
			}
			st.Lines += b.lines
			st.Skipped += b.skipped
			st.SkippedSum += b.skippedSum
		}
	}
	if err := <-readErr; err != nil {
		return nil, err
	}
	if firstErr != nil {
		return nil, firstErr
	}
	st.Source = filepath.Base(path)
	st.Rows = ix.t20.n + ix.t32.n + len(ix.other)
	st.Bytes = ix.t20.bytes() + ix.t32.bytes()
	st.AsOf = asOf
	st.Checksum = ix.sum()
	st.Took = time.Since(started)
	st.BuiltAt = time.Now()
	ix.Stats = st
	return ix, nil
}

// ---------- Ethereum ----------

type ethItem struct {
	a [20]byte
	w ethaddr.Wei
}

type ethBatch struct {
	seq   int
	items []ethItem
	lines int
	bad   int
}

// BuildETH собирает индекс Ethereum из дампа (адрес — 40 hex, с 0x или без; баланс — wei).
func BuildETH(path string, asOf *string, expected int) (*EthIndex, error) {
	started := time.Now()
	r, closeFn, err := openDump(path)
	if err != nil {
		return nil, err
	}
	defer closeFn()
	if expected <= 0 {
		expected = estimateRows(path, 60)
	}
	ix := &EthIndex{t: newEthTable(expected)}

	in := make(chan seqChunk, 16)
	out := make(chan ethBatch, 16)
	var wg sync.WaitGroup
	for w := 0; w < workersN(); w++ {
		wg.Add(1)
		go func() {
			defer wg.Done()
			for sc := range in {
				chunk := sc.data
				b := ethBatch{seq: sc.seq, items: make([]ethItem, 0, len(chunk)/60)}
				for len(chunk) > 0 {
					var line []byte
					if i := bytes.IndexByte(chunk, '\n'); i >= 0 {
						line, chunk = chunk[:i], chunk[i+1:]
					} else {
						line, chunk = chunk, nil
					}
					a, bs, ok := splitLine(line)
					if !ok {
						continue
					}
					b.lines++
					if len(a) == 42 && a[0] == '0' && (a[1] == 'x' || a[1] == 'X') {
						a = a[2:]
					}
					var it ethItem
					w, okW := ethaddr.ParseWei(string(bs))
					if _, err := hex.Decode(it.a[:], a); err != nil || len(a) != 40 || !okW {
						b.bad++
						continue
					}
					it.w = w
					b.items = append(b.items, it)
				}
				out <- b
			}
		}()
	}
	readErr := make(chan error, 1)
	go func() { readErr <- numbered(r, in) }()
	go func() { wg.Wait(); close(out) }()

	var st EthStats
	var putErr error
	pending, next := map[int]ethBatch{}, 0
	for b := range out {
		pending[b.seq] = b
		for {
			b, ok := pending[next]
			if !ok {
				break
			}
			delete(pending, next)
			next++
			for i := range b.items {
				dup, err := ix.t.put(&b.items[i].a, b.items[i].w)
				if err != nil && putErr == nil {
					putErr = err
				}
				if dup {
					st.Dups++
				}
			}
			st.Lines += b.lines
			st.Bad += b.bad
		}
	}
	if err := <-readErr; err != nil {
		return nil, err
	}
	if putErr != nil {
		return nil, putErr
	}
	st.Source = filepath.Base(path)
	st.Rows = ix.t.n
	st.Bytes = len(ix.t.data)
	st.AsOf = asOf
	st.SumWei = ix.t.sum().String()
	st.Took = time.Since(started)
	st.BuiltAt = time.Now()
	ix.Stats = st
	return ix, nil
}

// estimateRows — грубая оценка числа строк по размеру файла (для gz — с поправкой на сжатие).
func estimateRows(path string, bytesPerLine int) int {
	st, err := os.Stat(path)
	if err != nil {
		return 1 << 20
	}
	size := st.Size()
	f, err := os.Open(path)
	if err == nil {
		var m [2]byte
		f.Read(m[:])
		f.Close()
		if m[0] == 0x1f && m[1] == 0x8b {
			size *= 2 // адреса и числа жмутся примерно вдвое
		}
	}
	return int(size/int64(bytesPerLine)) + 1024
}
