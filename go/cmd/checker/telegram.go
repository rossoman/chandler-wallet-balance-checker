package main

import (
	"bufio"
	"bytes"
	"compress/gzip"
	"context"
	"encoding/csv"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log"
	"math"
	"mime/multipart"
	"net/http"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"time"
	"unicode/utf8"

	"github.com/go-sql-driver/mysql"

	"walletchecker/internal/btcaddr"
	"walletchecker/internal/ethaddr"
)

// ---------- уведомления в Telegram ----------
//
// Подписки (telegram_chats) ведёт Laravel: кабинет выдаёт код, бот по /start <код> привязывает чат.
// Go сразу после окончания проверки пишет подписанным чатам итог и прикладывает файл с найденными
// адресами; раз в час напоминает, что доступ заканчивается. Каждое задание рассылается один раз
// (check_jobs.notified_at), рассылка переживает перезапуск сервиса.

const (
	tgMaxDocument = 45 << 20       // больше — Telegram не примет файл (предел 50 МБ), даём ссылку
	tgJobWindow   = 24 * time.Hour // задания, закончившиеся раньше, уже не рассылаем
	tgExpiryAhead = 3 * 24 * time.Hour
)

type notifier struct {
	s      *server
	root   string // каталог заданий (как у jobRunner)
	api    string // https://api.telegram.org/bot<токен>
	client *http.Client
	wake   chan struct{}
	loc    *time.Location // CHECKER_DISPLAY_TZ: в этом поясе показываем время в сообщениях; nil — UTC
}

// newNotifier — nil, если токен не задан: тогда уведомления просто выключены.
func newNotifier(s *server, root, apiBase, token, tz string) *notifier {
	if token == "" {
		return nil
	}
	loc, err := time.LoadLocation(orDefault(tz, "UTC"))
	if err != nil {
		log.Printf("telegram: unknown time zone %q in CHECKER_DISPLAY_TZ, using UTC", tz)
		loc = time.UTC
	}
	n := &notifier{
		s: s, root: root, api: strings.TrimRight(apiBase, "/") + "/bot" + token,
		client: &http.Client{Timeout: 2 * time.Minute}, wake: make(chan struct{}, 1), loc: loc,
	}
	go n.loop()
	return n
}

// poke — проверка закончилась: разослать сейчас, не дожидаясь очередного круга.
func (n *notifier) poke() {
	if n == nil {
		return
	}
	select {
	case n.wake <- struct{}{}:
	default:
	}
}

func (n *notifier) loop() {
	tick := time.NewTicker(30 * time.Second)
	var lastExpiry time.Time
	for {
		started := time.Now()
		n.jobs()
		if time.Since(lastExpiry) >= time.Hour {
			n.expiry()
			lastExpiry = time.Now()
		}
		select {
		case <-n.wake:
		case <-tick.C:
		}
		// Проверки могут заканчиваться десятками в секунду — рассылаем не чаще раза в секунду, пачкой.
		if d := time.Second - time.Since(started); d > 0 {
			time.Sleep(d)
		}
	}
}

type tgJob struct {
	id, keyID              int64
	filename, status, errS string
	lines, valid, found    int64
	sat                    int64
	wei                    string
	foundSize              int64
	grouped                bool
	groupsFound            int       // групп, где что-то нашлось
	topGroups              []tgGroup // первые из них — для текста сообщения
}

type tgGroup struct {
	ext, comment string
	found, sat   int64
	wei          string
}

const (
	tgTopGroups  = 10
	tgCaptionMax = 1024 // подпись к файлу
	tgTextMax    = 4096 // сообщение
	tgLabelMax   = 60   // группа в тексте сообщения
)

func cutRunes(s string, n int) string {
	if utf8.RuneCountInString(s) <= n {
		return s
	}
	r := []rune(s)
	return string(r[:n-1]) + "…"
}

type tgChat struct {
	id, chatID int64
	notify     string
	locale     string // "en" | "ru"
}

