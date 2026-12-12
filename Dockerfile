FROM debian:trixie-slim
LABEL io.modelcontextprotocol.server.name="io.github.bubu-brain-com/bubu-data"
LABEL org.opencontainers.image.source="https://github.com/bubu-brain-com/bubu-data"

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
       ca-certificates python3 php8.4-cli php8.4-cgi \
       php8.4-sqlite3 php8.4-mbstring php8.4-curl \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app
COPY bubu-data/ ./bubu-data/
COPY private/config.example.php ./private/config.example.php
COPY runtime/mcp-stdio.py runtime/mcp-sandbox.php ./runtime/

ENV PYTHONDONTWRITEBYTECODE=1 PYTHONUNBUFFERED=1
USER 65532:65532
CMD ["python3", "/app/runtime/mcp-stdio.py"]
