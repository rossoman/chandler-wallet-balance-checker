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
)

func TestTelegramFormat(t *testing.T) {
	for in, want := range map[int64]string{0: "0", 999: "999", 1000: "1 000", 1024000: "1 024 000", -12345: "-12 345"} {
		if got := groupDigits(in); got != want {
			t.Errorf("groupDigits(%d)=%q", in, got)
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

	n := &notifier{s: &server{cfg: config{appURL: "https://example.com"}}}
	txt := n.jobText(tgJob{id: 15, filename: "a.txt", status: "done", lines: 1024000, valid: 1023999, found: 2,
		sat: 24859759262947, wei: "1996008388804809924901602", foundSize: 220}, true)
	for _, want := range []string{"«a.txt» (№15) готова", "Строк: 1 024 000 · адресов: 1 023 999", "С балансом: 2", "BTC: 248597.59262947", "ETH: 1996008.388804809924901602", "в файле"} {
		if !strings.Contains(txt, want) {
			t.Errorf("нет %q в\n%s", want, txt)
		}
	}
	txt = n.jobText(tgJob{id: 2, filename: "g", status: "done", found: 3, wei: "0", grouped: true, groupsFound: 12,
		topGroups: []tgGroup{{ext: "h1", comment: "office", found: 2, sat: 150000000, wei: "0"}, {ext: "h2", found: 1, wei: "1000000000000000000"}}}, true)
	for _, want := range []string{"Групп с находками: 12", "• office (h1): 2 (1.5 BTC)", "• h2: 1 (1 ETH)", "…и ещё 10"} {
		if !strings.Contains(txt, want) {
			t.Errorf("нет %q в\n%s", want, txt)
		}
	}
	if txt := n.jobText(tgJob{id: 1, filename: "a", status: "done", wei: "0"}, false); !strings.Contains(txt, "не нашлось") || strings.Contains(txt, "BTC") {
		t.Errorf("пусто: %s", txt)
	}
	if txt := n.jobText(tgJob{id: 1, filename: "a", status: "failed", errS: "приём списка прервался"}, false); !strings.Contains(txt, "прервалась: приём списка прервался") {
		t.Errorf("ошибка: %s", txt)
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
			if n == 1 { // первый раз — «слишком часто», должны повторить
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
		t.Fatalf("ожидался повтор после 429, вызовов %d", calls.Load())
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
		t.Fatalf("файл не дошёл: %q %q %d байт", gotName, gotCaption, len(gotDoc))
	}

	if code, err := n.send("getMe", nil); code != 403 || err == nil {
		t.Fatalf("403 должен вернуться сразу: %d %v", code, err)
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
