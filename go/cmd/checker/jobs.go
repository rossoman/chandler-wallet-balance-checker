package main

import (
	"bufio"
	"bytes"
	"compress/gzip"
	"context"
	"database/sql"
	"encoding/csv"
	"errors"
	"fmt"
	"io"
	"log"
	"math/bits"
	"net/http"
	"os"
	"path/filepath"
	"runtime"
	"sort"
	"strconv"
	"strings"
	"sync"
	"sync/atomic"
	"time"

	"walletchecker/internal/btcaddr"
	"walletchecker/internal/ethaddr"
	"walletchecker/internal/walletindex"
)

// ---------- проверка файлом ----------
//
// Клиент загружает в кабинете .txt / .csv / .gz частями; Laravel дописывает их в
// storage/app/jobs/<id>/input и сразу просит Go начать. Go читает растущий файл по мере
// загрузки (поэтому результат готов почти одновременно с концом загрузки), проверяет
// адреса параллельно и пишет в found.csv.gz только адреса с балансом. Загрузка закончена,
// когда появился файл input.done.

const (
	jobStall     = 6 * time.Hour      // загрузка стоит дольше — задание прерывается
	jobKeep      = 7 * 24 * time.Hour // результат хранится неделю; присланный список удаляется сразу после проверки
	emptyKeep    = 24 * time.Hour     // задание, где ничего не нашлось, удаляется целиком через сутки
	maxCheckedDB = 100_000            // сколько найденных адресов одного файла кладём в «Ваши кошельки» (весь список — в файле)
)

type jobRunner struct {
	s       *server
	root    string
	queue   chan int64
	running sync.Map   // id → struct{}
	trialMu sync.Mutex // лимит одновременных заданий пробного доступа (batches.go)
	notify  *notifier  // Telegram; nil — выключено
}

func jobsRoot(s *server) string { return dirOf(s.cfg.dataDir) + "/jobs" }

func newJobRunner(s *server, workers int, notify *notifier) *jobRunner {
	jr := &jobRunner{s: s, root: jobsRoot(s), queue: make(chan int64, 10_000), notify: notify}
	for i := 0; i < workers; i++ {
		go jr.worker()
	}
	go jr.recover()
	go jr.cleanupLoop()
	return jr
}

// handleStart — POST /internal/jobs/{id}/start, только от Laravel на этом же сервере.
func (jr *jobRunner) handleStart(w http.ResponseWriter, r *http.Request) {
	if !fromLocalApp(r) {
		http.NotFound(w, r)
		return
	}
	id, err := strconv.ParseInt(r.PathValue("id"), 10, 64)
	if err != nil || id <= 0 {
		http.Error(w, "bad id", http.StatusBadRequest)
		return
	}
	jr.enqueue(id)
	w.WriteHeader(http.StatusAccepted)
}

func (jr *jobRunner) enqueue(id int64) {
	if _, busy := jr.running.LoadOrStore(id, struct{}{}); busy {
		return
	}
	select {
	case jr.queue <- id:
	default:
		jr.running.Delete(id)
		log.Printf("job %d: queue is full", id)
	}
}

// recover — после перезапуска сервиса продолжаем незавершённые задания с начала файла.
func (jr *jobRunner) recover() {
	rows, err := jr.s.db.Query("SELECT id FROM check_jobs WHERE status IN ('uploading','processing') ORDER BY id")
	if err != nil {
		log.Printf("jobs: %v", err)
		return
	}
	defer rows.Close()
	for rows.Next() {
		var id int64
		if rows.Scan(&id) == nil {
			jr.enqueue(id)
		}
	}
}

func (jr *jobRunner) worker() {
	for id := range jr.queue {
		if err := jr.run(id); err != nil {
			log.Printf("job %d: %v", id, err)
			jr.s.db.Exec("UPDATE check_jobs SET status='failed', error=?, finished_at=UTC_TIMESTAMP(), updated_at=UTC_TIMESTAMP() WHERE id=?",
				truncate(err.Error(), 250), id)
		}
		jr.dropInputIfFinished(id)
		jr.running.Delete(id)
		jr.notify.poke() // уведомление в Telegram — сразу
	}
}

