<?php

namespace App\Enterprise\Procurement;

use App\Models\AuditLog;
use App\Models\EnterpriseSupplier;
use App\Models\EnterpriseSupplierDocument;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\EnterpriseDataScope;
use App\Support\EnterpriseScopeAuthorizer;
use App\Support\ResolvedTenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class SupplierDirectory
{
    private const VIEW_PERMISSION = 'procurement.suppliers.view';

    private const MANAGE_PERMISSION = 'procurement.suppliers.manage';

    private const STATUSES = ['active', 'inactive', 'on_hold'];

    public function __construct(
        private readonly EnterpriseScopeAuthorizer $authorizer,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{q?:string,status?:string,scope_type?:string}  $filters
     * @return LengthAwarePaginator<int, EnterpriseSupplier>
     */
    public function paginate(
        User $actor,
        ResolvedTenantContext $context,
        array $filters = [],
        int $perPage = 25,
    ): LengthAwarePaginator {
        $scope = $this->authorizedScope($actor, $context, self::VIEW_PERMISSION);
        $validated = Validator::make($filters, [
            'q' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', Rule::in(self::STATUSES)],
            'scope_type' => ['nullable', Rule::in(['company', 'store'])],
        ])->validate();

        $perPage = max(10, min(100, $perPage));
        $term = trim((string) ($validated['q'] ?? ''));
        // Preserve user-entered symbols as literal prefix characters instead of
        // dropping them or allowing SQL LIKE wildcards to broaden supplier results.
        $literalPrefix = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';

        $page = $this->visibleQuery($scope)
            ->when(
                $validated['status'] ?? null,
                fn (Builder $query, string $status): Builder => $query->where('status', $status),
            )
            ->when(
                $validated['scope_type'] ?? null,
                fn (Builder $query, string $scopeType): Builder => $query->where('scope_type', $scopeType),
            )
            ->when($term !== '', function (Builder $query) use ($literalPrefix): void {
                $query->where(function (Builder $search) use ($literalPrefix): void {
                    $search
                        ->whereRaw("code LIKE ? ESCAPE '!'", [$literalPrefix])
                        ->orWhereRaw("name_en LIKE ? ESCAPE '!'", [$literalPrefix])
                        ->orWhereRaw("name_ar LIKE ? ESCAPE '!'", [$literalPrefix])
                        ->orWhereRaw("email LIKE ? ESCAPE '!'", [$literalPrefix])
                        ->orWhereRaw("phone LIKE ? ESCAPE '!'", [$literalPrefix])
                        ->orWhereRaw("tax_registration_number LIKE ? ESCAPE '!'", [$literalPrefix]);
                });
            })
            ->orderBy('name_en')
            ->orderBy('id')
            ->paginate($perPage)
            ->withQueryString();

        // The supplier page includes sensitive legal/tax and contact fields.
        // An ID-only visibility check detects a store transfer but misses
        // in-place changes to the already-hydrated supplier projection.
        // Re-read the bounded page from the same organization/company/store
        // boundary and reject changed, missing or duplicate rows.
        $selectedRows = $page->getCollection();
        $pageIds = $selectedRows->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        if ($pageIds !== []) {
            $expected = $selectedRows->mapWithKeys(
                static fn (EnterpriseSupplier $supplier): array => [
                    (int) $supplier->id => $supplier->getRawOriginal(),
                ],
            )->sortKeys()->all();
            $currentRows = $this->visibleQuery($scope)->whereKey($pageIds)->get();
            $current = $currentRows->mapWithKeys(
                static fn (EnterpriseSupplier $supplier): array => [
                    (int) $supplier->id => $supplier->getRawOriginal(),
                ],
            )->sortKeys()->all();

            abort_unless(
                count($expected) === $selectedRows->count()
                    && count($current) === $currentRows->count()
                    && $current === $expected,
                404,
                'Supplier legal profile changed during pagination.',
            );
        }

        // Permission DENY or offboarding may be committed during COUNT/rows.
        // Never return a supplier page authorized only by its initial query.
        $this->authorizedScope($actor, $context, self::VIEW_PERMISSION);

        return $page;
    }

    /**
     * Use exactly the Create validator, authorization and company-scoped
     * uniqueness check without persisting a supplier or writing an audit log.
     * This preflight never certifies an external registration/tax number.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function validateCandidate(
        User $actor,
        ResolvedTenantContext $context,
        array $attributes,
    ): void {
        $scope = $this->authorizedScope($actor, $context, self::MANAGE_PERMISSION);
        $data = $this->validatedSupplier($attributes);
        $this->assertCodeAvailable($scope, (string) $data['code']);
    }

    /** @param array<string, mixed> $attributes */
    public function create(
        User $actor,
        ResolvedTenantContext $context,
        array $attributes,
    ): EnterpriseSupplier {
        $scope = $this->authorizedScope($actor, $context, self::MANAGE_PERMISSION);
        $data = $this->validatedSupplier($attributes);
        $this->assertCodeAvailable($scope, (string) $data['code']);

        return DB::transaction(function () use ($actor, $scope, $data): EnterpriseSupplier {
            $supplier = EnterpriseSupplier::query()->create([
                ...$data,
                'organization_id' => $scope->organizationId,
                'company_id' => $scope->companyId,
                'store_id' => $data['scope_type'] === 'company' ? null : $scope->storeId,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);

            $this->audit->record(
                'enterprise.supplier.created',
                $actor,
                $supplier,
                null,
                $supplier->toArray(),
            );

            return $supplier->refresh();
        }, 3);
    }

    /** @param array<string, mixed> $attributes */
    public function update(
        User $actor,
        ResolvedTenantContext $context,
        int $supplierId,
        array $attributes,
    ): EnterpriseSupplier {
        $scope = $this->authorizedScope($actor, $context, self::MANAGE_PERMISSION);
        $supplier = $this->findVisible($scope, $supplierId);
        $data = $this->validatedSupplier($attributes, true);

        if (isset($data['code']) && $data['code'] !== $supplier->code) {
            $this->assertCodeAvailable($scope, (string) $data['code'], $supplier->id);
        }

        return DB::transaction(function () use ($actor, $scope, $supplier, $data): EnterpriseSupplier {
            /** @var EnterpriseSupplier $locked */
            $locked = EnterpriseSupplier::query()->whereKey($supplier->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->isVisible($locked, $scope), 404);

            $before = $locked->toArray();
            if (isset($data['scope_type'])) {
                $data['store_id'] = $data['scope_type'] === 'company' ? null : $scope->storeId;
            }
            $locked->fill($data);
            // Retrying an already applied edit/archive must not mutate the
            // record or append another success audit. In particular, a
            // different replaying actor must not rewrite updated_by when
            // no business field changed. The row remains scope-locked.
            if (! $locked->isDirty()) {
                return $locked->refresh();
            }

            $locked->updated_by = $actor->id;
            $locked->save();

            $this->audit->record(
                'enterprise.supplier.updated',
                $actor,
                $locked,
                $before,
                $locked->fresh()->toArray(),
            );

            return $locked->refresh();
        }, 3);
    }

    public function archive(
        User $actor,
        ResolvedTenantContext $context,
        int $supplierId,
    ): EnterpriseSupplier {
        return $this->update($actor, $context, $supplierId, ['status' => 'inactive']);
    }

    /** @param array<string, mixed> $attributes */
    public function registerDocument(
        User $actor,
        ResolvedTenantContext $context,
        int $supplierId,
        array $attributes,
    ): EnterpriseSupplierDocument {
        $scope = $this->authorizedScope($actor, $context, self::MANAGE_PERMISSION);
        $supplier = $this->findVisible($scope, $supplierId);
        $data = Validator::make($attributes, [
            'category' => ['required', 'string', 'max:64'],
            'title' => ['required', 'string', 'max:190'],
            'reference' => ['nullable', 'string', 'max:190'],
            'expires_at' => ['nullable', 'date'],
        ])->validate();

        return DB::transaction(function () use ($actor, $supplier, $data): EnterpriseSupplierDocument {
            $document = $supplier->documents()->create([
                ...$data,
                'created_by' => $actor->id,
            ]);

            $this->audit->record(
                'enterprise.supplier.document_registered',
                $actor,
                $supplier,
                null,
                [
                    'supplier_id' => $supplier->id,
                    'document_id' => $document->id,
                    'category' => $document->category,
                    'title' => $document->title,
                    'expires_at' => $document->getRawOriginal('expires_at') === null
                        ? null
                        : (string) $document->getRawOriginal('expires_at'),
                ],
            );

            return $document->refresh();
        }, 3);
    }

    /**
     * @return array{
     *     supplier: EnterpriseSupplier,
     *     documents: list<EnterpriseSupplierDocument>,
     *     activity: list<AuditLog>,
     *     performance: array{order_count:int,posted_receipt_count:int,average_lead_days:float|null,invoice_count:int,spend:string},
     *     contracts:list<object>
     * }
     */
    public function supplier360(
        User $actor,
        ResolvedTenantContext $context,
        int $supplierId,
    ): array {
        $scope = $this->authorizedScope($actor, $context, self::VIEW_PERMISSION);
        $supplier = $this->findVisible($scope, $supplierId);

        $documents = EnterpriseSupplierDocument::query()
            ->where('supplier_id', $supplier->id)
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->all();

        $activity = AuditLog::query()
            ->where('auditable_type', EnterpriseSupplier::class)
            ->where('auditable_id', $supplier->id)
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->all();

        $orders = DB::table('enterprise_purchase_orders')
            ->where('organization_id', $scope->organizationId)
            ->where('company_id', $scope->companyId)
            ->where('store_id', $scope->storeId)
            ->where('supplier_id', $supplier->id)
            ->get(['id', 'issued_at']);
        $orderIds = $orders->pluck('id')->all();
        $receipts = $orderIds === []
            ? collect()
            : DB::table('enterprise_goods_receipts')
                ->whereIn('purchase_order_id', $orderIds)
                ->where('status', 'posted')
                ->get(['purchase_order_id', 'posted_at']);
        $issuedAt = $orders->keyBy('id');
        $leadDays = $receipts
            ->filter(fn ($receipt): bool => $receipt->posted_at !== null && $issuedAt->get($receipt->purchase_order_id)?->issued_at !== null)
            ->map(function ($receipt) use ($issuedAt): int {
                $order = $issuedAt->get($receipt->purchase_order_id);

                return (int) CarbonImmutable::parse((string) $order->issued_at)
                    ->diffInDays(CarbonImmutable::parse((string) $receipt->posted_at));
            });

        $invoiceSummary = DB::table('enterprise_purchase_invoices')
            ->where('organization_id', $scope->organizationId)
            ->where('company_id', $scope->companyId)
            ->where('store_id', $scope->storeId)
            ->where('supplier_id', $supplier->id)
            ->where('status', 'handed_off')
            ->selectRaw('COUNT(*) as invoice_count, COALESCE(SUM(total_amount), 0) as spend')
            ->first();

        $contracts = DB::table('enterprise_procurement_contracts')
            ->where('organization_id', $scope->organizationId)
            ->where('company_id', $scope->companyId)
            ->where('store_id', $scope->storeId)
            ->where('supplier_id', $supplier->id)
            ->orderByDesc('id')
            ->limit(25)
            ->get()
            ->all();

        // Header, documents, activity, finance and contracts span separate
        // SELECTs. Recheck current supplier ownership and permission before
        // disclosing the hydrated 360-degree profile or financial aggregates.
        $this->findVisible($scope, $supplierId);
        $this->authorizedScope($actor, $context, self::VIEW_PERMISSION);

        return [
            'supplier' => $supplier,
            'documents' => $documents,
            'activity' => $activity,
            'performance' => [
                'order_count' => $orders->count(),
                'posted_receipt_count' => $receipts->count(),
                'average_lead_days' => $leadDays->isEmpty() ? null : round((float) $leadDays->avg(), 1),
                'invoice_count' => (int) ($invoiceSummary->invoice_count ?? 0),
                'spend' => number_format((float) ($invoiceSummary->spend ?? 0), 3, '.', ''),
            ],
            'contracts' => $contracts,
        ];
    }

    private function authorizedScope(
        User $actor,
        ResolvedTenantContext $context,
        string $permission,
    ): EnterpriseDataScope {
        // Never trust a stale User permission-override flag or a dirty
        // in-memory primary key as authority for direct supplier services.
        $persistedActorId = $actor->getRawOriginal($actor->getKeyName());
        abort_unless(
            $actor->exists
                && $persistedActorId !== null
                && (string) $actor->getKey() === (string) $persistedActorId,
            403,
        );
        abort_if($context->enterpriseScope === null, 409, 'Enterprise data scope is required.');

        $scope = $context->enterpriseScope;
        $currentActor = User::query()
            ->whereKey($persistedActorId)
            ->where('is_active', true)
            ->first();
        abort_unless($currentActor !== null, 403);
        $this->authorizer->authorize(
            $currentActor,
            $context,
            $permission,
            'company',
            $scope->companyId,
        );

        return $scope;
    }

    /** @return Builder<EnterpriseSupplier> */
    private function visibleQuery(EnterpriseDataScope $scope): Builder
    {
        return EnterpriseSupplier::query()
            ->where('organization_id', $scope->organizationId)
            ->where('company_id', $scope->companyId)
            ->where(function (Builder $query) use ($scope): void {
                $query
                    ->where('scope_type', 'company')
                    ->orWhere(function (Builder $store) use ($scope): void {
                        $store
                            ->where('scope_type', 'store')
                            ->where('store_id', $scope->storeId);
                    });
            });
    }

    private function findVisible(EnterpriseDataScope $scope, int $supplierId): EnterpriseSupplier
    {
        return $this->visibleQuery($scope)->whereKey($supplierId)->firstOrFail();
    }

    private function isVisible(EnterpriseSupplier $supplier, EnterpriseDataScope $scope): bool
    {
        if (
            (int) $supplier->organization_id !== $scope->organizationId
            || (int) $supplier->company_id !== $scope->companyId
        ) {
            return false;
        }

        return $supplier->scope_type === 'company'
            || ($supplier->scope_type === 'store' && (int) $supplier->store_id === $scope->storeId);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function validatedSupplier(array $attributes, bool $partial = false): array
    {
        if (array_key_exists('code', $attributes) && is_string($attributes['code'])) {
            // Reject non-string codes through validation instead of coercing arrays to "ARRAY".
            $attributes['code'] = strtoupper(trim($attributes['code']));
        }

        foreach (['name_en', 'name_ar', 'contact_name', 'email', 'phone'] as $field) {
            if (array_key_exists($field, $attributes) && is_string($attributes[$field])) {
                $attributes[$field] = trim($attributes[$field]);
            }
        }

        $required = $partial ? 'sometimes' : 'required';

        return Validator::make($attributes, [
            'scope_type' => [$required, Rule::in(['company', 'store'])],
            'code' => [$required, 'string', 'max:64', 'regex:/^[A-Z0-9][A-Z0-9._-]*$/'],
            'name_en' => [$required, 'string', 'max:190'],
            'name_ar' => ['nullable', 'string', 'max:190'],
            'status' => [$partial ? 'sometimes' : 'nullable', Rule::in(self::STATUSES)],
            'contact_name' => ['nullable', 'string', 'max:190'],
            'email' => ['nullable', 'email:rfc', 'max:190'],
            'phone' => ['nullable', 'string', 'max:64'],
            'tax_registration_number' => ['nullable', 'string', 'max:96'],
            'commercial_registration_number' => ['nullable', 'string', 'max:96'],
            'business_type' => ['nullable', 'string', 'max:96'],
            'payment_terms_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'notes' => ['nullable', 'string', 'max:4000'],
        ])->validate();
    }

    private function assertCodeAvailable(
        EnterpriseDataScope $scope,
        string $code,
        ?int $exceptSupplierId = null,
    ): void {
        $exists = EnterpriseSupplier::query()
            ->where('organization_id', $scope->organizationId)
            ->where('company_id', $scope->companyId)
            ->where('code', $code)
            ->when(
                $exceptSupplierId !== null,
                fn (Builder $query): Builder => $query->where('id', '!=', $exceptSupplierId),
            )
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'code' => ['Supplier code already exists in this company.'],
            ]);
        }
    }
}
