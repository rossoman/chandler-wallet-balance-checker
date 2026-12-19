// checker — API проверки кошельков Bitcoin и Ethereum.
//
//	checker [-env …] [-data …]                 — HTTP-сервер: база целиком в памяти, из файлов <data>/<сеть>.idx
//	checker build -network … -in дамп [-as-of] — собрать индекс из дампа (TSV/gz) и положить в <data>
//
// MySQL используется только для API-ключей, расхода и журнала проверок; база адресов в нём не хранится.
package main

import (
	"bufio"
	"cmp"
	"context"
	"database/sql"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"log"
	"net"
	"net/http"
	"os"
	"os/signal"
	"runtime"
	"runtime/debug"
	"slices"
	"strconv"
	"strings"
	"sync"
	"sync/atomic"
	"syscall"
	"time"

	"walletchecker/internal/btcaddr"
	"walletchecker/internal/ethaddr"
	"walletchecker/internal/walletindex"

	"github.com/go-sql-driver/mysql"
)

type config struct {
	dsn         string
	listen      string
	dataDir     string
	rateLimit   int
	batchMax    int
	batchMaxKey int
	logLookups  bool
	appURL      string // для ссылок в ответах (APP_URL Laravel)
	jobMaxBytes int64  // предел размера списка/файла (CHECKER_JOB_MAX_BYTES)
}

const defaultEnv = "/var/www/wallet-checker/shared/.env"

// dataDirFor: каталог индексов по умолчанию — storage/app/data рядом с .env (его же читает Laravel).
func dataDirFor(envPath string) string { return dirOf(envPath) + "/storage/app/data" }

