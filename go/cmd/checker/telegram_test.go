package main

import (
	"compress/gzip"
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"sync/atomic"
	"testing"
	"time"
)

func TestTelegramFormat(t *testing.T) {
	for in, want := range map[int64]string{0: "0", 999: "999", 1000: "1 000", 1024000: "1 024 000", -12345: "-12 345"} {
		if got := groupDigits(in, ' '); got != want {
			t.Errorf("groupDigits(%d, ' ')=%q", in, got)
		}
	}
	for in, want := range map[int64]string{0: "0", 999: "999", 1000: "1,000", 1024000: "1,024,000", -12345: "-12,345"} {
		if got := groupDigits(in, ','); got != want {
			t.Errorf("groupDigits(%d, ',')=%q", in, got)
		}
	}
	for in, want := range map[string]string{"2.50000000": "2.5", "3.00": "3", "10": "10", "0.000000010000000000": "0.00000001"} {
		if got := trimZeros(in); got != want {
			t.Errorf("trimZeros(%q)=%q", in, got)
		}
	}
	for in, want := range map[string]string{"addresses.txt": "addresses-with-balance.txt", "a.txt.gz": "a-with-balance.txt", "": "result-with-balance.txt"} {
		if got := resultName(in); got != want {
			t.Errorf("resultName(%q)=%q", in, got)
		}
	}
	for in, want := range map[int]string{1: "1 день", 2: "2 дня", 5: "5 дней", 11: "11 дней", 21: "21 день", 0: "1 день"} {
		if got := daysRU(in); got != want {
			t.Errorf("daysRU(%d)=%q", in, got)
		}
	}
	for in, want := range map[int]string{1: "1 day", 2: "2 days", 5: "5 days", 11: "11 days", 21: "21 days", 0: "1 day"} {
		if got := daysEN(in); got != want {
			t.Errorf("daysEN(%d)=%q", in, got)
		}
	}
	for in, want := range map[string]string{"ru": "ru", "RU": "ru", "en": "en", "": "en", "de": "en"} {
		if got := tgLocale(in); got != want {
			t.Errorf("tgLocale(%q)=%q", in, got)
		}
	}
}

func TestTelegramJobText(t *testing.T) {
	n := &notifier{s: &server{cfg: config{appURL: "https://example.com"}}}
	contains := func(txt string, wants ...string) {
		t.Helper()
		for _, want := range wants {
			if !strings.Contains(txt, want) {
				t.Errorf("missing %q in\n%s", want, txt)
			}
		}
	}

	big := tgJob{id: 15, filename: "a.txt", status: "done", lines: 1024000, valid: 1023999, found: 2,
		sat: 24859759262947, wei: "1996008388804809924901602", foundSize: 220}
	contains(n.jobText(big, true, "ru"),
		"«a.txt» (№15) готова", "Строк: 1 024 000 · адресов: 1 023 999", "С балансом: 2", "BTC: 248597.59262947", "ETH: 1996008.388804809924901602", "в файле")
	contains(n.jobText(big, true, "en"),
		`Check "a.txt" (#15) is complete`, "Lines: 1,024,000 · addresses: 1,023,999", "With a balance: 2", "BTC: 248597.59262947", "ETH: 1996008.388804809924901602", "in the attached file")
	contains(n.jobText(big, false, "ru"), "Список адресов — в кабинете: https://example.com/cabinet")
	contains(n.jobText(big, false, ""), "The address list is in your dashboard: https://example.com/cabinet") // unknown locale → en

	grouped := tgJob{id: 2, filename: "g", status: "done", found: 3, wei: "0", grouped: true, groupsFound: 12,
		topGroups: []tgGroup{{ext: "h1", comment: "office", found: 2, sat: 150000000, wei: "0"}, {ext: "h2", found: 1, wei: "1000000000000000000"}}}
	contains(n.jobText(grouped, true, "ru"), "Групп с находками: 12", "• office (h1): 2 (1.5 BTC)", "• h2: 1 (1 ETH)", "…и ещё 10")
	contains(n.jobText(grouped, true, "en"), "Groups with matches: 12", "• office (h1): 2 (1.5 BTC)", "• h2: 1 (1 ETH)", "…and 10 more")

	empty := tgJob{id: 1, filename: "a", status: "done", wei: "0"}
	if txt := n.jobText(empty, false, "ru"); !strings.Contains(txt, "не нашлось") || strings.Contains(txt, "BTC") {
		t.Errorf("empty, ru: %s", txt)
	}
	if txt := n.jobText(empty, false, "en"); !strings.Contains(txt, "No addresses with a balance were found.") || strings.Contains(txt, "BTC") {
		t.Errorf("empty, en: %s", txt)
	}

	// check_jobs.error holds English now (Russian in jobs from before the switch); the chat gets its own language.
	for _, stored := range []string{"The list upload was interrupted.", "приём списка прервался"} {
		failed := tgJob{id: 1, filename: "a", status: "failed", errS: stored}
		contains(n.jobText(failed, false, "ru"), "Проверка «a» (№1) прервалась: приём списка прервался\nОтправьте список ещё раз. Кабинет: https://example.com/cabinet")
		contains(n.jobText(failed, false, "en"), "Check \"a\" (#1) failed: The list upload was interrupted.\nPlease submit the list again. Dashboard: https://example.com/cabinet")
	}
	gz := tgJob{id: 1, filename: "a", status: "failed", errS: "The file could not be read (corrupted gzip?): unexpected EOF"}
	contains(n.jobText(gz, false, "ru"), "прервалась: не удалось прочитать файл (gzip повреждён?): unexpected EOF\n")
	contains(n.jobText(gz, false, "en"), "failed: The file could not be read (corrupted gzip?): unexpected EOF\n")
	other := tgJob{id: 1, filename: "a", status: "failed", errS: "disk full"}
	contains(n.jobText(other, false, "ru"), "прервалась: disk full\n")
}

