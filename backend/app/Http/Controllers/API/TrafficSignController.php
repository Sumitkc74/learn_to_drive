<?php
namespace App\Http\Controllers\API;
use App\Http\Controllers\API\BaseController as BaseController;
use App\Models\TrafficSign;
use Illuminate\Http\Request;
class TrafficSignController extends BaseController
{
    public function index(Request $request){
        try {
            $page = TrafficSign::select('id','nepaliSignName','name','description')->with('media')
                ->orderBy('id')->paginate(min(100, max(1, (int) $request->query('per_page', 50))));
            $items = $page->getCollection()->map(fn ($sign) => [
                'id' => $sign->id, 'nepaliSignName' => $sign->nepaliSignName, 'name' => $sign->name,
                'description' => $sign->description, 'image_url' => $sign->getFirstMediaUrl() ?: null,
            ]);
            return response()->json(['status' => true, 'data' => [
                'trafficSigns' => $items,
                'pagination' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
            ]], 200);
        } catch (\Exception $e) { report($e); return $this->sendError(__('Something went wrong while loading this. Please try again in a moment.'), [], 500); }
    }
}
