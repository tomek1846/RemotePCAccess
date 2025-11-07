Option Explicit

Function SetText(propertyName, value)
  Session.Property(propertyName) = value
End Function

Dim lang
lang = Session.Property("SELECTED_LANGUAGE")
If lang = "" Then
  lang = "en-US"
End If

If lang = "pl-PL" Then
  SetText "LANG_BUTTON_NEXT", "Dalej >"
  SetText "LANG_BUTTON_BACK", "< Wstecz"
  SetText "LANG_BUTTON_CANCEL", "Anuluj"
    SetText "LANG_BUTTON_FINISH", "Zakoñcz"

  SetText "LANG_BRANDING_TAGLINE", "Nowoczesne zdalne wsparcie dla Twojego zespo³u."
  SetText "LANG_LANGUAGE_TITLE", "Wybierz jêzyk instalatora"
  SetText "LANG_LANGUAGE_DESCRIPTION", "Wska¿ jêzyk, którego chcesz u¿ywaæ podczas instalacji."
  SetText "LANG_LANGUAGE_LABEL", "Jêzyk:"

  SetText "LANG_ACCOUNT_TITLE", "Po³¹cz z kontem RemoteAccesor"
  SetText "LANG_ACCOUNT_DESCRIPTION", "Zaloguj siê do konta RemoteAccesor, aby kontynuowaæ."
  SetText "LANG_ACCOUNT_BROWSER_OPTION", "Logowanie w przegl¹darce"
  SetText "LANG_ACCOUNT_BROWSER_NOTE", "Zostanie otwarte okno przegl¹darki, aby dokoñczyæ logowanie."
  SetText "LANG_ACCOUNT_CODE_OPTION", "U¿yj kodu logowania"
  SetText "LANG_COMPAT_TITLE", "Zweryfikuj zgodnosc"
  SetText "LANG_COMPAT_DESCRIPTION", "Sprawdzilismy konfiguracje systemu, aby upewnic sie, ze RemoteAccesor bedzie dzialac plynnie."
  SetText "LANG_COMPAT_NOTE", "Mozesz kontynuowac instalacje, ale zalecamy spelnienie ponizszych wymagan dla najlepszego dzialania."
  SetText "LANG_COMPAT_JAVA_LABEL", "Srodowisko Java (wersja 17 lub nowsza)"
  SetText "LANG_COMPAT_OS_LABEL", "System operacyjny Windows"
  SetText "LANG_COMPAT_BADGE_OK", "SPELNIONE"
  SetText "LANG_COMPAT_BADGE_WARN", "WYMAGA DZIALANIA"
  SetText "LANG_COMPAT_STATUS_PENDING", "Trwa weryfikacja..."
  SetText "JAVA_STATUS_TEXT", "Trwa weryfikacja..."
  SetText "OS_STATUS_TEXT", "Trwa weryfikacja..."
  SetText "LANG_COMPAT_JAVA_OK", "Spelnione - wykryto Java [VERSION]."
  SetText "LANG_COMPAT_JAVA_OUTDATED", "Wymaga dzialania - wykryto Java [VERSION]. Wymagana jest wersja [MIN_VERSION] lub nowsza."
  SetText "LANG_COMPAT_JAVA_MISSING", "Nie znaleziono Java - zainstaluj Java 17 lub nowsza, aby w pelni korzystac z aplikacji."
  SetText "LANG_COMPAT_JAVA_BUTTON", "Pobierz Jave"
  SetText "LANG_COMPAT_OS_OK", "Spelnione - [OS_NAME] ([OS_VERSION]) jest wspierany."
  SetText "LANG_COMPAT_OS_OLD", "Wymaga dzialania - wykryto [OS_NAME] ([OS_VERSION]). Wymagany jest co najmniej Windows 7 SP1 lub nowszy."
  SetText "LANG_COMPAT_OS_UNKNOWN", "Nie mozna okreslic wersji systemu operacyjnego. Upewnij sie, ze korzystasz z Windows 7 SP1 lub nowszego."
  SetText "LANG_COMPAT_OS_BUTTON", "Dowiedz sie wiecej"
  SetText "LANG_COMPAT_TITLE", "Verify compatibility"
  SetText "LANG_COMPAT_DESCRIPTION", "We checked your system configuration to ensure RemoteAccesor runs smoothly."
  SetText "LANG_COMPAT_NOTE", "You can continue with the installation, but we recommend meeting the requirements below for the best experience."
  SetText "LANG_COMPAT_JAVA_LABEL", "Java runtime (version 17 or newer)"
  SetText "LANG_COMPAT_OS_LABEL", "Windows operating system"
  SetText "LANG_COMPAT_BADGE_OK", "MET"
  SetText "LANG_COMPAT_BADGE_WARN", "ACTION NEEDED"
  SetText "LANG_COMPAT_STATUS_PENDING", "Running checks..."
  SetText "JAVA_STATUS_TEXT", "Running checks..."
  SetText "OS_STATUS_TEXT", "Running checks..."
  SetText "LANG_COMPAT_JAVA_OK", "Requirement met - Java [VERSION] detected."
  SetText "LANG_COMPAT_JAVA_OUTDATED", "Needs attention - Java [VERSION] detected. Version [MIN_VERSION] or newer is required."
  SetText "LANG_COMPAT_JAVA_MISSING", "Java runtime not found - install Java 17 or newer to unlock all features."
  SetText "LANG_COMPAT_JAVA_BUTTON", "Download Java"
  SetText "LANG_COMPAT_OS_OK", "Requirement met - [OS_NAME] ([OS_VERSION]) is supported."
  SetText "LANG_COMPAT_OS_OLD", "Needs attention - [OS_NAME] ([OS_VERSION]) detected. Windows 7 SP1 or newer is required."
  SetText "LANG_COMPAT_OS_UNKNOWN", "We could not detect your Windows version. Make sure you are running Windows 7 SP1 or newer."
  SetText "LANG_COMPAT_OS_BUTTON", "Learn more"
  SetText "LANG_ACCOUNT_CODE_NOTE", "WprowadŸ jednorazowy kod logowania wygenerowany w portalu RemoteAccesor."
  SetText "LANG_ACCOUNT_CODE_LABEL", "Kod logowania:"
  SetText "LANG_ACCOUNT_CODE_ERROR", "Aby kontynuowaæ, podaj kod logowania."

  SetText "LANG_PRODUCT_TITLE", "Wybierz produkt do instalacji"
  SetText "LANG_PRODUCT_DESCRIPTION", "Wybierz, który komponent RemoteAccesor ma zostaæ zainstalowany na tym urz¹dzeniu."
  SetText "LANG_PRODUCT_AGENT", "RemoteAccesor Agent"
  SetText "LANG_PRODUCT_AGENT_DESC", "Lekki serwis umo¿liwiaj¹cy bezpieczny dostêp zdalny na zarz¹dzanych komputerach."
  SetText "LANG_PRODUCT_PANEL", "RemoteAccesor Panel"
  SetText "LANG_PRODUCT_PANEL_DESC", "Konsola administracyjna do nadzoru i sterowania flot¹ RemoteAccesor."

  SetText "LANG_INSTALLDIR_TITLE", "Wybierz folder instalacyjny"
  SetText "LANG_INSTALLDIR_DESCRIPTION", "Okreœl, gdzie ma zostaæ zainstalowany RemoteAccesor."
  SetText "LANG_INSTALLDIR_BROWSE", "Przegl¹daj..."

  SetText "LANG_VERIFY_TITLE", "Gotowe do instalacji"
  SetText "LANG_VERIFY_DESCRIPTION", "Kliknij Instaluj, aby rozpocz¹æ instalacjê."
  SetText "LANG_VERIFY_INSTALL", "Instaluj"

  SetText "LANG_EXIT_TITLE", "Instalacja zakoñczona"
  SetText "LANG_EXIT_DESCRIPTION_PANEL", "RemoteAccesor Panel zosta³ pomyœlnie zainstalowany."
  SetText "LANG_EXIT_DESCRIPTION_AGENT", "RemoteAccesor Agent zosta³ pomyœlnie zainstalowany."
  SetText "LANG_EXIT_LAUNCH", "Uruchom RemoteAccesor Panel"
  SetText "LANG_EXIT_STARTMENU", "Dodaj RemoteAccesor Panel do menu Start"
  SetText "LANG_EXIT_DESKTOP", "Utwórz skrót na pulpicie"

