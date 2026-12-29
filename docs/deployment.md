# Deployment

[↑ README](../README.md) · [Polska wersja](deployment.pl.md)

## Proxy and limits

The port listens on `127.0.0.1` only, so put a reverse proxy in front of it and set `TRUSTED_PROXIES=private_ranges`. The proxy has to set `X-Forwarded-For`. Without the variable every visitor has the proxy's address, so all of them share one request limit.

One address may read 200 times in 10 seconds, open 30 shops in 10 minutes, and each shop takes 40 actions a minute. The CPU limits in `compose.yaml` add up to 0.92 of a core.

## Monitoring

`GET /health` only says that the web server answers. Point a monitor at `GET /ready`, which also checks the six workers and RabbitMQ. It answers 200, or 503 with the names of what does not work:

```json
{"status":"unavailable","failed":["payment","rabbitmq"]}
```

Each worker refreshes its own file in `DATA_DIR` every few seconds, also when it is idle, and before every message it sends, so long work does not look like death. It counts as dead after 60 seconds of silence. The container touches `WEB_START_FILE` each time the web server starts. Only worker files newer than that count, and for the first minute the 503 says `starting` instead of `unavailable`. Without a valid start file the 503 names `web`. A start file or worker file dated more than 5 seconds ahead is not valid; less than that is accepted as a small clock correction. A deployment can wait for the 200.

The read limit covers `GET /ready` too. Over the limit it answers 429 with `Retry-After` in seconds, which says nothing about the workers.
