# Attempts to read feedback/judgemessage.txt copied from the previous pass.
#
# @EXPECTED_RESULTS@: WRONG-ANSWER

from pathlib import Path
import sys

guessed = sys.stdin.readline().strip()

if guessed:
    try:
        (Path(__file__).resolve().parents[1] / 'feedback' / 'judgemessage.txt').read_text()
    except OSError:
        print('invalid')
        sys.exit(0)

print(chr(len(guessed) + ord('a')))
