# Co jest prawdziwe, a co symulowane

[↑ README](../README.pl.md) · [English version](simulation.md)

Broker, kolejki, równoległe procesy, wyścig o towar, ponowienia i duplikaty są prawdziwe. Bank to pauza 250 ms albo 400 ms i błąd. Usługa „wyłączona” to warunek przed jej handlerem, dzięki czemu awaria jednego gościa nie zatrzymuje pozostałych.

## Proces, który pada po płatności

Proces, który „pada” po płatności, zatwierdza opłatę i pomija odpowiedź. Po prawdziwej awarii RabbitMQ doręczyłby też polecenie jeszcze raz, a dalszy ciąg zależy od inboxa. Przy włączonej „Ochronie przed duplikatami” kopia jest pomijana, więc bez outboxa odpowiedź i tak przepada. Przy wyłączonej kopia obciąża klienta drugi raz. Żeby to zobaczyć w laboratorium, włącz też „Powielanie wiadomości”.
