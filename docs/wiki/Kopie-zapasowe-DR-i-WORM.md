# Kopie zapasowe, DR i WORM

Backup operacyjny, disaster recovery i archiwum badania są trzema powiązanymi, ale różnymi procesami. Backup służy przywróceniu usługi, DR potwierdza osiągalne RPO/RTO, a WORM zabezpiecza niezmienny obiekt i jego retencję.

## Zakres backupu operacyjnego

Komenda `clinic:backup` tworzy:

- PostgreSQL custom dump;
- archiwum prywatnego `storage/app`;
- envelope-encrypted artefakty;
- manifest z wydaniem, nazwą bazy, fingerprintem `APP_KEY`, identyfikatorem escrow, konfiguracją off-site i sumami kontrolnymi;
- `manifest.sha256`.

Plaintext powstaje wyłącznie w scratch i jest usuwany po operacji. Produkcja wymaga memory-backed scratch, zwykle tmpfs `/run/clinic-backup-scratch`, oraz zewnętrznego KMS drivera `process` z jawnie skonfigurowanymi argv dla wrap/unwrap.

## Wymagania przed backupem

- `DB_CONNECTION=pgsql`;
- prawidłowy `APP_KEY` i identyfikator jego escrow;
- zdefiniowany provider szyfrowania;
- KMS key version zgodny z zakwalifikowanym provider evidence;
- skonfigurowane i wykonywalne komendy wrap/unwrap;
- publiczny klucz weryfikacji receipt KMS;
- prywatny, pusty i memory-backed scratch;
- wystarczające miejsce w stagingu zaszyfrowanego backupu.

Test konfiguracji bez zapisu:

```bash
php artisan clinic:backup --dry-run
```

Wykonanie:

```bash
php artisan clinic:backup
```

Komenda wypisuje `backup_id`. Nie przesyłaj backupu niezabezpieczonym kanałem i nie traktuj lokalnego katalogu jako kopii off-site.

## Off-site i immutable receipt

Po skopiowaniu całego zaszyfrowanego artefaktu do zadeklarowanego repozytorium operator uzyskuje receipt dostawcy związany z remote manifest hash, wersją obiektu, Object Lock i terminem retencji.

```bash
php artisan clinic:backup-offsite-receipt BACKUP_ID \
  --provider-receipt-id=RECEIPT-ID \
  --object-version-id=OBJECT-VERSION \
  --replication-evidence-id=REPLICATION-EVIDENCE \
  --remote-manifest-sha256=SHA256 \
  --retain-until=2036-07-13T00:00:00Z \
  --provider-signature=BASE64-ED25519-SIGNATURE \
  --confirm=RECORD-OFFSITE-RECEIPT
```

System weryfikuje podpis Ed25519 i powiązanie checksum. Identyfikator receipt wpisany ręcznie bez poprawnego podpisu nie przechodzi kontroli.

## Restore

Restore jest celowo odrzucany przy `APP_ENV=production`. Musi działać w izolowanym recovery environment, na pustej bazie PostgreSQL i pustym `storage/app`.

Najpierw dry-run:

```bash
php artisan clinic:restore BACKUP_ID --dry-run
```

Dry-run sprawdza checksumy, off-site receipt, fingerprint i escrow `APP_KEY`, bezpieczeństwo wpisów tar oraz puste cele. Zwrócony token potwierdzenia jest wymagany do właściwego odtworzenia:

```bash
php artisan clinic:restore BACKUP_ID \
  --confirm=RESTORE:BACKUP_ID
```

Po restore aplikacja weryfikuje każdy tenant audit chain. Nie promuj recovery environment przed pełnym smoke, reconciliation kolejek/outboxów i zatwierdzonym cutoverem.

## RPO i RTO

Domyślne cele przykładowe w konfiguracji produkcyjnej to RPO 60 minut i RTO 240 minut, ale muszą wynikać z BIA/SLA i być potwierdzone pomiarem. Samo wpisanie wartości `ECRF_DR_RPO_MINUTES` i `ECRF_DR_RTO_MINUTES` nie jest dowodem ich osiągnięcia.

Status DR:

```bash
php artisan clinic:dr-drill status --json
```

Próba DR obejmuje co najmniej:

1. wybór zweryfikowanego backupu i punktu odtworzenia/PITR;
2. restore do izolowanego środowiska;
3. test migracji, aplikacji, storage i audytu;
4. pomiar RPO/RTO;
5. smoke kluczowych procesów i integralności eksportu;
6. przygotowanie kanonicznego payloadu attestation;
7. niezależny podpis Ed25519 przez attestor inną osobę niż operator;
8. zapis evidence do łańcucha DR.

Przygotowanie podpisywanego payloadu:

```bash
php artisan clinic:dr-drill prepare \
  --backup-id=BACKUP_ID \
  --recovery-point=2026-07-13T08:00:00Z \
  --started-at=2026-07-13T08:05:00Z \
  --completed-at=2026-07-13T09:10:00Z \
  --environment-id=recovery-2026-07 \
  --restore-evidence-id=EVIDENCE-RESTORE \
  --audit-evidence-id=EVIDENCE-AUDIT \
  --operator-id=OPS-USER \
  --attestation-id=ATTESTATION-ID \
  --attestor-id=QA-USER \
  --attested-at=2026-07-13T09:30:00Z \
  --json
```

Następnie użyj tych samych wartości i dodaj `--attestation-signature` oraz `--confirm=RECORD-DR-DRILL` w akcji `record`. Nie podpisuj ponownie sformatowanego JSON; podpis obejmuje dokładne kanoniczne bajty zwrócone przez `prepare --json`.

## Archiwum badania i WORM

Archiwizacja badania wymaga odrębnego kontrolowanego eksportu po formalnym closeout i bieżącym database lock. Archive checkpoint wiąże:

- właściwy pełny eksport i jego manifest;
- audit cutoff oraz lock generation;
- zatwierdzoną politykę retencji `clinical_data_archive`;
- provider/object/version/receipt;
- Object Lock w trybie `COMPLIANCE` i `retain_until`;
- zweryfikowany podpis receipt.

Skąd wziąć podpis i jak ustawić archiwum, opisuje strona [Retencja, legal hold i archiwizacja](Retencja-legal-hold-i-archiwizacja).

Archive request przygotowuje maker po ponownym uwierzytelnieniu, a zatwierdza inna uprawniona osoba. Dopiero wtedy status może przejść z Closed do Archived.

## Legal hold i dyspozycja

Aktywny legal hold ma pierwszeństwo przed purge i planowym zniszczeniem. `clinic:retention-review` tworzy niedestrukcyjną worklistę; nie usuwa danych automatycznie. Staging integration purge pomija wiadomości chronione holdem i zachowuje hash, metadata oraz audit event.

## Cykliczne kontrole

- codziennie: świeżość zweryfikowanego backupu, błędy transferu i stan Object Lock;
- po każdym wydaniu: backup przed migracją i kontrolowany restore dry-run;
- okresowo: pełny restore oraz DR drill w terminie `ECRF_DR_DRILL_MAX_AGE_DAYS`;
- po zmianie KMS/APP_KEY/storage: test odtworzenia i aktualizacja evidence;
- przed końcem retencji: legal hold review i zatwierdzona decyzja dyspozycji;
- stale: alert, jeżeli backup, receipt, DR evidence lub health URL przekroczy próg.
