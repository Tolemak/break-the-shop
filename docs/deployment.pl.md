# Wdrożenie

[↑ README](../README.pl.md) · [English version](deployment.md)

## Proxy i limity

Port nasłuchuje tylko na `127.0.0.1`, więc postaw przed nim reverse proxy i ustaw `TRUSTED_PROXIES=private_ranges`. Proxy musi ustawiać `X-Forwarded-For`. Bez tej zmiennej każdy gość ma adres proxy, więc wszyscy dzielą jeden limit żądań.

Jeden adres może czytać 200 razy na 10 sekund i otworzyć 30 sklepów na 10 minut, a każdy sklep przyjmuje 40 działań na minutę. Limity CPU w `compose.yaml` sumują się do 0,92 rdzenia.

## Monitoring

`GET /health` mówi tylko, że serwer WWW odpowiada. Monitoring skieruj na `GET /ready`, które sprawdza też sześć procesów i RabbitMQ. Odpowiada 200 albo 503 z nazwami tego, co nie działa:

```json
{"status":"unavailable","failed":["payment","rabbitmq"]}
```

Każdy proces odświeża własny plik w `DATA_DIR` co kilka sekund, także gdy nie ma pracy, oraz przed wysłaniem każdej wiadomości, więc długa praca nie wygląda jak śmierć. Po 60 sekundach ciszy uchodzi za martwy. Kontener dotyka pliku `WEB_START_FILE` przy każdym starcie serwera WWW. Liczą się tylko pliki procesów nowsze od niego, a przez pierwszą minutę 503 podaje `starting` zamiast `unavailable`. Bez poprawnego pliku startu 503 wymienia `web`. Plik startu lub procesu z datą ponad 5 sekund w przyszłości jest nieważny; mniejsza różnica uchodzi za drobną korektę zegara. Wdrożenie może czekać na 200.

Limit odczytów obejmuje też `GET /ready`. Po jego przekroczeniu przychodzi 429 z `Retry-After` w sekundach, co nic nie mówi o procesach.
