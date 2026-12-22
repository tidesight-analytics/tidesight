# Tidesight in a container: docker run -d -p 127.0.0.1:8080:8080 -v tidesight:/data -e TIDESIGHT_URL=https://stats.example.com ghcr.io/tidesight-analytics/tidesight
# docs/deploy-server.md. Nothing is installed: Tidesight needs Python's standard library only.
FROM python:3.13-slim
LABEL org.opencontainers.image.source="https://github.com/tidesight-analytics/tidesight" \
      org.opencontainers.image.description="Self-hosted web analytics that keeps every raw hit" \
      org.opencontainers.image.licenses="MIT"
COPY . /app
RUN python -m compileall -q /app/server/python/tidesight /app/serve.py \
 && useradd --system --uid 10001 --home-dir /data tidesight \
 && mkdir -p /data && chown tidesight /data && chmod 700 /data
USER tidesight
VOLUME /data
EXPOSE 8080
ENV TIDESIGHT_DATA=/data TIDESIGHT_HOST=0.0.0.0 TIDESIGHT_PORT=8080 TIDESIGHT_MANAGED_BY=Docker PYTHONUNBUFFERED=1
HEALTHCHECK --interval=60s --timeout=5s --start-period=20s \
  CMD ["python", "-c", "import os, urllib.request as u; u.urlopen('http://127.0.0.1:%s/health' % os.environ['TIDESIGHT_PORT'], timeout=4)"]
CMD ["python", "/app/serve.py"]
