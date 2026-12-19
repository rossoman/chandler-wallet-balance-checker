package btcaddr

import (
	"math"
	"testing"
)

// Те же векторы, что в tests/Unit/BitcoinAddressTest.php — поведение Go и PHP должно совпадать.
func TestValid(t *testing.T) {
	cases := map[string]string{
		"34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo":                             "p2sh",
		"1A1zP1eP5QGefi2DMPTfTL5SLmv7DivfNa":                             "p2pkh",
		"1111111111111111111114oLvT2":                                    "p2pkh",
		"1FeexV6bAHb8ybZjqQMjJrcCrHGW9sb6uF":                             "p2pkh",
		"bc1ql49ydapnjafl5t2cp9zqpjwe6pdgmxy98859v2":                     "p2wpkh",
		"BC1QL49YDAPNJAFL5T2CP9ZQPJWE6PDGMXY98859V2":                     "p2wpkh",
		"bc1qgdjqv0av3q56jvd82tkdjpy7gdp9ut8tlqmgrpmv24sq90ecnvqqjwvw97": "p2wsh",
		"bc1p0xlxvlhemja6c4dqv22uapctqupfhlxm9h8z3k2e72q4k9hcz7vqzk5jj0": "p2tr",
		"bc1zw508d6qejxtdg4y5r3zarvaryvaxxpcs":                           "witness_v2",
		"BC1SW50QGDZ25J":                                                 "witness_v16",
	}
	for addr, want := range cases {
		r, ok := Parse(addr)
		if !ok || r.Type != want {
			t.Errorf("%s: got %q ok=%v, want %q", addr, r.Type, ok, want)
		}
	}
}

func TestInvalid(t *testing.T) {
	for _, addr := range []string{
		"1FeexV6bAHb8ybZjqQMjJrcCrHGW9sb6uG",
		"bc1ql49ydapnjafl5t2cp9zqpjwe6pdgmxy98859v3",
		"bc1Ql49ydapnjafl5t2cp9zqpjwe6pdgmxy98859v2",
		"bc1qw508d6qejxtdg4y5r3zarvary0c5xw7kemeawh",
		"bc1p0xlxvlhemja6c4dqv22uapctqupfhlxm9h8z3k2e72q4k9hcz7vqh2y7hd",
		"bc1zw508d6qejxtdg4y5r3zarvaryvg6kdaj",
		"tb1qw508d6qejxtdg4y5r3zarvary0c5xw7kxpjzsx",
		"mipcBbFg9gMiCh81Kj8tqqdgoZub1ZJRfn",
		"0x742d35Cc6634C0532925a3b844Bc454e4438f44e",
		"", "hello", "1111111111111111111114oLvT3",
		"d-04e6ecf69c8b7672c0f2c73efa59539d",
		"zzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzz",
	} {
		if r, ok := Parse(addr); ok {
			t.Errorf("%s: expected invalid, got %q", addr, r.Type)
		}
	}
}

func TestNormalize(t *testing.T) {
	r, _ := Parse("BC1QL49YDAPNJAFL5T2CP9ZQPJWE6PDGMXY98859V2")
	if r.Address != "bc1ql49ydapnjafl5t2cp9zqpjwe6pdgmxy98859v2" {
		t.Fatal(r.Address)
	}
}

func TestSatoshi(t *testing.T) {
	for sat, want := range map[int64]string{
		24859759262947: "248597.59262947", 1: "0.00000001", 0: "0.00000000",
		math.MaxInt64: "92233720368.54775807",
	} {
		if got := SatoshiToBTC(sat); got != want {
			t.Errorf("%d: %s != %s", sat, got, want)
		}
	}
}

func BenchmarkParseBase58(b *testing.B) {
	for b.Loop() {
		Parse("34xp4vRoCGJym3xR7yCVPFHoCNxv4Twseo")
	}
}

func BenchmarkParseBech32(b *testing.B) {
	for b.Loop() {
		Parse("bc1qgdjqv0av3q56jvd82tkdjpy7gdp9ut8tlqmgrpmv24sq90ecnvqqjwvw97")
	}
}
