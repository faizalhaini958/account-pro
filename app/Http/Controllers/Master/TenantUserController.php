<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\AddedToCompanyNotification;
use App\Observers\UserRoleObserver;
use App\Policies\TenantUserPolicy;
use App\Services\SubscriptionLimitService;
use App\Services\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Users of the current company.
 *
 * P3-01/P3-02: removing or deactivating a member takes effect on their next request.
 * P3-04: no role escalation (TenantUserPolicy), no self-edit, always one active Owner.
 */
class TenantUserController extends Controller
{
    public function index()
    {
        $this->authorize('users.view');

        $tenant = TenantContext::getTenant();
        $actor = auth()->user();

        $query = $tenant->users()->withPivot('role_id', 'is_active');

        // Hide Super Admins if current user is not Super Admin
        if (!$actor->isSuperAdmin()) {
            $query->where('is_super_admin', false);
        }

        $roles = Role::all()->keyBy('id');

        $users = $query->get()
            ->map(function ($user) use ($roles, $actor, $tenant) {
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role_id' => $user->pivot->role_id,
                    'is_active' => (bool) $user->pivot->is_active,
                    'role_name' => $roles->get($user->pivot->role_id)?->name ?? 'Unknown',
                    'can_manage' => $actor->can('tenant-users.manage', [$tenant, $user]),
                ];
            });

