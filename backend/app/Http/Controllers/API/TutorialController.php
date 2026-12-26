<?php
namespace App\Http\Controllers\API;
use App\Http\Controllers\Controller;
use App\Models\Tutorial;
use Illuminate\Http\Request;
class TutorialController extends Controller
{
    public function index(Request $request){
        try {
            $page = Tutorial::select('id','title','description','videoLink')->with('media')
                ->orderBy('id')->paginate(min(100, max(1, (int) $request->query('per_page', 50))));
            $items = $page->getCollection()->map(fn ($tutorial) => [
                'id' => $tutorial->id, 'title' => $tutorial->title, 'description' => $tutorial->description,
                'videoLink' => $tutorial->videoLink, 'image_url' => $tutorial->getFirstMediaUrl() ?: null,
            ]);
            return response()->json(['status' => true, 'data' => [
                'tutorials' => $items,
                'pagination' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
            ]], 200);
        } catch (\Exception $e) { report($e); return response()->json(['success' => false, 'message' => __('Something went wrong while loading this. Please try again in a moment.')], 500); }
    }
}