func (n *notifier) jobs() {
	db := n.s.db
	rows, err := db.Query("SELECT id, api_key_id, filename, status, COALESCE(error,''), `lines`, valid, found, btc_sat, eth_wei, COALESCE(found_size,0), `groups` IS NOT NULL "+
		"FROM check_jobs WHERE notified_at IS NULL AND status IN ('done','failed') AND finished_at > ? ORDER BY id LIMIT 200",
		time.Now().UTC().Add(-tgJobWindow).Format("2006-01-02 15:04:05"))
	if err != nil {
		log.Printf("telegram: %v", err)
		return
	}
	var list []tgJob
	for rows.Next() {
		var j tgJob
		if rows.Scan(&j.id, &j.keyID, &j.filename, &j.status, &j.errS, &j.lines, &j.valid, &j.found, &j.sat, &j.wei, &j.foundSize, &j.grouped) == nil {
			list = append(list, j)
		}
	}
	rows.Close()

	for _, j := range list {
		// Забираем задание себе: второй круг (или второй экземпляр сервиса) его уже не тронет.
		res, err := db.Exec("UPDATE check_jobs SET notified_at=UTC_TIMESTAMP() WHERE id=? AND notified_at IS NULL", j.id)
		if err != nil {
			continue
		}
		if c, _ := res.RowsAffected(); c != 1 {
			continue
		}
		if j.grouped && j.status == "done" && j.found > 0 {
			n.loadTopGroups(&j)
		}
		var txt string // обычный .txt с найденными адресами — открывается на любом телефоне
		for _, c := range n.chats(j.keyID) {
			if c.notify != "all" && (j.status != "done" || j.found == 0) {
				continue
			}
			if txt == "" && j.status == "done" && j.found > 0 {
				txt = n.foundTxt(j)
			}
			var code int
			if txt != "-" && txt != "" {
				text := n.jobText(j, true, c.locale)
				if utf8.RuneCountInString(text) <= tgCaptionMax {
					code, err = n.sendDocument(c.chatID, txt, resultName(j.filename), text)
				} else { // подпись к файлу — до 1024 символов: длинный итог отдельным сообщением
					code, err = n.send("sendMessage", map[string]any{"chat_id": c.chatID, "text": cutRunes(text, tgTextMax), "disable_web_page_preview": true})
					if err == nil {
						code, err = n.sendDocument(c.chatID, txt, resultName(j.filename), tgText(c.locale).docCaption)
					}
				}
			} else {
				code, err = n.send("sendMessage", map[string]any{"chat_id": c.chatID, "text": cutRunes(n.jobText(j, false, c.locale), tgTextMax), "disable_web_page_preview": true})
			}
			n.handleSendError(c, code, err)
		}
		if txt != "-" && txt != "" {
			os.Remove(txt)
		}
	}
}

// foundTxt пишет рядом с результатом telegram.txt: «адрес<TAB>баланс BTC|ETH» по строке.
// "-" — не получилось или файл больше, чем примет Telegram (тогда — ссылка на кабинет).
func (n *notifier) foundTxt(j tgJob) string {
	dir := filepath.Join(n.root, strconv.FormatInt(j.id, 10))
	out := filepath.Join(dir, "telegram.txt")
	size, err := foundToTxt(filepath.Join(dir, "found.csv.gz"), out)
	if err != nil || size > tgMaxDocument {
		if err != nil {
			log.Printf("telegram: job %d: %v", j.id, err)
		}
		os.Remove(out)
		return "-"
	}
	return out
}

func foundToTxt(gzPath, out string) (int64, error) {
	f, err := os.Open(gzPath)
	if err != nil {
		return 0, err
	}
	defer f.Close()
	zr, err := gzip.NewReader(f)
	if err != nil {
		return 0, err
	}
	o, err := os.Create(out)
	if err != nil {
		return 0, err
	}
	w := bufio.NewWriterSize(o, 1<<20)
	cr := csv.NewReader(zr)
	cr.FieldsPerRecord = -1
	var size int64
	for first := true; ; first = false {
		rec, err := cr.Read()
		if err == io.EOF {
			break
		}
		if err != nil {
			o.Close()
			return 0, err
		}
		if first || len(rec) < 4 { // заголовок
			continue
		}
		unit := "BTC"
		if rec[1] == "ethereum" {
			unit = "ETH"
		}
		line := rec[0] + "\t" + trimZeros(rec[3]) + " " + unit
		if len(rec) >= 7 { // задание с группами
			if l := groupLabel(rec[5], rec[6]); l != "" {
				line += "\t" + l
			}
		}
		k, _ := w.WriteString(line + "\n")
		size += int64(k)
	}
	if err := w.Flush(); err != nil {
		o.Close()
		return 0, err
	}
	return size, o.Close()
}

