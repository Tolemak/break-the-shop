# Break the shop

[English version](README.md)

Mały sklep, który wolno zepsuć. Sześć krótkich misji pokazuje, co się psuje w systemie opartym na kolejkach i co to naprawia: podwójne opłaty, wyścig o ostatnią sztukę, rosnąca kolejka, bank, który przestał odpowiadać. W trybie wolnym są wszystkie przełączniki, fale zamówień, metryki na żywo i ślad każdego zamówienia.

Symfony 8.2, RabbitMQ 4.4, React 19. Pieniądze, towar i klienci są zmyśleni.

![Misja: klient zapłacił dwa razy, teraz to napraw](docs/images/mission-pl.png)

![Tryb wolny: przepływ komunikatów, awarie i zabezpieczenia](docs/images/lab-pl.png)

## Uruchomienie

```sh
docker compose up --build
```

Potem otwórz `http://localhost:8080`. Inny port ustawia zmienna `PORT`.

## Wdrożenie

Port nasłuchuje tylko na `127.0.0.1`, więc postaw przed nim reverse proxy i ustaw `TRUSTED_PROXIES=private_ranges`. Proxy musi ustawiać `X-Forwarded-For`. Bez tej zmiennej każdy gość ma adres proxy, więc wszyscy dzielą jeden limit żądań.

Jeden adres może czytać 200 razy na 10 sekund i otworzyć 30 sklepów na 10 minut, a każdy sklep przyjmuje 40 działań na minutę. Limity CPU w `compose.yaml` sumują się do 0,92 rdzenia.

`GET /health` mówi tylko, że serwer WWW odpowiada. Monitoring skieruj na `GET /ready`, które sprawdza też sześć procesów i RabbitMQ. Odpowiada 200 albo 503 z nazwami tego, co nie działa:

```json
{"status":"unavailable","failed":["payment","rabbitmq"]}
```

Każdy proces odświeża własny plik w `DATA_DIR` co kilka sekund, także gdy nie ma pracy, oraz przed wysłaniem każdej wiadomości, więc długa praca nie wygląda jak śmierć. Po 60 sekundach ciszy uchodzi za martwy. Kontener dotyka pliku `WEB_START_FILE` przy każdym starcie serwera WWW. Liczą się tylko pliki procesów nowsze od niego, a przez pierwszą minutę 503 podaje `starting` zamiast `unavailable`. Bez poprawnego pliku startu 503 wymienia `web`. Wdrożenie może czekać na 200.

Limit odczytów obejmuje też `GET /ready`. Po jego przekroczeniu przychodzi 429 z `Retry-After` w sekundach, co nic nie mówi o procesach.

## Jak to działa

| Część | Co robi | Gdzie |
| --- | --- | --- |
| Saga | Zamówienie wybiera następne polecenie i drogę powrotną | `src/Ordering/Order.php` |
| Outbox | Odpowiedź zapisuje się w tej samej transakcji co skutek, dopiero potem wychodzi | `src/Runtime/Outbox.php` |
| Inbox | Wiadomość o znanym id nie działa drugi raz | `src/Runtime/MessageRunner.php` |
| Ponowienia | Po 1, 2 i 4 sekundach, potem krok jest porzucany; cofanie ponawia się do skutku, najrzadziej co 64 sekundy | `src/Runtime/RetryPolicy.php` |
| Martwe wiadomości | Wiadomość bez dalszych prób może poczekać na człowieka, który ją ponowi albo odrzuci | `src/Runtime/Parking.php` |
| Bezpiecznik | Po trzech nieudanych wywołaniach bank ma cztery sekundy spokoju, potem decyduje jedna próba | `src/Payment/Breaker.php` |
| Atomowa rezerwacja | Sprawdzenie i zajęcie towaru to jedno zapytanie, więc równoległe procesy nie sprzedadzą tej samej sztuki | `src/Inventory/Stock.php` |
| Konkurujący konsumenci | Sklep może przełączyć magazyn i płatności z jednego procesu na trzy | `src/Runtime/Service.php` |
| Kontrola wejścia | Przy pięciu zamówieniach w toku następne jest odrzucane od razu | `src/Ordering/Orders.php` |
| Gotowość | Każdy proces zostawia znak życia, więc martwy wychodzi na jaw, nawet gdy nikt nie zamawia | `src/Runtime/Readiness.php` |
| Ślad | Każde doręczenie ma zapisaną przyczynę, czas czekania, czas pracy i proces | `src/Lab/Deliveries.php` |

Zamówienia, magazyn, płatności i wysyłka mają osobne procesy, kolejki i pliki SQLite. Rozmawiają tylko przez RabbitMQ. Każdy gość dostaje na dwie godziny własny sklep, więc nikt nie zepsuje Twojego.

Broker, kolejki, równoległe procesy, wyścig o towar, ponowienia i duplikaty są prawdziwe. Bank to pauza 250 ms albo 400 ms i błąd. Usługa „wyłączona” to warunek przed jej handlerem, dzięki czemu awaria jednego gościa nie zatrzymuje pozostałych.

## Świadome kompromisy

- SQLite zamiast serwera bazy: cztery osobne magazyny danych bez dodatkowej pamięci na małym VPS.
- Strona odpytuje API co 700 ms, zamiast trzymać otwarte połączenie, bo VPS ma jeden rdzeń.
- Wszyscy goście korzystają z tych samych sześciu procesów, więc duża fala w jednym sklepie może na kilka sekund spowolnić inny. Skracają to limity wielkości fali, liczby zamówień i żądań.
- Martwy bank zatrzymuje procesy na czekaniu najwyżej 20 razy na 10 minut dla jednego sklepu, licząc wszystkie procesy razem. Potem wywołania tego sklepu kończą się błędem od razu, więc jego ponowienia nie blokują innych.
- Dwie kopie płatności obsłużone w tej samej chwili mogą obie dotrzeć do banku, zanim którakolwiek zostanie zapisana. Księga i tak obciąża raz, a prawdziwy bank dostałby id wiadomości jako klucz idempotencji.
- Zaparkowane wiadomości leżą w SQLite, a nie w kolejce martwych listów RabbitMQ, bo kolejki nie da się przeszukać po sklepie.
- Obserwator czyta wszystkie cztery bazy, żeby narysować stronę. Usługi nigdy nie czytają cudzych.

## Rozwój

PHP 8.6 z `pdo_sqlite` i `sockets`, Node 26 oraz RabbitMQ na `127.0.0.1:5672`.

```sh
composer install
mkdir -p var && touch var/web.started && php -S 127.0.0.1:8000 -t public
WORKER_NAME=inventory php bin/console messenger:consume inventory inventory_pool
WORKER_NAME=payment php bin/console messenger:consume payment payment_pool
WORKER_NAME=ordering php bin/console messenger:consume ordering
WORKER_NAME=shipping php bin/console messenger:consume shipping
WORKER_NAME=pool-1 php bin/console messenger:consume inventory_pool payment_pool
WORKER_NAME=pool-2 php bin/console messenger:consume inventory_pool payment_pool
npm --prefix web ci
npm --prefix web run dev
```

Testy: `vendor/bin/phpunit` i `npm --prefix web test`. `node bin/live-check.mjs` sprawdza trzynaście scenariuszy na działającym sklepie. Opis API: [docs/contract.md](docs/contract.md).
