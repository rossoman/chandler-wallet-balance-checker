// Package btcaddr проверяет Bitcoin-адреса mainnet — порт app/Support/BitcoinAddress.php.
//
//	P2PKH  (1...)        base58check, version 0x00
//	P2SH   (3...)        base58check, version 0x05
//	P2WPKH/P2WSH (bc1q…) bech32,  witness v0 (BIP-173)
//	P2TR и будущие (bc1p…) bech32m, witness v1+ (BIP-350)
package btcaddr

import (
	"crypto/sha256"
	"strconv"
	"strings"
)

const (
	base58Alphabet = "123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz"
	bech32Charset  = "qpzry9x8gf2tvdw0s3jn54khce6mua7l"
	hrp            = "bc"
	bech32Const    = 1
	bech32mConst   = 0x2BC830A3
)

var (
	b58index [256]int8
	b32index [256]int8
)

func init() {
	for i := range b58index {
		b58index[i] = -1
		b32index[i] = -1
	}
	for i := 0; i < len(base58Alphabet); i++ {
		b58index[base58Alphabet[i]] = int8(i)
	}
	for i := 0; i < len(bech32Charset); i++ {
		b32index[bech32Charset[i]] = int8(i)
	}
}

// Kind — компактный код типа адреса для индекса в памяти.
const (
	KindOther  byte = 0 // witness v1 не-taproot, v2…v16: хранится по строке
	KindP2PKH  byte = 1
	KindP2SH   byte = 2
	KindP2WPKH byte = 3
	KindP2WSH  byte = 4
	KindP2TR   byte = 5
)

// Result — нормализованный адрес, его тип и сырой хэш (20 или 32 байта).
// Адрес однозначно восстанавливается из (Kind, Hash), поэтому индекс хранит только их.
type Result struct {
	Address string
	Type    string
	Kind    byte
	HashLen uint8
	Hash    [32]byte
}

func withHash(r Result, kind byte, h []byte) Result {
	r.Kind = kind
	r.HashLen = uint8(copy(r.Hash[:], h))
	return r
}

func isSegwitPrefix(s string) bool {
	return len(s) >= 3 && (s[0] == 'b' || s[0] == 'B') && (s[1] == 'c' || s[1] == 'C') && s[2] == '1'
}

// Normalize приводит адрес к каноничному виду для поиска (bech32 — нижний регистр).
func Normalize(input string) string {
	s := strings.TrimSpace(input)
	if isSegwitPrefix(s) {
		return strings.ToLower(s)
	}
	return s
}

// Parse возвращает нормализованный адрес и тип; ok=false — адрес невалиден.
func Parse(input string) (Result, bool) {
	s := strings.TrimSpace(input)
	if s == "" || len(s) > 90 {
		return Result{}, false
	}
	if isSegwitPrefix(s) {
		return parseSegwit(s)
	}
	return parseBase58(s)
}

func parseBase58(s string) (Result, bool) {
	if len(s) < 26 || len(s) > 35 {
		return Result{}, false
	}

	// 35 символов base58 ≤ 26 байт.
	var buf [32]byte
	for i := 0; i < len(s); i++ {
		v := b58index[s[i]]
		if v < 0 {
			return Result{}, false
		}
		carry := int(v)
		for j := len(buf) - 1; j >= 0; j-- {
			carry += 58 * int(buf[j])
			buf[j] = byte(carry)
			carry >>= 8
		}
		if carry != 0 {
			return Result{}, false
		}
	}

	// Убираем ведущие нули числа и добавляем нули за каждую ведущую '1'.
	start := 0
	for start < len(buf) && buf[start] == 0 {
		start++
	}
	zeros := 0
	for zeros < len(s) && s[zeros] == '1' {
		zeros++
	}
	decodedLen := zeros + len(buf) - start
	if decodedLen != 25 {
		return Result{}, false
	}
	var raw [25]byte
	copy(raw[zeros:], buf[start:])

	first := sha256.Sum256(raw[:21])
	second := sha256.Sum256(first[:])
	if second[0] != raw[21] || second[1] != raw[22] || second[2] != raw[23] || second[3] != raw[24] {
		return Result{}, false
	}

	switch raw[0] {
	case 0x00:
		return withHash(Result{Address: s, Type: "p2pkh"}, KindP2PKH, raw[1:21]), true
	case 0x05:
		return withHash(Result{Address: s, Type: "p2sh"}, KindP2SH, raw[1:21]), true
	}
	return Result{}, false
}

