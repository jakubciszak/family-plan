# SMS w Family Plan

W WWW i aplikacji mobilnej:
- **Konto → Numer telefonu do SMS**: członek zespołu zapisuje lub usuwa swój numer. W **Ustawienia → Powiadomienia** włącza SMS. Numer jest deklarowany przez właściciela konta, a nie zweryfikowany przez operatora. Sprawdź z domownikami poprawność numerów przed uruchomieniem.
- **Zespoły → członkowie → SMS**: administrator aplikacji będący administratorem tego zespołu może wysłać wiadomość do wskazanego członka. Nie da się wpisać obcego numeru w formularzu wysyłki. Limit to jedna próba na wysyłającego na 60 sekund. Komunikat „przyjęto” nie jest potwierdzeniem doręczenia.
- **Zespoły → Automatyczne SMS-y**: dla każdej reguły ustaw treść i godzinę (domyślnie 17:00, Europe/Warsaw). Sam zapis nie wysyła testowej wiadomości. Wysyłka obejmuje tylko aktywnych członków tego zespołu z zapisanym numerem i włączonym kanałem SMS.

## Reguły

| Reguła | Warunek |
| --- | --- |
| Otwarte obowiązki na dziś | Przypisane otwarte wykonanie zadania zespołu zaplanowane na dziś. Status „wykonane, czeka na akceptację” nie jest otwarty. |
| Dostępne zadanie do wzięcia | Brak wykonanego zadania zespołu na dziś i dostępny typ zadania, który użytkownik może wziąć, z uwzględnieniem limitów i uprawnień. |
| Zagrożona seria | Aktywna reguła serii w zespole, kontynuacja do wczoraj i nieosiągnięty dzisiejszy próg. Nie przypomina również osobie, która oznaczyła dziś zadanie jako wykonane, ale jeszcze czeka na akceptację, lub ma wyłączone ostrzeżenia o serii. |

W oknie do 15 minut po wybranej godzinie (nie później niż 21:59) harmonogram sprawdza aktualny stan, bez nadrabiania wiadomości po przerwie. Maksymalnie jedna automatyczna próba na osobę, rodzaj reguły i dzień, także gdy jest w kilku zespołach. Nie ma ponowienia po wyniku niepewnym: bramka mogła przyjąć żądanie przed przerwaniem połączenia. Próby rejestrują status i identyfikatory kont, bez numerów telefonu lub treści. Nie zakładamy doręczenia. Zapisane reguły nie zmieniają istniejącego harmonogramu powiadomień push ani matrycy innych zdarzeń.

## Uruchomienie

1. Wdróż kod i migracje z obu wyłącznikami ustawionymi na `0`.
2. Dodaj do konfiguracji serwera token SMSAPI z uprawnieniami do wysyłki i pole nadawcy zatwierdzone przez SMSAPI (odpowiednio `SMS_API_TOKEN` i `SMS_API_SENDER`). Nie zapisuj sekretu w repozytorium i nie używaj kredytów produkcyjnych w CI.
3. `SMS_API_ENABLED=1` udostępnia ręczną wysyłkę. Automatyzacja wymaga dodatkowo `SMS_REMINDERS_ENABLED=1` i włączenia konkretnych reguł w zespole. Kontener `cron` sprawdza je co minutę. W `docker compose` lokalnie harmonogram można uruchamiać poleceniem z punktu 4, bez włączania go w edytowanym środowisku testowym.
4. Najpierw wykonaj `php bin/console app:sms-reminders:run --dry-run` w ciągu 15 minut od godziny reguły; polecenie policzy kwalifikujących się odbiorców, bez kontaktu z SMSAPI i bez zapisywania prób. Sprawdź numer, stan konta oraz taryfę. Wiadomości z polskimi znakami mogą zajmować więcej niż jeden płatny segment. Dopiero po świadomej decyzji włącz wysyłkę dla rzeczywistej rodziny.

Ustaw `SMS_API_ENABLED=0`, aby wyłączyć całą wysyłkę; `SMS_REMINDERS_ENABLED=0` zatrzymuje tylko reguły. Po zmianie zmiennych odtwórz odpowiednie usługi.
