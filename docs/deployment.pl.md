# Wdrożenie

[English version](deployment.md) · [README](../README.pl.md)

## Reverse proxy

Port nasłuchuje tylko na `127.0.0.1`, więc postaw przed nim reverse proxy i ustaw `TRUSTED_PROXIES=private_ranges`. Proxy musi ustawiać `X-Forwarded-For` i `X-Forwarded-Proto`. Gdy w drugim jest `https`, strona każe przeglądarce zamieniać każde żądanie na https. Bez `TRUSTED_PROXIES` każdy gość ma adres proxy, więc wszyscy dzielą jeden limit żądań.

## CDN

Za CDN dopisz po przecinku zakresy jego adresów, na przykład `TRUSTED_PROXIES=private_ranges,173.245.48.0/20`, inaczej goście są widziani pod adresami CDN i dzielą ich limity. Cloudflare podaje wszystkie swoje zakresy na <https://www.cloudflare.com/ips/>.

## Limity

Jeden adres może czytać 200 razy na 10 sekund i otworzyć 30 sklepów na 10 minut, a każdy sklep przyjmuje 40 działań na minutę. Limity CPU w `compose.yaml` sumują się do 0,92 rdzenia.
