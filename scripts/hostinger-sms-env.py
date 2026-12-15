#!/usr/bin/env python3
"""Forced SSH command: update only the Family Plan SMS token file from stdin."""

import os
from pathlib import Path
import re
import sys
import tempfile

TARGET = Path("/var/lib/family-plan-sms/sms.env")
TOKEN = re.compile(rb"[A-Za-z0-9._~+/-]{1,2048}={0,4}")


def install(stream, target: Path) -> None:
    raw = stream.read(2054)
    if not TOKEN.fullmatch(raw.removesuffix(b"\n")):
        raise ValueError("Invalid SMS token format")

    temporary = None
    try:
        with tempfile.NamedTemporaryFile(dir=target.parent, prefix=".sms-", delete=False) as handle:
            temporary = Path(handle.name)
            handle.write(b"SMS_API_TOKEN=" + raw.removesuffix(b"\n") + b"\n")
            handle.flush()
            os.fsync(handle.fileno())
        os.replace(temporary, target)
    finally:
        if temporary is not None:
            temporary.unlink(missing_ok=True)


if __name__ == "__main__":
    try:
        install(sys.stdin.buffer, TARGET)
    except (OSError, ValueError):
        print("Could not install Family Plan SMS token.", file=sys.stderr)
        sys.exit(1)
    print("Family Plan SMS token installed.")