func TestTelegramExpiryText(t *testing.T) {
	exp := time.Date(2026, 12, 22, 9, 30, 0, 0, time.UTC)
	now := exp.Add(-49 * time.Hour) // 2 days and an hour → rounds up to 3
	zone := func(name string) *time.Location {
		loc, err := time.LoadLocation(name)
		if err != nil {
			t.Skipf("no time zone database: %v", err)
		}
		return loc
	}
	cases := []struct {
		loc    *time.Location
		locale string
		now    time.Time
		want   string
	}{
		{nil, "en", now, "Access \"acme\" expires on Dec 22, 2026 09:30 UTC — 3 days left. To renew it, get in touch with us.\nDashboard: https://example.com/cabinet"},
		{nil, "en", exp.Add(-time.Hour), "Access \"acme\" expires on Dec 22, 2026 09:30 UTC — 1 day left. To renew it, get in touch with us.\nDashboard: https://example.com/cabinet"},
		{nil, "ru", now, "Доступ «acme» заканчивается 22.12.2026 09:30 UTC — осталось 3 дня. Чтобы продлить, свяжитесь с нами.\nКабинет: https://example.com/cabinet"},
		{zone("Europe/Moscow"), "ru", now, "Доступ «acme» заканчивается 22.12.2026 12:30 МСК — осталось 3 дня. Чтобы продлить, свяжитесь с нами.\nКабинет: https://example.com/cabinet"},
		{zone("Europe/Moscow"), "en", now, "Access \"acme\" expires on Dec 22, 2026 12:30 MSK — 3 days left. To renew it, get in touch with us.\nDashboard: https://example.com/cabinet"},
		{zone("Europe/Berlin"), "ru", now, "Доступ «acme» заканчивается 22.12.2026 10:30 CET — осталось 3 дня. Чтобы продлить, свяжитесь с нами.\nКабинет: https://example.com/cabinet"},
		{zone("Asia/Kolkata"), "en", now, "Access \"acme\" expires on Dec 22, 2026 15:00 IST — 3 days left. To renew it, get in touch with us.\nDashboard: https://example.com/cabinet"},
		{zone("Asia/Dubai"), "en", now, "Access \"acme\" expires on Dec 22, 2026 13:30 UTC+4 — 3 days left. To renew it, get in touch with us.\nDashboard: https://example.com/cabinet"},
		{time.FixedZone("", -(3*3600 + 1800)), "ru", now, "Доступ «acme» заканчивается 22.12.2026 06:00 UTC−3:30 — осталось 3 дня. Чтобы продлить, свяжитесь с нами.\nКабинет: https://example.com/cabinet"},
	}
	for _, c := range cases {
		n := &notifier{s: &server{cfg: config{appURL: "https://example.com"}}, loc: c.loc}
		if got := n.expiryText("acme", exp, c.now, c.locale); got != c.want {
			t.Errorf("expiryText(%v, %s):\n got %q\nwant %q", c.loc, c.locale, got, c.want)
		}
	}
}

