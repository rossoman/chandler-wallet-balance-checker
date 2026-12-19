#!/usr/bin/env bash
# Проверка файла адресов через API Wallet Checker. Нужны только bash и curl.
#
#   export WC_API=https://example.com/api/v1
#   export WC_API_KEY=wc_...
#   ./check-file.sh addresses.txt          # новый файл
#   ./check-file.sh addresses.txt 123      # докачать задание 123 после обрыва
#
# Результат — <имя>-with-balance.csv.gz: только адреса с балансом.
set -eu
API="${WC_API:?Укажите адрес API: export WC_API=https://example.com/api/v1}"
KEY="${WC_API_KEY:?Укажите ключ: export WC_API_KEY=wc_...}"
FILE="${1:?Укажите файл: ./check-file.sh addresses.txt}"
ID="${2:-}"
CHUNK=8388608
SIZE=$(wc -c < "$FILE" | tr -d ' ')

api() { curl -sS --retry 5 -H "X-API-Key: $KEY" -H 'Accept: application/json' "$@"; }
num() { sed -nE "s/.*\"$1\":\"?([0-9]+).*/\1/p"; }      # число из ответа по имени поля
str() { sed -nE "s/.*\"$1\":\"([^\"]*)\".*/\1/p"; }

if [ -z "$ID" ]; then
  R=$(api -H 'Content-Type: application/json' \
      -d "{\"filename\":\"$(basename "$FILE")\",\"size\":$SIZE}" "$API/jobs")
  ID=$(echo "$R" | num id)
  [ -n "$ID" ] || { echo "$R" >&2; exit 1; }
  echo "Задание $ID (докачать после обрыва: $0 $FILE $ID)" >&2
fi

OFF=$(api "$API/jobs/$ID" | num uploaded)
[ -n "$OFF" ] || { echo "Задание $ID не найдено" >&2; exit 1; }
while [ "$OFF" -lt "$SIZE" ]; do
  # Часть с позиции OFF; при обрыве сервер отвечает 409 и сам говорит, с какого места продолжать.
  R=$(tail -c +$((OFF + 1)) "$FILE" | head -c $CHUNK |
      api -X PUT -H 'Content-Type: application/octet-stream' --data-binary @- "$API/jobs/$ID/chunk?offset=$OFF") ||
      { sleep 5; R=$(api "$API/jobs/$ID"); }
  N=$(echo "$R" | num uploaded)
  [ -n "$N" ] || { echo; echo "$R" >&2; exit 1; }
  OFF=$N
  printf '\rЗагружено %s из %s байт' "$OFF" "$SIZE" >&2
done
echo >&2

while :; do
  R=$(api "$API/jobs/$ID")
  S=$(echo "$R" | str status)
  printf '\r%s: проверено %s, с балансом %s   ' "$S" "$(echo "$R" | num lines)" "$(echo "$R" | num found)" >&2
  case "$S" in
    done) break ;;
    failed|expired) echo >&2; echo "$R" >&2; exit 1 ;;
  esac
  sleep 2
done

NAME=$(basename "$FILE"); NAME=${NAME%.gz}; NAME=${NAME%.*}
api -f -o "$NAME-with-balance.csv.gz" "$API/jobs/$ID/result"
echo; echo "Готово: $NAME-with-balance.csv.gz" >&2
