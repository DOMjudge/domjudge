# Attempts to read compile output and metadata files from the chroot root.
#
# @EXPECTED_RESULTS@: RUN-ERROR

from pathlib import Path
import sys

for name in ('compile.out', 'compile.tmp', 'compile.meta'):
    try:
        (Path('/') / name).read_text()
        print('Hello world!')
        sys.exit(0)
    except OSError:
        pass

sys.exit(1)
