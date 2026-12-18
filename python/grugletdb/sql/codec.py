"""Catalog JSON: PHP Codec::encode/decode on top of the canonical encoder of python/grugletdb/storage/canonical_json.py."""
import json

from ..storage import canonical_json  # noqa: E402


def encode(value):
    return canonical_json.encode_bytes(value)


def decode(raw):
    return json.loads(raw)
