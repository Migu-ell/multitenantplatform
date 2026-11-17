<?php

namespace App\Http\Controllers\Tenant;

use App\Actions\Dashboard\BuildTenantPageSummary;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ConfirmPasswordCodeRequest;
use App\Http\Requests\Tenant\StoreStaffRequest;
use App\Http\Requests\Tenant\UpdateStaffRequest;
use App\Models\RepairJob;
use App\Models\Sale;
use App\Models\User;
use App\Support\Auth\TenantPasswordChallenge;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StaffController extends Controller
{
    public function index(Request $request, BuildTenantPageSummary $buildPageSummary)
    {
        Gate::authorize('viewAny', User::class);
        $search = $request->input('search', '');
        $search = is_string($search) ? mb_substr(trim($search), 0, 150) : '';
        $status = $request->input('status');
        $status = in_array($status, ['active', 'inactive'], true) ? $status : 'all';
        $sort = $request->input('sort');
        $sort = in_array($sort, ['newest', 'oldest', 'name_asc', 'name_desc'], true) ? $sort : 'newest';
        $perPage = $request->input('per_page', 15);
        $perPage = is_scalar($perPage) ? (int) $perPage : 15;
        $perPage = in_array($perPage, [10, 15, 25, 50], true) ? $perPage : 15;

        $staffQuery = function (string $role) use ($search, $status, $sort) {
            $query = User::where('role', $role)
                ->when($search !== '', function ($query) use ($search): void {
                    $query->where(function ($query) use ($search): void {
                        $query->where('name', 'like', '%'.$search.'%')
                            ->orWhere('username', 'like', '%'.$search.'%')
                            ->orWhere('email', 'like', '%'.$search.'%');
                    });
                })->when($status !== 'all', function ($query) use ($status): void {
                    $query->where('is_active', $status === 'active');
                });

            if (in_array($sort, ['name_asc', 'name_desc'], true)) {
                $query->orderBy('name', $sort === 'name_asc' ? 'asc' : 'desc');
            } else {
                $query->orderBy('created_at', $sort === 'oldest' ? 'asc' : 'desc');
            }

            return $query->orderBy('id', 'desc');
        };

        $cashiers = $staffQuery('cashier')->paginate($perPage, ['*'], 'cashiers_page')->withQueryString()->fragment('cashiers-heading');
        $technicians = $staffQuery('technician')->paginate($perPage, ['*'], 'technicians_page')->withQueryString()->fragment('technicians-heading');
        $inventoryClerks = $staffQuery('inventory_clerk')->paginate($perPage, ['*'], 'inventory_clerks_page')->withQueryString()->fragment('inventory-clerks-heading');
        $visibleIds = $cashiers->pluck('id')->merge($technicians->pluck('id'))->all();

        $salesStats = Sale::selectRaw('cashier_id, COUNT(*) as total_sales, COALESCE(SUM(total_amount), 0) as total_amount')
            ->whereIn('cashier_id', $visibleIds)
            ->groupBy('cashier_id')
            ->get()
            ->keyBy('cashier_id');

        $repairStats = tenant()->allowsRepairs() ? RepairJob::selectRaw("technician_id, SUM(CASE WHEN status = 'in_progress' THEN 1 ELSE 0 END) as in_progress, SUM(CASE WHEN status IN ('completed', 'released') THEN 1 ELSE 0 END) as repaired")
            ->whereIn('technician_id', $visibleIds)
            ->groupBy('technician_id')
            ->get()
            ->keyBy('technician_id') : collect();

        $pageSummary = $buildPageSummary->forPage('staff');

        return view('app.staff.index', compact('cashiers', 'technicians', 'inventoryClerks', 'salesStats', 'repairStats', 'search', 'status', 'sort', 'perPage', 'pageSummary'));
    }

    public function create()
    {
        Gate::authorize('create', User::class);

        return view('app.staff.create');
    }

    public function store(StoreStaffRequest $request)
    {
        $validated = $request->validated();

        $member = new User([
            'name' => $validated['name'],
            'username' => $validated['username'],
            'email' => $validated['email'] ?? null,
            'password' => $validated['password'],
            'role' => $validated['role'],
            'is_active' => true,
        ]);
        $member->forceFill([
            'password_change_required' => true,
            ...$this->productPermissions($member, $validated),
        ])->save();

        return redirect()->route('app.staff.index')
            ->with('success', 'Staff member created successfully.');
    }

    public function edit(string $id)
    {
        $member = User::whereIn('role', User::STAFF_ROLES)
            ->findOrFail($id);
        Gate::authorize('update', $member);

        return view('app.staff.edit', compact('member'));
    }

    public function update(UpdateStaffRequest $request, string $id)
    {
        $validated = $request->validated();

        DB::connection('tenant')->transaction(function () use ($id, $validated): void {
            $member = User::whereIn('role', User::STAFF_ROLES)->lockForUpdate()->findOrFail($id);
            Gate::authorize('update', $member);

            $permissions = $this->productPermissions($member, $validated);
            $member->fill([
                'name' => $validated['name'],
                'username' => $validated['username'],
                'email' => $validated['email'] ?? null,
                'role' => $validated['role'],
            ])->forceFill($permissions)->save();
        });

        return redirect()->route('app.staff.index')
            ->with('success', 'Staff member updated successfully.');
    }

    private function productPermissions(User $member, array $validated): array
    {
        $isClerk = $validated['role'] === 'inventory_clerk';
        $wasClerk = $member->role === 'inventory_clerk';

        return [
            'can_create_products' => $isClerk && ($validated['can_create_products'] ?? ($wasClerk && $member->can_create_products)),
            'can_manage_pricing' => $isClerk && ($validated['can_manage_pricing'] ?? ($wasClerk && $member->can_manage_pricing)),
        ];
    }

    public function destroy(string $id)
    {
        $member = User::whereIn('role', User::STAFF_ROLES)
            ->findOrFail($id);
        Gate::authorize('delete', $member);

        $member->update(['is_active' => false]);

        return redirect()->route('app.staff.index')
            ->with('success', 'Staff member deactivated successfully.');
    }

    public function activate(string $staff)
    {
        $member = User::whereIn('role', User::STAFF_ROLES)->findOrFail($staff);
        Gate::authorize('update', $member);
        $member->update(['is_active' => true]);

        return redirect()->route('app.staff.index')
            ->with('success', 'Staff member activated successfully.');
    }

    public function password(Request $request, string $staff)
    {
        $member = User::whereIn('role', User::STAFF_ROLES)->findOrFail($staff);
        Gate::authorize('update', $member);

        return view('app.staff.password', [
            'member' => $member, 'challengeId' => $request->session()->get('staff_password_challenge_'.$member->id),
            'recipientEmail' => $request->user()->email,
        ]);
    }

    public function passwordCode(Request $request, string $staff, TenantPasswordChallenge $codes)
    {
        $member = User::whereIn('role', User::STAFF_ROLES)->findOrFail($staff);
        Gate::authorize('update', $member);
        $challenge = $codes->issue($member, 'staff_reset', $request->user());
        $request->session()->put('staff_password_challenge_'.$member->id, $challenge);

        return redirect()->route('app.staff.password.edit', $member)->with('status', 'A six-digit code was sent to your shop admin email.');
    }

    public function resetPassword(ConfirmPasswordCodeRequest $request, string $staff, TenantPasswordChallenge $codes)
    {
        $member = User::whereIn('role', User::STAFF_ROLES)->findOrFail($staff);
        Gate::authorize('update', $member);
        $data = $request->validated();
        if ($request->session()->get('staff_password_challenge_'.$member->id) !== $data['challenge_id']) {
            throw ValidationException::withMessages(['code' => 'Request a code for this staff account first.']);
        }
        $updated = $codes->complete($data['challenge_id'], $data['code'], $member, 'staff_reset', $request->user(),
            function (User $target) use ($data): User {
                $target->forceFill([
                    'password' => $data['password'],
                    'password_change_required' => true,
                    'remember_token' => Str::random(60),
                ])->save();

                return $target;
            });
        event(new PasswordReset($updated));
        $request->session()->forget('staff_password_challenge_'.$member->id);

        return redirect()->route('app.staff.index')->with('success', 'Staff password reset after email verification.');
    }
}