func main() {
	if len(os.Args) > 1 && os.Args[1] == "build" {
		os.Exit(runBuild(os.Args[2:]))
	}

	envPath := flag.String("env", defaultEnv, "Laravel .env (DB_*, CHECKER_*)")
	listen := flag.String("listen", "127.0.0.1:8096", "HTTP listen address")
	dataFlag := flag.String("data", "", "index directory (*.idx); defaults to storage/app/data next to .env")
	flag.Parse()

	env, err := readEnv(*envPath)
	if err != nil {
		log.Fatalf("reading %s: %v", *envPath, err)
	}

	cfg := config{
		listen:      *listen,
		dataDir:     *dataFlag,
		rateLimit:   atoi(env["CHECKER_API_RATE_LIMIT"], 120),
		batchMax:    atoi(env["CHECKER_BATCH_MAX"], 100),
		batchMaxKey: atoi(env["CHECKER_BATCH_MAX_KEY"], 1000),
		logLookups:  env["CHECKER_LOG_LOOKUPS"] != "false",
		appURL:      orDefault(env["APP_URL"], "http://127.0.0.1:8095"),
		jobMaxBytes: int64(atoi(env["CHECKER_JOB_MAX_BYTES"], 20<<30)),
	}
	if cfg.dataDir == "" {
		cfg.dataDir = dataDirFor(*envPath)
	}

	mc := mysql.NewConfig()
	mc.User = env["DB_USERNAME"]
	mc.Passwd = env["DB_PASSWORD"]
	mc.Net = "tcp"
	mc.Addr = env["DB_HOST"] + ":" + orDefault(env["DB_PORT"], "3306")
	mc.DBName = env["DB_DATABASE"]
	mc.InterpolateParams = false
	mc.ParseTime = true // даты Laravel хранит в UTC
	mc.Loc = time.UTC
	cfg.dsn = mc.FormatDSN()

	db, err := sql.Open("mysql", cfg.dsn)
	if err != nil {
		log.Fatal(err)
	}
	db.SetMaxOpenConns(128)
	db.SetMaxIdleConns(128)
	db.SetConnMaxLifetime(30 * time.Minute)
	if err := db.Ping(); err != nil {
		log.Fatalf("MySQL: %v", err)
	}

	s := &server{
		cfg:     cfg,
		db:      db,
		limiter: newLimiter(cfg.rateLimit, time.Minute),
		logs:    make(chan lookupRow, 500_000),
		keys:    &keyStore{},
		usage:   newUsageStore(),
		stopUse: make(chan struct{}),
	}
	if err := s.keys.load(context.Background(), db); err != nil {
		log.Printf("keys: initial load failed: %v — requests with an API key will be rejected until the keys load", err)
	}
	go s.keys.refreshLoop(db)
	s.useWG.Add(1)
	go s.usage.flushLoop(db, s.stopUse, &s.useWG)
	if cfg.logLookups {
		// Один писатель упирается в ~30–40 тыс. строк/с; при 100 тыс. req/s нужно несколько.
		for i := 0; i < logWriters; i++ {
			s.logWG.Add(1)
			go s.lookupWriter()
		}
	}

	mux := http.NewServeMux()
	go s.loadLoop("bitcoin")
	go s.loadLoop("ethereum")

	notify := newNotifier(s, jobsRoot(s), orDefault(env["TELEGRAM_API"], "https://api.telegram.org"), env["TELEGRAM_BOT_TOKEN"], env["CHECKER_DISPLAY_TZ"])
	jobs := newJobRunner(s, atoi(env["CHECKER_JOB_WORKERS"], 2), notify)
	mux.HandleFunc("POST /internal/jobs/{id}/start", jobs.handleStart)
	mux.HandleFunc("POST /api/v1/batches", s.limited(jobs.handleBatchSubmit))

	mux.HandleFunc("GET /up", func(w http.ResponseWriter, r *http.Request) { w.Write([]byte("ok")) })
	mux.HandleFunc("GET /status", s.handleStatus)
	mux.HandleFunc("GET /api/v1/check/{address}", s.limited(s.handleGet))
	mux.HandleFunc("POST /api/v1/check", s.limited(s.handlePost))
	mux.HandleFunc("POST /api/v1/check/batch", s.limited(s.handleBatch))

	srv := &http.Server{
		Addr:              cfg.listen,
		Handler:           mux,
		ReadHeaderTimeout: 5 * time.Second,
		ReadTimeout:       10 * time.Second,
		WriteTimeout:      10 * time.Second,
		IdleTimeout:       120 * time.Second,
		MaxHeaderBytes:    16 << 10,
	}

	go func() {
		log.Printf("checker listening on %s (rate limit %d/min, lookup log=%v)", cfg.listen, cfg.rateLimit, cfg.logLookups)
		if err := srv.ListenAndServe(); err != nil && !errors.Is(err, http.ErrServerClosed) {
			log.Fatal(err)
		}
	}()

	stop := make(chan os.Signal, 1)
	signal.Notify(stop, syscall.SIGINT, syscall.SIGTERM)
	<-stop
	ctx, cancel := context.WithTimeout(context.Background(), 10*time.Second)
	defer cancel()
	srv.Shutdown(ctx)
	close(s.logs)
	s.logWG.Wait() // дописываем журнал перед выходом
	close(s.stopUse)
	s.useWG.Wait() // и расход по ключам
}

// ---------- обработчики ----------

type server struct {
	cfg     config
	db      *sql.DB
	limiter *limiter
	logs    chan lookupRow
	logWG   sync.WaitGroup
	dropped atomic.Int64

	keys    *keyStore
	usage   *usageStore
	stopUse chan struct{}
	useWG   sync.WaitGroup

	index   atomic.Pointer[walletindex.Index] // nil — индекс сети ещё не загружен: отвечаем 503, а не «баланс 0»
	loading atomic.Bool

	ethIndex   atomic.Pointer[walletindex.EthIndex]
	ethLoading atomic.Bool
}

