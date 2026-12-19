#!/usr/bin/env bash
# Check a file of addresses through the Wallet Checker API. Requires only bash and curl.
#
#   export WC_API=https://example.com/api/v1
#   export WC_API_KEY=wc_...
#   ./check-file.sh addresses.txt          # new file
#   ./check-file.sh addresses.txt 123      # resume job 123 after an interruption
#
# The result is <name>-with-balance.csv.gz: only the addresses that have a balance.
set -eu
API="${WC_API:?Set the API URL: export WC_API=https://example.com/api/v1}"
KEY="${WC_API_KEY:?Set your API key: export WC_API_KEY=wc_...}"
FILE="${1:?Usage: ./check-file.sh addresses.txt}"
ID="${2:-}"
CHUNK=8388608
SIZE=$(wc -c < "$FILE" | tr -d ' ')

api() { curl -sS --retry 5 -H "X-API-Key: $KEY" -H 'Accept: application/json' "$@"; }
num() { sed -nE "s/.*\"$1\":\"?([0-9]+).*/\1/p"; }      # numeric field from a JSON response
str() { sed -nE "s/.*\"$1\":\"([^\"]*)\".*/\1/p"; }

if [ -z "$ID" ]; then
  R=$(api -H 'Content-Type: application/json' \
      -d "{\"filename\":\"$(basename "$FILE")\",\"size\":$SIZE}" "$API/jobs")
  ID=$(echo "$R" | num id)
  [ -n "$ID" ] || { echo "$R" >&2; exit 1; }
  echo "Job $ID (to resume after an interruption: $0 $FILE $ID)" >&2
fi

OFF=$(api "$API/jobs/$ID" | num uploaded)
[ -n "$OFF" ] || { echo "Job $ID not found" >&2; exit 1; }
while [ "$OFF" -lt "$SIZE" ]; do
  # Send a chunk starting at OFF; after an interruption the server replies 409 and reports where to continue from.
  R=$(tail -c +$((OFF + 1)) "$FILE" | head -c $CHUNK |
      api -X PUT -H 'Content-Type: application/octet-stream' --data-binary @- "$API/jobs/$ID/chunk?offset=$OFF") ||
      { sleep 5; R=$(api "$API/jobs/$ID"); }
  N=$(echo "$R" | num uploaded)
  [ -n "$N" ] || { echo; echo "$R" >&2; exit 1; }
  OFF=$N
  printf '\rUploaded %s of %s bytes' "$OFF" "$SIZE" >&2
done
echo >&2

while :; do
  R=$(api "$API/jobs/$ID")
  S=$(echo "$R" | str status)
  printf '\r%s: %s checked, %s with a balance   ' "$S" "$(echo "$R" | num lines)" "$(echo "$R" | num found)" >&2
  case "$S" in
    done) break ;;
    failed|expired) echo >&2; echo "$R" >&2; exit 1 ;;
  esac
  sleep 2
done

NAME=$(basename "$FILE"); NAME=${NAME%.gz}; NAME=${NAME%.*}
api -f -o "$NAME-with-balance.csv.gz" "$API/jobs/$ID/result"
echo; echo "Done: $NAME-with-balance.csv.gz" >&2
