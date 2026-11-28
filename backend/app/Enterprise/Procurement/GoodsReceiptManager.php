<?php

namespace App\Enterprise\Procurement;

use App\Enterprise\Modules\ModuleRegistry;
use App\Models\EnterpriseGoodsReceipt;
use App\Models\EnterpriseGoodsReceiptLine;
use App\Models\EnterprisePurchaseOrder;
use App\Models\EnterprisePurchaseOrderLine;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AuditLogger;
use App\Support\EnterpriseDataScope;
use App\Support\EnterpriseScopeAuthorizer;
use App\Support\ResolvedTenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class GoodsReceiptManager
{
    private const VIEW_PERMISSION = 'procurement.goods_receipts.view';

    private const MANAGE_PERMISSION = 'procurement.goods_receipts.manage';

    private const POST_PERMISSION = 'procurement.goods_receipts.post';

    private const STATUSES = ['draft', 'posted', 'cancelled'];

    public function __construct(
        private readonly EnterpriseScopeAuthorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly ModuleRegistry $modules,
        private readonly GoodsReceiptInventoryHandoff $inventory,
    ) {}

    /**
     * @param  array{q?:string,status?:string,purchase_order_id?:int}  $filters
     * @return LengthAwarePaginator<int, EnterpriseGoodsReceipt>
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
            'purchase_order_id' => ['nullable', 'integer', 'min:1'],
        ])->validate();

        $perPage = max(10, min(100, $perPage));
        $term = trim((string) ($validated['q'] ?? ''));
        // Keep operator-entered receipt-number symbols literal across SQL drivers.
        $pattern = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';

        $page = $this->visibleQuery($scope)
            ->when(
                $validated['status'] ?? null,
                fn (Builder $query, string $status): Builder => $query->where('status', $status),
            )
            ->when(
                $validated['purchase_order_id'] ?? null,
                fn (Builder $query, mixed $orderId): Builder => $query->where('purchase_order_id', (int) $orderId),
            )
            ->when(
                $term !== '',
                fn (Builder $query): Builder => $query->whereRaw("receipt_number LIKE ? ESCAPE '!'", [$pattern]),
            )
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();

        // The initial page SELECT can outlive either a store transfer OR a
        // same-store status/currency/supplier/source header edit. A count-only
        // scoped ownership check misses the latter and returns stale GRN data.
        // Re-read only the bounded (<=100) page IDs with the same supplier
        // visibility predicate and compare their complete raw snapshots.
        $pageIds = $page->getCollection()->pluck('id')->all();
        if ($pageIds !== []) {
            $currentReceipts = $this->visibleQuery($scope)
                ->whereKey($pageIds)
                ->get()
                ->keyBy('id');
            abort_unless(
                $currentReceipts->count() === count($pageIds),
                404,
                'Goods receipt ownership changed during pagination.',
            );

            foreach ($page->getCollection() as $receipt) {
                $current = $currentReceipts->get($receipt->getKey());
                abort_unless(
                    $current instanceof EnterpriseGoodsReceipt
                        && $current->getRawOriginal() === $receipt->getRawOriginal(),
                    404,
                    'Goods receipt snapshot changed during pagination.',
                );
            }
        }

        // COUNT and page SELECT may outlive the initial authorization. A
        // committed DENY or offboarding during those queries must prevent
        // returning supplier/receipt data to the original caller.
        $this->authorizedScope($actor, $context, self::VIEW_PERMISSION);

        return $page;
    }

    public function detail(
        User $actor,
        ResolvedTenantContext $context,
        int $receiptId,
    ): EnterpriseGoodsReceipt {
        $scope = $this->authorizedScope($actor, $context, self::VIEW_PERMISSION);

        $receipt = $this->findVisible($scope, $receiptId)->load([
            'purchaseOrder:id,order_number,status',
            'supplier:id,code,name_en,name_ar,status',
            'lines' => fn ($query) => $query->orderBy('line_no'),
        ]);

        // A store/organization transfer OR a same-store status/currency or
        // source-header edit can occur while supplier, PO and financial lines
        // are loading. Re-scoping alone would miss the latter and return a
        // stale receipt snapshot even though its ownership is unchanged.
        $currentReceipt = $this->findVisible($scope, $receiptId);
        abort_unless(
            $currentReceipt->getRawOriginal() === $receipt->getRawOriginal(),
            404,
            'Goods receipt header changed during detail loading.',
        );

        // The header can remain unchanged while receipt lines are inserted,
        // removed or altered after eager loading. Do not disclose a stale
        // financial quantity, price or warehouse to the authorized operator.
        $currentLines = $currentReceipt->lines()->get()->keyBy('id');
        abort_unless(
            $currentLines->count() === $receipt->lines->count(),
            404,
            'Goods receipt lines changed during detail loading.',
        );

        foreach ($receipt->lines as $line) {
            $currentLine = $currentLines->get($line->getKey());
            abort_unless(
                $currentLine instanceof EnterpriseGoodsReceiptLine
                    && $currentLine->getRawOriginal() === $line->getRawOriginal(),
                404,
                'Goods receipt line snapshot changed during detail loading.',
            );
        }

        // Permission or account state can also change while loading supplier
        // and financial lines. Reauthorize the persisted original principal
        // after those queries and before releasing the hydrated detail.
        $this->authorizedScope($actor, $context, self::VIEW_PERMISSION);

        return $receipt;
    }

    /** @param array<string, mixed> $attributes */
    public function createFromIssuedOrder(
        User $actor,
        ResolvedTenantContext $context,
        int $orderId,
        array $attributes,
    ): EnterpriseGoodsReceipt {
        $scope = $this->authorizedScope($actor, $context, self::MANAGE_PERMISSION);
        $data = $this->validatedReceipt($attributes);

        return DB::transaction(function () use ($actor, $context, $scope, $orderId, $data): EnterpriseGoodsReceipt {
            $order = $this->visibleOrderQuery($scope)
                ->whereKey($orderId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($order->status !== 'issued') {
                throw ValidationException::withMessages([
                    'purchase_order_id' => [
                        sprintf(
                            'Purchase order %s must be issued before goods can be received.',
                            $order->order_number,
                        ),
                    ],
                ]);
            }

            $requestedLineIds = collect($data['lines'])
                ->pluck('purchase_order_line_id')
                ->map(static fn ($id): int => (int) $id)
                ->all();

            $orderLines = $order->lines()
                ->whereIn('id', $requestedLineIds)
                ->get()
                ->keyBy('id');

            if ($orderLines->count() !== count($data['lines'])) {
                throw ValidationException::withMessages([
                    'lines' => ['Every goods receipt line must reference a line on the selected purchase order.'],
                ]);
            }

            $warehouseIds = collect($data['lines'])
                ->pluck('warehouse_id')
                ->map(static fn ($id): int => (int) $id)
                ->unique()
                ->values();

            // Hold the actual warehouse rows through the transaction. A
            // count alone does not lock receiving eligibility on MySQL.
            $visibleWarehouseIds = Warehouse::query()
                ->whereIn('id', $warehouseIds->all())
                ->where('store_id', $scope->storeId)
                ->where('is_active', true)
                ->lockForUpdate()
                ->pluck('id');

            if ($visibleWarehouseIds->count() !== $warehouseIds->count()) {
                throw ValidationException::withMessages([
                    'lines' => ['Every receiving warehouse must be active in the authorized store.'],
                ]);
            }

            $postedTotals = $this->postedReceiptTotals($order->id);

            foreach ($data['lines'] as $line) {
                /** @var EnterprisePurchaseOrderLine $orderLine */
                $orderLine = $orderLines->get((int) $line['purchase_order_line_id']);
                $alreadyReceived = $postedTotals->get($orderLine->id, 0);
                $nextReceived = $this->quantityUnits($alreadyReceived)
                    + $this->quantityUnits($line['quantity']);

                if ($nextReceived > $this->quantityUnits($orderLine->quantity)) {
                    throw ValidationException::withMessages([
                        'lines' => [
                            sprintf(
                                'Receipt quantity for PO line %d exceeds the remaining ordered quantity.',
                                $orderLine->line_no,
                            ),
                        ],
                    ]);
                }
            }

            // Source PO, warehouse and cumulative-quantity reads may outlive
            // the original manage permission. Reauthorize before any write.
            $this->authorizedScope($actor, $context, self::MANAGE_PERMISSION);
            // Supplier reassignment is independent of PO ownership. Recheck
            // live supplier eligibility after quantity and warehouse reads.
            $this->visibleOrderQuery($scope)->whereKey($orderId)->firstOrFail();

            // The quantity aggregation and supplier/permission rechecks run
            // after initial warehouse eligibility. Even on a backend that
            // does not enforce FOR UPDATE (SQLite), refuse a late inactive or
            // reparented receiving warehouse before writing a draft GRN.
            $currentWarehouseCount = Warehouse::query()
                ->whereIn('id', $warehouseIds->all())
                ->where('store_id', $scope->storeId)
                ->where('is_active', true)
                ->count();
            if ($currentWarehouseCount !== $warehouseIds->count()) {
                throw ValidationException::withMessages([
                    'lines' => ['Every receiving warehouse must be active in the authorized store.'],
                ]);
            }

            $publicId = (string) Str::uuid();
            $receipt = EnterpriseGoodsReceipt::query()->create([
                'public_id' => $publicId,
                'receipt_number' => 'GRN-'.strtoupper(substr(str_replace('-', '', $publicId), 0, 12)),
                'purchase_order_id' => $order->id,
                'source_order_number' => $order->order_number,
                'organization_id' => $scope->organizationId,
                'company_id' => $scope->companyId,
                'store_id' => $scope->storeId,
                'supplier_id' => $order->supplier_id,
                'supplier_code' => $order->supplier_code,
                'supplier_name_en' => $order->supplier_name_en,
                'supplier_name_ar' => $order->supplier_name_ar,
                'currency_code' => $order->currency_code,
                'status' => 'draft',
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);

            foreach ($data['lines'] as $index => $line) {
                /** @var EnterprisePurchaseOrderLine $orderLine */
                $orderLine = $orderLines->get((int) $line['purchase_order_line_id']);
                $receipt->lines()->create([
                    'purchase_order_line_id' => $orderLine->id,
                    'line_no' => $index + 1,
                    'item_code' => $orderLine->item_code,
                    'description' => $orderLine->description,
                    'ordered_quantity' => $orderLine->quantity,
                    'received_quantity' => $line['quantity'],
                    'unit' => $orderLine->unit,
                    'unit_price' => $orderLine->unit_price,
                    'warehouse_id' => (int) $line['warehouse_id'],
                ]);
            }

            $this->audit->record(
                'enterprise.goods_receipt.created',
                $actor,
                $receipt,
                null,
                [
                    'receipt_number' => $receipt->receipt_number,
                    'purchase_order_id' => $order->id,
                    'source_order_number' => $order->order_number,
                    'supplier_id' => $receipt->supplier_id,
                    'status' => $receipt->status,
                    'organization_id' => $receipt->organization_id,
                    'company_id' => $receipt->company_id,
                    'store_id' => $receipt->store_id,
                    'line_count' => count($data['lines']),
                ],
            );

            return $receipt->load('lines');
        }, 3);
    }

    public function post(
        User $actor,
        ResolvedTenantContext $context,
        int $receiptId,
    ): EnterpriseGoodsReceipt {
        $scope = $this->authorizedScope($actor, $context, self::POST_PERMISSION);

        return DB::transaction(function () use ($actor, $context, $scope, $receiptId): EnterpriseGoodsReceipt {
            $receipt = $this->lockVisible($scope, $receiptId);
            $alreadyPosted = $receipt->status === 'posted';
            if (! $alreadyPosted) {
                $this->requireStatus($receipt, ['draft'], 'posted');
            }

            // Even an idempotent retry must verify the locked PO snapshot
            // before claiming a historically posted receipt is still valid.
            $order = $this->visibleOrderQuery($scope)
                ->whereKey($receipt->purchase_order_id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $alreadyPosted && $order->status !== 'issued') {
                throw ValidationException::withMessages([
                    'purchase_order_id' => [
                        sprintf(
                            'Purchase order %s is no longer open for goods receipt posting.',
                            $order->order_number,
                        ),
                    ],
                ]);
            }

            // The draft GRN originally snapshots the issued PO supplier and
            // currency. Imported or modified data cannot silently substitute
            // a different supplier/order or currency at inventory posting.
            // Both records are locked and store/company-scoped before this
            // comparison; reject before any inventory or audit writes.
            if ((int) $receipt->supplier_id !== (int) $order->supplier_id
                || (string) $receipt->supplier_code !== (string) $order->supplier_code
                || (string) $receipt->currency_code !== (string) $order->currency_code
                || (string) $receipt->source_order_number !== (string) $order->order_number) {
                throw ValidationException::withMessages([
                    'purchase_order_id' => [
                        __('enterprise_procurement.errors.receipt_source_invalid'),
                    ],
                ]);
            }

            // Deny a revoked principal even on an idempotent posted retry.
            $this->authorizedScope($actor, $context, self::POST_PERMISSION);
            // Do not return historical supplier/price lines on posted retries
            // after the supplier moves out of this authorized store.
            $this->findVisible($scope, $receiptId);
            $this->visibleOrderQuery($scope)->whereKey($receipt->purchase_order_id)->firstOrFail();
            if ($alreadyPosted) {
                return $receipt->refresh()->load('lines');
            }

            // The GRN row lock does not lock its separately writable lines.
            // Hold line locks while validating amounts and posting stock.
            $lines = $receipt->lines()
                ->orderBy('warehouse_id')
                ->orderBy('line_no')
                ->lockForUpdate()
                ->get();

            if ($lines->isEmpty()) {
                throw ValidationException::withMessages([
                    'lines' => ['A goods receipt must contain at least one line.'],
                ]);
            }

            $orderLines = $order->lines()->get()->keyBy('id');
            $postedTotals = $this->postedReceiptTotals($order->id);

            foreach ($lines as $line) {
                /** @var EnterprisePurchaseOrderLine|null $orderLine */
                $orderLine = $orderLines->get((int) $line->purchase_order_line_id);
                if ($orderLine === null) {
                    throw ValidationException::withMessages([
                        'lines' => ['A goods receipt line no longer belongs to its purchase order.'],
                    ]);
                }

                // Imported or altered draft lines must remain an exact
                // snapshot of the issued PO at posting time. A valid PO-line
                // foreign key alone does not authenticate its item, unit or
                // immutable source price, and negative/zero receipts must
                // never reach inventory or the finance/audit handoff.
                $received = trim((string) $line->received_quantity);
                if (preg_match('/\A(?:0|[1-9][0-9]{0,10})(?:\.[0-9]{1,3})?\z/D', $received) !== 1
                    || $this->quantityUnits($received) <= 0
                    || (string) $line->item_code !== (string) $orderLine->item_code
                    || (string) $line->unit !== (string) $orderLine->unit
                    || $this->quantityUnits($line->ordered_quantity) !== $this->quantityUnits($orderLine->quantity)
                    || $this->quantityUnits($line->unit_price) !== $this->quantityUnits($orderLine->unit_price)) {
                    throw ValidationException::withMessages([
                        'lines' => [__('enterprise_procurement.errors.receipt_source_invalid')],
                    ]);
                }

                $alreadyReceived = $postedTotals->get($orderLine->id, 0);
                $nextReceived = $this->quantityUnits($alreadyReceived)
                    + $this->quantityUnits($line->received_quantity);

                if ($nextReceived > $this->quantityUnits($orderLine->quantity)) {
                    throw ValidationException::withMessages([
                        'lines' => [
                            sprintf(
                                'Posting would over-receive PO line %d. Ordered %s; already received %s; this receipt %s.',
                                $orderLine->line_no,
                                $orderLine->quantity,
                                $alreadyReceived,
                                $line->received_quantity,
                            ),
                        ],
                    ]);
                }
            }

            // Never post stock or write success audit on permissions revoked
            // while the GRN and PO line/quantity queries were executing.
            $this->authorizedScope($actor, $context, self::POST_PERMISSION);
            // Initial PO/GRN row locks do not protect a separately updated
            // supplier. Abort before inventory and audit side effects.
            $this->findVisible($scope, $receiptId);
            $this->visibleOrderQuery($scope)->whereKey($receipt->purchase_order_id)->firstOrFail();

            // A line may have changed (or been inserted/deleted) after the
            // initial SELECT, especially on hosts without row-level locks.
            // Never post hydrated quantities to inventory if persisted GRN
            // evidence no longer matches the exact rows we validated.
            $currentLines = $receipt->lines()->get()->keyBy('id');
            if ($currentLines->count() !== $lines->count()) {
                throw ValidationException::withMessages([
                    'lines' => [__('enterprise_procurement.errors.receipt_source_invalid')],
                ]);
            }

            foreach ($lines as $line) {
                $currentLine = $currentLines->get($line->getKey());
                if (! $currentLine instanceof EnterpriseGoodsReceiptLine
                    || $currentLine->getRawOriginal() !== $line->getRawOriginal()) {
                    throw ValidationException::withMessages([
                        'lines' => [__('enterprise_procurement.errors.receipt_source_invalid')],
                    ]);
                }
            }

            foreach ($lines as $line) {
                $this->inventory->receive($actor, $scope->storeId, $receipt, $line);
            }

            $before = $receipt->toArray();
            $receipt->forceFill([
                'status' => 'posted',
                'posted_by' => $actor->id,
                'posted_at' => now(),
                'updated_by' => $actor->id,
            ])->save();

            $this->audit->record(
                'enterprise.goods_receipt.posted',
                $actor,
                $receipt,
                $before,
                [
                    ...$receipt->fresh()->toArray(),
                    'line_count' => $lines->count(),
                ],
            );

            return $receipt->refresh()->load('lines');
        }, 3);
    }

    public function cancel(
        User $actor,
        ResolvedTenantContext $context,
        int $receiptId,
    ): EnterpriseGoodsReceipt {
        $scope = $this->authorizedScope($actor, $context, self::MANAGE_PERMISSION);

        return DB::transaction(function () use ($actor, $context, $scope, $receiptId): EnterpriseGoodsReceipt {
            $receipt = $this->lockVisible($scope, $receiptId);
            // Locking the row is not a lease on the previous manage grant.
            $this->authorizedScope($actor, $context, self::MANAGE_PERMISSION);
            $this->findVisible($scope, $receiptId);
            if ($receipt->status === 'cancelled') {
                return $receipt->refresh();
            }

            if ($receipt->status === 'posted') {
                throw ValidationException::withMessages([
                    'status' => [
                        'A posted goods receipt cannot be cancelled silently; use an explicit inventory return or correction workflow.',
                    ],
                ]);
            }

            $this->requireStatus($receipt, ['draft'], 'cancelled');
            $before = $receipt->toArray();
            $receipt->forceFill([
                'status' => 'cancelled',
                'cancelled_by' => $actor->id,
                'cancelled_at' => now(),
                'updated_by' => $actor->id,
            ])->save();

            $this->audit->record(
                'enterprise.goods_receipt.cancelled',
                $actor,
                $receipt,
                $before,
                $receipt->fresh()->toArray(),
            );

            return $receipt->refresh();
        }, 3);
    }

    private function authorizedScope(
        User $actor,
        ResolvedTenantContext $context,
        string $permission,
    ): EnterpriseDataScope {
        // Bind direct-service actors to the persisted account originally loaded
        // from the database. A dirty Eloquent primary key is not authentication.
        $persistedActorId = $actor->getRawOriginal($actor->getKeyName());
        abort_unless(
            $actor->exists
                && $persistedActorId !== null
                && (string) $actor->getKey() === (string) $persistedActorId,
            403,
        );

        $this->assertProcurementEnabled();
        abort_if($context->enterpriseScope === null, 409, 'Enterprise data scope is required.');

        // The direct caller may retain an old has_permission_overrides flag
        // after an administrator has persisted a new global/store DENY.
        // Authorize the current active instance of the *original* principal,
        // not either a stale model or an unsaved replacement primary key.
        $currentActor = User::query()
            ->whereKey($persistedActorId)
            ->where('is_active', true)
            ->first();
        abort_unless($currentActor instanceof User, 403);

        $scope = $context->enterpriseScope;
        $this->authorizer->authorize(
            $currentActor,
            $context,
            $permission,
            'company',
            $scope->companyId,
        );

        return $scope;
    }

    private function assertProcurementEnabled(): void
    {
        abort_unless(
            $this->modules->isEnabled('procurement'),
            404,
            'Procurement module is disabled.',
        );
    }

    /** @return Builder<EnterpriseGoodsReceipt> */
    private function visibleQuery(EnterpriseDataScope $scope): Builder
    {
        return EnterpriseGoodsReceipt::query()
            ->where('organization_id', $scope->organizationId)
            ->where('company_id', $scope->companyId)
            ->where('store_id', $scope->storeId)
            ->whereHas('supplier', function (Builder $supplier) use ($scope): void {
                $supplier->where('organization_id', $scope->organizationId)
                    ->where('company_id', $scope->companyId)
                    ->where(function (Builder $query) use ($scope): void {
                        $query->where('scope_type', 'company')
                            ->orWhere(function (Builder $store) use ($scope): void {
                                $store->where('scope_type', 'store')
                                    ->where('store_id', $scope->storeId);
                            });
                    });
            });
    }

    /** @return Builder<EnterprisePurchaseOrder> */
    private function visibleOrderQuery(EnterpriseDataScope $scope): Builder
    {
        return EnterprisePurchaseOrder::query()
            ->where('organization_id', $scope->organizationId)
            ->where('company_id', $scope->companyId)
            ->where('store_id', $scope->storeId)
            ->whereHas('supplier', function (Builder $supplier) use ($scope): void {
                $supplier->where('organization_id', $scope->organizationId)
                    ->where('company_id', $scope->companyId)
                    ->where(function (Builder $query) use ($scope): void {
                        $query->where('scope_type', 'company')
                            ->orWhere(function (Builder $store) use ($scope): void {
                                $store->where('scope_type', 'store')
                                    ->where('store_id', $scope->storeId);
                            });
                    });
            });
    }

    private function findVisible(
        EnterpriseDataScope $scope,
        int $receiptId,
    ): EnterpriseGoodsReceipt {
        return $this->visibleQuery($scope)->whereKey($receiptId)->firstOrFail();
    }

    private function lockVisible(
        EnterpriseDataScope $scope,
        int $receiptId,
    ): EnterpriseGoodsReceipt {
        return $this->visibleQuery($scope)
            ->whereKey($receiptId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /** @param list<string> $allowed */
    private function requireStatus(
        EnterpriseGoodsReceipt $receipt,
        array $allowed,
        string $action,
    ): void {
        if (in_array((string) $receipt->status, $allowed, true)) {
            return;
        }

        throw ValidationException::withMessages([
            'status' => [
                sprintf(
                    'Goods receipt %s cannot be %s from status %s.',
                    $receipt->receipt_number,
                    $action,
                    $receipt->status,
                ),
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{
     *     lines:list<array{
     *         purchase_order_line_id:int,
     *         warehouse_id:int,
     *         quantity:mixed
     *     }>
     * }
     */
    private function validatedReceipt(array $attributes): array
    {
        return Validator::make($attributes, [
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.purchase_order_line_id' => ['required', 'integer', 'min:1', 'distinct'],
            'lines.*.warehouse_id' => ['required', 'integer', 'min:1'],
            // The receipt schema and canonical stock ledger use three decimal places.
            // Reject extra precision before it could silently round into stock.
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3', 'max:999999999'],
        ])->validate();
    }

    /** @return Collection<int|string, mixed> */
    private function postedReceiptTotals(int $orderId): Collection
    {
        return DB::table('enterprise_goods_receipt_lines as receipt_lines')
            ->join(
                'enterprise_goods_receipts as receipts',
                'receipts.id',
                '=',
                'receipt_lines.goods_receipt_id',
            )
            ->where('receipts.purchase_order_id', $orderId)
            ->where('receipts.status', 'posted')
            ->groupBy('receipt_lines.purchase_order_line_id')
            ->selectRaw(
                'receipt_lines.purchase_order_line_id as purchase_order_line_id, '
                .'SUM(receipt_lines.received_quantity) as received_total',
            )
            ->pluck('received_total', 'purchase_order_line_id');
    }

    private function quantityUnits(mixed $quantity): int
    {
        return (int) round((float) $quantity * 1000);
    }
}