func (n *notifier) loadTopGroups(j *tgJob) {
	db := n.s.db
	db.QueryRow("SELECT COUNT(*) FROM check_job_groups WHERE check_job_id=? AND found>0", j.id).Scan(&j.groupsFound)
	rows, err := db.Query("SELECT ext_id, COALESCE(comment,''), found, btc_sat, eth_wei FROM check_job_groups "+
		"WHERE check_job_id=? AND found>0 ORDER BY idx LIMIT ?", j.id, tgTopGroups)
	if err != nil {
		return
	}
	defer rows.Close()
	for rows.Next() {
		var g tgGroup
		if rows.Scan(&g.ext, &g.comment, &g.found, &g.sat, &g.wei) == nil {
			j.topGroups = append(j.topGroups, g)
		}
	}
}

func (n *notifier) chats(keyID int64) []tgChat {
	rows, err := n.s.db.Query("SELECT id, chat_id, notify, locale FROM telegram_chats WHERE api_key_id=? ORDER BY id", keyID)
	var noCol *mysql.MySQLError
	if errors.As(err, &noCol) && noCol.Number == 1054 { // Unknown column: миграция с locale ещё не прошла — все чаты считаем английскими
		rows, err = n.s.db.Query("SELECT id, chat_id, notify, 'en' FROM telegram_chats WHERE api_key_id=? ORDER BY id", keyID)
	}
	if err != nil {
		log.Printf("telegram: %v", err)
		return nil
	}
	defer rows.Close()
	var out []tgChat
	for rows.Next() {
		var c tgChat
		if rows.Scan(&c.id, &c.chatID, &c.notify, &c.locale) == nil {
			c.locale = tgLocale(c.locale)
			out = append(out, c)
		}
	}
	return out
}

// handleSendError: бота заблокировали или удалили из группы — подписка больше не нужна.
func (n *notifier) handleSendError(c tgChat, code int, err error) {
	if err == nil {
		return
	}
	log.Printf("telegram: chat %d: %v", c.chatID, err)
	if code == http.StatusForbidden || (code == http.StatusBadRequest && strings.Contains(err.Error(), "chat not found")) {
		n.s.db.Exec("DELETE FROM telegram_chats WHERE id=?", c.id)
	}
}

func (n *notifier) cabinetURL() string { return strings.TrimRight(n.s.cfg.appURL, "/") + "/cabinet" }

func (n *notifier) jobText(j tgJob, attached bool, locale string) string {
	t := tgText(locale)
	num := func(v int64) string { return groupDigits(v, t.thousands) }
	var b strings.Builder
	if j.status != "done" {
		fmt.Fprintf(&b, t.failed, j.filename, j.id)
		if j.errS != "" {
			b.WriteString(": " + jobErrorText(j.errS, locale))
		}
		fmt.Fprintf(&b, t.resend, n.cabinetURL())
		return b.String()
	}
	fmt.Fprintf(&b, t.done, j.filename, j.id)
	fmt.Fprintf(&b, t.counts, num(j.lines), num(j.valid))
	if j.found == 0 {
		b.WriteString(t.nothing)
		return b.String()
	}
	fmt.Fprintf(&b, t.found, num(j.found))
	if j.sat > 0 {
		fmt.Fprintf(&b, "BTC: %s\n", trimZeros(btcaddr.SatoshiToBTC(j.sat)))
	}
	if w, ok := ethaddr.ParseWei(j.wei); ok && w.String() != "0" {
		fmt.Fprintf(&b, "ETH: %s\n", trimZeros(w.ETH()))
	}
	if len(j.topGroups) > 0 {
		fmt.Fprintf(&b, t.groups, num(int64(j.groupsFound)))
		for _, g := range j.topGroups {
			b.WriteString("• " + cutRunes(groupLabel(g.ext, g.comment), tgLabelMax) + ": " + num(g.found))
			var sums []string
			if g.sat > 0 {
				sums = append(sums, trimZeros(btcaddr.SatoshiToBTC(g.sat))+" BTC")
			}
			if w, ok := ethaddr.ParseWei(g.wei); ok && w.String() != "0" {
				sums = append(sums, trimZeros(w.ETH())+" ETH")
			}
			if len(sums) > 0 {
				b.WriteString(" (" + strings.Join(sums, ", ") + ")")
			}
			b.WriteByte('\n')
		}
		if j.groupsFound > len(j.topGroups) {
			fmt.Fprintf(&b, t.more, num(int64(j.groupsFound-len(j.topGroups))))
		}
	}
	if attached {
		b.WriteString(t.attached)
	} else {
		fmt.Fprintf(&b, t.inCabinet, n.cabinetURL())
	}
	return b.String()
}

