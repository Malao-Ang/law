<?php

namespace App\Services\Auth;

use Illuminate\Http\Request;
use App\Services\MasterData\UnitStore;

/**
 * Resolves the logged-in user from the session (`auth_username`) via MongoUserStore.
 * The Eloquent users table is not used for identity (sqlite has no volume in production).
 */
class CurrentUser
{
    public const SESSION_KEY = 'auth_username';

    public const ACTIVE_UNIT_KEY = 'active_unit_code';

    public const ACTING_MODE_KEY = 'acting_mode';

    public const LOGIN_AT_KEY = 'auth_login_at';

    public function __construct(private readonly MongoUserStore $users, private readonly UnitStore $units) {}

    /** @return array<string, mixed>|null */
    public function user(Request $request): ?array
    {
        if (! $request->hasSession()) {
            return null;
        }

        $username = $request->session()->get(self::SESSION_KEY);
        if (! is_string($username) || $username === '') {
            return null;
        }
        $loginAt = $request->session()->get(self::LOGIN_AT_KEY);
        if (! is_numeric($loginAt)) {
            // Existing sessions receive a fresh absolute window at rollout.
            $loginAt = time();
            $request->session()->put(self::LOGIN_AT_KEY, $loginAt);
        }
        if (time() >= (int) $loginAt + (int) config('auth_ldap.max_session_seconds')) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return null;
        }

        $user = $this->users->find($username);
        if ($user === null || ($user['is_disabled'] ?? false) === true) {
            $request->session()->forget([self::SESSION_KEY, self::ACTIVE_UNIT_KEY, self::ACTING_MODE_KEY]);

            return null;
        }

        $canActAsSuperAdmin = (bool) ($user['is_super_admin'] ?? false);
        $mode = $request->session()->get(self::ACTING_MODE_KEY);
        $active = $request->session()->get(self::ACTIVE_UNIT_KEY);
        if ($active !== null) {
            $unit = is_string($active) ? $this->units->find($active) : null;
            if ($unit === null || ! $unit['is_active']
                || ! in_array($active, array_column((array) ($user['memberships'] ?? []), 'unit_code'), true)) {
                $request->session()->forget([self::ACTIVE_UNIT_KEY, self::ACTING_MODE_KEY]);
                $active = $mode = null;
            }
        }
        if ($mode === 'super_admin' && ! $canActAsSuperAdmin) {
            $request->session()->forget(self::ACTING_MODE_KEY);
            $mode = null;
        }
        if ($mode === 'user') {
            $request->session()->forget(self::ACTIVE_UNIT_KEY);
        }
        $user['can_act_as_super_admin'] = $canActAsSuperAdmin;
        $user['is_super_admin'] = $canActAsSuperAdmin && $mode === 'super_admin';

        return $user;
    }

    public function login(Request $request, string $username): void
    {
        $request->session()->regenerate();
        $request->session()->put(self::SESSION_KEY, MongoUserStore::key($username));
        $request->session()->put(self::LOGIN_AT_KEY, time());
        $request->session()->forget([self::ACTIVE_UNIT_KEY, self::ACTING_MODE_KEY]);
    }

    public function logout(Request $request): void
    {
        if (! $request->hasSession()) {
            return;
        }

        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    /**
     * @param  array<string, mixed>  $user
     * @return array<string, mixed>
     */
    public function payload(array $user, Request $request): array
    {
        $activeCode = $request->session()->get(self::ACTIVE_UNIT_KEY);
        $memberships = array_map(function (array $membership): array {
            $unit = $this->units->find($membership['unit_code']);
            $membership['unit_name'] = $unit['name'] ?? null;
            $membership['unit'] = $unit;
            $membership['actions'] = MongoUserStore::effectiveActions($membership);

            return $membership;
        }, (array) ($user['memberships'] ?? []));

        $needsSelection = $request->session()->get(self::ACTING_MODE_KEY) === null;

        return [
            'user' => [
                'username' => $user['username'] ?? null,
                'name' => $user['name'] ?? null,
                'email' => $user['email'] ?? null,
                'position' => $user['position'] ?? null,
                'fac_id' => $user['fac_id'] ?? null,
                'fac_name' => $user['fac_name'] ?? null,
                'dep_id' => $user['dep_id'] ?? null,
                'dep_name' => $user['dep_name'] ?? null,
                'ums_fac_id' => $user['ums_fac_id'] ?? null,
                'ums_dep_id' => $user['ums_dep_id'] ?? null,
                'retired' => (bool) ($user['retired'] ?? false),
            ],
            'role' => $this->role($user, $request),
            'is_super_admin' => (bool) ($user['is_super_admin'] ?? false),
            'can_act_as_super_admin' => (bool) ($user['can_act_as_super_admin'] ?? false),
            'acting_mode' => $request->session()->get(self::ACTING_MODE_KEY) === 'user' ? 'user'
                : (($user['is_super_admin'] ?? false) ? 'super_admin' : ($activeCode !== null ? 'unit' : null)),
            'needs_role_selection' => $needsSelection,
            'memberships' => array_values($memberships),
            'active_unit' => is_string($activeCode) ? $this->units->find($activeCode) : null,
            'needs_unit_selection' => $needsSelection,
            'can_upload' => app(DocumentAccess::class)->allows($request, 'upload'),
            'auth_enforced' => (bool) config('auth_ldap.enforced'),
            'mfa_enrolled' => app(MfaService::class)->enrolled($user),
            'session_expires_at' => ((int) $request->session()->get(self::LOGIN_AT_KEY) + (int) config('auth_ldap.max_session_seconds')) * 1000,
            'session_idle_expires_at' => (time() + (int) config('session.lifetime') * 60) * 1000,
        ];
    }

    public function role(array $user, Request $request): string
    {
        if ($user['is_super_admin'] ?? false) {
            return MongoUserStore::ROLE_SUPER_ADMIN;
        }
        $active = $request->session()->get(self::ACTIVE_UNIT_KEY);
        foreach ((array) ($user['memberships'] ?? []) as $membership) {
            if ($membership['unit_code'] === $active) {
                return $membership['role'];
            }
        }

        return MongoUserStore::ROLE_USER;
    }
}
