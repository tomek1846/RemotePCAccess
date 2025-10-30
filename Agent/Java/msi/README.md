# Budowa instalatora MSI dla RemoteAccesor

Poniższe kroki przygotują pełny instalator MSI z interfejsem w stylu klasycznych kreatorów Windows, opcją wyboru komponentu (Panel/Agent) oraz dodatkowymi ustawieniami (skrót na pulpicie, automatyczne uruchomienie).

## Wymagania

* System Windows 10 lub nowszy.
* Zainstalowany [WiX Toolset 3.11+](https://wixtoolset.org/) z dodanymi do zmiennej `PATH` poleceniami `candle.exe` oraz `light.exe`.
* Zainstalowana Java 17+ (tak jak przy standardowej kompilacji projektu).

## Kroki

1. Zbuduj moduł Java i wygeneruj pliki wykonywalne:

   ```powershell
   mvn -f Agent/Java/pom.xml clean package
   ```

   Po kompilacji w katalogu `Agent/Java/target/msi/payload` pojawią się wszystkie pliki wymagane przez instalator MSI.

2. Uruchom skrypt budujący pakiet MSI:

   ```powershell
   cd Agent/Java/msi
   ./build-msi.ps1
   ```

3. Gotowy instalator znajdziesz w katalogu `Agent/Java/target/msi/out` pod nazwą `RemoteAccesor-ALL-<wersja>.msi`. Skrypt automatycznie kopiuje również ten plik do folderu dystrybucyjnego `Agent/Agents/WINDOWS`.

## Funkcje instalatora

* Wybór komponentu do instalacji: Panel administracyjny (domyślnie włączony) lub Agent zdalny.
* Automatyczne utworzenie skrótu Panelu na pulpicie (jeśli komponent Panelu został zainstalowany).
* Automatyczne uruchomienie wybranego komponentu po zakończeniu instalacji (Agent uruchamia się zawsze, Panel – gdy użytkownik zaznaczy odpowiednią opcję).
* Obsługa modyfikacji, naprawy oraz odinstalowania z poziomu "Aplikacje i funkcje" systemu Windows.

W razie potrzeby szablon WiX znajduje się w `Agent/Java/src/main/wix/RemoteAccesorInstaller.wxs` i można go dostosować do dodatkowych wymagań (np. zmiana wyglądu kreatora, dodanie kolejnych funkcji itp.).
