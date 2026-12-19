package ethaddr

import (
	"math/big"
	"math/rand/v2"
	"testing"
)

func TestParse(t *testing.T) {
	valid := map[string]string{
		// Векторы из EIP-55.
		"0x5aAeb6053F3E94C9b9A09f33669435E7Ef1BeAed": "0x5aAeb6053F3E94C9b9A09f33669435E7Ef1BeAed",
		"0xfB6916095ca1df60bB79Ce92cE3Ea74c37c5d359": "0xfB6916095ca1df60bB79Ce92cE3Ea74c37c5d359",
		"0xdbF03B407c01E7cD3CBea99509d93f8DDDC8C6FB": "0xdbF03B407c01E7cD3CBea99509d93f8DDDC8C6FB",
		"0xD1220A0cf47c7B9Be7A2E6BA89F429762e7b9aDb": "0xD1220A0cf47c7B9Be7A2E6BA89F429762e7b9aDb",
		// Без контрольной суммы (один регистр) и без 0x — как в дампе.
		"0x5aaeb6053f3e94c9b9a09f33669435e7ef1beaed": "0x5aAeb6053F3E94C9b9A09f33669435E7Ef1BeAed",
		"0X5AAEB6053F3E94C9B9A09F33669435E7EF1BEAED": "0x5aAeb6053F3E94C9b9A09f33669435E7Ef1BeAed",
		"c02aaa39b223fe8d0a0e5c4f27ead9083c756cc2":   "0xC02aaA39b223FE8D0A0e5C4F27eAD9083C756Cc2", // WETH
		"0x0000000000000000000000000000000000000000": "0x0000000000000000000000000000000000000000",
	}
	for in, want := range valid {
		_, cs, ok := Parse(in)
		if !ok || cs != want {
			t.Errorf("%s: got %q ok=%v want %q", in, cs, ok, want)
		}
	}
	for _, in := range []string{
		"0x5aAeb6053F3E94C9b9A09f33669435E7Ef1BeAeD", // испорчена контрольная сумма (последняя буква)
		"0x5aaeb6053f3e94c9b9a09f33669435e7ef1beae",  // 39 символов
		"0x5aaeb6053f3e94c9b9a09f33669435e7ef1beaedd",
		"0xg aeb6053f3e94c9b9a09f33669435e7ef1beaed",
		"34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo", "", "0x",
	} {
		if _, _, ok := Parse(in); ok {
			t.Errorf("%q должен быть невалиден", in)
		}
	}
}

func TestWeiRoundTripAndFormat(t *testing.T) {
	cases := map[string]string{
		"0":                         "0.000000000000000000",
		"1":                         "0.000000000000000001",
		"1000000000000000000":       "1.000000000000000000",
		"2053018519773773058515322": "2053018.519773773058515322",
		"18446744073709551616":      "18.446744073709551616", // 2^64 — через перенос в старшее слово
		"340282366920938463463374607431768211455": "340282366920938463463.374607431768211455", // 2^128-1
	}
	for in, eth := range cases {
		w, ok := ParseWei(in)
		if !ok || w.String() != in || w.ETH() != eth {
			t.Errorf("%s: ok=%v str=%s eth=%s", in, ok, w.String(), w.ETH())
		}
	}
	for _, bad := range []string{"", "-1", "1.5", "12a", "340282366920938463463374607431768211456"} {
		if _, ok := ParseWei(bad); ok {
			t.Errorf("%q должен отклоняться", bad)
		}
	}
	// Сверка со math/big на случайных числах.
	r := rand.New(rand.NewPCG(1, 2))
	for i := 0; i < 20000; i++ {
		hi, lo := new(big.Int).SetUint64(r.Uint64()), new(big.Int).SetUint64(r.Uint64())
		b := new(big.Int).Or(new(big.Int).Lsh(hi, 64), lo)
		b.Rsh(b, uint(r.IntN(128))) // случайная длина: от 1 до 128 бит
		w, ok := ParseWei(b.String())
		if !ok || w.String() != b.String() {
			t.Fatalf("%s → %v %s", b, ok, w.String())
		}
	}
}
