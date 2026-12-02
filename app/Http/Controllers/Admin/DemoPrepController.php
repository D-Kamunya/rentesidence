<?php
namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DemoPrepSection;
use Illuminate\Http\Request;

class DemoPrepController extends Controller
{
    public function index()
    {
        $sections = DemoPrepSection::orderBy('sort_order')->get();
        return view('admin.affiliates.demo_prep.index', compact('sections'));
    }

    public function store(Request $request)
    {
        $request->validate([
            'title'      => 'required|string|max:255',
            'content'    => 'required|string',
            'sort_order' => 'nullable|integer',
            'is_active'  => 'nullable|boolean',
        ]);

        DemoPrepSection::create([
            'title'      => $request->title,
            'content' => trim($request->content),
            'sort_order' => $request->sort_order ?? DemoPrepSection::max('sort_order') + 1,
            'is_active'  => $request->boolean('is_active', true),
        ]);

        return redirect()-> route('admin.demo_prep.index')
            ->with('success', 'Section added succesfully.');
    }

    public function edit($id)
    {
        $section  = DemoPrepSection::findOrFail($id);
        $sections = DemoPrepSection::orderBy('sort_order')->get();
        return view('admin.affiliates.demo_prep.index', compact('sections', 'section'));
        
    }

    public function update(Request $request, $id)
    {
        $request->validate([
            'title'      => 'required|string|max:255',
            'content'    => 'required|string',
            'sort_order' => 'nullable|integer',
            'is_active'  => 'nullable|boolean',
        ]);

        DemoPrepSection::findOrFail($id)->update([
            'title'      => $request->title,
            'content' => trim($request->content),
            'sort_order' => $request->sort_order ?? 0,
            'is_active'  => $request->boolean('is_active', true),
        ]);

        return redirect()->route('admin.demo_prep.index')
            ->with('success', 'Section updated.');
    }

    public function destroy($id)
    {
        DemoPrepSection::findOrFail($id)->delete();
        return redirect()->route('admin.demo_prep.index')
            ->with('success', 'Section deleted.');
    }
}