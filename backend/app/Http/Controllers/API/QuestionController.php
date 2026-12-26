<?php
namespace App\Http\Controllers\API;
use App\Http\Controllers\Controller;
use App\Models\Question;
use Illuminate\Http\Request;
class QuestionController extends Controller
{
    public function index(Request $request){
        try {
            // Same guard as practice: never serve an image-dependent
            // question whose diagram is missing (image_url would be
            // null and the question unanswerable).
            $page = Question::where('status', 'Published')->servableInPractice()->orderBy('id')
                ->paginate(min(100, max(1, (int) $request->query('per_page', 50))));
            $items = $page->getCollection()->map(fn ($q) => $q->only(['id','question','option1','option2','option3','option4','category','difficulty','language','image_url']));
            return response()->json(['status' => true, 'data' => [
                'questions' => $items,
                'pagination' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
            ]], 200);
        } catch (\Exception $e) { report($e); return response()->json(['success' => false, 'message' => __('Something went wrong while loading this. Please try again in a moment.')], 500); }
    }
}