func TestTelegramSend(t *testing.T) {
	var calls atomic.Int32
	var gotDoc []byte
	var gotCaption, gotName string
	ts := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		n := calls.Add(1)
		switch {
		case strings.HasSuffix(r.URL.Path, "/botTOKEN/sendMessage"):
			if n == 1 { // first call gets "too many requests" — must be retried
				w.WriteHeader(http.StatusTooManyRequests)
				w.Write([]byte(`{"ok":false,"description":"Too Many Requests","parameters":{"retry_after":1}}`))
				return
			}
			var p map[string]any
			json.NewDecoder(r.Body).Decode(&p)
			if p["text"] != "привет" {
				t.Errorf("text=%v", p["text"])
			}
			w.Write([]byte(`{"ok":true}`))
		case strings.HasSuffix(r.URL.Path, "/botTOKEN/sendDocument"):
			f, h, err := r.FormFile("document")
			if err != nil {
				t.Fatal(err)
			}
			gotDoc, _ = io.ReadAll(f)
			gotName, gotCaption = h.Filename, r.FormValue("caption")
			w.Write([]byte(`{"ok":true}`))
		default:
			w.WriteHeader(http.StatusForbidden)
			w.Write([]byte(`{"ok":false,"description":"Forbidden: bot was blocked by the user"}`))
		}
	}))
	defer ts.Close()

	n := &notifier{api: ts.URL + "/botTOKEN", client: ts.Client()}
	if code, err := n.send("sendMessage", map[string]any{"chat_id": 1, "text": "привет"}); err != nil || code != 200 {
		t.Fatalf("send: %d %v", code, err)
	}
	if calls.Load() != 2 {
		t.Fatalf("want a retry after 429, got %d calls", calls.Load())
	}

	path := filepath.Join(t.TempDir(), "found.csv.gz")
	f, _ := os.Create(path)
	z := gzip.NewWriter(f)
	z.Write([]byte("address,network\n"))
	z.Close()
	f.Close()
	want, _ := os.ReadFile(path)
	if _, err := n.sendDocument(1, path, "a-with-balance.csv.gz", "итог"); err != nil {
		t.Fatal(err)
	}
	if string(gotDoc) != string(want) || gotName != "a-with-balance.csv.gz" || gotCaption != "итог" {
		t.Fatalf("document not delivered: %q %q %d bytes", gotName, gotCaption, len(gotDoc))
	}

	if code, err := n.send("getMe", nil); code != 403 || err == nil {
		t.Fatalf("403 must be returned right away: %d %v", code, err)
	}
}

func TestFoundToTxt(t *testing.T) {
	dir := t.TempDir()
	gzPath := filepath.Join(dir, "found.csv.gz")
	f, _ := os.Create(gzPath)
	z := gzip.NewWriter(f)
	z.Write([]byte("address,network,balance,balance_formatted,as_of\n" +
		"34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo,bitcoin,24859759262947,248597.59262947,2026-11-03T20:58:29+00:00\n" +
		"0xBE0eB53F46cd790Cd13851d5EFf43D12404d33E8,ethereum,1996008388804809924901602,1996008.388804809924901602,2026-11-03T19:59:23+00:00\n" +
		"1BvBMSEYstWetqTFn5Au4m4GFg7xJaNVN2,bitcoin,100000000,1.00000000,2026-11-03T20:58:29+00:00\n"))
	z.Close()
	f.Close()
	out := filepath.Join(dir, "t.txt")
	size, err := foundToTxt(gzPath, out)
	if err != nil {
		t.Fatal(err)
	}
	got, _ := os.ReadFile(out)
	want := "34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo\t248597.59262947 BTC\n" +
		"0xBE0eB53F46cd790Cd13851d5EFf43D12404d33E8\t1996008.388804809924901602 ETH\n" +
		"1BvBMSEYstWetqTFn5Au4m4GFg7xJaNVN2\t1 BTC\n"
	if string(got) != want || size != int64(len(want)) {
		t.Fatalf("%d %q", size, got)
	}
}

func TestFoundToTxtGroups(t *testing.T) {
	dir := t.TempDir()
	gzPath := filepath.Join(dir, "found.csv.gz")
	f, _ := os.Create(gzPath)
	z := gzip.NewWriter(f)
	z.Write([]byte("address,network,balance,balance_formatted,as_of,group_id,comment\n" +
		"34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo,bitcoin,24859759262947,248597.59262947,x,h1,office\n" +
		"1BvBMSEYstWetqTFn5Au4m4GFg7xJaNVN2,bitcoin,100000000,1.00000000,x,,\n"))
	z.Close()
	f.Close()
	out := filepath.Join(dir, "t.txt")
	if _, err := foundToTxt(gzPath, out); err != nil {
		t.Fatal(err)
	}
	got, _ := os.ReadFile(out)
	want := "34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo\t248597.59262947 BTC\toffice (h1)\n1BvBMSEYstWetqTFn5Au4m4GFg7xJaNVN2\t1 BTC\n"
	if string(got) != want {
		t.Fatalf("%q", got)
	}
}
