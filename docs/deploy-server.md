# Tidesight on a server of your own

On a VPS, a home server or in a container, Tidesight runs as one program: the collector, the dashboard and the jobs, with no web server module, no cron and no database to set up. It listens on one port, and the HTTPS server you already have passes a subdomain to it.

## Docker

```sh
docker run -d --name tidesight --restart unless-stopped \
  -p 127.0.0.1:8080:8080 -v tidesight:/data \
  -e TIDESIGHT_URL=https://stats.example.com \
  ghcr.io/tidesight-analytics/tidesight
docker logs tidesight        # the link that creates the first account
```

Or with Compose, together with [Caddy](https://caddyserver.com), which gets the HTTPS certificate by itself:

```yaml
services:
  tidesight:
    image: ghcr.io/tidesight-analytics/tidesight
    restart: unless-stopped
    environment:
      TIDESIGHT_URL: https://stats.example.com
    volumes: [tidesight:/data]
  caddy:
    image: caddy:2
    restart: unless-stopped
    command: caddy reverse-proxy --from stats.example.com --to tidesight:8080
    ports: ["80:80", "443:443"]
    volumes: [caddy:/data]
volumes: {tidesight: {}, caddy: {}}
```

Everything Tidesight keeps is in the volume `/data`: the databases, `tidesight.toml`, 14 nightly backups. To update: `docker compose pull && docker compose up -d`; without Compose, `docker pull ghcr.io/tidesight-analytics/tidesight && docker rm -f tidesight`, then the same `docker run` (the data stay in the volume).

## Without Docker

Python 3.11 or later, nothing else:

```sh
curl -L https://github.com/tidesight-analytics/tidesight/releases/latest/download/tidesight.tar.gz | tar xz
python3 app/serve.py --data ~/tidesight-data --url https://stats.example.com
```

It prints the link that creates the first account, and listens on `127.0.0.1:8080` (`--host`, `--port`). To have it start with the machine, as a systemd service (`/etc/systemd/system/tidesight.service`; replace `USER`):

```ini
[Unit]
Description=Tidesight
After=network-online.target

[Service]
User=USER
ExecStart=/usr/bin/python3 /home/USER/app/serve.py --data /home/USER/tidesight-data --url https://stats.example.com
Restart=always

[Install]
WantedBy=multi-user.target
```

```sh
sudo systemctl enable --now tidesight
```

New versions install themselves two days after they come out, or at once from the dashboard (**Update**, bottom left): Tidesight then starts again by itself with the new code. [How that works, and how to turn it off](deploy-dreamhost.md#9-updating). The folder `app/` must belong to the account that runs Tidesight.

## HTTPS in front

Browsers send visits from `https` pages to `https` addresses only, and Tidesight refuses passwords over plain HTTP. Any of these is enough:

**Caddy** (`Caddyfile`):

```
stats.example.com {
    reverse_proxy 127.0.0.1:8080
}
```

**nginx:**

```nginx
location / {
    proxy_pass http://127.0.0.1:8080;
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-For $remote_addr;
    proxy_set_header X-Forwarded-Proto $scheme;
    client_max_body_size 20m;
}
```

**Cloudflare Tunnel:** in the Zero Trust dashboard, give the tunnel a public hostname, `stats.example.com`, with the service `http://localhost:8080`.

The visitor's address comes from `X-Forwarded-For`. `tidesight.toml` believes it from this machine and private networks only (`rate_limit_proxies`): if your proxy has a public address, add that address there ([`configuration.md`](configuration.md)). Keep `127.0.0.1:` before the port in `-p 127.0.0.1:8080:8080`: through a port open to everyone, a client could write an address of its choice in that header.

## Commands

The jobs run by themselves. To run one by hand, or to see how things are:

```sh
cd app/server/python && python3 -m tidesight.jobs --config ~/tidesight-data/tidesight.toml status
docker exec -w /app/server/python tidesight python -m tidesight.jobs --config /data/tidesight.toml status
```

`setup-link` instead of `status` prints the link that creates the first account, `property add example.com` adds a website and prints its tag, and `property list` says what arrives.
