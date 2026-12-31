# Deployment

[Polska wersja](deployment.pl.md) · [README](../README.md)

## Reverse proxy

The port listens on `127.0.0.1` only, so put a reverse proxy in front of it and set `TRUSTED_PROXIES=private_ranges`. The proxy has to set `X-Forwarded-For` and `X-Forwarded-Proto`. When it is `https`, the browser upgrades every request. Without `TRUSTED_PROXIES` every visitor has the proxy's address, so all of them share one request limit.

## CDN

Behind a CDN, add its address ranges after a comma, for example `TRUSTED_PROXIES=private_ranges,173.245.48.0/20`, or visitors are seen under the CDN's addresses and share their limits. Cloudflare lists all its ranges at <https://www.cloudflare.com/ips/>.

## Limits

One address may read 200 times in 10 seconds, open 30 shops in 10 minutes, and each shop takes 40 actions a minute. The CPU limits in `compose.yaml` add up to 0.92 of a core.