// expiryText — «доступ заканчивается»: дата в поясе CHECKER_DISPLAY_TZ с его обозначением.
func (n *notifier) expiryText(name string, exp, now time.Time, locale string) string {
	t := tgText(locale)
	loc := n.loc
	if loc == nil {
		loc = time.UTC
	}
	local := exp.In(loc)
	when := local.Format(t.timeLayout) + " " + zoneLabel(local, locale)
	return fmt.Sprintf(t.expiry, name, when, t.days(int(math.Ceil(exp.Sub(now).Hours()/24))), n.cabinetURL())
}

// expiry — напоминание за 3 дня до конца доступа (после продления — снова, к новой дате).
func (n *notifier) expiry() {
	db := n.s.db
	const cond = "active=1 AND expires_at > UTC_TIMESTAMP() AND expires_at <= ? " +
		"AND (expiry_notified_at IS NULL OR expiry_notified_at < DATE_SUB(expires_at, INTERVAL 3 DAY))"
	ahead := time.Now().UTC().Add(tgExpiryAhead).Format("2006-01-02 15:04:05")
	rows, err := db.Query("SELECT id, name, expires_at FROM api_keys WHERE "+cond+
		" AND EXISTS (SELECT 1 FROM telegram_chats c WHERE c.api_key_id=api_keys.id)", ahead)
	if err != nil {
		log.Printf("telegram: %v", err)
		return
	}
	type key struct {
		id   int64
		name string
		exp  time.Time
	}
	var keys []key
	for rows.Next() {
		var k key
		if rows.Scan(&k.id, &k.name, &k.exp) == nil {
			keys = append(keys, k)
		}
	}
	rows.Close()
	for _, k := range keys {
		res, err := db.Exec("UPDATE api_keys SET expiry_notified_at=UTC_TIMESTAMP() WHERE id=? AND "+cond, k.id, ahead)
		if err != nil {
			continue
		}
		if c, _ := res.RowsAffected(); c != 1 {
			continue
		}
		now := time.Now()
		for _, c := range n.chats(k.id) {
			text := n.expiryText(k.name, k.exp, now, c.locale)
			code, err := n.send("sendMessage", map[string]any{"chat_id": c.chatID, "text": text, "disable_web_page_preview": true})
			n.handleSendError(c, code, err)
		}
	}
}

// ---------- Bot API ----------

type tgResponse struct {
	OK          bool   `json:"ok"`
	Description string `json:"description"`
	Parameters  struct {
		RetryAfter int `json:"retry_after"`
	} `json:"parameters"`
}

// send — вызов Bot API с повтором при сбое сети, 5xx и 429 (до 3 попыток).
func (n *notifier) send(method string, params map[string]any) (int, error) {
	body, _ := json.Marshal(params)
	return n.do(method, func() (io.Reader, string, error) { return bytes.NewReader(body), "application/json", nil })
}

