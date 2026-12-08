<?php

namespace App\Http\Controllers\Learner;

use App\Http\Controllers\Controller;
use App\Models\DrivingSchool;
use Illuminate\Http\Request;

class SchoolMapController extends Controller
{
    public function index(Request $request)
    {
        $data = $request->validate([
            'q' => 'nullable|string|max:100',
            'sort' => 'nullable|in:asc,desc',
            'school' => 'nullable|integer|min:1',
        ]);
        $search = trim($data['q'] ?? '');
        $sort = $data['sort'] ?? 'asc';
        $schools = DrivingSchool::where('status', 'Approved')
            ->when($data['school'] ?? null, fn ($query, $id) => $query->whereKey($id))
            ->when($search !== '', fn ($query) => $query->where(fn ($q) => $q
                ->where('name', 'like', '%'.$search.'%')->orWhere('address', 'like', '%'.$search.'%')))
            ->orderBy('name', $sort)->orderBy('id')->paginate(24, ['id', 'name', 'address', 'phone', 'latitude', 'longitude'])
            ->withQueryString();

        return response()->view('learner.schools', compact('schools', 'search', 'sort'))
            ->header('Referrer-Policy', 'strict-origin-when-cross-origin');
    }
}
