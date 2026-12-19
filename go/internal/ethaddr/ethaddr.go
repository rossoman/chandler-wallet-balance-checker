// Package ethaddr проверяет Ethereum-адреса и работает с балансами в wei (до 2^95).
//
// Адрес — 20 байт в hex, с префиксом 0x или без. Если в адресе смешан регистр,
// он обязан совпадать с контрольной суммой EIP-55; адрес целиком в одном регистре
// контрольной суммы не несёт и принимается как есть.
package ethaddr

import (
	"encoding/hex"
	"math/bits"
	"strings"

	"golang.org/x/crypto/sha3"
)

// Parse возвращает 20 байт адреса и его каноническую запись (EIP-55).
func Parse(input string) (addr [20]byte, checksummed string, ok bool) {
	s := strings.TrimSpace(input)
	if len(s) == 42 && (s[:2] == "0x" || s[:2] == "0X") {
		s = s[2:]
	}
	if len(s) != 40 {
		return addr, "", false
	}
	if _, err := hex.Decode(addr[:], []byte(s)); err != nil {
		return addr, "", false
	}
	cs := Checksum(addr)
	lower, upper := strings.ToLower(s) == s, strings.ToUpper(s) == s
	if !lower && !upper && "0x"+s != cs {
		return addr, "", false // смешанный регистр с неверной контрольной суммой — опечатка
	}
	return addr, cs, true
}

// Looks — похоже ли на ETH-адрес по форме (чтобы отличать от BTC до полной проверки).
func Looks(input string) bool {
	s := strings.TrimSpace(input)
	return (len(s) == 42 && (s[:2] == "0x" || s[:2] == "0X")) || (len(s) == 40 && isHex(s))
}

func isHex(s string) bool {
	for i := 0; i < len(s); i++ {
		c := s[i]
		if !(c >= '0' && c <= '9' || c >= 'a' && c <= 'f' || c >= 'A' && c <= 'F') {
			return false
		}
	}
	return true
}

// Checksum — запись адреса по EIP-55.
func Checksum(addr [20]byte) string {
	h := hex.EncodeToString(addr[:])
	k := sha3.NewLegacyKeccak256()
	k.Write([]byte(h))
	sum := k.Sum(nil)
	out := []byte("0x" + h)
	for i := 0; i < 40; i++ {
		c := out[2+i]
		if c >= 'a' && c <= 'f' {
			nib := sum[i/2]
			if i%2 == 0 {
				nib >>= 4
			}
			if nib&0x0f >= 8 {
				out[2+i] = c - 32
			}
		}
	}
	return string(out)
}

// ---------- баланс в wei: 128-битное беззнаковое ----------

// Wei — 128-битное беззнаковое число (Hi·2^64 + Lo).
type Wei struct{ Hi, Lo uint64 }

// ParseWei разбирает десятичную строку; ok=false при не-цифрах или переполнении 128 бит.
func ParseWei(s string) (Wei, bool) {
	if s == "" || len(s) > 39 {
		return Wei{}, false
	}
	var w Wei
	for i := 0; i < len(s); i++ {
		c := s[i]
		if c < '0' || c > '9' {
			return Wei{}, false
		}
		// w = w*10 + d
		hiH, hiL := bits.Mul64(w.Hi, 10)
		loH, loL := bits.Mul64(w.Lo, 10)
		if hiH != 0 {
			return Wei{}, false
		}
		hi, carry := bits.Add64(hiL, loH, 0)
		if carry != 0 {
			return Wei{}, false
		}
		lo, c2 := bits.Add64(loL, uint64(c-'0'), 0)
		hi, carry = bits.Add64(hi, 0, c2)
		if carry != 0 {
			return Wei{}, false
		}
		w = Wei{hi, lo}
	}
	return w, true
}

// String — десятичная запись.
func (w Wei) String() string {
	if w.Hi == 0 {
		return uitoa(w.Lo)
	}
	// Делим на 10^19 (влезает в uint64): w = q·10^19 + r.
	const p19 = 10_000_000_000_000_000_000
	qHi := w.Hi / p19
	rHi := w.Hi % p19
	qLo, r := bits.Div64(rHi, w.Lo, p19)
	q := Wei{qHi, qLo}
	rs := uitoa(r)
	return q.String() + strings.Repeat("0", 19-len(rs)) + rs
}

// ETH — точная запись в эфирах (18 знаков после точки).
func (w Wei) ETH() string {
	s := w.String()
	if len(s) <= 18 {
		return "0." + strings.Repeat("0", 18-len(s)) + s
	}
	return s[:len(s)-18] + "." + s[len(s)-18:]
}

func uitoa(v uint64) string {
	var b [20]byte
	i := len(b)
	for {
		i--
		b[i] = byte('0' + v%10)
		v /= 10
		if v == 0 {
			break
		}
	}
	return string(b[i:])
}
