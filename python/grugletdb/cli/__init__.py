# SPDX-License-Identifier: LGPL-3.0-only
"""Command-line tools of the Python port (counterparts of bin/*.php). Each module exposes main(argv) -> int, where argv
is the argument list without the program name."""
import json
import re


def pretty_json(value):
    """json_encode(JSON_PRETTY_PRINT) of PHP: four-space indent, escaped slashes and non-ASCII."""
    return json.dumps(value, indent=4, ensure_ascii=True).replace('/', '\\/')


def php_int(text):
    """PHP (int) cast of a string: the leading integer, else 0."""
    m = re.match(r'\s*[+-]?\d+', text)
    return int(m.group()) if m else 0