// dropInputIfFinished удаляет присланный список, как только задание завершено (готово или с ошибкой):
// он нужен только на время проверки, хранится лишь результат. Пока статус не подтверждён
// (например, MySQL недоступна) — не трогаем: после перезапуска проверка начнётся заново с этого файла.
func (jr *jobRunner) dropInputIfFinished(id int64) {
	var status string
	if err := jr.s.db.QueryRow("SELECT status FROM check_jobs WHERE id=?", id).Scan(&status); err != nil {
		return
	}
	if status == "uploading" || status == "processing" {
		return
	}
	dir := jr.dir(id)
	for _, name := range []string{"input", "input.done", "groups"} {
		if err := os.Remove(filepath.Join(dir, name)); err != nil && !errors.Is(err, os.ErrNotExist) {
			log.Printf("job %d: %v", id, err)
		}
	}
	os.Remove(dir) // пустая папка (ничего не нашлось) не нужна; с результатом — не удалится
}

// tailReader читает растущий файл: на конце ждёт новых данных, пока не появится маркер окончания.
type tailReader struct {
	f        *os.File
	done     string
	read     atomic.Int64
	lastGrow time.Time
}

func (t *tailReader) Read(p []byte) (int, error) {
	for {
		n, err := t.f.Read(p)
		if n > 0 {
			t.read.Add(int64(n))
			t.lastGrow = time.Now()
			return n, nil
		}
		if err != nil && err != io.EOF {
			return 0, err
		}
		if _, err := os.Stat(t.done); err == nil {
			// Загрузка закончена; дочитываем то, что могло дописаться перед маркером.
			if n, err := t.f.Read(p); n > 0 {
				t.read.Add(int64(n))
				return n, nil
			} else if err != nil && err != io.EOF {
				return 0, err
			}
			return 0, io.EOF
		}
		if time.Since(t.lastGrow) > jobStall {
			return 0, errors.New("The file upload was interrupted.")
		}
		time.Sleep(200 * time.Millisecond)
	}
}

type jobChunk struct {
	seq  int
	data []byte
}

type jobPart struct {
	seq     int
	found   []byte     // строки CSV (только с балансом)
	grows   []groupRow // у заданий с группами — найденное, id и comment подставит сборщик
	checked []lookupRow
	lines   int64
	valid   int64
	nfound  int64
	sat     int64
	wei     ethaddr.Wei
	groups  map[int]*groupStat // только у заданий с группами
}

// jobGroup — группа из POST /api/v1/batches {"groups": [...]}.
type jobGroup struct {
	ext, comment string
	n            int64 // адресов в группе
}

type groupStat struct {
	jobGroup
	found int64
	sat   int64
	wei   ethaddr.Wei
}

// groupRow — найденный адрес задания с группами: столбцы CSV без id и comment группы.
type groupRow struct {
	rec   [5]string
	group int
}

func addWei(a *ethaddr.Wei, b ethaddr.Wei) {
	var c uint64
	a.Lo, c = bits.Add64(a.Lo, b.Lo, 0)
	a.Hi, _ = bits.Add64(a.Hi, b.Hi, c)
}

// waitInputDone ждёт конца приёма: группы задания известны только после него
// (id и comment могут прийти после адресов). Приём быстрый, проверка просто начинается позже.
func waitInputDone(dir string) error {
	started := time.Now()
	for {
		if _, err := os.Stat(filepath.Join(dir, "input.done")); err == nil {
			return nil
		}
		if time.Since(started) > jobStall {
			return errors.New("The list upload did not complete.")
		}
		time.Sleep(100 * time.Millisecond)
	}
}

// groupReader достаёт группы по номеру из файла groups. Номера найденных адресов идут по возрастанию
// (группы в запросе — подряд), поэтому файл читается один раз от начала к концу и в память не грузится.
type groupReader struct {
	path string
	f    *os.File
	r    *bufio.Reader
	next int // номер следующей строки файла
	last jobGroup
	db   *sql.DB
	job  int64
}

