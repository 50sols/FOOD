<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>{{ __('arkan_integration.title') }} · FOODEX</title>
@include('admin._brand-components')
@include('admin._settings-page-polish')
<style>
body{margin:0;background:var(--foodex-background);color:var(--foodex-ink)}
.arkan-workspace{max-width:1060px;display:grid;gap:16px;margin:0 auto}
.arkan-card{background:#fff;border:1px solid var(--foodex-border);border-radius:16px;padding:20px;box-shadow:var(--foodex-shadow-sm);min-width:0}
.arkan-fields{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
.arkan-fields label{display:grid;gap:6px;font-weight:700}
.arkan-fields input,.arkan-fields select{width:100%;min-height:44px;min-width:0;padding:8px 10px;border:1px solid var(--foodex-border);border-radius:9px;font:inherit;box-sizing:border-box}
.arkan-fields .wide{grid-column:1/-1}
.arkan-actions{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
.arkan-actions button,.arkan-actions select{min-height:44px}
.arkan-actions label{display:grid;gap:6px}
.arkan-notice{padding:12px;background:var(--foodex-green-soft);border-radius:10px}
.arkan-summary{display:grid;grid-template-columns:1fr 1fr;gap:12px}
.arkan-summary>div{border:1px solid var(--foodex-border);border-radius:10px;padding:12px}
.arkan-table-wrap{overflow:auto;max-width:100%}
.arkan-table{width:100%;border-collapse:collapse}
.arkan-table th,.arkan-table td{padding:10px;border-bottom:1px solid var(--foodex-border);text-align:start;vertical-align:top}
.arkan-workspace h2{margin-top:0}
.arkan-tabs{display:flex;gap:8px;overflow-x:auto;scrollbar-width:thin;padding:4px 0}
.arkan-tab{display:inline-flex;align-items:center;justify-content:center;min-height:44px;padding:9px 16px;border:1px solid var(--foodex-border);border-radius:10px;text-decoration:none;white-space:nowrap;color:var(--foodex-ink);font-weight:700}
.arkan-tab[aria-current="page"]{background:var(--foodex-green);border-color:var(--foodex-green);color:#fff}
.arkan-mini{color:var(--foodex-muted);font-size:.875rem}
.arkan-report-controls{display:flex;gap:10px;align-items:end;flex-wrap:wrap}
.arkan-report-controls label{display:grid;gap:5px;flex:1 1 142px;min-width:130px}
.arkan-report-controls select,.arkan-report-controls input{width:100%;min-height:44px;padding:8px;border:1px solid var(--foodex-border);border-radius:9px;font:inherit}
.arkan-kpis{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px}
.arkan-kpis div{border:1px solid var(--foodex-border);border-radius:12px;padding:12px}
.arkan-kpis strong{display:block;font-size:1.35rem}
.arkan-pager{display:flex;align-items:center;flex-wrap:wrap;gap:10px;padding-top:12px}
.arkan-pager a{color:var(--foodex-green);font-weight:700}
.arkan-table a{color:var(--foodex-green);font-weight:700}
@media(max-width:767px){.arkan-kpis{grid-template-columns:repeat(2,minmax(0,1fr))}.arkan-report-controls{gap:8px}.arkan-report-controls label{min-width:100%}.arkan-table-wrap{overflow-x:auto}}
@media(max-width:767px){.arkan-fields,.arkan-summary{grid-template-columns:1fr}.arkan-card{padding:16px}}
</style>
</head>
<body>
<div class="foodex-admin-layout" data-arkan-integration="p0">
<aside class="sidebar">@include('admin._sidebar',['navGroups'=>$navGroups,'navContext'=>$navContext,'user'=>$user])</aside>
<main class="foodex-admin-main foodex-admin-page foodex-settings-surface">
@include('admin._global-header')
@include('admin._admin-center-switcher',['active'=>'settings'])
<div class="arkan-workspace">
<div class="foodex-page-toolbar">
<div>
<a href="{{ route('admin.settings.index') }}">{{ __('arkan_integration.back') }}</a>
<p class="foodex-subtitle">{{ __('arkan_integration.subtitle') }}</p>
<h1>{{ __('arkan_integration.title') }}</h1>
<p>{{ __('arkan_integration.description') }}</p>
</div>
</div>
<div class="arkan-notice" role="status">
<strong>{{ $state['enabled'] ? __('arkan_integration.mode_connection') : __('arkan_integration.mode_native') }}</strong>
<p>{{ __('arkan_integration.notice') }}</p>
</div>
@if(session('arkan_status'))<div class="foodex-state" role="status">{{ session('arkan_status') }}</div>@endif
@if(session('arkan_error'))<div class="foodex-state" role="alert">{{ session('arkan_error') }}</div>@endif
@if($errors->any())<div class="foodex-state" role="alert">{{ $errors->first() }}</div>@endif
<nav class="arkan-tabs" aria-label="{{ __('arkan_integration.workspace_tabs') }}">
<a class="arkan-tab" href="{{ route('admin.arkan-integration.index', ['tab' => 'connection']) }}" @if($activeTab==='connection') aria-current="page" @endif>{{ __('arkan_integration.tab_connection') }}</a>
<a class="arkan-tab" href="{{ route('admin.arkan-integration.index', ['tab' => 'schedules']) }}" @if($activeTab==='schedules') aria-current="page" @endif>{{ __('arkan_integration.tab_schedules') }}</a>
<a class="arkan-tab" href="{{ route('admin.arkan-integration.index', ['tab' => 'reports']) }}" @if($activeTab==='reports') aria-current="page" @endif>{{ __('arkan_integration.tab_reports') }}</a>
</nav>
@if($activeTab==='connection')
<section class="arkan-card" aria-labelledby="arkan-config-title">
<h2 id="arkan-config-title">{{ __('arkan_integration.configuration') }}</h2>
<form action="{{ route('admin.arkan-integration.index') }}" method="get" class="arkan-actions">
<label>{{ __('arkan_integration.environment') }}
<select name="environment" aria-label="{{ __('arkan_integration.environment') }}">
<option value="local" @selected($state['environment']==='local')>{{ __('arkan_integration.local') }}</option>
<option value="production" @selected($state['environment']==='production')>{{ __('arkan_integration.production') }}</option>
</select>
</label>
<button class="foodex-primary" type="submit">{{ __('arkan_integration.view_environment') }}</button>
</form>
<form action="{{ route('admin.arkan-integration.update') }}" method="post" class="arkan-fields" data-mutation-lock>
@csrf
@method('PUT')
<label class="wide"><span><input type="checkbox" name="enabled" value="1" @checked($state['enabled'])> {{ __('arkan_integration.enabled') }}</span></label>
<input type="hidden" name="environment" value="{{ $state['environment'] }}">
<label>{{ __('arkan_integration.method') }}
<select name="mode" required>
<option value="direct_sql" @selected($state['connection']['mode']==='direct_sql')>{{ __('arkan_integration.direct_sql') }}</option>
<option value="connector_api" @selected($state['connection']['mode']==='connector_api')>{{ __('arkan_integration.connector_api') }}</option>
</select></label>
<label>{{ __('arkan_integration.host') }}<input name="host" autocomplete="off" maxlength="160" value="{{ old('host',$state['connection']['host']) }}"></label>
<label>{{ __('arkan_integration.port') }}<input name="port" type="number" min="1" max="65535" required value="{{ old('port',$state['connection']['port']) }}"></label>
<label>{{ __('arkan_integration.database') }}<input name="database" maxlength="128" value="{{ old('database',$state['connection']['database']) }}"></label>
<label>{{ __('arkan_integration.username') }}<input name="username" autocomplete="off" maxlength="128" value="{{ old('username',$state['connection']['username']) }}"></label>
<label>{{ __('arkan_integration.password') }}<input name="password" type="password" autocomplete="new-password" maxlength="500" value=""></label>
<label>{{ __('arkan_integration.endpoint') }}<input name="endpoint" type="url" maxlength="500" value="{{ old('endpoint',$state['connection']['endpoint']) }}"></label>
<label>{{ __('arkan_integration.token') }}<input name="token" type="password" autocomplete="new-password" maxlength="500" value=""></label>
<div class="wide"><h2>{{ __('arkan_integration.domains') }}</h2></div>
<label class="wide"><span><input type="checkbox" name="customers_enabled" value="1" @checked($state['customers_enabled'])> {{ __('arkan_integration.enable_customers') }}</span></label>
<label class="wide"><span><input type="checkbox" name="products_enabled" value="1" @checked($state['products_enabled'])> {{ __('arkan_integration.enable_products') }}</span></label>
<label class="wide"><span><input type="checkbox" name="representatives_enabled" value="1" @checked($state['representatives_enabled'])> {{ __('arkan_integration.enable_reps') }}</span></label>
<label class="wide"><span><input type="checkbox" name="assignments_enabled" value="1" @checked($state['assignments_enabled'])> {{ __('arkan_integration.enable_assignments') }}</span></label>
<label class="wide">{{ __('arkan_integration.allocation') }}<input name="stock_allocation_percent" type="number" min="0" max="100" required value="{{ $state['stock_allocation_percent'] }}"></label>
<label class="wide"><span><input type="checkbox" name="price_authority_enabled" value="1" @checked($state['price_authority_enabled'])> {{ __('arkan_integration.price_authority') }}</span></label>
<label class="wide"><span><input type="checkbox" name="stock_authority_enabled" value="1" @checked($state['stock_authority_enabled'])> {{ __('arkan_integration.stock_authority') }}</span></label>
<p class="wide">{{ __('arkan_integration.authority_warning') }}</p>

<p class="wide">{{ __('arkan_integration.secret_help') }}</p>
<div class="arkan-actions wide"><button type="submit" class="foodex-primary">{{ __('arkan_integration.save') }}</button></div>
</form>
</section>
<section class="arkan-card" aria-labelledby="arkan-probe-title">
<h2 id="arkan-probe-title">{{ __('arkan_integration.test') }}</h2>
<div class="arkan-actions">
<form method="post" action="{{ route('admin.arkan-integration.test') }}">
@csrf<input type="hidden" name="environment" value="{{ $state['environment'] }}">
<button class="foodex-primary" type="submit">{{ __('arkan_integration.test') }}</button>
</form>
<form method="post" action="{{ route('admin.arkan-integration.schema') }}">
@csrf<input type="hidden" name="environment" value="{{ $state['environment'] }}">
<button class="foodex-primary" type="submit">{{ __('arkan_integration.schema') }}</button>
</form>
</div>
@if(session('arkan_probe'))
<div role="status">
<strong>{{ __('arkan_integration.probe_succeeded') }}</strong>
<div class="arkan-summary">
<div>{{ __('arkan_integration.source_database') }}: {{ session('arkan_probe.database') }}</div>
<div>{{ __('arkan_integration.source_mode') }}: {{ session('arkan_probe.mode') }}</div>
</div>
</div>
@endif
@if(session()->has('arkan_schema'))
<div class="arkan-table-wrap"><table class="arkan-table" data-pagination-exempt="bounded-static-8-whitelisted-arkan-tables">
<thead><tr><th>{{ __('arkan_integration.table') }}</th><th>{{ __('arkan_integration.columns') }}</th></tr></thead>
<tbody>
@foreach(session('arkan_schema') as $table)
<tr><td><code>{{ $table['name'] }}</code></td><td>{{ collect($table['columns'])->pluck('name')->implode(', ') }}</td></tr>
@endforeach
</tbody></table></div>
@else
<p>{{ __('arkan_integration.no_schema') }}</p>
@endif
</section>
<section class="arkan-card" aria-labelledby="arkan-sync-title">
<h2 id="arkan-sync-title">{{ __('arkan_integration.sync') }}</h2>
<p>{{ __('arkan_integration.details') }}</p>
@if(!config('arkan.allow_real_source_trials', false))
<div class="arkan-notice">{{ __('arkan_integration.apply_later') }}</div>
@else
<form method="post" action="{{ route('admin.arkan-integration.sync') }}" class="arkan-fields" data-mutation-lock>
@csrf
<input type="hidden" name="environment" value="{{ $state['environment'] }}">
<label>{{ __('arkan_integration.select_domain') }}
<select name="domain">
<option value="customers">{{ __('arkan_integration.customers') }}</option>
<option value="products">{{ __('arkan_integration.products') }}</option>
<option value="representatives">{{ __('arkan_integration.rep_people') }}</option>
<option value="assignments">{{ __('arkan_integration.rep_links') }}</option>
</select></label>
<label>{{ __('arkan_integration.select_store') }}
<select name="store_id" required>
@foreach($b2bStores as $store)<option value="{{ $store->id }}">{{ $store->name }}</option>@endforeach
</select></label>
<label>{{ __('arkan_integration.select_catalog') }}
<select name="catalog_id">
<option value="">—</option>
@foreach($catalogs as $catalog)<option value="{{ $catalog->id }}">{{ $catalog->name }}</option>@endforeach
</select></label>
<label>{{ __('arkan_integration.select_unit') }}
<select name="unit_id">
<option value="">—</option>
@foreach($units as $unit)<option value="{{ $unit->id }}">{{ $unit->name }}</option>@endforeach
</select></label>
<div class="arkan-actions wide">
<button class="foodex-primary" name="mode" value="preview" type="submit">{{ __('arkan_integration.run_preview') }}</button>
<button class="foodex-primary" name="mode" value="apply" type="submit">{{ __('arkan_integration.run_apply') }}</button>
</div>
</form>
@endif
@if(session('arkan_sync'))
<div role="status">{{ __('arkan_integration.result') }}: {{ session('arkan_sync.run_id') }}</div>
@endif
</section>
<section class="arkan-card" aria-labelledby="arkan-reps-title">
<h2 id="arkan-reps-title">{{ __('arkan_integration.rep_people') }}</h2>
@if($representativeRows->isEmpty())
<p>{{ __('arkan_integration.rep_empty') }}</p>
@else
<div class="arkan-summary">
@foreach($representativeRows as $representative)
<div><strong>{{ $representative->name }}</strong><p>{{ $representative->code ?? '—' }}</p></div>
@endforeach
</div>
@endif
</section>
<section class="arkan-card" aria-labelledby="arkan-assignments-title">
<h2 id="arkan-assignments-title">{{ __('arkan_integration.rep_recent') }}</h2>
@if($assignmentRows->isEmpty())
<p>{{ __('arkan_integration.rep_empty') }}</p>
@else
<div class="arkan-table-wrap">
<table class="arkan-table" data-pagination-exempt="bounded-last-20-arkan-assignment-events">
<thead><tr><th>{{ __('arkan_integration.customer_name') }}</th><th>{{ __('arkan_integration.rep_name') }}</th><th>{{ __('arkan_integration.observed_at') }}</th></tr></thead>
<tbody>
@foreach($assignmentRows as $entry)
<tr>
<td>{{ $entry->customer_name }}</td>
<td>{{ $entry->representative_name ?? __('arkan_integration.unassigned') }}</td>
<td>{{ $entry->observed_at }}</td>
</tr>
@endforeach
</tbody></table>
</div>
@endif
</section>
<section class="arkan-card" aria-label="{{ __('arkan_integration.future') }}">
<h2>{{ __('arkan_integration.future') }}</h2>
<div class="arkan-summary">
<div><strong>{{ __('arkan_integration.customers') }}</strong><p>{{ __('arkan_integration.future_disabled') }}</p></div>
<div><strong>{{ __('arkan_integration.products') }}</strong><p>{{ __('arkan_integration.future_disabled') }}</p></div>
</div>
</section>

@elseif($activeTab==='schedules')
<section class="arkan-card" aria-labelledby="arkan-schedule-heading">
<h2 id="arkan-schedule-heading">{{ __('arkan_integration.schedule_title') }}</h2>
<p>{{ __('arkan_integration.schedule_description') }}</p>
@if(!config('arkan.allow_real_source_trials', false) || config('queue.default') !== 'redis' || (int)config('queue.connections.redis.retry_after',0) <= 250 || !$state['enabled'])
<div class="arkan-notice" role="status">{{ __('arkan_integration.schedule_gate_locked') }}</div>
@endif
<p class="arkan-mini">{{ __('arkan_integration.schedule_stock_pending') }}</p>
@if(!config('arkan.allow_scheduled_apply',false))
<p class="arkan-mini" role="status">{{ __('arkan_integration.schedule_apply_requires_approval') }}</p>
@endif
<form method="post" action="{{ route('admin.arkan-integration.schedules.update') }}" class="arkan-fields" data-mutation-lock>
@csrf
@method('PUT')
<label>{{ __('arkan_integration.environment') }}
<select name="environment" required>
@foreach(['local','production'] as $env)
<option value="{{ $env }}" @selected(old('environment', $selectedSchedule->environment ?? $state['environment']) === $env)>{{ __('arkan_integration.'.$env) }}</option>
@endforeach
</select></label>
<label>{{ __('arkan_integration.select_domain') }}
<select name="domain" required>
@foreach(\App\Services\Arkan\ArkanSyncScheduleService::DOMAINS as $domain)
<option value="{{ $domain }}" @selected(old('domain', $selectedSchedule->domain ?? 'customers') === $domain)>{{ __('arkan_integration.domain_names.'.$domain) }}</option>
@endforeach
</select></label>
<label>{{ __('arkan_integration.select_store') }}
<select name="store_id" required>
@foreach($b2bStores as $store)
<option value="{{ $store->id }}" @selected((int)old('store_id', $selectedSchedule->store_id ?? 0) === (int)$store->id)>{{ $store->name }}</option>
@endforeach
</select></label>
<label>{{ __('arkan_integration.schedule_interval') }}
<select name="interval_minutes" required>
@foreach($scheduleOptions as $minutes)
<option value="{{ $minutes }}" @selected((int)old('interval_minutes', $selectedSchedule->interval_minutes ?? 60) === $minutes)>{{ __('arkan_integration.interval_options.'.$minutes) }}</option>
@endforeach
</select></label>
<label>{{ __('arkan_integration.schedule_first_run') }}
<input type="datetime-local" name="first_run_at" value="{{ old('first_run_at', $selectedSchedule && $selectedSchedule->first_run_at && \Carbon\CarbonImmutable::parse($selectedSchedule->first_run_at,'UTC')->isFuture() ? \Carbon\CarbonImmutable::parse($selectedSchedule->first_run_at,'UTC')->timezone('Asia/Kuwait')->format('Y-m-d\TH:i') : '') }}">
</label>
<label>{{ __('arkan_integration.schedule_mode') }}
<select name="mode" required>
@foreach(['preview','apply'] as $mode)
<option value="{{ $mode }}" @selected(old('mode', $selectedSchedule->mode ?? 'preview') === $mode)>{{ __('arkan_integration.run_modes.'.$mode) }}</option>
@endforeach
</select></label>
<label>{{ __('arkan_integration.select_catalog') }}
<select name="catalog_id">
<option value="">{{ __('arkan_integration.schedule_not_required') }}</option>
@foreach($catalogs as $catalog)
<option value="{{ $catalog->id }}" @selected((int)old('catalog_id', $selectedSchedule->catalog_id ?? 0) === (int)$catalog->id)>{{ $catalog->name }}</option>
@endforeach
</select></label>
<label>{{ __('arkan_integration.select_unit') }}
<select name="unit_id">
<option value="">{{ __('arkan_integration.schedule_not_required') }}</option>
@foreach($units as $unit)
<option value="{{ $unit->id }}" @selected((int)old('unit_id', $selectedSchedule->unit_id ?? 0) === (int)$unit->id)>{{ $unit->name }}</option>
@endforeach
</select></label>
<label class="wide"><span><input type="checkbox" name="enabled" value="1" @checked(old('enabled', $selectedSchedule->enabled ?? false))> {{ __('arkan_integration.schedule_enabled') }}</span></label>
<p class="arkan-mini wide">{{ __('arkan_integration.schedule_mode_notice') }}</p>
<div class="arkan-actions wide">
<button class="foodex-primary" type="submit">{{ __('arkan_integration.schedule_save') }}</button>
@if($selectedSchedule)
<a class="arkan-tab" href="{{ route('admin.arkan-integration.index', ['tab'=>'schedules']) }}">{{ __('arkan_integration.schedule_new') }}</a>
@endif
</div>
</form>
</section>
<section class="arkan-card" aria-labelledby="arkan-schedules-list">
<h2 id="arkan-schedules-list">{{ __('arkan_integration.schedule_list') }}</h2>
@if($schedules->isEmpty())
<p>{{ __('arkan_integration.schedule_empty') }}</p>
@else
<div class="arkan-table-wrap">
<table class="arkan-table" data-pagination-exempt="server-paginated-arkan-schedules">
<thead><tr>
<th>{{ __('arkan_integration.select_domain') }}</th>
<th>{{ __('arkan_integration.environment') }}</th>
<th>{{ __('arkan_integration.select_store') }}</th>
<th>{{ __('arkan_integration.schedule_interval') }}</th>
<th>{{ __('arkan_integration.schedule_mode') }}</th>
<th>{{ __('arkan_integration.schedule_state') }}</th>
<th>{{ __('arkan_integration.schedule_next') }}</th>
<th>{{ __('arkan_integration.schedule_actions') }}</th>
</tr></thead>
<tbody>
@foreach($schedules as $schedule)
<tr>
<td>{{ __('arkan_integration.domain_names.'.$schedule->domain) }}</td>
<td>{{ __('arkan_integration.'.$schedule->environment) }}</td>
<td>{{ $schedule->store_name }}</td>
<td>{{ __('arkan_integration.interval_options.'.$schedule->interval_minutes) }}</td>
<td>{{ __('arkan_integration.run_modes.'.$schedule->mode) }}</td>
<td>{{ $schedule->enabled ? __('arkan_integration.schedule_active') : __('arkan_integration.schedule_paused') }}
· {{ __('arkan_integration.schedule_status.'.$schedule->last_status) }}</td>
<td>{{ $schedule->next_due_at ? \Carbon\CarbonImmutable::parse($schedule->next_due_at,'UTC')->timezone('Asia/Kuwait')->format('Y-m-d H:i') : __('arkan_integration.schedule_not_due') }}</td>
<td><a href="{{ route('admin.arkan-integration.index', ['tab'=>'schedules','edit'=>$schedule->id,'schedule_page'=>$schedules->currentPage()]) }}">{{ __('arkan_integration.schedule_edit') }}</a></td>
</tr>
@endforeach
</tbody></table>
</div>
<div class="arkan-pager">
@if($schedules->onFirstPage())<span>{{ __('arkan_integration.pager_first') }}</span>
@else<a href="{{ $schedules->previousPageUrl() }}">{{ __('arkan_integration.pager_previous') }}</a>@endif
<span>{{ $schedules->currentPage() }} / {{ $schedules->lastPage() }}</span>
@if($schedules->hasMorePages())<a href="{{ $schedules->nextPageUrl() }}">{{ __('arkan_integration.pager_next') }}</a>
@else<span>{{ __('arkan_integration.pager_last') }}</span>@endif
</div>
@endif
</section>
@else
<section class="arkan-card" aria-labelledby="arkan-reports-heading">
<h2 id="arkan-reports-heading">{{ __('arkan_integration.report_title') }}</h2>
<p>{{ __('arkan_integration.report_description') }}</p>
<p class="arkan-mini">{{ __('arkan_integration.schedule_timezone') }}</p>
<form method="get" action="{{ route('admin.arkan-integration.index') }}" class="arkan-report-controls">
<input type="hidden" name="tab" value="reports">
<label>{{ __('arkan_integration.environment') }}
<select name="report_environment">
<option value="">{{ __('arkan_integration.report_all') }}</option>
@foreach(['local','production'] as $env)
<option value="{{ $env }}" @selected(request('report_environment')===$env)>{{ __('arkan_integration.'.$env) }}</option>
@endforeach</select></label>
<label>{{ __('arkan_integration.select_store') }}
<select name="report_store">
<option value="">{{ __('arkan_integration.report_all') }}</option>
@foreach($b2bStores as $store)
<option value="{{ $store->id }}" @selected((int)request('report_store', 0)===(int)$store->id)>{{ $store->name }}</option>
@endforeach</select></label>
<label>{{ __('arkan_integration.select_domain') }}
<select name="report_domain">
<option value="">{{ __('arkan_integration.report_all') }}</option>
@foreach(\App\Services\Arkan\ArkanSyncScheduleService::DOMAINS as $domain)
<option value="{{ $domain }}" @selected(request('report_domain')===$domain)>{{ __('arkan_integration.domain_names.'.$domain) }}</option>
@endforeach</select></label>
<label>{{ __('arkan_integration.report_status') }}
<select name="report_status">
<option value="">{{ __('arkan_integration.report_all') }}</option>
@foreach(['running','completed','failed'] as $status)
<option value="{{ $status }}" @selected(request('report_status')===$status)>{{ __('arkan_integration.run_status.'.$status) }}</option>
@endforeach</select></label>
<label>{{ __('arkan_integration.report_from') }}<input type="date" name="report_from" value="{{ request('report_from') }}"></label>
<label>{{ __('arkan_integration.report_to') }}<input type="date" name="report_to" value="{{ request('report_to') }}"></label>
<button class="foodex-primary" type="submit">{{ __('arkan_integration.report_filter') }}</button>
</form>
<div class="arkan-kpis" aria-label="{{ __('arkan_integration.report_summary') }}">
<div><span>{{ __('arkan_integration.report_total') }}</span><strong>{{ $reportCounts->sum() }}</strong></div>
<div><span>{{ __('arkan_integration.run_status.completed') }}</span><strong>{{ $reportCounts->get('completed', 0) }}</strong></div>
<div><span>{{ __('arkan_integration.run_status.failed') }}</span><strong>{{ $reportCounts->get('failed', 0) }}</strong></div>
<div><span>{{ __('arkan_integration.run_status.running') }}</span><strong>{{ $reportCounts->get('running', 0) }}</strong></div>
</div>
@if($reportRuns->isEmpty())
<p>{{ __('arkan_integration.no_runs') }}</p>
@else
<div class="arkan-table-wrap">
<table class="arkan-table" data-pagination-exempt="server-paginated-arkan-sync-report">
<thead><tr>
<th>{{ __('arkan_integration.report_start') }}</th>
<th>{{ __('arkan_integration.select_domain') }}</th>
<th>{{ __('arkan_integration.environment') }}</th>
<th>{{ __('arkan_integration.select_store') }}</th>
<th>{{ __('arkan_integration.schedule_mode') }}</th>
<th>{{ __('arkan_integration.report_status') }}</th>
<th>{{ __('arkan_integration.report_records') }}</th>
<th>{{ __('arkan_integration.report_created') }}</th>
<th>{{ __('arkan_integration.report_conflicts') }}</th>
<th>{{ __('arkan_integration.report_finish') }}</th>
</tr></thead>
<tbody>
@foreach($reportRuns as $run)
@php($totals = json_decode((string)($run->summary ?? '{}'), true) ?: [])
<tr>
<td>{{ \Carbon\CarbonImmutable::parse($run->created_at,'UTC')->timezone('Asia/Kuwait')->format('Y-m-d H:i') }}</td>
<td>{{ __('arkan_integration.domain_names.'.$run->domain) }}</td>
<td>{{ __('arkan_integration.'.$run->environment) }}</td>
<td>{{ $run->store_name ?? __('arkan_integration.report_legacy_store') }}</td>
<td>{{ __('arkan_integration.run_modes.'.$run->mode) }}</td>
<td>{{ __('arkan_integration.run_status.'.$run->status) }}</td>
<td>{{ (int)($totals['read'] ?? 0) }}</td>
<td>{{ (int)($totals['created'] ?? 0) }}</td>
<td>{{ (int)($totals['conflicts'] ?? 0) }}</td>
<td>{{ \Carbon\CarbonImmutable::parse($run->updated_at,'UTC')->timezone('Asia/Kuwait')->format('Y-m-d H:i') }}</td>
</tr>
@endforeach
</tbody></table>
</div>
<div class="arkan-pager">
@if($reportRuns->onFirstPage())<span>{{ __('arkan_integration.pager_first') }}</span>
@else<a href="{{ $reportRuns->previousPageUrl() }}">{{ __('arkan_integration.pager_previous') }}</a>@endif
<span>{{ $reportRuns->currentPage() }} / {{ $reportRuns->lastPage() }}</span>
@if($reportRuns->hasMorePages())<a href="{{ $reportRuns->nextPageUrl() }}">{{ __('arkan_integration.pager_next') }}</a>
@else<span>{{ __('arkan_integration.pager_last') }}</span>@endif
</div>
@endif
</section>
@endif
</div>
</main>
</div>
</body>
</html>
