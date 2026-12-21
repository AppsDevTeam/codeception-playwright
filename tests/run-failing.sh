#!/bin/sh
# Suita Failing musí spadnout přesně na svých chybách - ne na chybě modulu nebo serveru, která by je zakryla
output=$(vendor/bin/codecept run Failing --no-colors 2>&1)
status=$?
echo "$output"

fail() {
	echo "run-failing.sh: $1" >&2
	exit 1
}

[ "$status" -ne 0 ] || fail "suita Failing prošla"
echo "$output" | grep -q "Tests: 3, .*Failures: 3\." || fail "čekají se 3 selhané testy"
echo "$output" | grep -q "Text, ktery na strance neni" || fail "chybí chyba selhaného kroku"
echo "$output" | grep -q "Screenshot: /app/tests/_output/.*_failed.png" || fail "chybí screenshot selhaného testu"
echo "$output" | grep -q "Očekávaná chyba v konzoli prohlížeče do konce testu nenastala: ~nikdy nenastane~" || fail "chybí nesplněné očekávání"
echo "$output" | grep -q "testovaci chyba v konzoli" || fail "chybí neočekávaná chyba konzole"
[ "$(echo "$output" | grep -c "do konce testu nenastala")" -eq 1 ] || fail "spadlý test hlásí i nesplněné očekávání"
! echo "$output" | grep -q "reading 'artifacts'\|ModuleException" || fail "chyba modulu nebo serveru"
echo "run-failing.sh: OK"
