<?php

namespace App\Support;

use BackedEnum;

final class ClinicalLabels
{
    private const STATUSES = [
        'draft' => 'Wersja robocza',
        'startup' => 'Przygotowanie',
        'recruiting' => 'Rekrutacja',
        'active' => 'Aktywny',
        'inactive' => 'Nieaktywny',
        'suspended' => 'Wstrzymany',
        'database_locked' => 'Baza zablokowana',
        'closed' => 'Zamknięty',
        'archived' => 'Zarchiwizowany',
        'screened' => 'Po screeningu',
        'screen_failed' => 'Niezakwalifikowany',
        'enrolled' => 'Włączony',
        'randomized' => 'Po randomizacji',
        'withdrawn' => 'Wycofany',
        'completed' => 'Ukończony',
        'not_started' => 'Nierozpoczęty',
        'in_progress' => 'W toku',
        'signed' => 'Podpisany',
        'locked' => 'Zablokowany',
        'open' => 'Otwarte',
        'answered' => 'Z odpowiedzią',
        'resolved' => 'Rozwiązane',
        'pending' => 'Oczekuje',
        'accepted' => 'Przyjęte',
        'expired' => 'Wygasło',
        'published' => 'Opublikowany',
        'approved' => 'Zatwierdzony',
        'rejected' => 'Odrzucony',
        'invalidated' => 'Do ponownej weryfikacji',
        'queued' => 'W kolejce',
        'processing' => 'W przygotowaniu',
        'running' => 'W przygotowaniu',
        'failed' => 'Niepowodzenie',
        'received' => 'Odebrana',
        'quarantined' => 'Kwarantanna',
        'valid' => 'Poprawna',
        'invalid' => 'Niepoprawna',
        'applied' => 'Zastosowana',
        'exception' => 'Wymaga wyjaśnienia',
        'test' => 'Testy',
        'uat' => 'Testy akceptacyjne',
        'production' => 'Opublikowana',
        'overdue' => 'Po terminie',
        'triaged' => 'Wstępnie ocenione',
        'awaiting_verification' => 'Oczekuje na weryfikację',
        'released' => 'Zwolniona',
        'follow_up' => 'Dalsza obserwacja',
        'awaiting_ack' => 'Oczekuje na potwierdzenie',
        'ack' => 'Potwierdzona',
        'nack' => 'Odrzucona przez odbiorcę',
        'matched' => 'Uzgodnione',
        'available' => 'Dostępny',
        'assigned' => 'Przypisany',
        'used' => 'Użyty',
        'explanted' => 'Usunięty',
        'returned' => 'Zwrócony',
        'destroyed' => 'Zniszczony',
        'qualified' => 'Dopuszczony do użycia',
        'retired' => 'Wycofany z użycia',
        'collected' => 'Pobrana',
        'shipped' => 'Wysłana',
        'locally_validated' => 'Poprawna lokalnie',
        'pending_worm_evidence' => 'Oczekuje na potwierdzenie niezmienności',
        'worm_evidence_recorded' => 'Niezmienność potwierdzona',
        'planned' => 'Zaplanowana',
        'missed' => 'Pominięta',
        'not_done' => 'Niewykonana',
        'given' => 'Udzielona',
        'declined' => 'Odmowa',
    ];

    public const RECORD_CLASSES = [
        'clinical_data_archive' => 'Dane kliniczne i archiwum',
        'audit_evidence' => 'Historia zmian i operacji',
        'essential_documents' => 'Dokumenty istotne',
        'integration_evidence' => 'Dowody działania integracji',
        'safety_records' => 'Dane dotyczące bezpieczeństwa',
    ];

    private const ROLES = [
        'platform_admin' => 'Administrator platformy',
        'tenant_admin' => 'Administrator organizacji',
        'member' => 'Użytkownik',
        'sponsor_admin' => 'Administrator sponsora',
        'data_manager' => 'Menedżer danych',
        'monitor' => 'Monitor badania',
        'investigator' => 'Badacz',
        'study_coordinator' => 'Koordynator badania',
        'medical_coder' => 'Koder medyczny',
        'safety_officer' => 'Specjalista ds. bezpieczeństwa',
        'auditor' => 'Audytor',
        'read_only' => 'Tylko odczyt',
    ];

    private const TASKS = [
        'investigator_signature_required' => 'Wymagany podpis badacza',
        'lock_ready' => 'Formularz gotowy do blokady',
        'data_management_signature_required' => 'Wymagane zatwierdzenie danych',
        'data_entry_or_completion_required' => 'Uzupełnij lub zakończ formularz',
        'query_resolution_required' => 'Rozstrzygnij zapytanie do danych',
        'query_response_required' => 'Odpowiedz na zapytanie do danych',
        'review_reverification_required' => 'Ponów weryfikację danych źródłowych',
        'unlock_decision_required' => 'Podejmij decyzję o odblokowaniu',
    ];

    public static function status(string|BackedEnum|null $status): string
    {
        $value = self::value($status);

        return self::STATUSES[$value] ?? self::fallback($value);
    }

    /** Why a form scheduled for a participant was never filled in. */
    public static function exportType(string $type): string
    {
        return [
            'study_export' => 'Eksport całego badania',
            'subject_certified_copy' => 'Poświadczona kopia uczestnika',
            'privacy_rights_export' => 'Kopia danych na wniosek uczestnika',
        ][$type] ?? self::fallback($type);
    }

    public static function recordClass(string $class): string
    {
        return self::RECORD_CLASSES[$class] ?? self::fallback($class);
    }

    public static function formAbsence(string $status): string
    {
        return $status === 'missed' ? 'Pominięty' : 'Nie dotyczy';
    }

    public static function role(string|BackedEnum|null $role): string
    {
        $value = self::value($role);

        return self::ROLES[$value] ?? self::fallback($value);
    }

    public static function task(string $task): string
    {
        return self::TASKS[$task] ?? self::fallback($task);
    }

    private static function value(string|BackedEnum|null $value): string
    {
        return $value instanceof BackedEnum ? (string) $value->value : (string) $value;
    }

    private static function fallback(string $value): string
    {
        return ucfirst(str_replace('_', ' ', $value));
    }
}
