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
<section class="arkan-card" aria-labelledby="arkan-history">
<h2 id="arkan-history">{{ __('arkan_integration.history') }}</h2>
@if($latestRuns->isEmpty())
<p>{{ __('arkan_integration.no_runs') }}</p>
@else
<div class="arkan-summary">
@foreach($latestRuns as $run)
<div><strong>{{ __('arkan_integration.domain_names.'.$run->domain) }} · {{ __('arkan_integration.run_status.'.$run->status) }}</strong><p>{{ __('arkan_integration.run_modes.'.$run->mode) }} · {{ $run->created_at }}</p></div>
@endforeach
</div>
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
</div>
</main>
</div>
</body>
</html>
