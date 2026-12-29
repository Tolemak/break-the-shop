# What is real and what is simulated

[↑ README](../README.md) · [Polska wersja](simulation.pl.md)

The broker, the queues, the parallel workers, the race for stock, the retries and the duplicates are real. The bank is a pause of 250 ms, or 400 ms and an error. A service that is "down" is a check in front of its handler, so one visitor's outage does not stop the others.

## A worker that dies after the payment

A worker that "dies" after the payment commits the charge and skips the reply. After a real crash RabbitMQ would also deliver the command again, and what happens next depends on the inbox. With "Protection against duplicates" on, the copy is ignored, so without the outbox the reply is still lost. With it off, the copy charges the customer a second time. To see that in the lab, add "Duplicate messages".
