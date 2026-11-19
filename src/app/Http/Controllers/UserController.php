<?php

namespace App\Http\Controllers;

use App\Mail\WeeklyDigest;
use App\Models\Site;
use App\Models\User;
use App\Support\Digest;
use App\Support\Sso;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class UserController extends Controller
{
    public function index()
    {
        return view('perf.users', [
            'users' => User::orderBy('name')->get(),
            'providers' => Sso::providers(),
            'domains' => config('perf.sso.domains', []),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'role' => ['required', Rule::in(array_keys(User::ROLES))],
        ]);

        $password = Str::password(16, symbols: false);
        User::create([
            'name' => $data['name'],
            'email' => strtolower($data['email']),
            'role' => $data['role'],
            'password' => $password,
        ]);

        return redirect()->route('users')
            ->with('status', "Added {$data['name']}. Send them their temporary password (shown once): $password. They can change it on their account page.");
    }

    public function update(Request $request, User $user)
    {
        $data = $request->validate(['role' => ['required', Rule::in(array_keys(User::ROLES))]]);

        if ($user->isAdmin() && $data['role'] !== 'admin' && User::where('role', 'admin')->count() === 1) {
            return back()->withErrors(['role' => 'PerfWatch needs at least one admin.']);
        }

        $user->update(['role' => $data['role']]);

        return back()->with('status', "{$user->name} is now ".strtolower(User::ROLES[$data['role']]).'.');
    }

    public function destroy(Request $request, User $user)
    {
        if ($user->is($request->user())) {
            return back()->withErrors(['user' => "You can't remove your own account."]);
        }

        $user->delete();

        return back()->with('status', "Removed {$user->name}.");
    }

    public function account(Request $request)
    {
        return view('perf.account', ['user' => $request->user()]);
    }

    public function updatePassword(Request $request)
    {
        $data = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', Password::min(10)],
        ]);

        $request->user()->update(['password' => $data['password']]);

        return back()->with('status', 'Password changed.');
    }

    public function updateDigest(Request $request)
    {
        $request->user()->update(['digest' => $request->boolean('digest')]);

        return back()->with('status', $request->boolean('digest') ? 'Weekly email turned on. It goes out on Monday mornings.' : 'Weekly email turned off.');
    }

    /** The weekly email as it would look now, in the browser. */
    public function previewDigest(Request $request)
    {
        return new WeeklyDigest($request->user(), Site::orderBy('name')->get()->map(fn ($s) => Digest::forSite($s))->all());
    }
}