Else
  SetText "LANG_BUTTON_NEXT", "Next >"
  SetText "LANG_BUTTON_BACK", "< Back"
  SetText "LANG_BUTTON_CANCEL", "Cancel"
  SetText "LANG_BUTTON_FINISH", "Finish"

  SetText "LANG_BRANDING_TAGLINE", "Secure remote support for modern teams."
  SetText "LANG_LANGUAGE_TITLE", "Choose installer language"
  SetText "LANG_LANGUAGE_DESCRIPTION", "Select the language that will be used during this setup."
  SetText "LANG_LANGUAGE_LABEL", "Language:"

  SetText "LANG_ACCOUNT_TITLE", "Connect to RemoteAccesor"
  SetText "LANG_ACCOUNT_DESCRIPTION", "Sign in to your RemoteAccesor account to continue."
  SetText "LANG_ACCOUNT_BROWSER_OPTION", "Sign in with browser"
  SetText "LANG_ACCOUNT_BROWSER_NOTE", "A browser window will open to finish signing in."
  SetText "LANG_ACCOUNT_CODE_OPTION", "Use login code"
  SetText "LANG_ACCOUNT_CODE_NOTE", "Enter the one-time login code you generated in the RemoteAccesor portal."
  SetText "LANG_ACCOUNT_CODE_LABEL", "Login code:"
  SetText "LANG_ACCOUNT_CODE_ERROR", "Provide a login code to continue."

  SetText "LANG_PRODUCT_TITLE", "Select product to install"
  SetText "LANG_PRODUCT_DESCRIPTION", "Choose which RemoteAccesor component should be installed on this device."
  SetText "LANG_PRODUCT_AGENT", "RemoteAccesor Agent"
  SetText "LANG_PRODUCT_AGENT_DESC", "Lightweight service that enables secure remote access on managed computers."
  SetText "LANG_PRODUCT_PANEL", "RemoteAccesor Panel"
  SetText "LANG_PRODUCT_PANEL_DESC", "Administration console used to supervise and control your RemoteAccesor fleet."

  SetText "LANG_INSTALLDIR_TITLE", "Choose install folder"
  SetText "LANG_INSTALLDIR_DESCRIPTION", "Select where RemoteAccesor will be installed."
  SetText "LANG_INSTALLDIR_BROWSE", "Browse..."

  SetText "LANG_VERIFY_TITLE", "Ready to install"
  SetText "LANG_VERIFY_DESCRIPTION", "Click Install to begin the installation."
  SetText "LANG_VERIFY_INSTALL", "Install"

  SetText "LANG_EXIT_TITLE", "Installation complete"
  SetText "LANG_EXIT_DESCRIPTION_PANEL", "RemoteAccesor Panel has been installed successfully."
  SetText "LANG_EXIT_DESCRIPTION_AGENT", "RemoteAccesor Agent has been installed successfully."
  SetText "LANG_EXIT_LAUNCH", "Launch RemoteAccesor Panel"
  SetText "LANG_EXIT_STARTMENU", "Add RemoteAccesor Panel to Start menu"
  SetText "LANG_EXIT_DESKTOP", "Create desktop shortcut"
End If
