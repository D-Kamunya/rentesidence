<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DemoInvite;
use Illuminate\Http\Request;

class DemoInviteController extends Controller
{
    public function index()
    {
        $invites = DemoInvite::with('creator')->latest()->paginate(25);
        $pageTitle = __('Demo Links');
        return view('admin.demo-invites.index', compact('invites', 'pageTitle'));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name'  => 'required|string|max:255',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:40',
            'note'  => 'nullable|string|max:500',
            'valid_days' => 'nullable|integer|min:1|max:365',
        ]);

        $days = $data['valid_days'] ?? null;
        unset($data['valid_days']);
        $invite = DemoInvite::issue($data + ['expires_at' => $days ? now()->addDays((int) $days) : null], (int) auth()->id());

        return redirect()->route('admin.demo_invites.index')
            ->with('success', __('Demo link created for :name.', ['name' => $invite->name]))
            ->with('new_link', $invite->url());
    }

    public function revoke($id)
    {
        DemoInvite::findOrFail($id)->forceFill(['revoked_at' => now()])->save();
        return back()->with('success', __('Demo link revoked — it no longer works.'));
    }

    public function restore($id)
    {
        DemoInvite::findOrFail($id)->forceFill(['revoked_at' => null])->save();
        return back()->with('success', __('Demo link restored.'));
    }
}
