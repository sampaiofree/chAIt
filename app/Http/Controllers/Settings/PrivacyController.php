<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class PrivacyController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'hide_phone_numbers' => ['required', 'boolean'],
        ]);

        $request->user()->forceFill($validated)->save();

        return back();
    }
}
