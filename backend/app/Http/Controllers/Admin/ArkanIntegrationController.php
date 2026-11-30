<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Arkan\ArkanIntegrationSettings;
use App\Services\Arkan\ArkanSourceFactory;
use App\Services\AuditLogger;
use App\Support\AdminNavigation;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Throwable;

final class ArkanIntegrationController extends Controller
{
    public function __construct(
        private readonly ArkanIntegrationSettings $settings,
        private readonly ArkanSourceFactory $sources,
        private readonly AdminNavigation $navigation,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): View
    {
        $user = $this->authorizeSuperAdmin($request);
        App::setLocale(in_array($user->locale, ['ar', 'en'], true) ? $user->locale : 'ar');

        return view('admin.arkan-integration', [
            'user' => $user,
            'navGroups' => $this->navigation->groupsFor($user),
            'navContext' => 'administration_hub',
            'state' => $this->settings->snapshot(is_string($request->query('environment'))
                ? $request->query('environment')
                : null),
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
        ]);

        $before = $this->settings->snapshot();
        // P0 activates connection diagnostics only. Domain integrations remain unimplemented/disabled.
        $input['enabled'] = $request->boolean('enabled');
        $input['customers_enabled'] = false;
        $input['products_enabled'] = false;
        $this->settings->save($input);
        $after = $this->settings->snapshot();

        $this->audit->record('arkan.connection.settings.updated', $user, null, $before, $after, $request);

        return redirect()->route('admin.arkan-integration.index')
            ->with('arkan_status', __('arkan_integration.saved'));
    }

    public function test(Request $request): RedirectResponse
    {
        $this->authorizeSuperAdmin($request);
        $input = $request->validate(['environment' => ['required', 'in:local,production']]);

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

    private function authorizeSuperAdmin(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->hasRole('SUPER_ADMIN'), 403);

        return $user;
    }
}