// result — ответ по одному адресу. Формат JSON зависит от сети:
//
//	bitcoin:  balance — целое (сатоши), balance_btc — строка
//	ethereum: balance — строка (wei, не помещается в число JS), balance_eth — строка
//	невалидный адрес: network/type/balance… = null (как в Laravel API)
type result struct {
	Address string
	Valid   bool
	Network string // "", "bitcoin", "ethereum"
	Type    string
	Found   bool
	Sat     int64       // bitcoin
	Wei     ethaddr.Wei // ethereum
	AsOf    *string
}

func (r result) MarshalJSON() ([]byte, error) {
	switch r.Network {
	case "bitcoin":
		return json.Marshal(struct {
			Address    string  `json:"address"`
			Valid      bool    `json:"valid"`
			Network    string  `json:"network"`
			Type       string  `json:"type"`
			Found      bool    `json:"found"`
			Balance    int64   `json:"balance"`
			BalanceBTC string  `json:"balance_btc"`
			AsOf       *string `json:"as_of"`
		}{r.Address, true, r.Network, r.Type, r.Found, r.Sat, btcaddr.SatoshiToBTC(r.Sat), r.AsOf})
	case "ethereum":
		return json.Marshal(struct {
			Address    string  `json:"address"`
			Valid      bool    `json:"valid"`
			Network    string  `json:"network"`
			Type       string  `json:"type"`
			Found      bool    `json:"found"`
			Balance    string  `json:"balance"`
			BalanceETH string  `json:"balance_eth"`
			AsOf       *string `json:"as_of"`
		}{r.Address, true, r.Network, r.Type, r.Found, r.Wei.String(), r.Wei.ETH(), r.AsOf})
	}
	return json.Marshal(struct {
		Address    string  `json:"address"`
		Valid      bool    `json:"valid"`
		Network    *string `json:"network"`
		Type       *string `json:"type"`
		Found      bool    `json:"found"`
		Balance    *int64  `json:"balance"`
		BalanceBTC *string `json:"balance_btc"`
		AsOf       *string `json:"as_of"`
	}{Address: r.Address})
}

// balanceValue — баланс для записи в журнал (DECIMAL(39,0)).
func (r result) balanceValue() any {
	if r.Network == "ethereum" {
		return r.Wei.String()
	}
	return r.Sat
}

func (s *server) handleGet(w http.ResponseWriter, r *http.Request) {
	addr := r.PathValue("address")
	if len(addr) > 120 {
		writeJSON(w, http.StatusNotFound, map[string]string{"message": "Not Found"})
		return
	}
	s.respondOne(w, r, addr)
}

func (s *server) handlePost(w http.ResponseWriter, r *http.Request) {
	var body struct {
		Address *string `json:"address"`
	}
	if err := json.NewDecoder(http.MaxBytesReader(w, r.Body, 64<<10)).Decode(&body); err != nil || body.Address == nil || strings.TrimSpace(*body.Address) == "" {
		validationError(w, "address", "The address field is required.")
		return
	}
	if len(*body.Address) > 120 {
		validationError(w, "address", "The address field must not be greater than 120 characters.")
		return
	}
	s.respondOne(w, r, *body.Address)
}

func (s *server) handleBatch(w http.ResponseWriter, r *http.Request) {
	var body struct {
		Addresses []string `json:"addresses"`
	}
	if err := json.NewDecoder(http.MaxBytesReader(w, r.Body, 1<<20)).Decode(&body); err != nil || len(body.Addresses) == 0 {
		validationError(w, "addresses", "The addresses field is required.")
		return
	}
	batchMax := s.cfg.batchMax
	if keyIDFrom(r) > 0 {
		batchMax = s.cfg.batchMaxKey
	}
	if len(body.Addresses) > batchMax {
		validationError(w, "addresses", fmt.Sprintf("The addresses field must not have more than %d items.", batchMax))
		return
	}
	for i, a := range body.Addresses {
		if strings.TrimSpace(a) == "" || len(a) > 120 {
			validationError(w, fmt.Sprintf("addresses.%d", i), fmt.Sprintf("The addresses.%d field is invalid.", i))
			return
		}
	}
	results, err := s.checkMany(r.Context(), body.Addresses)
	if err != nil {
		serverError(w, err)
		return
	}
	s.account(r, results)
	writeJSON(w, http.StatusOK, map[string]any{"data": results})
}

