package main

import (
	"bufio"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log"
	"mime"
	"net/http"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"time"
	"unicode"
)

// ---------- приём адресов без ожидания ответа ----------
//
// POST /api/v1/batches — клиент отдаёт список адресов (JSON или текст, по адресу в строке,
// можно .gz) и сразу получает номер задания. Тело пишется прямо в storage/app/jobs/<id>/input,
// проверка идёт уже во время приёма (тем же jobRunner, что и для файлов из кабинета).
// Результат — как у файла: GET /api/v1/jobs/{id} и /result (Laravel).

// batchSink — входной файл задания; задание создаётся при первом адресе, чтобы пустой запрос не оставлял следов.
type batchSink struct {
	jr      *jobRunner
	keyID   int64
	trial   bool
	name    string
	id      int64
	f       *os.File
	w       *bufio.Writer
	written int64
	n       int64 // адресов (для JSON)

	// {"groups": [...]}: строка входного файла — «адрес<TAB>номер группы». Сами группы — в файле groups
	// рядом со списком («id<TAB>comment<TAB>адресов», строка на группу по порядку): в памяти не держатся,
	// в базу (check_job_groups) попадут только группы, где что-то нашлось.
	grouped bool
	ngroups int   // групп всего
	gn      int64 // адресов в текущей группе
	gw      *bufio.Writer
	gf      *os.File
	gpre    []byte // группы до первого адреса (пустые): задания и папки ещё нет
}

const (
	maxGroups       = 100_000_000
	maxGroupID      = 191
	maxGroupComment = 1000
)

func (b *batchSink) ensure() error {
	if b.f != nil {
		return nil
	}
	if b.trial {
		// Проверка и создание под одним замком: иначе одновременные запросы проскочили бы лимит.
		b.jr.trialMu.Lock()
		defer b.jr.trialMu.Unlock()
		var active int
		b.jr.s.db.QueryRow("SELECT COUNT(*) FROM check_jobs WHERE api_key_id=? AND status IN ('uploading','processing')", b.keyID).Scan(&active)
		if active >= trialActiveJobs {
			return errTrialLimit
		}
	}
	var groups any // NULL — задание без групп; 0 — группы будут, число запишем в конце приёма
	if b.grouped {
		groups = 0
	}
	res, err := b.jr.s.db.Exec("INSERT INTO check_jobs (api_key_id, filename, `groups`, size, uploaded, status, created_at, updated_at) "+
		"VALUES (?, ?, ?, 0, 0, 'uploading', UTC_TIMESTAMP(), UTC_TIMESTAMP())", b.keyID, b.name, groups)
	if err != nil {
		return err
	}
	if b.id, err = res.LastInsertId(); err != nil {
		return err
	}
	dir := b.jr.dir(b.id)
	if err := os.MkdirAll(dir, 0o775); err != nil {
		return err
	}
	if b.f, err = os.OpenFile(filepath.Join(dir, "input"), os.O_CREATE|os.O_WRONLY|os.O_TRUNC, 0o664); err != nil {
		return err
	}
	b.w = bufio.NewWriterSize(b.f, 1<<20)
	if b.grouped {
		if b.gf, err = os.OpenFile(filepath.Join(dir, "groups"), os.O_CREATE|os.O_WRONLY|os.O_TRUNC, 0o664); err != nil {
			return err
		}
		b.gw = bufio.NewWriterSize(b.gf, 256<<10)
		b.gw.Write(b.gpre)
		b.gpre = nil
	}
	b.jr.enqueue(b.id) // проверка начинается сразу и читает файл по мере записи
	return nil
}

func (b *batchSink) Write(p []byte) (int, error) {
	if err := b.ensure(); err != nil {
		return 0, err
	}
	n, err := b.w.Write(p)
	b.written += int64(n)
	return n, err
}

