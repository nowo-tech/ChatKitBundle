#!/usr/bin/env sh
# Runs the legal hold and import lease tests (spec 028) on a server database. The tests DROP everything in it: the name
# of the database must have a `test`, `race` or `throwaway` part.
#
#   CHAT_KIT_RACE_DATABASE_URL='mysql://user:password@host:3306/race?serverVersion=8.4.0&charset=utf8mb4' sh .scripts/test-hold-databases.sh
#
# Run it once per server: MySQL 8.4, MySQL 9.7, MariaDB and PostgreSQL.
set -eu
: "${CHAT_KIT_RACE_DATABASE_URL:?Set CHAT_KIT_RACE_DATABASE_URL to a throwaway server database.}"
cd "$(dirname "$0")/.."
exec vendor/bin/phpunit --no-coverage --fail-on-skipped --filter 'ChatHold|ChatHeld|ChatImporterSweepTest|ChatChannelTrash|ChatImportedDirect|ChatImportHistory'