func (g *groupReader) get(idx int) jobGroup {
	if idx < 0 {
		return jobGroup{}
	}
	if idx == g.next-1 {
		return g.last
	}
	if idx < g.next && g.f != nil { // назад — не бывает, но на всякий случай читаем заново
		g.f.Close()
		g.f, g.next = nil, 0
	}
	if g.f == nil {
		f, err := os.Open(g.path)
		if err != nil {
			return g.fromDB(idx) // задание принято до перехода на файл groups
		}
		g.f, g.r = f, bufio.NewReaderSize(f, 256<<10)
	}
	for g.next <= idx {
		line, err := g.r.ReadString('\n')
		if err != nil {
			return jobGroup{}
		}
		g.next++
		if g.next-1 == idx {
			f := strings.SplitN(strings.TrimSuffix(line, "\n"), "\t", 3)
			g.last = jobGroup{ext: f[0]}
			if len(f) > 1 {
				g.last.comment = f[1]
			}
			if len(f) > 2 {
				g.last.n, _ = strconv.ParseInt(f[2], 10, 64)
			}
		}
	}
	return g.last
}

func (g *groupReader) fromDB(idx int) jobGroup {
	var r jobGroup
	g.db.QueryRow("SELECT ext_id, COALESCE(comment,''), addresses FROM check_job_groups WHERE check_job_id=? AND idx=?", g.job, idx).
		Scan(&r.ext, &r.comment, &r.n)
	return r
}

func (g *groupReader) close() {
	if g.f != nil {
		g.f.Close()
	}
}

// saveGroupStats — итоги по группам, где что-то нашлось; группы без находок в базу не пишутся.
func (jr *jobRunner) saveGroupStats(id int64, stats map[int]*groupStat) error {
	idxs := make([]int, 0, len(stats))
	for i := range stats {
		idxs = append(idxs, i)
	}
	sort.Ints(idxs)
	for i := 0; i < len(idxs); i += 1000 {
		part := idxs[i:min(i+1000, len(idxs))]
		var q strings.Builder
		q.WriteString("INSERT INTO check_job_groups (check_job_id, idx, ext_id, comment, addresses, found, btc_sat, eth_wei) VALUES ")
		args := make([]any, 0, len(part)*8)
		for k, idx := range part {
			if k > 0 {
				q.WriteByte(',')
			}
			q.WriteString("(?,?,?,?,?,?,?,?)")
			st := stats[idx]
			var comment any
			if st.comment != "" {
				comment = st.comment
			}
			args = append(args, id, idx, st.ext, comment, st.n, st.found, st.sat, st.wei.String())
		}
		q.WriteString(" ON DUPLICATE KEY UPDATE found=VALUES(found), btc_sat=VALUES(btc_sat), eth_wei=VALUES(eth_wei)")
		if _, err := jr.s.db.Exec(q.String(), args...); err != nil {
			return err
		}
	}
	return nil
}

