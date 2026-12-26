<?php
namespace App\Http\Controllers\API;
use App\Http\Controllers\API\BaseController as BaseController;
use App\Models\ExamPaper;
use Illuminate\Http\Request;
class ExamPaperController extends BaseController
{
    public function index(Request $request){
        try {
            $page = ExamPaper::select('id','name','description','language')->with('media')
                ->orderBy('id')->paginate(min(100, max(1, (int) $request->query('per_page', 50))));
            $items = $page->getCollection()->map(fn ($paper) => [
                'id' => $paper->id, 'name' => $paper->name, 'description' => $paper->description,
                'language' => $paper->language, 'pdf_url' => $paper->pdfMedia()?->getUrl(),
            ]);
            return response()->json(['status' => true, 'data' => [
                'examPapers' => $items,
                'pagination' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
            ]], 200);
        } catch (\Exception $e) { report($e); return $this->sendError(__('Something went wrong while loading this. Please try again in a moment.'), [], 500); }
    }
}
