<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\User;
use App\Models\AppRoute;
use App\Models\UserAccess;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;

class UserController extends Controller
{
    private function authorizeAdmin(): void
    {
        abort_unless(auth()->user()?->isAdmin(), 403, 'Unauthorized');
    }

    // Display all users
    public function index()
    {
        $this->authorizeAdmin();

        return Inertia::render('Users/Index', [
            'users' => User::all(),
            'app_routes' => AppRoute::all(),
            'user_accesses' => UserAccess::all(),
        ]);
    }

    // Store new user
    public function store(Request $request)
    {
        $this->authorizeAdmin();

        $validated = $request->validate([
            'name'     => 'required|string|max:255',
            'email'    => 'required|email|unique:users,email',
            'password' => 'required|string|min:6',
            'role'     => ['required', 'integer', 'in:' . implode(',', array_keys(User::roles()))],
            'is_edit_pax_pos' => 'sometimes|boolean',
            'void_rsvp' => 'sometimes|boolean',
        ]);

        User::create([
            'name'     => $validated['name'],
            'email'    => $validated['email'],
            'password' => Hash::make($validated['password']),
            'role'     => $validated['role'],
            'is_edit_pax_pos' => $request->boolean('is_edit_pax_pos'),
            'void_rsvp' => $request->boolean('void_rsvp'),
        ]);

        return redirect()->back()->with('success', 'User created successfully.');
    }

    // Update existing user
    public function update(Request $request, string $id)
    {
        $this->authorizeAdmin();

        Log::info('update');
        Log::info($request->all());

        $user = User::findOrFail($id);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => "required|email|unique:users,email,{$id}",
            'role' => ['required', 'integer', 'in:' . implode(',', array_keys(User::roles()))],
            'password' => 'nullable|string|min:6',
            'route_ids' => 'nullable|array',
            'route_ids.*' => 'integer|exists:app_routes,id',
            'is_edit_pax_pos' => 'sometimes|boolean',
            'void_rsvp' => 'sometimes|boolean',
        ]);

        $user->name = $validated['name'];
        $user->email = $validated['email'];
        $user->role = $validated['role'];
        $user->is_edit_pax_pos = $request->boolean('is_edit_pax_pos');
        $user->void_rsvp = $request->boolean('void_rsvp');

        if (!empty($validated['password'])) {
            $user->password = bcrypt($validated['password']);
        }

        $user->save();

        $routeIds = array_map('intval', $validated['route_ids'] ?? []);

        // Same result as accessibleRoutes()->sync($routeIds), but one model at a
        // time so each granted or removed page access reaches the audit log.
        $current = UserAccess::where('user_id', $user->id)->get();

        $current->whereNotIn('route_id', $routeIds)
            ->each(fn (UserAccess $access) => $access->delete());

        foreach (array_diff(array_unique($routeIds), $current->pluck('route_id')->map('intval')->all()) as $routeId) {
            UserAccess::create(['user_id' => $user->id, 'route_id' => $routeId]);
        }

        return redirect()->back()->with('success', 'User updated successfully.');
    }

    public function getUserAccesses(Request $request)
    {
        $userAccesses = UserAccess::with('appRoute')->where('user_id', auth()->id())->get();

        return response()->json([
            'user_accesses' => $userAccesses,
        ]);
    }

    public function update_orig(Request $request, string $id)
    {
        Log::info('update');
        Log::info($request->all());
        $user = User::findOrFail($id);

        $request->validate([
            'name'  => 'required|string|max:255',
            'email' => "required|email|unique:users,email,{$id}",
            'role'  => 'required|in:0,1,2,3,4,5,6,7',          // validate role
            'password' => 'nullable|string|min:6',   // optional password
        ]);

        $user->name  = $request->name;
        $user->email = $request->email;
        $user->role  = $request->role;

        // Only update password if provided
        if ($request->filled('password')) {
            $user->password = bcrypt($request->password);
        }

        $user->save();

        return redirect()->back()->with('success', 'User updated successfully.');
    }


    // Delete user
    public function destroy(string $id)
    {
        $this->authorizeAdmin();

        $user = User::findOrFail($id);
        $user->delete();

        return redirect()->back()->with('success', 'User deleted successfully.');
    }
}