func (jr *jobRunner) run(id int64) error {
	var keyID int64
	var status string
	var grouped sql.NullInt64
	if err := jr.s.db.QueryRow("SELECT api_key_id, status, `groups` FROM check_jobs WHERE id=?", id).Scan(&keyID, &status, &grouped); err != nil {
		return err
	}
	if status != "uploading" && status != "processing" {
		return nil
	}

	// Ждём, пока загрузятся обе базы (после перезапуска — секунды).
	for jr.s.index.Load() == nil || jr.s.ethIndex.Load() == nil {
		time.Sleep(time.Second)
	}
	btcIx, ethIx := jr.s.index.Load(), jr.s.ethIndex.Load()

	dir := jr.dir(id)
	var groups *groupReader
	if grouped.Valid {
		if err := waitInputDone(dir); err != nil {
			return err
		}
		groups = &groupReader{path: filepath.Join(dir, "groups"), db: jr.s.db, job: id}
		defer groups.close()
	}
	in, err := os.Open(filepath.Join(dir, "input"))
	if err != nil {
		return fmt.Errorf("The input file is missing: %w", err)
	}
	defer in.Close()
	tail := &tailReader{f: in, done: filepath.Join(dir, "input.done"), lastGrow: time.Now()}

	jr.s.db.Exec("UPDATE check_jobs SET status='processing', started_at=COALESCE(started_at, UTC_TIMESTAMP()), "+
		"processed_bytes=0, `lines`=0, valid=0, found=0, btc_sat=0, eth_wei=0, error=NULL, updated_at=UTC_TIMESTAMP() "+
		"WHERE id=? AND status IN ('uploading','processing')", id) // не воскрешаем задание, которое уже отменено

	src, closeSrc, err := walletindex.OpenStream(tail)
	if err != nil {
		return fmt.Errorf("The file could not be read (corrupted gzip?): %w", err)
	}
	defer closeSrc()

	outTmp := filepath.Join(dir, "found.csv.gz.tmp")
	of, err := os.Create(outTmp)
	if err != nil {
		return err
	}
	defer os.Remove(outTmp)
	gz, _ := gzip.NewWriterLevel(of, gzip.BestSpeed)
	header := "address,network,balance,balance_formatted,as_of\n"
	if grouped.Valid {
		header = "address,network,balance,balance_formatted,as_of,group_id,comment\n"
	}
	gz.Write([]byte(header))

	raw := make(chan []byte, 8)
	chunks := make(chan jobChunk, 8)
	parts := make(chan jobPart, 8)

	readErr := make(chan error, 1)
	go func() { readErr <- walletindex.Chunks(src, raw) }()
	go func() {
		seq := 0
		for c := range raw {
			chunks <- jobChunk{seq, c}
			seq++
		}
		close(chunks)
	}()

	var wg sync.WaitGroup
	for w := 0; w < max(workersCount()-1, 1); w++ {
		wg.Add(1)
		go func() {
			defer wg.Done()
			for c := range chunks {
				parts <- checkChunk(c, btcIx, ethIx, keyID, grouped.Valid)
			}
		}()
	}
	go func() { wg.Wait(); close(parts) }()

	// «Ваши кошельки» пишутся в фоне, чтобы MySQL не тормозил проверку.
	checkedCh := make(chan []lookupRow, 256)
	var checkedWG sync.WaitGroup
	checkedWG.Add(1)
	go func() {
		defer checkedWG.Done()
		for rows := range checkedCh {
			for i := 0; i < len(rows); i += 2000 {
				jr.s.upsertChecked(rows[i:min(i+2000, len(rows))])
			}
		}
	}()
	defer func() { close(checkedCh); checkedWG.Wait() }()

	// Собираем куски в исходном порядке строк.
	var total jobPart
	groupStats := map[int]*groupStat{}
	var gcsv bytes.Buffer
	gw := csv.NewWriter(&gcsv)
	pending := map[int]jobPart{}
	next := 0
	checkedSaved := 0
	lastReport := time.Now()
	report := func(final bool) {
		if !final && time.Since(lastReport) < time.Second {
			return
		}
		lastReport = time.Now()
		jr.s.db.Exec("UPDATE check_jobs SET processed_bytes=?, `lines`=?, valid=?, found=?, btc_sat=?, eth_wei=?, updated_at=UTC_TIMESTAMP() WHERE id=?",
			tail.read.Load(), total.lines, total.valid, total.nfound, total.sat, total.wei.String(), id)
	}
	for p := range parts {
		pending[p.seq] = p
		for {
			q, ok := pending[next]
			if !ok {
				break
			}
			delete(pending, next)
			next++
			if len(q.grows) > 0 {
				gcsv.Reset()
				for _, row := range q.grows {
					g := groups.get(row.group)
					gw.Write(append(row.rec[:], g.ext, g.comment))
				}
				gw.Flush()
				q.found = gcsv.Bytes()
			}
			if _, err := gz.Write(q.found); err != nil {
				return err
			}
			total.lines += q.lines
			total.valid += q.valid
			total.nfound += q.nfound
			total.sat += q.sat
			addWei(&total.wei, q.wei)
			for i, st := range q.groups {
				g := groupStats[i]
				if g == nil {
					g = &groupStat{jobGroup: groups.get(i)}
					groupStats[i] = g
				}
				g.found += st.found
				g.sat += st.sat
				addWei(&g.wei, st.wei)
			}
			if checkedSaved < maxCheckedDB && len(q.checked) > 0 {
				rows := q.checked[:min(len(q.checked), maxCheckedDB-checkedSaved)]
				checkedCh <- rows
				checkedSaved += len(rows)
			}
			report(false)
		}
	}
	if err := <-readErr; err != nil {
		return err
	}
	if err := gz.Close(); err != nil {
		return err
	}
	if err := of.Close(); err != nil {
		return err
	}
	// Ничего не нашлось — файл не храним: пустой результат (один заголовок) Laravel отдаёт на лету.
	var foundSize int64
	if total.nfound > 0 {
		final := filepath.Join(dir, "found.csv.gz")
		if err := os.Rename(outTmp, final); err != nil {
			return err
		}
		if st, err := os.Stat(final); err == nil {
			foundSize = st.Size()
		}
	}
	if err := jr.saveGroupStats(id, groupStats); err != nil {
		return err
	}
	report(true)
	jr.s.usage.addDelta(keyID, 1, total.lines, total.nfound)
	_, err = jr.s.db.Exec("UPDATE check_jobs SET status='done', processed_bytes=?, found_size=?, finished_at=UTC_TIMESTAMP(), updated_at=UTC_TIMESTAMP() WHERE id=? AND status='processing'",
		tail.read.Load(), foundSize, id) // приём оборвался (failed) — не перетираем
	log.Printf("job %d: %d lines, %d valid addresses, %d with a balance", id, total.lines, total.valid, total.nfound)
	return err
}