func (n *notifier) sendDocument(chatID int64, path, name, caption string) (int, error) {
	return n.do("sendDocument", func() (io.Reader, string, error) {
		f, err := os.Open(path)
		if err != nil {
			return nil, "", err
		}
		pr, pw := io.Pipe()
		mw := multipart.NewWriter(pw)
		go func() {
			defer f.Close()
			mw.WriteField("chat_id", strconv.FormatInt(chatID, 10))
			mw.WriteField("caption", caption)
			part, err := mw.CreateFormFile("document", name)
			if err == nil {
				_, err = io.Copy(part, f)
			}
			if err == nil {
				err = mw.Close()
			}
			pw.CloseWithError(err)
		}()
		return pr, mw.FormDataContentType(), nil
	})
}

func (n *notifier) do(method string, body func() (io.Reader, string, error)) (int, error) {
	var lastErr error
	code := 0
	for attempt := 0; attempt < 3; attempt++ {
		r, ctype, err := body()
		if err != nil {
			return 0, err
		}
		ctx, cancel := context.WithTimeout(context.Background(), 2*time.Minute)
		req, _ := http.NewRequestWithContext(ctx, http.MethodPost, n.api+"/"+method, r)
		req.Header.Set("Content-Type", ctype)
		resp, err := n.client.Do(req)
		if err != nil {
			cancel()
			if c, ok := r.(io.Closer); ok {
				c.Close()
			}
			lastErr = err
			time.Sleep(time.Duration(attempt+1) * 2 * time.Second)
			continue
		}
		var tr tgResponse
		json.NewDecoder(io.LimitReader(resp.Body, 1<<20)).Decode(&tr)
		resp.Body.Close()
		cancel()
		code = resp.StatusCode
		if tr.OK {
			return code, nil
		}
		lastErr = fmt.Errorf("%s: %d %s", method, code, tr.Description)
		switch {
		case code == http.StatusTooManyRequests:
			time.Sleep(time.Duration(min(max(tr.Parameters.RetryAfter, 1), 60)) * time.Second)
		case code >= 500:
			time.Sleep(time.Duration(attempt+1) * 2 * time.Second)
		default:
			return code, lastErr // 400/403 — повтор не поможет
		}
	}
	return code, lastErr
}

// ---------- тексты: en | ru (telegram_chats.locale) ----------

type tgTexts struct {
	failed, resend        string // задание прервалось
	done, counts, nothing string
	found, groups, more   string
	attached, inCabinet   string
	docCaption            string
	expiry                string // имя доступа, дата, «N дней», ссылка
	timeLayout            string
	thousands             byte
	days                  func(int) string
}

var tgTextsEN = tgTexts{
	failed:     "Check \"%s\" (#%d) failed",
	resend:     "\nPlease submit the list again. Dashboard: %s",
	done:       "Check \"%s\" (#%d) is complete\n",
	counts:     "Lines: %s · addresses: %s\n",
	nothing:    "No addresses with a balance were found.",
	found:      "With a balance: %s\n",
	groups:     "Groups with matches: %s\n",
	more:       "…and %s more\n",
	attached:   "The addresses are in the attached file.",
	inCabinet:  "The address list is in your dashboard: %s",
	docCaption: "Addresses with a balance",
	expiry:     "Access \"%s\" expires on %s — %s left. To renew it, get in touch with us.\nDashboard: %s",
	timeLayout: "Jan 2, 2006 15:04",
	thousands:  ',',
	days:       daysEN,
}

var tgTextsRU = tgTexts{
	failed:     "Проверка «%s» (№%d) прервалась",
	resend:     "\nОтправьте список ещё раз. Кабинет: %s",
	done:       "Проверка «%s» (№%d) готова\n",
	counts:     "Строк: %s · адресов: %s\n",
	nothing:    "Адресов с балансом не нашлось.",
	found:      "С балансом: %s\n",
	groups:     "Групп с находками: %s\n",
	more:       "…и ещё %s\n",
	attached:   "Адреса — в файле.",
	inCabinet:  "Список адресов — в кабинете: %s",
	docCaption: "Адреса с балансом",
	expiry:     "Доступ «%s» заканчивается %s — осталось %s. Чтобы продлить, свяжитесь с нами.\nКабинет: %s",
	timeLayout: "02.01.2006 15:04",
	thousands:  ' ',
	days:       daysRU,
}

// tgLocale: всё, кроме "ru", — английский.
func tgLocale(l string) string {
	if strings.EqualFold(strings.TrimSpace(l), "ru") {
		return "ru"
	}
	return "en"
}

