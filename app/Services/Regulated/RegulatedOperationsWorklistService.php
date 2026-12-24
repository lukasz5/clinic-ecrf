<?php

namespace App\Services\Regulated;

use App\Models\RegulatedAccessGrant;
use App\Models\RegulatedStudyProfile;
use App\Models\Study;
use App\Models\StudyMembership;
use App\Models\StudySite;
use App\Models\User;
use App\Services\Clinical\ClinicalAccessService;
use App\Support\RegulatedOperationsCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

final class RegulatedOperationsWorklistService
{
    /** @var array<string, array<string, mixed>> */
    private array $contextCache = [];

    public function __construct(
        private readonly ClinicalAccessService $clinicalAccess,
        private readonly RegulatedAccessService $regulatedAccess,
    ) {}

    /** @return array<string, mixed> */
    public function catalog(Study $study, User $actor): array
    {
        $context = $this->context($study, $actor);
        $resources = [];

        foreach (RegulatedOperationsCatalog::resources() as $key => $specification) {
            if (! $this->canAccess($context, $specification['access'])) {
                continue;
            }

            $resources[] = $this->descriptor($study, $key, $specification);
        }

        return [
            'study' => [
                'uuid' => $study->uuid,
                'code' => $study->code,
            ],
            'profile' => $context['profile'],
            'resources' => $resources,
        ];
    }

    /**
     * @return array{resource: array<string, mixed>, paginator: LengthAwarePaginator}
     */
    public function paginate(
        Study $study,
        User $actor,
        string $resource,
        int $perPage = 25,
        int $page = 1,
    ): array {
        [$specification, $context] = $this->authorizedSpecification($study, $actor, $resource);
        $perPage = max(1, min(100, $perPage));
        $page = max(1, $page);

        $paginator = $this->query($study, $specification, $context)
            ->paginate($perPage, ['*'], 'page', $page);
        $paginator->setCollection($this->serializeRows(
            $study,
            $resource,
            collect($paginator->items()),
            $context,
        ));

        return [
            'resource' => $this->descriptor($study, $resource, $specification),
            'paginator' => $paginator,
        ];
    }

