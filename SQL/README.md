# Migracje systemu logowania

Aby uruchomić nowy system logowania, zastosuj schemat z pliku `authentication_schema.sql` w aktywnej bazie danych:

```sql
SOURCE SQL/authentication_schema.sql;
```

Po migracji sprawdź, czy istniejące rekordy w tabeli `agents` mają poprawnie ustawione tokeny. Następnie możesz przypisywać dostęp użytkownikom z panelu WWW.