func (s *server) respondOne(w http.ResponseWriter, r *http.Request, addr string) {
	res, err := s.checkOne(r.Context(), addr)
	if err != nil {
		serverError(w, err)
		return
	}
	s.account(r, []result{res})
	writeJSON(w, http.StatusOK, res)
}

// ---------- проверка ----------

func invalid(input string) result {
	return result{Address: strings.TrimSpace(input)}
}

func btcResult(p btcaddr.Result, sat int64, found bool, asOf *string) result {
	return result{Address: p.Address, Valid: true, Network: "bitcoin", Type: p.Type, Found: found, Sat: sat, AsOf: asOf}
}

func ethResult(checksummed string, wei ethaddr.Wei, found bool, asOf *string) result {
	return result{Address: checksummed, Valid: true, Network: "ethereum", Type: "address", Found: found, Wei: wei, AsOf: asOf}
}

func (s *server) checkOne(ctx context.Context, input string) (result, error) {
	res, err := s.checkMany(ctx, []string{input})
	if err != nil {
		return result{}, err
	}
	return res[0], nil
}

// errNotReady — индекс сети ещё не загружен. Отвечаем 503: сказать «баланс 0» было бы неправдой.
var errNotReady = errors.New("database is loading")

// lookupOne — проверка одного адреса по загруженным индексам. ok=false — индекс нужной сети не загружен.
// Сеть определяется по виду адреса (0x…/40 hex — Ethereum, иначе Bitcoin).
func lookupOne(in string, btcIx *walletindex.Index, ethIx *walletindex.EthIndex) (result, bool) {
	if ethaddr.Looks(in) {
		a, cs, ok := ethaddr.Parse(in)
		if !ok {
			return invalid(in), true
		}
		if ethIx == nil {
			return result{}, false
		}
		w, found := ethIx.Get(a)
		return ethResult(cs, w, found, ethIx.Stats.AsOf), true
	}
	p, ok := btcaddr.Parse(in)
	if !ok {
		return invalid(in), true
	}
	if btcIx == nil {
		return result{}, false
	}
	sat, found := btcIx.Get(p)
	return btcResult(p, sat, found, btcIx.Stats.AsOf), true
}

// checkMany — балансы и дата снимка из одного индекса в памяти.
func (s *server) checkMany(ctx context.Context, inputs []string) ([]result, error) {
	out := make([]result, len(inputs))
	btcIx, ethIx := s.index.Load(), s.ethIndex.Load()
	for i, in := range inputs {
		r, ok := lookupOne(in, btcIx, ethIx)
		if !ok {
			return nil, errNotReady
		}
		out[i] = r
	}
	return out, nil
}

// ---------- индекс в памяти ----------

// loadLoop загружает <data>/<сеть>.idx при старте и перезагружает, когда файл меняется
// (его атомарно подменяет `checker build`). Пока новый индекс читается, работает прежний.
func (s *server) loadLoop(network string) {
	path := s.cfg.dataDir + "/" + network + ".idx"
	last, warned := "", false
	for {
		sig := fileSig(path)
		if sig == "-" {
			if !warned {
				log.Printf("index %s: %s not found — addresses on this network get 503 until it is built (checker build)", network, path)
				warned = true
			}
		} else if sig != last {
			if err := s.load(network, path); err != nil {
				log.Printf("index %s: %v (retrying in 30s)", network, err)
				time.Sleep(30 * time.Second)
				continue
			}
			last, warned = sig, false
			runtime.GC()
			debug.FreeOSMemory() // отдаём ОС память прежнего индекса
		}
		time.Sleep(2 * time.Second)
	}
}

