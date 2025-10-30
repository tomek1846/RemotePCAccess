# Instalator MSI dla RemoteAccesor

Ten projekt zawiera definicję instalatora MSI przygotowanego w WiX Toolset. Instalator pozwala na wybór instalacji Panelu lub Agenta,
dodanie skrótu na pulpit oraz automatyczne uruchomienie komponentów po zakończeniu instalacji.

## Wymagania

* System Windows z zainstalowanym [WiX Toolset](https://wixtoolset.org/) 3.11 lub nowszym.
* JDK 17.
* Maven 3.9+.

## Budowanie

1. Zbuduj aplikację wraz z plikami EXE (tworzone przez Launch4j):

   ```powershell
   mvn -f Agent/Java/pom.xml clean package
   ```

2. Uruchom budowanie instalatora MSI na Windows:

   ```powershell
   mvn -f Agent/Java/pom.xml verify -Dwix.skip=false
   ```

   Wynikiem będzie plik `RemoteAccesor-<wersja>.msi` w katalogu `Agents/MSI/x64`.

## Zachowanie instalatora

* Ekran funkcji pozwala wybrać instalację Panelu lub Agenta.
* Podfunkcja „Skrót pulpitu” tworzy skrót Panelu na pulpicie.
* Panel może zostać uruchomiony po kliknięciu „Zakończ” (domyślnie opcja jest odznaczona).
* Agent uruchamia się automatycznie po zakończonej instalacji.
* Wpis pojawia się w „Aplikacje i funkcje” systemu Windows z możliwością naprawy i odinstalowania.

## Najczęstsze problemy

* Jeśli Maven zgłasza brak narzędzi WiX, upewnij się, że `candle.exe` i `light.exe` są dostępne w systemie i
  że polecenie uruchomiono z przełącznikiem `-Dwix.skip=false` na maszynie z Windows.
* W przypadku instalacji wyłącznie Agenta opcja uruchomienia Panelu jest ignorowana.
