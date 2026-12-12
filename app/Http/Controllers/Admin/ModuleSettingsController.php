<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\Modules;
use Illuminate\Http\Request;
use Inertia\Inertia;

class ModuleSettingsController extends Controller
{
    public function index()
    {
        $states = Modules::states();

        return Inertia::render('Admin/Settings/Modules', [
            'modules' => collect(Modules::ALL)
                ->map(fn ($meta, $key) => [
                    'key' => $key,
                    'label' => $meta['label'],
                    'description' => $meta['description'],
                    'enabled' => $states[$key],
                ])
                ->values(),
        ]);
    }

    public function update(Request $request)
    {
        $rules = collect(Modules::ALL)
            ->mapWithKeys(fn ($meta, $key) => ["modules.{$key}" => 'required|boolean'])
            ->all();

        $validated = $request->validate(['modules' => 'required|array'] + $rules);

        Modules::save($validated['modules']);

        return back()->with('success', 'Module settings saved.');
    }
}