func parseSegwit(s string) (Result, bool) {
	lower := strings.ToLower(s)
	if lower != s && strings.ToUpper(s) != s {
		return Result{}, false // смешанный регистр запрещён BIP-173
	}
	s = lower

	pos := strings.LastIndexByte(s, '1')
	if s[:pos] != hrp {
		return Result{}, false
	}
	dataPart := s[pos+1:]
	if len(dataPart) < 6 {
		return Result{}, false
	}

	data := make([]byte, len(dataPart))
	for i := 0; i < len(dataPart); i++ {
		v := b32index[dataPart[i]]
		if v < 0 {
			return Result{}, false
		}
		data[i] = byte(v)
	}

	c := polymod(data)
	if c != bech32Const && c != bech32mConst {
		return Result{}, false
	}

	values := data[:len(data)-6]
	if len(values) == 0 {
		return Result{}, false
	}
	version := int(values[0])
	program, ok := convertBits(values[1:], 5, 8, false)
	if !ok || version > 16 || len(program) < 2 || len(program) > 40 {
		return Result{}, false
	}
	// v0 — только bech32, v1+ — только bech32m.
	if (version == 0) != (c == bech32Const) {
		return Result{}, false
	}

	l := len(program)
	switch {
	case version == 0 && l == 20:
		return withHash(Result{Address: s, Type: "p2wpkh"}, KindP2WPKH, program), true
	case version == 0 && l == 32:
		return withHash(Result{Address: s, Type: "p2wsh"}, KindP2WSH, program), true
	case version == 0:
		return Result{}, false
	case version == 1 && l == 32:
		return withHash(Result{Address: s, Type: "p2tr"}, KindP2TR, program), true
	default:
		return Result{Address: s, Type: "witness_v" + strconv.Itoa(version), Kind: KindOther}, true
	}
}

func polymod(data []byte) uint32 {
	gen := [5]uint32{0x3B6A57B2, 0x26508E6D, 0x1EA119FA, 0x3D4233DD, 0x2A1462B3}
	chk := uint32(1)
	step := func(v uint32) {
		top := chk >> 25
		chk = (chk&0x1FFFFFF)<<5 ^ v
		for i := 0; i < 5; i++ {
			if (top>>i)&1 == 1 {
				chk ^= gen[i]
			}
		}
	}
	// hrp expand
	for i := 0; i < len(hrp); i++ {
		step(uint32(hrp[i] >> 5))
	}
	step(0)
	for i := 0; i < len(hrp); i++ {
		step(uint32(hrp[i] & 31))
	}
	for _, v := range data {
		step(uint32(v))
	}
	return chk
}

func convertBits(data []byte, from, to uint, pad bool) ([]byte, bool) {
	acc, bits := uint32(0), uint(0)
	maxv := uint32(1)<<to - 1
	maxAcc := uint32(1)<<(from+to-1) - 1
	out := make([]byte, 0, len(data)*int(from)/int(to)+1)
	for _, v := range data {
		acc = (acc<<from | uint32(v)) & maxAcc
		bits += from
		for bits >= to {
			bits -= to
			out = append(out, byte(acc>>bits&maxv))
		}
	}
	if pad {
		if bits > 0 {
			out = append(out, byte(acc<<(to-bits)&maxv))
		}
	} else if bits >= from || acc<<(to-bits)&maxv != 0 {
		return nil, false
	}
	return out, true
}

// SatoshiToBTC — точная строка BTC без float.
func SatoshiToBTC(sat int64) string {
	whole := sat / 100_000_000
	frac := strconv.FormatInt(sat%100_000_000, 10)
	return strconv.FormatInt(whole, 10) + "." + strings.Repeat("0", 8-len(frac)) + frac
}