func (s *server) load(network, path string) error {
	t := time.Now()
	switch network {
	case "bitcoin":
		s.loading.Store(true)
		defer s.loading.Store(false)
		ix, err := walletindex.LoadBTC(path)
		if err != nil {
			return err
		}
		s.index.Store(ix)
		log.Printf("index bitcoin: %d addresses, %.2f GB, loaded in %s (dump %s, as_of=%s)",
			ix.Stats.Rows, float64(ix.Stats.Bytes)/(1<<30), time.Since(t).Round(time.Millisecond), ix.Stats.Source, deref(ix.Stats.AsOf))
	case "ethereum":
		s.ethLoading.Store(true)
		defer s.ethLoading.Store(false)
		ix, err := walletindex.LoadETH(path)
		if err != nil {
			return err
		}
		s.ethIndex.Store(ix)
		log.Printf("index ethereum: %d addresses, %.2f GB, loaded in %s (dump %s, as_of=%s)",
			ix.Stats.Rows, float64(ix.Stats.Bytes)/(1<<30), time.Since(t).Round(time.Millisecond), ix.Stats.Source, deref(ix.Stats.AsOf))
	}
	return nil
}

func (s *server) handleStatus(w http.ResponseWriter, r *http.Request) {
	btc := map[string]any{"source": "none", "loading": s.loading.Load()}
	if ix := s.index.Load(); ix != nil {
		btc["source"] = "memory"
		btc["index"] = ix.Stats
	}
	eth := map[string]any{"source": "none", "loading": s.ethLoading.Load()}
	if ix := s.ethIndex.Load(); ix != nil {
		eth["source"] = "memory"
		eth["index"] = ix.Stats
	}
	writeJSON(w, http.StatusOK, map[string]any{
		"data_dir": s.cfg.dataDir,
		"bitcoin":  btc, "ethereum": eth,
	})
}

func fileSig(path string) string {
	st, err := os.Stat(path)
	if err != nil {
		return "-"
	}
	return strconv.FormatInt(st.ModTime().UnixNano(), 10) + ":" + strconv.FormatInt(st.Size(), 10)
}

func deref(p *string) string {
	if p == nil {
		return "null"
	}
	return *p
}

// ---------- журнал проверок: пишем пачками в фоне, запрос не ждёт БД ----------

const logWriters = 4

type lookupRow struct {
	address string
	valid   bool
	network *string
	typ     *string
	found   bool
	balance any
	keyID   *int64
	source  string
	ip      string
	at      time.Time
}

// account: расход по ключу + журнал проверок.
func (s *server) account(r *http.Request, results []result) {
	keyID := keyIDFrom(r)
	if keyID > 0 {
		found := 0
		for _, res := range results {
			if res.Found {
				found++
			}
		}
		s.usage.add(keyID, len(results), found)
	}
	s.log(results, clientIP(r), keyID, requestSource(r))
}

// fromLocalApp — запрос от Laravel на этом же сервере, в обход nginx.
// Только таким запросам верим служебные заголовки X-Checker-*: снаружи через nginx
// приходят с X-Real-IP, а напрямую на 127.0.0.1 извне не попасть.
func fromLocalApp(r *http.Request) bool {
	host, _, err := net.SplitHostPort(r.RemoteAddr)
	return err == nil && (host == "127.0.0.1" || host == "::1") && r.Header.Get("X-Real-IP") == ""
}

// requestSource: сайт и кабинет помечают свои запросы X-Checker-Source: web | cabinet.
func requestSource(r *http.Request) string {
	if src := r.Header.Get("X-Checker-Source"); (src == "web" || src == "cabinet") && fromLocalApp(r) {
		return src
	}
	return "api"
}

