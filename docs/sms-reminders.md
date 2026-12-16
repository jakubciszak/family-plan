# SMS w Family Plan

W WWW i aplikacji mobilnej:
- **Konto → Numer telefonu do SMS**: członek zespołu może zapisać, zmienić lub usunąć swój numer. W **Ustawienia → Powiadomienia** włącza SMS. Numer nie jest zweryfikowany przez operatora. Sprawdź z domownikami poprawność numerów przed uruchomieniem.
- **Zespoły → członkowie → SMS**: aktywny administrator tego zespołu może uzupełnić brakujący numer aktywnego członka, także bez roli superadministratora. Numer trafia do konta członka; administrator grupy nie może odczytać ani nadpisać zapisanego numeru. Zapis nie włącza powiadomień i nie wysyła wiadomości.
- Ręczna wysyłka z tego okna działa tylko na zapisany numer członka. Limit to jedna próba na wysyłającego na 60 sekund. Komunikat „przyjęto” nie jest potwierdzeniem doręczenia.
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

### GitHub Actions → Hostinger (produkcja)

Wydanie używa istniejącego repozytoryjnego sekretu `SMS_API_KEY`; nazwa zmiennej w aplikacji pozostaje `SMS_API_TOKEN`. Token nie trafia do obrazu ani do logów i jest przekazywany przez stdin, dopiero po zbudowaniu obrazu, przed standardowym odświeżeniem projektu przez Hostinger. Poprzednie wydania bez obsługi SMS są pomijane. Brak sekretu nie usuwa już zainstalowanego tokena.

Jednorazowa konfiguracja przed pierwszym wydaniem z SMS:

1. Na VPS utwórz dedykowane konto `familyplan-sms` bez sudo i bez logowania hasłem. Jego specjalny klucz publiczny skonfiguruj wyłącznie w trybie `restrict,command="/usr/bin/python3 -I /usr/local/lib/family-plan-sms/hostinger-sms-env.py"`. Skrypt skopiuj z repozytorium i pozostaw pod kontrolą roota. Katalog `/var/lib/family-plan-sms` ma należeć do tego konta, z uprawnieniami `0700`. Forced command zapisuje tylko plik `sms.env` z trybem `0600`; nie może uruchomić normalnej powłoki ani Dockera.
2. Ustaw prywatny klucz tego konta jako GitHub Actions secret `HOSTINGER_SMS_SSH_KEY`, a adres SSH i wcześniej zweryfikowaną linię known_hosts jako repository variables `HOSTINGER_SMS_SSH_HOST` i `HOSTINGER_SMS_SSH_KNOWN_HOSTS`. Nie używaj prywatnego klucza roota. Jeśli token jest ustawiony, a to połączenie nie działa, wydanie zakończy się przed wywołaniem aktualizacji kontenerów.
3. W aktualnie zapisanym projekcie Docker Managera zastosuj wyłącznie sekcje `env_file` z wersji produkcyjnej dla `app` i `cron`. Usuń z ich sekcji `environment` ewentualne wpisy `SMS_API_TOKEN`, które nadpisywałyby plik. Nie zastępuj całego projektu ani jego istniejącego `.env`. Waliduj Compose bez wyświetlania rozwiniętej konfiguracji. `worker` i `timetable-sync` nie dostają tokena.
4. `SMS_API_SENDER`, `SMS_API_ENABLED` i `SMS_REMINDERS_ENABLED` pozostają osobnymi ustawieniami na VPS. Domyślne `0` nie pozwoli na wysłanie żadnej wiadomości po samym wydaniu.

Usunięcie sekretu w GitHub nie cofa dostępu po stronie SMSAPI. Przy wycofaniu tokena usuń go również z VPS i unieważnij w SMSAPI. Nie drukuj pliku sekretu przy testach.

## SMS-y wymagane przez opiekuna

Funkcja jest domyślnie niedostępna dla wszystkich kont. Operator po niezależnym potwierdzeniu relacji opiekun–dziecko może utworzyć przydział dla konkretnej grupy. Nie należy traktować zwykłego członka jako dziecka ani tworzyć przydziału na podstawie nazwy konta. Ustaw datę wygaśnięcia najpóźniej na dzień osiągnięcia pełnoletności dziecka (początek dnia, czas polski). Nie przechowuj dokumentów w aplikacji ani w zgłoszeniach.

- Utwórz: `php bin/console app:guardian-sms:grant TEAM_ID GUARDIAN_ID CHILD_ID --verified --until=YYYY-MM-DD`.
- Cofnij: `php bin/console app:guardian-sms:grant TEAM_ID GUARDIAN_ID CHILD_ID --revoke`.
- Sam przydział nie włącza SMS-ów. Zalogowany opiekun zaznacza „Wymagaj SMS-ów w tej grupie” w oknie SMS danego dziecka. Przełącznik jest widoczny tylko dla zweryfikowanego opiekuna. Dziecko widzi na swoim koncie informację o wymaganym kanale.
- Przełącznik nie zmienia osobistej preferencji; odznaczenie przywraca jej zastosowanie w grupie, jeśli żaden inny zweryfikowany opiekun w tej grupie nie wymaga SMS-ów. Wygaśnięcie, cofnięcie, dezaktywacja konta lub utrata członkostwa unieważnia przydział. Ponowne dołączenie nie przywraca starego przydziału.
- Wymaganie dotyczy ręcznych SMS-ów od opiekuna oraz aktywnych reguł SMS zapisanych przez tego opiekuna, wyłącznie w grupie. Zmiana numeru nie przenosi wymagania na nowy numer: opiekun musi je włączyć ponownie. Nadal wymagany jest zapisany i potwierdzony z rodziną numer. Nie zmienia powiadomień push ani ustawień dorosłych. Nie włącza operatora, harmonogramu ani indywidualnych reguł.
