# Workflow komunikacji w Family Plan

W osobnej zakładce **Workflow** widać tylko zespoły, którymi zalogowany użytkownik administruje. Na telefonie zakładka jest w menu **Więcej**. Przycisk **Pełny ekran** rozszerza edytor, a ustawienia bloku otwiera dwuklik lub przycisk „…” na bloku. Stare reguły SMS nadal są w **Zespołach**.

W widoku WWW administratora grupy można przeciągać bloki z palety na płótno, łączyć porty strzałkami, ustawiać bloki i zapisać ich układ wraz z połączeniami. Jeden start (harmonogram lub zdarzenie), segmenty z wyjściami „Pasuje” / „Nie pasuje”, akcje SMS/push i zakończenie tworzą graf bez pętli. Szkic może być niekompletny; niepodłączona gałąź kończy przebieg. Symulacja podświetla przebytą ścieżkę i pokazuje treść wiadomości na fikcyjnych danych, bez wysyłki. Starszy szkic liniowy otwiera się jako graf. Dotychczasowa wysyłka SMS i jej harmonogram pozostają bez zmian. Inspiracja: [Event Filter w Synerise](https://hub.synerise.com/docs/automation/conditions/client-event-filter-node/) oraz [segment jako punkt startowy](https://hub.synerise.com/use-cases/discount-for-app/).

## Docelowy model

- **Zdarzenie** to fakt biznesowy zapisany po skutecznej zmianie. Pierwsze kandydaty to istniejące task_execution.completed, points.awarded, zatwierdzenie zadania, zmiany planu dnia i wypłaty. Dokładne nazwy oraz kontekst należy zweryfikować u producenta. Nie zamieniamy odczytów, kliknięć ani telefonów i treści powiadomień w zdarzenia. Nie zastępujemy zapisu stanu event sourcingiem.
- **Harmonogram** też wytwarza zdarzenie, z datą lokalną i deterministycznym kluczem dla okna grupy. Start na zdarzeniu zwykle zaczyna od użytkownika, którego dotyczy fakt; start o konkretnej porze ocenia zapisany segment grupy. Nie zmieniamy niejawnie odbiorcy na całą rodzinę.
- **Koperta**: stabilny identyfikator, typ, wersja schematu, identyfikator grupy, opcjonalny identyfikator podmiotu, czas UTC i minimalne dozwolone parametry. Jeśli zdarzenia nie można jednoznacznie przypisać do grupy, nie rozsyłamy go do wszystkich grup. Nie używamy zdarzeń komunikacji do tworzenia cykli bez jawnej walidacji.
- **Segment** jest zapisanym, nazwanym predykatem bieżących danych albo faktów w oknie czasu. Negacja „nie wykonał od północy” wymaga granicy dnia i świadomego momentu sprawdzenia; sam brak zdarzenia nie jest triggerem. Bieżące filtry w szkicu są stałą listą, nie dowolnym kodem administratora.
- **Publikacja** osobno od zapisu szkicu. Publikowana rewizja jest niezmienna; administrator może ją zapauzować. Opóźniona akcja przed wykonaniem jeszcze raz sprawdza uprawnienia, przynależność do grupy i preferencje odbiorcy.
- **Niezawodne wykonanie** zaczyna się od zapisania faktu w tej samej transakcji co zmiana domenowa (outbox). Listener Doctrine postFlush jest mapą producentów, ale sam nie gwarantuje transakcyjnego zapisu zdarzenia. Runner rejestruje decyzję, zapisuje zamiar komunikacji i deduplikuje po wersji workflow, uruchomieniu, kroku i odbiorcy. Stan niepotwierdzony przez dostawcę nie wywołuje automatycznego ponowienia.
- **Kanały**: reuse mechanizmów Family Plan dla SMS i push. Limity, godziny ciszy, preferencje i wyjątki opiekuna sprawdzane przy wysyłce. Wyjątek opiekuna pozostaje grupowy. W historii zapisujemy powód decyzji i status przyjęcia przez operatora, nie zgadujemy doręczenia.

## Kolejność uruchomienia

1. Szkice i symulacja na danych przykładowych, bez integracji transportu.
2. Jeden adapter rzeczywistego zdarzenia z jednoznacznym teamId i jedna reguła czasowa pracująca w cieniu: suchy przebieg na rzeczywistych danych grupy, bez dostawy i bez pokazywania numerów.
3. Publikacja i audyt na testowej grupie, zachowując istniejące limity oraz preferencje. Przed zastąpieniem obecnego crona porównaj decyzje obu ścieżek i przełącz regułę tak, by nie mogły wysłać równolegle. Dopiero potem kolejne zdarzenia, własne segmenty i gałęzie typu czekaj / warunek / zakończ.

## Pierwsze publikowane workflow: SMS z harmonogramu

- Wspierany graf: **harmonogram → jeden segment przypomnienia → SMS na wyjściu „Pasuje”**, opcjonalnie „Nie pasuje” → Koniec. Segmenty: otwarte obowiązki, dostępne zadanie, zagrożona seria. Nieobsługiwane grafy można zapisywać i symulować, ale serwer odrzuca ich publikację.
- Publikacja zapisuje osobną rewizję wykonawczą. Edycja szkicu niczego nie zmienia w aktywnym workflow. Wstrzymanie odcina kolejne roszczenia do wysyłki, nie cofa SMS-u już zleconego. Właściciel publikacji musi nadal administrować grupą.
- Obsługuje ją istniejący cron z flagą SMS, na bieżących danych uprawnionych odbiorców i w istniejącym 15‑minutowym oknie czasu Warszawy; publikacja po starcie okna go nie nadrabia.
- Jedna aktywna publikacja na grupę i typ przypomnienia. Legacy i workflow nadal korzystają z **tego samego** trwałego klucza użytkownik + typ przypomnienia + dzień Warszawy, także między grupami. Pierwsze skuteczne zarezerwowanie próby wygrywa; przy tym samym czasie workflow jest sprawdzane przed legacy. Zapis publikacji nie wyłącza starszej reguły. Status nieznany nie uruchamia kolejnej próby.
- Zdarzenia, push, dowolne rozgałęzienia i segmenty nie uruchamiają się na żywo. Pierwszy kandydat na zdarzenie: zgłoszenie zadania do akceptacji przez przypisanego użytkownika, z zespołem wynikającym z zadania, czasem zapisu i odrębnym dniem wykonania; nie używać fallbacku do wszystkich grup.