func (s *server) log(results []result, ip string, keyID int64, source string) {
	if !s.cfg.logLookups {
		return
	}
	now := time.Now().UTC()
	for _, r := range results {
		row := lookupRow{address: truncate(r.Address, 120), valid: r.Valid, found: r.Found, ip: ip, at: now, source: source}
		if r.Valid {
			n, t := r.Network, r.Type
			row.network, row.typ = &n, &t
		}
		if keyID > 0 {
			row.keyID = &keyID
		}
		if r.Found {
			row.balance = r.balanceValue()
		}
		// Журнал — основа будущего учёта платного доступа, поэтому строки не выбрасываем:
		// при заполненной очереди запрос подождёт писателей. Теряем только если БД
		// не принимает записи дольше секунды (тогда это видно в логе сервиса).
		select {
		case s.logs <- row:
		default:
			t := time.NewTimer(time.Second)
			select {
			case s.logs <- row:
			case <-t.C:
				s.dropped.Add(1)
			}
			t.Stop()
		}
	}
}

func (s *server) lookupWriter() {
	defer s.logWG.Done()
	const maxBatch = 5000
	batch := make([]lookupRow, 0, maxBatch)
	tick := time.NewTicker(250 * time.Millisecond)
	defer tick.Stop()

	flush := func() {
		if len(batch) == 0 {
			return
		}
		q := strings.Builder{}
		q.WriteString("INSERT INTO lookups (address, valid, network, type, found, balance, source, api_key_id, ip, created_at) VALUES ")
		args := make([]any, 0, len(batch)*9)
		for i, r := range batch {
			if i > 0 {
				q.WriteByte(',')
			}
			q.WriteString("(?,?,?,?,?,?,?,?,?,?)")
			args = append(args, r.address, r.valid, r.network, r.typ, r.found, r.balance, r.source, r.keyID, r.ip, r.at.Format("2006-01-02 15:04:05"))
		}
		if _, err := s.db.Exec(q.String(), args...); err != nil {
			log.Printf("lookup log: %v", err)
		}
		s.upsertChecked(batch)
		batch = batch[:0]
		if d := s.dropped.Swap(0); d > 0 {
			log.Printf("lookup log: dropped %d rows (queue full)", d)
		}
	}

	for {
		select {
		case r, ok := <-s.logs:
			if !ok {
				flush()
				return
			}
			batch = append(batch, r)
			if len(batch) >= maxBatch {
				flush()
			}
		case <-tick.C:
			flush()
		}
	}
}

// upsertChecked обновляет checked_wallets — «какие кошельки проверял клиент и сколько на них»:
// одна строка на (ключ, сеть, адрес), без ключа — api_key_id = 0.
func (s *server) upsertChecked(batch []lookupRow) {
	type k struct {
		key     int64
		network string
		address string
	}
	type v struct {
		balance any
		found   bool
		checks  int
		first   time.Time
		last    time.Time
	}
	agg := map[k]*v{}
	for _, r := range batch {
		// Сохраняем только кошельки с балансом: сам факт проверки виден в счётчиках и журнале.
		if !r.valid || r.network == nil || !r.found || isZeroBalance(r.balance) {
			continue
		}
		var key int64
		if r.keyID != nil {
			key = *r.keyID
		}
		id := k{key, *r.network, r.address}
		e := agg[id]
		if e == nil {
			e = &v{first: r.at}
			agg[id] = e
		}
		e.checks++
		e.found, e.last = r.found, r.at
		e.balance = r.balance
		if e.balance == nil {
			e.balance = 0
		}
	}
	if len(agg) == 0 {
		return
	}
	// Одинаковый порядок строк у всех писателей — меньше взаимных блокировок InnoDB.
	keys := make([]k, 0, len(agg))
	for id := range agg {
		keys = append(keys, id)
	}
	slices.SortFunc(keys, func(a, b k) int {
		if c := cmp.Compare(a.key, b.key); c != 0 {
			return c
		}
		if c := strings.Compare(a.network, b.network); c != 0 {
			return c
		}
		return strings.Compare(a.address, b.address)
	})
	var q strings.Builder
	q.WriteString("INSERT INTO checked_wallets (api_key_id, network, address, balance, found, checks, first_checked_at, last_checked_at) VALUES ")
	args := make([]any, 0, len(keys)*8)
	for i, id := range keys {
		e := agg[id]
		if i > 0 {
			q.WriteByte(',')
		}
		q.WriteString("(?,?,?,?,?,?,?,?)")
		args = append(args, id.key, id.network, id.address, e.balance, e.found, e.checks,
			e.first.Format("2006-01-02 15:04:05"), e.last.Format("2006-01-02 15:04:05"))
	}
	q.WriteString(" AS n ON DUPLICATE KEY UPDATE balance = n.balance, found = n.found," +
		" checks = checked_wallets.checks + n.checks, last_checked_at = n.last_checked_at")
	for attempt := 0; attempt < 3; attempt++ {
		_, err := s.db.Exec(q.String(), args...)
		if err == nil {
			return
		}
		if !strings.Contains(err.Error(), "Deadlock") {
			log.Printf("checked_wallets: %v", err)
			return
		}
	}
	log.Printf("checked_wallets: deadlock three times in a row — batch skipped")
}

