<?php

namespace Tests\Feature;

use App\Enterprise\Entitlements\EntitlementScope;
use App\Enterprise\Entitlements\ModuleEntitlementManager;
use App\Enterprise\Modules\ModuleLifecycleManager;
use App\Enterprise\Modules\ModuleRegistry;
use App\Enterprise\Modules\ModuleState;
use App\Enterprise\Organization\OrganizationHierarchyService;
use App\Enterprise\Procurement\GoodsReceiptManager;
use App\Enterprise\Procurement\ProcurementCompletionManager;
use App\Enterprise\Procurement\PurchaseOrderManager;
use App\Enterprise\Procurement\PurchaseRequestManager;
use App\Enterprise\Procurement\SupplierDirectory;
use App\Enterprise\Reporting\Jobs\ProcessReportExportChunk;
use App\Enterprise\Reporting\ReportBuilderExecutor;
use App\Enterprise\Reporting\ReportQuery;
use App\Enterprise\Reporting\ReportRegistry;
use App\Enterprise\Reporting\ScheduledReportManager;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Support\ResolvedTenantContext;
use App\Support\TenantContextResolver;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\RecordNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\ProcurementSecondApprover;
use Tests\Support\SyntheticErpWorkflowEvidence;
use Tests\TestCase;

final class EnterpriseProcurementCompletionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        SyntheticErpWorkflowEvidence::install();
    }

    public function test_scoped_rfq_search_preserves_literal_prefix_and_title_punctuation_without_mutation(): void
    {
        $this->enableProcurement();
        [$actor, , $context] = $this->scopedUser($this->allPermissions(), 'PROC-RFQ-LITERAL');
        [$otherActor, , $otherContext] = $this->scopedUser($this->allPermissions(), 'PROC-RFQ-FOREIGN');
        [$roleless, , $rolelessContext] = $this->scopedUser([], 'PROC-RFQ-ROLELESS');

        $requests = app(PurchaseRequestManager::class);
        $completion = app(ProcurementCompletionManager::class);

        // Build genuine submitted Purchase Requests and their canonical RFQs.
        // Only the generated external numbers are replaced with synthetic
        // punctuation fixtures; production identities and write paths are not used.
        $make = function (
            User $owner,
            ResolvedTenantContext $ownerContext,
            string $rfqNumber,
            string $requestNumber,
            string $title
        ) use ($requests, $completion): int {
            $request = $requests->create($owner, $ownerContext, [
                'currency_code' => 'KWD',
                'reason' => 'V2 RFQ literal search regression',
                'lines' => [[
                    'item_code' => 'RFQ-LITERAL-ITEM',
                    'description' => 'Scoped RFQ search',
                    'quantity' => 1,
                    'unit' => 'each',
                    'estimated_unit_cost' => 2.000,
                ]],
            ]);
            $requests->submit($owner, $ownerContext, $request->id);
            $rfq = $completion->createRfq($owner, $ownerContext, $request->id, [
                'title' => $title,
            ]);
            DB::table('enterprise_purchase_requests')->where('id', $request->id)
                ->update(['request_number' => $requestNumber]);
            DB::table('enterprise_procurement_rfqs')->where('id', $rfq->id)
                ->update(['rfq_number' => $rfqNumber]);

            return (int) $rfq->id;
        };

        $numberId = $make($actor, $context, '%!_RFQ-01', 'REQ-LIT-01', 'Ordinary quotation');
        $titleId = $make($actor, $context, 'RFQ-TITLE-02', 'REQ-LIT-02', 'Vendor Ops_%!\\-Tier');
        $requestId = $make($actor, $context, 'RFQ-REQUEST-03', '_!%REQ-03', 'Source pricing');
        $decoyId = $make($actor, $context, 'RFQ-NORMAL-04', 'REQ-NORMAL-04', 'Vendor OpsABCD-Tier');
        $make($otherActor, $otherContext, '%!_RFQ-FOREIGN', '_!%REQ-FOREIGN', 'Vendor Ops_%!\\-Foreign');

        DB::table('enterprise_procurement_rfqs')->where('id', $titleId)->update(['status' => 'cancelled']);
        $before = [
            'rfqs' => DB::table('enterprise_procurement_rfqs')->count(),
            'requests' => DB::table('enterprise_purchase_requests')->count(),
            'quotes' => DB::table('enterprise_procurement_quotes')->count(),
            'audit' => DB::table('audit_logs')->count(),
        ];

        $matching = fn (string $q, array $other = []): array => $completion
            ->paginateRfqs($actor, $context, ['q' => $q] + $other)
            ->getCollection()->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $this->assertSame([$numberId], $matching('%!_'));
        $this->assertSame([$titleId], $matching('Ops_%!\\'));
        $this->assertSame([$requestId], $matching('_!%REQ'));
        $this->assertEqualsCanonicalizing([$numberId, $titleId], $matching('%'));
        $this->assertEqualsCanonicalizing([$titleId, $requestId], $matching('_'));
        $this->assertSame([$titleId], $matching('!'));
        $this->assertSame([$titleId], $matching('\\'));
        $this->assertSame([], $matching('OpsAB%D'));
        $this->assertSame([$decoyId], $matching('RFQ-NORMAL'));
        $this->assertSame([], $matching('Ops_%!\\', ['status' => 'draft']));
        $this->assertSame([$titleId], $matching('Ops_%!\\', ['status' => 'cancelled']));
        $this->assertCount(4, $matching(''));
        $this->assertSame(10, $completion->paginateRfqs($actor, $context, [], 1)->perPage());
        $this->assertSame(100, $completion->paginateRfqs($actor, $context, [], 1000)->perPage());

        try {
            $completion->paginateRfqs($roleless, $rolelessContext, ['q' => '%']);
            $this->fail('A role without RFQ read permission must be denied at the service boundary.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertSame($before, [
            'rfqs' => DB::table('enterprise_procurement_rfqs')->count(),
            'requests' => DB::table('enterprise_purchase_requests')->count(),
            'quotes' => DB::table('enterprise_procurement_quotes')->count(),
            'audit' => DB::table('audit_logs')->count(),
        ]);
    }

    public function test_rfq_pagination_never_leaks_transferred_source_request_or_late_moved_rfq_in_ar_and_en(): void
    {
        $this->enableProcurement();
        [$actor, $store, $context] = $this->scopedUser($this->allPermissions(), 'P135-RFQ-PAGE-LIVE');
        $foreignStore = $this->createRetailStore('P135-RFQ-PAGE-OTHER');
        $requests = app(PurchaseRequestManager::class);
        $completion = app(ProcurementCompletionManager::class);

        $armed = false;
        $injected = false;
        $mode = '';
        $rfqId = null;
        $requestId = null;
        DB::listen(static function ($query) use (
            $foreignStore, &$armed, &$injected, &$mode, &$rfqId, &$requestId
        ): void {
            $sql = strtolower((string) $query->sql);
            if (! $armed || $injected || $rfqId === null || $requestId === null
                || ! str_contains($sql, 'select')
                || ! str_contains($sql, 'enterprise_procurement_rfqs')
                || ! str_contains($sql, 'enterprise_purchase_requests')
                || ! str_contains($sql, 'order by')) {
                return;
            }

            // Deterministic post-page-select interleaving, NOT an independently
            // validated multi-session MySQL concurrency guarantee.
            $armed = false;
            $injected = true;
            $table = $mode === 'rfq'
                ? 'enterprise_procurement_rfqs'
                : 'enterprise_purchase_requests';
            $id = $mode === 'rfq' ? $rfqId : $requestId;
            DB::table($table)->where('id', $id)
                ->update(['store_id' => $foreignStore->id]);
        });

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $request = $requests->create($actor, $context, [
                'currency_code' => 'KWD',
                'reason' => 'P135 scoped RFQ page '.$locale,
                'lines' => [[
                    'item_code' => 'P135-RFQ-PAGE-'.strtoupper($locale),
                    'description' => 'RFQ source transfer boundary',
                    'quantity' => 1,
                    'unit' => 'each',
                    'estimated_unit_cost' => 2.000,
                ]],
            ]);
            $requests->submit($actor, $context, $request->id);
            $rfq = $completion->createRfq($actor, $context, $request->id, [
                'title' => 'Protected quotation '.$locale,
            ]);
            $filter = ['q' => $rfq->rfq_number];
            $this->assertSame(1, $completion->paginateRfqs($actor, $context, $filter)->total());

            $rfqId = (int) $rfq->id;
            $requestId = (int) $request->id;
            $auditBefore = DB::table('audit_logs')->count();
            $quotesBefore = DB::table('enterprise_procurement_quotes')->count();
            $rfqsBefore = DB::table('enterprise_procurement_rfqs')->count();
            foreach (['rfq', 'request'] as $mode) {
                $injected = false;
                $armed = true;
                try {
                    $completion->paginateRfqs($actor, $context, $filter);
                    $this->fail('A stale RFQ or foreign source request must not return joined data.');
                } catch (HttpException $exception) {
                    $this->assertTrue($injected, 'Actual RFQ page SQL must trigger transfer.');
                    $this->assertSame(404, $exception->getStatusCode());
                } finally {
                    $armed = false;
                }

                // A transfer before the SELECT must also hide the joined
                // source request; no stale supplier or request number is safe.
                $this->assertSame(0, $completion->paginateRfqs($actor, $context, $filter)->total());
                DB::table($mode === 'rfq' ? 'enterprise_procurement_rfqs' : 'enterprise_purchase_requests')
                    ->where('id', $mode === 'rfq' ? $rfqId : $requestId)
                    ->update(['store_id' => $store->id]);

                $this->assertSame(1, $completion->paginateRfqs($actor, $context, $filter)->total());
                $this->assertSame($auditBefore, DB::table('audit_logs')->count());
                $this->assertSame($quotesBefore, DB::table('enterprise_procurement_quotes')->count());
                $this->assertSame($rfqsBefore, DB::table('enterprise_procurement_rfqs')->count());
            }
        }
    }

    public function test_rfq_pagination_denies_late_same_store_rfq_or_source_metadata_changes_in_ar_and_en(): void
    {
        $this->enableProcurement();
        [$actor, , $context] = $this->scopedUser($this->allPermissions(), 'P135-RFQ-SNAPSHOT');
        $requests = app(PurchaseRequestManager::class);
        $completion = app(ProcurementCompletionManager::class);

        $armed = false;
        $injected = false;
        $mutation = [];
        DB::listen(static function ($query) use (&$armed, &$injected, &$mutation): void {
            $sql = strtolower((string) $query->sql);
            if (! $armed || $injected || ! str_contains($sql, 'select')
                || ! str_contains($sql, 'enterprise_procurement_rfqs')
                || ! str_contains($sql, 'enterprise_purchase_requests')
                || ! str_contains($sql, 'order by')) {
                return;
            }

            // A real joined page SELECT has completed. A second write on the
            // same test connection reproduces the stale response boundary;
            // this is not a two-session database isolation certification.
            $armed = false;
            $injected = true;
            DB::table($mutation['table'])->where('id', $mutation['id'])
                ->update([$mutation['field'] => $mutation['next']]);
        });

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $request = $requests->create($actor, $context, [
                'currency_code' => 'KWD',
                'reason' => 'RFQ snapshot verification '.$locale,
                'lines' => [[
                    'item_code' => 'P135-RFQ-SNAPSHOT-'.strtoupper($locale),
                    'description' => 'Same-store late metadata change',
                    'quantity' => 1,
                    'unit' => 'each',
                    'estimated_unit_cost' => 2.000,
                ]],
            ]);
            $requests->submit($actor, $context, $request->id);
            $rfq = $completion->createRfq($actor, $context, $request->id, [
                'title' => 'RFQ before select '.$locale,
            ]);
            $filter = ['q' => $rfq->rfq_number];
            $this->assertSame(1, $completion->paginateRfqs($actor, $context, $filter)->total());

            $auditBefore = DB::table('audit_logs')->count();
            $cases = [
                ['table' => 'enterprise_procurement_rfqs', 'id' => $rfq->id, 'field' => 'title', 'next' => 'Changed title '.$locale],
                ['table' => 'enterprise_procurement_rfqs', 'id' => $rfq->id, 'field' => 'status', 'next' => 'cancelled'],
                ['table' => 'enterprise_purchase_requests', 'id' => $request->id, 'field' => 'request_number', 'next' => 'CHANGED-REQUEST-'.strtoupper($locale)],
            ];

            foreach ($cases as $mutation) {
                $original = DB::table($mutation['table'])->where('id', $mutation['id'])
                    ->value($mutation['field']);
                $injected = false;
                $armed = true;
                try {
                    $completion->paginateRfqs($actor, $context, $filter);
                    $this->fail('Late same-store RFQ or source metadata must not escape.');
                } catch (HttpException $exception) {
                    $this->assertTrue($injected, 'The joined page SELECT must trigger the late write.');
                    $this->assertSame(404, $exception->getStatusCode());
                } finally {
                    $armed = false;
                    DB::table($mutation['table'])->where('id', $mutation['id'])
                        ->update([$mutation['field'] => $original]);
                }

                $page = $completion->paginateRfqs($actor, $context, $filter);
                $this->assertSame(1, $page->total());
                $this->assertSame((int) $rfq->id, (int) $page->items()[0]->id);
                $this->assertSame($auditBefore, DB::table('audit_logs')->count());
            }
        }
    }

    public function test_scoped_supplier_contract_search_preserves_literal_numbers_titles_and_supplier_codes(): void
    {
        $this->enableProcurement();
        [$actor, , $context] = $this->scopedUser($this->allPermissions(), 'PROC-CTR-LITERAL');
        [$foreignActor, , $foreignContext] = $this->scopedUser($this->allPermissions(), 'PROC-CTR-FOREIGN');
        [$roleless, , $rolelessContext] = $this->scopedUser([], 'PROC-CTR-ROLELESS');
        $directory = app(SupplierDirectory::class);
        $completion = app(ProcurementCompletionManager::class);

        $make = function (
            User $owner,
            ResolvedTenantContext $ownerContext,
            string $contractNumber,
            string $supplierCode,
            string $title,
            string $status = 'draft',
            bool $expired = false,
        ) use ($directory, $completion): int {
            $supplier = $directory->create($owner, $ownerContext, [
                'scope_type' => 'store',
                'code' => 'CT-LITERAL-'.strtoupper(substr(hash('sha256', $contractNumber), 0, 12)),
                'name_en' => 'Contract search fixture',
            ]);
            $contract = $completion->createContract($owner, $ownerContext, [
                'supplier_id' => $supplier->id,
                'title' => $title,
                'currency_code' => 'KWD',
                'starts_on' => now()->subDays(30)->toDateString(),
                'ends_on' => now()->addDays(30)->toDateString(),
                'value_ceiling' => 20,
                'quantity_ceiling' => 5,
            ]);
            // Synthetic business references can contain punctuation even when
            // UI creation restricts fresh identifiers. Read filtering must be
            // correct for imported and historically valid legacy references.
            DB::table('enterprise_suppliers')->where('id', $supplier->id)
                ->update(['code' => $supplierCode]);
            DB::table('enterprise_procurement_contracts')->where('id', $contract->id)
                ->update([
                    'contract_number' => $contractNumber,
                    'status' => $status,
                    'ends_on' => $expired
                        ? now()->subDay()->toDateString()
                        : now()->addDays(30)->toDateString(),
                ]);

            return (int) $contract->id;
        };

        $numberId = $make($actor, $context, '%!_CTR-01', 'SUP-CTR-01', 'Ordinary agreement');
        $titleId = $make($actor, $context, 'CTR-TITLE-02', 'SUP-CTR-02', 'Annual Ops_%!\\-Tier', 'terminated');
        $supplierId = $make($actor, $context, 'CTR-SUP-03', '_%!SUP-03', 'Supplier agreement', 'active');
        $expiredId = $make($actor, $context, 'CTR-EXPIRED-04', 'SUP-CTR-04', 'Expired agreement', 'active', true);
        $decoyId = $make($actor, $context, 'CTR-NORMAL-05', 'SUP-NORMAL-05', 'Annual OpsABCD-Tier');
        $make($foreignActor, $foreignContext, '%!_CTR-FOREIGN', '_%!SUP-FOREIGN', 'Annual Ops_%!\\-Foreign');

        $before = [
            'contracts' => DB::table('enterprise_procurement_contracts')->count(),
            'suppliers' => DB::table('enterprise_suppliers')->count(),
            'audit' => DB::table('audit_logs')->count(),
        ];
        $matching = fn (string $q, array $more = []): array => $completion
            ->paginateContracts($actor, $context, ['q' => $q] + $more)
            ->getCollection()->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $this->assertSame([$numberId], $matching('%!_'));
        $this->assertSame([$titleId], $matching('Ops_%!\\'));
        $this->assertSame([$supplierId], $matching('_%!SUP'));
        $this->assertEqualsCanonicalizing([$numberId, $titleId], $matching('%'));
        $this->assertEqualsCanonicalizing([$titleId, $supplierId], $matching('_'));
        $this->assertSame([$titleId], $matching('!'));
        $this->assertSame([$titleId], $matching('\\'));
        $this->assertSame([], $matching('OpsAB%D'));
        $this->assertSame([$decoyId], $matching('CTR-NORMAL'));
        $this->assertSame([], $matching('Ops_%!\\', ['status' => 'draft']));
        $this->assertSame([$titleId], $matching('Ops_%!\\', ['status' => 'terminated']));
        $this->assertSame([$supplierId], $matching('_%!SUP', ['status' => 'active']));
        $this->assertSame([$expiredId], $matching('CTR-EXPIRED', ['status' => 'expired']));
        $this->assertSame([], $matching('CTR-EXPIRED', ['status' => 'active']));
        $this->assertCount(5, $matching(''));
        $this->assertSame(10, $completion->paginateContracts($actor, $context, [], 1)->perPage());
        $this->assertSame(100, $completion->paginateContracts($actor, $context, [], 1000)->perPage());

        try {
            $completion->paginateContracts($roleless, $rolelessContext, ['q' => '%']);
            $this->fail('A role without supplier contract read permission must get HTTP 403.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertSame($before, [
            'contracts' => DB::table('enterprise_procurement_contracts')->count(),
            'suppliers' => DB::table('enterprise_suppliers')->count(),
            'audit' => DB::table('audit_logs')->count(),
        ]);
    }

    public function test_contract_list_and_options_refuse_moved_supplier_scope_in_ar_and_en(): void
    {
        $this->enableProcurement();
        [$actor, $store, $context] = $this->scopedUser($this->allPermissions(), 'P135-CTR-SUPPLIER-LIVE');
        $foreignStore = $this->createRetailStore('P135-CTR-SUPPLIER-FOREIGN');
        $directory = app(SupplierDirectory::class);
        $completion = app(ProcurementCompletionManager::class);

        $armed = false;
        $moved = false;
        $targetSupplierId = null;
        DB::listen(static function ($query) use (&$armed, &$moved, &$targetSupplierId, $foreignStore): void {
            $sql = strtolower((string) $query->sql);
            if (! $armed || $moved || $targetSupplierId === null
                || ! str_contains($sql, 'select')
                || ! str_contains($sql, 'enterprise_procurement_contracts')
                || ! str_contains($sql, 'enterprise_suppliers')
                || ! str_contains($sql, 'order by')) {
                return;
            }
            // Simulate a concurrent persisted supplier transfer immediately
            // AFTER the scoped row SELECT, before the terminal live-owner check.
            // This does not claim an independent two-session MySQL race proof.
            $armed = false;
            $moved = true;
            DB::table('enterprise_suppliers')->where('id', $targetSupplierId)
                ->update(['store_id' => $foreignStore->id]);
        });

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $supplier = $directory->create($actor, $context, [
                'scope_type' => 'store',
                'code' => 'P135-CTR-SUPPLIER-'.strtoupper($locale),
                'name_en' => 'Private supplier contract '.$locale,
            ]);
            $contract = $completion->createContract($actor, $context, [
                'supplier_id' => $supplier->id,
                'title' => 'Supplier contract scope '.$locale,
                'currency_code' => 'KWD',
                'starts_on' => now()->subDay()->toDateString(),
                'ends_on' => now()->addDays(30)->toDateString(),
            ]);
            // The live selector exposes active agreements only. Fixture-only
            // status transition avoids unrelated checker workflow side effects.
            DB::table('enterprise_procurement_contracts')->where('id', $contract->id)
                ->update(['status' => 'active']);
            $filter = ['q' => $contract->contract_number];
            $targetSupplierId = (int) $supplier->id;
            $this->assertSame(1, $completion->paginateContracts($actor, $context, $filter)->total());
            $options = $completion->activeContractOptions($actor, $context, $supplier->id);
            $this->assertCount(1, $options);
            $this->assertSame((int) $contract->id, (int) $options[0]->id);
            $auditBefore = DB::table('audit_logs')->count();
            $contractsBefore = DB::table('enterprise_procurement_contracts')->count();

            foreach (['page', 'options'] as $read) {
                $moved = false;
                $armed = true;
                try {
                    if ($read === 'page') {
                        $completion->paginateContracts($actor, $context, $filter);
                    } else {
                        $completion->activeContractOptions($actor, $context, $supplier->id);
                    }
                    $this->fail('Contract supplier foreign-store transfer must block stale joined financial data.');
                } catch (HttpException $exception) {
                    $this->assertTrue($moved, 'Supplier movement must follow the actual joined SELECT.');
                    $this->assertSame(404, $exception->getStatusCode());
                } finally {
                    $armed = false;
                }
                $this->assertSame(0, $completion->paginateContracts($actor, $context, $filter)->total());
                $this->assertSame([], $completion->activeContractOptions($actor, $context, $supplier->id));
                $this->assertDatabaseHas('enterprise_suppliers', [
                    'id' => $supplier->id,
                    'store_id' => $foreignStore->id,
                ]);
                DB::table('enterprise_suppliers')->where('id', $supplier->id)
                    ->update(['store_id' => $store->id]);
                $this->assertSame(1, $completion->paginateContracts($actor, $context, $filter)->total());
                $this->assertCount(1, $completion->activeContractOptions($actor, $context, $supplier->id));
            }
            $this->assertSame($auditBefore, DB::table('audit_logs')->count());
            $this->assertSame($contractsBefore, DB::table('enterprise_procurement_contracts')->count());
            $targetSupplierId = null;
        }
    }

    public function test_contract_options_reject_late_eligibility_and_terms_changes_in_ar_and_en(): void
    {
        $this->enableProcurement();
        [$actor, , $context] = $this->scopedUser($this->allPermissions(), 'P135-CTR-TERMS-LIVE');
        $directory = app(SupplierDirectory::class);
        $completion = app(ProcurementCompletionManager::class);

        $armed = false;
        $changed = false;
        $targetContract = null;
        $targetSupplier = null;
        $mutation = '';
        $mutations = [
            'status' => ['status' => 'terminated'],
            'start_date' => ['starts_on' => now()->addDays(2)->toDateString()],
            'expiry' => ['ends_on' => now()->subDay()->toDateString()],
            'currency' => ['currency_code' => 'USD'],
            'title' => ['title' => 'Late replaced contract title'],
        ];
        DB::listen(static function ($query) use (&$armed, &$changed, &$targetContract, &$targetSupplier, &$mutation, $mutations): void {
            $sql = strtolower(ltrim((string) $query->sql));
            if (! $armed || $changed || $targetContract === null || $targetSupplier === null
                || ! str_starts_with($sql, 'select')
                || ! str_contains($sql, 'enterprise_procurement_contracts')
                || ! str_contains($sql, 'enterprise_suppliers')
                || ! str_contains($sql, 'order by')) {
                return;
            }

            // Change persisted data after the joined option SELECT but before
            // the current-value recheck, not just before a cached preflight.
            $armed = false;
            $changed = true;
            if ($mutation === 'supplier_code') {
                DB::table('enterprise_suppliers')->where('id', $targetSupplier)
                    ->update(['code' => 'P135-LATE-CODE-CHANGED']);
            } else {
                DB::table('enterprise_procurement_contracts')->where('id', $targetContract)
                    ->update($mutations[$mutation]);
            }
        });

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $supplier = $directory->create($actor, $context, [
                'scope_type' => 'store',
                'code' => 'P135-OPTIONS-TERMS-'.strtoupper($locale),
                'name_en' => 'Live supplier terms '.$locale,
            ]);
            $contract = $completion->createContract($actor, $context, [
                'supplier_id' => $supplier->id,
                'title' => 'Current contract terms '.$locale,
                'currency_code' => 'KWD',
                'starts_on' => now()->subDay()->toDateString(),
                'ends_on' => now()->addDays(30)->toDateString(),
            ]);
            $original = [
                'status' => 'active',
                'title' => 'Current contract terms '.$locale,
                'currency_code' => 'KWD',
                'starts_on' => now()->subDay()->toDateString(),
                'ends_on' => now()->addDays(30)->toDateString(),
            ];
            $targetContract = (int) $contract->id;
            $targetSupplier = (int) $supplier->id;
            DB::table('enterprise_procurement_contracts')->where('id', $targetContract)
                ->update(['status' => 'active']);

            $this->assertCount(1, $completion->activeContractOptions($actor, $context, $targetSupplier));
            $auditBefore = DB::table('audit_logs')->count();
            foreach (['status', 'start_date', 'expiry', 'currency', 'title', 'supplier_code'] as $change) {
                $mutation = $change;
                $changed = false;
                $armed = true;
                try {
                    $completion->activeContractOptions($actor, $context, $targetSupplier);
                    $this->fail('Late '.$change.' must deny stale contract options in '.$locale);
                } catch (HttpException $exception) {
                    $this->assertSame(404, $exception->getStatusCode());
                } finally {
                    $armed = false;
                }
                $this->assertTrue($changed, 'The real scoped options SELECT must trigger '.$change);
                $this->assertSame($auditBefore, DB::table('audit_logs')->count());

                DB::table('enterprise_procurement_contracts')->where('id', $targetContract)
                    ->update($original);
                DB::table('enterprise_suppliers')->where('id', $targetSupplier)
                    ->update(['code' => $supplier->code]);
                $restored = $completion->activeContractOptions($actor, $context, $targetSupplier);
                $this->assertCount(1, $restored);
                $this->assertSame($targetContract, (int) $restored[0]->id);
                $this->assertSame('KWD', $restored[0]->currency_code);
            }
            $targetContract = null;
            $targetSupplier = null;
        }
    }

    public function test_contract_page_rejects_late_same_store_financial_and_supplier_changes_in_ar_and_en(): void
    {
        $this->enableProcurement();
        [$actor, , $context] = $this->scopedUser($this->allPermissions(), 'P135-CTR-PAGE-SNAPSHOT');
        $directory = app(SupplierDirectory::class);
        $completion = app(ProcurementCompletionManager::class);

        $armed = false;
        $injected = false;
        $mutation = [];
        DB::listen(static function ($query) use (&$armed, &$injected, &$mutation): void {
            $sql = strtolower(ltrim((string) $query->sql));
            if (! $armed || $injected || ! str_starts_with($sql, 'select')
                || ! str_contains($sql, 'enterprise_procurement_contracts')
                || ! str_contains($sql, 'enterprise_suppliers')
                || ! str_contains($sql, 'order by')) {
                return;
            }

            // Interleave a same-scope persisted write AFTER the real joined
            // page SQL but BEFORE the exact-snapshot recheck. This is a
            // deterministic same-connection test, not two-session DB proof.
            $armed = false;
            $injected = true;
            DB::table($mutation['table'])->where('id', $mutation['id'])
                ->update([$mutation['field'] => $mutation['next']]);
        });

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $supplier = $directory->create($actor, $context, [
                'scope_type' => 'store',
                'code' => 'P135-CTR-SNAPSHOT-'.strtoupper($locale),
                'name_en' => 'Protected contract supplier '.$locale,
            ]);
            $contract = $completion->createContract($actor, $context, [
                'supplier_id' => $supplier->id,
                'title' => 'Protected contract page '.$locale,
                'currency_code' => 'KWD',
                'starts_on' => now()->subDay()->toDateString(),
                'ends_on' => now()->addDays(30)->toDateString(),
                'value_ceiling' => 20,
            ]);
            $filter = ['q' => $contract->contract_number];
            $this->assertSame(1, $completion->paginateContracts($actor, $context, $filter)->total());
            $auditBefore = DB::table('audit_logs')->count();
            $cases = [
                ['table' => 'enterprise_procurement_contracts', 'id' => $contract->id, 'field' => 'title', 'next' => 'Updated contract '.$locale],
                ['table' => 'enterprise_procurement_contracts', 'id' => $contract->id, 'field' => 'status', 'next' => 'terminated'],
                ['table' => 'enterprise_procurement_contracts', 'id' => $contract->id, 'field' => 'currency_code', 'next' => 'USD'],
                ['table' => 'enterprise_procurement_contracts', 'id' => $contract->id, 'field' => 'value_ceiling', 'next' => 37],
                ['table' => 'enterprise_suppliers', 'id' => $supplier->id, 'field' => 'name_en', 'next' => 'Renamed supplier '.$locale],
                ['table' => 'enterprise_suppliers', 'id' => $supplier->id, 'field' => 'code', 'next' => 'P135-SUPPLIER-REPLACED-'.strtoupper($locale)],
            ];
            foreach ($cases as $mutation) {
                $original = DB::table($mutation['table'])->where('id', $mutation['id'])
                    ->value($mutation['field']);
                $injected = false;
                $armed = true;
                try {
                    $completion->paginateContracts($actor, $context, $filter);
                    $this->fail('Late same-scope contract or supplier change must be denied.');
                } catch (HttpException $exception) {
                    $this->assertTrue($injected, 'The real joined page SELECT must trigger the change.');
                    $this->assertSame(404, $exception->getStatusCode());
                } finally {
                    $armed = false;
                    DB::table($mutation['table'])->where('id', $mutation['id'])
                        ->update([$mutation['field'] => $original]);
                }

                $page = $completion->paginateContracts($actor, $context, $filter);
                $this->assertSame(1, $page->total());
                $this->assertSame((int) $contract->id, (int) $page->items()[0]->id);
                $this->assertSame($auditBefore, DB::table('audit_logs')->count());
            }
        }
    }

    public function test_contract_page_rejects_late_store_transfer_and_persisted_view_revoke_in_ar_and_en(): void
    {
        $this->enableProcurement();
        [$actor, $store, $context] = $this->scopedUser($this->allPermissions(), 'P135-CTR-PAGE-LIVE');
        $foreignStore = $this->createRetailStore('P135-CTR-PAGE-FOREIGN');
        $directory = app(SupplierDirectory::class);
        $completion = app(ProcurementCompletionManager::class);
        $permissionId = Permission::query()->where('code', 'procurement.purchase_orders.view')->firstOrFail()->id;

        $armed = false;
        $injected = false;
        $mode = '';
        $targetContractId = null;
        DB::listen(static function ($query) use (
            $actor, $permissionId, $foreignStore, &$armed, &$injected, &$mode, &$targetContractId
        ): void {
            $sql = strtolower((string) $query->sql);
            if (! $armed || $injected || $targetContractId === null
                || ! str_contains($sql, 'select')
                || ! str_contains($sql, 'enterprise_procurement_contracts')
                || ! str_contains($sql, 'order by')) {
                return;
            }

            // Deliberate post-SELECT same-connection interleaving. This is
            // not independently verified two-session MySQL concurrency.
            $armed = false;
            $injected = true;
            if ($mode === 'transfer') {
                DB::table('enterprise_procurement_contracts')
                    ->where('id', $targetContractId)
                    ->update(['store_id' => $foreignStore->id]);
            } else {
                DB::table('user_permission_overrides')->insert([
                    'user_id' => $actor->id,
                    'permission_id' => $permissionId,
                    'scope_key' => 'global',
                    'store_id' => null,
                    'effect' => 'deny',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                DB::table('users')->where('id', $actor->id)
                    ->update(['has_permission_overrides' => true]);
            }
        });

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $supplier = $directory->create($actor, $context, [
                'scope_type' => 'store',
                'code' => 'P135-CTR-PAGE-'.strtoupper($locale),
                'name_en' => 'Safe contract pagination '.$locale,
            ]);
            $contract = $completion->createContract($actor, $context, [
                'supplier_id' => $supplier->id,
                'title' => 'Protected store contract '.$locale,
                'currency_code' => 'KWD',
                'starts_on' => now()->subDay()->toDateString(),
                'ends_on' => now()->addDays(30)->toDateString(),
            ]);
            $filter = ['q' => $contract->contract_number];
            $this->assertSame(1, $completion->paginateContracts($actor, $context, $filter)->total());

            $targetContractId = $contract->id;
            $auditBefore = DB::table('audit_logs')->count();
            $contractCount = DB::table('enterprise_procurement_contracts')->count();
            foreach (['transfer', 'revoke'] as $mode) {
                $injected = false;
                $armed = true;
                try {
                    $completion->paginateContracts($actor, $context, $filter);
                    $this->fail('Late loss of store scope or VIEW must never return cached contract financial data.');
                } catch (HttpException $exception) {
                    $this->assertTrue($injected, 'The denial must be injected after actual contract page SQL.');
                    $this->assertSame($mode === 'transfer' ? 404 : 403, $exception->getStatusCode());
                } finally {
                    $armed = false;
                }

                if ($mode === 'transfer') {
                    $this->assertSame(0, $completion->paginateContracts($actor, $context, $filter)->total());
                    DB::table('enterprise_procurement_contracts')
                        ->where('id', $contract->id)
                        ->update(['store_id' => $store->id]);
                } else {
                    $this->assertFalse((bool) $actor->has_permission_overrides);
                    $this->assertTrue((bool) $actor->fresh()->has_permission_overrides);
                    try {
                        $completion->paginateContracts($actor, $context, $filter);
                        $this->fail('Persisted VIEW DENY must block repeated reads.');
                    } catch (HttpException $exception) {
                        $this->assertSame(403, $exception->getStatusCode());
                    }
                    DB::table('user_permission_overrides')
                        ->where('user_id', $actor->id)
                        ->where('permission_id', $permissionId)
                        ->delete();
                    DB::table('users')->where('id', $actor->id)
                        ->update(['has_permission_overrides' => false]);
                }
                $this->assertSame($contractCount, DB::table('enterprise_procurement_contracts')->count());
                $this->assertSame($auditBefore, DB::table('audit_logs')->count());
                $this->assertSame(1, $completion->paginateContracts($actor, $context, $filter)->total());
            }
            // Do not pollute the next locale's contract match.
            DB::table('enterprise_procurement_contracts')
                ->where('id', $contract->id)
                ->update(['store_id' => $foreignStore->id]);
        }
    }

    public function test_rfq_create_publish_cancel_recheck_persisted_manage_deny_after_module_lock_in_ar_and_en(): void
    {
        $this->enableProcurement();
        $completion = app(ProcurementCompletionManager::class);
        $requests = app(PurchaseRequestManager::class);
        $directory = app(SupplierDirectory::class);
        $permissionId = Permission::query()
            ->where('code', 'procurement.purchase_requests.manage')->firstOrFail()->id;
        $armed = false;
        $injected = false;
        $subject = null;
        $baselineTransactionLevel = DB::transactionLevel();

        // Deterministic same-connection interleaving at the module lock:
        // a preflight permission must not authorize a later write. This does
        // not claim a separate-session MySQL locking certification.
        DB::listen(static function ($query) use (
            &$armed, &$injected, &$subject, $permissionId, $baselineTransactionLevel
        ): void {
            $sql = strtolower(ltrim((string) $query->sql));
            if (! $armed || $injected || $subject === null
                || DB::transactionLevel() <= $baselineTransactionLevel
                || ! str_starts_with($sql, 'select')
                || ! str_contains($sql, 'enterprise_modules')) {
                return;
            }

            $armed = false;
            $injected = true;
            DB::table('user_permission_overrides')->insert([
                'user_id' => $subject->id,
                'permission_id' => $permissionId,
                'scope_key' => 'global',
                'store_id' => null,
                'effect' => 'deny',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('users')->where('id', $subject->id)
                ->update(['has_permission_overrides' => true]);
        });

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            [$actor, , $context] = $this->scopedUser(
                $this->allPermissions(), 'P135-RFQ-WRITE-'.strtoupper($locale),
            );
            $supplier = $directory->create($actor, $context, [
                'scope_type' => 'store',
                'code' => 'P135-RFQ-SUP-'.strtoupper($locale),
                'name_en' => 'RFQ late permission supplier',
            ]);
            $request = $requests->create($actor, $context, [
                'currency_code' => 'KWD',
                'reason' => 'RFQ late permission check',
                'lines' => [[
                    'item_code' => 'P135-RFQ-AUTH',
                    'description' => 'Authorization regression',
                    'quantity' => 1,
                    'unit' => 'each',
                    'estimated_unit_cost' => 1.000,
                ]],
            ]);
            $requests->submit($actor, $context, $request->id);

            $assertLateDeny = function (callable $mutation) use (
                $actor, $permissionId, &$armed, &$injected, &$subject
            ): void {
                $beforeAudit = DB::table('audit_logs')->count();
                $armed = true;
                $injected = false;
                $subject = $actor;
                try {
                    $mutation();
                    $this->fail('Revocation inside module-locked RFQ write must deny access.');
                } catch (HttpException $exception) {
                    $this->assertSame(403, $exception->getStatusCode());
                } finally {
                    $armed = false;
                    $subject = null;
                }
                $this->assertTrue($injected);
                $this->assertSame($beforeAudit, DB::table('audit_logs')->count());
                $this->assertFalse((bool) $actor->fresh()->has_permission_overrides);
                $this->assertSame(0, DB::table('user_permission_overrides')
                    ->where('user_id', $actor->id)
                    ->where('permission_id', $permissionId)->count());
            };

            $beforeRfqs = DB::table('enterprise_procurement_rfqs')->count();
            $assertLateDeny(static function () use ($completion, $actor, $context, $request): void {
                $completion->createRfq($actor, $context, $request->id, ['title' => 'Denied draft']);
            });
            $this->assertSame($beforeRfqs, DB::table('enterprise_procurement_rfqs')->count());

            $rfq = $completion->createRfq($actor, $context, $request->id, [
                'title' => 'Authorized draft',
                'response_due_at' => now()->addDays(7)->format('Y-m-d H:i:s'),
            ]);
            $assertLateDeny(static function () use ($completion, $actor, $context, $rfq, $supplier): void {
                $completion->publishRfq($actor, $context, $rfq->id, [$supplier->id]);
            });
            $this->assertSame('draft', DB::table('enterprise_procurement_rfqs')
                ->where('id', $rfq->id)->value('status'));
            $this->assertSame(0, DB::table('enterprise_procurement_rfq_invitations')
                ->where('rfq_id', $rfq->id)->count());

            $tokens = $completion->publishRfq($actor, $context, $rfq->id, [$supplier->id]);
            $this->assertCount(1, $tokens);
            $assertLateDeny(static function () use ($completion, $actor, $context, $rfq): void {
                $completion->cancelRfq($actor, $context, $rfq->id);
            });
            $this->assertSame('published', DB::table('enterprise_procurement_rfqs')
                ->where('id', $rfq->id)->value('status'));
            $this->assertSame('invited', DB::table('enterprise_procurement_rfq_invitations')
                ->where('rfq_id', $rfq->id)->value('status'));

            $completion->cancelRfq($actor, $context, $rfq->id);
            $this->assertSame('cancelled', DB::table('enterprise_procurement_rfqs')
                ->where('id', $rfq->id)->value('status'));
            $this->assertSame('revoked', DB::table('enterprise_procurement_rfq_invitations')
                ->where('rfq_id', $rfq->id)->value('status'));
        }
    }

    public function test_rfq_portal_quote_award_and_savings_preserve_canonical_procurement_chain(): void
    {
        Storage::fake('local');
        $this->enableProcurement();
        [$actor, $store, $context] = $this->scopedUser($this->allPermissions(), 'PROC-COMP-RFQ');

        $supplier = app(SupplierDirectory::class)->create($actor, $context, [
            'scope_type' => 'store',
            'code' => 'PROC-RFQ-SUP',
            'name_en' => 'RFQ Supplier',
            'name_ar' => 'مورد عرض السعر',
        ]);

        $requests = app(PurchaseRequestManager::class);
        $request = $requests->create($actor, $context, [
            'currency_code' => 'KWD',
            'reason' => 'RFQ lifecycle',
            'lines' => [[
                'item_code' => 'PROC-RFQ-SKU',
                'description' => 'RFQ item',
                'quantity' => 2,
                'unit' => 'case',
                'estimated_unit_cost' => 5.000,
            ]],
        ]);
        $requests->submit($actor, $context, $request->id);
        [$checker, $checkerContext] = ProcurementSecondApprover::forSameStore($actor, $context);
        $requests->approve($checker, $checkerContext, $request->id);

        $completion = app(ProcurementCompletionManager::class);
        $rfq = $completion->createRfq($actor, $context, $request->id, [
            'title' => 'RFQ lifecycle proof',
            'response_due_at' => now()->addDays(7)->format('Y-m-d H:i:s'),
        ]);
        $tokens = $completion->publishRfq($actor, $context, $rfq->id, [$supplier->id]);

        $this->assertCount(1, $tokens);
        $token = $tokens[0]['token'];
        $this->assertSame(
            hash('sha256', $token),
            DB::table('enterprise_procurement_rfq_invitations')
                ->where('rfq_id', $rfq->id)
                ->value('token_hash'),
        );
        $this->assertStringNotContainsString(
            $token,
            (string) DB::table('enterprise_procurement_rfq_invitations')
                ->where('rfq_id', $rfq->id)
                ->value('token_hash'),
        );

        $this->get(route('supplier.rfq.show', ['token' => $token]))
            ->assertOk()
            ->assertSee($rfq->rfq_number);

        $lineId = (int) DB::table('enterprise_procurement_rfq_lines')
            ->where('rfq_id', $rfq->id)
            ->value('id');

        $this->post(route('supplier.rfq.submit', ['token' => $token]), [
            'valid_until' => now()->addDays(14)->toDateString(),
            'lead_time_days' => 3,
            'notes' => 'Supplier quote',
            'attachment' => UploadedFile::fake()->create('supplier-quote.pdf', 12, 'application/pdf'),
            'lines' => [[
                'rfq_line_id' => $lineId,
                'unit_price' => 4.000,
                'lead_time_days' => 3,
            ]],
        ])->assertRedirect();

        $quote = DB::table('enterprise_procurement_quotes')
            ->where('rfq_id', $rfq->id)
            ->first();
        $this->assertNotNull($quote);
        $this->assertSame('submitted', $quote->status);
        $this->assertSame('8.000', number_format((float) $quote->total_amount, 3, '.', ''));

        $quoteDocument = DB::table('enterprise_procurement_quote_documents')
            ->where('quote_id', $quote->id)
            ->first();
        $this->assertNotNull($quoteDocument);
        Storage::disk('local')->assertExists($quoteDocument->storage_path);

        try {
            $completion->awardRfq($actor, $context, $rfq->id, $quote->id);
            $this->fail('The RFQ creator must not award their own request.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('decision', $exception->errors());
        }
        $this->assertDatabaseHas('enterprise_procurement_rfqs', [
            'id' => $rfq->id,
            'status' => 'published',
        ]);
        $this->assertDatabaseMissing('enterprise_purchase_orders', [
            'procurement_rfq_id' => $rfq->id,
        ]);

        // A valid checker may lose either required grant after the unlocked
        // preflight. No award, purchase order or audit may escape that denial.
        $awardManageId = Permission::query()
            ->where('code', 'procurement.purchase_orders.manage')->firstOrFail()->id;
        $awardArmed = false;
        $awardInjected = false;
        $awardBaseLevel = DB::transactionLevel();
        DB::listen(static function ($query) use (
            &$awardArmed, &$awardInjected, $awardBaseLevel, $checker, $awardManageId
        ): void {
            $sql = strtolower(ltrim((string) $query->sql));
            if (! $awardArmed || $awardInjected
                || DB::transactionLevel() <= $awardBaseLevel
                || ! str_starts_with($sql, 'select')
                || ! str_contains($sql, 'enterprise_modules')) {
                return;
            }

            $awardArmed = false;
            $awardInjected = true;
            DB::table('user_permission_overrides')->insert([
                'user_id' => $checker->id,
                'permission_id' => $awardManageId,
                'scope_key' => 'global',
                'store_id' => null,
                'effect' => 'deny',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('users')->where('id', $checker->id)
                ->update(['has_permission_overrides' => true]);
        });
        $awardAuditBefore = DB::table('audit_logs')->count();
        $awardArmed = true;
        try {
            $completion->awardRfq($checker, $checkerContext, $rfq->id, $quote->id);
            $this->fail('Award must not accept a revoked persisted PO manage permission.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        } finally {
            $awardArmed = false;
        }
        $this->assertTrue($awardInjected);
        $this->assertFalse((bool) $checker->fresh()->has_permission_overrides);
        $this->assertSame($awardAuditBefore, DB::table('audit_logs')->count());
        $this->assertSame('published', DB::table('enterprise_procurement_rfqs')
            ->where('id', $rfq->id)->value('status'));
        $this->assertDatabaseMissing('enterprise_purchase_orders', [
            'procurement_rfq_id' => $rfq->id,
        ]);

        $order = $completion->awardRfq($checker, $checkerContext, $rfq->id, $quote->id);
        $this->assertSame($supplier->id, (int) $order->supplier_id);
        $this->assertSame($rfq->id, (int) $order->procurement_rfq_id);
        $this->assertSame($quote->id, (int) $order->awarded_quote_id);
        $this->assertDatabaseHas('enterprise_purchase_order_lines', [
            'purchase_order_id' => $order->id,
            'unit_price' => 4.000,
        ]);

        $savings = $completion->report($actor, $context, 'savings', [
            'from' => now()->subDay()->toDateString(),
            'to' => now()->addDay()->toDateString(),
        ]);
        $this->assertCount(1, $savings['rows']);
        $this->assertSame('2', rtrim(rtrim(number_format((float) $savings['rows'][0]['savings'], 3, '.', ''), '0'), '.'));

        $dashboard = $completion->dashboard($actor, $context, [
            'from' => now()->subDay()->toDateString(),
            'to' => now()->addDay()->toDateString(),
        ]);
        $this->assertArrayHasKey('spend_by_category', $dashboard['charts']);
        $this->assertArrayHasKey('po_aging', $dashboard['charts']);
        $this->assertNotEmpty($dashboard['charts']['savings']);

        // The authorized RFQ was awarded at Store A, but the supplier is a
        // separate live legal/store entitlement. Historic pricing cannot
        // reveal a supplier moved to Store B through either report entry.
        $foreignStore = $this->createRetailStore('P135-RFQ-SAVINGS-FOREIGN');
        $readSavings = fn (): array => $completion->report($actor, $context, 'savings', [
            'from' => now()->subDay()->toDateString(),
            'to' => now()->addDay()->toDateString(),
        ])['rows'];
        $readSavingsBridge = fn (): array => $completion->reportForStore(
            'savings',
            $store->id,
            ['from' => now()->subDay()->toDateString(), 'to' => now()->addDay()->toDateString()],
            25,
            0,
            $context->enterpriseScope,
        )['rows'];
        $readSavingsChart = fn (): array => $completion->dashboard($actor, $context, [
            'from' => now()->subDay()->toDateString(),
            'to' => now()->addDay()->toDateString(),
        ])['charts']['savings'];

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $this->assertSame([$rfq->rfq_number], array_column($readSavings(), 'rfq_number'));
            $this->assertSame([$rfq->rfq_number], array_column($readSavingsBridge(), 'rfq_number'));
            $this->assertSame([$rfq->rfq_number], array_column($readSavingsChart(), 'label'));

            $auditBefore = DB::table('audit_logs')->count();
            DB::table('enterprise_suppliers')->where('id', $supplier->id)
                ->update(['scope_type' => 'store', 'store_id' => $foreignStore->id]);
            $this->assertSame([], $readSavings(), 'A transferred supplier must not leak RFQ financials.');
            $this->assertSame([], $readSavingsBridge(), 'BI cannot bypass live supplier scope.');
            $this->assertSame([], $readSavingsChart(), 'Dashboard savings must not bypass live supplier scope.');
            $this->assertSame($auditBefore, DB::table('audit_logs')->count());

            // Preserve legitimate company-wide supplier access and exact
            // original-store access, including the bridge's independent read.
            DB::table('enterprise_suppliers')->where('id', $supplier->id)
                ->update(['scope_type' => 'company', 'store_id' => null]);
            $this->assertSame([$rfq->rfq_number], array_column($readSavings(), 'rfq_number'));
            $this->assertSame([$rfq->rfq_number], array_column($readSavingsBridge(), 'rfq_number'));
            $this->assertSame([$rfq->rfq_number], array_column($readSavingsChart(), 'label'));
            DB::table('enterprise_suppliers')->where('id', $supplier->id)
                ->update(['scope_type' => 'store', 'store_id' => $store->id]);
            $this->assertSame([$rfq->rfq_number], array_column($readSavings(), 'rfq_number'));
            $this->assertSame([$rfq->rfq_number], array_column($readSavingsBridge(), 'rfq_number'));
            $this->assertSame([$rfq->rfq_number], array_column($readSavingsChart(), 'label'));
            $this->assertSame($auditBefore, DB::table('audit_logs')->count());
        }
    }

    public function test_supplier_create_update_and_archive_recheck_live_manage_in_ar_and_en(): void
    {
        $this->enableProcurement();
        [$actor, , $context] = $this->scopedUser(
            $this->allPermissions(), 'P135-SUP-WRITE-LIVE-MANAGE',
        );
        $directory = app(SupplierDirectory::class);
        $permissionId = Permission::query()
            ->where('code', 'procurement.suppliers.manage')->firstOrFail()->id;
        $baseTransactionLevel = DB::transactionLevel();
        $armed = false;
        $injected = false;
        $phase = '';

        // A deterministic same-connection SQL seam tests revoked grants
        // after create's code preflight, or after update/archive's row lock.
        // It does NOT stand in for independent concurrent DB sessions.
        DB::listen(static function ($query) use (
            &$armed, &$injected, &$phase, $actor, $permissionId, $baseTransactionLevel
        ): void {
            $sql = strtolower(ltrim((string) $query->sql));
            if (! $armed || $injected || ! str_starts_with($sql, 'select')
                || ! str_contains($sql, 'enterprise_suppliers')) {
                return;
            }

            $inTransaction = DB::transactionLevel() > $baseTransactionLevel;
            if (($phase === 'preflight' && $inTransaction)
                || ($phase === 'locked' && ! $inTransaction)) {
                return;
            }

            $armed = false;
            $injected = true;
            DB::table('user_permission_overrides')->insert([
                'user_id' => $actor->id,
                'permission_id' => $permissionId,
                'scope_key' => 'global',
                'store_id' => null,
                'effect' => 'deny',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('users')->where('id', $actor->id)
                ->update(['has_permission_overrides' => true]);
        });

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $code = 'P135-SUP-LATE-'.strtoupper($locale);
            $attributes = [
                'scope_type' => 'store',
                'code' => $code,
                'name_en' => 'Supplier live writer '.$locale,
            ];
            $beforeSuppliers = DB::table('enterprise_suppliers')->count();
            $beforeAudit = DB::table('audit_logs')->count();
            $phase = 'preflight';
            $injected = false;
            $armed = true;

            try {
                $directory->create($actor, $context, $attributes);
                $this->fail('Persisted MANAGE DENY after supplier code preflight must stop creation.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            } finally {
                $armed = false;
            }

            $this->assertTrue($injected, 'Code availability SELECT must trigger the preflight DENY.');
            $this->assertSame($beforeSuppliers, DB::table('enterprise_suppliers')->count());
            $this->assertSame($beforeAudit, DB::table('audit_logs')->count());
            $this->assertTrue((bool) $actor->fresh()->has_permission_overrides);
            $this->assertFalse((bool) $actor->has_permission_overrides);

            // This first DENY occurs before the write transaction and is
            // intentionally persistent until the fixture explicitly clears it.
            DB::table('user_permission_overrides')
                ->where('user_id', $actor->id)->where('permission_id', $permissionId)->delete();
            DB::table('users')->where('id', $actor->id)
                ->update(['has_permission_overrides' => false]);

            $supplier = $directory->create($actor, $context, $attributes);
            $this->assertSame($beforeSuppliers + 1, DB::table('enterprise_suppliers')->count());

            $assertLockedDeny = function (callable $write) use (
                &$armed, &$injected, &$phase, $actor, $permissionId
            ): void {
                $beforeAudit = DB::table('audit_logs')->count();
                $phase = 'locked';
                $injected = false;
                $armed = true;
                try {
                    $write();
                    $this->fail('Manage DENY after supplier row lock must abort mutation.');
                } catch (HttpException $exception) {
                    $this->assertSame(403, $exception->getStatusCode());
                } finally {
                    $armed = false;
                }
                $this->assertTrue($injected, 'Locked supplier SELECT must trigger DENY.');
                // This DENY occurs inside the save transaction, so rollback
                // must remove the override and preserve the actor's flag.
                $this->assertFalse((bool) $actor->fresh()->has_permission_overrides);
                $this->assertSame(0, DB::table('user_permission_overrides')
                    ->where('user_id', $actor->id)->where('permission_id', $permissionId)->count());
                $this->assertSame($beforeAudit, DB::table('audit_logs')->count());
            };

            $assertLockedDeny(static function () use ($directory, $actor, $context, $supplier): void {
                $directory->update($actor, $context, $supplier->id, ['name_en' => 'UNAUTHORIZED']);
            });
            $this->assertDatabaseHas('enterprise_suppliers', [
                'id' => $supplier->id, 'name_en' => $attributes['name_en'],
            ]);
            $updated = $directory->update($actor, $context, $supplier->id, [
                'name_en' => 'Authorized '.$locale,
            ]);
            $this->assertSame('Authorized '.$locale, $updated->name_en);

            $assertLockedDeny(static function () use ($directory, $actor, $context, $supplier): void {
                $directory->archive($actor, $context, $supplier->id);
            });
            $this->assertDatabaseHas('enterprise_suppliers', [
                'id' => $supplier->id, 'status' => 'active',
            ]);
            $this->assertSame('inactive', $directory->archive(
                $actor, $context, $supplier->id,
            )->status);
        }
    }

    public function test_supplier_document_registration_denies_manage_revocation_after_supplier_lock_in_ar_and_en(): void
    {
        $this->enableProcurement();
        [$actor, , $context] = $this->scopedUser(
            $this->allPermissions(), 'P135-SUP-DOC-LATE-DENY',
        );
        $directory = app(SupplierDirectory::class);
        $permissionId = Permission::query()
            ->where('code', 'procurement.suppliers.manage')->firstOrFail()->id;
        $armed = false;
        $injected = false;
        $targetId = null;
        $baselineTransactionLevel = DB::transactionLevel();

        // Inject a real persisted DENY after the supplier's row-locked SELECT
        // while its registration transaction is still open. One connection
        // deterministically tests the late-grant seam, not cross-DB-session
        // concurrency behavior.
        DB::listen(static function ($query) use (
            &$armed, &$injected, &$targetId, $actor, $permissionId, $baselineTransactionLevel
        ): void {
            $sql = strtolower(ltrim((string) $query->sql));
            if (! $armed || $injected || $targetId === null
                || DB::transactionLevel() <= $baselineTransactionLevel
                || ! str_starts_with($sql, 'select')
                || ! str_contains($sql, 'enterprise_suppliers')) {
                return;
            }

            $armed = false;
            $injected = true;
            DB::table('user_permission_overrides')->insert([
                'user_id' => $actor->id,
                'permission_id' => $permissionId,
                'scope_key' => 'global',
                'store_id' => null,
                'effect' => 'deny',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('users')->where('id', $actor->id)
                ->update(['has_permission_overrides' => true]);
        });

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $supplier = $directory->create($actor, $context, [
                'scope_type' => 'store',
                'code' => 'P135-SUP-DOC-DENY-'.strtoupper($locale),
                'name_en' => 'Live supplier document '.$locale,
            ]);
            $targetId = (int) $supplier->id;
            $beforeDocuments = DB::table('enterprise_supplier_documents')->count();
            $beforeAudit = DB::table('audit_logs')->count();
            $injected = false;
            $armed = true;

            try {
                $directory->registerDocument($actor, $context, $targetId, [
                    'category' => 'registration',
                    'title' => 'Refuse stale grant '.$locale,
                ]);
                $this->fail('A persisted supplier-manage DENY after the lock must abort registration.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            } finally {
                $armed = false;
            }

            $this->assertTrue($injected, 'The supplier-locked SELECT must trigger the late DENY.');
            $this->assertFalse((bool) $actor->fresh()->has_permission_overrides);
            $this->assertSame(0, DB::table('user_permission_overrides')
                ->where('user_id', $actor->id)->where('permission_id', $permissionId)->count());
            $this->assertSame($beforeDocuments, DB::table('enterprise_supplier_documents')->count());
            $this->assertSame($beforeAudit, DB::table('audit_logs')->count());

            $registered = $directory->registerDocument($actor, $context, $targetId, [
                'category' => 'registration',
                'title' => 'Authorized supplier document '.$locale,
            ]);
            $this->assertSame((int) $supplier->id, (int) $registered->supplier_id);
            $this->assertSame($beforeDocuments + 1, DB::table('enterprise_supplier_documents')->count());
            $this->assertSame($beforeAudit + 1, DB::table('audit_logs')->count());
        }
    }

    public function test_supplier_governance_rechecks_module_shutdown_after_preflight_in_ar_and_en(): void
    {
        $this->enableProcurement();
        [$actor, , $context] = $this->scopedUser($this->allPermissions(), 'PROC-SUP-GOV-SHUTDOWN');
        $directory = app(SupplierDirectory::class);
        $completion = app(ProcurementCompletionManager::class);

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $supplier = $directory->create($actor, $context, [
                'scope_type' => 'store',
                'code' => 'PROC-GOV-SHUTDOWN-'.strtoupper($locale),
                'name_en' => 'Shutdown Governance Supplier '.$locale,
            ]);
            $before = DB::table('enterprise_suppliers')->where('id', $supplier->id)->first();
            $auditBefore = DB::table('audit_logs')->count();
            $shutdownAfterPreflight = false;

            // Revoke the module immediately after ModuleRegistry's preflight
            // SELECT returned its enabled registration. The write transaction
            // must independently lock/recheck state before supplier mutation.
            DB::listen(static function ($query) use (&$shutdownAfterPreflight): void {
                $sql = strtolower((string) $query->sql);
                if ($shutdownAfterPreflight
                    || ! str_contains($sql, 'enterprise_modules')
                    || ! str_contains($sql, 'select')) {
                    return;
                }

                $shutdownAfterPreflight = true;
                DB::table('enterprise_modules')->where('code', 'procurement')
                    ->update(['state' => ModuleState::DISABLED->value]);
            });

            $attributes = [
                'qualification_status' => 'qualified',
                'blocked' => true,
                'blocked_reason' => 'Governance shutdown regression',
            ];
            try {
                $completion->updateSupplierGovernance($actor, $context, $supplier->id, $attributes);
                $this->fail('Supplier governance cannot write after procurement shuts down.');
            } catch (HttpException $exception) {
                $this->assertSame(404, $exception->getStatusCode());
            }

            $this->assertTrue($shutdownAfterPreflight, 'Must disable after the enabled preflight.');
            $unchanged = DB::table('enterprise_suppliers')->where('id', $supplier->id)->first();
            $this->assertSame($before->status, $unchanged->status);
            $this->assertSame($before->qualification_status, $unchanged->qualification_status);
            $this->assertSame($before->blocked_reason, $unchanged->blocked_reason);
            $this->assertSame($auditBefore, DB::table('audit_logs')->count());

            DB::table('enterprise_modules')->where('code', 'procurement')
                ->update(['state' => ModuleState::ENABLED->value]);
            $updated = $completion->updateSupplierGovernance($actor, $context, $supplier->id, $attributes);
            $this->assertSame('on_hold', $updated->status);
            $this->assertSame('qualified', $updated->qualification_status);
            $this->assertSame('Governance shutdown regression', $updated->blocked_reason);
            $this->assertSame($auditBefore + 1, DB::table('audit_logs')->count());
        }
    }

    public function test_contract_assignment_rechecks_procurement_shutdown_after_preflight_in_ar_and_en(): void
    {
        $this->enableProcurement();
        [$actor, , $context] = $this->scopedUser($this->allPermissions(), 'PROC-CTR-ASSIGN-LIVE');
        $supplier = app(SupplierDirectory::class)->create($actor, $context, [
            'scope_type' => 'store',
            'code' => 'PROC-CTR-ASSIGN-SUP',
            'name_en' => 'Contract Assignment Supplier',
        ]);
        $completion = app(ProcurementCompletionManager::class);
        $contract = $completion->createContract($actor, $context, [
            'supplier_id' => $supplier->id,
            'title' => 'Assignment lifecycle proof',
            'currency_code' => 'KWD',
            'starts_on' => now()->subDay()->toDateString(),
            'ends_on' => now()->addDays(30)->toDateString(),
        ]);
        [$checker, $checkerContext] = ProcurementSecondApprover::forSameStore($actor, $context);
        $completion->activateContract($checker, $checkerContext, $contract->id);

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $order = $this->approvedOrder($actor, $context, $supplier->id, 1, 2.000);
            $beforeAudit = DB::table('audit_logs')->count();
            $shutdownAfterPreflight = false;

            // ModuleRegistry's first SELECT supplies the enabled preflight.
            // Revoke it just after that SELECT returns; the final transaction
            // must independently lock/recheck state before linking the order.
            DB::listen(static function ($query) use (&$shutdownAfterPreflight): void {
                $sql = strtolower((string) $query->sql);
                if ($shutdownAfterPreflight
                    || ! str_contains($sql, 'enterprise_modules')
                    || ! str_contains($sql, 'select')) {
                    return;
                }

                $shutdownAfterPreflight = true;
                DB::table('enterprise_modules')->where('code', 'procurement')
                    ->update(['state' => ModuleState::DISABLED->value]);
            });

            try {
                $completion->assignContractToOrder($actor, $context, $order->id, $contract->id);
                $this->fail('Contract assignment must reject post-preflight procurement shutdown.');
            } catch (HttpException $exception) {
                $this->assertSame(404, $exception->getStatusCode());
            }

            $this->assertTrue($shutdownAfterPreflight, 'Test must revoke the module after the preflight SELECT.');
            $this->assertNull(DB::table('enterprise_purchase_orders')
                ->where('id', $order->id)->value('procurement_contract_id'));
            $this->assertSame($beforeAudit, DB::table('audit_logs')->count());

            DB::table('enterprise_modules')->where('code', 'procurement')
                ->update(['state' => ModuleState::ENABLED->value]);
            $completion->assignContractToOrder($actor, $context, $order->id, $contract->id);
            $this->assertSame((int) $contract->id, (int) DB::table('enterprise_purchase_orders')
                ->where('id', $order->id)->value('procurement_contract_id'));
            $this->assertSame($beforeAudit + 1, DB::table('audit_logs')->count());
        }
    }

    public function test_rfq_detail_denies_late_quote_amount_invitation_status_and_supplier_name_in_ar_and_en(): void
    {
        $this->enableProcurement();
        [$actor, , $context] = $this->scopedUser($this->allPermissions(), 'P135-RFQ-DETAIL-SNAPSHOT');
        $directory = app(SupplierDirectory::class);
        $requests = app(PurchaseRequestManager::class);
        $completion = app(ProcurementCompletionManager::class);

        $armed = false;
        $injected = false;
        $mutation = [];
        DB::listen(static function ($query) use (&$armed, &$injected, &$mutation): void {
            $sql = strtolower(ltrim((string) $query->sql));
            if (! $armed || $injected || ! str_starts_with($sql, 'select')
                || ! str_contains($sql, 'enterprise_suppliers')
                || ! str_contains($sql, $mutation['select_table'] ?? 'never-match')
                || ! str_contains($sql, 'order by')) {
                return;
            }

            // Trigger only AFTER the real joined quote/invitation SELECT,
            // not in the authorization preflight. This is deterministic
            // same-connection interleaving, not a two-session MySQL proof.
            $armed = false;
            $injected = true;
            DB::table($mutation['table'])->where('id', $mutation['id'])
                ->update([$mutation['field'] => $mutation['next']]);
        });

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $supplier = $directory->create($actor, $context, [
                'scope_type' => 'store',
                'code' => 'P135-RFQ-DETAIL-'.strtoupper($locale),
                'name_en' => 'Confidential supplier '.$locale,
            ]);
            $request = $requests->create($actor, $context, [
                'currency_code' => 'KWD',
                'reason' => 'RFQ confidential detail snapshot '.$locale,
                'lines' => [[
                    'item_code' => 'P135-RFQ-DETAIL-'.strtoupper($locale),
                    'description' => 'Quotation line',
                    'quantity' => 1,
                    'unit' => 'each',
                    'estimated_unit_cost' => 5.000,
                ]],
            ]);
            $requests->submit($actor, $context, $request->id);
            $rfq = $completion->createRfq($actor, $context, $request->id, [
                'title' => 'Private supplier quotation '.$locale,
            ]);
            $token = $completion->publishRfq($actor, $context, $rfq->id, [$supplier->id])[0]['token'];
            $lineId = (int) DB::table('enterprise_procurement_rfq_lines')
                ->where('rfq_id', $rfq->id)->value('id');
            $quote = $completion->submitPortalQuote($token, [
                'lines' => [['rfq_line_id' => $lineId, 'unit_price' => 3.000]],
            ]);
            $invitationId = (int) DB::table('enterprise_procurement_rfq_invitations')
                ->where('rfq_id', $rfq->id)->value('id');

            $detail = $completion->rfqDetail($actor, $context, $rfq->id);
            $this->assertCount(1, $detail['quotes']);
            $this->assertCount(1, $detail['invitations']);
            $this->assertSame((int) $quote->id, (int) $detail['quotes'][0]->id);
            $auditBefore = DB::table('audit_logs')->count();
            $cases = [
                [
                    'select_table' => 'enterprise_procurement_quotes',
                    'table' => 'enterprise_procurement_quotes',
                    'id' => $quote->id,
                    'field' => 'total_amount',
                    'next' => '77.000',
                ],
                [
                    'select_table' => 'enterprise_procurement_rfq_invitations',
                    'table' => 'enterprise_procurement_rfq_invitations',
                    'id' => $invitationId,
                    'field' => 'status',
                    'next' => 'revoked',
                ],
                [
                    'select_table' => 'enterprise_procurement_quotes',
                    'table' => 'enterprise_suppliers',
                    'id' => $supplier->id,
                    'field' => 'name_en',
                    'next' => 'Replaced supplier '.$locale,
                ],
            ];
            foreach ($cases as $mutation) {
                $original = DB::table($mutation['table'])->where('id', $mutation['id'])
                    ->value($mutation['field']);
                $injected = false;
                $armed = true;
                try {
                    $completion->rfqDetail($actor, $context, $rfq->id);
                    $this->fail('A stale RFQ quote or supplier invitation response must not escape.');
                } catch (HttpException $exception) {
                    $this->assertTrue($injected, 'The joined child SELECT must trigger the mutation.');
                    $this->assertSame(404, $exception->getStatusCode());
                } finally {
                    $armed = false;
                    DB::table($mutation['table'])->where('id', $mutation['id'])
                        ->update([$mutation['field'] => $original]);
                }

                $restored = $completion->rfqDetail($actor, $context, $rfq->id);
                $this->assertCount(1, $restored['quotes']);
                $this->assertCount(1, $restored['invitations']);
                $this->assertSame((int) $quote->id, (int) $restored['quotes'][0]->id);
                $this->assertSame($auditBefore, DB::table('audit_logs')->count());
            }
        }
    }

    public function test_rfq_detail_denies_late_foreign_source_request_in_ar_and_en(): void
    {
        $this->enableProcurement();
        [$actor, $store, $context] = $this->scopedUser($this->allPermissions(), 'P135-RFQ-DETAIL-REQUEST-SCOPE');
        $foreignStore = $this->createRetailStore('P135-RFQ-DETAIL-REQUEST-OTHER');
        $requests = app(PurchaseRequestManager::class);
        $completion = app(ProcurementCompletionManager::class);

        $armed = false;
        $injected = false;
        $requestId = null;
        DB::listen(static function ($query) use (&$armed, &$injected, &$requestId, $foreignStore): void {
            $sql = strtolower((string) $query->sql);
            if (! $armed || $injected || $requestId === null
                || ! str_contains($sql, 'select')
                || ! str_contains($sql, 'enterprise_procurement_rfqs')
                || str_contains($sql, 'join')) {
                return;
            }
            // The linked request moves AFTER the initial authorized RFQ
            // SELECT; this is deterministic same-connection interleaving,
            // not evidence of an atomic two-session MySQL guarantee.
            $armed = false;
            $injected = true;
            DB::table('enterprise_purchase_requests')->where('id', $requestId)
                ->update(['store_id' => $foreignStore->id]);
        });

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $request = $requests->create($actor, $context, [
                'currency_code' => 'KWD',
                'reason' => 'RFQ detail linked request authorization '.$locale,
                'lines' => [[
                    'item_code' => 'RFQ-SOURCE-DETAIL-'.strtoupper($locale),
                    'description' => 'Protected linked source',
                    'quantity' => 1,
                    'unit' => 'case',
                    'estimated_unit_cost' => 5.000,
                ]],
            ]);
            $requests->submit($actor, $context, $request->id);
            $rfq = $completion->createRfq($actor, $context, $request->id, [
                'title' => 'Private RFQ with independently owned source '.$locale,
            ]);
            $this->assertSame((int) $rfq->id, (int) $completion->rfqDetail($actor, $context, $rfq->id)['rfq']->id);
            $beforeAudit = DB::table('audit_logs')->count();
            $beforeQuotes = DB::table('enterprise_procurement_quotes')->count();

            $requestId = (int) $request->id;
            $injected = false;
            $armed = true;
            try {
                $completion->rfqDetail($actor, $context, $rfq->id);
                $this->fail('RFQ details must never expose a request transferred after the initial SELECT.');
            } catch (RecordNotFoundException $exception) {
                $this->assertTrue($injected);
            } finally {
                $armed = false;
            }
            $this->assertDatabaseHas('enterprise_purchase_requests', [
                'id' => $request->id,
                'store_id' => $foreignStore->id,
            ]);
            try {
                $completion->rfqDetail($actor, $context, $rfq->id);
                $this->fail('Repeated reads cannot expose a foreign source request.');
            } catch (RecordNotFoundException $exception) {
                $this->assertNotEmpty($exception->getMessage());
            }
            DB::table('enterprise_purchase_requests')->where('id', $request->id)
                ->update(['store_id' => $store->id]);
            $this->assertSame((int) $rfq->id, (int) $completion->rfqDetail($actor, $context, $rfq->id)['rfq']->id);
            $this->assertSame($beforeAudit, DB::table('audit_logs')->count());
            $this->assertSame($beforeQuotes, DB::table('enterprise_procurement_quotes')->count());
            $requestId = null;
        }
    }

    public function test_rfq_detail_rejects_quote_attachment_paths_after_store_transfer_in_ar_and_en(): void
    {
        Storage::fake('local');
        $this->enableProcurement();
        [$actor, , $context] = $this->scopedUser($this->allPermissions(), 'PROC-RFQ-DETAIL-TRANSFER');
        $foreignStore = $this->createRetailStore('PROC-RFQ-DETAIL-FOREIGN');
        $directory = app(SupplierDirectory::class);
        $requests = app(PurchaseRequestManager::class);
        $completion = app(ProcurementCompletionManager::class);

        $armed = false;
        $moved = false;
        $targetRfqId = null;
        $documentQueries = [];
        $pathSwapArmed = false;
        $pathSwapped = false;
        $pathSwapDocumentId = 0;
        $replacementPath = '';
        // A listener survives both locales. Move the RFQ immediately after
        // the initially authorized RFQ SELECT, before detail children load.
        DB::listen(static function ($query) use (&$armed, &$moved, &$targetRfqId, &$documentQueries, $foreignStore): void {
            $sql = strtolower((string) $query->sql);
            if (str_contains($sql, 'enterprise_procurement_quote_documents')
                && str_contains($sql, 'enterprise_procurement_rfqs')
                && str_contains($sql, 'select')
                && str_contains($sql, 'join')) {
                $documentQueries[] = $sql;
            }

            if (! $armed || $moved || $targetRfqId === null
                || ! str_contains($sql, 'enterprise_procurement_rfqs')
                || ! str_contains($sql, 'select')
                || str_contains($sql, 'join')) {
                return;
            }

            $armed = false;
            $moved = true;
            DB::table('enterprise_procurement_rfqs')
                ->where('id', $targetRfqId)
                ->update(['store_id' => $foreignStore->id]);
        });

        // The first scoped documents SELECT may already have returned a
        // private path when the document's own identity changes. A second
        // same-document snapshot read must reject the stale value.
        DB::listen(static function ($query) use (
            &$pathSwapArmed, &$pathSwapped, &$pathSwapDocumentId, &$replacementPath
        ): void {
            $sql = strtolower((string) $query->sql);
            if (! $pathSwapArmed || $pathSwapped || $pathSwapDocumentId < 1
                || ! str_contains($sql, 'select')
                || ! str_contains($sql, 'enterprise_procurement_quote_documents')
                || ! str_contains($sql, 'enterprise_procurement_quotes')
                || ! str_contains($sql, 'enterprise_procurement_rfqs')
                || ! str_contains($sql, 'join')) {
                return;
            }

            $pathSwapArmed = false;
            $pathSwapped = true;
            DB::table('enterprise_procurement_quote_documents')
                ->where('id', $pathSwapDocumentId)
                ->update(['storage_path' => $replacementPath]);
        });

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $supplier = $directory->create($actor, $context, [
                'scope_type' => 'store',
                'code' => 'PROC-RFQ-DETAIL-'.strtoupper($locale),
                'name_en' => 'RFQ detail attachment supplier '.$locale,
            ]);
            $request = $requests->create($actor, $context, [
                'currency_code' => 'KWD',
                'reason' => 'RFQ detail attachment store transfer '.$locale,
                'lines' => [[
                    'item_code' => 'RFQ-DETAIL-SKU',
                    'description' => 'Private quote detail',
                    'quantity' => 1,
                    'unit' => 'case',
                    'estimated_unit_cost' => 5.000,
                ]],
            ]);
            $requests->submit($actor, $context, $request->id);
            [$checker, $checkerContext] = ProcurementSecondApprover::forSameStore($actor, $context);
            $requests->approve($checker, $checkerContext, $request->id);
            $rfq = $completion->createRfq($actor, $context, $request->id, [
                'title' => 'Private RFQ detail '.$locale,
            ]);
            $invitations = $completion->publishRfq($actor, $context, $rfq->id, [$supplier->id]);
            $lineId = (int) DB::table('enterprise_procurement_rfq_lines')
                ->where('rfq_id', $rfq->id)->value('id');

            $this->post(route('supplier.rfq.submit', ['token' => $invitations[0]['token']]), [
                'valid_until' => now()->addDays(14)->toDateString(),
                'attachment' => UploadedFile::fake()->create('private-rfq.pdf', 4, 'application/pdf'),
                'lines' => [[
                    'rfq_line_id' => $lineId,
                    'unit_price' => 4.000,
                ]],
            ])->assertRedirect();

            $quoteId = (int) DB::table('enterprise_procurement_quotes')
                ->where('rfq_id', $rfq->id)->value('id');
            $document = DB::table('enterprise_procurement_quote_documents')
                ->where('quote_id', $quoteId)->firstOrFail();
            $beforeAudit = DB::table('audit_logs')->count();
            $documentQueries = [];

            $visible = $completion->rfqDetail($actor, $context, $rfq->id);
            $this->assertCount(1, $visible['quotes']);
            $this->assertCount(1, $visible['quoteDocuments']->get($quoteId));
            $this->assertSame($document->storage_path, $visible['quoteDocuments']->get($quoteId)->first()->storage_path);
            $this->assertCount(2, $documentQueries, 'RFQ detail must read current attachment identity and revalidate source and path.');
            $this->assertStringContainsString('organization_id', $documentQueries[0]);
            $this->assertStringContainsString('company_id', $documentQueries[0]);
            $this->assertStringContainsString('store_id', $documentQueries[0]);

            $pathSwapDocumentId = (int) $document->id;
            $replacementPath = 'supplier-quotes/rfq-detail-replaced-'.strtolower($locale).'-'.$document->id.'.pdf';
            Storage::disk('local')->put($replacementPath, 'Independent replacement must not reveal the old path.');
            $pathSwapped = false;
            $pathSwapArmed = true;
            try {
                $completion->rfqDetail($actor, $context, $rfq->id);
                $this->fail('A private quote path replaced after SELECT must not be released in RFQ detail.');
            } catch (HttpException $exception) {
                $this->assertSame(404, $exception->getStatusCode());
            } finally {
                $pathSwapArmed = false;
            }
            $this->assertTrue($pathSwapped, 'The real private document SELECT must trigger the path replacement.');
            $this->assertDatabaseHas('enterprise_procurement_quote_documents', [
                'id' => $document->id,
                'quote_id' => $quoteId,
                'storage_path' => $replacementPath,
            ]);
            $this->assertSame($beforeAudit, DB::table('audit_logs')->count());
            Storage::disk('local')->assertExists($document->storage_path);
            DB::table('enterprise_procurement_quote_documents')
                ->where('id', $document->id)
                ->update(['storage_path' => $document->storage_path]);
            $this->assertSame(
                $document->storage_path,
                $completion->rfqDetail($actor, $context, $rfq->id)['quoteDocuments']
                    ->get($quoteId)->first()->storage_path,
            );

            $targetRfqId = (int) $rfq->id;
            $moved = false;
            $armed = true;
            try {
                $completion->rfqDetail($actor, $context, $rfq->id);
                $this->fail('Transferred RFQ details must not expose the old store quote or document.');
            } catch (RecordNotFoundException $exception) {
                $this->assertNotEmpty($exception->getMessage());
            } finally {
                $armed = false;
            }
            $this->assertTrue($moved, 'RFQ transfer was not triggered after its initial scoped read.');
            $this->assertDatabaseHas('enterprise_procurement_rfqs', [
                'id' => $rfq->id,
                'store_id' => $foreignStore->id,
            ]);
            $this->assertSame($beforeAudit, DB::table('audit_logs')->count());
            Storage::disk('local')->assertExists($document->storage_path);
            $targetRfqId = null;

            try {
                $completion->rfqDetail($actor, $context, $rfq->id);
                $this->fail('A transferred RFQ must remain hidden from its former store.');
            } catch (RecordNotFoundException $exception) {
                $this->assertNotEmpty($exception->getMessage());
            }
        }
    }

    public function test_quote_document_download_checks_current_rfq_store_in_one_scoped_query_in_ar_and_en(): void
    {
        Storage::fake('local');
        $this->enableProcurement();
        [$actor, $store, $context] = $this->scopedUser($this->allPermissions(), 'PROC-QUOTE-DOC-ATOMIC');
        $foreignStore = $this->createRetailStore('PROC-QUOTE-DOC-FOREIGN');
        $directory = app(SupplierDirectory::class);
        $requests = app(PurchaseRequestManager::class);
        $completion = app(ProcurementCompletionManager::class);
        $documentQueries = [];
        $supplierTransferArmed = false;
        $supplierTransferred = false;
        $supplierTransferId = 0;

        // A listener is registered only once: listeners persist across the
        // AR/EN loop, otherwise a shared captured array double-counts reads.
        DB::listen(static function ($query) use (&$documentQueries): void {
            $sql = strtolower((string) $query->sql);
            if (str_contains($sql, 'enterprise_procurement_quote_documents')
                && str_contains($sql, 'enterprise_procurement_quotes')
                && str_contains($sql, 'enterprise_procurement_rfqs')
                && str_contains($sql, 'join')
                && str_contains($sql, 'select')) {
                $documentQueries[] = $sql;
            }
        });

        DB::listen(static function ($query) use (
            &$supplierTransferArmed, &$supplierTransferred, &$supplierTransferId, $foreignStore
        ): void {
            $sql = strtolower((string) $query->sql);
            if (! $supplierTransferArmed || $supplierTransferred || $supplierTransferId < 1
                || ! str_contains($sql, 'select')
                || ! str_contains($sql, 'enterprise_procurement_quote_documents')
                || ! str_contains($sql, 'enterprise_procurement_quotes')
                || ! str_contains($sql, 'enterprise_suppliers')
                || ! str_contains($sql, 'join')) {
                return;
            }

            // Move the original supplier AFTER the initial SELECT returned a
            // private document path, before the final ownership recheck.
            $supplierTransferArmed = false;
            $supplierTransferred = true;
            DB::table('enterprise_suppliers')->where('id', $supplierTransferId)
                ->update(['store_id' => $foreignStore->id]);
        });

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $supplier = $directory->create($actor, $context, [
                'scope_type' => 'store',
                'code' => 'PROC-QUOTE-DOC-'.strtoupper($locale),
                'name_en' => 'Scoped RFQ quote supplier '.$locale,
            ]);
            $request = $requests->create($actor, $context, [
                'currency_code' => 'KWD',
                'reason' => 'Quote attachment scope '.$locale,
                'lines' => [[
                    'item_code' => 'QUOTE-DOC-SKU',
                    'description' => 'Quoted line',
                    'quantity' => 1,
                    'unit' => 'case',
                    'estimated_unit_cost' => 5.000,
                ]],
            ]);
            $requests->submit($actor, $context, $request->id);
            [$checker, $checkerContext] = ProcurementSecondApprover::forSameStore($actor, $context);
            $requests->approve($checker, $checkerContext, $request->id);
            $rfq = $completion->createRfq($actor, $context, $request->id, [
                'title' => 'Quote attachment atomic read '.$locale,
            ]);
            $invitations = $completion->publishRfq($actor, $context, $rfq->id, [$supplier->id]);
            $lineId = (int) DB::table('enterprise_procurement_rfq_lines')
                ->where('rfq_id', $rfq->id)->value('id');

            $this->post(route('supplier.rfq.submit', ['token' => $invitations[0]['token']]), [
                'valid_until' => now()->addDays(14)->toDateString(),
                'attachment' => UploadedFile::fake()->create('quote.pdf', 4, 'application/pdf'),
                'lines' => [[
                    'rfq_line_id' => $lineId,
                    'unit_price' => 4.000,
                ]],
            ])->assertRedirect();

            $quoteId = (int) DB::table('enterprise_procurement_quotes')
                ->where('rfq_id', $rfq->id)->value('id');
            $document = DB::table('enterprise_procurement_quote_documents')
                ->where('quote_id', $quoteId)->firstOrFail();
            $auditBefore = DB::table('audit_logs')->count();
            $documentQueries = [];

            $visible = $completion->quoteDocument($actor, $context, $rfq->id, $document->id);
            $this->assertSame((int) $document->id, (int) $visible->id);
            $this->assertSame($document->storage_path, $visible->storage_path);
            Storage::disk('local')->assertExists($visible->storage_path);
            $this->assertCount(2, $documentQueries, 'The first quote-document SELECT and final ownership recheck must both join the current RFQ.');
            $this->assertStringContainsString('organization_id', $documentQueries[0]);
            $this->assertStringContainsString('company_id', $documentQueries[0]);
            $this->assertStringContainsString('store_id', $documentQueries[0]);

            // Moving only the SOURCE request must also hide the attachment;
            // the RFQ itself can still physically reside in this store.
            DB::table('enterprise_purchase_requests')->where('id', $request->id)
                ->update(['store_id' => $foreignStore->id]);
            try {
                $completion->quoteDocument($actor, $context, $rfq->id, $document->id);
                $this->fail('A foreign source request must block quote-document access.');
            } catch (RecordNotFoundException $exception) {
                $this->assertNotEmpty($exception->getMessage());
            }
            DB::table('enterprise_purchase_requests')->where('id', $request->id)
                ->update(['store_id' => $store->id]);
            $this->assertSame((int) $document->id, (int) $completion->quoteDocument($actor, $context, $rfq->id, $document->id)->id);

            // Historical RFQ/quote ownership is insufficient once a
            // store-scoped linked supplier is reassigned independently.
            DB::table('enterprise_suppliers')->where('id', $supplier->id)
                ->update(['store_id' => $foreignStore->id]);
            $detailWithoutSupplier = $completion->rfqDetail($actor, $context, $rfq->id);
            $this->assertCount(0, $detailWithoutSupplier['invitations']);
            $this->assertCount(0, $detailWithoutSupplier['quotes']);
            $this->assertTrue($detailWithoutSupplier['quoteDocuments']->isEmpty());
            try {
                $completion->quoteDocument($actor, $context, $rfq->id, $document->id);
                $this->fail('Transferred supplier must not disclose the old RFQ private quote path.');
            } catch (RecordNotFoundException $exception) {
                $this->assertNotEmpty($exception->getMessage());
            }
            DB::table('enterprise_suppliers')->where('id', $supplier->id)
                ->update(['store_id' => $store->id]);
            $this->assertSame(1, $completion->rfqDetail($actor, $context, $rfq->id)['quotes']->count());
            $this->assertSame((int) $document->id,
                (int) $completion->quoteDocument($actor, $context, $rfq->id, $document->id)->id);

            $supplierTransferred = false;
            $supplierTransferId = (int) $supplier->id;
            $supplierTransferArmed = true;
            try {
                $completion->quoteDocument($actor, $context, $rfq->id, $document->id);
                $this->fail('Supplier transfer after private attachment SELECT must reject cached path.');
            } catch (RecordNotFoundException $exception) {
                $this->assertNotEmpty($exception->getMessage());
            } finally {
                $supplierTransferArmed = false;
            }
            $this->assertTrue($supplierTransferred, 'First document SELECT must trigger supplier move.');
            $this->assertSame($foreignStore->id, (int) DB::table('enterprise_suppliers')
                ->where('id', $supplier->id)->value('store_id'));
            DB::table('enterprise_suppliers')->where('id', $supplier->id)
                ->update(['store_id' => $store->id]);
            Storage::disk('local')->assertExists($document->storage_path);
            $this->assertSame($auditBefore, DB::table('audit_logs')->count());
            $this->assertSame((int) $document->id,
                (int) $completion->quoteDocument($actor, $context, $rfq->id, $document->id)->id);

            // A transfer must invalidate the former store's attachment read,
            // without deleting a quoted file or changing the original audit.
            DB::table('enterprise_procurement_rfqs')->where('id', $rfq->id)
                ->update(['store_id' => $foreignStore->id]);
            try {
                $completion->quoteDocument($actor, $context, $rfq->id, $document->id);
                $this->fail('A transferred RFQ attachment must not be visible to the former store.');
            } catch (RecordNotFoundException $exception) {
                $this->assertNotEmpty($exception->getMessage());
            }

            $this->assertSame($auditBefore, DB::table('audit_logs')->count());
            Storage::disk('local')->assertExists($visible->storage_path);
            $this->assertDatabaseHas('enterprise_procurement_rfqs', [
                'id' => $rfq->id,
                'store_id' => $foreignStore->id,
            ]);
        }
    }

    public function test_quote_attachment_download_rejects_late_rfq_store_transfer_in_ar_and_en(): void
    {
        Storage::fake('local');
        $this->enableProcurement();
        [$actor, $ownStore, $context] = $this->scopedUser($this->allPermissions(), 'P135-QUOTE-LATE-OWNER');
        $foreignStore = $this->createRetailStore('P135-QUOTE-LATE-FOREIGN');
        $directory = app(SupplierDirectory::class);
        $requests = app(PurchaseRequestManager::class);
        $completion = app(ProcurementCompletionManager::class);

        $armed = false;
        $moved = false;
        $targetRfqId = 0;
        // The original SQL has already fetched a private storage path when
        // the callback runs. Only a subsequent live ownership read can stop
        // the in-flight result from being returned to the old store.
        DB::listen(static function ($query) use (
            $foreignStore, &$armed, &$moved, &$targetRfqId
        ): void {
            $sql = strtolower(ltrim((string) $query->sql));
            if (! $armed || $moved || ! str_starts_with($sql, 'select')
                || ! str_contains($sql, 'enterprise_procurement_quote_documents')
                || ! str_contains($sql, 'enterprise_procurement_quotes')
                || ! str_contains($sql, 'enterprise_procurement_rfqs')
                || ! str_contains($sql, 'join')) {
                return;
            }

            $armed = false;
            $moved = true;
            DB::table('enterprise_procurement_rfqs')->where('id', $targetRfqId)
                ->update(['store_id' => $foreignStore->id]);
        });

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $supplier = $directory->create($actor, $context, [
                'scope_type' => 'store',
                'code' => 'P135-QUOTE-LATE-'.strtoupper($locale),
                'name_en' => 'Private quote attachment '.$locale,
            ]);
            $request = $requests->create($actor, $context, [
                'currency_code' => 'KWD',
                'reason' => 'Quote late-store transfer '.$locale,
                'lines' => [[
                    'item_code' => 'QUOTE-LATE-'.strtoupper($locale),
                    'description' => 'Quoted private item',
                    'quantity' => 1,
                    'unit' => 'case',
                    'estimated_unit_cost' => 5.000,
                ]],
            ]);
            $requests->submit($actor, $context, $request->id);
            [$checker, $checkerContext] = ProcurementSecondApprover::forSameStore($actor, $context);
            $requests->approve($checker, $checkerContext, $request->id);
            $rfq = $completion->createRfq($actor, $context, $request->id, [
                'title' => 'Late-transfer RFQ '.$locale,
            ]);
            $invitations = $completion->publishRfq($actor, $context, $rfq->id, [$supplier->id]);
            $lineId = (int) DB::table('enterprise_procurement_rfq_lines')
                ->where('rfq_id', $rfq->id)->value('id');
            $this->post(route('supplier.rfq.submit', ['token' => $invitations[0]['token']]), [
                'valid_until' => now()->addDays(14)->toDateString(),
                'attachment' => UploadedFile::fake()->create('private-quote.pdf', 4, 'application/pdf'),
                'lines' => [[
                    'rfq_line_id' => $lineId,
                    'unit_price' => 4.000,
                ]],
            ])->assertRedirect();

            $quoteId = (int) DB::table('enterprise_procurement_quotes')->where('rfq_id', $rfq->id)->value('id');
            $document = DB::table('enterprise_procurement_quote_documents')
                ->where('quote_id', $quoteId)->firstOrFail();
            $read = static fn () => $completion->quoteDocument($actor, $context, $rfq->id, $document->id);
            $this->assertSame($document->storage_path, $read()->storage_path);
            $beforeAudit = DB::table('audit_logs')->count();
            $beforeDocuments = DB::table('enterprise_procurement_quote_documents')->count();
            $moved = false;
            $targetRfqId = (int) $rfq->id;
            $armed = true;
            try {
                $read();
                $this->fail('Late RFQ reassignment must not disclose a private quote attachment in '.$locale);
            } catch (RecordNotFoundException $exception) {
                $this->assertNotEmpty($exception->getMessage());
            } finally {
                $armed = false;
            }
            $this->assertTrue($moved, 'Actual attachment SELECT must trigger a post-query RFQ transfer.');
            $this->assertDatabaseHas('enterprise_procurement_rfqs', [
                'id' => $rfq->id, 'store_id' => $foreignStore->id,
            ]);
            try {
                $read();
                $this->fail('A transferred RFQ must remain unreadable to its former store.');
            } catch (RecordNotFoundException $exception) {
                $this->assertNotEmpty($exception->getMessage());
            }
            $this->assertSame($beforeAudit, DB::table('audit_logs')->count());
            $this->assertSame($beforeDocuments, DB::table('enterprise_procurement_quote_documents')->count());
            Storage::disk('local')->assertExists($document->storage_path);

            DB::table('enterprise_procurement_rfqs')->where('id', $rfq->id)
                ->update(['store_id' => $ownStore->id]);
            $this->assertSame($document->storage_path, $read()->storage_path);
            $this->assertSame($beforeAudit, DB::table('audit_logs')->count());
        }
    }

    public function test_quote_document_download_rejects_replaced_private_storage_path_after_select_in_ar_and_en(): void
    {
        Storage::fake('local');
        $this->enableProcurement();
        [$actor, , $context] = $this->scopedUser($this->allPermissions(), 'P135-QUOTE-PATH-IDENTITY');
        $directory = app(SupplierDirectory::class);
        $requests = app(PurchaseRequestManager::class);
        $completion = app(ProcurementCompletionManager::class);

        $armed = false;
        $replaced = false;
        $targetDocumentId = 0;
        $replacementPath = '';
        // The initial SQL returns a previously valid storage_path. Change
        // that SAME document's path after SELECT, but before the final
        // live identity check. A store-only recheck would still incorrectly
        // authorize and return the obsolete private path.
        DB::listen(static function ($query) use (
            &$armed, &$replaced, &$targetDocumentId, &$replacementPath
        ): void {
            $sql = strtolower(ltrim((string) $query->sql));
            if (! $armed || $replaced || ! str_starts_with($sql, 'select')
                || ! str_contains($sql, 'enterprise_procurement_quote_documents')
                || ! str_contains($sql, 'enterprise_procurement_quotes')
                || ! str_contains($sql, 'enterprise_procurement_rfqs')
                || ! str_contains($sql, 'join')) {
                return;
            }

            $armed = false;
            $replaced = true;
            DB::table('enterprise_procurement_quote_documents')
                ->where('id', $targetDocumentId)
                ->update(['storage_path' => $replacementPath]);
        });

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $supplier = $directory->create($actor, $context, [
                'scope_type' => 'store',
                'code' => 'P135-QUOTE-ID-'.strtoupper($locale),
                'name_en' => 'Live quote document identity '.$locale,
            ]);
            $request = $requests->create($actor, $context, [
                'currency_code' => 'KWD',
                'reason' => 'Private document replacement '.$locale,
                'lines' => [[
                    'item_code' => 'P135-DOC-ID-'.strtoupper($locale),
                    'description' => 'Quote path replacement item',
                    'quantity' => 1,
                    'unit' => 'case',
                    'estimated_unit_cost' => 5.000,
                ]],
            ]);
            $requests->submit($actor, $context, $request->id);
            [$checker, $checkerContext] = ProcurementSecondApprover::forSameStore($actor, $context);
            $requests->approve($checker, $checkerContext, $request->id);
            $rfq = $completion->createRfq($actor, $context, $request->id, [
                'title' => 'Quote document identity '.$locale,
            ]);
            $invitations = $completion->publishRfq($actor, $context, $rfq->id, [$supplier->id]);
            $lineId = (int) DB::table('enterprise_procurement_rfq_lines')
                ->where('rfq_id', $rfq->id)->value('id');
            $this->post(route('supplier.rfq.submit', ['token' => $invitations[0]['token']]), [
                'valid_until' => now()->addDays(14)->toDateString(),
                'attachment' => UploadedFile::fake()->create('private-quote.pdf', 4, 'application/pdf'),
                'lines' => [[
                    'rfq_line_id' => $lineId,
                    'unit_price' => 4.000,
                ]],
            ])->assertRedirect();

            $quoteId = (int) DB::table('enterprise_procurement_quotes')->where('rfq_id', $rfq->id)->value('id');
            $document = DB::table('enterprise_procurement_quote_documents')
                ->where('quote_id', $quoteId)->firstOrFail();
            $read = static fn () => $completion->quoteDocument($actor, $context, $rfq->id, $document->id);
            $this->assertSame($document->storage_path, $read()->storage_path);
            $originalPath = $document->storage_path;
            $replacementPath = 'supplier-quotes/replaced-'.strtolower($locale).'-'.$document->id.'.pdf';
            Storage::disk('local')->put($replacementPath, 'Replacement belongs to the same tenant and quote.');
            $this->assertTrue(Storage::disk('local')->exists($replacementPath));
            $auditBefore = DB::table('audit_logs')->count();
            $documentCount = DB::table('enterprise_procurement_quote_documents')->count();
            $targetDocumentId = (int) $document->id;
            $replaced = false;
            $armed = true;
            try {
                $read();
                $this->fail('An attachment path replaced during SELECT must never return its stale private path.');
            } catch (RecordNotFoundException $exception) {
                $this->assertNotEmpty($exception->getMessage());
            } finally {
                $armed = false;
            }
            $this->assertTrue($replaced, 'Actual document SELECT must trigger a post-query path replacement.');
            $this->assertDatabaseHas('enterprise_procurement_quote_documents', [
                'id' => $document->id,
                'quote_id' => $quoteId,
                'storage_path' => $replacementPath,
            ]);
            $this->assertSame($replacementPath, $read()->storage_path, 'A new call may read the new live path.');
            $this->assertSame($auditBefore, DB::table('audit_logs')->count());
            $this->assertSame($documentCount, DB::table('enterprise_procurement_quote_documents')->count());
            Storage::disk('local')->assertExists($originalPath);
            Storage::disk('local')->assertExists($replacementPath);
        }
    }

    public function test_contract_detail_refuses_late_financial_snapshot_drift_in_ar_and_en(): void
    {
        Storage::fake('local');
        $this->enableProcurement();
        [$actor, , $context] = $this->scopedUser($this->allPermissions(), 'P135-CTR-LATE-FINANCE');
        $directory = app(SupplierDirectory::class);
        $completion = app(ProcurementCompletionManager::class);

        $armed = false;
        $changed = false;
        $contractId = 0;
        DB::listen(static function ($query) use (&$armed, &$changed, &$contractId): void {
            $sql = strtolower(ltrim((string) $query->sql));
            if (! $armed || $changed || $contractId === 0
                || ! str_starts_with($sql, 'select')
                || ! str_contains($sql, 'enterprise_procurement_contract_documents')
                || ! str_contains($sql, 'enterprise_procurement_contracts')
                || ! str_contains($sql, 'order by')) {
                return;
            }

            // After detail has read the private-document page but before its
            // terminal contract SELECT, mutate a sensitive financial term.
            // Same-connection deterministic interleaving, not two-session UAT.
            $armed = false;
            $changed = true;
            DB::table('enterprise_procurement_contracts')->where('id', $contractId)
                ->update(['currency_code' => 'USD']);
        });

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $supplier = $directory->create($actor, $context, [
                'scope_type' => 'store',
                'code' => 'P135-CTR-FINANCE-'.strtoupper($locale),
                'name_en' => 'Financial detail supplier '.$locale,
            ]);
            $contract = $completion->createContract($actor, $context, [
                'supplier_id' => $supplier->id,
                'title' => 'Sensitive finance snapshot '.$locale,
                'currency_code' => 'KWD',
                'starts_on' => now()->toDateString(),
                'ends_on' => now()->addDays(30)->toDateString(),
            ]);
            $document = $completion->addContractDocument(
                $actor, $context, $contract->id,
                ['title' => 'Private financial contract '.$locale],
                UploadedFile::fake()->create('private-finance.pdf', 4, 'application/pdf'),
            );
            $beforeAudit = DB::table('audit_logs')->count();
            $beforeDocuments = DB::table('enterprise_procurement_contract_documents')->count();
            $this->assertSame('KWD', $completion->contractDetail($actor, $context, $contract->id)['contract']->currency_code);

            $contractId = (int) $contract->id;
            $changed = false;
            $armed = true;
            try {
                $completion->contractDetail($actor, $context, $contract->id);
                $this->fail('A stale financial contract detail snapshot must not be disclosed.');
            } catch (HttpException $exception) {
                $this->assertSame(404, $exception->getStatusCode());
            } finally {
                $armed = false;
            }
            $this->assertTrue($changed, 'Expected late contract currency mutation after document SELECT.');
            $this->assertDatabaseHas('enterprise_procurement_contracts', [
                'id' => $contract->id,
                'currency_code' => 'USD',
            ]);
            $current = $completion->contractDetail($actor, $context, $contract->id);
            $this->assertSame('USD', $current['contract']->currency_code);
            $this->assertSame($document->storage_path, $current['documents'][0]->storage_path);
            $this->assertSame($beforeDocuments, DB::table('enterprise_procurement_contract_documents')->count());
            $this->assertSame($beforeAudit, DB::table('audit_logs')->count());
            Storage::disk('local')->assertExists($document->storage_path);
            $contractId = 0;
        }
    }

    public function test_contract_detail_does_not_expose_attachment_paths_after_store_transfer_in_ar_and_en(): void
    {
        Storage::fake('local');
        $this->enableProcurement();
        [$actor, , $context] = $this->scopedUser($this->allPermissions(), 'PROC-DETAIL-DOC-TRANSFER');
        $foreignStore = $this->createRetailStore('PROC-DETAIL-DOC-FOREIGN');
        $directory = app(SupplierDirectory::class);
        $completion = app(ProcurementCompletionManager::class);

        $transferContractId = null;
        $transferred = false;
        $documentQueries = [];
        // Listen once for both locales. Move the contract immediately after
        // the first scoped contract SELECT, before detail reads attachment
        // storage paths. A separate preflight must not authorize those paths.
        DB::listen(static function ($query) use (&$transferContractId, &$transferred, &$documentQueries, $foreignStore): void {
            $sql = strtolower((string) $query->sql);
            if (str_contains($sql, 'enterprise_procurement_contract_documents')
                && str_contains($sql, 'enterprise_procurement_contracts')
                && str_contains($sql, 'join')
                && str_contains($sql, 'select')) {
                $documentQueries[] = $sql;
            }
            if ($transferContractId === null || $transferred
                || ! str_contains($sql, 'enterprise_procurement_contracts')
                || ! str_contains($sql, 'select')
                || str_contains($sql, 'join')) {
                return;
            }

            $transferred = true;
            DB::table('enterprise_procurement_contracts')
                ->where('id', $transferContractId)
                ->update(['store_id' => $foreignStore->id]);
        });

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $supplier = $directory->create($actor, $context, [
                'scope_type' => 'store',
                'code' => 'PROC-DETAIL-TRANSFER-'.strtoupper($locale),
                'name_en' => 'Detail transfer supplier '.$locale,
            ]);
            $contract = $completion->createContract($actor, $context, [
                'supplier_id' => $supplier->id,
                'title' => 'Attachment detail transfer '.$locale,
                'currency_code' => 'KWD',
                'starts_on' => now()->toDateString(),
                'ends_on' => now()->addDays(30)->toDateString(),
            ]);
            $document = $completion->addContractDocument(
                $actor, $context, $contract->id,
                ['title' => 'Private contract detail '.$locale],
                UploadedFile::fake()->create('private-contract.pdf', 4, 'application/pdf'),
            );
            $this->assertNotNull($document->storage_path);
            $auditBefore = DB::table('audit_logs')->count();
            $documentQueries = [];

            $visible = $completion->contractDetail($actor, $context, $contract->id);
            $this->assertCount(1, $visible['documents']);
            $this->assertSame((int) $document->id, (int) $visible['documents'][0]->id);
            $this->assertSame($document->storage_path, $visible['documents'][0]->storage_path);
            $this->assertCount(2, $documentQueries, 'Attachment details require a live scoped SELECT and a final private path recheck.');
            $this->assertStringContainsString('organization_id', $documentQueries[0]);
            $this->assertStringContainsString('company_id', $documentQueries[0]);
            $this->assertStringContainsString('store_id', $documentQueries[0]);
            $this->assertSame($auditBefore, DB::table('audit_logs')->count());

            $transferContractId = (int) $contract->id;
            $transferred = false;
            $documentQueries = [];
            // The prior implementation returned the stale contract header
            // with an empty document list after the ownership transfer. No
            // contract metadata is now authorized for the former store.
            try {
                $completion->contractDetail($actor, $context, $contract->id);
                $this->fail('Transferred contract details must not return a stale header.');
            } catch (RecordNotFoundException $exception) {
                $this->assertNotEmpty($exception->getMessage());
            }
            $this->assertTrue($transferred, 'Transfer must happen after contract preflight.');
            $this->assertCount(1, $documentQueries);
            $this->assertSame($auditBefore, DB::table('audit_logs')->count());
            Storage::disk('local')->assertExists($document->storage_path);
            $this->assertDatabaseHas('enterprise_procurement_contracts', [
                'id' => $contract->id,
                'store_id' => $foreignStore->id,
            ]);

            $transferContractId = null;
            try {
                $completion->contractDetail($actor, $context, $contract->id);
                $this->fail('A contract transferred to another store must now be 404.');
            } catch (RecordNotFoundException $exception) {
                $this->assertNotEmpty($exception->getMessage());
            }
        }
    }

    public function test_contract_detail_rejects_late_private_path_or_document_reparenting_in_ar_and_en(): void
    {
        Storage::fake('local');
        $this->enableProcurement();
        [$actor, , $context] = $this->scopedUser($this->allPermissions(), 'P135-CTR-DETAIL-PATH');
        $directory = app(SupplierDirectory::class);
        $completion = app(ProcurementCompletionManager::class);

        $armed = false;
        $changed = false;
        $documentId = 0;
        $otherContractId = 0;
        $mode = '';
        $replacementPath = '';
        // Deterministic same-connection interleaving after the actual initial
        // private-document SELECT, not a claim about two-session MySQL races.
        DB::listen(static function ($query) use (
            &$armed, &$changed, &$documentId, &$otherContractId, &$mode, &$replacementPath
        ): void {
            $sql = strtolower(ltrim((string) $query->sql));
            if (! $armed || $changed || $documentId === 0
                || ! str_starts_with($sql, 'select')
                || ! str_contains($sql, 'enterprise_procurement_contract_documents')
                || ! str_contains($sql, 'enterprise_procurement_contracts')
                || ! str_contains($sql, 'order by')) {
                return;
            }

            $armed = false;
            $changed = true;
            DB::table('enterprise_procurement_contract_documents')
                ->where('id', $documentId)
                ->update($mode === 'path'
                    ? ['storage_path' => $replacementPath]
                    : ['contract_id' => $otherContractId]);
        });

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $supplier = $directory->create($actor, $context, [
                'scope_type' => 'store',
                'code' => 'P135-CTR-PATH-'.strtoupper($locale),
                'name_en' => 'Private detail document vendor '.$locale,
            ]);
            $attributes = [
                'supplier_id' => $supplier->id,
                'currency_code' => 'KWD',
                'starts_on' => now()->subDay()->toDateString(),
                'ends_on' => now()->addDays(30)->toDateString(),
            ];
            $contract = $completion->createContract(
                $actor, $context, $attributes + ['title' => 'Original private contract '.$locale],
            );
            $otherContract = $completion->createContract(
                $actor, $context, $attributes + ['title' => 'Other local contract '.$locale],
            );
            $document = $completion->addContractDocument(
                $actor, $context, $contract->id,
                ['title' => 'Private original '.$locale],
                UploadedFile::fake()->create('original.pdf', 4, 'application/pdf'),
            );
            $originalPath = (string) $document->storage_path;
            $replacementPath = 'procurement/contracts/'.$contract->public_id.'/replacement-'.$locale.'.pdf';
            Storage::disk('local')->put($replacementPath, 'private replacement bytes');
            $documentId = (int) $document->id;
            $otherContractId = (int) $otherContract->id;
            $read = fn (): array => $completion->contractDetail($actor, $context, $contract->id);
            $this->assertSame($originalPath, $read()['documents'][0]->storage_path);
            $beforeAudit = DB::table('audit_logs')->count();
            $beforeDocs = DB::table('enterprise_procurement_contract_documents')->count();

            foreach (['path', 'parent'] as $mode) {
                $changed = false;
                $armed = true;
                try {
                    $read();
                    $this->fail('Private contract document snapshot drift must fail closed.');
                } catch (HttpException $exception) {
                    $this->assertSame(404, $exception->getStatusCode());
                } finally {
                    $armed = false;
                }
                $this->assertTrue($changed, 'Document must change AFTER the initial joined SQL.');
                $this->assertDatabaseHas('enterprise_procurement_contract_documents', [
                    'id' => $document->id,
                    'contract_id' => $mode === 'parent' ? $otherContract->id : $contract->id,
                    'storage_path' => $mode === 'path' ? $replacementPath : $originalPath,
                ]);
                $this->assertSame($beforeAudit, DB::table('audit_logs')->count());
                $this->assertSame($beforeDocs, DB::table('enterprise_procurement_contract_documents')->count());
                Storage::disk('local')->assertExists($originalPath);
                Storage::disk('local')->assertExists($replacementPath);

                DB::table('enterprise_procurement_contract_documents')
                    ->where('id', $document->id)
                    ->update(['contract_id' => $contract->id, 'storage_path' => $originalPath]);
                $this->assertSame($originalPath, $read()['documents'][0]->storage_path);
            }
            $documentId = 0;
        }
    }

    public function test_contract_detail_and_document_refuse_late_supplier_transfer_in_ar_and_en(): void
    {
        Storage::fake('local');
        $this->enableProcurement();
        [$actor, $ownStore, $context] = $this->scopedUser($this->allPermissions(), 'P135-CTR-DETAIL-SUPPLIER');
        $foreignStore = $this->createRetailStore('P135-CTR-DETAIL-SUPPLIER-FOREIGN');
        $directory = app(SupplierDirectory::class);
        $completion = app(ProcurementCompletionManager::class);

        $armed = false;
        $moved = false;
        $supplierId = 0;
        DB::listen(static function ($query) use (&$armed, &$moved, &$supplierId, $foreignStore): void {
            $sql = strtolower(ltrim((string) $query->sql));
            if (! $armed || $moved || $supplierId === 0
                || ! str_starts_with($sql, 'select')
                || ! str_contains($sql, 'enterprise_procurement_contract_documents')
                || ! str_contains($sql, 'enterprise_procurement_contracts')
                || ! str_contains($sql, 'join')) {
                return;
            }

            // Persist a transfer AFTER the private document SELECT. This is
            // a same-connection regression, not a multi-session race proof.
            $armed = false;
            $moved = true;
            DB::table('enterprise_suppliers')->where('id', $supplierId)
                ->update(['store_id' => $foreignStore->id]);
        });

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $supplier = $directory->create($actor, $context, [
                'scope_type' => 'store',
                'code' => 'P135-DETAIL-SUP-'.strtoupper($locale),
                'name_en' => 'Private document supplier '.$locale,
            ]);
            $contract = $completion->createContract($actor, $context, [
                'supplier_id' => $supplier->id,
                'title' => 'Sensitive supplier contract '.$locale,
                'currency_code' => 'KWD',
                'starts_on' => now()->toDateString(),
                'ends_on' => now()->addDays(30)->toDateString(),
            ]);
            $document = $completion->addContractDocument(
                $actor, $context, $contract->id,
                ['title' => 'Private attachment '.$locale],
                UploadedFile::fake()->create('private.pdf', 4, 'application/pdf'),
            );
            $supplierId = (int) $supplier->id;
            $detail = fn (): array => $completion->contractDetail($actor, $context, $contract->id);
            $attachment = fn (): object => $completion->contractDocument($actor, $context, $contract->id, $document->id);
            $this->assertSame($document->storage_path, $detail()['documents'][0]->storage_path);
            $this->assertSame($document->storage_path, $attachment()->storage_path);
            $auditBefore = DB::table('audit_logs')->count();
            $docCount = DB::table('enterprise_procurement_contract_documents')->count();

            foreach (['detail', 'attachment'] as $read) {
                $moved = false;
                $armed = true;
                try {
                    if ($read === 'detail') {
                        $detail();
                    } else {
                        $attachment();
                    }
                    $this->fail('Stale private contract data must not escape a supplier transfer.');
                } catch (ModelNotFoundException|RecordNotFoundException $exception) {
                    $this->assertNotEmpty($exception->getMessage());
                } finally {
                    $armed = false;
                }
                $this->assertTrue($moved, 'Supplier must move after the scoped document SELECT.');
                foreach ([$detail, $attachment] as $readAgain) {
                    try {
                        $readAgain();
                        $this->fail('A foreign-store supplier must deny repeated contract reads.');
                    } catch (ModelNotFoundException|RecordNotFoundException $exception) {
                        $this->assertNotEmpty($exception->getMessage());
                    }
                }
                DB::table('enterprise_suppliers')->where('id', $supplier->id)
                    ->update(['store_id' => $ownStore->id]);
                $this->assertSame($document->storage_path, $detail()['documents'][0]->storage_path);
                $this->assertSame($document->storage_path, $attachment()->storage_path);
            }

            $this->assertSame($auditBefore, DB::table('audit_logs')->count());
            $this->assertSame($docCount, DB::table('enterprise_procurement_contract_documents')->count());
            Storage::disk('local')->assertExists($document->storage_path);
            $supplierId = 0;
        }
    }

    public function test_contract_document_download_reads_live_store_and_document_in_one_scoped_query_in_ar_and_en(): void
    {
        Storage::fake('local');
        $this->enableProcurement();
        [$actor, , $context] = $this->scopedUser($this->allPermissions(), 'PROC-DOC-READ-ATOMIC');
        $foreignStore = $this->createRetailStore('PROC-DOC-READ-FOREIGN');
        $directory = app(SupplierDirectory::class);
        $completion = app(ProcurementCompletionManager::class);
        $documentQueries = [];

        // Register a single listener across both locales. Registering inside
        // the loop leaves prior callbacks attached and double-counts the
        // English query through their shared by-reference collection.
        DB::listen(static function ($query) use (&$documentQueries): void {
            $sql = strtolower((string) $query->sql);
            // Module readiness may independently SELECT from this table.
            // Count only the document-identity lookup that joins its
            // current contract, rather than unrelated preflight probes.
            if (str_contains($sql, 'enterprise_procurement_contract_documents')
                && str_contains($sql, 'enterprise_procurement_contracts')
                && str_contains($sql, 'join')
                && str_contains($sql, 'select')) {
                $documentQueries[] = $sql;
            }
        });

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $supplier = $directory->create($actor, $context, [
                'scope_type' => 'store',
                'code' => 'PROC-DOC-READ-'.strtoupper($locale),
                'name_en' => 'Scoped document download supplier '.$locale,
            ]);
            $contract = $completion->createContract($actor, $context, [
                'supplier_id' => $supplier->id,
                'title' => 'Atomic attachment read '.$locale,
                'currency_code' => 'KWD',
                'starts_on' => now()->toDateString(),
                'ends_on' => now()->addDays(30)->toDateString(),
            ]);
            $document = $completion->addContractDocument(
                $actor,
                $context,
                $contract->id,
                ['title' => 'Owned contract file '.$locale],
                UploadedFile::fake()->create('owned.pdf', 4, 'application/pdf'),
            );
            $auditBefore = DB::table('audit_logs')->count();
            $documentQueries = [];

            $visible = $completion->contractDocument($actor, $context, $contract->id, $document->id);
            $this->assertSame((int) $document->id, (int) $visible->id);
            $this->assertNotNull($visible->storage_path);
            $this->assertTrue(Storage::disk('local')->exists($visible->storage_path));
            $this->assertCount(2, $documentQueries, 'Attachment identity and final contract ownership must each resolve in a current-store joined SELECT.');
            $this->assertStringContainsString('join', $documentQueries[0]);
            $this->assertStringContainsString('enterprise_procurement_contracts', $documentQueries[0]);
            $this->assertStringContainsString('organization_id', $documentQueries[0]);
            $this->assertStringContainsString('company_id', $documentQueries[0]);
            $this->assertStringContainsString('store_id', $documentQueries[0]);

            // An existing document remains on disk but must become unreadable
            // to the former store immediately after the canonical transfer.
            DB::table('enterprise_procurement_contracts')
                ->where('id', $contract->id)
                ->update(['store_id' => $foreignStore->id]);
            try {
                $completion->contractDocument($actor, $context, $contract->id, $document->id);
                $this->fail('A transferred contract attachment must not be readable by its former store.');
            } catch (RecordNotFoundException $exception) {
                $this->assertNotEmpty($exception->getMessage());
            }

            $this->assertSame($auditBefore, DB::table('audit_logs')->count());
            $this->assertTrue(Storage::disk('local')->exists($visible->storage_path));
            $this->assertDatabaseHas('enterprise_procurement_contracts', [
                'id' => $contract->id,
                'store_id' => $foreignStore->id,
            ]);
        }
    }

    public function test_contract_attachment_download_denies_late_store_transfer_or_path_replacement_in_ar_en(): void
    {
        Storage::fake('local');
        $this->enableProcurement();
        [$actor, $ownStore, $context] = $this->scopedUser($this->allPermissions(), 'P135-CTR-DOC-LATE-OWNER');
        $foreignStore = $this->createRetailStore('P135-CTR-DOC-LATE-FOREIGN');
        $directory = app(SupplierDirectory::class);
        $completion = app(ProcurementCompletionManager::class);

        $armed = false;
        $injected = false;
        $mode = '';
        $targetContractId = 0;
        $targetDocumentId = 0;
        $newPath = '';
        // Interleave a persisted ownership or attachment identity change
        // after the real joined private-path SELECT, before the final recheck.
        // A single preflight JOIN + actor reauth would leak the stale path.
        DB::listen(static function ($query) use (
            $foreignStore, &$armed, &$injected, &$mode,
            &$targetContractId, &$targetDocumentId, &$newPath
        ): void {
            $sql = strtolower(ltrim((string) $query->sql));
            if (! $armed || $injected || ! str_starts_with($sql, 'select')
                || ! str_contains($sql, 'enterprise_procurement_contract_documents')
                || ! str_contains($sql, 'enterprise_procurement_contracts')
                || ! str_contains($sql, 'join')) {
                return;
            }

            $armed = false;
            $injected = true;
            if ($mode === 'transfer') {
                DB::table('enterprise_procurement_contracts')
                    ->where('id', $targetContractId)
                    ->update(['store_id' => $foreignStore->id]);
            } else {
                DB::table('enterprise_procurement_contract_documents')
                    ->where('id', $targetDocumentId)
                    ->update(['storage_path' => $newPath]);
            }
        });

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $supplier = $directory->create($actor, $context, [
                'scope_type' => 'store',
                'code' => 'P135-CTR-DOC-LATE-'.strtoupper($locale),
                'name_en' => 'Contract private attachment '.$locale,
            ]);
            $contract = $completion->createContract($actor, $context, [
                'supplier_id' => $supplier->id,
                'title' => 'Late attachment transfer '.$locale,
                'currency_code' => 'KWD',
                'starts_on' => now()->toDateString(),
                'ends_on' => now()->addDays(30)->toDateString(),
            ]);
            $document = $completion->addContractDocument(
                $actor, $context, $contract->id,
                ['title' => 'Private contract attachment '.$locale],
                UploadedFile::fake()->create('private-contract.pdf', 4, 'application/pdf'),
            );
            $read = static fn () => $completion->contractDocument($actor, $context, $contract->id, $document->id);
            $this->assertSame($document->storage_path, $read()->storage_path);
            $oldPath = $document->storage_path;
            $auditBefore = DB::table('audit_logs')->count();
            $documentCount = DB::table('enterprise_procurement_contract_documents')->count();
            $targetContractId = (int) $contract->id;
            $targetDocumentId = (int) $document->id;

            $mode = 'transfer';
            $injected = false;
            $armed = true;
            try {
                $read();
                $this->fail('Transferred contract must not disclose stale private attachment path.');
            } catch (RecordNotFoundException $exception) {
                $this->assertNotEmpty($exception->getMessage());
            } finally {
                $armed = false;
            }
            $this->assertTrue($injected, 'Scoped document SELECT must trigger contract transfer.');
            try {
                $read();
                $this->fail('Repeated reads from the former store must be denied.');
            } catch (RecordNotFoundException $exception) {
                $this->assertNotEmpty($exception->getMessage());
            }
            $this->assertDatabaseHas('enterprise_procurement_contracts', [
                'id' => $contract->id, 'store_id' => $foreignStore->id,
            ]);
            DB::table('enterprise_procurement_contracts')->where('id', $contract->id)
                ->update(['store_id' => $ownStore->id]);
            $this->assertSame($oldPath, $read()->storage_path);

            $newPath = 'private-contracts/replaced-'.strtolower($locale).'-'.$document->id.'.pdf';
            Storage::disk('local')->put($newPath, 'New same-store private contract document.');
            $mode = 'path';
            $injected = false;
            $armed = true;
            try {
                $read();
                $this->fail('Replaced contract document path must not leak obsolete file data.');
            } catch (RecordNotFoundException $exception) {
                $this->assertNotEmpty($exception->getMessage());
            } finally {
                $armed = false;
            }
            $this->assertTrue($injected, 'Scoped document SELECT must trigger path replacement.');
            $this->assertDatabaseHas('enterprise_procurement_contract_documents', [
                'id' => $document->id, 'contract_id' => $contract->id, 'storage_path' => $newPath,
            ]);
            $this->assertSame($newPath, $read()->storage_path);
            $this->assertSame($auditBefore, DB::table('audit_logs')->count());
            $this->assertSame($documentCount, DB::table('enterprise_procurement_contract_documents')->count());
            Storage::disk('local')->assertExists($oldPath);
            Storage::disk('local')->assertExists($newPath);
        }
    }

    public function test_contract_document_rechecks_live_scope_after_preflight_and_removes_orphan_upload(): void
    {
        Storage::fake('local');
        $this->enableProcurement();
        [$actor, $store, $context] = $this->scopedUser($this->allPermissions(), 'PROC-CTR-DOC-SCOPE');
        $otherStore = $this->createRetailStore('PROC-CTR-DOC-OTHER');
        $supplier = app(SupplierDirectory::class)->create($actor, $context, [
            'scope_type' => 'store',
            'code' => 'PROC-CTR-DOC-SUP',
            'name_en' => 'Scoped Document Supplier',
        ]);
        $completion = app(ProcurementCompletionManager::class);

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $contract = $completion->createContract($actor, $context, [
                'supplier_id' => $supplier->id,
                'title' => 'Contract document scope '.$locale,
                'currency_code' => 'KWD',
                'starts_on' => now()->toDateString(),
                'ends_on' => now()->addDays(30)->toDateString(),
            ]);
            $beforeDocuments = DB::table('enterprise_procurement_contract_documents')->count();
            $beforeAudit = DB::table('audit_logs')->count();
            $changed = false;

            // The production upload flow calls guessExtension() AFTER the
            // visibleContract preflight and BEFORE its locked write transaction.
            // Inject a scoped transfer exactly at that seam. A generic SQL
            // listener can accidentally fire on an unrelated SELECT instead.
            $fixture = UploadedFile::fake()->create('scope-proof.pdf', 4, 'application/pdf');
            $attachment = new class($fixture->getPathname(), $fixture->getClientOriginalName(), static function () use (&$changed, $contract, $otherStore): void {
                $changed = true;
                DB::table('enterprise_procurement_contracts')
                    ->where('id', $contract->id)
                    ->update(['store_id' => $otherStore->id]);
            },
            ) extends UploadedFile {

                public function __construct(string $path, string $name, private readonly \Closure $transfer)
                {
                    parent::__construct($path, $name, 'application/pdf', null, true);
                }

                public function guessExtension(): ?string
                {
                    ($this->transfer)();

                    return 'pdf';
                }
            };

            try {
                $completion->addContractDocument(
                    $actor,
                    $context,
                    $contract->id,
                    ['title' => 'Must reject stale contract scope'],
                    $attachment,
                );
                $this->fail('A transferred contract must reject document registration.');
            } catch (RecordNotFoundException $exception) {
                $this->assertNotEmpty($exception->getMessage());
            }

            $this->assertTrue($changed, 'Race simulation must execute on preflight.');
            $this->assertSame($beforeDocuments, DB::table('enterprise_procurement_contract_documents')->count());
            $this->assertSame($beforeAudit, DB::table('audit_logs')->count());
            $this->assertSame(
                [],
                Storage::disk('local')->allFiles('procurement/contracts/'.$contract->public_id),
                'A rejected registration must delete the uploaded document.',
            );
            $this->assertDatabaseHas('enterprise_procurement_contracts', [
                'id' => $contract->id,
                'store_id' => $otherStore->id,
            ]);
        }
    }

    public function test_contract_document_registration_denies_supplier_transfer_at_upload_seam_in_ar_and_en(): void
    {
        Storage::fake('local');
        $this->enableProcurement();
        [$actor, $store, $context] = $this->scopedUser(
            $this->allPermissions(), 'P135-CTR-DOC-SUP-OWNER',
        );
        $foreignStore = $this->createRetailStore('P135-CTR-DOC-SUP-FOREIGN');
        $supplier = app(SupplierDirectory::class)->create($actor, $context, [
            'scope_type' => 'store',
            'code' => 'P135-CTR-DOC-SUP-TRANSFER',
            'name_en' => 'Supplier document transfer guard',
        ]);
        $completion = app(ProcurementCompletionManager::class);

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $contract = $completion->createContract($actor, $context, [
                'supplier_id' => $supplier->id,
                'title' => 'Private document after supplier transfer '.$locale,
                'currency_code' => 'KWD',
                'starts_on' => now()->toDateString(),
                'ends_on' => now()->addDays(30)->toDateString(),
            ]);
            $beforeDocuments = DB::table('enterprise_procurement_contract_documents')->count();
            $beforeAudit = DB::table('audit_logs')->count();
            $changed = false;
            $fixture = UploadedFile::fake()->create('moved-supplier.pdf', 4, 'application/pdf');

            // Swap only the supplier's legal/store ownership after the
            // contract preflight; the contract itself remains in this store.
            // The upload seam precedes the locked registration transaction.
            $attachment = new class($fixture->getPathname(), $fixture->getClientOriginalName(), static function () use (&$changed, $supplier, $foreignStore): void {
                $changed = true;
                DB::table('enterprise_suppliers')->where('id', $supplier->id)
                    ->update(['store_id' => $foreignStore->id]);
            }) extends UploadedFile {

                public function __construct(string $path, string $name, private readonly \Closure $transfer)
                {
                    parent::__construct($path, $name, 'application/pdf', null, true);
                }

                public function guessExtension(): ?string
                {
                    ($this->transfer)();

                    return 'pdf';
                }
            };

            try {
                $completion->addContractDocument(
                    $actor, $context, $contract->id,
                    ['title' => 'Foreign supplier must deny'], $attachment,
                );
                $this->fail('A transferred supplier must deny private contract document registration.');
            } catch (ModelNotFoundException $exception) {
                $this->assertNotEmpty($exception->getMessage());
            }

            $this->assertTrue($changed);
            $this->assertDatabaseHas('enterprise_procurement_contracts', [
                'id' => $contract->id,
                'store_id' => $store->id,
            ]);
            $this->assertSame($beforeDocuments, DB::table('enterprise_procurement_contract_documents')->count());
            $this->assertSame($beforeAudit, DB::table('audit_logs')->count());
            $this->assertSame([], Storage::disk('local')->allFiles('procurement/contracts/'.$contract->public_id));

            DB::table('enterprise_suppliers')->where('id', $supplier->id)
                ->update(['store_id' => $store->id]);
            $document = $completion->addContractDocument(
                $actor, $context, $contract->id,
                ['title' => 'Authorized local document '.$locale],
                UploadedFile::fake()->create('authorized.pdf', 4, 'application/pdf'),
            );
            $this->assertSame((int) $contract->id, (int) $document->contract_id);
            $this->assertSame($beforeDocuments + 1, DB::table('enterprise_procurement_contract_documents')->count());
            $this->assertSame($beforeAudit + 1, DB::table('audit_logs')->count());
            Storage::disk('local')->assertExists($document->storage_path);
        }
    }

    public function test_contract_document_upload_refuses_late_persisted_manage_deny_in_ar_and_en(): void
    {
        Storage::fake('local');
        $this->enableProcurement();
        [$actor, , $context] = $this->scopedUser(
            $this->allPermissions(), 'P135-CTR-DOC-MID-DENY',
        );
        $supplier = app(SupplierDirectory::class)->create($actor, $context, [
            'scope_type' => 'store',
            'code' => 'P135-CTR-DOC-MID-DENY-SUP',
            'name_en' => 'Mid-upload revoked supplier',
        ]);
        $completion = app(ProcurementCompletionManager::class);
        $permissionId = Permission::query()
            ->where('code', 'procurement.purchase_orders.manage')->firstOrFail()->id;

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $contract = $completion->createContract($actor, $context, [
                'supplier_id' => $supplier->id,
                'title' => 'Late manage revoke '.$locale,
                'currency_code' => 'KWD',
                'starts_on' => now()->toDateString(),
                'ends_on' => now()->addDays(30)->toDateString(),
            ]);
            $beforeDocs = DB::table('enterprise_procurement_contract_documents')->count();
            $beforeAudit = DB::table('audit_logs')->count();
            $revoked = false;
            $fixture = UploadedFile::fake()->create('late-deny.pdf', 4, 'application/pdf');

            // The first scoped manage preflight has completed before the
            // service invokes guessExtension(). Persist a real RBAC DENY at
            // this seam, while leaving the supplied User object stale.
            $attachment = new class($fixture->getPathname(), $fixture->getClientOriginalName(), static function () use (&$revoked, $actor, $permissionId): void {
                if ($revoked) {
                    return;
                }
                $revoked = true;
                DB::table('user_permission_overrides')->insert([
                    'user_id' => $actor->id,
                    'permission_id' => $permissionId,
                    'scope_key' => 'global',
                    'store_id' => null,
                    'effect' => 'deny',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                DB::table('users')->where('id', $actor->id)
                    ->update(['has_permission_overrides' => true]);
            }) extends UploadedFile {

                public function __construct(string $path, string $name, private readonly \Closure $revoke)
                {
                    parent::__construct($path, $name, 'application/pdf', null, true);
                }

                public function guessExtension(): ?string
                {
                    ($this->revoke)();

                    return 'pdf';
                }
            };

            try {
                $completion->addContractDocument(
                    $actor, $context, $contract->id,
                    ['title' => 'Must reject revoked writer'], $attachment,
                );
                $this->fail('A persisted manage DENY during upload must block document creation.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }

            $this->assertTrue($revoked);
            $this->assertFalse((bool) $actor->has_permission_overrides);
            $this->assertTrue((bool) $actor->fresh()->has_permission_overrides);
            $this->assertSame($beforeDocs, DB::table('enterprise_procurement_contract_documents')->count());
            $this->assertSame($beforeAudit, DB::table('audit_logs')->count());
            $this->assertSame([], Storage::disk('local')->allFiles('procurement/contracts/'.$contract->public_id));

            DB::table('user_permission_overrides')
                ->where('user_id', $actor->id)->where('permission_id', $permissionId)->delete();
            DB::table('users')->where('id', $actor->id)
                ->update(['has_permission_overrides' => false]);
            $document = $completion->addContractDocument(
                $actor, $context, $contract->id,
                ['title' => 'Valid restored upload '.$locale],
                UploadedFile::fake()->create('restored.pdf', 4, 'application/pdf'),
            );
            $this->assertSame((int) $contract->id, (int) $document->contract_id);
            $this->assertSame($beforeDocs + 1, DB::table('enterprise_procurement_contract_documents')->count());
            $this->assertSame($beforeAudit + 1, DB::table('audit_logs')->count());
            Storage::disk('local')->assertExists($document->storage_path);
        }
    }

    public function test_contract_lifecycle_and_supplier_governance_recheck_persisted_manage_deny_inside_transactions_in_ar_and_en(): void
    {
        $this->enableProcurement();
        $completion = app(ProcurementCompletionManager::class);
        $directory = app(SupplierDirectory::class);
        $orderPermissionId = Permission::query()
            ->where('code', 'procurement.purchase_orders.manage')->firstOrFail()->id;
        $supplierPermissionId = Permission::query()
            ->where('code', 'procurement.suppliers.manage')->firstOrFail()->id;

        $armed = false;
        $injected = false;
        $currentActor = null;
        $currentPermissionId = null;
        $baselineTransactionLevel = DB::transactionLevel();

        // Insert a database-visible DENY only after the module-locked write
        // transaction begins. A preflight-only grant must not authorize any
        // of the five mutations. Same-connection deterministic interleaving,
        // NOT evidence of two-session MySQL concurrency.
        DB::listen(static function ($query) use (
            &$armed, &$injected, &$currentActor, &$currentPermissionId, $baselineTransactionLevel
        ): void {
            $sql = strtolower(ltrim((string) $query->sql));
            if (! $armed || $injected || $currentActor === null || $currentPermissionId === null
                || DB::transactionLevel() <= $baselineTransactionLevel
                || ! str_starts_with($sql, 'select')
                || ! str_contains($sql, 'enterprise_modules')) {
                return;
            }

            $armed = false;
            $injected = true;
            DB::table('user_permission_overrides')->insert([
                'user_id' => $currentActor->id,
                'permission_id' => $currentPermissionId,
                'scope_key' => 'global',
                'store_id' => null,
                'effect' => 'deny',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('users')->where('id', $currentActor->id)
                ->update(['has_permission_overrides' => true]);
        });

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            [$actor, , $context] = $this->scopedUser(
                $this->allPermissions(), 'P135-CONTRACT-WRITE-DENY-'.strtoupper($locale),
            );
            $supplier = $directory->create($actor, $context, [
                'scope_type' => 'store',
                'code' => 'P135-WRITE-SUP-'.strtoupper($locale),
                'name_en' => 'Contract late authority '.$locale,
            ]);
            [$checker, $checkerContext] = ProcurementSecondApprover::forSameStore($actor, $context);
            $contractAttributes = [
                'supplier_id' => $supplier->id,
                'title' => 'Live authority agreement '.$locale,
                'currency_code' => 'KWD',
                'starts_on' => now()->subDay()->toDateString(),
                'ends_on' => now()->addDays(30)->toDateString(),
            ];

            $assertLateDeny = function (User $subject, int $permissionId, callable $mutation) use (
                &$armed, &$injected, &$currentActor, &$currentPermissionId
            ): void {
                $beforeAudit = DB::table('audit_logs')->count();
                $armed = true;
                $injected = false;
                $currentActor = $subject;
                $currentPermissionId = $permissionId;
                try {
                    $mutation();
                    $this->fail('A persisted manage DENY inside a write transaction must return 403.');
                } catch (HttpException $exception) {
                    $this->assertSame(403, $exception->getStatusCode());
                } finally {
                    $armed = false;
                    $currentActor = null;
                    $currentPermissionId = null;
                }

                $this->assertTrue($injected, 'The module-locked transaction must exercise the late DENY.');
                $this->assertSame($beforeAudit, DB::table('audit_logs')->count());
                // The simulated override was inserted in the transaction
                // deliberately and rolls back with the refused write.
                $this->assertFalse((bool) $subject->fresh()->has_permission_overrides);
                $this->assertSame(0, DB::table('user_permission_overrides')
                    ->where('user_id', $subject->id)->where('permission_id', $permissionId)->count());
            };

            $beforeContracts = DB::table('enterprise_procurement_contracts')->count();
            $assertLateDeny($actor, $orderPermissionId, static function () use (
                $completion, $actor, $context, $contractAttributes
            ): void {
                $completion->createContract($actor, $context, $contractAttributes);
            });
            $this->assertSame($beforeContracts, DB::table('enterprise_procurement_contracts')->count());
            $contract = $completion->createContract($actor, $context, $contractAttributes);

            $assertLateDeny($checker, $orderPermissionId, static function () use (
                $completion, $checker, $checkerContext, $contract
            ): void {
                $completion->activateContract($checker, $checkerContext, $contract->id);
            });
            $this->assertSame('draft', DB::table('enterprise_procurement_contracts')
                ->where('id', $contract->id)->value('status'));
            $completion->activateContract($checker, $checkerContext, $contract->id);

            $order = $this->approvedOrder($actor, $context, $supplier->id, 1, 2.000);
            $assertLateDeny($actor, $orderPermissionId, static function () use (
                $completion, $actor, $context, $order, $contract
            ): void {
                $completion->assignContractToOrder($actor, $context, $order->id, $contract->id);
            });
            $this->assertNull(DB::table('enterprise_purchase_orders')
                ->where('id', $order->id)->value('procurement_contract_id'));
            $completion->assignContractToOrder($actor, $context, $order->id, $contract->id);
            $this->assertSame((int) $contract->id, (int) DB::table('enterprise_purchase_orders')
                ->where('id', $order->id)->value('procurement_contract_id'));

            $assertLateDeny($actor, $orderPermissionId, static function () use (
                $completion, $actor, $context, $contract
            ): void {
                $completion->terminateContract($actor, $context, $contract->id);
            });
            $this->assertSame('active', DB::table('enterprise_procurement_contracts')
                ->where('id', $contract->id)->value('status'));
            $completion->terminateContract($actor, $context, $contract->id);

            $beforeSupplier = DB::table('enterprise_suppliers')->where('id', $supplier->id)->firstOrFail();
            $governance = [
                'qualification_status' => 'unqualified',
                'blocked' => true,
                'blocked_reason' => 'Security test',
            ];
            $assertLateDeny($actor, $supplierPermissionId, static function () use (
                $completion, $actor, $context, $supplier, $governance
            ): void {
                $completion->updateSupplierGovernance($actor, $context, $supplier->id, $governance);
            });
            $this->assertSame($beforeSupplier->status, DB::table('enterprise_suppliers')
                ->where('id', $supplier->id)->value('status'));
            $this->assertSame($beforeSupplier->qualification_status, DB::table('enterprise_suppliers')
                ->where('id', $supplier->id)->value('qualification_status'));
            $completion->updateSupplierGovernance($actor, $context, $supplier->id, $governance);
            $this->assertSame('on_hold', DB::table('enterprise_suppliers')
                ->where('id', $supplier->id)->value('status'));
        }
    }

    public function test_contract_activation_assignment_and_termination_deny_moved_supplier_without_writes_in_ar_and_en(): void
    {
        $this->enableProcurement();
        $completion = app(ProcurementCompletionManager::class);
        $directory = app(SupplierDirectory::class);
        $foreignStore = $this->createRetailStore('P135-CTR-ACTION-FOREIGN');

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            [$actor, $store, $context] = $this->scopedUser(
                $this->allPermissions(), 'P135-CTR-ACTION-'.strtoupper($locale),
            );
            $supplier = $directory->create($actor, $context, [
                'scope_type' => 'store',
                'code' => 'P135-CTR-ACTION-SUP-'.strtoupper($locale),
                'name_en' => 'Contract action supplier '.$locale,
            ]);
            $contract = $completion->createContract($actor, $context, [
                'supplier_id' => $supplier->id,
                'title' => 'Store-bound supplier agreement '.$locale,
                'currency_code' => 'KWD',
                'starts_on' => now()->subDay()->toDateString(),
                'ends_on' => now()->addDays(30)->toDateString(),
            ]);
            $order = $this->approvedOrder($actor, $context, $supplier->id, 2, 5.000);
            [$checker, $checkerContext] = ProcurementSecondApprover::forSameStore($actor, $context);

            $assertNoForeignMutation = function (callable $mutation) use ($contract, $order): void {
                $beforeStatus = DB::table('enterprise_procurement_contracts')
                    ->where('id', $contract->id)->value('status');
                $beforeAssigned = DB::table('enterprise_purchase_orders')
                    ->where('id', $order->id)->value('procurement_contract_id');
                $beforeAudits = DB::table('audit_logs')->count();

                try {
                    $mutation();
                    $this->fail('Transferred supplier must deny even historical contract actions.');
                } catch (ModelNotFoundException $exception) {
                    $this->assertNotEmpty($exception->getMessage());
                }

                $this->assertSame($beforeStatus, DB::table('enterprise_procurement_contracts')
                    ->where('id', $contract->id)->value('status'));
                $this->assertSame($beforeAssigned, DB::table('enterprise_purchase_orders')
                    ->where('id', $order->id)->value('procurement_contract_id'));
                $this->assertSame($beforeAudits, DB::table('audit_logs')->count());
            };

            DB::table('enterprise_suppliers')->where('id', $supplier->id)
                ->update(['store_id' => $foreignStore->id]);
            $assertNoForeignMutation(
                fn () => $completion->activateContract($checker, $checkerContext, $contract->id),
            );
            DB::table('enterprise_suppliers')->where('id', $supplier->id)
                ->update(['store_id' => $store->id]);
            $completion->activateContract($checker, $checkerContext, $contract->id);

            // The already-active replay must not bypass current supplier scope.
            DB::table('enterprise_suppliers')->where('id', $supplier->id)
                ->update(['store_id' => $foreignStore->id]);
            $assertNoForeignMutation(
                fn () => $completion->activateContract($checker, $checkerContext, $contract->id),
            );
            $assertNoForeignMutation(
                fn () => $completion->assignContractToOrder($actor, $context, $order->id, $contract->id),
            );
            $assertNoForeignMutation(
                fn () => $completion->terminateContract($actor, $context, $contract->id),
            );
            DB::table('enterprise_suppliers')->where('id', $supplier->id)
                ->update(['store_id' => $store->id]);

            $completion->assignContractToOrder($actor, $context, $order->id, $contract->id);
            $this->assertDatabaseHas('enterprise_purchase_orders', [
                'id' => $order->id,
                'procurement_contract_id' => $contract->id,
            ]);
            $completion->terminateContract($actor, $context, $contract->id);
            $this->assertDatabaseHas('enterprise_procurement_contracts', [
                'id' => $contract->id,
                'status' => 'terminated',
            ]);

            // A historical termination replay cannot evade a later transfer.
            DB::table('enterprise_suppliers')->where('id', $supplier->id)
                ->update(['store_id' => $foreignStore->id]);
            $assertNoForeignMutation(
                fn () => $completion->terminateContract($actor, $context, $contract->id),
            );
        }
    }

    public function test_contract_creation_never_writes_when_procurement_module_is_disabled_in_both_locales(): void
    {
        $this->enableProcurement();
        [$actor, , $context] = $this->scopedUser($this->allPermissions(), 'PROC-CTR-MODULE');
        $supplier = app(SupplierDirectory::class)->create($actor, $context, [
            'scope_type' => 'store',
            'code' => 'PROC-CTR-MODULE-SUP',
            'name_en' => 'Module Lifecycle Supplier',
        ]);
        $completion = app(ProcurementCompletionManager::class);

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            DB::table('enterprise_modules')->where('code', 'procurement')
                ->update(['state' => ModuleState::DISABLED->value]);
            $contractsBefore = DB::table('enterprise_procurement_contracts')->count();
            $auditBefore = DB::table('audit_logs')->count();

            try {
                $completion->createContract($actor, $context, [
                    'supplier_id' => $supplier->id,
                    'title' => 'Disabled module contract '.$locale,
                    'currency_code' => 'KWD',
                    'starts_on' => now()->toDateString(),
                    'ends_on' => now()->addDays(30)->toDateString(),
                ]);
                $this->fail('Disabled procurement cannot create supplier contracts.');
            } catch (HttpException $exception) {
                $this->assertSame(404, $exception->getStatusCode());
            }
            $this->assertSame($contractsBefore, DB::table('enterprise_procurement_contracts')->count());
            $this->assertSame($auditBefore, DB::table('audit_logs')->count());

            DB::table('enterprise_modules')->where('code', 'procurement')
                ->update(['state' => ModuleState::ENABLED->value]);
            $created = $completion->createContract($actor, $context, [
                'supplier_id' => $supplier->id,
                'title' => 'Enabled module contract '.$locale,
                'currency_code' => 'KWD',
                'starts_on' => now()->toDateString(),
                'ends_on' => now()->addDays(30)->toDateString(),
            ]);
            $this->assertSame((int) $supplier->id, (int) $created->supplier_id);
            $this->assertSame($contractsBefore + 1, DB::table('enterprise_procurement_contracts')->count());
            $this->assertSame($auditBefore + 1, DB::table('audit_logs')->count());
        }
    }

    public function test_contract_creation_revalidates_live_supplier_scope_and_status_in_both_locales(): void
    {
        $this->enableProcurement();
        [$actor, $store, $context] = $this->scopedUser($this->allPermissions(), 'PROC-CTR-LIVE');
        $supplier = app(SupplierDirectory::class)->create($actor, $context, [
            'scope_type' => 'store',
            'code' => 'PROC-CTR-LIVE-SUP',
            'name_en' => 'Live Contract Supplier',
        ]);
        $foreignStore = $this->createRetailStore('PROC-CTR-FOREIGN');
        $completion = app(ProcurementCompletionManager::class);

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $beforeContracts = DB::table('enterprise_procurement_contracts')->count();
            $beforeAudit = DB::table('audit_logs')->count();

            // The original supplier model may still say active, but the
            // canonical DB row must be read again before any contract write.
            DB::table('enterprise_suppliers')->where('id', $supplier->id)
                ->update(['status' => 'on_hold']);
            try {
                $completion->createContract($actor, $context, [
                    'supplier_id' => $supplier->id,
                    'title' => 'Disallowed held supplier '.$locale,
                    'currency_code' => 'KWD',
                    'starts_on' => now()->toDateString(),
                    'ends_on' => now()->addDays(30)->toDateString(),
                ]);
                $this->fail('A held supplier cannot back a new contract.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('supplier_id', $exception->errors());
            }
            $this->assertSame($beforeContracts, DB::table('enterprise_procurement_contracts')->count());
            $this->assertSame($beforeAudit, DB::table('audit_logs')->count());

            DB::table('enterprise_suppliers')->where('id', $supplier->id)
                ->update(['status' => 'active', 'store_id' => $foreignStore->id, 'scope_type' => 'store']);
            try {
                $completion->createContract($actor, $context, [
                    'supplier_id' => $supplier->id,
                    'title' => 'Disallowed moved supplier '.$locale,
                    'currency_code' => 'KWD',
                    'starts_on' => now()->toDateString(),
                    'ends_on' => now()->addDays(30)->toDateString(),
                ]);
                $this->fail('A supplier outside the selected store scope cannot be contracted.');
            } catch (ModelNotFoundException $exception) {
                $this->assertNotEmpty($exception->getMessage());
            }
            $this->assertSame($beforeContracts, DB::table('enterprise_procurement_contracts')->count());
            $this->assertSame($beforeAudit, DB::table('audit_logs')->count());

            DB::table('enterprise_suppliers')->where('id', $supplier->id)
                ->update(['store_id' => $store->id]);
            $created = $completion->createContract($actor, $context, [
                'supplier_id' => $supplier->id,
                'title' => 'Valid supplier '.$locale,
                'currency_code' => 'KWD',
                'starts_on' => now()->toDateString(),
                'ends_on' => now()->addDays(30)->toDateString(),
            ]);
            $this->assertSame((int) $supplier->id, (int) $created->supplier_id);
            $this->assertSame($beforeContracts + 1, DB::table('enterprise_procurement_contracts')->count());
            $this->assertSame($beforeAudit + 1, DB::table('audit_logs')->count());
        }
    }

    public function test_contract_ceiling_commitment_private_documents_and_cancel_release_are_enforced(): void
    {
        Storage::fake('local');
        $this->enableProcurement();
        [$actor, $store, $context] = $this->scopedUser($this->allPermissions(), 'PROC-COMP-CTR');

        $supplier = app(SupplierDirectory::class)->create($actor, $context, [
            'scope_type' => 'store',
            'code' => 'PROC-CTR-SUP',
            'name_en' => 'Contract Supplier',
        ]);
        $order = $this->approvedOrder($actor, $context, $supplier->id, 2, 5.000);

        $completion = app(ProcurementCompletionManager::class);
        // The real admin HTTP route is guarded by ERP readiness + Dashboard
        // global entry, independently of the service's scoped procurement RBAC.
        // Grant both only to this synthetic fixture, never to production roles.
        config()->set(
            'enterprise_module_readiness.certified_versions.procurement',
            app(ModuleRegistry::class)->manifest('procurement')->version,
        );
        $this->grantPlatformErpAccess($actor);
        [$contractChecker, $contractCheckerContext] = ProcurementSecondApprover::forSameStore($actor, $context);
        $contract = $completion->createContract($actor, $context, [
            'supplier_id' => $supplier->id,
            'title' => 'Annual supply agreement',
            'currency_code' => 'KWD',
            'starts_on' => now()->subDay()->toDateString(),
            'ends_on' => now()->addDays(30)->toDateString(),
            'value_ceiling' => 20,
            'quantity_ceiling' => 5,
        ]);
        // A creator cannot release their own supplier contract. Validate the
        // real Dashboard HTTP route in both locales, not just a hidden button.
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $actor->forceFill(['locale' => $locale])->save();

            $this->actingAs($actor)
                ->post(route('admin.erp.procurement.contracts.activate', [
                    'contract' => $contract->id,
                ]), [
                    'store_id' => $store->id,
                ])
                ->assertRedirect()
                ->assertSessionHasErrors([
                    'approver' => __('enterprise_procurement.errors.contract_self_approval'),
                ]);
        }
        $this->assertDatabaseHas('enterprise_procurement_contracts', [
            'id' => $contract->id,
            'status' => 'draft',
            'activated_by' => null,
        ]);

        $completion->activateContract($contractChecker, $contractCheckerContext, $contract->id);
        $this->assertDatabaseHas('enterprise_procurement_contracts', [
            'id' => $contract->id,
            'status' => 'active',
            'activated_by' => $contractChecker->id,
        ]);
        $completion->assignContractToOrder($actor, $context, $order->id, $contract->id);

        $document = $completion->addContractDocument(
            $actor,
            $context,
            $contract->id,
            ['title' => 'Signed agreement', 'reference' => 'CTR-DOC-1'],
            UploadedFile::fake()->create('contract.pdf', 20, 'application/pdf'),
        );
        $this->assertNotNull($document->storage_path);
        Storage::disk('local')->assertExists($document->storage_path);

        $orders = app(PurchaseOrderManager::class);
        $orders->issue($actor, $context, $order->id);
        $this->assertDatabaseHas('enterprise_procurement_contracts', [
            'id' => $contract->id,
            'status' => 'active',
            'committed_value' => 10,
            'committed_quantity' => 2,
        ]);

        $orders->cancel($actor, $context, $order->id);
        $this->assertDatabaseHas('enterprise_procurement_contracts', [
            'id' => $contract->id,
            'committed_value' => 0,
            'committed_quantity' => 0,
        ]);

        [$otherActor, , $otherContext] = $this->scopedUser($this->allPermissions(), 'PROC-COMP-OTHER');
        try {
            $completion->contractDocument($otherActor, $otherContext, $contract->id, $document->id);
            $this->fail('Contract documents must be invisible outside the authorized store scope.');
        } catch (RecordNotFoundException) {
            $this->assertTrue(true);
        }

        $smallContract = $completion->createContract($actor, $context, [
            'supplier_id' => $supplier->id,
            'title' => 'Small ceiling',
            'currency_code' => 'KWD',
            'starts_on' => now()->subDay()->toDateString(),
            'ends_on' => now()->addDays(30)->toDateString(),
            'value_ceiling' => 9,
        ]);
        $completion->activateContract($contractChecker, $contractCheckerContext, $smallContract->id);
        $secondOrder = $this->approvedOrder($actor, $context, $supplier->id, 2, 5.000);
        $completion->assignContractToOrder($actor, $context, $secondOrder->id, $smallContract->id);

        try {
            $orders->issue($actor, $context, $secondOrder->id);
            $this->fail('Contract value ceilings must fail closed at PO issue.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('procurement_contract_id', $exception->errors());
        }
    }

    public function test_procurement_reports_are_first_class_enterprise_bi_exports_and_schedules(): void
    {
        Queue::fake();
        $this->enableProcurement();
        [$actor, $store, $context] = $this->scopedUser($this->allPermissions(), 'PROC-COMP-BI');

        $supplier = app(SupplierDirectory::class)->create($actor, $context, [
            'scope_type' => 'store',
            'code' => 'PROC-BI-SUP',
            'name_en' => 'BI Supplier',
        ]);
        $this->approvedOrder($actor, $context, $supplier->id, 3, 2.500);

        $this->enableBi($store);

        $scope = new EntitlementScope(EntitlementScope::STORE, $store->id);
        $result = app(ReportBuilderExecutor::class)->execute(
            $actor,
            'procurement.open_orders',
            [
                'dimensions' => ['order_number', 'supplier_reference', 'status', 'currency'],
                'measures' => ['order_value', 'days_overdue'],
                'group_by' => ['order_number', 'supplier_reference', 'status', 'currency'],
                'per_page' => 25,
            ],
            $scope,
        );

        $this->assertSame('procurement.open_orders', $result['report']);
        $this->assertCount(1, $result['rows']);
        $this->assertSame('PROC-BI-SUP', $result['rows'][0]['supplier_reference']);
        $this->assertSame('7.500', $result['rows'][0]['order_value']);

        $export = app(ReportBuilderExecutor::class)->requestExport(
            $actor,
            'procurement.open_orders',
            [
                'dimensions' => ['order_number', 'status'],
                'measures' => ['order_value'],
                'group_by' => ['order_number', 'status'],
            ],
            $scope,
            5001,
            'procurement-large-export',
        );
        $this->assertTrue($export['large_export']);
        Queue::assertPushed(
            ProcessReportExportChunk::class,
            fn (ProcessReportExportChunk $job): bool => $job->exportId === $export['export_id'],
        );

        $definition = app(ReportRegistry::class)->require('procurement.open_orders');
        $query = ReportQuery::fromArray($definition, [
            'dimensions' => ['order_number', 'status'],
            'measures' => ['order_value'],
            'group_by' => ['order_number', 'status'],
        ]);
        $scheduleId = app(ScheduledReportManager::class)->schedule(
            $actor,
            $query,
            $scope,
            1,
            now()->addHour(),
            1440,
            'procurement-daily-open-orders',
        );
        $this->assertDatabaseHas('enterprise_scheduled_reports', [
            'id' => $scheduleId,
            'report_code' => 'procurement.open_orders',
            'scope_type' => EntitlementScope::STORE,
            'scope_id' => $store->id,
            'enabled' => true,
        ]);
    }

    public function test_procurement_reports_require_exact_source_document_permission_without_leaking_other_modules(): void
    {
        $this->enableProcurement();
        [$statementsActor, , $statementContext] = $this->scopedUser(
            ['procurement.supplier_statements.view', 'reports.export'],
            'P135-REPORT-STATEMENT-ONLY',
        );
        $completion = app(ProcurementCompletionManager::class);
        $sourcePermissions = [
            'open_orders' => 'procurement.purchase_orders.view',
            'supplier_performance' => 'procurement.purchase_orders.view',
            'contract_expiry' => 'procurement.purchase_orders.view',
            'spend' => 'procurement.purchase_invoices.view',
            'match_exceptions' => 'procurement.purchase_invoices.view',
            'savings' => 'procurement.purchase_requests.view',
        ];

        foreach (array_keys($sourcePermissions) as $report) {
            try {
                $completion->report($statementsActor, $statementContext, $report);
                $this->fail('Statement read/export must never reveal '.$report.' without its document permission.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }

        [$ordersActor, , $ordersContext] = $this->scopedUser(
            ['procurement.supplier_statements.view', 'procurement.purchase_orders.view'],
            'P135-REPORT-ORDERS-ONLY',
        );
        foreach (['open_orders', 'supplier_performance', 'contract_expiry'] as $report) {
            $result = $completion->report($ordersActor, $ordersContext, $report);
            $this->assertArrayHasKey('columns', $result);
            $this->assertSame([], $result['rows']);
        }
        foreach (['spend', 'match_exceptions', 'savings'] as $report) {
            try {
                $completion->report($ordersActor, $ordersContext, $report);
                $this->fail('Purchase order access is not blanket invoice/RFQ report authority: '.$report);
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }

        [$invoicesActor, , $invoicesContext] = $this->scopedUser(
            ['procurement.supplier_statements.view', 'procurement.purchase_invoices.view'],
            'P135-REPORT-INVOICES-ONLY',
        );
        foreach (['spend', 'match_exceptions'] as $report) {
            $this->assertSame([], $completion->report($invoicesActor, $invoicesContext, $report)['rows']);
        }
        foreach (['open_orders', 'savings'] as $report) {
            try {
                $completion->report($invoicesActor, $invoicesContext, $report);
                $this->fail('Invoice viewer must not see order/RFQ report: '.$report);
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }

        [$requestActor, , $requestContext] = $this->scopedUser(
            ['procurement.supplier_statements.view', 'procurement.purchase_requests.view'],
            'P135-REPORT-RFQ-ONLY',
        );
        $this->assertSame([], $completion->report($requestActor, $requestContext, 'savings')['rows']);

        [$noStatementActor, , $noStatementContext] = $this->scopedUser(
            ['procurement.purchase_orders.view', 'reports.export'],
            'P135-REPORT-NO-ENTRY',
        );
        try {
            $completion->report($noStatementActor, $noStatementContext, 'open_orders');
            $this->fail('Report document permission without the canonical Reports entry is insufficient.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertSame(0, DB::table('enterprise_purchase_orders')->count());
        $this->assertSame(0, DB::table('enterprise_purchase_invoices')->count());
    }

    public function test_contract_expiry_report_and_bi_bridge_fail_closed_when_store_supplier_moves_in_ar_and_en(): void
    {
        $this->enableProcurement();
        [$actor, $store, $context] = $this->scopedUser(
            $this->allPermissions(), 'P135-CTR-REPORT-STORE',
        );
        $supplier = app(SupplierDirectory::class)->create($actor, $context, [
            'scope_type' => 'store',
            'code' => 'P135-CTR-REPORT-SUP',
            'name_en' => 'Contract report scoped supplier',
        ]);
        $completion = app(ProcurementCompletionManager::class);
        $contract = $completion->createContract($actor, $context, [
            'supplier_id' => $supplier->id,
            'title' => 'Scoped report contract',
            'currency_code' => 'KWD',
            'starts_on' => now()->toDateString(),
            'ends_on' => now()->addDays(30)->toDateString(),
        ]);
        [$checker, $checkerContext] = ProcurementSecondApprover::forSameStore($actor, $context);
        $completion->activateContract($checker, $checkerContext, $contract->id);
        $foreignStore = $this->createRetailStore('P135-CTR-REPORT-FOREIGN');

        $readReport = fn (): array => $completion->report($actor, $context, 'contract_expiry')['rows'];
        $readBridge = fn (): array => $completion->reportForStore(
            'contract_expiry', $store->id, [], 25, 0, $context->enterpriseScope,
        )['rows'];
        $dashboardContracts = static function () use ($completion, $actor, $context): array {
            $dashboard = $completion->dashboard($actor, $context);
            $metric = collect($dashboard['kpis'])->firstWhere('key', 'contracts');
            $bucket = collect($dashboard['charts']['contract_expiry'])->firstWhere('label', '0-30');
            $exception = collect($dashboard['exceptions'])->firstWhere('key', 'expiring_contracts');

            return [(int) $metric['value'], (int) $metric['secondary'], (int) $bucket['value'], (int) $exception['count']];
        };

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);

            $this->assertSame(
                [$contract->contract_number],
                array_column($readReport(), 'contract_number'),
            );
            $this->assertSame(
                [$contract->contract_number],
                array_column($readBridge(), 'contract_number'),
            );
            $this->assertSame([1, 1, 1, 1], $dashboardContracts());

            $auditBefore = DB::table('audit_logs')->count();
            // A legacy contract may still point to a supplier whose current
            // store entitlement was transferred. Neither report can reuse the
            // formerly permitted supplier identity or financial ceilings.
            DB::table('enterprise_suppliers')->where('id', $supplier->id)
                ->update(['store_id' => $foreignStore->id, 'scope_type' => 'store']);
            $this->assertSame([], $readReport());
            $this->assertSame([], $readBridge());
            $this->assertSame([0, 0, 0, 0], $dashboardContracts());
            $this->assertSame($auditBefore, DB::table('audit_logs')->count());

            // Company-scoped supplier is intentionally visible to both
            // legitimate company stores; store scope is still exact.
            DB::table('enterprise_suppliers')->where('id', $supplier->id)
                ->update(['scope_type' => 'company', 'store_id' => null]);
            $this->assertSame(
                [$contract->contract_number],
                array_column($readReport(), 'contract_number'),
            );
            $this->assertSame(
                [$contract->contract_number],
                array_column($readBridge(), 'contract_number'),
            );
            $this->assertSame([1, 1, 1, 1], $dashboardContracts());

            DB::table('enterprise_suppliers')->where('id', $supplier->id)
                ->update(['scope_type' => 'store', 'store_id' => $store->id]);
            $this->assertSame(
                [$contract->contract_number],
                array_column($readReport(), 'contract_number'),
            );
            $this->assertSame([1, 1, 1, 1], $dashboardContracts());
            $this->assertSame($auditBefore, DB::table('audit_logs')->count());
        }
    }

    public function test_contract_expiry_report_and_bi_bridge_recheck_supplier_after_first_sql_in_ar_and_en(): void
    {
        $this->enableProcurement();
        [$actor, $store, $context] = $this->scopedUser(
            $this->allPermissions(), 'P135-CTR-REPORT-LATE-SUP',
        );
        $supplier = app(SupplierDirectory::class)->create($actor, $context, [
            'scope_type' => 'store',
            'code' => 'P135-CTR-LATE-SUP',
            'name_en' => 'Supplier transferred after financial report query',
        ]);
        $completion = app(ProcurementCompletionManager::class);
        $contract = $completion->createContract($actor, $context, [
            'supplier_id' => $supplier->id,
            'title' => 'Late-scope report contract',
            'currency_code' => 'KWD',
            'starts_on' => now()->toDateString(),
            'ends_on' => now()->addDays(30)->toDateString(),
        ]);
        [$checker, $checkerContext] = ProcurementSecondApprover::forSameStore($actor, $context);
        $completion->activateContract($checker, $checkerContext, $contract->id);
        $foreignStore = $this->createRetailStore('P135-CTR-LATE-FOREIGN');

        $armed = false;
        $moved = false;
        DB::listen(static function ($query) use (&$armed, &$moved, $supplier, $foreignStore): void {
            $sql = strtolower(ltrim((string) $query->sql));
            if (! $armed || $moved
                || ! str_starts_with($sql, 'select')
                || ! str_contains($sql, 'enterprise_procurement_contracts')
                || ! str_contains($sql, 'enterprise_suppliers')
                || ! str_contains($sql, 'supplier_reference')
                || ! str_contains($sql, 'order by')) {
                return;
            }

            // Deterministic after-first-SELECT interleaving on this test
            // connection, not certification of a two-session DB isolation race.
            $armed = false;
            $moved = true;
            DB::table('enterprise_suppliers')->where('id', $supplier->id)
                ->update(['scope_type' => 'store', 'store_id' => $foreignStore->id]);
        });

        $auditCount = DB::table('audit_logs')->count();
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            foreach (['admin', 'bi'] as $surface) {
                // Reestablish a genuinely eligible supplier before each read.
                DB::table('enterprise_suppliers')->where('id', $supplier->id)
                    ->update(['scope_type' => 'store', 'store_id' => $store->id]);
                $moved = false;
                $armed = true;

                try {
                    if ($surface === 'admin') {
                        $completion->report($actor, $context, 'contract_expiry');
                    } else {
                        $completion->reportForStore(
                            'contract_expiry', $store->id, [], 25, 0, $context->enterpriseScope,
                        );
                    }
                    $this->fail('A moved supplier cannot appear in a stale '.$surface.' financial report.');
                } catch (HttpException $exception) {
                    $this->assertSame(404, $exception->getStatusCode());
                }

                $this->assertTrue($moved, 'Supplier must transfer after the scoped report SQL.');
                $this->assertSame($auditCount, DB::table('audit_logs')->count());

                // Same store/unchanged source must still produce the report.
                DB::table('enterprise_suppliers')->where('id', $supplier->id)
                    ->update(['scope_type' => 'store', 'store_id' => $store->id]);
                $valid = $surface === 'admin'
                    ? $completion->report($actor, $context, 'contract_expiry')
                    : $completion->reportForStore(
                        'contract_expiry', $store->id, [], 25, 0, $context->enterpriseScope,
                    );
                $this->assertSame([$contract->contract_number], array_column($valid['rows'], 'contract_number'));
                $this->assertSame($auditCount, DB::table('audit_logs')->count());
            }
        }
    }

    public function test_procurement_report_and_bi_bridge_ignore_foreign_company_rows_with_same_store_id(): void
    {
        $this->enableProcurement();
        [$actor, $store, $context] = $this->scopedUser(
            $this->allPermissions(),
            'P135-REPORT-COMPANY-A',
        );
        $supplier = app(SupplierDirectory::class)->create($actor, $context, [
            'scope_type' => 'store',
            'code' => 'P135-REPORT-ONLY-A',
            'name_en' => 'Scoped supplier',
        ]);
        $visible = $this->approvedOrder($actor, $context, $supplier->id, 2, 1.250);
        $foreignCompanyRow = $this->approvedOrder($actor, $context, $supplier->id, 3, 9.000);

        // A legacy/imported row may reference a valid store FK yet belong to
        // another legal company. A store-only aggregate must not count it.
        $foreignCompanyId = DB::table('enterprise_companies')->insertGetId([
            'organization_id' => $context->enterpriseScope->organizationId,
            'code' => 'p135_report_foreign_company',
            'name' => 'Unrelated Company',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('enterprise_purchase_orders')
            ->where('id', $foreignCompanyRow->id)
            ->update(['company_id' => $foreignCompanyId]);

        $manager = app(ProcurementCompletionManager::class);
        $report = $manager->report($actor, $context, 'open_orders');
        $this->assertSame([$visible->order_number], array_column($report['rows'], 'order_number'));
        $this->assertSame('2.500', $report['rows'][0]['order_value']);

        // The trusted BI bridge inherits the store's authoritative company
        // hierarchy even when a BI export is paged or invoked independently.
        $bridge = $manager->reportForStore('open_orders', $store->id, [], 25);
        $this->assertSame([$visible->order_number], array_column($bridge['rows'], 'order_number'));
        $this->assertSame('2.500', $bridge['rows'][0]['order_value']);

        // Dashboard KPI and status chart must inherit the same company/org
        // boundary. A row with an authorized store ID but foreign company ID
        // must not inflate even a read-only aggregate.
        $dashboard = $manager->dashboard($actor, $context);
        $openOrderMetric = collect($dashboard['kpis'])->firstWhere('key', 'open_orders');
        $this->assertNotNull($openOrderMetric);
        $this->assertSame(1, $openOrderMetric['value']);
        $statusChart = collect($dashboard['charts']['po_status'])->keyBy('label');
        $this->assertSame(1, $statusChart['draft']['value']);

        [$otherActor, , $otherContext] = $this->scopedUser(
            $this->allPermissions(),
            'P135-REPORT-COMPANY-B',
        );
        $this->assertSame([], $manager->report($otherActor, $otherContext, 'open_orders')['rows']);

        try {
            $manager->reportForStore(
                'open_orders', $store->id, [], 25, 0, $otherContext->enterpriseScope,
            );
            $this->fail('A caller cannot substitute a foreign tenant scope into a BI report.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertSame(2, DB::table('enterprise_purchase_orders')->count());
        $this->assertSame(0, DB::table('enterprise_purchase_invoices')->count());
    }

    public function test_grn_create_rejects_warehouse_disabled_after_quantity_aggregation_in_ar_and_en(): void
    {
        $this->enableProcurement();
        [$actor, $store, $context] = $this->scopedUser(
            $this->allPermissions(), 'P135-GRN-LATE-WH',
        );
        $supplier = app(SupplierDirectory::class)->create($actor, $context, [
            'scope_type' => 'store',
            'code' => 'P135-GRN-LATE-SUP',
            'name_en' => 'Late warehouse supplier',
        ]);
        $order = $this->approvedOrder($actor, $context, $supplier->id, 5, 1.250);
        app(PurchaseOrderManager::class)->issue($actor, $context, $order->id);
        $lineId = $order->lines()->firstOrFail()->id;
        $warehouseId = (int) DB::table('warehouses')->insertGetId([
            'store_id' => $store->id,
            'code' => 'P135-GRN-LATE-WH',
            'name' => 'Receiving warehouse',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $manager = app(GoodsReceiptManager::class);
        $armed = false;
        $interleaved = false;

        DB::listen(static function ($query) use ($warehouseId, &$armed, &$interleaved): void {
            $sql = strtolower((string) $query->sql);
            if (! $armed || $interleaved
                || ! str_contains($sql, 'enterprise_goods_receipt_lines')
                || ! str_contains($sql, 'received_total')) {
                return;
            }

            // Persist deactivation AFTER the quantity aggregate returns,
            // when the earlier warehouse eligibility read was already done.
            $armed = false;
            $interleaved = true;
            DB::table('warehouses')->where('id', $warehouseId)
                ->update(['is_active' => false]);
        });

        $attributes = ['lines' => [[
            'purchase_order_line_id' => $lineId,
            'warehouse_id' => $warehouseId,
            'quantity' => 1,
        ]]];
        $auditBefore = DB::table('audit_logs')->count();

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $armed = true;
            $interleaved = false;

            try {
                $manager->createFromIssuedOrder($actor, $context, $order->id, $attributes);
                $this->fail('A receiving warehouse disabled after aggregation must not create a GRN.');
            } catch (ValidationException $exception) {
                $this->assertTrue($interleaved, 'Late warehouse deactivation must happen after aggregate SELECT.');
                $this->assertArrayHasKey('lines', $exception->errors());
            }

            $this->assertDatabaseMissing('enterprise_goods_receipts', [
                'purchase_order_id' => $order->id,
            ]);
            $this->assertSame($auditBefore, DB::table('audit_logs')->count());
            $this->assertSame(0, DB::table('stock_movements')->count());
        }

        // The deterministic mutation is rolled back with the rejected GRN;
        // an eligible live warehouse must still permit the normal path.
        $this->assertDatabaseHas('warehouses', ['id' => $warehouseId, 'is_active' => true]);
        $receipt = $manager->createFromIssuedOrder($actor, $context, $order->id, $attributes);
        $this->assertSame('draft', $receipt->status);
        $this->assertSame($warehouseId, (int) $receipt->lines()->firstOrFail()->warehouse_id);
    }

    public function test_grn_page_denies_late_same_store_status_change_in_ar_and_en(): void
    {
        $this->enableProcurement();
        [$actor, $store, $context] = $this->scopedUser(
            $this->allPermissions(), 'P135-GRN-STATUS-PAGE',
        );
        $supplier = app(SupplierDirectory::class)->create($actor, $context, [
            'scope_type' => 'store',
            'code' => 'P135-GRN-PAGE-SUP',
            'name_en' => 'Status change supplier',
        ]);
        $order = $this->approvedOrder($actor, $context, $supplier->id, 3, 1.250);
        app(PurchaseOrderManager::class)->issue($actor, $context, $order->id);
        $warehouseId = (int) DB::table('warehouses')->insertGetId([
            'store_id' => $store->id,
            'code' => 'P135-GRN-PAGE-WH',
            'name' => 'Receipt status warehouse',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $manager = app(GoodsReceiptManager::class);
        $receipt = $manager->createFromIssuedOrder($actor, $context, $order->id, [
            'lines' => [[
                'purchase_order_line_id' => $order->lines()->firstOrFail()->id,
                'warehouse_id' => $warehouseId,
                'quantity' => 1,
            ]],
        ]);

        $armed = false;
        $interleaved = false;
        DB::listen(static function ($query) use ($receipt, &$armed, &$interleaved): void {
            $sql = strtolower((string) $query->sql);
            if (! $armed || $interleaved
                || ! str_contains($sql, 'select')
                || ! str_contains($sql, 'enterprise_goods_receipts')
                || ! str_contains($sql, 'order by')) {
                return;
            }

            // The original page SELECT has already read the draft header.
            // Change only its SAME-STORE status: an ID count would still pass.
            $armed = false;
            $interleaved = true;
            DB::table('enterprise_goods_receipts')
                ->where('id', $receipt->id)
                ->update(['status' => 'cancelled']);
        });

        $filter = ['q' => $receipt->receipt_number];
        $auditBefore = DB::table('audit_logs')->count();
        $stockBefore = DB::table('stock_movements')->count();

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $interleaved = false;
            $armed = true;

            try {
                $manager->paginate($actor, $context, $filter);
                $this->fail('A same-store GRN status change after page SELECT must deny the stale header.');
            } catch (HttpException $exception) {
                $this->assertTrue($interleaved, 'Status changed after the ordered page SELECT.');
                $this->assertSame(404, $exception->getStatusCode());
            }

            $this->assertDatabaseHas('enterprise_goods_receipts', [
                'id' => $receipt->id, 'store_id' => $store->id, 'status' => 'cancelled',
            ]);
            $this->assertSame($auditBefore, DB::table('audit_logs')->count());
            $this->assertSame($stockBefore, DB::table('stock_movements')->count());

            // A fresh current-status page is still readable by the same
            // authorized store; the fix does not hide valid GRN records.
            $freshPage = $manager->paginate($actor, $context, $filter);
            $this->assertSame(1, $freshPage->total());
            $this->assertSame('cancelled', $freshPage->items()[0]->status);

            DB::table('enterprise_goods_receipts')
                ->where('id', $receipt->id)
                ->update(['status' => 'draft']);
        }
    }

    public function test_grn_detail_denies_late_same_store_header_status_change_in_ar_and_en(): void
    {
        $this->enableProcurement();
        [$actor, $store, $context] = $this->scopedUser(
            $this->allPermissions(), 'P135-GRN-STATUS-DETAIL',
        );
        $supplier = app(SupplierDirectory::class)->create($actor, $context, [
            'scope_type' => 'store',
            'code' => 'P135-GRN-DETAIL-SUP',
            'name_en' => 'Detail snapshot supplier',
        ]);
        $order = $this->approvedOrder($actor, $context, $supplier->id, 3, 1.250);
        app(PurchaseOrderManager::class)->issue($actor, $context, $order->id);
        $warehouseId = (int) DB::table('warehouses')->insertGetId([
            'store_id' => $store->id,
            'code' => 'P135-GRN-DETAIL-WH',
            'name' => 'Detail snapshot warehouse',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $manager = app(GoodsReceiptManager::class);
        $receipt = $manager->createFromIssuedOrder($actor, $context, $order->id, [
            'lines' => [[
                'purchase_order_line_id' => $order->lines()->firstOrFail()->id,
                'warehouse_id' => $warehouseId,
                'quantity' => 1,
            ]],
        ]);

        $armed = false;
        $interleaved = false;
        DB::listen(static function ($query) use ($receipt, &$armed, &$interleaved): void {
            $sql = strtolower((string) $query->sql);
            if (! $armed || $interleaved
                || ! str_contains($sql, 'select')
                || ! str_contains($sql, 'enterprise_goods_receipt_lines')) {
                return;
            }

            // The original receipt header was read before this line SELECT.
            // A late same-store status change preserves ID and ownership.
            $armed = false;
            $interleaved = true;
            DB::table('enterprise_goods_receipts')
                ->where('id', $receipt->id)
                ->update(['status' => 'cancelled']);
        });

        $auditBefore = DB::table('audit_logs')->count();
        $stockBefore = DB::table('stock_movements')->count();

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $interleaved = false;
            $armed = true;

            try {
                $manager->detail($actor, $context, $receipt->id);
                $this->fail('A GRN detail may not return an earlier same-store status snapshot.');
            } catch (HttpException $exception) {
                $this->assertTrue($interleaved, 'GRN status changed after the actual lines SELECT.');
                $this->assertSame(404, $exception->getStatusCode());
            }

            $this->assertDatabaseHas('enterprise_goods_receipts', [
                'id' => $receipt->id, 'store_id' => $store->id, 'status' => 'cancelled',
            ]);
            $this->assertSame($auditBefore, DB::table('audit_logs')->count());
            $this->assertSame($stockBefore, DB::table('stock_movements')->count());

            $currentDetail = $manager->detail($actor, $context, $receipt->id);
            $this->assertSame('cancelled', $currentDetail->status);
            $this->assertCount(1, $currentDetail->lines);

            DB::table('enterprise_goods_receipts')
                ->where('id', $receipt->id)
                ->update(['status' => 'draft']);
        }
    }

    public function test_grn_detail_denies_late_line_quantity_change_and_accepts_current_lines_in_ar_and_en(): void
    {
        $this->enableProcurement();
        [$actor, $store, $context] = $this->scopedUser(
            $this->allPermissions(), 'P135-GRN-LATE-DETAIL-LINES',
        );
        $supplier = app(SupplierDirectory::class)->create($actor, $context, [
            'scope_type' => 'store',
            'code' => 'P135-GRN-DETAIL-LINE-SUP',
            'name_en' => 'Receipt line snapshot supplier',
        ]);
        $order = $this->approvedOrder($actor, $context, $supplier->id, 3, 1.250);
        app(PurchaseOrderManager::class)->issue($actor, $context, $order->id);
        $warehouseId = (int) DB::table('warehouses')->insertGetId([
            'store_id' => $store->id,
            'code' => 'P135-GRN-DETAIL-LINE-WH',
            'name' => 'Receipt line snapshot warehouse',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $manager = app(GoodsReceiptManager::class);
        $receipt = $manager->createFromIssuedOrder($actor, $context, $order->id, [
            'lines' => [[
                'purchase_order_line_id' => $order->lines()->firstOrFail()->id,
                'warehouse_id' => $warehouseId,
                'quantity' => 1,
            ]],
        ]);
        $line = $receipt->lines()->firstOrFail();
        $armed = false;
        $interleaved = false;

        // Run after the actual eager-loaded line SELECT but before detail()
        // returns. This deterministic interleaving is not a two-session test.
        DB::listen(static function ($query) use ($line, &$armed, &$interleaved): void {
            $sql = strtolower(ltrim((string) $query->sql));
            if (! $armed || $interleaved
                || ! str_starts_with($sql, 'select')
                || ! str_contains($sql, 'enterprise_goods_receipt_lines')
                || ! str_contains($sql, 'order by')) {
                return;
            }

            $armed = false;
            $interleaved = true;
            DB::table('enterprise_goods_receipt_lines')->where('id', $line->id)
                ->update(['received_quantity' => '2.000']);
        });

        $auditBefore = DB::table('audit_logs')->count();
        $stockBefore = DB::table('stock_movements')->count();

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $armed = true;
            $interleaved = false;
            try {
                $manager->detail($actor, $context, $receipt->id);
                $this->fail('A changed financial GRN line must not return its stale quantity.');
            } catch (HttpException $exception) {
                $this->assertSame(404, $exception->getStatusCode());
            } finally {
                $armed = false;
            }

            $this->assertTrue($interleaved, 'Line mutation must follow the actual detail SELECT.');
            $this->assertDatabaseHas('enterprise_goods_receipts', [
                'id' => $receipt->id, 'store_id' => $store->id, 'status' => 'draft',
            ]);
            $this->assertDatabaseHas('enterprise_goods_receipt_lines', [
                'id' => $line->id, 'received_quantity' => '2.000',
            ]);
            $this->assertSame($auditBefore, DB::table('audit_logs')->count());
            $this->assertSame($stockBefore, DB::table('stock_movements')->count());

            $fresh = $manager->detail($actor, $context, $receipt->id);
            $this->assertCount(1, $fresh->lines);
            $this->assertSame('2.000', (string) $fresh->lines->first()->received_quantity);
            DB::table('enterprise_goods_receipt_lines')->where('id', $line->id)
                ->update(['received_quantity' => '1.000']);
        }
    }

    public function test_grn_post_refuses_late_persisted_line_quantity_change_in_ar_and_en(): void
    {
        $this->enableProcurement();
        [$actor, $store, $context] = $this->scopedUser(
            $this->allPermissions(), 'P135-GRN-POST-LINE-DRIFT',
        );
        $supplier = app(SupplierDirectory::class)->create($actor, $context, [
            'scope_type' => 'store',
            'code' => 'P135-GRN-POST-LINE-SUP',
            'name_en' => 'Receipt line mutation supplier',
        ]);
        $order = $this->approvedOrder($actor, $context, $supplier->id, 3, 1.250);
        app(PurchaseOrderManager::class)->issue($actor, $context, $order->id);
        $warehouseId = (int) DB::table('warehouses')->insertGetId([
            'store_id' => $store->id,
            'code' => 'P135-GRN-POST-LINE-WH',
            'name' => 'Receipt line mutation warehouse',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $manager = app(GoodsReceiptManager::class);
        $receipt = $manager->createFromIssuedOrder($actor, $context, $order->id, [
            'lines' => [[
                'purchase_order_line_id' => $order->lines()->firstOrFail()->id,
                'warehouse_id' => $warehouseId,
                'quantity' => 1,
            ]],
        ]);
        $line = $receipt->lines()->firstOrFail();

        $armed = false;
        $interleaved = false;
        DB::listen(static function ($query) use ($line, &$armed, &$interleaved): void {
            $sql = strtolower((string) $query->sql);
            if (! $armed || $interleaved
                || ! str_contains($sql, 'select')
                || ! str_contains($sql, 'enterprise_goods_receipt_lines')
                || ! str_contains($sql, 'order by')) {
                return;
            }

            // The posting service has ALREADY selected its hydrated lines.
            // Simulate a direct late in-transaction change before inventory.
            $armed = false;
            $interleaved = true;
            DB::table('enterprise_goods_receipt_lines')
                ->where('id', $line->id)
                ->update(['received_quantity' => '2.000']);
        });

        $auditBefore = DB::table('audit_logs')->count();
        $stockBefore = DB::table('stock_movements')->count();
        $inventoryBefore = DB::table('inventories')->count();

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $armed = true;
            $interleaved = false;

            try {
                $manager->post($actor, $context, $receipt->id);
                $this->fail('A late GRN line mutation must block inventory posting.');
            } catch (ValidationException $exception) {
                $this->assertTrue($interleaved, 'Line changed after the actual ordered SELECT.');
                $this->assertArrayHasKey('lines', $exception->errors());
            }

            $this->assertDatabaseHas('enterprise_goods_receipts', [
                'id' => $receipt->id, 'status' => 'draft',
            ]);
            $this->assertDatabaseHas('enterprise_goods_receipt_lines', [
                'id' => $line->id, 'received_quantity' => '1.000',
            ]);
            $this->assertSame($auditBefore, DB::table('audit_logs')->count());
            $this->assertSame($stockBefore, DB::table('stock_movements')->count());
            $this->assertSame($inventoryBefore, DB::table('inventories')->count());
        }
    }

    public function test_ordered_not_received_kpi_counts_partial_posted_grns_without_multiplying_po_lines(): void
    {
        $this->enableProcurement();
        [$actor, $store, $context] = $this->scopedUser(
            $this->allPermissions(), 'P135-PARTIAL-REPORT',
        );
        $supplier = app(SupplierDirectory::class)->create($actor, $context, [
            'scope_type' => 'store',
            'code' => 'P135-PARTIAL-SUP',
            'name_en' => 'Partial delivery supplier',
        ]);
        $order = $this->approvedOrder($actor, $context, $supplier->id, 5, 1.250);
        $orderLine = $order->lines()->firstOrFail();

        // Report-specific SQL fixture: status and GRN rows are deterministic.
        // This tests aggregation only; it is not evidence of physical posting.
        DB::table('enterprise_purchase_orders')->where('id', $order->id)->update([
            'status' => 'issued',
            'issued_by' => $actor->id,
            'issued_at' => now(),
        ]);
        $warehouseId = DB::table('warehouses')->insertGetId([
            'store_id' => $store->id,
            'code' => 'P135-PARTIAL-WH',
            'name' => 'Partial Receiving',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $scope = $context->enterpriseScope;
        $addReceipt = function (string $number, string $status, string $received) use (
            $actor, $scope, $store, $order, $orderLine, $warehouseId
        ): void {
            $receiptId = DB::table('enterprise_goods_receipts')->insertGetId([
                'public_id' => (string) Str::uuid(),
                'receipt_number' => $number,
                'purchase_order_id' => $order->id,
                'source_order_number' => $order->order_number,
                'organization_id' => $scope->organizationId,
                'company_id' => $scope->companyId,
                'store_id' => $store->id,
                'supplier_id' => $order->supplier_id,
                'supplier_code' => $order->supplier_code,
                'supplier_name_en' => $order->supplier_name_en,
                'currency_code' => $order->currency_code,
                'status' => $status,
                'created_by' => $actor->id,
                'posted_by' => $status === 'posted' ? $actor->id : null,
                'posted_at' => $status === 'posted' ? now() : null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('enterprise_goods_receipt_lines')->insert([
                'goods_receipt_id' => $receiptId,
                'purchase_order_line_id' => $orderLine->id,
                'line_no' => 1,
                'item_code' => $orderLine->item_code,
                'description' => $orderLine->description,
                'ordered_quantity' => $orderLine->quantity,
                'received_quantity' => $received,
                'unit' => $orderLine->unit,
                'unit_price' => $orderLine->unit_price,
                'warehouse_id' => $warehouseId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        };
        $manager = app(ProcurementCompletionManager::class);
        $outstanding = static function () use ($manager, $actor, $context): int {
            $dashboard = $manager->dashboard($actor, $context);

            return (int) collect($dashboard['kpis'])
                ->firstWhere('key', 'ordered_not_received')['value'];
        };

        $this->assertSame(1, $outstanding());
        $addReceipt('P135-DRAFT-IGNORED', 'draft', '5.000');
        $this->assertSame(1, $outstanding());
        $addReceipt('P135-PARTIAL-2', 'posted', '2.000');
        $this->assertSame(1, $outstanding());
        $addReceipt('P135-PARTIAL-3', 'posted', '3.000');
        $this->assertSame(0, $outstanding());
        $this->assertSame(0, DB::table('stock_movements')->count());
    }

    public function test_completion_migration_is_reversible_without_leaving_parallel_authority(): void
    {
        $migration = require database_path(
            'migrations/2026_10_17_123500_complete_enterprise_procurement_module.php',
        );

        $this->assertTrue(Schema::hasTable('enterprise_procurement_rfqs'));
        $this->assertTrue(Schema::hasTable('enterprise_procurement_contracts'));
        $this->assertTrue(Schema::hasTable('enterprise_procurement_match_reviews'));
        $this->assertTrue(Schema::hasColumns('enterprise_purchase_orders', [
            'procurement_contract_id',
            'procurement_rfq_id',
            'awarded_quote_id',
        ]));

        $migration->down();

        $this->assertFalse(Schema::hasTable('enterprise_procurement_rfqs'));
        $this->assertFalse(Schema::hasTable('enterprise_procurement_contracts'));
        $this->assertFalse(Schema::hasTable('enterprise_procurement_match_reviews'));
        $this->assertFalse(Schema::hasColumn('enterprise_purchase_orders', 'procurement_contract_id'));
        $this->assertFalse(Schema::hasColumn('enterprise_suppliers', 'qualification_status'));

        $migration->up();

        $this->assertTrue(Schema::hasTable('enterprise_procurement_quote_documents'));
        $this->assertTrue(Schema::hasTable('enterprise_procurement_contract_documents'));
        $this->assertTrue(Schema::hasColumns('enterprise_suppliers', [
            'qualification_status',
            'blocked_reason',
            'blocked_at',
        ]));
    }

    public function test_procurement_completion_reloads_persisted_rbac_for_direct_reads_reports_and_kpis_in_both_locales(): void
    {
        $this->enableProcurement();
        $completion = app(ProcurementCompletionManager::class);
        $codes = ['procurement.purchase_requests.view', 'procurement.purchase_orders.view'];

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            [$actor, $store, $context] = $this->scopedUser($this->allPermissions(), 'PROC-RBAC-LIVE-'.strtoupper($locale));
            $this->assertFalse((bool) $actor->has_permission_overrides);

            // Real allowed operations in the same Retail store and module:
            // the empty collection and zero KPI are authorized, not hidden.
            $this->assertSame(0, $completion->paginateRfqs($actor, $context)->total());
            $this->assertArrayHasKey('rows', $completion->report($actor, $context, 'open_orders'));
            $initialDashboard = $completion->dashboard($actor, $context);
            $initialOrders = collect($initialDashboard['kpis'])->firstWhere('key', 'open_orders');
            $this->assertNotNull($initialOrders);
            $this->assertNotNull($initialOrders['value']);

            $auditBefore = DB::table('audit_logs')->count();
            foreach ($codes as $code) {
                $permissionId = Permission::query()->where('code', $code)->value('id');
                $this->assertNotNull($permissionId);
                DB::table('user_permission_overrides')->insert([
                    'user_id' => $actor->id,
                    'permission_id' => $permissionId,
                    'scope_key' => 'global',
                    'store_id' => null,
                    'effect' => 'deny',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            DB::table('users')->where('id', $actor->id)->update(['has_permission_overrides' => true]);

            $this->assertFalse((bool) $actor->has_permission_overrides);
            $this->assertTrue((bool) $actor->fresh()->has_permission_overrides);
            foreach ([
                'rfq_list' => fn () => $completion->paginateRfqs($actor, $context),
                'open_orders_report' => fn () => $completion->report($actor, $context, 'open_orders'),
            ] as $operation => $read) {
                try {
                    $read();
                    $this->fail("A persisted DENY must prevent {$operation} for a stale actor.");
                } catch (HttpException $exception) {
                    $this->assertSame(403, $exception->getStatusCode());
                }
            }

            // Supplier overview remains permitted, but a stale purchase-order
            // permission cannot disclose order/finance KPI or chart values.
            $dashboard = $completion->dashboard($actor, $context);
            $orders = collect($dashboard['kpis'])->firstWhere('key', 'open_orders');
            $this->assertNotNull($orders);
            $this->assertNull($orders['value']);
            $this->assertSame([], $dashboard['charts']['po_status']);
            $this->assertSame($auditBefore, DB::table('audit_logs')->count());

            DB::table('user_permission_overrides')->where('user_id', $actor->id)->delete();
            DB::table('users')->where('id', $actor->id)->update(['has_permission_overrides' => false]);

            // Existing same stale User object becomes authorized again only
            // when the persisted DENY is actually removed.
            $this->assertSame(0, $completion->paginateRfqs($actor, $context)->total());
            $this->assertArrayHasKey('rows', $completion->report($actor, $context, 'open_orders'));
            $restored = collect($completion->dashboard($actor, $context)['kpis'])->firstWhere('key', 'open_orders');
            $this->assertNotNull($restored['value']);
            $this->assertSame($auditBefore, DB::table('audit_logs')->count());
            $this->assertSame((int) $store->id, (int) $context->storeId);
        }
    }

    public function test_rfq_reads_deny_persisted_permission_revoked_during_sql_in_both_locales(): void
    {
        $this->enableProcurement();
        [$actor, , $context] = $this->scopedUser($this->allPermissions(), 'P135-RFQ-MIDREAD-DENY');
        $requests = app(PurchaseRequestManager::class);
        $request = $requests->create($actor, $context, [
            'currency_code' => 'KWD',
            'reason' => 'RFQ read revocation regression',
            'lines' => [[
                'item_code' => 'P135-RFQ-MIDREAD',
                'description' => 'RFQ supplier privacy scope',
                'quantity' => 1,
                'unit' => 'each',
                'estimated_unit_cost' => 1.250,
            ]],
        ]);
        $requests->submit($actor, $context, $request->id);
        $completion = app(ProcurementCompletionManager::class);
        $rfq = $completion->createRfq($actor, $context, $request->id, [
            'title' => 'RFQ midread permission revocation',
        ]);
        $permission = Permission::query()
            ->where('code', 'procurement.purchase_requests.view')
            ->firstOrFail();

        $armed = false;
        $injected = false;
        DB::listen(static function ($query) use ($actor, $permission, &$armed, &$injected): void {
            $sql = strtolower(ltrim((string) $query->sql));
            if (! $armed || $injected || ! str_starts_with($sql, 'select')
                || ! str_contains($sql, 'enterprise_procurement_rfqs')) {
                return;
            }

            // A legitimate scoped RFQ SELECT has completed, but the actor's
            // effective permission changes before service data is returned.
            $armed = false;
            $injected = true;
            DB::table('user_permission_overrides')->insert([
                'user_id' => $actor->id,
                'permission_id' => $permission->id,
                'scope_key' => 'global',
                'store_id' => null,
                'effect' => 'deny',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('users')->where('id', $actor->id)
                ->update(['has_permission_overrides' => true]);
        });

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            foreach (['list', 'detail'] as $surface) {
                $read = static fn () => $surface === 'list'
                    ? $completion->paginateRfqs($actor, $context)
                    : $completion->rfqDetail($actor, $context, (int) $rfq->id);

                $positive = $read();
                if ($surface === 'list') {
                    $this->assertSame(1, $positive->total());
                } else {
                    $this->assertSame((int) $rfq->id, (int) $positive['rfq']->id);
                }

                $auditBefore = DB::table('audit_logs')->count();
                $requestsBefore = DB::table('enterprise_purchase_requests')->count();
                $rfqsBefore = DB::table('enterprise_procurement_rfqs')->count();
                $injected = false;
                $armed = true;
                try {
                    $read();
                    $this->fail('Midquery persisted RFQ read DENY must reject the data response.');
                } catch (HttpException $exception) {
                    $this->assertSame(403, $exception->getStatusCode());
                } finally {
                    $armed = false;
                }

                $this->assertTrue($injected, 'Scoped RFQ SELECT must trigger the persisted DENY.');
                $this->assertFalse((bool) $actor->has_permission_overrides);
                $this->assertTrue((bool) $actor->fresh()->has_permission_overrides);
                try {
                    $read();
                    $this->fail('Persisted RFQ view DENY must also reject the next read.');
                } catch (HttpException $exception) {
                    $this->assertSame(403, $exception->getStatusCode());
                }
                $this->assertSame($auditBefore, DB::table('audit_logs')->count());
                $this->assertSame($requestsBefore, DB::table('enterprise_purchase_requests')->count());
                $this->assertSame($rfqsBefore, DB::table('enterprise_procurement_rfqs')->count());

                DB::table('user_permission_overrides')
                    ->where('user_id', $actor->id)
                    ->where('permission_id', $permission->id)
                    ->delete();
                DB::table('users')->where('id', $actor->id)
                    ->update(['has_permission_overrides' => false]);
                $this->assertFalse((bool) $actor->fresh()->has_permission_overrides);
                $this->assertNotNull($read());
                $this->assertSame($auditBefore, DB::table('audit_logs')->count());
            }
        }
    }

    public function test_contract_attachment_download_denies_midquery_persisted_view_revocation_in_ar_and_en(): void
    {
        Storage::fake('local');
        $this->enableProcurement();
        [$actor, , $context] = $this->scopedUser($this->allPermissions(), 'P135-CTR-PATH-REVOKE');
        $directory = app(SupplierDirectory::class);
        $completion = app(ProcurementCompletionManager::class);
        $permissionId = Permission::query()->where('code', 'procurement.purchase_orders.view')->firstOrFail()->id;
        $armed = false;
        $revoked = false;

        DB::listen(static function ($query) use ($actor, $permissionId, &$armed, &$revoked): void {
            $sql = strtolower(ltrim((string) $query->sql));
            if (! $armed || $revoked || ! str_starts_with($sql, 'select')
                || ! str_contains($sql, 'enterprise_procurement_contract_documents')
                || ! str_contains($sql, 'enterprise_procurement_contracts')
                || ! str_contains($sql, 'join')) {
                return;
            }

            $armed = false;
            $revoked = true;
            DB::table('user_permission_overrides')->insert([
                'user_id' => $actor->id,
                'permission_id' => $permissionId,
                'scope_key' => 'global',
                'store_id' => null,
                'effect' => 'deny',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('users')->where('id', $actor->id)
                ->update(['has_permission_overrides' => true]);
        });

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $supplier = $directory->create($actor, $context, [
                'scope_type' => 'store',
                'code' => 'P135-CTR-PATH-'.strtoupper($locale),
                'name_en' => 'Contract path revocation '.$locale,
            ]);
            $contract = $completion->createContract($actor, $context, [
                'supplier_id' => $supplier->id,
                'title' => 'Protected path '.$locale,
                'currency_code' => 'KWD',
                'starts_on' => now()->toDateString(),
                'ends_on' => now()->addDays(30)->toDateString(),
            ]);
            $document = $completion->addContractDocument(
                $actor,
                $context,
                $contract->id,
                ['title' => 'Protected attachment '.$locale],
                UploadedFile::fake()->create('contract.pdf', 4, 'application/pdf'),
            );
            $read = static fn () => $completion->contractDocument($actor, $context, $contract->id, $document->id);
            $this->assertSame((int) $document->id, (int) $read()->id);
            $this->assertTrue(Storage::disk('local')->exists($document->storage_path));
            $auditBefore = DB::table('audit_logs')->count();
            $documentCount = DB::table('enterprise_procurement_contract_documents')->count();

            $revoked = false;
            $armed = true;
            try {
                $read();
                $this->fail('A revoked contract viewer must not receive private attachment storage paths.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            } finally {
                $armed = false;
            }
            $this->assertTrue($revoked, 'Actual scoped contract attachment SELECT must trigger DENY.');
            $this->assertFalse((bool) $actor->has_permission_overrides);
            $this->assertTrue((bool) $actor->fresh()->has_permission_overrides);
            try {
                $read();
                $this->fail('Repeated reads must deny persisted contract view permission loss.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
            $this->assertSame($auditBefore, DB::table('audit_logs')->count());
            $this->assertSame($documentCount, DB::table('enterprise_procurement_contract_documents')->count());
            Storage::disk('local')->assertExists($document->storage_path);
            DB::table('user_permission_overrides')
                ->where('user_id', $actor->id)->where('permission_id', $permissionId)->delete();
            DB::table('users')->where('id', $actor->id)->update(['has_permission_overrides' => false]);
            $this->assertSame((int) $document->id, (int) $read()->id);
        }
    }

    public function test_quote_attachment_download_denies_midquery_persisted_view_revocation_in_ar_and_en(): void
    {
        Storage::fake('local');
        $this->enableProcurement();
        [$actor, , $context] = $this->scopedUser($this->allPermissions(), 'P135-QUOTE-PATH-REVOKE');
        $directory = app(SupplierDirectory::class);
        $requests = app(PurchaseRequestManager::class);
        $completion = app(ProcurementCompletionManager::class);
        $permissionId = Permission::query()->where('code', 'procurement.purchase_requests.view')->firstOrFail()->id;
        $armed = false;
        $revoked = false;

        DB::listen(static function ($query) use ($actor, $permissionId, &$armed, &$revoked): void {
            $sql = strtolower(ltrim((string) $query->sql));
            if (! $armed || $revoked || ! str_starts_with($sql, 'select')
                || ! str_contains($sql, 'enterprise_procurement_quote_documents')
                || ! str_contains($sql, 'enterprise_procurement_rfqs')
                || ! str_contains($sql, 'join')) {
                return;
            }

            $armed = false;
            $revoked = true;
            DB::table('user_permission_overrides')->insert([
                'user_id' => $actor->id,
                'permission_id' => $permissionId,
                'scope_key' => 'global',
                'store_id' => null,
                'effect' => 'deny',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('users')->where('id', $actor->id)
                ->update(['has_permission_overrides' => true]);
        });

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $supplier = $directory->create($actor, $context, [
                'scope_type' => 'store',
                'code' => 'P135-QUOTE-PATH-'.strtoupper($locale),
                'name_en' => 'Quote path supplier '.$locale,
            ]);
            $request = $requests->create($actor, $context, [
                'currency_code' => 'KWD',
                'reason' => 'Protected quote attachment '.$locale,
                'lines' => [[
                    'item_code' => 'QUOTE-PATH-SKU',
                    'description' => 'Quoted goods',
                    'quantity' => 1,
                    'unit' => 'case',
                    'estimated_unit_cost' => 5.000,
                ]],
            ]);
            $requests->submit($actor, $context, $request->id);
            [$checker, $checkerContext] = ProcurementSecondApprover::forSameStore($actor, $context);
            $requests->approve($checker, $checkerContext, $request->id);
            $rfq = $completion->createRfq($actor, $context, $request->id, [
                'title' => 'Protected quotation '.$locale,
            ]);
            $invitations = $completion->publishRfq($actor, $context, $rfq->id, [$supplier->id]);
            $lineId = (int) DB::table('enterprise_procurement_rfq_lines')
                ->where('rfq_id', $rfq->id)->value('id');
            $this->post(route('supplier.rfq.submit', ['token' => $invitations[0]['token']]), [
                'valid_until' => now()->addDays(14)->toDateString(),
                'attachment' => UploadedFile::fake()->create('quote.pdf', 4, 'application/pdf'),
                'lines' => [[
                    'rfq_line_id' => $lineId,
                    'unit_price' => 4.000,
                ]],
            ])->assertRedirect();
            $quoteId = (int) DB::table('enterprise_procurement_quotes')->where('rfq_id', $rfq->id)->value('id');
            $document = DB::table('enterprise_procurement_quote_documents')
                ->where('quote_id', $quoteId)->firstOrFail();
            $read = static fn () => $completion->quoteDocument($actor, $context, $rfq->id, $document->id);
            $this->assertSame((int) $document->id, (int) $read()->id);
            Storage::disk('local')->assertExists($document->storage_path);
            $auditBefore = DB::table('audit_logs')->count();
            $documentCount = DB::table('enterprise_procurement_quote_documents')->count();

            $revoked = false;
            $armed = true;
            try {
                $read();
                $this->fail('A revoked RFQ viewer must not receive private quote attachment storage paths.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            } finally {
                $armed = false;
            }
            $this->assertTrue($revoked, 'Actual scoped quote attachment SELECT must trigger DENY.');
            $this->assertFalse((bool) $actor->has_permission_overrides);
            $this->assertTrue((bool) $actor->fresh()->has_permission_overrides);
            try {
                $read();
                $this->fail('Repeated reads must deny persisted RFQ view permission loss.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
            $this->assertSame($auditBefore, DB::table('audit_logs')->count());
            $this->assertSame($documentCount, DB::table('enterprise_procurement_quote_documents')->count());
            Storage::disk('local')->assertExists($document->storage_path);
            DB::table('user_permission_overrides')
                ->where('user_id', $actor->id)->where('permission_id', $permissionId)->delete();
            DB::table('users')->where('id', $actor->id)->update(['has_permission_overrides' => false]);
            $this->assertSame((int) $document->id, (int) $read()->id);
        }
    }

    public function test_dashboard_denies_supplier_view_revoked_during_final_exception_query_in_ar_and_en(): void
    {
        $this->enableProcurement();
        [$actor, , $context] = $this->scopedUser($this->allPermissions(), 'P135-DASH-SUP-REVOKE');
        $supplier = app(SupplierDirectory::class)->create($actor, $context, [
            'scope_type' => 'store',
            'code' => 'P135-DASH-SUP-REVOKE',
            'name_en' => 'Supplier exception security fixture',
        ]);
        DB::table('enterprise_suppliers')->where('id', $supplier->id)->update(['status' => 'on_hold']);

        $manager = app(ProcurementCompletionManager::class);
        $permissionId = Permission::query()
            ->where('code', 'procurement.suppliers.view')->firstOrFail()->id;
        $armed = false;
        $injected = false;

        // Inject a persisted revoke AFTER the final supplier exception COUNT
        // SELECT has executed, not during the initial permission preflight.
        DB::listen(static function ($query) use ($actor, $permissionId, &$armed, &$injected): void {
            $sql = strtolower(ltrim((string) $query->sql));
            if (! $armed || $injected || ! str_starts_with($sql, 'select')
                || ! str_contains($sql, 'enterprise_suppliers')
                || ! str_contains($sql, 'count(')) {
                return;
            }

            $injected = true;
            $armed = false;
            DB::table('user_permission_overrides')->insert([
                'user_id' => $actor->id,
                'permission_id' => $permissionId,
                'scope_key' => 'global',
                'store_id' => null,
                'effect' => 'deny',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('users')->where('id', $actor->id)
                ->update(['has_permission_overrides' => true]);
        });

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $visible = $manager->dashboard($actor, $context);
            $this->assertSame(1, collect($visible['exceptions'])->firstWhere('key', 'blocked_suppliers')['count']);
            $auditBefore = DB::table('audit_logs')->count();
            $injected = false;
            $armed = true;

            try {
                $manager->dashboard($actor, $context);
                $this->fail('Revoking supplier VIEW during exception SQL must abort the in-flight dashboard.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            } finally {
                $armed = false;
            }

            $this->assertTrue($injected, 'Real supplier exception COUNT SQL must trigger persisted DENY.');
            $this->assertFalse((bool) $actor->has_permission_overrides);
            $this->assertTrue((bool) $actor->fresh()->has_permission_overrides);

            // Unlike invoice VIEW, supplier VIEW is the required baseScope
            // for the entire procurement dashboard. Repeated requests must
            // fail closed, not reveal even otherwise granted PO indicators.
            try {
                $manager->dashboard($actor, $context);
                $this->fail('Persisted supplier VIEW DENY must reject repeated dashboard access.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
            $this->assertSame($auditBefore, DB::table('audit_logs')->count());
            $this->assertSame('on_hold', DB::table('enterprise_suppliers')
                ->where('id', $supplier->id)->value('status'));

            DB::table('user_permission_overrides')
                ->where('user_id', $actor->id)->where('permission_id', $permissionId)->delete();
            DB::table('users')->where('id', $actor->id)->update(['has_permission_overrides' => false]);
            $this->assertSame(1, collect($manager->dashboard($actor, $context)['exceptions'])
                ->firstWhere('key', 'blocked_suppliers')['count']);
            $this->assertSame($auditBefore, DB::table('audit_logs')->count());
        }
    }

    public function test_dashboard_denies_invoice_permission_revoked_mid_kpi_query_in_ar_and_en(): void
    {
        $this->enableProcurement();
        [$actor, , $context] = $this->scopedUser($this->allPermissions(), 'P135-DASHBOARD-MID-DENY');
        $supplier = app(SupplierDirectory::class)->create($actor, $context, [
            'scope_type' => 'store',
            'code' => 'P135-DASHBOARD-MID-SUP',
            'name_en' => 'Dashboard source supplier',
        ]);
        $order = $this->approvedOrder($actor, $context, $supplier->id, 2, 1.250);
        $this->assertNotNull($order->id);
        $manager = app(ProcurementCompletionManager::class);
        $permissionId = Permission::query()
            ->where('code', 'procurement.purchase_invoices.view')->firstOrFail()->id;

        $armed = false;
        $injected = false;
        DB::listen(static function ($query) use ($actor, $permissionId, &$armed, &$injected): void {
            $sql = strtolower(ltrim((string) $query->sql));
            if (! $armed || $injected || ! str_starts_with($sql, 'select')
                || ! str_contains($sql, 'enterprise_purchase_invoices')) {
                return;
            }

            $injected = true;
            $armed = false;
            DB::table('user_permission_overrides')->insert([
                'user_id' => $actor->id,
                'permission_id' => $permissionId,
                'scope_key' => 'global',
                'store_id' => null,
                'effect' => 'deny',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('users')->where('id', $actor->id)
                ->update(['has_permission_overrides' => true]);
        });

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $positive = $manager->dashboard($actor, $context);
            $this->assertNotNull(collect($positive['kpis'])->firstWhere('key', 'open_orders')['value']);
            $this->assertArrayHasKey('spend_trend', $positive['charts']);
            $auditBefore = DB::table('audit_logs')->count();
            $ordersBefore = DB::table('enterprise_purchase_orders')->count();
            $injected = false;
            $armed = true;

            try {
                $manager->dashboard($actor, $context);
                $this->fail('An invoice VIEW revoked during KPI SQL must deny all hydrated financial metrics.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            } finally {
                $armed = false;
            }

            $this->assertTrue($injected, 'Financial KPI SQL must trigger the persisted DENY.');
            $this->assertFalse((bool) $actor->has_permission_overrides);
            $this->assertTrue((bool) $actor->fresh()->has_permission_overrides);
            // The dashboard is permission-aware: a subsequent request may still
            // show independently authorized KPIs, but must never hydrate invoice
            // metrics or charts after the persisted invoice VIEW DENY.
            $redacted = $manager->dashboard($actor, $context);
            $this->assertNotNull(collect($redacted['kpis'])->firstWhere('key', 'open_orders')['value']);
            $this->assertNull(collect($redacted['kpis'])->firstWhere('key', 'unmatched_invoices')['value']);
            $this->assertSame([], $redacted['charts']['spend_trend']);
            $this->assertSame([], $redacted['charts']['spend_by_supplier']);
            $this->assertSame([], $redacted['charts']['spend_by_category']);

            $this->assertSame($auditBefore, DB::table('audit_logs')->count());
            $this->assertSame($ordersBefore, DB::table('enterprise_purchase_orders')->count());
            DB::table('user_permission_overrides')
                ->where('user_id', $actor->id)->where('permission_id', $permissionId)->delete();
            DB::table('users')->where('id', $actor->id)
                ->update(['has_permission_overrides' => false]);
            $this->assertNotNull($manager->dashboard($actor, $context)['kpis']);
            $this->assertSame($auditBefore, DB::table('audit_logs')->count());
        }
    }

    public function test_open_orders_report_denies_entry_or_document_view_revoked_after_sql_in_ar_and_en(): void
    {
        $this->enableProcurement();
        [$actor, , $context] = $this->scopedUser($this->allPermissions(), 'P135-REPORT-MID-DENY');
        $supplier = app(SupplierDirectory::class)->create($actor, $context, [
            'scope_type' => 'store',
            'code' => 'P135-REPORT-MID-SUP',
            'name_en' => 'Report source supplier',
        ]);
        $order = $this->approvedOrder($actor, $context, $supplier->id, 2, 1.250);
        $manager = app(ProcurementCompletionManager::class);
        $permissionIds = [];
        foreach (['procurement.supplier_statements.view', 'procurement.purchase_orders.view'] as $code) {
            $permissionIds[$code] = Permission::query()->where('code', $code)->firstOrFail()->id;
        }
        $armed = false;
        $injected = false;
        $currentPermissionId = null;

        DB::listen(static function ($query) use ($actor, &$armed, &$injected, &$currentPermissionId): void {
            $sql = strtolower(ltrim((string) $query->sql));
            if (! $armed || $injected || $currentPermissionId === null
                || ! str_starts_with($sql, 'select')
                || ! str_contains($sql, 'enterprise_purchase_orders')
                || ! str_contains($sql, 'order_value')) {
                return;
            }

            $armed = false;
            $injected = true;
            DB::table('user_permission_overrides')->insert([
                'user_id' => $actor->id,
                'permission_id' => $currentPermissionId,
                'scope_key' => 'global',
                'store_id' => null,
                'effect' => 'deny',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('users')->where('id', $actor->id)
                ->update(['has_permission_overrides' => true]);
        });

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            foreach ($permissionIds as $permissionCode => $permissionId) {
                $read = static fn () => $manager->report($actor, $context, 'open_orders');
                $positive = $read();
                $this->assertCount(1, $positive['rows']);
                $this->assertSame($order->order_number, $positive['rows'][0]['order_number']);
                $auditBefore = DB::table('audit_logs')->count();
                $orderCount = DB::table('enterprise_purchase_orders')->count();
                $currentPermissionId = $permissionId;
                $injected = false;
                $armed = true;

                try {
                    $read();
                    $this->fail('A permission revoked midreport must not expose supplier and PO monetary details: '.$permissionCode);
                } catch (HttpException $exception) {
                    $this->assertSame(403, $exception->getStatusCode());
                } finally {
                    $armed = false;
                }

                $this->assertTrue($injected, 'The actual priced open-orders report SELECT must trigger DENY.');
                $this->assertFalse((bool) $actor->has_permission_overrides);
                $this->assertTrue((bool) $actor->fresh()->has_permission_overrides);
                try {
                    $read();
                    $this->fail('Repeat reporting under a persisted DENY must remain forbidden.');
                } catch (HttpException $exception) {
                    $this->assertSame(403, $exception->getStatusCode());
                }
                $this->assertSame($auditBefore, DB::table('audit_logs')->count());
                $this->assertSame($orderCount, DB::table('enterprise_purchase_orders')->count());

                DB::table('user_permission_overrides')
                    ->where('user_id', $actor->id)
                    ->where('permission_id', $permissionId)
                    ->delete();
                DB::table('users')->where('id', $actor->id)
                    ->update(['has_permission_overrides' => false]);
                $this->assertCount(1, $read()['rows']);
                $this->assertSame($auditBefore, DB::table('audit_logs')->count());
            }
        }
    }

    public function test_direct_erp_option_reads_and_private_contract_detail_deny_midquery_view_revocation_in_ar_and_en(): void
    {
        Storage::fake('local');
        $this->enableProcurement();
        [$actor, , $context] = $this->scopedUser($this->allPermissions(), 'P135-OPTION-READ-LIVE-RBAC');
        $completion = app(ProcurementCompletionManager::class);
        $directory = app(SupplierDirectory::class);
        $requests = app(PurchaseRequestManager::class);
        $permissionIds = [
            'procurement.purchase_requests.view' => Permission::query()
                ->where('code', 'procurement.purchase_requests.view')->firstOrFail()->id,
            'procurement.purchase_orders.view' => Permission::query()
                ->where('code', 'procurement.purchase_orders.view')->firstOrFail()->id,
        ];
        $armed = false;
        $revoked = false;
        $target = '';
        $permissionId = 0;

        // One listener for the entire AR/EN matrix. The DENY is injected
        // after the actual scoped SQL returns, not at the preflight check.
        // It simulates ordering, NOT two independent MySQL sessions.
        DB::listen(static function ($query) use ($actor, &$armed, &$revoked, &$target, &$permissionId): void {
            $sql = strtolower(ltrim((string) $query->sql));
            if (! $armed || $revoked || ! str_starts_with($sql, 'select')) {
                return;
            }

            $isTarget = match ($target) {
                'request_options' => str_contains($sql, 'enterprise_purchase_requests')
                    && str_contains($sql, 'enterprise_procurement_rfqs')
                    && str_contains($sql, 'join'),
                'contract_options' => str_contains($sql, 'enterprise_procurement_contracts')
                    && str_contains($sql, 'enterprise_suppliers')
                    && str_contains($sql, 'join'),
                'contract_detail' => str_contains($sql, 'enterprise_procurement_contract_documents')
                    && str_contains($sql, 'enterprise_procurement_contracts')
                    && str_contains($sql, 'join'),
                default => false,
            };
            if (! $isTarget) {
                return;
            }

            $revoked = true;
            $armed = false;
            DB::table('user_permission_overrides')->insert([
                'user_id' => $actor->id,
                'permission_id' => $permissionId,
                'scope_key' => 'global',
                'store_id' => null,
                'effect' => 'deny',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('users')->where('id', $actor->id)
                ->update(['has_permission_overrides' => true]);
        });

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $supplier = $directory->create($actor, $context, [
                'scope_type' => 'store',
                'code' => 'P135-OPTIONS-'.strtoupper($locale),
                'name_en' => 'Scoped option supplier '.$locale,
            ]);
            $request = $requests->create($actor, $context, [
                'currency_code' => 'KWD',
                'reason' => 'Scope option request '.$locale,
                'lines' => [[
                    'item_code' => 'OPTION-'.strtoupper($locale),
                    'description' => 'RFQ option input',
                    'quantity' => 1,
                    'unit' => 'each',
                    'estimated_unit_cost' => 1.250,
                ]],
            ]);
            $requests->submit($actor, $context, $request->id);
            $contract = $completion->createContract($actor, $context, [
                'supplier_id' => $supplier->id,
                'title' => 'Protected option contract '.$locale,
                'currency_code' => 'KWD',
                'starts_on' => now()->toDateString(),
                'ends_on' => now()->addDays(30)->toDateString(),
            ]);
            $document = $completion->addContractDocument(
                $actor, $context, $contract->id, ['title' => 'Private option document '.$locale],
                UploadedFile::fake()->create('private-option.pdf', 4, 'application/pdf'),
            );
            [$checker, $checkerContext] = ProcurementSecondApprover::forSameStore($actor, $context);
            $completion->activateContract($checker, $checkerContext, $contract->id);
            $this->assertSame('active', DB::table('enterprise_procurement_contracts')
                ->where('id', $contract->id)->value('status'));

            foreach ([
                'request_options' => [
                    'permission' => 'procurement.purchase_requests.view',
                    'read' => static fn () => $completion->rfqRequestOptions($actor, $context),
                    'expected_id' => $request->id,
                ],
                'contract_options' => [
                    'permission' => 'procurement.purchase_orders.view',
                    'read' => static fn () => $completion->activeContractOptions($actor, $context),
                    'expected_id' => $contract->id,
                ],
                'contract_detail' => [
                    'permission' => 'procurement.purchase_orders.view',
                    'read' => static fn () => $completion->contractDetail($actor, $context, $contract->id),
                    'expected_id' => $contract->id,
                ],
            ] as $name => $case) {
                $target = $name;
                $read = $case['read'];
                $visible = $read();
                if ($name === 'contract_detail') {
                    $this->assertSame((int) $case['expected_id'], (int) $visible['contract']->id);
                    $this->assertSame($document->storage_path, $visible['documents'][0]->storage_path);
                } else {
                    $this->assertContains((int) $case['expected_id'], array_map(
                        static fn ($record): int => (int) $record->id, $visible,
                    ));
                }

                $auditBefore = DB::table('audit_logs')->count();
                $documentsBefore = DB::table('enterprise_procurement_contract_documents')->count();
                $requestsBefore = DB::table('enterprise_purchase_requests')->count();
                $permissionId = (int) $permissionIds[$case['permission']];
                $revoked = false;
                $armed = true;

                try {
                    $read();
                    $this->fail('A persisted VIEW DENY during scoped SQL must block '.$name.' in '.$locale);
                } catch (HttpException $exception) {
                    $this->assertSame(403, $exception->getStatusCode());
                } finally {
                    $armed = false;
                }

                $this->assertTrue($revoked, 'Actual scoped '.$name.' SELECT must trigger the VIEW DENY.');
                $this->assertFalse((bool) $actor->has_permission_overrides);
                $this->assertTrue((bool) $actor->fresh()->has_permission_overrides);
                try {
                    $read();
                    $this->fail('Persisted VIEW DENY must also block repeated '.$name);
                } catch (HttpException $exception) {
                    $this->assertSame(403, $exception->getStatusCode());
                }

                $this->assertSame($auditBefore, DB::table('audit_logs')->count());
                $this->assertSame($documentsBefore, DB::table('enterprise_procurement_contract_documents')->count());
                $this->assertSame($requestsBefore, DB::table('enterprise_purchase_requests')->count());
                Storage::disk('local')->assertExists($document->storage_path);
                DB::table('user_permission_overrides')
                    ->where('user_id', $actor->id)->where('permission_id', $permissionId)->delete();
                DB::table('users')->where('id', $actor->id)
                    ->update(['has_permission_overrides' => false]);
                $this->assertNotEmpty($read());
                $this->assertSame($auditBefore, DB::table('audit_logs')->count());
            }
        }
    }

    public function test_direct_procurement_options_deny_foreign_store_transfer_after_select_in_ar_and_en(): void
    {
        $this->enableProcurement();
        [$actor, $store, $context] = $this->scopedUser($this->allPermissions(), 'P135-OPTIONS-LIVE-OWNER');
        $foreignStore = $this->createRetailStore('P135-OPTIONS-FOREIGN-OWNER');
        $completion = app(ProcurementCompletionManager::class);
        $requests = app(PurchaseRequestManager::class);
        $directory = app(SupplierDirectory::class);

        $armed = false;
        $injected = false;
        $target = '';
        $targetId = 0;
        // Deterministic post-SELECT single-connection interleaving, not a
        // substitute for independent two-session MySQL / production UAT.
        DB::listen(static function ($query) use (
            $foreignStore, &$armed, &$injected, &$target, &$targetId
        ): void {
            $sql = strtolower(ltrim((string) $query->sql));
            if (! $armed || $injected || ! str_starts_with($sql, 'select')) {
                return;
            }
            $matched = match ($target) {
                'request' => str_contains($sql, 'enterprise_purchase_requests')
                    && str_contains($sql, 'enterprise_procurement_rfqs')
                    && str_contains($sql, 'order by'),
                'contract' => str_contains($sql, 'enterprise_procurement_contracts')
                    && str_contains($sql, 'enterprise_suppliers')
                    && str_contains($sql, 'order by'),
                default => false,
            };
            if (! $matched) {
                return;
            }
            $armed = false;
            $injected = true;
            DB::table($target === 'request'
                ? 'enterprise_purchase_requests'
                : 'enterprise_procurement_contracts')
                ->where('id', $targetId)
                ->update(['store_id' => $foreignStore->id]);
        });

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $request = $requests->create($actor, $context, [
                'currency_code' => 'KWD',
                'reason' => 'Protected request option '.$locale,
                'lines' => [[
                    'item_code' => 'OPTIONS-OWNER-'.strtoupper($locale),
                    'description' => 'Scoped request option',
                    'quantity' => 1,
                    'unit' => 'each',
                    'estimated_unit_cost' => 1.250,
                ]],
            ]);
            $requests->submit($actor, $context, $request->id);
            $supplier = $directory->create($actor, $context, [
                'scope_type' => 'store',
                'code' => 'P135-OPT-OWNER-'.strtoupper($locale),
                'name_en' => 'Scoped supplier '.$locale,
            ]);
            $contract = $completion->createContract($actor, $context, [
                'supplier_id' => $supplier->id,
                'title' => 'Scoped agreement '.$locale,
                'currency_code' => 'KWD',
                'starts_on' => now()->toDateString(),
                'ends_on' => now()->addDays(30)->toDateString(),
            ]);
            [$checker, $checkerContext] = ProcurementSecondApprover::forSameStore($actor, $context);
            $completion->activateContract($checker, $checkerContext, $contract->id);

            foreach ([
                'request' => [
                    'table' => 'enterprise_purchase_requests',
                    'id' => (int) $request->id,
                    'read' => static fn (): array => $completion->rfqRequestOptions($actor, $context),
                ],
                'contract' => [
                    'table' => 'enterprise_procurement_contracts',
                    'id' => (int) $contract->id,
                    'read' => static fn (): array => $completion->activeContractOptions($actor, $context),
                ],
            ] as $name => $case) {
                $target = $name;
                $targetId = $case['id'];
                $read = $case['read'];
                $ids = static fn (): array => array_map(
                    static fn ($row): int => (int) $row->id, $read(),
                );
                $this->assertContains($targetId, $ids());
                $auditBefore = DB::table('audit_logs')->count();
                $requestsBefore = DB::table('enterprise_purchase_requests')->count();
                $contractsBefore = DB::table('enterprise_procurement_contracts')->count();
                $injected = false;
                $armed = true;
                try {
                    $read();
                    $this->fail('Post-SELECT '.$name.' transfer must deny stale results in '.$locale);
                } catch (HttpException $exception) {
                    $this->assertSame(404, $exception->getStatusCode());
                } finally {
                    $armed = false;
                }

                $this->assertTrue($injected, 'Actual '.$name.' option SELECT did not trigger transfer.');
                $this->assertNotContains($targetId, $ids());
                $this->assertSame($auditBefore, DB::table('audit_logs')->count());
                $this->assertSame($requestsBefore, DB::table('enterprise_purchase_requests')->count());
                $this->assertSame($contractsBefore, DB::table('enterprise_procurement_contracts')->count());

                DB::table($case['table'])->where('id', $targetId)->update(['store_id' => $store->id]);
                $this->assertContains($targetId, $ids());
                $this->assertSame($auditBefore, DB::table('audit_logs')->count());
            }
        }
    }

    public function test_rfq_request_options_reject_late_eligibility_or_display_changes_in_ar_and_en(): void
    {
        $this->enableProcurement();
        [$actor, , $context] = $this->scopedUser($this->allPermissions(), 'P135-RFQ-OPTION-SNAPSHOT');
        $completion = app(ProcurementCompletionManager::class);
        $requests = app(PurchaseRequestManager::class);

        $armed = false;
        $injected = false;
        $requestId = 0;
        $column = '';
        $replacement = null;
        // Only an actual scoped joined option SELECT can trigger the
        // post-read mutation. This is deterministic same-connection ordering,
        // not independent two-connection MySQL race certification.
        DB::listen(static function ($query) use (
            &$armed, &$injected, &$requestId, &$column, &$replacement
        ): void {
            $sql = strtolower(ltrim((string) $query->sql));
            if (! $armed || $injected || ! str_starts_with($sql, 'select')
                || ! str_contains($sql, 'enterprise_purchase_requests')
                || ! str_contains($sql, 'enterprise_procurement_rfqs')
                || ! str_contains($sql, 'order by')) {
                return;
            }

            $armed = false;
            $injected = true;
            DB::table('enterprise_purchase_requests')->where('id', $requestId)
                ->update([$column => $replacement]);
        });

        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $request = $requests->create($actor, $context, [
                'currency_code' => 'KWD',
                'reason' => 'RFQ option snapshot '.$locale,
                'lines' => [[
                    'item_code' => 'OPTION-SNAPSHOT-'.strtoupper($locale),
                    'description' => 'Source request eligibility',
                    'quantity' => 1,
                    'unit' => 'each',
                    'estimated_unit_cost' => 1.250,
                ]],
            ]);
            $requests->submit($actor, $context, $request->id);
            $requestId = (int) $request->id;
            $read = static fn (): array => $completion->rfqRequestOptions($actor, $context);
            $this->assertContains($requestId, array_map(
                static fn ($row): int => (int) $row->id, $read(),
            ));

            foreach ([
                'status' => 'draft',
                'currency_code' => 'USD',
                'request_number' => 'CHANGED-'.strtoupper($locale),
                'needed_by' => now()->addDays(4)->toDateString(),
            ] as $field => $changedValue) {
                $previousValue = DB::table('enterprise_purchase_requests')
                    ->where('id', $requestId)->value($field);
                $auditBefore = DB::table('audit_logs')->count();
                $column = $field;
                $replacement = $changedValue;
                $injected = false;
                $armed = true;

                try {
                    $read();
                    $this->fail('Stale RFQ option '.$field.' must be denied in '.$locale);
                } catch (HttpException $exception) {
                    $this->assertSame(404, $exception->getStatusCode());
                } finally {
                    $armed = false;
                }

                $this->assertTrue($injected, 'Original RFQ option SQL did not trigger the change.');
                $this->assertSame($auditBefore, DB::table('audit_logs')->count());
                DB::table('enterprise_purchase_requests')
                    ->where('id', $requestId)->update([$field => $previousValue]);
                $this->assertContains($requestId, array_map(
                    static fn ($row): int => (int) $row->id, $read(),
                ));
            }
        }
    }

    private function enableProcurement(): void
    {
        $lifecycle = app(ModuleLifecycleManager::class);
        $lifecycle->transition('procurement', ModuleState::ENABLING);
        $lifecycle->transition('procurement', ModuleState::ENABLED);
    }

    private function enableBi(Store $store): void
    {
        app(ModuleRegistry::class)->syncManifest('enterprise_bi');

        $lifecycle = app(ModuleLifecycleManager::class);
        $lifecycle->transition('enterprise_bi', ModuleState::ENABLING);
        $lifecycle->transition('enterprise_bi', ModuleState::ENABLED);

        app(ModuleEntitlementManager::class)->set(
            'enterprise_bi',
            new EntitlementScope(EntitlementScope::STORE, $store->id),
            true,
            ['reports.read', 'reports.export'],
        );
    }

    private function approvedOrder(
        User $actor,
        ResolvedTenantContext $context,
        int $supplierId,
        float $quantity,
        float $unitPrice,
    ) {
        $requests = app(PurchaseRequestManager::class);
        $request = $requests->create($actor, $context, [
            'supplier_id' => $supplierId,
            'currency_code' => 'KWD',
            'needed_by' => now()->addDays(5)->toDateString(),
            'reason' => 'Completion test source',
            'lines' => [[
                'item_code' => 'CMP-'.substr(md5((string) microtime(true)), 0, 8),
                'description' => 'Completion item',
                'quantity' => $quantity,
                'unit' => 'each',
                'estimated_unit_cost' => $unitPrice,
            ]],
        ]);
        $requests->submit($actor, $context, $request->id);
        [$checker, $checkerContext] = ProcurementSecondApprover::forSameStore($actor, $context);
        $requests->approve($checker, $checkerContext, $request->id);

        return app(PurchaseOrderManager::class)->createFromApprovedRequest($actor, $context, $request->id);
    }

    /** @return list<string> */
    private function allPermissions(): array
    {
        return [
            'procurement.suppliers.view',
            'procurement.suppliers.manage',
            'procurement.purchase_requests.view',
            'procurement.purchase_requests.manage',
            'procurement.purchase_requests.approve',
            'procurement.purchase_orders.view',
            'procurement.purchase_orders.manage',
            'procurement.purchase_orders.issue',
            'procurement.goods_receipts.view',
            'procurement.goods_receipts.manage',
            'procurement.goods_receipts.post',
            'procurement.purchase_invoices.view',
            'procurement.purchase_invoices.manage',
            'procurement.purchase_invoices.handoff',
            'procurement.purchase_returns.view',
            'procurement.purchase_returns.manage',
            'procurement.purchase_returns.post',
            'procurement.supplier_statements.view',
            'reports.view',
            'reports.export',
        ];
    }

    /**
     * @param  list<string>  $permissions
     * @return array{User,Store,ResolvedTenantContext}
     */
    private function scopedUser(array $permissions, string $storeCode): array
    {
        $role = Role::query()->create([
            'code' => 'ROLE_'.str_replace('-', '_', $storeCode),
            'name' => $storeCode,
            'scope' => 'store',
            'is_active' => true,
            'is_system' => false,
        ]);

        foreach ($permissions as $permissionCode) {
            $permission = Permission::query()->firstOrCreate(
                ['code' => $permissionCode],
                ['name' => $permissionCode],
            );
            $role->permissions()->syncWithoutDetaching([$permission->id]);
        }

        $user = User::factory()->create(['is_active' => true]);
        $store = $this->createRetailStore($storeCode);

        DB::table('user_store_roles')->insert([
            'user_id' => $user->id,
            'store_id' => $store->id,
            'role_id' => $role->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [
            $user,
            $store,
            app(TenantContextResolver::class)->retail($user, $store->id),
        ];
    }

    private function createRetailStore(string $code): Store
    {
        $typeId = (int) DB::table('store_types')->where('code', 'B2C')->value('id');
        if ($typeId < 1) {
            $typeId = (int) DB::table('store_types')->insertGetId([
                'code' => 'B2C',
                'name' => 'Retail',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $store = Store::query()->create([
            'store_type_id' => $typeId,
            'code' => $code,
            'name' => $code,
            'is_active' => true,
        ]);
        app(OrganizationHierarchyService::class)->ensureDefaultScopeForStore($store);

        return $store;
    }
}
