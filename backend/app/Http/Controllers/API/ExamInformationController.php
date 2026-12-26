<?php
namespace App\Http\Controllers\API;
use App\Http\Controllers\API\BaseController as BaseController;
use App\Models\ExamInformation;
use Illuminate\Http\Request;
class ExamInformationController extends BaseController
{
    public function index(Request $request){
        try {
            $page = ExamInformation::select('id','name','language','description')->with('media')
                ->orderBy('id')->paginate(min(100, max(1, (int) $request->query('per_page', 50))));
            $items = $page->getCollection()->map(fn ($item) => [
                'id' => $item->id, 'name' => $item->name, 'language' => $item->language,
                'description' => $item->description, 'pdf_url' => $item->pdfMedia()?->getUrl(),
            ]);
            return response()->json(['status' => true, 'data' => [
                'examInformations' => $items,
                'pagination' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
            ]], 201);
        } catch (\Exception $e) { report($e); return $this->sendError(__('Something went wrong while loading this. Please try again in a moment.'), [], 500); }
    }
}
