#!/usr/bin/env bash
# Phase 1 HTTP smoke test against a running server (default http://127.0.0.1:8000).
set -euo pipefail
BASE=${BASE:-http://127.0.0.1:8000}
JAR=$(mktemp); EMAIL="smoke$(date +%s)@example.com"
tok() { curl -s -b "$JAR" -c "$JAR" "$BASE$1" | grep -o 'name="csrf-token" content="[^"]*"' | sed 's/.*content="//;s/"$//'; }
T=$(tok /register)
curl -s -b "$JAR" -c "$JAR" -o /dev/null -w "register %{http_code} %{redirect_url}\n" -X POST "$BASE/register" --data-urlencode "_token=$T" --data-urlencode "name=Smoke Test" --data-urlencode "email=$EMAIL" --data-urlencode "password=supersecret123" --data-urlencode "password_confirmation=supersecret123"
curl -s -b "$JAR" -o /dev/null -w "dashboard %{http_code}\n" "$BASE/dashboard"
T=$(tok /dashboard)
H=(-b "$JAR" -c "$JAR" -H "X-CSRF-Token: $T" -H "Accept: application/json" -H "Content-Type: application/json")
P=$(curl -s "${H[@]}" -X POST "$BASE/api/v1/projects" -d '{"type":"design","preset":"instagram-post","title":"Smoke design"}'); echo "create: $P" | head -c 300; echo
UUID=$(echo "$P" | grep -o '"uuid":"[^"]*"' | head -1 | cut -d'"' -f4)
DOC=$(curl -s "${H[@]}" "$BASE/api/v1/projects/$UUID")
echo "$DOC" | head -c 200; echo
curl -s -b "$JAR" -o /dev/null -w "editor page %{http_code}\n" "$BASE/projects/$UUID/edit"
ffmpeg -loglevel error -y -f lavfi -i testsrc=duration=2:size=640x360:rate=25 -f lavfi -i sine=frequency=440:duration=2 -shortest -c:v libx264 -c:a aac /tmp/smoke.mp4
curl -s -b "$JAR" -H "X-CSRF-Token: $T" -H "Accept: application/json" -F "file=@/tmp/smoke.mp4" "$BASE/api/v1/media" | head -c 300; echo
curl -s -b "$JAR" -o /dev/null -w "media page %{http_code}\n" "$BASE/media"
curl -s -b "$JAR" -o /dev/null -w "projects page %{http_code}\n" "$BASE/projects"
curl -s -o /dev/null -w "csrf-missing %{http_code}\n" -b "$JAR" -H "Accept: application/json" -X POST "$BASE/api/v1/projects" -d '{}'
rm -f "$JAR"