func isZeroBalance(b any) bool {
	switch v := b.(type) {
	case nil:
		return true
	case int64:
		return v == 0
	case string:
		return v == "" || v == "0"
	}
	return false
}

// ---------- rate limit: фиксированное окно на IP, в памяти ----------

// limiter: окно на каждый IP отдельно, начинается с его первого запроса.
// (Общее для всех окно, сбрасываемое раз в минуту, на стыке пропускало почти двойной лимит.)
type limiter struct {
	limit  int
	window time.Duration
	mu     sync.Mutex
	hits   map[string]*ipWindow
	swept  time.Time
}

type ipWindow struct {
	start time.Time
	count int
}

func newLimiter(limit int, window time.Duration) *limiter {
	return &limiter{limit: limit, window: window, hits: map[string]*ipWindow{}} // swept с нуля: первая уборка — при первом запросе
}

func (l *limiter) allow(key string) (remaining int, retryAfter time.Duration, ok bool) {
	return l.allowAt(key, time.Now())
}

func (l *limiter) allowAt(key string, now time.Time) (remaining int, retryAfter time.Duration, ok bool) {
	l.mu.Lock()
	defer l.mu.Unlock()

	// Раз в окно выбрасываем истёкшие записи, чтобы карта не росла бесконечно.
	if now.Sub(l.swept) >= l.window {
		for k, w := range l.hits {
			if now.Sub(w.start) >= l.window {
				delete(l.hits, k)
			}
		}
		l.swept = now
	}

	w := l.hits[key]
	if w == nil || now.Sub(w.start) >= l.window {
		w = &ipWindow{start: now}
		l.hits[key] = w
	}
	if w.count >= l.limit {
		return 0, l.window - now.Sub(w.start), false
	}
	w.count++
	return l.limit - w.count, 0, true
}

