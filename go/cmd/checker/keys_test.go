package main

import (
	"crypto/sha256"
	"encoding/hex"
	"net/http/httptest"
	"sync"
	"testing"
	"time"
)

func storeWith(keys map[string]apiKey) *keyStore {
	m := map[string]apiKey{}
	for plain, k := range keys {
		sum := sha256.Sum256([]byte(plain))
		m[hex.EncodeToString(sum[:])] = k
	}
	ks := &keyStore{}
	ks.byHash.Store(&m)
	return ks
}

func TestKeyCheck(t *testing.T) {
	now := time.Date(2026, 11, 4, 12, 0, 0, 0, time.UTC)
	past, future := now.Add(-time.Minute), now.Add(time.Hour)
	ks := storeWith(map[string]apiKey{
		"wc_ok":       {id: 1, active: true},
		"wc_paid":     {id: 2, active: true, expiresAt: &future},
		"wc_off":      {id: 3, active: false},
		"wc_expired":  {id: 4, active: true, expiresAt: &past},
		"wc_boundary": {id: 5, active: true, expiresAt: &now}, // в момент expires_at уже не работает
	})
	cases := map[string]keyStatus{
		"": keyNone, "wc_ok": keyValid, "wc_paid": keyValid, "wc_off": keyDisabled,
		"wc_expired": keyExpired, "wc_boundary": keyExpired, "wc_nope": keyUnknown, "WC_OK": keyUnknown,
	}
	for plain, want := range cases {
		if _, got := ks.check(plain, now); got != want {
			t.Errorf("%q: got %v want %v", plain, got, want)
		}
	}
	if k, _ := ks.check("wc_paid", now); k.id != 2 {
		t.Errorf("id=%d", k.id)
	}
}

func TestKeyFromRequest(t *testing.T) {
	r := httptest.NewRequest("GET", "/api/v1/check/x", nil)
	if keyFromRequest(r) != "" {
		t.Fatal("key not found")
	}
	r.Header.Set("Authorization", "Bearer wc_abc")
	if keyFromRequest(r) != "wc_abc" {
		t.Fatal("bearer")
	}
	r.Header.Set("X-API-Key", " wc_xyz ")
	if keyFromRequest(r) != "wc_xyz" {
		t.Fatal("X-API-Key must take precedence")
	}
	q := httptest.NewRequest("GET", "/api/v1/check/x?api_key=wc_abc", nil)
	if keyFromRequest(q) != "" {
		t.Fatal("a key in the URL must not be accepted")
	}
}

// Счётчики не теряют и не удваивают расход при параллельных запросах и повторной попытке записи.
func TestUsageExact(t *testing.T) {
	u := newUsageStore()
	var wg sync.WaitGroup
	for g := 0; g < 16; g++ {
		wg.Add(1)
		go func() {
			defer wg.Done()
			for i := 0; i < 10_000; i++ {
				u.add(7, 3, 1)
			}
		}()
	}
	wg.Wait()
	ds := u.take()
	if len(ds) != 1 || ds[0].requests != 160_000 || ds[0].addresses != 480_000 || ds[0].found != 160_000 {
		t.Fatalf("%+v", ds)
	}
	if len(u.take()) != 0 {
		t.Fatal("counters must be zero after take")
	}
	u.giveBack(ds) // запись не удалась — возвращаем
	u.add(7, 1, 0)
	ds = u.take()
	if ds[0].requests != 160_001 || ds[0].addresses != 480_001 {
		t.Fatalf("after giveBack: %+v", ds)
	}
}

