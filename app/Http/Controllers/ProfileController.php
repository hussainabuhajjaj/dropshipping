<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redirect;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): RedirectResponse
    {
        return redirect()->route('account.index');
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validated();

        $nameParts = preg_split('/\s+/', trim($data['name'] ?? '')) ?: [];
        $user->first_name = array_shift($nameParts) ?: $data['name'];
        $user->last_name = $nameParts ? implode(' ', $nameParts) : null;
        $user->email = $data['email'];

        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }

        $user->save();

        return Redirect::route('profile.edit');
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $user = $request->user();

        // Typed email instead of a password: customers who sign in with Google, Facebook or Apple never set one.
        $request->validate([
            'confirm_email' => ['required', 'string', function (string $attribute, mixed $value, \Closure $fail) use ($user): void {
                if (mb_strtolower(trim((string) $value)) !== mb_strtolower((string) $user->email)) {
                    $fail(__('The email address does not match your account.'));
                }
            }],
        ]);

        Auth::guard('customer')->logout();

        $user->closeAccount();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }
}
