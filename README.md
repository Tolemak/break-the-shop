# Break the shop

[Polska wersja](README.pl.md)

A small shop you are allowed to break. Six short missions show what goes wrong in a system built on message queues and what fixes it: double charges, a race for the last piece, a growing queue, a bank that stops answering. A free lab has all the switches, bursts of orders, live metrics and a trace of every order.

Symfony 8.2, RabbitMQ 4.4, React 19. Money, goods and customers are made up.

![A mission: the customer paid twice, now fix it](docs/images/mission-en.png)

![The free lab with the message flow, faults and protections](docs/images/lab-en.png)

## Run

```sh
docker compose up --build
```

Then open `http://localhost:8080`. Set `PORT` to use another port.

## Deploy

The port listens on `127.0.0.1` only, so put a reverse proxy in front of it and set `TRUSTED_PROXIES=private_ranges`. The proxy has to set `X-Forwarded-For`. Without the variable every visitor has the proxy's address, so all of them share one request limit.

One address may read 200 times in 10 seconds, open 30 shops in 10 minutes, and each shop takes 40 actions a minute. The CPU limits in `compose.yaml` add up to 0.92 of a core.

`GET /health` only says that the web server answers. Point a monitor at `GET /ready`, which also checks the six workers and RabbitMQ. It answers 200, or 503 with the names of what does not work:

```json
{"status":"unavailable","failed":["payment","rabbitmq"]}
```

Each worker refreshes its own file in `DATA_DIR` every few seconds, also when it is idle, and before every message it sends, so long work does not look like death. It counts as dead after 60 seconds of silence. The container touches `WEB_START_FILE` each time the web server starts. Only worker files newer than that count, and for the first minute the 503 says `starting` instead of `unavailable`. Without a valid start file the 503 names `web`. A deployment can wait for the 200.

The read limit covers `GET /ready` too. Over the limit it answers 429 with `Retry-After` in seconds, which says nothing about the workers.

## How it works

| Part | What it does | Where |
| --- | --- | --- |
| Saga | The order decides the next command and the way back | `src/Ordering/Order.php` |
| Outbox | A reply is stored in the same transaction as its effect, then sent | `src/Runtime/Outbox.php` |
| Inbox | A message with a known id is not applied again | `src/Runtime/MessageRunner.php` |
| Retries | 1, 2 and 4 seconds, then the step is given up; an undo is retried until it works, at most every 64 seconds | `src/Runtime/RetryPolicy.php` |
| Dead letters | A message that ran out of retries can wait for a person, who sends it again or gives up | `src/Runtime/Parking.php` |
| Circuit breaker | After three failed calls the bank is left alone for four seconds, then one trial call decides | `src/Payment/Breaker.php` |
| Atomic reservation | Checking and taking stock is one statement, so parallel workers cannot sell the same piece | `src/Inventory/Stock.php` |
| Competing consumers | A shop can move inventory and payment from one worker to three | `src/Runtime/Service.php` |
| Admission control | With five orders in progress the next one is turned away at the door | `src/Ordering/Orders.php` |
| Readiness | Every worker leaves a sign of life, so a dead one is noticed even when nobody orders | `src/Runtime/Readiness.php` |
| Tracing | Every delivery is recorded with its cause, waiting time, work time and worker | `src/Lab/Deliveries.php` |

Ordering, inventory, payment and shipping each have their own worker, queue and SQLite file. They talk only through RabbitMQ. Every visitor gets a private shop for two hours, so nobody breaks yours.

The broker, the queues, the parallel workers, the race for stock, the retries and the duplicates are real. The bank is a pause of 250 ms, or 400 ms and an error. A service that is "down" is a check in front of its handler, so one visitor's outage does not stop the others.

## Accepted trade-offs

- SQLite instead of a database server: four isolated stores with no extra memory on a small VPS.
- The page polls every 700 ms instead of keeping a connection open, because the VPS has one core.
- All visitors share the six workers, so a big burst in one shop can slow another one down for a few seconds. Burst size, order count and request limits keep that short.
- A dead bank keeps the workers waiting at most 20 times in 10 minutes for one shop, counted for all of them together. After that the shop's calls fail at once, so its retries cannot block the others.
- Two copies of a payment handled at the same moment can both reach the bank before either is recorded. The ledger still charges once; a real bank would get the message id as an idempotency key.
- Parked messages are kept in SQLite, not in a RabbitMQ dead letter queue, because a queue cannot be searched by shop.
- The observer reads all four stores to draw the page. The services never read each other's.

## Develop

PHP 8.6 with `pdo_sqlite` and `sockets`, Node 26 and a RabbitMQ on `127.0.0.1:5672`.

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

Tests: `vendor/bin/phpunit` and `npm --prefix web test`. `node bin/live-check.mjs` runs thirteen scenarios against a running shop. The API is described in [docs/contract.md](docs/contract.md).