// checkChunk проверяет кусок файла: первый столбец строки — адрес (разделители: таб, запятая, «;», пробел).
// У заданий с группами строка — «адрес<TAB>номер группы»; в результат добавляются id и comment группы.
func checkChunk(c jobChunk, btcIx *walletindex.Index, ethIx *walletindex.EthIndex, keyID int64, grouped bool) jobPart {
	p := jobPart{seq: c.seq}
	if grouped {
		p.groups = map[int]*groupStat{}
	}
	var buf bytes.Buffer
	w := csv.NewWriter(&buf)
	now := time.Now().UTC()
	data := c.data
	for len(data) > 0 {
		var line []byte
		if i := bytes.IndexByte(data, '\n'); i >= 0 {
			line, data = data[:i], data[i+1:]
		} else {
			line, data = data, nil
		}
		line = bytes.TrimSpace(line)
		if len(line) == 0 {
			continue
		}
		group := -1
		if i := bytes.IndexAny(line, "\t,; "); i >= 0 {
			if grouped {
				if g, err := strconv.Atoi(string(bytes.TrimSpace(line[i+1:]))); err == nil && g >= 0 {
					group = g
				}
			}
			line = line[:i]
		}
		line = bytes.Trim(line, `"'`)
		if len(line) == 0 {
			continue
		}
		p.lines++
		r, _ := lookupOne(string(line), btcIx, ethIx)
		if !r.Valid {
			continue
		}
		p.valid++
		if !r.Found || (r.Network == "bitcoin" && r.Sat == 0) || (r.Network == "ethereum" && r.Wei == (ethaddr.Wei{})) {
			continue
		}
		p.nfound++
		var bal, pretty string
		if r.Network == "ethereum" {
			bal, pretty = r.Wei.String(), r.Wei.ETH()
			addWei(&p.wei, r.Wei)
		} else {
			bal, pretty = strconv.FormatInt(r.Sat, 10), btcaddr.SatoshiToBTC(r.Sat)
			p.sat += r.Sat
		}
		asOf := ""
		if r.AsOf != nil {
			asOf = *r.AsOf
		}
		if !grouped {
			w.Write([]string{r.Address, r.Network, bal, pretty, asOf})
		} else {
			if group >= 0 {
				st := p.groups[group]
				if st == nil {
					st = &groupStat{}
					p.groups[group] = st
				}
				st.found++
				if r.Network == "ethereum" {
					addWei(&st.wei, r.Wei)
				} else {
					st.sat += r.Sat
				}
			}
			p.grows = append(p.grows, groupRow{rec: [5]string{r.Address, r.Network, bal, pretty, asOf}, group: group})
		}
		n, t, k := r.Network, r.Type, keyID
		p.checked = append(p.checked, lookupRow{address: r.Address, valid: true, network: &n, typ: &t, found: true,
			balance: r.balanceValue(), keyID: &k, at: now})
	}
	w.Flush()
	p.found = buf.Bytes()
	return p
}

