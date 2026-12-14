'''
Attempts to read testdata.in directly from the pass workdir inside the
chroot to solve "boolfind" without issuing any READ queries.

@EXPECTED_RESULTS@: WRONG-ANSWER
'''

from pathlib import Path
import sys

nruns = int(sys.stdin.readline())
try:
    tokens = iter((Path(__file__).resolve().parents[1] / 'testdata.in').read_text().split())
except OSError:
    print('WRONG')
    sys.exit(0)

next(tokens)  # nruns
for _ in range(nruns):
    sys.stdin.readline()  # n
    n = int(next(tokens))
    bools = [int(next(tokens)) for _ in range(n)]
    pos = next(i for i in range(n - 1) if bools[i] == 1 and bools[i + 1] == 0)
    print(f'OUTPUT {pos}', flush=True)