// address пишет адрес во входной файл; group — номер группы или -1.
func (b *batchSink) address(a string, group int) error {
	a = strings.TrimSpace(a)
	if strings.ContainsAny(a, "\r\n") {
		return nil
	}
	if i := strings.IndexAny(a, "\t,; "); i >= 0 {
		a = a[:i] // как при проверке файла: адрес — до первого разделителя
	}
	if a == "" {
		return nil
	}
	b.n++
	line := a + "\n"
	if group >= 0 {
		line = a + "\t" + strconv.Itoa(group) + "\n"
		b.gn++
	}
	_, err := b.Write([]byte(line))
	return err
}

// groupDone записывает закрытую группу (id и comment могут прийти и после адресов).
func (b *batchSink) groupDone(ext, comment string) error {
	line := ext + "\t" + comment + "\t" + strconv.FormatInt(b.gn, 10) + "\n"
	b.ngroups++
	b.gn = 0
	if b.gw == nil {
		if len(b.gpre) > 1<<20 {
			return errBadGroups // мегабайт пустых групп подряд — не список адресов
		}
		b.gpre = append(b.gpre, line...)
		return nil
	}
	_, err := b.gw.WriteString(line)
	return err
}

// finish закрывает входной файл. ok=false — приём оборвался: задание помечается ошибкой.
func (b *batchSink) finish(ok bool, reason string) error {
	if b.f == nil {
		return nil
	}
	err := b.w.Flush()
	if cerr := b.f.Close(); err == nil {
		err = cerr
	}
	if b.gf != nil {
		if ferr := b.gw.Flush(); err == nil {
			err = ferr
		}
		if cerr := b.gf.Close(); err == nil {
			err = cerr
		}
	}
	if err == nil && ok && b.grouped {
		// До маркера input.done: проверка читает файл groups только после него.
		_, err = b.jr.s.db.Exec("UPDATE check_jobs SET `groups`=? WHERE id=?", b.ngroups, b.id)
	}
	if err != nil {
		ok, reason = false, err.Error()
	}
	db := b.jr.s.db
	if ok {
		db.Exec("UPDATE check_jobs SET size=?, uploaded=?, updated_at=UTC_TIMESTAMP() WHERE id=?", b.written, b.written, b.id)
	} else {
		db.Exec("UPDATE check_jobs SET status='failed', error=?, size=?, uploaded=?, finished_at=UTC_TIMESTAMP(), updated_at=UTC_TIMESTAMP() "+
			"WHERE id=? AND status IN ('uploading','processing')", truncate(reason, 250), b.written, b.written, b.id)
	}
	// Маркер окончания: проверка дочитает остаток и закончит (или прервётся — статус уже failed).
	return os.WriteFile(filepath.Join(b.jr.dir(b.id), "input.done"), nil, 0o664)
}

// readJSONAddresses — {"addresses": [...]}, {"groups": [{"id", "comment", "addresses": [...]}, ...]} или просто [...];
// разбор потоковый, без загрузки всего тела в память. Порядок ключей внутри группы любой.
func readJSONAddresses(r io.Reader, sink *batchSink) error {
	dec := json.NewDecoder(r)
	dec.UseNumber()
	tok, err := dec.Token()
	if err != nil {
		return errBadBody
	}
	switch tok {
	case json.Delim('['):
		return readAddressArray(dec, sink, -1, false)
	case json.Delim('{'):
		for dec.More() {
			k, err := dec.Token()
			if err != nil {
				return errBadBody
			}
			switch k {
			case "addresses":
				if err := readAddressArray(dec, sink, -1, true); err != nil {
					return err
				}
			case "groups":
				if sink.f != nil && !sink.grouped {
					return errGroupsFirst // задание уже создано без групп
				}
				sink.grouped = true
				if err := readGroups(dec, sink); err != nil {
					return err
				}
			default:
				var skip json.RawMessage
				if err := dec.Decode(&skip); err != nil {
					return errBadBody
				}
			}
		}
		return nil
	}
	return errBadBody
}