        return Inertia::render('Master/Users/Index', [
            'users' => $users,
            'roles' => TenantUserPolicy::assignableRoles($actor, $tenant),
        ]);
    }

    public function create()
    {
        $this->authorize('users.create');

        return Inertia::render('Master/Users/Create', [
            'roles' => TenantUserPolicy::assignableRoles(auth()->user(), TenantContext::getTenant()),
        ]);
    }

    public function store(Request $request)
    {
        $this->authorize('users.create');

        $tenant = TenantContext::getTenant();

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255',
            'role_id' => 'required|exists:roles,id',
        ]);

        $role = Role::findOrFail($validated['role_id']);
        $this->authorize('tenant-users.assign-role', [$tenant, $role]);

        // Check subscription limits
        $limitService = new SubscriptionLimitService();
        $owner = $limitService->getTenantOwner($tenant);

        if ($owner) {
            $limitCheck = $limitService->canAddUser($tenant, $owner);
            if (!$limitCheck['allowed']) {
                return back()->withErrors(['error' => $limitCheck['message']]);
            }
        }

        $email = Str::lower(trim($validated['email']));
        $user = User::whereRaw('LOWER(email) = ?', [$email])->first();
        $setPasswordUrl = null;

        if ($user) {
            if ($tenant->users()->whereKey($user->id)->exists()) {
                return back()->withErrors(['email' => __('Pengguna ini sudah menjadi ahli syarikat ini.')]);
            }

            // P3-10: never attach an account whose owner has not proved the email address.
            if (!$user->hasVerifiedEmail()) {
                return back()->withErrors(['email' => __('Akaun dengan e-mel ini belum disahkan. Minta pemiliknya mengesahkan e-mel dahulu.')]);
            }
        } else {
            $user = new User([
                'name' => $validated['name'],
                'email' => $email,
                'password' => Hash::make(Str::random(40)),
            ]);
            $user->forceFill(['current_tenant_id' => $tenant->id])->save();

            $setPasswordUrl = route('password.reset', [
                'token' => Password::broker()->createToken($user),
                'email' => $user->email,
            ]);
        }

        $tenant->users()->attach($user->id, [
            'role_id' => $role->id,
            'is_active' => true,
        ]);

        if (!$user->current_tenant_id) {
            $user->forceFill(['current_tenant_id' => $tenant->id])->save();
        }

        UserRoleObserver::logUserAdded($user, $tenant->id, $role->id);

        $user->notify(new AddedToCompanyNotification($tenant, $role->name, auth()->user()->name, $setPasswordUrl));

        return redirect()->route('master.users.index')
            ->with('success', __('Pengguna ditambah ke syarikat. E-mel pemberitahuan telah dihantar.'));
    }

    public function edit($userId)
    {
        $this->authorize('users.edit');

        $tenant = TenantContext::getTenant();
        $user = $tenant->users()->findOrFail($userId);
        $this->authorize('tenant-users.manage', [$tenant, $user]);

        return Inertia::render('Master/Users/Edit', [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role_id' => $user->pivot->role_id,
                'is_active' => (bool) $user->pivot->is_active,
            ],
            'roles' => TenantUserPolicy::assignableRoles(auth()->user(), $tenant),
        ]);
    }

    public function update(Request $request, $userId)
    {
        $this->authorize('users.edit');

        $validated = $request->validate([
            'role_id' => 'required|exists:roles,id',
            'is_active' => 'boolean',
        ]);

        $tenant = TenantContext::getTenant();
        $targetUser = $tenant->users()->findOrFail($userId);
        $this->authorize('tenant-users.manage', [$tenant, $targetUser]);

        $role = Role::findOrFail($validated['role_id']);
        $this->authorize('tenant-users.assign-role', [$tenant, $role]);

        $isActive = (bool) ($validated['is_active'] ?? $targetUser->pivot->is_active);
        $oldRoleId = $targetUser->pivot->role_id ? (int) $targetUser->pivot->role_id : null;

        DB::transaction(function () use ($tenant, $targetUser, $role, $isActive) {
            $this->lockMemberships($tenant);

            $losesOwner = $this->isOwnerRole($targetUser->pivot->role_id)
                && (bool) $targetUser->pivot->is_active
                && ($role->slug !== 'owner' || !$isActive);

            if ($losesOwner) {
                $this->ensureAnotherActiveOwner($tenant, $targetUser);
            }

            $tenant->users()->updateExistingPivot($targetUser->id, [
                'role_id' => $role->id,
                'is_active' => $isActive,
            ]);
        });

        UserRoleObserver::logRoleChange($targetUser, $tenant->id, $oldRoleId, $role->id);
        $this->revokeSessionState($targetUser, $tenant, stillMember: $isActive);

        return redirect()->route('master.users.index')
            ->with('success', __('Pengguna dikemas kini.'));
    }

    public function destroy($userId)
    {
        $this->authorize('users.delete');

        $tenant = TenantContext::getTenant();
        $targetUser = $tenant->users()->findOrFail($userId);
        $this->authorize('tenant-users.manage', [$tenant, $targetUser]);

        DB::transaction(function () use ($tenant, $targetUser) {
            $this->lockMemberships($tenant);

            if ($this->isOwnerRole($targetUser->pivot->role_id) && $targetUser->pivot->is_active) {
                $this->ensureAnotherActiveOwner($tenant, $targetUser);
            }

            $tenant->users()->detach($targetUser->id);
        });

        UserRoleObserver::logUserRemoved($targetUser, $tenant->id);
        $this->revokeSessionState($targetUser, $tenant, stillMember: false);

        return redirect()->route('master.users.index')
            ->with('success', __('Pengguna dikeluarkan daripada syarikat.'));
    }

    /**
     * Cached permissions go now; a user who lost access stops pointing at this company (P3-01/P3-02).
     */
    protected function revokeSessionState(User $user, Tenant $tenant, bool $stillMember): void
    {
        User::forgetPermissionCacheFor($user->id, $tenant->id);

        if (!$stillMember && (int) $user->current_tenant_id === (int) $tenant->id) {
            $user->forceFill(['current_tenant_id' => null])->save();
        }
    }

    protected function lockMemberships(Tenant $tenant): void
    {
        DB::table('tenant_user')->where('tenant_id', $tenant->id)->lockForUpdate()->get();
    }

    protected function isOwnerRole($roleId): bool
    {
        return $roleId && Role::whereKey($roleId)->where('slug', 'owner')->exists();
    }

    protected function ensureAnotherActiveOwner(Tenant $tenant, User $leaving): void
    {
        $ownerRoleIds = Role::where('slug', 'owner')->pluck('id');

        $others = DB::table('tenant_user')
            ->where('tenant_id', $tenant->id)
            ->where('user_id', '!=', $leaving->id)
            ->where('is_active', true)
            ->whereIn('role_id', $ownerRoleIds)
            ->exists();

        if (!$others) {
            throw ValidationException::withMessages([
                'role_id' => __('Syarikat mesti sentiasa mempunyai sekurang-kurangnya seorang Pemilik yang aktif.'),
            ]);
        }
    }
}
