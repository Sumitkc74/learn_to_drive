<?php
namespace App\Http\Controllers\API;
use App\Http\Controllers\API\BaseController as BaseController;
use App\Models\VisionTest;
use Illuminate\Http\Request;
class VisionTestController extends BaseController
{
    public function index(Request $request){
        try {
            $page = VisionTest::select('id','testNumber')->with('media')
                ->orderBy('id')->paginate(min(100, max(1, (int) $request->query('per_page', 50))));
            $items = $page->getCollection()->map(fn ($test) => [
                'id' => $test->id, 'testNumber' => $test->testNumber,
                'image_url' => $test->getFirstMediaUrl() ?: null,
            ]);
            return response()->json(['status' => true, 'data' => [
                'visionTests' => $items,
                'pagination' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
            ]], 200);
        } catch (\Exception $e) { return $this->sendError($e->getMessage()); }
    }
}