    /** @return array<string, mixed> */
    public function find(Study $study, User $actor, string $resource, string $uuid): array
    {
        [$specification, $context] = $this->authorizedSpecification($study, $actor, $resource);
        abort_unless(Str::isUuid($uuid), 404);

        $row = $this->query($study, $specification, $context)
            ->where('item.uuid', $uuid)
            ->first();
        abort_unless($row, 404);

        return [
            'resource' => $this->descriptor($study, $resource, $specification),
            'record' => $this->serializeRows($study, $resource, collect([$row]), $context)->first(),
        ];
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function authorizedSpecification(Study $study, User $actor, string $resource): array
    {
        $specification = RegulatedOperationsCatalog::resources()[$resource] ?? null;
        abort_unless($specification, 404);

        $context = $this->context($study, $actor);
        abort_unless($this->canAccess($context, $specification['access']), 403);

        return [$specification, $context];
    }

    /** @return array<string, mixed> */
    private function context(Study $study, User $actor): array
    {
        $cacheKey = $study->id.':'.$actor->id;
        if (isset($this->contextCache[$cacheKey])) {
            return $this->contextCache[$cacheKey];
        }

        $this->clinicalAccess->assertStudy($actor, $study, 'study.read');
        $profile = RegulatedStudyProfile::query()
            ->where('study_id', $study->id)
            ->where('status', 'active')
            ->latest('version')
            ->first();
        $features = is_array($profile?->features) ? $profile->features : [];

        $pv = $this->scope($study, $actor, 'ctr_pv', RegulatedAccessService::PV_CASE);
        $e2b = $this->scope($study, $actor, 'e2b_r3', RegulatedAccessService::PV_TRANSMIT);
        $rtmsBlinded = $this->scope($study, $actor, 'rtms', RegulatedAccessService::RTSM_BLINDED);
        $rtmsUnblinded = $this->scope($study, $actor, 'rtms', RegulatedAccessService::RTSM_UNBLINDED);
        $imp = $this->scope($study, $actor, 'imp_accountability', RegulatedAccessService::IMP_SUPPLY);
        $mdr = $this->scope($study, $actor, 'mdr', RegulatedAccessService::MDR_VIGILANCE);
        $ivdr = $this->scope($study, $actor, 'ivdr', RegulatedAccessService::IVDR_LABORATORY);

        $manage = $this->clinicalAccess->allowsStudy($actor, $study, 'study.manage');
        $roleScopes = ['global' => [], 'sites' => []];
        $memberships = StudyMembership::query()
            ->where('study_id', $study->id)
            ->where('user_id', $actor->id)
            ->where('is_active', true)
            ->get()
            ->filter(fn (StudyMembership $membership): bool => $membership->hasCurrentTraining()
                && $membership->hasCurrentAccessReview());
        foreach ($memberships as $membership) {
            $role = $membership->role->value;
            if ($membership->study_site_id === null) {
                $roleScopes['global'][] = $role;
            } else {
                $roleScopes['sites'][(int) $membership->study_site_id][] = $role;
            }
        }
        $roleScopes['global'] = array_values(array_unique($roleScopes['global']));
        foreach ($roleScopes['sites'] as $siteId => $roles) {
            $roleScopes['sites'][$siteId] = array_values(array_unique($roles));
        }
        $access = [
            'pv_any' => $pv,
            'pv_global' => $this->globalOnly($pv),
            'e2b_global' => $this->globalOnly($e2b),
            'rtms_operational_any' => $this->mergeScopes($rtmsBlinded, $rtmsUnblinded),
            'rtms_unblinded_global' => $this->globalOnly($rtmsUnblinded),
            'imp_any' => $imp,
            'imp_global' => $this->globalOnly($imp),
            'mdr_any' => $mdr,
            'ivdr_any' => $ivdr,
            'ivdr_global' => $this->globalOnly($ivdr),
            'manage_c' => ['global' => $manage && (($features['mdr'] ?? false) === true), 'sites' => []],
            'manage_d' => ['global' => $manage && (($features['ivdr'] ?? false) === true), 'sites' => []],
        ];

        return $this->contextCache[$cacheKey] = [
            'actor_id' => $actor->id,
            'roles' => $roleScopes,
            'profile' => $profile ? [
                'code' => $profile->profile_code,
                'version' => $profile->version,
                'status' => $profile->status,
                'enabled_features' => collect($features)
                    ->filter(fn (mixed $enabled): bool => $enabled === true)
                    ->keys()
                    ->values()
                    ->all(),
            ] : null,
            'access' => $access,
        ];
    }

    /** @return array{global: bool, sites: array<int, int>} */
    private function scope(Study $study, User $actor, string $feature, string $scope): array
    {
        $global = $this->regulatedAccess->allowsScope($actor, $study, $feature, $scope);
        if ($global) {
            return ['global' => true, 'sites' => []];
        }

        $visibleSites = $this->clinicalAccess->visibleSiteIds($actor, $study);
        $grantSites = RegulatedAccessGrant::query()
            ->where('study_id', $study->id)
            ->where('user_id', $actor->id)
            ->where('scope', $scope)
            ->where('status', 'active')
            ->where('is_active', true)
            ->whereNotNull('approved_at')
            ->where(function ($query): void {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->pluck('study_site_id')
            ->filter()
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
        $candidateIds = $visibleSites === null
            ? $grantSites
            : array_values(array_unique(array_map('intval', $visibleSites)));
        if ($candidateIds === []) {
            return ['global' => false, 'sites' => []];
        }

        $sites = StudySite::query()
            ->where('study_id', $study->id)
            ->whereIn('id', $candidateIds)
            ->get()
            ->filter(fn (StudySite $site): bool => $this->regulatedAccess->allowsScope(
                $actor,
                $study,
                $feature,
                $scope,
                $site,
            ))
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values()
            ->all();

        return ['global' => false, 'sites' => $sites];
    }

    /**
     * @param  array{global: bool, sites: array<int, int>}  $scope
     * @return array{global: bool, sites: array<int, int>}
     */
    private function globalOnly(array $scope): array
    {
        return ['global' => $scope['global'], 'sites' => []];
    }

    /**
     * @param  array{global: bool, sites: array<int, int>}  ...$scopes
     * @return array{global: bool, sites: array<int, int>}
     */
    private function mergeScopes(array ...$scopes): array
    {
        if (collect($scopes)->contains(fn (array $scope): bool => $scope['global'])) {
            return ['global' => true, 'sites' => []];
        }

        return [
            'global' => false,
            'sites' => collect($scopes)->flatMap(fn (array $scope): array => $scope['sites'])
                ->unique()->values()->all(),
        ];
    }

    /** @param array<string, mixed> $context */
    private function canAccess(array $context, string $accessKey): bool
    {
        $access = $context['access'][$accessKey] ?? ['global' => false, 'sites' => []];

        return $access['global'] || $access['sites'] !== [];
    }

    /**
     * @param  array<string, mixed>  $specification
     * @param  array<string, mixed>  $context
     */
    private function query(Study $study, array $specification, array $context): Builder
    {
        $query = DB::table($specification['table']);
        foreach ($specification['joins'] as [$type, $table, $first, $operator, $second]) {
            if ($type === 'left_join') {
                $query->leftJoin($table, $first, $operator, $second);
            } else {
                $query->join($table, $first, $operator, $second);
            }
        }

        $query->where($specification['studyColumn'], $study->id);
        foreach ($specification['where'] as $where) {
            if ($where[0] === 'not_null') {
                $query->whereNotNull($where[1]);
            } else {
                $query->where($where[1], $where[0], $where[2]);
            }
        }

        $access = $context['access'][$specification['access']];
        if (! $access['global']) {
            abort_unless($specification['siteColumn'] !== null && $access['sites'] !== [], 403);
            $query->whereIn($specification['siteColumn'], $access['sites']);
        }

        $select = ['item.id as id', 'item.uuid as uuid'];
        foreach ($specification['columns'] as $alias => $expression) {
            $select[] = $this->select($expression, $alias);
        }
        foreach ($specification['metadata'] as $alias => $expression) {
            $select[] = $this->select($expression, 'meta__'.$alias);
        }

        return $query
            ->select($select)
            ->orderByDesc($specification['order'])
            ->orderByDesc('item.id');
    }

    private function select(string $expression, string $alias): string|Expression
    {
        if (str_starts_with($expression, '@')) {
            return DB::raw(substr($expression, 1).' as '.$alias);
        }

        return $expression.' as '.$alias;
    }

    /**
     * @param  Collection<int, object>  $rows
     * @param  array<string, mixed>  $context
     * @return Collection<int, array<string, mixed>>
     */
    private function serializeRows(Study $study, string $resource, $rows, array $context)
    {
        $ownerIds = $rows->pluck('owner_id')->filter()->map(fn (mixed $id): int => (int) $id)->unique();
        $owners = User::query()
            ->where('tenant_id', $study->tenant_id)
            ->whereIn('id', $ownerIds)
            ->pluck('name', 'id');
        $siteIds = $rows->pluck('site_id')->filter()->map(fn (mixed $id): int => (int) $id)->unique();
        $sites = StudySite::query()
            ->where('study_id', $study->id)
            ->whereIn('id', $siteIds)
            ->pluck('code', 'id');

        return $rows->map(function (object $row) use ($study, $resource, $context, $owners, $sites): array {
            $raw = (array) $row;
            $metadata = [];
            foreach ($raw as $key => $value) {
                if (! str_starts_with($key, 'meta__') || $value === null) {
                    continue;
                }
                $metadata[substr($key, 6)] = $this->normalizeValue(substr($key, 6), $value);
            }

            $ownerId = $row->owner_id !== null ? (int) $row->owner_id : null;
            $siteId = $row->site_id !== null ? (int) $row->site_id : null;

            return [
                'id' => (int) $row->id,
                'uuid' => (string) $row->uuid,
                'reference' => $row->reference !== null ? (string) $row->reference : null,
                'status' => $row->status !== null ? (string) $row->status : 'recorded',
                'due_at' => $this->date($row->due_at),
                'owner' => $ownerId ? [
                    'id' => $ownerId,
                    'name' => $owners->get($ownerId),
                ] : null,
                'site' => $siteId ? [
                    'id' => $siteId,
                    'code' => $sites->get($siteId),
                ] : null,
                'hash' => $row->hash !== null ? (string) $row->hash : null,
                'metadata' => $metadata,
                'links' => [
                    'self' => route('regulated-operations.resources.show', [
                        'study' => $study,
                        'resource' => $resource,
                        'uuid' => $row->uuid,
                    ]),
                ],
                'actions' => $this->actions($resource, $row, $context),
            ];
        })->values();
    }

    private function normalizeValue(string $key, mixed $value): mixed
    {
        if (preg_match('/(?:_at|_date|period_from|period_to|expires_at)$/', $key) === 1) {
            return $this->date($value);
        }

        if (in_array($key, [
            'sequence', 'attempts', 'version', 'unresolved_count', 'row_count',
            'reopened_count', 'occurrence_number', 'revision',
        ], true) && is_numeric($value)) {
            return (int) $value;
        }

        if (in_array($key, [
            'quantity', 'balance_after', 'released_quantity', 'delta_volume',
            'volume_after', 'result_value',
        ], true) && is_numeric($value)) {
            return (float) $value;
        }

        return $value;
    }

    private function date(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return CarbonImmutable::parse((string) $value)->toIso8601String();
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<int, array{label: string, method: string, href: string, requires_payload: bool}>
     */
    private function actions(string $resource, object $row, array $context): array
    {
        $status = (string) ($row->status ?? '');
        $siteId = $row->site_id !== null ? (int) $row->site_id : null;
        $canInvestigatorAssess = $this->hasRoleAtSite($context, 'investigator', $siteId);
        $canSafetyOfficerFinalize = $this->hasGlobalRole($context, 'safety_officer');
        $isIndependentOwner = $row->owner_id === null || (int) $row->owner_id !== (int) $context['actor_id'];
        $actions = match ($resource) {
            'b-safety-versions' => array_filter([
                ($canInvestigatorAssess || $canSafetyOfficerFinalize)
                    ? $this->action('Dodaj ocenę', 'POST', 'regulated.safety-v2.assessments.store', $row->id) : null,
                $canSafetyOfficerFinalize
                    ? $this->action('Dodaj review medyczny', 'POST', 'regulated.safety-v2.medical-reviews.store', $row->id) : null,
                $canSafetyOfficerFinalize
                    ? $this->action('Finalizuj SUSAR', 'POST', 'regulated.safety-v2.susar.store', $row->id) : null,
            ]),
            'b-susar-snapshots' => $status === 'susar' && $context['access']['e2b_global']['global']
                ? [$this->action('Utwórz E2B', 'POST', 'regulated.safety-v2.e2b.store', $row->id)] : [],
            'b-e2b-transmissions' => match ($status) {
                'draft' => $isIndependentOwner
                    ? [$this->action('Zatwierdź draft', 'POST', 'regulated.e2b.approve', $row->id)] : [],
                'approved' => [$this->action('Dodaj do outbox', 'POST', 'regulated.e2b.queue', $row->id)],
                default => [],
            },
            'b-pv-reconciliation-runs' => $status === 'ready' && $isIndependentOwner
                ? [$this->action('Zatwierdź reconciliation', 'POST', 'regulated.pv-reconciliations-v2.approve', $row->id)] : [],
            'b-pv-reconciliation-items' => $status === 'open'
                ? [$this->action('Rozwiąż rozbieżność', 'POST', 'regulated.pv-reconciliations-v2.resolve', $row->id)] : [],
            'b-reporting-packages' => $status === 'draft' && $isIndependentOwner
                ? [$this->action('Zatwierdź pakiet', 'POST', 'regulated.reporting-packages.approve', $row->id)] : [],
            'b-rtms-designs' => match ($status) {
                'draft' => $isIndependentOwner
                    ? [$this->action('Zatwierdź design', 'POST', 'regulated.rtms-designs.approve', $row->id)] : [],
                'active' => [$this->action('Importuj harmonogram', 'POST', 'regulated.rtms-schedules.store', $row->id)],
                default => [],
            },
            'b-rtms-schedules' => $status === 'imported' && $isIndependentOwner
                ? [$this->action('Zatwierdź harmonogram', 'POST', 'regulated.rtms-schedules.approve', $row->id)] : [],
            'b-imp-products' => [$this->action('Dodaj partię', 'POST', 'regulated.imp-batches.store', $row->id)],
            'b-imp-batches' => match ($status) {
                'pending' => $isIndependentOwner
                    ? [$this->action('Decyzja QP', 'POST', 'regulated.imp-batches.qp-decision', $row->id)] : [],
                'released' => [$this->action('Wyślij do ośrodka', 'POST', 'regulated.imp-shipments.store', $row->id)],
                default => [],
            },
            'b-imp-shipments' => match ($status) {
                'dispatched' => $isIndependentOwner
                    ? [$this->action('Potwierdź odbiór', 'POST', 'regulated.imp-shipments.receive', $row->id)] : [],
                'quarantined' => $context['access']['imp_global']['global']
                    ? [$this->action('Decyzja kwarantanny', 'POST', 'regulated.imp-shipments.quarantine-decision', $row->id)] : [],
                default => [],
            },
            'b-imp-reconciliations' => $status === 'ready' && $isIndependentOwner
                ? [$this->action('Zatwierdź reconciliation', 'POST', 'regulated.imp-reconciliations.approve', $row->id)] : [],
            'c-cip-plans', 'd-psp-plans' => $status === 'draft'
                ? [
                    $this->action('Dodaj endpoint', 'POST', 'device-regulatory.endpoints.store', $row->id),
                    $isIndependentOwner
                        ? $this->action('Zatwierdź plan', 'POST', 'device-regulatory.plans.approve', $row->id) : null,
                ] : [],
            'c-execution-releases', 'd-execution-releases' => $status === 'draft' && $isIndependentOwner
                ? [$this->action('Aktywuj execution release', 'POST', 'device-regulatory.execution-releases.approve', $row->id)] : [],
            'c-devices' => [
                $this->action('Dodaj jednostkę', 'POST', 'regulated.device-units.store', $row->id),
                $this->action('Zgłoś incydent', 'POST', 'regulated.device-incidents.store', $row->id),
            ],
            'c-device-incidents' => [
                $this->action('Utwórz wersję safety', 'POST', 'regulated.mdr-safety.versions.store', $row->id),
            ],
            'c-device-units' => [
                $this->action('Dodaj zdarzenie', 'POST', 'regulated.device-unit-events.store', $row->id),
            ],
            'c-mdr-safety-versions' => array_filter([
                ($canInvestigatorAssess || $canSafetyOfficerFinalize)
                    ? $this->action('Dodaj ocenę', 'POST', 'regulated.mdr-safety.assessments.store', $row->id) : null,
                $canSafetyOfficerFinalize
                    ? $this->action('Finalizuj reportability', 'POST', 'regulated.mdr-safety.reportability.store', $row->id) : null,
            ]),
            'c-mdr-reportability' => [
                $this->action('Otwórz CAPA', 'POST', 'regulated.mdr-capas.store', $row->id),
            ],
            'c-mdr-capas' => $status === 'open' ? [
                $this->action('Dodaj działanie', 'POST', 'regulated.mdr-capa-actions.store', $row->id),
                $this->action('Oceń skuteczność', 'POST', 'regulated.mdr-capas.effectiveness', $row->id),
                $this->action('Zamknij CAPA', 'POST', 'regulated.mdr-capas.close', $row->id),
            ] : [],
            'c-mdr-capa-actions' => $status === 'open'
                ? [$this->action('Zakończ działanie', 'POST', 'regulated.mdr-capa-actions.complete', $row->id)] : [],
            'd-lab-runs' => $status === 'open' ? [
                $this->action('Dodaj QC', 'POST', 'regulated.lab-qc-results.store', $row->id),
                $this->action('Decyzja QC', 'POST', 'regulated.lab-qc-decisions.store', $row->id),
            ] : [],
            'd-lab-qc-decisions' => $status === 'pending_override'
                ? [$this->action('Zatwierdź override', 'POST', 'regulated.lab-qc-overrides.approve', $row->id)] : [],
            'd-result-sources' => $status === 'pending' && $isIndependentOwner
                ? [$this->action('Review źródła', 'POST', 'regulated.ivdr-result-sources.review', $row->id)] : [],
            'd-analysis-snapshots' => match ($status) {
                'draft' => $isIndependentOwner
                    ? [$this->action('Zatwierdź snapshot', 'POST', 'regulated.ivdr-analysis.approve', $row->id)] : [],
                'approved' => [$this->action('Pobierz package', 'GET', 'regulated.ivdr-analysis.package', $row->id, false)],
                default => [],
            },
            default => [],
        };

        return array_values(array_filter($actions));
    }

    /** @param array<string, mixed> $context */
    private function hasGlobalRole(array $context, string $role): bool
    {
        return in_array($role, $context['roles']['global'] ?? [], true);
    }

    /** @param array<string, mixed> $context */
    private function hasRoleAtSite(array $context, string $role, ?int $siteId): bool
    {
        if ($this->hasGlobalRole($context, $role)) {
            return true;
        }

        return $siteId !== null && in_array($role, $context['roles']['sites'][$siteId] ?? [], true);
    }

    /** @return array{label: string, method: string, href: string, requires_payload: bool}|null */
    private function action(
        string $label,
        string $method,
        string $routeName,
        int $id,
        bool $requiresPayload = true,
    ): ?array {
        if (! Route::has($routeName)) {
            return null;
        }

        return [
            'label' => $label,
            'method' => $method,
            'href' => route($routeName, $id),
            'requires_payload' => $requiresPayload,
        ];
    }

    /** @param array<string, mixed> $specification */
    private function descriptor(Study $study, string $resource, array $specification): array
    {
        return [
            'key' => $resource,
            'profile' => $specification['profile'],
            'group' => $specification['group'],
            'label' => $specification['label'],
            'api_href' => route('regulated-operations.resources.index', [
                'study' => $study,
                'resource' => $resource,
            ]),
            'ui_href' => route('regulated-operations.index', [
                'study' => $study,
                'resource' => $resource,
            ]),
        ];
    }
}