// limited: с действующим ключом — без ограничений; без ключа — лимит по IP.
func (s *server) limited(h http.HandlerFunc) http.HandlerFunc {
	limit := strconv.Itoa(s.cfg.rateLimit)
	return func(w http.ResponseWriter, r *http.Request) {
		key, status := s.keys.check(keyFromRequest(r), time.Now())
		// Кабинет клиента: Laravel передаёт id ключа клиента (секрет у него не хранится).
		if idStr := r.Header.Get("X-Checker-Key-Id"); idStr != "" && status == keyNone && fromLocalApp(r) {
			id, _ := strconv.ParseInt(idStr, 10, 64)
			key, status = s.keys.checkID(id, time.Now())
		}
		switch status {
		case keyValid:
			h(w, r.WithContext(context.WithValue(r.Context(), ctxKey{}, key.id)))
			return
		case keyUnknown:
			writeJSON(w, http.StatusUnauthorized, map[string]string{"message": "Invalid API key."})
			return
		case keyDisabled:
			writeJSON(w, http.StatusForbidden, map[string]string{"message": "API key is disabled."})
			return
		case keyExpired:
			writeJSON(w, http.StatusForbidden, map[string]string{"message": "API key has expired."})
			return
		}

		if s.cfg.rateLimit <= 0 {
			w.Header().Set("WWW-Authenticate", "Bearer")
			writeJSON(w, http.StatusUnauthorized, map[string]string{"message": "API key required."})
			return
		}
		remaining, retry, ok := s.limiter.allow(clientIP(r))
		w.Header().Set("X-RateLimit-Limit", limit)
		w.Header().Set("X-RateLimit-Remaining", strconv.Itoa(remaining))
		if !ok {
			w.Header().Set("Retry-After", strconv.Itoa(int(retry.Seconds())+1))
			writeJSON(w, http.StatusTooManyRequests, map[string]string{"message": "Too Many Attempts."})
			return
		}
		h(w, r)
	}
}

// clientIP: за nginx на localhost берём последний адрес из X-Forwarded-For (его дописывает nginx).
func clientIP(r *http.Request) string {
	host, _, err := net.SplitHostPort(r.RemoteAddr)
	if err != nil {
		host = r.RemoteAddr
	}
	if host == "127.0.0.1" || host == "::1" {
		if xff := r.Header.Get("X-Forwarded-For"); xff != "" {
			parts := strings.Split(xff, ",")
			return strings.TrimSpace(parts[len(parts)-1])
		}
	}
	return host
}

// ---------- утилиты ----------

func writeJSON(w http.ResponseWriter, code int, v any) {
	w.Header().Set("Content-Type", "application/json")
	b, _ := json.Marshal(v) // без перевода строки в конце — байт-в-байт как Laravel
	w.WriteHeader(code)
	w.Write(b)
}

func validationError(w http.ResponseWriter, field, msg string) {
	writeJSON(w, http.StatusUnprocessableEntity, map[string]any{
		"message": msg, "errors": map[string][]string{field: {msg}},
	})
}

func serverError(w http.ResponseWriter, err error) {
	if errors.Is(err, errNotReady) {
		w.Header().Set("Retry-After", "10")
		writeJSON(w, http.StatusServiceUnavailable, map[string]string{"message": "Database is loading, retry shortly."})
		return
	}
	log.Printf("error: %v", err)
	writeJSON(w, http.StatusInternalServerError, map[string]string{"message": "Server Error"})
}

func readEnv(path string) (map[string]string, error) {
	f, err := os.Open(path)
	if err != nil {
		return nil, err
	}
	defer f.Close()
	env := map[string]string{}
	sc := bufio.NewScanner(f)
	for sc.Scan() {
		line := strings.TrimSpace(sc.Text())
		if line == "" || line[0] == '#' {
			continue
		}
		k, v, ok := strings.Cut(line, "=")
		if !ok {
			continue
		}
		v = strings.TrimSpace(v)
		if len(v) >= 2 && (v[0] == '"' && v[len(v)-1] == '"' || v[0] == '\'' && v[len(v)-1] == '\'') {
			v = v[1 : len(v)-1]
		}
		env[strings.TrimSpace(k)] = v
	}
	return env, sc.Err()
}

func atoi(s string, def int) int {
	if n, err := strconv.Atoi(s); err == nil {
		return n
	}
	return def
}

func orDefault(s, def string) string {
	if s == "" {
		return def
	}
	return s
}

func dirOf(p string) string {
	if i := strings.LastIndexByte(p, '/'); i >= 0 {
		return p[:i]
	}
	return "."
}

func truncate(s string, n int) string {
	if len(s) > n {
		return s[:n]
	}
	return s
}
