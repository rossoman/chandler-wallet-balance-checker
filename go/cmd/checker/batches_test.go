package main

import (
	"bufio"
	"bytes"
	"errors"
	"io"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"testing/iotest"
	"unicode/utf8"
)

func testSink(t *testing.T) (*batchSink, string) {
	p := filepath.Join(t.TempDir(), "input")
	f, err := os.Create(p)
	if err != nil {
		t.Fatal(err)
	}
	return &batchSink{f: f, w: bufio.NewWriter(f)}, p // f задан — задание в базе не создаётся
}

func TestReadJSONAddresses(t *testing.T) {
	for body, want := range map[string]string{
		`{"addresses": ["34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo", " 0xbe0eb53f46cd790cd13851d5eff43d12404d33e8 ", ""]}`: "34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo\n0xbe0eb53f46cd790cd13851d5eff43d12404d33e8\n",
		`["a", "b"]`: "a\nb\n",
		`{"name": {"x": [1, 2]}, "addresses": ["a\nb", "c"], "extra": true}`: "c\n", // строка с переводом строки отбрасывается
	} {
		s, p := testSink(t)
		if err := readJSONAddresses(strings.NewReader(body), s); err != nil {
			t.Fatalf("%s: %v", body, err)
		}
		s.w.Flush()
		got, _ := os.ReadFile(p)
		if string(got) != want {
			t.Errorf("%s: записано %q, ожидалось %q", body, got, want)
		}
	}
	for _, bad := range []string{`{"addresses": "a"}`, `{"addresses": [1]}`, `"a"`, `[`, ``} {
		s, _ := testSink(t)
		if err := readJSONAddresses(strings.NewReader(bad), s); !errors.Is(err, errBadBody) {
			t.Errorf("%q: ожидалась ошибка формата, получено %v", bad, err)
		}
	}
}

func TestReadJSONGroups(t *testing.T) {
	s, p := testSink(t)
	s.grouped = true // в тесте задание «уже создано», как это сделал бы ensure()
	var gbuf bytes.Buffer
	s.gw = bufio.NewWriter(&gbuf)
	body := `{"groups": [
		{"id": "hash1", "comment": "office", "addresses": ["a1", "a2"]},
		{"addresses": ["b1"], "comment": "в\tдва\nряда", "id": 42, "x": {"y": 1}},
		{"id": null, "addresses": []},
		{"id": "c", "addresses": ["c1 мусор"]}
	]}`
	if err := readJSONAddresses(strings.NewReader(body), s); err != nil {
		t.Fatal(err)
	}
	s.w.Flush()
	got, _ := os.ReadFile(p)
	if string(got) != "a1\t0\na2\t0\nb1\t1\nc1\t3\n" {
		t.Fatalf("записано %q", got)
	}
	s.gw.Flush()
	if want := "hash1\toffice\t2\n42\tв два ряда\t1\n\t\t0\nc\t\t1\n"; gbuf.String() != want || s.ngroups != 4 {
		t.Fatalf("группы %q (%d), ожидалось %q", gbuf.String(), s.ngroups, want)
	}

	// Обрезанный по длине comment не кончается половиной буквы.
	s2, _ := testSink(t)
	s2.grouped = true
	var gbuf2 bytes.Buffer
	s2.gw = bufio.NewWriter(&gbuf2)
	long := strings.Repeat("я", maxGroupComment) // 2000 байт
	if err := readJSONAddresses(strings.NewReader(`{"groups": [{"comment": "a`+long+`", "addresses": ["x"]}]}`), s2); err != nil {
		t.Fatal(err)
	}
	s2.gw.Flush()
	if c := strings.Split(gbuf2.String(), "\t")[1]; !utf8.ValidString(c) || len(c) != maxGroupComment-1 {
		t.Errorf("comment %d байт, валиден: %v", len(c), utf8.ValidString(c))
	}

	for bad, wantErr := range map[string]error{
		`{"groups": {"id": 1}}`:                           errBadGroups,
		`{"groups": [["a"]]}`:                             errBadGroups,
		`{"groups": [{"id": {"x": 1}, "addresses": []}]}`: errBadGroups,
		`{"groups": [{"addresses": [1]}]}`:                errBadBody,
	} {
		s, _ := testSink(t)
		s.grouped = true
		if err := readJSONAddresses(strings.NewReader(bad), s); !errors.Is(err, wantErr) {
			t.Errorf("%s: %v", bad, err)
		}
	}
	// Задание уже создано без групп (адреса пришли раньше) — группы после них не принимаем.
	s3, _ := testSink(t)
	if err := readJSONAddresses(strings.NewReader(`{"addresses": ["a"], "groups": []}`), s3); !errors.Is(err, errGroupsFirst) {
		t.Errorf("ожидалась errGroupsFirst, получено %v", err)
	}
}

// Обрыв приёма посреди JSON — ошибка чтения, а не «не тот формат» (иначе клиенту врём про формат).
func TestReadJSONBodyError(t *testing.T) {
	timeout := errors.New("i/o timeout")
	s, _ := testSink(t)
	s.grouped = true
	s.gw = bufio.NewWriter(io.Discard)
	rd := &ioErrReader{r: io.MultiReader(strings.NewReader(`{"groups": [{"id": "a", "addresses": ["x1", "x`), iotest.ErrReader(timeout))}
	if err := bodyErr(readJSONAddresses(rd, s), rd); err != timeout {
		t.Fatalf("обрыв: %v", err)
	}

	// Тело больше предела — MaxBytesError, а не ошибка формата.
	s2, _ := testSink(t)
	rd2 := &ioErrReader{r: http.MaxBytesReader(httptest.NewRecorder(), io.NopCloser(strings.NewReader(`{"addresses": ["`+strings.Repeat("a", 100)+`"]}`)), 20)}
	var tooBig *http.MaxBytesError
	if err := bodyErr(readJSONAddresses(rd2, s2), rd2); !errors.As(err, &tooBig) {
		t.Fatalf("предел: %v", err)
	}

	// Тело дочитано без ошибок — ошибка формата остаётся ошибкой формата.
	s3, _ := testSink(t)
	rd3 := &ioErrReader{r: strings.NewReader(`{"addresses": "a"}`)}
	if err := bodyErr(readJSONAddresses(rd3, s3), rd3); !errors.Is(err, errBadBody) {
		t.Fatalf("формат: %v", err)
	}
}

func TestBatchName(t *testing.T) {
	for in, want := range map[string]string{
		"":                 "batch.txt",
		"run-1.txt":        "run-1.txt",
		"../../etc/passwd": "passwd",
		"a\x00b\nc.csv":    "abc.csv",
	} {
		if got := batchName(in); got != want {
			t.Errorf("%q → %q, ожидалось %q", in, got, want)
		}
	}
}
