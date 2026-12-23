#!/bin/sh
# PHP syntax check of every file. Run from the project folder: sh tools/lint.sh
bad=0
for f in $(find app public tests -name '*.php'); do
  out=$(php -l "$f" 2>&1) || { echo "$out"; bad=1; }
done
[ $bad -eq 0 ] && echo "lint: all PHP files OK"
exit $bad
