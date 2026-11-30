<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Arkan\ArkanIntegrationSettings;
use App\Services\Arkan\ArkanSourceFactory;
use App\Services\Arkan\ArkanSyncScheduleService;
use App\Services\Arkan\ArkanSyncCoordinator;
use App\Services\AuditLogger;
use Carbon\CarbonImmutable;
use App\Support\AdminNavigation;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Throwable;

final class ArkanIntegrationController extends Controller
{
    public function __construct(
        private readonly ArkanIntegrationSettings $settings,
        private readonly ArkanSourceFactory $sources,
        private readonly AdminNavigation $navigation,
        private readonly AuditLogger $audit,
        private readonly ArkanSyncCoordinator $coordinator,
        private readonly ArkanSyncScheduleService $schedules,
    ) {}

    public function index(Request $request): View
    {
        $user = $this->authorizeSuperAdmin($request);
        App::setLocale(in_array($user->locale, ['ar', 'en'], true) ? $user->locale : 'ar');
        $activeTab = in_array($request->query('tab'), ['schedules', 'reports'], true)
            ? $request->query('tab') : 'connection';

        $schedulesQuery = DB::table('arkan_sync_schedules')
            ->join('stores', 'stores.id', '=', 'arkan_sync_schedules.store_id')
            ->select('arkan_sync_schedules.*', 'stores.name as store_name');
        $selectedSchedule = $request->integer('edit') > 0
            ? (clone $schedulesQuery)->where('arkan_sync_schedules.id', $request->integer('edit'))->first()
            : null;
        $schedules = $schedulesQuery
            ->orderBy('environment')->orderBy('domain')->orderBy('store_name')
            ->paginate(12, ['*'], 'schedule_page')->withQueryString();

        $runQuery = DB::table('arkan_sync_runs')
            ->leftJoin('stores', 'stores.id', '=', 'arkan_sync_runs.store_id')
            ->select('arkan_sync_runs.*', 'stores.name as store_name');
        $filters = $request->validate([
            'report_environment' => ['nullable', 'in:local,production'],
            'report_store' => ['nullable', 'integer', 'min:1'],
            'report_domain' => ['nullable', Rule::in(ArkanSyncScheduleService::DOMAINS)],
            'report_status' => ['nullable', 'in:running,completed,failed'],
            'report_from' => ['nullable', 'date_format:Y-m-d'],
            'report_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:report_from'],
        ]);
        if (! empty($filters['report_environment'])) {
            $runQuery->where('arkan_sync_runs.environment', $filters['report_environment']);
        }
        if (! empty($filters['report_store'])) {
            $runQuery->where('arkan_sync_runs.store_id', (int) $filters['report_store']);
        }
        if (! empty($filters['report_domain'])) {
            $runQuery->where('arkan_sync_runs.domain', $filters['report_domain']);
        }
        if (! empty($filters['report_status'])) {
            $runQuery->where('arkan_sync_runs.status', $filters['report_status']);
        }
        if (! empty($filters['report_from'])) {
            $runQuery->where('arkan_sync_runs.created_at', '>=',
                CarbonImmutable::parse($filters['report_from'].' 00:00:00', 'Asia/Kuwait')->utc());
        }
        if (! empty($filters['report_to'])) {
            $runQuery->where('arkan_sync_runs.created_at', '<=',
                CarbonImmutable::parse($filters['report_to'].' 23:59:59', 'Asia/Kuwait')->utc());
        }

        $reportCounts = (clone $runQuery)->select('arkan_sync_runs.status')
            ->selectRaw('COUNT(*) as run_count')->groupBy('arkan_sync_runs.status')
            ->pluck('run_count', 'status');
        $reportRuns = $runQuery->orderByDesc('arkan_sync_runs.created_at')
            ->paginate(15, ['*'], 'runs_page')->withQueryString();

