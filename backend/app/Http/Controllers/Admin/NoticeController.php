<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Notice;
use App\Support\AdminTable;
use Illuminate\Http\Request;

class NoticeController extends Controller
{
    //
    public function __construct()
    {
        $this->middleware('auth');
    }

    //show notices from database
    public function allNotice(Request $request)
    {
        $query = Notice::with('creator');
        if (!$request->filled('status')) $query->where('status', '!=', 'Archived');
        $notices = AdminTable::paginate($query, $request,
            ['title', 'description', 'nepaliTitle', 'nepaliDescription'],
            ['id', 'title', 'nepaliTitle', 'status', 'publish_at', 'expires_at', 'created_at'],
            ['status' => ['allowed' => ['Draft', 'Published', 'Archived']]]
        );
        return view('admin.crud.notices.showNotices', compact('notices'));
    }

    //show form to add notice to database
    public function addNotice()
    {
        return view('admin.crud.notices.addNotice');
    }

    public function trashedNotices(Request $request)
    {
        if (!$request->query->has('sort')) {
            $request->query->set('sort', 'deleted_at');
        }

        $notices = AdminTable::paginate(
            Notice::onlyTrashed(),
            $request,
            ['title', 'description', 'nepaliTitle', 'nepaliDescription'],
            ['id', 'title', 'nepaliTitle', 'status', 'deleted_at']
        );

        return view('admin.crud.notices.trash', compact('notices'));
    }

    //add notice to database
    public function insertNotice(Request $request)
    {
        $sanitized = $this->validatedNotice($request);
        Notice::create($sanitized);
        return redirect()->to('/admin/notices')->with('success','Notice Added Successfully');
    }

    //show notice to edit user to database
    public function editNotice($id)
    {
        $notice = Notice::findOrFail($id);
        return view('admin.crud.notices.editNotice', compact('notice'));
    }

    //update notice to database
    public function updateNotice(Request $request, $id)
    {
        $sanitized = $this->validatedNotice($request);
        Notice::findOrFail($id)->update($sanitized);
        return redirect()->to('/admin/notices')->with('success','Notice Updated successfully');
    }

    //delete notice from database
    public function deleteNotice($id)
    {
        Notice::findOrFail($id)->delete();
        return redirect()->back()->with('success','Notice Deleted Successfully');
    }

    // Delete the selected notices (bulk delete from the list). Reuses the
    // same soft delete as the per-row Delete button, so records go to Trash.
    public function bulkDeleteNotices(Request $request)
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:50', 'distinct'],
            'ids.*' => ['integer', 'min:1'],
        ]);

        $result = \App\Support\BulkDelete::run(Notice::class, $data['ids']);

        return redirect()->back()->with('success', \App\Support\BulkDelete::message(trans_choice(':count notice moved to Trash.|:count notices moved to Trash.', $result['deleted'], ['count' => $result['deleted']]), $result['missing']));
    }

    public function restoreNotice($id)
    {
        Notice::onlyTrashed()->findOrFail($id)->restore();
        return redirect()->route('noticeTrash')->with('success', 'Notice restored successfully.');
    }

    public function forceDeleteNotice($id)
    {
        Notice::onlyTrashed()->findOrFail($id)->forceDelete();
        return redirect()->route('noticeTrash')->with('success', 'Notice permanently deleted.');
    }

    public function archiveNotice($id)
    {
        Notice::findOrFail($id)->update(['status' => 'Archived']);
        return back()->with('success', 'Notice archived. It remains available in the archive.');
    }

    public function unarchiveNotice($id)
    {
        Notice::where('status', 'Archived')->findOrFail($id)->update(['status' => 'Draft', 'publish_at' => null, 'expires_at' => null]);
        return redirect()->route('editNotice', $id)->with('success', 'Restored as a draft. Review dates and content before publishing.');
    }

    private function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:1000'],
            'nepaliTitle' => ['required', 'string', 'max:255'],
            'nepaliDescription' => ['required', 'string', 'max:1000'],
            'link' => ['nullable', 'url:http,https', 'max:2048'],
            'status' => ['required', 'in:Draft,Published,Archived'],
            'publish_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date'],
            'transport_office' => ['nullable', 'string', 'max:120'],
            'district' => ['nullable', 'string', 'max:120'],
        ];
    }

    /**
     * The form shows Nepal wall-clock time; storage is UTC. Convert on
     * the way in and validate the window on the converted values
     * (finding 33).
     */
    private function validatedNotice(Request $request): array
    {
        $sanitized = $request->validate($this->rules());
        foreach (['publish_at', 'expires_at'] as $field) {
            $sanitized[$field] = !empty($sanitized[$field])
                ? \Illuminate\Support\Carbon::parse($sanitized[$field], 'Asia/Kathmandu')->utc()
                : null;
        }
        $errors = [];
        if ($sanitized['publish_at'] && $sanitized['expires_at']
            && !$sanitized['expires_at']->gt($sanitized['publish_at'])) {
            $errors['expires_at'] = 'The expiration date must be after the publish date.';
        } elseif ($sanitized['status'] === 'Published' && $sanitized['expires_at']
            && !$sanitized['expires_at']->isFuture()) {
            $errors['expires_at'] = 'The expiration date must be in the future for a published notice.';
        }
        if ($errors) throw \Illuminate\Validation\ValidationException::withMessages($errors);
        return $sanitized;
    }
}
