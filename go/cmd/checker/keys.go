package main

import (
	"context"
	"crypto/sha256"
	"database/sql"
	"encoding/hex"
	"log"
	"net/http"
	"strings"
	"sync"
	"sync/atomic"
	"time"
)

// ---------- API-ключи: платный доступ без ограничений ----------
//
// Запрос с действующим ключом не ограничивается ни по частоте, ни по объёму.
// Без ключа — лимит по IP (CHECKER_API_RATE_LIMIT в минуту; 0 — только с ключом).
// Ключи читаются из MySQL каждые keyRefresh: отключение, перевыпуск и «оплачено до»
// из админки начинают действовать в течение нескольких секунд.

const keyRefresh = 5 * time.Second

type apiKey struct {
	id        int64
	active    bool
	expiresAt *time.Time
	trial     bool // пробный доступ (как ApiKey::isTrial): у него ограничено число одновременных проверок файлом
}

type keyStore struct {
	byHash atomic.Pointer[map[string]apiKey] // sha256(hex) ключа → данные
	byID   atomic.Pointer[map[int64]apiKey]  // для запросов кабинета клиента (Laravel на этом же сервере)
	loaded atomic.Bool
}

func (ks *keyStore) load(ctx context.Context, db *sql.DB) error {
	rows, err := db.QueryContext(ctx, "SELECT id, key_hash, active, expires_at, "+
		"(trial_days IS NOT NULL AND activated_at IS NOT NULL AND expires_at IS NOT NULL "+
		"AND expires_at <= DATE_ADD(activated_at, INTERVAL trial_days DAY)) FROM api_keys")
	if err != nil {
		return err
	}
	defer rows.Close()
	m := map[string]apiKey{}
	ids := map[int64]apiKey{}
	for rows.Next() {
		var k apiKey
		var hash string
		var exp sql.NullTime
		if err := rows.Scan(&k.id, &hash, &k.active, &exp, &k.trial); err != nil {
			return err
		}
		if exp.Valid {
			t := exp.Time
			k.expiresAt = &t
		}
		m[strings.ToLower(hash)] = k
		ids[k.id] = k
	}
	if err := rows.Err(); err != nil {
		return err
	}
	ks.byHash.Store(&m)
	ks.byID.Store(&ids)
	ks.loaded.Store(true)
	return nil
}

func (ks *keyStore) refreshLoop(db *sql.DB) {
	for {
		time.Sleep(keyRefresh)
		ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
		if err := ks.load(ctx, db); err != nil {
			log.Printf("ключи: не удалось обновить: %v (работаем с прежним списком)", err)
		}
		cancel()
	}
}

type keyStatus int

const (
	keyNone keyStatus = iota
	keyValid
	keyUnknown
	keyDisabled
	keyExpired
)

func (ks *keyStore) check(plain string, now time.Time) (apiKey, keyStatus) {
	if plain == "" {
		return apiKey{}, keyNone
	}
	m := ks.byHash.Load()
	if m == nil {
		return apiKey{}, keyUnknown
	}
	sum := sha256.Sum256([]byte(plain))
	k, ok := (*m)[hex.EncodeToString(sum[:])]
	switch {
	case !ok:
		return apiKey{}, keyUnknown
	case !k.active:
		return k, keyDisabled
	case k.expiresAt != nil && !now.Before(*k.expiresAt):
		return k, keyExpired
	}
	return k, keyValid
}

// checkID — статус ключа по id (кабинет клиента обращается от имени ключа, не зная его секрета).
func (ks *keyStore) checkID(id int64, now time.Time) (apiKey, keyStatus) {
	m := ks.byID.Load()
	if m == nil {
		return apiKey{}, keyUnknown
	}
	k, ok := (*m)[id]
	switch {
	case !ok:
		return apiKey{}, keyUnknown
	case !k.active:
		return k, keyDisabled
	case k.expiresAt != nil && !now.Before(*k.expiresAt):
		return k, keyExpired
	}
	return k, keyValid
}

// keyFromRequest: X-API-Key или Authorization: Bearer. В URL ключ не принимаем — он оседал бы в логах.
func keyFromRequest(r *http.Request) string {
	if k := strings.TrimSpace(r.Header.Get("X-API-Key")); k != "" {
		return k
	}
	if a := r.Header.Get("Authorization"); len(a) > 7 && strings.EqualFold(a[:7], "bearer ") {
		return strings.TrimSpace(a[7:])
	}
	return ""
}

type ctxKey struct{}