// Сброс в БД идёт параллельно с запросами: сумма всех take должна точно равняться числу прибавок.
func TestUsageConcurrentTake(t *testing.T) {
	u := newUsageStore()
	const workers, perWorker = 16, 50_000
	var wg sync.WaitGroup
	stop := make(chan struct{})
	var taken int64
	var tmu sync.Mutex
	done := make(chan struct{})
	go func() {
		defer close(done)
		for {
			select {
			case <-stop:
				return
			default:
			}
			for _, d := range u.take() {
				tmu.Lock()
				taken += d.requests
				tmu.Unlock()
			}
		}
	}()
	for g := 0; g < workers; g++ {
		wg.Add(1)
		go func(g int) {
			defer wg.Done()
			for i := 0; i < perWorker; i++ {
				u.add(int64(g%3+1), 1, 0)
			}
		}(g)
	}
	wg.Wait()
	close(stop)
	<-done
	for _, d := range u.take() {
		taken += d.requests
	}
	if taken != workers*perWorker {
		t.Fatalf("counted %d of %d", taken, workers*perWorker)
	}
}

// Лимит без ключа: ровно limit запросов за окно на IP, окно у каждого IP своё.
func TestLimiterPerIPWindow(t *testing.T) {
	l := newLimiter(3, time.Minute)
	t0 := time.Date(2026, 11, 4, 12, 0, 0, 0, time.UTC)
	for i := 0; i < 3; i++ {
		if _, _, ok := l.allowAt("a", t0.Add(time.Duration(i)*time.Second)); !ok {
			t.Fatalf("request %d must pass", i)
		}
	}
	if _, retry, ok := l.allowAt("a", t0.Add(10*time.Second)); ok || retry != 50*time.Second {
		t.Fatalf("the 4th request must be rejected, retry=%v", retry)
	}
	if _, _, ok := l.allowAt("b", t0.Add(10*time.Second)); !ok {
		t.Fatal("another IP must not be affected")
	}
	// Через 59 с от первого запроса «a» всё ещё ограничен — нет сброса на круглой минуте.
	if _, _, ok := l.allowAt("a", t0.Add(59*time.Second)); ok {
		t.Fatal("the window has not expired yet")
	}
	if _, _, ok := l.allowAt("a", t0.Add(60*time.Second)); !ok {
		t.Fatal("a new window must open")
	}
	// Уборка: старые записи удаляются.
	l.allowAt("z", t0.Add(5*time.Minute))
	if _, exists := l.hits["b"]; exists {
		t.Fatal("the expired window must be removed")
	}
}

func TestCabinetHeadersTrustedOnlyLocally(t *testing.T) {
	local := httptest.NewRequest("GET", "/", nil)
	local.RemoteAddr = "127.0.0.1:5555"
	local.Header.Set("X-Checker-Source", "cabinet")
	if !fromLocalApp(local) || requestSource(local) != "cabinet" {
		t.Fatal("a local request from Laravel must count as the dashboard")
	}
	viaNginx := httptest.NewRequest("GET", "/", nil)
	viaNginx.RemoteAddr = "127.0.0.1:5555"
	viaNginx.Header.Set("X-Real-IP", "8.8.8.8") // nginx ставит всем внешним
	viaNginx.Header.Set("X-Checker-Source", "cabinet")
	if fromLocalApp(viaNginx) || requestSource(viaNginx) != "api" {
		t.Fatal("an external request via nginx must not be able to spoof internal headers")
	}
	remote := httptest.NewRequest("GET", "/", nil)
	remote.RemoteAddr = "8.8.8.8:5555"
	if fromLocalApp(remote) {
		t.Fatal("remote address")
	}

	ks := storeWith(map[string]apiKey{"wc_a": {id: 7, active: true}})
	ids := map[int64]apiKey{7: {id: 7, active: true}, 8: {id: 8, active: false}}
	ks.byID.Store(&ids)
	if _, st := ks.checkID(7, time.Now()); st != keyValid {
		t.Fatal("id 7")
	}
	if _, st := ks.checkID(8, time.Now()); st != keyDisabled {
		t.Fatal("id 8")
	}
	if _, st := ks.checkID(9, time.Now()); st != keyUnknown {
		t.Fatal("id 9")
	}
}