        return view('admin.arkan-integration', [
            'activeTab' => $activeTab,
            'scheduleOptions' => ArkanSyncScheduleService::INTERVALS,
            'schedules' => $schedules,
            'selectedSchedule' => $selectedSchedule,
            'reportCounts' => $reportCounts,
            'reportRuns' => $reportRuns,
            'user' => $user,
            'navGroups' => $this->navigation->groupsFor($user),
            'navContext' => 'administration_hub',
            'state' => $this->settings->snapshot(is_string($request->query('environment'))
                ? $request->query('environment')
                : null),
            'b2bStores' => DB::table('stores')
                ->join('store_types', 'store_types.id', '=', 'stores.store_type_id')
                ->where('store_types.code', 'B2B')
                ->select(['stores.id', 'stores.name'])->orderBy('stores.name')->get(),
            'catalogs' => DB::table('catalogs')->where('channel', 'b2b')
                ->where('is_migration_quarantine', false)->where('is_active', true)
                ->orderBy('name')->get(['id', 'store_id', 'name']),
            'units' => DB::table('units')->orderBy('name')->get(['id', 'name']),
            'latestRuns' => DB::table('arkan_sync_runs')->orderByDesc('created_at')
                ->limit(12)->get(),
            'representativeRows' => DB::table('arkan_sales_representatives')
                ->orderBy('name')->limit(20)->get(['name', 'code', 'is_active_at_import']),
            'assignmentRows' => DB::table('arkan_rep_assignment_events as history')
                ->join('b2b_customers', 'b2b_customers.id', '=', 'history.b2b_customer_id')
                ->leftJoin('arkan_sales_representatives as representatives',
                    'representatives.id', '=', 'history.representative_id')
                ->orderByDesc('history.id')->limit(20)->get([
                    'b2b_customers.name as customer_name',
                    'representatives.name as representative_name',
                    'history.sequence',
                    'history.observed_at',
                ]),

        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $user = $this->authorizeSuperAdmin($request);
        $input = $request->validate([
            'environment' => ['required', 'in:local,production'],
            'mode' => ['required', 'in:direct_sql,connector_api'],
            'host' => ['nullable', 'string', 'max:160', 'regex:/^[A-Za-z0-9._\\\\-]+$/'],
            'port' => ['required', 'integer', 'between:1,65535'],
            'database' => ['nullable', 'string', 'max:128', 'regex:/^[A-Za-z0-9_-]+$/'],
            'username' => ['nullable', 'string', 'max:128'],
            'password' => ['nullable', 'string', 'max:500'],
            'endpoint' => ['nullable', 'string', 'url', 'max:500'],
            'token' => ['nullable', 'string', 'max:500'],
            'enabled' => ['sometimes', 'boolean'],
            'customers_enabled' => ['sometimes', 'boolean'],
            'products_enabled' => ['sometimes', 'boolean'],
            'representatives_enabled' => ['sometimes', 'boolean'],
            'assignments_enabled' => ['sometimes', 'boolean'],
            'price_authority_enabled' => ['sometimes', 'boolean'],
            'stock_authority_enabled' => ['sometimes', 'boolean'],
            'stock_allocation_percent' => ['sometimes', 'integer', 'between:0,100'],
        ]);

        $before = $this->settings->snapshot();
        // Settings may be preconfigured, but live reads/apply remain separately trial-gated.
        foreach (['enabled', 'customers_enabled', 'products_enabled',
            'representatives_enabled', 'assignments_enabled',
            'price_authority_enabled', 'stock_authority_enabled'] as $toggle) {
            $input[$toggle] = $request->boolean($toggle);
        }
        $this->settings->save($input);
        $after = $this->settings->snapshot();

        $this->audit->record('arkan.connection.settings.updated', $user, null, $before, $after, $request);

        return redirect()->route('admin.arkan-integration.index')
            ->with('arkan_status', __('arkan_integration.saved'));
    }

    public function saveSchedule(Request $request): RedirectResponse
    {
        $user = $this->authorizeSuperAdmin($request);
        $input = $request->validate([
            'environment' => ['required', 'in:local,production'],
            'domain' => ['required', Rule::in(ArkanSyncScheduleService::DOMAINS)],
            'store_id' => ['required', 'integer', 'min:1'],
            'catalog_id' => ['nullable', 'integer', 'min:1'],
            'unit_id' => ['nullable', 'integer', 'min:1'],
            'mode' => ['required', 'in:preview,apply'],
            'interval_minutes' => ['required', 'integer', Rule::in(ArkanSyncScheduleService::INTERVALS)],
            'first_run_at' => ['nullable', 'date_format:Y-m-d\\TH:i'],
            'enabled' => ['sometimes', 'boolean'],
        ]);
        $input['enabled'] = $request->boolean('enabled');
        $this->schedules->save($input, (int) $user->id);

        // No tokens, passwords or connection details in the audit payload.
        $this->audit->record('arkan.sync.schedule.configured', $user, null, null, [
            'environment' => $input['environment'],
            'domain' => $input['domain'],
            'store_id' => (int) $input['store_id'],
            'interval_minutes' => (int) $input['interval_minutes'],
            'mode' => $input['mode'],
            'enabled' => $input['enabled'],
        ], $request);

        return redirect()->route('admin.arkan-integration.index', ['tab' => 'schedules'])
            ->with('arkan_status', __('arkan_integration.schedule_saved'));
    }

    public function test(Request $request): RedirectResponse
    {
        $this->authorizeSuperAdmin($request);
        $input = $request->validate(['environment' => ['required', 'in:local,production']]);

        if (! config('arkan.allow_real_source_trials', false)) {
            return redirect()->route('admin.arkan-integration.index')
                ->with('arkan_error', __('arkan_integration.sync_unavailable'));
        }

        try {
            $connection = $this->settings->connection($input['environment']);
            $probe = $this->sources->for($connection)->probe($connection);
            if (($probe['healthy'] ?? false) !== true) {
                throw new \RuntimeException('Arkan probe was not healthy.');
            }

            return redirect()->route('admin.arkan-integration.index')->with('arkan_probe', [
                'database' => (string) ($probe['database'] ?? ''),
                'mode' => (string) ($probe['mode'] ?? ''),
            ]);
        } catch (Throwable $exception) {
            return redirect()->route('admin.arkan-integration.index')
                ->with('arkan_error', __('arkan_integration.connection_failed'));
        }
    }

    public function schema(Request $request): RedirectResponse
    {
        $this->authorizeSuperAdmin($request);
        $input = $request->validate(['environment' => ['required', 'in:local,production']]);

        if (! config('arkan.allow_real_source_trials', false)) {
            return redirect()->route('admin.arkan-integration.index')
                ->with('arkan_error', __('arkan_integration.sync_unavailable'));
        }

        try {
            $connection = $this->settings->connection($input['environment']);
            $source = $this->sources->for($connection);
            $probe = $source->probe($connection);
            if (($probe['healthy'] ?? false) !== true) {
                throw new \RuntimeException('Arkan probe was not healthy.');
            }

            return redirect()->route('admin.arkan-integration.index')
                ->with('arkan_schema', $source->schema($connection));
        } catch (Throwable $exception) {
            return redirect()->route('admin.arkan-integration.index')
                ->with('arkan_error', __('arkan_integration.discovery_failed'));
        }
    }

    public function sync(Request $request): RedirectResponse
    {
        $user = $this->authorizeSuperAdmin($request);
        $input = $request->validate([
            'environment' => ['required', 'in:local,production'],
            'domain' => ['required', 'in:customers,products,representatives,assignments'],
            'mode' => ['required', 'in:preview,apply'],
            'store_id' => ['required', 'integer', 'min:1'],
            'catalog_id' => ['nullable', 'integer', 'min:1'],
            'unit_id' => ['nullable', 'integer', 'min:1'],
        ]);

        try {
            $result = $this->coordinator->run(
                $input['domain'],
                $input['environment'],
                $input['mode'],
                (int) $input['store_id'],
                isset($input['catalog_id']) ? (int) $input['catalog_id'] : null,
                isset($input['unit_id']) ? (int) $input['unit_id'] : null,
                (int) $user->id,
            );

            $this->audit->record('arkan.additive_sync.completed', $user, null, null, [
                'run_id' => $result['run_id'],
                'domain' => $input['domain'],
                'mode' => $input['mode'],
            ], $request);

            return redirect()->route('admin.arkan-integration.index')->with('arkan_sync', $result);
        } catch (Throwable $exception) {
            return redirect()->route('admin.arkan-integration.index')
                ->with('arkan_error', __('arkan_integration.sync_unavailable'));
        }
    }

    private function authorizeSuperAdmin(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->hasRole('SUPER_ADMIN'), 403);

        return $user;
    }
}
