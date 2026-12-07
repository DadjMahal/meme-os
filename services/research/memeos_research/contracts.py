"""Python mirror of the canonical contracts (see contracts/events/v1)."""
import hashlib

MARKET_EVENT_SCHEMA_VERSION = 1


def derive_event_id(chain_id: str, source_id: str, source_event_id: str, revision: int) -> str:
    joined = "\x1f".join([chain_id, source_id, source_event_id, str(revision)])
    return hashlib.sha256(joined.encode()).hexdigest()
