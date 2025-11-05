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
  SetText "LANG_BUTTON_FINISH", "Zakończ"

  SetText "LANG_LANGUAGE_TITLE", "Wybierz język instalatora"
  SetText "LANG_LANGUAGE_DESCRIPTION", "Wskaż język, którego chcesz używać podczas instalacji."
  SetText "LANG_LANGUAGE_LABEL", "Język:"

  SetText "LANG_ACCOUNT_TITLE", "Połącz z kontem RemoteAccesor"
  SetText "LANG_ACCOUNT_DESCRIPTION", "Zaloguj się do konta RemoteAccesor, aby kontynuować."
  SetText "LANG_ACCOUNT_BROWSER_OPTION", "Logowanie w przeglądarce"
  SetText "LANG_ACCOUNT_BROWSER_NOTE", "Zostanie otwarte okno przeglądarki, aby dokończyć logowanie."
  SetText "LANG_ACCOUNT_CODE_OPTION", "Użyj kodu logowania"
  SetText "LANG_ACCOUNT_CODE_NOTE", "Wprowadź jednorazowy kod logowania wygenerowany w portalu RemoteAccesor."
  SetText "LANG_ACCOUNT_CODE_LABEL", "Kod logowania:"
  SetText "LANG_ACCOUNT_CODE_ERROR", "Aby kontynuować, podaj kod logowania."

  SetText "LANG_PRODUCT_TITLE", "Wybierz produkt do instalacji"
  SetText "LANG_PRODUCT_DESCRIPTION", "Wybierz, który komponent RemoteAccesor ma zostać zainstalowany na tym urządzeniu."
  SetText "LANG_PRODUCT_AGENT", "RemoteAccesor Agent"
  SetText "LANG_PRODUCT_AGENT_DESC", "Lekki serwis umożliwiający bezpieczny dostęp zdalny na zarządzanych komputerach."
  SetText "LANG_PRODUCT_PANEL", "RemoteAccesor Panel"
  SetText "LANG_PRODUCT_PANEL_DESC", "Konsola administracyjna do nadzoru i sterowania flotą RemoteAccesor."

  SetText "LANG_INSTALLDIR_TITLE", "Wybierz folder instalacyjny"
  SetText "LANG_INSTALLDIR_DESCRIPTION", "Określ, gdzie ma zostać zainstalowany RemoteAccesor."
  SetText "LANG_INSTALLDIR_BROWSE", "Przeglądaj..."

  SetText "LANG_VERIFY_TITLE", "Gotowe do instalacji"
  SetText "LANG_VERIFY_DESCRIPTION", "Kliknij Instaluj, aby rozpocząć instalację."
  SetText "LANG_VERIFY_INSTALL", "Instaluj"

  SetText "LANG_EXIT_TITLE", "Instalacja zakończona"
  SetText "LANG_EXIT_DESCRIPTION_PANEL", "RemoteAccesor Panel został pomyślnie zainstalowany."
  SetText "LANG_EXIT_DESCRIPTION_AGENT", "RemoteAccesor Agent został pomyślnie zainstalowany."
  SetText "LANG_EXIT_LAUNCH", "Uruchom RemoteAccesor Panel"
  SetText "LANG_EXIT_STARTMENU", "Dodaj RemoteAccesor Panel do menu Start"
  SetText "LANG_EXIT_DESKTOP", "Utwórz skrót na pulpicie"

Else
  SetText "LANG_BUTTON_NEXT", "Next >"
  SetText "LANG_BUTTON_BACK", "< Back"
  SetText "LANG_BUTTON_CANCEL", "Cancel"
  SetText "LANG_BUTTON_FINISH", "Finish"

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