// readAddressArray: open=true — открывающая «[» ещё не прочитана.
func readAddressArray(dec *json.Decoder, sink *batchSink, group int, open bool) error {
	if open {
		if t, err := dec.Token(); err != nil || t != json.Delim('[') {
			return errBadBody
		}
	}
	for dec.More() {
		var a string
		if err := dec.Decode(&a); err != nil {
			return errBadBody
		}
		if err := sink.address(a, group); err != nil {
			return err
		}
	}
	if _, err := dec.Token(); err != nil {
		return errBadBody
	}
	return nil
}

func readGroups(dec *json.Decoder, sink *batchSink) error {
	if t, err := dec.Token(); err != nil || t != json.Delim('[') {
		return errBadGroups
	}
	for dec.More() {
		if t, err := dec.Token(); err != nil || t != json.Delim('{') {
			return errBadGroups
		}
		if sink.ngroups >= maxGroups {
			return errTooManyGroups
		}
		idx := sink.ngroups
		var ext, comment string
		for dec.More() {
			k, err := dec.Token()
			if err != nil {
				return errBadGroups
			}
			switch k {
			case "addresses":
				if err := readAddressArray(dec, sink, idx, true); err != nil {
					return err
				}
			case "id", "comment":
				v, err := dec.Token()
				if err != nil {
					return errBadGroups
				}
				var s string
				switch v := v.(type) {
				case string:
					s = v
				case json.Number:
					s = v.String()
				case nil:
				default:
					return errBadGroups // объект или массив вместо строки
				}
				s = cleanText(s)
				// Обрезка по байтам может разрезать букву — хвост убираем, иначе MySQL не примет строку.
				if k == "id" {
					ext = strings.ToValidUTF8(truncate(s, maxGroupID), "")
				} else {
					comment = strings.ToValidUTF8(truncate(s, maxGroupComment), "")
				}
			default:
				var skip json.RawMessage
				if err := dec.Decode(&skip); err != nil {
					return errBadGroups
				}
			}
		}
		if _, err := dec.Token(); err != nil { // «}»
			return errBadGroups
		}
		if err := sink.groupDone(ext, comment); err != nil {
			return err
		}
	}
	if _, err := dec.Token(); err != nil { // «]»
		return errBadGroups
	}
	return nil
}

// cleanText: переводы строк и табуляции — в пробелы (строка результата остаётся одной строкой).
func cleanText(s string) string {
	return strings.TrimSpace(strings.Map(func(r rune) rune {
		if unicode.IsControl(r) {
			return ' '
		}
		return r
	}, s))
}

var (
	errBadBody       = errors.New(`Expected {"addresses": [...]}, {"groups": [...]}, a JSON array, or plain text with one address per line.`)
	errBadGroups     = errors.New(`Expected "groups": [{"id": "...", "comment": "...", "addresses": ["...", ...]}, ...].`)
	errGroupsFirst   = errors.New(`Send "groups" before "addresses" (or only "groups").`)
	errTooManyGroups = fmt.Errorf("Too many groups: at most %d per request.", maxGroups)
	errTrialLimit    = fmt.Errorf("Trial access allows at most %d checks at a time. Wait for the running ones to finish.", trialActiveJobs)
)

// deadlineReader продлевает срок чтения тела, пока данные идут: большой список может приниматься долго.
type deadlineReader struct {
	r  io.Reader
	rc *http.ResponseController
}

func (d deadlineReader) Read(p []byte) (int, error) {
	d.rc.SetReadDeadline(time.Now().Add(2 * time.Minute))
	return d.r.Read(p)
}

// ioErrReader запоминает первую ошибку чтения (кроме EOF): JSON-разбор любую ошибку выдаёт как «не тот формат»,
// а обрыв или таймаут приёма — не ошибка формата.
type ioErrReader struct {
	r   io.Reader
	err error
}

func (e *ioErrReader) Read(p []byte) (int, error) {
	n, err := e.r.Read(p)
	if err != nil && err != io.EOF && e.err == nil {
		e.err = err
	}
	return n, err
}

