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
        ]);

        $invite = DemoInvite::issue($data, (int) auth()->id());

        return redirect()->route('admin.demo_invites.index')
            ->with('success', __('Demo link created for :name.', ['name' => $invite->name]))
            ->with('new_link', $invite->url());
    }

    public function destroy($id)
    {
        DemoInvite::findOrFail($id)->delete();
        return back()->with('success', __('Demo link deleted — it no longer works.'));
    }
}
