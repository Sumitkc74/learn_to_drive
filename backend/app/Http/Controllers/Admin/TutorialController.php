<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Tutorial;
use App\Models\AppSetting;
use App\Support\AdminTable;
use Illuminate\Http\Request;

class TutorialController extends Controller
{
    //
    public function __construct()
    {
        $this->middleware('auth');
    }

    //show tutorials from database
    public function allTutorial(Request $request)
    {
        $tutorials = AdminTable::paginate(Tutorial::with('creator'), $request,
            ['title', 'description', 'videoLink'],
            ['id', 'title', 'created_at']
        );
        return view('admin.crud.tutorials.showTutorial', compact('tutorials'));
    }

    //show form to add tutorial to database
    public function addTutorial()
    {
        return view('admin.crud.tutorials.addTutorial');
    }

    //add tutorial to database
    public function insertTutorial(Request $request)
    {
        $sanitized = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:1000'],
            'videoLink' => ['required', 'url:http,https', 'max:2048'],
            'image' => ['nullable', 'image', 'mimes:jpeg,jpg,png,webp', 'max:'.AppSetting::imageLimitKb()],
        ]);

        $image = $sanitized['image'] ?? null;
        unset($sanitized['image']);

        \Illuminate\Support\Facades\DB::transaction(function () use ($sanitized, $image) {
            $tutorial = Tutorial::create($sanitized);
            if ($image) {
                $tutorial->addMedia($image)->toMediaCollection();
            }
        });

        return redirect()->to('/admin/tutorials')->with('success','Tutorial Added Successfully');
    }

    //show tutorial to edit user to database
    public function editTutorial($id)
    {
        $tutorial = Tutorial::findOrFail($id);
        return view('admin.crud.tutorials.editTutorial', compact('tutorial'));
    }

    //update tutorial to database
    public function updateTutorial(Request $request, $id)
    {
        $tutorial = Tutorial::findOrFail($id);
        $sanitized = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:1000'],
            'videoLink' => ['required', 'url:http,https', 'max:2048'],
            'image' => ['nullable', 'image', 'mimes:jpeg,jpg,png,webp', 'max:'.AppSetting::imageLimitKb()],
        ]);
        unset($sanitized['image']);
        \Illuminate\Support\Facades\DB::transaction(function () use ($request, $tutorial, $sanitized) {
            $tutorial->update($sanitized);
            if ($request->hasFile('image')) {
                \App\Support\ReplaceMedia::at($tutorial, $request->file('image'), 0);
            }
        });
        return redirect()->route('allTutorial')->with('success', 'Record updated successfully.');
    }

    //delete tutorial from database
    public function deleteTutorial($id)
    {
        Tutorial::findOrFail($id)->delete();
        return redirect()->back()->with('success','Tutorial Deleted Successfully');
    }

    // Delete the selected tutorials (bulk delete from the list). Reuses the
    // same delete as the per-row Delete button.
    public function bulkDeleteTutorials(Request $request)
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:50', 'distinct'],
            'ids.*' => ['integer', 'min:1'],
        ]);

        $result = \App\Support\BulkDelete::run(Tutorial::class, $data['ids']);

        return redirect()->back()->with('success', \App\Support\BulkDelete::message(trans_choice(':count tutorial deleted.|:count tutorials deleted.', $result['deleted'], ['count' => $result['deleted']]), $result['missing']));
    }
}
