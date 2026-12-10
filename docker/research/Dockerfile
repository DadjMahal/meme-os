# D-013: the research worker in NATS mode. Same pinned base as the tools image (ADR-0027),
# plus the one official client it needs (ADR-0022: nats-py, never hand-written protocol).
FROM python:3.12-slim@sha256:5b5fe805d367f8f5a359ded6ab2652b7f9a206453ee6ee789c0045ba6ec15016

RUN pip install --no-cache-dir nats-py==2.9.0 "psycopg[binary]==3.2.3"

WORKDIR /workspace/services/research