// keyIDFrom — id ключа запроса (0 — без ключа).
func keyIDFrom(r *http.Request) int64 {
	if v, ok := r.Context().Value(ctxKey{}).(int64); ok {
		return v
	}
	return 0
}

// ---------- расход по ключам: только статистика, ничего не ограничивает ----------

type usageCounter struct {
	requests, addresses, found atomic.Int64
}

// usageStore: прибавки идут под RLock (параллельно), take меняет карту под Lock —
// поэтому ни одна прибавка не попадёт в уже забранную карту и не потеряется.
type usageStore struct {
	mu sync.RWMutex
	m  map[int64]*usageCounter
}

func newUsageStore() *usageStore { return &usageStore{m: map[int64]*usageCounter{}} }

func (u *usageStore) add(keyID int64, addresses, found int) {
	u.addDelta(keyID, 1, int64(addresses), int64(found))
}

func (u *usageStore) addDelta(keyID, requests, addresses, found int64) {
	u.mu.RLock()
	if c := u.m[keyID]; c != nil {
		c.requests.Add(requests)
		c.addresses.Add(addresses)
		c.found.Add(found)
		u.mu.RUnlock()
		return
	}
	u.mu.RUnlock()

	u.mu.Lock()
	c := u.m[keyID]
	if c == nil {
		c = &usageCounter{}
		u.m[keyID] = c
	}
	c.requests.Add(requests)
	c.addresses.Add(addresses)
	c.found.Add(found)
	u.mu.Unlock()
}

type usageDelta struct {
	keyID                      int64
	requests, addresses, found int64
}

// take забирает накопленное и обнуляет счётчики.
func (u *usageStore) take() []usageDelta {
	u.mu.Lock()
	old := u.m
	u.m = map[int64]*usageCounter{}
	u.mu.Unlock()
	out := make([]usageDelta, 0, len(old))
	for id, c := range old {
		d := usageDelta{id, c.requests.Load(), c.addresses.Load(), c.found.Load()}
		if d.requests > 0 {
			out = append(out, d)
		}
	}
	return out
}

func (u *usageStore) giveBack(ds []usageDelta) {
	for _, d := range ds {
		u.addDelta(d.keyID, d.requests, d.addresses, d.found)
	}
}

// flush пишет расход в api_usage (сутки по UTC) и отмечает last_used_at.
// Если БД недоступна — счётчики возвращаются и уйдут со следующей попыткой.
func (u *usageStore) flush(db *sql.DB) {
	ds := u.take()
	if len(ds) == 0 {
		return
	}
	day := time.Now().UTC().Format("2006-01-02")
	now := time.Now().UTC().Format("2006-01-02 15:04:05")

	var q strings.Builder
	q.WriteString("INSERT INTO api_usage (api_key_id, day, requests, addresses, found) VALUES ")
	args := make([]any, 0, len(ds)*5)
	ids := make([]any, 0, len(ds)+1)
	ids = append(ids, now)
	for i, d := range ds {
		if i > 0 {
			q.WriteByte(',')
		}
		q.WriteString("(?,?,?,?,?)")
		args = append(args, d.keyID, day, d.requests, d.addresses, d.found)
		ids = append(ids, d.keyID)
	}
	q.WriteString(" AS n ON DUPLICATE KEY UPDATE requests = api_usage.requests + n.requests," +
		" addresses = api_usage.addresses + n.addresses, found = api_usage.found + n.found")

	if _, err := db.Exec(q.String(), args...); err != nil {
		if !strings.Contains(err.Error(), "foreign key") {
			log.Printf("расход: не записан, повторю: %v", err)
			u.giveBack(ds)
			return
		}
		// Ключ удалили в админке между запросом и записью: пишем по одному, удалённые пропускаем.
		for _, d := range ds {
			db.Exec("INSERT INTO api_usage (api_key_id, day, requests, addresses, found) VALUES (?,?,?,?,?) AS n"+
				" ON DUPLICATE KEY UPDATE requests = api_usage.requests + n.requests,"+
				" addresses = api_usage.addresses + n.addresses, found = api_usage.found + n.found",
				d.keyID, day, d.requests, d.addresses, d.found)
		}
	}
	db.Exec("UPDATE api_keys SET last_used_at = ? WHERE id IN (?"+strings.Repeat(",?", len(ds)-1)+")", ids...)
}

func (u *usageStore) flushLoop(db *sql.DB, stop <-chan struct{}, done *sync.WaitGroup) {
	defer done.Done()
	t := time.NewTicker(2 * time.Second)
	defer t.Stop()
	for {
		select {
		case <-t.C:
			u.flush(db)
		case <-stop:
			u.flush(db)
			return
		}
	}
}
