#!/usr/bin/env bash
# Call one MCP method. Usage: MCP_USER=.. MCP_PASSWORD=.. tests/e2e/mcp.sh METHOD [PARAMS_JSON]
set -euo pipefail
URL="${MCP_URL:-http://localhost:8348/wp-json/woo-marketplace/mcp}"
PARAMS="${2:-}"; [ -n "$PARAMS" ] || PARAMS='{}'
headers=$(mktemp); trap 'rm -f "$headers"' EXIT
call() { curl -sS -u "$MCP_USER:$MCP_PASSWORD" -H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' "$@" "$URL"; }
init=$(call -D "$headers" -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"e2e","version":"1"}}}')
session=$(awk 'tolower($1)=="mcp-session-id:"{print $2}' "$headers" | tr -d '\r')
if [ -z "$session" ]; then echo "$init"; exit 1; fi
call -H "Mcp-Session-Id: $session" -d "{\"jsonrpc\":\"2.0\",\"id\":2,\"method\":\"$1\",\"params\":$PARAMS}"
echo
