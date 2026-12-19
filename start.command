#!/bin/sh
cd "$(dirname "$0")" || exit 1
php -r 'exit(extension_loaded("pdo_sqlite") ? 0 : 1);' || { echo "Требуется PHP 8.1+ с pdo_sqlite"; exit 1; }
open http://127.0.0.1:8782/
php -S 127.0.0.1:8782 -t public