func tgText(locale string) *tgTexts {
	if tgLocale(locale) == "ru" {
		return &tgTextsRU
	}
	return &tgTextsEN
}

// Причины из check_jobs.error, которые пишет сам Go: в базе они на английском (в старых заданиях —
// на русском), в сообщении — на языке чата. prefix — у причины есть хвост с подробностями.
var jobErrors = []struct {
	en, ru string
	prefix bool
}{
	{"The file upload was interrupted.", "загрузка файла прервалась", false},
	{"The list upload did not complete.", "загрузка списка прервалась", false},
	{"The list upload was interrupted.", "приём списка прервался", false},
	{"The list is larger than the allowed size.", "список больше допустимого размера", false},
	{"The input file is missing: ", "нет входного файла: ", true},
	{"The file could not be read (corrupted gzip?): ", "не удалось прочитать файл (gzip повреждён?): ", true},
}

func jobErrorText(e, locale string) string {
	ru := tgLocale(locale) == "ru"
	for _, m := range jobErrors {
		from, to := m.ru, m.en
		if ru {
			from, to = m.en, m.ru
		}
		if e == from {
			return to
		}
		if m.prefix && strings.HasPrefix(e, from) {
			return to + e[len(from):]
		}
	}
	return e
}

// zoneLabel: обозначение пояса рядом со временем — «UTC», «MSK», «UTC+5:30»; по-русски Москва — «МСК».
func zoneLabel(t time.Time, locale string) string {
	name, off := t.Zone()
	if tgLocale(locale) == "ru" && t.Location().String() == "Europe/Moscow" {
		return "МСК"
	}
	if off == 0 {
		return "UTC"
	}
	if name != "" && name[0] != '+' && name[0] != '-' {
		return name
	}
	sign := "+"
	if off < 0 {
		sign, off = "−", -off
	}
	label := "UTC" + sign + strconv.Itoa(off/3600)
	if m := off % 3600 / 60; m != 0 {
		label += fmt.Sprintf(":%02d", m)
	}
	return label
}

// ---------- форматирование ----------

// groupLabel: «office (hash)», «office», «hash» или пусто.
func groupLabel(ext, comment string) string {
	ext, comment = cleanText(ext), cleanText(comment)
	switch {
	case comment != "" && ext != "":
		return comment + " (" + ext + ")"
	case comment != "":
		return comment
	}
	return ext
}

// resultName: addresses.txt → addresses-with-balance.txt.
func resultName(filename string) string {
	base := filepath.Base(filename)
	for _, ext := range []string{".gz", ".txt", ".csv", ".tsv"} {
		base = strings.TrimSuffix(base, ext)
	}
	if base == "" || base == "." {
		base = "result"
	}
	return base + "-with-balance.txt"
}

// groupDigits: 1024000 → «1 024 000» (sep ' ') или «1,024,000» (sep ',').
func groupDigits(v int64, sep byte) string {
	s := strconv.FormatInt(v, 10)
	neg := strings.HasPrefix(s, "-")
	s = strings.TrimPrefix(s, "-")
	var b strings.Builder
	for i, c := range s {
		if i > 0 && (len(s)-i)%3 == 0 {
			b.WriteByte(sep)
		}
		b.WriteRune(c)
	}
	if neg {
		return "-" + b.String()
	}
	return b.String()
}

// trimZeros: 2.50000000 → 2.5, 3.00 → 3.
func trimZeros(s string) string {
	if !strings.Contains(s, ".") {
		return s
	}
	s = strings.TrimRight(s, "0")
	return strings.TrimSuffix(s, ".")
}

func daysEN(n int) string {
	n = max(n, 1)
	if n == 1 {
		return "1 day"
	}
	return strconv.Itoa(n) + " days"
}

func daysRU(n int) string {
	n = max(n, 1)
	m10, m100 := n%10, n%100
	switch {
	case m10 == 1 && m100 != 11:
		return strconv.Itoa(n) + " день"
	case m10 >= 2 && m10 <= 4 && (m100 < 12 || m100 > 14):
		return strconv.Itoa(n) + " дня"
	}
	return strconv.Itoa(n) + " дней"
}