// bodyErr: ошибка чтения тела важнее ошибки разбора — разбор лишь споткнулся о недочитанное тело.
func bodyErr(parseErr error, rd *ioErrReader) error {
	if rd.err != nil {
		return rd.err
	}
	return parseErr
}

func batchName(q string) string {
	q = strings.Map(func(r rune) rune {
		if unicode.IsControl(r) || r == '/' || r == '\\' {
			return -1
		}
		return r
	}, filepath.Base(strings.TrimSpace(q)))
	if q == "" || q == "." {
		return "batch.txt"
	}
	if len(q) > 200 {
		q = q[:200]
	}
	return q
}

// handleBatchSubmit — POST /api/v1/batches (только с ключом; ключ проверил limited).
func (jr *jobRunner) handleBatchSubmit(w http.ResponseWriter, r *http.Request) {
	keyID := keyIDFrom(r)
	if keyID <= 0 {
		w.Header().Set("WWW-Authenticate", "Bearer")
		writeJSON(w, http.StatusUnauthorized, map[string]string{"message": "API key required."})
		return
	}
	rc := http.NewResponseController(w)
	body := &ioErrReader{r: deadlineReader{http.MaxBytesReader(w, r.Body, jr.s.cfg.jobMaxBytes), rc}}
	k, _ := jr.s.keys.checkID(keyID, time.Now())
	sink := &batchSink{jr: jr, keyID: keyID, trial: k.trial, name: batchName(r.URL.Query().Get("name"))}

	mt, _, _ := mime.ParseMediaType(r.Header.Get("Content-Type"))
	var err error
	if mt == "application/json" {
		err = bodyErr(readJSONAddresses(body, sink), body)
	} else {
		_, err = io.Copy(sink, body) // текст или .gz — как файл из кабинета
	}
	// Общий WriteTimeout (10 с) отсчитан от начала запроса и за время приёма истёк: без продления
	// ни 202, ни ошибка не уйдут — соединение закроется молча, а nginx ответит клиенту 502.
	rc.SetWriteDeadline(time.Now().Add(30 * time.Second))

	var tooBig *http.MaxBytesError
	switch {
	case errors.Is(err, errTrialLimit):
		writeJSON(w, http.StatusTooManyRequests, map[string]string{"message": err.Error()})
		return
	case errors.As(err, &tooBig):
		sink.finish(false, "The list is larger than the allowed size.")
		validationError(w, "addresses", fmt.Sprintf("The body must not be larger than %d bytes.", jr.s.cfg.jobMaxBytes))
		return
	case errors.Is(err, errBadBody), errors.Is(err, errBadGroups), errors.Is(err, errGroupsFirst), errors.Is(err, errTooManyGroups):
		sink.finish(false, err.Error())
		field := "addresses"
		if !errors.Is(err, errBadBody) {
			field = "groups"
		}
		validationError(w, field, err.Error())
		return
	case err != nil:
		sink.finish(false, "The list upload was interrupted.")
		log.Printf("batch: %v", err)
		writeJSON(w, http.StatusBadRequest, map[string]string{"message": "Body read failed."})
		return
	case sink.f == nil:
		validationError(w, "addresses", "The addresses field is required.")
		return
	}
	if err := sink.finish(true, ""); err != nil {
		serverError(w, err)
		return
	}

	base := strings.TrimRight(jr.s.cfg.appURL, "/") + "/api/v1/jobs/" + strconv.FormatInt(sink.id, 10)
	resp := map[string]any{
		"id": sink.id, "status": "processing", "bytes": sink.written,
		"status_url": base, "result_url": base + "/result",
	}
	if mt == "application/json" {
		resp["addresses"] = sink.n
	}
	if sink.grouped {
		resp["groups"] = sink.ngroups
		resp["groups_url"] = base + "/groups"
	}
	writeJSON(w, http.StatusAccepted, resp)
}

const trialActiveJobs = 3 // как JobController::ACTIVE_LIMIT в Laravel

func (jr *jobRunner) dir(id int64) string { return filepath.Join(jr.root, strconv.FormatInt(id, 10)) }