// cleanupLoop — раз в час удаляет файлы заданий старше недели (и оставшиеся списки завершённых заданий).
func (jr *jobRunner) cleanupLoop() {
	for {
		jr.cleanup()
		jr.purgeEmpty()
		time.Sleep(time.Hour)
	}
}

// purgeEmpty удаляет задания, где ничего не нашлось, через сутки после окончания — строку в базе
// (группы удалятся каскадом) и папку, если осталась. Счётчики проверок (api_usage) не трогаются.
func (jr *jobRunner) purgeEmpty() {
	before := time.Now().UTC().Add(-emptyKeep).Format("2006-01-02 15:04:05")
	total := 0
	for {
		rows, err := jr.s.db.Query("SELECT id FROM check_jobs WHERE finished_at < ? AND status='done' AND found=0 ORDER BY finished_at LIMIT 5000", before)
		if err != nil {
			log.Printf("cleanup: %v", err)
			return
		}
		var ids []any
		var marks []string
		for rows.Next() {
			var id int64
			if rows.Scan(&id) == nil {
				os.RemoveAll(jr.dir(id))
				ids = append(ids, id)
				marks = append(marks, "?")
			}
		}
		rows.Close()
		if len(ids) == 0 {
			break
		}
		if _, err := jr.s.db.Exec("DELETE FROM check_jobs WHERE id IN ("+strings.Join(marks, ",")+") AND found=0", ids...); err != nil {
			log.Printf("cleanup: %v", err)
			return
		}
		total += len(ids)
	}
	if total > 0 {
		log.Printf("cleanup: removed %d jobs with nothing found", total)
	}
}

func (jr *jobRunner) cleanup() {
	ctx, cancel := context.WithTimeout(context.Background(), time.Minute)
	defer cancel()
	rows, err := jr.s.db.QueryContext(ctx, "SELECT id FROM check_jobs WHERE status <> 'expired' AND created_at < ?",
		time.Now().UTC().Add(-jobKeep).Format("2006-01-02 15:04:05"))
	if err != nil {
		return
	}
	var ids []int64
	for rows.Next() {
		var id int64
		if rows.Scan(&id) == nil {
			ids = append(ids, id)
		}
	}
	rows.Close()

	// Списки завершённых заданий: обычно удаляются сразу, здесь — если сервис упал в этот момент
	// (смотрим только недавно законченные — их немного, проход быстрый).
	if rows, err := jr.s.db.QueryContext(ctx, "SELECT id FROM check_jobs WHERE finished_at > ? AND status IN ('done','failed')",
		time.Now().UTC().Add(-3*time.Hour).Format("2006-01-02 15:04:05")); err == nil {
		var done []int64
		for rows.Next() {
			var id int64
			if rows.Scan(&id) == nil {
				done = append(done, id)
			}
		}
		rows.Close()
		for _, id := range done {
			if _, busy := jr.running.Load(id); !busy {
				if _, err := os.Stat(filepath.Join(jr.dir(id), "input")); err == nil {
					jr.dropInputIfFinished(id)
				}
			}
		}
	}

	for _, id := range ids {
		if _, busy := jr.running.Load(id); busy {
			continue
		}
		os.RemoveAll(filepath.Join(jr.root, strconv.FormatInt(id, 10)))
		jr.s.db.ExecContext(ctx, "UPDATE check_jobs SET status='expired', updated_at=UTC_TIMESTAMP() WHERE id=?", id)
		jr.s.db.ExecContext(ctx, "DELETE FROM check_job_groups WHERE check_job_id=?", id)
	}
}

func workersCount() int { return min(max(runtime.NumCPU(), 1), 12) }
